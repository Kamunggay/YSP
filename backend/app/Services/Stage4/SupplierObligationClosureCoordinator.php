<?php

namespace App\Services\Stage4;

use App\Models\FinancialResolutionObligation;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Models\Repf;
use App\Models\RepfLine;
use App\Models\SalesOrder;
use App\Services\Notifications\DomainNotificationOutboxService;
use App\Services\Sales\SalesFinancePolicyResolver;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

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
        return Schema::hasTable('financial_resolutions')
            ? DB::table('financial_resolutions')->where('chapter_id', $so->chapter_id)
                ->whereIn('obligation_id', $obligations->keys())->orderBy('id')->lockForUpdate()->get()
            : collect();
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
        $settled = $financialResolutions->where('status', 'executed')->pluck('obligation_id');
        $ready = $obligations->where('status', 'pending_stage4_resolution')->whereIn('id', $settled)
            ->filter(fn ($obligation) => $this->supplierLegComplete($obligation, $followups, $commitments));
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
        if ($followups->where('obligation_id', $obligation->id)->contains('status', '!=', 'resolved')) {
            return false;
        }

        ['repfs' => $repfs, 'purchaseOrders' => $pos, 'sources' => $sources] = $commitments;
        if (! isset($sources[$obligation->id])) {
            return true;
        }

        [$sourceRepfs, $sourcePos] = $sources[$obligation->id];
        $resolved = $followups->where('status', 'resolved');
        $openRepf = $repfs->only($sourceRepfs->all())->whereIn('status', self::OPEN_REPF)
            ->contains(fn (Repf $repf) => ! $resolved->contains(fn ($followup) => $followup->repf_id === $repf->id && $followup->po_id === null));
        $openPo = $pos->whereIn('status', self::OPEN_PO)->contains(fn (PurchaseOrder $po) => ($sourcePos->contains($po->id) || $sourceRepfs->contains($po->repf_id))
            && ! $resolved->contains('po_id', $po->id));

        return ! $openRepf && ! $openPo;
    }
}
