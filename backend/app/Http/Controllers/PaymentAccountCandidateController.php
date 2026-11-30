<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Exceptions\ContractException;
use App\Http\Requests\Stage3Input;
use App\Services\Shared\CanonicalJson;
use App\Services\Shared\SnapshotPage;
use App\Services\Stage3\Stage3Support;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PaymentAccountCandidateController extends Controller
{
    public function index(Request $request, string $chapterId): JsonResponse
    {
        $selectors = Stage3Input::selectors($request, ['q', 'channel', 'limit', 'cursor']);
        $limit = Stage3Input::parseLimit($selectors['limit'] ?? null);
        $search = Stage3Input::parseSearch($selectors['q'] ?? null);
        $channel = $selectors['channel'] ?? 'all';
        if (! in_array($channel, ['all', 'cash', 'gcash'], true)) {
            throw new ContractException(400, 'invalid_selector', 'Invalid channel selector.');
        }

        $policy = Stage3Support::resolveEffectivePolicy(
            $chapterId,
            'payment_accounts',
            'FINANCE',
            'PaymentAccountsPolicyValue',
            asConflict: false,
        );

        $accounts = $policy->rules_json['accounts'] ?? [];
        if (! is_array($accounts)) {
            throw Stage3Support::setupBlocked([[
                'setting_key' => 'payment_accounts',
                'subject_id' => null,
                'state' => 'unapproved',
                'approval_owner' => 'FINANCE',
                'message' => 'Approved payment_accounts policy is malformed.',
            ]], asConflict: false);
        }

        $policyId = (string) ($policy->aggregate_id ?? $policy->id);
        $policyVersion = (int) $policy->policy_version;
        $candidates = [];

        foreach ($accounts as $entry) {
            if (! is_array($entry) || ($entry['active'] ?? false) !== true) {
                continue;
            }
            $entryChannel = (string) ($entry['channel'] ?? '');
            $masked = $entry['masked_account_number'] ?? null;
            if ($entryChannel === 'cash' && $masked !== null) {
                continue;
            }
            if ($entryChannel === 'gcash' && (! is_string($masked) || trim($masked) === '')) {
                continue;
            }
            if ($channel !== 'all' && $entryChannel !== $channel) {
                continue;
            }

            $haystack = [
                (string) ($entry['account_code'] ?? ''),
                (string) ($entry['label'] ?? ''),
                (string) ($entry['treasury_or_account_holder'] ?? ''),
                (string) ($masked ?? ''),
                $entryChannel,
            ];
            if ($search !== null && ! collect($haystack)->contains(fn (string $v) => $v !== '' && mb_stripos($v, $search) !== false)) {
                continue;
            }

            $candidates[] = [
                'payment_account_id' => (string) $entry['payment_account_id'],
                'chapter_id' => $chapterId,
                'policy_id' => $policyId,
                'policy_version' => $policyVersion,
                'channel' => $entryChannel,
                'account_code' => (string) $entry['account_code'],
                'label' => (string) $entry['label'],
                'treasury_or_account_holder' => (string) $entry['treasury_or_account_holder'],
                'masked_account_number' => $masked,
                'active' => true,
            ];
        }

        usort($candidates, fn (array $a, array $b) => [$a['account_code'], $a['payment_account_id']]
            <=> [$b['account_code'], $b['payment_account_id']]);

        $filterHash = CanonicalJson::sha256(['q' => $search === null ? null : mb_strtolower($search), 'channel' => $channel]);

        return SnapshotPage::response(
            $request,
            $chapterId,
            'payment-account-candidates',
            [$filterHash],
            $limit,
            $selectors['cursor'] ?? null,
            $candidates,
            $policyVersion,
        );
    }
}
