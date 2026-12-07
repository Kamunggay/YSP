<?php

declare(strict_types=1);

namespace App\Services\Sales;

use App\Exceptions\ContractException;
use App\Http\Resources\BuyerResource;
use App\Http\Resources\SalesOrderResource;
use App\Models\PolicyRecord;
use App\Models\SalesOrder;
use App\Models\SalesOrderHistory;
use App\Models\SalesOrderVersion;
use App\Models\User;
use App\Services\Authority\ChapterAuthority;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

final class SalesFinancePolicyResolver
{
    /**
     * Find an effective chapter policy record and push a Stage 3 setup blocker if missing/expired/unapproved.
     *
     * @param  Collection<int, PolicyRecord>  $policies
     * @param  list<array<string, mixed>>  $blockers
     */
    public static function findEffectivePolicy(
        Collection $policies,
        string $key,
        string $owner,
        string $schema,
        ?string $subjectId,
        CarbonImmutable $at,
        array &$blockers,
    ): ?PolicyRecord {
        $matching = $policies->filter(function (PolicyRecord $row) use ($key, $subjectId, $schema): bool {
            if ($row->policy_code !== $key) {
                return false;
            }
            $ev = $row->setupEvidence();
            if ($subjectId !== null && ($ev['subject_id'] ?? null) !== $subjectId) {
                return false;
            }
            if ($key === 'reference_series' && ($ev['value_schema_reference'] ?? null) !== '#/components/schemas/'.$schema) {
                return false;
            }

            return true;
        })->sortByDesc('policy_version');

        foreach ($matching as $policy) {
            if (ChapterAuthority::policyState($policy, $owner, $schema, $subjectId, $at) === 'effective') {
                return $policy;
            }
        }

        $states = $matching->map(fn (PolicyRecord $p): string => ChapterAuthority::policyState($p, $owner, $schema, $subjectId, $at));
        $blockerState = 'missing';
        foreach (['not_effective', 'expired', 'unapproved'] as $s) {
            if ($states->containsStrict($s)) {
                $blockerState = $s;

                break;
            }
        }

        $blocker = ChapterAuthority::setupBlocker($key, $owner, $blockerState);
        $blocker['subject_id'] = $subjectId;
        $blockers[] = $blocker;

        return null;
    }

    /**
     * Load shared-locked chapter policies relevant to Stage 3 finance workflows.
     *
     * @return Collection<int, PolicyRecord>
     */
    public static function lockChapterPolicies(string $chapterId): Collection
    {
        return PolicyRecord::where('chapter_id', $chapterId)
            ->whereIn('policy_code', ['reference_series', 'payment_accounts', 'price'])
            ->sharedLock()
            ->get();
    }

    /**
     * Extract normalized active payment account candidates from an effective payment_accounts policy.
     *
     * @return list<array<string, mixed>>
     */
    public static function activeAccountsFromPolicy(PolicyRecord $policy, string $chapterId): array
    {
        $raw = $policy->rules_json ?? $policy->value ?? null;
        $decoded = is_array($raw) ? $raw : json_decode((string) $raw, true);
        if (! is_array($decoded) || ! is_array($decoded['accounts'] ?? null)) {
            return [];
        }

        $out = [];
        foreach ($decoded['accounts'] as $entry) {
            if (! is_array($entry) || ($entry['active'] ?? false) !== true) {
                continue;
            }

            $out[] = [
                'payment_account_id' => (string) $entry['payment_account_id'],
                'chapter_id' => $chapterId,
                'policy_id' => $policy->id,
                'policy_version' => (int) $policy->policy_version,
                'channel' => (string) $entry['channel'],
                'account_code' => (string) $entry['account_code'],
                'label' => (string) $entry['label'],
                'treasury_or_account_holder' => (string) $entry['treasury_or_account_holder'],
                'masked_account_number' => $entry['channel'] === 'cash'
                    ? null
                    : ($entry['masked_account_number'] ?? null),
                'active' => true,
            ];
        }

        return $out;
    }

    /**
     * Build the immutable PaymentAccountSnapshot stored on Payment records.
     *
     * @param  array<string, mixed>  $candidate
     * @return array<string, mixed>
     */
    public static function accountSnapshot(array $candidate): array
    {
        return [
            'payment_account_id' => $candidate['payment_account_id'],
            'policy_id' => $candidate['policy_id'],
            'policy_version' => (int) $candidate['policy_version'],
            'channel' => $candidate['channel'],
            'account_code' => $candidate['account_code'],
            'label' => $candidate['label'],
            'treasury_or_account_holder' => $candidate['treasury_or_account_holder'],
            'masked_account_number' => $candidate['masked_account_number'],
        ];
    }

    /**
     * Build a canonical 409 Stage3 conflict exception.
     *
     * @param  array<string, mixed>|null  $current
     * @param  list<array<string, mixed>>  $setupBlockers
     */
    public static function conflict(
        string $code,
        string $message,
        ?array $current = null,
        array $setupBlockers = [],
    ): ContractException {
        return new ContractException(
            409,
            $code,
            $message,
            [
                'failed_intent_committed' => false,
                'current' => $current,
                'setup_blockers' => $setupBlockers,
            ]
        );
    }

    /**
     * Record a SalesOrderVersion + OpenAPI-valid SalesOrderHistory entry after SO mutation.
     */
    public static function recordSoVersionAndHistory(
        SalesOrder $so,
        string $versionAction,
        string $historyAction,
        ?string $fromStatus,
        string $toStatus,
        string $actorId,
        ?string $reason,
        CarbonImmutable $at,
    ): void {
        self::recordSoVersion($so, $versionAction, $actorId, $at);

        $actorUser = User::find($actorId);
        $seq = ((int) SalesOrderHistory::where('so_id', $so->id)->max('sequence_no')) + 1;
        SalesOrderHistory::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $so->chapter_id,
            'so_id' => $so->id,
            'sequence_no' => $seq,
            'version' => (int) $so->version,
            'material_version' => (int) $so->material_version,
            'action' => $historyAction,
            'from_status' => $fromStatus,
            'to_status' => $toStatus,
            'actor_json' => BuyerResource::actor($actorUser, $actorId),
            'reason' => $reason,
            'so_reference' => $so->so_reference,
            'recorded_at' => $at,
        ]);
    }

    public static function recordSoVersion(SalesOrder $so, string $action, string $actorId, CarbonImmutable $at): void
    {
        $so->loadMissing(['preparer', 'reviewer', 'canceler', 'lines', 'soReservations.intervals', 'financialResolutionObligations']);

        SalesOrderVersion::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $so->chapter_id,
            'so_id' => $so->id,
            'version' => (int) $so->version,
            'material_version' => (int) $so->material_version,
            'action' => $action,
            'actor_user_id' => $actorId,
            'snapshot_json' => SalesOrderResource::serialize($so),
            'recorded_at' => $at,
        ]);
    }
}
