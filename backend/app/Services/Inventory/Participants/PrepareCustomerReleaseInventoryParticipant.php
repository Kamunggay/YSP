<?php

declare(strict_types=1);

namespace App\Services\Inventory\Participants;

use App\Http\Requests\AuthInput;
use App\Http\Requests\CustomerReleaseInput;
use App\Http\Requests\OpeningDraftInput;
use App\Http\Resources\BuyerResource;
use App\Http\Resources\CustomerReleaseResource;
use App\Http\Resources\RepfResource;
use App\Models\CatalogueVariant;
use App\Models\CustomerRelease;
use App\Models\CustomerReleaseHistory;
use App\Models\CustomerReleaseMovement;
use App\Models\InventoryLot;
use App\Models\LotRestrictionAssignment;
use App\Models\SalesOrder;
use App\Models\SalesOrderLine;
use App\Models\StockHoldRange;
use App\Models\User;
use App\Services\Inventory\InventoryReport;
use App\Services\Inventory\PhysicalPostingService;
use App\Services\Inventory\StockEligibilityEvaluator;
use App\Services\Inventory\StockViewQueryService;
use App\Services\Notifications\DomainNotificationOutboxService;
use App\Services\Shared\BcMath;
use App\Services\Shared\CanonicalJson;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;

final class PrepareCustomerReleaseInventoryParticipant implements CustomerReleaseInventoryParticipant
{
    public const REJECTION_REASONS = [
        'authority_denied',
        'version_conflict',
        'reservation_conflict',
        'stock_held',
        'stock_ineligible',
        'insufficient_release_coverage',
        'evidence_mismatch',
        'already_posted',
        'handover_unresolved',
    ];

    private const TOP_KEYS = [
        'chapter_id',
        'actor_id',
        'operation_id',
        'release',
        'commit_request',
        'evidence_check',
        'coverage_check',
        'reservation_check',
        'lines',
    ];

    private const LINE_KEYS = [
        'so_line_id',
        'reservation_id',
        'variant_id',
        'unit_id',
        'location_id',
        'quantity',
        'intervals',
    ];

    private const INTERVAL_KEYS = [
        'lot_id',
        'basis_segment_id',
        'offset_quantity',
        'quantity',
    ];

    public function __construct(
        private readonly PhysicalPostingService $postingService,
        private readonly StockEligibilityEvaluator $eligibility,
        private readonly StockViewQueryService $stockView,
        private readonly InventoryReport $inventoryReport,
        private readonly DomainNotificationOutboxService $outbox,
    ) {}

    public function prepareCustomerReleaseInventory(array $input): array
    {
        $this->assertClosedInput($input);

        // Enforce single outer commit owned by postCustomerRelease; never create nested transactions.
        if (DB::transactionLevel() === 0) {
            throw new LogicException('prepareCustomerReleaseInventory must execute inside an active database transaction.');
        }

        $releaseArr = $input['release'];
        $fence = (string) ($releaseArr['handover_fence'] ?? 'none');
        $status = (string) ($releaseArr['status'] ?? '');

        if ($status === 'posted' || $fence === 'committed') {
            return $this->rejected('already_posted');
        }
        if ($fence === 'disputed' || $fence === 'unresolved') {
            return $this->rejected('handover_unresolved');
        }
        if ($status !== 'acknowledged' || empty($releaseArr['acknowledgment']['acknowledgment_id'])) {
            return $this->rejected('evidence_mismatch');
        }
        if (($input['evidence_check']['outcome'] ?? null) !== 'ready') {
            return $this->rejected('evidence_mismatch');
        }
        if (($input['coverage_check']['outcome'] ?? null) !== 'ready') {
            return $this->rejected('insufficient_release_coverage');
        }
        if (($input['reservation_check']['outcome'] ?? null) !== 'ready') {
            return $this->rejected('reservation_conflict');
        }

        $chapterId = (string) $input['chapter_id'];
        $actorId = (string) $input['actor_id'];
        $now = CarbonImmutable::instance(now('UTC'))->utc();

        $release = CustomerRelease::where('chapter_id', $chapterId)
            ->whereKey((string) ($releaseArr['id'] ?? ''))
            ->lockForUpdate()
            ->first();
        if (! $release) {
            return $this->rejected('version_conflict');
        }

        $commit = $input['commit_request'];
        $check = $input['evidence_check'];
        if ($commit['expected_version'] !== (int) $release->version
            || $commit['expected_material_version'] !== (int) $release->material_version) {
            return $this->rejected('version_conflict');
        }
        if ($check['acknowledgment_id'] !== $commit['acknowledgment_id']
            || $check['acknowledgment_id'] !== $release->acknowledgment_id
            || CanonicalJson::encode($check['snapshot']) !== CanonicalJson::encode($release->snapshot_json)
            || CanonicalJson::encode($check['binding']) !== CanonicalJson::encode($release->acknowledgment_json['evidence_binding']['bytes'] ?? null)) {
            return $this->rejected('evidence_mismatch');
        }

        $so = SalesOrder::where('chapter_id', $chapterId)->whereKey($release->so_id)->lockForUpdate()->first();
        if (! $so || $so->status === 'canceled'
            || $commit['expected_so_material_version'] !== (int) $so->material_version) {
            return $this->rejected('version_conflict');
        }

        $soLines = SalesOrderLine::where('so_id', $so->id)->orderBy('id')->lockForUpdate()->get()->keyBy('id');

        // Step 8a: lock stockroom lots deterministically and verify condition, custody, ADR 0004 sale eligibility, and holds.
        $lotIds = [];
        $deductByLot = [];
        foreach ($input['lines'] as $line) {
            foreach ($line['intervals'] as $iv) {
                $lid = (string) $iv['lot_id'];
                $lotIds[] = $lid;
                $deductByLot[$lid] = BcMath::add($deductByLot[$lid] ?? '0', (string) $iv['quantity']);
            }
        }
        $lotIds = array_values(array_unique($lotIds));
        sort($lotIds);

        $lots = InventoryLot::where('chapter_id', $chapterId)
            ->whereIn('id', $lotIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        if ($lots->count() !== count($lotIds)) {
            return $this->rejected('stock_ineligible');
        }

        $activeHoldsByLot = StockHoldRange::where('chapter_id', $chapterId)
            ->whereIn('lot_id', $lotIds)
            ->whereHas('hold', fn ($q) => $q->where('status', 'active'))
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->groupBy('lot_id');

        $restrictedLotIds = LotRestrictionAssignment::whereIn('lot_id', $lotIds)->pluck('lot_id')->flip()->all();

        foreach ($lots as $lot) {
            if (strtoupper((string) $lot->condition) !== 'USABLE' || strtoupper((string) $lot->custody) !== 'STOCKROOM') {
                return $this->rejected('stock_ineligible');
            }
            $restrictionState = $this->eligibility->restrictionState(
                $lot,
                $lot->restrictions_json,
                isset($restrictedLotIds[$lot->id]),
                'sale',
                $now,
            );
            if (! in_array($restrictionState, ['unrestricted', 'bounded'], true)) {
                return $this->rejected('stock_ineligible');
            }
            if (BcMath::comp((string) $lot->quantity_on_hand, $deductByLot[$lot->id] ?? '0') < 0) {
                return $this->rejected('reservation_conflict');
            }
        }

        foreach ($input['lines'] as $line) {
            foreach ($line['intervals'] as $iv) {
                $lotHolds = $activeHoldsByLot->get($iv['lot_id'], collect());
                foreach ($lotHolds as $hr) {
                    if (BcMath::intervalsOverlap((string) $iv['offset_quantity'], (string) $iv['quantity'], (string) $hr->offset_quantity, (string) $hr->quantity)) {
                        return $this->rejected('stock_held');
                    }
                }
            }
        }

        $physicalMovements = [];
        foreach ($lots as $lot) {
            $physicalMovements[] = [
                'lot_id' => $lot->id,
                'variant_id' => $lot->variant_id,
                'unit_id' => $lot->unit_id,
                'location_id' => $lot->location_id,
                'condition' => $lot->condition,
                'custody' => $lot->custody,
                'lot_code' => $lot->lot_code,
                'quantity' => '-'.BcMath::format($deductByLot[$lot->id], (int) $lot->quantity_scale),
                'quantity_scale' => (int) $lot->quantity_scale,
            ];
        }

        $posting = $this->postingService->createPosting(
            chapterId: $chapterId,
            sourceType: 'CUSTOMER_RELEASE',
            sourceId: $release->id,
            actorId: $actorId,
            movements: $physicalMovements,
            notes: "Customer release {$release->dr_reference}",
            sourceReference: $release->dr_reference,
        );

        $actorSummary = BuyerResource::actor(User::find($actorId), $actorId);
        $handedOverAt = $release->handed_over_at
            ?? CarbonImmutable::parse((string) ($releaseArr['acknowledgment']['handed_over_at'] ?? $now->format('Y-m-d\TH:i:s.u\Z')))->utc();

        $coverageByLine = [];
        foreach ($input['coverage_check']['consumed_items'] ?? [] as $ci) {
            $coverageByLine[$ci['so_line_id']] = $ci;
        }
        $resByLine = [];
        foreach ($input['reservation_check']['consumed_items'] ?? [] as $ri) {
            $resByLine[$ri['so_line_id']] = $ri;
        }
        $materialLinesBySoLine = [];
        foreach ($release->material_json['lines'] ?? [] as $ml) {
            $materialLinesBySoLine[$ml['so_line_id']] = $ml;
        }

        $movementModels = [];
        $lineOutcomes = [];
        $variantIds = [];

        foreach ($input['lines'] as $line) {
            $soLineId = (string) $line['so_line_id'];
            $soLine = $soLines->get($soLineId);
            $scale = (int) ($soLine?->quantity_scale ?? 0);
            $relQty = BcMath::format((string) $line['quantity'], $scale);
            $variantIds[] = (string) $line['variant_id'];

            $movModel = CustomerReleaseMovement::create([
                'id' => (string) Str::uuid(),
                'chapter_id' => $chapterId,
                'release_id' => $release->id,
                'dr_reference' => $release->dr_reference,
                'release_material_version' => (int) $release->material_version,
                'so_id' => $so->id,
                'so_line_id' => $soLineId,
                'reservation_id' => (string) $line['reservation_id'],
                'variant_id' => (string) $line['variant_id'],
                'unit_id' => (string) $line['unit_id'],
                'location_id' => (string) $line['location_id'],
                'intervals_json' => array_map(static fn (array $iv): array => $iv + ['quantity_scale' => $scale], $line['intervals']),
                'quantity' => $relQty,
                'handed_over_at' => $handedOverAt,
                'posted_at' => $now,
                'posted_by_json' => $actorSummary,
            ]);
            $movementModels[] = CustomerReleaseResource::movementArray($movModel);

            $fulfilledAfter = $soLine ? BcMath::format((string) $soLine->fulfilled_quantity, $scale) : $relQty;
            $remainingAfter = $soLine
                ? BcMath::format(BcMath::max('0', BcMath::sub((string) $soLine->ordered_quantity, BcMath::add((string) $soLine->fulfilled_quantity, (string) $soLine->canceled_quantity))), $scale)
                : '0';
            $cov = $coverageByLine[$soLineId] ?? [];
            $resItem = $resByLine[$soLineId] ?? [];
            $matLine = $materialLinesBySoLine[$soLineId] ?? [];

            $lineOutcomes[] = [
                'so_line_id' => $soLineId,
                'reservation_id' => (string) $line['reservation_id'],
                'variant_id' => (string) $line['variant_id'],
                'released_quantity' => $relQty,
                'so_line_fulfilled_quantity_after' => $fulfilledAfter,
                'so_line_remaining_quantity_after' => $remainingAfter,
                'from_demand_state' => (string) ($matLine['reservation_status'] ?? 'reserved_paid_protected'),
                'to_demand_state' => (string) ($resItem['line_demand_state_after'] ?? $soLine?->demand_state ?? 'fulfilled'),
                'consumed_coverage_php' => BcMath::format((string) ($cov['consumed_coverage_php'] ?? $matLine['batch_line_merchandise_value_php'] ?? '0.00'), 2),
                'remaining_line_coverage_php' => BcMath::format((string) ($cov['remaining_line_coverage_php'] ?? '0.00'), 2),
                'stock_lot_ids' => array_values(array_unique(array_column($line['intervals'], 'lot_id'))),
            ];
        }

        // Step 8b: Advance top-level SalesOrder status/version and refresh ROP visibility synchronously.
        $soStatusBefore = (string) $so->status;
        $allFulfilled = $soLines->every(function (SalesOrderLine $l): bool {
            $rem = BcMath::sub((string) $l->ordered_quantity, BcMath::add((string) $l->fulfilled_quantity, (string) $l->canceled_quantity));

            return ! BcMath::isPositive($rem);
        });
        $soStatusAfter = $allFulfilled ? 'fulfilled' : 'partially_fulfilled';
        $soVersionAfter = (int) $so->version + 1;
        $so->update([
            'status' => $soStatusAfter,
            'version' => $soVersionAfter,
            'updated_at' => $now,
        ]);

        $ropSnapshots = $this->computeRopSnapshots($chapterId, array_values(array_unique($variantIds)), $now);

        $outcome = [
            'posting_id' => $posting->id,
            'release_id' => $release->id,
            'so_id' => $so->id,
            'so_status_before' => $soStatusBefore,
            'so_status_after' => $soStatusAfter,
            'so_version_after' => $soVersionAfter,
            'acknowledgment_id' => (string) $release->acknowledgment_id,
            'posted_at' => RepfResource::instant($now),
            'posted_by' => $actorSummary,
            'rop_visibility_refreshed' => true,
            'movements' => $movementModels,
            'line_outcomes' => $lineOutcomes,
            'rop_snapshots' => $ropSnapshots,
        ];

        $updatedCoverages = [];
        $totalConsumed = '0.00';
        foreach ($release->line_coverages_json ?? [] as $lc) {
            $lid = $lc['so_line_id'];
            $cov = $coverageByLine[$lid] ?? null;
            $consumedHere = BcMath::format((string) ($cov['consumed_coverage_php'] ?? $lc['batch_line_merchandise_value_php']), 2);
            $totalConsumed = BcMath::format(BcMath::add($totalConsumed, $consumedHere), 2);
            $updatedCoverages[] = array_merge($lc, [
                'consumed_coverage_php' => $consumedHere,
                'unconsumed_allocated_credit_php' => BcMath::format((string) ($cov['remaining_line_coverage_php'] ?? $lc['unconsumed_allocated_credit_php']), 2),
                'source_allocation_ids' => $cov['source_allocation_ids'] ?? $lc['source_allocation_ids'],
                'includes_procurement_funding_credit' => (bool) ($cov['includes_procurement_funding_credit'] ?? $lc['includes_procurement_funding_credit']),
            ]);
        }

        // Step 9: Persist posted CustomerRelease state, history, and co-emitted outbox intents.
        $newReleaseVersion = (int) $release->version + 1;
        $release->update([
            'version' => $newReleaseVersion,
            'status' => 'posted',
            'handover_fence' => 'committed',
            'handed_over_at' => $handedOverAt,
            'line_coverages_json' => $updatedCoverages,
            'total_consumed_coverage_php' => $totalConsumed,
            'posting_json' => $outcome,
            'posted_at' => $now,
            'updated_at' => $now,
        ]);

        $seq = ((int) CustomerReleaseHistory::where('release_id', $release->id)->max('sequence_no')) + 1;
        CustomerReleaseHistory::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $chapterId,
            'release_id' => $release->id,
            'sequence_no' => $seq,
            'version' => $newReleaseVersion,
            'material_version' => (int) $release->material_version,
            'action' => 'posted',
            'from_status' => 'acknowledged',
            'to_status' => 'posted',
            'actor_json' => $actorSummary,
            'reason' => null,
            'dr_reference' => $release->dr_reference,
            'occurred_at' => $now,
        ]);

        $this->outbox->recordIntent(
            'stage3.customer-release.changed.v1',
            $chapterId,
            $release->id,
            $newReleaseVersion,
            (int) $release->material_version,
            committedAt: $now,
        );
        $this->outbox->recordIntent(
            'stage3.sales-order.changed.v1',
            $chapterId,
            $so->id,
            $soVersionAfter,
            (int) ($so->material_version ?? 1),
            committedAt: $now,
        );
        foreach ($lots as $lot) {
            $freshLot = $lot->fresh();
            $this->outbox->recordIntent(
                'stage1.stock-lot.changed.v1',
                $chapterId,
                $freshLot->id,
                (int) $freshLot->stock_version,
                (int) ($freshLot->material_version ?? 1),
                committedAt: $now,
            );
        }

        return [
            'outcome' => 'ready',
            'posting' => $outcome,
        ];
    }

    /**
     * @param  list<string>  $variantIds
     * @return list<array<string, mixed>>
     */
    private function computeRopSnapshots(string $chapterId, array $variantIds, CarbonImmutable $now): array
    {
        $variants = CatalogueVariant::where('chapter_id', $chapterId)
            ->whereIn('id', $variantIds)
            ->orderBy('id')
            ->get()
            ->keyBy('id');

        $thresholds = $this->inventoryReport->thresholds($chapterId, $now, $variants);
        $lots = InventoryLot::where('chapter_id', $chapterId)
            ->whereIn('variant_id', $variantIds)
            ->whereIn('condition', ['USABLE', 'usable'])
            ->whereIn('custody', ['STOCKROOM', 'stockroom'])
            ->withExists('restrictions')
            ->orderBy('id')
            ->get();

        $ranges = $this->stockView->loadLotRanges($lots, protectSales: false, lock: false, observedAt: $now);
        $lotsByVariant = $lots->groupBy('variant_id');

        $snapshots = [];
        foreach ($variantIds as $vid) {
            $variant = $variants->get($vid);
            $scale = (int) ($variant?->quantity_scale ?? 0);
            $varLots = $lotsByVariant->get($vid, collect());

            $onHand = '0';
            $available = '0';
            foreach ($varLots as $lot) {
                $onHand = BcMath::add($onHand, (string) $lot->quantity_on_hand);
                $proj = $this->stockView->getLotAvailability($lot, $now, null, null, null, null, null, $ranges[$lot->id] ?? null);
                $available = BcMath::add($available, (string) ($proj['eligible_free_quantity'] ?? '0'));
            }

            $ropRaw = $thresholds[$vid]['rop']['quantity'] ?? null;
            $ropFormatted = $ropRaw !== null ? BcMath::format((string) $ropRaw, $scale) : null;
            $onHandFormatted = BcMath::format($onHand, $scale);

            $snapshots[] = [
                'variant_id' => $vid,
                'on_hand_after' => $onHandFormatted,
                'available_to_allocate_after' => BcMath::format($available, $scale),
                'rop_threshold' => $ropFormatted,
                'below_rop_after' => $ropFormatted !== null && BcMath::comp($onHandFormatted, $ropFormatted) <= 0,
            ];
        }

        return $snapshots;
    }

    /** @param array<string, mixed> $input */
    private function assertClosedInput(array $input): void
    {
        $this->assertExactKeys($input, self::TOP_KEYS, 'PrepareCustomerReleaseInventoryInput');
        foreach (['chapter_id', 'actor_id', 'operation_id'] as $uuidField) {
            $this->assertUuid($input[$uuidField] ?? null, $uuidField);
        }
        foreach (['release', 'commit_request', 'evidence_check', 'coverage_check', 'reservation_check'] as $objField) {
            if (! is_array($input[$objField] ?? null)) {
                throw new InvalidArgumentException("Invalid object for {$objField}.");
            }
        }

        $postRules = CustomerReleaseInput::postRules();
        $this->assertExactKeys($input['commit_request'], array_keys($postRules), 'PostCustomerReleaseRequest');
        if (Validator::make($input['commit_request'], $postRules)->fails()) {
            throw new InvalidArgumentException('Invalid PostCustomerReleaseRequest.');
        }

        $check = $input['evidence_check'];
        if (($check['outcome'] ?? null) === 'ready') {
            $this->assertExactKeys($check, ['outcome', 'binding', 'snapshot', 'acknowledgment_id'], 'CheckEvidenceBindingResult');
            $uuid = ['required', 'string', 'regex:'.AuthInput::UUID];
            $sha = ['required', 'string', 'regex:/\A[a-f0-9]{64}\z/'];
            if (Validator::make($check, [
                'acknowledgment_id' => $uuid,
                'snapshot' => ['required', 'array:target,material_version,sha256'],
                'snapshot.target' => ['required', 'array:purpose,record_id'],
                'snapshot.target.purpose' => ['required', 'in:customer_dr_acknowledgment'],
                'snapshot.target.record_id' => $uuid,
                'snapshot.material_version' => ['required', 'integer:strict', 'between:1,2147483647'],
                'snapshot.sha256' => $sha,
                'binding' => ['required', 'array:evidence_id,version_id,attachments'],
                'binding.evidence_id' => $uuid,
                'binding.version_id' => $uuid,
                'binding.attachments' => ['required', 'array', 'list', 'min:1', 'max:20'],
                'binding.attachments.*' => ['required', 'array:attachment_id,sha256'],
                'binding.attachments.*.attachment_id' => $uuid,
                'binding.attachments.*.sha256' => $sha,
            ])->fails()) {
                throw new InvalidArgumentException('Invalid CheckEvidenceBindingResult.');
            }
        } else {
            $this->assertExactKeys($check, ['outcome', 'reason'], 'CheckEvidenceBindingResult');
            $reasons = match ($check['outcome']) {
                'missing' => ['evidence_missing', 'acknowledgment_missing'],
                'invalid' => ['object_missing', 'integrity_failed', 'unsafe_content'],
                'mismatched' => ['target_mismatch', 'snapshot_changed', 'superseded_version', 'bytes_changed', 'acknowledgment_invalid'],
                default => [],
            };
            if (! in_array($check['reason'], $reasons, true)) {
                throw new InvalidArgumentException('Invalid CheckEvidenceBindingResult.');
            }
        }

        $lines = $input['lines'] ?? null;
        if (! is_array($lines) || ! array_is_list($lines) || count($lines) < 1 || count($lines) > 100) {
            throw new InvalidArgumentException('lines must be a list of 1..100 CustomerReleaseInventoryLineInput entries.');
        }

        foreach ($lines as $idx => $line) {
            if (! is_array($line)) {
                throw new InvalidArgumentException("lines[{$idx}] must be an object.");
            }
            $this->assertExactKeys($line, self::LINE_KEYS, "lines[{$idx}]");
            foreach (['so_line_id', 'reservation_id', 'variant_id', 'unit_id', 'location_id'] as $idKey) {
                $this->assertUuid($line[$idKey] ?? null, "lines[{$idx}].{$idKey}");
            }
            $this->assertPositiveQty($line['quantity'] ?? null, "lines[{$idx}].quantity");

            $intervals = $line['intervals'] ?? null;
            if (! is_array($intervals) || ! array_is_list($intervals) || count($intervals) < 1 || count($intervals) > 50) {
                throw new InvalidArgumentException("lines[{$idx}].intervals must be a list of 1..50 intervals.");
            }
            foreach ($intervals as $j => $interval) {
                if (! is_array($interval)) {
                    throw new InvalidArgumentException("lines[{$idx}].intervals[{$j}] must be an object.");
                }
                $this->assertExactKeys($interval, self::INTERVAL_KEYS, "lines[{$idx}].intervals[{$j}]");
                $this->assertUuid($interval['lot_id'] ?? null, "lines[{$idx}].intervals[{$j}].lot_id");
                $this->assertUuid($interval['basis_segment_id'] ?? null, "lines[{$idx}].intervals[{$j}].basis_segment_id");
                $this->assertNonNegativeQty($interval['offset_quantity'] ?? null, "lines[{$idx}].intervals[{$j}].offset_quantity");
                $this->assertPositiveQty($interval['quantity'] ?? null, "lines[{$idx}].intervals[{$j}].quantity");
            }
        }
    }

    /** @param list<string> $allowed */
    private function assertExactKeys(array $data, array $allowed, string $context): void
    {
        $keys = array_keys($data);
        if (array_diff($allowed, $keys) !== [] || array_diff($keys, $allowed) !== []) {
            throw new InvalidArgumentException("{$context} closed schema violation.");
        }
    }

    private function assertUuid(mixed $value, string $field): void
    {
        if (! is_string($value) || ! preg_match(AuthInput::UUID, $value)) {
            throw new InvalidArgumentException("{$field} must be a lowercase UUID.");
        }
    }

    private function assertNonNegativeQty(mixed $value, string $field): void
    {
        if (! is_string($value) || ! preg_match(OpeningDraftInput::STOCK_QTY, $value)) {
            throw new InvalidArgumentException("{$field} must be a valid StockQuantity.");
        }
    }

    private function assertPositiveQty(mixed $value, string $field): void
    {
        $this->assertNonNegativeQty($value, $field);
        if (! BcMath::isPositive((string) $value)) {
            throw new InvalidArgumentException("{$field} must be positive.");
        }
    }

    /** @return array{outcome: string, reason: string} */
    private function rejected(string $reason): array
    {
        if (! in_array($reason, self::REJECTION_REASONS, true)) {
            throw new InvalidArgumentException("Unsupported rejection reason: {$reason}");
        }

        return [
            'outcome' => 'rejected',
            'reason' => $reason,
        ];
    }
}
