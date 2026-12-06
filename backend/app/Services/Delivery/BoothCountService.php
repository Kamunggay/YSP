<?php

declare(strict_types=1);

namespace App\Services\Delivery;

use App\Exceptions\ContractException;
use App\Http\Requests\OpeningDraftInput;
use App\Http\Requests\RepfInput;
use App\Models\ActionReceipt;
use App\Models\Adj;
use App\Models\Booth;
use App\Models\BoothCheckout;
use App\Models\BoothCount;
use App\Models\BoothCountLine;
use App\Models\BoothReturn;
use App\Models\BoothSale;
use App\Models\CatalogueVariant;
use App\Models\EvidenceRecord;
use App\Models\InventoryLot;
use App\Models\StockHold;
use App\Models\StockHoldHistory;
use App\Models\StockHoldRange;
use App\Services\Authority\ChapterAuthority;
use App\Services\Evidence\Participants\CheckEvidenceBindingParticipant;
use App\Services\Inventory\AdjAndFinanceHistoryReadService;
use App\Services\Inventory\StockEligibilityEvaluator;
use App\Services\Inventory\StockViewQueryService;
use App\Services\Notifications\DomainNotificationOutboxService;
use App\Services\Shared\BcMath;
use App\Services\Shared\CanonicalJson;
use App\Services\Shared\SnapshotPage;
use Carbon\CarbonInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class BoothCountService
{
    public function __construct(
        private readonly CheckEvidenceBindingParticipant $evidence,
        private readonly DomainNotificationOutboxService $outbox,
        private readonly StockViewQueryService $stockView,
        private readonly StockEligibilityEvaluator $eligibility,
        private readonly AdjAndFinanceHistoryReadService $adjHistoryRead,
    ) {}

    public function list(Request $request, string $chapterId, string $boothId): JsonResponse
    {
        $authority = $request->attributes->get(ChapterAuthority::class);
        $boothUuid = OpeningDraftInput::requireUuid($boothId, 'booth identifier');
        $selectors = RepfInput::selectors($request, ['limit', 'cursor']);
        $limit = BoothSupport::parseLimit($selectors['limit'] ?? null);

        return DB::transaction(function () use ($request, $authority, $chapterId, $boothUuid, $selectors, $limit): JsonResponse {
            $booth = BoothSupport::findBooth($chapterId, $boothUuid);
            if (! $authority->canReadBooth($booth, 'booth_counts.read')) {
                throw new ContractException(404, 'resource_not_found', 'Booth not found.');
            }

            $rows = BoothCount::where('chapter_id', $chapterId)
                ->where('booth_id', $booth->id)
                ->orderByDesc('counted_at')
                ->orderByDesc('id')
                ->sharedLock()
                ->get();

            $items = $rows->map(fn (BoothCount $c): array => $this->serialize($c))->all();

            return SnapshotPage::response(
                $request,
                $chapterId,
                'booth_counts.list',
                ['booth_id' => $booth->id],
                $limit,
                $selectors['cursor'] ?? null,
                $items,
                max(1, (int) $booth->version),
            )->header('Cache-Control', 'no-store');
        });
    }

    public function record(Request $request, string $chapterId, string $boothId): JsonResponse
    {
        $actionKey = BoothSupport::requireActionKey($request);
        $actor = $request->user();
        $boothUuid = OpeningDraftInput::requireUuid($boothId, 'booth identifier');
        $raw = $request->all();
        BoothSupport::rejectUnexpectedFields($raw, ['expected_booth_version', 'counted_at', 'lines', 'evidence']);

        $expectedBoothVersion = $raw['expected_booth_version'] ?? null;
        if (! is_int($expectedBoothVersion) || $expectedBoothVersion < 1) {
            throw BoothSupport::validationError('/expected_booth_version', 'invalid_type', 'expected_booth_version must be a positive integer.');
        }
        $countedAt = BoothSupport::parseUtcInstant($raw['counted_at'] ?? null, '/counted_at');
        if (! is_array($raw['lines'] ?? null) || ! array_is_list($raw['lines']) || $raw['lines'] === [] || count($raw['lines']) > 100) {
            throw BoothSupport::validationError('/lines', 'required', 'lines must be a non-empty array of 1 to 100 items.');
        }
        $evidenceBytes = BoothSupport::validateEvidenceBytes($raw['evidence'] ?? null, '/evidence');

        $fingerprint = CanonicalJson::sha256([
            'op' => 'recordBoothClosingCount',
            'booth_id' => $boothUuid,
            'body' => $raw,
        ]);
        $scope = BoothSupport::actionScope($chapterId, $actor->id, 'recordBoothClosingCount', $actionKey);

        if ($existing = ActionReceipt::where($scope)->first()) {
            return BoothSupport::replay($existing, $fingerprint);
        }

        return DB::transaction(function () use ($scope, $fingerprint, $chapterId, $boothUuid, $actor, $expectedBoothVersion, $countedAt, $raw, $evidenceBytes): JsonResponse {
            $authority = ChapterAuthority::forChapter($actor, $chapterId);
            $authority->requireAction('booth_counts.record');
            $authority->lockPoliciesFor(['booth_counts.record']);

            $booth = BoothSupport::findBooth($chapterId, $boothUuid, forUpdate: true);
            if ($existing = ActionReceipt::where($scope)->sharedLock()->first()) {
                return BoothSupport::replay($existing, $fingerprint);
            }

            $affectedActors = BoothSupport::historicalBoothActorIds($booth);
            if (in_array($actor->id, $affectedActors, true)) {
                throw new ContractException(403, 'independence_required', 'Current or former booth custodians and cashiers cannot record closing counts.');
            }

            if ((int) $booth->version !== $expectedBoothVersion) {
                throw BoothSupport::conflict('version_conflict', 'Booth version mismatch.', BoothSupport::serializeBooth($booth));
            }
            if (! in_array($booth->status, ['checked_out', 'trading', 'closing_in_progress'], true)) {
                throw BoothSupport::conflict('invalid_transition', 'Booth status does not permit closing counts.', BoothSupport::serializeBooth($booth));
            }

            $now = now('UTC');
            $countId = (string) Str::uuid();

            try {
                $this->evidence->verifyCurrentBytes(
                    $chapterId,
                    $evidenceBytes,
                    'booth_count_sheet',
                    fn (EvidenceRecord $r): bool => $r->record_id === $booth->id,
                );
            } catch (ContractException $e) {
                if ($e->statusCode === 409) {
                    throw BoothSupport::conflict($e->errorCode, $e->getMessage(), BoothSupport::serializeBooth($booth));
                }
                throw $e;
            }

            if (BoothCount::where('evidence_version_id', $evidenceBytes['version_id'])->lockForUpdate()->exists()) {
                throw BoothSupport::conflict('evidence_mismatch', 'Evidence version already used for another closing count.', BoothSupport::serializeBooth($booth));
            }

            // Lock booth custody movements and lots in deterministic order before computing expected quantities.
            $checkouts = BoothCheckout::where('chapter_id', $chapterId)->where('booth_id', $booth->id)->where('status', 'posted')->with('lines')->orderBy('id')->lockForUpdate()->get();
            $sales = BoothSale::where('chapter_id', $chapterId)->where('booth_id', $booth->id)->with('lines')->orderBy('id')->lockForUpdate()->get();
            $returns = BoothReturn::where('chapter_id', $chapterId)->where('booth_id', $booth->id)->where('status', 'posted')->orderBy('id')->lockForUpdate()->get();
            $postedAdjs = Adj::where('chapter_id', $chapterId)->where('booth_id', $booth->id)->whereIn('status', ['resolved', 'posted_pending_followup'])->orderBy('id')->lockForUpdate()->get();

            $lots = InventoryLot::where('chapter_id', $chapterId)
                ->where('location_id', $booth->location_id)
                ->where('custody', 'BOOTH')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();
            StockHold::where('chapter_id', $chapterId)->where('status', 'active')->orderBy('id')->lockForUpdate()->get();
            if ($lots->isNotEmpty()) {
                StockHoldRange::where('chapter_id', $chapterId)->whereIn('lot_id', $lots->pluck('id')->all())->orderBy('id')->lockForUpdate()->get();
            }

            $expectedByVariant = $this->computeExpectedByVariant($checkouts, $sales, $returns, $postedAdjs, $lots);
            $variantIds = array_values(array_unique([
                ...array_keys($expectedByVariant),
                ...array_filter(array_map(fn ($l) => is_array($l) ? ($l['variant_id'] ?? null) : null, $raw['lines'])),
            ]));
            $variants = CatalogueVariant::where('chapter_id', $chapterId)->whereIn('id', $variantIds)->get()->keyBy('id');

            $seenVariants = [];
            $parsedLines = [];
            foreach ($raw['lines'] as $idx => $lineIn) {
                if (! is_array($lineIn)) {
                    throw BoothSupport::validationError("/lines/{$idx}", 'invalid_type', 'Count line must be an object.');
                }
                BoothSupport::rejectUnexpectedFields($lineIn, ['variant_id', 'usable_quantity', 'damaged_quantity', 'unexplained_quantity', 'condition'], "/lines/{$idx}");
                $vid = BoothSupport::requireUuid($lineIn['variant_id'] ?? null, "/lines/{$idx}/variant_id", 'variant_id');
                if (isset($seenVariants[$vid])) {
                    throw BoothSupport::validationError("/lines/{$idx}/variant_id", 'invalid_format', 'Duplicate variant_id in closing count.');
                }
                $seenVariants[$vid] = true;
                $variant = $variants->get($vid);
                if (! $variant) {
                    throw BoothSupport::validationError("/lines/{$idx}/variant_id", 'invalid_format', 'Variant not found in chapter.');
                }
                $scale = (int) $variant->quantity_scale;
                $usable = BoothSupport::parseStockQuantity($lineIn['usable_quantity'] ?? null, $scale, "/lines/{$idx}/usable_quantity");
                $damaged = BoothSupport::parseStockQuantity($lineIn['damaged_quantity'] ?? null, $scale, "/lines/{$idx}/damaged_quantity");
                $unexplained = BoothSupport::parseStockQuantity($lineIn['unexplained_quantity'] ?? null, $scale, "/lines/{$idx}/unexplained_quantity");
                $condition = $lineIn['condition'] ?? null;
                if (! is_string($condition) || trim($condition) === '' || mb_strlen($condition) > 500) {
                    throw BoothSupport::validationError("/lines/{$idx}/condition", 'required', 'condition must be a non-empty string up to 500 chars.');
                }
                $expected = BcMath::format($expectedByVariant[$vid] ?? '0', $scale);
                $diff = BcMath::sub($expected, BcMath::add($usable, $damaged, $scale), $scale);
                $absDiff = str_starts_with($diff, '-') ? substr($diff, 1) : $diff;
                if (BcMath::comp($unexplained, BcMath::format($absDiff, $scale), $scale) !== 0) {
                    throw BoothSupport::validationError(
                        "/lines/{$idx}/unexplained_quantity",
                        'invalid_format',
                        'unexplained_quantity must equal abs(expected_quantity - usable_quantity - damaged_quantity).',
                    );
                }

                $parsedLines[] = [
                    'line_id' => (string) Str::uuid(),
                    'variant_id' => $vid,
                    'scale' => $scale,
                    'expected_quantity' => $expected,
                    'usable_quantity' => $usable,
                    'damaged_quantity' => $damaged,
                    'unexplained_quantity' => $unexplained,
                    'condition' => trim($condition),
                ];
            }

            foreach ($expectedByVariant as $vid => $expQty) {
                $scale = (int) ($variants->get($vid)?->quantity_scale ?? 0);
                if (! isset($seenVariants[$vid]) && BcMath::comp($expQty, '0', $scale) > 0) {
                    throw BoothSupport::validationError('/lines', 'required', "Closing count must include affected variant {$vid}.");
                }
            }

            $materialLines = array_map(fn (array $l): array => [
                'variant_id' => $l['variant_id'],
                'usable_quantity' => $l['usable_quantity'],
                'damaged_quantity' => $l['damaged_quantity'],
                'unexplained_quantity' => $l['unexplained_quantity'],
                'condition' => $l['condition'],
            ], $parsedLines);
            $material = [
                'chapter_id' => $chapterId,
                'booth_id' => $booth->id,
                'count_id' => $countId,
                'counted_at' => BoothSupport::formatUtc($countedAt),
                'lines' => $materialLines,
            ];
            $snapshot = [
                'target' => ['purpose' => 'booth_count_sheet', 'record_id' => $booth->id],
                'material_version' => 1,
                'sha256' => CanonicalJson::sha256($material),
            ];
            $binding = $this->evidence->recordMatch(
                $chapterId,
                $actor->id,
                $snapshot,
                $evidenceBytes,
                null,
                $actor->id,
                BoothSupport::formatUtc($now),
                BoothSupport::serializeBooth($booth),
            );

            // Connector G: place damage holds + create at most one booth_damage ADJ and one booth_count_variance ADJ.
            $damagedLines = array_values(array_filter($parsedLines, fn (array $l): bool => BcMath::isPositive($l['damaged_quantity'])));
            $varianceLines = array_values(array_filter($parsedLines, fn (array $l): bool => BcMath::isPositive($l['unexplained_quantity'])));

            $damageAdj = null;
            $varianceAdj = null;
            $heldLotIds = [];

            if ($damagedLines !== []) {
                $damageAdjId = (string) Str::uuid();
                [$hold, $lotIds, $lotByLine] = $this->placeDamageHold($booth, $countId, $damageAdjId, $damagedLines, $lots, $actor->id, $now);
                $heldLotIds = $lotIds;
                $adjLines = array_map(fn (array $l): array => [
                    'source_line_id' => $l['line_id'],
                    'variant_id' => $l['variant_id'],
                    'stock_lot_id' => $lotByLine[$l['line_id']] ?? null,
                    'expected_quantity' => $l['damaged_quantity'],
                    'counted_quantity' => BcMath::format('0', $l['scale']),
                ], $damagedLines);

                $damageAdj = Adj::create([
                    'id' => $damageAdjId,
                    'chapter_id' => $chapterId,
                    'booth_id' => $booth->id,
                    'booth_closing_count_id' => $countId,
                    'adj_kind' => 'booth_damage',
                    'reference_number' => null,
                    'status' => 'draft',
                    'version' => 1,
                    'material_version' => 1,
                    'prepared_by' => $actor->id,
                    'affected_custodian_user_ids_json' => $affectedActors,
                    'source_json' => ['booth_id' => $booth->id, 'booth_closing_count_id' => $countId],
                    'lines_json' => $adjLines,
                    'reason' => 'Booth damage recorded on closing count.',
                    'latest_reason' => null,
                    'recount_json' => null,
                    'movement_ids_json' => [],
                    'followups_json' => [
                        'replacement_pending' => false,
                        'quarantine_pending' => false,
                        'financial_pending' => false,
                        'supplier_pending' => false,
                        '_damage_hold_id' => $hold->id,
                    ],
                ]);
                AdjSupport::recordHistory($damageAdj, 'createAdj', $actor->id, $now, null, $this->adjHistoryRead, $authority);
            }

            if ($varianceLines !== []) {
                $varianceAdjId = (string) Str::uuid();
                $adjLines = array_map(function (array $l) use ($lots): array {
                    $lot = $lots->where('variant_id', $l['variant_id'])->where('condition', 'USABLE')->first();

                    return [
                        'source_line_id' => $l['line_id'],
                        'variant_id' => $l['variant_id'],
                        'stock_lot_id' => $lot?->id,
                        'expected_quantity' => $l['expected_quantity'],
                        'counted_quantity' => BcMath::add($l['usable_quantity'], $l['damaged_quantity'], $l['scale']),
                    ];
                }, $varianceLines);

                $varianceAdj = Adj::create([
                    'id' => $varianceAdjId,
                    'chapter_id' => $chapterId,
                    'booth_id' => $booth->id,
                    'booth_closing_count_id' => $countId,
                    'adj_kind' => 'booth_count_variance',
                    'reference_number' => null,
                    'status' => 'draft',
                    'version' => 1,
                    'material_version' => 1,
                    'prepared_by' => $actor->id,
                    'affected_custodian_user_ids_json' => $affectedActors,
                    'source_json' => ['booth_id' => $booth->id, 'booth_closing_count_id' => $countId],
                    'lines_json' => $adjLines,
                    'reason' => 'Unexplained booth count variance recorded on closing count.',
                    'latest_reason' => null,
                    'recount_json' => null,
                    'movement_ids_json' => [],
                    'followups_json' => [
                        'replacement_pending' => false,
                        'quarantine_pending' => false,
                        'financial_pending' => false,
                        'supplier_pending' => false,
                    ],
                ]);
                AdjSupport::recordHistory($varianceAdj, 'createAdj', $actor->id, $now, null, $this->adjHistoryRead, $authority);
            }

            $storedLines = array_map(fn (array $l): array => [
                'variant_id' => $l['variant_id'],
                'usable_quantity' => $l['usable_quantity'],
                'damaged_quantity' => $l['damaged_quantity'],
                'unexplained_quantity' => $l['unexplained_quantity'],
                'condition' => $l['condition'],
                'expected_quantity' => $l['expected_quantity'],
                'damage_adj_id' => BcMath::isPositive($l['damaged_quantity']) ? $damageAdj?->id : null,
                'variance_adj_id' => BcMath::isPositive($l['unexplained_quantity']) ? $varianceAdj?->id : null,
            ], $parsedLines);

            $count = BoothCount::create([
                'id' => $countId,
                'chapter_id' => $chapterId,
                'booth_id' => $booth->id,
                'counted_at' => $countedAt,
                'recorded_by' => $actor->id,
                'version' => 1,
                'material_version' => 1,
                'lines_json' => $storedLines,
                'evidence_json' => $evidenceBytes,
                'snapshot_json' => $snapshot,
                'evidence_confirmation_id' => $binding->id,
                'evidence_version_id' => $evidenceBytes['version_id'],
            ]);

            foreach ($parsedLines as $l) {
                BoothCountLine::create([
                    'id' => $l['line_id'],
                    'chapter_id' => $chapterId,
                    'booth_count_id' => $count->id,
                    'variant_id' => $l['variant_id'],
                    'expected_quantity' => $l['expected_quantity'],
                    'usable_quantity' => $l['usable_quantity'],
                    'damaged_quantity' => $l['damaged_quantity'],
                    'unexplained_quantity' => $l['unexplained_quantity'],
                    'condition' => $l['condition'],
                    'damage_adj_id' => BcMath::isPositive($l['damaged_quantity']) ? $damageAdj?->id : null,
                    'variance_adj_id' => BcMath::isPositive($l['unexplained_quantity']) ? $varianceAdj?->id : null,
                ]);
            }

            $booth->status = 'closing_in_progress';
            $booth->version += 1;
            $booth->save();
            BoothSupport::recordBoothHistory($booth, $actor->id, $now, 'Closing count recorded.');

            $serialized = $this->serialize($count);
            BoothSupport::storeReceipt($scope, $fingerprint, 'booth_count', $count->id, 1, 1, $serialized, 201, $now, (string) Str::uuid());

            $this->outbox->recordIntent('stage4.booth.changed.v1', $chapterId, $booth->id, (int) $booth->version, (int) $booth->material_version, committedAt: $now);
            foreach ([$damageAdj, $varianceAdj] as $createdAdj) {
                if ($createdAdj) {
                    $this->outbox->recordIntent('stage4.adj.changed.v1', $chapterId, $createdAdj->id, (int) $createdAdj->version, (int) $createdAdj->material_version, committedAt: $now);
                }
            }
            foreach (array_unique($heldLotIds) as $lotId) {
                $lot = $lots->firstWhere('id', $lotId);
                if ($lot) {
                    $this->outbox->recordIntent('stage1.stock-lot.changed.v1', $chapterId, $lot->id, (int) $lot->stock_version, (int) $lot->material_version, committedAt: $now);
                }
            }

            return BoothSupport::createdOrOk($serialized, 201);
        });
    }

    /** @return array<string, string> */
    private function computeExpectedByVariant($checkouts, $sales, $returns, $postedAdjs, $lots): array
    {
        $totals = [];
        foreach ($checkouts as $chk) {
            foreach ($chk->lines as $l) {
                $totals[$l->variant_id] = BcMath::add($totals[$l->variant_id] ?? '0', (string) $l->actual_quantity, 6);
            }
        }
        foreach ($sales as $sale) {
            foreach ($sale->lines as $l) {
                $totals[$l->variant_id] = BcMath::sub($totals[$l->variant_id] ?? '0', (string) $l->quantity, 6);
            }
        }
        foreach ($returns as $ret) {
            foreach ($ret->lines_json ?? [] as $l) {
                $vid = (string) ($l['variant_id'] ?? '');
                if ($vid !== '') {
                    $totals[$vid] = BcMath::sub($totals[$vid] ?? '0', (string) ($l['quantity'] ?? '0'), 6);
                }
            }
        }
        foreach ($postedAdjs as $adj) {
            foreach ($adj->lines_json ?? [] as $l) {
                $vid = (string) ($l['variant_id'] ?? '');
                if ($vid === '') {
                    continue;
                }
                $delta = BcMath::sub((string) ($l['counted_quantity'] ?? '0'), (string) ($l['expected_quantity'] ?? '0'), 6);
                $totals[$vid] = BcMath::add($totals[$vid] ?? '0', $delta, 6);
            }
        }
        foreach ($lots as $lot) {
            if (! array_key_exists($lot->variant_id, $totals) && BcMath::isPositive((string) $lot->quantity_on_hand)) {
                $totals[$lot->variant_id] = (string) $lot->quantity_on_hand;
            }
        }

        return $totals;
    }

    /**
     * @param  list<array<string, mixed>>  $damagedLines
     * @return array{0: StockHold, 1: list<string>, 2: array<string, string>}
     */
    private function placeDamageHold(
        Booth $booth,
        string $countId,
        string $damageAdjId,
        array $damagedLines,
        $lots,
        string $actorId,
        CarbonInterface $now,
    ): array {
        $usableLots = $lots->where('condition', 'USABLE')->values();
        $eventIdsByLot = $usableLots->mapWithKeys(fn (InventoryLot $l): array => [$l->id => $booth->event_id])->all();
        $lotRanges = $this->stockView->loadBoothLotRanges($usableLots, lock: true, at: $now, eventIdsByLot: $eventIdsByLot);

        $hold = StockHold::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $booth->chapter_id,
            'status' => 'active',
            'version' => 1,
            'material_version' => 1,
            'reason_code' => 'booth_damage',
            'reason' => "Booth damage count {$countId} (ADJ {$damageAdjId})",
            'placed_by_user_id' => $actorId,
            'placed_at' => $now,
        ]);

        $heldLotIds = [];
        $lotByLine = [];

        foreach ($damagedLines as $line) {
            $scale = (int) $line['scale'];
            $remaining = $line['damaged_quantity'];

            foreach ($usableLots->where('variant_id', $line['variant_id']) as $lot) {
                if (! BcMath::isPositive($remaining)) {
                    break;
                }
                $segIntervals = array_map(fn (array $s): array => [
                    'basis_segment_id' => $s['basis_segment_id'],
                    'offset' => BcMath::str($s['offset']),
                    'quantity' => BcMath::str($s['quantity']),
                ], $this->eligibility->segments($lot));
                $blocked = [
                    ...($lotRanges[$lot->id]['consumed'] ?? []),
                    ...($lotRanges[$lot->id]['holds'] ?? []),
                    ...($lotRanges[$lot->id]['pending_returns'] ?? []),
                ];
                $free = BcMath::subtractIntervals($segIntervals, $blocked);
                usort($free, fn (array $a, array $b): int => BcMath::comp($a['offset'], $b['offset']));

                foreach ($free as $interval) {
                    if (! BcMath::isPositive($remaining)) {
                        break;
                    }
                    $take = BcMath::comp($interval['quantity'], $remaining, $scale) >= 0 ? $remaining : $interval['quantity'];
                    $takeFormatted = BcMath::format($take, $scale);
                    if (! BcMath::isPositive($takeFormatted)) {
                        continue;
                    }
                    $basisSegId = $lot->basis_segment_id ?? $lot->id;
                    foreach ($segIntervals as $seg) {
                        if (BcMath::intervalContains($seg['offset'], $seg['quantity'], $interval['offset'], $takeFormatted)) {
                            $basisSegId = $seg['basis_segment_id'] ?? $basisSegId;
                            break;
                        }
                    }

                    StockHoldRange::create([
                        'id' => (string) Str::uuid(),
                        'chapter_id' => $booth->chapter_id,
                        'hold_id' => $hold->id,
                        'lot_id' => $lot->id,
                        'basis_segment_id' => $basisSegId,
                        'offset_quantity' => BcMath::format($interval['offset'], $scale),
                        'quantity' => $takeFormatted,
                    ]);
                    $lotRanges[$lot->id]['holds'][] = ['offset' => $interval['offset'], 'quantity' => $takeFormatted];
                    $heldLotIds[] = $lot->id;
                    $lotByLine[$line['line_id']] ??= $lot->id;
                    $remaining = BcMath::sub($remaining, $takeFormatted, $scale);
                }
            }

            if (BcMath::isPositive($remaining)) {
                throw BoothSupport::conflict('insufficient_booth_stock', 'Insufficient unheld booth custody to hold damaged units.', BoothSupport::serializeBooth($booth));
            }
        }

        StockHoldHistory::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $booth->chapter_id,
            'hold_id' => $hold->id,
            'version' => 1,
            'material_version' => 1,
            'event_type' => 'placed',
            'actor_user_id' => $actorId,
            'snapshot_json' => ['hold_id' => $hold->id, 'booth_id' => $booth->id, 'count_id' => $countId],
            'created_at' => $now,
        ]);

        return [$hold, $heldLotIds, $lotByLine];
    }

    /** @return array<string, mixed> */
    public function serialize(BoothCount $count): array
    {
        return [
            'id' => $count->id,
            'booth_id' => $count->booth_id,
            'version' => (int) $count->version,
            'material_version' => (int) $count->material_version,
            'counted_at' => BoothSupport::formatUtc($count->counted_at),
            'recorded_by' => $count->recorded_by,
            'lines' => array_values($count->lines_json ?? []),
            'evidence' => $count->evidence_json,
            'snapshot' => $count->snapshot_json,
            'evidence_confirmation_id' => $count->evidence_confirmation_id,
        ];
    }
}
