<?php

declare(strict_types=1);

namespace App\Services\Delivery;

use App\Exceptions\ContractException;
use App\Http\Requests\OpeningDraftInput;
use App\Http\Requests\RepfInput;
use App\Models\ActionReceipt;
use App\Models\Booth;
use App\Models\BoothCount;
use App\Models\BoothReturn;
use App\Models\BoothReturnLine;
use App\Models\CatalogueVariant;
use App\Models\ChapterMembership;
use App\Models\DutyGrant;
use App\Models\InventoryLot;
use App\Models\StockHold;
use App\Models\StockHoldRange;
use App\Services\Authority\ChapterAuthority;
use App\Services\Evidence\Participants\CheckEvidenceBindingParticipant;
use App\Services\Inventory\Participants\PrepareBoothReturnInventoryParticipant;
use App\Services\Inventory\StockEligibilityEvaluator;
use App\Services\Inventory\StockViewQueryService;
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

final class BoothReturnService
{
    public function __construct(
        private readonly ReferenceSequenceService $sequences,
        private readonly CheckEvidenceBindingParticipant $evidence,
        private readonly PrepareBoothReturnInventoryParticipant $inventory,
        private readonly StockViewQueryService $stockView,
        private readonly StockEligibilityEvaluator $eligibility,
        private readonly DomainNotificationOutboxService $outbox,
    ) {}

    public function list(Request $request, string $chapterId, string $boothId): JsonResponse
    {
        $authority = $request->attributes->get(ChapterAuthority::class);
        $boothUuid = OpeningDraftInput::requireUuid($boothId, 'booth identifier');
        $selectors = RepfInput::selectors($request, ['limit', 'cursor']);
        $limit = BoothSupport::parseLimit($selectors['limit'] ?? null);

        return DB::transaction(function () use ($request, $authority, $chapterId, $boothUuid, $selectors, $limit): JsonResponse {
            $booth = BoothSupport::findBooth($chapterId, $boothUuid);
            if (! $authority->canReadBooth($booth, 'booth_returns.read')) {
                throw new ContractException(404, 'resource_not_found', 'Booth not found.');
            }

            $rows = BoothReturn::where('chapter_id', $chapterId)
                ->where('booth_id', $booth->id)
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->sharedLock()
                ->get();

            $items = $rows->map(fn (BoothReturn $r): array => $this->serialize($r))->all();

            return SnapshotPage::response(
                $request,
                $chapterId,
                'booth_returns.list',
                ['booth_id' => $booth->id],
                $limit,
                $selectors['cursor'] ?? null,
                $items,
                max(1, (int) $booth->version),
            )->header('Cache-Control', 'no-store');
        });
    }

    public function prepare(Request $request, string $chapterId, string $boothId): JsonResponse
    {
        $actionKey = BoothSupport::requireActionKey($request);
        $actor = $request->user();
        $boothUuid = OpeningDraftInput::requireUuid($boothId, 'booth identifier');
        $raw = $request->all();
        BoothSupport::rejectUnexpectedFields($raw, ['expected_booth_version', 'count_id', 'stockroom_receiver_id', 'lines']);

        $expectedBoothVersion = $raw['expected_booth_version'] ?? null;
        if (! is_int($expectedBoothVersion) || $expectedBoothVersion < 1) {
            throw BoothSupport::validationError('/expected_booth_version', 'invalid_type', 'expected_booth_version must be a positive integer.');
        }
        $countId = BoothSupport::requireUuid($raw['count_id'] ?? null, '/count_id', 'count_id');
        $receiverId = BoothSupport::requireUuid($raw['stockroom_receiver_id'] ?? null, '/stockroom_receiver_id', 'stockroom_receiver_id');
        if (! is_array($raw['lines'] ?? null) || ! array_is_list($raw['lines']) || $raw['lines'] === [] || count($raw['lines']) > 100) {
            throw BoothSupport::validationError('/lines', 'required', 'lines must be a non-empty array of 1 to 100 items.');
        }

        $fingerprint = CanonicalJson::sha256(['op' => 'prepareBoothReturn', 'booth_id' => $boothUuid, 'body' => $raw]);
        $scope = BoothSupport::actionScope($chapterId, $actor->id, 'prepareBoothReturn', $actionKey);

        if ($existing = ActionReceipt::where($scope)->first()) {
            return BoothSupport::replay($existing, $fingerprint);
        }

        return DB::transaction(function () use ($scope, $fingerprint, $chapterId, $boothUuid, $actor, $expectedBoothVersion, $countId, $receiverId, $raw): JsonResponse {
            $authority = ChapterAuthority::forChapter($actor, $chapterId);
            $authority->requireAction('booth_returns.prepare');
            $authority->lockPoliciesFor(['booth_returns.prepare']);

            $booth = BoothSupport::findBooth($chapterId, $boothUuid, forUpdate: true);
            if ($existing = ActionReceipt::where($scope)->sharedLock()->first()) {
                return BoothSupport::replay($existing, $fingerprint);
            }

            if ((int) $booth->version !== $expectedBoothVersion) {
                throw BoothSupport::conflict('version_conflict', 'Booth version mismatch.', BoothSupport::serializeBooth($booth));
            }
            if (! in_array($booth->status, ['checked_out', 'trading', 'closing_in_progress'], true)) {
                throw BoothSupport::conflict('invalid_transition', 'Booth status does not permit usable returns.', BoothSupport::serializeBooth($booth));
            }

            BoothSupport::requireBoothPolicy($chapterId);
            BoothSupport::requireChapterPolicy($chapterId, 'reference_series', 'CHAPTER_HEAD', 'IssueReferenceSeriesPolicyValue');
            $this->assertReceiverEligible($chapterId, $receiverId);

            $count = BoothCount::where('chapter_id', $chapterId)
                ->where('booth_id', $booth->id)
                ->whereKey($countId)
                ->sharedLock()
                ->first();
            if (! $count) {
                throw BoothSupport::conflict('invalid_transition', 'Referenced closing count not found on booth.', BoothSupport::serializeBooth($booth));
            }

            $existingReturns = BoothReturn::where('chapter_id', $chapterId)
                ->where('booth_id', $booth->id)
                ->where('count_id', $count->id)
                ->where('status', '!=', 'canceled')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $countedUsableByVariant = [];
            foreach ($count->lines_json ?? [] as $cl) {
                $countedUsableByVariant[(string) $cl['variant_id']] = BcMath::str((string) $cl['usable_quantity']);
            }
            $reservedByVariant = [];
            foreach ($existingReturns as $er) {
                foreach ($er->lines_json ?? [] as $rl) {
                    $vid = (string) $rl['variant_id'];
                    $reservedByVariant[$vid] = BcMath::add($reservedByVariant[$vid] ?? '0', (string) $rl['quantity'], 6);
                }
            }

            $now = now('UTC');
            $requestedLotIds = [];
            $requestedVariantIds = [];
            foreach ($raw['lines'] as $idx => $lineIn) {
                if (! is_array($lineIn)) {
                    throw BoothSupport::validationError("/lines/{$idx}", 'invalid_type', 'Return line must be an object.');
                }
                BoothSupport::rejectUnexpectedFields($lineIn, ['variant_id', 'lot_id', 'quantity', 'ranges'], "/lines/{$idx}");
                $requestedVariantIds[] = BoothSupport::requireUuid($lineIn['variant_id'] ?? null, "/lines/{$idx}/variant_id", 'variant_id');
                $requestedLotIds[] = BoothSupport::requireUuid($lineIn['lot_id'] ?? null, "/lines/{$idx}/lot_id", 'lot_id');
            }

            $lots = InventoryLot::where('chapter_id', $chapterId)
                ->where('location_id', $booth->location_id)
                ->where('custody', 'BOOTH')
                ->where('condition', 'USABLE')
                ->whereIn('id', array_values(array_unique($requestedLotIds)))
                ->orderBy('id')
                ->sharedLock()
                ->get()
                ->keyBy('id');
            StockHold::where('chapter_id', $chapterId)->where('status', 'active')->orderBy('id')->sharedLock()->get();
            if ($lots->isNotEmpty()) {
                StockHoldRange::where('chapter_id', $chapterId)->whereIn('lot_id', $lots->keys()->all())->orderBy('id')->sharedLock()->get();
            }
            $variants = CatalogueVariant::where('chapter_id', $chapterId)->whereIn('id', array_values(array_unique($requestedVariantIds)))->get()->keyBy('id');

            $eventIdsByLot = $lots->mapWithKeys(fn (InventoryLot $l): array => [$l->id => $booth->event_id])->all();
            $lotRanges = $this->stockView->loadBoothLotRanges($lots->values(), lock: true, at: $now, eventIdsByLot: $eventIdsByLot);

            $claimedInRequest = [];
            $materialLines = [];
            $newByVariant = [];

            foreach ($raw['lines'] as $idx => $lineIn) {
                $vid = (string) $lineIn['variant_id'];
                $lid = (string) $lineIn['lot_id'];
                $variant = $variants->get($vid);
                /** @var InventoryLot|null $lot */
                $lot = $lots->get($lid);
                if (! $variant) {
                    throw BoothSupport::validationError("/lines/{$idx}/variant_id", 'invalid_format', 'Variant not found.');
                }
                $scale = (int) $variant->quantity_scale;
                $qty = BoothSupport::parseStockQuantity($lineIn['quantity'] ?? null, $scale, "/lines/{$idx}/quantity");
                if (! BcMath::isPositive($qty)) {
                    throw BoothSupport::validationError("/lines/{$idx}/quantity", 'invalid_format', 'Return quantity must be positive.');
                }
                if (! $lot || $lot->variant_id !== $vid) {
                    throw BoothSupport::conflict('insufficient_booth_stock', 'Target lot is not eligible BOOTH USABLE stock for this variant.', BoothSupport::serializeBooth($booth));
                }
                if (! is_array($lineIn['ranges'] ?? null) || ! array_is_list($lineIn['ranges']) || $lineIn['ranges'] === [] || count($lineIn['ranges']) > 50) {
                    throw BoothSupport::validationError("/lines/{$idx}/ranges", 'required', 'ranges must be a non-empty array.');
                }

                $segIntervals = array_map(fn (array $s): array => [
                    'basis_segment_id' => $s['basis_segment_id'],
                    'offset' => BcMath::str($s['offset']),
                    'quantity' => BcMath::str($s['quantity']),
                ], $this->eligibility->segments($lot));
                $free = BcMath::subtractIntervals($segIntervals, [
                    ...($lotRanges[$lot->id]['consumed'] ?? []),
                    ...($lotRanges[$lot->id]['holds'] ?? []),
                    ...($lotRanges[$lot->id]['pending_returns'] ?? []),
                    ...($claimedInRequest[$lot->id] ?? []),
                ]);

                $rangeSum = '0';
                $normalizedRanges = [];
                foreach ($lineIn['ranges'] as $rIdx => $rIn) {
                    if (! is_array($rIn)) {
                        throw BoothSupport::validationError("/lines/{$idx}/ranges/{$rIdx}", 'invalid_type', 'Range must be an object.');
                    }
                    BoothSupport::rejectUnexpectedFields($rIn, ['stock_lot_id', 'basis_segment_id', 'offset_quantity', 'quantity'], "/lines/{$idx}/ranges/{$rIdx}");
                    $rLot = BoothSupport::requireUuid($rIn['stock_lot_id'] ?? null, "/lines/{$idx}/ranges/{$rIdx}/stock_lot_id", 'stock_lot_id');
                    $rBasis = BoothSupport::requireUuid($rIn['basis_segment_id'] ?? null, "/lines/{$idx}/ranges/{$rIdx}/basis_segment_id", 'basis_segment_id');
                    if ($rLot !== $lid) {
                        throw BoothSupport::validationError("/lines/{$idx}/ranges/{$rIdx}/stock_lot_id", 'invalid_format', 'range.stock_lot_id must match line.lot_id.');
                    }
                    $rOffset = BoothSupport::parseStockQuantity($rIn['offset_quantity'] ?? null, $scale, "/lines/{$idx}/ranges/{$rIdx}/offset_quantity");
                    $rQty = BoothSupport::parseStockQuantity($rIn['quantity'] ?? null, $scale, "/lines/{$idx}/ranges/{$rIdx}/quantity");
                    if (! BcMath::isPositive($rQty)) {
                        throw BoothSupport::validationError("/lines/{$idx}/ranges/{$rIdx}/quantity", 'invalid_format', 'Range quantity must be positive.');
                    }

                    $covered = false;
                    foreach ($free as $interval) {
                        if (BcMath::intervalContains($interval['offset'], $interval['quantity'], $rOffset, $rQty)) {
                            $covered = true;
                            break;
                        }
                    }
                    if (! $covered) {
                        throw BoothSupport::conflict('insufficient_booth_stock', 'Requested booth return range is held, consumed, or overlapping.', BoothSupport::serializeBooth($booth));
                    }

                    $claimedInRequest[$lot->id][] = ['offset' => $rOffset, 'quantity' => $rQty];
                    $free = BcMath::subtractIntervals($free, [['offset' => $rOffset, 'quantity' => $rQty]]);
                    $rangeSum = BcMath::add($rangeSum, $rQty, $scale);
                    $normalizedRanges[] = [
                        'stock_lot_id' => $rLot,
                        'basis_segment_id' => $rBasis,
                        'offset_quantity' => $rOffset,
                        'quantity' => $rQty,
                    ];
                }

                if (BcMath::comp($rangeSum, $qty, $scale) !== 0) {
                    throw BoothSupport::validationError("/lines/{$idx}/ranges", 'invalid_format', 'Sum of range quantities must equal line quantity.');
                }

                $newByVariant[$vid] = BcMath::add($newByVariant[$vid] ?? '0', $qty, $scale);
                $countedUsable = $countedUsableByVariant[$vid] ?? '0';
                $alreadyReserved = $reservedByVariant[$vid] ?? '0';
                $cumulative = BcMath::add($alreadyReserved, $newByVariant[$vid], $scale);
                if (BcMath::comp($cumulative, $countedUsable, $scale) > 0) {
                    throw BoothSupport::conflict('insufficient_booth_stock', 'Return quantity exceeds counted usable entitlement.', BoothSupport::serializeBooth($booth));
                }

                $materialLines[] = [
                    'variant_id' => $vid,
                    'lot_id' => $lid,
                    'quantity' => $qty,
                    'ranges' => $normalizedRanges,
                ];
            }

            $returnId = (string) Str::uuid();
            $reference = $this->sequences->nextReference($chapterId, 'IS_AR', requireApprovedPolicy: true)['reference'];
            $material = [
                'chapter_id' => $chapterId,
                'booth_id' => $booth->id,
                'event_id' => $booth->event_id,
                'return_id' => $returnId,
                'count_id' => $count->id,
                'reference' => $reference,
                'stockroom_receiver_id' => $receiverId,
                'lines' => $materialLines,
            ];
            $snapshot = [
                'target' => ['purpose' => 'booth_return_acknowledgment', 'record_id' => $returnId],
                'material_version' => 1,
                'sha256' => CanonicalJson::sha256($material),
            ];

            $return = BoothReturn::create([
                'id' => $returnId,
                'chapter_id' => $chapterId,
                'booth_id' => $booth->id,
                'count_id' => $count->id,
                'reference' => $reference,
                'status' => 'prepared',
                'version' => 1,
                'material_version' => 1,
                'stockroom_receiver_id' => $receiverId,
                'prepared_by' => $actor->id,
                'lines_json' => $materialLines,
                'material_json' => $material,
                'snapshot_json' => $snapshot,
                'acknowledgment_json' => null,
            ]);

            foreach ($materialLines as $ml) {
                BoothReturnLine::create([
                    'id' => (string) Str::uuid(),
                    'chapter_id' => $chapterId,
                    'booth_return_id' => $return->id,
                    'variant_id' => $ml['variant_id'],
                    'lot_id' => $ml['lot_id'],
                    'quantity' => $ml['quantity'],
                    'ranges_json' => $ml['ranges'],
                ]);
            }

            $serialized = $this->serialize($return);
            BoothSupport::storeReceipt($scope, $fingerprint, 'booth_return', $return->id, 1, 1, $serialized, 201, $now, (string) Str::uuid());
            $this->outbox->recordIntent('stage4.booth.changed.v1', $chapterId, $booth->id, (int) $booth->version, (int) $booth->material_version, committedAt: $now);

            return BoothSupport::createdOrOk($serialized, 201);
        });
    }

    public function matchAcknowledgment(Request $request, string $chapterId, string $boothId, string $returnId): JsonResponse
    {
        $actionKey = BoothSupport::requireActionKey($request);
        $actor = $request->user();
        $boothUuid = OpeningDraftInput::requireUuid($boothId, 'booth identifier');
        $retUuid = OpeningDraftInput::requireUuid($returnId, 'return identifier');
        $raw = $request->all();
        BoothSupport::rejectUnexpectedFields($raw, ['expected_version', 'mode', 'recipient_id', 'acknowledged_at', 'snapshot', 'bytes']);

        $expectedVersion = $raw['expected_version'] ?? null;
        if (! is_int($expectedVersion) || $expectedVersion < 1) {
            throw BoothSupport::validationError('/expected_version', 'invalid_type', 'expected_version must be a positive integer.');
        }
        $mode = $raw['mode'] ?? null;
        if (! in_array($mode, ['canvas_signature', 'signed_paper_scan'], true)) {
            throw BoothSupport::validationError('/mode', 'invalid_format', 'mode must be canvas_signature or signed_paper_scan.');
        }
        $recipientId = BoothSupport::requireUuid($raw['recipient_id'] ?? null, '/recipient_id', 'recipient_id');
        $acknowledgedAt = BoothSupport::parseUtcInstant($raw['acknowledged_at'] ?? null, '/acknowledged_at');
        if (! is_array($raw['snapshot'] ?? null) || ! is_array($raw['bytes'] ?? null)) {
            throw BoothSupport::validationError('/snapshot', 'required', 'snapshot and bytes are required.');
        }

        $fingerprint = CanonicalJson::sha256(['op' => 'matchBoothReturnAcknowledgment', 'booth_id' => $boothUuid, 'return_id' => $retUuid, 'body' => $raw]);
        $scope = BoothSupport::actionScope($chapterId, $actor->id, 'matchBoothReturnAcknowledgment', $actionKey);

        if ($existing = ActionReceipt::where($scope)->first()) {
            return BoothSupport::replay($existing, $fingerprint);
        }

        return DB::transaction(function () use ($scope, $fingerprint, $chapterId, $boothUuid, $retUuid, $actor, $expectedVersion, $mode, $recipientId, $acknowledgedAt, $raw): JsonResponse {
            ChapterAuthority::forChapter($actor, $chapterId)->requireAction('booth_returns.acknowledge');
            $booth = BoothSupport::findBooth($chapterId, $boothUuid, forUpdate: true);
            $return = BoothReturn::where('chapter_id', $chapterId)->where('booth_id', $booth->id)->whereKey($retUuid)->lockForUpdate()->first();
            if (! $return) {
                throw new ContractException(404, 'resource_not_found', 'Booth return not found.');
            }
            if ($existing = ActionReceipt::where($scope)->sharedLock()->first()) {
                return BoothSupport::replay($existing, $fingerprint);
            }
            if ($actor->id !== $return->stockroom_receiver_id) {
                throw new ContractException(403, 'duty_denied', 'Only the named stockroom receiver may acknowledge this booth return.');
            }
            if ((int) $return->version !== $expectedVersion) {
                throw BoothSupport::conflict('version_conflict', 'Return version mismatch.', $this->serialize($return));
            }
            if ($return->status !== 'prepared') {
                throw BoothSupport::conflict('invalid_transition', 'Booth return is not in prepared status.', $this->serialize($return));
            }
            if ($recipientId !== $return->stockroom_receiver_id) {
                throw BoothSupport::conflict('evidence_mismatch', 'recipient_id must match stockroom_receiver_id.', $this->serialize($return));
            }

            if (! is_int($raw['snapshot']['material_version'] ?? null)
                || CanonicalJson::encode($raw['snapshot']) !== CanonicalJson::encode($return->snapshot_json)) {
                throw BoothSupport::conflict('evidence_mismatch', 'Acknowledgment snapshot does not match the prepared booth return.', $this->serialize($return));
            }

            $binding = $this->evidence->recordMatch(
                $chapterId,
                $actor->id,
                $return->snapshot_json,
                $raw['bytes'],
                $recipientId,
                $recipientId,
                BoothSupport::formatUtc($acknowledgedAt),
                $this->serialize($return),
                $mode === 'canvas_signature' ? 'image/png' : null,
                $mode === 'canvas_signature',
            );

            $now = now('UTC');
            $ackPayload = $binding->match_projection;
            $ackPayload['mode'] = $mode;
            $return->status = 'acknowledgment_matched';
            $return->acknowledgment_json = $ackPayload;
            $return->version += 1;
            $return->save();

            $serialized = $this->serialize($return);
            BoothSupport::storeReceipt($scope, $fingerprint, 'booth_return', $return->id, (int) $return->version, (int) $return->material_version, $serialized, 200, $now, (string) Str::uuid());
            $this->outbox->recordIntent('stage4.booth.changed.v1', $chapterId, $booth->id, (int) $booth->version, (int) $booth->material_version, committedAt: $now);

            return BoothSupport::createdOrOk($serialized, 200);
        });
    }

    public function post(Request $request, string $chapterId, string $boothId, string $returnId): JsonResponse
    {
        $actionKey = BoothSupport::requireActionKey($request);
        $actor = $request->user();
        $boothUuid = OpeningDraftInput::requireUuid($boothId, 'booth identifier');
        $retUuid = OpeningDraftInput::requireUuid($returnId, 'return identifier');
        $raw = $request->all();
        BoothSupport::rejectUnexpectedFields($raw, ['expected_version']);
        $expectedVersion = $raw['expected_version'] ?? null;
        if (! is_int($expectedVersion) || $expectedVersion < 1) {
            throw BoothSupport::validationError('/expected_version', 'invalid_type', 'expected_version must be a positive integer.');
        }

        $fingerprint = CanonicalJson::sha256(['op' => 'postBoothReturn', 'booth_id' => $boothUuid, 'return_id' => $retUuid, 'expected_version' => $expectedVersion]);
        $scope = BoothSupport::actionScope($chapterId, $actor->id, 'postBoothReturn', $actionKey);

        if ($existing = ActionReceipt::where($scope)->first()) {
            return BoothSupport::replay($existing, $fingerprint);
        }

        return DB::transaction(function () use ($scope, $fingerprint, $chapterId, $boothUuid, $retUuid, $actor, $expectedVersion): JsonResponse {
            $authority = ChapterAuthority::forChapter($actor, $chapterId);
            $authority->requireAction('booth_returns.post');
            $authority->lockPoliciesFor(['booth_returns.post']);

            // Exact lock order: 1. Booth (FOR UPDATE) -> ActionReceipt (sharedLock) -> 2. BoothReturn (FOR UPDATE)
            $booth = BoothSupport::findBooth($chapterId, $boothUuid, forUpdate: true);
            $return = BoothReturn::where('chapter_id', $chapterId)->where('booth_id', $booth->id)->whereKey($retUuid)->lockForUpdate()->first();
            if (! $return) {
                throw new ContractException(404, 'resource_not_found', 'Booth return not found.');
            }
            if ($existing = ActionReceipt::where($scope)->sharedLock()->first()) {
                return BoothSupport::replay($existing, $fingerprint);
            }
            if ($return->status === 'posted' || $return->inventory_posting_id !== null) {
                throw BoothSupport::conflict('already_posted', 'Booth return has already been posted.', $this->serialize($return));
            }
            if ((int) $return->version !== $expectedVersion) {
                throw BoothSupport::conflict('version_conflict', 'Booth return version mismatch.', $this->serialize($return));
            }
            if ($return->status !== 'acknowledgment_matched') {
                throw BoothSupport::conflict('acknowledgment_missing', 'Booth return requires matched acknowledgment before posting.', $this->serialize($return));
            }

            BoothSupport::requireBoothPolicy($chapterId);
            BoothSupport::requireChapterPolicy($chapterId, 'reference_series', 'CHAPTER_HEAD', 'IssueReferenceSeriesPolicyValue');

            $now = now('UTC');
            $invResult = $this->inventory->execute($booth, $return, $actor->id, $now, $this->serialize($return));

            $return->status = 'posted';
            $return->inventory_posting_id = $invResult['posting_id'];
            $return->posted_at = $now;
            $return->posted_by = $actor->id;
            $return->version += 1;
            $return->save();

            $booth->status = 'closing_in_progress';
            $booth->version += 1;
            $booth->save();
            BoothSupport::recordBoothHistory($booth, $actor->id, $now, "return_posted:{$return->reference}");

            $serialized = $this->serialize($return);
            BoothSupport::storeReceipt($scope, $fingerprint, 'booth_return', $return->id, (int) $return->version, (int) $return->material_version, $serialized, 200, $now, (string) Str::uuid());
            $this->outbox->recordIntent('stage4.booth.changed.v1', $chapterId, $booth->id, (int) $booth->version, (int) $booth->material_version, committedAt: $now);

            return BoothSupport::createdOrOk($serialized, 200);
        });
    }

    public function cancel(Request $request, string $chapterId, string $boothId, string $returnId): JsonResponse
    {
        $actionKey = BoothSupport::requireActionKey($request);
        $actor = $request->user();
        $boothUuid = OpeningDraftInput::requireUuid($boothId, 'booth identifier');
        $retUuid = OpeningDraftInput::requireUuid($returnId, 'return identifier');
        $raw = $request->all();
        BoothSupport::rejectUnexpectedFields($raw, ['expected_version', 'reason']);

        $expectedVersion = $raw['expected_version'] ?? null;
        if (! is_int($expectedVersion) || $expectedVersion < 1) {
            throw BoothSupport::validationError('/expected_version', 'invalid_type', 'expected_version must be a positive integer.');
        }
        $reason = $raw['reason'] ?? null;
        if (! is_string($reason) || trim($reason) === '' || mb_strlen($reason) > 500) {
            throw BoothSupport::validationError('/reason', 'required', 'reason must be a non-empty string up to 500 chars.');
        }

        $fingerprint = CanonicalJson::sha256(['op' => 'cancelBoothReturn', 'booth_id' => $boothUuid, 'return_id' => $retUuid, 'body' => $raw]);
        $scope = BoothSupport::actionScope($chapterId, $actor->id, 'cancelBoothReturn', $actionKey);

        if ($existing = ActionReceipt::where($scope)->first()) {
            return BoothSupport::replay($existing, $fingerprint);
        }

        return DB::transaction(function () use ($scope, $fingerprint, $chapterId, $boothUuid, $retUuid, $actor, $expectedVersion, $reason): JsonResponse {
            ChapterAuthority::forChapter($actor, $chapterId)->requireAction('booth_returns.prepare');
            $booth = BoothSupport::findBooth($chapterId, $boothUuid, forUpdate: true);
            $return = BoothReturn::where('chapter_id', $chapterId)->where('booth_id', $booth->id)->whereKey($retUuid)->lockForUpdate()->first();
            if (! $return) {
                throw new ContractException(404, 'resource_not_found', 'Booth return not found.');
            }
            if ($existing = ActionReceipt::where($scope)->sharedLock()->first()) {
                return BoothSupport::replay($existing, $fingerprint);
            }
            if ((int) $return->version !== $expectedVersion) {
                throw BoothSupport::conflict('version_conflict', 'Booth return version mismatch.', $this->serialize($return));
            }
            if (! in_array($return->status, ['prepared', 'acknowledgment_matched'], true)) {
                throw BoothSupport::conflict('invalid_transition', 'Only prepared or matched booth returns may be canceled.', $this->serialize($return));
            }

            $now = now('UTC');
            $return->status = 'canceled';
            $return->cancel_reason = trim($reason);
            $return->version += 1;
            $return->save();

            $this->evidence->invalidateActiveForTarget($chapterId, 'booth_return_acknowledgment', $return->id);

            $serialized = $this->serialize($return);
            BoothSupport::storeReceipt($scope, $fingerprint, 'booth_return', $return->id, (int) $return->version, (int) $return->material_version, $serialized, 200, $now, (string) Str::uuid());
            $this->outbox->recordIntent('stage4.booth.changed.v1', $chapterId, $booth->id, (int) $booth->version, (int) $booth->material_version, committedAt: $now);

            return BoothSupport::createdOrOk($serialized, 200);
        });
    }

    public function print(Request $request, string $chapterId, string $boothId, string $returnId): Response
    {
        RepfInput::selectors($request);
        $authority = $request->attributes->get(ChapterAuthority::class);
        $boothUuid = OpeningDraftInput::requireUuid($boothId, 'booth identifier');
        $retUuid = OpeningDraftInput::requireUuid($returnId, 'return identifier');
        $booth = BoothSupport::findBooth($chapterId, $boothUuid);
        if (! $authority->canReadBooth($booth, 'booth_returns.read')) {
            throw new ContractException(404, 'resource_not_found', 'Booth return not found.');
        }
        $return = BoothReturn::where('chapter_id', $chapterId)->where('booth_id', $booth->id)->whereKey($retUuid)->sharedLock()->first();
        if (! $return) {
            throw new ContractException(404, 'resource_not_found', 'Booth return not found.');
        }

        $totalQty = '0';
        foreach ($return->lines_json ?? [] as $line) {
            $totalQty = BcMath::add($totalQty, (string) ($line['quantity'] ?? '0'), 6);
        }

        return BoothSupport::printHtml("Booth Return {$return->reference}", [
            'Return ID' => $return->id,
            'Reference (IS_AR)' => $return->reference,
            'Booth ID' => $booth->id,
            'Booth Reference' => $booth->reference ?? '',
            'Count ID' => $return->count_id,
            'Stockroom Receiver ID' => $return->stockroom_receiver_id,
            'Status' => $return->status,
            'Acknowledgment Status' => $return->acknowledgment_json !== null ? 'matched' : 'pending',
            'Lines Count' => (string) count($return->lines_json ?? []),
            'Total Quantity' => $totalQty,
            'Posted At' => BoothSupport::formatUtc($return->posted_at) ?? 'Unposted',
        ]);
    }

    private function assertReceiverEligible(string $chapterId, string $userId): void
    {
        $now = now();
        $member = ChapterMembership::where('chapter_id', $chapterId)
            ->where('user_id', $userId)
            ->current()
            ->whereHas('user', fn ($q) => $q->whereIn('status', ['active', 'enabled']))
            ->sharedLock()
            ->first();
        if (! $member) {
            throw BoothSupport::conflict('invalid_transition', 'Stockroom receiver is not an active chapter member.');
        }
        $hasDuty = DutyGrant::where('chapter_id', $chapterId)
            ->where('user_id', $userId)
            ->where('status', 'active')
            ->whereIn('duty_code', ['INVENTORY', 'DISPATCH'])
            ->where(fn ($q) => $q->whereNull('valid_from')->orWhere('valid_from', '<=', $now))
            ->where(fn ($q) => $q->whereNull('valid_until')->orWhere('valid_until', '>', $now))
            ->sharedLock()
            ->exists();
        if (! $hasDuty) {
            throw BoothSupport::conflict('invalid_transition', 'Stockroom receiver must hold active INVENTORY or DISPATCH duty.');
        }
    }

    /** @return array<string, mixed> */
    public function serialize(BoothReturn $return): array
    {
        $ack = $return->acknowledgment_json;
        $publicAck = is_array($ack) ? [
            'acknowledgment_id' => $ack['acknowledgment_id'],
            'matched_by' => $ack['matched_by'],
            'matched_at' => $ack['matched_at'],
            'recipient_id' => $ack['recipient_id'],
            'acknowledged_at' => $ack['acknowledged_at'],
            'snapshot' => $ack['snapshot'],
            'bytes' => $ack['bytes'],
        ] : null;

        return [
            'id' => $return->id,
            'booth_id' => $return->booth_id,
            'version' => (int) $return->version,
            'material_version' => (int) $return->material_version,
            'status' => $return->status,
            'material' => $return->material_json,
            'snapshot' => $return->snapshot_json,
            'acknowledgment' => $publicAck,
            'posted_at' => BoothSupport::formatUtc($return->posted_at),
        ];
    }
}
