<?php

namespace App\Services\Stage4;

use App\Exceptions\ContractException;
use App\Models\Adj;
use App\Models\EvidenceBinding;
use App\Models\EvidenceRecord;
use App\Models\FinancialResolutionObligation;
use App\Models\InventoryLot;
use App\Models\PurchaseOrder;
use App\Models\ReceivingReport;
use App\Models\Repf;
use App\Models\SupplierFollowup;
use App\Services\Delivery\BoothSupport;
use App\Services\Evidence\Participants\CheckEvidenceBindingParticipant;
use App\Services\Shared\BcMath;
use App\Services\Shared\CanonicalJson;
use Carbon\CarbonInterface;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;

final class CheckAndLinkSupplierCommitment
{
    public function __construct(private readonly CheckEvidenceBindingParticipant $evidence) {}

    public function validateSources(?Adj $adj, ?FinancialResolutionObligation $obligation, ?Repf $repf, ?PurchaseOrder $po, ?InventoryLot $lot): void
    {
        if ($repf !== null && $po !== null && $po->repf_id !== $repf->id) {
            throw BoothSupport::conflict('target_locked', 'The purchase order does not belong to the linked RepF.');
        }
        if ($adj !== null) {
            if ($adj->status !== 'posted_pending_followup' || $adj->posted_at === null
                || $lot?->condition !== 'QUARANTINE' || $lot->source_id !== $adj->id
                || ! str_starts_with((string) $lot->source_type, 'ADJ') || ! BcMath::isPositive($lot->quantity_on_hand)) {
                throw BoothSupport::conflict('target_locked', 'The ADJ does not have the linked open quarantine lot.');
            }

            return;
        }

        if ($obligation?->kind !== 'funded_so_cancellation' || $obligation->status !== 'pending_stage4_resolution'
            || ($repf !== null && $repf->id !== $obligation->repf_id)
            || ($po !== null && $po->id !== $obligation->po_id)
            || (! in_array($repf?->status, SupplierObligationClosureCoordinator::OPEN_REPF, true) && ! in_array($po?->status, SupplierObligationClosureCoordinator::OPEN_PO, true))) {
            throw BoothSupport::conflict('target_locked', 'The obligation does not have the linked open procurement commitment.');
        }
    }

    public function resolve(SupplierFollowup $followup, ?FinancialResolutionObligation $obligation, array $input,
        Collection $repfs, Collection $pos, ?ReceivingReport $rm, ?InventoryLot $lot, string $actor, CarbonInterface $now): array
    {
        $repf = $repfs->get($followup->repf_id);
        $po = $pos->get($followup->po_id);
        $repfPos = $repf === null ? collect() : $pos->where('repf_id', $repf->id);
        $noOpenInbound = $po !== null
            ? ! in_array($po->status, SupplierObligationClosureCoordinator::OPEN_PO, true)
            : $repf !== null && ! in_array($repf->status, SupplierObligationClosureCoordinator::OPEN_REPF, true)
                && $repfPos->whereIn('status', SupplierObligationClosureCoordinator::OPEN_PO)->isEmpty();

        $rmPo = $pos->get($rm?->source_id);
        $accepted = collect();
        if ($rm?->source_kind === 'po' && $rm->status === 'posted' && $rmPo !== null
            && ($po === null || $po->id === $rmPo->id)
            && ($repf === null || $repf->id === $rmPo->repf_id)) {
            $accepted = $rm->lines()->where('accepted_quantity', '>', 0)
                ->when($lot, fn ($query) => $query->where('variant_id', $lot->variant_id))
                ->reorder('id')->sharedLock()->get();
            if ($obligation !== null) {
                $demandLineIds = $rmPo->lines()->whereIn('id', $accepted->pluck('source_line_id'))
                    ->where('so_id', $obligation->so_id)
                    ->when($obligation->so_line_id, fn ($query, $id) => $query->where('so_line_id', $id))
                    ->sharedLock()->pluck('id');
                $accepted = $accepted->whereIn('source_line_id', $demandLineIds);
            }
        }
        $noRm = $input['rm_id'] === null;
        $verified = match ($input['disposition']) {
            'po_canceled' => $noRm && ($po !== null ? $po->status === 'canceled'
                : $repf?->status === 'canceled' && $repfPos->where('status', '!=', 'canceled')->isEmpty()),
            'po_closed_short' => $noRm && ($po?->status === 'closed_short'
                || ($po?->status === 'receiving_complete' && $this->receivedAffectedLines($po, $obligation, $lot))),
            'supplier_replacement_received' => $accepted->isNotEmpty(),
            'reallocated_to_chapter_stock' => $noRm ? $noOpenInbound
                : $accepted->isNotEmpty() && $obligation !== null
                    && $rm->posted_at > $obligation->created_at
                    && $this->retainedChapterStock($rm, $rmPo, $accepted, $obligation),
            'supplier_credit_received', 'approved_write_off' => $noRm && ($noOpenInbound || $lot !== null),
        };
        if (! $verified || ($followup->kind === 'defective_return_claim' && $lot === null)) {
            throw BoothSupport::conflict('supplier_followup_pending', 'Live procurement records do not confirm the disposition.');
        }

        $material = ['followup_id' => $followup->id] + $followup->only(['kind', ...SupplierFollowup::LINKS])
            + Arr::only($input, ['disposition', 'rm_id', 'reason']);
        $purpose = 'supplier_followup_evidence';
        $required = $input['supplier_followup_evidence'];
        $record = EvidenceRecord::where('chapter_id', $followup->chapter_id)->whereKey($required['evidence_id'])->lockForUpdate()->first();
        if ($record?->purpose === $purpose && $record->record_id === $followup->id && $record->technical_state !== 'ready') {
            throw BoothSupport::conflict('evidence_invalid', 'Signed supplier evidence is not ready.');
        }
        try {
            $binding = $this->evidence->verifyCurrentBytes($followup->chapter_id, $required, $purpose,
                fn (EvidenceRecord $record) => $record->record_id === $followup->id);
        } catch (ContractException $exception) {
            throw $exception->statusCode === 409
                ? BoothSupport::conflict($exception->errorCode, $exception->getMessage())
                : $exception;
        }
        if (EvidenceBinding::where('chapter_id', $followup->chapter_id)->where('evidence_id', $binding['evidence_id'])
            ->whereIn('blob_id', array_column($binding['attachments'], 'attachment_id'))->sharedLock()->exists()) {
            throw BoothSupport::conflict('evidence_mismatch', 'This evidence version is already bound.');
        }

        EvidenceBinding::create([
            'chapter_id' => $followup->chapter_id, 'source_type' => $purpose, 'source_id' => $followup->id,
            'evidence_id' => $binding['evidence_id'], 'blob_id' => $binding['attachments'][0]['attachment_id'],
            'recipient_name' => '', 'item_fingerprint' => CanonicalJson::sha256($material),
            'status' => 'active', 'created_at' => $now,
        ]);

        return [
            'material' => $material, 'supplier_followup_evidence' => $binding,
            'resolved_by' => $actor, 'resolved_at' => $now->toISOString(),
        ];
    }

    private function receivedAffectedLines(PurchaseOrder $po, ?FinancialResolutionObligation $obligation, ?InventoryLot $lot): bool
    {
        $lines = $po->lines()
            ->when($obligation, fn ($query) => $query->where('so_id', $obligation->so_id))
            ->when($obligation?->so_line_id, fn ($query, $id) => $query->where('so_line_id', $id))
            ->when($lot, fn ($query) => $query->where('variant_id', $lot->variant_id))
            ->sharedLock()->pluck('outstanding_quantity');

        return $lines->isNotEmpty() && $lines->every(fn ($quantity) => BcMath::isZero($quantity));
    }

    private function retainedChapterStock(ReceivingReport $rm, PurchaseOrder $po, Collection $accepted, FinancialResolutionObligation $obligation): bool
    {
        $canceledLines = $po->lines()->whereIn('id', $accepted->pluck('source_line_id'))
            ->where('so_id', $obligation->so_id)->where('linked_demand_canceled', true)
            ->when($obligation->so_line_id, fn ($query, $id) => $query->where('so_line_id', $id))
            ->sharedLock()->pluck('id');

        return InventoryLot::where('chapter_id', $rm->chapter_id)->where('source_type', 'po_rm')
            ->where('source_id', $rm->id)->whereIn('rm_line_id', $accepted->whereIn('source_line_id', $canceledLines)->pluck('id'))
            ->where('custody', 'STOCKROOM')->where('condition', 'USABLE')->where('quantity_on_hand', '>', 0)
            ->orderBy('id')->lockForUpdate()->first(['id']) !== null;
    }
}
