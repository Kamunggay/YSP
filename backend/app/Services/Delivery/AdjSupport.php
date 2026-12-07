<?php

declare(strict_types=1);

namespace App\Services\Delivery;

use App\Models\Adj;
use App\Models\AdjHistory;
use App\Models\Booth;
use App\Models\User;
use App\Services\Authority\ChapterAuthority;
use App\Services\Inventory\AdjAndFinanceHistoryReadService;
use App\Services\Stage4\Stage4Value;
use Carbon\CarbonInterface;
use Illuminate\Support\Str;

final class AdjSupport
{
    public const ACTIONS = [
        'createAdj' => 'adjs.manage',
        'replaceAdj' => 'adjs.manage',
        'submitAdj' => 'adjs.manage',
        'recordAdjRecount' => 'adjs.recount',
        'approveAdj' => 'adjs.approve',
        'returnAdjForRevision' => 'adjs.approve',
        'rejectAdj' => 'adjs.approve',
        'reviseAdj' => 'adjs.manage',
        'cancelAdj' => 'adjs.manage',
        'postAdj' => 'adjs.post',
        'recordAdjInspection' => 'adjs.inspect',
        'prepareAdjReplacementHandover' => 'adjs.handover',
        'matchAdjReplacementAcknowledgment' => 'adjs.handover',
        'postAdjReplacementHandover' => 'adjs.handover',
        'recordAdjQuarantineDisposition' => 'adjs.dispose_quarantine',
    ];

    public const VARIANCE_KINDS = ['booth_count_variance', 'booth_damage'];

    public const ALL_VARIANCE_KINDS = ['booth_count_variance', 'booth_damage', 'stockroom_count_variance'];

    public const CLAIM_KINDS = [
        'claim_return_refund',
        'claim_even_exchange',
        'claim_defective_replacement',
        'claim_unequal_exchange',
    ];

    /** @return list<string> */
    public static function excludedVarianceActors(Adj $adj, ?Booth $booth): array
    {
        $isBoothVariance = in_array($adj->adj_kind, self::VARIANCE_KINDS, true);

        return array_values(array_unique(array_filter(array_merge(
            [$adj->prepared_by],
            $adj->affected_custodian_user_ids_json ?? [],
            $isBoothVariance && $booth ? BoothSupport::historicalBoothActorIds($booth) : [],
        ))));
    }

    /**
     * @param  array<string, mixed>  $adjOperationalPolicy
     * @return array<string, mixed>
     */
    public static function serializeAdj(
        Adj $adj,
        AdjAndFinanceHistoryReadService $historyRead,
        ?ChapterAuthority $authority = null,
        array $adjOperationalPolicy = [],
    ): array {
        $preparer = User::whereKey($adj->prepared_by)->first(['id', 'name']);
        $approvals = $adj->approvals()->orderBy('approved_at')->orderBy('id')->get()->map(function ($app): array {
            $actor = User::whereKey($app->actor_user_id)->first(['id', 'name']);

            return [
                'slot' => $app->slot,
                'actor_user_id' => $app->actor_user_id,
                'actor_display_name' => $actor?->name ?? 'Officer',
                'duty' => $app->duty,
                'material_version' => (int) $app->material_version,
                'approved_at' => BoothSupport::formatUtc($app->approved_at),
                'reason' => $app->reason,
                'alternate_authorization_id' => $app->alternate_authorization_id,
            ];
        })->all();

        $followups = is_array($adj->followups_json) ? $adj->followups_json : [];
        $publicFollowups = [
            'replacement_pending' => (bool) ($followups['replacement_pending'] ?? false),
            'quarantine_pending' => (bool) ($followups['quarantine_pending'] ?? false),
            'financial_pending' => (bool) ($followups['financial_pending'] ?? false),
            'supplier_pending' => (bool) ($followups['supplier_pending'] ?? false),
        ];

        $booth = $authority !== null && $adj->booth_id !== null
            && in_array($adj->adj_kind, self::VARIANCE_KINDS, true)
            && $authority->adjApprovalGrant($adj->id, ChapterAuthority::varianceApprovalDuties($adjOperationalPolicy))
            ? Booth::where('chapter_id', $adj->chapter_id)->find($adj->booth_id)
            : null;
        $adjArray = [
            'id' => $adj->id,
            'adj_kind' => $adj->adj_kind,
            'source' => $adj->source_json,
            'booth_id' => $adj->booth_id,
            'count_id' => $adj->booth_closing_count_id,
            'material_version' => (int) $adj->material_version,
            'prepared_by_id' => $adj->prepared_by,
            'affected_custodian_user_ids' => self::excludedVarianceActors($adj, $booth),
            'recount' => $adj->recount_json,
            'inspection' => $adj->inspection_json,
        ];

        $route = $historyRead->projectApprovalRoute($authority, $adjArray, $approvals, $adjOperationalPolicy);

        $common = [
            'adj_kind' => $adj->adj_kind,
            'reason' => $adj->reason,
            'lines' => array_values($adj->lines_json ?? []),
            'id' => $adj->id,
            'reference_number' => $adj->reference_number,
            'status' => $adj->status,
            'version' => (int) $adj->version,
            'material_version' => (int) $adj->material_version,
            'prepared_by' => [
                'user_id' => $adj->prepared_by,
                'display_name' => $preparer?->name ?? 'Officer',
            ],
            'affected_custodian_user_ids' => array_values($adj->affected_custodian_user_ids_json ?? []),
            'approval_route' => $route,
            'movement_ids' => array_values($adj->movement_ids_json ?? []),
            'followups' => $publicFollowups,
            'posted_at' => BoothSupport::formatUtc($adj->posted_at),
            'updated_at' => BoothSupport::formatUtc($adj->updated_at),
            'latest_reason' => $adj->latest_reason,
            'quarantine_dispositions' => array_values($adj->quarantine_dispositions_json ?? []),
        ];

        if (in_array($adj->adj_kind, self::CLAIM_KINDS, true)) {
            $handover = $adj->replacementHandovers()->orderByDesc('created_at')->orderByDesc('id')->first();
            $serializedHandover = $handover ? [
                'id' => $handover->id,
                'status' => $handover->status,
                'material' => $handover->material_json,
                'snapshot' => $handover->snapshot_json,
                'acknowledgment' => $handover->acknowledgment_json,
                'mode' => $handover->mode,
                'posted_at' => BoothSupport::formatUtc($handover->posted_at),
                'movement_ids' => array_values($handover->movement_ids_json ?? []),
            ] : null;

            return $common + [
                'source' => $adj->source_json,
                'claim_evidence' => $adj->claim_evidence_json,
                'inspection' => $adj->inspection_json,
                'buyer_balance_due_php' => Stage4Value::php($adj->buyer_balance_due_php ?? '0.00'),
                'refundable_php' => Stage4Value::php($adj->refundable_php ?? '0.00'),
                'financial_resolution_id' => $adj->financial_resolution_id,
                'replacement_entitlement' => array_values($adj->replacement_entitlement_json ?? []),
                'replacement_handover' => $serializedHandover,
            ];
        }

        if ($adj->adj_kind === 'stockroom_count_variance') {
            return $common + [
                'source' => $adj->source_json,
                'recount' => $adj->recount_json,
            ];
        }

        return $common + [
            'source' => [
                'booth_id' => (string) ($adj->source_json['booth_id'] ?? $adj->booth_id),
                'booth_closing_count_id' => (string) ($adj->source_json['booth_closing_count_id'] ?? $adj->booth_closing_count_id),
            ],
            'recount' => $adj->recount_json,
        ];
    }

    public static function recordHistory(
        Adj $adj,
        string $operationName,
        string $actorId,
        CarbonInterface $at,
        ?string $reason,
        AdjAndFinanceHistoryReadService $historyRead,
        ?ChapterAuthority $authority = null,
        array $adjOperationalPolicy = [],
        ?array $snapshot = null,
    ): void {
        AdjHistory::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $adj->chapter_id,
            'adj_id' => $adj->id,
            'operation_name' => $operationName,
            'actor_user_id' => $actorId,
            'occurred_at' => $at,
            'reason' => $reason,
            'version' => (int) $adj->version,
            'material_version' => (int) $adj->material_version,
            'status' => $adj->status,
            'snapshot_json' => $snapshot ?? self::serializeAdj($adj, $historyRead, $authority, $adjOperationalPolicy),
        ]);
    }
}
