<?php

declare(strict_types=1);

namespace App\Services\Stage4;

use App\Models\Adj;
use App\Models\SalesOrder;
use App\Models\SupplierFollowup;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Transaction-local Stage 4 closure recomputation shared by Efren's ADJ / FinancialResolution
 * mutations and Leader 4's SupplierFollowup resolution seam.
 */
final class Stage4ClosureRecomputeService
{
    public function __construct(
        private readonly SupplierObligationClosureCoordinator $obligations,
    ) {}

    public function recomputeAdj(Adj $adj): Adj
    {
        if (DB::transactionLevel() < 1) {
            throw new RuntimeException('Stage4ClosureRecomputeService requires an active outer transaction.');
        }

        $followups = is_array($adj->followups_json) ? $adj->followups_json : [];
        $normalized = [
            'replacement_pending' => (bool) ($followups['replacement_pending'] ?? false),
            'quarantine_pending' => (bool) ($followups['quarantine_pending'] ?? false),
            'financial_pending' => (bool) ($followups['financial_pending'] ?? false),
            'supplier_pending' => (bool) ($followups['supplier_pending'] ?? false),
        ];

        $rows = SupplierFollowup::where('chapter_id', $adj->chapter_id)
            ->where('adj_id', $adj->id)->orderBy('id')->sharedLock()->get(['id', 'status']);
        if ($rows->isNotEmpty()) {
            $normalized['supplier_pending'] = $rows->contains('status', '!=', 'resolved');
        }

        $adj->followups_json = $normalized;
        if (in_array($adj->status, ['posted_pending_followup', 'resolved'], true)) {
            $allClear = ! $normalized['replacement_pending']
                && ! $normalized['quarantine_pending']
                && ! $normalized['financial_pending']
                && ! $normalized['supplier_pending'];
            $adj->status = $allClear ? 'resolved' : 'posted_pending_followup';
        }
        $adj->save();

        return $adj;
    }

    public function recomputeObligations(SalesOrder $so, string $actor, CarbonInterface $now): void
    {
        $obligations = $this->obligations->lockObligations($so);
        $resolutions = $this->obligations->lockFinancialResolutions($so, $obligations);
        $followups = SupplierFollowup::where('chapter_id', $so->chapter_id)
            ->whereIn('obligation_id', $obligations->keys())->orderBy('id')->lockForUpdate()->get();
        $commitments = $this->obligations->lockCommitments($so->chapter_id, $obligations, $followups, null);
        $this->obligations->recalculate($so, $obligations, $resolutions, $followups, $commitments, $actor, $now);
    }
}
