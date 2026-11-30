<?php

declare(strict_types=1);

namespace App\Services\Delivery;

use App\Exceptions\ContractException;
use App\Http\Resources\CustomerReleaseResource;
use App\Models\ActionReceipt;
use App\Models\CatalogueVariant;
use App\Models\CustomerRelease;
use App\Models\CustomerReleaseHistory;
use App\Models\SalesOrder;
use App\Models\SalesOrderLine;
use App\Models\StockReservation;
use App\Models\User;
use App\Services\Notifications\DomainNotificationOutboxService;
use App\Services\Sales\ReleaseCoverageService;
use App\Services\Shared\BcMath;
use App\Services\Shared\CanonicalJson;
use App\Services\Shared\ReferenceSequenceService;
use App\Services\Stage3\Stage3Support;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class CustomerReleaseService
{
    private const PROTECTED_RESERVATION_STATES = [
        'reserved_paid_protected',
        'backorder_replenished_protected',
    ];

    public function __construct(
        private readonly ReferenceSequenceService $sequences,
        private readonly ReleaseCoverageService $releaseCoverage,
        private readonly DomainNotificationOutboxService $outbox,
    ) {}

    /** @param array<string, mixed> $input */
    public function prepare(string $chapterId, string $soId, User $actor, string $actionKey, array $input): JsonResponse
    {
        $scope = [
            'chapter_id' => $chapterId,
            'user_id' => $actor->id,
            'operation' => 'prepareCustomerRelease',
            'key' => $actionKey,
            'evidence_scope' => '',
        ];
        $fingerprint = CanonicalJson::sha256([$soId, $input]);

        return DB::transaction(function () use ($chapterId, $soId, $actor, $input, $scope, $fingerprint): JsonResponse {
            if ($existing = ActionReceipt::where($scope)->sharedLock()->first()) {
                return Stage3Support::replayResponse($existing, $fingerprint);
            }

            [$so, $soLines] = $this->lockAndVerifySo($chapterId, $soId, $input['expected_so_version'], $input['expected_so_material_version']);

            $releaseId = (string) Str::uuid();
            $actorSummary = Stage3Support::actorSummary($actor);
            [$materialLines, $lineCoverages, $totalMerchandise] = $this->resolveLinesAndCoverage($chapterId, $so, $soLines, $input['lines']);

            $allocatedDr = $this->sequences->nextReference($chapterId, 'DR');
            $now = now('UTC');
            $soRef = Stage3Support::soReference($so);
            $buyerSnapshot = Stage3Support::buyerSnapshotForSo($so);

            $material = [
                'chapter_id' => $chapterId,
                'release_id' => $releaseId,
                'dr_reference' => $allocatedDr['reference'],
                'dr_reference_policy_id' => $allocatedDr['policy_id'],
                'dr_reference_policy_version' => $allocatedDr['policy_version'],
                'so_id' => $so->id,
                'so_reference' => $soRef,
                'so_material_version' => (int) ($so->material_version ?? 1),
                'buyer_snapshot' => $buyerSnapshot,
                'issuing_officer' => $actorSummary,
                'recipient_name' => $input['recipient_name'],
                'recipient_relationship' => $input['recipient_relationship'],
                'recipient_id_presented' => $input['recipient_id_presented'],
                'lines' => $materialLines,
                'total_merchandise_value_php' => $totalMerchandise,
                'recipient_accepts_partial' => $input['recipient_accepts_partial'],
            ];
            $snapshot = [
                'target' => ['purpose' => 'customer_dr_acknowledgment', 'record_id' => $releaseId],
                'material_version' => 1,
                'sha256' => CanonicalJson::sha256($material),
            ];

            $release = CustomerRelease::create([
                'id' => $releaseId,
                'chapter_id' => $chapterId,
                'so_id' => $so->id,
                'so_reference' => $soRef,
                'dr_reference' => $allocatedDr['reference'],
                'version' => 1,
                'material_version' => 1,
                'status' => 'prepared',
                'handover_fence' => 'none',
                'buyer_snapshot' => $buyerSnapshot,
                'dr_reference_policy_id' => $allocatedDr['policy_id'],
                'dr_reference_policy_version' => $allocatedDr['policy_version'],
                'issuing_officer' => $actorSummary,
                'recipient_name' => $input['recipient_name'],
                'recipient_relationship' => $input['recipient_relationship'],
                'recipient_id_presented' => $input['recipient_id_presented'],
                'recipient_accepts_partial' => $input['recipient_accepts_partial'],
                'so_material_version' => (int) ($so->material_version ?? 1),
                'material' => $material,
                'snapshot' => $snapshot,
                'handed_over_at' => $input['handed_over_at'],
                'acknowledged_at' => $input['acknowledged_at'],
                'acknowledgment' => null,
                'line_coverages' => $lineCoverages,
                'total_merchandise_value_php' => $totalMerchandise,
                'total_consumed_coverage_php' => '0.00',
                'notes' => $input['notes'],
                'created_by' => $actorSummary,
                'setup_blockers' => [],
            ]);

            CustomerReleaseHistory::create([
                'id' => (string) Str::uuid(),
                'chapter_id' => $chapterId,
                'release_id' => $release->id,
                'sequence_no' => 1,
                'version' => 1,
                'material_version' => 1,
                'action' => 'prepared',
                'from_status' => null,
                'to_status' => 'prepared',
                'actor' => $actorSummary,
                'reason' => null,
                'dr_reference' => $release->dr_reference,
                'occurred_at' => $now,
            ]);

            $payload = ['data' => CustomerReleaseResource::format($release->refresh())];
            ActionReceipt::record($scope, $fingerprint, 201, $payload);
            $this->outbox->recordIntent('stage3.customer-release.changed.v1', $chapterId, $release->id, 1, 1);

            return response()->json($payload, 201, ['X-Action-Replayed' => 'false']);
        });
    }

    /** @param array<string, mixed> $input */
    public function revise(string $chapterId, string $releaseId, User $actor, string $actionKey, array $input): JsonResponse
    {
        $scope = [
            'chapter_id' => $chapterId,
            'user_id' => $actor->id,
            'operation' => 'reviseCustomerRelease',
            'key' => $actionKey,
            'evidence_scope' => '',
        ];
        $fingerprint = CanonicalJson::sha256([$releaseId, $input]);

        return DB::transaction(function () use ($chapterId, $releaseId, $actor, $input, $scope, $fingerprint): JsonResponse {
            if ($existing = ActionReceipt::where($scope)->sharedLock()->first()) {
                return Stage3Support::replayResponse($existing, $fingerprint);
            }

            /** @var CustomerRelease $release */
            $release = CustomerRelease::where('chapter_id', $chapterId)->whereKey($releaseId)->lockForUpdate()->first()
                ?? throw Stage3Support::notFound();
            $currentFormatted = CustomerReleaseResource::format($release);

            if ($release->status === 'posted') {
                throw Stage3Support::conflict('already_posted', 'Posted Customer Releases cannot be revised or canceled; Stage 4 return/adjustment flows are out of scope.', $currentFormatted);
            }
            if (! in_array($release->status, ['prepared', 'acknowledged', 'invalidated'], true)
                || in_array($release->handover_fence, ['committed', 'disputed'], true)) {
                throw Stage3Support::conflict('invalid_transition', 'Customer Release cannot be revised in its current state.', $currentFormatted);
            }
            if ((int) $release->version !== $input['expected_version']) {
                throw Stage3Support::conflict('version_conflict', 'Customer Release version is stale.', $currentFormatted);
            }
            if ((int) $release->material_version !== $input['expected_material_version']) {
                throw Stage3Support::conflict('material_version_conflict', 'Customer Release material version is stale.', $currentFormatted);
            }

            [$so, $soLines] = $this->lockAndVerifySo($chapterId, $release->so_id, $input['expected_so_version'], $input['expected_so_material_version'], $currentFormatted);
            [$materialLines, $lineCoverages, $totalMerchandise] = $this->resolveLinesAndCoverage($chapterId, $so, $soLines, $input['lines'], $currentFormatted);

            $fromStatus = $release->status;
            $toStatus = $fromStatus === 'acknowledged' ? 'invalidated' : $fromStatus;
            $newVersion = (int) $release->version + 1;
            $newMaterialVersion = (int) $release->material_version + 1;
            $actorSummary = Stage3Support::actorSummary($actor);
            $buyerSnapshot = Stage3Support::buyerSnapshotForSo($so);

            $material = [
                'chapter_id' => $chapterId,
                'release_id' => $release->id,
                'dr_reference' => $release->dr_reference,
                'dr_reference_policy_id' => $release->dr_reference_policy_id,
                'dr_reference_policy_version' => (int) $release->dr_reference_policy_version,
                'so_id' => $so->id,
                'so_reference' => $release->so_reference,
                'so_material_version' => (int) ($so->material_version ?? 1),
                'buyer_snapshot' => $buyerSnapshot,
                'issuing_officer' => $release->issuing_officer,
                'recipient_name' => $input['recipient_name'],
                'recipient_relationship' => $input['recipient_relationship'],
                'recipient_id_presented' => $input['recipient_id_presented'],
                'lines' => $materialLines,
                'total_merchandise_value_php' => $totalMerchandise,
                'recipient_accepts_partial' => $input['recipient_accepts_partial'],
            ];

            $release->version = $newVersion;
            $release->material_version = $newMaterialVersion;
            $release->status = $toStatus;
            $release->buyer_snapshot = $buyerSnapshot;
            $release->recipient_name = $input['recipient_name'];
            $release->recipient_relationship = $input['recipient_relationship'];
            $release->recipient_id_presented = $input['recipient_id_presented'];
            $release->recipient_accepts_partial = $input['recipient_accepts_partial'];
            $release->so_material_version = (int) ($so->material_version ?? 1);
            $release->material = $material;
            $release->snapshot = [
                'target' => ['purpose' => 'customer_dr_acknowledgment', 'record_id' => $release->id],
                'material_version' => $newMaterialVersion,
                'sha256' => CanonicalJson::sha256($material),
            ];
            $release->handed_over_at = $input['handed_over_at'];
            $release->acknowledged_at = $input['acknowledged_at'];
            if ($fromStatus === 'acknowledged') {
                $release->acknowledgment = null;
            }
            $release->line_coverages = $lineCoverages;
            $release->total_merchandise_value_php = $totalMerchandise;
            $release->total_consumed_coverage_php = '0.00';
            $release->notes = $input['notes'];
            $release->save();

            $nextSeq = (int) CustomerReleaseHistory::where('release_id', $release->id)->lockForUpdate()->max('sequence_no') + 1;
            CustomerReleaseHistory::create([
                'id' => (string) Str::uuid(),
                'chapter_id' => $chapterId,
                'release_id' => $release->id,
                'sequence_no' => $nextSeq,
                'version' => $newVersion,
                'material_version' => $newMaterialVersion,
                'action' => $fromStatus === 'acknowledged' ? 'acknowledgment_invalidated' : 'revised',
                'from_status' => $fromStatus,
                'to_status' => $toStatus,
                'actor' => $actorSummary,
                'reason' => $input['reason'],
                'dr_reference' => $release->dr_reference,
                'occurred_at' => now('UTC'),
            ]);

            $payload = ['data' => CustomerReleaseResource::format($release->refresh())];
            ActionReceipt::record($scope, $fingerprint, 200, $payload);
            $this->outbox->recordIntent('stage3.customer-release.changed.v1', $chapterId, $release->id, $newVersion, $newMaterialVersion);

            return response()->json($payload, 200, ['X-Action-Replayed' => 'false']);
        });
    }

    /** @param array{expected_version: int, expected_material_version: int, reason: string} $input */
    public function cancel(string $chapterId, string $releaseId, User $actor, string $actionKey, array $input): JsonResponse
    {
        $scope = [
            'chapter_id' => $chapterId,
            'user_id' => $actor->id,
            'operation' => 'cancelCustomerRelease',
            'key' => $actionKey,
            'evidence_scope' => '',
        ];
        $fingerprint = CanonicalJson::sha256([$releaseId, $input]);

        return DB::transaction(function () use ($chapterId, $releaseId, $actor, $input, $scope, $fingerprint): JsonResponse {
            if ($existing = ActionReceipt::where($scope)->sharedLock()->first()) {
                return Stage3Support::replayResponse($existing, $fingerprint);
            }

            /** @var CustomerRelease $release */
            $release = CustomerRelease::where('chapter_id', $chapterId)->whereKey($releaseId)->lockForUpdate()->first()
                ?? throw Stage3Support::notFound();
            $currentFormatted = CustomerReleaseResource::format($release);

            if ($release->status === 'posted') {
                throw Stage3Support::conflict('already_posted', 'Posted Customer Releases cannot be revised or canceled; Stage 4 return/adjustment flows are out of scope.', $currentFormatted);
            }
            if (! in_array($release->status, ['prepared', 'acknowledged', 'invalidated'], true)
                || in_array($release->handover_fence, ['committed', 'disputed'], true)) {
                throw Stage3Support::conflict('invalid_transition', 'Customer Release cannot be canceled in its current state.', $currentFormatted);
            }
            if ((int) $release->version !== $input['expected_version']) {
                throw Stage3Support::conflict('version_conflict', 'Customer Release version is stale.', $currentFormatted);
            }
            if ((int) $release->material_version !== $input['expected_material_version']) {
                throw Stage3Support::conflict('material_version_conflict', 'Customer Release material version is stale.', $currentFormatted);
            }

            $now = now('UTC');
            $fromStatus = $release->status;
            $newVersion = (int) $release->version + 1;
            $actorSummary = Stage3Support::actorSummary($actor);

            $release->status = 'canceled';
            $release->version = $newVersion;
            $release->canceled_by = $actorSummary;
            $release->canceled_at = $now;
            $release->cancellation_reason = $input['reason'];
            $release->save();

            $nextSeq = (int) CustomerReleaseHistory::where('release_id', $release->id)->lockForUpdate()->max('sequence_no') + 1;
            CustomerReleaseHistory::create([
                'id' => (string) Str::uuid(),
                'chapter_id' => $chapterId,
                'release_id' => $release->id,
                'sequence_no' => $nextSeq,
                'version' => $newVersion,
                'material_version' => (int) $release->material_version,
                'action' => 'canceled',
                'from_status' => $fromStatus,
                'to_status' => 'canceled',
                'actor' => $actorSummary,
                'reason' => $input['reason'],
                'dr_reference' => $release->dr_reference,
                'occurred_at' => $now,
            ]);

            $payload = ['data' => CustomerReleaseResource::format($release->refresh())];
            ActionReceipt::record($scope, $fingerprint, 200, $payload);
            $this->outbox->recordIntent(
                'stage3.customer-release.changed.v1',
                $chapterId,
                $release->id,
                $newVersion,
                (int) $release->material_version
            );

            return response()->json($payload, 200, ['X-Action-Replayed' => 'false']);
        });
    }

    /** @return array{0: SalesOrder, 1: Collection<string, SalesOrderLine>} */
    private function lockAndVerifySo(
        string $chapterId,
        string $soId,
        int $expectedSoVersion,
        int $expectedSoMaterialVersion,
        ?array $currentFormatted = null,
    ): array {
        /** @var SalesOrder $so */
        $so = SalesOrder::where('chapter_id', $chapterId)->whereKey($soId)->lockForUpdate()->first()
            ?? throw Stage3Support::notFound();

        $soLines = SalesOrderLine::where('so_id', $so->id)->orderBy('line_number')->orderBy('id')->lockForUpdate()->get()->keyBy('id');

        if (strtolower((string) $so->status) === 'canceled') {
            throw Stage3Support::conflict('invalid_transition', 'Canceled Sales Orders cannot prepare customer releases.', $currentFormatted);
        }
        if ((int) $so->version !== $expectedSoVersion) {
            throw Stage3Support::conflict('so_version_conflict', 'Sales Order version is stale.', $currentFormatted);
        }
        if ((int) ($so->material_version ?? 1) !== $expectedSoMaterialVersion) {
            throw Stage3Support::conflict('material_version_conflict', 'Sales Order material version is stale.', $currentFormatted);
        }
        if (! in_array(strtolower((string) $so->status), ['approved', 'partially_fulfilled'], true)) {
            throw Stage3Support::conflict('invalid_transition', 'Sales Order must be approved before preparing customer releases.', $currentFormatted);
        }

        return [$so, $soLines];
    }

    /**
     * Lock protected SO reservations, compute canonical merchandise values, and run preview release coverage.
     *
     * @param  Collection<string, SalesOrderLine>  $soLines
     * @param  list<array<string, mixed>>  $selectionLines
     * @return array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>, 2: string}
     */
    private function resolveLinesAndCoverage(
        string $chapterId,
        SalesOrder $so,
        $soLines,
        array $selectionLines,
        ?array $currentFormatted = null,
    ): array {
        $seenTargets = [];
        $materialLines = [];
        $coverageRequestItems = [];
        $totalMerchandise = BigDecimal::zero();

        foreach ($selectionLines as $selection) {
            $soLineId = $selection['so_line_id'];
            $reservationId = $selection['reservation_id'];
            $pairKey = "{$soLineId}:{$reservationId}";
            if (isset($seenTargets[$pairKey])) {
                throw new ContractException(422, 'invalid_input', 'Duplicate so_line_id and reservation_id selection in batch.');
            }
            $seenTargets[$pairKey] = true;

            /** @var SalesOrderLine|null $soLine */
            $soLine = $soLines->get($soLineId);
            if (! $soLine) {
                throw Stage3Support::conflict('reservation_conflict', "Sales Order line {$soLineId} does not belong to this Sales Order.", $currentFormatted);
            }

            /** @var StockReservation|null $reservation */
            $reservation = StockReservation::where('chapter_id', $chapterId)
                ->where('source_type', 'SO')
                ->where('source_id', $so->id)
                ->where('source_line_id', $soLineId)
                ->whereKey($reservationId)
                ->lockForUpdate()
                ->first();

            $resState = (string) ($reservation?->state ?: $reservation?->status ?: '');
            if (! $reservation || ! in_array($resState, self::PROTECTED_RESERVATION_STATES, true)) {
                throw Stage3Support::conflict('reservation_conflict', 'Selected SO reservation is absent or not in a protected state.', $currentFormatted);
            }

            $releaseQty = (string) $selection['release_quantity'];
            $availableQty = (string) ($reservation->active_quantity ?? $reservation->quantity);
            if (BcMath::comp($releaseQty, $availableQty, 6) > 0) {
                throw Stage3Support::conflict('reservation_conflict', 'Release quantity exceeds available protected SO reservation quantity.', $currentFormatted);
            }

            $locationId = (string) ($reservation->location_id ?: $selection['intervals'][0]['lot_id']);
            $effectivePrice = (string) ($soLine->effective_unit_price_php ?? $soLine->approved_unit_price_php ?? $soLine->unit_price);
            $lineValue = (string) BigDecimal::of($releaseQty)->multipliedBy($effectivePrice)->toScale(2, RoundingMode::HalfUp);
            if (! BigDecimal::of($lineValue)->isPositive()) {
                throw new ContractException(422, 'invalid_input', 'Batch line merchandise value must be positive.');
            }

            $variant = CatalogueVariant::whereKey($soLine->variant_id)->sharedLock()->first();
            $variantLabel = trim((string) ($variant?->label ?: $variant?->name ?: $variant?->sku ?: 'Merchandise Variant'));

            $totalMerchandise = $totalMerchandise->plus($lineValue);
            $materialLines[] = [
                'so_line_id' => $soLineId,
                'reservation_id' => $reservationId,
                'reservation_status' => $resState,
                'variant_id' => $soLine->variant_id,
                'unit_id' => $soLine->unit_id,
                'quantity_scale' => (int) ($soLine->quantity_scale ?? 0),
                'historical_variant_label' => $variantLabel,
                'location_id' => $locationId,
                'intervals' => $selection['intervals'],
                'release_quantity' => $releaseQty,
                'effective_unit_price_php' => (string) BigDecimal::of($effectivePrice)->toScale(2, RoundingMode::HalfUp),
                'batch_line_merchandise_value_php' => $lineValue,
            ];
            $coverageRequestItems[] = [
                'so_line_id' => $soLineId,
                'required_merchandise_value_php' => $lineValue,
            ];
        }

        $lineCoverages = $this->releaseCoverage->previewOrFail($chapterId, $so, $coverageRequestItems);

        return [
            $materialLines,
            $lineCoverages,
            (string) $totalMerchandise->toScale(2, RoundingMode::HalfUp),
        ];
    }
}
