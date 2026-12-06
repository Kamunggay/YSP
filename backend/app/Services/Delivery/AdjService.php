<?php

declare(strict_types=1);

namespace App\Services\Delivery;

use App\Exceptions\ContractException;
use App\Http\Requests\OpeningDraftInput;
use App\Http\Requests\RepfInput;
use App\Models\ActionReceipt;
use App\Models\Adj;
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
        $selectors = RepfInput::selectors($request, ['limit', 'cursor', 'q', 'status', 'adj_kind', 'booth_id']);
        $limit = BoothSupport::parseLimit($selectors['limit'] ?? null);
        $search = BoothSupport::parseSearch($selectors['q'] ?? null);
        $statusFilter = $selectors['status'] ?? null;
        $kindFilter = $selectors['adj_kind'] ?? null;
        $boothFilter = $selectors['booth_id'] ?? null;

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

        return DB::transaction(function () use ($request, $authority, $chapterId, $selectors, $limit, $search, $statusFilter, $kindFilter, $boothFilter): JsonResponse {
            $policy = $this->effectiveOperationalPolicyRules($chapterId);
            $query = Adj::where('chapter_id', $chapterId)
                ->when($statusFilter !== null, fn ($q) => $q->where('status', $statusFilter))
                ->when($kindFilter !== null, fn ($q) => $q->where('adj_kind', $kindFilter))
                ->when($boothFilter !== null, fn ($q) => $q->where('booth_id', $boothFilter))
                ->orderByDesc('updated_at')
                ->orderByDesc('id')
                ->sharedLock();

            $rows = $query->get();
            $items = [];
            $maxVer = 1;
            foreach ($rows as $adj) {
                $maxVer = max($maxVer, (int) $adj->version);
                if ($search !== null) {
                    $hay = strtolower(($adj->reference_number ?? '').' '.$adj->adj_kind.' '.$adj->reason);
                    if (! str_contains($hay, $search)) {
                        continue;
                    }
                }
                $items[] = AdjSupport::serializeAdj($adj, $this->historyRead, $authority, $policy);
            }

            return SnapshotPage::response(
                $request,
                $chapterId,
                'adjs.list',
                ['q' => $search, 'status' => $statusFilter, 'adj_kind' => $kindFilter, 'booth_id' => $boothFilter],
                $limit,
                $selectors['cursor'] ?? null,
                $items,
                $maxVer,
            )->header('Cache-Control', 'no-store');
        });
    }

    public function show(Request $request, string $chapterId, string $adjId): JsonResponse
    {
        RepfInput::selectors($request);
        $authority = $request->attributes->get(ChapterAuthority::class);
        $adjUuid = OpeningDraftInput::requireUuid($adjId, 'ADJ identifier');

        return DB::transaction(function () use ($authority, $chapterId, $adjUuid): JsonResponse {
            $adj = $this->findAdj($chapterId, $adjUuid);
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
            throw BoothSupport::conflict('invalid_transition', 'Only booth_count_variance and booth_damage ADJs are supported in Stage 4B.');
        }

        BoothSupport::rejectUnexpectedFields($raw, ['adj_kind', 'source', 'reason', 'lines']);
        $reason = $this->requireReason($raw['reason'] ?? null, '/reason');
        [$boothUuid, $countUuid] = $this->validateVarianceSource($raw['source'] ?? null);

        $fingerprint = CanonicalJson::sha256(['op' => 'createAdj', 'body' => $raw]);
        $scope = BoothSupport::actionScope($chapterId, $actor->id, 'createAdj', $actionKey);
        if ($existing = ActionReceipt::where($scope)->first()) {
            return BoothSupport::replay($existing, $fingerprint);
        }

        return DB::transaction(function () use ($scope, $fingerprint, $chapterId, $actor, $adjKind, $boothUuid, $countUuid, $reason, $raw): JsonResponse {
            $authority = ChapterAuthority::forChapter($actor, $chapterId);
            $authority->requireAction('adjs.manage');
            $authority->lockPoliciesFor(['adjs.manage']);

            $booth = BoothSupport::findBooth($chapterId, $boothUuid, forUpdate: true);
            if ($existing = ActionReceipt::where($scope)->sharedLock()->first()) {
                return BoothSupport::replay($existing, $fingerprint);
            }

            $count = BoothCount::where('chapter_id', $chapterId)
                ->where('booth_id', $booth->id)
                ->whereKey($countUuid)
                ->sharedLock()
                ->first();
            if (! $count) {
                throw BoothSupport::conflict('invalid_transition', 'Referenced booth closing count not found.');
            }
            if (Adj::where('booth_closing_count_id', $count->id)->where('adj_kind', $adjKind)->lockForUpdate()->exists()) {
                throw BoothSupport::conflict('target_locked', "An {$adjKind} ADJ already exists for this closing count.");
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
        if ($existing = ActionReceipt::where($scope)->first()) {
            return BoothSupport::replay($existing, $fingerprint);
        }

        return DB::transaction(function () use ($scope, $fingerprint, $chapterId, $adjUuid, $actor, $expectedVersion, $adjKind, $boothUuid, $countUuid, $reason, $raw): JsonResponse {
            $authority = ChapterAuthority::forChapter($actor, $chapterId);
            $authority->requireAction('adjs.manage');
            $authority->lockPoliciesFor(['adjs.manage']);

            [$adj] = $this->lockBoothThenAdj($chapterId, $adjUuid);
            $policy = $this->effectiveOperationalPolicyRules($chapterId);
            if ($existing = ActionReceipt::where($scope)->sharedLock()->first()) {
                return BoothSupport::replay($existing, $fingerprint);
            }
            if ((int) $adj->version !== $expectedVersion) {
                throw BoothSupport::conflict('version_conflict', 'ADJ version mismatch.', AdjSupport::serializeAdj($adj, $this->historyRead, $authority, $policy));
            }
            if (! in_array($adj->status, ['draft', 'returned_for_revision'], true)) {
                throw BoothSupport::conflict('invalid_transition', 'Only draft or returned ADJs may be replaced.', AdjSupport::serializeAdj($adj, $this->historyRead, $authority, $policy));
            }
            if ($adj->adj_kind !== $adjKind || $adj->booth_id !== $boothUuid || $adj->booth_closing_count_id !== $countUuid) {
                throw BoothSupport::conflict('invalid_transition', 'ADJ kind and closing count source cannot change on replace.', AdjSupport::serializeAdj($adj, $this->historyRead, $authority, $policy));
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
        if ($existing = ActionReceipt::where($scope)->first()) {
            return BoothSupport::replay($existing, $fingerprint);
        }

        return DB::transaction(function () use ($scope, $fingerprint, $chapterId, $adjUuid, $actor, $expectedVersion): JsonResponse {
            $authority = ChapterAuthority::forChapter($actor, $chapterId);
            $authority->requireAction('adjs.manage');
            $authority->lockPoliciesFor(['adjs.manage']);

            [$adj] = $this->lockBoothThenAdj($chapterId, $adjUuid);
            $policyRules = BoothSupport::requireAdjOperationalPolicy($chapterId);
            BoothSupport::requireChapterPolicy($chapterId, 'reference_series', 'CHAPTER_HEAD', 'AdjReferenceSeriesPolicyValue');

            if ($existing = ActionReceipt::where($scope)->sharedLock()->first()) {
                return BoothSupport::replay($existing, $fingerprint);
            }
            if ((int) $adj->version !== $expectedVersion) {
                throw BoothSupport::conflict('version_conflict', 'ADJ version mismatch.', AdjSupport::serializeAdj($adj, $this->historyRead, $authority, $policyRules));
            }
            if ($adj->status !== 'draft') {
                throw BoothSupport::conflict('invalid_transition', 'Only draft ADJs may be submitted.', AdjSupport::serializeAdj($adj, $this->historyRead, $authority, $policyRules));
            }

            $now = now('UTC');
            if ($adj->reference_number === null) {
                $adj->reference_number = $this->sequences->nextReference($chapterId, 'ADJ', $actor->id);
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
        return $this->transitionWithReason($request, $chapterId, $adjId, 'returnAdjForRevision', 'adjs.approve', ['pending_approval', 'pending_second_approval'], 'returned_for_revision');
    }

    public function reject(Request $request, string $chapterId, string $adjId): JsonResponse
    {
        return $this->transitionWithReason($request, $chapterId, $adjId, 'rejectAdj', 'adjs.approve', ['pending_approval', 'pending_second_approval'], 'rejected');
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

    public function history(Request $request, string $chapterId, string $adjId): JsonResponse
    {
        $authority = $request->attributes->get(ChapterAuthority::class);
        $adjUuid = OpeningDraftInput::requireUuid($adjId, 'ADJ identifier');
        $selectors = RepfInput::selectors($request, ['limit', 'cursor']);
        $limit = BoothSupport::parseLimit($selectors['limit'] ?? null);

        return DB::transaction(function () use ($request, $chapterId, $adjUuid, $selectors, $limit): JsonResponse {
            $adj = $this->findAdj($chapterId, $adjUuid);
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

        return DB::transaction(function () use ($chapterId, $adjUuid, $verInt): JsonResponse {
            $adj = $this->findAdj($chapterId, $adjUuid);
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
            $adj = $this->findAdj($chapterId, $adjUuid);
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
        $adj = $this->findAdj($chapterId, $adjUuid);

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
        if ($existing = ActionReceipt::where($scope)->first()) {
            return BoothSupport::replay($existing, $fingerprint);
        }

        return DB::transaction(function () use ($scope, $fingerprint, $chapterId, $adjUuid, $actor, $operationName, $requiredAction, $fromStatuses, $toStatus, $bumpMaterial, $expectedVersion, $reason): JsonResponse {
            $authority = ChapterAuthority::forChapter($actor, $chapterId);
            $authority->requireAction($requiredAction);
            $authority->lockPoliciesFor([$requiredAction]);

            [$adj] = $this->lockBoothThenAdj($chapterId, $adjUuid);
            $policy = $this->effectiveOperationalPolicyRules($chapterId);
            if ($existing = ActionReceipt::where($scope)->sharedLock()->first()) {
                return BoothSupport::replay($existing, $fingerprint);
            }
            if ((int) $adj->version !== $expectedVersion) {
                throw BoothSupport::conflict('version_conflict', 'ADJ version mismatch.', AdjSupport::serializeAdj($adj, $this->historyRead, $authority, $policy));
            }
            if (! in_array($adj->status, $fromStatuses, true)) {
                throw BoothSupport::conflict('invalid_transition', "Cannot {$operationName} ADJ from status {$adj->status}.", AdjSupport::serializeAdj($adj, $this->historyRead, $authority, $policy));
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
    private function lockBoothThenAdj(string $chapterId, string $adjId, bool $lockBoothForUpdate = false): array
    {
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
        if (! $adj) {
            throw new ContractException(404, 'resource_not_found', 'ADJ not found.');
        }

        return [$adj, $booth];
    }

    private function findAdj(string $chapterId, string $adjId): Adj
    {
        $adj = Adj::where('chapter_id', $chapterId)->whereKey($adjId)->sharedLock()->first();
        if (! $adj) {
            throw new ContractException(404, 'resource_not_found', 'ADJ not found.');
        }

        return $adj;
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
}
