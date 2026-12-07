<?php

namespace App\Services\Evidence;

use App\Models\Booth;
use App\Models\CustomerRelease;
use App\Models\EvidenceBinding;
use App\Models\EvidenceRecord;
use App\Services\Authority\ChapterAuthority;
use Illuminate\Support\Facades\DB;

final class StageFourEvidenceTarget
{
    public const HANDOVER_PURPOSES = [
        'booth_checkout_acknowledgment',
        'booth_return_acknowledgment',
        'adj_replacement_acknowledgment',
    ];

    private const ACTIVE_BOOTH_STATES = ['checked_out', 'trading', 'closing_in_progress'];

    private const RULES = [
        'booth_checkout_acknowledgment' => ['booth_checkouts', 'booth_checkouts.read', ['booth_checkouts.prepare', 'booth_checkouts.acknowledge'], ['prepared']],
        'booth_return_acknowledgment' => ['booth_returns', 'booth_returns.read', ['booth_returns.evidence_prepare'], ['prepared']],
        'booth_manual_or' => ['booth_manual_or_books', 'booth_manual_or.read', ['booth_manual_or.manage', 'booth_manual_or.reconcile'], ['open', 'missing_slips']],
        'booth_count_sheet' => ['booths', 'booth_counts.read', ['booth_counts.record'], self::ACTIVE_BOOTH_STATES],
        'booth_remittance_proof' => ['booths', 'booth_remittances.read', ['booth_remittances.manage', 'booth_remittances.independent_verify'], self::ACTIVE_BOOTH_STATES],
        'adj_inspection_evidence' => ['adjs', 'adjs.read', ['adjs.inspect'], ['pending_inspection']],
        'adj_variance_count_sheet' => ['adjs', 'adjs.read', ['adjs.recount'], ['pending_recount']],
        'adj_replacement_acknowledgment' => ['adj_replacement_handovers', 'adjs.read', ['adjs.handover'], ['prepared']],
        'adj_quarantine_disposition' => ['adjs', 'adjs.read', ['adjs.dispose_quarantine'], ['posted_pending_followup']],
        'refund_execution_proof' => ['financial_resolutions', 'financial_resolutions.read', ['financial_resolutions.execute'], ['approved_pending_execution']],
        'supplier_followup_evidence' => ['supplier_followups', 'supplier_followups.read', ['supplier_followups.resolve'], ['open', 'supplier_contacted', 'under_review']],
    ];

    public static function supports(string $purpose): bool
    {
        return $purpose === 'adj_claim_evidence' || isset(self::RULES[$purpose]);
    }

    public static function authorize(
        ChapterAuthority $authority,
        string $purpose,
        string $id,
        bool $editing,
        ?EvidenceRecord $evidence,
        bool $selecting = false,
    ): ?bool {
        if ($purpose === 'adj_claim_evidence') {
            return self::canAccessClaim($authority, $id, $editing) ? true : null;
        }

        [$table, $read, $write, $states] = self::RULES[$purpose];
        $actions = $editing ? $write : [$read];
        if (! collect($actions)->contains(fn (string $action) => $authority->allows($action))) {
            return null;
        }

        $chapter = $authority->chapter->id;
        $query = DB::table($table)->where('chapter_id', $chapter)->where('id', $id);
        if ($table === 'financial_resolutions') {
            $query->where('resolution_mode', 'refund_disbursement');
        }
        $adj = null;
        if ($table === 'adj_replacement_handovers') {
            $adjId = (clone $query)->value('adj_id');
            $adj = DB::table('adjs')->where('chapter_id', $chapter)->where('id', $adjId);
        }
        $hasBoothParent = in_array($table, ['booth_checkouts', 'booth_returns', 'booth_manual_or_books', 'adjs'], true);
        $boothId = $table === 'booths' ? $id : ($hasBoothParent ? (clone $query)->value('booth_id') : $adj?->value('booth_id'));
        if ($boothId !== null && ! self::canAccessBooth($authority, $boothId, $actions, $editing)) {
            return null;
        }
        if (($table === 'adjs' || $adj !== null) && $boothId === null && ! self::hasChapterAdjDuty($authority, $actions)) {
            return null;
        }

        $parent = $adj === null ? null : ($editing ? $adj->lockForUpdate() : $adj->sharedLock())->first();
        if ($adj !== null && ($parent === null || $parent->booth_id !== $boothId)) {
            return null;
        }
        $target = ($editing ? $query->lockForUpdate() : $query->sharedLock())->first();
        if (! $target || ($hasBoothParent && $target->booth_id !== $boothId)) {
            return null;
        }

        $editable = in_array($target->status, $states, true);
        if ($parent !== null) {
            $material = json_decode($target->material_json, true);
            $editable = $editable && $target->adj_id === $parent->id && $parent->status === 'posted_pending_followup'
                && ($material['adj_material_version'] ?? null) === (int) $parent->material_version;
        }
        if ($purpose === 'adj_quarantine_disposition') {
            $followups = json_decode($target->followups_json ?? '{}', true);
            $editable = $editable && ($followups['quarantine_pending'] ?? false);
        }
        if ($purpose === 'supplier_followup_evidence' && $editing && $evidence !== null) {
            $editable = $editable && ! EvidenceBinding::where('chapter_id', $chapter)
                ->where('evidence_id', $evidence->id)->where('status', 'active')->sharedLock()->exists();
        }

        return $selecting && ! $editable ? null : $editable;
    }

    private static function canAccessClaim(ChapterAuthority $authority, string $id, bool $editing): bool
    {
        $actions = [$editing ? 'adjs.manage' : 'adjs.read'];
        $chapter = $authority->chapter->id;
        $payment = DB::table('payments')->where('chapter_id', $chapter)->where('id', $id)->sharedLock()->first();
        $sale = DB::table('booth_sales')->where('chapter_id', $chapter)->where('id', $id);
        $boothId = (clone $sale)->value('booth_id');
        if ($payment && $boothId !== null) {
            return false;
        }
        if ($payment) {
            return self::hasChapterAdjDuty($authority, $actions)
                && $payment->status === 'verified' && filled($payment->or_reference)
                && CustomerRelease::where('chapter_id', $chapter)->where('so_id', $payment->so_id)
                    ->where('status', 'posted')->whereNotNull('posted_at')->whereNotNull('acknowledgment_id')
                    ->orderBy('id')->sharedLock()->get(['acknowledgment_json'])
                    ->contains(fn (CustomerRelease $release) => $release->signedAcknowledgmentEvidenceId() !== null);
        }

        // A booth sale has no separate posted status. The inventory posting records completion.
        return $boothId !== null && self::canAccessBooth($authority, $boothId, $actions)
            && $sale->where('booth_id', $boothId)->whereNotNull('inventory_posting_id')
                ->where(fn ($query) => $query->whereNotNull('manual_or_number')
                    ->orWhere(fn ($query) => $query->where('electronic_or_issued', true)->where('receipt_reference', '!=', '')))
                ->sharedLock()->exists();
    }

    private static function canAccessBooth(ChapterAuthority $authority, string $id, array $actions, bool $editing = false): bool
    {
        $query = Booth::where('chapter_id', $authority->chapter->id)->whereKey($id);
        $booth = ($editing ? $query->lockForUpdate() : $query->sharedLock())->first();

        return $booth !== null && collect($actions)->contains(fn (string $action) => $authority->canReadBooth($booth, $action));
    }

    private static function hasChapterAdjDuty(ChapterAuthority $authority, array $actions): bool
    {
        return collect($actions)->flatMap(fn (string $action) => ChapterAuthority::dutiesForAction($action))
            ->diff(['BOOTH_CUSTODIAN', 'BOOTH_CASHIER'])
            ->contains(fn (string $duty) => $authority->allowsDuty($duty));
    }
}
