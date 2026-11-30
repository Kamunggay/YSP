<?php

declare(strict_types=1);

namespace App\Services\Sales;

use App\Http\Resources\SalesInvoiceResource;
use App\Models\ActionReceipt;
use App\Models\SalesInvoice;
use App\Models\SalesInvoiceAdjustment;
use App\Models\SalesInvoiceHistory;
use App\Models\SalesInvoiceLine;
use App\Models\SalesOrder;
use App\Models\SalesOrderLine;
use App\Models\User;
use App\Services\Notifications\DomainNotificationOutboxService;
use App\Services\Shared\BcMath;
use App\Services\Shared\CanonicalJson;
use App\Services\Shared\ReferenceSequenceService;
use App\Services\Stage3\Stage3Support;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class SalesInvoiceService
{
    public const ADJUSTMENT_KINDS = [
        'unfunded_backorder_lapse',
        'partial_cancellation',
        'full_cancellation',
    ];

    public function __construct(
        private readonly ReferenceSequenceService $sequences,
        private readonly DomainNotificationOutboxService $outbox,
    ) {}

    /** @param array{expected_so_version: int, expected_so_material_version: int, notes: ?string} $input */
    public function issue(string $chapterId, string $soId, User $actor, string $actionKey, array $input): JsonResponse
    {
        $scope = [
            'chapter_id' => $chapterId,
            'user_id' => $actor->id,
            'operation' => 'issueSalesInvoice',
            'key' => $actionKey,
            'evidence_scope' => '',
        ];
        $fingerprint = CanonicalJson::sha256([$soId, $input]);

        return DB::transaction(function () use ($chapterId, $soId, $actor, $input, $scope, $fingerprint): JsonResponse {
            if ($existing = ActionReceipt::where($scope)->sharedLock()->first()) {
                return Stage3Support::replayResponse($existing, $fingerprint);
            }

            /** @var SalesOrder $so */
            $so = SalesOrder::where('chapter_id', $chapterId)->whereKey($soId)->lockForUpdate()->first()
                ?? throw Stage3Support::notFound();

            /** @var Collection<int, SalesOrderLine> $soLines */
            $soLines = SalesOrderLine::where('so_id', $so->id)->orderBy('line_number')->orderBy('id')->lockForUpdate()->get();
            if ($soLines->isEmpty()) {
                throw Stage3Support::conflict('invalid_transition', 'Sales Order has no lines to invoice.');
            }

            if ((int) $so->version !== $input['expected_so_version']) {
                throw Stage3Support::conflict('so_version_conflict', 'Sales Order version is stale.');
            }
            if ((int) ($so->material_version ?? 1) !== $input['expected_so_material_version']) {
                throw Stage3Support::conflict('material_version_conflict', 'Sales Order material version is stale.');
            }

            $status = strtolower((string) $so->status);
            if (! in_array($status, ['approved', 'partially_fulfilled', 'fulfilled'], true)) {
                throw Stage3Support::conflict('invalid_transition', 'Sales Order must be approved before issuing a Sales Invoice.');
            }
            if ($soLines->contains(fn (SalesOrderLine $line) => in_array($line->demand_state, ['draft', 'unsplit', 'pending_review', 'backorder_awaiting_acceptance'], true))) {
                throw Stage3Support::conflict('invalid_transition', 'Complete stock split and buyer acceptance before issuing a Sales Invoice.');
            }

            if ($existingSi = SalesInvoice::where('chapter_id', $chapterId)->where('so_id', $so->id)->lockForUpdate()->first()) {
                throw Stage3Support::conflict(
                    'invalid_transition',
                    'Full-order Sales Invoice has already been issued for this Sales Order.',
                    SalesInvoiceResource::format($existingSi->load(['lines', 'adjustments']))
                );
            }

            $allocatedRef = $this->sequences->nextReference($chapterId, 'SI');
            $now = now('UTC');
            $actorSummary = Stage3Support::actorSummary($actor);
            $buyerSnapshot = Stage3Support::buyerSnapshotForSo($so);

            $invoiceId = (string) Str::uuid();
            $invoice = new SalesInvoice([
                'id' => $invoiceId,
                'chapter_id' => $chapterId,
                'so_id' => $so->id,
                'so_reference' => Stage3Support::soReference($so),
                'si_reference' => $allocatedRef['reference'],
                'status' => 'issued',
                'version' => 1,
                'material_version' => 1,
                'currency' => 'PHP',
                'buyer_snapshot' => $buyerSnapshot,
                'original_invoice_total_php' => '0.00',
                'adjustments_total_php' => '0.00',
                'net_invoice_due_php' => '0.00',
                'issued_by' => $actorSummary,
                'issued_at' => $now,
                'notes' => $input['notes'],
            ]);

            $originalTotal = BigDecimal::zero();
            $linesToSave = [];
            foreach ($soLines as $idx => $soLine) {
                $scale = (int) ($soLine->quantity_scale ?? 0);
                $ordered = self::formatQuantity((string) $soLine->ordered_quantity, $scale);
                $rawAvail = $soLine->available_quantity ?? $soLine->reserved_quantity;
                $available = self::formatQuantity((string) $rawAvail, $scale);
                $rawBackorder = $soLine->backordered_quantity;
                $backordered = self::formatQuantity((string) $rawBackorder, $scale);

                // Keep available + backordered exact against ordered quantity on full-order billing.
                if (! BigDecimal::of($available)->plus($backordered)->isEqualTo($ordered)) {
                    $backordered = self::formatQuantity((string) BigDecimal::of($ordered)->minus($available)->max(BigDecimal::zero()), $scale);
                }

                $unitPrice = (string) ($soLine->approved_unit_price_php ?? $soLine->unit_price);
                $effectivePrice = (string) ($soLine->effective_unit_price_php ?? $unitPrice);
                $gross = (string) ($soLine->line_gross_php ?? BigDecimal::of($ordered)->multipliedBy($unitPrice)->toScale(2, RoundingMode::HalfUp));
                $net = (string) ($soLine->line_net_php ?? $soLine->line_total);
                $discountAmount = (string) ($soLine->discount_amount_php ?? BigDecimal::of($gross)->minus($net)->max(BigDecimal::zero())->toScale(2, RoundingMode::HalfUp));
                $discountPercent = (string) ($soLine->discount_percent ?? '0.00');

                $originalTotal = $originalTotal->plus($net);
                $linesToSave[] = new SalesInvoiceLine([
                    'id' => (string) Str::uuid(),
                    'si_id' => $invoiceId,
                    'so_line_id' => $soLine->id,
                    'line_number' => (int) ($soLine->line_number ?? ($idx + 1)),
                    'variant_id' => $soLine->variant_id,
                    'unit_id' => $soLine->unit_id,
                    'quantity_scale' => $scale,
                    'ordered_quantity' => $ordered,
                    'available_quantity' => $available,
                    'backordered_quantity' => $backordered,
                    'approved_unit_price_php' => self::formatPhp($unitPrice),
                    'discount_percent' => self::formatPhp($discountPercent),
                    'discount_amount_php' => self::formatPhp($discountAmount),
                    'effective_unit_price_php' => self::formatPhp($effectivePrice),
                    'line_gross_php' => self::formatPhp($gross),
                    'line_net_php' => self::formatPhp($net),
                ]);
            }

            $totalStr = (string) $originalTotal->toScale(2, RoundingMode::HalfUp);
            $invoice->original_invoice_total_php = $totalStr;
            $invoice->net_invoice_due_php = $totalStr;
            $invoice->save();
            foreach ($linesToSave as $lineModel) {
                $lineModel->save();
            }

            SalesInvoiceHistory::create([
                'id' => (string) Str::uuid(),
                'chapter_id' => $chapterId,
                'si_id' => $invoice->id,
                'sequence_no' => 1,
                'version' => 1,
                'material_version' => 1,
                'action' => 'issued',
                'from_status' => null,
                'to_status' => 'issued',
                'actor' => $actorSummary,
                'reason' => null,
                'si_reference' => $invoice->si_reference,
                'occurred_at' => $now,
            ]);

            $payload = ['data' => SalesInvoiceResource::format($invoice->refresh()->load(['lines', 'adjustments']))];
            ActionReceipt::record($scope, $fingerprint, 201, $payload);
            $this->outbox->recordIntent('stage3.sales-invoice.changed.v1', $chapterId, $invoice->id, 1, 1);

            return response()->json($payload, 201, ['X-Action-Replayed' => 'false']);
        });
    }

    /**
     * @param  array{expected_version: int, expected_material_version: int, kind: string, reason: string, lines: list<array{si_line_id: string, quantity_reduced: string, adjustment_amount_php: string}>}  $input
     */
    public function recordAdjustment(string $chapterId, string $siId, User $actor, string $actionKey, array $input): JsonResponse
    {
        $scope = [
            'chapter_id' => $chapterId,
            'user_id' => $actor->id,
            'operation' => 'recordSalesInvoiceAdjustment',
            'key' => $actionKey,
            'evidence_scope' => '',
        ];
        $fingerprint = CanonicalJson::sha256([$siId, $input]);

        return DB::transaction(function () use ($chapterId, $siId, $actor, $input, $scope, $fingerprint): JsonResponse {
            if ($existing = ActionReceipt::where($scope)->sharedLock()->first()) {
                return Stage3Support::replayResponse($existing, $fingerprint);
            }

            /** @var SalesInvoice $invoice */
            $invoice = SalesInvoice::where('chapter_id', $chapterId)->whereKey($siId)->lockForUpdate()->first()
                ?? throw Stage3Support::notFound();
            $invoice->load(['lines', 'adjustments']);
            $currentFormatted = SalesInvoiceResource::format($invoice);

            if ((int) $invoice->version !== $input['expected_version']) {
                throw Stage3Support::conflict('version_conflict', 'Sales Invoice version is stale.', $currentFormatted);
            }
            if ((int) $invoice->material_version !== $input['expected_material_version']) {
                throw Stage3Support::conflict('material_version_conflict', 'Sales Invoice material version is stale.', $currentFormatted);
            }

            $siLinesById = $invoice->lines->keyBy('id');
            $priorAdjustedQtyByLine = [];
            $priorAdjustedPhpByLine = [];
            foreach ($invoice->adjustments as $priorAdj) {
                foreach ($priorAdj->lines as $priorLine) {
                    $lid = (string) $priorLine['si_line_id'];
                    $priorAdjustedQtyByLine[$lid] = BcMath::add($priorAdjustedQtyByLine[$lid] ?? '0', (string) $priorLine['quantity_reduced'], 6);
                    $priorAdjustedPhpByLine[$lid] = BcMath::add($priorAdjustedPhpByLine[$lid] ?? '0.00', (string) $priorLine['adjustment_amount_php'], 2);
                }
            }

            $seenLineIds = [];
            $formattedLines = [];
            $adjustmentSum = BigDecimal::zero();

            foreach ($input['lines'] as $adjLine) {
                $lineId = $adjLine['si_line_id'];
                if (isset($seenLineIds[$lineId])) {
                    throw Stage3Support::conflict('invalid_transition', 'Duplicate Sales Invoice line in adjustment.', $currentFormatted);
                }
                $seenLineIds[$lineId] = true;

                /** @var SalesInvoiceLine|null $siLine */
                $siLine = $siLinesById->get($lineId);
                if (! $siLine) {
                    throw Stage3Support::conflict('invalid_transition', 'Sales Invoice line does not belong to this invoice.', $currentFormatted);
                }

                $newQtyReduced = BcMath::add($priorAdjustedQtyByLine[$lineId] ?? '0', $adjLine['quantity_reduced'], (int) $siLine->quantity_scale);
                if (BigDecimal::of($newQtyReduced)->isGreaterThan($siLine->ordered_quantity)) {
                    throw Stage3Support::conflict('invalid_transition', 'Adjustment quantity reduction exceeds ordered quantity.', $currentFormatted);
                }

                $newLineNet = BigDecimal::of($siLine->line_net_php)
                    ->plus($priorAdjustedPhpByLine[$lineId] ?? '0.00')
                    ->plus($adjLine['adjustment_amount_php']);
                if ($newLineNet->isNegative()) {
                    throw Stage3Support::conflict('invalid_transition', 'Adjustment exceeds remaining line net amount due.', $currentFormatted);
                }

                $adjustmentSum = $adjustmentSum->plus($adjLine['adjustment_amount_php']);
                $formattedLines[] = [
                    'si_line_id' => $siLine->id,
                    'so_line_id' => $siLine->so_line_id,
                    'quantity_reduced' => $adjLine['quantity_reduced'],
                    'adjustment_amount_php' => $adjLine['adjustment_amount_php'],
                ];
            }

            $newAdjustmentsTotal = BigDecimal::of($invoice->adjustments_total_php)->plus($adjustmentSum)->toScale(2, RoundingMode::HalfUp);
            $newNetDue = BigDecimal::of($invoice->original_invoice_total_php)->plus($newAdjustmentsTotal)->toScale(2, RoundingMode::HalfUp);
            if ($newNetDue->isNegative()) {
                throw Stage3Support::conflict('invalid_transition', 'Total adjustments cannot make net_invoice_due_php negative.', $currentFormatted);
            }

            $now = now('UTC');
            $actorSummary = Stage3Support::actorSummary($actor);
            $fromStatus = $invoice->status;
            $nextNumber = $invoice->adjustments->count() + 1;
            $nextSeq = (int) SalesInvoiceHistory::where('si_id', $invoice->id)->lockForUpdate()->max('sequence_no') + 1;

            SalesInvoiceAdjustment::create([
                'id' => (string) Str::uuid(),
                'chapter_id' => $chapterId,
                'si_id' => $invoice->id,
                'adjustment_number' => $nextNumber,
                'kind' => $input['kind'],
                'reason' => $input['reason'],
                'adjustment_amount_php' => (string) $adjustmentSum->toScale(2, RoundingMode::HalfUp),
                'lines' => $formattedLines,
                'recorded_by' => $actorSummary,
                'recorded_at' => $now,
            ]);

            $invoice->status = 'adjusted';
            $invoice->version = (int) $invoice->version + 1;
            $invoice->material_version = (int) $invoice->material_version + 1;
            $invoice->adjustments_total_php = (string) $newAdjustmentsTotal;
            $invoice->net_invoice_due_php = (string) $newNetDue;
            $invoice->save();

            SalesInvoiceHistory::create([
                'id' => (string) Str::uuid(),
                'chapter_id' => $chapterId,
                'si_id' => $invoice->id,
                'sequence_no' => $nextSeq,
                'version' => (int) $invoice->version,
                'material_version' => (int) $invoice->material_version,
                'action' => 'adjustment_recorded',
                'from_status' => $fromStatus,
                'to_status' => 'adjusted',
                'actor' => $actorSummary,
                'reason' => $input['reason'],
                'si_reference' => $invoice->si_reference,
                'occurred_at' => $now,
            ]);

            $payload = ['data' => SalesInvoiceResource::format($invoice->refresh()->load(['lines', 'adjustments']))];
            ActionReceipt::record($scope, $fingerprint, 200, $payload);
            $this->outbox->recordIntent(
                'stage3.sales-invoice.changed.v1',
                $chapterId,
                $invoice->id,
                (int) $invoice->version,
                (int) $invoice->material_version
            );

            return response()->json($payload, 200, ['X-Action-Replayed' => 'false']);
        });
    }

    private static function formatQuantity(string $qty, int $scale): string
    {
        return BcMath::format($qty, $scale);
    }

    private static function formatPhp(string $amount): string
    {
        return (string) BigDecimal::of($amount)->toScale(2, RoundingMode::HalfUp);
    }
}
