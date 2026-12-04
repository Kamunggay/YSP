<?php

declare(strict_types=1);

namespace App\Services\Delivery;

use App\Exceptions\ContractException;
use App\Http\BrowserSessionHttp;
use App\Http\Requests\CustomerReleaseInput;
use App\Http\Requests\OpeningDraftInput;
use App\Http\Requests\RepfInput;
use App\Http\Resources\BuyerResource;
use App\Http\Resources\CustomerReleaseResource;
use App\Models\ActionReceipt;
use App\Models\CatalogueVariant;
use App\Models\CustomerRelease;
use App\Models\CustomerReleaseHistory;
use App\Models\CustomerReleaseMovement;
use App\Models\CustomerReleaseReconciliation;
use App\Models\EvidenceBinding;
use App\Models\FinancialResolutionObligation;
use App\Models\InventoryLot;
use App\Models\Payment;
use App\Models\PaymentCreditAllocation;
use App\Models\SalesInvoice;
use App\Models\SalesOrder;
use App\Models\SalesOrderLine;
use App\Models\SoReservationLotInterval;
use App\Models\SoStockReservation;
use App\Services\Authority\ChapterAuthority;
use App\Services\Evidence\Participants\CheckEvidenceBindingParticipant;
use App\Services\Inventory\CustomerReleaseStock;
use App\Services\Inventory\Participants\CustomerReleaseInventoryParticipant;
use App\Services\Notifications\DomainNotificationOutboxService;
use App\Services\Sales\Participants\CheckAndConsumeReleaseCoverageParticipantInterface;
use App\Services\Sales\Participants\ConsumeSoReservationParticipantInterface;
use App\Services\Shared\BcMath;
use App\Services\Shared\CanonicalJson;
use App\Services\Shared\ReferenceSequenceService;
use App\Services\Shared\SnapshotPage;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class CustomerReleaseService
{
    public const ACTIONS = [
        'prepareCustomerRelease' => 'customer_releases.prepare',
        'reviseCustomerRelease' => 'customer_releases.prepare',
        'cancelCustomerRelease' => 'customer_releases.prepare',
        'matchCustomerReleaseAcknowledgment' => 'customer_releases.acknowledge',
        'postCustomerRelease' => 'customer_releases.post',
        'recordCustomerReleaseReconciliation' => 'customer_releases.reconcile',
    ];

    private const PROTECTED_RESERVATION_STATUSES = [
        'reserved_paid_protected',
        'backorder_replenished_protected',
    ];

    public function __construct(
        private readonly ReferenceSequenceService $sequences,
        private readonly DomainNotificationOutboxService $outbox,
        private readonly CheckAndConsumeReleaseCoverageParticipantInterface $coverage,
        private readonly CheckEvidenceBindingParticipant $evidence,
        private readonly ConsumeSoReservationParticipantInterface $reservations,
        private readonly CustomerReleaseInventoryParticipant $inventory,
        private readonly CustomerReleaseStock $stock,
    ) {}

    public function list(Request $request, string $soId): JsonResponse
    {
        $authority = $request->attributes->get(ChapterAuthority::class);
        $chapterId = $authority->chapter->id;
        $soUuid = OpeningDraftInput::requireUuid($soId, 'sales order identifier');
        $selectors = RepfInput::selectors($request, ['limit', 'cursor', 'q', 'status', 'eligible_for']);
        $limit = $this->parseLimit($selectors['limit'] ?? null);
        $search = $this->parseSearch($selectors['q'] ?? null);
        $status = $selectors['status'] ?? null;
        $eligibleFor = $selectors['eligible_for'] ?? null;

        if ($status !== null && ! in_array($status, CustomerReleaseInput::STATUSES, true)) {
            throw new ContractException(400, 'invalid_selector', 'Unsupported customer release status selector.');
        }
        if ($eligibleFor !== null && ! in_array($eligibleFor, CustomerReleaseInput::ELIGIBLE_FOR, true)) {
            throw new ContractException(400, 'invalid_selector', 'Unsupported eligible_for selector.');
        }

        $so = SalesOrder::where('chapter_id', $chapterId)->whereKey($soUuid)->sharedLock()->first();
        if (! $so) {
            throw new ContractException(404, 'resource_not_found', 'Sales Order not found.');
        }

        $query = CustomerRelease::where('chapter_id', $chapterId)
            ->where('so_id', $so->id)
            ->orderByDesc('created_at')
            ->orderBy('id');

        if ($status !== null) {
            $query->where('status', $status);
        }

        $rows = $query->sharedLock()->get();
        $items = [];
        $canPost = $eligibleFor !== 'post' || $authority->allows('customer_releases.post');
        foreach ($canPost ? $rows : [] as $release) {
            if ($eligibleFor !== null && ! $this->isEligibleFor($release, $eligibleFor)) {
                continue;
            }
            if ($search !== null && ! $this->matchesSearch($release, $search)) {
                continue;
            }
            $items[] = CustomerReleaseResource::serialize($release);
        }

        $snapshotVersion = max(1, (int) $so->version + (int) $rows->sum(fn (CustomerRelease $r) => (int) $r->version));

        return SnapshotPage::response(
            $request,
            $chapterId,
            'customer_releases:list:'.$so->id,
            ['so_id' => $so->id, 'q' => $search, 'status' => $status, 'eligible_for' => $eligibleFor],
            $limit,
            $selectors['cursor'] ?? null,
            $items,
            $snapshotVersion,
        )->header('Cache-Control', 'no-store');
    }

    public function show(Request $request, string $releaseId): JsonResponse
    {
        RepfInput::selectors($request);
        $release = $this->findRelease($request, $releaseId, 'shared');

        return response()
            ->json(['data' => CustomerReleaseResource::serialize($release)])
            ->header('Cache-Control', 'no-store');
    }

    public function prepare(Request $request, string $soId, string $actionKey): JsonResponse
    {
        $soUuid = OpeningDraftInput::requireUuid($soId, 'sales order identifier');
        $input = CustomerReleaseInput::write($request, 'prepareCustomerRelease');

        $authority = $request->attributes->get(ChapterAuthority::class);
        $chapterId = $authority->chapter->id;
        $actor = $request->user();

        $scope = $this->actionScope($chapterId, $actor->id, 'prepareCustomerRelease', $actionKey);
        $fingerprint = CanonicalJson::sha256(['prepareCustomerRelease', $soUuid, $input]);

        return $this->mutate(
            $request,
            $scope,
            $fingerprint,
            function (string $operationId) use ($soUuid, $input, $chapterId, $actor, $scope, $fingerprint): JsonResponse {
                $now = CarbonImmutable::instance(now('UTC'))->utc();
                $so = SalesOrder::where('chapter_id', $chapterId)
                    ->whereKey($soUuid)
                    ->with(['lines', 'buyer'])
                    ->lockForUpdate()
                    ->first();

                if (! $so) {
                    throw new ContractException(404, 'resource_not_found', 'Sales Order not found.');
                }
                if ($existing = ActionReceipt::where($scope)->sharedLock()->first()) {
                    return $this->replay($existing, $fingerprint);
                }

                if ((int) $so->version !== (int) $input['expected_so_version']
                    || (int) ($so->material_version ?? 1) !== (int) $input['expected_so_material_version']) {
                    throw $this->conflict('so_version_conflict', 'Sales Order version conflict.');
                }
                if (! in_array((string) $so->status, ['approved', 'partially_fulfilled'], true)) {
                    throw $this->conflict('invalid_transition', 'Customer Releases require an approved or partially fulfilled Sales Order.');
                }

                $seq = $this->sequences->nextReference($chapterId, 'DR');
                $releaseId = (string) Str::uuid();
                $officer = BuyerResource::actor($actor, $actor->id);
                $buyerSnapshot = is_array($so->buyer_snapshot)
                    ? $so->buyer_snapshot
                    : ($so->buyer ? BuyerResource::snapshot($so->buyer) : ['buyer_id' => $so->buyer_id]);

                $built = $this->buildMaterialAndPreviewCoverage(
                    $chapterId,
                    $releaseId,
                    $seq['reference'],
                    (string) $seq['policy_id'],
                    (int) $seq['policy_version'],
                    $so,
                    $buyerSnapshot,
                    $officer,
                    $input,
                    $now,
                );

                $snapshot = [
                    'target' => ['purpose' => 'customer_dr_acknowledgment', 'record_id' => $releaseId],
                    'material_version' => 1,
                    'sha256' => CanonicalJson::sha256($built['material']),
                ];

                $release = CustomerRelease::create([
                    'id' => $releaseId,
                    'chapter_id' => $chapterId,
                    'so_id' => $so->id,
                    'so_reference' => $so->so_reference,
                    'dr_reference' => $seq['reference'],
                    'version' => 1,
                    'material_version' => 1,
                    'status' => 'prepared',
                    'handover_fence' => 'none',
                    'buyer_snapshot' => $buyerSnapshot,
                    'dr_reference_policy_id' => (string) $seq['policy_id'],
                    'dr_reference_policy_version' => (int) $seq['policy_version'],
                    'issuing_officer_json' => $officer,
                    'recipient_name' => trim((string) $input['recipient_name']),
                    'recipient_relationship' => $input['recipient_relationship'],
                    'recipient_id_presented' => $input['recipient_id_presented'],
                    'recipient_accepts_partial' => (bool) $input['recipient_accepts_partial'],
                    'so_material_version' => (int) ($so->material_version ?? 1),
                    'material_json' => $built['material'],
                    'snapshot_json' => $snapshot,
                    'handed_over_at' => $input['handed_over_at'] ? CarbonImmutable::parse($input['handed_over_at'])->utc() : null,
                    'acknowledged_at' => $input['acknowledged_at'] ? CarbonImmutable::parse($input['acknowledged_at'])->utc() : null,
                    'acknowledgment_id' => null,
                    'acknowledgment_json' => null,
                    'line_coverages_json' => $built['line_coverages'],
                    'total_merchandise_value_php' => $built['total_merchandise_value_php'],
                    'total_consumed_coverage_php' => '0.00',
                    'posting_json' => null,
                    'posted_at' => null,
                    'reconciliation_json' => null,
                    'canceled_by_json' => null,
                    'canceled_at' => null,
                    'cancellation_reason' => null,
                    'notes' => $input['notes'],
                    'created_by' => $actor->id,
                    'created_by_json' => $officer,
                    'setup_blockers_json' => [],
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                $this->recordHistory($release, 'prepared', null, 'prepared', $officer, $input['notes'], $now);

                $serialized = CustomerReleaseResource::serialize($release);
                $this->storeReceipt($scope, $fingerprint, $release, $serialized, 201, $now, $operationId);
                $this->outbox->recordIntent('stage3.customer-release.changed.v1', $chapterId, $release->id, 1, 1, committedAt: $now);

                return response()
                    ->json(['data' => $serialized], 201)
                    ->header('X-Action-Replayed', 'false')
                    ->header('Cache-Control', 'no-store');
            },
        );
    }

    public function revise(Request $request, string $releaseId, string $actionKey): JsonResponse
    {
        $input = CustomerReleaseInput::write($request, 'reviseCustomerRelease');
        $authority = $request->attributes->get(ChapterAuthority::class);
        $chapterId = $authority->chapter->id;
        $actor = $request->user();
        $releaseUuid = OpeningDraftInput::requireUuid($releaseId, 'customer release identifier');

        $scope = $this->actionScope($chapterId, $actor->id, 'reviseCustomerRelease', $actionKey);
        $fingerprint = CanonicalJson::sha256(['reviseCustomerRelease', $releaseUuid, $input]);

        return $this->mutate(
            $request,
            $scope,
            $fingerprint,
            function (string $operationId) use ($releaseUuid, $input, $chapterId, $actor, $scope, $fingerprint): JsonResponse {
                $now = CarbonImmutable::instance(now('UTC'))->utc();
                $release = CustomerRelease::where('chapter_id', $chapterId)->whereKey($releaseUuid)->lockForUpdate()->first();
                if (! $release) {
                    throw new ContractException(404, 'resource_not_found', 'Customer Release not found.');
                }
                if ($existing = ActionReceipt::where($scope)->sharedLock()->first()) {
                    return $this->replay($existing, $fingerprint);
                }

                $current = CustomerReleaseResource::serialize($release);
                if ($release->status === 'posted' || $release->handover_fence === 'committed') {
                    throw $this->conflict('already_posted', 'Posted Customer Releases cannot be revised.', $current);
                }
                if ($release->status === 'canceled') {
                    throw $this->conflict('invalid_transition', 'Canceled Customer Releases cannot be revised.', $current);
                }
                if ((int) $release->version !== (int) $input['expected_version']) {
                    throw $this->conflict('version_conflict', 'Customer Release version conflict.', $current);
                }
                if ((int) $release->material_version !== (int) $input['expected_material_version']) {
                    throw $this->conflict('material_version_conflict', 'Customer Release material version conflict.', $current);
                }

                $so = SalesOrder::where('chapter_id', $chapterId)
                    ->whereKey($release->so_id)
                    ->with(['lines', 'buyer'])
                    ->lockForUpdate()
                    ->first();
                if (! $so) {
                    throw new ContractException(404, 'resource_not_found', 'Sales Order not found.');
                }
                if ((int) $so->version !== (int) $input['expected_so_version']
                    || (int) ($so->material_version ?? 1) !== (int) $input['expected_so_material_version']) {
                    throw $this->conflict('so_version_conflict', 'Sales Order version conflict.', $current);
                }
                if (! in_array((string) $so->status, ['approved', 'partially_fulfilled'], true)) {
                    throw $this->conflict('invalid_transition', 'Sales Order is not eligible for Customer Release revision.', $current);
                }

                $officer = BuyerResource::actor($actor, $actor->id);
                $buyerSnapshot = is_array($so->buyer_snapshot) ? $so->buyer_snapshot : $release->buyer_snapshot;
                $newVersion = (int) $release->version + 1;
                $newMaterialVersion = (int) $release->material_version + 1;

                $built = $this->buildMaterialAndPreviewCoverage(
                    $chapterId,
                    $release->id,
                    $release->dr_reference,
                    $release->dr_reference_policy_id,
                    (int) $release->dr_reference_policy_version,
                    $so,
                    $buyerSnapshot,
                    $officer,
                    $input,
                    $now,
                    $current,
                );

                $fromStatus = (string) $release->status;
                $wasAcknowledged = $fromStatus === 'acknowledged';
                $toStatus = $wasAcknowledged || $fromStatus === 'invalidated' ? 'invalidated' : 'prepared';

                if ($wasAcknowledged) {
                    $this->evidence->invalidateActiveForTarget($chapterId, 'customer_dr_acknowledgment', $release->id);
                }

                $snapshot = [
                    'target' => ['purpose' => 'customer_dr_acknowledgment', 'record_id' => $release->id],
                    'material_version' => $newMaterialVersion,
                    'sha256' => CanonicalJson::sha256($built['material']),
                ];

                $release->update([
                    'version' => $newVersion,
                    'material_version' => $newMaterialVersion,
                    'status' => $toStatus,
                    'issuing_officer_json' => $officer,
                    'recipient_name' => trim((string) $input['recipient_name']),
                    'recipient_relationship' => $input['recipient_relationship'],
                    'recipient_id_presented' => $input['recipient_id_presented'],
                    'recipient_accepts_partial' => (bool) $input['recipient_accepts_partial'],
                    'so_material_version' => (int) ($so->material_version ?? 1),
                    'material_json' => $built['material'],
                    'snapshot_json' => $snapshot,
                    'handed_over_at' => $input['handed_over_at'] ? CarbonImmutable::parse($input['handed_over_at'])->utc() : null,
                    'acknowledged_at' => $input['acknowledged_at'] ? CarbonImmutable::parse($input['acknowledged_at'])->utc() : null,
                    'acknowledgment_id' => $wasAcknowledged ? null : $release->acknowledgment_id,
                    'acknowledgment_json' => $wasAcknowledged ? null : $release->acknowledgment_json,
                    'line_coverages_json' => $built['line_coverages'],
                    'total_merchandise_value_php' => $built['total_merchandise_value_php'],
                    'notes' => $input['notes'],
                    'updated_at' => $now,
                ]);

                if ($wasAcknowledged) {
                    $this->recordHistory($release, 'acknowledgment_invalidated', $fromStatus, 'invalidated', $officer, $input['reason'], $now);
                }
                $this->recordHistory($release, 'revised', $wasAcknowledged ? 'invalidated' : $fromStatus, $toStatus, $officer, $input['reason'], $now);

                $serialized = CustomerReleaseResource::serialize($release->fresh());
                $this->storeReceipt($scope, $fingerprint, $release, $serialized, 200, $now, $operationId);
                $this->outbox->recordIntent('stage3.customer-release.changed.v1', $chapterId, $release->id, $newVersion, $newMaterialVersion, committedAt: $now);

                return response()
                    ->json(['data' => $serialized])
                    ->header('X-Action-Replayed', 'false')
                    ->header('Cache-Control', 'no-store');
            },
        );
    }

    public function cancel(Request $request, string $releaseId, string $actionKey): JsonResponse
    {
        $input = CustomerReleaseInput::write($request, 'cancelCustomerRelease');
        $authority = $request->attributes->get(ChapterAuthority::class);
        $chapterId = $authority->chapter->id;
        $actor = $request->user();
        $releaseUuid = OpeningDraftInput::requireUuid($releaseId, 'customer release identifier');

        $scope = $this->actionScope($chapterId, $actor->id, 'cancelCustomerRelease', $actionKey);
        $fingerprint = CanonicalJson::sha256(['cancelCustomerRelease', $releaseUuid, $input]);

        return $this->mutate(
            $request,
            $scope,
            $fingerprint,
            function (string $operationId) use ($releaseUuid, $input, $chapterId, $actor, $scope, $fingerprint): JsonResponse {
                $now = CarbonImmutable::instance(now('UTC'))->utc();
                $release = CustomerRelease::where('chapter_id', $chapterId)->whereKey($releaseUuid)->lockForUpdate()->first();
                if (! $release) {
                    throw new ContractException(404, 'resource_not_found', 'Customer Release not found.');
                }
                if ($existing = ActionReceipt::where($scope)->sharedLock()->first()) {
                    return $this->replay($existing, $fingerprint);
                }

                $current = CustomerReleaseResource::serialize($release);
                if ($release->status === 'posted' || $release->handover_fence === 'committed') {
                    throw $this->conflict('already_posted', 'Posted Customer Releases cannot be canceled.', $current);
                }
                if ($release->status === 'canceled') {
                    throw $this->conflict('invalid_transition', 'Customer Release is already canceled.', $current);
                }
                if ((int) $release->version !== (int) $input['expected_version']) {
                    throw $this->conflict('version_conflict', 'Customer Release version conflict.', $current);
                }
                if ((int) $release->material_version !== (int) $input['expected_material_version']) {
                    throw $this->conflict('material_version_conflict', 'Customer Release material version conflict.', $current);
                }

                $officer = BuyerResource::actor($actor, $actor->id);
                $fromStatus = (string) $release->status;
                $newVersion = (int) $release->version + 1;

                $this->evidence->invalidateActiveForTarget($chapterId, 'customer_dr_acknowledgment', $release->id);

                $release->update([
                    'version' => $newVersion,
                    'status' => 'canceled',
                    'acknowledgment_id' => null,
                    'acknowledgment_json' => null,
                    'canceled_by_json' => $officer,
                    'canceled_at' => $now,
                    'cancellation_reason' => trim((string) $input['reason']),
                    'updated_at' => $now,
                ]);

                $this->recordHistory($release, 'canceled', $fromStatus, 'canceled', $officer, $input['reason'], $now);

                $serialized = CustomerReleaseResource::serialize($release->fresh());
                $this->storeReceipt($scope, $fingerprint, $release, $serialized, 200, $now, $operationId);
                $this->outbox->recordIntent(
                    'stage3.customer-release.changed.v1',
                    $chapterId,
                    $release->id,
                    $newVersion,
                    (int) $release->material_version,
                    committedAt: $now,
                );

                return response()
                    ->json(['data' => $serialized])
                    ->header('X-Action-Replayed', 'false')
                    ->header('Cache-Control', 'no-store');
            },
        );
    }

    public function matchAcknowledgment(Request $request, string $releaseId, string $actionKey): JsonResponse
    {
        $input = CustomerReleaseInput::write($request, 'matchCustomerReleaseAcknowledgment');
        $authority = $request->attributes->get(ChapterAuthority::class);
        $chapterId = $authority->chapter->id;
        $actor = $request->user();
        $releaseUuid = OpeningDraftInput::requireUuid($releaseId, 'customer release identifier');

        $scope = $this->actionScope($chapterId, $actor->id, 'matchCustomerReleaseAcknowledgment', $actionKey);
        $fingerprint = CanonicalJson::sha256(['matchCustomerReleaseAcknowledgment', $releaseUuid, $input]);

        return $this->mutate(
            $request,
            $scope,
            $fingerprint,
            function (string $operationId) use ($releaseUuid, $input, $chapterId, $actor, $scope, $fingerprint): JsonResponse {
                $now = CarbonImmutable::instance(now('UTC'))->utc();
                $release = CustomerRelease::where('chapter_id', $chapterId)->whereKey($releaseUuid)->lockForUpdate()->first();
                if (! $release) {
                    throw new ContractException(404, 'resource_not_found', 'Customer Release not found.');
                }
                if ($existing = ActionReceipt::where($scope)->sharedLock()->first()) {
                    return $this->replay($existing, $fingerprint);
                }

                $current = CustomerReleaseResource::serialize($release);
                if ($release->status === 'posted' || $release->handover_fence === 'committed') {
                    throw $this->conflict('already_posted', 'Posted Customer Releases cannot change acknowledgment.', $current);
                }
                if ($release->status === 'canceled') {
                    throw $this->conflict('invalid_transition', 'Canceled Customer Releases cannot be acknowledged.', $current);
                }
                if ((int) $release->version !== (int) $input['expected_version']) {
                    throw $this->conflict('version_conflict', 'Customer Release version conflict.', $current);
                }
                if ((int) $release->material_version !== (int) $input['expected_material_version']) {
                    throw $this->conflict('material_version_conflict', 'Customer Release material version conflict.', $current);
                }
                if (CanonicalJson::encode($input['expected_snapshot']) !== CanonicalJson::encode($this->currentEvidenceSnapshot($release, $current))) {
                    throw $this->conflict('evidence_mismatch', 'Expected snapshot does not match current Customer Release material.', $current);
                }

                if ($release->status === 'acknowledged') {
                    $this->evidence->invalidateActiveForTarget($chapterId, 'customer_dr_acknowledgment', $release->id);
                }

                $binding = $this->evidence->recordMatch(
                    $chapterId,
                    $actor->id,
                    $release->snapshot_json,
                    $input['evidence'],
                    null,
                    $release->recipient_name,
                    $input['acknowledged_at'],
                    $current,
                    $input['attachment_media_type'],
                    $input['capture_mode'] === 'canvas_signature',
                );

                $acknowledgment = [
                    'acknowledgment_id' => $binding->id,
                    'capture_mode' => $input['capture_mode'],
                    'attachment_media_type' => $input['attachment_media_type'],
                    'evidence_binding' => $binding->match_projection,
                    'canvas_stroke_metadata' => $input['canvas_stroke_metadata'],
                    'recipient_name' => $release->recipient_name,
                    'handed_over_at' => $input['handed_over_at'],
                    'acknowledged_at' => $input['acknowledged_at'],
                ];

                $fromStatus = (string) $release->status;
                $newVersion = (int) $release->version + 1;
                $officer = BuyerResource::actor($actor, $actor->id);

                $release->update([
                    'version' => $newVersion,
                    'status' => 'acknowledged',
                    'handed_over_at' => CarbonImmutable::parse($input['handed_over_at'])->utc(),
                    'acknowledged_at' => CarbonImmutable::parse($input['acknowledged_at'])->utc(),
                    'acknowledgment_id' => $binding->id,
                    'acknowledgment_json' => $acknowledgment,
                    'updated_at' => $now,
                ]);

                $this->recordHistory($release, 'acknowledgment_matched', $fromStatus, 'acknowledged', $officer, null, $now);

                $serialized = CustomerReleaseResource::serialize($release->fresh());
                $this->storeReceipt($scope, $fingerprint, $release, $serialized, 200, $now, $operationId);
                $this->outbox->recordIntent(
                    'stage3.customer-release.changed.v1',
                    $chapterId,
                    $release->id,
                    $newVersion,
                    (int) $release->material_version,
                    committedAt: $now,
                );

                return response()
                    ->json(['data' => $serialized])
                    ->header('X-Action-Replayed', 'false')
                    ->header('Cache-Control', 'no-store');
            },
        );
    }

    public function post(Request $request, string $releaseId, string $actionKey): JsonResponse
    {
        $input = CustomerReleaseInput::write($request, 'postCustomerRelease');
        $authority = $request->attributes->get(ChapterAuthority::class);
        $chapterId = $authority->chapter->id;
        $actor = $request->user();
        $releaseUuid = OpeningDraftInput::requireUuid($releaseId, 'customer release identifier');

        // Step 1: idempotency_action_receipt_and_actor_authority
        $scope = $this->actionScope($chapterId, $actor->id, 'postCustomerRelease', $actionKey);
        $fingerprint = CanonicalJson::sha256(['postCustomerRelease', $releaseUuid, $input]);

        return $this->mutate(
            $request,
            $scope,
            $fingerprint,
            function (string $operationId) use ($releaseUuid, $input, $chapterId, $actor, $scope, $fingerprint): JsonResponse {
                $now = CarbonImmutable::instance(now('UTC'))->utc();
                $nowStr = $now->format('Y-m-d\TH:i:s.u\Z');

                // Step 2: customer_release_for_update
                $release = CustomerRelease::where('chapter_id', $chapterId)->whereKey($releaseUuid)->lockForUpdate()->first();
                if (! $release) {
                    throw new ContractException(404, 'resource_not_found', 'Customer Release not found.');
                }
                if ($existing = ActionReceipt::where($scope)->sharedLock()->first()) {
                    return $this->replay($existing, $fingerprint);
                }

                $current = CustomerReleaseResource::serialize($release);
                if ($release->status === 'posted' || $release->handover_fence === 'committed') {
                    throw $this->conflict('already_posted', 'Customer Release is already posted.', $current);
                }
                if (! $this->postFenceAllowsPosting($release)) {
                    throw $this->conflict('handover_unresolved', 'Customer Release handover fence blocks posting.', $current);
                }
                if ((int) $release->version !== (int) $input['expected_version']) {
                    throw $this->conflict('version_conflict', 'Customer Release version conflict.', $current);
                }
                if ((int) $release->material_version !== (int) $input['expected_material_version']) {
                    throw $this->conflict('material_version_conflict', 'Customer Release material version conflict.', $current);
                }
                if ($release->status !== 'acknowledged' || ! is_array($release->acknowledgment_json)) {
                    throw $this->conflict('acknowledgment_missing', 'Customer Release requires a matched recipient acknowledgment.', $current);
                }
                if ((string) $release->acknowledgment_id !== (string) $input['acknowledgment_id']) {
                    throw $this->conflict('evidence_mismatch', 'Acknowledgment identifier does not match current release.', $current);
                }

                // Step 3: dr_reference_series_policy
                $this->sequences->resolveSeriesPolicy($chapterId, 'DR', required: true);

                // Step 4: check_evidence_binding
                $ack = $release->acknowledgment_json;
                $snapshot = $this->currentEvidenceSnapshot($release, $current);
                $binding = EvidenceBinding::where('chapter_id', $chapterId)
                    ->where('source_type', 'customer_dr_acknowledgment')->where('source_id', $release->id)
                    ->where('status', 'active')->whereKey($input['acknowledgment_id'])->sharedLock()->first();
                if (! $binding || $binding->recipient_name !== $release->recipient_name
                    || $binding->item_fingerprint !== $snapshot['sha256']
                    || $binding->evidence_id !== ($ack['evidence_binding']['bytes']['evidence_id'] ?? null)
                    || $binding->blob_id !== ($ack['evidence_binding']['bytes']['attachments'][0]['attachment_id'] ?? null)
                    || CanonicalJson::encode($binding->match_projection) !== CanonicalJson::encode($ack['evidence_binding'] ?? null)
                    || ($ack['acknowledgment_id'] ?? null) !== $binding->id
                    || ($ack['recipient_name'] ?? null) !== $release->recipient_name
                    || ($ack['handed_over_at'] ?? null) !== $current['handed_over_at']
                    || ($ack['acknowledged_at'] ?? null) !== $current['acknowledged_at']
                    || ($ack['acknowledged_at'] ?? null) !== ($binding->match_projection['acknowledged_at'] ?? null)
                    || ! in_array($ack['capture_mode'] ?? null, CustomerReleaseInput::CAPTURE_MODES, true)
                    || ! in_array($ack['attachment_media_type'] ?? null, CustomerReleaseInput::MEDIA_TYPES, true)) {
                    throw $this->conflict('evidence_mismatch', 'Acknowledgment does not match the current Customer Release.', $current);
                }

                $evidenceCheck = $this->evidence->verifyMatch(
                    $chapterId,
                    $actor->id,
                    $snapshot,
                    $binding->match_projection['bytes'],
                    $binding->match_projection,
                    $current,
                    $ack['attachment_media_type'],
                    $ack['capture_mode'] === 'canvas_signature',
                );

                // Step 5: sales_order_and_lines_for_update
                $so = SalesOrder::where('chapter_id', $chapterId)->whereKey($release->so_id)->lockForUpdate()->first();
                if (! $so) {
                    throw new ContractException(404, 'resource_not_found', 'Sales Order not found.');
                }
                if ((int) $so->version !== (int) $input['expected_so_version']
                    || (int) ($so->material_version ?? 1) !== (int) $input['expected_so_material_version']
                    || (int) ($so->material_version ?? 1) !== ($release->material_json['so_material_version'] ?? null)) {
                    throw $this->conflict('so_version_conflict', 'Sales Order version conflict.', $current);
                }
                if ($so->status === 'canceled' || ! in_array((string) $so->status, ['approved', 'partially_fulfilled'], true)) {
                    throw $this->conflict('invalid_transition', 'Sales Order is not eligible for Customer Release posting.', $current);
                }

                SalesOrderLine::where('so_id', $so->id)->orderBy('id')->lockForUpdate()->get();

                // Step 6: check_and_consume_release_coverage
                $materialLines = $release->material_json['lines'] ?? [];
                $coverageItems = array_map(static fn (array $ml): array => [
                    'so_line_id' => $ml['so_line_id'],
                    'required_merchandise_value_php' => $ml['batch_line_merchandise_value_php'],
                ], $materialLines);

                $coverageResult = $this->coverage->checkAndConsumeReleaseCoverage([
                    'chapter_id' => $chapterId,
                    'so_id' => $so->id,
                    'committed_at' => $nowStr,
                    'items' => $coverageItems,
                ], true);

                if (($coverageResult['outcome'] ?? null) !== 'ready') {
                    throw $this->conflict(
                        'insufficient_release_coverage',
                        'Release coverage is insufficient, unverified, or isolated to another line.',
                        $current,
                    );
                }

                // Step 7: consume_so_reservation
                $reservationItems = array_map(static fn (array $ml): array => [
                    'so_line_id' => $ml['so_line_id'],
                    'reservation_id' => $ml['reservation_id'],
                    'consume_quantity' => $ml['release_quantity'],
                    'intervals' => $ml['intervals'],
                ], $materialLines);

                $reservationResult = $this->reservations->consumeSoReservation([
                    'chapter_id' => $chapterId,
                    'so_id' => $so->id,
                    'committed_at' => $nowStr,
                    'items' => $reservationItems,
                ]);

                if (($reservationResult['outcome'] ?? null) !== 'ready') {
                    throw $this->conflict('reservation_conflict', 'Protected SO reservation could not be consumed.', $current);
                }

                // Steps 8-9: prepareCustomerReleaseInventory
                $inventoryLines = array_map(static fn (array $ml): array => [
                    'so_line_id' => $ml['so_line_id'],
                    'reservation_id' => $ml['reservation_id'],
                    'variant_id' => $ml['variant_id'],
                    'unit_id' => $ml['unit_id'],
                    'location_id' => $ml['location_id'],
                    'quantity' => $ml['release_quantity'],
                    'intervals' => $ml['intervals'],
                ], $materialLines);

                $invResult = $this->inventory->prepareCustomerReleaseInventory([
                    'chapter_id' => $chapterId,
                    'actor_id' => $actor->id,
                    'operation_id' => $operationId,
                    'release' => $current,
                    'commit_request' => $input,
                    'evidence_check' => $evidenceCheck,
                    'coverage_check' => $coverageResult,
                    'reservation_check' => $reservationResult,
                    'lines' => $inventoryLines,
                ], $now);

                if (($invResult['outcome'] ?? null) !== 'ready') {
                    $reason = $invResult['reason'] ?? 'reservation_conflict';
                    if ($reason === 'authority_denied') {
                        throw new ContractException(403, 'duty_denied', 'Current duty does not permit this action.');
                    }

                    throw $this->conflict($reason === 'stock_ineligible' ? 'reservation_conflict' : $reason, 'Customer Release inventory deduction failed.', $current);
                }

                $freshRelease = $release->fresh();
                $serialized = CustomerReleaseResource::serialize($freshRelease);
                $this->storeReceipt($scope, $fingerprint, $freshRelease, $serialized, 200, $now, $operationId);

                return response()
                    ->json(['data' => $serialized])
                    ->header('X-Action-Replayed', 'false')
                    ->header('Cache-Control', 'no-store');
            },
        );
    }

    public function readReconciliation(Request $request, string $releaseId): JsonResponse
    {
        RepfInput::selectors($request);
        $release = $this->findRelease($request, $releaseId, 'shared');
        $entries = CustomerReleaseReconciliation::where('chapter_id', $release->chapter_id)
            ->where('release_id', $release->id)
            ->orderBy('observed_at')
            ->orderBy('id')
            ->sharedLock()
            ->get()
            ->map(fn (CustomerReleaseReconciliation $r): array => CustomerReleaseResource::reconciliationArray($r))
            ->all();

        return response()
            ->json([
                'data' => [
                    'release_id' => $release->id,
                    'dr_reference' => $release->dr_reference,
                    'status' => (string) $release->status,
                    'handover_fence' => (string) $release->handover_fence,
                    'latest_reconciliation' => $release->reconciliation_json,
                    'entries' => $entries,
                ],
            ])
            ->header('Cache-Control', 'no-store');
    }

    public function recordReconciliation(Request $request, string $releaseId, string $actionKey): JsonResponse
    {
        $input = CustomerReleaseInput::write($request, 'recordCustomerReleaseReconciliation');
        $authority = $request->attributes->get(ChapterAuthority::class);
        $chapterId = $authority->chapter->id;
        $actor = $request->user();
        $releaseUuid = OpeningDraftInput::requireUuid($releaseId, 'customer release identifier');

        $scope = $this->actionScope($chapterId, $actor->id, 'recordCustomerReleaseReconciliation', $actionKey);
        $fingerprint = CanonicalJson::sha256(['recordCustomerReleaseReconciliation', $releaseUuid, $input]);

        return $this->mutate(
            $request,
            $scope,
            $fingerprint,
            function (string $operationId) use ($releaseUuid, $input, $chapterId, $actor, $scope, $fingerprint): JsonResponse {
                $now = CarbonImmutable::instance(now('UTC'))->utc();
                $release = CustomerRelease::where('chapter_id', $chapterId)->whereKey($releaseUuid)->lockForUpdate()->first();
                if (! $release) {
                    throw new ContractException(404, 'resource_not_found', 'Customer Release not found.');
                }
                if ($existing = ActionReceipt::where($scope)->sharedLock()->first()) {
                    return $this->replay($existing, $fingerprint);
                }

                $current = CustomerReleaseResource::serialize($release);
                if ((int) $release->version !== (int) $input['expected_version']) {
                    throw $this->conflict('version_conflict', 'Customer Release version conflict.', $current);
                }

                $priorRec = $release->reconciliation_json;
                if (is_array($priorRec) && in_array($priorRec['finding'] ?? '', ['committed', 'disputed'], true)) {
                    throw $this->conflict('handover_unresolved', 'Customer Release reconciliation is already terminally fenced.', $current);
                }

                $verifiedEvidence = null;
                if (is_array($input['evidence'])) {
                    $verifiedEvidence = $this->evidence->verifyCurrentBytes(
                        $chapterId,
                        $input['evidence'],
                        'customer_dr_acknowledgment',
                        static fn ($rec): bool => $rec->record_id === $release->id,
                    );
                }

                $finding = (string) $input['finding'];
                $posted = $release->status === 'posted';
                $acceptedPostOpId = null;
                if ($finding === 'committed') {
                    $acceptedPostOpId = $posted ? ActionReceipt::where('chapter_id', $chapterId)
                        ->where('operation', 'postCustomerRelease')
                        ->where('status', 200)
                        ->where('result->data->outcome', 'committed')
                        ->where('result->data->resource_id', $release->id)
                        ->sharedLock()
                        ->value('id') : null;
                    if ($acceptedPostOpId === null) {
                        throw $this->conflict('handover_unresolved', 'Customer Release has no committed post receipt.', $current);
                    }
                }

                $retryPermitted = $finding === 'no_handover' && ! $posted && $release->status !== 'canceled';
                $fenceAfter = match (true) {
                    $posted => 'committed',
                    $retryPermitted => 'retry_authorized',
                    $finding === 'no_handover' => 'none',
                    default => 'unresolved',
                };
                $officer = BuyerResource::actor($actor, $actor->id);

                $rec = CustomerReleaseReconciliation::create([
                    'id' => (string) Str::uuid(),
                    'chapter_id' => $chapterId,
                    'release_id' => $release->id,
                    'observed_by_json' => $officer,
                    'observed_at' => $now,
                    'finding' => $finding,
                    'reason' => trim((string) $input['reason']),
                    'evidence_json' => $verifiedEvidence,
                    'accepted_post_operation_id' => $acceptedPostOpId,
                    'retry_permitted' => $retryPermitted,
                    'inventory_delta' => 'none',
                ]);
                $recArray = CustomerReleaseResource::reconciliationArray($rec);

                $newVersion = (int) $release->version + 1;
                $release->update([
                    'version' => $newVersion,
                    'handover_fence' => $fenceAfter,
                    'reconciliation_json' => $recArray,
                    'updated_at' => $now,
                ]);

                $this->recordHistory($release, 'reconciled', (string) $release->status, (string) $release->status, $officer, $input['reason'], $now);

                $serialized = CustomerReleaseResource::serialize($release->fresh());
                $this->storeReceipt($scope, $fingerprint, $release, $serialized, 200, $now, $operationId);
                $this->outbox->recordIntent(
                    'stage3.customer-release.changed.v1',
                    $chapterId,
                    $release->id,
                    $newVersion,
                    (int) $release->material_version,
                    committedAt: $now,
                );

                return response()
                    ->json(['data' => $serialized])
                    ->header('X-Action-Replayed', 'false')
                    ->header('Cache-Control', 'no-store');
            },
        );
    }

    public function history(Request $request, string $releaseId): JsonResponse
    {
        $authority = $request->attributes->get(ChapterAuthority::class);
        $selectors = RepfInput::selectors($request, ['limit', 'cursor']);
        $limit = $this->parseLimit($selectors['limit'] ?? null);
        $release = $this->findRelease($request, $releaseId, 'shared');

        $entries = CustomerReleaseHistory::where('chapter_id', $authority->chapter->id)
            ->where('release_id', $release->id)
            ->orderBy('sequence_no')
            ->orderBy('id')
            ->sharedLock()
            ->get()
            ->map(fn (CustomerReleaseHistory $h): array => CustomerReleaseResource::historyArray($h))
            ->all();

        return SnapshotPage::response(
            $request,
            $authority->chapter->id,
            'customer_releases:history:'.$release->id,
            ['release_id' => $release->id],
            $limit,
            $selectors['cursor'] ?? null,
            $entries,
            (int) $release->version,
        )->header('Cache-Control', 'no-store');
    }

    public function movements(Request $request, string $releaseId): JsonResponse
    {
        $authority = $request->attributes->get(ChapterAuthority::class);
        $selectors = RepfInput::selectors($request, ['limit', 'cursor']);
        $limit = $this->parseLimit($selectors['limit'] ?? null);
        $release = $this->findRelease($request, $releaseId, 'shared');

        $items = CustomerReleaseMovement::where('chapter_id', $authority->chapter->id)
            ->where('release_id', $release->id)
            ->orderBy('posted_at')
            ->orderBy('id')
            ->sharedLock()
            ->get()
            ->map(fn (CustomerReleaseMovement $m): array => CustomerReleaseResource::movementArray($m))
            ->all();

        return SnapshotPage::response(
            $request,
            $authority->chapter->id,
            'customer_releases:movements:'.$release->id,
            ['release_id' => $release->id],
            $limit,
            $selectors['cursor'] ?? null,
            $items,
            (int) $release->version,
        )->header('Cache-Control', 'no-store');
    }

    public function related(Request $request, string $releaseId): JsonResponse
    {
        $authority = $request->attributes->get(ChapterAuthority::class);
        $chapterId = $authority->chapter->id;
        $selectors = RepfInput::selectors($request, ['limit', 'cursor']);
        $limit = $this->parseLimit($selectors['limit'] ?? null);
        $release = $this->findRelease($request, $releaseId, 'shared');

        $records = [];
        $so = SalesOrder::where('chapter_id', $chapterId)->whereKey($release->so_id)->sharedLock()->first();
        if ($so) {
            $records[] = [
                'kind' => 'sales_order',
                'id' => $so->id,
                'reference' => $so->so_reference,
                'material_version' => (int) ($so->material_version ?? 1),
                'state' => (string) $so->status,
            ];
        }

        $si = SalesInvoice::where('chapter_id', $chapterId)->where('so_id', $release->so_id)->sharedLock()->first();
        if ($si) {
            $records[] = [
                'kind' => 'sales_invoice',
                'id' => $si->id,
                'reference' => $si->si_reference,
                'material_version' => (int) $si->material_version,
                'state' => (string) $si->status,
            ];
        }

        $allocIds = [];
        foreach ($release->line_coverages_json ?? [] as $lc) {
            foreach ($lc['source_allocation_ids'] ?? [] as $aid) {
                $allocIds[] = $aid;
            }
        }
        if ($allocIds !== []) {
            $paymentIds = PaymentCreditAllocation::where('chapter_id', $chapterId)
                ->whereIn('id', array_values(array_unique($allocIds)))
                ->pluck('payment_id')
                ->unique()
                ->values()
                ->all();
            foreach (Payment::where('chapter_id', $chapterId)->whereIn('id', $paymentIds)->orderBy('id')->sharedLock()->get() as $pay) {
                $records[] = [
                    'kind' => 'payment',
                    'id' => $pay->id,
                    'reference' => $pay->or_reference,
                    'material_version' => (int) $pay->material_version,
                    'state' => (string) $pay->status,
                ];
            }
        }

        $lotIds = [];
        foreach ($release->material_json['lines'] ?? [] as $ml) {
            foreach ($ml['intervals'] ?? [] as $iv) {
                $lotIds[] = $iv['lot_id'];
            }
        }
        if ($lotIds !== []) {
            foreach (InventoryLot::where('chapter_id', $chapterId)->whereIn('id', array_values(array_unique($lotIds)))->orderBy('id')->sharedLock()->get() as $lot) {
                $records[] = [
                    'kind' => 'stock_lot',
                    'id' => $lot->id,
                    'reference' => $lot->lot_code,
                    'material_version' => (int) ($lot->material_version ?? 1),
                    'state' => strtolower((string) $lot->condition),
                ];
            }
        }

        if (is_array($release->acknowledgment_json)) {
            $evId = $release->acknowledgment_json['evidence_binding']['bytes']['evidence_id'] ?? null;
            if (is_string($evId)) {
                $records[] = [
                    'kind' => 'evidence',
                    'id' => $evId,
                    'reference' => null,
                    'material_version' => (int) $release->material_version,
                    'state' => $release->status === 'invalidated' ? 'invalidated' : 'matched',
                ];
            }
        }

        foreach (FinancialResolutionObligation::where('chapter_id', $chapterId)->where('so_id', $release->so_id)->orderBy('id')->sharedLock()->get() as $obl) {
            $records[] = [
                'kind' => 'financial_resolution_obligation',
                'id' => $obl->id,
                'reference' => null,
                'material_version' => 1,
                'state' => (string) ($obl->status ?? 'pending_stage4_resolution'),
            ];
        }

        return SnapshotPage::response(
            $request,
            $chapterId,
            'customer_releases:related:'.$release->id,
            ['release_id' => $release->id],
            $limit,
            $selectors['cursor'] ?? null,
            $records,
            (int) $release->version,
        )->header('Cache-Control', 'no-store');
    }

    public function printHtml(Request $request, string $releaseId): Response
    {
        RepfInput::selectors($request);
        $authority = $request->attributes->get(ChapterAuthority::class);
        $release = $this->findRelease($request, $releaseId, 'shared');
        $html = view('delivery.customer-release-print', [
            'release' => CustomerReleaseResource::serialize($release),
            'chapter' => (string) ($authority->chapter->name ?? $authority->chapter->code),
        ])->render();

        return response($html, 200, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Cache-Control' => 'no-store',
            'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; frame-ancestors 'none'; base-uri 'none'; form-action 'none'",
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * Validate reservation protection/intervals and preview line coverage without consuming credit.
     *
     * @param  array<string, mixed>|null  $current
     * @return array{material: array<string, mixed>, line_coverages: list<array<string, mixed>>, total_merchandise_value_php: string}
     */
    private function buildMaterialAndPreviewCoverage(
        string $chapterId,
        string $releaseId,
        string $drReference,
        string $policyId,
        int $policyVersion,
        SalesOrder $so,
        array $buyerSnapshot,
        array $officer,
        array $input,
        CarbonImmutable $now,
        ?array $current = null,
    ): array {
        $soLines = $so->lines->keyBy('id');
        $selectedLines = $input['lines'];

        $resIds = array_values(array_unique(array_column($selectedLines, 'reservation_id')));
        $reservations = SoStockReservation::where('chapter_id', $chapterId)
            ->where('so_id', $so->id)
            ->whereIn('id', $resIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        $dbIntervalsByRes = SoReservationLotInterval::where('chapter_id', $chapterId)
            ->whereIn('so_reservation_id', $resIds)
            ->where('status', 'active')
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->groupBy('so_reservation_id');

        $allLotIds = [];
        foreach ($selectedLines as $sl) {
            foreach ($sl['intervals'] as $iv) {
                $allLotIds[] = $iv['lot_id'];
            }
        }
        $lots = InventoryLot::where('chapter_id', $chapterId)
            ->whereIn('id', array_values(array_unique($allLotIds)))
            ->orderBy('id')
            ->sharedLock()
            ->get()
            ->keyBy('id');

        $variants = CatalogueVariant::whereIn('id', $soLines->pluck('variant_id')->unique()->values()->all())
            ->with('item')
            ->get()
            ->keyBy('id');

        $seenReservations = [];
        $seenLines = [];
        $materialLines = [];
        $coverageItems = [];
        $valueByLine = [];
        $totalValue = '0.00';

        foreach ($selectedLines as $sel) {
            $lineId = (string) $sel['so_line_id'];
            $resId = (string) $sel['reservation_id'];
            if (isset($seenReservations[$resId]) || isset($seenLines[$lineId])) {
                throw $this->conflict('reservation_conflict', 'Duplicate Sales Order line or reservation in release batch.', $current);
            }
            $seenReservations[$resId] = true;
            $seenLines[$lineId] = true;

            /** @var SalesOrderLine|null $soLine */
            $soLine = $soLines->get($lineId);
            /** @var SoStockReservation|null $res */
            $res = $reservations->get($resId);
            if (! $soLine || ! $res || $res->so_line_id !== $soLine->id) {
                throw $this->conflict('reservation_conflict', 'Reservation does not match Sales Order line.', $current);
            }
            if (! in_array((string) $res->status, self::PROTECTED_RESERVATION_STATUSES, true)) {
                throw $this->conflict('reservation_conflict', 'Customer Release requires paid-protected or replenished-protected reservation.', $current);
            }

            $scale = (int) $res->quantity_scale;
            $releaseQty = (string) BigDecimal::of($sel['release_quantity'])->toScale($scale, RoundingMode::Down);
            if (BigDecimal::of($sel['release_quantity'])->compareTo($releaseQty) !== 0
                || ! BcMath::isPositive($releaseQty) || BcMath::comp($releaseQty, (string) $res->quantity_active) > 0) {
                throw $this->conflict('reservation_conflict', 'Release quantity exceeds active protected reservation.', $current);
            }

            $resDbIntervals = $dbIntervalsByRes->get($resId, collect());
            $intervalSum = '0';
            $locationId = null;
            $normalizedIntervals = [];
            foreach ($sel['intervals'] as $reqInt) {
                $lot = $lots->get($reqInt['lot_id']);
                if (! $lot || $lot->variant_id !== $soLine->variant_id || $lot->unit_id !== $soLine->unit_id) {
                    throw $this->conflict('reservation_conflict', 'Release lot interval does not match line variant/unit.', $current);
                }
                $locationId ??= $lot->location_id;
                if ($lot->location_id !== $locationId) {
                    throw $this->conflict('reservation_conflict', 'Intervals for a single release line must share a stockroom location.', $current);
                }

                $reqQty = (string) BigDecimal::of($reqInt['quantity'])->toScale($scale, RoundingMode::Down);
                $reqOff = (string) BigDecimal::of($reqInt['offset_quantity'])->toScale($scale, RoundingMode::Down);
                if (! BcMath::isPositive($reqQty)
                    || BigDecimal::of($reqInt['quantity'])->compareTo($reqQty) !== 0
                    || BigDecimal::of($reqInt['offset_quantity'])->compareTo($reqOff) !== 0) {
                    throw $this->conflict('reservation_conflict', 'Release interval exceeds the approved quantity scale.', $current);
                }
                $reqEnd = BcMath::add($reqOff, $reqQty);

                $matched = $resDbIntervals->first(static function (SoReservationLotInterval $cand) use ($reqInt, $reqOff, $reqEnd): bool {
                    if ($cand->lot_id !== $reqInt['lot_id'] || $cand->basis_segment_id !== $reqInt['basis_segment_id']) {
                        return false;
                    }
                    $candRem = BcMath::sub((string) $cand->quantity, BcMath::add((string) $cand->consumed_quantity, (string) $cand->released_quantity));
                    $candStart = (string) $cand->offset_quantity;
                    $candEnd = BcMath::add($candStart, $candRem);

                    return BcMath::comp($reqOff, $candStart) >= 0 && BcMath::comp($reqEnd, $candEnd) <= 0;
                });
                if (! $matched) {
                    throw $this->conflict('reservation_conflict', 'Requested lot interval is outside protected SO reservation.', $current);
                }

                $intervalSum = BcMath::add($intervalSum, $reqQty);
                $normalizedIntervals[] = [
                    'lot_id' => $reqInt['lot_id'],
                    'basis_segment_id' => $reqInt['basis_segment_id'],
                    'offset_quantity' => $reqOff,
                    'quantity' => $reqQty,
                ];
            }

            if (BcMath::comp($intervalSum, $releaseQty) !== 0) {
                throw $this->conflict('reservation_conflict', 'Interval quantities must equal release quantity.', $current);
            }

            $unitPrice = BcMath::format((string) ($soLine->effective_unit_price_php ?? $soLine->approved_unit_price_php ?? '0.00'), 2);
            $lineValue = (string) BigDecimal::of($unitPrice)->multipliedBy($releaseQty)->toScale(2, RoundingMode::HalfUp);
            if (! BcMath::isPositive($lineValue)) {
                throw $this->conflict('insufficient_release_coverage', 'Release line merchandise value must be positive.', $current);
            }

            $variant = $variants->get($soLine->variant_id);
            $label = $variant
                ? trim(($variant->item?->name ? $variant->item->name.' - ' : '').($variant->label ?? $variant->name ?? $variant->code ?? $soLine->variant_id))
                : $soLine->variant_id;

            $materialLines[] = [
                'so_line_id' => $lineId,
                'reservation_id' => $resId,
                'reservation_status' => (string) $res->status,
                'variant_id' => $soLine->variant_id,
                'unit_id' => $soLine->unit_id,
                'quantity_scale' => $scale,
                'historical_variant_label' => mb_substr($label !== '' ? $label : $soLine->variant_id, 0, 500),
                'location_id' => (string) $locationId,
                'intervals' => $normalizedIntervals,
                'release_quantity' => $releaseQty,
                'effective_unit_price_php' => $unitPrice,
                'batch_line_merchandise_value_php' => $lineValue,
            ];

            $coverageItems[] = [
                'so_line_id' => $lineId,
                'required_merchandise_value_php' => $lineValue,
            ];
            $valueByLine[$lineId] = $lineValue;
            $totalValue = BcMath::format(BcMath::add($totalValue, $lineValue), 2);
        }

        if ($reason = $this->stock->rejection($lots, $materialLines, $now)) {
            throw $this->conflict($reason === 'stock_held' ? $reason : 'reservation_conflict', 'Selected stockroom lot intervals are unavailable.', $current);
        }

        $preview = $this->coverage->checkAndConsumeReleaseCoverage([
            'chapter_id' => $chapterId,
            'so_id' => $so->id,
            'committed_at' => $now->format('Y-m-d\TH:i:s.u\Z'),
            'items' => $coverageItems,
        ], false);

        if (($preview['outcome'] ?? null) !== 'ready') {
            throw $this->conflict(
                'insufficient_release_coverage',
                'Release coverage is insufficient, unverified, invoice-only, or isolated to another line.',
                $current,
            );
        }

        $lineCoverages = [];
        foreach ($preview['consumed_items'] ?? [] as $item) {
            $lid = $item['so_line_id'];
            $unconsumed = BcMath::format(BcMath::add((string) $item['consumed_coverage_php'], (string) $item['remaining_line_coverage_php']), 2);
            $sourceIds = $item['source_allocation_ids'] ?? [];
            if ($sourceIds === []) {
                $sourceIds = PaymentCreditAllocation::where('chapter_id', $chapterId)
                    ->where('so_id', $so->id)
                    ->where('so_line_id', $lid)
                    ->pluck('id')
                    ->all();
            }

            $lineCoverages[] = [
                'so_line_id' => $lid,
                'batch_line_merchandise_value_php' => $valueByLine[$lid],
                'unconsumed_allocated_credit_php' => $unconsumed,
                'consumed_coverage_php' => '0.00',
                'source_allocation_ids' => array_values($sourceIds),
                'includes_procurement_funding_credit' => (bool) ($item['includes_procurement_funding_credit'] ?? false),
                'double_charged' => false,
                'cross_line_credit_used' => false,
                'invoice_or_unverified_only' => false,
            ];
        }

        $material = [
            'chapter_id' => $chapterId,
            'release_id' => $releaseId,
            'dr_reference' => $drReference,
            'dr_reference_policy_id' => $policyId,
            'dr_reference_policy_version' => $policyVersion,
            'so_id' => $so->id,
            'so_reference' => $so->so_reference,
            'so_material_version' => (int) ($so->material_version ?? 1),
            'buyer_snapshot' => $buyerSnapshot,
            'issuing_officer' => $officer,
            'recipient_name' => trim((string) $input['recipient_name']),
            'recipient_relationship' => $input['recipient_relationship'],
            'recipient_id_presented' => $input['recipient_id_presented'],
            'lines' => $materialLines,
            'total_merchandise_value_php' => $totalValue,
            'recipient_accepts_partial' => (bool) $input['recipient_accepts_partial'],
        ];

        return [
            'material' => $material,
            'line_coverages' => $lineCoverages,
            'total_merchandise_value_php' => $totalValue,
        ];
    }

    private function currentEvidenceSnapshot(CustomerRelease $release, array $current): array
    {
        $snapshot = [
            'target' => ['purpose' => 'customer_dr_acknowledgment', 'record_id' => $release->id],
            'material_version' => (int) $release->material_version,
            'sha256' => CanonicalJson::sha256($release->material_json),
        ];

        if (CanonicalJson::encode($snapshot) !== CanonicalJson::encode($release->snapshot_json)
            || ($release->material_json['recipient_name'] ?? null) !== $release->recipient_name) {
            throw $this->conflict('evidence_mismatch', 'Customer Release material does not match its evidence snapshot.', $current);
        }

        return $snapshot;
    }

    private function findRelease(Request $request, string $releaseId, string $lock): CustomerRelease
    {
        $authority = $request->attributes->get(ChapterAuthority::class);
        $uuid = OpeningDraftInput::requireUuid($releaseId, 'customer release identifier');
        $query = CustomerRelease::where('chapter_id', $authority->chapter->id)->whereKey($uuid);
        $release = $lock === 'update' ? $query->lockForUpdate()->first() : $query->sharedLock()->first();

        if (! $release) {
            throw new ContractException(404, 'resource_not_found', 'Customer Release not found.');
        }

        return $release;
    }

    private function isEligibleFor(CustomerRelease $release, string $eligible): bool
    {
        $status = (string) $release->status;

        return match ($eligible) {
            'revise', 'cancel' => in_array($status, ['prepared', 'acknowledged', 'invalidated'], true),
            'acknowledge' => in_array($status, ['prepared', 'acknowledged', 'invalidated'], true),
            'post' => $status === 'acknowledged' && $release->acknowledgment_id !== null && $this->postFenceAllowsPosting($release),
            'reconcile' => ! in_array($release->reconciliation_json['finding'] ?? null, ['committed', 'disputed'], true),
            'print' => true,
            default => false,
        };
    }

    private function postFenceAllowsPosting(CustomerRelease $release): bool
    {
        return in_array($release->handover_fence, ['none', 'retry_authorized'], true);
    }

    private function matchesSearch(CustomerRelease $release, string $search): bool
    {
        $needle = mb_strtolower($search);

        return str_contains(mb_strtolower((string) $release->dr_reference), $needle)
            || str_contains(mb_strtolower((string) $release->so_reference), $needle)
            || str_contains(mb_strtolower((string) $release->recipient_name), $needle);
    }

    /** @param array<string, mixed> $actor */
    private function recordHistory(
        CustomerRelease $release,
        string $action,
        ?string $fromStatus,
        string $toStatus,
        array $actor,
        ?string $reason,
        CarbonImmutable $at,
    ): void {
        $seq = ((int) CustomerReleaseHistory::where('release_id', $release->id)->max('sequence_no')) + 1;
        CustomerReleaseHistory::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $release->chapter_id,
            'release_id' => $release->id,
            'sequence_no' => $seq,
            'version' => (int) $release->version,
            'material_version' => (int) $release->material_version,
            'action' => $action,
            'from_status' => $fromStatus,
            'to_status' => $toStatus,
            'actor_json' => $actor,
            'reason' => $reason,
            'dr_reference' => $release->dr_reference,
            'occurred_at' => $at,
        ]);
    }

    private function mutate(Request $request, array $scope, string $fingerprint, Closure $write): JsonResponse
    {
        $operationId = $request->attributes->get('customer_release_operation_id') ?? (string) Str::uuid();
        $request->attributes->set('customer_release_operation_id', $operationId);

        try {
            return DB::transaction(function () use ($request, $scope, $fingerprint, $operationId, $write): JsonResponse {
                $this->requireMutationAuthority($request, $scope['chapter_id'], $scope['user_id'], $scope['operation']);
                // A missing receipt must not lock a gap before the parent is locked.
                if ($existing = ActionReceipt::where($scope)->first()) {
                    return $this->replay($existing, $fingerprint);
                }

                return $write($operationId);
            });
        } catch (UniqueConstraintViolationException $failure) {
            // The same action key can also race on two different parent records.
            return DB::transaction(function () use ($request, $scope, $fingerprint, $failure): JsonResponse {
                $this->requireMutationAuthority($request, $scope['chapter_id'], $scope['user_id'], $scope['operation']);
                $existing = ActionReceipt::where($scope)->sharedLock()->first();
                if (! $existing) {
                    throw $failure;
                }

                return $this->replay($existing, $fingerprint);
            });
        }
    }

    private function requireMutationAuthority(Request $request, string $chapterId, string $actorId, string $operation): void
    {
        $session = BrowserSessionHttp::session($request);
        $actor = $session?->currentUser();
        if ($actor?->id !== $actorId) {
            throw new ContractException(401, 'unauthenticated', 'Sign in again.');
        }
        if ($session->next_step !== null) {
            throw new ContractException(403, 'mfa_incomplete', 'Complete authentication.');
        }

        ChapterAuthority::forChapter($actor, $chapterId)->requireAction(self::ACTIONS[$operation]);
    }

    /** @return array{chapter_id: string, user_id: string, operation: string, key: string, evidence_scope: string} */
    private function actionScope(string $chapterId, string $userId, string $operation, string $actionKey): array
    {
        return [
            'chapter_id' => $chapterId,
            'user_id' => $userId,
            'operation' => $operation,
            'key' => $actionKey,
            'evidence_scope' => '',
        ];
    }

    /**
     * @param  array<string, mixed>  $scope
     * @param  array<string, mixed>  $serialized
     */
    private function storeReceipt(
        array $scope,
        string $fingerprint,
        CustomerRelease $release,
        array $serialized,
        int $statusCode,
        CarbonImmutable $now,
        string $operationId,
    ): void {
        ActionReceipt::create($scope + [
            'id' => $operationId,
            'fingerprint' => $fingerprint,
            'status' => $statusCode,
            'result' => ['data' => [
                'operation_id' => $operationId,
                'chapter_id' => $release->chapter_id,
                'actor_id' => $scope['user_id'],
                'operation_name' => $scope['operation'],
                'action_key' => $scope['key'],
                'resource_kind' => 'customer_release',
                'resource_id' => $release->id,
                'committed_version' => (int) $release->version,
                'committed_material_version' => (int) $release->material_version,
                'status_code' => $statusCode,
                'committed_at' => $now->format('Y-m-d\TH:i:s.u\Z'),
                'outcome' => 'committed',
                'result' => $serialized,
            ]],
        ]);
    }

    private function replay(ActionReceipt $existing, string $fingerprint): JsonResponse
    {
        if (! hash_equals($existing->fingerprint, $fingerprint)) {
            throw $this->conflict('action_key_conflict', 'Action key already used with a different payload.');
        }

        return response()
            ->json(['data' => $existing->result['data']['result']], (int) $existing->status)
            ->header('X-Action-Replayed', 'true')
            ->header('Cache-Control', 'no-store');
    }

    /** @param array<string, mixed>|null $current */
    private function conflict(string $code, string $message, ?array $current = null): ContractException
    {
        return new ContractException(409, $code, $message, [
            'failed_intent_committed' => false,
            'current' => $current,
            'setup_blockers' => [],
        ]);
    }

    private function parseLimit(mixed $raw): int
    {
        if ($raw === null) {
            return 25;
        }
        if (! is_string($raw) || ! preg_match('/\A[1-9][0-9]*\z/', $raw)) {
            throw new ContractException(400, 'invalid_selector', 'Invalid limit selector.');
        }
        $val = (int) $raw;
        if ($val < 1 || $val > 100) {
            throw new ContractException(400, 'invalid_selector', 'Limit must be between 1 and 100.');
        }

        return $val;
    }

    private function parseSearch(mixed $raw): ?string
    {
        if ($raw === null) {
            return null;
        }
        $trimmed = trim((string) $raw);
        if ($trimmed === '' || mb_strlen($trimmed) > 120) {
            throw new ContractException(400, 'invalid_selector', 'Invalid search selector.');
        }

        return $trimmed;
    }
}
