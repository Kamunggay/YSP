<?php

declare(strict_types=1);

namespace App\Services\Delivery;

use App\Exceptions\ContractException;
use App\Http\Requests\OpeningDraftInput;
use App\Http\Requests\RepfInput;
use App\Models\ActionReceipt;
use App\Models\Booth;
use App\Models\BoothCheckout;
use App\Models\BoothCheckoutLine;
use App\Models\CatalogueVariant;
use App\Models\InternalRf;
use App\Models\InternalRfLine;
use App\Models\InventoryLot;
use App\Models\RfReservationAllocation;
use App\Models\StockHold;
use App\Models\StockHoldRange;
use App\Models\StockReservation;
use App\Services\Authority\ChapterAuthority;
use App\Services\Evidence\Participants\CheckEvidenceBindingParticipant;
use App\Services\Inventory\Participants\PrepareBoothCheckoutInventoryParticipant;
use App\Services\Inventory\StockEligibilityEvaluator;
use App\Services\Notifications\DomainNotificationOutboxService;
use App\Services\Shared\BcMath;
use App\Services\Shared\CanonicalJson;
use App\Services\Shared\ReferenceSequenceService;
use App\Services\Shared\SnapshotPage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class BoothCheckoutService
{
    public function __construct(
        private readonly ReferenceSequenceService $sequences,
        private readonly CheckEvidenceBindingParticipant $evidence,
        private readonly PrepareBoothCheckoutInventoryParticipant $inventory,
        private readonly StockEligibilityEvaluator $eligibility,
        private readonly DomainNotificationOutboxService $outbox,
    ) {}

    public function list(Request $request, string $boothId): JsonResponse
    {
        $authority = $request->attributes->get(ChapterAuthority::class);
        $selectors = RepfInput::selectors($request, ['limit', 'cursor']);
        $limit = BoothSupport::parseLimit($selectors['limit'] ?? null);
        $booth = $this->findBooth($authority->chapter->id, $boothId);

        $rows = BoothCheckout::where('chapter_id', $booth->chapter_id)
            ->where('booth_id', $booth->id)
            ->orderBy('created_at')
            ->orderBy('id')
            ->sharedLock()
            ->get();

        $snapshotVersion = max(1, (int) ($rows->max('version') ?? $booth->version));
        $items = $rows->map(fn (BoothCheckout $co) => $this->serialize($co))->all();

        return SnapshotPage::response($request, $authority->chapter->id, 'booth_checkouts.list', ['booth_id' => $booth->id], $limit, $selectors['cursor'] ?? null, $items, $snapshotVersion)
            ->header('Cache-Control', 'no-store');
    }

    public function show(Request $request, string $boothId, string $checkoutId): JsonResponse
    {
        RepfInput::selectors($request);
        $authority = $request->attributes->get(ChapterAuthority::class);
        $coUuid = OpeningDraftInput::requireUuid($checkoutId, 'checkout identifier');
        $booth = $this->findBooth($authority->chapter->id, $boothId);
        $co = BoothCheckout::where('chapter_id', $booth->chapter_id)->where('booth_id', $booth->id)->whereKey($coUuid)->sharedLock()->first();
        if (! $co) {
            throw new ContractException(404, 'resource_not_found', 'Booth checkout not found.');
        }

        return response()->json(['data' => $this->serialize($co)])->header('Cache-Control', 'no-store');
    }

    public function prepare(Request $request, string $boothId): JsonResponse
    {
        $actionKey = BoothSupport::requireActionKey($request);
        $actor = $request->user();
        $chapterId = $request->attributes->get(ChapterAuthority::class)->chapter->id;
        $boothUuid = OpeningDraftInput::requireUuid($boothId, 'booth identifier');
        $raw = $request->all();
        BoothSupport::rejectUnexpectedFields($raw, ['rf_id', 'expected_rf_version', 'expected_booth_version', 'lines']);
        $rfId = BoothSupport::requireUuid($raw['rf_id'] ?? null, '/rf_id', 'rf_id');
        $expectedRfVersion = $this->requireInt($raw['expected_rf_version'] ?? null, '/expected_rf_version');
        $expectedBoothVersion = $this->requireInt($raw['expected_booth_version'] ?? null, '/expected_booth_version');
        $linesInput = $this->validatePrepareLines($raw['lines'] ?? null);

        $fingerprint = CanonicalJson::sha256(['op' => 'prepareBoothCheckout', 'booth_id' => $boothUuid, 'body' => $raw]);
        $scope = BoothSupport::actionScope($chapterId, $actor->id, 'prepareBoothCheckout', $actionKey);

        if ($existing = ActionReceipt::where($scope)->first()) {
            return BoothSupport::replay($existing, $fingerprint);
        }

        return DB::transaction(function () use ($scope, $fingerprint, $chapterId, $boothUuid, $actor, $rfId, $expectedRfVersion, $expectedBoothVersion, $linesInput): JsonResponse {
            ChapterAuthority::forChapter($actor, $chapterId)->requireAction('booth_checkouts.prepare');

            $booth = Booth::where('chapter_id', $chapterId)->whereKey($boothUuid)->lockForUpdate()->first();
            if (! $booth) {
                throw new ContractException(404, 'resource_not_found', 'Booth not found.');
            }
            if ($existing = ActionReceipt::where($scope)->sharedLock()->first()) {
                return BoothSupport::replay($existing, $fingerprint);
            }
            if ((int) $booth->version !== $expectedBoothVersion) {
                throw BoothSupport::conflict('version_conflict', 'Booth version mismatch.');
            }
            if ($booth->status !== 'approved'
                || ($booth->operational_approval_json['material_version'] ?? null) !== (int) $booth->material_version
                || ($booth->financial_approval_json['material_version'] ?? null) !== (int) $booth->material_version) {
                throw BoothSupport::conflict('invalid_transition', 'Booth must hold current dual approvals before checkout preparation.');
            }
            BoothSupport::requireBoothPolicy($chapterId);
            BoothSupport::requireChapterPolicy($chapterId, 'reference_series', 'CHAPTER_HEAD', 'IssueReferenceSeriesPolicyValue');

            $rf = InternalRf::where('chapter_id', $chapterId)->whereKey($rfId)->lockForUpdate()->first();
            if (! $rf || strtolower((string) $rf->purpose) !== 'booth_checkout'
                || $rf->event_id !== $booth->event_id
                || ($rf->booth_id !== null && $rf->booth_id !== $booth->id)) {
                throw BoothSupport::conflict('reservation_ineligible', 'RF is not an eligible booth_checkout RF for this booth.');
            }
            if ((int) $rf->version !== $expectedRfVersion) {
                throw BoothSupport::conflict('version_conflict', 'RF version mismatch.');
            }
            if ($rf->status !== 'approved') {
                throw BoothSupport::conflict('invalid_transition', 'RF must be approved before booth checkout preparation.');
            }

            $rfLines = InternalRfLine::where('rf_id', $rf->id)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $resIds = array_values(array_unique(array_column($linesInput, 'reservation_id')));
            $reservations = StockReservation::where('chapter_id', $chapterId)->whereIn('id', $resIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $allocations = RfReservationAllocation::whereIn('reservation_id', $resIds)->where('status', 'active')->orderBy('id')->lockForUpdate()->get();

            $lotIds = [];
            foreach ($linesInput as $line) {
                foreach ($line['targets'] as $t) {
                    $lotIds[] = $t['stock_lot_id'];
                }
            }
            $lotIds = array_values(array_unique($lotIds));
            sort($lotIds);

            StockHold::where('chapter_id', $chapterId)->where('status', 'active')->orderBy('id')->lockForUpdate()->get();
            $activeHoldRanges = StockHoldRange::where('chapter_id', $chapterId)->whereIn('lot_id', $lotIds)
                ->whereHas('hold', fn ($q) => $q->where('status', 'active'))->get();
            $lots = InventoryLot::where('chapter_id', $chapterId)->whereIn('id', $lotIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');

            $pricesByVariant = collect($booth->prices_json ?? [])->keyBy('variant_id');
            $now = now('UTC');
            $checkoutId = (string) Str::uuid();
            $reference = $this->sequences->nextReference($chapterId, 'IS_AR', requireApprovedPolicy: true)['reference'];

            $materialLines = [];
            $lineRows = [];

            foreach ($linesInput as $lineIdx => $lineIn) {
                $rfLine = $rfLines->get($lineIn['rf_line_id']);
                /** @var StockReservation|null $res */
                $res = $reservations->get($lineIn['reservation_id']);
                if (! $rfLine || ! $res || $res->source_id !== $rf->id || $res->rf_line_id !== $rfLine->id || $res->status !== 'ACTIVE') {
                    throw BoothSupport::conflict('reservation_ineligible', 'Selected reservation does not match an active RF line reservation.');
                }
                if ((int) $res->version !== $lineIn['expected_reservation_version']) {
                    throw BoothSupport::conflict('version_conflict', 'Reservation version mismatch.');
                }
                if ((int) $res->material_version !== $lineIn['expected_reservation_material_version']) {
                    throw BoothSupport::conflict('material_version_conflict', 'Reservation material_version mismatch.');
                }

                $priceEntry = $pricesByVariant->get($rfLine->variant_id);
                if (! $priceEntry) {
                    throw BoothSupport::conflict('invalid_transition', 'Booth setup lacks an approved price for reserved variant.');
                }
                $variant = CatalogueVariant::whereKey($rfLine->variant_id)->first();
                $scale = (int) ($variant?->quantity_scale ?? 0);

                $resAllocs = $allocations->where('reservation_id', $res->id);
                $lineTotal = '0';
                $materialRangesPayload = [];
                $storedRangesPayload = [];
                $primaryLotId = null;

                foreach ($lineIn['targets'] as $targetIdx => $t) {
                    foreach (['offset_quantity', 'quantity'] as $qtyField) {
                        $frac = explode('.', $t[$qtyField], 2)[1] ?? '';
                        if (strlen($frac) > $scale) {
                            throw BoothSupport::validationError(
                                "/lines/{$lineIdx}/targets/{$targetIdx}/{$qtyField}",
                                'invalid_format',
                                "{$qtyField} precision exceeds variant quantity_scale.",
                            );
                        }
                    }

                    $lot = $lots->get($t['stock_lot_id']);
                    if (! $lot || $lot->variant_id !== $rfLine->variant_id || $lot->unit_id !== $rfLine->unit_id
                        || strtoupper($lot->condition) !== 'USABLE' || strtoupper($lot->custody) !== 'STOCKROOM') {
                        throw BoothSupport::conflict('reservation_ineligible', 'Target stock lot is not eligible USABLE STOCKROOM stock.');
                    }
                    if ((int) $lot->stock_version !== $t['expected_stock_version']) {
                        throw BoothSupport::conflict('version_conflict', 'Target lot stock_version mismatch.');
                    }
                    if ((int) $lot->material_version !== $t['expected_lot_material_version']) {
                        throw BoothSupport::conflict('material_version_conflict', 'Target lot material_version mismatch.');
                    }
                    $restrictionState = $this->eligibility->restrictionState(
                        $lot,
                        $lot->restrictions_json,
                        false,
                        'booth_custody',
                        $now,
                        $rf,
                        $rf->requesting_unit_id,
                        $booth->event_id,
                        $rf->needed_at,
                    );
                    if (! in_array($restrictionState, ['unrestricted', 'bounded'], true)) {
                        throw BoothSupport::conflict('reservation_ineligible', 'Lot restrictions exclude booth custody.');
                    }
                    foreach ($activeHoldRanges->where('lot_id', $lot->id) as $hr) {
                        if (BcMath::intervalsOverlap($t['offset_quantity'], $t['quantity'], $hr->offset_quantity, $hr->quantity)) {
                            throw BoothSupport::conflict('stock_held', 'Target range is covered by an active stock hold.');
                        }
                    }
                    if ($resAllocs->isNotEmpty()) {
                        $covered = $resAllocs->contains(function (RfReservationAllocation $al) use ($lot, $t): bool {
                            $rem = BcMath::sub((string) $al->quantity, BcMath::add((string) $al->consumed_quantity, (string) $al->released_quantity));

                            return $al->lot_id === $lot->id
                                && ($al->basis_segment_id ?? $lot->id) === $t['basis_segment_id']
                                && BcMath::intervalContains($al->offset_quantity, $rem, $t['offset_quantity'], $t['quantity']);
                        });
                        if (! $covered) {
                            throw BoothSupport::conflict('reservation_conflict', 'Target range is not covered by active RF reservation allocation.');
                        }
                    }

                    $primaryLotId ??= $lot->id;
                    $lineTotal = BcMath::add($lineTotal, $t['quantity'], $scale);
                    $materialRangesPayload[] = [
                        'stock_lot_id' => $t['stock_lot_id'],
                        'basis_segment_id' => $t['basis_segment_id'],
                        'offset_quantity' => $t['offset_quantity'],
                        'quantity' => $t['quantity'],
                    ];
                    $storedRangesPayload[] = $t;
                }

                $remainingResQty = BcMath::str((string) ($res->active_quantity ?? $res->quantity));
                if (! BcMath::isPositive($lineTotal) || BcMath::comp($lineTotal, $remainingResQty, $scale) > 0) {
                    throw BoothSupport::conflict('reservation_conflict', 'Checkout quantity exceeds remaining reserved quantity.');
                }

                $formattedQty = BcMath::format($lineTotal, $scale);
                $pricePhp = BcMath::format((string) $priceEntry['price_php'], 2);

                $materialLines[] = [
                    'reservation_id' => $res->id,
                    'rf_line_id' => $rfLine->id,
                    'lot_id' => $primaryLotId,
                    'variant_id' => $rfLine->variant_id,
                    'unit_id' => $rfLine->unit_id,
                    'reservation_material_version' => (int) $res->material_version,
                    'ranges' => $materialRangesPayload,
                    'actual_quantity' => $formattedQty,
                    'price_php' => $pricePhp,
                ];
                $lineRows[] = [
                    'id' => (string) Str::uuid(),
                    'chapter_id' => $chapterId,
                    'checkout_id' => $checkoutId,
                    'rf_line_id' => $rfLine->id,
                    'reservation_id' => $res->id,
                    'lot_id' => $primaryLotId,
                    'variant_id' => $rfLine->variant_id,
                    'unit_id' => $rfLine->unit_id,
                    'reservation_material_version' => (int) $res->material_version,
                    'ranges_json' => $storedRangesPayload,
                    'actual_quantity' => $formattedQty,
                    'price_php' => $pricePhp,
                ];
            }

            $material = [
                'chapter_id' => $chapterId,
                'booth_id' => $booth->id,
                'event_id' => $booth->event_id,
                'checkout_id' => $checkoutId,
                'rf_id' => $rf->id,
                'reference' => $reference,
                'custodian_id' => $booth->custodian_id,
                'lines' => $materialLines,
            ];
            $sha256 = CanonicalJson::sha256($material);
            $snapshot = [
                'target' => ['purpose' => 'booth_checkout_acknowledgment', 'record_id' => $checkoutId],
                'material_version' => 1,
                'sha256' => $sha256,
            ];

            $checkout = BoothCheckout::create([
                'id' => $checkoutId,
                'chapter_id' => $chapterId,
                'booth_id' => $booth->id,
                'rf_id' => $rf->id,
                'reference' => $reference,
                'status' => 'prepared',
                'version' => 1,
                'material_version' => 1,
                'prepared_by' => $actor->id,
                'custodian_id' => $booth->custodian_id,
                'material_json' => $material,
                'snapshot_json' => $snapshot,
                'snapshot_sha256' => $sha256,
            ]);
            foreach ($lineRows as $lr) {
                BoothCheckoutLine::create($lr);
            }

            $serialized = $this->serialize($checkout);
            BoothSupport::storeReceipt($scope, $fingerprint, 'booth_checkout', $checkout->id, 1, 1, $serialized, 201, $now, (string) Str::uuid());
            $this->outbox->recordIntent('stage4.booth.changed.v1', $chapterId, $booth->id, (int) $booth->version, (int) $booth->material_version, committedAt: $now);

            return BoothSupport::createdOrOk($serialized, 201);
        });
    }

    public function matchAcknowledgment(Request $request, string $boothId, string $checkoutId): JsonResponse
    {
        $actionKey = BoothSupport::requireActionKey($request);
        $actor = $request->user();
        $chapterId = $request->attributes->get(ChapterAuthority::class)->chapter->id;
        $boothUuid = OpeningDraftInput::requireUuid($boothId, 'booth identifier');
        $coUuid = OpeningDraftInput::requireUuid($checkoutId, 'checkout identifier');

        $raw = $request->all();
        BoothSupport::rejectUnexpectedFields($raw, ['expected_version', 'mode', 'recipient_id', 'acknowledged_at', 'snapshot', 'bytes']);
        $expectedVersion = $this->requireInt($raw['expected_version'] ?? null, '/expected_version');
        $mode = $raw['mode'] ?? null;
        if (! in_array($mode, ['canvas_signature', 'signed_paper_scan'], true)) {
            throw BoothSupport::validationError('/mode', 'invalid_format', 'mode must be canvas_signature or signed_paper_scan.');
        }
        $recipientId = BoothSupport::requireUuid($raw['recipient_id'] ?? null, '/recipient_id', 'recipient_id');
        $acknowledgedAt = BoothSupport::parseUtcInstant($raw['acknowledged_at'] ?? null, '/acknowledged_at');
        if (! is_array($raw['snapshot'] ?? null) || ! is_array($raw['bytes'] ?? null)) {
            throw BoothSupport::validationError('/snapshot', 'required', 'snapshot and bytes are required.');
        }

        $fingerprint = CanonicalJson::sha256(['op' => 'matchBoothCheckoutAcknowledgment', 'booth_id' => $boothUuid, 'checkout_id' => $coUuid, 'body' => $raw]);
        $scope = BoothSupport::actionScope($chapterId, $actor->id, 'matchBoothCheckoutAcknowledgment', $actionKey);

        if ($existing = ActionReceipt::where($scope)->first()) {
            return BoothSupport::replay($existing, $fingerprint);
        }

        return DB::transaction(function () use ($scope, $fingerprint, $chapterId, $boothUuid, $coUuid, $actor, $expectedVersion, $mode, $recipientId, $acknowledgedAt, $raw): JsonResponse {
            ChapterAuthority::forChapter($actor, $chapterId)->requireAction('booth_checkouts.acknowledge');

            $booth = Booth::where('chapter_id', $chapterId)->whereKey($boothUuid)->lockForUpdate()->first();
            $checkout = $booth ? BoothCheckout::where('chapter_id', $chapterId)->where('booth_id', $booth->id)->whereKey($coUuid)->lockForUpdate()->first() : null;
            if (! $booth || ! $checkout) {
                throw new ContractException(404, 'resource_not_found', 'Booth checkout not found.');
            }
            if ($actor->id !== $checkout->custodian_id) {
                throw new ContractException(403, 'duty_denied', 'Only the assigned booth custodian may acknowledge this checkout.');
            }
            if ($existing = ActionReceipt::where($scope)->sharedLock()->first()) {
                return BoothSupport::replay($existing, $fingerprint);
            }
            if ((int) $checkout->version !== $expectedVersion) {
                throw BoothSupport::conflict('version_conflict', 'Checkout version mismatch.', $this->serialize($checkout));
            }
            if ($checkout->status !== 'prepared') {
                throw BoothSupport::conflict('invalid_transition', 'Checkout is not in prepared status.', $this->serialize($checkout));
            }
            if ($recipientId !== $checkout->custodian_id) {
                throw BoothSupport::conflict('evidence_mismatch', 'recipient_id must match the assigned booth custodian.', $this->serialize($checkout));
            }

            $mediaType = $mode === 'canvas_signature' ? 'image/png' : null;
            $canvas = $mode === 'canvas_signature';
            $binding = $this->evidence->recordMatch(
                $chapterId,
                $actor->id,
                $raw['snapshot'],
                $raw['bytes'],
                $recipientId,
                $recipientId,
                BoothSupport::formatUtc($acknowledgedAt),
                $this->serialize($checkout),
                $mediaType,
                $canvas,
            );

            $now = now('UTC');
            $checkout->status = 'acknowledgment_matched';
            $checkout->acknowledgment_mode = $mode;
            $checkout->acknowledgment_id = $binding->id;
            $checkout->acknowledgment_json = $binding->match_projection;
            $checkout->version += 1;
            $checkout->save();

            $serialized = $this->serialize($checkout);
            BoothSupport::storeReceipt($scope, $fingerprint, 'booth_checkout', $checkout->id, (int) $checkout->version, (int) $checkout->material_version, $serialized, 200, $now, (string) Str::uuid());
            $this->outbox->recordIntent('stage4.booth.changed.v1', $chapterId, $booth->id, (int) $booth->version, (int) $booth->material_version, committedAt: $now);

            return BoothSupport::createdOrOk($serialized, 200);
        });
    }

    public function post(Request $request, string $boothId, string $checkoutId): JsonResponse
    {
        $actionKey = BoothSupport::requireActionKey($request);
        $actor = $request->user();
        $chapterId = $request->attributes->get(ChapterAuthority::class)->chapter->id;
        $boothUuid = OpeningDraftInput::requireUuid($boothId, 'booth identifier');
        $coUuid = OpeningDraftInput::requireUuid($checkoutId, 'checkout identifier');

        $raw = $request->all();
        BoothSupport::rejectUnexpectedFields($raw, ['expected_version']);
        $expectedVersion = $this->requireInt($raw['expected_version'] ?? null, '/expected_version');

        $fingerprint = CanonicalJson::sha256(['op' => 'postBoothCheckout', 'booth_id' => $boothUuid, 'checkout_id' => $coUuid, 'expected_version' => $expectedVersion]);
        $scope = BoothSupport::actionScope($chapterId, $actor->id, 'postBoothCheckout', $actionKey);

        if ($existing = ActionReceipt::where($scope)->first()) {
            return BoothSupport::replay($existing, $fingerprint);
        }

        return DB::transaction(function () use ($scope, $fingerprint, $chapterId, $boothUuid, $coUuid, $actor, $expectedVersion): JsonResponse {
            ChapterAuthority::forChapter($actor, $chapterId)->requireAction('booth_checkouts.post');

            // 1. Lock Booth
            $booth = Booth::where('chapter_id', $chapterId)->whereKey($boothUuid)->lockForUpdate()->first();
            if (! $booth) {
                throw new ContractException(404, 'resource_not_found', 'Booth not found.');
            }

            // 2. Lock BoothCheckout
            $checkout = BoothCheckout::where('chapter_id', $chapterId)->where('booth_id', $booth->id)->whereKey($coUuid)->lockForUpdate()->first();
            if (! $checkout) {
                throw new ContractException(404, 'resource_not_found', 'Booth checkout not found.');
            }
            if ($existing = ActionReceipt::where($scope)->sharedLock()->first()) {
                return BoothSupport::replay($existing, $fingerprint);
            }
            if ($checkout->status === 'posted' || $checkout->inventory_posting_id !== null) {
                throw BoothSupport::conflict('already_posted', 'Booth checkout has already been posted.', $this->serialize($checkout));
            }
            if ((int) $checkout->version !== $expectedVersion) {
                throw BoothSupport::conflict('version_conflict', 'Checkout version mismatch.', $this->serialize($checkout));
            }
            if ($checkout->status !== 'acknowledgment_matched') {
                throw BoothSupport::conflict('acknowledgment_missing', 'Booth checkout requires matched acknowledgment before posting.', $this->serialize($checkout));
            }
            if ($booth->status !== 'approved'
                || ($booth->operational_approval_json['material_version'] ?? null) !== (int) $booth->material_version
                || ($booth->financial_approval_json['material_version'] ?? null) !== (int) $booth->material_version) {
                throw BoothSupport::conflict('invalid_transition', 'Booth must remain approved before checkout posting.', $this->serialize($checkout));
            }
            BoothSupport::requireBoothPolicy($chapterId);
            BoothSupport::requireChapterPolicy($chapterId, 'reference_series', 'CHAPTER_HEAD', 'IssueReferenceSeriesPolicyValue');

            // 3. Re-verify CheckEvidenceBindingParticipant under lock
            $ack = $checkout->acknowledgment_json;
            $this->evidence->verifyMatch(
                $chapterId,
                $actor->id,
                $checkout->snapshot_json,
                $ack['bytes'] ?? null,
                $ack,
                $this->serialize($checkout),
                $checkout->acknowledgment_mode === 'canvas_signature' ? 'image/png' : null,
                $checkout->acknowledgment_mode === 'canvas_signature',
            );

            $now = now('UTC');
            $operationId = (string) Str::uuid();

            // 4-5. Internal Participant: prepareBoothCheckoutInventory
            $invResult = $this->inventory->execute($booth, $checkout, $actor->id, $operationId, $now);

            $checkout->status = 'posted';
            $checkout->posted_at = $now;
            $checkout->posted_by = $actor->id;
            $checkout->inventory_posting_id = $invResult['posting_id'];
            $checkout->version += 1;
            $checkout->save();

            $booth->status = 'checked_out';
            $booth->version += 1;
            $booth->save();
            BoothSupport::recordBoothHistory($booth, $actor->id, $now, "checkout_posted:{$checkout->reference}");

            $serialized = $this->serialize($checkout);
            BoothSupport::storeReceipt($scope, $fingerprint, 'booth_checkout', $checkout->id, (int) $checkout->version, (int) $checkout->material_version, $serialized, 200, $now, $operationId);
            $this->outbox->recordIntent('stage4.booth.changed.v1', $chapterId, $booth->id, (int) $booth->version, (int) $booth->material_version, committedAt: $now);

            return BoothSupport::createdOrOk($serialized, 200);
        });
    }

    public function cancel(Request $request, string $boothId, string $checkoutId): JsonResponse
    {
        $actionKey = BoothSupport::requireActionKey($request);
        $actor = $request->user();
        $chapterId = $request->attributes->get(ChapterAuthority::class)->chapter->id;
        $boothUuid = OpeningDraftInput::requireUuid($boothId, 'booth identifier');
        $coUuid = OpeningDraftInput::requireUuid($checkoutId, 'checkout identifier');

        $raw = $request->all();
        BoothSupport::rejectUnexpectedFields($raw, ['expected_version', 'reason']);
        $expectedVersion = $this->requireInt($raw['expected_version'] ?? null, '/expected_version');
        $reason = $raw['reason'] ?? null;
        if (! is_string($reason) || trim($reason) === '' || strlen($reason) > 500) {
            throw BoothSupport::validationError('/reason', 'required', 'reason must be 1..500 non-blank characters.');
        }

        $fingerprint = CanonicalJson::sha256(['op' => 'cancelBoothCheckout', 'booth_id' => $boothUuid, 'checkout_id' => $coUuid, 'expected_version' => $expectedVersion, 'reason' => $reason]);
        $scope = BoothSupport::actionScope($chapterId, $actor->id, 'cancelBoothCheckout', $actionKey);

        if ($existing = ActionReceipt::where($scope)->first()) {
            return BoothSupport::replay($existing, $fingerprint);
        }

        return DB::transaction(function () use ($scope, $fingerprint, $chapterId, $boothUuid, $coUuid, $actor, $expectedVersion, $reason): JsonResponse {
            ChapterAuthority::forChapter($actor, $chapterId)->requireAction('booth_checkouts.prepare');

            $booth = Booth::where('chapter_id', $chapterId)->whereKey($boothUuid)->lockForUpdate()->first();
            $checkout = $booth ? BoothCheckout::where('chapter_id', $chapterId)->where('booth_id', $booth->id)->whereKey($coUuid)->lockForUpdate()->first() : null;
            if (! $booth || ! $checkout) {
                throw new ContractException(404, 'resource_not_found', 'Booth checkout not found.');
            }
            if ($existing = ActionReceipt::where($scope)->sharedLock()->first()) {
                return BoothSupport::replay($existing, $fingerprint);
            }
            if ((int) $checkout->version !== $expectedVersion) {
                throw BoothSupport::conflict('version_conflict', 'Checkout version mismatch.', $this->serialize($checkout));
            }
            if (! in_array($checkout->status, ['prepared', 'acknowledgment_matched'], true)) {
                throw BoothSupport::conflict('invalid_transition', 'Only unposted checkouts can be canceled.', $this->serialize($checkout));
            }

            $this->evidence->invalidateActiveForTarget($chapterId, 'booth_checkout_acknowledgment', $checkout->id);

            $now = now('UTC');
            $checkout->status = 'canceled';
            $checkout->cancel_reason = $reason;
            $checkout->version += 1;
            $checkout->save();

            $serialized = $this->serialize($checkout);
            BoothSupport::storeReceipt($scope, $fingerprint, 'booth_checkout', $checkout->id, (int) $checkout->version, (int) $checkout->material_version, $serialized, 200, $now, (string) Str::uuid());
            $this->outbox->recordIntent('stage4.booth.changed.v1', $chapterId, $booth->id, (int) $booth->version, (int) $booth->material_version, committedAt: $now);

            return BoothSupport::createdOrOk($serialized, 200);
        });
    }

    public function print(Request $request, string $boothId, string $checkoutId): Response
    {
        RepfInput::selectors($request);
        $authority = $request->attributes->get(ChapterAuthority::class);
        $coUuid = OpeningDraftInput::requireUuid($checkoutId, 'checkout identifier');
        $booth = $this->findBooth($authority->chapter->id, $boothId);
        $co = BoothCheckout::where('chapter_id', $booth->chapter_id)->where('booth_id', $booth->id)->whereKey($coUuid)->sharedLock()->first();
        if (! $co) {
            throw new ContractException(404, 'resource_not_found', 'Booth checkout not found.');
        }

        return BoothSupport::printHtml("Booth Checkout {$co->reference}", [
            'Checkout ID' => $co->id,
            'Reference (IS_AR)' => $co->reference,
            'Booth ID' => $booth->id,
            'Booth Reference' => $booth->reference ?? '',
            'RF ID' => $co->rf_id,
            'Custodian ID' => $co->custodian_id,
            'Status' => $co->status,
            'Posted At' => BoothSupport::formatUtc($co->posted_at) ?? 'Unposted',
            'Lines Count' => (string) count($co->material_json['lines'] ?? []),
        ]);
    }

    private function findBooth(string $chapterId, string $boothId): Booth
    {
        $uuid = OpeningDraftInput::requireUuid($boothId, 'booth identifier');
        $booth = Booth::where('chapter_id', $chapterId)->whereKey($uuid)->sharedLock()->first();
        if (! $booth) {
            throw new ContractException(404, 'resource_not_found', 'Booth not found.');
        }

        return $booth;
    }

    private function serialize(BoothCheckout $co): array
    {
        return [
            'id' => $co->id,
            'version' => (int) $co->version,
            'material_version' => (int) $co->material_version,
            'status' => $co->status,
            'material' => $co->material_json,
            'snapshot' => $co->snapshot_json,
            'acknowledgment' => $co->acknowledgment_json,
            'posted_at' => BoothSupport::formatUtc($co->posted_at),
        ];
    }

    private function requireInt(mixed $value, string $pointer): int
    {
        if (! is_int($value) || $value < 1 || $value > 2147483647) {
            throw BoothSupport::validationError($pointer, 'invalid_type', "{$pointer} must be a positive 32-bit integer.");
        }

        return $value;
    }

    private function validatePrepareLines(mixed $lines): array
    {
        if (! is_array($lines) || $lines === [] || ! array_is_list($lines)) {
            throw BoothSupport::validationError('/lines', 'required', 'lines must be a non-empty list.');
        }
        $out = [];
        foreach ($lines as $i => $line) {
            if (! is_array($line)) {
                throw BoothSupport::validationError("/lines/{$i}", 'invalid_type', 'line must be an object.');
            }
            BoothSupport::rejectUnexpectedFields($line, ['rf_line_id', 'reservation_id', 'expected_reservation_version', 'expected_reservation_material_version', 'targets'], "/lines/{$i}");
            $targetsRaw = $line['targets'] ?? null;
            if (! is_array($targetsRaw) || $targetsRaw === [] || ! array_is_list($targetsRaw) || count($targetsRaw) > 50) {
                throw BoothSupport::validationError("/lines/{$i}/targets", 'required', 'targets must contain 1..50 items.');
            }
            $targets = [];
            foreach ($targetsRaw as $j => $t) {
                if (! is_array($t)) {
                    throw BoothSupport::validationError("/lines/{$i}/targets/{$j}", 'invalid_type', 'target must be an object.');
                }
                BoothSupport::rejectUnexpectedFields($t, ['stock_lot_id', 'basis_segment_id', 'offset_quantity', 'quantity', 'expected_lot_material_version', 'expected_stock_version'], "/lines/{$i}/targets/{$j}");
                $offset = $t['offset_quantity'] ?? null;
                $qty = $t['quantity'] ?? null;
                if (! is_string($offset) || preg_match('/\A(?:0|[1-9][0-9]*)(?:\.[0-9]{1,6})?\z/', $offset) !== 1) {
                    throw BoothSupport::validationError("/lines/{$i}/targets/{$j}/offset_quantity", 'invalid_format', 'Invalid offset_quantity.');
                }
                if (! is_string($qty) || preg_match('/\A(?:0|[1-9][0-9]*)(?:\.[0-9]{1,6})?\z/', $qty) !== 1 || ! BcMath::isPositive($qty)) {
                    throw BoothSupport::validationError("/lines/{$i}/targets/{$j}/quantity", 'invalid_format', 'quantity must be positive.');
                }
                $targets[] = [
                    'stock_lot_id' => BoothSupport::requireUuid($t['stock_lot_id'] ?? null, "/lines/{$i}/targets/{$j}/stock_lot_id", 'stock_lot_id'),
                    'basis_segment_id' => BoothSupport::requireUuid($t['basis_segment_id'] ?? null, "/lines/{$i}/targets/{$j}/basis_segment_id", 'basis_segment_id'),
                    'offset_quantity' => $offset,
                    'quantity' => $qty,
                    'expected_lot_material_version' => $this->requireInt($t['expected_lot_material_version'] ?? null, "/lines/{$i}/targets/{$j}/expected_lot_material_version"),
                    'expected_stock_version' => $this->requireInt($t['expected_stock_version'] ?? null, "/lines/{$i}/targets/{$j}/expected_stock_version"),
                ];
            }
            $out[] = [
                'rf_line_id' => BoothSupport::requireUuid($line['rf_line_id'] ?? null, "/lines/{$i}/rf_line_id", 'rf_line_id'),
                'reservation_id' => BoothSupport::requireUuid($line['reservation_id'] ?? null, "/lines/{$i}/reservation_id", 'reservation_id'),
                'expected_reservation_version' => $this->requireInt($line['expected_reservation_version'] ?? null, "/lines/{$i}/expected_reservation_version"),
                'expected_reservation_material_version' => $this->requireInt($line['expected_reservation_material_version'] ?? null, "/lines/{$i}/expected_reservation_material_version"),
                'targets' => $targets,
            ];
        }

        return $out;
    }
}
