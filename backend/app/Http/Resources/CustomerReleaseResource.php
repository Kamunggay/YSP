<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\CustomerRelease;
use App\Models\CustomerReleaseHistory;
use App\Models\CustomerReleaseMovement;
use App\Models\CustomerReleaseReconciliation;
use App\Services\Shared\BcMath;

final class CustomerReleaseResource
{
    /** @return array<string, mixed> */
    public static function serialize(CustomerRelease $release): array
    {
        return [
            'id' => $release->id,
            'chapter_id' => $release->chapter_id,
            'so_id' => $release->so_id,
            'so_reference' => $release->so_reference,
            'dr_reference' => $release->dr_reference,
            'version' => (int) $release->version,
            'material_version' => (int) $release->material_version,
            'status' => (string) $release->status,
            'handover_fence' => (string) $release->handover_fence,
            'buyer_snapshot' => $release->buyer_snapshot,
            'material' => $release->material_json,
            'snapshot' => $release->snapshot_json,
            'handed_over_at' => $release->handed_over_at ? RepfResource::instant($release->handed_over_at) : null,
            'acknowledged_at' => $release->acknowledged_at ? RepfResource::instant($release->acknowledged_at) : null,
            'acknowledgment' => $release->status === 'canceled' ? null : $release->acknowledgment_json,
            'line_coverages' => $release->line_coverages_json ?? [],
            'total_merchandise_value_php' => BcMath::format((string) $release->total_merchandise_value_php, 2),
            'total_consumed_coverage_php' => BcMath::format((string) $release->total_consumed_coverage_php, 2),
            'posting' => $release->posting_json,
            'reconciliation' => $release->reconciliation_json,
            'canceled_by' => $release->canceled_by_json,
            'canceled_at' => $release->canceled_at ? RepfResource::instant($release->canceled_at) : null,
            'cancellation_reason' => $release->cancellation_reason,
            'notes' => $release->notes,
            'created_by' => $release->created_by_json,
            'created_at' => RepfResource::instant($release->created_at),
            'updated_at' => RepfResource::instant($release->updated_at),
            'setup_blockers' => $release->setup_blockers_json ?? [],
        ];
    }

    /** @return array<string, mixed> */
    public static function historyArray(CustomerReleaseHistory $entry): array
    {
        return [
            'id' => $entry->id,
            'version' => (int) $entry->version,
            'material_version' => (int) $entry->material_version,
            'action' => (string) $entry->action,
            'from_status' => $entry->from_status,
            'to_status' => (string) $entry->to_status,
            'actor' => $entry->actor_json,
            'reason' => $entry->reason,
            'dr_reference' => $entry->dr_reference,
            'occurred_at' => RepfResource::instant($entry->occurred_at),
        ];
    }

    /** @return array<string, mixed> */
    public static function movementArray(CustomerReleaseMovement $mov): array
    {
        $scale = (int) ($mov->intervals_json[0]['quantity_scale'] ?? 0);

        return [
            'id' => $mov->id,
            'chapter_id' => $mov->chapter_id,
            'release_id' => $mov->release_id,
            'dr_reference' => $mov->dr_reference,
            'release_material_version' => (int) $mov->release_material_version,
            'so_id' => $mov->so_id,
            'so_line_id' => $mov->so_line_id,
            'reservation_id' => $mov->reservation_id,
            'kind' => 'customer_release',
            'direction' => 'out',
            'variant_id' => $mov->variant_id,
            'unit_id' => $mov->unit_id,
            'location_id' => $mov->location_id,
            'intervals' => array_map(static fn (array $int): array => [
                'lot_id' => $int['lot_id'],
                'basis_segment_id' => $int['basis_segment_id'],
                'offset_quantity' => (string) $int['offset_quantity'],
                'quantity' => (string) $int['quantity'],
            ], $mov->intervals_json ?? []),
            'quantity' => BcMath::format((string) $mov->quantity, $scale),
            'handed_over_at' => RepfResource::instant($mov->handed_over_at),
            'posted_at' => RepfResource::instant($mov->posted_at),
            'posted_by' => $mov->posted_by_json,
        ];
    }

    /** @return array<string, mixed> */
    public static function reconciliationArray(CustomerReleaseReconciliation $rec): array
    {
        return [
            'reconciliation_id' => $rec->id,
            'release_id' => $rec->release_id,
            'observed_by' => $rec->observed_by_json,
            'observed_at' => RepfResource::instant($rec->observed_at),
            'finding' => (string) $rec->finding,
            'reason' => $rec->reason,
            'evidence' => $rec->evidence_json,
            'accepted_post_operation_id' => $rec->accepted_post_operation_id,
            'retry_permitted' => (bool) $rec->retry_permitted,
            'inventory_delta' => 'none',
        ];
    }
}
