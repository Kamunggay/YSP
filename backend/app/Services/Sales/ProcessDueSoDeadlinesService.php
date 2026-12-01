<?php

declare(strict_types=1);

namespace App\Services\Sales;

use App\Http\Requests\Stage3FinanceInput;
use App\Http\Resources\SalesInvoiceResource;
use App\Http\Resources\SalesOrderResource;
use App\Models\FinancialResolutionObligation;
use App\Models\Payment;
use App\Models\PaymentCreditAllocation;
use App\Models\SalesInvoice;
use App\Models\SalesOrder;
use App\Models\SalesOrderLine;
use App\Models\SoStockReservation;
use App\Models\StockReservation;
use App\Models\User;
use App\Services\Notifications\DomainNotificationOutboxService;
use App\Services\Sales\Participants\ProcessDueSoDeadlinesParticipantInterface;
use App\Services\Sales\Participants\ReserveSoStockParticipantInterface;
use App\Services\Shared\BcMath;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class ProcessDueSoDeadlinesService implements ProcessDueSoDeadlinesParticipantInterface
{
    public function __construct(
        private readonly SoDemandTransitionService $transitions,
        private readonly DomainNotificationOutboxService $outbox,
        private readonly ReserveSoStockParticipantInterface $reserveParticipant,
    ) {}

    public function processDueSoDeadlines(array $input): array
    {
        $candidates = $input['candidate_commitments'] ?? null;
        if (is_array($candidates) && $candidates !== []) {
            return $this->evaluateSnapshots($input, $candidates);
        }

        $run = fn (): array => $this->evaluateLiveDatabase($input);
        if (DB::transactionLevel() > 0) {
            return $run();
        }

        return DB::transaction($run);
    }

    /**
     * Evaluate RSV-09 late verified payment against sale-eligible stock after RSV-01 expiry.
     * Preserves prior expiry history while routing via reserveSalesOrderStock or Stage 4 obligation.
     *
     * @return array<string, mixed>
     */
    public function routeLateVerifiedPayment(
        SalesOrder $so,
        SalesOrderLine $line,
        Payment $payment,
        string $allocatedAmountPhp,
        CarbonImmutable $evaluatedAt,
        User $actor,
        ?string $availableCreditPhp = null,
    ): array {
        $originalExpiry = SoStockReservation::where('so_line_id', $line->id)
            ->where('status', 'payment_hold_reservation_expired')
            ->orderByDesc('rsv_01_expires_at')
            ->lockForUpdate()
            ->first()?->rsv_01_expires_at;
        $expiredAt = $originalExpiry?->toImmutable()->utc() ?? $evaluatedAt;
        $verifiedAt = $payment->verified_at
            ? CarbonImmutable::instance($payment->verified_at)->utc()
            : $evaluatedAt;

        $scale = (int) $line->quantity_scale;
        $remainingDemand = BcMath::sub(
            (string) $line->ordered_quantity,
            BcMath::add(
                BcMath::add((string) $line->reserved_quantity, (string) $line->fulfilled_quantity),
                (string) $line->canceled_quantity
            )
        );

        $unitPrice = BcMath::format((string) ($line->effective_unit_price_php ?? '0.00'), 2);
        $paidQty = BcMath::isPositive($unitPrice)
            ? Stage3FinanceInput::floorQuantityForCredit($availableCreditPhp ?? $allocatedAmountPhp, $unitPrice, $scale)
            : BcMath::format('0', $scale);
        $qtyToReserve = BcMath::min($remainingDemand, $paidQty);

        $routeTaken = 'stage4_late_payment_no_stock';
        $stage4Obligation = null;

        if (BcMath::isPositive($qtyToReserve)) {
            $priorDemandState = $line->demand_state;
            $priorShortage = $line->shortage_quantity;
            $priorBackordered = $line->backordered_quantity;
            $resResult = $this->reserveParticipant->reserveSoStock([
                'chapter_id' => $so->chapter_id,
                'so_id' => $so->id,
                'actor_id' => $actor->id,
                'committed_at' => $evaluatedAt->format('Y-m-d\TH:i:s.u\Z'),
                'candidate_lots' => [],
                'lines' => [
                    [
                        'so_line_id' => $line->id,
                        'variant_id' => $line->variant_id,
                        'unit_id' => $line->unit_id,
                        'quantity_scale' => $scale,
                        'requested_quantity' => $qtyToReserve,
                        'protection_mode' => 'paid_protected',
                        'preferred_lot_ids' => [],
                    ],
                ],
            ]);

            $lineResult = $resResult['line_outcomes'][0] ?? null;
            $reservedNow = is_array($lineResult) ? BcMath::format((string) ($lineResult['reserved_quantity'] ?? '0'), $scale) : BcMath::format('0', $scale);

            if (BcMath::isPositive($reservedNow)) {
                SoStockReservation::whereIn('id', array_column($resResult['reservations'], 'reservation_id'))
                    ->update(['protected_by_payment_id' => $payment->id, 'updated_at' => $evaluatedAt]);
                $routeTaken = 'new_reserved_paid_protected';
                $line->refresh();
                $line->update([
                    'expiry_alert_active' => true,
                    'updated_at' => $evaluatedAt,
                ]);
            } elseif (($lineResult['demand_state'] ?? null) === 'backorder_awaiting_acceptance' && $so->order_kind === 'preorder') {
                $routeTaken = 'routed_to_backorder_acceptance';
            } elseif (is_array($lineResult)) {
                $line->refresh()->update([
                    'demand_state' => $priorDemandState,
                    'shortage_quantity' => $priorShortage,
                    'backordered_quantity' => $priorBackordered,
                ]);
            }
        }

        if ($routeTaken === 'stage4_late_payment_no_stock') {
            $obl = $this->transitions->recordFinancialResolutionObligation(
                $so->chapter_id,
                $so->id,
                $line->id,
                'late_payment_no_stock',
                BcMath::format($allocatedAmountPhp, 2),
                [$payment->id],
                null,
                null,
                false,
                'Late verified payment after RSV-01 expiry found zero sale-eligible stock and enters Stage 4 resolution (AC-10/RSV-09).',
                $evaluatedAt,
                $actor->id,
            );
            $stage4Obligation = SalesOrderResource::obligationArray($obl);
        }

        return [
            'so_id' => $so->id,
            'so_line_id' => $line->id,
            'payment_id' => $payment->id,
            'or_reference' => (string) $payment->or_reference,
            'verified_at' => $verifiedAt->format('Y-m-d\TH:i:s.u\Z'),
            'expired_at' => $expiredAt->format('Y-m-d\TH:i:s.u\Z'),
            'recheck_participant' => 'reserveSalesOrderStock',
            'route_taken' => $routeTaken,
            'preserved_expiry_history' => true,
            'stage4_obligation' => $stage4Obligation,
        ];
    }

    /**
     * Evaluate structured DueDeadlineCommitmentSnapshot payloads deterministically.
     *
     * @param  array<string, mixed>  $input
     * @param  list<array<string, mixed>>  $candidates
     * @return array<string, mixed>
     */
    private function evaluateSnapshots(array $input, array $candidates): array
    {
        $evaluatedAt = CarbonImmutable::parse((string) $input['evaluated_at'])->utc();
        $chapterId = (string) ($input['chapter_id'] ?? '');
        $rsv01 = [];
        $rsv04 = [];
        $untouched = [];
        $emitted = [];

        foreach ($candidates as $item) {
            $kind = (string) $item['commitment_kind'];
            $scale = (int) ($item['quantity_scale'] ?? 0);
            $qty = BcMath::format((string) $item['quantity'], $scale);
            $expiresAt = isset($item['expires_at']) && $item['expires_at'] !== null
                ? CarbonImmutable::parse((string) $item['expires_at'])->utc()
                : null;
            $pickupDeadlineAt = isset($item['pickup_deadline_at']) && $item['pickup_deadline_at'] !== null
                ? CarbonImmutable::parse((string) $item['pickup_deadline_at'])->utc()
                : null;

            if ($kind === 'rf_reservation') {
                $untouched[] = [
                    'commitment_kind' => 'rf_reservation',
                    'resource_id' => $item['resource_id'],
                    'line_id' => $item['line_id'],
                    'released_quantity' => BcMath::format('0', $scale),
                    'credit_forfeited_php' => '0.00',
                    'pickup_overdue_alert_active' => false,
                    'reason' => 'Internal RF reservations do not expire on SO 48-hour payment clocks (AC-08).',
                ];

                continue;
            }

            if ($kind === 'so_paid_overdue_pickup' || ($kind === 'so_paid_available_reservation' && $pickupDeadlineAt !== null && $evaluatedAt->gte($pickupDeadlineAt))) {
                $untouched[] = [
                    'commitment_kind' => 'so_paid_overdue_pickup',
                    'resource_id' => $item['resource_id'],
                    'line_id' => $item['line_id'],
                    'released_quantity' => BcMath::format('0', $scale),
                    'credit_forfeited_php' => '0.00',
                    'pickup_overdue_alert_active' => true,
                    'reason' => 'Paid overdue pickup surfaces so_pickup_overdue alert without auto-expiry or forfeiture (SO-11/RSV-10).',
                ];

                continue;
            }

            if ($kind === 'so_paid_available_reservation') {
                $untouched[] = [
                    'commitment_kind' => 'so_paid_available_reservation',
                    'resource_id' => $item['resource_id'],
                    'line_id' => $item['line_id'],
                    'released_quantity' => BcMath::format('0', $scale),
                    'credit_forfeited_php' => '0.00',
                    'pickup_overdue_alert_active' => false,
                    'reason' => 'Fully paid available SO reservation is protected with null expiry.',
                ];

                continue;
            }

            if ($kind === 'so_funded_backorder') {
                $untouched[] = [
                    'commitment_kind' => 'so_funded_backorder',
                    'resource_id' => $item['resource_id'],
                    'line_id' => $item['line_id'],
                    'released_quantity' => BcMath::format('0', $scale),
                    'credit_forfeited_php' => '0.00',
                    'pickup_overdue_alert_active' => false,
                    'reason' => 'Funded SO backorder commitment remains protected.',
                ];

                continue;
            }

            if ($expiresAt === null || $evaluatedAt->lt($expiresAt)) {
                continue;
            }

            if ($kind === 'so_unpaid_available_reservation') {
                $unitPrice = BcMath::format((string) ($item['effective_unit_price_php'] ?? '0.00'), 2);
                $credit = BcMath::format((string) ($item['allocated_line_credit_php'] ?? '0.00'), 2);
                $protectedQty = BcMath::min($qty, Stage3FinanceInput::floorQuantityForCredit($credit, $unitPrice, $scale));
                $releasedQty = BcMath::max('0', BcMath::sub($qty, $protectedQty));

                $usedCredit = BigDecimal::of($protectedQty)
                    ->multipliedBy(BigDecimal::of($unitPrice))
                    ->toScale(2, RoundingMode::HalfUp);
                $retained = BigDecimal::of($credit)->minus($usedCredit)->toScale(2);
                if ($retained->isNegative()) {
                    $retained = BigDecimal::zero()->toScale(2);
                }

                if (BcMath::comp($releasedQty, '0') === 0) {
                    $action = 'race_won_by_timely_payment';
                    $toState = 'reserved_paid_protected';
                    $alertActive = false;
                } elseif (BcMath::isPositive($protectedQty)) {
                    $action = 'partial_floor_protected_and_unpaid_released';
                    $toState = 'payment_hold_reservation_expired';
                    $alertActive = true;
                } else {
                    $action = 'expired_full_unpaid';
                    $toState = 'payment_hold_reservation_expired';
                    $alertActive = true;
                }

                $rsv01[] = [
                    'so_id' => $item['resource_id'],
                    'so_line_id' => $item['line_id'],
                    'reservation_id' => $item['reservation_id'],
                    'variant_id' => $item['variant_id'],
                    'quantity_scale' => $scale,
                    'action' => $action,
                    'from_demand_state' => 'reserved_unpaid',
                    'to_demand_state' => $toState,
                    'original_reserved_quantity' => $qty,
                    'protected_paid_quantity' => BcMath::format($protectedQty, $scale),
                    'released_unpaid_quantity' => BcMath::format($releasedQty, $scale),
                    'allocated_line_credit_php' => $credit,
                    'retained_fractional_credit_php' => BcMath::format($retained->__toString(), 2),
                    'credit_forfeited_php' => '0.00',
                    'protected_reservation_expires_at' => null,
                    'expiry_alert_active' => $alertActive,
                ];
                $emitted['stage3.sales-order.changed.v1'] = true;

                continue;
            }

            if ($kind === 'so_accepted_backorder_unfunded') {
                $approvedCost = BcMath::format((string) ($item['approved_procurement_cost_php'] ?? '0.00'), 2);
                $designated = BcMath::format((string) ($item['designated_procurement_funding_php'] ?? '0.00'), 2);
                $unitPrice = BcMath::format((string) ($item['effective_unit_price_php'] ?? '0.00'), 2);
                $hasSi = (bool) ($item['has_issued_si'] ?? false);

                if (BcMath::comp($designated, $approvedCost) >= 0) {
                    $rsv04[] = [
                        'so_id' => $item['resource_id'],
                        'so_line_id' => $item['line_id'],
                        'variant_id' => $item['variant_id'],
                        'quantity_scale' => $scale,
                        'action' => 'race_won_by_timely_funding',
                        'from_demand_state' => 'backorder_awaiting_deposit',
                        'to_demand_state' => 'backorder_funded',
                        'lapsed_backorder_quantity' => BcMath::format('0', $scale),
                        'approved_procurement_cost_php' => $approvedCost,
                        'verified_designated_funding_php' => $designated,
                        'automatic_si_adjustment_posted' => false,
                        'si_adjustment_amount_php' => null,
                        'stage4_obligation' => null,
                        'credit_forfeited_php' => '0.00',
                    ];
                    $emitted['stage3.sales-order.changed.v1'] = true;
                } else {
                    $siAdj = null;
                    if ($hasSi) {
                        $lineAmt = BigDecimal::of($qty)->multipliedBy(BigDecimal::of($unitPrice))->toScale(2, RoundingMode::HalfUp)->negated();
                        $siAdj = SalesInvoiceResource::formatSignedPhp($lineAmt->__toString());
                        $emitted['stage3.sales-invoice.changed.v1'] = true;
                    }

                    $hasPartialDeposit = BcMath::isPositive($designated);
                    $obl = $hasPartialDeposit ? [
                        'obligation_id' => (string) Str::uuid(),
                        'chapter_id' => $chapterId,
                        'so_id' => $item['resource_id'],
                        'so_line_id' => $item['line_id'],
                        'status' => 'pending_stage4_resolution',
                        'kind' => 'partial_deposit_unfunded_lapse',
                        'amount_php' => $designated,
                        'or_ids' => array_values($item['verified_or_ids'] ?? []),
                        'repf_id' => null,
                        'po_id' => null,
                        'linked_demand_canceled' => true,
                        'blocks_so_closure' => true,
                        'read_only_in_stage3' => true,
                        'reason' => 'RSV-04 48-hour backorder funding window elapsed with partial verified deposit retained for Stage 4 resolution.',
                        'created_at' => $evaluatedAt->format('Y-m-d\TH:i:s.u\Z'),
                    ] : null;

                    $rsv04[] = [
                        'so_id' => $item['resource_id'],
                        'so_line_id' => $item['line_id'],
                        'variant_id' => $item['variant_id'],
                        'quantity_scale' => $scale,
                        'action' => $hasPartialDeposit ? 'lapsed_with_partial_deposit_obligation' : 'lapsed_unfunded',
                        'from_demand_state' => 'backorder_awaiting_deposit',
                        'to_demand_state' => 'backorder_unfunded_lapsed',
                        'lapsed_backorder_quantity' => $qty,
                        'approved_procurement_cost_php' => $approvedCost,
                        'verified_designated_funding_php' => $designated,
                        'automatic_si_adjustment_posted' => $hasSi,
                        'si_adjustment_amount_php' => $siAdj,
                        'stage4_obligation' => $obl,
                        'credit_forfeited_php' => '0.00',
                    ];
                    $emitted['stage3.sales-order.changed.v1'] = true;
                }
            }
        }

        return [
            'outcome' => 'ready',
            'evaluated_at' => $evaluatedAt->format('Y-m-d\TH:i:s.u\Z'),
            'boundary_rule_applied' => 'now >= expires_at',
            'rsv_01_outcomes' => $rsv01,
            'rsv_04_outcomes' => $rsv04,
            'untouched_commitments' => $untouched,
            'rsv_09_late_payment_routes' => [],
            'emitted_events_planned' => array_keys($emitted),
        ];
    }

    /**
     * Evaluate due RSV-01 and RSV-04 deadlines inside the canonical 7-table DB lock order:
     * sales_orders -> sales_order_lines -> so_stock_reservations -> payments
     * -> payment_credit_allocations -> sales_invoices -> financial_resolution_obligations.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function evaluateLiveDatabase(array $input): array
    {
        $mode = $input['trigger_mode'] ?? 'scheduled_catch_up';
        $evaluatedAt = isset($input['evaluated_at']) && is_string($input['evaluated_at']) && $input['evaluated_at'] !== ''
            ? CarbonImmutable::parse($input['evaluated_at'])->utc()
            : CarbonImmutable::instance(now('UTC'))->utc();
        $chapterId = is_string($input['chapter_id'] ?? null) && $input['chapter_id'] !== '' ? (string) $input['chapter_id'] : null;
        $soIds = is_array($input['target_so_ids'] ?? null) ? array_values($input['target_so_ids']) : null;
        $actorId = is_string($input['actor_id'] ?? null) && $input['actor_id'] !== '' ? (string) $input['actor_id'] : null;

        // Canonical Lock 1: sales_orders
        $soQuery = SalesOrder::query()->orderBy('id');
        if ($mode !== 'inline_commit_time_lock') {
            $soQuery->whereIn('status', ['approved', 'partially_fulfilled']);
        }
        if ($chapterId !== null) {
            $soQuery->where('chapter_id', $chapterId);
        }
        if ($soIds !== null) {
            $soQuery->whereIn('id', $soIds);
        }
        $orders = $soQuery->lockForUpdate()->get()->keyBy('id');
        $targetSoIds = $orders->keys()->all();

        $rsv01 = [];
        $rsv04 = [];
        $untouched = [];
        $emitted = [];

        if ($targetSoIds === []) {
            if ($mode !== 'inline_commit_time_lock') {
                $this->collectUntouchedRfCommitments($chapterId, $untouched);
            }

            return [
                'outcome' => 'ready',
                'evaluated_at' => $evaluatedAt->format('Y-m-d\TH:i:s.u\Z'),
                'boundary_rule_applied' => 'now >= expires_at',
                'rsv_01_outcomes' => $rsv01,
                'rsv_04_outcomes' => $rsv04,
                'untouched_commitments' => $untouched,
                'rsv_09_late_payment_routes' => [],
                'emitted_events_planned' => [],
            ];
        }

        // Canonical Lock 2: sales_order_lines
        $lines = SalesOrderLine::whereIn('so_id', $targetSoIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
        $linesById = $lines->keyBy('id');

        // Canonical Lock 3: so_stock_reservations
        $reservations = SoStockReservation::whereIn('so_id', $targetSoIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        // Canonical Lock 4: payments
        $paymentsBySo = Payment::whereIn('so_id', $targetSoIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->groupBy('so_id');

        // Canonical Lock 5: payment_credit_allocations
        $allocationsByLine = PaymentCreditAllocation::whereIn('so_id', $targetSoIds)
            ->whereHas('payment', fn ($q) => $q->where('status', 'verified'))
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->groupBy('so_line_id');

        // Canonical Lock 6: sales_invoices
        $invoicesBySo = SalesInvoice::whereIn('so_id', $targetSoIds)
            ->with(['lines', 'adjustments.lines'])
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('so_id');

        // Canonical Lock 7: financial_resolution_obligations
        $existingObligations = FinancialResolutionObligation::whereIn('so_id', $targetSoIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
        unset($existingObligations);

        if ($mode === 'inline_commit_time_lock' || ! isset($input['evaluated_at'])) {
            $evaluatedAt = CarbonImmutable::instance(now('UTC'))->utc();
        }

        $mutatedSoIds = [];
        $protectedByLine = $reservations->where('status', 'reserved_paid_protected')->groupBy('so_line_id');
        $creditByLine = [];
        $protectedQuantityByLine = [];
        $protectionBudget = [];

        // 1) Process due RSV-01 unpaid available-stock reservations (now >= rsv_01_expires_at)
        foreach ($reservations->sortBy([['created_at', 'asc'], ['id', 'asc']]) as $res) {
            $so = $orders->get($res->so_id);
            $line = $linesById->get($res->so_line_id);
            if (! $so || ! $line || ! in_array($so->status, ['approved', 'partially_fulfilled'], true)) {
                continue;
            }

            if ($res->status === 'reserved_paid_protected' || $res->status === 'backorder_replenished_protected') {
                if (! BcMath::isPositive((string) $res->quantity_active)) {
                    continue;
                }
                $pickupAt = $so->pickup_deadline_at ? CarbonImmutable::instance($so->pickup_deadline_at)->utc() : null;
                $overdue = $pickupAt !== null && $evaluatedAt->gte($pickupAt);
                if ($overdue && ! $line->pickup_overdue_alert_active) {
                    $line->update(['pickup_overdue_alert_active' => true, 'updated_at' => $evaluatedAt]);
                }
                $scale = (int) $res->quantity_scale;
                $kind = $overdue
                    ? 'so_paid_overdue_pickup'
                    : ($res->status === 'backorder_replenished_protected' ? 'so_funded_backorder' : 'so_paid_available_reservation');
                $untouched[] = [
                    'commitment_kind' => $kind,
                    'resource_id' => $so->id,
                    'line_id' => $line->id,
                    'released_quantity' => BcMath::format('0', $scale),
                    'credit_forfeited_php' => '0.00',
                    'pickup_overdue_alert_active' => $overdue,
                    'reason' => $overdue
                        ? 'Paid overdue pickup surfaces so_pickup_overdue alert without auto-expiry or forfeiture (SO-11/RSV-10).'
                        : ($kind === 'so_funded_backorder'
                            ? 'Funded SO backorder commitment remains protected.'
                            : 'Fully paid available SO reservation is protected with null expiry.'),
                ];

                continue;
            }

            if ($res->status !== 'reserved_unpaid' || $res->rsv_01_expires_at === null || ! BcMath::isPositive((string) $res->quantity_active)) {
                continue;
            }

            $expiresAt = CarbonImmutable::instance($res->rsv_01_expires_at)->utc();
            if ($evaluatedAt->lt($expiresAt)) {
                continue;
            }

            $scale = (int) $res->quantity_scale;
            $origActive = BcMath::format((string) $res->quantity_active, $scale);
            $unitPrice = BcMath::format((string) ($line->effective_unit_price_php ?? '0.00'), 2);
            $lineAllocs = $allocationsByLine->get($line->id, collect())
                ->where('purpose', 'release_coverage')
                ->filter(fn (PaymentCreditAllocation $allocation): bool => BcMath::isPositive((string) $allocation->unconsumed_release_coverage_php));

            if (! isset($protectionBudget[$line->id])) {
                $creditByLine[$line->id] = $lineAllocs->reduce(fn (string $total, PaymentCreditAllocation $allocation): string => BcMath::add($total, (string) $allocation->unconsumed_release_coverage_php), '0.00');
                $protectedQuantityByLine[$line->id] = $protectedByLine->get($line->id, collect())
                    ->reduce(fn (string $total, SoStockReservation $reservation): string => BcMath::add($total, (string) $reservation->quantity_active), '0');
                $protectionBudget[$line->id] = BcMath::max('0', BcMath::sub(
                    Stage3FinanceInput::floorQuantityForCredit($creditByLine[$line->id], $unitPrice, $scale),
                    $protectedQuantityByLine[$line->id],
                ));
            }

            $protectedQty = BcMath::min($origActive, $protectionBudget[$line->id]);
            $protectionBudget[$line->id] = BcMath::sub($protectionBudget[$line->id], $protectedQty);
            $protectedQuantityByLine[$line->id] = BcMath::add($protectedQuantityByLine[$line->id], $protectedQty);
            $releasedQty = BcMath::sub($origActive, $protectedQty);

            $usedCredit = BigDecimal::of($protectedQuantityByLine[$line->id])->multipliedBy($unitPrice);
            $retained = BigDecimal::of($creditByLine[$line->id])->minus($usedCredit)->toScale(2, RoundingMode::HalfUp);
            if ($retained->isNegative()) {
                $retained = BigDecimal::zero()->toScale(2);
            }

            $fromState = (string) ($line->demand_state ?? 'reserved_unpaid');
            $winningPaymentId = $lineAllocs->first()?->payment_id;
            $unpaidId = $res->id;

            if (BcMath::isPositive($protectedQty) && $winningPaymentId !== null) {
                $promotion = $this->transitions->promotePaidProtectedReservations(
                    $so->chapter_id,
                    $so->id,
                    [$line->id => $protectedQty],
                    $winningPaymentId,
                    $evaluatedAt,
                    $res->id,
                );
                $unpaidId = $promotion['split_unpaid_ids'][0] ?? $res->id;
            }

            if (BcMath::isPositive($releasedQty)) {
                $this->transitions->expireUnpaidReservation(
                    $so->chapter_id,
                    $unpaidId,
                    $evaluatedAt,
                    'RSV-01 unpaid 48-hour hold window elapsed without full verified payment.',
                );
                $line->refresh();
                $line->update([
                    'expiry_alert_active' => true,
                    'updated_at' => $evaluatedAt,
                ]);
            }

            $line->refresh();
            $toState = (string) ($line->demand_state ?? 'payment_hold_reservation_expired');
            $action = BcMath::comp($releasedQty, '0') === 0
                ? 'race_won_by_timely_payment'
                : (BcMath::isPositive($protectedQty) ? 'partial_floor_protected_and_unpaid_released' : 'expired_full_unpaid');

            $rsv01[] = [
                'so_id' => $so->id,
                'so_line_id' => $line->id,
                'reservation_id' => $res->id,
                'variant_id' => $res->variant_id,
                'quantity_scale' => $scale,
                'action' => $action,
                'from_demand_state' => $fromState,
                'to_demand_state' => $toState,
                'original_reserved_quantity' => $origActive,
                'protected_paid_quantity' => BcMath::format($protectedQty, $scale),
                'released_unpaid_quantity' => BcMath::format($releasedQty, $scale),
                'allocated_line_credit_php' => BcMath::format($creditByLine[$line->id], 2),
                'retained_fractional_credit_php' => BcMath::format($retained->__toString(), 2),
                'credit_forfeited_php' => '0.00',
                'protected_reservation_expires_at' => null,
                'expiry_alert_active' => (bool) $line->expiry_alert_active,
            ];

            $mutatedSoIds[$so->id] = $so;
            $emitted['stage3.sales-order.changed.v1'] = true;
        }

        // 2) Process due RSV-04 backorder funding deadlines & untouched funded backorders
        foreach ($lines as $line) {
            $so = $orders->get($line->so_id);
            if (! $so || ! in_array($so->status, ['approved', 'partially_fulfilled'], true)) {
                continue;
            }
            $scale = (int) $line->quantity_scale;

            if ($line->demand_state === 'backorder_funded') {
                $untouched[] = [
                    'commitment_kind' => 'so_funded_backorder',
                    'resource_id' => $so->id,
                    'line_id' => $line->id,
                    'released_quantity' => BcMath::format('0', $scale),
                    'credit_forfeited_php' => '0.00',
                    'pickup_overdue_alert_active' => false,
                    'reason' => 'Funded SO backorder commitment remains protected.',
                ];

                continue;
            }

            if ($line->demand_state !== 'backorder_awaiting_deposit' || $line->rsv_04_funding_expires_at === null) {
                continue;
            }

            $expiresAt = CarbonImmutable::instance($line->rsv_04_funding_expires_at)->utc();
            if ($evaluatedAt->lt($expiresAt)) {
                continue;
            }

            $approvedCost = BcMath::format((string) ($line->approved_procurement_cost_php ?? '0.00'), 2);
            $fundingAllocs = $allocationsByLine->get($line->id, collect())
                ->where('purpose', 'procurement_funding');
            $designated = '0.00';
            $orIds = [];
            $fundingIds = [];
            foreach ($fundingAllocs as $al) {
                $designated = BcMath::add($designated, (string) $al->amount_php);
                $orIds[$al->payment_id] = true;
                $fundingIds[] = $al->id;
            }
            $designated = BcMath::format($designated, 2);

            if (BcMath::isPositive($approvedCost) && BcMath::comp($designated, $approvedCost) >= 0) {
                $this->transitions->recordBackorderFundingProgress(
                    $so->chapter_id,
                    $line->id,
                    $designated,
                    $fundingIds,
                    $evaluatedAt,
                );
                $rsv04[] = [
                    'so_id' => $so->id,
                    'so_line_id' => $line->id,
                    'variant_id' => $line->variant_id,
                    'quantity_scale' => $scale,
                    'action' => 'race_won_by_timely_funding',
                    'from_demand_state' => 'backorder_awaiting_deposit',
                    'to_demand_state' => 'backorder_funded',
                    'lapsed_backorder_quantity' => BcMath::format('0', $scale),
                    'approved_procurement_cost_php' => $approvedCost,
                    'verified_designated_funding_php' => $designated,
                    'automatic_si_adjustment_posted' => false,
                    'si_adjustment_amount_php' => null,
                    'stage4_obligation' => null,
                    'credit_forfeited_php' => '0.00',
                ];
                $mutatedSoIds[$so->id] = $so;
                $emitted['stage3.sales-order.changed.v1'] = true;

                continue;
            }

            $lapsedQty = BcMath::format((string) $line->shortage_quantity, $scale);
            $updatedLine = $this->transitions->expireBackorderFundingWindow(
                $so->chapter_id,
                $line->id,
                $evaluatedAt,
                array_keys($orIds),
                'RSV-04 48-hour backorder funding window elapsed without full procurement deposit.',
                $actorId,
            );
            $updatedLine->update([
                'expiry_alert_active' => true,
                'updated_at' => $evaluatedAt,
            ]);

            $si = $invoicesBySo->get($so->id);
            $siAdjPosted = false;
            $siAdjAmount = null;
            if ($si && BcMath::isPositive($lapsedQty)) {
                $actorUser = $actorId !== null ? User::find($actorId) : null;
                $adj = SalesInvoiceWorkflow::postAutomaticNegativeAdjustment(
                    $si,
                    $line,
                    $lapsedQty,
                    'unfunded_backorder_lapse',
                    'Automatic negative SI adjustment for RSV-04 unfunded backorder lapse.',
                    $actorUser,
                    $actorId ?? $si->issued_by,
                    $evaluatedAt,
                    $this->outbox,
                );
                if ($adj !== null) {
                    $siAdjPosted = true;
                    $siAdjAmount = $adj->adjustment_amount_php;
                    $emitted['stage3.sales-invoice.changed.v1'] = true;
                }
            }

            $latestObl = null;
            if (BcMath::isPositive($designated)) {
                $oblModel = FinancialResolutionObligation::where('chapter_id', $so->chapter_id)
                    ->where('so_id', $so->id)
                    ->where('so_line_id', $line->id)
                    ->where('kind', 'partial_deposit_unfunded_lapse')
                    ->latest('created_at')
                    ->first();
                if (! $oblModel) {
                    $oblModel = $this->transitions->recordFinancialResolutionObligation(
                        $so->chapter_id,
                        $so->id,
                        $line->id,
                        'partial_deposit_unfunded_lapse',
                        $designated,
                        array_keys($orIds),
                        null,
                        null,
                        true,
                        'RSV-04 48-hour backorder funding window elapsed with partial verified deposit retained for Stage 4 resolution.',
                        $evaluatedAt,
                        $actorId,
                    );
                }
                $latestObl = SalesOrderResource::obligationArray($oblModel);
            }

            $rsv04[] = [
                'so_id' => $so->id,
                'so_line_id' => $line->id,
                'variant_id' => $line->variant_id,
                'quantity_scale' => $scale,
                'action' => BcMath::isPositive($designated) ? 'lapsed_with_partial_deposit_obligation' : 'lapsed_unfunded',
                'from_demand_state' => 'backorder_awaiting_deposit',
                'to_demand_state' => 'backorder_unfunded_lapsed',
                'lapsed_backorder_quantity' => $lapsedQty,
                'approved_procurement_cost_php' => BcMath::isPositive($approvedCost) ? $approvedCost : '0.01',
                'verified_designated_funding_php' => $designated,
                'automatic_si_adjustment_posted' => $siAdjPosted,
                'si_adjustment_amount_php' => $siAdjAmount,
                'stage4_obligation' => $latestObl,
                'credit_forfeited_php' => '0.00',
            ];
            $mutatedSoIds[$so->id] = $so;
            $emitted['stage3.sales-order.changed.v1'] = true;
        }

        unset($paymentsBySo);

        foreach ($mutatedSoIds as $so) {
            $so->refresh();
            $this->outbox->recordIntent(
                'stage3.sales-order.changed.v1',
                $so->chapter_id,
                $so->id,
                (int) $so->version,
                (int) $so->material_version,
                committedAt: $evaluatedAt,
            );
        }

        $this->collectUntouchedRfCommitments($chapterId, $untouched);

        return [
            'outcome' => 'ready',
            'evaluated_at' => $evaluatedAt->format('Y-m-d\TH:i:s.u\Z'),
            'boundary_rule_applied' => 'now >= expires_at',
            'rsv_01_outcomes' => $rsv01,
            'rsv_04_outcomes' => $rsv04,
            'untouched_commitments' => $untouched,
            'rsv_09_late_payment_routes' => [],
            'emitted_events_planned' => array_keys($emitted),
        ];
    }

    /** @param list<array<string, mixed>> $untouched */
    private function collectUntouchedRfCommitments(?string $chapterId, array &$untouched): void
    {
        $rfQuery = StockReservation::query()
            ->where(function ($q): void {
                $q->where('state', 'active')->orWhere('status', 'ACTIVE');
            })
            ->orderBy('id');
        if ($chapterId !== null) {
            $rfQuery->where('chapter_id', $chapterId);
        }

        foreach ($rfQuery->sharedLock()->get() as $rfRes) {
            $activeQty = (string) ($rfRes->active_quantity ?? $rfRes->quantity ?? '0');
            if (! BcMath::isPositive($activeQty)) {
                continue;
            }
            $scale = (int) ($rfRes->quantity_scale ?? 0);
            $untouched[] = [
                'commitment_kind' => 'rf_reservation',
                'resource_id' => $rfRes->source_id,
                'line_id' => $rfRes->rf_line_id ?? $rfRes->source_line_id,
                'released_quantity' => BcMath::format('0', $scale),
                'credit_forfeited_php' => '0.00',
                'pickup_overdue_alert_active' => false,
                'reason' => 'Internal RF reservations do not expire on SO 48-hour payment clocks (AC-08).',
            ];
        }
    }
}
