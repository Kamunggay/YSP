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
use App\Models\Booth;
use App\Models\BoothCount;
use App\Models\BoothCountLine;
use App\Models\CatalogueVariant;
use App\Models\InventoryPosting;
use App\Models\PolicyRecord;
use App\Services\Authority\ChapterAuthority;
use App\Services\Evidence\Participants\CheckEvidenceBindingParticipant;
use App\Services\Inventory\AdjAndFinanceHistoryReadService;
use App\Services\Inventory\Participants\PrepareAdjInventoryParticipant;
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

final class AdjService
{
    public function __construct(
        private readonly ReferenceSequenceService $sequences,
        private readonly CheckEvidenceBindingParticipant $evidence,
        private readonly PrepareAdjInventoryParticipant $inventory,
        private readonly AdjAndFinanceHistoryReadService $historyRead,
        private readonly DomainNotificationOutboxService $outbox,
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
                    'recount' => $adj->status === 'pending_recount'
                        && $this->canAccessAdj($authority, $adj, $booth, 'adjs.recount')
                        && ! in_array($authority->membership->user_id, AdjSupport::excludedVarianceActors($adj, $booth), true),
                    'approval' => in_array($adj->status, ['pending_approval', 'pending_second_approval'], true),
                    'posting' => $adj->status === 'approved' && $this->canAccessAdj($authority, $adj, $booth, 'adjs.post'),
                    default => false, // These actions belong to the Stage 4C lifecycle.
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
        if (! in_array($adjKind, AdjSupport::VARIANCE_KINDS, true)) {
            throw BoothSupport::validationError('/adj_kind', 'invalid_format', 'Only booth_count_variance and booth_damage ADJs are supported in Stage 4B.');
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
        if (! in_array($adjKind, AdjSupport::VARIANCE_KINDS, true)) {
            throw BoothSupport::conflict('invalid_transition', 'Only booth_count_variance and booth_damage ADJs are supported in Stage 4B.');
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

            [$adj] = $this->lockBoothThenAdj($authority, $adjUuid, 'adjs.manage');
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
            if ($adj->reference_number === null) {
                $adj->reference_number = $this->sequences->nextReference($chapterId, 'ADJ', requireApprovedPolicy: true)['reference'];
            }
            $adj->status = 'pending_recount';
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
            ['draft', 'returned_for_revision', 'pending_recount', 'pending_approval', 'pending_second_approval', 'approved'],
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

            $duties = ChapterAuthority::varianceApprovalDuties($policyRules, $slot);
            if (in_array($slot, ['ordinary_claim', 'claim_finance'], true)) {
                throw BoothSupport::conflict('invalid_transition', "Slot {$slot} is invalid for {$adj->adj_kind}.");
            }
            $grant = $authority->adjApprovalGrant($adj->id, $duties, $slot === 'independent_co_approver');
            if ($grant === null) {
                throw new ContractException(403, 'duty_denied', "Actor is not authorized for {$slot} approval slot.");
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
            if (($policyRules['require_recount_before_variance_approval'] ?? true) && $adj->recount_json === null) {
                throw BoothSupport::conflict('invalid_transition', 'Independent recount is required before variance approval.');
            }

            $currentApprovals = $adj->approvals()->where('material_version', (int) $adj->material_version)->orderBy('approved_at')->lockForUpdate()->get();
            if ($currentApprovals->contains('slot', $slot)) {
                throw BoothSupport::conflict('invalid_transition', "Approval slot {$slot} is already filled for current material_version.");
            }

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

            $now = now('UTC');
            AdjApproval::create([
                'id' => (string) Str::uuid(),
                'chapter_id' => $chapterId,
                'adj_id' => $adj->id,
                'material_version' => (int) $adj->material_version,
                'slot' => $slot,
                'actor_user_id' => $actor->id,
                'duty' => $grant->duty_code,
                'reason' => $reason,
                'approved_at' => $now,
                'alternate_authorization_id' => $grant->is_alternate ? $grant->id : null,
            ]);

            $refreshed = $adj->approvals()->where('material_version', (int) $adj->material_version)->get();
            $head = $refreshed->firstWhere('slot', 'chapter_head');
            $fin = $refreshed->firstWhere('slot', 'finance');
            $co = $refreshed->firstWhere('slot', 'independent_co_approver');

            $complete = $head && $fin && (
                $head->actor_user_id !== $fin->actor_user_id
                || ($co && $co->actor_user_id !== $head->actor_user_id)
            );

            $adj->status = $complete ? 'approved' : 'pending_second_approval';
            $adj->latest_reason = $reason;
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
                throw BoothSupport::conflict('dual_approval_incomplete', 'Dual independent GOV-06 approval is incomplete.');
            }

            $now = now('UTC');
            $invResult = $this->inventory->execute($adj, $booth, $actor->id, $now);

            $followups = is_array($adj->followups_json) ? $adj->followups_json : [];
            $followups['quarantine_pending'] = (bool) ($invResult['quarantine_pending'] ?? false);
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
            $entries = $this->historyRead->projectAdjHistory($chapterId, $adj->id);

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

            if ($authority->allows('evidence.read') && is_array($adj->recount_json)) {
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

            return SnapshotPage::response(
                $request,
                $chapterId,
                'adjs.related',
                ['adj_id' => $adj->id],
                $limit,
                $selectors['cursor'] ?? null,
                $records,
                max(1, (int) $adj->version),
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
            if ($requiredAction === 'adjs.approve' && ! $authority->adjApprovalGrant($adj->id, ChapterAuthority::varianceApprovalDuties($policy))) {
                throw new ContractException(403, 'duty_denied', 'Current duty does not permit variance decisions.');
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

    private function canAccessAdj(ChapterAuthority $authority, Adj $adj, ?Booth $booth, string $action, ?array $policy = null): bool
    {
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
    private function effectiveOperationalPolicyRules(string $chapterId): array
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

        return $authority->adjApprovalGrant($adj->id, ChapterAuthority::varianceApprovalDuties($policy, $slot), $slot === 'independent_co_approver') !== null;
    }

    public function claimSourceCandidates(Request $request, string $chapterId): JsonResponse
    {
        throw new ContractException(501, 'not_implemented', 'Not implemented yet.');
    }

    public function inspect(Request $request, string $chapterId, string $adjId): JsonResponse
    {
        throw new ContractException(501, 'not_implemented', 'Not implemented yet.');
    }

    public function prepareReplacementHandover(Request $request, string $chapterId, string $adjId): JsonResponse
    {
        throw new ContractException(501, 'not_implemented', 'Not implemented yet.');
    }

    public function matchReplacementAcknowledgment(Request $request, string $chapterId, string $adjId): JsonResponse
    {
        throw new ContractException(501, 'not_implemented', 'Not implemented yet.');
    }

    public function postReplacementHandover(Request $request, string $chapterId, string $adjId): JsonResponse
    {
        throw new ContractException(501, 'not_implemented', 'Not implemented yet.');
    }

    public function disposeQuarantine(Request $request, string $chapterId, string $adjId): JsonResponse
    {
        throw new ContractException(501, 'not_implemented', 'Not implemented yet.');
    }
}
