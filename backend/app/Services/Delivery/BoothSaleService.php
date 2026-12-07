<?php

declare(strict_types=1);

namespace App\Services\Delivery;

use App\Exceptions\ContractException;
use App\Http\Requests\OpeningDraftInput;
use App\Http\Requests\RepfInput;
use App\Models\ActionReceipt;
use App\Models\Booth;
use App\Models\BoothCheckout;
use App\Models\BoothSale;
use App\Models\BoothSaleLine;
use App\Models\CatalogueVariant;
use App\Models\PolicyRecord;
use App\Models\VerifiedPaymentReference;
use App\Services\Authority\ChapterAuthority;
use App\Services\Inventory\Participants\PostBoothSaleInventoryParticipant;
use App\Services\Notifications\DomainNotificationOutboxService;
use App\Services\Sales\SalesFinancePolicyResolver;
use App\Services\Shared\BcMath;
use App\Services\Shared\CanonicalJson;
use App\Services\Shared\ReferenceSequenceService;
use App\Services\Shared\SnapshotPage;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class BoothSaleService
{
    public function __construct(
        private readonly ReferenceSequenceService $sequences,
        private readonly PostBoothSaleInventoryParticipant $inventory,
        private readonly DomainNotificationOutboxService $outbox,
    ) {}

    public function list(Request $request, string $boothId): JsonResponse
    {
        $authority = $request->attributes->get(ChapterAuthority::class);
        $selectors = RepfInput::selectors($request, ['entry_mode', 'channel', 'q', 'limit', 'cursor']);
        $limit = BoothSupport::parseLimit($selectors['limit'] ?? null);
        $entryMode = $selectors['entry_mode'] ?? null;
        $channel = $selectors['channel'] ?? null;
        $search = BoothSupport::parseSearch($selectors['q'] ?? null);

        if ($entryMode !== null && ! in_array($entryMode, ['live', 'manual_outage'], true)) {
            throw new ContractException(400, 'invalid_selector', 'Unsupported entry_mode selector.');
        }
        if ($channel !== null && ! in_array($channel, ['cash', 'gcash'], true)) {
            throw new ContractException(400, 'invalid_selector', 'Unsupported channel selector.');
        }

        $booth = $this->findBooth($authority, $boothId);
        $query = BoothSale::with('lines')
            ->where('chapter_id', $booth->chapter_id)
            ->where('booth_id', $booth->id)
            ->orderBy('entered_at')
            ->orderBy('id');
        if ($entryMode !== null) {
            $query->where('entry_mode', $entryMode);
        }

        $rows = $query->sharedLock()->get()->filter(function (BoothSale $sale) use ($channel, $search): bool {
            if ($channel !== null && ($sale->payment_json['channel'] ?? null) !== $channel) {
                return false;
            }
            if ($search !== null) {
                $haystack = strtolower($sale->receipt_reference.' '.($sale->payment_json['payer_name'] ?? ''));

                return str_contains($haystack, $search);
            }

            return true;
        })->values();

        $snapshotVersion = max(1, (int) ($rows->max('version') ?? $booth->version));
        $items = $rows->map(fn (BoothSale $s) => $this->serialize($s))->all();

        return SnapshotPage::response($request, $authority->chapter->id, 'booth_sales.list', Arr::except($selectors, ['cursor', 'limit']) + ['booth_id' => $booth->id], $limit, $selectors['cursor'] ?? null, $items, $snapshotVersion)
            ->header('Cache-Control', 'no-store');
    }

    public function show(Request $request, string $boothId, string $saleId): JsonResponse
    {
        RepfInput::selectors($request);
        $authority = $request->attributes->get(ChapterAuthority::class);
        $saleUuid = OpeningDraftInput::requireUuid($saleId, 'sale identifier');
        $booth = $this->findBooth($authority, $boothId);
        $sale = BoothSale::with('lines')->where('chapter_id', $booth->chapter_id)->where('booth_id', $booth->id)->whereKey($saleUuid)->sharedLock()->first();
        if (! $sale) {
            throw new ContractException(404, 'resource_not_found', 'Booth sale not found.');
        }

        return response()->json(['data' => $this->serialize($sale)])->header('Cache-Control', 'no-store');
    }

    public function print(Request $request, string $boothId, string $saleId): Response
    {
        RepfInput::selectors($request);
        $authority = $request->attributes->get(ChapterAuthority::class);
        $saleUuid = OpeningDraftInput::requireUuid($saleId, 'sale identifier');
        $booth = $this->findBooth($authority, $boothId);
        $sale = BoothSale::with('lines')->where('chapter_id', $booth->chapter_id)->where('booth_id', $booth->id)->whereKey($saleUuid)->sharedLock()->first();
        if (! $sale) {
            throw new ContractException(404, 'resource_not_found', 'Booth sale not found.');
        }

        return BoothSupport::printHtml("Booth Sale {$sale->receipt_reference}", [
            'Sale ID' => $sale->id,
            'Booth ID' => $booth->id,
            'Receipt Reference' => $sale->receipt_reference,
            'Entry Mode' => $sale->entry_mode,
            'Electronic OR Issued' => $sale->electronic_or_issued ? 'Yes' : 'No',
            'Channel' => (string) ($sale->payment_json['channel'] ?? ''),
            'Payer Name' => (string) ($sale->payment_json['payer_name'] ?? ''),
            'Total (PHP)' => BcMath::format((string) $sale->total_php, 2),
            'Original Sold At' => BoothSupport::formatUtc($sale->original_sold_at) ?? '',
            'Entered At' => BoothSupport::formatUtc($sale->entered_at) ?? '',
        ]);
    }

    public function recordLiveSale(Request $request, string $boothId): JsonResponse
    {
        $actionKey = BoothSupport::requireActionKey($request);
        $actor = $request->user();
        $chapterId = $request->attributes->get(ChapterAuthority::class)->chapter->id;
        $boothUuid = OpeningDraftInput::requireUuid($boothId, 'booth identifier');

        $raw = $request->all();
        BoothSupport::rejectUnexpectedFields($raw, ['lines', 'payment']);
        $validated = $this->validateSalePayload($raw);

        $fingerprint = CanonicalJson::sha256(['op' => 'recordBoothLiveSale', 'booth_id' => $boothUuid, 'body' => $validated]);
        $scope = BoothSupport::actionScope($chapterId, $actor->id, 'recordBoothLiveSale', $actionKey);

        if ($existing = ActionReceipt::where($scope)->first()) {
            return BoothSupport::replay($existing, $fingerprint);
        }

        return DB::transaction(function () use ($scope, $fingerprint, $chapterId, $boothUuid, $actor, $validated): JsonResponse {
            $authority = ChapterAuthority::forChapter($actor, $chapterId);
            $authority->requireAction('booth_sales.record');

            $booth = Booth::where('chapter_id', $chapterId)->whereKey($boothUuid)->lockForUpdate()->first();
            if (! $booth) {
                throw new ContractException(404, 'resource_not_found', 'Booth not found.');
            }
            if (! $authority->allowsDuty('FINANCE') && $actor->id !== $booth->cashier_id) {
                throw new ContractException(403, 'duty_denied', 'Only the assigned booth cashier or Finance may record live booth sales.');
            }
            if ($existing = ActionReceipt::where($scope)->sharedLock()->first()) {
                return BoothSupport::replay($existing, $fingerprint);
            }
            if (! in_array($booth->status, ['checked_out', 'trading'], true)
                || ($booth->operational_approval_json['material_version'] ?? null) !== (int) $booth->material_version
                || ($booth->financial_approval_json['material_version'] ?? null) !== (int) $booth->material_version) {
                throw BoothSupport::conflict('invalid_transition', 'Booth must be checked out or trading with current approvals.');
            }
            if (! BoothCheckout::where('booth_id', $booth->id)->where('status', 'posted')->exists()) {
                throw BoothSupport::conflict('invalid_transition', 'At least one signed checkout must be posted before booth trading.');
            }

            BoothSupport::requireBoothPolicy($chapterId);
            $accountsPolicy = BoothSupport::requirePaymentAccountsPolicy($chapterId);
            BoothSupport::requireChapterPolicy($chapterId, 'reference_series', 'FINANCE', 'OrReferenceSeriesPolicyValue');

            $priced = $this->priceAndValidateLines($chapterId, $booth, $validated['lines']);
            $now = now('UTC');
            $saleId = (string) Str::uuid();
            $paymentJson = $this->verifyAndClaimPayment($chapterId, $saleId, $validated['payment'], $priced['total_php'], $accountsPolicy, $actor->id, $now);
            $orRef = $this->sequences->nextReference($chapterId, 'OR', requireApprovedPolicy: true)['reference'];

            $invResult = $this->inventory->execute($booth, $saleId, $priced['lines'], $actor->id, $now, $orRef);

            $sale = BoothSale::create([
                'id' => $saleId,
                'chapter_id' => $chapterId,
                'booth_id' => $booth->id,
                'event_id' => $booth->event_id,
                'version' => 1,
                'material_version' => 1,
                'entry_mode' => 'live',
                'recorded_by' => $actor->id,
                'original_sold_at' => $now,
                'entered_at' => $now,
                'receipt_reference' => $orRef,
                'electronic_or_issued' => true,
                'independent_reconciliation_required' => true,
                'manual_or_book_id' => null,
                'manual_or_number' => null,
                'evidence_json' => null,
                'evidence_confirmation_id' => null,
                'payment_json' => $paymentJson,
                'total_php' => $priced['total_php'],
                'inventory_posting_id' => $invResult['posting_id'],
            ]);

            foreach ($priced['lines'] as $pl) {
                BoothSaleLine::create([
                    'id' => (string) Str::uuid(),
                    'chapter_id' => $chapterId,
                    'booth_sale_id' => $sale->id,
                    'variant_id' => $pl['variant_id'],
                    'quantity' => $pl['quantity'],
                    'quantity_scale' => $pl['quantity_scale'],
                    'unit_price_php' => $pl['unit_price_php'],
                    'line_total_php' => $pl['line_total_php'],
                    'movements_json' => $invResult['movements_by_variant'][$pl['variant_id']] ?? [],
                ]);
            }

            if ($booth->status === 'checked_out') {
                $booth->status = 'trading';
            }
            $booth->version += 1;
            $booth->save();
            BoothSupport::recordBoothHistory($booth, $actor->id, $now, "live_sale:{$orRef}");

            $serialized = $this->serialize($sale->fresh('lines'));
            BoothSupport::storeReceipt($scope, $fingerprint, 'booth_sale', $sale->id, 1, 1, $serialized, 201, $now, (string) Str::uuid());
            $this->outbox->recordIntent('stage4.booth.changed.v1', $chapterId, $booth->id, (int) $booth->version, (int) $booth->material_version, committedAt: $now);
            $this->outbox->recordIntent('stage4.booth-sale.changed.v1', $chapterId, $sale->id, 1, 1, committedAt: $now);

            return BoothSupport::createdOrOk($serialized, 201);
        });
    }

    /**
     * Shared payload validation for live & manual sales.
     *
     * @return array{lines: list<array{variant_id: string, quantity: string}>, payment: array<string, mixed>}
     */
    public function validateSalePayload(array $raw): array
    {
        $linesRaw = $raw['lines'] ?? null;
        if (! is_array($linesRaw) || $linesRaw === [] || ! array_is_list($linesRaw)) {
            throw BoothSupport::validationError('/lines', 'required', 'lines must be a non-empty list.');
        }
        $seen = [];
        $lines = [];
        foreach ($linesRaw as $i => $l) {
            if (! is_array($l)) {
                throw BoothSupport::validationError("/lines/{$i}", 'invalid_type', 'line must be an object.');
            }
            BoothSupport::rejectUnexpectedFields($l, ['variant_id', 'quantity'], "/lines/{$i}");
            $vid = BoothSupport::requireUuid($l['variant_id'] ?? null, "/lines/{$i}/variant_id", 'variant_id');
            if (isset($seen[$vid])) {
                throw BoothSupport::validationError("/lines/{$i}/variant_id", 'invalid_format', 'Duplicate variant_id in sale lines.');
            }
            $seen[$vid] = true;
            $qty = $l['quantity'] ?? null;
            if (! is_string($qty) || preg_match('/\A(?:0|[1-9][0-9]*)(?:\.[0-9]{1,6})?\z/', $qty) !== 1 || ! BcMath::isPositive($qty)) {
                throw BoothSupport::validationError("/lines/{$i}/quantity", 'invalid_format', 'quantity must be positive.');
            }
            $lines[] = ['variant_id' => $vid, 'quantity' => $qty];
        }

        $pay = $raw['payment'] ?? null;
        if (! is_array($pay)) {
            throw BoothSupport::validationError('/payment', 'required', 'payment is required.');
        }
        BoothSupport::rejectUnexpectedFields($pay, ['channel', 'amount_php', 'payer_name', 'received_at', 'payment_account_id', 'channel_transaction_reference'], '/payment');
        $channel = $pay['channel'] ?? null;
        if (! in_array($channel, ['cash', 'gcash'], true)) {
            throw BoothSupport::validationError('/payment/channel', 'invalid_format', 'channel must be cash or gcash.');
        }
        $amountPhp = $pay['amount_php'] ?? null;
        if (! is_string($amountPhp) || preg_match('/\A(?:0|[1-9][0-9]*)\.[0-9]{2}\z/', $amountPhp) !== 1 || BigDecimal::of($amountPhp)->compareTo('0.00') <= 0) {
            throw BoothSupport::validationError('/payment/amount_php', 'invalid_format', 'amount_php must be a positive two-decimal PHP string.');
        }
        $payer = $pay['payer_name'] ?? null;
        if (! is_string($payer) || trim($payer) === '' || strlen($payer) > 160) {
            throw BoothSupport::validationError('/payment/payer_name', 'invalid_format', 'payer_name must be 1..160 non-blank characters.');
        }
        $receivedAt = BoothSupport::parseUtcInstant($pay['received_at'] ?? null, '/payment/received_at');
        $accountId = $pay['payment_account_id'] ?? null;
        $chanRef = $pay['channel_transaction_reference'] ?? null;
        if ($channel === 'cash') {
            if ($accountId !== null || $chanRef !== null) {
                throw BoothSupport::validationError('/payment', 'invalid_format', 'Cash payments require null payment_account_id and channel_transaction_reference.');
            }
        } else {
            $accountId = BoothSupport::requireUuid($accountId, '/payment/payment_account_id', 'payment_account_id');
            if (! is_string($chanRef) || trim($chanRef) === '' || strlen($chanRef) > 120) {
                throw BoothSupport::validationError('/payment/channel_transaction_reference', 'invalid_format', 'GCash payments require a non-blank channel_transaction_reference.');
            }
        }

        return [
            'lines' => $lines,
            'payment' => [
                'channel' => $channel,
                'amount_php' => $amountPhp,
                'payer_name' => $payer,
                'received_at' => BoothSupport::formatUtc($receivedAt),
                'payment_account_id' => $accountId,
                'channel_transaction_reference' => $chanRef,
            ],
        ];
    }

    /**
     * @param  list<array{variant_id: string, quantity: string}>  $lines
     * @return array{lines: list<array{variant_id: string, quantity: string, quantity_scale: int, unit_price_php: string, line_total_php: string}>, total_php: string}
     */
    public function priceAndValidateLines(string $chapterId, Booth $booth, array $lines): array
    {
        $pricesByVariant = collect($booth->prices_json ?? [])->keyBy('variant_id');
        $variants = CatalogueVariant::where('chapter_id', $chapterId)->whereIn('id', array_column($lines, 'variant_id'))->get()->keyBy('id');

        $out = [];
        $total = BigDecimal::of('0.00');
        foreach ($lines as $idx => $l) {
            $variant = $variants->get($l['variant_id']);
            $priceEntry = $pricesByVariant->get($l['variant_id']);
            if (! $variant || ! $priceEntry) {
                throw BoothSupport::conflict('booth_payment_unverified', 'Requested variant lacks an approved booth event price.');
            }
            $scale = (int) $variant->quantity_scale;
            $frac = explode('.', $l['quantity'], 2)[1] ?? '';
            if (strlen($frac) > $scale) {
                throw BoothSupport::validationError("/lines/{$idx}/quantity", 'invalid_format', 'Quantity precision exceeds variant scale.');
            }
            $qtyFormatted = BcMath::format($l['quantity'], $scale);
            $unitPrice = BcMath::format((string) $priceEntry['price_php'], 2);
            $lineTotal = BigDecimal::of($qtyFormatted)->multipliedBy($unitPrice)->toScale(2, RoundingMode::HalfUp);
            $total = $total->plus($lineTotal);

            $out[] = [
                'variant_id' => $l['variant_id'],
                'quantity' => $qtyFormatted,
                'quantity_scale' => $scale,
                'unit_price_php' => $unitPrice,
                'line_total_php' => $lineTotal->__toString(),
            ];
        }

        return ['lines' => $out, 'total_php' => $total->toScale(2, RoundingMode::HalfUp)->__toString()];
    }

    public function verifyAndClaimPayment(
        string $chapterId,
        string $saleId,
        array $payment,
        string $expectedTotalPhp,
        PolicyRecord $accountsPolicy,
        string $actorId,
        CarbonInterface $now,
    ): array {
        if (BigDecimal::of($payment['amount_php'])->compareTo($expectedTotalPhp) !== 0) {
            throw BoothSupport::conflict('booth_payment_unverified', 'Submitted payment amount does not match server-calculated sale total.');
        }

        $channel = $payment['channel'];
        $channelRef = $payment['channel_transaction_reference'];
        $accountId = $payment['payment_account_id'];

        if ($channel === 'gcash') {
            $account = collect(SalesFinancePolicyResolver::activeAccountsFromPolicy($accountsPolicy, $chapterId))
                ->firstWhere('payment_account_id', $accountId);
            if ($account === null || $account['channel'] !== 'gcash') {
                throw BoothSupport::conflict('booth_payment_unverified', 'GCash payment account must be an active official chapter GCash account.');
            }

            $normalizedRef = strtoupper(trim((string) $channelRef));
            $dup = VerifiedPaymentReference::where('payment_account_id', $accountId)
                ->whereRaw('UPPER(TRIM(channel_transaction_reference)) = ?', [$normalizedRef])
                ->lockForUpdate()
                ->exists();
            if ($dup) {
                throw BoothSupport::conflict('duplicate_payment_reference', 'Channel transaction reference is already claimed for this payment account.');
            }

            try {
                VerifiedPaymentReference::create([
                    'id' => (string) Str::uuid(),
                    'payment_account_id' => $accountId,
                    'channel_transaction_reference' => $normalizedRef,
                    'payment_id' => $saleId,
                    'chapter_id' => $chapterId,
                    'verified_at' => $now,
                ]);
            } catch (UniqueConstraintViolationException) {
                throw BoothSupport::conflict('duplicate_payment_reference', 'Channel transaction reference is already claimed for this payment account.');
            }
        }

        return [
            'channel' => $channel,
            'amount_php' => BcMath::format($payment['amount_php'], 2),
            'payer_name' => $payment['payer_name'],
            'received_at' => $payment['received_at'],
            'payment_account_id' => $accountId,
            'channel_transaction_reference' => $channelRef,
            'verified' => true,
            'verified_by' => $actorId,
            'verified_at' => BoothSupport::formatUtc($now),
            'verification_evidence' => null,
        ];
    }

    public function serialize(BoothSale $sale): array
    {
        return [
            'id' => $sale->id,
            'booth_id' => $sale->booth_id,
            'event_id' => $sale->event_id,
            'version' => (int) $sale->version,
            'material_version' => (int) $sale->material_version,
            'entry_mode' => $sale->entry_mode,
            'recorded_by' => $sale->recorded_by,
            'original_sold_at' => BoothSupport::formatUtc($sale->original_sold_at),
            'entered_at' => BoothSupport::formatUtc($sale->entered_at),
            'receipt_reference' => $sale->receipt_reference,
            'electronic_or_issued' => (bool) $sale->electronic_or_issued,
            'independent_reconciliation_required' => (bool) $sale->independent_reconciliation_required,
            'manual_or_book_id' => $sale->manual_or_book_id,
            'manual_or_number' => $sale->manual_or_number === null ? null : (int) $sale->manual_or_number,
            'evidence' => $sale->evidence_json,
            'payment' => $sale->payment_json,
            'lines' => $sale->lines->map(fn (BoothSaleLine $l) => [
                'variant_id' => $l->variant_id,
                'quantity' => BcMath::format((string) $l->quantity, (int) $l->quantity_scale),
                'quantity_scale' => (int) $l->quantity_scale,
                'unit_price_php' => BcMath::format((string) $l->unit_price_php, 2),
                'line_total_php' => BcMath::format((string) $l->line_total_php, 2),
            ])->values()->all(),
            'total_php' => BcMath::format((string) $sale->total_php, 2),
        ];
    }

    private function findBooth(ChapterAuthority $authority, string $boothId): Booth
    {
        $uuid = OpeningDraftInput::requireUuid($boothId, 'booth identifier');
        $booth = Booth::where('chapter_id', $authority->chapter->id)->whereKey($uuid)->sharedLock()->first();
        if (! $booth || ! $authority->canReadBooth($booth, 'booth_sales.read')) {
            throw new ContractException(404, 'resource_not_found', 'Booth not found.');
        }

        return $booth;
    }
}
