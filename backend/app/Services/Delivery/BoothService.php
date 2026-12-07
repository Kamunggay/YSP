<?php

declare(strict_types=1);

namespace App\Services\Delivery;

use App\Exceptions\ContractException;
use App\Http\Requests\OpeningDraftInput;
use App\Http\Requests\RepfInput;
use App\Models\ActionReceipt;
use App\Models\Booth;
use App\Models\BoothCheckout;
use App\Models\BoothFloatMovement;
use App\Models\BoothHistory;
use App\Models\CatalogueLocation;
use App\Models\CatalogueVariant;
use App\Models\DutyGrant;
use App\Models\InternalRf;
use App\Models\PolicyRecord;
use App\Models\User;
use App\Services\Authority\ChapterAuthority;
use App\Services\Notifications\DomainNotificationOutboxService;
use App\Services\Shared\BcMath;
use App\Services\Shared\CanonicalJson;
use App\Services\Shared\ReferenceSequenceService;
use App\Services\Shared\SnapshotPage;
use Brick\Math\BigDecimal;
use Carbon\CarbonInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class BoothService
{
    private const ELIGIBLE_FOR = ['rf', 'checkout', 'trading'];

    public function __construct(
        private readonly ReferenceSequenceService $sequences,
        private readonly DomainNotificationOutboxService $outbox,
    ) {}

    public function list(Request $request): JsonResponse
    {
        $filtered = $this->filteredBooths($request);
        $items = $filtered['rows']->map(fn (Booth $booth) => BoothSupport::serializeBooth($booth))->all();

        return SnapshotPage::response($request, $filtered['chapter_id'], 'booths.list', $filtered['filters'], $filtered['limit'], $filtered['cursor'], $items, $filtered['snapshot_version'])
            ->header('Cache-Control', 'no-store');
    }

    public function candidates(Request $request): JsonResponse
    {
        $filtered = $this->filteredBooths($request);
        $eligibleMap = $filtered['eligible_map'];
        $items = $filtered['rows']->map(fn (Booth $booth) => [
            'id' => $booth->id,
            'event_id' => $booth->event_id,
            'name' => $booth->name,
            'reference' => $booth->reference,
            'status' => $booth->status,
            'version' => (int) $booth->version,
            'eligible_for' => $eligibleMap[$booth->id] ?? [],
        ])->all();

        return SnapshotPage::response($request, $filtered['chapter_id'], 'booths.candidates', $filtered['filters'], $filtered['limit'], $filtered['cursor'], $items, $filtered['snapshot_version'])
            ->header('Cache-Control', 'no-store');
    }

    public function show(Request $request, string $boothId): JsonResponse
    {
        RepfInput::selectors($request);
        $authority = $request->attributes->get(ChapterAuthority::class);
        $uuid = OpeningDraftInput::requireUuid($boothId, 'booth identifier');
        $booth = Booth::where('chapter_id', $authority->chapter->id)->whereKey($uuid)->sharedLock()->first();
        if (! $booth || ! $authority->canReadBooth($booth)) {
            throw new ContractException(404, 'resource_not_found', 'Booth not found.');
        }

        return response()->json(['data' => BoothSupport::serializeBooth($booth)])->header('Cache-Control', 'no-store');
    }

    public function create(Request $request): JsonResponse
    {
        $actionKey = BoothSupport::requireActionKey($request);
        $actor = $request->user();
        $authority = $request->attributes->get(ChapterAuthority::class);
        $chapterId = $authority->chapter->id;
        $setup = $this->validateBoothSetup($request->all());
        $fingerprint = CanonicalJson::sha256(['op' => 'createBooth', 'setup' => $setup]);
        $scope = BoothSupport::actionScope($chapterId, $actor->id, 'createBooth', $actionKey);

        if ($existing = ActionReceipt::where($scope)->first()) {
            return BoothSupport::replay($existing, $fingerprint);
        }

        return DB::transaction(function () use ($scope, $fingerprint, $chapterId, $actor, $setup): JsonResponse {
            ChapterAuthority::forChapter($actor, $chapterId)->requireAction('booths.manage');
            if ($existing = ActionReceipt::where($scope)->sharedLock()->first()) {
                return BoothSupport::replay($existing, $fingerprint);
            }

            $this->assertSetupDomainValid($chapterId, $setup);

            $now = now('UTC');
            $booth = Booth::create([
                'id' => (string) Str::uuid(),
                'chapter_id' => $chapterId,
                'event_id' => $setup['event_id'],
                'reference' => null,
                'name' => $setup['name'],
                'location_id' => $setup['location_id'],
                'status' => 'draft',
                'version' => 1,
                'material_version' => 1,
                'prepared_by' => $actor->id,
                'custodian_id' => $setup['custodian_id'],
                'cashier_id' => $setup['cashier_id'],
                'opens_at' => $setup['opens_at'],
                'closes_at' => $setup['closes_at'],
                'authorized_float_php' => $setup['authorized_float_php'],
                'remittance_due_at' => $setup['remittance_due_at'],
                'prices_json' => $setup['prices'],
                'operational_approval_json' => null,
                'financial_approval_json' => null,
            ]);

            BoothSupport::recordBoothHistory($booth, $actor->id, $now);
            $serialized = BoothSupport::serializeBooth($booth);
            BoothSupport::storeReceipt($scope, $fingerprint, 'booth', $booth->id, 1, 1, $serialized, 201, $now, (string) Str::uuid());
            $this->outbox->recordIntent('stage4.booth.changed.v1', $chapterId, $booth->id, 1, 1, committedAt: $now);

            return BoothSupport::createdOrOk($serialized, 201);
        });
    }

    public function replace(Request $request, string $boothId): JsonResponse
    {
        $actionKey = BoothSupport::requireActionKey($request);
        $actor = $request->user();
        $chapterId = $request->attributes->get(ChapterAuthority::class)->chapter->id;
        $uuid = OpeningDraftInput::requireUuid($boothId, 'booth identifier');
        $raw = $request->all();
        BoothSupport::rejectUnexpectedFields($raw, ['expected_version', 'setup']);
        $expectedVersion = $this->requirePositiveInt($raw['expected_version'] ?? null, '/expected_version');
        if (! is_array($raw['setup'] ?? null)) {
            throw BoothSupport::validationError('/setup', 'required', 'setup is required.');
        }
        $setup = $this->validateBoothSetup($raw['setup'], '/setup');
        $fingerprint = CanonicalJson::sha256(['op' => 'replaceBooth', 'booth_id' => $uuid, 'expected_version' => $expectedVersion, 'setup' => $setup]);
        $scope = BoothSupport::actionScope($chapterId, $actor->id, 'replaceBooth', $actionKey);

        if ($existing = ActionReceipt::where($scope)->first()) {
            return BoothSupport::replay($existing, $fingerprint);
        }

        return DB::transaction(function () use ($scope, $fingerprint, $chapterId, $uuid, $actor, $expectedVersion, $setup): JsonResponse {
            ChapterAuthority::forChapter($actor, $chapterId)->requireAction('booths.manage');

            $booth = $this->lockBooth($chapterId, $uuid);
            if ($booth->prepared_by !== $actor->id) {
                throw new ContractException(403, 'independence_required', 'Only the booth preparer may edit the draft.');
            }
            if ($existing = ActionReceipt::where($scope)->sharedLock()->first()) {
                return BoothSupport::replay($existing, $fingerprint);
            }
            $this->assertVersion($booth, $expectedVersion);
            if ($booth->status !== 'draft') {
                throw BoothSupport::conflict('invalid_transition', 'Only draft booths can be replaced.', BoothSupport::serializeBooth($booth));
            }

            $this->assertSetupDomainValid($chapterId, $setup, $booth->id);

            $now = now('UTC');
            $booth->event_id = $setup['event_id'];
            $booth->name = $setup['name'];
            $booth->location_id = $setup['location_id'];
            $booth->custodian_id = $setup['custodian_id'];
            $booth->cashier_id = $setup['cashier_id'];
            $booth->opens_at = $setup['opens_at'];
            $booth->closes_at = $setup['closes_at'];
            $booth->authorized_float_php = $setup['authorized_float_php'];
            $booth->remittance_due_at = $setup['remittance_due_at'];
            $booth->prices_json = $setup['prices'];
            $booth->operational_approval_json = null;
            $booth->financial_approval_json = null;
            $booth->version += 1;
            $booth->material_version += 1;
            $booth->save();

            BoothSupport::recordBoothHistory($booth, $actor->id, $now);
            $serialized = BoothSupport::serializeBooth($booth);
            BoothSupport::storeReceipt($scope, $fingerprint, 'booth', $booth->id, $booth->version, $booth->material_version, $serialized, 200, $now, (string) Str::uuid());
            $this->outbox->recordIntent('stage4.booth.changed.v1', $chapterId, $booth->id, $booth->version, $booth->material_version, committedAt: $now);

            return BoothSupport::createdOrOk($serialized, 200);
        });
    }

    public function submit(Request $request, string $boothId): JsonResponse
    {
        return $this->transition($request, $boothId, 'submitBooth', false, function (Booth $booth, string $chapterId, string $actorId): void {
            if ($booth->status !== 'draft') {
                throw BoothSupport::conflict('invalid_transition', 'Only draft booths can be submitted.', BoothSupport::serializeBooth($booth));
            }
            $this->assertSetupDomainValid($chapterId, BoothSupport::serializeBooth($booth)['setup'], $booth->id);
            if ($booth->reference === null) {
                BoothSupport::requireBoothReferenceSeries($chapterId);
                $booth->reference = $this->sequences->nextReference($chapterId, 'BOOTH', requireApprovedPolicy: true)['reference'];
            }
            $booth->status = 'pending_approval';
        });
    }

    public function approveOperational(Request $request, string $boothId): JsonResponse
    {
        return $this->transition($request, $boothId, 'approveBoothOperational', false, function (Booth $booth, string $chapterId, string $actorId, $now): void {
            if (! in_array($booth->status, ['pending_approval', 'financial_approved'], true)) {
                throw BoothSupport::conflict('invalid_transition', 'Booth is not awaiting operational approval.', BoothSupport::serializeBooth($booth));
            }
            if ($actorId === $booth->prepared_by || $actorId === ($booth->financial_approval_json['actor_id'] ?? null)) {
                throw new ContractException(403, 'independence_required', 'Operational approver must be distinct from the preparer and financial approver.');
            }
            $this->assertSetupDomainValid($chapterId, BoothSupport::serializeBooth($booth)['setup'], $booth->id);
            $booth->operational_approval_json = [
                'actor_id' => $actorId,
                'approved_at' => BoothSupport::formatUtc($now),
                'material_version' => (int) $booth->material_version,
            ];
            $booth->status = $booth->status === 'financial_approved' ? 'approved' : 'operational_approved';
        });
    }

    public function approveFinancial(Request $request, string $boothId): JsonResponse
    {
        return $this->transition($request, $boothId, 'approveBoothFinancial', false, function (Booth $booth, string $chapterId, string $actorId, $now): void {
            if (! in_array($booth->status, ['pending_approval', 'operational_approved'], true)) {
                throw BoothSupport::conflict('invalid_transition', 'Booth is not awaiting financial approval.', BoothSupport::serializeBooth($booth));
            }
            if ($actorId === $booth->prepared_by || $actorId === ($booth->operational_approval_json['actor_id'] ?? null)) {
                throw new ContractException(403, 'independence_required', 'Financial approver must be distinct from the preparer and operational approver.');
            }
            $this->assertSetupDomainValid($chapterId, BoothSupport::serializeBooth($booth)['setup'], $booth->id);
            $booth->financial_approval_json = [
                'actor_id' => $actorId,
                'approved_at' => BoothSupport::formatUtc($now),
                'material_version' => (int) $booth->material_version,
            ];
            $booth->status = $booth->status === 'operational_approved' ? 'approved' : 'financial_approved';
        });
    }

    public function returnForRevision(Request $request, string $boothId): JsonResponse
    {
        return $this->transition($request, $boothId, 'returnBoothForRevision', true, function (Booth $booth, string $chapterId, string $actorId, $now, ?string $reason): void {
            if (! in_array($booth->status, ['pending_approval', 'operational_approved', 'financial_approved'], true)) {
                throw BoothSupport::conflict('invalid_transition', 'Booth cannot be returned in its current state.', BoothSupport::serializeBooth($booth));
            }
            $booth->operational_approval_json = null;
            $booth->financial_approval_json = null;
            $booth->return_reason = $reason;
            $booth->status = 'returned_for_revision';
        });
    }

    public function revise(Request $request, string $boothId): JsonResponse
    {
        return $this->transition($request, $boothId, 'reviseBooth', false, function (Booth $booth, string $chapterId, string $actorId): void {
            if ($booth->status !== 'returned_for_revision') {
                throw BoothSupport::conflict('invalid_transition', 'Only returned booths can be revised.', BoothSupport::serializeBooth($booth));
            }
            if ($booth->prepared_by !== $actorId) {
                throw new ContractException(403, 'independence_required', 'Only the booth preparer may revise a returned booth.');
            }
            $booth->status = 'draft';
        });
    }

    public function cancel(Request $request, string $boothId): JsonResponse
    {
        return $this->transition($request, $boothId, 'cancelBooth', true, function (Booth $booth, string $chapterId, string $actorId, $now, ?string $reason): void {
            if (! in_array($booth->status, ['draft', 'pending_approval', 'operational_approved', 'financial_approved', 'returned_for_revision', 'approved'], true)) {
                throw BoothSupport::conflict('invalid_transition', 'Booth cannot be canceled after checkout or trading.', BoothSupport::serializeBooth($booth));
            }
            $hasActiveCheckout = BoothCheckout::where('booth_id', $booth->id)
                ->whereIn('status', ['prepared', 'acknowledgment_matched', 'posted'])
                ->lockForUpdate()
                ->exists();
            if ($hasActiveCheckout || BcMath::isPositive(BoothSupport::floatOutstandingPhp($booth->id))) {
                throw BoothSupport::conflict('target_locked', 'Booth has active checkouts or outstanding float.', BoothSupport::serializeBooth($booth));
            }
            $booth->cancel_reason = $reason;
            $booth->status = 'canceled';
        });
    }

    public function history(Request $request, string $boothId): JsonResponse
    {
        $authority = $request->attributes->get(ChapterAuthority::class);
        $selectors = RepfInput::selectors($request, ['limit', 'cursor']);
        $limit = BoothSupport::parseLimit($selectors['limit'] ?? null);
        $booth = $this->findBoothForRead($authority->chapter->id, $boothId);

        $entries = BoothHistory::where('booth_id', $booth->id)->orderBy('version')->sharedLock()->get();
        $items = $entries->map(fn (BoothHistory $row) => [
            'version' => (int) $row->version,
            'material_version' => (int) $row->material_version,
            'status' => $row->status,
            'actor_id' => $row->actor_id,
            'occurred_at' => BoothSupport::formatUtc($row->occurred_at),
            'reason' => $row->reason,
        ])->all();

        return SnapshotPage::response($request, $authority->chapter->id, 'booths.history', ['booth_id' => $booth->id], $limit, $selectors['cursor'] ?? null, $items, (int) $booth->version)
            ->header('Cache-Control', 'no-store');
    }

    public function related(Request $request, string $boothId): JsonResponse
    {
        $authority = $request->attributes->get(ChapterAuthority::class);
        $selectors = RepfInput::selectors($request, ['limit', 'cursor']);
        $limit = BoothSupport::parseLimit($selectors['limit'] ?? null);
        $booth = $this->findBoothForRead($authority->chapter->id, $boothId);

        $rfs = $authority->allows('rf.read')
            ? InternalRf::where('chapter_id', $booth->chapter_id)
                ->where('booth_id', $booth->id)
                ->orderBy('id')
                ->sharedLock()
                ->get()
                ->filter(fn (InternalRf $rf) => $authority->canReadRf($rf))
                ->map(fn (InternalRf $rf) => ['id' => $rf->id, 'reference' => $rf->rf_number, 'kind' => 'internal_rf'])
            : collect();

        $checkouts = $authority->allows('booth_checkouts.read')
            ? BoothCheckout::where('booth_id', $booth->id)->orderBy('created_at')->orderBy('id')->sharedLock()->get()
                ->map(fn (BoothCheckout $co) => ['id' => $co->id, 'reference' => $co->reference, 'kind' => 'booth_checkout'])
            : collect();

        $floats = $authority->allows('booth_remittances.read')
            ? BoothFloatMovement::where('booth_id', $booth->id)->orderBy('created_at')->orderBy('id')->sharedLock()->get()
                ->map(fn (BoothFloatMovement $fl) => ['id' => $fl->id, 'reference' => null, 'kind' => 'booth_float_movement'])
            : collect();

        $items = $rfs->concat($checkouts)->concat($floats)->values()->all();

        return SnapshotPage::response($request, $authority->chapter->id, 'booths.related', ['booth_id' => $booth->id], $limit, $selectors['cursor'] ?? null, $items, (int) $booth->version)
            ->header('Cache-Control', 'no-store');
    }

    public function print(Request $request, string $boothId): Response
    {
        RepfInput::selectors($request);
        $authority = $request->attributes->get(ChapterAuthority::class);
        $booth = $this->findBoothForRead($authority->chapter->id, $boothId);

        return BoothSupport::printHtml('Booth Setup', [
            'Booth ID' => $booth->id,
            'Reference' => $booth->reference ?? 'Draft',
            'Name' => $booth->name,
            'Status' => $booth->status,
            'Event ID' => $booth->event_id,
            'Location ID' => $booth->location_id,
            'Custodian ID' => $booth->custodian_id,
            'Cashier ID' => $booth->cashier_id,
            'Authorized Float (PHP)' => BcMath::format((string) $booth->authorized_float_php, 2),
            'Opens At' => BoothSupport::formatUtc($booth->opens_at) ?? '',
            'Closes At' => BoothSupport::formatUtc($booth->closes_at) ?? '',
            'Remittance Due At' => BoothSupport::formatUtc($booth->remittance_due_at) ?? '',
            'Version' => (string) $booth->version,
        ]);
    }

    public function listFloatMovements(Request $request, string $boothId): JsonResponse
    {
        $authority = $request->attributes->get(ChapterAuthority::class);
        $selectors = RepfInput::selectors($request, ['limit', 'cursor']);
        $limit = BoothSupport::parseLimit($selectors['limit'] ?? null);
        $booth = $this->findBoothForRead($authority->chapter->id, $boothId);

        $rows = BoothFloatMovement::where('booth_id', $booth->id)->orderBy('created_at')->orderBy('id')->sharedLock()->get();
        $items = $rows->map(fn (BoothFloatMovement $row) => $this->serializeFloat($row))->all();

        return SnapshotPage::response($request, $authority->chapter->id, 'booths.floats', ['booth_id' => $booth->id], $limit, $selectors['cursor'] ?? null, $items, (int) $booth->version)
            ->header('Cache-Control', 'no-store');
    }

    public function recordFloatMovement(Request $request, string $boothId): JsonResponse
    {
        $actionKey = BoothSupport::requireActionKey($request);
        $actor = $request->user();
        $chapterId = $request->attributes->get(ChapterAuthority::class)->chapter->id;
        $uuid = OpeningDraftInput::requireUuid($boothId, 'booth identifier');
        $raw = $request->all();
        BoothSupport::rejectUnexpectedFields($raw, ['expected_booth_version', 'direction', 'amount_php', 'transferred_at']);
        $expectedVersion = $this->requirePositiveInt($raw['expected_booth_version'] ?? null, '/expected_booth_version');
        $direction = $raw['direction'] ?? null;
        if (! in_array($direction, ['issue', 'return'], true)) {
            throw BoothSupport::validationError('/direction', 'invalid_format', 'direction must be issue or return.');
        }
        $amountPhp = $this->requirePositivePhpAmount($raw['amount_php'] ?? null, '/amount_php');
        $transferredAt = BoothSupport::parseUtcInstant($raw['transferred_at'] ?? null, '/transferred_at');

        $fingerprint = CanonicalJson::sha256([
            'op' => 'recordBoothFloatMovement',
            'booth_id' => $uuid,
            'expected_booth_version' => $expectedVersion,
            'direction' => $direction,
            'amount_php' => $amountPhp,
            'transferred_at' => BoothSupport::formatUtc($transferredAt),
        ]);
        $scope = BoothSupport::actionScope($chapterId, $actor->id, 'recordBoothFloatMovement', $actionKey);

        if ($existing = ActionReceipt::where($scope)->first()) {
            return BoothSupport::replay($existing, $fingerprint);
        }

        return DB::transaction(function () use ($scope, $fingerprint, $chapterId, $uuid, $actor, $expectedVersion, $direction, $amountPhp, $transferredAt): JsonResponse {
            ChapterAuthority::forChapter($actor, $chapterId)->requireAction('booth_remittances.manage');

            $booth = $this->lockBooth($chapterId, $uuid);
            if ($existing = ActionReceipt::where($scope)->sharedLock()->first()) {
                return BoothSupport::replay($existing, $fingerprint);
            }
            $this->assertVersion($booth, $expectedVersion);
            if (! in_array($booth->status, ['approved', 'checked_out', 'trading', 'closing_in_progress'], true)) {
                throw BoothSupport::conflict('invalid_transition', 'Booth cannot record float movements in its current state.', BoothSupport::serializeBooth($booth));
            }
            $policy = BoothSupport::requireBoothPolicy($chapterId);

            $outstanding = BoothSupport::floatOutstandingPhp($booth->id);
            if ($direction === 'issue') {
                $ceiling = BcMath::comp((string) $booth->authorized_float_php, (string) $policy['max_float_php'], 2) <= 0
                    ? (string) $booth->authorized_float_php
                    : (string) $policy['max_float_php'];
                $nextOutstanding = BcMath::add($outstanding, $amountPhp, 2);
                if (BcMath::comp($nextOutstanding, $ceiling, 2) > 0) {
                    throw BoothSupport::conflict('invalid_transition', 'Float issue exceeds authorized float or policy ceiling.', BoothSupport::serializeBooth($booth));
                }
            } else {
                $nextOutstanding = BcMath::sub($outstanding, $amountPhp, 2);
                if (BcMath::comp($nextOutstanding, '0.00', 2) < 0) {
                    throw BoothSupport::conflict('invalid_transition', 'Float return exceeds outstanding float.', BoothSupport::serializeBooth($booth));
                }
            }

            $now = now('UTC');
            $movement = BoothFloatMovement::create([
                'id' => (string) Str::uuid(),
                'chapter_id' => $chapterId,
                'booth_id' => $booth->id,
                'event_id' => $booth->event_id,
                'version' => 1,
                'direction' => $direction,
                'amount_php' => $amountPhp,
                'transferred_at' => $transferredAt,
                'verified_by' => $actor->id,
                'float_outstanding_php' => BcMath::format($nextOutstanding, 2),
                'revenue_recognized_php' => '0.00',
                'created_at' => $now,
            ]);

            $booth->version += 1;
            $booth->save();
            BoothSupport::recordBoothHistory($booth, $actor->id, $now, "float_{$direction}");

            $serialized = $this->serializeFloat($movement);
            BoothSupport::storeReceipt($scope, $fingerprint, 'booth_float_movement', $movement->id, 1, null, $serialized, 201, $now, (string) Str::uuid());
            $this->outbox->recordIntent('stage4.booth.changed.v1', $chapterId, $booth->id, $booth->version, $booth->material_version, committedAt: $now);

            return BoothSupport::createdOrOk($serialized, 201);
        });
    }

    /** @param callable(Booth, string, string, CarbonInterface, ?string): void $apply */
    private function transition(Request $request, string $boothId, string $operation, bool $requiresReason, callable $apply): JsonResponse
    {
        $actionKey = BoothSupport::requireActionKey($request);
        $actor = $request->user();
        $chapterId = $request->attributes->get(ChapterAuthority::class)->chapter->id;
        $uuid = OpeningDraftInput::requireUuid($boothId, 'booth identifier');
        $raw = $request->all();
        BoothSupport::rejectUnexpectedFields($raw, $requiresReason ? ['expected_version', 'reason'] : ['expected_version']);
        $expectedVersion = $this->requirePositiveInt($raw['expected_version'] ?? null, '/expected_version');
        $reason = $requiresReason ? $this->requireReason($raw['reason'] ?? null) : null;

        $fingerprint = CanonicalJson::sha256(['op' => $operation, 'booth_id' => $uuid, 'expected_version' => $expectedVersion, 'reason' => $reason]);
        $scope = BoothSupport::actionScope($chapterId, $actor->id, $operation, $actionKey);

        if ($existing = ActionReceipt::where($scope)->first()) {
            return BoothSupport::replay($existing, $fingerprint);
        }

        return DB::transaction(function () use ($scope, $fingerprint, $chapterId, $uuid, $actor, $operation, $expectedVersion, $reason, $apply): JsonResponse {
            $freshAuthority = ChapterAuthority::forChapter($actor, $chapterId);
            if (! BoothSupport::allowsOperation($freshAuthority, $operation)) {
                throw new ContractException(403, 'duty_denied', 'Current duty does not permit this action.');
            }

            $booth = $this->lockBooth($chapterId, $uuid);
            if ($existing = ActionReceipt::where($scope)->sharedLock()->first()) {
                return BoothSupport::replay($existing, $fingerprint);
            }
            $this->assertVersion($booth, $expectedVersion);
            $now = now('UTC');
            $apply($booth, $chapterId, $actor->id, $now, $reason);
            $booth->version += 1;
            $booth->save();

            BoothSupport::recordBoothHistory($booth, $actor->id, $now, $reason);
            $serialized = BoothSupport::serializeBooth($booth);
            BoothSupport::storeReceipt($scope, $fingerprint, 'booth', $booth->id, $booth->version, $booth->material_version, $serialized, 200, $now, (string) Str::uuid());
            $this->outbox->recordIntent('stage4.booth.changed.v1', $chapterId, $booth->id, $booth->version, $booth->material_version, committedAt: $now);

            return BoothSupport::createdOrOk($serialized, 200);
        });
    }

    private function validateBoothSetup(array $raw, string $prefix = ''): array
    {
        BoothSupport::rejectUnexpectedFields($raw, [
            'event_id', 'name', 'location_id', 'opens_at', 'closes_at',
            'custodian_id', 'cashier_id', 'prices', 'authorized_float_php', 'remittance_due_at',
        ], $prefix);

        $eventId = BoothSupport::requireUuid($raw['event_id'] ?? null, "{$prefix}/event_id", 'event_id');
        $name = $raw['name'] ?? null;
        if (! is_string($name) || trim($name) === '' || strlen($name) > 120) {
            throw BoothSupport::validationError("{$prefix}/name", 'invalid_format', 'name must be 1..120 non-blank characters.');
        }
        $locationId = BoothSupport::requireUuid($raw['location_id'] ?? null, "{$prefix}/location_id", 'location_id');
        $opensAt = BoothSupport::parseUtcInstant($raw['opens_at'] ?? null, "{$prefix}/opens_at");
        $closesAt = BoothSupport::parseUtcInstant($raw['closes_at'] ?? null, "{$prefix}/closes_at");
        if ($closesAt <= $opensAt) {
            throw BoothSupport::validationError("{$prefix}/closes_at", 'invalid_format', 'closes_at must be after opens_at.');
        }
        $custodianId = BoothSupport::requireUuid($raw['custodian_id'] ?? null, "{$prefix}/custodian_id", 'custodian_id');
        $cashierId = BoothSupport::requireUuid($raw['cashier_id'] ?? null, "{$prefix}/cashier_id", 'cashier_id');
        $authorizedFloat = $this->requirePhpAmount($raw['authorized_float_php'] ?? null, "{$prefix}/authorized_float_php");
        $remittanceDueAt = BoothSupport::parseUtcInstant($raw['remittance_due_at'] ?? null, "{$prefix}/remittance_due_at");

        $pricesRaw = $raw['prices'] ?? null;
        if (! is_array($pricesRaw) || $pricesRaw === [] || ! array_is_list($pricesRaw)) {
            throw BoothSupport::validationError("{$prefix}/prices", 'required', 'prices must be a non-empty list.');
        }
        $seenVariants = [];
        $prices = [];
        foreach ($pricesRaw as $idx => $entry) {
            if (! is_array($entry)) {
                throw BoothSupport::validationError("{$prefix}/prices/{$idx}", 'invalid_type', 'price entry must be an object.');
            }
            BoothSupport::rejectUnexpectedFields($entry, ['variant_id', 'price_php', 'source', 'approval_reference'], "{$prefix}/prices/{$idx}");
            $variantId = BoothSupport::requireUuid($entry['variant_id'] ?? null, "{$prefix}/prices/{$idx}/variant_id", 'variant_id');
            if (isset($seenVariants[$variantId])) {
                throw BoothSupport::validationError("{$prefix}/prices/{$idx}/variant_id", 'invalid_format', 'Duplicate variant_id in booth prices.');
            }
            $seenVariants[$variantId] = true;
            $pricePhp = $this->requirePhpAmount($entry['price_php'] ?? null, "{$prefix}/prices/{$idx}/price_php");
            $source = $entry['source'] ?? null;
            if (! in_array($source, ['catalogue_price', 'event_override'], true)) {
                throw BoothSupport::validationError("{$prefix}/prices/{$idx}/source", 'invalid_format', 'Invalid price source.');
            }
            $approvalRef = $entry['approval_reference'] ?? null;
            if ($approvalRef !== null && (! is_string($approvalRef) || trim($approvalRef) === '' || strlen($approvalRef) > 120)) {
                throw BoothSupport::validationError("{$prefix}/prices/{$idx}/approval_reference", 'invalid_format', 'Invalid approval_reference.');
            }
            $prices[] = [
                'variant_id' => $variantId,
                'price_php' => $pricePhp,
                'source' => $source,
                'approval_reference' => $approvalRef,
            ];
        }

        return [
            'event_id' => $eventId,
            'name' => $name,
            'location_id' => $locationId,
            'opens_at' => BoothSupport::formatUtc($opensAt),
            'closes_at' => BoothSupport::formatUtc($closesAt),
            'custodian_id' => $custodianId,
            'cashier_id' => $cashierId,
            'prices' => $prices,
            'authorized_float_php' => $authorizedFloat,
            'remittance_due_at' => BoothSupport::formatUtc($remittanceDueAt),
        ];
    }

    private function assertSetupDomainValid(string $chapterId, array $setup, ?string $ignoreBoothId = null): void
    {
        BoothSupport::requireBoothReferenceSeries($chapterId);
        BoothSupport::requireChapterPolicy($chapterId, 'reference_series', 'CHAPTER_HEAD', 'IssueReferenceSeriesPolicyValue');
        $boothPolicy = BoothSupport::requireBoothPolicy($chapterId);

        $event = DB::table('chapter_events')
            ->where('chapter_id', $chapterId)
            ->where('id', $setup['event_id'])
            ->whereIn('status', ['planned', 'active'])
            ->sharedLock()
            ->first();
        if (! $event) {
            throw BoothSupport::conflict('invalid_transition', 'Active chapter event not found.');
        }

        $location = CatalogueLocation::where('chapter_id', $chapterId)
            ->whereKey($setup['location_id'])
            ->where('kind', 'booth')
            ->where('is_active', true)
            ->where('state', 'active')
            ->sharedLock()
            ->first();
        if (! $location) {
            throw BoothSupport::conflict('invalid_transition', 'Active booth location not found.');
        }

        $duplicate = Booth::where('chapter_id', $chapterId)
            ->where('event_id', $setup['event_id'])
            ->where('location_id', $setup['location_id'])
            ->where('status', '!=', 'canceled')
            ->when($ignoreBoothId !== null, fn ($q) => $q->where('id', '!=', $ignoreBoothId))
            ->lockForUpdate()
            ->exists();
        if ($duplicate) {
            throw BoothSupport::conflict('target_locked', 'A booth custody ledger already exists for this event and location.');
        }

        $instants = [now('UTC'), BoothSupport::parseUtcInstant($setup['opens_at'], '/opens_at'), BoothSupport::parseUtcInstant($setup['closes_at'], '/closes_at')];
        $this->assertDutyAssigned($chapterId, $setup['custodian_id'], 'BOOTH_CUSTODIAN', $instants, '/custodian_id');
        $this->assertDutyAssigned($chapterId, $setup['cashier_id'], 'BOOTH_CASHIER', $instants, '/cashier_id');

        if (BcMath::comp($setup['authorized_float_php'], (string) $boothPolicy['max_float_php'], 2) > 0) {
            throw BoothSupport::conflict('invalid_transition', 'authorized_float_php exceeds booth_policy.max_float_php.');
        }

        foreach ($setup['prices'] as $idx => $entry) {
            $variant = CatalogueVariant::where('chapter_id', $chapterId)->whereKey($entry['variant_id'])->where('state', 'active')->sharedLock()->first();
            if (! $variant) {
                throw BoothSupport::validationError("/prices/{$idx}/variant_id", 'invalid_format', 'Active chapter variant not found.');
            }
            if ($entry['source'] === 'event_override') {
                if (! ($boothPolicy['allow_event_price_override'] ?? false)) {
                    throw BoothSupport::setupBlocked([ChapterAuthority::setupBlocker('booth_policy', 'FINANCE', 'unapproved')], 'Event price override is disabled by booth_policy.');
                }

                continue;
            }
            $priceRule = BoothSupport::requireVariantPricePolicy($chapterId, $entry['variant_id']);
            if ($priceRule === null) {
                throw BoothSupport::setupBlocked([[
                    'setting_key' => 'price',
                    'subject_id' => $entry['variant_id'],
                    'state' => 'missing',
                    'approval_owner' => 'FINANCE',
                    'message' => 'Effective price policy is required for catalogue_price.',
                ]]);
            }
            $policyPrice = BcMath::format((string) ($priceRule['amount'] ?? $priceRule['amount_php'] ?? $priceRule['price_php'] ?? '0.00'), 2);
            if (BcMath::comp($entry['price_php'], $policyPrice, 2) !== 0) {
                throw BoothSupport::conflict('invalid_transition', 'Booth catalogue_price does not match effective price policy.');
            }
        }
    }

    private function assertDutyAssigned(string $chapterId, string $userId, string $duty, array $instants, string $pointer): void
    {
        $user = User::whereKey($userId)->sharedLock()->first();
        $membership = $user?->memberships()->where('chapter_id', $chapterId)->current()->sharedLock()->first();
        if (! $user || ! in_array($user->status, ['active', 'enabled'], true) || ! $membership) {
            throw BoothSupport::validationError($pointer, 'invalid_format', "Assigned {$duty} must hold an active chapter membership.");
        }
        $grants = DutyGrant::where('chapter_id', $chapterId)
            ->where('user_id', $userId)
            ->where('duty_code', $duty)
            ->where('is_alternate', false)
            ->sharedLock()
            ->get();
        $valid = $grants->contains(function (DutyGrant $g) use ($instants): bool {
            if ($g->status !== 'active') {
                return false;
            }
            foreach ($instants as $at) {
                if (($g->valid_from !== null && $g->valid_from > $at)
                    || ($g->valid_until !== null && $g->valid_until <= $at)) {
                    return false;
                }
            }

            return true;
        });
        if (! $valid) {
            throw BoothSupport::validationError($pointer, 'invalid_format', "Assigned user lacks active {$duty} duty.");
        }
    }

    private function lockBooth(string $chapterId, string $boothId): Booth
    {
        $booth = Booth::where('chapter_id', $chapterId)->whereKey($boothId)->lockForUpdate()->first();
        if (! $booth) {
            throw new ContractException(404, 'resource_not_found', 'Booth not found.');
        }

        return $booth;
    }

    private function findBoothForRead(string $chapterId, string $boothId): Booth
    {
        $uuid = OpeningDraftInput::requireUuid($boothId, 'booth identifier');
        $booth = Booth::where('chapter_id', $chapterId)->whereKey($uuid)->sharedLock()->first();
        if (! $booth) {
            throw new ContractException(404, 'resource_not_found', 'Booth not found.');
        }

        return $booth;
    }

    private function assertVersion(Booth $booth, int $expected): void
    {
        if ((int) $booth->version !== $expected) {
            throw BoothSupport::conflict('version_conflict', 'Booth version mismatch.', BoothSupport::serializeBooth($booth));
        }
    }

    private function requirePositiveInt(mixed $value, string $pointer): int
    {
        if (! is_int($value) || $value < 1 || $value > 2147483647) {
            throw BoothSupport::validationError($pointer, 'invalid_type', "{$pointer} must be a positive 32-bit integer.");
        }

        return $value;
    }

    private function requireReason(mixed $value): string
    {
        if (! is_string($value) || trim($value) === '' || strlen($value) > 500) {
            throw BoothSupport::validationError('/reason', 'required', 'reason must be 1..500 non-blank characters.');
        }

        return $value;
    }

    private function requirePhpAmount(mixed $value, string $pointer): string
    {
        if (! is_string($value) || preg_match('/\A(?:0|[1-9][0-9]*)\.[0-9]{2}\z/', $value) !== 1) {
            throw BoothSupport::validationError($pointer, 'invalid_format', "{$pointer} must be a two-decimal non-negative PHP string.");
        }

        return $value;
    }

    private function requirePositivePhpAmount(mixed $value, string $pointer): string
    {
        $amt = $this->requirePhpAmount($value, $pointer);
        if (BigDecimal::of($amt)->compareTo('0.00') <= 0) {
            throw BoothSupport::validationError($pointer, 'invalid_format', "{$pointer} must be greater than 0.00.");
        }

        return $amt;
    }

    private function serializeFloat(BoothFloatMovement $row): array
    {
        return [
            'id' => $row->id,
            'booth_id' => $row->booth_id,
            'event_id' => $row->event_id,
            'version' => (int) $row->version,
            'material_version' => null,
            'direction' => $row->direction,
            'amount_php' => BcMath::format((string) $row->amount_php, 2),
            'transferred_at' => BoothSupport::formatUtc($row->transferred_at),
            'verified_by' => $row->verified_by,
            'float_outstanding_php' => BcMath::format((string) $row->float_outstanding_php, 2),
            'revenue_recognized_php' => BcMath::format((string) $row->revenue_recognized_php, 2),
        ];
    }

    /** @return array{chapter_id: string, filters: array<string, mixed>, limit: int, cursor: ?string, rows: Collection<int, Booth>, eligible_map: array<string, list<string>>, snapshot_version: int} */
    private function filteredBooths(Request $request): array
    {
        $authority = $request->attributes->get(ChapterAuthority::class);
        $selectors = RepfInput::selectors($request, ['limit', 'cursor', 'status', 'event_id', 'q', 'eligible_for']);
        $limit = BoothSupport::parseLimit($selectors['limit'] ?? null);
        $status = $selectors['status'] ?? null;
        $eventId = $selectors['event_id'] ?? null;
        $search = BoothSupport::parseSearch($selectors['q'] ?? null);
        $eligibleFor = $selectors['eligible_for'] ?? null;

        if ($status !== null && ! in_array($status, BoothSupport::SETUP_BOOTH_STATUSES, true)) {
            throw new ContractException(400, 'invalid_selector', 'Unsupported booth status selector.');
        }
        if ($eventId !== null && preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/', $eventId) !== 1) {
            throw new ContractException(400, 'invalid_selector', 'Invalid event_id selector.');
        }
        if ($eligibleFor !== null && ! in_array($eligibleFor, self::ELIGIBLE_FOR, true)) {
            throw new ContractException(400, 'invalid_selector', 'Invalid eligible_for selector.');
        }

        $chapterId = $authority->chapter->id;
        $query = Booth::where('chapter_id', $chapterId)->orderBy('created_at')->orderBy('id');
        if ($status !== null) {
            $query->where('status', $status);
        }
        if ($eventId !== null) {
            $query->where('event_id', $eventId);
        }

        $booths = $query->sharedLock()->get();
        $events = DB::table('chapter_events')
            ->where('chapter_id', $chapterId)
            ->orderBy('id')
            ->sharedLock()
            ->get()
            ->keyBy('id');
        $postedCheckoutBoothIds = array_flip(
            BoothCheckout::where('chapter_id', $chapterId)
                ->where('status', 'posted')
                ->orderBy('id')
                ->sharedLock()
                ->pluck('booth_id')
                ->all(),
        );
        $now = now('UTC');
        $policies = PolicyRecord::where('chapter_id', $chapterId)
            ->whereIn('policy_code', ['booth_policy', 'reference_series', 'payment_accounts'])
            ->orderBy('id')
            ->sharedLock()
            ->get()
            ->sortByDesc('policy_version');
        $gates = [
            'booth_policy' => ChapterAuthority::policyBlocker($policies, 'booth_policy', 'FINANCE', 'BoothPolicyValue', at: $now) === null,
            'issue_series' => ChapterAuthority::policyBlocker($policies, 'reference_series', 'CHAPTER_HEAD', 'IssueReferenceSeriesPolicyValue', at: $now) === null,
            'or_series' => ChapterAuthority::policyBlocker($policies, 'reference_series', 'FINANCE', 'OrReferenceSeriesPolicyValue', at: $now) === null,
            'payment_accounts' => ChapterAuthority::policyBlocker($policies, 'payment_accounts', 'FINANCE', 'PaymentAccountsPolicyValue', at: $now) === null,
        ];

        $actorId = $request->user()->id;
        $eligibleMap = [];
        $rows = $booths->filter(function (Booth $booth) use ($authority, $actorId, $events, $gates, $postedCheckoutBoothIds, $search, $eligibleFor, &$eligibleMap): bool {
            $event = $events->get($booth->event_id);
            $eligible = $this->eligibleFor($booth, $authority, $actorId, $event, $gates, $postedCheckoutBoothIds);
            if ($eligibleFor !== null && ! in_array($eligibleFor, $eligible, true)) {
                return false;
            }
            if ($search !== null) {
                $haystack = strtolower(($booth->name ?? '').' '.($booth->reference ?? '').' '.($event->name ?? '').' '.($event->code ?? ''));
                if (! str_contains($haystack, $search)) {
                    return false;
                }
            }
            $eligibleMap[$booth->id] = $eligible;

            return true;
        })->values();

        return [
            'chapter_id' => $chapterId,
            'filters' => Arr::except($selectors, ['cursor', 'limit']),
            'limit' => $limit,
            'cursor' => $selectors['cursor'] ?? null,
            'rows' => $rows,
            'eligible_map' => $eligibleMap,
            'snapshot_version' => max(1, (int) ($rows->max('version') ?? 1)),
        ];
    }

    /**
     * @param  array{booth_policy: bool, issue_series: bool, or_series: bool, payment_accounts: bool}  $gates
     * @param  array<string, int>  $postedCheckoutBoothIds
     * @return list<string>
     */
    private function eligibleFor(Booth $booth, ChapterAuthority $authority, string $actorId, ?object $event, array $gates, array $postedCheckoutBoothIds): array
    {
        if (! $event || ! in_array($event->status, ['planned', 'active'], true)) {
            return [];
        }
        $matVersion = (int) $booth->material_version;
        if (($booth->operational_approval_json['material_version'] ?? null) !== $matVersion
            || ($booth->financial_approval_json['material_version'] ?? null) !== $matVersion) {
            return [];
        }

        $out = [];
        if (in_array($booth->status, ['approved', 'checked_out', 'trading'], true)
            && $gates['booth_policy']
            && ($authority->allows('rf.draft') || ($authority->allows('booths.manage') && $actorId === $booth->custodian_id))) {
            $out[] = 'rf';
        }
        if ($booth->status === 'approved'
            && $gates['booth_policy']
            && $gates['issue_series']
            && ($authority->allows('booth_checkouts.prepare')
                || $authority->allows('booth_checkouts.post')
                || ($authority->allows('booth_checkouts.acknowledge') && $actorId === $booth->custodian_id))) {
            $out[] = 'checkout';
        }
        if (in_array($booth->status, ['checked_out', 'trading'], true)
            && isset($postedCheckoutBoothIds[$booth->id])
            && $gates['booth_policy']
            && $gates['payment_accounts']
            && $gates['or_series']
            && $authority->allows('booth_sales.record')
            && ($authority->allowsDuty('FINANCE') || $actorId === $booth->cashier_id)) {
            $out[] = 'trading';
        }

        return $out;
    }
}
