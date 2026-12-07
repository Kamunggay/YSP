<?php

declare(strict_types=1);

namespace App\Services\Delivery;

use App\Exceptions\ContractException;
use App\Http\Requests\OpeningDraftInput;
use App\Http\Requests\RepfInput;
use App\Models\ActionReceipt;
use App\Models\Booth;
use App\Models\BoothCheckout;
use App\Models\BoothManualOrBook;
use App\Models\BoothManualOrSlip;
use App\Models\BoothSale;
use App\Models\BoothSaleLine;
use App\Models\DutyGrant;
use App\Models\EvidenceRecord;
use App\Models\User;
use App\Services\Authority\ChapterAuthority;
use App\Services\Evidence\Participants\CheckEvidenceBindingParticipant;
use App\Services\Inventory\Participants\PostBoothSaleInventoryParticipant;
use App\Services\Notifications\DomainNotificationOutboxService;
use App\Services\Shared\CanonicalJson;
use App\Services\Shared\SnapshotPage;
use Carbon\CarbonInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class BoothManualOrService
{
    public function __construct(
        private readonly BoothSaleService $sales,
        private readonly CheckEvidenceBindingParticipant $evidence,
        private readonly PostBoothSaleInventoryParticipant $inventory,
        private readonly DomainNotificationOutboxService $outbox,
    ) {}

    public function listBooks(Request $request, string $boothId): JsonResponse
    {
        $authority = $request->attributes->get(ChapterAuthority::class);
        $selectors = RepfInput::selectors($request, ['limit', 'cursor']);
        $limit = BoothSupport::parseLimit($selectors['limit'] ?? null);
        $booth = $this->findBooth($authority->chapter->id, $boothId);

        $books = BoothManualOrBook::with('slips')
            ->where('chapter_id', $booth->chapter_id)
            ->where('booth_id', $booth->id)
            ->orderByDesc('allocated_at')
            ->orderBy('id')
            ->sharedLock()
            ->get();

        $snapshotVersion = max(1, (int) ($books->max('version') ?? $booth->version));
        $items = $books->map(fn (BoothManualOrBook $b) => $this->serializeBook($b))->all();

        return SnapshotPage::response($request, $authority->chapter->id, 'booth_manual_or_books.list', ['booth_id' => $booth->id], $limit, $selectors['cursor'] ?? null, $items, $snapshotVersion)
            ->header('Cache-Control', 'no-store');
    }

    public function allocateBook(Request $request, string $boothId): JsonResponse
    {
        $actionKey = BoothSupport::requireActionKey($request);
        $actor = $request->user();
        $chapterId = $request->attributes->get(ChapterAuthority::class)->chapter->id;
        $boothUuid = OpeningDraftInput::requireUuid($boothId, 'booth identifier');

        $raw = $request->all();
        BoothSupport::rejectUnexpectedFields($raw, ['series_prefix', 'start_number', 'end_number', 'issued_to_user_id']);
        $prefix = $raw['series_prefix'] ?? null;
        if (! is_string($prefix) || preg_match('/\A[A-Z0-9][A-Z0-9-]{0,31}\z/', $prefix) !== 1) {
            throw BoothSupport::validationError('/series_prefix', 'invalid_format', 'series_prefix must match ^[A-Z0-9][A-Z0-9-]{0,31}$.');
        }
        $start = $this->requireInt($raw['start_number'] ?? null, '/start_number');
        $end = $this->requireInt($raw['end_number'] ?? null, '/end_number');
        if ($end < $start) {
            throw BoothSupport::validationError('/end_number', 'invalid_format', 'end_number must be >= start_number.');
        }
        $issuedTo = BoothSupport::requireUuid($raw['issued_to_user_id'] ?? null, '/issued_to_user_id', 'issued_to_user_id');

        $fingerprint = CanonicalJson::sha256([
            'op' => 'allocateBoothManualOrBook',
            'booth_id' => $boothUuid,
            'series_prefix' => $prefix,
            'start_number' => $start,
            'end_number' => $end,
            'issued_to_user_id' => $issuedTo,
        ]);
        $scope = BoothSupport::actionScope($chapterId, $actor->id, 'allocateBoothManualOrBook', $actionKey);

        if ($existing = ActionReceipt::where($scope)->first()) {
            return BoothSupport::replay($existing, $fingerprint);
        }

        return DB::transaction(function () use ($scope, $fingerprint, $chapterId, $boothUuid, $actor, $prefix, $start, $end, $issuedTo): JsonResponse {
            ChapterAuthority::forChapter($actor, $chapterId)->requireAction('booth_manual_or.allocate');

            $booth = Booth::where('chapter_id', $chapterId)->whereKey($boothUuid)->lockForUpdate()->first();
            if (! $booth) {
                throw new ContractException(404, 'resource_not_found', 'Booth not found.');
            }
            if ($existing = ActionReceipt::where($scope)->sharedLock()->first()) {
                return BoothSupport::replay($existing, $fingerprint);
            }
            if (! in_array($booth->status, ['approved', 'checked_out', 'trading', 'closing_in_progress'], true)) {
                throw BoothSupport::conflict('invalid_transition', 'Booth cannot allocate manual OR booklets in its current status.');
            }

            $policy = BoothSupport::requireBoothPolicy($chapterId);
            if (! ($policy['allow_manual_or_booklets'] ?? false)) {
                throw BoothSupport::setupBlocked([ChapterAuthority::setupBlocker('booth_policy', 'FINANCE', 'unapproved')], 'Manual OR booklets are disabled by booth_policy.');
            }
            $size = ($end - $start) + 1;
            if ($size > (int) ($policy['max_manual_or_booklet_size'] ?? 0)) {
                throw BoothSupport::validationError('/end_number', 'invalid_format', 'Booklet size exceeds booth_policy.max_manual_or_booklet_size.');
            }

            $assignee = User::whereKey($issuedTo)->sharedLock()->first();
            $membership = $assignee?->memberships()->where('chapter_id', $chapterId)->current()->sharedLock()->first();
            if (! $assignee || ! in_array($assignee->status, ['active', 'enabled'], true) || ! $membership) {
                throw BoothSupport::validationError('/issued_to_user_id', 'invalid_format', 'issued_to_user_id must hold an active chapter membership.');
            }
            $now = now('UTC');
            $hasBoothDuty = DutyGrant::where('chapter_id', $chapterId)
                ->where('user_id', $issuedTo)
                ->whereIn('duty_code', ['BOOTH_CUSTODIAN', 'BOOTH_CASHIER', 'FINANCE'])
                ->where('status', 'active')
                ->where('is_alternate', false)
                ->orderBy('id')
                ->sharedLock()
                ->get()
                ->contains(fn (DutyGrant $g): bool => ($g->valid_from === null || $g->valid_from <= $now)
                    && ($g->valid_until === null || $g->valid_until > $now));
            if (! $hasBoothDuty) {
                throw BoothSupport::validationError('/issued_to_user_id', 'invalid_format', 'issued_to_user_id must hold an active BOOTH_CUSTODIAN, BOOTH_CASHIER, or FINANCE duty.');
            }

            // Serialize range checks by (chapter_id, series_prefix)
            DB::table('booth_manual_or_series')->insertOrIgnore([
                'id' => (string) Str::uuid(),
                'chapter_id' => $chapterId,
                'series_prefix' => $prefix,
            ]);
            DB::table('booth_manual_or_series')
                ->where('chapter_id', $chapterId)
                ->where('series_prefix', $prefix)
                ->lockForUpdate()
                ->first();

            $overlap = BoothManualOrBook::where('chapter_id', $chapterId)
                ->where('series_prefix', $prefix)
                ->where('start_number', '<=', $end)
                ->where('end_number', '>=', $start)
                ->lockForUpdate()
                ->exists();
            if ($overlap) {
                throw BoothSupport::conflict('manual_or_range_overlap', 'Manual OR booklet range overlaps an existing booklet in this chapter and prefix.');
            }

            $now = now('UTC');
            $book = BoothManualOrBook::create([
                'id' => (string) Str::uuid(),
                'chapter_id' => $chapterId,
                'booth_id' => $booth->id,
                'series_prefix' => $prefix,
                'start_number' => $start,
                'end_number' => $end,
                'issued_to_user_id' => $issuedTo,
                'allocated_by' => $actor->id,
                'allocated_at' => $now,
                'status' => 'open',
                'version' => 1,
                'material_version' => 1,
                'reconciliation_json' => null,
            ]);

            $booth->version += 1;
            $booth->save();
            BoothSupport::recordBoothHistory($booth, $actor->id, $now, "manual_book_allocated:{$prefix}");

            $serialized = $this->serializeBook($book->fresh('slips'));
            BoothSupport::storeReceipt($scope, $fingerprint, 'booth_manual_or_book', $book->id, 1, 1, $serialized, 201, $now, (string) Str::uuid());
            $this->outbox->recordIntent('stage4.booth.changed.v1', $chapterId, $booth->id, (int) $booth->version, (int) $booth->material_version, committedAt: $now);

            return BoothSupport::createdOrOk($serialized, 201);
        });
    }

    public function voidReceipt(Request $request, string $boothId, string $bookId): JsonResponse
    {
        $actionKey = BoothSupport::requireActionKey($request);
        $actor = $request->user();
        $chapterId = $request->attributes->get(ChapterAuthority::class)->chapter->id;
        $boothUuid = OpeningDraftInput::requireUuid($boothId, 'booth identifier');
        $bookUuid = OpeningDraftInput::requireUuid($bookId, 'book identifier');

        $raw = $request->all();
        BoothSupport::rejectUnexpectedFields($raw, ['expected_version', 'manual_or_number', 'reason', 'evidence']);
        $expectedVersion = $this->requireInt($raw['expected_version'] ?? null, '/expected_version');
        $slipNum = $this->requireInt($raw['manual_or_number'] ?? null, '/manual_or_number');
        $reason = $raw['reason'] ?? null;
        if (! is_string($reason) || trim($reason) === '' || strlen($reason) > 500) {
            throw BoothSupport::validationError('/reason', 'required', 'reason must be 1..500 non-blank characters.');
        }
        $evidenceBytes = $this->validateEvidenceBinding($raw['evidence'] ?? null, '/evidence');

        $fingerprint = CanonicalJson::sha256(['op' => 'voidBoothManualOrReceipt', 'booth_id' => $boothUuid, 'book_id' => $bookUuid, 'body' => $raw]);
        $scope = BoothSupport::actionScope($chapterId, $actor->id, 'voidBoothManualOrReceipt', $actionKey);

        if ($existing = ActionReceipt::where($scope)->first()) {
            return BoothSupport::replay($existing, $fingerprint);
        }

        return DB::transaction(function () use ($scope, $fingerprint, $chapterId, $boothUuid, $bookUuid, $actor, $expectedVersion, $slipNum, $reason, $evidenceBytes): JsonResponse {
            ChapterAuthority::forChapter($actor, $chapterId)->requireAction('booth_manual_or.manage');

            $booth = Booth::where('chapter_id', $chapterId)->whereKey($boothUuid)->lockForUpdate()->first();
            $book = $booth ? BoothManualOrBook::where('chapter_id', $chapterId)->where('booth_id', $booth->id)->whereKey($bookUuid)->lockForUpdate()->first() : null;
            if (! $booth || ! $book) {
                throw new ContractException(404, 'resource_not_found', 'Booth manual OR booklet not found.');
            }
            if ($existing = ActionReceipt::where($scope)->sharedLock()->first()) {
                return BoothSupport::replay($existing, $fingerprint);
            }
            $book->load('slips');
            if ((int) $book->version !== $expectedVersion) {
                throw BoothSupport::conflict('version_conflict', 'Manual OR booklet version mismatch.');
            }
            if (! in_array($book->status, ['open', 'missing_slips'], true)) {
                throw BoothSupport::conflict('invalid_transition', 'Manual OR booklet is already reconciled.');
            }
            $this->assertSlipClaimable($book, $slipNum, $evidenceBytes);

            $now = now('UTC');
            $confirmationId = $this->bindManualOrSlipEvidence($chapterId, $booth, $book, $slipNum, $evidenceBytes, $actor->id, $now);

            try {
                BoothManualOrSlip::create([
                    'id' => (string) Str::uuid(),
                    'chapter_id' => $chapterId,
                    'booth_id' => $booth->id,
                    'manual_or_book_id' => $book->id,
                    'series_prefix' => $book->series_prefix,
                    'manual_or_number' => $slipNum,
                    'slip_status' => 'voided',
                    'sale_id' => null,
                    'actor_id' => $actor->id,
                    'reason' => $reason,
                    'evidence_json' => $evidenceBytes,
                    'evidence_version_id' => $evidenceBytes['version_id'],
                    'evidence_confirmation_id' => $confirmationId,
                    'recorded_at' => $now,
                ]);
            } catch (UniqueConstraintViolationException) {
                throw BoothSupport::conflict('duplicate_manual_or_reference', 'Manual OR slip or evidence version was already claimed.');
            }

            $book->version += 1;
            $book->load('slips');
            if ($book->reconciliation_json !== null && $this->computeMissingNumbers($book) === []) {
                $book->status = 'reconciled';
            }
            $book->save();

            $booth->version += 1;
            $booth->save();

            $serialized = $this->serializeBook($book->fresh('slips'));
            BoothSupport::storeReceipt($scope, $fingerprint, 'booth_manual_or_book', $book->id, (int) $book->version, (int) $book->material_version, $serialized, 200, $now, (string) Str::uuid());
            $this->outbox->recordIntent('stage4.booth.changed.v1', $chapterId, $booth->id, (int) $booth->version, (int) $booth->material_version, committedAt: $now);

            return BoothSupport::createdOrOk($serialized, 200);
        });
    }

    public function reconcileBook(Request $request, string $boothId, string $bookId): JsonResponse
    {
        $actionKey = BoothSupport::requireActionKey($request);
        $actor = $request->user();
        $chapterId = $request->attributes->get(ChapterAuthority::class)->chapter->id;
        $boothUuid = OpeningDraftInput::requireUuid($boothId, 'booth identifier');
        $bookUuid = OpeningDraftInput::requireUuid($bookId, 'book identifier');

        $raw = $request->all();
        $action = $raw['action'] ?? null;
        if ($action === 'verify_tail') {
            BoothSupport::rejectUnexpectedFields($raw, ['expected_version', 'action', 'tail']);
            $expectedVersion = $this->requireInt($raw['expected_version'] ?? null, '/expected_version');
            $tail = $raw['tail'] ?? null;
            if (! is_array($tail)) {
                throw BoothSupport::validationError('/tail', 'required', 'tail is required.');
            }
            BoothSupport::rejectUnexpectedFields($tail, ['first_unused_number', 'all_used'], '/tail');
            if (! is_bool($tail['all_used'] ?? null)) {
                throw BoothSupport::validationError('/tail/all_used', 'invalid_type', 'all_used must be boolean.');
            }
            $allUsed = $tail['all_used'];
            $firstUnused = $tail['first_unused_number'] ?? null;
            if ($allUsed && $firstUnused !== null) {
                throw BoothSupport::validationError('/tail/first_unused_number', 'invalid_format', 'first_unused_number must be null when all_used is true.');
            }
            if (! $allUsed) {
                $firstUnused = $this->requireInt($firstUnused, '/tail/first_unused_number');
            }
        } elseif ($action === 'resolve_missing') {
            BoothSupport::rejectUnexpectedFields($raw, ['expected_version', 'action', 'manual_or_number', 'reason', 'evidence']);
            $expectedVersion = $this->requireInt($raw['expected_version'] ?? null, '/expected_version');
            $slipNum = $this->requireInt($raw['manual_or_number'] ?? null, '/manual_or_number');
            $reason = $raw['reason'] ?? null;
            if (! is_string($reason) || trim($reason) === '' || strlen($reason) > 500) {
                throw BoothSupport::validationError('/reason', 'required', 'reason must be 1..500 non-blank characters.');
            }
            $evidenceBytes = $this->validateEvidenceBinding($raw['evidence'] ?? null, '/evidence');
        } else {
            throw BoothSupport::validationError('/action', 'invalid_format', 'action must be verify_tail or resolve_missing.');
        }

        $fingerprint = CanonicalJson::sha256(['op' => 'reconcileBoothManualOrBook', 'booth_id' => $boothUuid, 'book_id' => $bookUuid, 'body' => $raw]);
        $scope = BoothSupport::actionScope($chapterId, $actor->id, 'reconcileBoothManualOrBook', $actionKey);

        if ($existing = ActionReceipt::where($scope)->first()) {
            return BoothSupport::replay($existing, $fingerprint);
        }

        return DB::transaction(function () use ($scope, $fingerprint, $chapterId, $boothUuid, $bookUuid, $actor, $action, $raw): JsonResponse {
            $authority = ChapterAuthority::forChapter($actor, $chapterId);
            $authority->requireAction('booth_manual_or.reconcile');
            if ($action === 'resolve_missing' && ! $authority->allowsDuty('FINANCE')) {
                throw new ContractException(403, 'duty_denied', 'Only Finance may resolve missing manual OR numbers.');
            }

            $booth = Booth::where('chapter_id', $chapterId)->whereKey($boothUuid)->lockForUpdate()->first();
            $book = $booth ? BoothManualOrBook::where('chapter_id', $chapterId)->where('booth_id', $booth->id)->whereKey($bookUuid)->lockForUpdate()->first() : null;
            if (! $booth || ! $book) {
                throw new ContractException(404, 'resource_not_found', 'Booth manual OR booklet not found.');
            }
            if ($existing = ActionReceipt::where($scope)->sharedLock()->first()) {
                return BoothSupport::replay($existing, $fingerprint);
            }
            $book->load('slips');
            if ((int) $book->version !== (int) $raw['expected_version']) {
                throw BoothSupport::conflict('version_conflict', 'Manual OR booklet version mismatch.');
            }

            $now = now('UTC');

            if ($action === 'verify_tail') {
                if ($book->status !== 'open') {
                    throw BoothSupport::conflict('invalid_transition', 'Tail verification is only permitted on open booklets.');
                }
                $involvedActors = array_merge([$book->allocated_by, $book->issued_to_user_id], $book->slips->pluck('actor_id')->all());
                if (in_array($actor->id, $involvedActors, true)) {
                    throw new ContractException(403, 'independence_required', 'Reconciling officer must be independent of booklet allocator, assignee, and slip recorders.');
                }

                $tail = $raw['tail'];
                $allUsed = (bool) $tail['all_used'];
                $firstUnused = $tail['first_unused_number'];
                if (! $allUsed && ($firstUnused < $book->start_number || $firstUnused > $book->end_number)) {
                    throw BoothSupport::conflict('manual_or_out_of_range', 'first_unused_number is outside booklet bounds.');
                }
                if (! $allUsed) {
                    $tailClaimed = $book->slips->contains(fn (BoothManualOrSlip $s) => (int) $s->manual_or_number >= $firstUnused);
                    if ($tailClaimed) {
                        throw BoothSupport::conflict('duplicate_manual_or_reference', 'Returned unused tail contains already used or voided receipts.');
                    }
                }

                $book->reconciliation_json = [
                    'tail' => ['first_unused_number' => $firstUnused, 'all_used' => $allUsed],
                    'reconciled_by' => $actor->id,
                    'reconciled_at' => BoothSupport::formatUtc($now),
                ];
                $missing = $this->computeMissingNumbers($book);
                $book->status = $missing === [] ? 'reconciled' : 'missing_slips';
                $book->version += 1;
                $book->save();
            } else {
                if ($book->status !== 'missing_slips') {
                    throw BoothSupport::conflict('invalid_transition', 'resolve_missing is only permitted when missing slips exist.');
                }
                $slipNum = (int) $raw['manual_or_number'];
                $missing = $this->computeMissingNumbers($book);
                if (! in_array($slipNum, $missing, true)) {
                    throw BoothSupport::conflict('invalid_transition', 'Requested manual OR number is not in missing_numbers.');
                }
                $evidenceBytes = $raw['evidence'];
                if (BoothManualOrSlip::where('evidence_version_id', $evidenceBytes['version_id'])->lockForUpdate()->exists()) {
                    throw BoothSupport::conflict('evidence_mismatch', 'Evidence version has already been bound to another slip.');
                }
                $confirmationId = $this->bindManualOrSlipEvidence($chapterId, $booth, $book, $slipNum, $evidenceBytes, $actor->id, $now);

                try {
                    BoothManualOrSlip::create([
                        'id' => (string) Str::uuid(),
                        'chapter_id' => $chapterId,
                        'booth_id' => $booth->id,
                        'manual_or_book_id' => $book->id,
                        'series_prefix' => $book->series_prefix,
                        'manual_or_number' => $slipNum,
                        'slip_status' => 'resolved_missing',
                        'sale_id' => null,
                        'actor_id' => $actor->id,
                        'reason' => $raw['reason'],
                        'evidence_json' => $evidenceBytes,
                        'evidence_version_id' => $evidenceBytes['version_id'],
                        'evidence_confirmation_id' => $confirmationId,
                        'recorded_at' => $now,
                    ]);
                } catch (UniqueConstraintViolationException) {
                    throw BoothSupport::conflict('duplicate_manual_or_reference', 'Manual OR slip or evidence version was already claimed.');
                }

                $book->load('slips');
                $book->status = $this->computeMissingNumbers($book) === [] ? 'reconciled' : 'missing_slips';
                $book->version += 1;
                $book->save();
            }

            $booth->version += 1;
            $booth->save();

            $serialized = $this->serializeBook($book->fresh('slips'));
            BoothSupport::storeReceipt($scope, $fingerprint, 'booth_manual_or_book', $book->id, (int) $book->version, (int) $book->material_version, $serialized, 200, $now, (string) Str::uuid());
            $this->outbox->recordIntent('stage4.booth.changed.v1', $chapterId, $booth->id, (int) $booth->version, (int) $booth->material_version, committedAt: $now);

            return BoothSupport::createdOrOk($serialized, 200);
        });
    }

    public function recordManualSale(Request $request, string $boothId): JsonResponse
    {
        $actionKey = BoothSupport::requireActionKey($request);
        $actor = $request->user();
        $chapterId = $request->attributes->get(ChapterAuthority::class)->chapter->id;
        $boothUuid = OpeningDraftInput::requireUuid($boothId, 'booth identifier');

        $raw = $request->all();
        BoothSupport::rejectUnexpectedFields($raw, ['lines', 'payment', 'manual_or_book_id', 'manual_or_number', 'original_sold_at', 'evidence']);
        $salePayload = $this->sales->validateSalePayload(['lines' => $raw['lines'] ?? null, 'payment' => $raw['payment'] ?? null]);
        $bookId = BoothSupport::requireUuid($raw['manual_or_book_id'] ?? null, '/manual_or_book_id', 'manual_or_book_id');
        $slipNum = $this->requireInt($raw['manual_or_number'] ?? null, '/manual_or_number');
        $originalSoldAt = BoothSupport::parseUtcInstant($raw['original_sold_at'] ?? null, '/original_sold_at');
        $evidenceBytes = $this->validateEvidenceBinding($raw['evidence'] ?? null, '/evidence');

        $fingerprint = CanonicalJson::sha256(['op' => 'recordBoothManualSale', 'booth_id' => $boothUuid, 'body' => $raw]);
        $scope = BoothSupport::actionScope($chapterId, $actor->id, 'recordBoothManualSale', $actionKey);

        return DB::transaction(function () use ($scope, $fingerprint, $chapterId, $boothUuid, $bookId, $actor, $salePayload, $slipNum, $originalSoldAt, $evidenceBytes): JsonResponse {
            $authority = ChapterAuthority::forChapter($actor, $chapterId);
            $authority->requireAction('booth_manual_or.record_sale');

            $booth = Booth::where('chapter_id', $chapterId)->whereKey($boothUuid)->lockForUpdate()->first();
            $book = $booth ? BoothManualOrBook::where('chapter_id', $chapterId)->where('booth_id', $booth->id)->whereKey($bookId)->lockForUpdate()->first() : null;
            if (! $booth || ! $book) {
                throw new ContractException(404, 'resource_not_found', 'Booth or manual OR booklet not found.');
            }
            if (! $authority->canReadBooth($booth, 'booth_manual_or.record_sale')) {
                throw new ContractException(403, 'duty_denied', 'Only assigned booth officers or Finance may record manual booth sales.');
            }
            if ($existing = ActionReceipt::where($scope)->sharedLock()->first()) {
                return BoothSupport::replay($existing, $fingerprint);
            }
            if (! in_array($booth->status, ['checked_out', 'trading', 'closing_in_progress'], true)
                || ($booth->operational_approval_json['material_version'] ?? null) !== (int) $booth->material_version
                || ($booth->financial_approval_json['material_version'] ?? null) !== (int) $booth->material_version) {
                throw BoothSupport::conflict('invalid_transition', 'Booth is not in a valid state for manual outage sales.');
            }
            if (! BoothCheckout::where('booth_id', $booth->id)->where('status', 'posted')->exists()) {
                throw BoothSupport::conflict('invalid_transition', 'At least one signed checkout must be posted before manual booth sales.');
            }

            $now = now('UTC');
            if ($originalSoldAt > $now) {
                throw BoothSupport::validationError('/original_sold_at', 'invalid_format', 'original_sold_at cannot be in the future.');
            }
            if ($originalSoldAt->lt($booth->opens_at) || $originalSoldAt->gt($booth->closes_at)) {
                throw BoothSupport::validationError('/original_sold_at', 'invalid_format', 'original_sold_at must fall within the booth trading window.');
            }

            BoothSupport::requireBoothPolicy($chapterId);
            $accountsPolicy = BoothSupport::requirePaymentAccountsPolicy($chapterId);

            if (! in_array($book->status, ['open', 'missing_slips'], true)) {
                throw BoothSupport::conflict('invalid_transition', 'Manual OR booklet cannot record sales after reconciliation.');
            }
            $book->load('slips');
            $this->assertSlipClaimable($book, $slipNum, $evidenceBytes);

            $priced = $this->sales->priceAndValidateLines($chapterId, $booth, $salePayload['lines']);
            $saleId = (string) Str::uuid();
            $paymentJson = $this->sales->verifyAndClaimPayment($chapterId, $saleId, $salePayload['payment'], $priced['total_php'], $accountsPolicy, $actor->id, $now);

            $confirmationId = $this->bindManualOrSlipEvidence($chapterId, $booth, $book, $slipNum, $evidenceBytes, $actor->id, $now);
            $receiptRef = "{$book->series_prefix}-{$slipNum}";
            $invResult = $this->inventory->execute($booth, $saleId, $priced['lines'], $actor->id, $now, $receiptRef);

            $sale = BoothSale::create([
                'id' => $saleId,
                'chapter_id' => $chapterId,
                'booth_id' => $booth->id,
                'event_id' => $booth->event_id,
                'version' => 1,
                'material_version' => 1,
                'entry_mode' => 'manual_outage',
                'recorded_by' => $actor->id,
                'original_sold_at' => $originalSoldAt,
                'entered_at' => $now,
                'receipt_reference' => $receiptRef,
                'electronic_or_issued' => false,
                'independent_reconciliation_required' => true,
                'manual_or_book_id' => $book->id,
                'manual_or_number' => $slipNum,
                'evidence_json' => $evidenceBytes,
                'evidence_confirmation_id' => $confirmationId,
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

            try {
                BoothManualOrSlip::create([
                    'id' => (string) Str::uuid(),
                    'chapter_id' => $chapterId,
                    'booth_id' => $booth->id,
                    'manual_or_book_id' => $book->id,
                    'series_prefix' => $book->series_prefix,
                    'manual_or_number' => $slipNum,
                    'slip_status' => 'used',
                    'sale_id' => $sale->id,
                    'actor_id' => $actor->id,
                    'reason' => null,
                    'evidence_json' => $evidenceBytes,
                    'evidence_version_id' => $evidenceBytes['version_id'],
                    'evidence_confirmation_id' => $confirmationId,
                    'recorded_at' => $now,
                ]);
            } catch (UniqueConstraintViolationException) {
                throw BoothSupport::conflict('duplicate_manual_or_reference', 'Manual OR slip or evidence version was already claimed.');
            }

            $book->version += 1;
            $book->load('slips');
            if ($book->status === 'missing_slips' && $this->computeMissingNumbers($book) === []) {
                $book->status = 'reconciled';
            }
            $book->save();

            if ($booth->status === 'checked_out') {
                $booth->status = 'trading';
            }
            $booth->version += 1;
            $booth->save();
            BoothSupport::recordBoothHistory($booth, $actor->id, $now, "manual_sale:{$receiptRef}");

            $serialized = $this->sales->serialize($sale->fresh('lines'));
            BoothSupport::storeReceipt($scope, $fingerprint, 'booth_sale', $sale->id, 1, 1, $serialized, 201, $now, (string) Str::uuid());
            $this->outbox->recordIntent('stage4.booth.changed.v1', $chapterId, $booth->id, (int) $booth->version, (int) $booth->material_version, committedAt: $now);
            $this->outbox->recordIntent('stage4.booth-sale.changed.v1', $chapterId, $sale->id, 1, 1, committedAt: $now);

            return BoothSupport::createdOrOk($serialized, 201);
        });
    }

    private function assertSlipClaimable(BoothManualOrBook $book, int $slipNum, array $evidenceBytes): void
    {
        if ($slipNum < (int) $book->start_number || $slipNum > (int) $book->end_number) {
            throw BoothSupport::conflict('manual_or_out_of_range', 'Manual OR number is outside booklet bounds.');
        }

        $tail = $book->reconciliation_json['tail'] ?? null;
        if (is_array($tail) && ($tail['all_used'] === false) && is_int($tail['first_unused_number'] ?? null) && $slipNum >= $tail['first_unused_number']) {
            throw BoothSupport::conflict('duplicate_manual_or_reference', 'Manual OR number lies within the verified unused tail.');
        }

        $exists = $book->slips->contains(fn (BoothManualOrSlip $s) => (int) $s->manual_or_number === $slipNum);
        if ($exists) {
            throw BoothSupport::conflict('duplicate_manual_or_reference', 'Manual OR number has already been claimed.');
        }

        if (BoothManualOrSlip::where('evidence_version_id', $evidenceBytes['version_id'])->lockForUpdate()->exists()) {
            throw BoothSupport::conflict('evidence_mismatch', 'Evidence version has already been bound to another slip.');
        }
    }

    private function bindManualOrSlipEvidence(
        string $chapterId,
        Booth $booth,
        BoothManualOrBook $book,
        int $slipNum,
        array $evidenceBytes,
        string $actorId,
        CarbonInterface $now,
    ): string {
        try {
            $this->evidence->verifyCurrentBytes(
                $chapterId,
                $evidenceBytes,
                'booth_manual_or',
                fn (EvidenceRecord $r): bool => $r->record_id === $book->id,
            );
        } catch (ContractException $e) {
            if ($e->statusCode === 409) {
                throw BoothSupport::conflict($e->errorCode, $e->getMessage());
            }
            throw $e;
        }

        $material = [
            'chapter_id' => $chapterId,
            'booth_id' => $booth->id,
            'book_id' => $book->id,
            'series_prefix' => $book->series_prefix,
            'manual_or_number' => $slipNum,
        ];
        $snapshot = [
            'target' => ['purpose' => 'booth_manual_or', 'record_id' => $book->id],
            'material_version' => (int) $book->material_version,
            'sha256' => CanonicalJson::sha256($material),
        ];

        $binding = $this->evidence->recordMatch(
            $chapterId,
            $actorId,
            $snapshot,
            $evidenceBytes,
            null,
            $actorId,
            BoothSupport::formatUtc($now),
            null,
        );

        return $binding->id;
    }

    /** @return list<int> */
    private function computeMissingNumbers(BoothManualOrBook $book): array
    {
        $rec = $book->reconciliation_json;
        if (! is_array($rec) || ! is_array($rec['tail'] ?? null)) {
            return [];
        }
        $tail = $rec['tail'];
        $upper = ($tail['all_used'] ?? false) ? (int) $book->end_number : ((int) $tail['first_unused_number'] - 1);
        if ($upper < (int) $book->start_number) {
            return [];
        }
        $claimed = $book->slips->pluck('manual_or_number')->map(fn ($n) => (int) $n)->all();
        $claimedMap = array_flip($claimed);
        $missing = [];
        for ($n = (int) $book->start_number; $n <= $upper; $n++) {
            if (! isset($claimedMap[$n])) {
                $missing[] = $n;
            }
        }

        return $missing;
    }

    private function serializeBook(BoothManualOrBook $book): array
    {
        $slips = $book->slips;
        $used = $slips->where('slip_status', 'used')->pluck('manual_or_number')->map(fn ($n) => (int) $n)->sort()->values()->all();
        $voided = $slips->where('slip_status', 'voided')->sortBy('manual_or_number')->map(fn (BoothManualOrSlip $s) => [
            'manual_or_number' => (int) $s->manual_or_number,
            'reason' => $s->reason,
            'evidence' => $s->evidence_json,
            'voided_by' => $s->actor_id,
            'voided_at' => BoothSupport::formatUtc($s->recorded_at),
        ])->values()->all();
        $resolved = $slips->where('slip_status', 'resolved_missing')->sortBy('manual_or_number')->map(fn (BoothManualOrSlip $s) => [
            'manual_or_number' => (int) $s->manual_or_number,
            'reason' => $s->reason,
            'evidence' => $s->evidence_json,
            'approved_by' => $s->actor_id,
            'approved_at' => BoothSupport::formatUtc($s->recorded_at),
        ])->values()->all();

        return [
            'id' => $book->id,
            'booth_id' => $book->booth_id,
            'version' => (int) $book->version,
            'material_version' => (int) $book->material_version,
            'series_prefix' => $book->series_prefix,
            'start_number' => (int) $book->start_number,
            'end_number' => (int) $book->end_number,
            'issued_to_user_id' => $book->issued_to_user_id,
            'allocated_by' => $book->allocated_by,
            'allocated_at' => BoothSupport::formatUtc($book->allocated_at),
            'used_numbers' => $used,
            'voided_receipts' => $voided,
            'reconciliation' => $book->reconciliation_json,
            'missing_numbers' => $this->computeMissingNumbers($book),
            'resolved_exceptions' => $resolved,
        ];
    }

    private function validateEvidenceBinding(mixed $val, string $pointer): array
    {
        if (! is_array($val)) {
            throw BoothSupport::validationError($pointer, 'required', 'evidence is required.');
        }
        BoothSupport::rejectUnexpectedFields($val, ['evidence_id', 'version_id', 'attachments'], $pointer);
        $evidenceId = BoothSupport::requireUuid($val['evidence_id'] ?? null, "{$pointer}/evidence_id", 'evidence_id');
        $versionId = BoothSupport::requireUuid($val['version_id'] ?? null, "{$pointer}/version_id", 'version_id');
        $attRaw = $val['attachments'] ?? null;
        if (! is_array($attRaw) || $attRaw === [] || ! array_is_list($attRaw)) {
            throw BoothSupport::validationError("{$pointer}/attachments", 'required', 'attachments must be a non-empty list.');
        }
        $attachments = [];
        foreach ($attRaw as $i => $a) {
            if (! is_array($a)) {
                throw BoothSupport::validationError("{$pointer}/attachments/{$i}", 'invalid_type', 'attachment must be an object.');
            }
            BoothSupport::rejectUnexpectedFields($a, ['attachment_id', 'sha256'], "{$pointer}/attachments/{$i}");
            $attId = BoothSupport::requireUuid($a['attachment_id'] ?? null, "{$pointer}/attachments/{$i}/attachment_id", 'attachment_id');
            $sha = $a['sha256'] ?? null;
            if (! is_string($sha) || preg_match('/\A[a-f0-9]{64}\z/', $sha) !== 1) {
                throw BoothSupport::validationError("{$pointer}/attachments/{$i}/sha256", 'invalid_format', 'sha256 must be 64 lowercase hex characters.');
            }
            $attachments[] = ['attachment_id' => $attId, 'sha256' => $sha];
        }

        return ['evidence_id' => $evidenceId, 'version_id' => $versionId, 'attachments' => $attachments];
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

    private function requireInt(mixed $value, string $pointer): int
    {
        if (! is_int($value) || $value < 1 || $value > 2147483647) {
            throw BoothSupport::validationError($pointer, 'invalid_type', "{$pointer} must be a positive 32-bit integer.");
        }

        return $value;
    }
}
