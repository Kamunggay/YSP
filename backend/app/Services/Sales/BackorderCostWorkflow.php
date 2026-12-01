<?php

declare(strict_types=1);

namespace App\Services\Sales;

use App\Exceptions\ContractException;
use App\Http\Requests\OpeningDraftInput;
use App\Http\Requests\RepfInput;
use App\Http\Requests\Stage3FinanceInput;
use App\Http\Resources\BackorderCostDecisionResource;
use App\Http\Resources\BuyerResource;
use App\Models\ActionReceipt;
use App\Models\BackorderCostApproval;
use App\Models\FinancialResolutionObligation;
use App\Models\Payment;
use App\Models\PaymentCreditAllocation;
use App\Models\SalesInvoice;
use App\Models\SalesOrder;
use App\Services\Authority\ChapterAuthority;
use App\Services\Notifications\DomainNotificationOutboxService;
use App\Services\Sales\Participants\ProcessDueSoDeadlinesParticipantInterface;
use App\Services\Shared\BcMath;
use App\Services\Shared\CanonicalJson;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class BackorderCostWorkflow
{
    public const ACTIONS = [
        'approveBackorderProcurementCost' => 'sales_orders.approve_backorder_cost',
        'resolveBackorderCostExceedance' => 'sales_orders.resolve_backorder_cost',
    ];

    public function __construct(
        private readonly DomainNotificationOutboxService $outbox,
        private readonly ProcessDueSoDeadlinesParticipantInterface $deadlines,
    ) {}

    public function approve(Request $request, string $soId, string $actionKey): JsonResponse
    {
        $soUuid = OpeningDraftInput::requireUuid($soId, 'sales order identifier');
        $input = Stage3FinanceInput::write($request, 'approveBackorderProcurementCost');

        $authority = $request->attributes->get(ChapterAuthority::class);
        $chapterId = $authority->chapter->id;
        $actor = $request->user();

        $scope = [
            'chapter_id' => $chapterId,
            'user_id' => $actor->id,
            'operation' => 'approveBackorderProcurementCost',
            'key' => $actionKey,
            'evidence_scope' => '',
        ];
        $fingerprint = CanonicalJson::sha256(['approveBackorderProcurementCost', $soUuid, $input]);
        $receipts = ActionReceipt::where($scope);

        if ($existing = (clone $receipts)->first()) {
            return $this->replay($existing, $fingerprint);
        }

        try {
            return DB::transaction(function () use ($soUuid, $input, $chapterId, $actor, $actionKey, $scope, $fingerprint, $receipts): JsonResponse {
                if ($existing = (clone $receipts)->sharedLock()->first()) {
                    return $this->replay($existing, $fingerprint);
                }

                $now = $this->evaluateDeadlines($chapterId, $soUuid);
                $so = SalesOrder::where('chapter_id', $chapterId)
                    ->whereKey($soUuid)
                    ->with(['lines'])
                    ->lockForUpdate()
                    ->first();

                if (! $so) {
                    throw new ContractException(404, 'resource_not_found', 'Sales Order not found.');
                }

                $line = $so->lines->firstWhere('id', $input['so_line_id']);
                if (! $line) {
                    throw new ContractException(404, 'resource_not_found', 'Sales Order line not found.');
                }

                $latest = BackorderCostApproval::where('chapter_id', $chapterId)
                    ->where('so_line_id', $line->id)
                    ->latest('approved_at')
                    ->lockForUpdate()
                    ->first();
                $currentDecision = $latest ? BackorderCostDecisionResource::serialize($latest) : null;

                if ((int) ($so->version ?? 1) !== (int) $input['expected_version']) {
                    throw SalesFinancePolicyResolver::conflict(
                        'version_conflict',
                        'Sales Order version changed; reload before approving backorder procurement cost.',
                        $currentDecision,
                    );
                }
                if ((int) ($so->material_version ?? 1) !== (int) $input['expected_material_version']) {
                    throw SalesFinancePolicyResolver::conflict(
                        'material_version_conflict',
                        'Sales Order material_version changed; reload before approving backorder procurement cost.',
                        $currentDecision,
                    );
                }

                if (! in_array($so->status, ['approved', 'partially_fulfilled'], true)
                    || $line->demand_state !== 'backorder_pending_cost'
                    || ! BcMath::isPositive((string) ($line->shortage_quantity ?? '0'))) {
                    throw SalesFinancePolicyResolver::conflict(
                        'invalid_transition',
                        'Backorder cost approval is only allowed when the SO line is in backorder_pending_cost.',
                        $currentDecision,
                    );
                }

                $acceptedAt = $so->acceptance_summary['accepted_at'] ?? null;
                if ($acceptedAt === null || ! BcMath::isPositive((string) $line->accepted_backorder_quantity)) {
                    throw SalesFinancePolicyResolver::conflict(
                        'invalid_transition',
                        'Backorder cost approval requires recorded buyer acceptance.',
                        $currentDecision,
                    );
                }

                $backorderQty = BcMath::format((string) $line->accepted_backorder_quantity, (int) $line->quantity_scale);
                $effectiveUnitPrice = BcMath::format((string) ($line->effective_unit_price_php ?? '0.00'), 2);
                $agreedSellingAmount = BigDecimal::of($backorderQty)
                    ->multipliedBy(BigDecimal::of($effectiveUnitPrice))
                    ->toScale(2, RoundingMode::HalfUp);
                $estimatedCost = BigDecimal::of($input['estimated_procurement_cost_php'])->toScale(2, RoundingMode::HalfUp);

                $exceeds = $estimatedCost->compareTo($agreedSellingAmount) > 0;
                $toDemandState = $exceeds ? 'backorder_cost_review_required' : 'backorder_awaiting_deposit';
                $rsv04ExpiresAt = $exceeds ? null : CarbonImmutable::parse($acceptedAt)->utc()->addHours(48);

                if ($rsv04ExpiresAt !== null && $now->gte($rsv04ExpiresAt)) {
                    throw SalesFinancePolicyResolver::conflict(
                        'invalid_transition',
                        'The recorded buyer acceptance is past its backorder funding deadline.',
                        $currentDecision,
                    );
                }

                $line->update([
                    'demand_state' => $toDemandState,
                    'approved_procurement_cost_php' => BcMath::format($estimatedCost->__toString(), 2),
                    'rsv_04_funding_expires_at' => $rsv04ExpiresAt,
                    'updated_at' => $now,
                ]);

                $newVer = (int) $so->version + 1;
                $newMatVer = (int) $so->material_version + 1;
                $so->update([
                    'version' => $newVer,
                    'material_version' => $newMatVer,
                    'updated_at' => $now,
                ]);

                $decision = BackorderCostApproval::create([
                    'id' => (string) Str::uuid(),
                    'chapter_id' => $chapterId,
                    'so_id' => $so->id,
                    'so_line_id' => $line->id,
                    'from_demand_state' => 'backorder_pending_cost',
                    'to_demand_state' => $toDemandState,
                    'agreed_selling_amount_php' => BcMath::format($agreedSellingAmount->__toString(), 2),
                    'estimated_procurement_cost_php' => BcMath::format($estimatedCost->__toString(), 2),
                    'cost_exceeds_agreed_selling_amount' => $exceeds,
                    'deposit_request_permitted' => ! $exceeds,
                    'repf_funding_gate_eligible' => false,
                    'resolution_action' => null,
                    'revised_unit_price_php' => null,
                    'revised_price_policy_id' => null,
                    'revised_price_policy_version' => null,
                    'revised_line_net_php' => null,
                    'requires_fresh_buyer_acceptance' => false,
                    'rsv_04_funding_expires_at' => $rsv04ExpiresAt,
                    'cost_basis_notes' => $input['cost_basis_notes'],
                    'supplier_quote_reference' => $input['supplier_quote_reference'] ?? null,
                    'resolution_reason' => null,
                    'approved_by' => $actor->id,
                    'approved_by_json' => BuyerResource::actor($actor, $actor->id),
                    'approved_at' => $now,
                    'resolved_by' => null,
                    'resolved_by_json' => null,
                    'resolved_at' => null,
                    'version' => $newVer,
                    'material_version' => $newMatVer,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                SalesFinancePolicyResolver::recordSoVersionAndHistory(
                    $so->fresh(),
                    'backorder_cost_approved',
                    'revised',
                    $so->status,
                    $so->status,
                    $actor->id,
                    $input['cost_basis_notes'],
                    $now,
                );

                $serialized = BackorderCostDecisionResource::serialize($decision);
                $operationId = (string) Str::uuid();

                ActionReceipt::create($scope + [
                    'id' => $operationId,
                    'fingerprint' => $fingerprint,
                    'status' => 200,
                    'result' => ['data' => [
                        'operation_id' => $operationId,
                        'chapter_id' => $chapterId,
                        'actor_id' => $actor->id,
                        'operation_name' => 'approveBackorderProcurementCost',
                        'action_key' => $actionKey,
                        'resource_kind' => 'backorder_cost_decision',
                        'resource_id' => $decision->id,
                        'committed_version' => $newVer,
                        'committed_material_version' => $newMatVer,
                        'status_code' => 200,
                        'committed_at' => $now->format('Y-m-d\TH:i:s.u\Z'),
                        'outcome' => 'committed',
                        'result' => $serialized,
                    ]],
                ]);

                $this->outbox->recordIntent(
                    'stage3.sales-order.changed.v1',
                    $chapterId,
                    $so->id,
                    $newVer,
                    $newMatVer,
                    committedAt: $now,
                );

                return response()
                    ->json(['data' => $serialized], 200, ['X-Action-Replayed' => 'false'])
                    ->header('Cache-Control', 'no-store');
            });
        } catch (UniqueConstraintViolationException $exception) {
            $existing = (clone $receipts)->sharedLock()->first();
            if ($existing === null) {
                throw $exception;
            }

            return $this->replay($existing, $fingerprint);
        }
    }

    public function resolve(Request $request, string $soId, string $actionKey): JsonResponse
    {
        $soUuid = OpeningDraftInput::requireUuid($soId, 'sales order identifier');
        $input = Stage3FinanceInput::write($request, 'resolveBackorderCostExceedance');

        $authority = $request->attributes->get(ChapterAuthority::class);
        $chapterId = $authority->chapter->id;
        $actor = $request->user();

        $scope = [
            'chapter_id' => $chapterId,
            'user_id' => $actor->id,
            'operation' => 'resolveBackorderCostExceedance',
            'key' => $actionKey,
            'evidence_scope' => '',
        ];
        $fingerprint = CanonicalJson::sha256(['resolveBackorderCostExceedance', $soUuid, $input]);
        $receipts = ActionReceipt::where($scope);

        if ($existing = (clone $receipts)->first()) {
            return $this->replay($existing, $fingerprint);
        }

        try {
            return DB::transaction(function () use ($soUuid, $input, $chapterId, $actor, $actionKey, $scope, $fingerprint, $receipts): JsonResponse {
                if ($existing = (clone $receipts)->sharedLock()->first()) {
                    return $this->replay($existing, $fingerprint);
                }

                $now = $this->evaluateDeadlines($chapterId, $soUuid);
                $so = SalesOrder::where('chapter_id', $chapterId)
                    ->whereKey($soUuid)
                    ->with(['lines'])
                    ->lockForUpdate()
                    ->first();

                if (! $so) {
                    throw new ContractException(404, 'resource_not_found', 'Sales Order not found.');
                }

                // GOV-07 independence: resolver must not be the Sales Order preparer.
                if ($so->prepared_by !== null && $so->prepared_by === $actor->id) {
                    throw new ContractException(
                        403,
                        'independence_required',
                        'Backorder cost exceedance resolution requires an actor independent of the Sales Order preparer.'
                    );
                }

                $line = $so->lines->firstWhere('id', $input['so_line_id']);
                if (! $line) {
                    throw new ContractException(404, 'resource_not_found', 'Sales Order line not found.');
                }

                $decision = BackorderCostApproval::where('chapter_id', $chapterId)
                    ->where('so_line_id', $line->id)
                    ->latest('approved_at')
                    ->lockForUpdate()
                    ->first();

                $currentDecision = $decision ? BackorderCostDecisionResource::serialize($decision) : null;

                if ((int) ($so->version ?? 1) !== (int) $input['expected_version']) {
                    throw SalesFinancePolicyResolver::conflict(
                        'version_conflict',
                        'Sales Order version changed; reload before resolving backorder cost exceedance.',
                        $currentDecision,
                    );
                }
                if ((int) ($so->material_version ?? 1) !== (int) $input['expected_material_version']) {
                    throw SalesFinancePolicyResolver::conflict(
                        'material_version_conflict',
                        'Sales Order material_version changed; reload before resolving backorder cost exceedance.',
                        $currentDecision,
                    );
                }

                if ($decision === null
                    || $line->demand_state !== 'backorder_cost_review_required'
                    || ! $decision->cost_exceeds_agreed_selling_amount
                    || $decision->resolution_action !== null) {
                    throw SalesFinancePolicyResolver::conflict(
                        'invalid_transition',
                        'Backorder cost exceedance resolution is only allowed for unresolved backorder_cost_review_required lines.',
                        $currentDecision,
                    );
                }

                $actionDecision = $input['decision'];
                $revisedUnitPrice = null;
                $revisedLineNet = null;
                $revisedPolicyId = null;
                $revisedPolicyVersion = null;
                $requiresFreshAcceptance = false;
                $toDemandState = 'canceled';
                $soFromStatus = (string) $so->status;
                $soToStatus = $soFromStatus;
                $historyAction = 'revised';

                if ($actionDecision === 'revise_terms_require_fresh_buyer_acceptance') {
                    $policies = SalesFinancePolicyResolver::lockChapterPolicies($chapterId);
                    $blockers = [];
                    $pricePolicy = SalesFinancePolicyResolver::findEffectivePolicy(
                        $policies,
                        'price',
                        'FINANCE',
                        'CataloguePricePolicyValue',
                        $line->variant_id,
                        $now,
                        $blockers,
                    );

                    if ($blockers !== [] || $pricePolicy === null) {
                        throw SalesFinancePolicyResolver::conflict(
                            'setup_blocked',
                            'Effective Stage 1 price policy is required to revise terms.',
                            $currentDecision,
                            $blockers,
                        );
                    }

                    $rawPrice = $pricePolicy->rules_json ?? $pricePolicy->value ?? null;
                    $policyJson = is_array($rawPrice)
                        ? $rawPrice
                        : json_decode((string) $rawPrice, true);
                    $policyAmount = BcMath::format((string) ($policyJson['amount'] ?? '0.00'), 2);
                    $requestedUnitPrice = BcMath::format((string) $input['revised_unit_price_php'], 2);

                    if ($pricePolicy->id !== $input['revised_price_policy_id']
                        || (int) $pricePolicy->policy_version !== (int) $input['revised_price_policy_version']
                        || BcMath::comp($policyAmount, $requestedUnitPrice) !== 0) {
                        throw OpeningDraftInput::invalidInput([
                            RepfInput::field('/revised_price_policy_id', 'Revised unit price must match the referenced effective Stage 1 price policy.'),
                        ]);
                    }

                    $backorderQty = BcMath::format((string) $line->shortage_quantity, (int) $line->quantity_scale);
                    $revisedNetDecimal = BigDecimal::of($backorderQty)
                        ->multipliedBy(BigDecimal::of($requestedUnitPrice))
                        ->toScale(2, RoundingMode::HalfUp);

                    $revisedUnitPrice = $requestedUnitPrice;
                    $revisedLineNet = BcMath::format($revisedNetDecimal->__toString(), 2);
                    $revisedPolicyId = $pricePolicy->id;
                    $revisedPolicyVersion = (int) $pricePolicy->policy_version;
                    $requiresFreshAcceptance = true;
                    $toDemandState = 'backorder_awaiting_acceptance';

                    $fullLineNet = BigDecimal::of((string) $line->ordered_quantity)
                        ->multipliedBy(BigDecimal::of($requestedUnitPrice))
                        ->toScale(2, RoundingMode::HalfUp);

                    $line->update([
                        'demand_state' => 'backorder_awaiting_acceptance',
                        'approved_unit_price_php' => $requestedUnitPrice,
                        'price_policy_id' => $revisedPolicyId,
                        'price_policy_version' => $revisedPolicyVersion,
                        'effective_unit_price_php' => $requestedUnitPrice,
                        'discount_percent' => '0.00',
                        'discount_reason' => null,
                        'line_net_php' => BcMath::format($fullLineNet->__toString(), 2),
                        'rsv_04_funding_expires_at' => null,
                        'updated_at' => $now,
                    ]);
                } else {
                    // cancel_backorder_line
                    $scale = (int) $line->quantity_scale;
                    $shortage = BcMath::format((string) $line->shortage_quantity, $scale);
                    $newCanceled = BcMath::format(BcMath::add((string) $line->canceled_quantity, $shortage), $scale);

                    $line->update([
                        'demand_state' => 'canceled',
                        'shortage_quantity' => BcMath::format('0', $scale),
                        'backordered_quantity' => BcMath::format('0', $scale),
                        'accepted_backorder_quantity' => BcMath::format('0', $scale),
                        'canceled_quantity' => $newCanceled,
                        'rsv_04_funding_expires_at' => null,
                        'updated_at' => $now,
                    ]);

                    // Record Stage 4 obligation if any verified payment credit sits on this canceled line.
                    $verifiedAllocs = PaymentCreditAllocation::where('chapter_id', $chapterId)
                        ->where('so_line_id', $line->id)
                        ->whereHas('payment', fn ($q) => $q->where('status', 'verified'))
                        ->lockForUpdate()
                        ->get();
                    $unconsumedCredit = '0.00';
                    $orIds = [];
                    foreach ($verifiedAllocs as $al) {
                        if (BcMath::isPositive((string) $al->unconsumed_release_coverage_php)) {
                            $unconsumedCredit = BcMath::add($unconsumedCredit, (string) $al->unconsumed_release_coverage_php);
                            $orIds[$al->payment_id] = true;
                        }
                    }
                    if (BcMath::isPositive($unconsumedCredit)) {
                        FinancialResolutionObligation::create([
                            'id' => (string) Str::uuid(),
                            'chapter_id' => $chapterId,
                            'so_id' => $so->id,
                            'so_line_id' => $line->id,
                            'status' => 'pending_stage4_resolution',
                            'kind' => 'funded_so_cancellation',
                            'amount_php' => BcMath::format($unconsumedCredit, 2),
                            'or_ids' => array_keys($orIds),
                            'repf_id' => null,
                            'po_id' => null,
                            'linked_demand_canceled' => true,
                            'blocks_so_closure' => true,
                            'read_only_in_stage3' => true,
                            'reason' => 'Backorder line canceled under RSV-06 cost exceedance with verified customer credit attached.',
                            'created_at' => $now,
                            'created_by' => $actor->id,
                        ]);
                        $so->blocks_so_closure = true;
                        $so->financial_resolution_status = 'pending_stage4_resolution';
                    }

                    $si = SalesInvoice::where('chapter_id', $chapterId)
                        ->where('so_id', $so->id)
                        ->with(['lines', 'adjustments.lines'])
                        ->lockForUpdate()
                        ->first();
                    if ($si !== null && BcMath::isPositive($shortage)) {
                        SalesInvoiceWorkflow::postAutomaticNegativeAdjustment(
                            $si,
                            $line,
                            $shortage,
                            'partial_cancellation',
                            $input['reason'],
                            $actor,
                            $actor->id,
                            $now,
                            $this->outbox,
                        );
                    }

                    $allLinesCanceled = $so->lines()->lockForUpdate()->get()->every(
                        fn ($l): bool => ($l->demand_state ?? '') === 'canceled'
                            || BcMath::comp((string) $l->canceled_quantity, (string) $l->ordered_quantity) >= 0
                    );
                    if ($allLinesCanceled) {
                        $soToStatus = 'canceled';
                        $so->status = 'canceled';
                        $so->canceled_by = $actor->id;
                        $so->canceled_at = $now;
                        $so->cancellation_reason = $input['reason'];
                        $historyAction = 'canceled';
                    }
                }

                $newVer = (int) $so->version + 1;
                $newMatVer = (int) $so->material_version + 1;
                $so->version = $newVer;
                $so->material_version = $newMatVer;
                $so->updated_at = $now;
                $so->save();

                $decision->update([
                    'to_demand_state' => $toDemandState,
                    'deposit_request_permitted' => false,
                    'repf_funding_gate_eligible' => false,
                    'resolution_action' => $actionDecision,
                    'revised_unit_price_php' => $revisedUnitPrice,
                    'revised_price_policy_id' => $revisedPolicyId,
                    'revised_price_policy_version' => $revisedPolicyVersion,
                    'revised_line_net_php' => $revisedLineNet,
                    'requires_fresh_buyer_acceptance' => $requiresFreshAcceptance,
                    'rsv_04_funding_expires_at' => null,
                    'resolution_reason' => $input['reason'],
                    'resolved_by' => $actor->id,
                    'resolved_by_json' => BuyerResource::actor($actor, $actor->id),
                    'resolved_at' => $now,
                    'version' => $newVer,
                    'material_version' => $newMatVer,
                    'updated_at' => $now,
                ]);

                SalesFinancePolicyResolver::recordSoVersionAndHistory(
                    $so->fresh(),
                    'backorder_cost_resolved',
                    $historyAction,
                    $soFromStatus,
                    $soToStatus,
                    $actor->id,
                    $input['reason'],
                    $now,
                );

                $serialized = BackorderCostDecisionResource::serialize($decision->fresh());
                $operationId = (string) Str::uuid();

                ActionReceipt::create($scope + [
                    'id' => $operationId,
                    'fingerprint' => $fingerprint,
                    'status' => 200,
                    'result' => ['data' => [
                        'operation_id' => $operationId,
                        'chapter_id' => $chapterId,
                        'actor_id' => $actor->id,
                        'operation_name' => 'resolveBackorderCostExceedance',
                        'action_key' => $actionKey,
                        'resource_kind' => 'backorder_cost_decision',
                        'resource_id' => $decision->id,
                        'committed_version' => $newVer,
                        'committed_material_version' => $newMatVer,
                        'status_code' => 200,
                        'committed_at' => $now->format('Y-m-d\TH:i:s.u\Z'),
                        'outcome' => 'committed',
                        'result' => $serialized,
                    ]],
                ]);

                $this->outbox->recordIntent(
                    'stage3.sales-order.changed.v1',
                    $chapterId,
                    $so->id,
                    $newVer,
                    $newMatVer,
                    committedAt: $now,
                );

                return response()
                    ->json(['data' => $serialized], 200, ['X-Action-Replayed' => 'false'])
                    ->header('Cache-Control', 'no-store');
            });
        } catch (UniqueConstraintViolationException $exception) {
            $existing = (clone $receipts)->sharedLock()->first();
            if ($existing === null) {
                throw $exception;
            }

            return $this->replay($existing, $fingerprint);
        }
    }

    private function replay(ActionReceipt $existing, string $fingerprint): JsonResponse
    {
        if (! hash_equals($existing->fingerprint, $fingerprint)) {
            throw SalesFinancePolicyResolver::conflict(
                'action_key_conflict',
                'X-Action-Key was already committed with a different canonical payload.',
                null,
            );
        }

        return response()
            ->json(['data' => $existing->result['data']['result']], $existing->status, ['X-Action-Replayed' => 'true'])
            ->header('Cache-Control', 'no-store');
    }

    private function evaluateDeadlines(string $chapterId, string $soId): CarbonImmutable
    {
        $result = $this->deadlines->processDueSoDeadlines([
            'chapter_id' => $chapterId,
            'trigger_mode' => 'inline_commit_time_lock',
            'evaluated_at' => now('UTC')->format('Y-m-d\TH:i:s.u\Z'),
            'target_so_ids' => [$soId],
            'public_http_bypass_used' => false,
            'candidate_commitments' => [],
        ]);

        return CarbonImmutable::parse($result['evaluated_at'])->utc();
    }
}
