<?php

namespace App\Services\Evidence;

use App\Models\EvidenceRecord;
use App\Models\OpeningCount;
use App\Models\OpeningRm;
use App\Models\SalesOrderLine;
use App\Services\Authority\ChapterAuthority;
use App\Services\Inventory\OpeningDraftService;
use Illuminate\Support\Facades\DB;

final class PaperEvidenceTarget
{
    private const RULES = [
        'quotation_attachment' => [
            'repfs' => ['quotation.read', 'quotation.manage', ['approved', 'partially_ordered']],
            'purchase_orders' => ['po.read', 'po.acknowledge', ['issued', 'partially_received']],
        ],
        'po_supplier_dr' => [
            'receiving_reports' => ['receiving.read', 'receiving.match_evidence', ['draft', 'inspected', 'evidence_matched']],
        ],
        'da_acknowledgment' => [
            'donations' => ['da.read', 'da.acknowledge', ['pending_acknowledgment']],
        ],
        'da_receipt' => [
            'receiving_reports' => ['receiving.read', 'receiving.match_evidence', ['draft', 'inspected', 'evidence_matched']],
        ],
        'donor_restriction_resolution' => [
            'donations' => ['da.read', 'da.restriction_resolve', ['acknowledged', 'partially_received', 'received', 'closed_short']],
        ],
        'receiving_discrepancy' => [
            'receiving_discrepancies' => ['receiving.read', 'discrepancy.resolve', ['open', 'supplier_notified', 'under_review']],
        ],
        'missing_source_hold' => [
            'receiving_holds' => ['receiving.read', 'receiving.hold_manage', ['held']],
        ],
        'so_buyer_acceptance_evidence' => [
            'sales_orders' => ['sales_orders.read', 'sales_orders.manage', ['approved', 'partially_fulfilled']],
        ],
        'payment_submission_proof' => [
            'payments' => ['payments.read', 'payments.submit', ['pending_verification']],
            'sales_orders' => ['payments.read', 'payments.submit', ['approved', 'partially_fulfilled', 'fulfilled']],
        ],
        'payment_verification_proof' => [
            'payments' => ['payments.read', 'payments.verify', ['pending_verification']],
        ],
        'customer_dr_acknowledgment' => [
            'customer_releases' => ['customer_releases.read', 'customer_releases.acknowledge', ['prepared', 'acknowledged', 'invalidated']],
        ],
    ];

    public static function supports(string $purpose): bool
    {
        return isset(self::RULES[$purpose]) || StageFourEvidenceTarget::supports($purpose);
    }

    public static function authorizeOpeningReceipt(ChapterAuthority $authority, string $id, bool $editing): ?bool
    {
        $chapter = $authority->chapter->id;
        if ($authority->allows($editing ? 'ipc.draft' : 'ipc.read')) {
            $ipcQuery = OpeningCount::where('chapter_id', $chapter)->whereKey($id);
            $ipc = ($editing ? $ipcQuery->lockForUpdate() : $ipcQuery->sharedLock())->first();
            if ($ipc) {
                return OpeningDraftService::ipcState($ipc) === 'draft';
            }
        }
        if ($authority->allows($editing ? 'opening_rm.prepare' : 'opening_rm.read')) {
            $rmQuery = OpeningRm::where('chapter_id', $chapter)->whereKey($id);
            $rm = ($editing ? $rmQuery->lockForUpdate() : $rmQuery->sharedLock())->first();
            if ($rm) {
                return in_array(strtolower((string) $rm->status), ['draft', 'inspected', 'matched', 'evidence_matched'], true);
            }
        }

        return null;
    }

    public static function authorize(
        ChapterAuthority $authority,
        string $purpose,
        string $id,
        bool $editing,
        ?EvidenceRecord $evidence,
        bool $selecting = false,
    ): ?bool {
        if (StageFourEvidenceTarget::supports($purpose)) {
            return StageFourEvidenceTarget::authorize($authority, $purpose, $id, $editing, $evidence, $selecting);
        }

        $chapter = $authority->chapter->id;
        $rules = self::RULES[$purpose];
        $permitted = array_filter($rules, fn ($rule) => $authority->allows($rule[$editing ? 1 : 0]));
        if ($permitted === []) {
            return null;
        }

        if (count($rules) > 1) {
            $matching = array_filter(array_keys($rules), fn ($table) => DB::table($table)->where('chapter_id', $chapter)->where('id', $id)->exists());
            if (count($matching) !== 1 || ! isset($permitted[reset($matching)])) {
                return null;
            }
            $permitted = array_intersect_key($permitted, array_flip($matching));
        }

        foreach ($permitted as $table => [, , $states]) {
            $query = DB::table($table)->where('chapter_id', $chapter)->where('id', $id);
            if ($table === 'receiving_reports') {
                $query->where('source_kind', $purpose === 'po_supplier_dr' ? 'po' : 'da');
            }
            $target = ($editing ? $query->lockForUpdate() : $query->sharedLock())->first();
            if (! $target) {
                continue;
            }
            $editable = in_array($target->status, $states, true);
            if ($selecting) {
                $selectable = match ($purpose) {
                    'so_buyer_acceptance_evidence' => $editable && SalesOrderLine::where('so_id', $id)
                        ->whereIn('demand_state', SalesOrderLine::ACCEPTANCE_STATES)
                        ->sharedLock()->get(['demand_state', 'ordered_quantity', 'canonical_ordered_quantity', 'fulfilled_quantity', 'canceled_quantity'])
                        ->contains(fn (SalesOrderLine $line) => $line->canRecordBuyerAcceptance()),
                    'payment_submission_proof' => $editable && $table === 'sales_orders',
                    'payment_verification_proof' => $editable,
                    'customer_dr_acknowledgment' => $editable && $target->handover_fence !== 'committed',
                    default => true,
                };
                if (! $selectable) {
                    return null;
                }
            }

            if ($editable && $editing && $evidence !== null) {
                $editable = match ($purpose) {
                    'quotation_attachment' => $table === 'repfs'
                        ? ! DB::table('repf_quotations')->where('chapter_id', $chapter)->where('repf_id', $id)
                            ->where('is_selected', true)->where('evidence_binding->evidence_id', $evidence->id)->sharedLock()->first(['id'])
                        : data_get(json_decode($target->acknowledgment ?? 'null', true), 'evidence_binding.evidence_id') !== $evidence->id,
                    'donor_restriction_resolution' => ! DB::table('donation_restriction_resolutions')->where('chapter_id', $chapter)
                        ->where('da_id', $id)->where('binding->evidence_id', $evidence->id)->sharedLock()->first(['id']),
                    'so_buyer_acceptance_evidence' => data_get(
                        json_decode($target->acceptance_summary ?? 'null', true),
                        'evidence_binding.bytes.evidence_id',
                    ) !== $evidence->id,
                    'payment_submission_proof' => $table === 'payments'
                        ? $target->status === 'pending_verification'
                        : ! DB::table('payments')
                            ->where('chapter_id', $chapter)
                            ->where('so_id', $target->id)
                            ->where('submission_evidence_binding->bytes->evidence_id', $evidence->id)
                            ->where('status', '!=', 'pending_verification')
                            ->sharedLock()
                            ->exists(),
                    'payment_verification_proof' => $target->status === 'pending_verification',
                    'customer_dr_acknowledgment' => in_array($target->status, ['prepared', 'acknowledged', 'invalidated'], true),
                    default => true,
                };
            }

            return $editable;
        }

        return null;
    }
}
