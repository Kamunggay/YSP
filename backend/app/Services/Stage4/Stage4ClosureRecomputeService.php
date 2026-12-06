<?php

declare(strict_types=1);

namespace App\Services\Stage4;

use App\Models\Adj;
use App\Models\FinancialResolution;
use App\Models\FinancialResolutionObligation;
use App\Models\SalesOrder;
use App\Services\Notifications\DomainNotificationOutboxService;
use Brick\Math\BigDecimal;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Transaction-local Stage 4 closure recomputation shared by Efren's ADJ / FinancialResolution
 * mutations and Leader 4's SupplierFollowup resolution seam.
 */
final class Stage4ClosureRecomputeService
{
    public function __construct(
        private readonly DomainNotificationOutboxService $outbox,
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

        if (Schema::hasTable('supplier_followups')) {
            $rows = DB::table('supplier_followups')
                ->where('chapter_id', $adj->chapter_id)
                ->where('adj_id', $adj->id)
                ->orderBy('id')
                ->sharedLock()
                ->get(['id', 'status']);

            if ($rows->isNotEmpty()) {
                $normalized['supplier_pending'] = $rows->contains(
                    fn (object $row): bool => (string) ($row->status ?? '') !== 'resolved',
                );
            }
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

    /**
     * Recompute a Stage 3->4 FinancialResolutionObligation and its parent SalesOrder closure flag.
     */
    public function recomputeObligation(
        FinancialResolutionObligation $obligation,
        ?CarbonInterface $committedAt = null,
    ): FinancialResolutionObligation {
        if (DB::transactionLevel() < 1) {
            throw new RuntimeException('Stage4ClosureRecomputeService requires an active outer transaction.');
        }

        $obligation = FinancialResolutionObligation::where('chapter_id', $obligation->chapter_id)
            ->whereKey($obligation->id)
            ->lockForUpdate()
            ->firstOrFail();

        $so = SalesOrder::where('chapter_id', $obligation->chapter_id)
            ->whereKey($obligation->so_id)
            ->lockForUpdate()
            ->first();

        $executedTotal = BigDecimal::of('0.00');
        $executedResolutions = FinancialResolution::where('chapter_id', $obligation->chapter_id)
            ->where('obligation_id', $obligation->id)
            ->where('status', 'executed')
            ->orderBy('id')
            ->sharedLock()
            ->get(['id', 'amount_php']);
        foreach ($executedResolutions as $res) {
            $executedTotal = $executedTotal->plus(Stage4Value::php($res->amount_php));
        }
        $moneyExecuted = $executedResolutions->isNotEmpty()
            && $executedTotal->compareTo(Stage4Value::php($obligation->amount_php)) >= 0;

        $supplierGatePassed = $this->obligationSupplierGatePassed($obligation);
        $resolved = $moneyExecuted && $supplierGatePassed;

        $obligation->status = $resolved ? 'resolved' : 'pending_stage4_resolution';
        $obligation->blocks_so_closure = ! $resolved;
        $obligation->save();

        if ($so !== null) {
            $hasOpenObligations = FinancialResolutionObligation::where('chapter_id', $so->chapter_id)
                ->where('so_id', $so->id)
                ->where(function ($q): void {
                    $q->where('blocks_so_closure', true)->orWhere('status', '!=', 'resolved');
                })
                ->sharedLock()
                ->exists();

            $targetBlocked = $hasOpenObligations;
            $targetStatus = $hasOpenObligations ? 'pending_stage4_resolution' : 'resolved';
            if ((bool) $so->blocks_so_closure !== $targetBlocked
                || (string) ($so->financial_resolution_status ?? '') !== $targetStatus) {
                $so->blocks_so_closure = $targetBlocked;
                $so->financial_resolution_status = $targetStatus;
                $so->version = (int) $so->version + 1;
                $so->save();

                $this->outbox->recordIntent(
                    'stage3.sales-order.changed.v1',
                    $so->chapter_id,
                    $so->id,
                    (int) $so->version,
                    (int) $so->material_version,
                    committedAt: $committedAt,
                );
            }
        }

        return $obligation;
    }

    private function obligationSupplierGatePassed(FinancialResolutionObligation $obligation): bool
    {
        $hasFollowupTable = Schema::hasTable('supplier_followups');
        $followups = $hasFollowupTable
            ? DB::table('supplier_followups')
                ->where('chapter_id', $obligation->chapter_id)
                ->where('obligation_id', $obligation->id)
                ->orderBy('id')
                ->sharedLock()
                ->get(['id', 'status', 'repf_id', 'po_id'])
            : collect();

        if ($followups->contains(fn (object $f): bool => (string) ($f->status ?? '') !== 'resolved')) {
            return false;
        }

        $openRepfIds = $this->openLinkedRepfIds($obligation->chapter_id, $obligation->so_id);
        $openPoIds = $this->openLinkedPoIds($obligation->chapter_id, $obligation->so_id);

        if ($obligation->kind !== 'funded_so_cancellation') {
            return $openRepfIds === [] && $openPoIds === [];
        }

        $requiredRepfIds = array_values(array_unique(array_filter([
            $obligation->repf_id,
            ...$openRepfIds,
        ])));
        $requiredPoIds = array_values(array_unique(array_filter([
            $obligation->po_id,
            ...$openPoIds,
        ])));

        if ($requiredRepfIds === [] && $requiredPoIds === []) {
            return true;
        }

        if (! $hasFollowupTable || $followups->isEmpty()) {
            return false;
        }

        $resolvedRepfIds = $followups
            ->where('status', 'resolved')
            ->pluck('repf_id')
            ->filter()
            ->all();
        foreach ($requiredRepfIds as $repfId) {
            if (! in_array($repfId, $resolvedRepfIds, true)) {
                return false;
            }
        }

        $resolvedPoIds = $followups
            ->where('status', 'resolved')
            ->pluck('po_id')
            ->filter()
            ->all();
        foreach ($requiredPoIds as $poId) {
            if (! in_array($poId, $resolvedPoIds, true)) {
                return false;
            }
        }

        return true;
    }

    /** @return list<string> */
    private function openLinkedRepfIds(string $chapterId, string $soId): array
    {
        if (! Schema::hasTable('repf_lines') || ! Schema::hasColumn('repf_lines', 'so_id')) {
            return [];
        }

        return DB::table('repf_lines as rl')
            ->join('repfs as r', 'r.id', '=', 'rl.repf_id')
            ->where('r.chapter_id', $chapterId)
            ->where('rl.so_id', $soId)
            ->whereNotIn('r.status', ['canceled', 'rejected', 'ordered', 'closed'])
            ->orderBy('r.id')
            ->sharedLock()
            ->pluck('r.id')
            ->unique()
            ->values()
            ->all();
    }

    /** @return list<string> */
    private function openLinkedPoIds(string $chapterId, string $soId): array
    {
        if (! Schema::hasTable('purchase_order_lines')
            || ! Schema::hasTable('repf_lines')
            || ! Schema::hasColumn('repf_lines', 'so_id')) {
            return [];
        }

        return DB::table('purchase_order_lines as pol')
            ->join('purchase_orders as po', 'po.id', '=', 'pol.po_id')
            ->join('repf_lines as rl', 'rl.id', '=', 'pol.repf_line_id')
            ->where('po.chapter_id', $chapterId)
            ->where('rl.so_id', $soId)
            ->whereNotIn('po.status', ['canceled', 'rejected', 'closed', 'closed_short', 'completed', 'receiving_complete'])
            ->orderBy('po.id')
            ->sharedLock()
            ->pluck('po.id')
            ->unique()
            ->values()
            ->all();
    }
}
