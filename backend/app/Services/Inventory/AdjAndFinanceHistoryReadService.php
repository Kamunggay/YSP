<?php

declare(strict_types=1);

namespace App\Services\Inventory;

use App\Http\Resources\RepfResource;
use App\Models\Booth;
use App\Models\CustomerRelease;
use App\Models\FinancialResolutionObligation;
use App\Models\InternalRf;
use App\Models\Payment;
use App\Models\PurchaseOrder;
use App\Models\Repf;
use App\Models\SalesOrder;
use App\Models\User;
use App\Services\Authority\ChapterAuthority;
use App\Services\Stage4\Stage4HistoryDataSourceInterface;
use App\Services\Stage4\Stage4Value;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Shared Stage 4A history, GOV-06 approval-slot, financial-resolution, obligation closure,
 * and Track 1 vs Track 2 claim-source projection service.
 */
final class AdjAndFinanceHistoryReadService
{
    private const GOV06_VARIANCE_KINDS = [
        'booth_count_variance',
        'booth_damage',
        'stockroom_count_variance',
    ];

    private const FINANCE_REQUIRED_CLAIM_KINDS = [
        'claim_return_refund',
        'claim_unequal_exchange',
    ];

    public function __construct(
        private readonly Stage4HistoryDataSourceInterface $defaultSource,
    ) {}

    /**
     * Normalize ADJ source attribution strictly keeping Track 1 OR + signed Customer DR
     * distinct from Track 2 booth OR sales and variance count references.
     *
     * @return array<string, mixed>
     */
    public function projectAdjSource(array $adj): array
    {
        $source = is_array($adj['source'] ?? null) ? $adj['source'] : [];
        $track = (string) ($source['source_track'] ?? $adj['source_track'] ?? '');
        $kind = (string) ($adj['adj_kind'] ?? '');

        if ($track === 'track1') {
            return [
                'source_track' => 'track1',
                'official_receipt_id' => $source['official_receipt_id'] ?? $adj['official_receipt_id'] ?? null,
                'customer_dr_id' => $source['customer_dr_id'] ?? $adj['customer_dr_id'] ?? null,
                'signed_customer_dr_evidence_id' => $source['signed_customer_dr_evidence_id']
                    ?? $adj['signed_customer_dr_evidence_id']
                    ?? null,
            ];
        }

        if ($track === 'track2') {
            return [
                'source_track' => 'track2',
                'booth_id' => $source['booth_id'] ?? $adj['booth_id'] ?? null,
                'booth_sale_id' => $source['booth_sale_id'] ?? $adj['booth_sale_id'] ?? null,
            ];
        }

        return [
            'source_track' => in_array($kind, ['booth_count_variance', 'booth_damage'], true) ? 'booth_variance' : 'stockroom_variance',
            'booth_id' => $source['booth_id'] ?? $adj['booth_id'] ?? null,
            'count_id' => $source['count_id'] ?? $adj['count_id'] ?? null,
            'ipc_id' => $source['ipc_id'] ?? $adj['ipc_id'] ?? null,
        ];
    }

    /**
     * Project ordinary claim vs GOV-06 variance approval route with independence & overlap fallback.
     *
     * @param  list<array<string, mixed>>  $approvals
     * @param  array<string, mixed>  $adjOperationalPolicy
     * @return array<string, mixed>
     */
    public function projectApprovalRoute(
        ?ChapterAuthority $authority,
        array $adj,
        array $approvals,
        array $adjOperationalPolicy = [],
    ): array {
        $kind = (string) ($adj['adj_kind'] ?? '');
        $matVersion = (int) ($adj['material_version'] ?? 1);
        $preparedBy = (string) ($adj['prepared_by']['user_id'] ?? $adj['prepared_by_id'] ?? $adj['prepared_by'] ?? '');
        $affectedCustodians = array_values(array_map('strval', $adj['affected_custodian_user_ids'] ?? []));
        $excludedActors = array_unique(array_filter([$preparedBy, ...$affectedCustodians]));

        $isGov06 = in_array($kind, self::GOV06_VARIANCE_KINDS, true);
        $needsFinanceClaim = in_array($kind, self::FINANCE_REQUIRED_CLAIM_KINDS, true);
        $ordinaryDuties = $adjOperationalPolicy['ordinary_claim_approving_duties'] ?? ['INVENTORY', 'SALES_REVIEWER'];
        $fallbackDuties = ChapterAuthority::varianceApprovalDuties($adjOperationalPolicy, 'independent_co_approver');

        $currentApprovals = array_values(array_map(
            function (array $app) use ($matVersion): array {
                $slot = (string) ($app['slot'] ?? '');
                $actor = $this->normalizeActor($app);
                $reason = trim((string) ($app['reason'] ?? ''));

                return [
                    'slot' => $slot,
                    'actor' => $actor,
                    'duty' => (string) ($app['duty'] ?? match ($slot) {
                        'chapter_head' => 'CHAPTER_HEAD',
                        'finance', 'claim_finance' => 'FINANCE',
                        'independent_co_approver' => 'INDEPENDENT_REVIEWER',
                        default => 'INVENTORY',
                    }),
                    'material_version' => (int) ($app['material_version'] ?? $matVersion),
                    'approved_at' => Stage4Value::instant($app['approved_at'] ?? null),
                    'reason' => $reason !== '' ? mb_substr($reason, 0, 500) : 'Approved',
                    'alternate_authorization_id' => $app['alternate_authorization_id'] ?? null,
                ];
            },
            array_filter(
                $approvals,
                fn (array $a): bool => (int) ($a['material_version'] ?? 0) === $matVersion,
            ),
        ));
        $filledSlots = [];
        $approversSeen = [];
        foreach ($currentApprovals as $app) {
            $slot = (string) $app['slot'];
            $filledSlots[$slot] = true;
            $approversSeen[(string) $app['actor']['user_id']] = true;
        }

        if ($isGov06) {
            $requiredSlots = ['chapter_head', 'finance'];
            $requiresCoApprover = $this->detectHeadFinanceOverlap($currentApprovals, $filledSlots);
            if ($requiresCoApprover) {
                $requiredSlots[] = 'independent_co_approver';
            }
            $slotAuthority = [
                ['slot' => 'chapter_head', 'allowed_duties' => ['CHAPTER_HEAD'], 'approved_alternate_permitted' => false],
                ['slot' => 'finance', 'allowed_duties' => ['FINANCE'], 'approved_alternate_permitted' => false],
            ];
            if ($requiresCoApprover) {
                $slotAuthority[] = [
                    'slot' => 'independent_co_approver',
                    'allowed_duties' => $fallbackDuties ?: ['INDEPENDENT_REVIEWER', 'BUDGET_APPROVER'],
                    'approved_alternate_permitted' => true,
                ];
            }
        } else {
            $requiredSlots = ['ordinary_claim'];
            $slotAuthority = [
                ['slot' => 'ordinary_claim', 'allowed_duties' => array_values($ordinaryDuties), 'approved_alternate_permitted' => false],
            ];
            if ($needsFinanceClaim) {
                $requiredSlots[] = 'claim_finance';
                $slotAuthority[] = [
                    'slot' => 'claim_finance',
                    'allowed_duties' => ['FINANCE'],
                    'approved_alternate_permitted' => false,
                ];
            }
            $requiresCoApprover = false;
        }

        $remainingSlots = array_values(array_filter(
            $requiredSlots,
            fn (string $slot): bool => ! isset($filledSlots[$slot]),
        ));

        $blockers = [];
        if ($isGov06 && ($adj['recount'] ?? null) === null && ($adjOperationalPolicy['require_recount_before_variance_approval'] ?? true)) {
            $blockers[] = 'recount_required';
        } elseif (! $isGov06 && ($adj['inspection'] ?? null) === null && ($adjOperationalPolicy['require_inspection_before_claim_approval'] ?? true)) {
            $blockers[] = 'inspection_required';
        }

        $actorId = $authority?->membership->user_id;
        $isExcludedActor = $actorId !== null && in_array($actorId, $excludedActors, true);
        if ($isExcludedActor && $remainingSlots !== []) {
            $blockers[] = 'independence_required';
        }
        if ($isGov06 && $remainingSlots !== []) {
            $blockers[] = 'dual_approval_incomplete';
        } elseif ($needsFinanceClaim && ! isset($filledSlots['claim_finance'])) {
            $blockers[] = 'finance_approval_required';
        }

        $eligibleSlots = [];
        if ($authority !== null && ! $isExcludedActor) {
            foreach ($slotAuthority as $entry) {
                $slot = $entry['slot'];
                if (isset($filledSlots[$slot])) {
                    continue;
                }
                // GOV-06: one eligible actor holding both CHAPTER_HEAD and FINANCE may fill both slots,
                // but the fallback independent_co_approver slot must be filled by a distinct person.
                if (isset($approversSeen[$actorId]) && (! $isGov06 || $slot === 'independent_co_approver')) {
                    continue;
                }
                if ($isGov06 && isset($adj['id'])) {
                    $duties = ChapterAuthority::varianceApprovalDuties($adjOperationalPolicy, $slot);
                    if ($authority->adjApprovalGrant($adj['id'], $duties, $slot === 'independent_co_approver')) {
                        $eligibleSlots[] = $slot;
                    }

                    continue;
                }
                foreach ($entry['allowed_duties'] as $duty) {
                    if ($authority->allowsDuty($duty)) {
                        $eligibleSlots[] = $slot;

                        break;
                    }
                }
            }
        }

        return [
            'required_slots' => $requiredSlots,
            'slot_authority' => $slotAuthority,
            'approvals' => $currentApprovals,
            'remaining_slots' => $remainingSlots,
            'requires_independent_co_approver' => $requiresCoApprover,
            'blockers' => array_values(array_unique($blockers)),
            'eligible_slots_for_actor' => $eligibleSlots,
        ];
    }

    /**
     * Project chronological ADJ action history preserving actor, action, time, reason, and version.
     *
     * @return list<array<string, mixed>>
     */
    public function projectAdjHistory(
        string $chapterId,
        string $adjId,
        ?Stage4HistoryDataSourceInterface $source = null,
    ): array {
        $src = $source ?? $this->defaultSource;
        $rows = $src->adjHistories($chapterId, $adjId);
        usort($rows, fn (array $a, array $b) => [
            (string) ($a['occurred_at'] ?? ''),
            (int) ($a['version'] ?? 0),
            (string) ($a['id'] ?? ''),
        ] <=> [
            (string) ($b['occurred_at'] ?? ''),
            (int) ($b['version'] ?? 0),
            (string) ($b['id'] ?? ''),
        ]);

        return array_map(fn (array $entry): array => [
            'operation_name' => (string) $entry['operation_name'],
            'actor' => $this->normalizeActor($entry),
            'occurred_at' => Stage4Value::instant($entry['occurred_at'] ?? null),
            'reason' => $entry['reason'] ?? null,
            'version' => (int) ($entry['version'] ?? 1),
            'material_version' => (int) ($entry['material_version'] ?? 1),
            'status' => (string) ($entry['status'] ?? 'draft'),
        ], $rows);
    }

    /**
     * Filter related records cleanly against caller authority, hiding records outside current scope.
     *
     * @param  list<array<string, mixed>>  $records
     * @return list<array<string, mixed>>
     */
    public function filterAuthorizedRelatedRecords(
        ChapterAuthority $authority,
        array $records,
        bool $lock = false,
    ): array {
        $chapterId = $authority->chapter->id;
        $visible = [];

        foreach ($records as $record) {
            $kind = (string) ($record['kind'] ?? '');
            $id = (string) ($record['id'] ?? '');
            if ($kind === '' || $id === '') {
                continue;
            }
            if ($this->canViewRelatedRecord($authority, $chapterId, $kind, $id, $lock)) {
                $visible[] = [
                    'kind' => $kind,
                    'id' => $id,
                    'reference' => $record['reference'] ?? null,
                    'status' => $record['status'] ?? null,
                    ...($record['meta'] ?? []),
                ];
            }
        }

        return $visible;
    }

    /**
     * Project FinancialResolutions and FinancialResolutionObligations preserving approval vs execution
     * separation and Stage 3->4 settlement closure gates (PAY-11, PAY-12, AC-20).
     *
     * @return array{
     *   financial_resolutions: list<array<string, mixed>>,
     *   financial_obligations: list<array<string, mixed>>
     * }
     */
    public function projectFinancialResolutionsAndObligations(
        string $chapterId,
        ?CarbonImmutable $fromUtc = null,
        ?CarbonImmutable $untilUtc = null,
        ?Stage4HistoryDataSourceInterface $source = null,
    ): array {
        $src = $source ?? $this->defaultSource;
        $rawResolutions = $src->financialResolutions($chapterId);
        $rawFollowups = $src->supplierFollowups($chapterId);

        $resolutions = [];
        $resById = [];
        foreach ($rawResolutions as $row) {
            $status = (string) ($row['status'] ?? 'pending_finance_approval');
            $mode = (string) ($row['resolution_mode'] ?? 'refund_disbursement');
            $isApproved = in_array($status, ['approved_pending_execution', 'executed'], true);
            $isExecuted = $status === 'executed';

            $formatted = [
                'id' => (string) $row['id'],
                'source_kind' => (string) ($row['source_kind'] ?? 'financial_obligation'),
                'adj_id' => $row['adj_id'] ?? null,
                'obligation_id' => $row['obligation_id'] ?? null,
                'so_id' => $row['so_id'] ?? null,
                'booth_id' => $row['booth_id'] ?? null,
                'resolution_mode' => $mode,
                'status' => $status,
                'amount_php' => Stage4Value::php($row['amount_php'] ?? '0.00'),
                'approved_at' => $isApproved && ($row['approved_at'] ?? null) !== null
                    ? Stage4Value::instant($row['approved_at'])
                    : null,
                'executed_at' => $isExecuted && ($row['executed_at'] ?? null) !== null
                    ? Stage4Value::instant($row['executed_at'])
                    : null,
                'refund' => $isExecuted && $mode === 'refund_disbursement' ? ($row['refund'] ?? null) : null,
                'credit' => $isExecuted && $mode === 'credit_reapplication' ? ($row['credit'] ?? null) : null,
                'payment' => $isExecuted && $mode === 'additional_payment_collection' ? ($row['payment'] ?? null) : null,
                'refund_coverage_adjustment' => $isExecuted ? ($row['refund_coverage_adjustment'] ?? null) : null,
            ];
            $resById[$formatted['id']] = $formatted;

            $relevantTs = $formatted['executed_at'] ?? $formatted['approved_at'] ?? $row['created_at'] ?? null;
            if (Stage4Value::inOptionalPeriod($relevantTs, $fromUtc, $untilUtc)) {
                $resolutions[] = $formatted;
            }
        }

        $rank = [
            'executed' => 4,
            'approved_pending_execution' => 3,
            'pending_finance_approval' => 2,
            'rejected' => 1,
        ];
        $resByObligation = [];
        foreach ($resById as $formatted) {
            if ($formatted['obligation_id'] === null) {
                continue;
            }
            $obId = $formatted['obligation_id'];
            $curRank = $rank[$resByObligation[$obId]['status'] ?? ''] ?? 0;
            $newRank = $rank[$formatted['status']] ?? 0;
            if ($newRank >= $curRank) {
                $resByObligation[$obId] = $formatted;
            }
        }

        $followupsByObligation = [];
        foreach ($rawFollowups as $sf) {
            if (($sf['obligation_id'] ?? null) !== null) {
                $followupsByObligation[(string) $sf['obligation_id']][] = $sf;
            }
        }

        $obligations = [];
        if (Schema::hasTable('financial_resolution_obligations')) {
            $openProcBySo = $this->openLinkedProcurementBySo($chapterId);
            $rows = FinancialResolutionObligation::where('chapter_id', $chapterId)
                ->orderBy('created_at')
                ->orderBy('id')
                ->get();

            foreach ($rows as $ob) {
                $res = $resByObligation[$ob->id] ?? null;
                $linkedFollowups = $followupsByObligation[$ob->id] ?? [];
                $moneyExecuted = $res !== null && $res['status'] === 'executed';
                $allFollowupsResolved = collect($linkedFollowups)->every(
                    fn (array $f): bool => ($f['status'] ?? null) === 'resolved',
                );
                $soProc = $openProcBySo[$ob->so_id] ?? ['repf' => [], 'po' => []];
                $reqRepfs = $ob->kind === 'funded_so_cancellation'
                    ? array_values(array_unique(array_filter([$ob->repf_id, ...$soProc['repf']])))
                    : $soProc['repf'];
                $reqPos = $ob->kind === 'funded_so_cancellation'
                    ? array_values(array_unique(array_filter([$ob->po_id, ...$soProc['po']])))
                    : $soProc['po'];
                $resolvedRepfs = array_values(array_filter(array_map(
                    fn (array $f): ?string => ($f['status'] ?? null) === 'resolved' ? ($f['repf_id'] ?? null) : null,
                    $linkedFollowups,
                )));
                $resolvedPos = array_values(array_filter(array_map(
                    fn (array $f): ?string => ($f['status'] ?? null) === 'resolved' ? ($f['po_id'] ?? null) : null,
                    $linkedFollowups,
                )));
                $allProcCovered = empty(array_diff($reqRepfs, $resolvedRepfs)) && empty(array_diff($reqPos, $resolvedPos));
                $resolved = ($ob->status === 'resolved' && ! $ob->blocks_so_closure)
                    || ($moneyExecuted && $allFollowupsResolved && $allProcCovered);

                $obligations[] = [
                    'obligation_id' => $ob->id,
                    'so_id' => $ob->so_id,
                    'status' => $resolved ? 'resolved' : 'pending_stage4_resolution',
                    'blocks_so_closure' => ! $resolved,
                    'financial_resolution_id' => $res['id'] ?? null,
                    'supplier_followup_ids' => array_values(array_map(fn (array $f): string => (string) $f['id'], $linkedFollowups)),
                ];
            }
        }

        return [
            'financial_resolutions' => $resolutions,
            'financial_obligations' => $obligations,
        ];
    }

    /**
     * Project Stage 4 Control report additions (adjs, GOV-06 approvals, booth physical counts,
     * supplier follow-ups, and locked opening IPC count history).
     *
     * @return array<string, mixed>
     */
    public function projectControlReportAdditions(
        string $chapterId,
        array $filters,
        CarbonImmutable $now,
        ?Stage4HistoryDataSourceInterface $source = null,
        ?ChapterAuthority $authority = null,
    ): array {
        $src = $source ?? $this->defaultSource;
        $fromUtc = CarbonImmutable::parse((string) $filters['date_from'], 'Asia/Manila')->startOfDay()->utc();
        $untilUtc = CarbonImmutable::parse((string) $filters['date_to'], 'Asia/Manila')->addDay()->startOfDay()->utc();

        $allAdjs = $src->adjs($chapterId);
        $allApprovals = $src->adjApprovals($chapterId);
        $approvalsByAdj = [];
        foreach ($allApprovals as $app) {
            $approvalsByAdj[(string) $app['adj_id']][] = $app;
        }

        $adjs = [];
        $gov06Approvals = [];
        foreach ($allAdjs as $adj) {
            $updated = $adj['updated_at'] ?? $adj['posted_at'] ?? $adj['created_at'] ?? null;
            if (! Stage4Value::inOptionalPeriod($updated, $fromUtc, $untilUtc)) {
                continue;
            }
            $adjId = (string) $adj['id'];
            $adjApps = $approvalsByAdj[$adjId] ?? [];
            $adjs[] = [
                'id' => $adjId,
                'adj_kind' => (string) $adj['adj_kind'],
                'reference_number' => $adj['reference_number'] ?? null,
                'status' => (string) $adj['status'],
                'reason' => mb_substr(mb_trim((string) ($adj['reason'] ?? '')), 0, 500),
                'prepared_by' => $this->normalizeActor($adj, 'prepared_by'),
                'affected_custodian_user_ids' => array_values($adj['affected_custodian_user_ids'] ?? []),
                'material_version' => (int) ($adj['material_version'] ?? 1),
                'approval_route' => $this->projectApprovalRoute($authority, $adj, $adjApps),
                'posted_at' => ($adj['posted_at'] ?? null) !== null ? Stage4Value::instant($adj['posted_at']) : null,
                'updated_at' => Stage4Value::instant($updated),
                'quarantine_dispositions' => array_values($adj['quarantine_dispositions'] ?? []),
            ];

            foreach ($adjApps as $app) {
                $slot = (string) ($app['slot'] ?? '');
                if (in_array($slot, ['chapter_head', 'finance', 'independent_co_approver'], true)) {
                    $gov06Approvals[] = [
                        'adj_id' => $adjId,
                        'material_version' => (int) ($app['material_version'] ?? $adj['material_version'] ?? 1),
                        'slot' => $slot,
                        'actor_id' => (string) $app['actor_id'],
                        'approved_at' => Stage4Value::instant($app['approved_at'] ?? null),
                    ];
                }
            }
        }

        $physicalCounts = array_values(array_filter(
            $src->boothCounts($chapterId),
            fn (array $c): bool => Stage4Value::inOptionalPeriod($c['counted_at'] ?? null, $fromUtc, $untilUtc),
        ));
        $physicalCounts = array_map(fn (array $c): array => [
            'id' => (string) $c['id'],
            'booth_id' => (string) $c['booth_id'],
            'counted_at' => Stage4Value::instant($c['counted_at'] ?? null),
            'recorded_by' => (string) $c['recorded_by'],
            'lines' => array_values($c['lines'] ?? []),
        ], $physicalCounts);

        $supplierFollowups = array_values(array_filter(
            $src->supplierFollowups($chapterId),
            fn (array $f): bool => Stage4Value::inOptionalPeriod($f['updated_at'] ?? null, $fromUtc, $untilUtc),
        ));
        $supplierFollowups = array_map(fn (array $f): array => [
            'id' => (string) $f['id'],
            'kind' => (string) $f['kind'],
            'adj_id' => $f['adj_id'] ?? null,
            'obligation_id' => $f['obligation_id'] ?? null,
            'repf_id' => $f['repf_id'] ?? null,
            'po_id' => $f['po_id'] ?? null,
            'status' => (string) $f['status'],
            'prepared_by' => (string) $f['prepared_by'],
            'updated_at' => Stage4Value::instant($f['updated_at'] ?? null),
            'last_contact' => $f['last_contact'] ?? null,
            'resolution' => $f['resolution'] ?? null,
        ], $supplierFollowups);

        $ipcHistory = $this->loadLockedIpcHistory($chapterId, $fromUtc, $untilUtc);

        return [
            'adjs' => $adjs,
            'gov06_approvals' => $gov06Approvals,
            'physical_counts' => $physicalCounts,
            'supplier_followups' => $supplierFollowups,
            'ipc_count_history' => $ipcHistory,
            'generated_at' => RepfResource::instant($now),
        ];
    }

    /** @param list<array<string, mixed>> $currentApprovals */
    private function detectHeadFinanceOverlap(array $currentApprovals, array $filledSlots): bool
    {
        if (isset($filledSlots['independent_co_approver'])) {
            return true;
        }
        $headActor = null;
        $finActor = null;
        foreach ($currentApprovals as $app) {
            $actorId = (string) ($app['actor']['user_id'] ?? '');
            if (($app['slot'] ?? null) === 'chapter_head') {
                $headActor = $actorId;
            } elseif (($app['slot'] ?? null) === 'finance') {
                $finActor = $actorId;
            }
        }

        return $headActor !== null && $finActor !== null && $headActor === $finActor;
    }

    private function canViewRelatedRecord(
        ChapterAuthority $authority,
        string $chapterId,
        string $kind,
        string $id,
        bool $lock,
    ): bool {
        return match ($kind) {
            'booth' => ($booth = Booth::where('chapter_id', $chapterId)->whereKey($id)->when($lock, fn ($q) => $q->sharedLock())->first()) !== null
                && $authority->canReadBooth($booth, 'booths.read'),
            'internal_rf' => ($rf = InternalRf::where('chapter_id', $chapterId)->whereKey($id)->when($lock, fn ($q) => $q->sharedLock())->first()) !== null
                && $authority->allows('rf.read') && $authority->canReadRf($rf),
            'sales_order' => $authority->allows('sales_orders.read')
                && SalesOrder::where('chapter_id', $chapterId)->whereKey($id)->when($lock, fn ($q) => $q->sharedLock())->exists(),
            'customer_release' => $authority->allows('customer_releases.read')
                && CustomerRelease::where('chapter_id', $chapterId)->whereKey($id)->when($lock, fn ($q) => $q->sharedLock())->exists(),
            'payment' => $authority->allows('payments.read')
                && Payment::where('chapter_id', $chapterId)->whereKey($id)->when($lock, fn ($q) => $q->sharedLock())->exists(),
            'repf' => $authority->allows('repf.read')
                && Repf::where('chapter_id', $chapterId)->whereKey($id)->when($lock, fn ($q) => $q->sharedLock())->exists(),
            'purchase_order' => $authority->allows('po.read')
                && PurchaseOrder::where('chapter_id', $chapterId)->whereKey($id)->when($lock, fn ($q) => $q->sharedLock())->exists(),
            'adj' => $authority->allows('adjs.read')
                && (! Schema::hasTable('adjs') || DB::table('adjs')->where('chapter_id', $chapterId)->where('id', $id)->exists()),
            'financial_resolution' => $authority->allows('financial_resolutions.read')
                && (! Schema::hasTable('financial_resolutions') || DB::table('financial_resolutions')->where('chapter_id', $chapterId)->where('id', $id)->exists()),
            'supplier_followup' => $authority->allows('supplier_followups.read')
                && (! Schema::hasTable('supplier_followups') || DB::table('supplier_followups')->where('chapter_id', $chapterId)->where('id', $id)->exists()),
            default => false,
        };
    }

    /** @return array<string, array{repf: list<string>, po: list<string>}> */
    private function openLinkedProcurementBySo(string $chapterId): array
    {
        if (! Schema::hasTable('repf_lines') || ! Schema::hasColumn('repf_lines', 'so_id')) {
            return [];
        }

        $bySo = [];
        $openRepfs = DB::table('repf_lines as rl')
            ->join('repfs as r', 'r.id', '=', 'rl.repf_id')
            ->where('r.chapter_id', $chapterId)
            ->whereNotNull('rl.so_id')
            ->whereNotIn('r.status', ['canceled', 'rejected', 'ordered', 'closed'])
            ->get(['rl.so_id', 'r.id']);
        foreach ($openRepfs as $row) {
            $bySo[(string) $row->so_id]['repf'][] = (string) $row->id;
            $bySo[(string) $row->so_id]['po'] ??= [];
        }

        if (Schema::hasTable('purchase_order_lines')) {
            $openPos = DB::table('purchase_order_lines as pol')
                ->join('purchase_orders as po', 'po.id', '=', 'pol.po_id')
                ->join('repf_lines as rl', 'rl.id', '=', 'pol.repf_line_id')
                ->where('po.chapter_id', $chapterId)
                ->whereNotNull('rl.so_id')
                ->whereNotIn('po.status', ['canceled', 'rejected', 'closed', 'closed_short', 'completed', 'receiving_complete'])
                ->get(['rl.so_id', 'po.id']);
            foreach ($openPos as $row) {
                $bySo[(string) $row->so_id]['repf'] ??= [];
                $bySo[(string) $row->so_id]['po'][] = (string) $row->id;
            }
        }

        return $bySo;
    }

    /** @return list<array<string, mixed>> */
    private function loadLockedIpcHistory(string $chapterId, CarbonImmutable $fromUtc, CarbonImmutable $untilUtc): array
    {
        if (! Schema::hasTable('opening_counts') || ! Schema::hasTable('opening_count_lines')) {
            return [];
        }

        $ipcs = DB::table('opening_counts')
            ->where('chapter_id', $chapterId)
            ->whereNotNull('authorized_at')
            ->where('authorized_at', '>=', $fromUtc->format('Y-m-d H:i:s'))
            ->where('authorized_at', '<', $untilUtc->format('Y-m-d H:i:s'))
            ->orderBy('authorized_at')
            ->orderBy('id')
            ->get();
        if ($ipcs->isEmpty()) {
            return [];
        }

        $dbLines = DB::table('opening_count_lines')
            ->whereIn('ipc_id', $ipcs->pluck('id')->all())
            ->orderBy('id')
            ->get()
            ->groupBy('ipc_id');

        $out = [];
        foreach ($ipcs as $ipc) {
            $material = is_string($ipc->material_json ?? null) ? json_decode($ipc->material_json, true) : null;
            $counts = is_string($ipc->counts_json ?? null) ? json_decode($ipc->counts_json, true) : [];
            $ipcLines = [];
            foreach (($material['lines'] ?? null) ?: [] as $ml) {
                $ipcLines[] = [
                    'line_id' => (string) ($ml['id'] ?? $ml['line_id'] ?? ''),
                    'variant_id' => (string) ($ml['variant_id'] ?? ''),
                    'historical_variant_label' => (string) ($ml['historical_variant_label'] ?? $ml['variant_label'] ?? 'Variant'),
                    'location_id' => (string) ($ml['location_id'] ?? ''),
                    'unit' => (string) ($ml['unit'] ?? $ml['unit_id'] ?? 'EA'),
                ];
            }
            if ($ipcLines === []) {
                foreach ($dbLines->get($ipc->id, collect()) as $l) {
                    $ipcLines[] = [
                        'line_id' => (string) $l->id,
                        'variant_id' => (string) $l->variant_id,
                        'historical_variant_label' => (string) ($l->lot_code ?: 'Variant'),
                        'location_id' => (string) $l->location_id,
                        'unit' => (string) $l->unit_id,
                    ];
                }
            }
            $out[] = [
                'id' => (string) $ipc->id,
                'reference' => $ipc->ipc_number ?? null,
                'revision' => max(1, (int) ($ipc->revision ?? 1)),
                'material_version' => max(1, (int) ($ipc->material_version ?? 1)),
                'state' => strtolower((string) $ipc->status),
                'counts' => is_array($counts) ? array_values($counts) : [],
                'lines' => $ipcLines,
            ];
        }

        return $out;
    }

    /** @return array<string, mixed> */
    private function normalizeActor(array $row, string $key = 'actor'): array
    {
        $actor = $row[$key] ?? null;
        if (is_array($actor) && isset($actor['user_id'])) {
            return $actor;
        }
        $userId = (string) ($row['actor_id'] ?? $row['actor_user_id'] ?? $actor ?? '');
        $user = $userId !== '' ? User::find($userId) : null;

        return [
            'user_id' => $userId,
            'display_name' => (string) ($user?->name ?? 'Chapter Officer'),
        ];
    }
}
