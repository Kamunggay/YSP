<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\CustomerRelease;
use App\Services\Stage3\Stage3Support;

final class CustomerReleaseResource
{
    /** @return array<string, mixed> */
    public static function format(CustomerRelease $release): array
    {
        return [
            'id' => $release->id,
            'chapter_id' => $release->chapter_id,
            'so_id' => $release->so_id,
            'so_reference' => $release->so_reference,
            'dr_reference' => $release->dr_reference,
            'version' => (int) $release->version,
            'material_version' => (int) $release->material_version,
            'status' => $release->status,
            'handover_fence' => $release->handover_fence,
            'buyer_snapshot' => $release->buyer_snapshot,
            'material' => $release->material,
            'snapshot' => $release->snapshot,
            'handed_over_at' => Stage3Support::instant($release->handed_over_at),
            'acknowledged_at' => Stage3Support::instant($release->acknowledged_at),
            'acknowledgment' => $release->acknowledgment,
            'line_coverages' => $release->line_coverages ?? [],
            'total_merchandise_value_php' => (string) $release->total_merchandise_value_php,
            'total_consumed_coverage_php' => (string) $release->total_consumed_coverage_php,
            'posting' => $release->posting,
            'reconciliation' => $release->reconciliation,
            'canceled_by' => $release->canceled_by,
            'canceled_at' => Stage3Support::instant($release->canceled_at),
            'cancellation_reason' => $release->cancellation_reason,
            'notes' => $release->notes,
            'created_by' => $release->created_by,
            'created_at' => Stage3Support::instant($release->created_at),
            'updated_at' => Stage3Support::instant($release->updated_at),
            'setup_blockers' => $release->setup_blockers ?? [],
        ];
    }
}
