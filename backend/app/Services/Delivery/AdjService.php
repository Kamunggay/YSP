<?php

declare(strict_types=1);

namespace App\Services\Delivery;

use App\Exceptions\ContractException;
use App\Http\Requests\OpeningDraftInput;
use App\Http\Requests\RepfInput;
use App\Models\ActionReceipt;
use App\Models\Adj;
use App\Models\AdjApproval;
use App\Models\AdjHistory;
use App\Models\AdjQuarantineDisposition;
use App\Models\AdjReplacementHandover;
use App\Models\Booth;
use App\Models\BoothCount;
use App\Models\BoothCountLine;
use App\Models\BoothSale;
use App\Models\BoothSaleLine;
use App\Models\CatalogueVariant;
use App\Models\CustomerRelease;
use App\Models\CustomerReleaseMovement;
use App\Models\EvidenceRecord;
use App\Models\FinancialResolution;
use App\Models\InventoryLot;
use App\Models\InventoryPosting;
use App\Models\OpeningCount;
use App\Models\Payment;
use App\Models\PolicyRecord;
use App\Models\StockHold;
use App\Services\Authority\ChapterAuthority;
use App\Services\Evidence\Participants\CheckEvidenceBindingParticipant;
use App\Services\Inventory\AdjAndFinanceHistoryReadService;
use App\Services\Inventory\Participants\PrepareAdjInventoryParticipant;
use App\Services\Inventory\StockViewQueryService;
use App\Services\Notifications\DomainNotificationOutboxService;
use App\Services\Shared\BcMath;
use App\Services\Shared\CanonicalJson;
use App\Services\Shared\ReferenceSequenceService;
use App\Services\Shared\SnapshotPage;
use App\Services\Stage4\Stage4ClosureRecomputeService;
use App\Services\Stage4\SupplierFollowupWorkflow;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class AdjService
{
    public function __construct(
        private readonly ReferenceSequenceService $sequences,
        private readonly CheckEvidenceBindingParticipant $evidence,
        private readonly PrepareAdjInventoryParticipant $inventory,
        private readonly AdjAndFinanceHistoryReadService $historyRead,
        private readonly DomainNotificationOutboxService $outbox,
        private readonly StockViewQueryService $stockView,
        private readonly Stage4ClosureRecomputeService $closureRecompute,
    ) {}

    public function list(Request $request, string $chapterId): JsonResponse
    {
        $authority = $request->attributes->get(ChapterAuthority::class);
        $selectors = RepfInput::selectors($request, ['limit', 'cursor', 'q', 'status', 'adj_kind', 'booth_id', 'source_track', 'eligible_for']);
        $limit = BoothSupport::parseLimit($selectors['limit'] ?? null);
        $search = BoothSupport::parseSearch($selectors['q'] ?? null);
        $statusFilter = $selectors['status'] ?? null;
        $kindFilter = $selectors['adj_kind'] ?? null;
        $boothFilter = $selectors['booth_id'] ?? null;
        $sourceTrack = $selectors['source_track'] ?? null;
        $eligibleFor = $selectors['eligible_for'] ?? null;
        if ($sourceTrack !== null && ! in_array($sourceTrack, ['track1', 'track2'], true)) {
            throw new ContractException(400, 'invalid_selector', 'Invalid source_track selector.');
        }
        if ($eligibleFor !== null && ! in_array($eligibleFor, ['inspection', 'recount', 'approval', 'posting', 'replacement_handover', 'quarantine_disposition'], true)) {
            throw new ContractException(400, 'invalid_selector', 'Invalid eligible_for selector.');
        }

        if ($boothFilter !== null) {
            try {
                $boothFilter = OpeningDraftInput::requireUuid($boothFilter, 'booth_id');
            } catch (ContractException) {
                throw new ContractException(400, 'invalid_selector', 'Invalid booth_id selector.');
            }
        }
        $allowedStatuses = ['draft', 'pending_inspection', 'pending_recount', 'pending_approval', 'pending_second_approval', 'approved', 'returned_for_revision', 'rejected', 'canceled', 'posted_pending_followup', 'resolved'];
        if ($statusFilter !== null && ! in_array($statusFilter, $allowedStatuses, true)) {
            throw new ContractException(400, 'invalid_selector', 'Invalid status selector.');
        }
        if ($kindFilter !== null && ! in_array($kindFilter, ['booth_count_variance', 'booth_damage', 'stockroom_count_variance', 'claim_return_refund', 'claim_even_exchange', 'claim_defective_replacement', 'claim_unequal_exchange'], true)) {
            throw new ContractException(400, 'invalid_selector', 'Invalid adj_kind selector.');
        }

        return DB::transaction(function () use ($request, $authority, $chapterId, $selectors, $limit, $search, $statusFilter, $kindFilter, $boothFilter, $sourceTrack, $eligibleFor): JsonResponse {
            $policy = $this->effectiveOperationalPolicyRules($chapterId);
            $query = Adj::where('chapter_id', $chapterId)
                ->when($statusFilter !== null, fn ($q) => $q->where('status', $statusFilter))
                ->when($kindFilter !== null, fn ($q) => $q->where('adj_kind', $kindFilter))
                ->when($boothFilter !== null, fn ($q) => $q->where('booth_id', $boothFilter))
                ->when($sourceTrack !== null, fn ($q) => $q->where('source_json->source_track', $sourceTrack))
                ->orderByDesc('updated_at')
                ->orderByDesc('id')
                ->sharedLock();

            $rows = $query->get();
            $booths = Booth::where('chapter_id', $chapterId)
                ->whereIn('id', $rows->pluck('booth_id')->filter()->unique())->get()->keyBy('id');
            $items = [];
            $maxVer = 1;
            foreach ($rows as $adj) {
                $booth = $booths->get($adj->booth_id);
                if (! $this->canAccessAdj($authority, $adj, $booth, 'adjs.read', $policy)) {
                    continue;
                }

                $maxVer = max($maxVer, (int) $adj->version);
                if ($search !== null) {
                    $hay = strtolower(($adj->reference_number ?? '').' '.$adj->adj_kind.' '.$adj->reason);
                    if (! str_contains($hay, $search)) {
                        continue;
                    }
                }
                $eligible = match ($eligibleFor) {
                    null => true,
                    'inspection' => $adj->status === 'pending_inspection'
                        && in_array($adj->adj_kind, AdjSupport::CLAIM_KINDS, true)
                        && $this->canAccessAdj($authority, $adj, $booth, 'adjs.inspect', $policy),
                    'recount' => $adj->status === 'pending_recount'
                        && $this->canAccessAdj($authority, $adj, $booth, 'adjs.recount', $policy)
                        && ! in_array($authority->membership->user_id, AdjSupport::excludedVarianceActors($adj, $booth), true),
                    'approval' => in_array($adj->status, ['pending_approval', 'pending_second_approval'], true),
                    'posting' => $adj->status === 'approved' && $this->canAccessAdj($authority, $adj, $booth, 'adjs.post', $policy),
                    'replacement_handover' => $adj->status === 'posted_pending_followup'
                        && (bool) ($adj->followups_json['replacement_pending'] ?? false)
                        && $this->canAccessAdj($authority, $adj, $booth, 'adjs.handover', $policy),
                    'quarantine_disposition' => $adj->status === 'posted_pending_followup'
                        && (bool) ($adj->followups_json['quarantine_pending'] ?? false)
                        && $this->canAccessAdj($authority, $adj, $booth, 'adjs.dispose_quarantine', $policy)
                        && ! in_array($authority->membership->user_id, AdjSupport::excludedVarianceActors($adj, $booth), true),
                    default => false,
                };
                if (! $eligible) {
                    continue;
                }

                $item = AdjSupport::serializeAdj($adj, $this->historyRead, $authority, $policy);
                if (($eligibleFor !== 'approval' || $item['approval_route']['eligible_slots_for_actor'] !== [])
                    && ($eligibleFor !== 'posting' || $item['approval_route']['remaining_slots'] === [])) {
                    $items[] = $item;
                }
            }

            return SnapshotPage::response(
                $request,
                $chapterId,
                'adjs.list',
                ['q' => $search, 'status' => $statusFilter, 'adj_kind' => $kindFilter, 'booth_id' => $boothFilter, 'source_track' => $sourceTrack, 'eligible_for' => $eligibleFor],
                $limit,
                $selectors['cursor'] ?? null,
                $items,
                $maxVer,
                filterMismatchIsStale: true,
            )->header('Cache-Control', 'no-store');
        });
    }

    public function show(Request $request, string $chapterId, string $adjId): JsonResponse
    {
        RepfInput::selectors($request);
        $authority = $request->attributes->get(ChapterAuthority::class);
        $adjUuid = OpeningDraftInput::requireUuid($adjId, 'ADJ identifier');

        return DB::transaction(function () use ($authority, $chapterId, $adjUuid): JsonResponse {
            $adj = $this->findAdj($authority, $adjUuid);
            $policy = $this->effectiveOperationalPolicyRules($chapterId);

            return BoothSupport::createdOrOk(AdjSupport::serializeAdj($adj, $this->historyRead, $authority, $policy), 200);
        });
    }

    public function create(Request $request, string $chapterId): JsonResponse
    {
        $actionKey = BoothSupport::requireActionKey($request);
        $actor = $request->user();
        $raw = $request->all();
        $adjKind = $raw['adj_kind'] ?? null;
        if (! is_string($adjKind) || ! in_array($adjKind, [
            ...AdjSupport::VARIANCE_KINDS,
            'stockroom_count_variance',
            ...AdjSupport::CLAIM_KINDS,
        ], true)) {
            throw BoothSupport::validationError('/adj_kind', 'invalid_format', 'Unsupported adj_kind.');
        }

        if (in_array($adjKind, AdjSupport::CLAIM_KINDS, true)) {
            return $this->createClaimAdj($actionKey, $actor, $chapterId, $adjKind, $raw);
        }
        if ($adjKind === 'stockroom_count_variance') {
            return $this->createStockroomVarianceAdj($actionKey, $actor, $chapterId, $raw);
        }

        BoothSupport::rejectUnexpectedFields($raw, ['adj_kind', 'source', 'reason', 'lines']);
        $reason = $this->requireReason($raw['reason'] ?? null, '/reason');
        [$boothUuid, $countUuid] = $this->validateVarianceSource($raw['source'] ?? null);

        $fingerprint = CanonicalJson::sha256(['op' => 'createAdj', 'body' => $raw]);
        $scope = BoothSupport::actionScope($chapterId, $actor->id, 'createAdj', $actionKey);

        return DB::transaction(function () use ($scope, $fingerprint, $chapterId, $actor, $adjKind, $boothUuid, $countUuid, $reason, $raw): JsonResponse {
            $authority = ChapterAuthority::forChapter($actor, $chapterId);
            $authority->requireAction('adjs.manage');
            $authority->lockPoliciesFor(['adjs.manage']);

            $booth = BoothSupport::findBooth($chapterId, $boothUuid, forUpdate: true);
            if (! $authority->canReadBooth($booth, 'adjs.manage')) {
                throw new ContractException(404, 'resource_not_found', 'ADJ not found.');
            }
            if ($existing = ActionReceipt::where($scope)->sharedLock()->first()) {
                return BoothSupport::replay($existing, $fingerprint);
            }

            $count = BoothCount::where('chapter_id', $chapterId)
                ->where('booth_id', $booth->id)
                ->whereKey($countUuid)
                ->sharedLock()
                ->first();
            if (! $count) {
                throw BoothSupport::validationError('/source/booth_closing_count_id', 'invalid_format', 'Referenced booth closing count not found.');
            }
            if (Adj::where('booth_closing_count_id', $count->id)->where('adj_kind', $adjKind)->lockForUpdate()->exists()) {
                throw BoothSupport::validationError('/source/booth_closing_count_id', 'invalid_format', "An {$adjKind} ADJ already exists for this closing count.");
            }

            $lines = $this->validateVarianceLines($chapterId, $count->id, $raw['lines'] ?? null);
            $now = now('UTC');
            $policy = $this->effectiveOperationalPolicyRules($chapterId);
            $adj = Adj::create([
                'id' => (string) Str::uuid(),
                'chapter_id' => $chapterId,
                'booth_id' => $booth->id,
                'booth_closing_count_id' => $count->id,
                'adj_kind' => $adjKind,
                'reference_number' => null,
                'status' => 'draft',
                'version' => 1,
                'material_version' => 1,
                'prepared_by' => $actor->id,
                'affected_custodian_user_ids_json' => BoothSupport::historicalBoothActorIds($booth),
                'source_json' => ['booth_id' => $booth->id, 'booth_closing_count_id' => $count->id],
                'lines_json' => $lines,
                'reason' => $reason,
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

            AdjSupport::recordHistory($adj, 'createAdj', $actor->id, $now, null, $this->historyRead, $authority, $policy);
            $serialized = AdjSupport::serializeAdj($adj, $this->historyRead, $authority, $policy);
            BoothSupport::storeReceipt($scope, $fingerprint, 'adj', $adj->id, 1, 1, $serialized, 201, $now, (string) Str::uuid());
            $this->outbox->recordIntent('stage4.adj.changed.v1', $chapterId, $adj->id, 1, 1, committedAt: $now);

            return BoothSupport::createdOrOk($serialized, 201);
        });
    }

    public function replace(Request $request, string $chapterId, string $adjId): JsonResponse
    {
        $actionKey = BoothSupport::requireActionKey($request);
        $actor = $request->user();
        $adjUuid = OpeningDraftInput::requireUuid($adjId, 'ADJ identifier');
        $raw = $request->all();
        $adjKind = $raw['adj_kind'] ?? null;
        if (! is_string($adjKind) || ! in_array($adjKind, [
            ...AdjSupport::VARIANCE_KINDS,
            'stockroom_count_variance',
            ...AdjSupport::CLAIM_KINDS,
        ], true)) {
            throw BoothSupport::conflict('invalid_transition', 'Unsupported adj_kind.');
        }

        if (in_array($adjKind, AdjSupport::CLAIM_KINDS, true)) {
            return $this->replaceClaimAdj($actionKey, $actor, $chapterId, $adjUuid, $adjKind, $raw);
        }
        if ($adjKind === 'stockroom_count_variance') {
            return $this->replaceStockroomVarianceAdj($actionKey, $actor, $chapterId, $adjUuid, $raw);
        }

        BoothSupport::rejectUnexpectedFields($raw, ['expected_version', 'adj_kind', 'source', 'reason', 'lines']);
        $expectedVersion = $this->requireExpectedVersion($raw['expected_version'] ?? null);
        $reason = $this->requireReason($raw['reason'] ?? null, '/reason');
        [$boothUuid, $countUuid] = $this->validateVarianceSource($raw['source'] ?? null);

        $fingerprint = CanonicalJson::sha256(['op' => 'replaceAdj', 'adj_id' => $adjUuid, 'body' => $raw]);
        $scope = BoothSupport::actionScope($chapterId, $actor->id, 'replaceAdj', $actionKey);

        return DB::transaction(function () use ($scope, $fingerprint, $chapterId, $adjUuid, $actor, $expectedVersion, $adjKind, $boothUuid, $countUuid, $reason, $raw): JsonResponse {
            $authority = ChapterAuthority::forChapter($actor, $chapterId);
            $authority->requireAction('adjs.manage');
            $authority->lockPoliciesFor(['adjs.manage']);

            [$adj] = $this->lockBoothThenAdj($authority, $adjUuid, 'adjs.manage');
            $policy = $this->effectiveOperationalPolicyRules($chapterId);
            if ($existing = ActionReceipt::where($scope)->sharedLock()->first()) {
                return BoothSupport::replay($existing, $fingerprint);
            }
            if ((int) $adj->version !== $expectedVersion) {
                throw BoothSupport::conflict('version_conflict', 'ADJ version mismatch.');
            }
            if (! in_array($adj->status, ['draft', 'returned_for_revision'], true)) {
                throw BoothSupport::conflict('invalid_transition', 'Only draft or returned ADJs may be replaced.');
            }
            if ($adj->adj_kind !== $adjKind || $adj->booth_id !== $boothUuid || $adj->booth_closing_count_id !== $countUuid) {
                throw BoothSupport::conflict('invalid_transition', 'ADJ kind and closing count source cannot change on replace.');
            }

            $lines = $this->validateVarianceLines($chapterId, $countUuid, $raw['lines'] ?? null);
            $now = now('UTC');
            $adj->lines_json = $lines;
            $adj->reason = $reason;
            $adj->recount_json = null;
            $adj->recount_evidence_version_id = null;
            $adj->version += 1;
            $adj->material_version += 1;
            $adj->save();

            AdjSupport::recordHistory($adj, 'replaceAdj', $actor->id, $now, $reason, $this->historyRead, $authority, $policy);
            $serialized = AdjSupport::serializeAdj($adj, $this->historyRead, $authority, $policy);
            BoothSupport::storeReceipt($scope, $fingerprint, 'adj', $adj->id, (int) $adj->version, (int) $adj->material_version, $serialized, 200, $now, (string) Str::uuid());
            $this->outbox->recordIntent('stage4.adj.changed.v1', $chapterId, $adj->id, (int) $adj->version, (int) $adj->material_version, committedAt: $now);

            return BoothSupport::createdOrOk($serialized, 200);
        });
    }

    public function submit(Request $request, string $chapterId, string $adjId): JsonResponse
    {
        $actionKey = BoothSupport::requireActionKey($request);
        $actor = $request->user();
        $adjUuid = OpeningDraftInput::requireUuid($adjId, 'ADJ identifier');
        $raw = $request->all();
        BoothSupport::rejectUnexpectedFields($raw, ['expected_version']);
        $expectedVersion = $this->requireExpectedVersion($raw['expected_version'] ?? null);

        $fingerprint = CanonicalJson::sha256(['op' => 'submitAdj', 'adj_id' => $adjUuid, 'expected_version' => $expectedVersion]);
        $scope = BoothSupport::actionScope($chapterId, $actor->id, 'submitAdj', $actionKey);

        return DB::transaction(function () use ($scope, $fingerprint, $chapterId, $adjUuid, $actor, $expectedVersion): JsonResponse {
            $authority = ChapterAuthority::forChapter($actor, $chapterId);
            $authority->requireAction('adjs.manage');
            $authority->lockPoliciesFor(['adjs.manage']);

            try {
                [$adj, $booth, $claimSource] = $this->lockClaimSourceAndAdj($authority, $adjUuid, 'adjs.manage');
            } catch (ContractException $exception) {
                if ($exception->errorCode === 'evidence_missing') {
                    throw BoothSupport::conflict('evidence_mismatch', 'The signed claim source is unavailable.');
                }

                throw $exception;
            }
            if ($existing = ActionReceipt::where($scope)->sharedLock()->first()) {
                return BoothSupport::replay($existing, $fingerprint);
            }
            $policyRules = BoothSupport::requireAdjOperationalPolicy($chapterId);
            BoothSupport::requireChapterPolicy($chapterId, 'reference_series', 'CHAPTER_HEAD', 'AdjReferenceSeriesPolicyValue');
            if ((int) $adj->version !== $expectedVersion) {
                throw BoothSupport::conflict('version_conflict', 'ADJ version mismatch.');
            }
            if ($adj->status !== 'draft') {
                throw BoothSupport::conflict('invalid_transition', 'Only draft ADJs may be submitted.');
            }

            $now = now('UTC');
            $isClaim = in_array($adj->adj_kind, AdjSupport::CLAIM_KINDS, true);
            if ($isClaim && $claimSource !== null) {
                $this->enforceClaimWindowAndCaps(
                    $chapterId,
                    $claimSource,
                    $adj->lines_json ?? [],
                    $policyRules,
                    $now,
                    excludeAdjId: $adj->id,
                );
                $targetId = $adj->source_json['official_receipt_id'] ?? $adj->source_json['booth_sale_id'];
                try {
                    $this->evidence->verifyCurrentBytes(
                        $chapterId,
                        $adj->claim_evidence_json ?? [],
                        'adj_claim_evidence',
                        fn (EvidenceRecord $record): bool => $record->record_id === $targetId,
                    );
                } catch (ContractException $exception) {
                    if ($exception->errorCode === 'evidence_missing') {
                        throw BoothSupport::conflict('evidence_mismatch', 'The draft claim evidence is unavailable.');
                    }

                    throw $exception;
                }
            }

            if ($adj->reference_number === null) {
                $adj->reference_number = $this->sequences->nextReference($chapterId, 'ADJ', requireApprovedPolicy: true)['reference'];
            }
            $adj->status = $isClaim ? 'pending_inspection' : 'pending_recount';
            $adj->version += 1;
            $adj->save();

            AdjSupport::recordHistory($adj, 'submitAdj', $actor->id, $now, null, $this->historyRead, $authority, $policyRules);
            $serialized = AdjSupport::serializeAdj($adj, $this->historyRead, $authority, $policyRules);
            BoothSupport::storeReceipt($scope, $fingerprint, 'adj', $adj->id, (int) $adj->version, (int) $adj->material_version, $serialized, 200, $now, (string) Str::uuid());
            $this->outbox->recordIntent('stage4.adj.changed.v1', $chapterId, $adj->id, (int) $adj->version, (int) $adj->material_version, committedAt: $now);

            return BoothSupport::createdOrOk($serialized, 200);
        });
    }

    public function returnForRevision(Request $request, string $chapterId, string $adjId): JsonResponse
    {
        return $this->transitionWithReason($request, $chapterId, $adjId, 'returnAdjForRevision', 'adjs.approve', ['pending_approval', 'pending_second_approval'], 'returned_for_revision', enforceIndependence: true);
    }

    public function reject(Request $request, string $chapterId, string $adjId): JsonResponse
    {
        return $this->transitionWithReason($request, $chapterId, $adjId, 'rejectAdj', 'adjs.approve', ['pending_approval', 'pending_second_approval'], 'rejected', enforceIndependence: true);
    }

    public function revise(Request $request, string $chapterId, string $adjId): JsonResponse
    {
        return $this->transitionWithReason($request, $chapterId, $adjId, 'reviseAdj', 'adjs.manage', ['returned_for_revision'], 'draft', bumpMaterial: true);
    }

    public function cancel(Request $request, string $chapterId, string $adjId): JsonResponse
    {
        return $this->transitionWithReason(
            $request,
            $chapterId,
            $adjId,
            'cancelAdj',
            'adjs.manage',
            ['draft', 'returned_for_revision', 'pending_inspection', 'pending_recount', 'pending_approval', 'pending_second_approval', 'approved'],
            'canceled',
        );
    }

    public function recordRecount(Request $request, string $chapterId, string $adjId): JsonResponse
    {
        $actionKey = BoothSupport::requireActionKey($request);
        $actor = $request->user();
        $adjUuid = OpeningDraftInput::requireUuid($adjId, 'ADJ identifier');
        $raw = $request->all();
        BoothSupport::rejectUnexpectedFields($raw, ['expected_version', 'lines', 'evidence']);
        $expectedVersion = $this->requireExpectedVersion($raw['expected_version'] ?? null);

        if (! is_array($raw['lines'] ?? null) || ! array_is_list($raw['lines']) || $raw['lines'] === []) {
            throw BoothSupport::validationError('/lines', 'required', 'lines must be a non-empty array.');
        }
        if (! is_array($raw['evidence'] ?? null)) {
            throw BoothSupport::validationError('/evidence', 'required', 'evidence is required.');
        }
        BoothSupport::rejectUnexpectedFields($raw['evidence'], ['snapshot', 'bytes'], '/evidence');
        if (! is_array($raw['evidence']['snapshot'] ?? null)) {
            throw BoothSupport::validationError('/evidence/snapshot', 'required', 'snapshot is required.');
        }
        $evidenceBytes = BoothSupport::validateEvidenceBytes($raw['evidence']['bytes'] ?? null, '/evidence/bytes');

        $fingerprint = CanonicalJson::sha256(['op' => 'recordAdjRecount', 'adj_id' => $adjUuid, 'body' => $raw]);
        $scope = BoothSupport::actionScope($chapterId, $actor->id, 'recordAdjRecount', $actionKey);

        return DB::transaction(function () use ($scope, $fingerprint, $chapterId, $adjUuid, $actor, $expectedVersion, $raw, $evidenceBytes): JsonResponse {
            $authority = ChapterAuthority::forChapter($actor, $chapterId);
            $authority->requireAction('adjs.recount');
            $authority->lockPoliciesFor(['adjs.recount']);

            [$adj, $booth] = $this->lockBoothThenAdj($authority, $adjUuid, 'adjs.recount');
            $policyRules = $this->effectiveOperationalPolicyRules($chapterId);
            $excludedActors = AdjSupport::excludedVarianceActors($adj, $booth);
            if (in_array($actor->id, $excludedActors, true)) {
                throw new ContractException(403, 'independence_required', 'Preparers and affected booth custodians/cashiers cannot record variance recounts.');
            }

            if ($existing = ActionReceipt::where($scope)->sharedLock()->first()) {
                return BoothSupport::replay($existing, $fingerprint);
            }

            if ((int) $adj->version !== $expectedVersion) {
                throw BoothSupport::conflict('version_conflict', 'ADJ version mismatch.');
            }
            if ($adj->status !== 'pending_recount') {
                throw BoothSupport::conflict('invalid_transition', 'ADJ must be in pending_recount status to record recount.');
            }

            $adjLinesById = [];
            foreach ($adj->lines_json ?? [] as $al) {
                $adjLinesById[(string) $al['source_line_id']] = $al;
            }
            $variants = CatalogueVariant::where('chapter_id', $chapterId)
                ->whereIn('id', array_values(array_unique(array_column($adj->lines_json ?? [], 'variant_id'))))
                ->get()
                ->keyBy('id');

            $seenSourceLines = [];
            $parsedRecountLines = [];
            $contradictory = false;
            foreach ($raw['lines'] as $idx => $rLine) {
                if (! is_array($rLine)) {
                    throw BoothSupport::validationError("/lines/{$idx}", 'invalid_type', 'Recount line must be an object.');
                }
                BoothSupport::rejectUnexpectedFields($rLine, ['source_line_id', 'recounted_quantity'], "/lines/{$idx}");
                $srcId = BoothSupport::requireUuid($rLine['source_line_id'] ?? null, "/lines/{$idx}/source_line_id", 'source_line_id');
                if (isset($seenSourceLines[$srcId]) || ! isset($adjLinesById[$srcId])) {
                    throw BoothSupport::validationError("/lines/{$idx}/source_line_id", 'invalid_format', 'source_line_id must match a unique ADJ line.');
                }
                $seenSourceLines[$srcId] = true;
                $vid = (string) $adjLinesById[$srcId]['variant_id'];
                $scale = (int) ($variants->get($vid)?->quantity_scale ?? 0);
                $recountedQty = BoothSupport::parseStockQuantity($rLine['recounted_quantity'] ?? null, $scale, "/lines/{$idx}/recounted_quantity");
                $contradictory = $contradictory || BcMath::comp($recountedQty, $adjLinesById[$srcId]['counted_quantity'], $scale) !== 0;
                $parsedRecountLines[] = ['source_line_id' => $srcId, 'recounted_quantity' => $recountedQty];
            }

            if (count($seenSourceLines) !== count($adjLinesById)) {
                throw BoothSupport::validationError('/lines', 'required', 'Recount must cover every line on the ADJ.');
            }

            $material = [
                'adj_id' => $adj->id,
                'material_version' => (int) $adj->material_version,
                'lines' => $parsedRecountLines,
            ];
            $expectedSnapshot = [
                'target' => ['purpose' => 'adj_variance_count_sheet', 'record_id' => $adj->id],
                'material_version' => (int) $adj->material_version,
                'sha256' => CanonicalJson::sha256($material),
            ];
            if (CanonicalJson::encode($raw['evidence']['snapshot']) !== CanonicalJson::encode($expectedSnapshot)) {
                throw BoothSupport::conflict('evidence_mismatch', 'Recount evidence snapshot does not match current ADJ material.');
            }
            if (Adj::where('id', '!=', $adj->id)->where('recount_evidence_version_id', $evidenceBytes['version_id'])->lockForUpdate()->exists()) {
                throw BoothSupport::conflict('evidence_mismatch', 'Evidence version already used for another ADJ recount.');
            }

            $now = now('UTC');
            $this->evidence->recordMatch(
                $chapterId,
                $actor->id,
                $expectedSnapshot,
                $evidenceBytes,
                null,
                $actor->id,
                BoothSupport::formatUtc($now),
                null,
            );

            $actorSummary = [
                'user_id' => $actor->id,
                'display_name' => $actor->name ?? 'Officer',
            ];
            $adj->recount_json = [
                'actor' => $actorSummary,
                'material_version' => (int) $adj->material_version,
                'recorded_at' => BoothSupport::formatUtc($now),
                'lines' => $parsedRecountLines,
                'evidence' => [
                    'snapshot' => $expectedSnapshot,
                    'bytes' => $evidenceBytes,
                ],
            ];
            $adj->recount_evidence_version_id = $evidenceBytes['version_id'];
            $adj->status = $contradictory ? 'returned_for_revision' : 'pending_approval';
            if ($contradictory) {
                $adj->latest_reason = 'Recount quantities differ from the original count.';
            }
            $adj->version += 1;
            $adj->save();

            AdjSupport::recordHistory($adj, 'recordAdjRecount', $actor->id, $now, null, $this->historyRead, $authority, $policyRules);
            $serialized = AdjSupport::serializeAdj($adj, $this->historyRead, $authority, $policyRules);
            BoothSupport::storeReceipt($scope, $fingerprint, 'adj', $adj->id, (int) $adj->version, (int) $adj->material_version, $serialized, 200, $now, (string) Str::uuid());
            $this->outbox->recordIntent('stage4.adj.changed.v1', $chapterId, $adj->id, (int) $adj->version, (int) $adj->material_version, committedAt: $now);

            return BoothSupport::createdOrOk($serialized, 200);
        });
    }

    public function approve(Request $request, string $chapterId, string $adjId): JsonResponse
    {
        $actionKey = BoothSupport::requireActionKey($request);
        $actor = $request->user();
        $adjUuid = OpeningDraftInput::requireUuid($adjId, 'ADJ identifier');
        $raw = $request->all();
        BoothSupport::rejectUnexpectedFields($raw, ['expected_version', 'slot', 'reason']);
        $expectedVersion = $this->requireExpectedVersion($raw['expected_version'] ?? null);
        $slot = $raw['slot'] ?? null;
        if (! in_array($slot, ['ordinary_claim', 'claim_finance', 'chapter_head', 'finance', 'independent_co_approver'], true)) {
            throw BoothSupport::validationError('/slot', 'invalid_format', 'Invalid ADJ approval slot.');
        }
        $reason = $this->requireReason($raw['reason'] ?? null, '/reason');

        $fingerprint = CanonicalJson::sha256(['op' => 'approveAdj', 'adj_id' => $adjUuid, 'body' => $raw]);
        $scope = BoothSupport::actionScope($chapterId, $actor->id, 'approveAdj', $actionKey);

        return DB::transaction(function () use ($scope, $fingerprint, $chapterId, $adjUuid, $actor, $expectedVersion, $slot, $reason): JsonResponse {
            $authority = ChapterAuthority::forChapter($actor, $chapterId);
            $authority->lockPoliciesFor(['adjs.approve']);

            [$adj, $booth] = $this->lockBoothThenAdj($authority, $adjUuid, 'adjs.approve');
            $policyRules = $this->effectiveOperationalPolicyRules($chapterId);

            $excludedActors = AdjSupport::excludedVarianceActors($adj, $booth);
            if (in_array($actor->id, $excludedActors, true)) {
                throw new ContractException(403, 'independence_required', 'Adjustment intent denied.');
            }

            $isClaim = in_array($adj->adj_kind, AdjSupport::CLAIM_KINDS, true);
            $isFinancialClaim = in_array($adj->adj_kind, ['claim_return_refund', 'claim_unequal_exchange'], true);
            $grant = null;
            $matchedDuty = null;

            if ($isClaim) {
                $allowedClaimSlots = $isFinancialClaim ? ['ordinary_claim', 'claim_finance'] : ['ordinary_claim'];
                if (! in_array($slot, $allowedClaimSlots, true)) {
                    throw BoothSupport::conflict('invalid_transition', "Slot {$slot} is invalid for {$adj->adj_kind}.");
                }
                $claimDuties = $slot === 'claim_finance'
                    ? ['FINANCE']
                    : array_values($policyRules['ordinary_claim_approving_duties'] ?? ['INVENTORY', 'SALES_REVIEWER']);
                foreach ($claimDuties as $d) {
                    if ($authority->allowsDuty($d)) {
                        $matchedDuty = $d;

                        break;
                    }
                }
                if ($matchedDuty === null) {
                    throw new ContractException(403, 'duty_denied', "Actor is not authorized for {$slot} approval slot.");
                }
            } else {
                $duties = ChapterAuthority::varianceApprovalDuties($policyRules, $slot);
                if (in_array($slot, ['ordinary_claim', 'claim_finance'], true)) {
                    throw BoothSupport::conflict('invalid_transition', "Slot {$slot} is invalid for {$adj->adj_kind}.");
                }
                $grant = $authority->adjApprovalGrant($adj->id, $duties, $slot === 'independent_co_approver');
                if ($grant === null) {
                    throw new ContractException(403, 'duty_denied', "Actor is not authorized for {$slot} approval slot.");
                }
                $matchedDuty = $grant->duty_code;
            }

            if ($existing = ActionReceipt::where($scope)->sharedLock()->first()) {
                return BoothSupport::replay($existing, $fingerprint);
            }
            BoothSupport::requireAdjOperationalPolicy($chapterId);

            if ((int) $adj->version !== $expectedVersion) {
                throw BoothSupport::conflict('version_conflict', 'ADJ version mismatch.');
            }
            if (! in_array($adj->status, ['pending_approval', 'pending_second_approval'], true)) {
                throw BoothSupport::conflict('invalid_transition', 'ADJ is not awaiting approval.');
            }
            if ($isClaim && ($policyRules['require_inspection_before_claim_approval'] ?? true) && $adj->inspection_json === null) {
                throw BoothSupport::conflict('invalid_transition', 'Inspection split is required before claim approval.');
            }
            if (! $isClaim && ($policyRules['require_recount_before_variance_approval'] ?? true) && $adj->recount_json === null) {
                throw BoothSupport::conflict('invalid_transition', 'Independent recount is required before variance approval.');
            }

            $currentApprovals = $adj->approvals()->where('material_version', (int) $adj->material_version)->orderBy('approved_at')->lockForUpdate()->get();
            if ($currentApprovals->contains('slot', $slot)) {
                throw BoothSupport::conflict('invalid_transition', "Approval slot {$slot} is already filled for current material_version.");
            }
            if ($isClaim && $currentApprovals->contains('actor_user_id', $actor->id)) {
                throw new ContractException(403, 'independence_required', 'Financial claim approvers must be distinct persons.');
            }

            if (! $isClaim) {
                $headApp = $currentApprovals->firstWhere('slot', 'chapter_head');
                $finApp = $currentApprovals->firstWhere('slot', 'finance');
                $overlapExists = $headApp && $finApp && $headApp->actor_user_id === $finApp->actor_user_id;

                if ($slot === 'independent_co_approver') {
                    if (! $overlapExists) {
                        throw BoothSupport::conflict('invalid_transition', 'independent_co_approver slot is only active when Chapter Head and Finance overlap.');
                    }
                    if ($currentApprovals->contains('actor_user_id', $actor->id)) {
                        throw new ContractException(403, 'independence_required', 'Independent co-approver must be a distinct person from overlapping approver.');
                    }
                }
            }

            $now = now('UTC');
            AdjApproval::create([
                'id' => (string) Str::uuid(),
                'chapter_id' => $chapterId,
                'adj_id' => $adj->id,
                'material_version' => (int) $adj->material_version,
                'slot' => $slot,
                'actor_user_id' => $actor->id,
                'duty' => $matchedDuty,
                'reason' => $reason,
                'approved_at' => $now,
                'alternate_authorization_id' => $grant?->is_alternate ? $grant->id : null,
            ]);

            $refreshed = $adj->approvals()->where('material_version', (int) $adj->material_version)->get();
            if ($isClaim) {
                $hasOrd = $refreshed->contains('slot', 'ordinary_claim');
                $hasFin = $refreshed->contains('slot', 'claim_finance');
                $complete = $hasOrd && (! $isFinancialClaim || $hasFin);
            } else {
                $head = $refreshed->firstWhere('slot', 'chapter_head');
                $fin = $refreshed->firstWhere('slot', 'finance');
                $co = $refreshed->firstWhere('slot', 'independent_co_approver');
                $complete = $head && $fin && (
                    $head->actor_user_id !== $fin->actor_user_id
                    || ($co && $co->actor_user_id !== $head->actor_user_id)
                );
            }

            $adj->status = $complete ? 'approved' : 'pending_second_approval';
            $adj->latest_reason = $reason;
            if ($complete && $isClaim) {
                $this->populateClaimEntitlements($adj);
            }
            $adj->version += 1;
            $adj->save();

            AdjSupport::recordHistory($adj, 'approveAdj', $actor->id, $now, $reason, $this->historyRead, $authority, $policyRules);
            $serialized = AdjSupport::serializeAdj($adj, $this->historyRead, $authority, $policyRules);
            BoothSupport::storeReceipt($scope, $fingerprint, 'adj', $adj->id, (int) $adj->version, (int) $adj->material_version, $serialized, 200, $now, (string) Str::uuid());
            $this->outbox->recordIntent('stage4.adj.changed.v1', $chapterId, $adj->id, (int) $adj->version, (int) $adj->material_version, committedAt: $now);

            return BoothSupport::createdOrOk($serialized, 200);
        });
    }

    public function post(Request $request, string $chapterId, string $adjId): JsonResponse
    {
        $actionKey = BoothSupport::requireActionKey($request);
        $actor = $request->user();
        $adjUuid = OpeningDraftInput::requireUuid($adjId, 'ADJ identifier');
        $raw = $request->all();
        BoothSupport::rejectUnexpectedFields($raw, ['expected_version']);
        $expectedVersion = $this->requireExpectedVersion($raw['expected_version'] ?? null);

        $fingerprint = CanonicalJson::sha256(['op' => 'postAdj', 'adj_id' => $adjUuid, 'expected_version' => $expectedVersion]);
        $scope = BoothSupport::actionScope($chapterId, $actor->id, 'postAdj', $actionKey);

        return DB::transaction(function () use ($scope, $fingerprint, $chapterId, $adjUuid, $actor, $expectedVersion): JsonResponse {
            $authority = ChapterAuthority::forChapter($actor, $chapterId);
            $authority->requireAction('adjs.post');
            $authority->lockPoliciesFor(['adjs.post']);

            [$adj, $booth] = $this->lockBoothThenAdj($authority, $adjUuid, 'adjs.post', lockBoothForUpdate: true);
            if ($existing = ActionReceipt::where($scope)->sharedLock()->first()) {
                return BoothSupport::replay($existing, $fingerprint);
            }
            $policyRules = BoothSupport::requireAdjOperationalPolicy($chapterId);
            if ($adj->inventory_posting_id !== null || in_array($adj->status, ['resolved', 'posted_pending_followup'], true)) {
                throw BoothSupport::conflict('already_posted', 'ADJ has already been posted.');
            }
            if ((int) $adj->version !== $expectedVersion) {
                throw BoothSupport::conflict('version_conflict', 'ADJ version mismatch.');
            }

            $serializedBefore = AdjSupport::serializeAdj($adj, $this->historyRead, $authority, $policyRules);
            $remainingSlots = $serializedBefore['approval_route']['remaining_slots'] ?? [];
            if ($adj->status !== 'approved' || $remainingSlots !== []) {
                $isClaim = in_array($adj->adj_kind, AdjSupport::CLAIM_KINDS, true);
                throw BoothSupport::conflict(
                    $isClaim ? 'invalid_transition' : 'dual_approval_incomplete',
                    $isClaim ? 'Claim approval is incomplete.' : 'Dual independent GOV-06 approval is incomplete.',
                );
            }

            $now = now('UTC');
            $invResult = $this->inventory->execute($adj, $booth, $actor->id, $now);

            $followups = is_array($adj->followups_json) ? $adj->followups_json : [];
            if (is_array($invResult['followups'] ?? null)) {
                $followups = array_merge($followups, $invResult['followups']);
            } else {
                $followups['quarantine_pending'] = (bool) ($invResult['quarantine_pending'] ?? false);
            }
            $adj->followups_json = $followups;
            $adj->status = $invResult['status'];
            $adj->inventory_posting_id = $invResult['posting_id'];
            $adj->movement_ids_json = $invResult['movement_ids'];
            $adj->posted_at = $now;
            $adj->posted_by = $actor->id;
            $adj->version += 1;
            $adj->save();

            if ($booth) {
                $booth->version += 1;
                $booth->save();
                BoothSupport::recordBoothHistory($booth, $actor->id, $now, "adj_posted:{$adj->reference_number}");
                $this->outbox->recordIntent('stage4.booth.changed.v1', $chapterId, $booth->id, (int) $booth->version, (int) $booth->material_version, committedAt: $now);
            }

            AdjSupport::recordHistory($adj, 'postAdj', $actor->id, $now, null, $this->historyRead, $authority, $policyRules);
            $serialized = AdjSupport::serializeAdj($adj, $this->historyRead, $authority, $policyRules);
            BoothSupport::storeReceipt($scope, $fingerprint, 'adj', $adj->id, (int) $adj->version, (int) $adj->material_version, $serialized, 200, $now, (string) Str::uuid());
            $this->outbox->recordIntent('stage4.adj.changed.v1', $chapterId, $adj->id, (int) $adj->version, (int) $adj->material_version, committedAt: $now);

            return BoothSupport::createdOrOk($serialized, 200);
        });
    }

    public function history(Request $request, string $chapterId, string $adjId): JsonResponse
    {
        $authority = $request->attributes->get(ChapterAuthority::class);
        $adjUuid = OpeningDraftInput::requireUuid($adjId, 'ADJ identifier');
        $selectors = RepfInput::selectors($request, ['limit', 'cursor']);
        $limit = BoothSupport::parseLimit($selectors['limit'] ?? null);

        return DB::transaction(function () use ($request, $authority, $chapterId, $adjUuid, $selectors, $limit): JsonResponse {
            $adj = $this->findAdj($authority, $adjUuid);
            $entries = array_values(array_filter(
                $this->historyRead->projectAdjHistory($chapterId, $adj->id),
                // The follow-up changes the ADJ snapshot without adding an AdjOperationName.
                fn (array $entry): bool => $entry['operation_name'] !== SupplierFollowupWorkflow::CREATE,
            ));

            return SnapshotPage::response(
                $request,
                $chapterId,
                'adjs.history',
                ['adj_id' => $adj->id],
                $limit,
                $selectors['cursor'] ?? null,
                $entries,
                max(1, (int) $adj->version),
            )->header('Cache-Control', 'no-store');
        });
    }

    public function showVersion(Request $request, string $chapterId, string $adjId, string $version): JsonResponse
    {
        RepfInput::selectors($request);
        $adjUuid = OpeningDraftInput::requireUuid($adjId, 'ADJ identifier');
        if (preg_match('/\A[1-9][0-9]*\z/', $version) !== 1) {
            throw new ContractException(404, 'resource_not_found', 'ADJ version not found.');
        }
        $verInt = (int) $version;

        $authority = $request->attributes->get(ChapterAuthority::class);

        return DB::transaction(function () use ($authority, $chapterId, $adjUuid, $verInt): JsonResponse {
            $adj = $this->findAdj($authority, $adjUuid);
            $hist = AdjHistory::where('chapter_id', $chapterId)
                ->where('adj_id', $adj->id)
                ->where('version', $verInt)
                ->sharedLock()
                ->first();
            if (! $hist) {
                throw new ContractException(404, 'resource_not_found', 'ADJ version not found.');
            }

            return BoothSupport::createdOrOk($hist->snapshot_json, 200);
        });
    }

    public function related(Request $request, string $chapterId, string $adjId): JsonResponse
    {
        $authority = $request->attributes->get(ChapterAuthority::class);
        $adjUuid = OpeningDraftInput::requireUuid($adjId, 'ADJ identifier');
        $selectors = RepfInput::selectors($request, ['limit', 'cursor']);
        $limit = BoothSupport::parseLimit($selectors['limit'] ?? null);

        return DB::transaction(function () use ($request, $authority, $chapterId, $adjUuid, $selectors, $limit): JsonResponse {
            $adj = $this->findAdj($authority, $adjUuid);
            $records = [];

            if ($adj->booth_closing_count_id !== null && $authority->allows('booth_counts.read')) {
                $count = BoothCount::where('chapter_id', $chapterId)->whereKey($adj->booth_closing_count_id)->sharedLock()->first();
                if ($count) {
                    $records[] = [
                        'kind' => 'booth_closing_count',
                        'id' => $count->id,
                        'reference_number' => null,
                        'label' => 'Booth Closing Count',
                    ];
                }
            }

            $src = is_array($adj->source_json) ? $adj->source_json : [];
            if (($src['source_track'] ?? null) === 'track1') {
                if (! empty($src['official_receipt_id']) && $authority->allows('payments.read')) {
                    $pay = Payment::where('chapter_id', $chapterId)->whereKey($src['official_receipt_id'])->sharedLock()->first();
                    if ($pay) {
                        $records[] = [
                            'kind' => 'official_receipt',
                            'id' => $pay->id,
                            'reference_number' => $pay->or_reference,
                            'label' => 'Original Official Receipt',
                        ];
                    }
                }
                if (! empty($src['customer_dr_id']) && $authority->allows('customer_releases.read')) {
                    $dr = CustomerRelease::where('chapter_id', $chapterId)->whereKey($src['customer_dr_id'])->sharedLock()->first();
                    if ($dr) {
                        $records[] = [
                            'kind' => 'customer_dr',
                            'id' => $dr->id,
                            'reference_number' => $dr->dr_reference,
                            'label' => 'Original Customer DR',
                        ];
                    }
                }
            } elseif (($src['source_track'] ?? null) === 'track2' && ! empty($src['booth_sale_id']) && $authority->allows('booth_sales.read')) {
                $sale = BoothSale::where('chapter_id', $chapterId)->whereKey($src['booth_sale_id'])->sharedLock()->first();
                $booth = $sale === null ? null : Booth::where('chapter_id', $chapterId)->find($sale->booth_id);
                if ($booth && $authority->canReadBooth($booth, 'booth_sales.read')) {
                    $records[] = [
                        'kind' => 'booth_sale',
                        'id' => $sale->id,
                        'reference_number' => $sale->receipt_reference,
                        'label' => 'Original Booth Sale',
                    ];
                }
            } elseif (! empty($src['opening_ipc_id']) && $authority->allows('ipc.read')) {
                $ipc = OpeningCount::where('chapter_id', $chapterId)->whereKey($src['opening_ipc_id'])->sharedLock()->first();
                if ($ipc) {
                    $records[] = [
                        'kind' => 'opening_ipc',
                        'id' => $ipc->id,
                        'reference_number' => $ipc->ipc_number,
                        'label' => 'Locked Opening IPC',
                    ];
                }
            }

            if ($adj->financial_resolution_id !== null && $authority->allows('financial_resolutions.read')) {
                $records[] = [
                    'kind' => 'financial_resolution',
                    'id' => $adj->financial_resolution_id,
                    'reference_number' => null,
                    'label' => 'Linked Financial Resolution',
                ];
            }

            if ($authority->allows('evidence.read')) {
                if (is_array($adj->claim_evidence_json) && ! empty($adj->claim_evidence_json['evidence_id'])) {
                    $records[] = [
                        'kind' => 'evidence',
                        'id' => (string) $adj->claim_evidence_json['evidence_id'],
                        'reference_number' => null,
                        'label' => 'Claim Intake Evidence',
                    ];
                }
                if (is_array($adj->inspection_json)) {
                    $evId = $adj->inspection_json['evidence']['bytes']['evidence_id'] ?? null;
                    if (is_string($evId) && $evId !== '') {
                        $records[] = [
                            'kind' => 'evidence',
                            'id' => $evId,
                            'reference_number' => null,
                            'label' => 'Inspection Evidence',
                        ];
                    }
                }
                if (is_array($adj->recount_json)) {
                    $evId = $adj->recount_json['evidence']['bytes']['evidence_id'] ?? null;
                    if (is_string($evId) && $evId !== '') {
                        $records[] = [
                            'kind' => 'evidence',
                            'id' => $evId,
                            'reference_number' => null,
                            'label' => 'Independent Recount Evidence',
                        ];
                    }
                }
            }

            if ($authority->allows('stock.read') && ! empty($adj->movement_ids_json)) {
                $postingRef = $adj->inventory_posting_id
                    ? InventoryPosting::whereKey($adj->inventory_posting_id)->value('posting_reference')
                    : $adj->reference_number;
                foreach ($adj->movement_ids_json as $movId) {
                    $records[] = [
                        'kind' => 'movement',
                        'id' => (string) $movId,
                        'reference_number' => $postingRef,
                        'label' => 'ADJ Inventory Movement',
                    ];
                }
            }

            usort($records, static fn (array $a, array $b): int => [$a['kind'], $a['id']] <=> [$b['kind'], $b['id']]);

            return SnapshotPage::response(
                $request,
                $chapterId,
                'adjs.related',
                ['adj_id' => $adj->id],
                $limit,
                $selectors['cursor'] ?? null,
                $records,
                max(1, (int) $adj->version),
                filterMismatchIsStale: true,
            )->header('Cache-Control', 'no-store');
        });
    }

    public function print(Request $request, string $chapterId, string $adjId): Response
    {
        RepfInput::selectors($request);
        $adjUuid = OpeningDraftInput::requireUuid($adjId, 'ADJ identifier');
        $adj = $this->findAdj($request->attributes->get(ChapterAuthority::class), $adjUuid);

        return BoothSupport::printHtml('Stock Adjustment '.($adj->reference_number ?? $adj->id), [
            'ADJ ID' => $adj->id,
            'Reference (ADJ)' => $adj->reference_number ?? 'Unassigned',
            'Kind' => $adj->adj_kind,
            'Status' => $adj->status,
            'Version' => (string) $adj->version,
            'Material Version' => (string) $adj->material_version,
            'Booth ID' => (string) ($adj->booth_id ?? ''),
            'Count ID' => (string) ($adj->booth_closing_count_id ?? ''),
            'Reason' => $adj->reason,
            'Latest Reason' => (string) ($adj->latest_reason ?? ''),
            'Posted At' => BoothSupport::formatUtc($adj->posted_at) ?? 'Unposted',
        ]);
    }

    /** @param list<string> $fromStatuses */
    private function transitionWithReason(
        Request $request,
        string $chapterId,
        string $adjId,
        string $operationName,
        string $requiredAction,
        array $fromStatuses,
        string $toStatus,
        bool $bumpMaterial = false,
        bool $enforceIndependence = false,
    ): JsonResponse {
        $actionKey = BoothSupport::requireActionKey($request);
        $actor = $request->user();
        $adjUuid = OpeningDraftInput::requireUuid($adjId, 'ADJ identifier');
        $raw = $request->all();
        BoothSupport::rejectUnexpectedFields($raw, ['expected_version', 'reason']);
        $expectedVersion = $this->requireExpectedVersion($raw['expected_version'] ?? null);
        $reason = $this->requireReason($raw['reason'] ?? null, '/reason');

        $fingerprint = CanonicalJson::sha256(['op' => $operationName, 'adj_id' => $adjUuid, 'body' => $raw]);
        $scope = BoothSupport::actionScope($chapterId, $actor->id, $operationName, $actionKey);

        return DB::transaction(function () use ($scope, $fingerprint, $chapterId, $adjUuid, $actor, $operationName, $requiredAction, $fromStatuses, $toStatus, $bumpMaterial, $enforceIndependence, $expectedVersion, $reason): JsonResponse {
            $authority = ChapterAuthority::forChapter($actor, $chapterId);
            if ($requiredAction !== 'adjs.approve') {
                $authority->requireAction($requiredAction);
            }
            $authority->lockPoliciesFor([$requiredAction]);

            [$adj, $booth] = $this->lockBoothThenAdj($authority, $adjUuid, $requiredAction);
            $policy = $this->effectiveOperationalPolicyRules($chapterId);
            if ($enforceIndependence && in_array($actor->id, AdjSupport::excludedVarianceActors($adj, $booth), true)) {
                throw new ContractException(403, 'independence_required', 'Adjustment intent denied.');
            }
            if ($requiredAction === 'adjs.approve') {
                if (in_array($adj->adj_kind, AdjSupport::CLAIM_KINDS, true)) {
                    $claimDuties = array_values($policy['ordinary_claim_approving_duties'] ?? ['INVENTORY', 'SALES_REVIEWER']);
                    if (in_array($adj->adj_kind, ['claim_return_refund', 'claim_unequal_exchange'], true)) {
                        $claimDuties[] = 'FINANCE';
                    }
                    $hasClaimDuty = false;
                    foreach (array_unique($claimDuties) as $cd) {
                        if ($authority->allowsDuty($cd)) {
                            $hasClaimDuty = true;
                            break;
                        }
                    }
                    if (! $hasClaimDuty) {
                        throw new ContractException(403, 'duty_denied', 'Current duty does not permit claim decisions.');
                    }
                } elseif (! $authority->adjApprovalGrant($adj->id, ChapterAuthority::varianceApprovalDuties($policy))) {
                    throw new ContractException(403, 'duty_denied', 'Current duty does not permit variance decisions.');
                }
            }
            if ($existing = ActionReceipt::where($scope)->sharedLock()->first()) {
                return BoothSupport::replay($existing, $fingerprint);
            }
            if ((int) $adj->version !== $expectedVersion) {
                throw BoothSupport::conflict('version_conflict', 'ADJ version mismatch.');
            }
            if (! in_array($adj->status, $fromStatuses, true)) {
                throw BoothSupport::conflict('invalid_transition', "Cannot {$operationName} ADJ from status {$adj->status}.");
            }

            $now = now('UTC');
            $adj->status = $toStatus;
            $adj->latest_reason = $reason;
            $adj->version += 1;
            if ($bumpMaterial) {
                $adj->material_version += 1;
                $adj->recount_json = null;
                $adj->recount_evidence_version_id = null;
                $adj->inspection_json = null;
                $adj->inspection_evidence_version_id = null;
                $adj->replacement_entitlement_json = null;
                $adj->refundable_php = null;
                $adj->buyer_balance_due_php = null;
            }
            $adj->save();

            AdjSupport::recordHistory($adj, $operationName, $actor->id, $now, $reason, $this->historyRead, $authority, $policy);
            $serialized = AdjSupport::serializeAdj($adj, $this->historyRead, $authority, $policy);
            BoothSupport::storeReceipt($scope, $fingerprint, 'adj', $adj->id, (int) $adj->version, (int) $adj->material_version, $serialized, 200, $now, (string) Str::uuid());
            $this->outbox->recordIntent('stage4.adj.changed.v1', $chapterId, $adj->id, (int) $adj->version, (int) $adj->material_version, committedAt: $now);

            return BoothSupport::createdOrOk($serialized, 200);
        });
    }

    /** @return array{0: Adj, 1: ?Booth} */
    private function lockBoothThenAdj(ChapterAuthority $authority, string $adjId, string $action, bool $lockBoothForUpdate = false): array
    {
        $chapterId = $authority->chapter->id;
        $adjRef = Adj::where('chapter_id', $chapterId)->whereKey($adjId)->first(['id', 'booth_id']);
        if (! $adjRef) {
            throw new ContractException(404, 'resource_not_found', 'ADJ not found.');
        }

        // Deterministic Booth -> Adj lock order prevents AB-BA InnoDB deadlocks with closeBooth.
        $booth = null;
        if ($adjRef->booth_id !== null) {
            $booth = BoothSupport::findBooth($chapterId, $adjRef->booth_id, forUpdate: $lockBoothForUpdate);
        }
        $adj = Adj::where('chapter_id', $chapterId)->whereKey($adjId)->lockForUpdate()->first();
        if (! $adj || ! $this->canAccessAdj($authority, $adj, $booth, $action)) {
            throw new ContractException(404, 'resource_not_found', 'ADJ not found.');
        }

        return [$adj, $booth];
    }

    private function findAdj(ChapterAuthority $authority, string $adjId): Adj
    {
        $chapterId = $authority->chapter->id;
        $adj = Adj::where('chapter_id', $chapterId)->whereKey($adjId)->sharedLock()->first();
        $booth = $adj?->booth_id === null ? null : Booth::where('chapter_id', $chapterId)->find($adj->booth_id);
        if (! $adj || ! $this->canAccessAdj($authority, $adj, $booth, 'adjs.read')) {
            throw new ContractException(404, 'resource_not_found', 'ADJ not found.');
        }

        return $adj;
    }

    public function canAccessAdj(ChapterAuthority $authority, Adj $adj, ?Booth $booth, string $action, ?array $policy = null): bool
    {
        if (in_array($adj->adj_kind, AdjSupport::CLAIM_KINDS, true)) {
            if ($action !== 'adjs.approve') {
                return $authority->allows($action);
            }
            $policy ??= $this->effectiveOperationalPolicyRules($adj->chapter_id);
            $duties = array_values($policy['ordinary_claim_approving_duties'] ?? ['INVENTORY', 'SALES_REVIEWER']);
            if (in_array($adj->adj_kind, ['claim_return_refund', 'claim_unequal_exchange'], true)) {
                $duties[] = 'FINANCE';
            }
            foreach (array_unique($duties) as $d) {
                if ($authority->allowsDuty($d)) {
                    return true;
                }
            }

            return false;
        }

        if ($adj->adj_kind === 'stockroom_count_variance') {
            if ($authority->allows($action)) {
                return true;
            }

            return in_array($action, ['adjs.read', 'adjs.approve'], true)
                && $authority->hasAdjAlternate()
                && $authority->adjAlternateGrant($adj->id, ChapterAuthority::varianceApprovalDuties($policy ?? $this->effectiveOperationalPolicyRules($adj->chapter_id))) !== null;
        }

        if ($authority->allows($action) && ($adj->booth_id === null || ($booth && $authority->canReadBooth($booth, $action)))) {
            return true;
        }

        return in_array($action, ['adjs.read', 'adjs.approve'], true)
            && $authority->hasAdjAlternate()
            && in_array($adj->adj_kind, AdjSupport::VARIANCE_KINDS, true)
            && $authority->adjAlternateGrant($adj->id, ChapterAuthority::varianceApprovalDuties($policy ?? $this->effectiveOperationalPolicyRules($adj->chapter_id))) !== null;
    }

    /** @return array{0: string, 1: string} */
    private function validateVarianceSource(mixed $source): array
    {
        if (! is_array($source)) {
            throw BoothSupport::validationError('/source', 'required', 'source is required.');
        }
        BoothSupport::rejectUnexpectedFields($source, ['booth_id', 'booth_closing_count_id'], '/source');

        return [
            BoothSupport::requireUuid($source['booth_id'] ?? null, '/source/booth_id', 'booth_id'),
            BoothSupport::requireUuid($source['booth_closing_count_id'] ?? null, '/source/booth_closing_count_id', 'booth_closing_count_id'),
        ];
    }

    /** @return list<array<string, mixed>> */
    private function validateVarianceLines(string $chapterId, string $countId, mixed $rawLines): array
    {
        if (! is_array($rawLines) || ! array_is_list($rawLines) || $rawLines === []) {
            throw BoothSupport::validationError('/lines', 'required', 'lines must be a non-empty array.');
        }
        $countLineIds = BoothCountLine::where('chapter_id', $chapterId)->where('booth_count_id', $countId)->pluck('id')->flip()->all();
        $out = [];
        foreach ($rawLines as $idx => $lineIn) {
            if (! is_array($lineIn)) {
                throw BoothSupport::validationError("/lines/{$idx}", 'invalid_type', 'Line must be an object.');
            }
            BoothSupport::rejectUnexpectedFields($lineIn, ['source_line_id', 'variant_id', 'stock_lot_id', 'expected_quantity', 'counted_quantity'], "/lines/{$idx}");
            $srcLineId = BoothSupport::requireUuid($lineIn['source_line_id'] ?? null, "/lines/{$idx}/source_line_id", 'source_line_id');
            if ($countLineIds !== [] && ! isset($countLineIds[$srcLineId])) {
                throw BoothSupport::validationError("/lines/{$idx}/source_line_id", 'invalid_format', 'source_line_id does not belong to the closing count.');
            }
            $vid = BoothSupport::requireUuid($lineIn['variant_id'] ?? null, "/lines/{$idx}/variant_id", 'variant_id');
            $variant = CatalogueVariant::where('chapter_id', $chapterId)->whereKey($vid)->first();
            if (! $variant) {
                throw BoothSupport::validationError("/lines/{$idx}/variant_id", 'invalid_format', 'Variant not found in chapter.');
            }
            $lotId = $lineIn['stock_lot_id'] ?? null;
            if ($lotId !== null) {
                $lotId = BoothSupport::requireUuid($lotId, "/lines/{$idx}/stock_lot_id", 'stock_lot_id');
            }
            $scale = (int) $variant->quantity_scale;
            $out[] = [
                'source_line_id' => $srcLineId,
                'variant_id' => $vid,
                'stock_lot_id' => $lotId,
                'expected_quantity' => BoothSupport::parseStockQuantity($lineIn['expected_quantity'] ?? null, $scale, "/lines/{$idx}/expected_quantity"),
                'counted_quantity' => BoothSupport::parseStockQuantity($lineIn['counted_quantity'] ?? null, $scale, "/lines/{$idx}/counted_quantity"),
            ];
        }

        return $out;
    }

    private function requireExpectedVersion(mixed $val): int
    {
        if (! is_int($val) || $val < 1) {
            throw BoothSupport::validationError('/expected_version', 'invalid_type', 'expected_version must be a positive integer.');
        }

        return $val;
    }

    private function requireReason(mixed $val, string $pointer): string
    {
        if (! is_string($val) || trim($val) === '' || mb_strlen($val) > 500) {
            throw BoothSupport::validationError($pointer, 'required', "{$pointer} must be a non-empty string up to 500 chars.");
        }

        return trim($val);
    }

    /** @return array<string, mixed> */
    public function effectiveOperationalPolicyRules(string $chapterId): array
    {
        $at = now();
        $policies = PolicyRecord::where('chapter_id', $chapterId)
            ->where('policy_code', 'adj_operational_policy')
            ->orderBy('id')
            ->sharedLock()
            ->get()
            ->sortByDesc('policy_version');
        $effective = $policies->first(fn (PolicyRecord $row) => ChapterAuthority::policyState($row, 'CHAPTER_HEAD', 'AdjOperationalPolicyValue', at: $at) === 'effective');

        return $effective && is_array($effective->rules_json) ? $effective->rules_json : [];
    }

    public function canRecover(ChapterAuthority $authority, ActionReceipt $receipt, string $action): bool
    {
        $data = $receipt->result['data'];
        $chapterId = $authority->chapter->id;
        $adj = Adj::where('chapter_id', $chapterId)->find($data['resource_id']);
        if (! $adj) {
            return false;
        }

        $booth = $adj->booth_id === null ? null : Booth::where('chapter_id', $chapterId)->find($adj->booth_id);
        if ($action !== 'adjs.approve') {
            return $this->canAccessAdj($authority, $adj, $booth, $action);
        }

        if (! $this->canAccessAdj($authority, $adj, $booth, $action)
            || in_array($authority->membership->user_id, AdjSupport::excludedVarianceActors($adj, $booth), true)) {
            return false;
        }

        $slot = null;
        if ($receipt->operation === 'approveAdj') {
            // Adjacent snapshots identify the slot even when approvals share a timestamp.
            $previous = AdjHistory::where('adj_id', $adj->id)->where('version', $data['committed_version'] - 1)->first();
            $filled = array_column($previous?->snapshot_json['approval_route']['approvals'] ?? [], 'slot');
            $committed = $data['result']['approval_route']['approvals'] ?? [];
            $slot = collect($committed)->first(fn (array $approval) => ! in_array($approval['slot'], $filled, true)
                && $approval['actor']['user_id'] === $authority->membership->user_id)['slot'] ?? null;
            if ($slot === null) {
                return false;
            }
        }

        $policy = $this->effectiveOperationalPolicyRules($chapterId);
        if (in_array($adj->adj_kind, AdjSupport::CLAIM_KINDS, true)) {
            $duties = $slot === 'claim_finance'
                ? ['FINANCE']
                : array_values($policy['ordinary_claim_approving_duties'] ?? ['INVENTORY', 'SALES_REVIEWER']);
            foreach ($duties as $d) {
                if ($authority->allowsDuty($d)) {
                    return true;
                }
            }

            return false;
        }

        return $authority->adjApprovalGrant($adj->id, ChapterAuthority::varianceApprovalDuties($policy, $slot), $slot === 'independent_co_approver') !== null;
    }

    public function claimSourceCandidates(Request $request, string $chapterId): JsonResponse
    {
        $authority = $request->attributes->get(ChapterAuthority::class);
        $selectors = RepfInput::selectors($request, ['limit', 'cursor', 'q', 'source_track', 'booth_id', 'buyer_id']);
        $limit = BoothSupport::parseLimit($selectors['limit'] ?? null);
        $search = BoothSupport::parseSearch($selectors['q'] ?? null);
        $sourceTrack = $selectors['source_track'] ?? null;
        if ($sourceTrack !== null && ! in_array($sourceTrack, ['track1', 'track2'], true)) {
            throw new ContractException(400, 'invalid_selector', 'Invalid source_track selector.');
        }

        $filters = ['q' => $search, 'source_track' => $sourceTrack];
        foreach (['booth_id', 'buyer_id'] as $key) {
            $filters[$key] = null;
            if (isset($selectors[$key])) {
                $filters[$key] = OpeningDraftInput::requireUuid($selectors[$key], $key);
            }
        }

        return DB::transaction(function () use ($request, $authority, $chapterId, $selectors, $limit, $search, $sourceTrack, $filters): JsonResponse {
            $authority->lockPoliciesFor(['adjs.manage']);
            $policyRules = BoothSupport::requireAdjOperationalPolicy($chapterId);
            $now = now('UTC');
            $windowDays = (int) ($policyRules['return_window_days'] ?? 0);

            $activeClaims = Adj::where('chapter_id', $chapterId)
                ->whereIn('adj_kind', AdjSupport::CLAIM_KINDS)
                ->whereNotIn('status', ['rejected', 'canceled'])
                ->orderBy('id')
                ->get(['id', 'source_track', 'source_record_id', 'lines_json']);

            $claimedByKey = [];
            foreach ($activeClaims as $ac) {
                $recId = (string) ($ac->source_record_id ?? '');
                foreach ($ac->lines_json ?? [] as $al) {
                    $lid = (string) ($al['source_line_id'] ?? '');
                    if ($recId !== '' && $lid !== '') {
                        $k = "{$recId}:{$lid}";
                        $claimedByKey[$k] = BcMath::add($claimedByKey[$k] ?? '0', (string) ($al['claimed_quantity'] ?? '0'));
                    }
                }
            }

            $variants = CatalogueVariant::where('chapter_id', $chapterId)
                ->with('item')
                ->get()
                ->keyBy('id');

            $candidates = [];
            $maxVer = 1;

            if ($filters['booth_id'] === null && ($sourceTrack === null || $sourceTrack === 'track1')) {
                $paymentsBySo = Payment::where('chapter_id', $chapterId)
                    ->where('status', 'verified')
                    ->whereNotNull('or_reference')
                    ->orderBy('verified_at')
                    ->orderBy('id')
                    ->get()
                    ->groupBy('so_id');

                $releases = CustomerRelease::where('chapter_id', $chapterId)
                    ->where('status', 'posted')
                    ->whereNotNull('posted_at')
                    ->orderByDesc('posted_at')
                    ->orderByDesc('id')
                    ->get();

                $movementsByRelease = $releases->isEmpty() ? collect() : CustomerReleaseMovement::where('chapter_id', $chapterId)
                    ->whereIn('release_id', $releases->pluck('id')->all())
                    ->orderBy('id')
                    ->get()
                    ->groupBy('release_id');

                foreach ($releases as $dr) {
                    if ($filters['buyer_id'] !== null && $filters['buyer_id'] !== ($dr->buyer_snapshot['buyer_id'] ?? $dr->buyer_snapshot['id'] ?? null)) {
                        continue;
                    }
                    $signedEvidenceId = $dr->acknowledgment_json['evidence_binding']['bytes']['evidence_id']
                ?? $dr->acknowledgment_json['bytes']['evidence_id'] ?? null;
                    /** @var Payment|null $or */
                    $or = $paymentsBySo->get($dr->so_id)?->first();
                    if (! is_string($signedEvidenceId) || $signedEvidenceId === '' || ! $or) {
                        continue;
                    }
                    $maxVer = max($maxVer, (int) $dr->version, (int) $or->version);
                    $soldAt = $dr->posted_at instanceof CarbonImmutable
                        ? $dr->posted_at->utc()
                        : CarbonImmutable::parse((string) $dr->posted_at)->utc();
                    $deadline = $soldAt->addDays($windowDays);
                    if ($now->gt($deadline)) {
                        continue;
                    }

                    $lines = [];
                    $drMovements = $movementsByRelease->get($dr->id, collect());
                    if ($drMovements->isNotEmpty()) {
                        foreach ($drMovements as $m) {
                            $variant = $variants->get($m->variant_id);
                            $scale = (int) ($variant?->quantity_scale ?? 0);
                            $origQty = BcMath::format((string) $m->quantity, $scale);
                            $prior = BcMath::add(
                                $claimedByKey["{$dr->id}:{$m->id}"] ?? '0',
                                $claimedByKey["{$dr->id}:{$m->so_line_id}"] ?? '0',
                                $scale,
                            );
                            $rem = BcMath::sub($origQty, $prior, $scale);
                            if (! BcMath::isPositive($rem)) {
                                continue;
                            }
                            $lines[] = $this->formatCandidateLine($m->id, $m->variant_id, $variant, $scale, $origQty, $rem);
                        }
                    } else {
                        foreach ($dr->material_json['lines'] ?? [] as $ml) {
                            $srcLineId = (string) ($ml['so_line_id'] ?? '');
                            $vid = (string) ($ml['variant_id'] ?? '');
                            $variant = $variants->get($vid);
                            $scale = (int) ($ml['quantity_scale'] ?? $variant?->quantity_scale ?? 0);
                            $origQty = BcMath::format((string) ($ml['release_quantity'] ?? '0'), $scale);
                            $prior = $claimedByKey["{$dr->id}:{$srcLineId}"] ?? '0';
                            $rem = BcMath::sub($origQty, $prior, $scale);
                            if ($srcLineId === '' || ! BcMath::isPositive($rem)) {
                                continue;
                            }
                            $lines[] = $this->formatCandidateLine($srcLineId, $vid, $variant, $scale, $origQty, $rem);
                        }
                    }

                    if ($lines === []) {
                        continue;
                    }

                    $buyerLabel = $dr->buyer_snapshot['display_name'] ?? $dr->buyer_snapshot['name'] ?? null;
                    $candidates[] = [
                        'source_track' => 'track1',
                        'official_receipt_id' => $or->id,
                        'customer_dr_id' => $dr->id,
                        'signed_customer_dr_evidence_id' => $signedEvidenceId,
                        'receipt_reference' => (string) $or->or_reference,
                        'customer_dr_reference' => (string) $dr->dr_reference,
                        'buyer_id' => $dr->buyer_snapshot['buyer_id'] ?? $dr->buyer_snapshot['id'] ?? null,
                        'buyer_label' => is_string($buyerLabel) && trim($buyerLabel) !== '' ? trim($buyerLabel) : null,
                        'sold_or_handed_over_at' => BoothSupport::formatUtc($soldAt),
                        'claim_deadline_at' => BoothSupport::formatUtc($deadline),
                        'lines' => $lines,
                    ];
                }
            }

            if ($sourceTrack === null || $sourceTrack === 'track2') {
                $sales = BoothSale::with('lines')
                    ->where('chapter_id', $chapterId)
                    ->when($filters['booth_id'] !== null, fn ($query) => $query->where('booth_id', $filters['booth_id']))
                    ->whereNotNull('inventory_posting_id')
                    ->orderByDesc('original_sold_at')
                    ->orderByDesc('id')
                    ->get();

                $booths = Booth::where('chapter_id', $chapterId)
                    ->whereIn('id', $sales->pluck('booth_id')->unique())
                    ->get()->keyBy('id');
                foreach ($sales as $sale) {
                    $booth = $booths->get($sale->booth_id);
                    if ($booth === null || ! $authority->canReadBooth($booth, 'adjs.read')) {
                        continue;
                    }
                    $buyerId = $sale->payment_json['buyer_id'] ?? null;
                    if ($filters['buyer_id'] !== null && $filters['buyer_id'] !== $buyerId) {
                        continue;
                    }
                    if (($sale->payment_json['verified'] ?? false) !== true) {
                        continue;
                    }
                    if ($sale->entry_mode === 'manual_outage' && $sale->manual_or_book_id === null) {
                        continue;
                    }
                    $maxVer = max($maxVer, (int) $sale->version);
                    $soldAt = $sale->original_sold_at instanceof CarbonImmutable
                        ? $sale->original_sold_at->utc()
                        : CarbonImmutable::parse((string) $sale->original_sold_at)->utc();
                    $deadline = $soldAt->addDays($windowDays);
                    if ($now->gt($deadline)) {
                        continue;
                    }

                    $lines = [];
                    foreach ($sale->lines as $sl) {
                        $variant = $variants->get($sl->variant_id);
                        $scale = (int) ($sl->quantity_scale ?? $variant?->quantity_scale ?? 0);
                        $origQty = BcMath::format((string) $sl->quantity, $scale);
                        $prior = $claimedByKey["{$sale->id}:{$sl->id}"] ?? '0';
                        $rem = BcMath::sub($origQty, $prior, $scale);
                        if (! BcMath::isPositive($rem)) {
                            continue;
                        }
                        $lines[] = $this->formatCandidateLine($sl->id, $sl->variant_id, $variant, $scale, $origQty, $rem);
                    }

                    if ($lines === []) {
                        continue;
                    }

                    $payerName = $sale->payment_json['payer_name'] ?? null;
                    $candidates[] = [
                        'source_track' => 'track2',
                        'booth_id' => $sale->booth_id,
                        'booth_sale_id' => $sale->id,
                        'receipt_reference' => (string) $sale->receipt_reference,
                        'customer_dr_reference' => null,
                        'buyer_id' => $buyerId,
                        'buyer_label' => is_string($payerName) && trim($payerName) !== '' ? trim($payerName) : null,
                        'sold_or_handed_over_at' => BoothSupport::formatUtc($soldAt),
                        'claim_deadline_at' => BoothSupport::formatUtc($deadline),
                        'lines' => $lines,
                    ];
                }
            }

            if ($search !== null) {
                $candidates = array_values(array_filter($candidates, function (array $cand) use ($search): bool {
                    $hay = strtolower(implode(' ', array_filter([
                        $cand['receipt_reference'] ?? '',
                        $cand['customer_dr_reference'] ?? '',
                        $cand['buyer_label'] ?? '',
                        ...array_column($cand['lines'], 'variant_code'),
                        ...array_column($cand['lines'], 'variant_label'),
                    ])));

                    return str_contains($hay, $search);
                }));
            }

            usort($candidates, static fn (array $a, array $b): int => strcmp($b['sold_or_handed_over_at'], $a['sold_or_handed_over_at'])
                ?: strcmp($a['customer_dr_id'] ?? $a['booth_sale_id'], $b['customer_dr_id'] ?? $b['booth_sale_id']));

            return SnapshotPage::response(
                $request,
                $chapterId,
                'adjs.claim_source_candidates',
                $filters,
                $limit,
                $selectors['cursor'] ?? null,
                $candidates,
                $maxVer,
                snapshotContext: ['return_window_days' => $windowDays],
                filterMismatchIsStale: true,
            )->header('Cache-Control', 'no-store');
        });
    }

    public function inspect(Request $request, string $chapterId, string $adjId): JsonResponse
    {
        $actionKey = BoothSupport::requireActionKey($request);
        $actor = $request->user();
        $adjUuid = OpeningDraftInput::requireUuid($adjId, 'ADJ identifier');
        $raw = $request->all();
        BoothSupport::rejectUnexpectedFields($raw, ['expected_version', 'lines', 'evidence']);
        $expectedVersion = $this->requireExpectedVersion($raw['expected_version'] ?? null);

        if (! is_array($raw['lines'] ?? null) || ! array_is_list($raw['lines']) || $raw['lines'] === []) {
            throw BoothSupport::validationError('/lines', 'required', 'lines must be a non-empty array.');
        }
        if (! is_array($raw['evidence'] ?? null)) {
            throw BoothSupport::validationError('/evidence', 'required', 'evidence is required.');
        }
        BoothSupport::rejectUnexpectedFields($raw['evidence'], ['snapshot', 'bytes'], '/evidence');
        if (! is_array($raw['evidence']['snapshot'] ?? null)) {
            throw BoothSupport::validationError('/evidence/snapshot', 'required', 'snapshot is required.');
        }
        $evidenceBytes = BoothSupport::validateEvidenceBytes($raw['evidence']['bytes'] ?? null, '/evidence/bytes');

        $fingerprint = CanonicalJson::sha256(['op' => 'recordAdjInspection', 'adj_id' => $adjUuid, 'body' => $raw]);
        $scope = BoothSupport::actionScope($chapterId, $actor->id, 'recordAdjInspection', $actionKey);

        return DB::transaction(function () use ($scope, $fingerprint, $chapterId, $adjUuid, $actor, $expectedVersion, $raw, $evidenceBytes): JsonResponse {
            $authority = ChapterAuthority::forChapter($actor, $chapterId);
            $authority->requireAction('adjs.inspect');
            $authority->lockPoliciesFor(['adjs.inspect']);

            [$adj] = $this->lockBoothThenAdj($authority, $adjUuid, 'adjs.inspect');
            $policyRules = $this->effectiveOperationalPolicyRules($chapterId);
            if ($existing = ActionReceipt::where($scope)->sharedLock()->first()) {
                return BoothSupport::replay($existing, $fingerprint);
            }

            if (! in_array($adj->adj_kind, AdjSupport::CLAIM_KINDS, true)) {
                throw BoothSupport::conflict('invalid_transition', 'Inspection only applies to customer claim ADJs.');
            }
            if ((int) $adj->version !== $expectedVersion) {
                throw BoothSupport::conflict('version_conflict', 'ADJ version mismatch.');
            }
            if ($adj->status !== 'pending_inspection') {
                throw BoothSupport::conflict('invalid_transition', 'ADJ must be in pending_inspection status.');
            }

            $claimedByLine = [];
            foreach ($adj->lines_json ?? [] as $al) {
                $claimedByLine[(string) $al['source_line_id']] = (string) $al['claimed_quantity'];
            }
            $lineMeta = $this->resolveClaimLineMetadata($chapterId, $adj->source_json ?? []);
            $variants = CatalogueVariant::where('chapter_id', $chapterId)
                ->whereIn('id', array_values(array_unique(array_column($lineMeta, 'variant_id'))))
                ->get()
                ->keyBy('id');

            $seenLines = [];
            $parsedLines = [];
            foreach ($raw['lines'] as $idx => $iLine) {
                if (! is_array($iLine)) {
                    throw BoothSupport::validationError("/lines/{$idx}", 'invalid_type', 'Inspection line must be an object.');
                }
                BoothSupport::rejectUnexpectedFields($iLine, [
                    'source_line_id',
                    'resalable_quantity',
                    'unsalable_nondefective_quantity',
                    'defective_quantity',
                ], "/lines/{$idx}");

                $srcId = BoothSupport::requireUuid($iLine['source_line_id'] ?? null, "/lines/{$idx}/source_line_id", 'source_line_id');
                if (isset($seenLines[$srcId]) || ! isset($claimedByLine[$srcId])) {
                    throw BoothSupport::validationError("/lines/{$idx}/source_line_id", 'invalid_format', 'source_line_id must match a unique claimed line.');
                }
                $seenLines[$srcId] = true;

                $vid = $lineMeta[$srcId]['variant_id'] ?? null;
                $scale = (int) ($variants->get($vid)?->quantity_scale ?? 0);
                $resalable = BoothSupport::parseStockQuantity($iLine['resalable_quantity'] ?? null, $scale, "/lines/{$idx}/resalable_quantity");
                $unsalable = BoothSupport::parseStockQuantity($iLine['unsalable_nondefective_quantity'] ?? null, $scale, "/lines/{$idx}/unsalable_nondefective_quantity");
                $defective = BoothSupport::parseStockQuantity($iLine['defective_quantity'] ?? null, $scale, "/lines/{$idx}/defective_quantity");

                $sum = BcMath::add(BcMath::add($resalable, $unsalable, $scale), $defective, $scale);
                $claimed = BcMath::format($claimedByLine[$srcId], $scale);
                if (BcMath::comp($sum, $claimed, $scale) !== 0) {
                    throw BoothSupport::validationError("/lines/{$idx}", 'invalid_sum', 'Inspection split quantities must sum exactly to claimed_quantity.');
                }

                $parsedLines[] = [
                    'source_line_id' => $srcId,
                    'resalable_quantity' => $resalable,
                    'unsalable_nondefective_quantity' => $unsalable,
                    'defective_quantity' => $defective,
                ];
            }

            if (count($seenLines) !== count($claimedByLine)) {
                throw BoothSupport::validationError('/lines', 'required', 'Inspection must cover every claimed line.');
            }

            $material = [
                'adj_id' => $adj->id,
                'material_version' => (int) $adj->material_version,
                'lines' => $parsedLines,
            ];
            $expectedSnapshot = [
                'target' => ['purpose' => 'adj_inspection_evidence', 'record_id' => $adj->id],
                'material_version' => (int) $adj->material_version,
                'sha256' => CanonicalJson::sha256($material),
            ];
            if (CanonicalJson::encode($raw['evidence']['snapshot']) !== CanonicalJson::encode($expectedSnapshot)) {
                throw BoothSupport::conflict('evidence_mismatch', 'Inspection evidence snapshot does not match current ADJ material.');
            }
            if (Adj::where('id', '!=', $adj->id)->where('inspection_evidence_version_id', $evidenceBytes['version_id'])->lockForUpdate()->exists()) {
                throw BoothSupport::conflict('evidence_mismatch', 'Evidence version already used for another ADJ inspection.');
            }

            $now = now('UTC');
            $this->evidence->recordMatch(
                $chapterId,
                $actor->id,
                $expectedSnapshot,
                $evidenceBytes,
                null,
                $actor->id,
                BoothSupport::formatUtc($now),
                null,
            );

            $adj->inspection_json = [
                'actor' => [
                    'user_id' => $actor->id,
                    'display_name' => $actor->name ?? 'Officer',
                ],
                'material_version' => (int) $adj->material_version,
                'recorded_at' => BoothSupport::formatUtc($now),
                'lines' => $parsedLines,
                'evidence' => [
                    'snapshot' => $expectedSnapshot,
                    'bytes' => $evidenceBytes,
                ],
            ];
            $adj->inspection_evidence_version_id = $evidenceBytes['version_id'];
            $adj->status = 'pending_approval';
            $adj->version += 1;
            $adj->save();

            AdjSupport::recordHistory($adj, 'recordAdjInspection', $actor->id, $now, null, $this->historyRead, $authority, $policyRules);
            $serialized = AdjSupport::serializeAdj($adj, $this->historyRead, $authority, $policyRules);
            BoothSupport::storeReceipt($scope, $fingerprint, 'adj', $adj->id, (int) $adj->version, (int) $adj->material_version, $serialized, 200, $now, (string) Str::uuid());
            $this->outbox->recordIntent('stage4.adj.changed.v1', $chapterId, $adj->id, (int) $adj->version, (int) $adj->material_version, committedAt: $now);

            return BoothSupport::createdOrOk($serialized, 200);
        });
    }

    private function createClaimAdj(string $actionKey, $actor, string $chapterId, string $adjKind, array $raw): JsonResponse
    {
        BoothSupport::rejectUnexpectedFields($raw, ['adj_kind', 'source', 'reason', 'lines', 'claim_evidence']);
        $reason = $this->requireReason($raw['reason'] ?? null, '/reason');
        $srcSpec = $this->validateClaimSourceInput($raw['source'] ?? null);
        $claimEvidenceBytes = BoothSupport::validateEvidenceBytes($raw['claim_evidence'] ?? null, '/claim_evidence');

        $fingerprint = CanonicalJson::sha256(['op' => 'createAdj', 'body' => $raw]);
        $scope = BoothSupport::actionScope($chapterId, $actor->id, 'createAdj', $actionKey);

        return DB::transaction(function () use ($scope, $fingerprint, $chapterId, $actor, $adjKind, $srcSpec, $reason, $raw, $claimEvidenceBytes): JsonResponse {
            $authority = ChapterAuthority::forChapter($actor, $chapterId);
            $authority->requireAction('adjs.manage');
            $authority->lockPoliciesFor(['adjs.manage']);

            $claimSource = $this->lockClaimSource($chapterId, $srcSpec);
            if ($existing = ActionReceipt::where($scope)->sharedLock()->first()) {
                return BoothSupport::replay($existing, $fingerprint);
            }

            $policyRules = BoothSupport::requireAdjOperationalPolicy($chapterId);
            $now = now('UTC');
            $parsedLines = $this->validateClaimLinesInput($chapterId, $claimSource, $raw['lines'] ?? null);
            $this->enforceClaimWindowAndCaps($chapterId, $claimSource, $parsedLines, $policyRules, $now);

            $targetRecordId = $srcSpec['source_track'] === 'track1' ? $srcSpec['official_receipt_id'] : $srcSpec['booth_sale_id'];
            $verifiedEvidence = $this->evidence->verifyCurrentBytes(
                $chapterId,
                $claimEvidenceBytes,
                'adj_claim_evidence',
                fn (EvidenceRecord $r): bool => $r->record_id === $targetRecordId,
            );

            $adj = Adj::create([
                'id' => (string) Str::uuid(),
                'chapter_id' => $chapterId,
                'booth_id' => $srcSpec['source_track'] === 'track2' ? $srcSpec['booth_id'] : null,
                'booth_closing_count_id' => null,
                'source_track' => $srcSpec['source_track'],
                'source_record_id' => $claimSource['source_record_id'],
                'adj_kind' => $adjKind,
                'reference_number' => null,
                'status' => 'draft',
                'version' => 1,
                'material_version' => 1,
                'prepared_by' => $actor->id,
                'affected_custodian_user_ids_json' => [],
                'source_json' => $srcSpec,
                'claim_evidence_json' => $verifiedEvidence,
                'claim_evidence_version_id' => $verifiedEvidence['version_id'],
                'lines_json' => $parsedLines,
                'reason' => $reason,
                'latest_reason' => null,
                'recount_json' => null,
                'inspection_json' => null,
                'movement_ids_json' => [],
                'followups_json' => [
                    'replacement_pending' => false,
                    'quarantine_pending' => false,
                    'financial_pending' => false,
                    'supplier_pending' => false,
                ],
                'quarantine_dispositions_json' => [],
            ]);

            AdjSupport::recordHistory($adj, 'createAdj', $actor->id, $now, null, $this->historyRead, $authority, $policyRules);
            $serialized = AdjSupport::serializeAdj($adj, $this->historyRead, $authority, $policyRules);
            BoothSupport::storeReceipt($scope, $fingerprint, 'adj', $adj->id, 1, 1, $serialized, 201, $now, (string) Str::uuid());
            $this->outbox->recordIntent('stage4.adj.changed.v1', $chapterId, $adj->id, 1, 1, committedAt: $now);

            return BoothSupport::createdOrOk($serialized, 201);
        });
    }

    private function replaceClaimAdj(string $actionKey, $actor, string $chapterId, string $adjUuid, string $adjKind, array $raw): JsonResponse
    {
        BoothSupport::rejectUnexpectedFields($raw, ['expected_version', 'adj_kind', 'source', 'reason', 'lines', 'claim_evidence']);
        $expectedVersion = $this->requireExpectedVersion($raw['expected_version'] ?? null);
        $reason = $this->requireReason($raw['reason'] ?? null, '/reason');
        $srcSpec = $this->validateClaimSourceInput($raw['source'] ?? null);
        $claimEvidenceBytes = BoothSupport::validateEvidenceBytes($raw['claim_evidence'] ?? null, '/claim_evidence');

        $fingerprint = CanonicalJson::sha256(['op' => 'replaceAdj', 'adj_id' => $adjUuid, 'body' => $raw]);
        $scope = BoothSupport::actionScope($chapterId, $actor->id, 'replaceAdj', $actionKey);

        return DB::transaction(function () use ($scope, $fingerprint, $chapterId, $adjUuid, $actor, $expectedVersion, $adjKind, $srcSpec, $reason, $raw, $claimEvidenceBytes): JsonResponse {
            $authority = ChapterAuthority::forChapter($actor, $chapterId);
            $authority->requireAction('adjs.manage');
            $authority->lockPoliciesFor(['adjs.manage']);

            [$adj, , $claimSource] = $this->lockClaimSourceAndAdj($authority, $adjUuid, 'adjs.manage');
            if ($existing = ActionReceipt::where($scope)->sharedLock()->first()) {
                return BoothSupport::replay($existing, $fingerprint);
            }

            $policyRules = BoothSupport::requireAdjOperationalPolicy($chapterId);
            if ((int) $adj->version !== $expectedVersion) {
                throw BoothSupport::conflict('version_conflict', 'ADJ version mismatch.');
            }
            if (! in_array($adj->status, ['draft', 'returned_for_revision'], true)) {
                throw BoothSupport::conflict('invalid_transition', 'Only draft or returned ADJs may be replaced.');
            }
            if ($adj->adj_kind !== $adjKind || ($adj->source_json['source_track'] ?? null) !== $srcSpec['source_track']) {
                throw BoothSupport::conflict('invalid_transition', 'ADJ kind and source track cannot change on replace.');
            }

            if ($adj->source_record_id !== ($srcSpec['customer_dr_id'] ?? $srcSpec['booth_sale_id'])
                || $adj->booth_id !== ($srcSpec['booth_id'] ?? null)) {
                throw BoothSupport::conflict('invalid_transition', 'ADJ claim source record cannot change on replace.');
            }
            if ($srcSpec['source_track'] === 'track1') {
                if ($srcSpec['signed_customer_dr_evidence_id'] !== $adj->source_json['signed_customer_dr_evidence_id']) {
                    throw BoothSupport::conflict('evidence_missing', 'Customer DR lacks matching signed acknowledgment evidence.');
                }
                if ($srcSpec['official_receipt_id'] !== $adj->source_json['official_receipt_id']) {
                    $this->requireVerifiedClaimReceipt($chapterId, $srcSpec['official_receipt_id'], $claimSource['so_id']);
                }
            }

            $now = now('UTC');
            $parsedLines = $this->validateClaimLinesInput($chapterId, $claimSource, $raw['lines'] ?? null);
            $this->enforceClaimWindowAndCaps($chapterId, $claimSource, $parsedLines, $policyRules, $now, excludeAdjId: $adj->id);

            $targetRecordId = $srcSpec['source_track'] === 'track1' ? $srcSpec['official_receipt_id'] : $srcSpec['booth_sale_id'];
            $verifiedEvidence = $this->evidence->verifyCurrentBytes(
                $chapterId,
                $claimEvidenceBytes,
                'adj_claim_evidence',
                fn (EvidenceRecord $r): bool => $r->record_id === $targetRecordId,
            );

            $adj->source_json = $srcSpec;
            $adj->claim_evidence_json = $verifiedEvidence;
            $adj->claim_evidence_version_id = $verifiedEvidence['version_id'];
            $adj->lines_json = $parsedLines;
            $adj->reason = $reason;
            $adj->inspection_json = null;
            $adj->inspection_evidence_version_id = null;
            $adj->replacement_entitlement_json = null;
            $adj->refundable_php = null;
            $adj->buyer_balance_due_php = null;
            $adj->version += 1;
            $adj->material_version += 1;
            $adj->save();

            AdjSupport::recordHistory($adj, 'replaceAdj', $actor->id, $now, $reason, $this->historyRead, $authority, $policyRules);
            $serialized = AdjSupport::serializeAdj($adj, $this->historyRead, $authority, $policyRules);
            BoothSupport::storeReceipt($scope, $fingerprint, 'adj', $adj->id, (int) $adj->version, (int) $adj->material_version, $serialized, 200, $now, (string) Str::uuid());
            $this->outbox->recordIntent('stage4.adj.changed.v1', $chapterId, $adj->id, (int) $adj->version, (int) $adj->material_version, committedAt: $now);

            return BoothSupport::createdOrOk($serialized, 200);
        });
    }

    private function createStockroomVarianceAdj(string $actionKey, $actor, string $chapterId, array $raw): JsonResponse
    {
        BoothSupport::rejectUnexpectedFields($raw, ['adj_kind', 'source', 'reason', 'lines']);
        $reason = $this->requireReason($raw['reason'] ?? null, '/reason');
        $srcSpec = $this->validateStockroomSource($raw['source'] ?? null);

        $fingerprint = CanonicalJson::sha256(['op' => 'createAdj', 'body' => $raw]);
        $scope = BoothSupport::actionScope($chapterId, $actor->id, 'createAdj', $actionKey);

        return DB::transaction(function () use ($scope, $fingerprint, $chapterId, $actor, $srcSpec, $reason, $raw): JsonResponse {
            $authority = ChapterAuthority::forChapter($actor, $chapterId);
            $authority->requireAction('adjs.manage');
            $authority->lockPoliciesFor(['adjs.manage']);

            if ($srcSpec['opening_ipc_id'] !== null) {
                $ipc = OpeningCount::where('chapter_id', $chapterId)
                    ->whereKey($srcSpec['opening_ipc_id'])
                    ->sharedLock()
                    ->first();
                if (! $ipc || ! in_array(strtolower((string) $ipc->status), ['authorized', 'posted'], true)) {
                    throw BoothSupport::conflict('invalid_transition', 'later_found_after_opening_ipc requires a locked/posted OpeningCount.');
                }
            }
            if ($existing = ActionReceipt::where($scope)->sharedLock()->first()) {
                return BoothSupport::replay($existing, $fingerprint);
            }

            $lines = $this->validateStockroomLines($chapterId, $raw['lines'] ?? null);
            $now = now('UTC');
            $policy = $this->effectiveOperationalPolicyRules($chapterId);
            $adj = Adj::create([
                'id' => (string) Str::uuid(),
                'chapter_id' => $chapterId,
                'booth_id' => null,
                'booth_closing_count_id' => null,
                'source_track' => 'stockroom_variance',
                'source_record_id' => $srcSpec['opening_ipc_id'] ?? $srcSpec['count_record_id'],
                'adj_kind' => 'stockroom_count_variance',
                'reference_number' => null,
                'status' => 'draft',
                'version' => 1,
                'material_version' => 1,
                'prepared_by' => $actor->id,
                'affected_custodian_user_ids_json' => [],
                'source_json' => $srcSpec,
                'lines_json' => $lines,
                'reason' => $reason,
                'latest_reason' => null,
                'recount_json' => null,
                'movement_ids_json' => [],
                'followups_json' => [
                    'replacement_pending' => false,
                    'quarantine_pending' => false,
                    'financial_pending' => false,
                    'supplier_pending' => false,
                ],
                'quarantine_dispositions_json' => [],
            ]);

            AdjSupport::recordHistory($adj, 'createAdj', $actor->id, $now, null, $this->historyRead, $authority, $policy);
            $serialized = AdjSupport::serializeAdj($adj, $this->historyRead, $authority, $policy);
            BoothSupport::storeReceipt($scope, $fingerprint, 'adj', $adj->id, 1, 1, $serialized, 201, $now, (string) Str::uuid());
            $this->outbox->recordIntent('stage4.adj.changed.v1', $chapterId, $adj->id, 1, 1, committedAt: $now);

            return BoothSupport::createdOrOk($serialized, 201);
        });
    }

    private function replaceStockroomVarianceAdj(string $actionKey, $actor, string $chapterId, string $adjUuid, array $raw): JsonResponse
    {
        BoothSupport::rejectUnexpectedFields($raw, ['expected_version', 'adj_kind', 'source', 'reason', 'lines']);
        $expectedVersion = $this->requireExpectedVersion($raw['expected_version'] ?? null);
        $reason = $this->requireReason($raw['reason'] ?? null, '/reason');
        $srcSpec = $this->validateStockroomSource($raw['source'] ?? null);

        $fingerprint = CanonicalJson::sha256(['op' => 'replaceAdj', 'adj_id' => $adjUuid, 'body' => $raw]);
        $scope = BoothSupport::actionScope($chapterId, $actor->id, 'replaceAdj', $actionKey);

        return DB::transaction(function () use ($scope, $fingerprint, $chapterId, $adjUuid, $actor, $expectedVersion, $srcSpec, $reason, $raw): JsonResponse {
            $authority = ChapterAuthority::forChapter($actor, $chapterId);
            $authority->requireAction('adjs.manage');
            $authority->lockPoliciesFor(['adjs.manage']);

            if ($srcSpec['opening_ipc_id'] !== null) {
                $ipc = OpeningCount::where('chapter_id', $chapterId)->whereKey($srcSpec['opening_ipc_id'])->sharedLock()->first();
                if (! $ipc || ! in_array(strtolower((string) $ipc->status), ['authorized', 'posted'], true)) {
                    throw BoothSupport::conflict('invalid_transition', 'later_found_after_opening_ipc requires a locked/posted OpeningCount.');
                }
            }
            [$adj] = $this->lockBoothThenAdj($authority, $adjUuid, 'adjs.manage');
            $policy = $this->effectiveOperationalPolicyRules($chapterId);
            if ($existing = ActionReceipt::where($scope)->sharedLock()->first()) {
                return BoothSupport::replay($existing, $fingerprint);
            }
            if ((int) $adj->version !== $expectedVersion) {
                throw BoothSupport::conflict('version_conflict', 'ADJ version mismatch.');
            }
            if (! in_array($adj->status, ['draft', 'returned_for_revision'], true)) {
                throw BoothSupport::conflict('invalid_transition', 'Only draft or returned ADJs may be replaced.');
            }
            if ($adj->adj_kind !== 'stockroom_count_variance') {
                throw BoothSupport::conflict('invalid_transition', 'ADJ kind cannot change on replace.');
            }

            $lines = $this->validateStockroomLines($chapterId, $raw['lines'] ?? null);
            $now = now('UTC');
            $adj->source_json = $srcSpec;
            $adj->source_record_id = $srcSpec['opening_ipc_id'] ?? $srcSpec['count_record_id'];
            $adj->lines_json = $lines;
            $adj->reason = $reason;
            $adj->recount_json = null;
            $adj->recount_evidence_version_id = null;
            $adj->version += 1;
            $adj->material_version += 1;
            $adj->save();

            AdjSupport::recordHistory($adj, 'replaceAdj', $actor->id, $now, $reason, $this->historyRead, $authority, $policy);
            $serialized = AdjSupport::serializeAdj($adj, $this->historyRead, $authority, $policy);
            BoothSupport::storeReceipt($scope, $fingerprint, 'adj', $adj->id, (int) $adj->version, (int) $adj->material_version, $serialized, 200, $now, (string) Str::uuid());
            $this->outbox->recordIntent('stage4.adj.changed.v1', $chapterId, $adj->id, (int) $adj->version, (int) $adj->material_version, committedAt: $now);

            return BoothSupport::createdOrOk($serialized, 200);
        });
    }

    /** @return array<string, mixed> */
    private function validateClaimSourceInput(mixed $source): array
    {
        if (! is_array($source)) {
            throw BoothSupport::validationError('/source', 'required', 'source is required.');
        }
        $track = $source['source_track'] ?? null;
        if ($track === 'track1') {
            BoothSupport::rejectUnexpectedFields($source, ['source_track', 'official_receipt_id', 'customer_dr_id', 'signed_customer_dr_evidence_id'], '/source');

            return [
                'source_track' => 'track1',
                'official_receipt_id' => BoothSupport::requireUuid($source['official_receipt_id'] ?? null, '/source/official_receipt_id', 'official_receipt_id'),
                'customer_dr_id' => BoothSupport::requireUuid($source['customer_dr_id'] ?? null, '/source/customer_dr_id', 'customer_dr_id'),
                'signed_customer_dr_evidence_id' => BoothSupport::requireUuid($source['signed_customer_dr_evidence_id'] ?? null, '/source/signed_customer_dr_evidence_id', 'signed_customer_dr_evidence_id'),
            ];
        }
        if ($track === 'track2') {
            BoothSupport::rejectUnexpectedFields($source, ['source_track', 'booth_id', 'booth_sale_id'], '/source');

            return [
                'source_track' => 'track2',
                'booth_id' => BoothSupport::requireUuid($source['booth_id'] ?? null, '/source/booth_id', 'booth_id'),
                'booth_sale_id' => BoothSupport::requireUuid($source['booth_sale_id'] ?? null, '/source/booth_sale_id', 'booth_sale_id'),
            ];
        }

        throw BoothSupport::validationError('/source/source_track', 'invalid_format', 'source_track must be track1 or track2.');
    }

    /** @return array{source_track: string, source_record_id: string, so_id?: string, sold_at: CarbonImmutable, lines: array<string, array{variant_id: string, original_actual_quantity: string, unit_value_php: string, legacy_source_line_id?: string}>} */
    private function lockClaimSource(string $chapterId, array $srcSpec): array
    {
        if ($srcSpec['source_track'] === 'track1') {
            $dr = CustomerRelease::where('chapter_id', $chapterId)
                ->whereKey($srcSpec['customer_dr_id'])
                ->lockForUpdate()
                ->first();
            if (! $dr) {
                throw BoothSupport::conflict('invalid_transition', 'Customer DR not found in chapter.');
            }
            if ($dr->status !== 'posted' || $dr->posted_at === null) {
                throw BoothSupport::conflict('invalid_transition', 'Customer DR must be posted before filing a claim.');
            }
            if ($dr->signedAcknowledgmentEvidenceId() !== $srcSpec['signed_customer_dr_evidence_id']) {
                throw BoothSupport::conflict('evidence_missing', 'Customer DR lacks matching signed acknowledgment evidence.');
            }
            $this->requireVerifiedClaimReceipt($chapterId, $srcSpec['official_receipt_id'], $dr->so_id);

            $unitPriceBySoLine = [];
            foreach ($dr->material_json['lines'] ?? [] as $ml) {
                $unitPriceBySoLine[(string) $ml['so_line_id']] = number_format((float) ($ml['effective_unit_price_php'] ?? '0.00'), 2, '.', '');
            }
            $lines = [];
            $movements = CustomerReleaseMovement::where('chapter_id', $chapterId)
                ->where('release_id', $dr->id)
                ->orderBy('id')
                ->sharedLock()
                ->get();
            foreach ($movements as $m) {
                $price = $unitPriceBySoLine[$m->so_line_id] ?? '0.00';
                $entry = [
                    'variant_id' => $m->variant_id,
                    'original_actual_quantity' => BcMath::str((string) $m->quantity),
                    'unit_value_php' => $price,
                    'legacy_source_line_id' => $m->so_line_id,
                ];
                $lines[$m->id] = $entry;
            }
            if ($lines === []) {
                foreach ($dr->material_json['lines'] ?? [] as $ml) {
                    $lines[(string) $ml['so_line_id']] = [
                        'variant_id' => (string) $ml['variant_id'],
                        'original_actual_quantity' => BcMath::str((string) $ml['release_quantity']),
                        'unit_value_php' => number_format((float) ($ml['effective_unit_price_php'] ?? '0.00'), 2, '.', ''),
                    ];
                }
            }

            $soldAt = $dr->posted_at instanceof CarbonImmutable
                ? $dr->posted_at->utc()
                : CarbonImmutable::parse((string) $dr->posted_at)->utc();

            return [
                'source_track' => 'track1',
                'source_record_id' => $dr->id,
                'so_id' => $dr->so_id,
                'sold_at' => $soldAt,
                'lines' => $lines,
            ];
        }

        BoothSupport::findBooth($chapterId, $srcSpec['booth_id'], forUpdate: false);
        $sale = BoothSale::with('lines')
            ->where('chapter_id', $chapterId)
            ->where('booth_id', $srcSpec['booth_id'])
            ->whereKey($srcSpec['booth_sale_id'])
            ->lockForUpdate()
            ->first();
        if (! $sale || $sale->inventory_posting_id === null || ($sale->payment_json['verified'] ?? false) !== true) {
            throw BoothSupport::conflict('invalid_transition', 'Verified booth sale not found.');
        }
        if ($sale->entry_mode === 'manual_outage' && $sale->manual_or_book_id === null) {
            throw BoothSupport::conflict('invalid_transition', 'Manual outage sale lacks approved manual OR book.');
        }

        $lines = [];
        foreach ($sale->lines as $sl) {
            $lines[$sl->id] = [
                'variant_id' => $sl->variant_id,
                'original_actual_quantity' => BcMath::str((string) $sl->quantity),
                'unit_value_php' => number_format((float) $sl->unit_price_php, 2, '.', ''),
            ];
        }
        $soldAt = $sale->original_sold_at instanceof CarbonImmutable
            ? $sale->original_sold_at->utc()
            : CarbonImmutable::parse((string) $sale->original_sold_at)->utc();

        return [
            'source_track' => 'track2',
            'source_record_id' => $sale->id,
            'sold_at' => $soldAt,
            'lines' => $lines,
        ];
    }

    private function requireVerifiedClaimReceipt(string $chapterId, string $receiptId, string $soId): void
    {
        $or = Payment::where('chapter_id', $chapterId)
            ->whereKey($receiptId)
            ->sharedLock()
            ->first();
        if (! $or || $or->status !== 'verified' || $or->or_reference === null || $or->so_id !== $soId) {
            throw BoothSupport::conflict('invalid_transition', 'Official receipt must be verified and belong to the same Sales Order as the Customer DR.');
        }
    }

    /** @return array{0: Adj, 1: ?Booth, 2: ?array<string, mixed>} */
    private function lockClaimSourceAndAdj(ChapterAuthority $authority, string $adjId, string $action): array
    {
        $chapterId = $authority->chapter->id;
        $adjRef = Adj::where('chapter_id', $chapterId)->whereKey($adjId)->first(['id', 'adj_kind', 'booth_id', 'source_json']);
        if (! $adjRef) {
            throw new ContractException(404, 'resource_not_found', 'ADJ not found.');
        }

        $claimSource = null;
        if (in_array($adjRef->adj_kind, AdjSupport::CLAIM_KINDS, true) && is_array($adjRef->source_json)) {
            $claimSource = $this->lockClaimSource($chapterId, $adjRef->source_json);
        }

        [$adj, $booth] = $this->lockBoothThenAdj($authority, $adjId, $action);

        return [$adj, $booth, $claimSource];
    }

    /** @return list<array{source_line_id: string, claimed_quantity: string}> */
    private function validateClaimLinesInput(string $chapterId, array $claimSource, mixed $rawLines): array
    {
        if (! is_array($rawLines) || ! array_is_list($rawLines) || $rawLines === []) {
            throw BoothSupport::validationError('/lines', 'required', 'lines must be a non-empty array.');
        }

        $variantIds = array_values(array_unique(array_column($claimSource['lines'], 'variant_id')));
        $variants = CatalogueVariant::where('chapter_id', $chapterId)->whereIn('id', $variantIds)->get()->keyBy('id');

        $seen = [];
        $out = [];
        foreach ($rawLines as $idx => $lineIn) {
            if (! is_array($lineIn)) {
                throw BoothSupport::validationError("/lines/{$idx}", 'invalid_type', 'Claim line must be an object.');
            }
            BoothSupport::rejectUnexpectedFields($lineIn, ['source_line_id', 'claimed_quantity'], "/lines/{$idx}");
            $srcLineId = BoothSupport::requireUuid($lineIn['source_line_id'] ?? null, "/lines/{$idx}/source_line_id", 'source_line_id');
            if (isset($seen[$srcLineId])) {
                throw BoothSupport::validationError("/lines/{$idx}/source_line_id", 'duplicate', 'Duplicate source_line_id in claim lines.');
            }
            $srcMeta = $claimSource['lines'][$srcLineId] ?? null;
            if (! $srcMeta) {
                throw BoothSupport::validationError("/lines/{$idx}/source_line_id", 'invalid_format', 'source_line_id does not belong to the referenced source.');
            }
            $seen[$srcLineId] = true;

            $scale = (int) ($variants->get($srcMeta['variant_id'])?->quantity_scale ?? 0);
            $qty = BoothSupport::parseStockQuantity($lineIn['claimed_quantity'] ?? null, $scale, "/lines/{$idx}/claimed_quantity");
            if (! BcMath::isPositive($qty)) {
                throw BoothSupport::validationError("/lines/{$idx}/claimed_quantity", 'invalid_format', 'claimed_quantity must be greater than zero.');
            }

            $out[] = [
                'source_line_id' => $srcLineId,
                'claimed_quantity' => $qty,
            ];
        }

        return $out;
    }

    private function enforceClaimWindowAndCaps(
        string $chapterId,
        array $claimSource,
        array $lines,
        array $policyRules,
        CarbonInterface $now,
        ?string $excludeAdjId = null,
    ): void {
        $windowDays = (int) ($policyRules['return_window_days'] ?? 0);
        $deadline = $claimSource['sold_at']->addDays($windowDays);
        if ($now->gt($deadline)) {
            throw BoothSupport::conflict('return_window_expired', 'Claim exceeds the allowed return window.');
        }

        $activeAdjs = Adj::where('chapter_id', $chapterId)
            ->where('source_track', $claimSource['source_track'])
            ->where('source_record_id', $claimSource['source_record_id'])
            ->whereNotIn('status', ['rejected', 'canceled'])
            ->when($excludeAdjId !== null, fn ($q) => $q->where('id', '!=', $excludeAdjId))
            ->orderBy('id')
            ->lockForUpdate()
            ->get(['id', 'lines_json']);

        $priorByLine = [];
        foreach ($activeAdjs as $other) {
            foreach ($other->lines_json ?? [] as $ol) {
                $lid = (string) ($ol['source_line_id'] ?? '');
                if ($lid !== '') {
                    $priorByLine[$lid] = BcMath::add($priorByLine[$lid] ?? '0', (string) ($ol['claimed_quantity'] ?? '0'));
                }
            }
        }

        foreach ($lines as $line) {
            $lid = (string) $line['source_line_id'];
            $orig = (string) ($claimSource['lines'][$lid]['original_actual_quantity'] ?? '0');
            // Existing claims may predate canonical movement IDs.
            $legacyId = $claimSource['lines'][$lid]['legacy_source_line_id'] ?? '';
            $prior = BcMath::add($priorByLine[$lid] ?? '0', $priorByLine[$legacyId] ?? '0');
            $totalClaimed = BcMath::add($prior, (string) $line['claimed_quantity']);
            if (BcMath::comp($totalClaimed, $orig) > 0) {
                throw BoothSupport::conflict('claim_quantity_exceeds_original', 'Cumulative claimed quantity exceeds original released/sold quantity.');
            }
        }
    }

    /** @return array<string, mixed> */
    private function validateStockroomSource(mixed $source): array
    {
        if (! is_array($source)) {
            throw BoothSupport::validationError('/source', 'required', 'source is required.');
        }
        BoothSupport::rejectUnexpectedFields($source, ['count_kind', 'count_record_id', 'opening_ipc_id'], '/source');
        $countKind = $source['count_kind'] ?? null;
        if (! in_array($countKind, ['routine_count', 'later_found_after_opening_ipc'], true)) {
            throw BoothSupport::validationError('/source/count_kind', 'invalid_format', 'Invalid count_kind.');
        }
        $countRecordId = BoothSupport::requireUuid($source['count_record_id'] ?? null, '/source/count_record_id', 'count_record_id');
        $openingIpcId = $source['opening_ipc_id'] ?? null;
        if ($countKind === 'later_found_after_opening_ipc' || $openingIpcId !== null) {
            $openingIpcId = BoothSupport::requireUuid($openingIpcId, '/source/opening_ipc_id', 'opening_ipc_id');
        }

        return [
            'count_kind' => $countKind,
            'count_record_id' => $countRecordId,
            'opening_ipc_id' => $openingIpcId,
        ];
    }

    /** @return list<array<string, mixed>> */
    private function validateStockroomLines(string $chapterId, mixed $rawLines): array
    {
        if (! is_array($rawLines) || ! array_is_list($rawLines) || $rawLines === []) {
            throw BoothSupport::validationError('/lines', 'required', 'lines must be a non-empty array.');
        }

        $out = [];
        foreach ($rawLines as $idx => $lineIn) {
            if (! is_array($lineIn)) {
                throw BoothSupport::validationError("/lines/{$idx}", 'invalid_type', 'Line must be an object.');
            }
            BoothSupport::rejectUnexpectedFields($lineIn, ['source_line_id', 'variant_id', 'stock_lot_id', 'expected_quantity', 'counted_quantity'], "/lines/{$idx}");
            $srcLineId = BoothSupport::requireUuid($lineIn['source_line_id'] ?? null, "/lines/{$idx}/source_line_id", 'source_line_id');
            $vid = BoothSupport::requireUuid($lineIn['variant_id'] ?? null, "/lines/{$idx}/variant_id", 'variant_id');
            $variant = CatalogueVariant::where('chapter_id', $chapterId)->whereKey($vid)->first();
            if (! $variant) {
                throw BoothSupport::validationError("/lines/{$idx}/variant_id", 'invalid_format', 'Variant not found in chapter.');
            }
            $lotId = $lineIn['stock_lot_id'] ?? null;
            if ($lotId !== null) {
                $lotId = BoothSupport::requireUuid($lotId, "/lines/{$idx}/stock_lot_id", 'stock_lot_id');
                $lotOk = InventoryLot::where('chapter_id', $chapterId)
                    ->whereKey($lotId)
                    ->where('variant_id', $vid)
                    ->where('custody', 'STOCKROOM')
                    ->exists();
                if (! $lotOk) {
                    throw BoothSupport::validationError("/lines/{$idx}/stock_lot_id", 'invalid_format', 'stock_lot_id must be a chapter stockroom lot for the variant.');
                }
            }
            $scale = (int) $variant->quantity_scale;
            $out[] = [
                'source_line_id' => $srcLineId,
                'variant_id' => $vid,
                'stock_lot_id' => $lotId,
                'expected_quantity' => BoothSupport::parseStockQuantity($lineIn['expected_quantity'] ?? null, $scale, "/lines/{$idx}/expected_quantity"),
                'counted_quantity' => BoothSupport::parseStockQuantity($lineIn['counted_quantity'] ?? null, $scale, "/lines/{$idx}/counted_quantity"),
            ];
        }

        return $out;
    }

    /** @return array<string, array{variant_id: string, unit_value_php: string}> */
    private function resolveClaimLineMetadata(string $chapterId, array $source): array
    {
        $out = [];
        if (($source['source_track'] ?? null) === 'track1') {
            $dr = CustomerRelease::where('chapter_id', $chapterId)->whereKey($source['customer_dr_id'] ?? '')->first();
            if (! $dr) {
                return [];
            }
            $priceBySoLine = [];
            foreach ($dr->material_json['lines'] ?? [] as $ml) {
                $priceBySoLine[(string) $ml['so_line_id']] = number_format((float) ($ml['effective_unit_price_php'] ?? '0.00'), 2, '.', '');
            }
            $movements = CustomerReleaseMovement::where('chapter_id', $chapterId)->where('release_id', $dr->id)->get();
            foreach ($movements as $m) {
                $entry = ['variant_id' => $m->variant_id, 'unit_value_php' => $priceBySoLine[$m->so_line_id] ?? '0.00'];
                $out[$m->id] = $entry;
            }
            if ($movements->isNotEmpty()) {
                return $out;
            }
            foreach ($dr->material_json['lines'] ?? [] as $ml) {
                $sid = (string) ($ml['so_line_id'] ?? '');
                if ($sid !== '' && ! isset($out[$sid])) {
                    $out[$sid] = ['variant_id' => (string) $ml['variant_id'], 'unit_value_php' => $priceBySoLine[$sid] ?? '0.00'];
                }
            }

            return $out;
        }

        if (($source['source_track'] ?? null) === 'track2') {
            $saleLines = BoothSaleLine::where('chapter_id', $chapterId)->where('booth_sale_id', $source['booth_sale_id'] ?? '')->get();
            foreach ($saleLines as $sl) {
                $out[$sl->id] = [
                    'variant_id' => $sl->variant_id,
                    'unit_value_php' => number_format((float) $sl->unit_price_php, 2, '.', ''),
                ];
            }
        }

        return $out;
    }

    private function populateClaimEntitlements(Adj $adj): void
    {
        $metaByLine = $this->resolveClaimLineMetadata($adj->chapter_id, $adj->source_json ?? []);
        $entitlement = [];
        $totalRefund = BigDecimal::of('0.00');

        foreach ($adj->lines_json ?? [] as $line) {
            $srcId = (string) $line['source_line_id'];
            $qty = (string) $line['claimed_quantity'];
            $meta = $metaByLine[$srcId] ?? null;
            if (! $meta) {
                continue;
            }
            $unitVal = $meta['unit_value_php'];
            $lineVal = BigDecimal::of($unitVal)->multipliedBy($qty)->toScale(2, RoundingMode::HalfUp);
            $totalRefund = $totalRefund->plus($lineVal);
            $entitlement[] = [
                'source_line_id' => $srcId,
                'variant_id' => $meta['variant_id'],
                'quantity' => $qty,
                'unit_value_php' => $unitVal,
            ];
        }

        if (in_array($adj->adj_kind, ['claim_even_exchange', 'claim_defective_replacement', 'claim_unequal_exchange'], true)) {
            $adj->replacement_entitlement_json = $entitlement;
        }
        if ($adj->adj_kind === 'claim_return_refund') {
            $adj->refundable_php = (string) $totalRefund->toScale(2, RoundingMode::HalfUp);
        }
    }

    /** @return array<string, mixed> */
    private function formatCandidateLine(string $sourceLineId, string $variantId, ?CatalogueVariant $variant, int $scale, string $origQty, string $remQty): array
    {
        return [
            'source_line_id' => $sourceLineId,
            'variant_id' => $variantId,
            'variant_code' => (string) ($variant?->code ?? $variant?->sku ?? $variantId),
            'variant_label' => (string) ($variant?->label ?? $variant?->name ?? $variant?->code ?? $variantId),
            'quantity_scale' => $scale,
            'original_actual_quantity' => $origQty,
            'remaining_claimable_quantity' => $remQty,
        ];
    }

    public function prepareReplacementHandover(Request $request, string $chapterId, string $adjId): JsonResponse
    {
        $actionKey = BoothSupport::requireActionKey($request);
        $actor = $request->user();
        $adjUuid = OpeningDraftInput::requireUuid($adjId, 'ADJ identifier');
        $raw = $request->all();
        BoothSupport::rejectUnexpectedFields($raw, ['expected_version', 'recipient_id', 'lines']);
        $expectedVersion = $this->requireExpectedVersion($raw['expected_version'] ?? null);
        $recipientId = BoothSupport::requireUuid($raw['recipient_id'] ?? null, '/recipient_id', 'recipient_id');
        if (! is_array($raw['lines'] ?? null) || ! array_is_list($raw['lines']) || $raw['lines'] === []) {
            throw BoothSupport::validationError('/lines', 'required', 'lines must be a non-empty array.');
        }

        $fingerprint = CanonicalJson::sha256(['op' => 'prepareAdjReplacementHandover', 'adj_id' => $adjUuid, 'body' => $raw]);
        $scope = BoothSupport::actionScope($chapterId, $actor->id, 'prepareAdjReplacementHandover', $actionKey);

        return DB::transaction(function () use ($scope, $fingerprint, $chapterId, $adjUuid, $actor, $expectedVersion, $recipientId, $raw): JsonResponse {
            $authority = ChapterAuthority::forChapter($actor, $chapterId);
            $authority->requireAction('adjs.handover');
            $authority->lockPoliciesFor(['adjs.handover']);

            [$adj] = $this->lockBoothThenAdj($authority, $adjUuid, 'adjs.handover');
            $finRes = $adj->adj_kind === 'claim_unequal_exchange' || ($adj->buyer_balance_due_php !== null && BcMath::comp((string) $adj->buyer_balance_due_php, '0.00', 2) > 0)
                ? FinancialResolution::where('chapter_id', $chapterId)
                    ->where('adj_id', $adj->id)
                    ->orderByDesc('created_at')
                    ->orderByDesc('id')
                    ->sharedLock()
                    ->first()
                : null;
            if ($existing = ActionReceipt::where($scope)->sharedLock()->first()) {
                return BoothSupport::replay($existing, $fingerprint);
            }

            $policyRules = $this->effectiveOperationalPolicyRules($chapterId);
            if ((int) $adj->version !== $expectedVersion) {
                throw BoothSupport::conflict('version_conflict', 'ADJ version mismatch.');
            }
            if ($adj->status !== 'posted_pending_followup' || ! (bool) ($adj->followups_json['replacement_pending'] ?? false)) {
                throw BoothSupport::conflict('invalid_transition', 'ADJ is not awaiting replacement handover.');
            }
            if (AdjReplacementHandover::where('chapter_id', $chapterId)->where('adj_id', $adj->id)->where('status', 'posted')->lockForUpdate()->exists()) {
                throw BoothSupport::conflict('already_posted', 'Replacement handover has already been posted for this ADJ.');
            }

            $verifiedAdditionalPhp = '0.00';
            $approvedRefundPhp = '0.00';
            if ($adj->adj_kind === 'claim_unequal_exchange' || ($adj->buyer_balance_due_php !== null && BcMath::comp((string) $adj->buyer_balance_due_php, '0.00', 2) > 0)) {
                if ($finRes && $finRes->resolution_mode === 'additional_payment_collection') {
                    if ($finRes->status !== 'executed' || empty($finRes->payment_json)) {
                        throw BoothSupport::conflict('additional_payment_unverified', 'Verified additional payment execution is required before replacement handover.');
                    }
                    $verifiedAdditionalPhp = number_format((float) $finRes->amount_php, 2, '.', '');
                } elseif ($finRes && $finRes->resolution_mode === 'refund_disbursement' && in_array($finRes->status, ['approved_pending_execution', 'executed'], true)) {
                    $approvedRefundPhp = number_format((float) $finRes->amount_php, 2, '.', '');
                } else {
                    throw BoothSupport::conflict('additional_payment_unverified', 'Verified additional payment execution is required before replacement handover.');
                }
            }

            $this->requireReplacementRecipient($adj, $recipientId);
            $now = now('UTC');
            $parsedLines = $this->validateReplacementHandoverLines($chapterId, $adj, $raw['lines'], $verifiedAdditionalPhp, $approvedRefundPhp, $now);

            // Supersede any unposted handover drafts on this ADJ so serializeAdj reflects the active one.
            AdjReplacementHandover::where('chapter_id', $chapterId)
                ->where('adj_id', $adj->id)
                ->where('status', '!=', 'posted')
                ->delete();

            $handoverId = (string) Str::uuid();
            $material = [
                'adj_id' => $adj->id,
                'adj_reference' => (string) $adj->reference_number,
                'recipient_id' => $recipientId,
                'adj_material_version' => (int) $adj->material_version,
                'lines' => $parsedLines,
            ];
            $snapshot = [
                'target' => ['purpose' => 'adj_replacement_acknowledgment', 'record_id' => $handoverId],
                'material_version' => (int) $adj->material_version,
                'sha256' => CanonicalJson::sha256($material),
            ];

            AdjReplacementHandover::create([
                'id' => $handoverId,
                'chapter_id' => $chapterId,
                'adj_id' => $adj->id,
                'status' => 'prepared',
                'material_json' => $material,
                'snapshot_json' => $snapshot,
                'mode' => null,
                'acknowledgment_json' => null,
                'movement_ids_json' => [],
            ]);

            $adj->version += 1;
            $adj->save();

            AdjSupport::recordHistory($adj, 'prepareAdjReplacementHandover', $actor->id, $now, null, $this->historyRead, $authority, $policyRules);
            $serialized = AdjSupport::serializeAdj($adj, $this->historyRead, $authority, $policyRules);
            BoothSupport::storeReceipt($scope, $fingerprint, 'adj', $adj->id, (int) $adj->version, (int) $adj->material_version, $serialized, 200, $now, (string) Str::uuid());
            $this->outbox->recordIntent('stage4.adj.changed.v1', $chapterId, $adj->id, (int) $adj->version, (int) $adj->material_version, committedAt: $now);

            return BoothSupport::createdOrOk($serialized, 200);
        });
    }

    public function matchReplacementAcknowledgment(Request $request, string $chapterId, string $adjId): JsonResponse
    {
        $actionKey = BoothSupport::requireActionKey($request);
        $actor = $request->user();
        $adjUuid = OpeningDraftInput::requireUuid($adjId, 'ADJ identifier');
        $raw = $request->all();
        BoothSupport::rejectUnexpectedFields($raw, ['expected_version', 'mode', 'recipient_id', 'acknowledged_at', 'snapshot', 'bytes', 'handover_id']);
        $expectedVersion = $this->requireExpectedVersion($raw['expected_version'] ?? null);
        $mode = $raw['mode'] ?? null;
        if (! in_array($mode, ['canvas_signature', 'signed_paper_scan'], true)) {
            throw BoothSupport::validationError('/mode', 'invalid_format', 'mode must be canvas_signature or signed_paper_scan.');
        }
        $recipientId = BoothSupport::requireUuid($raw['recipient_id'] ?? null, '/recipient_id', 'recipient_id');
        $acknowledgedAt = BoothSupport::parseUtcInstant($raw['acknowledged_at'] ?? null, '/acknowledged_at');
        $handoverId = BoothSupport::requireUuid($raw['handover_id'] ?? null, '/handover_id', 'handover_id');
        if (! is_array($raw['snapshot'] ?? null)) {
            throw BoothSupport::validationError('/snapshot', 'required', 'snapshot is required.');
        }
        $bytes = BoothSupport::validateEvidenceBytes($raw['bytes'] ?? null, '/bytes');

        $fingerprint = CanonicalJson::sha256(['op' => 'matchAdjReplacementAcknowledgment', 'adj_id' => $adjUuid, 'body' => $raw]);
        $scope = BoothSupport::actionScope($chapterId, $actor->id, 'matchAdjReplacementAcknowledgment', $actionKey);

        return DB::transaction(function () use ($scope, $fingerprint, $chapterId, $adjUuid, $actor, $expectedVersion, $mode, $recipientId, $acknowledgedAt, $handoverId, $bytes, $raw): JsonResponse {
            $authority = ChapterAuthority::forChapter($actor, $chapterId);
            $authority->requireAction('adjs.handover');
            $authority->lockPoliciesFor(['adjs.handover']);

            [$adj] = $this->lockBoothThenAdj($authority, $adjUuid, 'adjs.handover');
            $handover = AdjReplacementHandover::where('chapter_id', $chapterId)
                ->where('adj_id', $adj->id)
                ->whereKey($handoverId)
                ->lockForUpdate()
                ->first();
            if ($existing = ActionReceipt::where($scope)->sharedLock()->first()) {
                return BoothSupport::replay($existing, $fingerprint);
            }

            $policyRules = $this->effectiveOperationalPolicyRules($chapterId);
            if (! $handover) {
                throw new ContractException(404, 'resource_not_found', 'Replacement handover not found.');
            }
            if ((int) $adj->version !== $expectedVersion) {
                throw BoothSupport::conflict('version_conflict', 'ADJ version mismatch.');
            }
            if ($handover->status !== 'prepared') {
                throw BoothSupport::conflict('invalid_transition', 'Replacement handover must be in prepared status.');
            }
            if ($recipientId !== ($handover->material_json['recipient_id'] ?? null)) {
                throw BoothSupport::conflict('evidence_mismatch', 'recipient_id must match prepared replacement handover recipient.');
            }
            if (CanonicalJson::encode($raw['snapshot']) !== CanonicalJson::encode($handover->snapshot_json)) {
                throw BoothSupport::conflict('evidence_mismatch', 'Snapshot does not match prepared replacement handover.');
            }

            $mediaType = $mode === 'canvas_signature' ? 'image/png' : null;
            $canvas = $mode === 'canvas_signature';
            $binding = $this->evidence->recordMatch(
                $chapterId,
                $actor->id,
                $handover->snapshot_json,
                $bytes,
                $recipientId,
                $recipientId,
                BoothSupport::formatUtc($acknowledgedAt),
                AdjSupport::serializeAdj($adj, $this->historyRead, $authority, $policyRules),
                $mediaType,
                $canvas,
            );

            $now = now('UTC');
            $handover->status = 'matched';
            $handover->mode = $mode;
            $handover->acknowledgment_json = $binding->match_projection;
            $handover->evidence_version_id = $bytes['version_id'];
            $handover->save();

            $adj->version += 1;
            $adj->save();

            AdjSupport::recordHistory($adj, 'matchAdjReplacementAcknowledgment', $actor->id, $now, null, $this->historyRead, $authority, $policyRules);
            $serialized = AdjSupport::serializeAdj($adj, $this->historyRead, $authority, $policyRules);
            BoothSupport::storeReceipt($scope, $fingerprint, 'adj', $adj->id, (int) $adj->version, (int) $adj->material_version, $serialized, 200, $now, (string) Str::uuid());
            $this->outbox->recordIntent('stage4.adj.changed.v1', $chapterId, $adj->id, (int) $adj->version, (int) $adj->material_version, committedAt: $now);

            return BoothSupport::createdOrOk($serialized, 200);
        });
    }

    public function postReplacementHandover(Request $request, string $chapterId, string $adjId): JsonResponse
    {
        $actionKey = BoothSupport::requireActionKey($request);
        $actor = $request->user();
        $adjUuid = OpeningDraftInput::requireUuid($adjId, 'ADJ identifier');
        $raw = $request->all();
        BoothSupport::rejectUnexpectedFields($raw, ['expected_version', 'handover_id', 'acknowledgment_id']);
        $expectedVersion = $this->requireExpectedVersion($raw['expected_version'] ?? null);
        $handoverId = BoothSupport::requireUuid($raw['handover_id'] ?? null, '/handover_id', 'handover_id');
        $acknowledgmentId = BoothSupport::requireUuid($raw['acknowledgment_id'] ?? null, '/acknowledgment_id', 'acknowledgment_id');

        $fingerprint = CanonicalJson::sha256(['op' => 'postAdjReplacementHandover', 'adj_id' => $adjUuid, 'body' => $raw]);
        $scope = BoothSupport::actionScope($chapterId, $actor->id, 'postAdjReplacementHandover', $actionKey);

        return DB::transaction(function () use ($scope, $fingerprint, $chapterId, $adjUuid, $actor, $expectedVersion, $handoverId, $acknowledgmentId): JsonResponse {
            $authority = ChapterAuthority::forChapter($actor, $chapterId);
            $authority->requireAction('adjs.handover');
            $authority->lockPoliciesFor(['adjs.handover']);

            [$adj, $booth] = $this->lockBoothThenAdj($authority, $adjUuid, 'adjs.handover', lockBoothForUpdate: true);
            $handover = AdjReplacementHandover::where('chapter_id', $chapterId)
                ->where('adj_id', $adj->id)
                ->whereKey($handoverId)
                ->lockForUpdate()
                ->first();
            $finRes = $adj->adj_kind === 'claim_unequal_exchange' || ($adj->buyer_balance_due_php !== null && BcMath::comp((string) $adj->buyer_balance_due_php, '0.00', 2) > 0)
                ? FinancialResolution::where('chapter_id', $chapterId)
                    ->where('adj_id', $adj->id)
                    ->orderByDesc('created_at')
                    ->orderByDesc('id')
                    ->sharedLock()
                    ->first()
                : null;
            if ($existing = ActionReceipt::where($scope)->sharedLock()->first()) {
                return BoothSupport::replay($existing, $fingerprint);
            }

            $policyRules = $this->effectiveOperationalPolicyRules($chapterId);
            if (! $handover) {
                throw new ContractException(404, 'resource_not_found', 'Replacement handover not found.');
            }
            if ($handover->status === 'posted' || $handover->inventory_posting_id !== null) {
                throw BoothSupport::conflict('already_posted', 'Replacement handover has already been posted.');
            }
            if ((int) $adj->version !== $expectedVersion) {
                throw BoothSupport::conflict('version_conflict', 'ADJ version mismatch.');
            }
            if ($adj->status !== 'posted_pending_followup' || ! (bool) ($adj->followups_json['replacement_pending'] ?? false)) {
                throw BoothSupport::conflict('invalid_transition', 'ADJ is not awaiting replacement handover.');
            }
            if ($handover->status !== 'matched' || ! is_array($handover->acknowledgment_json)) {
                throw BoothSupport::conflict('acknowledgment_missing', 'Replacement handover must be matched with signed acknowledgment before posting.');
            }
            if (($handover->acknowledgment_json['acknowledgment_id'] ?? null) !== $acknowledgmentId) {
                throw BoothSupport::conflict('evidence_mismatch', 'acknowledgment_id does not match matched replacement acknowledgment.');
            }

            if ($adj->adj_kind === 'claim_unequal_exchange' || ($adj->buyer_balance_due_php !== null && BcMath::comp((string) $adj->buyer_balance_due_php, '0.00', 2) > 0)) {
                if ($finRes && $finRes->resolution_mode === 'additional_payment_collection') {
                    if ($finRes->status !== 'executed' || empty($finRes->payment_json)) {
                        throw BoothSupport::conflict('additional_payment_unverified', 'Verified additional payment execution is required before replacement handover.');
                    }
                } elseif (! ($finRes && $finRes->resolution_mode === 'refund_disbursement' && in_array($finRes->status, ['approved_pending_execution', 'executed'], true))) {
                    throw BoothSupport::conflict('additional_payment_unverified', 'Verified additional payment execution is required before replacement handover.');
                }
            }

            $this->requireReplacementRecipient($adj, $handover->material_json['recipient_id'] ?? null);

            $mediaType = $handover->mode === 'canvas_signature' ? 'image/png' : null;
            $canvas = $handover->mode === 'canvas_signature';
            $this->evidence->verifyMatch(
                $chapterId,
                $actor->id,
                $handover->snapshot_json,
                $handover->acknowledgment_json['bytes'] ?? null,
                $handover->acknowledgment_json,
                AdjSupport::serializeAdj($adj, $this->historyRead, $authority, $policyRules),
                $mediaType,
                $canvas,
            );

            $now = now('UTC');
            $invResult = $this->inventory->postReplacementHandover($adj, $handover, $actor->id, $now);

            $handover->status = 'posted';
            $handover->inventory_posting_id = $invResult['posting_id'];
            $handover->movement_ids_json = $invResult['movement_ids'];
            $handover->posted_at = $now;
            $handover->posted_by = $actor->id;
            $handover->save();

            $followups = is_array($adj->followups_json) ? $adj->followups_json : [];
            $followups['replacement_pending'] = false;
            $adj->followups_json = $followups;
            $adj->movement_ids_json = array_values(array_unique([
                ...($adj->movement_ids_json ?? []),
                ...$invResult['movement_ids'],
            ]));
            $adj->version += 1;
            $this->closureRecompute->recomputeAdj($adj);

            AdjSupport::recordHistory($adj, 'postAdjReplacementHandover', $actor->id, $now, null, $this->historyRead, $authority, $policyRules);
            $serialized = AdjSupport::serializeAdj($adj, $this->historyRead, $authority, $policyRules);
            BoothSupport::storeReceipt($scope, $fingerprint, 'adj', $adj->id, (int) $adj->version, (int) $adj->material_version, $serialized, 200, $now, (string) Str::uuid());
            $this->outbox->recordIntent('stage4.adj.changed.v1', $chapterId, $adj->id, (int) $adj->version, (int) $adj->material_version, committedAt: $now);
            if ($booth !== null) {
                $this->outbox->recordIntent('stage4.booth.changed.v1', $chapterId, $booth->id, (int) $booth->version, (int) $booth->material_version, committedAt: $now);
            }

            return BoothSupport::createdOrOk($serialized, 200);
        });
    }

    public function disposeQuarantine(Request $request, string $chapterId, string $adjId): JsonResponse
    {
        $actionKey = BoothSupport::requireActionKey($request);
        $actor = $request->user();
        $adjUuid = OpeningDraftInput::requireUuid($adjId, 'ADJ identifier');
        $raw = $request->all();
        BoothSupport::rejectUnexpectedFields($raw, ['expected_version', 'stock_lot_id', 'quantity', 'disposition', 'reason', 'evidence']);
        $expectedVersion = $this->requireExpectedVersion($raw['expected_version'] ?? null);
        $stockLotId = BoothSupport::requireUuid($raw['stock_lot_id'] ?? null, '/stock_lot_id', 'stock_lot_id');
        $disposition = $raw['disposition'] ?? null;
        if (! in_array($disposition, ['cleared_to_usable', 'returned_to_supplier', 'disposed'], true)) {
            throw BoothSupport::validationError('/disposition', 'invalid_format', 'Invalid quarantine disposition.');
        }
        $reason = $this->requireReason($raw['reason'] ?? null, '/reason');
        if (! is_array($raw['evidence'] ?? null)) {
            throw BoothSupport::validationError('/evidence', 'required', 'evidence is required.');
        }
        BoothSupport::rejectUnexpectedFields($raw['evidence'], ['snapshot', 'bytes'], '/evidence');
        if (! is_array($raw['evidence']['snapshot'] ?? null)) {
            throw BoothSupport::validationError('/evidence/snapshot', 'required', 'snapshot is required.');
        }
        $evidenceBytes = BoothSupport::validateEvidenceBytes($raw['evidence']['bytes'] ?? null, '/evidence/bytes');

        $fingerprint = CanonicalJson::sha256(['op' => 'recordAdjQuarantineDisposition', 'adj_id' => $adjUuid, 'body' => $raw]);
        $scope = BoothSupport::actionScope($chapterId, $actor->id, 'recordAdjQuarantineDisposition', $actionKey);

        return DB::transaction(function () use ($scope, $fingerprint, $chapterId, $adjUuid, $actor, $expectedVersion, $stockLotId, $disposition, $reason, $raw, $evidenceBytes): JsonResponse {
            $authority = ChapterAuthority::forChapter($actor, $chapterId);
            $authority->requireAction('adjs.dispose_quarantine');
            $authority->lockPoliciesFor(['adjs.dispose_quarantine']);

            [$adj, $booth] = $this->lockBoothThenAdj($authority, $adjUuid, 'adjs.dispose_quarantine', lockBoothForUpdate: true);
            $policyRules = $this->effectiveOperationalPolicyRules($chapterId);
            if (in_array($actor->id, AdjSupport::excludedVarianceActors($adj, $booth), true)) {
                throw new ContractException(403, 'independence_required', 'Preparers and affected custodians cannot authorize quarantine disposition.');
            }
            if ($existing = ActionReceipt::where($scope)->sharedLock()->first()) {
                return BoothSupport::replay($existing, $fingerprint);
            }

            if ((int) $adj->version !== $expectedVersion) {
                throw BoothSupport::conflict('version_conflict', 'ADJ version mismatch.');
            }
            if ($adj->status !== 'posted_pending_followup' || ! (bool) ($adj->followups_json['quarantine_pending'] ?? false)) {
                throw BoothSupport::conflict('invalid_transition', 'ADJ is not awaiting quarantine disposition.');
            }

            $lot = InventoryLot::where('chapter_id', $chapterId)->whereKey($stockLotId)->lockForUpdate()->first();
            if (! $lot || $lot->source_id !== $adj->id || ! in_array($lot->source_type, ['ADJ_QUARANTINE', 'ADJ_DAMAGE'], true)
                || strtoupper($lot->condition) !== 'QUARANTINE' || strtoupper($lot->custody) !== 'STOCKROOM') {
                throw BoothSupport::conflict('invalid_transition', 'stock_lot_id is not an active quarantine lot for this ADJ.');
            }

            $variant = CatalogueVariant::where('chapter_id', $chapterId)->whereKey($lot->variant_id)->first();
            $scale = (int) ($variant?->quantity_scale ?? 0);
            $qty = BoothSupport::parseStockQuantity($raw['quantity'] ?? null, $scale, '/quantity');
            if (! BcMath::isPositive($qty)) {
                throw BoothSupport::validationError('/quantity', 'invalid_format', 'quantity must be greater than zero.');
            }
            if (BcMath::comp((string) $lot->quantity_on_hand, $qty, $scale) < 0) {
                throw BoothSupport::conflict('invalid_transition', 'Disposition quantity exceeds remaining quarantine lot balance.');
            }

            $material = [
                'adj_id' => $adj->id,
                'material_version' => (int) $adj->material_version,
                'stock_lot_id' => $lot->id,
                'quantity' => $qty,
                'disposition' => $disposition,
                'reason' => $reason,
            ];
            $expectedSnapshot = [
                'target' => ['purpose' => 'adj_quarantine_disposition', 'record_id' => $adj->id],
                'material_version' => (int) $adj->material_version,
                'sha256' => CanonicalJson::sha256($material),
            ];
            if (CanonicalJson::encode($raw['evidence']['snapshot']) !== CanonicalJson::encode($expectedSnapshot)) {
                throw BoothSupport::conflict('evidence_mismatch', 'Quarantine disposition evidence snapshot does not match current ADJ material.');
            }
            if (AdjQuarantineDisposition::where('evidence_version_id', $evidenceBytes['version_id'])->lockForUpdate()->exists()) {
                throw BoothSupport::conflict('evidence_mismatch', 'Evidence version already used for another quarantine disposition.');
            }

            $now = now('UTC');
            $this->evidence->recordMatch(
                $chapterId,
                $actor->id,
                $expectedSnapshot,
                $evidenceBytes,
                null,
                $actor->id,
                BoothSupport::formatUtc($now),
                null,
            );

            $dispositionId = (string) Str::uuid();
            $invResult = $this->inventory->disposeQuarantine($adj, $dispositionId, $lot, $qty, $disposition, $actor->id, $now);

            $dispEvidence = [
                'snapshot' => $expectedSnapshot,
                'bytes' => $evidenceBytes,
            ];
            AdjQuarantineDisposition::create([
                'id' => $dispositionId,
                'chapter_id' => $chapterId,
                'adj_id' => $adj->id,
                'stock_lot_id' => $lot->id,
                'quantity' => $qty,
                'disposition' => $disposition,
                'reason' => $reason,
                'evidence_json' => $dispEvidence,
                'evidence_version_id' => $evidenceBytes['version_id'],
                'authorized_by' => $actor->id,
                'authorized_at' => $now,
                'inventory_posting_id' => $invResult['posting_id'],
                'movement_id' => $invResult['movement_id'],
                'created_at' => $now,
            ]);

            $remainingQuarantine = InventoryLot::where('chapter_id', $chapterId)
                ->where('source_id', $adj->id)
                ->whereIn('source_type', ['ADJ_QUARANTINE', 'ADJ_DAMAGE'])
                ->where('condition', 'QUARANTINE')
                ->where('custody', 'STOCKROOM')
                ->where('quantity_on_hand', '>', 0)
                ->lockForUpdate()
                ->exists();

            $followups = is_array($adj->followups_json) ? $adj->followups_json : [];
            $followups['quarantine_pending'] = $remainingQuarantine;
            $adj->followups_json = $followups;

            $dispositions = is_array($adj->quarantine_dispositions_json) ? $adj->quarantine_dispositions_json : [];
            $dispositions[] = [
                'id' => $dispositionId,
                'stock_lot_id' => $lot->id,
                'quantity' => $qty,
                'disposition' => $disposition,
                'reason' => $reason,
                'evidence' => $dispEvidence,
                'authorized_by' => [
                    'user_id' => $actor->id,
                    'display_name' => $actor->name ?? 'Officer',
                ],
                'authorized_at' => BoothSupport::formatUtc($now),
                'movement_id' => $invResult['movement_id'],
            ];
            $adj->quarantine_dispositions_json = $dispositions;
            $adj->movement_ids_json = array_values(array_unique([
                ...($adj->movement_ids_json ?? []),
                ...$invResult['movement_ids'],
            ]));
            $adj->latest_reason = $reason;
            $adj->version += 1;
            $this->closureRecompute->recomputeAdj($adj);

            if ($booth) {
                $booth->version += 1;
                $booth->save();
                BoothSupport::recordBoothHistory($booth, $actor->id, $now, "adj_quarantine_disposed:{$adj->reference_number}");
                $this->outbox->recordIntent('stage4.booth.changed.v1', $chapterId, $booth->id, (int) $booth->version, (int) $booth->material_version, committedAt: $now);
            }

            AdjSupport::recordHistory($adj, 'recordAdjQuarantineDisposition', $actor->id, $now, $reason, $this->historyRead, $authority, $policyRules);
            $serialized = AdjSupport::serializeAdj($adj, $this->historyRead, $authority, $policyRules);
            BoothSupport::storeReceipt($scope, $fingerprint, 'adj', $adj->id, (int) $adj->version, (int) $adj->material_version, $serialized, 200, $now, (string) Str::uuid());
            $this->outbox->recordIntent('stage4.adj.changed.v1', $chapterId, $adj->id, (int) $adj->version, (int) $adj->material_version, committedAt: $now);

            return BoothSupport::createdOrOk($serialized, 200);
        });
    }

    private function requireReplacementRecipient(Adj $adj, ?string $recipientId): void
    {
        if ($adj->source_track === 'track1') {
            $release = CustomerRelease::where('chapter_id', $adj->chapter_id)->find($adj->source_record_id);
            $allowed = [$release?->buyer_snapshot['buyer_id'] ?? $release?->buyer_snapshot['id'] ?? null, $release?->recipient_id_presented];
        } else {
            $sale = BoothSale::where('chapter_id', $adj->chapter_id)
                ->where('booth_id', $adj->booth_id)->find($adj->source_record_id);
            $allowed = [$sale?->payment_json['buyer_id'] ?? null, $sale?->payment_json['recipient_id'] ?? null];
        }

        if ($recipientId === null || ! in_array($recipientId, $allowed, true)) {
            throw BoothSupport::conflict('invalid_transition', 'Recipient is not authorized for the claim source.');
        }
    }

    /** @return list<array<string, mixed>> */
    private function validateReplacementHandoverLines(
        string $chapterId,
        Adj $adj,
        mixed $rawLines,
        string $verifiedAdditionalPhp,
        string $approvedRefundPhp,
        CarbonInterface $now,
    ): array {
        $entitlement = array_values($adj->replacement_entitlement_json ?? []);
        if ($entitlement === []) {
            throw BoothSupport::conflict('invalid_transition', 'ADJ lacks replacement entitlement.');
        }

        $entitlementByLine = [];
        $origReturnedValue = BigDecimal::of('0.00');
        foreach ($entitlement as $ent) {
            $srcId = (string) $ent['source_line_id'];
            $entitlementByLine[$srcId] = $ent;
            $origReturnedValue = $origReturnedValue->plus(
                BigDecimal::of((string) $ent['unit_value_php'])->multipliedBy((string) $ent['quantity'])->toScale(2, RoundingMode::HalfUp),
            );
        }

        $parsed = [];
        $lotIds = [];
        $variantIds = [];
        foreach ($rawLines as $idx => $lineIn) {
            if (! is_array($lineIn)) {
                throw BoothSupport::validationError("/lines/{$idx}", 'invalid_type', 'Replacement line must be an object.');
            }
            BoothSupport::rejectUnexpectedFields($lineIn, [
                'source_line_id', 'variant_id', 'stock_lot_id', 'basis_segment_id', 'offset_quantity', 'quantity', 'unit_value_php',
            ], "/lines/{$idx}");
            $srcId = BoothSupport::requireUuid($lineIn['source_line_id'] ?? null, "/lines/{$idx}/source_line_id", 'source_line_id');
            if (! isset($entitlementByLine[$srcId])) {
                throw BoothSupport::validationError("/lines/{$idx}/source_line_id", 'invalid_format', 'source_line_id does not match ADJ replacement entitlement.');
            }
            $vid = BoothSupport::requireUuid($lineIn['variant_id'] ?? null, "/lines/{$idx}/variant_id", 'variant_id');
            $lotId = BoothSupport::requireUuid($lineIn['stock_lot_id'] ?? null, "/lines/{$idx}/stock_lot_id", 'stock_lot_id');
            $segId = BoothSupport::requireUuid($lineIn['basis_segment_id'] ?? null, "/lines/{$idx}/basis_segment_id", 'basis_segment_id');
            $unitVal = $lineIn['unit_value_php'] ?? null;
            if (! is_string($unitVal) || preg_match('/\A(?:0|[1-9][0-9]*)\.[0-9]{2}\z/', $unitVal) !== 1) {
                throw BoothSupport::validationError("/lines/{$idx}/unit_value_php", 'invalid_format', 'unit_value_php must be a PHP amount.');
            }
            $lotIds[] = $lotId;
            $variantIds[] = $vid;
            $parsed[] = [
                'idx' => $idx,
                'source_line_id' => $srcId,
                'variant_id' => $vid,
                'stock_lot_id' => $lotId,
                'basis_segment_id' => $segId,
                'offset_raw' => $lineIn['offset_quantity'] ?? null,
                'qty_raw' => $lineIn['quantity'] ?? null,
                'unit_value_php' => $unitVal,
            ];
        }

        $lotIds = array_values(array_unique($lotIds));
        sort($lotIds);
        StockHold::where('chapter_id', $chapterId)->where('status', 'active')->orderBy('id')->lockForUpdate()->get();
        $lots = InventoryLot::where('chapter_id', $chapterId)
            ->whereIn('id', $lotIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');
        $variants = CatalogueVariant::where('chapter_id', $chapterId)->whereIn('id', array_unique($variantIds))->get()->keyBy('id');
        $ranges = $this->stockView->loadLotRanges($lots->values(), protectSales: true, lock: true, observedAt: $now);

        $seenIntervalsByLot = [];
        $qtyBySourceLine = [];
        $replacementTotalVal = BigDecimal::of('0.00');
        $normalized = [];

        foreach ($parsed as $p) {
            $idx = $p['idx'];
            $variant = $variants->get($p['variant_id']);
            if (! $variant) {
                throw BoothSupport::validationError("/lines/{$idx}/variant_id", 'invalid_format', 'Variant not found in chapter.');
            }
            $scale = (int) $variant->quantity_scale;
            $offset = BoothSupport::parseStockQuantity($p['offset_raw'], $scale, "/lines/{$idx}/offset_quantity");
            $qty = BoothSupport::parseStockQuantity($p['qty_raw'], $scale, "/lines/{$idx}/quantity");
            if (! BcMath::isPositive($qty)) {
                throw BoothSupport::validationError("/lines/{$idx}/quantity", 'invalid_format', 'quantity must be greater than zero.');
            }

            $lot = $lots->get($p['stock_lot_id']);
            if (! $lot || $lot->variant_id !== $p['variant_id']
                || strtoupper($lot->condition) !== 'USABLE' || strtoupper($lot->custody) !== 'STOCKROOM') {
                throw BoothSupport::conflict('invalid_transition', 'Target replacement lot must be USABLE STOCKROOM stock matching variant.');
            }
            foreach ($seenIntervalsByLot[$lot->id] ?? [] as $prev) {
                if (BcMath::intervalsOverlap($offset, $qty, $prev['offset'], $prev['qty'])) {
                    throw BoothSupport::validationError("/lines/{$idx}", 'overlap', 'Replacement lines must use disjoint lot intervals.');
                }
            }
            $seenIntervalsByLot[$lot->id][] = ['offset' => $offset, 'qty' => $qty];

            $this->inventory->requireReplacementRange($lot, $p['basis_segment_id'], $offset, $qty, $now, $ranges[$lot->id]);

            if ($adj->adj_kind !== 'claim_unequal_exchange' && $p['variant_id'] !== $entitlementByLine[$p['source_line_id']]['variant_id']) {
                throw BoothSupport::validationError("/lines/{$idx}/variant_id", 'invalid_format', 'Ordinary/defective replacement must match original variant_id.');
            }

            $qtyBySourceLine[$p['source_line_id']] = BcMath::add($qtyBySourceLine[$p['source_line_id']] ?? '0', $qty, $scale);
            $replacementTotalVal = $replacementTotalVal->plus(
                BigDecimal::of($p['unit_value_php'])->multipliedBy($qty)->toScale(2, RoundingMode::HalfUp),
            );
            $normalized[] = [
                'source_line_id' => $p['source_line_id'],
                'variant_id' => $p['variant_id'],
                'stock_lot_id' => $p['stock_lot_id'],
                'basis_segment_id' => $p['basis_segment_id'],
                'offset_quantity' => $offset,
                'quantity' => $qty,
                'unit_value_php' => $p['unit_value_php'],
            ];
        }

        if ($adj->adj_kind !== 'claim_unequal_exchange') {
            foreach ($entitlementByLine as $srcId => $ent) {
                $given = $qtyBySourceLine[$srcId] ?? '0';
                if (BcMath::comp($given, (string) $ent['quantity']) !== 0) {
                    throw BoothSupport::validationError('/lines', 'invalid_sum', 'Replacement quantities must exactly match replacement_entitlement.');
                }
            }
        } else {
            $expectedVal = $origReturnedValue->plus($verifiedAdditionalPhp)->minus($approvedRefundPhp)->toScale(2, RoundingMode::HalfUp);
            if ($replacementTotalVal->toScale(2, RoundingMode::HalfUp)->compareTo($expectedVal) !== 0) {
                throw BoothSupport::validationError('/lines', 'invalid_sum', 'Unequal exchange replacement total value must match original value plus verified additional payment (or minus approved refund).');
            }
        }

        return $normalized;
    }
}
