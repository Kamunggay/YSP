<?php

namespace App\Services\Sales;

use App\Exceptions\ContractException;
use App\Http\Requests\OpeningDraftInput;
use App\Http\Requests\RepfInput;
use App\Http\Requests\SalesOrderInput;
use App\Http\Resources\BuyerResource;
use App\Http\Resources\PurchaseOrderResource;
use App\Http\Resources\RepfResource;
use App\Http\Resources\SalesOrderCommunicationResource;
use App\Http\Resources\SalesOrderResource;
use App\Models\ActionReceipt;
use App\Models\Buyer;
use App\Models\CatalogueItem;
use App\Models\CatalogueUnit;
use App\Models\CatalogueVariant;
use App\Models\EvidenceRecord;
use App\Models\FinancialResolutionObligation;
use App\Models\PolicyRecord;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Models\Repf;
use App\Models\RepfLine;
use App\Models\SalesOrder;
use App\Models\SalesOrderCommunication;
use App\Models\SalesOrderHistory;
use App\Models\SalesOrderLine;
use App\Models\SalesOrderVersion;
use App\Models\SoReservationLotInterval;
use App\Models\SoStockReservation;
use App\Models\Stage2RecordHistory;
use App\Models\User;
use App\Services\Authority\ChapterAuthority;
use App\Services\Evidence\Participants\CheckEvidenceBindingParticipant;
use App\Services\Notifications\DomainNotificationOutboxService;
use App\Services\Sales\Participants\ReserveSoStockParticipantInterface;
use App\Services\Shared\BcMath;
use App\Services\Shared\CanonicalJson;
use App\Services\Shared\ReferenceSequenceService;
use App\Services\Shared\SnapshotPage;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

final class SalesOrderWorkflow
{
    public const ACTIONS = [
        'createSalesOrder' => 'sales_orders.manage',
        'replaceSalesOrder' => 'sales_orders.manage',
        'submitSalesOrder' => 'sales_orders.manage',
        'reviewSalesOrder' => 'sales_orders.review',
        'reviseSalesOrder' => 'sales_orders.manage',
        'reserveSalesOrderStock' => 'sales_orders.reserve',
        'recordSalesOrderAcceptance' => 'sales_orders.manage',
        'recordSalesOrderCommunication' => 'sales_orders.manage',
        'cancelSalesOrder' => 'sales_orders.cancel',
    ];

    private const OPEN_REPF_STATUSES = ['draft', 'pending_budget_review', 'held', 'returned_for_revision', 'approved', 'partially_ordered'];

    private const OPEN_PO_STATUSES = ['draft', 'pending_approval', 'returned_for_revision', 'issued', 'partially_received'];

    public function __construct(
        private readonly ReferenceSequenceService $sequences,
        private readonly ReserveSoStockParticipantInterface $reserveParticipant,
        private readonly CheckEvidenceBindingParticipant $evidence,
        private readonly SoDemandTransitionService $transitions,
        private readonly DomainNotificationOutboxService $outbox,
    ) {}

    private const PICKER_ACTIONS = [
        'review' => 'sales_orders.review',
        'reserve' => 'sales_orders.reserve',
        'acceptance' => 'sales_orders.manage',
        'invoice' => 'sales_invoices.manage',
        'payment' => 'payments.submit',
        'customer_release' => 'customer_releases.prepare',
        'cancel' => 'sales_orders.cancel',
    ];

    public function list(Request $request, string $chapterId): JsonResponse
    {
        $authority = $request->attributes->get(ChapterAuthority::class);
        $selectors = RepfInput::selectors($request, ['limit', 'cursor', 'q', 'status', 'buyer_id', 'eligible_for']);
        $limit = $this->parseLimit($selectors['limit'] ?? null);
        $search = $this->parseSearch($selectors['q'] ?? null);

        $status = $selectors['status'] ?? null;
        if ($status !== null && ! in_array($status, SalesOrderInput::STATUSES, true)) {
            throw new ContractException(400, 'invalid_selector', 'Unsupported status selector.');
        }

        $buyerId = isset($selectors['buyer_id']) ? OpeningDraftInput::requireUuid($selectors['buyer_id'], 'buyer_id') : null;
        $eligibleFor = $selectors['eligible_for'] ?? null;
        if ($eligibleFor !== null && ! in_array($eligibleFor, SalesOrderInput::ELIGIBLE_FOR, true)) {
            throw new ContractException(400, 'invalid_selector', 'Unsupported eligible_for selector.');
        }

        $query = SalesOrder::where('chapter_id', $authority->chapter->id)
            ->with(['preparer', 'reviewer', 'canceler', 'lines', 'soReservations.intervals', 'financialResolutionObligations'])
            ->orderByDesc('created_at')
            ->orderBy('id');

        if ($status !== null) {
            $query->whereIn('status', match ($status) {
                'draft' => ['draft', 'DRAFT'],
                'pending_review' => ['pending_review', 'SUBMITTED'],
                'returned_for_revision' => ['returned_for_revision', 'RETURNED'],
                'approved' => ['approved', 'APPROVED'],
                'partially_fulfilled' => ['partially_fulfilled', 'PARTIALLY_FULFILLED'],
                'fulfilled' => ['fulfilled', 'FULFILLED'],
                'canceled' => ['canceled', 'CANCELLED', 'CANCELED'],
                'closed' => ['closed', 'CLOSED'],
                default => [$status],
            });
        }
        if ($buyerId !== null) {
            $query->where('buyer_id', $buyerId);
        }

        $allowed = $eligibleFor === null || $authority->allows(self::PICKER_ACTIONS[$eligibleFor]);
        if ($allowed && $eligibleFor === 'invoice' && Schema::hasTable('sales_invoices')) {
            $query->whereNotExists(fn ($invoices) => $invoices->selectRaw('1')->from('sales_invoices')
                ->whereColumn('sales_invoices.chapter_id', 'sales_orders.chapter_id')
                ->whereColumn('sales_invoices.so_id', 'sales_orders.id'));
        }

        $rows = $query->sharedLock()->get();
        $reserveCredit = collect();
        if ($allowed && $eligibleFor === 'reserve' && Schema::hasTable('payment_credit_allocations')) {
            $expiredLineIds = $rows->flatMap(fn (SalesOrder $so) => $so->lines
                ->where('demand_state', 'payment_hold_reservation_expired')->pluck('id'));
            $reserveCredit = DB::table('payment_credit_allocations')->where('chapter_id', $authority->chapter->id)
                ->whereIn('so_line_id', $expiredLineIds)->whereRaw('amount_php > consumed_release_coverage_php')
                ->selectRaw('so_line_id, SUM(amount_php - consumed_release_coverage_php) AS remaining_credit')
                ->groupBy('so_line_id')->pluck('remaining_credit', 'so_line_id');
        }

        $items = [];
        foreach ($allowed ? $rows : [] as $so) {
            if ($eligibleFor !== null && ! $this->isEligibleFor($so, $eligibleFor, $authority->membership->user_id, $reserveCredit)) {
                continue;
            }
            if ($search !== null && ! $this->matchesSearch($so, $search)) {
                continue;
            }
            $items[] = SalesOrderResource::serialize($so, $authority);
        }

        $snapshotVersion = max(1, (int) $authority->chapter->version + (int) $rows->sum(fn (SalesOrder $so) => (int) $so->version));

        return SnapshotPage::response(
            $request,
            $authority->chapter->id,
            'sales-orders:list',
            ['q' => $search, 'status' => $status, 'buyer_id' => $buyerId, 'eligible_for' => $eligibleFor],
            $limit,
            $selectors['cursor'] ?? null,
            $items,
            $snapshotVersion,
        );
    }

    public function show(Request $request, string $chapterId, string $soId): JsonResponse
    {
        RepfInput::selectors($request);
        $so = $this->findSo($request, $soId, lock: 'shared');
        $authority = $request->attributes->get(ChapterAuthority::class);

        return response()->json(['data' => SalesOrderResource::serialize($so, $authority)]);
    }

    public function listHistory(Request $request, string $chapterId, string $soId): JsonResponse
    {
        $selectors = RepfInput::selectors($request, ['limit', 'cursor']);
        $limit = $this->parseLimit($selectors['limit'] ?? null);
        $so = $this->findSo($request, $soId, lock: 'shared');
        $authority = $request->attributes->get(ChapterAuthority::class);

        $rows = SalesOrderHistory::where('chapter_id', $authority->chapter->id)
            ->where('so_id', $so->id)
            ->orderByDesc('version')
            ->orderBy('id')
            ->sharedLock()
            ->get();

        $items = $rows->map(fn (SalesOrderHistory $entry) => [
            'id' => $entry->id,
            'version' => (int) $entry->version,
            'material_version' => (int) $entry->material_version,
            'action' => $entry->action,
            'from_status' => $entry->from_status,
            'to_status' => $entry->to_status,
            'actor' => $entry->actor_json,
            'reason' => $entry->reason,
            'so_reference' => $entry->so_reference,
            'occurred_at' => RepfResource::instant($entry->recorded_at),
        ])->values()->all();

        $snapshotVersion = max(1, (int) $so->version + $rows->count());

        return SnapshotPage::response(
            $request,
            $authority->chapter->id,
            "sales-order-history:{$so->id}",
            [],
            $limit,
            $selectors['cursor'] ?? null,
            $items,
            $snapshotVersion,
        );
    }

    public function readVersion(Request $request, string $chapterId, string $soId, string $version): JsonResponse
    {
        RepfInput::selectors($request);
        $ver = OpeningDraftInput::requireRevision($version);
        $so = $this->findSo($request, $soId, lock: 'shared');
        $authority = $request->attributes->get(ChapterAuthority::class);

        $snapshot = SalesOrderVersion::where('chapter_id', $authority->chapter->id)
            ->where('so_id', $so->id)
            ->where('version', $ver)
            ->sharedLock()
            ->first();

        if (! $snapshot) {
            throw new ContractException(404, 'resource_not_found', 'Sales Order version snapshot not found.');
        }

        return response()->json(['data' => SalesOrderResource::redactEvidence($snapshot->snapshot_json, $authority)]);
    }

    public function listCommunications(Request $request, string $chapterId, string $soId): JsonResponse
    {
        $selectors = RepfInput::selectors($request, ['limit', 'cursor']);
        $limit = $this->parseLimit($selectors['limit'] ?? null);
        $so = $this->findSo($request, $soId, lock: 'shared');
        $authority = $request->attributes->get(ChapterAuthority::class);

        $rows = SalesOrderCommunication::where('chapter_id', $authority->chapter->id)
            ->where('so_id', $so->id)
            ->orderByDesc('communicated_at')
            ->orderBy('id')
            ->sharedLock()
            ->get();

        $items = $rows->map(fn (SalesOrderCommunication $c) => SalesOrderCommunicationResource::serialize($c))->values()->all();
        $snapshotVersion = max(1, (int) $so->version + $rows->count());

        return SnapshotPage::response(
            $request,
            $authority->chapter->id,
            "sales-order-comms:{$so->id}",
            [],
            $limit,
            $selectors['cursor'] ?? null,
            $items,
            $snapshotVersion,
        );
    }

    public function related(Request $request, string $chapterId, string $soId): JsonResponse
    {
        $selectors = RepfInput::selectors($request, ['limit', 'cursor']);
        $limit = $this->parseLimit($selectors['limit'] ?? null);
        $so = $this->findSo($request, $soId, lock: 'shared');
        $authority = $request->attributes->get(ChapterAuthority::class);
        $chapter = $authority->chapter->id;

        $records = [];

        $buyer = Buyer::where('chapter_id', $chapter)->whereKey($so->buyer_id)->sharedLock()->first();
        if ($buyer) {
            $records[] = [
                'kind' => 'buyer',
                'id' => $buyer->id,
                'so_line_id' => null,
                'reference' => $buyer->member_reference,
                'material_version' => max(1, (int) ($buyer->material_version ?? 1)),
                'state' => $buyer->status ?? 'active',
                'linked_demand_canceled' => false,
            ];
        }

        foreach ($so->soReservations as $res) {
            $records[] = [
                'kind' => 'so_reservation',
                'id' => $res->id,
                'so_line_id' => $res->so_line_id,
                'reference' => $so->so_reference,
                'material_version' => max(1, (int) $res->version),
                'state' => $res->status,
                'linked_demand_canceled' => $so->status === 'canceled',
            ];
        }

        if (Schema::hasTable('repf_lines') && Schema::hasColumn('repf_lines', 'so_id')) {
            $repfLinks = RepfLine::where('so_id', $so->id)
                ->join('repfs', 'repfs.id', '=', 'repf_lines.repf_id')
                ->where('repfs.chapter_id', $chapter)
                ->orderBy('repfs.id')
                ->orderBy('repf_lines.id')
                ->sharedLock()
                ->get([
                    'repfs.id as repf_id',
                    'repf_lines.so_line_id as so_line_id',
                    'repfs.repf_reference as repf_reference',
                    'repfs.material_version as material_version',
                    'repfs.status as state',
                    'repf_lines.linked_demand_canceled as line_canceled',
                    'repfs.linked_demand_canceled as header_canceled',
                ]);
            foreach ($repfLinks as $link) {
                $records[] = [
                    'kind' => 'repf',
                    'id' => $link->repf_id,
                    'so_line_id' => $link->so_line_id,
                    'reference' => $link->repf_reference,
                    'material_version' => max(1, (int) $link->material_version),
                    'state' => $link->state,
                    'linked_demand_canceled' => (bool) ($link->line_canceled || $link->header_canceled),
                ];
            }
        }

        if (Schema::hasTable('purchase_order_lines') && Schema::hasColumn('purchase_order_lines', 'so_id')) {
            $poLinks = PurchaseOrderLine::where('purchase_order_lines.so_id', $so->id)
                ->join('purchase_orders', 'purchase_orders.id', '=', 'purchase_order_lines.po_id')
                ->where('purchase_orders.chapter_id', $chapter)
                ->orderBy('purchase_orders.id')
                ->orderBy('purchase_order_lines.id')
                ->sharedLock()
                ->get([
                    'purchase_orders.id as po_id',
                    'purchase_order_lines.so_line_id as so_line_id',
                    'purchase_orders.po_reference as po_reference',
                    'purchase_orders.material_version as material_version',
                    'purchase_orders.status as state',
                    'purchase_order_lines.linked_demand_canceled as line_canceled',
                    'purchase_orders.linked_demand_canceled as header_canceled',
                ]);
            foreach ($poLinks as $link) {
                $records[] = [
                    'kind' => 'purchase_order',
                    'id' => $link->po_id,
                    'so_line_id' => $link->so_line_id,
                    'reference' => $link->po_reference,
                    'material_version' => max(1, (int) $link->material_version),
                    'state' => $link->state,
                    'linked_demand_canceled' => (bool) ($link->line_canceled || $link->header_canceled),
                ];
            }
        }

        foreach ($so->financialResolutionObligations as $obl) {
            $records[] = [
                'kind' => 'financial_resolution_obligation',
                'id' => $obl->id,
                'so_line_id' => $obl->so_line_id,
                'reference' => null,
                'material_version' => 1,
                'state' => $obl->status ?? 'pending_stage4_resolution',
                'linked_demand_canceled' => (bool) $obl->linked_demand_canceled,
            ];
        }

        foreach ([
            ['table' => 'sales_invoices', 'kind' => 'sales_invoice', 'default_state' => 'issued', 'canceled_on_so' => true],
            ['table' => 'payments', 'kind' => 'payment', 'default_state' => 'pending_verification', 'canceled_on_so' => false],
            ['table' => 'customer_releases', 'kind' => 'customer_release', 'default_state' => 'prepared', 'canceled_on_so' => true],
        ] as $spec) {
            if (! Schema::hasTable($spec['table']) || ! Schema::hasColumn($spec['table'], 'so_id')) {
                continue;
            }
            $rows = DB::table($spec['table'])
                ->where('chapter_id', $chapter)
                ->where('so_id', $so->id)
                ->orderBy('created_at')
                ->orderBy('id')
                ->sharedLock()
                ->get();
            foreach ($rows as $row) {
                $ref = match ($spec['kind']) {
                    'sales_invoice' => $row->si_reference ?? null,
                    'payment' => $row->or_reference ?? ($row->channel_transaction_reference ?? null),
                    'customer_release' => $row->dr_reference ?? null,
                };
                $records[] = [
                    'kind' => $spec['kind'],
                    'id' => (string) $row->id,
                    'so_line_id' => null,
                    'reference' => is_string($ref) && $ref !== '' ? $ref : null,
                    'material_version' => max(1, (int) ($row->material_version ?? $row->version ?? 1)),
                    'state' => (string) ($row->status ?? $spec['default_state']),
                    'linked_demand_canceled' => $spec['canceled_on_so'] && $so->status === 'canceled',
                ];
            }
        }

        $snapshotVersion = max(1, (int) $so->version + count($records));

        return SnapshotPage::response(
            $request,
            $chapter,
            "sales-order-related:{$so->id}",
            [],
            $limit,
            $selectors['cursor'] ?? null,
            $records,
            $snapshotVersion,
        );
    }

    public function print(Request $request, string $chapterId, string $soId): Response
    {
        RepfInput::selectors($request);
        $so = $this->findSo($request, $soId, lock: 'shared');
        $authority = $request->attributes->get(ChapterAuthority::class);
        $chapterLabel = $authority->chapter->name ?: $authority->chapter->code;
        $serialized = SalesOrderResource::serialize($so);

        return response()
            ->view('sales.order-print', ['chapter' => $chapterLabel, 'so' => $serialized])
            ->header('Content-Type', 'text/html; charset=UTF-8')
            ->header('Cache-Control', 'no-store')
            ->header('Content-Security-Policy', "default-src 'none'; style-src 'unsafe-inline'; frame-ancestors 'none'; base-uri 'none'; form-action 'none'")
            ->header('X-Content-Type-Options', 'nosniff');
    }

    public function mutate(Request $request, string $chapterId, ?string $id, string $operation, string $key, array $input): JsonResponse
    {
        if ($id !== null) {
            $id = OpeningDraftInput::requireUuid($id, 'sales order identifier');
        }

        $authority = $request->attributes->get(ChapterAuthority::class);
        $chapter = $authority->chapter->id;
        $actor = $request->user();
        $scope = [
            'chapter_id' => $chapter,
            'user_id' => $actor->id,
            'operation' => $operation,
            'key' => $key,
            'evidence_scope' => '',
        ];
        $fingerprint = CanonicalJson::sha256([$id, $input]);
        $receipts = ActionReceipt::where($scope);

        if ($existing = (clone $receipts)->first()) {
            return $this->replay($existing, $fingerprint, $authority);
        }

        $before = null;
        try {
            return DB::transaction(function () use (
                $id, $operation, $input, $scope, $fingerprint, $authority, $chapter, $actor, $receipts, &$before
            ): JsonResponse {
                $now = now('UTC');
                $nowImmutable = CarbonImmutable::instance($now)->utc();

                // Lock policies conservatively before acquiring SO/lot locks when policy-checked operations run.
                $policies = in_array($operation, ['createSalesOrder', 'replaceSalesOrder', 'submitSalesOrder', 'reviewSalesOrder'], true)
                    ? PolicyRecord::where('chapter_id', $chapter)
                        ->whereIn('policy_code', ['reference_series', 'so_sales_policy', 'price', 'quantity_scale'])
                        ->orderBy('id')
                        ->sharedLock()
                        ->get()
                    : collect();

                $so = $id === null
                    ? null
                    : SalesOrder::where('chapter_id', $chapter)
                        ->whereKey($id)
                        ->with(['preparer', 'reviewer', 'canceler', 'lines', 'soReservations.intervals', 'financialResolutionObligations'])
                        ->lockForUpdate()
                        ->first();

                if ($id !== null && ! $so) {
                    throw new ContractException(404, 'resource_not_found', 'Sales Order not found.');
                }

                if ($existing = (clone $receipts)->sharedLock()->first()) {
                    return $this->replay($existing, $fingerprint, $authority);
                }

                if ($so !== null) {
                    if (in_array($operation, ['submitSalesOrder', 'recordSalesOrderAcceptance', 'cancelSalesOrder'], true)) {
                        $so->setRelation('lines', $so->lines()->reorder('id')->lockForUpdate()->get()->sortBy('line_number')->values());
                    }
                    $before = SalesOrderResource::serialize($so, $authority);
                    $this->assertVersions($so, $operation, $input, $before);
                    if ($operation === 'recordSalesOrderCommunication' && $so->updated_at !== null) {
                        $soUpdated = CarbonImmutable::parse($so->updated_at)->utc();
                        if ($nowImmutable->lte($soUpdated)) {
                            $nowImmutable = $soUpdated->addMicrosecond();
                            $now = Carbon::instance($nowImmutable);
                        }
                    }
                }

                $responseData = null;
                $responseStatus = $id === null || $operation === 'recordSalesOrderCommunication' ? 201 : 200;
                $resourceKind = 'sales_order';
                $resourceId = '';
                $committedVersion = 1;
                $committedMaterialVersion = 1;

                if ($operation === 'createSalesOrder') {
                    $so = $this->handleCreate($chapter, $actor->id, $input, $now);
                    $resourceId = $so->id;
                    $responseData = SalesOrderResource::serialize($so->fresh(['preparer', 'reviewer', 'canceler', 'lines', 'soReservations.intervals', 'financialResolutionObligations']));
                } elseif ($operation === 'replaceSalesOrder') {
                    $so = $this->handleReplace($so, $chapter, $actor->id, $input, $before, $now);
                    $resourceId = $so->id;
                    $responseData = SalesOrderResource::serialize($so->fresh(['preparer', 'reviewer', 'canceler', 'lines', 'soReservations.intervals', 'financialResolutionObligations']));
                } elseif ($operation === 'submitSalesOrder') {
                    $so = $this->handleSubmit($so, $chapter, $actor->id, $authority, $policies, $input, $before, $nowImmutable);
                    $resourceId = $so->id;
                    $responseData = SalesOrderResource::serialize($so->fresh(['preparer', 'reviewer', 'canceler', 'lines', 'soReservations.intervals', 'financialResolutionObligations']));
                } elseif ($operation === 'reviewSalesOrder') {
                    $so = $this->handleReview($so, $chapter, $actor->id, $policies, $input, $before, $nowImmutable);
                    $resourceId = $so->id;
                    $responseData = SalesOrderResource::serialize($so->fresh(['preparer', 'reviewer', 'canceler', 'lines', 'soReservations.intervals', 'financialResolutionObligations']));
                } elseif ($operation === 'reviseSalesOrder') {
                    $so = $this->handleRevise($so, $chapter, $actor->id, $input, $before, $now);
                    $resourceId = $so->id;
                    $responseData = SalesOrderResource::serialize($so->fresh(['preparer', 'reviewer', 'canceler', 'lines', 'soReservations.intervals', 'financialResolutionObligations']));
                } elseif ($operation === 'reserveSalesOrderStock') {
                    $so = $this->handleReserveStock($so, $chapter, $actor->id, $input, $before, $nowImmutable);
                    $resourceId = $so->id;
                    $responseData = SalesOrderResource::serialize($so->fresh(['preparer', 'reviewer', 'canceler', 'lines', 'soReservations.intervals', 'financialResolutionObligations']));
                } elseif ($operation === 'recordSalesOrderAcceptance') {
                    $so = $this->handleAcceptance($so, $chapter, $actor->id, $input, $before, $nowImmutable);
                    $resourceId = $so->id;
                    $responseData = SalesOrderResource::serialize($so->fresh(['preparer', 'reviewer', 'canceler', 'lines', 'soReservations.intervals', 'financialResolutionObligations']));
                } elseif ($operation === 'recordSalesOrderCommunication') {
                    $comm = $this->handleCommunication($so, $chapter, $actor, $authority, $input, $now);
                    $resourceKind = 'sales_order_communication';
                    $resourceId = $comm->id;
                    $committedVersion = (int) $comm->version;
                    $committedMaterialVersion = (int) $comm->material_version;
                    $responseData = SalesOrderCommunicationResource::serialize($comm);
                } elseif ($operation === 'cancelSalesOrder') {
                    $so = $this->handleCancel($so, $chapter, $actor->id, $input, $before, $nowImmutable);
                    $resourceId = $so->id;
                    $responseData = SalesOrderResource::serialize($so->fresh(['preparer', 'reviewer', 'canceler', 'lines', 'soReservations.intervals', 'financialResolutionObligations']));
                }

                if ($resourceKind === 'sales_order') {
                    $committedVersion = (int) $so->version;
                    $committedMaterialVersion = (int) $so->material_version;
                }
                $operationId = (string) Str::uuid();

                $receiptPayload = ['data' => [
                    'operation_id' => $operationId,
                    'chapter_id' => $chapter,
                    'actor_id' => $actor->id,
                    'operation_name' => $operation,
                    'action_key' => $scope['key'],
                    'resource_kind' => $resourceKind,
                    'resource_id' => $resourceId,
                    'committed_version' => $committedVersion,
                    'committed_material_version' => $committedMaterialVersion,
                    'status_code' => $responseStatus,
                    'committed_at' => $nowImmutable->format('Y-m-d\TH:i:s.u\Z'),
                    'outcome' => 'committed',
                    'result' => $responseData,
                ]];

                ActionReceipt::create($scope + [
                    'id' => $operationId,
                    'fingerprint' => $fingerprint,
                    'status' => $responseStatus,
                    'result' => $receiptPayload,
                ]);

                $this->outbox->recordIntent(
                    'stage3.sales-order.changed.v1',
                    $chapter,
                    $so->id,
                    (int) $so->version,
                    (int) $so->material_version,
                    committedAt: $nowImmutable,
                );

                $out = $resourceKind === 'sales_order'
                    ? SalesOrderResource::redactEvidence($responseData, $authority)
                    : $responseData;

                return response()->json(['data' => $out], $responseStatus, ['X-Action-Replayed' => 'false']);
            });
        } catch (UniqueConstraintViolationException $exception) {
            $existing = (clone $receipts)->sharedLock()->first();
            if ($existing === null) {
                throw $exception;
            }

            return $this->replay($existing, $fingerprint, $authority);
        }
    }

    private function handleCreate(string $chapter, string $actorId, array $input, Carbon $now): SalesOrder
    {
        $buyer = $this->lockActiveBuyer($chapter, $input['buyer_id'], (int) $input['buyer_material_version'], null);
        $lineDefs = $this->validateDraftLines($chapter, $input['lines']);
        $soId = (string) Str::uuid();
        $pickupDeadline = $input['pickup_deadline_at'] ? CarbonImmutable::parse($input['pickup_deadline_at'])->utc() : null;

        $so = SalesOrder::create([
            'id' => $soId,
            'chapter_id' => $chapter,
            'so_number' => 'STAGE3-'.$soId,
            'so_reference' => null,
            'buyer_id' => $buyer->id,
            'buyer_snapshot' => BuyerResource::snapshot($buyer),
            'order_kind' => $input['order_kind'],
            'status' => 'draft',
            'version' => 1,
            'material_version' => 1,
            'order_date' => $now->toDateString(),
            'target_delivery_date' => ($pickupDeadline ?? CarbonImmutable::instance($now)->utc())->toDateString(),
            'pickup_deadline_at' => $pickupDeadline,
            'currency' => 'PHP',
            'gross_total_php' => null,
            'discount_total_php' => null,
            'net_total_php' => null,
            'price_policy_status' => 'unpriced',
            'prepared_by' => $actorId,
            'created_by' => $actorId,
            'financial_resolution_status' => 'none',
            'blocks_so_closure' => false,
            'notes' => $input['notes'],
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        foreach ($lineDefs as $def) {
            SalesOrderLine::create($def + [
                'id' => (string) Str::uuid(),
                'so_id' => $so->id,
                'reserved_quantity' => BcMath::format('0', $def['quantity_scale']),
                'shortage_quantity' => BcMath::format('0', $def['quantity_scale']),
                'accepted_backorder_quantity' => BcMath::format('0', $def['quantity_scale']),
                'fulfilled_quantity' => BcMath::format('0', $def['quantity_scale']),
                'canceled_quantity' => BcMath::format('0', $def['quantity_scale']),
                'backordered_quantity' => 0,
                'delivered_quantity' => 0,
                'demand_state' => 'unsplit',
                'material_version' => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $this->recordVersionAndHistory($so->fresh(['preparer', 'reviewer', 'canceler', 'lines', 'soReservations.intervals', 'financialResolutionObligations']), 'created', null, 'draft', $actorId, null, $now);

        return $so;
    }

    private function handleReplace(SalesOrder $so, string $chapter, string $actorId, array $input, array $before, Carbon $now): SalesOrder
    {
        if (! in_array($so->status, ['draft', 'returned_for_revision'], true)) {
            throw $this->conflict('invalid_transition', 'Only draft or returned Sales Orders can be replaced.', $before);
        }

        $fromStatus = $so->status;
        $buyer = $this->lockActiveBuyer($chapter, $input['buyer_id'], (int) $input['buyer_material_version'], $before);
        $lineDefs = $this->validateDraftLines($chapter, $input['lines']);

        $so->lines()->delete();
        $so->update([
            'buyer_id' => $buyer->id,
            'buyer_snapshot' => BuyerResource::snapshot($buyer),
            'order_kind' => $input['order_kind'],
            'status' => 'draft',
            'version' => (int) $so->version + 1,
            'material_version' => (int) $so->material_version + 1,
            'pickup_deadline_at' => $input['pickup_deadline_at'] ? CarbonImmutable::parse($input['pickup_deadline_at'])->utc() : null,
            'gross_total_php' => null,
            'discount_total_php' => null,
            'net_total_php' => null,
            'price_policy_status' => 'unpriced',
            'so_sales_policy_id' => null,
            'so_sales_policy_version' => null,
            'notes' => $input['notes'],
            'updated_at' => $now,
        ]);

        foreach ($lineDefs as $def) {
            SalesOrderLine::create($def + [
                'id' => (string) Str::uuid(),
                'so_id' => $so->id,
                'reserved_quantity' => BcMath::format('0', $def['quantity_scale']),
                'shortage_quantity' => BcMath::format('0', $def['quantity_scale']),
                'accepted_backorder_quantity' => BcMath::format('0', $def['quantity_scale']),
                'fulfilled_quantity' => BcMath::format('0', $def['quantity_scale']),
                'canceled_quantity' => BcMath::format('0', $def['quantity_scale']),
                'backordered_quantity' => 0,
                'delivered_quantity' => 0,
                'demand_state' => 'unsplit',
                'material_version' => (int) $so->material_version,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $this->recordVersionAndHistory($so->fresh(['preparer', 'reviewer', 'canceler', 'lines', 'soReservations.intervals', 'financialResolutionObligations']), 'replaced', $fromStatus, 'draft', $actorId, null, $now);

        return $so;
    }

    private function handleSubmit(
        SalesOrder $so,
        string $chapter,
        string $actorId,
        ChapterAuthority $authority,
        Collection $policies,
        array $input,
        array $before,
        CarbonImmutable $now,
    ): SalesOrder {
        if ($so->status !== 'draft') {
            throw $this->conflict('invalid_transition', 'Only draft Sales Orders can be submitted.', $before);
        }

        $this->lockActiveBuyer($chapter, $so->buyer_id, (int) ($so->buyer_snapshot['buyer_material_version'] ?? 0), $before);
        $this->validateDraftLines($chapter, $so->lines->toArray(), stored: true);

        $blockers = [];
        $seriesPolicy = $this->findEffectivePolicy($policies, 'reference_series', 'CHAPTER_HEAD', 'SoReferenceSeriesPolicyValue', null, $now, $blockers);
        $salesPolicyRecord = $this->findEffectivePolicy($policies, 'so_sales_policy', 'FINANCE', 'SoSalesPolicyValue', null, $now, $blockers);

        $linePolicies = [];
        foreach ($so->lines as $line) {
            $scalePolicy = $this->findEffectivePolicy($policies, 'quantity_scale', 'CHAPTER_HEAD', 'CatalogueQuantityPolicyValue', $line->variant_id, $now, $blockers);
            $pricePolicy = $this->findEffectivePolicy($policies, 'price', 'FINANCE', 'CataloguePricePolicyValue', $line->variant_id, $now, $blockers);
            $linePolicies[$line->id] = ['scale' => $scalePolicy, 'price' => $pricePolicy];
        }

        if ($blockers !== []) {
            throw new ContractException(
                409,
                'setup_blocked',
                'Required SO reference_series, so_sales_policy, or variant price policy is missing.',
                ['failed_intent_committed' => false, 'current' => null, 'setup_blockers' => array_slice($blockers, 0, 50)]
            );
        }

        $salesRules = $salesPolicyRecord->rules_json;
        if (! $salesRules['allow_custom_pickup_deadline'] && $so->price_policy_status === 'unpriced' && $so->pickup_deadline_at !== null) {
            throw $this->conflict('invalid_transition', 'Custom pickup deadline is disabled by so_sales_policy.', $before);
        }

        $isReviewer = $authority->allows('sales_orders.review');
        $discountCap = $isReviewer ? $salesRules['max_reviewer_discount_percent'] : $salesRules['max_preparer_discount_percent'];
        $reasonAbove = $salesRules['require_reason_above_discount_percent'];

        $grossTotal = BigDecimal::of('0.00');
        $netTotal = BigDecimal::of('0.00');

        foreach ($so->lines as $line) {
            $discount = BigDecimal::of((string) $line->discount_percent);
            if ($discount->compareTo($discountCap) > 0) {
                throw $this->conflict('discount_policy_exceeded', 'Line discount exceeds approved so_sales_policy cap.', $before);
            }
            if ($discount->compareTo($reasonAbove) > 0 && ($line->discount_reason === null || trim($line->discount_reason) === '')) {
                throw $this->conflict('discount_policy_exceeded', 'Discount reason is required above policy threshold.', $before);
            }

            /** @var PolicyRecord $priceRec */
            $priceRec = $linePolicies[$line->id]['price'];
            $approvedUnitPrice = BigDecimal::of((string) $priceRec->rules_json['amount'])->toScale(2, RoundingMode::HalfUp);
            $effectiveUnitPrice = $approvedUnitPrice
                ->multipliedBy(BigDecimal::of('100.00')->minus($discount))
                ->dividedBy('100', 2, RoundingMode::HalfUp);

            $qty = BigDecimal::of((string) $line->ordered_quantity);
            $lineGross = $approvedUnitPrice->multipliedBy($qty)->toScale(2, RoundingMode::HalfUp);
            $lineNet = $effectiveUnitPrice->multipliedBy($qty)->toScale(2, RoundingMode::HalfUp);

            $line->update([
                'approved_unit_price_php' => (string) $approvedUnitPrice,
                'price_policy_id' => $priceRec->aggregate_id ?? $priceRec->id,
                'price_policy_version' => (int) $priceRec->policy_version,
                'effective_unit_price_php' => (string) $effectiveUnitPrice,
                'unit_price' => (string) $effectiveUnitPrice,
                'line_net_php' => (string) $lineNet,
                'line_total' => (string) $lineNet,
                'updated_at' => $now,
            ]);

            $grossTotal = $grossTotal->plus($lineGross);
            $netTotal = $netTotal->plus($lineNet);
        }

        $discountTotal = $grossTotal->minus($netTotal)->toScale(2, RoundingMode::HalfUp);
        $soReference = $so->so_reference ?? $this->sequences->nextReference($chapter, 'SO')['reference'];
        $pickupDeadline = $so->pickup_deadline_at ?? $now->addDays((int) $salesRules['default_pickup_window_days']);

        $so->update([
            'so_reference' => $soReference,
            'status' => 'pending_review',
            'version' => (int) $so->version + 1,
            'material_version' => (int) $so->material_version + 1,
            'pickup_deadline_at' => $pickupDeadline,
            'gross_total_php' => (string) $grossTotal->toScale(2, RoundingMode::HalfUp),
            'discount_total_php' => (string) $discountTotal,
            'net_total_php' => (string) $netTotal->toScale(2, RoundingMode::HalfUp),
            'price_policy_status' => 'bound_from_stage1_price',
            'so_sales_policy_id' => $salesPolicyRecord->aggregate_id ?? $salesPolicyRecord->id,
            'so_sales_policy_version' => (int) $salesPolicyRecord->policy_version,
            'notes' => $input['notes'],
            'updated_at' => $now,
        ]);

        $this->recordVersionAndHistory($so->fresh(['preparer', 'reviewer', 'canceler', 'lines', 'soReservations.intervals', 'financialResolutionObligations']), 'submitted', 'draft', 'pending_review', $actorId, $input['notes'], $now);

        return $so;
    }

    private function handleReview(
        SalesOrder $so,
        string $chapter,
        string $actorId,
        Collection $policies,
        array $input,
        array $before,
        CarbonImmutable $now,
    ): SalesOrder {
        $preparerId = $so->prepared_by ?? $so->created_by;
        if ($actorId === $preparerId) {
            throw new ContractException(
                403,
                'independence_required',
                'GOV-07 requires an independent reviewer distinct from the Sales Order preparer.'
            );
        }

        if ($so->status !== 'pending_review') {
            throw $this->conflict('invalid_transition', 'Only pending_review Sales Orders can be reviewed.', $before);
        }

        $decision = $input['decision'];
        $fromStatus = $so->status;

        if ($decision === 'approve') {
            $blockers = [];
            $salesPolicy = $this->findEffectivePolicy($policies, 'so_sales_policy', 'FINANCE', 'SoSalesPolicyValue', null, $now, $blockers);
            $seriesPolicy = $this->findEffectivePolicy($policies, 'reference_series', 'CHAPTER_HEAD', 'SoReferenceSeriesPolicyValue', null, $now, $blockers);
            foreach ($so->lines as $line) {
                $this->findEffectivePolicy($policies, 'price', 'FINANCE', 'CataloguePricePolicyValue', $line->variant_id, $now, $blockers);
            }
            if ($blockers !== []) {
                throw new ContractException(
                    409,
                    'setup_blocked',
                    'Required setup policies must remain effective during SO approval.',
                    ['failed_intent_committed' => false, 'current' => $before, 'setup_blockers' => array_slice($blockers, 0, 50)]
                );
            }

            $reviewerCap = $salesPolicy->rules_json['max_reviewer_discount_percent'];
            foreach ($so->lines as $line) {
                if (BigDecimal::of((string) $line->discount_percent)->compareTo($reviewerCap) > 0) {
                    throw $this->conflict('discount_policy_exceeded', 'Line discount exceeds reviewer cap.', $before);
                }
            }
        }

        $nextStatus = $decision === 'approve' ? 'approved' : 'returned_for_revision';
        $historyAction = $decision === 'approve' ? 'approved' : 'returned_for_revision';

        $so->update([
            'status' => $nextStatus,
            'approved_by' => $decision === 'approve' ? $actorId : $so->approved_by,
            'reviewed_by' => $actorId,
            'reviewed_at' => $now,
            'review_decision' => $decision,
            'review_reason' => $input['reason'],
            'version' => (int) $so->version + 1,
            'material_version' => (int) $so->material_version + 1,
            'updated_at' => $now,
        ]);

        $this->recordVersionAndHistory($so->fresh(['preparer', 'reviewer', 'canceler', 'lines', 'soReservations.intervals', 'financialResolutionObligations']), $historyAction, $fromStatus, $nextStatus, $actorId, $input['reason'], $now);

        return $so;
    }

    private function handleRevise(SalesOrder $so, string $chapter, string $actorId, array $input, array $before, Carbon $now): SalesOrder
    {
        if ($so->status !== 'returned_for_revision') {
            throw $this->conflict('invalid_transition', 'Only returned_for_revision Sales Orders can be revised.', $before);
        }

        $so->update([
            'status' => 'draft',
            'version' => (int) $so->version + 1,
            'material_version' => (int) $so->material_version + 1,
            'updated_at' => $now,
        ]);

        $this->recordVersionAndHistory($so->fresh(['preparer', 'reviewer', 'canceler', 'lines', 'soReservations.intervals', 'financialResolutionObligations']), 'revised', 'returned_for_revision', 'draft', $actorId, $input['reason'], $now);

        return $so;
    }

    private function handleReserveStock(
        SalesOrder $so,
        string $chapter,
        string $actorId,
        array $input,
        array $before,
        CarbonImmutable $now,
    ): SalesOrder {
        if (! in_array($so->status, ['approved', 'partially_fulfilled'], true)) {
            throw $this->conflict('invalid_transition', 'Stock can only be reserved on approved Sales Orders.', $before);
        }

        $targetsByLine = [];
        if ($input['mode'] === 'targeted') {
            foreach ($input['targets'] as $target) {
                $lineId = $target['so_line_id'];
                if (isset($targetsByLine[$lineId])) {
                    throw $this->conflict('reservation_ineligible', 'Duplicate so_line_id in reservation targets.', $before);
                }
                if (! $so->lines->firstWhere('id', $lineId)) {
                    throw $this->conflict('reservation_ineligible', 'Target so_line_id does not belong to this Sales Order.', $before);
                }
                $targetsByLine[$lineId] = $target['preferred_lot_ids'];
            }
        }

        $participantLines = [];
        foreach ($so->lines as $line) {
            $state = (string) ($line->demand_state ?? 'unsplit');
            if ($input['mode'] === 'targeted') {
                if (! isset($targetsByLine[$line->id])) {
                    continue;
                }
                if (! in_array($state, ['unsplit', 'payment_hold_reservation_expired'], true)) {
                    throw $this->conflict('invalid_transition', 'Target line is not in an unsplit or expired-hold state eligible for stock reservation.', $before);
                }
            } elseif (! in_array($state, ['unsplit', 'payment_hold_reservation_expired'], true)) {
                continue;
            }

            $openQty = $this->openReservationQuantity($line);
            if (! BcMath::isPositive($openQty)) {
                continue;
            }
            $scale = (int) ($line->quantity_scale ?? 0);
            $protectionMode = 'unpaid_rsv01';
            $requestedQty = $openQty;
            $protectedPaymentId = null;

            if ($state === 'payment_hold_reservation_expired') {
                $unitPrice = (string) ($line->effective_unit_price_php ?? '0');
                if (! BcMath::isPositive($unitPrice) || ! Schema::hasTable('payment_credit_allocations')) {
                    throw $this->conflict('reservation_ineligible', 'Expired unpaid reservation requires verified allocated line credit before RSV-09 stock recheck.', $before);
                }
                $unconsumedCredit = '0.00';
                $allocQuery = DB::table('payment_credit_allocations')
                    ->where('chapter_id', $chapter)
                    ->where('so_line_id', $line->id)
                    ->whereRaw('(amount_php - consumed_release_coverage_php) > 0')
                    ->orderBy('created_at')
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();
                foreach ($allocQuery as $alloc) {
                    $remCredit = BcMath::sub((string) $alloc->amount_php, (string) $alloc->consumed_release_coverage_php);
                    if (BcMath::isPositive($remCredit)) {
                        $unconsumedCredit = BcMath::add($unconsumedCredit, $remCredit);
                        $protectedPaymentId ??= isset($alloc->payment_id) ? (string) $alloc->payment_id : null;
                    }
                }
                $maxProtectedQty = (string) BigDecimal::of($unconsumedCredit)->dividedBy($unitPrice, $scale, RoundingMode::Floor);
                if (! BcMath::isPositive($maxProtectedQty)) {
                    throw $this->conflict('reservation_ineligible', 'Expired unpaid reservation requires verified allocated line credit before RSV-09 stock recheck.', $before);
                }
                $requestedQty = BcMath::min($openQty, $maxProtectedQty);
                $protectionMode = 'paid_protected';
            }

            $participantLines[] = [
                'so_line_id' => $line->id,
                'variant_id' => (string) $line->variant_id,
                'unit_id' => (string) $line->unit_id,
                'quantity_scale' => $scale,
                'requested_quantity' => BcMath::format($requestedQty, $scale),
                'protection_mode' => $protectionMode,
                'protected_by_payment_id' => $protectedPaymentId,
                'preferred_lot_ids' => $targetsByLine[$line->id] ?? [],
            ];
        }

        if ($participantLines === []) {
            throw $this->conflict('reservation_ineligible', 'No unreserved open line demand remains for stock reservation.', $before);
        }

        $result = $this->reserveParticipant->reserveSoStock([
            'chapter_id' => $chapter,
            'actor_id' => $actorId,
            'so_id' => $so->id,
            'committed_at' => $now->format('Y-m-d\TH:i:s.u\Z'),
            'lines' => $participantLines,
            'candidate_lots' => [],
        ]);

        if (($result['outcome'] ?? null) !== 'ready') {
            $code = ($result['rejection_code'] ?? '') === 'lot_interval_conflict' ? 'reservation_conflict' : 'reservation_ineligible';
            throw $this->conflict($code, 'Selected stock lots are not eligible or conflict with active intervals.', $before);
        }

        $so->update([
            'version' => (int) $so->version + 1,
            'material_version' => (int) $so->material_version + 1,
            'updated_at' => $now,
        ]);

        $this->recordVersionAndHistory($so->fresh(['preparer', 'reviewer', 'canceler', 'lines', 'soReservations.intervals', 'financialResolutionObligations']), 'stock_reserved', $so->status, $so->status, $actorId, null, $now);

        return $so;
    }

    private function handleAcceptance(
        SalesOrder $so,
        string $chapter,
        string $actorId,
        array $input,
        array $before,
        CarbonImmutable $now,
    ): SalesOrder {
        if (! in_array($so->status, ['approved', 'partially_fulfilled'], true)) {
            throw $this->conflict('invalid_transition', 'Buyer acceptance can only be recorded on approved Sales Orders.', $before);
        }

        $linesById = $so->lines->keyBy('id');
        $seenLines = [];
        foreach ($input['line_decisions'] as $ld) {
            $lid = $ld['so_line_id'];
            if (isset($seenLines[$lid]) || ! $linesById->has($lid)) {
                throw $this->conflict('invalid_transition', 'Invalid or duplicate so_line_id in acceptance decisions.', $before);
            }
            $lineState = (string) ($linesById->get($lid)->demand_state ?? 'unsplit');
            if (! in_array($lineState, SalesOrderLine::ACCEPTANCE_STATES, true)) {
                throw $this->conflict('invalid_transition', 'Line must undergo stock split before recording buyer acceptance.', $before);
            }
            $seenLines[$lid] = $ld;
        }

        // Verify optional so_buyer_acceptance_evidence via Leader's CheckEvidenceBindingParticipant.
        $evidenceBinding = null;
        if ($input['evidence_id'] !== null) {
            $record = EvidenceRecord::where('chapter_id', $chapter)
                ->whereKey($input['evidence_id'])
                ->sharedLock()
                ->first();
            if (! $record) {
                throw $this->conflict('evidence_missing', 'Acceptance evidence record was not found.', $before);
            }
            if ($record->purpose !== 'so_buyer_acceptance_evidence' || $record->record_id !== $so->id) {
                throw $this->conflict('evidence_mismatch', 'Evidence record does not belong to this Sales Order.', $before);
            }
            $blobs = $record->exactVersion($input['evidence_version_id']);
            if ($blobs->isEmpty() || ! $blobs->contains('sha256_hash', $input['evidence_sha256'])) {
                throw $this->conflict('evidence_mismatch', 'Evidence version or attachment SHA-256 mismatch.', $before);
            }
            $bytes = [
                'evidence_id' => $record->id,
                'version_id' => $input['evidence_version_id'],
                'attachments' => $blobs->map(fn ($b) => ['attachment_id' => $b->id, 'sha256' => $b->sha256_hash])->values()->all(),
            ];
            $snapshot = [
                'target' => ['purpose' => 'so_buyer_acceptance_evidence', 'record_id' => $so->id],
                'material_version' => (int) $so->material_version,
                'sha256' => CanonicalJson::sha256($input['line_decisions']),
            ];
            $binding = $this->evidence->recordMatch(
                $chapter,
                $actorId,
                $snapshot,
                $bytes,
                $so->buyer_id,
                (string) ($so->buyer_snapshot['display_name'] ?? 'Buyer'),
                $input['accepted_at'],
                $before
            );
            $evidenceBinding = $binding->match_projection;
        }

        $acceptedAt = CarbonImmutable::parse($input['accepted_at'])->utc();
        $decision = $input['decision'];
        $fromStatus = $so->status;

        $reservationsByLine = SoStockReservation::where('chapter_id', $chapter)
            ->where('so_id', $so->id)
            ->whereIn('so_line_id', array_keys($seenLines))
            ->whereIn('status', ['reserved_unpaid', 'reserved_paid_protected', 'backorder_replenished_protected'])
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->groupBy('so_line_id');

        $hasAvailable = $hasBackorder = $hasDeclined = false;
        foreach ($seenLines as $lineId => $ld) {
            /** @var SalesOrderLine $line */
            $line = $linesById->get($lineId);
            $scale = (int) ($line->quantity_scale ?? 0);
            foreach (['accepted_available_quantity', 'accepted_backorder_quantity', 'declined_quantity'] as $quantity) {
                if (BigDecimal::of($ld[$quantity])->getScale() !== $scale) {
                    throw $this->conflict('invalid_transition', 'Acceptance quantities must match the locked line quantity scale.', $before);
                }
            }
            $accAvail = BcMath::str((string) $ld['accepted_available_quantity']);
            $accBackorder = BcMath::str((string) $ld['accepted_backorder_quantity']);
            $declined = BcMath::str((string) $ld['declined_quantity']);

            $reservations = $reservationsByLine->get($lineId, collect());
            [$unpaid, $protected] = $reservations->partition(fn (SoStockReservation $r) => $r->status === 'reserved_unpaid')->all();
            $unpaidQuantity = $unpaid->reduce(fn (string $total, SoStockReservation $r) => BcMath::add($total, $r->quantity_active), '0');
            $protectedQuantity = $protected->reduce(fn (string $total, SoStockReservation $r) => BcMath::add($total, $r->quantity_active), '0');

            $openQty = BcMath::sub(
                (string) $line->ordered_quantity,
                BcMath::add((string) $line->fulfilled_quantity, (string) $line->canceled_quantity)
            );
            $totalDecided = BcMath::add($accAvail, BcMath::add($accBackorder, $declined));
            if (BcMath::comp($totalDecided, $openQty) !== 0
                || ! BcMath::isPositive($openQty)
                || BcMath::comp($accAvail, $protectedQuantity) < 0
                || BcMath::comp($accAvail, BcMath::add($unpaidQuantity, $protectedQuantity)) > 0
                || BcMath::comp($accAvail, (string) $line->reserved_quantity) > 0
                || BcMath::comp($accBackorder, (string) $line->shortage_quantity) > 0) {
                throw $this->conflict('invalid_transition', 'Acceptance quantities must reconcile with open, reserved and shortage quantities.', $before);
            }

            $hasAvailable = $hasAvailable || BcMath::isPositive($accAvail);
            $hasBackorder = $hasBackorder || BcMath::isPositive($accBackorder);
            $hasDeclined = $hasDeclined || BcMath::isPositive($declined);

            // Release any unpaid reservations when reserved stock is declined.
            $releaseNeeded = BcMath::sub(BcMath::add($unpaidQuantity, $protectedQuantity), $accAvail);
            if (BcMath::isPositive($releaseNeeded)) {
                $this->releaseUnpaidForLine($unpaid, $releaseNeeded, $acceptedAt, 'Buyer declined reserved portion during acceptance.');
            }

            $newReserved = $accAvail;
            $newCanceled = BcMath::add((string) $line->canceled_quantity, $declined);
            $activeOrdered = BcMath::max('0', BcMath::sub((string) $line->ordered_quantity, $newCanceled));
            $effectivePrice = $line->effective_unit_price_php ?? '0.00';
            $newLineNet = (string) BigDecimal::of($activeOrdered)->multipliedBy((string) $effectivePrice)->toScale(2, RoundingMode::HalfUp);

            $nextDemandState = $line->demand_state;
            $rsv01Exp = BcMath::comp($accAvail, $protectedQuantity) > 0 ? $line->rsv_01_expires_at : null;
            $rsv04Exp = $line->rsv_04_funding_expires_at;

            if (! BcMath::isPositive(BcMath::add($accAvail, $accBackorder))) {
                $nextDemandState = 'canceled';
                $rsv01Exp = null;
                $rsv04Exp = null;
            } elseif (BcMath::isPositive($accBackorder)) {
                $sellingAmount = BigDecimal::of($accBackorder)
                    ->multipliedBy((string) ($line->effective_unit_price_php ?? '0.00'))->toScale(2, RoundingMode::HalfUp);
                if ($line->approved_procurement_cost_php === null || $sellingAmount->isLessThan($line->approved_procurement_cost_php)) {
                    $nextDemandState = 'backorder_pending_cost';
                    $rsv04Exp = null;
                } else {
                    $nextDemandState = 'backorder_awaiting_deposit';
                    $rsv04Exp = $acceptedAt->addHours(48);
                }
            } else {
                $rsv04Exp = null;
            }

            $line->update([
                'reserved_quantity' => BcMath::format($newReserved, $scale),
                'shortage_quantity' => BcMath::format($accBackorder, $scale),
                'accepted_backorder_quantity' => BcMath::format($accBackorder, $scale),
                'backordered_quantity' => (float) $accBackorder,
                'canceled_quantity' => BcMath::format($newCanceled, $scale),
                'line_net_php' => $newLineNet,
                'line_total' => $newLineNet,
                'demand_state' => $nextDemandState,
                'rsv_01_expires_at' => $rsv01Exp,
                'rsv_04_funding_expires_at' => $rsv04Exp,
                'updated_at' => $now,
            ]);
        }

        $validDecision = match ($decision) {
            'full' => $hasAvailable && ! $hasBackorder && ! $hasDeclined,
            'partial' => $hasAvailable && ! $hasBackorder && $hasDeclined,
            'backorder' => $hasBackorder,
            'decline' => ! $hasAvailable && ! $hasBackorder && $hasDeclined,
        };
        if (! $validDecision) {
            throw $this->conflict('invalid_transition', 'Line quantities do not match the buyer acceptance decision.', $before);
        }

        $freshLines = $so->lines()->get();
        $netTotal = BigDecimal::of('0.00');
        $anyActive = false;
        foreach ($freshLines as $fl) {
            if ($fl->demand_state !== 'canceled'
                && BcMath::comp((string) $fl->ordered_quantity, BcMath::add((string) $fl->fulfilled_quantity, (string) $fl->canceled_quantity)) > 0) {
                $anyActive = true;
            }
            if ($fl->line_net_php !== null) {
                $netTotal = $netTotal->plus((string) $fl->line_net_php);
            }
        }

        $soCanceled = $fromStatus === 'approved' && ! $anyActive;
        $nextStatus = $soCanceled ? 'canceled' : $fromStatus;
        $userSummary = BuyerResource::actor(User::find($actorId), $actorId);

        $so->update([
            'status' => $nextStatus,
            'net_total_php' => $so->gross_total_php !== null ? (string) $netTotal->toScale(2, RoundingMode::HalfUp) : null,
            'acceptance_summary' => [
                'decision' => $decision,
                'accepted_at' => $acceptedAt->format('Y-m-d\TH:i:s.u\Z'),
                'channel' => $input['channel'],
                'recorded_by' => $userSummary,
                'evidence_binding' => $evidenceBinding,
                'notes' => $input['notes'],
            ],
            'canceled_by' => $soCanceled ? $actorId : $so->canceled_by,
            'canceled_at' => $soCanceled ? $acceptedAt : $so->canceled_at,
            'cancellation_reason' => $soCanceled ? 'Buyer declined partial fulfillment terms (SO-05).' : $so->cancellation_reason,
            'version' => (int) $so->version + 1,
            'material_version' => (int) $so->material_version + 1,
            'updated_at' => $now,
        ]);

        $action = $soCanceled && $decision === 'decline' ? 'acceptance_recorded' : 'acceptance_recorded';
        $this->recordVersionAndHistory($so->fresh(['preparer', 'reviewer', 'canceler', 'lines', 'soReservations.intervals', 'financialResolutionObligations']), $action, $fromStatus, $nextStatus, $actorId, $input['notes'], $now);

        return $so;
    }

    private function handleCommunication(SalesOrder $so, string $chapter, User $actor, ChapterAuthority $authority, array $input, Carbon $now): SalesOrderCommunication
    {
        if ((int) $so->version !== (int) $input['expected_so_version']) {
            throw $this->conflict('version_conflict', 'Sales Order version changed; reload before logging communication.', SalesOrderResource::serialize($so, $authority));
        }

        $communicatedAt = CarbonImmutable::parse($input['communicated_at'])->utc();
        $clearsAlert = $input['purpose'] === 'reservation_expiry_notice'
            && $so->soReservations->contains(fn (SoStockReservation $reservation) => $reservation->status === 'payment_hold_reservation_expired'
                && $reservation->expired_at !== null
                && $reservation->expired_at->lte($communicatedAt));

        $comm = SalesOrderCommunication::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $chapter,
            'so_id' => $so->id,
            'channel' => $input['channel'],
            'purpose' => $input['purpose'],
            'outcome' => $input['outcome'],
            'communicated_at' => $communicatedAt,
            'officer_user_id' => $actor->id,
            'officer_json' => RepfResource::actor($actor),
            'summary' => $input['summary'],
            'next_follow_up_at' => $input['next_follow_up_at'] ? CarbonImmutable::parse($input['next_follow_up_at'])->utc() : null,
            'clears_expiry_alert' => $clearsAlert,
            'version' => 1,
            'material_version' => 1,
            'created_at' => $now,
        ]);

        $seq = ((int) SalesOrderHistory::where('so_id', $so->id)->max('sequence_no')) + 1;
        SalesOrderHistory::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $chapter,
            'so_id' => $so->id,
            'sequence_no' => $seq,
            'version' => (int) $so->version,
            'material_version' => (int) $so->material_version,
            'action' => 'communication_logged',
            'from_status' => $so->status,
            'to_status' => $so->status,
            'actor_json' => RepfResource::actor($actor),
            'reason' => $input['summary'],
            'so_reference' => $so->so_reference,
            'recorded_at' => $now,
        ]);

        return $comm;
    }

    private function handleCancel(
        SalesOrder $so,
        string $chapter,
        string $actorId,
        array $input,
        array $before,
        CarbonImmutable $now,
    ): SalesOrder {
        if (in_array($so->status, ['canceled', 'fulfilled', 'closed'], true)) {
            throw $this->conflict('invalid_transition', 'Terminal Sales Orders cannot be canceled.', $before);
        }

        $cancelableLineIds = $so->lines->reject(fn (SalesOrderLine $line) => $line->demand_state === 'canceled')->pluck('id')->all();
        $targetLineIds = $input['cancel_line_ids'] ?? $cancelableLineIds;
        if (array_diff($targetLineIds, $cancelableLineIds) !== []) {
            throw $this->conflict('invalid_transition', 'Cancel line id must belong to this Sales Order and be active.', $before);
        }

        // Release ONLY unpaid RSV-01 reservations on canceled lines; preserve paid_protected and backorder_replenished_protected.
        $unpaidRes = SoStockReservation::where('chapter_id', $chapter)
            ->where('so_id', $so->id)
            ->whereIn('so_line_id', $targetLineIds)
            ->where('status', 'reserved_unpaid')
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->groupBy('so_line_id');

        $protectedByLine = SoStockReservation::where('chapter_id', $chapter)
            ->where('so_id', $so->id)
            ->whereIn('so_line_id', $targetLineIds)
            ->whereIn('status', ['reserved_paid_protected', 'backorder_replenished_protected'])
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->groupBy('so_line_id');

        // Flag any linked open RepFs and POs with linked_demand_canceled = true (AC-20).
        $repfIdsBySoLine = [];
        $poIdsBySoLine = [];
        if (Schema::hasTable('repf_lines') && Schema::hasColumn('repf_lines', 'so_id')) {
            $openRepfLines = RepfLine::where('so_id', $so->id)
                ->whereIn('so_line_id', $targetLineIds)
                ->where('linked_demand_canceled', false)
                ->whereHas('repf', fn ($q) => $q->where('chapter_id', $chapter)->whereIn('status', self::OPEN_REPF_STATUSES))
                ->orderBy('id')
                ->lockForUpdate()
                ->get();
            if ($openRepfLines->isNotEmpty()) {
                $repfs = Repf::where('chapter_id', $chapter)
                    ->whereIn('id', $openRepfLines->pluck('repf_id')->unique()->all())
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');
                $actor = User::find($actorId);
                $actorSummary = BuyerResource::actor($actor, $actorId);
                foreach ($openRepfLines as $rl) {
                    $rl->update(['linked_demand_canceled' => true, 'linked_demand_canceled_at' => $now]);
                    $repfIdsBySoLine[$rl->so_line_id][] = $rl->repf_id;
                }
                foreach ($repfs as $repf) {
                    $repf->update([
                        'linked_demand_canceled' => true,
                        'linked_demand_canceled_at' => $repf->linked_demand_canceled_at ?? $now,
                        'version' => (int) $repf->version + 1,
                    ]);
                    $histQuery = Stage2RecordHistory::where(['chapter_id' => $chapter, 'record_kind' => 'repf', 'record_id' => $repf->id]);
                    $seq = ((int) $histQuery->max('sequence_no')) + 1;
                    $snapshot = (new RepfResource($repf->fresh(['preparer', 'lines.variant.item', 'lines.unit'])))->resolve();
                    Stage2RecordHistory::create([
                        'id' => (string) Str::uuid(),
                        'chapter_id' => $chapter,
                        'record_kind' => 'repf',
                        'record_id' => $repf->id,
                        'sequence_no' => $seq,
                        'version' => (int) $repf->version,
                        'material_version' => (int) $repf->material_version,
                        'is_version_snapshot' => false,
                        'event_type' => 'linked_demand_canceled',
                        'actor_user_id' => $actorId,
                        'reason' => $input['reason'],
                        'snapshot_json' => $snapshot,
                        'operation_json' => ['actor' => $actorSummary, 'linked_so_id' => $so->id],
                        'recorded_at' => $now,
                    ]);
                    $this->outbox->recordIntent('stage2.repf.changed.v1', $chapter, $repf->id, (int) $repf->version, (int) $repf->material_version);
                }
            }
        }

        if (Schema::hasTable('purchase_order_lines') && Schema::hasColumn('purchase_order_lines', 'so_id')) {
            $linkedPoLines = PurchaseOrderLine::where('so_id', $so->id)
                ->whereIn('so_line_id', $targetLineIds)
                ->whereHas('purchaseOrder', fn ($q) => $q->where('chapter_id', $chapter))
                ->orderBy('id')
                ->lockForUpdate()
                ->get();
            $pos = PurchaseOrder::where('chapter_id', $chapter)
                ->whereIn('id', $linkedPoLines->pluck('po_id')->unique())
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');
            $openPoLines = $linkedPoLines->filter(fn (PurchaseOrderLine $line) => in_array($pos[$line->po_id]->status, self::OPEN_PO_STATUSES, true)
                && ! $line->linked_demand_canceled
                && (! $pos[$line->po_id]->po_reference || BcMath::isPositive((string) $line->outstanding_quantity)));
            // A receipt can finish the PO before cancellation while leaving protected stock.
            foreach ($linkedPoLines as $line) {
                if ($openPoLines->contains($line) || BcMath::isPositive((string) $line->accepted_quantity)) {
                    $poIdsBySoLine[$line->so_line_id][$line->po_id] = $pos[$line->po_id]->repf_id;
                }
            }
            if ($openPoLines->isNotEmpty()) {
                $actor = User::find($actorId);
                $actorSummary = BuyerResource::actor($actor, $actorId);
                foreach ($openPoLines as $pol) {
                    $pol->update(['linked_demand_canceled' => true, 'linked_demand_canceled_at' => $now]);
                }
                foreach ($pos->only($openPoLines->pluck('po_id')->all()) as $po) {
                    $po->update([
                        'linked_demand_canceled' => true,
                        'linked_demand_canceled_at' => $po->linked_demand_canceled_at ?? $now,
                        'version' => (int) $po->version + 1,
                    ]);
                    $histQuery = Stage2RecordHistory::where(['chapter_id' => $chapter, 'record_kind' => 'purchase_order', 'record_id' => $po->id]);
                    $seq = ((int) $histQuery->max('sequence_no')) + 1;
                    $snapshot = PurchaseOrderResource::format(
                        $po->fresh(['repf.preparer', 'preparer', 'lines', 'amendments.proposer', 'amendments.approver']),
                        null,
                        false
                    );
                    Stage2RecordHistory::create([
                        'id' => (string) Str::uuid(),
                        'chapter_id' => $chapter,
                        'record_kind' => 'purchase_order',
                        'record_id' => $po->id,
                        'sequence_no' => $seq,
                        'version' => (int) $po->version,
                        'material_version' => (int) $po->material_version,
                        'is_version_snapshot' => false,
                        'event_type' => 'linked_demand_canceled',
                        'actor_user_id' => $actorId,
                        'reason' => $input['reason'],
                        'snapshot_json' => $snapshot,
                        'operation_json' => ['actor' => $actorSummary, 'linked_so_id' => $so->id],
                        'recorded_at' => $now,
                    ]);
                    $this->outbox->recordIntent('stage2.purchase-order.changed.v1', $chapter, $po->id, (int) $po->version, (int) $po->material_version);
                }
            }
        }

        $receipts = collect();
        $allocations = collect();
        if (Schema::hasTable('payments') && Schema::hasTable('payment_credit_allocations')) {
            $receipts = DB::table('payments')->where('chapter_id', $chapter)
                ->where('so_id', $so->id)->where('status', 'verified')->whereNotNull('or_reference')
                ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $allocations = DB::table('payment_credit_allocations')->where('chapter_id', $chapter)
                ->whereIn('payment_id', $receipts->keys())->orderBy('id')->lockForUpdate()->get();
        }

        $fundedObligationCreated = false;
        $remainingCredit = [];
        if ($receipts->isNotEmpty()) {
            $allocationsByPayment = $allocations->groupBy('payment_id');
            $priorObligations = FinancialResolutionObligation::where('chapter_id', $chapter)
                ->where('so_id', $so->id)->where('kind', 'funded_so_cancellation')
                ->orderBy('id')->lockForUpdate()->get()->groupBy(fn (FinancialResolutionObligation $obligation) => $obligation->or_ids[0] ?? '');
            foreach ($receipts as $paymentId => $receipt) {
                $paymentAllocations = $allocationsByPayment->get($paymentId, collect());
                $recorded = $priorObligations->get($receipt->id, collect());
                $remaining = BcMath::sub((string) $receipt->amount_php, BcMath::add(
                    $this->sumCancellationAmounts($paymentAllocations, 'consumed_release_coverage_php'),
                    $this->sumCancellationAmounts($recorded, 'amount_php')
                ));
                $unallocated = BcMath::sub((string) $receipt->amount_php, BcMath::add(
                    $this->sumCancellationAmounts($paymentAllocations, 'amount_php'),
                    $this->sumCancellationAmounts($recorded->whereNull('so_line_id'), 'amount_php')
                ));
                $outstanding = BcMath::max('0', BcMath::min($remaining, $unallocated));
                $remainingCredit[$paymentId] = BcMath::max('0', BcMath::sub($remaining, $outstanding));
                if (BcMath::isPositive($outstanding)) {
                    $fundedObligationCreated = true;
                    $this->transitions->recordFinancialResolutionObligation(
                        $chapter, $so->id, null, 'funded_so_cancellation', $outstanding, [$receipt->id],
                        null, null, false, 'Canceled demand has verified unallocated buyer credit.', $now, $actorId
                    );
                }
            }
        }

        foreach ($so->lines as $line) {
            if (! in_array($line->id, $targetLineIds, true)) {
                continue;
            }
            $scale = (int) ($line->quantity_scale ?? 0);
            $unpaidLineRes = $unpaidRes->get($line->id, collect());
            $releasedUnpaid = BcMath::str('0');
            foreach ($unpaidLineRes as $ur) {
                $releasedUnpaid = BcMath::add($releasedUnpaid, (string) $ur->quantity_active);
            }
            if (BcMath::isPositive($releasedUnpaid)) {
                $this->releaseUnpaidForLine($unpaidLineRes, $releasedUnpaid, $now, $input['reason']);
            }

            $protectedQty = BcMath::str('0');
            $protectedPaymentIds = [];
            foreach ($protectedByLine->get($line->id, collect()) as $reservation) {
                $protectedQty = BcMath::add($protectedQty, (string) $reservation->quantity_active);
                if ($reservation->protected_by_payment_id) {
                    $protectedPaymentIds[] = $reservation->protected_by_payment_id;
                }
            }

            $lineAllocations = $allocations->where('so_line_id', $line->id);
            $verifiedFunding = (string) ($line->verified_designated_funding_php ?? '0.00');
            $poLinks = $poIdsBySoLine[$line->id] ?? [];
            $repfLinks = array_diff(array_unique($repfIdsBySoLine[$line->id] ?? []), $poLinks);
            $poId = array_key_first($poLinks);
            $repfId = $poId !== null ? $poLinks[$poId] : (array_values($repfLinks)[0] ?? null);
            $linkedProcurement = $repfId !== null || $poId !== null;

            $lineCredits = [];
            foreach ($lineAllocations->groupBy('payment_id') as $paymentId => $paymentAllocations) {
                $unconsumed = BcMath::sub(
                    $this->sumCancellationAmounts($paymentAllocations, 'amount_php'),
                    $this->sumCancellationAmounts($paymentAllocations, 'consumed_release_coverage_php')
                );
                $outstanding = BcMath::min($remainingCredit[$paymentId], $unconsumed);
                if (BcMath::isPositive($outstanding)) {
                    $remainingCredit[$paymentId] = BcMath::sub($remainingCredit[$paymentId], $outstanding);
                    $lineCredits[] = [$outstanding, [$receipts[$paymentId]->id]];
                }
            }
            if ($lineCredits === [] && (BcMath::isPositive($verifiedFunding) || BcMath::isPositive($protectedQty) || $linkedProcurement)) {
                $linkedReceipts = $receipts->only([...$protectedPaymentIds, ...$lineAllocations->pluck('payment_id')->all()]);
                $amount = '0.00';
                if ($linkedReceipts->isEmpty()) {
                    $amount = BcMath::isPositive($verifiedFunding) ? $verifiedFunding : (string) BigDecimal::of($protectedQty)
                        ->multipliedBy((string) ($line->effective_unit_price_php ?? '0.00'))->toScale(2, RoundingMode::HalfUp);
                }
                $lineCredits[] = [$amount, $linkedReceipts->pluck('id')->all()];
            }

            foreach ($lineCredits as [$amount, $orIds]) {
                $fundedObligationCreated = true;
                $this->transitions->recordFinancialResolutionObligation(
                    $chapter, $so->id, $line->id, 'funded_so_cancellation', $amount, $orIds,
                    $repfId, $poId, $linkedProcurement,
                    'Funded SO canceled with verified deposit or protected stock/procurement; requires Stage 4 Finance resolution (PAY-12, AC-20).',
                    $now, $actorId
                );
            }

            // The obligation can link one PO and one RepF. Keep each additional link without duplicating credit.
            $additionalLinks = [];
            foreach ($poLinks as $linkedPoId => $linkedRepfId) {
                if ($linkedPoId !== $poId) {
                    $additionalLinks[] = [$linkedRepfId, $linkedPoId];
                }
            }
            foreach ($repfLinks as $linkedRepfId) {
                if ($linkedRepfId !== $repfId) {
                    $additionalLinks[] = [$linkedRepfId, null];
                }
            }
            foreach ($additionalLinks as [$linkedRepfId, $linkedPoId]) {
                $this->transitions->recordFinancialResolutionObligation(
                    $chapter, $so->id, $line->id, 'funded_so_cancellation', '0.00', [],
                    $linkedRepfId, $linkedPoId, true, $input['reason'], $now, $actorId
                );
            }

            $cancelRemaining = BcMath::max('0', BcMath::sub(
                (string) $line->ordered_quantity,
                BcMath::add(
                    BcMath::add((string) $line->fulfilled_quantity, (string) $line->canceled_quantity),
                    $protectedQty
                )
            ));
            $newCanceled = BcMath::add((string) $line->canceled_quantity, $cancelRemaining);
            $activeAfter = BcMath::max('0', BcMath::sub((string) $line->ordered_quantity, $newCanceled));
            $lineNet = $line->effective_unit_price_php !== null
                ? (string) BigDecimal::of($activeAfter)->multipliedBy((string) $line->effective_unit_price_php)->toScale(2, RoundingMode::HalfUp)
                : null;

            $line->update([
                'reserved_quantity' => BcMath::format($protectedQty, $scale),
                'shortage_quantity' => BcMath::format('0', $scale),
                'accepted_backorder_quantity' => BcMath::format('0', $scale),
                'backordered_quantity' => 0,
                'canceled_quantity' => BcMath::format($newCanceled, $scale),
                'line_net_php' => $lineNet,
                'line_total' => $lineNet,
                'demand_state' => 'canceled',
                'rsv_01_expires_at' => null,
                'rsv_04_funding_expires_at' => null,
                'updated_at' => $now,
            ]);
        }

        $freshLines = $so->lines()->get();
        $netTotal = BigDecimal::of('0.00');
        foreach ($freshLines as $fl) {
            if ($fl->line_net_php !== null) {
                $netTotal = $netTotal->plus((string) $fl->line_net_php);
            }
        }
        $allCanceled = $input['cancel_line_ids'] === null || $freshLines->every(fn (SalesOrderLine $l) => $l->demand_state === 'canceled');
        $fromStatus = $so->status;
        $nextStatus = $allCanceled ? 'canceled' : $fromStatus;

        $so->update([
            'status' => $nextStatus,
            'net_total_php' => $so->gross_total_php !== null ? (string) $netTotal->toScale(2, RoundingMode::HalfUp) : null,
            'canceled_by' => $allCanceled ? $actorId : $so->canceled_by,
            'canceled_at' => $allCanceled ? $now : $so->canceled_at,
            'cancellation_reason' => $allCanceled ? $input['reason'] : $so->cancellation_reason,
            'financial_resolution_status' => $fundedObligationCreated ? 'pending_stage4_resolution' : $so->financial_resolution_status,
            'blocks_so_closure' => $fundedObligationCreated || (bool) $so->blocks_so_closure,
            'version' => (int) $so->version + 1,
            'material_version' => (int) $so->material_version + 1,
            'updated_at' => $now,
        ]);

        $this->recordVersionAndHistory($so->fresh(['preparer', 'reviewer', 'canceler', 'lines', 'soReservations.intervals', 'financialResolutionObligations']), 'canceled', $fromStatus, $nextStatus, $actorId, $input['reason'], $now);

        return $so;
    }

    private function sumCancellationAmounts(Collection $records, string $field): string
    {
        return $records->reduce(fn (string $total, $row) => BcMath::add($total, (string) $row->$field), '0.00');
    }

    /** @param Collection<int, SoStockReservation> $reservations */
    private function releaseUnpaidForLine(Collection $reservations, string $targetRelease, CarbonImmutable $at, string $reason): void
    {
        $remaining = $targetRelease;
        foreach ($reservations as $res) {
            if (! BcMath::isPositive($remaining)) {
                break;
            }
            $active = BcMath::str((string) $res->quantity_active);
            if (! BcMath::isPositive($active)) {
                continue;
            }
            $releaseHere = BcMath::min($remaining, $active);
            $scale = (int) $res->quantity_scale;
            $intervals = SoReservationLotInterval::where('so_reservation_id', $res->id)
                ->where('status', 'active')
                ->orderByDesc('offset_quantity')
                ->lockForUpdate()
                ->get();

            $intRemToRelease = $releaseHere;
            foreach ($intervals as $int) {
                if (! BcMath::isPositive($intRemToRelease)) {
                    break;
                }
                $avail = BcMath::sub(
                    (string) $int->quantity,
                    BcMath::add((string) $int->consumed_quantity, (string) $int->released_quantity)
                );
                if (! BcMath::isPositive($avail)) {
                    continue;
                }
                $rel = BcMath::min($intRemToRelease, $avail);
                $newReleased = BcMath::add((string) $int->released_quantity, $rel);
                $left = BcMath::sub((string) $int->quantity, BcMath::add((string) $int->consumed_quantity, $newReleased));
                $int->update([
                    'released_quantity' => $newReleased,
                    'status' => BcMath::isPositive($left) ? 'active' : 'released',
                    'updated_at' => $at,
                ]);
                $intRemToRelease = BcMath::sub($intRemToRelease, $rel);
            }

            $newActive = BcMath::max('0', BcMath::sub($active, $releaseHere));
            $res->update([
                'quantity_released' => BcMath::format(BcMath::add((string) $res->quantity_released, $releaseHere), $scale),
                'quantity_active' => BcMath::format($newActive, $scale),
                'status' => BcMath::isPositive($newActive) ? 'reserved_unpaid' : 'released',
                'rsv_01_expires_at' => BcMath::isPositive($newActive) ? $res->rsv_01_expires_at : null,
                'released_at' => $at,
                'release_reason' => $reason,
                'version' => (int) $res->version + 1,
                'updated_at' => $at,
            ]);

            $remaining = BcMath::sub($remaining, $releaseHere);
        }
    }

    private function recordVersionAndHistory(
        SalesOrder $so,
        string $action,
        ?string $fromStatus,
        string $toStatus,
        string $actorId,
        ?string $reason,
        Carbon|CarbonImmutable $at,
    ): void {
        $snapshot = SalesOrderResource::serialize($so);
        SalesOrderVersion::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $so->chapter_id,
            'so_id' => $so->id,
            'version' => (int) $so->version,
            'material_version' => (int) $so->material_version,
            'action' => $action,
            'actor_user_id' => $actorId,
            'snapshot_json' => $snapshot,
            'recorded_at' => $at,
        ]);

        $actorUser = User::find($actorId);
        $seq = ((int) SalesOrderHistory::where('so_id', $so->id)->max('sequence_no')) + 1;
        SalesOrderHistory::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $so->chapter_id,
            'so_id' => $so->id,
            'sequence_no' => $seq,
            'version' => (int) $so->version,
            'material_version' => (int) $so->material_version,
            'action' => $action,
            'from_status' => $fromStatus,
            'to_status' => $toStatus,
            'actor_json' => BuyerResource::actor($actorUser, $actorId),
            'reason' => $reason,
            'so_reference' => $so->so_reference,
            'recorded_at' => $at,
        ]);
    }

    private function findEffectivePolicy(
        Collection $policies,
        string $key,
        string $owner,
        string $schema,
        ?string $subjectId,
        CarbonImmutable $at,
        array &$blockers,
    ): ?PolicyRecord {
        $matching = $policies->filter(function (PolicyRecord $row) use ($key, $subjectId, $schema) {
            if ($row->policy_code !== $key) {
                return false;
            }
            $ev = $row->setupEvidence();
            if ($subjectId !== null && ($ev['subject_id'] ?? null) !== $subjectId) {
                return false;
            }
            if ($key === 'reference_series' && ($ev['value_schema_reference'] ?? null) !== '#/components/schemas/'.$schema) {
                return false;
            }

            return true;
        })->sortByDesc('policy_version');

        foreach ($matching as $policy) {
            if (ChapterAuthority::policyState($policy, $owner, $schema, $subjectId, $at) === 'effective') {
                return $policy;
            }
        }

        $states = $matching->map(fn (PolicyRecord $p) => ChapterAuthority::policyState($p, $owner, $schema, $subjectId, $at));
        $blockerState = 'missing';
        foreach (['not_effective', 'expired', 'unapproved'] as $s) {
            if ($states->containsStrict($s)) {
                $blockerState = $s;

                break;
            }
        }
        $blocker = ChapterAuthority::setupBlocker($key, $owner, $blockerState);
        $blocker['subject_id'] = $subjectId;
        $blockers[] = $blocker;

        return null;
    }

    private function lockActiveBuyer(string $chapter, string $buyerId, int $expectedMaterialVersion, ?array $before): Buyer
    {
        $buyer = Buyer::where('chapter_id', $chapter)
            ->whereKey($buyerId)
            ->lockForUpdate()
            ->first();

        if (! $buyer) {
            throw new ContractException(404, 'resource_not_found', 'Buyer not found in chapter.');
        }
        if (($buyer->status ?? 'active') !== 'active') {
            throw $this->conflict('invalid_transition', 'Archived buyers cannot be selected for new or edited Sales Orders.', $before);
        }
        if ((int) ($buyer->material_version ?? 1) !== $expectedMaterialVersion) {
            throw $this->conflict('material_version_conflict', 'Buyer material_version changed; reload buyer candidate before saving.', $before);
        }

        return $buyer;
    }

    /**
     * @param  list<array<string, mixed>>  $rawLines
     * @return list<array<string, mixed>>
     */
    private function validateDraftLines(string $chapter, array $rawLines, bool $stored = false): array
    {
        $variantIds = array_values(array_unique(array_column($rawLines, 'variant_id')));
        $unitIds = array_values(array_unique(array_column($rawLines, 'unit_id')));
        $variants = CatalogueVariant::where('chapter_id', $chapter)->whereIn('id', $variantIds)->orderBy('id')->sharedLock()->get()->keyBy('id');
        $items = CatalogueItem::where('chapter_id', $chapter)->whereIn('id', $variants->pluck('item_id')->all())->orderBy('id')->sharedLock()->get()->keyBy('id');
        $units = CatalogueUnit::where('chapter_id', $chapter)->whereIn('id', $unitIds)->orderBy('id')->sharedLock()->get()->keyBy('id');

        $out = [];
        foreach ($rawLines as $idx => $line) {
            $variant = $variants->get($line['variant_id']);
            $unit = $units->get($line['unit_id']);
            $item = $variant ? $items->get($variant->item_id) : null;
            if (! $variant || ! $unit || ! $item || $variant->unit_id !== $unit->id
                || ! $variant->is_active || $variant->state !== 'active'
                || ! $item->is_active || $item->state !== 'active'
                || $unit->state !== 'active') {
                throw OpeningDraftInput::invalidInput([
                    RepfInput::field("/lines/$idx/variant_id", 'Select an active chapter variant and matching active unit.'),
                ]);
            }

            $scale = (int) $variant->quantity_scale;
            $quantity = BigDecimal::of($line['ordered_quantity']);
            $validScale = $stored
                ? $line['quantity_scale'] === $scale && $quantity->isEqualTo($quantity->toScale($scale, RoundingMode::Down))
                : $quantity->getScale() === $scale;
            if (! $validScale) {
                throw OpeningDraftInput::invalidInput([
                    RepfInput::field("/lines/$idx/ordered_quantity", 'Quantity scale must match approved variant scale.'),
                ]);
            }

            $out[] = [
                'line_number' => $idx + 1,
                'variant_id' => $variant->id,
                'unit_id' => $unit->id,
                'quantity_scale' => $scale,
                'ordered_quantity' => BcMath::format($line['ordered_quantity'], $scale),
                'discount_percent' => $line['discount_percent'],
                'discount_reason' => $line['discount_reason'],
                'notes' => $line['notes'],
                'line_status' => 'ACTIVE',
            ];
        }

        return $out;
    }

    private function assertVersions(SalesOrder $so, string $operation, array $input, array $before): void
    {
        if ($operation === 'recordSalesOrderCommunication') {
            return;
        }
        $expVer = (int) $input['expected_version'];
        $expMat = (int) $input['expected_material_version'];
        if ((int) $so->version !== $expVer) {
            throw $this->conflict('version_conflict', 'Sales Order version changed; reload current record before retrying.', $before);
        }
        if ((int) $so->material_version !== $expMat) {
            throw $this->conflict('material_version_conflict', 'Sales Order material_version changed; reload current record before retrying.', $before);
        }
    }

    private function findSo(Request $request, string $soId, string $lock = 'shared'): SalesOrder
    {
        $id = OpeningDraftInput::requireUuid($soId, 'sales order identifier');
        $authority = $request->attributes->get(ChapterAuthority::class);
        $query = SalesOrder::where('chapter_id', $authority->chapter->id)
            ->whereKey($id)
            ->with(['preparer', 'reviewer', 'canceler', 'lines', 'soReservations.intervals', 'financialResolutionObligations']);

        $so = ($lock === 'update' ? $query->lockForUpdate() : $query->sharedLock())->first();
        if (! $so) {
            throw new ContractException(404, 'resource_not_found', 'Sales Order not found.');
        }

        return $so;
    }

    private function openReservationQuantity(SalesOrderLine $line): string
    {
        return BcMath::sub(
            (string) $line->ordered_quantity,
            BcMath::add(
                BcMath::add((string) $line->reserved_quantity, (string) $line->fulfilled_quantity),
                BcMath::add((string) $line->canceled_quantity, (string) $line->accepted_backorder_quantity)
            )
        );
    }

    private function isEligibleFor(SalesOrder $so, string $eligibleFor, string $actorId, Collection $reserveCredit): bool
    {
        return match ($eligibleFor) {
            'review' => $so->status === 'pending_review' && ($so->prepared_by ?? $so->created_by) !== $actorId,
            'reserve' => in_array($so->status, ['approved', 'partially_fulfilled'], true)
                && $so->lines->contains(function (SalesOrderLine $line) use ($reserveCredit): bool {
                    if (! BcMath::isPositive($this->openReservationQuantity($line))) {
                        return false;
                    }

                    return match ($line->demand_state ?? 'unsplit') {
                        'unsplit' => true,
                        'payment_hold_reservation_expired' => BcMath::isPositive((string) $line->effective_unit_price_php)
                            && BigDecimal::of((string) $reserveCredit->get($line->id, '0'))
                                ->dividedBy($line->effective_unit_price_php, (int) $line->quantity_scale, RoundingMode::Floor)->isPositive(),
                        default => false,
                    };
                }),
            'acceptance' => in_array($so->status, ['approved', 'partially_fulfilled'], true)
                && $so->lines->contains(fn (SalesOrderLine $line) => $line->canRecordBuyerAcceptance()),
            'invoice' => in_array($so->status, ['approved', 'partially_fulfilled', 'fulfilled'], true)
                && $so->lines->isNotEmpty()
                && $so->lines->every(fn (SalesOrderLine $line) => ! in_array($line->demand_state, [null, 'unsplit'], true)),
            'payment' => in_array($so->status, ['approved', 'partially_fulfilled', 'fulfilled'], true),
            'customer_release' => in_array($so->status, ['approved', 'partially_fulfilled'], true)
                && $so->soReservations->contains(fn (SoStockReservation $r) => in_array($r->status, ['reserved_paid_protected', 'backorder_replenished_protected'], true) && BcMath::isPositive((string) $r->quantity_active)),
            'cancel' => ! in_array($so->status, ['canceled', 'fulfilled', 'closed'], true),
            default => false,
        };
    }

    private function matchesSearch(SalesOrder $so, string $search): bool
    {
        $haystacks = [
            $so->so_reference,
            $so->buyer_snapshot['display_name'] ?? null,
            $so->buyer_snapshot['organization_name'] ?? null,
            $so->notes,
        ];
        foreach ($haystacks as $value) {
            if (is_string($value) && $value !== '' && mb_stripos($value, $search) !== false) {
                return true;
            }
        }

        return false;
    }

    private function replay(ActionReceipt $existing, string $fingerprint, ChapterAuthority $authority): JsonResponse
    {
        if (! hash_equals($existing->fingerprint, $fingerprint)) {
            throw $this->conflict('action_key_conflict', 'X-Action-Key was already committed with a different canonical payload.', null);
        }

        $result = $existing->result['data']['result'];
        if (($existing->result['data']['resource_kind'] ?? null) === 'sales_order' && is_array($result)) {
            $result = SalesOrderResource::redactEvidence($result, $authority);
        }

        return response()->json(['data' => $result], $existing->status, ['X-Action-Replayed' => 'true']);
    }

    private function conflict(string $code, string $message, ?array $current): ContractException
    {
        return new ContractException(
            409,
            $code,
            $message,
            ['failed_intent_committed' => false, 'current' => $current, 'setup_blockers' => []]
        );
    }

    private function parseLimit(?string $raw): int
    {
        if ($raw === null) {
            return 25;
        }
        if (! preg_match('/\A[1-9][0-9]{0,2}\z/', $raw)) {
            throw new ContractException(400, 'invalid_selector', 'Invalid limit selector.');
        }
        $limit = (int) $raw;
        if ($limit < 1 || $limit > 100) {
            throw new ContractException(400, 'invalid_selector', 'Invalid limit selector.');
        }

        return $limit;
    }

    private function parseSearch(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }
        $trimmed = trim($raw, ' ');
        if ($trimmed === '' || ! preg_match('/\S/u', $trimmed) || mb_strlen($trimmed) > 80) {
            throw new ContractException(400, 'invalid_selector', 'Search query q must not be blank.');
        }

        return $trimmed;
    }
}
