<?php

namespace App\Services\Stage4;

use App\Models\FinancialResolution;
use App\Models\FinancialResolutionObligation;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Models\Repf;
use App\Models\RepfLine;
use App\Models\SalesOrder;
use App\Services\Notifications\DomainNotificationOutboxService;
use App\Services\Sales\SalesFinancePolicyResolver;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

final class SupplierObligationClosureCoordinator
{
    public const OPEN_REPF = ['draft', 'pending_budget_review', 'held', 'returned_for_revision', 'approved', 'partially_ordered'];

    public const OPEN_PO = ['draft', 'pending_approval', 'returned_for_revision', 'issued', 'partially_received'];

    public function __construct(private readonly DomainNotificationOutboxService $outbox) {}

    /** The caller holds the Sales Order root lock throughout. */
    public function lockObligations(SalesOrder $so): Collection
    {
        return $so->financialResolutionObligations()->where('chapter_id', $so->chapter_id)
            ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
    }

    public function lockFinancialResolutions(SalesOrder $so, Collection $obligations): Collection
    {
        return FinancialResolution::where('chapter_id', $so->chapter_id)
            ->whereIn('obligation_id', $obligations->keys())->orderBy('id')->lockForUpdate()->get();
    }

    public function lockCommitments(string $chapter, Collection $obligations, Collection $followups, ?string $receiptPo): array
    {
        $sources = [];
        foreach ($obligations->where('kind', 'funded_so_cancellation') as $obligation) {
            $sourceRepfs = RepfLine::where('so_id', $obligation->so_id)->when($obligation->so_line_id,
                fn ($query, $id) => $query->where('so_line_id', $id))->pluck('repf_id')->push($obligation->repf_id)->filter()->unique();
            $sourcePos = PurchaseOrderLine::where('so_id', $obligation->so_id)->when($obligation->so_line_id,
                fn ($query, $id) => $query->where('so_line_id', $id))->pluck('po_id')->push($obligation->po_id)->filter()->unique();
            $sources[$obligation->id] = [$sourceRepfs, $sourcePos];
        }

        $poIds = $followups->pluck('po_id')->merge(collect($sources)->pluck(1)->collapse())->push($receiptPo)->filter()->unique();
        $repfIds = $followups->pluck('repf_id')->merge(collect($sources)->pluck(0)->collapse())->merge(PurchaseOrder::where('chapter_id', $chapter)
            ->whereIn('id', $poIds)->pluck('repf_id'))->filter()->unique();
        $repfs = Repf::where('chapter_id', $chapter)->whereIn('id', $repfIds)
            ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $pos = PurchaseOrder::where('chapter_id', $chapter)
            ->where(fn ($query) => $query->whereIn('id', $poIds)->orWhereIn('repf_id', $repfIds))
            ->orderBy('id')->lockForUpdate()->get()->keyBy('id');

        return ['repfs' => $repfs, 'purchaseOrders' => $pos, 'sources' => $sources];
    }

    public function recalculate(SalesOrder $so, Collection $obligations,
        Collection $financialResolutions, Collection $followups, array $commitments, string $actor, CarbonInterface $now): void
    {
        $executed = $financialResolutions->where('status', 'executed')->groupBy('obligation_id');
        $settled = $obligations->filter(function (FinancialResolutionObligation $obligation) use ($executed): bool {
            $resolutions = $executed->get($obligation->id, collect());
            $total = $resolutions->reduce(
                fn (BigDecimal $total, FinancialResolution $resolution) => $total->plus($resolution->amount_php),
                BigDecimal::zero(),
            );

            return $resolutions->isNotEmpty() && $total->compareTo($obligation->amount_php) >= 0;
        });
        $positiveFundedObligations = $obligations->where('kind', 'funded_so_cancellation')
            ->filter(fn (FinancialResolutionObligation $obligation) => BigDecimal::of($obligation->amount_php)->isPositive());
        $fundedSettlementExecuted = $positiveFundedObligations->isNotEmpty()
            && $positiveFundedObligations->every(fn (FinancialResolutionObligation $obligation) => $settled->has($obligation->id));
        $ready = $obligations->where('status', 'pending_stage4_resolution')
            ->filter(function (FinancialResolutionObligation $obligation) use ($settled, $fundedSettlementExecuted, $followups, $commitments): bool {
                $procurementOnly = $obligation->kind === 'funded_so_cancellation'
                    && ($obligation->repf_id !== null || $obligation->po_id !== null)
                    && BigDecimal::of($obligation->amount_php)->isZero() && $obligation->or_ids === [];

                return ($settled->has($obligation->id) || ($procurementOnly && $fundedSettlementExecuted))
                    && $this->supplierLegComplete($obligation, $followups, $commitments);
            });
        if ($ready->isEmpty()) {
            return;
        }

        foreach ($ready as $obligation) {
            $obligation->update([
                'status' => 'resolved', 'blocks_so_closure' => false,
                'resolved_at' => $now, 'resolved_by' => $actor,
            ]);
        }
        $blocked = $obligations->contains('blocks_so_closure', true);
        $so->update([
            'financial_resolution_status' => $blocked ? 'pending_stage4_resolution' : 'none',
            'blocks_so_closure' => $blocked, 'version' => $so->version + 1, 'updated_at' => $now,
        ]);
        $so->unsetRelation('financialResolutionObligations');
        SalesFinancePolicyResolver::recordSoVersion($so, 'financial_obligation_resolved', $actor, CarbonImmutable::instance($now));
        $this->outbox->recordIntent('stage3.sales-order.changed.v1', $so->chapter_id, $so->id,
            (int) $so->version, (int) $so->material_version, committedAt: $now);
    }

    private function supplierLegComplete(FinancialResolutionObligation $obligation, Collection $followups, array $commitments): bool
    {
        $followups = $followups->where('obligation_id', $obligation->id);
        if ($followups->contains('status', '!=', 'resolved')) {
            return false;
        }

        ['repfs' => $repfs, 'purchaseOrders' => $pos, 'sources' => $sources] = $commitments;
        if (! isset($sources[$obligation->id])) {
            return true;
        }

        [$sourceRepfs, $sourcePos] = $sources[$obligation->id];
        $openRepf = $repfs->only($sourceRepfs->all())->whereIn('status', self::OPEN_REPF)
            ->contains(fn (Repf $repf) => ! $followups->contains(fn ($followup) => $followup->repf_id === $repf->id && $followup->po_id === null));
        $openPo = $pos->whereIn('status', self::OPEN_PO)->contains(fn (PurchaseOrder $po) => ($sourcePos->contains($po->id) || $sourceRepfs->contains($po->repf_id))
            && ! $followups->contains('po_id', $po->id));

        return ! $openRepf && ! $openPo;
    }
}
