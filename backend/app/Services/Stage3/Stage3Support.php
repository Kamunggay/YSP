<?php

declare(strict_types=1);

namespace App\Services\Stage3;

use App\Exceptions\ContractException;
use App\Models\ActionReceipt;
use App\Models\Buyer;
use App\Models\PolicyRecord;
use App\Models\SalesOrder;
use App\Models\User;
use App\Services\Authority\ChapterAuthority;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Collection;

/**
 * Shared policy, conflict, snapshot, and replay helpers for Stage 3 Sales and Delivery flows.
 */
final class Stage3Support
{
    public static function conflict(
        string $code,
        string $message,
        mixed $current = null,
        array $setupBlockers = [],
        int $status = 409,
    ): ContractException {
        return new ContractException($status, $code, $message, [
            'failed_intent_committed' => false,
            'current' => $current,
            'setup_blockers' => array_values($setupBlockers),
        ]);
    }

    public static function setupBlocked(
        array $blockers,
        bool $asConflict = false,
        string $message = 'Current approved setup is required for this action.',
    ): ContractException {
        $blockers = array_values($blockers);
        if ($asConflict) {
            return self::conflict('setup_blocked', $message, null, $blockers);
        }

        return new ContractException(409, 'setup_blocked', $message, [
            'error' => [
                'code' => 'setup_blocked',
                'message' => $message,
                'blockers' => $blockers,
            ],
        ]);
    }

    public static function notFound(string $code = 'resource_not_found', string $message = 'Resource not found.'): ContractException
    {
        return new ContractException(404, $code, $message);
    }

    public static function resolveEffectivePolicy(
        string $chapterId,
        string $policyCode,
        string $owner,
        string $schema,
        ?string $subjectId = null,
        bool $asConflict = true,
        bool $lockForUpdate = false,
    ): PolicyRecord {
        $at = now();
        $query = PolicyRecord::where('chapter_id', $chapterId)
            ->where('policy_code', $policyCode)
            ->orderByDesc('policy_version')
            ->orderBy('id');
        /** @var Collection<int, PolicyRecord> $policies */
        $policies = ($lockForUpdate ? $query->lockForUpdate() : $query->sharedLock())->get();

        $effective = $policies->first(
            fn (PolicyRecord $row) => ChapterAuthority::policyState($row, $owner, $schema, $subjectId, $at) === 'effective'
        );
        if ($effective !== null) {
            return $effective;
        }

        $states = $policies->map(
            fn (PolicyRecord $row) => ChapterAuthority::policyState($row, $owner, $schema, $subjectId, $at)
        );
        $state = 'missing';
        foreach (['not_effective', 'expired', 'unapproved'] as $candidateState) {
            if ($states->containsStrict($candidateState)) {
                $state = $candidateState;
                break;
            }
        }
        $blocker = [
            'setting_key' => $policyCode,
            'subject_id' => $subjectId,
            'state' => $state,
            'approval_owner' => $owner,
            'message' => 'Current approved setup is required for this action.',
        ];

        throw self::setupBlocked([$blocker], asConflict: $asConflict);
    }

    public static function replayResponse(ActionReceipt $receipt, string $fingerprint): JsonResponse
    {
        if (! hash_equals($receipt->fingerprint, $fingerprint)) {
            throw self::conflict('action_key_conflict', 'Use a new action key for changed input.');
        }

        return response()->json($receipt->result, $receipt->status, ['X-Action-Replayed' => 'true']);
    }

    /** @return array{user_id: string, display_name: string} */
    public static function actorSummary(User $user): array
    {
        return [
            'user_id' => $user->id,
            'display_name' => trim((string) ($user->name ?: $user->public_id ?: $user->email ?: 'Officer')),
        ];
    }

    /** @return array<string, mixed> */
    public static function buyerSnapshotForSo(SalesOrder $so): array
    {
        if (is_array($so->buyer_snapshot) && isset($so->buyer_snapshot['buyer_id'])) {
            return $so->buyer_snapshot;
        }
        /** @var Buyer $buyer */
        $buyer = $so->buyer()->sharedLock()->firstOrFail();

        return [
            'buyer_id' => $buyer->id,
            'buyer_material_version' => (int) ($buyer->material_version ?? 1),
            'buyer_type' => (string) ($buyer->buyer_type ?? 'external'),
            'display_name' => (string) $buyer->name,
            'organization_name' => $buyer->organization_name,
            'contact_person' => $buyer->contact_person,
            'phone' => $buyer->phone,
            'email' => $buyer->email,
            'address' => $buyer->address,
            'member_reference' => $buyer->member_reference,
            'login_account_supported' => false,
        ];
    }

    public static function soReference(SalesOrder $so): string
    {
        return (string) ($so->so_reference ?: $so->so_number);
    }

    public static function instant(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $dt = $value instanceof CarbonInterface
            ? CarbonImmutable::instance($value)->utc()
            : CarbonImmutable::parse((string) $value, 'UTC')->utc();

        return $dt->format('Y-m-d\TH:i:s.u\Z');
    }
}
