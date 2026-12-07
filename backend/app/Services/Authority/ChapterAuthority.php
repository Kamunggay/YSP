<?php

namespace App\Services\Authority;

use App\Exceptions\ContractException;
use App\Models\Booth;
use App\Models\Chapter;
use App\Models\ChapterMembership;
use App\Models\DutyGrant;
use App\Models\InternalRf;
use App\Models\PolicyRecord;
use App\Models\User;
use App\Services\Shared\ReferenceSequenceService;
use Brick\Math\BigDecimal;
use Carbon\CarbonInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class ChapterAuthority
{
    private const ADJ_DECISION_SCOPE = 'adj:';

    public const ACTION_DUTIES = [
        'rf.read' => ['COMMITTEE_REQUESTER', 'RF_APPROVER', 'INVENTORY', 'DISPATCH'],
        'catalogue.read' => ['INVENTORY', 'RECEIVING', 'DISPATCH', 'COMMITTEE_REQUESTER', 'RF_APPROVER'],
        'catalogue.maintain' => ['INVENTORY'],
        'stock.read' => ['INVENTORY', 'RECEIVING', 'DISPATCH'],
        'evidence.read' => ['INVENTORY', 'RECEIVING', 'DISPATCH', 'RF_APPROVER', 'SALES_OFFICER', 'SALES_REVIEWER', 'FINANCE'],
        'evidence.prepare' => ['INVENTORY', 'RECEIVING', 'DISPATCH', 'SALES_OFFICER', 'SALES_REVIEWER', 'FINANCE'],
        'ipc.draft' => ['INVENTORY'],
        'ipc.authorize' => ['CHAPTER_HEAD', 'FINANCE'],
        'opening_rm.prepare' => ['RECEIVING'],
        'opening_rm.post' => ['RECEIVING'],
        'rf.draft' => ['COMMITTEE_REQUESTER'],
        'rf.submit' => ['COMMITTEE_REQUESTER'],
        'rf.approve' => ['RF_APPROVER'],
        'rf.reserve' => ['INVENTORY'],
        'rf.reallocate' => ['INVENTORY'],
        'hold.place' => ['INVENTORY'],
        'hold.clear' => ['INVENTORY'],
        'issue.prepare' => ['INVENTORY', 'DISPATCH'],
        'issue.post' => ['INVENTORY', 'DISPATCH'],
        'history.read' => ['COMMITTEE_REQUESTER', 'INVENTORY', 'RECEIVING', 'DISPATCH', 'RF_APPROVER'],
        'ipc.read' => ['INVENTORY', 'INDEPENDENT_REVIEWER', 'RECEIVING', 'CHAPTER_HEAD', 'FINANCE'],
        'ipc.count' => ['INVENTORY', 'INDEPENDENT_REVIEWER'],
        'opening_rm.read' => ['INVENTORY', 'RECEIVING'],
        'opening.result.read' => ['INVENTORY', 'INDEPENDENT_REVIEWER', 'RECEIVING', 'CHAPTER_HEAD', 'FINANCE'],
        'replenishment.read' => ['INVENTORY', 'PURCHASING', 'BUDGET_APPROVER', 'CHAPTER_HEAD'],
        'da.read' => ['INVENTORY', 'RECEIVING', 'CHAPTER_HEAD', 'FINANCE'],
        'da.history_read' => ['INVENTORY', 'RECEIVING', 'CHAPTER_HEAD', 'FINANCE'],
        'da.draft' => ['INVENTORY', 'RECEIVING'],
        'da.submit' => ['INVENTORY', 'RECEIVING'],
        'da.acknowledge' => ['INVENTORY', 'RECEIVING', 'CHAPTER_HEAD', 'FINANCE'],
        'da.cancel' => ['INVENTORY', 'RECEIVING'],
        'da.restriction_resolve' => ['INVENTORY', 'RECEIVING', 'CHAPTER_HEAD', 'FINANCE'],
        'repf.read' => ['INVENTORY', 'PURCHASING', 'BUDGET_APPROVER', 'CHAPTER_HEAD', 'FINANCE', 'INDEPENDENT_REVIEWER'],
        'repf.draft' => ['INVENTORY', 'PURCHASING'],
        'repf.submit' => ['INVENTORY', 'PURCHASING'],
        'repf.budget_review' => ['BUDGET_APPROVER', 'CHAPTER_HEAD'],
        'repf.cancel' => ['INVENTORY', 'PURCHASING', 'BUDGET_APPROVER', 'CHAPTER_HEAD'],
        'quotation.read' => ['INVENTORY', 'PURCHASING', 'BUDGET_APPROVER', 'CHAPTER_HEAD', 'FINANCE', 'INDEPENDENT_REVIEWER'],
        'quotation.manage' => ['PURCHASING'],
        'quotation.select' => ['PURCHASING', 'BUDGET_APPROVER', 'CHAPTER_HEAD'],
        'po.read' => ['INVENTORY', 'PURCHASING', 'BUDGET_APPROVER', 'RECEIVING', 'CHAPTER_HEAD', 'FINANCE', 'INDEPENDENT_REVIEWER'],
        'po.draft' => ['PURCHASING'],
        'po.submit' => ['PURCHASING'],
        'po.approve' => ['BUDGET_APPROVER', 'CHAPTER_HEAD'],
        'po.acknowledge' => ['PURCHASING'],
        'po.amend_propose' => ['PURCHASING'],
        'po.amend_approve' => ['BUDGET_APPROVER', 'CHAPTER_HEAD'],
        'po.close_short' => ['BUDGET_APPROVER', 'CHAPTER_HEAD'],
        'po.cancel' => ['PURCHASING', 'BUDGET_APPROVER', 'CHAPTER_HEAD'],
        'receiving.read' => ['RECEIVING', 'INVENTORY', 'PURCHASING', 'BUDGET_APPROVER', 'CHAPTER_HEAD', 'FINANCE', 'INDEPENDENT_REVIEWER'],
        'receiving.draft' => ['RECEIVING', 'INVENTORY'],
        'receiving.inspect' => ['RECEIVING'],
        'receiving.match_evidence' => ['RECEIVING'],
        'receiving.post' => ['RECEIVING'],
        'receiving.cancel' => ['RECEIVING', 'CHAPTER_HEAD'],
        'discrepancy.manage' => ['RECEIVING', 'PURCHASING'],
        'discrepancy.resolve' => ['RECEIVING', 'PURCHASING', 'INVENTORY', 'CHAPTER_HEAD'],
        'receiving.hold_manage' => ['RECEIVING', 'INVENTORY', 'CHAPTER_HEAD'],
        'allocation_queue.read' => ['INVENTORY', 'DISPATCH', 'RF_APPROVER', 'CHAPTER_HEAD'],
        'alerts.read' => ['INVENTORY', 'DISPATCH', 'PURCHASING', 'BUDGET_APPROVER', 'RECEIVING', 'RF_APPROVER', 'FINANCE', 'CHAPTER_HEAD', 'INDEPENDENT_REVIEWER', 'SALES_OFFICER', 'SALES_REVIEWER', 'BOOTH_CUSTODIAN'],
        'reports.inventory.read' => ['INVENTORY', 'DISPATCH', 'PURCHASING', 'BUDGET_APPROVER', 'RECEIVING', 'FINANCE', 'CHAPTER_HEAD', 'INDEPENDENT_REVIEWER'],
        'reports.procurement.read' => ['INVENTORY', 'PURCHASING', 'BUDGET_APPROVER', 'RECEIVING', 'FINANCE', 'CHAPTER_HEAD', 'INDEPENDENT_REVIEWER'],
        'reports.control.read' => ['INVENTORY', 'RECEIVING', 'BUDGET_APPROVER', 'FINANCE', 'CHAPTER_HEAD', 'INDEPENDENT_REVIEWER'],
        'buyers.read' => ['SALES_OFFICER', 'SALES_REVIEWER', 'FINANCE', 'INVENTORY', 'DISPATCH', 'INDEPENDENT_REVIEWER', 'CHAPTER_HEAD'],
        'buyers.manage' => ['SALES_OFFICER', 'SALES_REVIEWER', 'CHAPTER_HEAD'],
        'sales_orders.read' => ['SALES_OFFICER', 'SALES_REVIEWER', 'FINANCE', 'INVENTORY', 'DISPATCH', 'PURCHASING', 'BUDGET_APPROVER', 'RECEIVING', 'INDEPENDENT_REVIEWER', 'CHAPTER_HEAD'],
        'sales_orders.manage' => ['SALES_OFFICER', 'SALES_REVIEWER', 'CHAPTER_HEAD'],
        'sales_orders.review' => ['SALES_REVIEWER', 'FINANCE'],
        'sales_orders.reserve' => ['SALES_OFFICER', 'SALES_REVIEWER', 'INVENTORY', 'CHAPTER_HEAD'],
        'sales_orders.cancel' => ['SALES_OFFICER', 'SALES_REVIEWER', 'FINANCE', 'CHAPTER_HEAD'],
        'sales_orders.approve_backorder_cost' => ['FINANCE'],
        'sales_orders.resolve_backorder_cost' => ['SALES_REVIEWER', 'BUDGET_APPROVER', 'CHAPTER_HEAD'],
        'sales_operations.read' => ['SALES_OFFICER', 'SALES_REVIEWER', 'FINANCE', 'INVENTORY', 'DISPATCH', 'INDEPENDENT_REVIEWER', 'CHAPTER_HEAD'],
        'payment_accounts.read' => ['SALES_OFFICER', 'SALES_REVIEWER', 'FINANCE', 'DISPATCH', 'INDEPENDENT_REVIEWER', 'CHAPTER_HEAD'],
        'sales_invoices.read' => ['SALES_OFFICER', 'SALES_REVIEWER', 'FINANCE', 'DISPATCH', 'INDEPENDENT_REVIEWER', 'CHAPTER_HEAD'],
        'sales_invoices.manage' => ['SALES_OFFICER', 'SALES_REVIEWER', 'FINANCE', 'CHAPTER_HEAD'],
        'sales_invoices.adjust' => ['FINANCE', 'CHAPTER_HEAD'],
        'payments.read' => ['SALES_OFFICER', 'SALES_REVIEWER', 'FINANCE', 'DISPATCH', 'PURCHASING', 'BUDGET_APPROVER', 'INDEPENDENT_REVIEWER', 'CHAPTER_HEAD'],
        'payments.submit' => ['SALES_OFFICER', 'SALES_REVIEWER', 'FINANCE', 'CHAPTER_HEAD'],
        'payments.verify' => ['FINANCE'],
        'payments.allocate' => ['FINANCE'],
        'finance_operations.read' => ['SALES_OFFICER', 'SALES_REVIEWER', 'FINANCE', 'INDEPENDENT_REVIEWER', 'CHAPTER_HEAD'],
        'reports.finance.read' => ['FINANCE', 'INDEPENDENT_REVIEWER', 'CHAPTER_HEAD'],
        'customer_releases.read' => ['SALES_OFFICER', 'SALES_REVIEWER', 'FINANCE', 'INVENTORY', 'DISPATCH', 'INDEPENDENT_REVIEWER', 'CHAPTER_HEAD'],
        'customer_releases.prepare' => ['DISPATCH', 'INVENTORY', 'CHAPTER_HEAD'],
        'customer_releases.acknowledge' => ['DISPATCH', 'CHAPTER_HEAD'],
        'customer_releases.post' => ['DISPATCH', 'INVENTORY', 'CHAPTER_HEAD'],
        'customer_releases.reconcile' => ['DISPATCH', 'INVENTORY', 'INDEPENDENT_REVIEWER', 'CHAPTER_HEAD'],
        'customer_release_operations.read' => ['DISPATCH', 'INVENTORY', 'INDEPENDENT_REVIEWER', 'CHAPTER_HEAD'],
        'booth_operations.read' => ['BOOTH_CUSTODIAN', 'BOOTH_CASHIER', 'INVENTORY', 'DISPATCH', 'FINANCE', 'INDEPENDENT_REVIEWER', 'CHAPTER_HEAD'],
        'booths.read' => ['BOOTH_CUSTODIAN', 'BOOTH_CASHIER', 'INVENTORY', 'DISPATCH', 'FINANCE', 'CHAPTER_HEAD', 'INDEPENDENT_REVIEWER'],
        'booths.manage' => ['BOOTH_CUSTODIAN'],
        'booths.approve_operational' => ['CHAPTER_HEAD'],
        'booths.approve_financial' => ['FINANCE'],
        'booth_checkouts.read' => ['BOOTH_CUSTODIAN', 'BOOTH_CASHIER', 'INVENTORY', 'DISPATCH', 'FINANCE', 'CHAPTER_HEAD', 'INDEPENDENT_REVIEWER'],
        'booth_checkouts.prepare' => ['INVENTORY', 'DISPATCH'],
        'booth_checkouts.acknowledge' => ['BOOTH_CUSTODIAN'],
        'booth_checkouts.post' => ['INVENTORY', 'DISPATCH'],
        'booth_remittances.read' => ['BOOTH_CUSTODIAN', 'BOOTH_CASHIER', 'INVENTORY', 'DISPATCH', 'FINANCE', 'CHAPTER_HEAD', 'INDEPENDENT_REVIEWER'],
        'booth_remittances.manage' => ['FINANCE'],
        'booth_sales.read' => ['BOOTH_CUSTODIAN', 'BOOTH_CASHIER', 'FINANCE', 'INDEPENDENT_REVIEWER', 'CHAPTER_HEAD'],
        'booth_sales.record' => ['BOOTH_CASHIER', 'FINANCE'],
        'booth_manual_or.read' => ['BOOTH_CUSTODIAN', 'BOOTH_CASHIER', 'FINANCE', 'INDEPENDENT_REVIEWER', 'CHAPTER_HEAD'],
        'booth_manual_or.allocate' => ['FINANCE'],
        'booth_manual_or.manage' => ['BOOTH_CUSTODIAN', 'BOOTH_CASHIER', 'FINANCE'],
        'booth_manual_or.reconcile' => ['FINANCE', 'INDEPENDENT_REVIEWER'],
        'booth_manual_or.record_sale' => ['BOOTH_CUSTODIAN', 'BOOTH_CASHIER', 'FINANCE'],
        'booth_counts.read' => ['INVENTORY', 'DISPATCH', 'INDEPENDENT_REVIEWER', 'CHAPTER_HEAD', 'FINANCE'],
        'booth_counts.record' => ['INVENTORY', 'DISPATCH', 'INDEPENDENT_REVIEWER'],
        'booth_returns.read' => ['INVENTORY', 'DISPATCH', 'INDEPENDENT_REVIEWER', 'CHAPTER_HEAD', 'FINANCE', 'BOOTH_CUSTODIAN'],
        'booth_returns.prepare' => ['INVENTORY', 'DISPATCH'],
        'booth_returns.acknowledge' => ['INVENTORY', 'DISPATCH'],
        'booth_returns.post' => ['INVENTORY', 'DISPATCH'],
        'booth_remittances.independent_verify' => ['INDEPENDENT_REVIEWER'],
        'booth_remittances.review' => ['FINANCE', 'INDEPENDENT_REVIEWER', 'CHAPTER_HEAD'],
        'booths.close' => ['CHAPTER_HEAD', 'FINANCE'],
        'adjs.read' => ['SALES_OFFICER', 'SALES_REVIEWER', 'INVENTORY', 'DISPATCH', 'FINANCE', 'CHAPTER_HEAD', 'BOOTH_CUSTODIAN', 'INDEPENDENT_REVIEWER'],
        'adjs.manage' => ['SALES_OFFICER', 'INVENTORY', 'BOOTH_CUSTODIAN'],
        'adjs.inspect' => ['INVENTORY'],
        'adjs.recount' => ['INVENTORY', 'INDEPENDENT_REVIEWER'],
        'adjs.approve' => self::DUTIES,
        'adjs.post' => ['INVENTORY', 'DISPATCH'],
        'adjs.handover' => ['INVENTORY', 'DISPATCH'],
        'adjs.dispose_quarantine' => ['INVENTORY', 'CHAPTER_HEAD', 'FINANCE'],
        'adj_operations.read' => self::DUTIES,
        'financial_resolutions.read' => ['FINANCE', 'CHAPTER_HEAD', 'INDEPENDENT_REVIEWER'],
        'financial_resolutions.manage' => ['FINANCE'],
        'financial_resolutions.approve' => ['FINANCE'],
        'financial_resolutions.execute' => ['FINANCE'],
        'supplier_followups.read' => ['PURCHASING', 'BUDGET_APPROVER', 'CHAPTER_HEAD', 'INDEPENDENT_REVIEWER'],
        'reports.booths.read' => ['FINANCE', 'INDEPENDENT_REVIEWER', 'CHAPTER_HEAD'],
        'candidates.read' => self::DUTIES,
    ];

    private const QUOTATION_POLICY = ['purchasing_quotation_policy' => ['CHAPTER_HEAD', 'PurchasingQuotationPolicyValue']];

    private const DONATION_AUTHORIZATION = ['da_authorization' => ['CHAPTER_HEAD', 'DaAuthorizationPolicyValue']];

    private const VALUATION_POLICY = ['valuation_rounding' => ['FINANCE', 'OpeningValuationPolicyValue']];

    private const RM_SERIES = ['reference_series' => ['CHAPTER_HEAD', 'OpeningReferencePolicyValue']];

    private const CHAPTER_POLICIES = [
        'rf.submit' => ['rf_approval_route' => ['CHAPTER_HEAD', 'RfApprovalRoutePolicyValue']],
        'rf.approve' => ['rf_approval_route' => ['CHAPTER_HEAD', 'RfApprovalRoutePolicyValue']],
        'opening_rm.post' => self::RM_SERIES + self::VALUATION_POLICY,
        'repf.submit' => ['reference_series' => ['CHAPTER_HEAD', 'RepfReferenceSeriesPolicyValue']],
        'quotation.select' => self::QUOTATION_POLICY,
        'po.draft' => self::QUOTATION_POLICY,
        'po.submit' => self::QUOTATION_POLICY,
        'po.amend_approve' => self::QUOTATION_POLICY,
        'da.draft' => self::VALUATION_POLICY,
        'da.submit' => self::VALUATION_POLICY,
        'da.acknowledge' => self::DONATION_AUTHORIZATION,
        'da.restriction_resolve' => self::DONATION_AUTHORIZATION,
        'receiving.inspect' => self::VALUATION_POLICY,
        'receiving.post' => self::RM_SERIES + self::VALUATION_POLICY,
        'allocation_queue.read' => ['allocation_priority' => ['CHAPTER_HEAD', 'AllocationPriorityPolicyValue']],
        'payment_accounts.read' => ['payment_accounts' => ['FINANCE', 'PaymentAccountsPolicyValue']],
        'customer_releases.prepare' => ['reference_series' => ['CHAPTER_HEAD', 'DrReferenceSeriesPolicyValue']],
        'customer_releases.post' => ['reference_series' => ['CHAPTER_HEAD', 'DrReferenceSeriesPolicyValue']],
        'booths.manage' => ['booth_policy' => ['FINANCE', 'BoothPolicyValue']],
        'booths.approve_operational' => ['booth_policy' => ['FINANCE', 'BoothPolicyValue']],
        'booths.approve_financial' => ['booth_policy' => ['FINANCE', 'BoothPolicyValue']],
        'booth_checkouts.prepare' => [
            'booth_policy' => ['FINANCE', 'BoothPolicyValue'],
            'reference_series' => ['CHAPTER_HEAD', 'IssueReferenceSeriesPolicyValue'],
        ],
        'booth_checkouts.post' => [
            'booth_policy' => ['FINANCE', 'BoothPolicyValue'],
            'reference_series' => ['CHAPTER_HEAD', 'IssueReferenceSeriesPolicyValue'],
        ],
        'booth_remittances.manage' => ['booth_policy' => ['FINANCE', 'BoothPolicyValue']],
        'booth_sales.record' => [
            'payment_accounts' => ['FINANCE', 'PaymentAccountsPolicyValue'],
            'reference_series' => ['FINANCE', 'OrReferenceSeriesPolicyValue'],
        ],
        'booth_manual_or.allocate' => ['booth_policy' => ['FINANCE', 'BoothPolicyValue']],
        'booth_manual_or.record_sale' => ['payment_accounts' => ['FINANCE', 'PaymentAccountsPolicyValue']],
        'booth_returns.prepare' => [
            'booth_policy' => ['FINANCE', 'BoothPolicyValue'],
            'reference_series' => ['CHAPTER_HEAD', 'IssueReferenceSeriesPolicyValue'],
        ],
        'booth_returns.post' => [
            'booth_policy' => ['FINANCE', 'BoothPolicyValue'],
            'reference_series' => ['CHAPTER_HEAD', 'IssueReferenceSeriesPolicyValue'],
        ],
        'booths.close' => ['booth_policy' => ['FINANCE', 'BoothPolicyValue']],
        'adjs.inspect' => ['adj_operational_policy' => ['CHAPTER_HEAD', 'AdjOperationalPolicyValue']],
        'adjs.approve' => ['adj_operational_policy' => ['CHAPTER_HEAD', 'AdjOperationalPolicyValue']],
        'adjs.post' => ['adj_operational_policy' => ['CHAPTER_HEAD', 'AdjOperationalPolicyValue']],
        'adjs.handover' => ['adj_operational_policy' => ['CHAPTER_HEAD', 'AdjOperationalPolicyValue']],
        'adjs.dispose_quarantine' => ['adj_operational_policy' => ['CHAPTER_HEAD', 'AdjOperationalPolicyValue']],
        'financial_resolutions.execute' => [
            'adj_financial_policy' => ['FINANCE', 'AdjFinancialPolicyValue'],
            'reference_series' => ['FINANCE', 'RfndReferenceSeriesPolicyValue'],
        ],
    ];

    // SO pickers check these duties before the downstream actions are exposed in /access.
    private const SALES_PICKER_ACTION_DUTIES = [
        'sales_invoices.manage' => ['SALES_OFFICER', 'SALES_REVIEWER', 'FINANCE', 'CHAPTER_HEAD'],
        'payments.submit' => ['SALES_OFFICER', 'SALES_REVIEWER', 'FINANCE', 'CHAPTER_HEAD'],
    ];

    // These actions authorize evidence targets and downstream operations before their routes land.
    private const EVIDENCE_TARGET_ACTION_DUTIES = [
        'adjs.inspect' => ['INVENTORY'],
        'adjs.handover' => ['INVENTORY', 'DISPATCH'],
        'adjs.dispose_quarantine' => ['INVENTORY', 'CHAPTER_HEAD', 'FINANCE'],
        'financial_resolutions.execute' => ['FINANCE'],
        'supplier_followups.manage' => ['PURCHASING', 'BUDGET_APPROVER', 'CHAPTER_HEAD'],
        'supplier_followups.resolve' => ['PURCHASING', 'BUDGET_APPROVER', 'CHAPTER_HEAD'],
        'stage4.evidence.read' => [
            ...self::ACTION_DUTIES['evidence.read'],
            'PURCHASING', 'BUDGET_APPROVER', 'INDEPENDENT_REVIEWER', 'CHAPTER_HEAD', 'BOOTH_CUSTODIAN', 'BOOTH_CASHIER',
        ],
        'stage4.evidence.prepare' => [
            ...self::ACTION_DUTIES['evidence.prepare'],
            'PURCHASING', 'BUDGET_APPROVER', 'INDEPENDENT_REVIEWER', 'CHAPTER_HEAD', 'BOOTH_CUSTODIAN', 'BOOTH_CASHIER',
        ],
        'booth_returns.evidence_prepare' => ['INVENTORY', 'DISPATCH', 'BOOTH_CUSTODIAN'],
    ];

    public static function dutiesForAction(string $action): array
    {
        return self::ACTION_DUTIES[$action] ?? self::SALES_PICKER_ACTION_DUTIES[$action]
            ?? self::EVIDENCE_TARGET_ACTION_DUTIES[$action] ?? [];
    }

    public const DUTIES = [
        'COMMITTEE_REQUESTER', 'RF_APPROVER', 'SALES_OFFICER', 'SALES_REVIEWER',
        'FINANCE', 'INVENTORY', 'PURCHASING', 'BUDGET_APPROVER', 'RECEIVING',
        'DISPATCH', 'BOOTH_CUSTODIAN', 'BOOTH_CASHIER', 'INDEPENDENT_REVIEWER', 'CHAPTER_HEAD',
    ];

    public const AVAILABLE_CHAPTERS = ['setup', 'live', 'active'];

    /** @param Collection<int, DutyGrant> $grants */
    private function __construct(
        public readonly ChapterMembership $membership,
        public readonly Chapter $chapter,
        public readonly Collection $grants,
        public readonly int $version,
        private readonly array $alternateScopes,
    ) {}

    public static function setupEntitlements(string $userId): Builder
    {
        $now = now()->format('Y-m-d H:i:s.u');

        return DB::table('chapter_setup_entitlements')->where('user_id', $userId)
            ->where('starts_at', '<=', $now)->whereNull('revoked_at')
            ->where(fn ($query) => $query->whereNull('ends_at')->orWhere('ends_at', '>', $now));
    }

    public static function forChapter(User $user, string $chapterId): self
    {
        $membership = $user->memberships()->where('chapter_id', $chapterId)
            ->current()->sharedLock()->first();
        $chapter = Chapter::whereKey($chapterId)->whereIn('status', self::AVAILABLE_CHAPTERS)->sharedLock()->first();
        if (! $membership || ! $chapter) {
            throw new ContractException(404, 'chapter_not_found', 'Chapter not found.');
        }

        return self::fromMembership($membership, $chapter);
    }

    public static function fromMembership(ChapterMembership $membership, Chapter $chapter): self
    {
        $allGrants = $chapter->dutyGrants()->where('user_id', $membership->user_id)->orderBy('id')->sharedLock()->get();
        $now = now();
        $version = (int) $membership->version + (int) $allGrants->sum('version');
        $alternateScopes = [];
        $grants = $allGrants->filter(function (DutyGrant $grant) use ($now, $chapter, &$version, &$alternateScopes) {
            if (! $grant->is_alternate) {
                return self::current($grant, $now);
            }
            if (! $grant->replaces_user_id || $grant->replaces_user_id === $grant->user_id) {
                return false;
            }

            $primary = User::whereKey($grant->replaces_user_id)->sharedLock()->first();
            $membership = $primary?->memberships()->where('chapter_id', $chapter->id)->sharedLock()->first();
            $sources = $chapter->dutyGrants()->where('user_id', $grant->replaces_user_id)->where('duty_code', $grant->duty_code)
                ->where('is_alternate', false)->orderBy('id')->sharedLock()->get();
            $version += (int) $primary?->version + (int) $membership?->version + (int) $sources->sum('version');

            if (! self::current($grant, $now) || ! $grant->valid_from || ! $grant->valid_until || ! $grant->scope
                || ! $primary || ! in_array($primary->status, ['active', 'enabled'], true)
                || ! $membership?->isCurrent()
                || ! $sources->contains(fn (DutyGrant $source) => self::current($source, $now)
                    && self::covers($source, $grant->scope['unit_id'] ?? null, $grant->scope['limit_php'] ?? null))) {
                return false;
            }

            $scope = $grant->alternateDecisionScope();
            if ($scope === null) {
                return false;
            }

            $alternateScopes[$grant->id] = $scope;

            return true;
        });

        return new self($membership, $chapter, $grants->values(), $version, $alternateScopes);
    }

    public static function eligibleRecipient(string $chapterId, ?string $userId, ?string $unitId, array $instants): ?DutyGrant
    {
        if ($userId === null || $userId === '') {
            return null;
        }

        $user = User::whereKey($userId)->sharedLock()->first();
        if (! $user || ! in_array($user->status, ['active', 'enabled'], true)) {
            return null;
        }

        $membership = ChapterMembership::where('chapter_id', $chapterId)
            ->where('user_id', $userId)
            ->sharedLock()
            ->first();
        if (! $membership || ! $membership->isCurrent()) {
            return null;
        }

        $checks = array_values(array_filter($instants, static fn ($t) => $t !== null));
        if ($checks === []) {
            $checks = [now('UTC')];
        }

        foreach ($checks as $instant) {
            if ($membership->effective_from !== null && $membership->effective_from->gt($instant)) {
                return null;
            }
        }

        $grants = DutyGrant::where('chapter_id', $chapterId)
            ->where('user_id', $userId)
            ->where('duty_code', 'COMMITTEE_REQUESTER')
            ->where('is_alternate', false)
            ->orderBy('id')
            ->sharedLock()
            ->get();

        return $grants->first(function (DutyGrant $grant) use ($unitId, $checks): bool {
            if (! self::covers($grant, $unitId)) {
                return false;
            }

            foreach ($checks as $instant) {
                if (! self::current($grant, $instant)) {
                    return false;
                }
            }

            return true;
        });
    }

    private static function current(DutyGrant $grant, $now): bool
    {
        return $grant->status === 'active' && in_array($grant->duty_code, self::DUTIES, true)
            && ($grant->valid_from === null || $grant->valid_from <= $now)
            && ($grant->valid_until === null || $grant->valid_until > $now);
    }

    public function duties(): array
    {
        return array_values(array_intersect(self::DUTIES, $this->grants->pluck('duty_code')->all()));
    }

    public function lockPoliciesFor(array $actions): void
    {
        $keys = collect($actions)->flatMap(fn ($action) => [
            ...array_keys(self::CHAPTER_POLICIES[$action] ?? []),
            ...match ($action) {
                'rf.submit', 'rf.approve' => ['quantity_scale', 'reference_series'],
                'ipc.authorize' => ['ipc_authorization'],
                'opening_rm.post' => ['ipc_authorization', 'quantity_scale'],
                'issue.prepare', 'issue.post', 'rf.reserve', 'rf.reallocate' => ['quantity_scale', 'reference_series', 'allocation_priority'],
                'repf.draft', 'repf.submit', 'repf.budget_review', 'repf.cancel', 'replenishment.read' => ['quantity_scale', 'rop', 'target_level'],
                'po.approve' => ['purchasing_quotation_policy', 'reference_series'],
                'po.amend_propose' => ['purchasing_quotation_policy', 'quantity_scale'],
                'po.amend_approve' => ['purchasing_quotation_policy', 'quantity_scale'],
                'da.acknowledge' => ['quantity_scale', 'reference_series', 'valuation_rounding'],
                'po.draft', 'da.draft', 'da.submit', 'receiving.draft', 'receiving.inspect', 'receiving.post', 'allocation_queue.read' => ['quantity_scale'],
                'payment_accounts.read', 'payments.submit' => ['payment_accounts'],
                'sales_invoices.manage', 'customer_releases.prepare', 'customer_releases.post' => ['reference_series'],
                'payments.verify' => ['reference_series', 'payment_accounts'],
                'sales_orders.resolve_backorder_cost' => ['price'],
                'booths.manage', 'booths.approve_operational', 'booths.approve_financial' => ['booth_policy', 'reference_series', 'price'],
                'booth_checkouts.prepare', 'booth_checkouts.post' => ['booth_policy', 'reference_series', 'quantity_scale', 'price'],
                'booth_sales.record' => ['booth_policy', 'reference_series', 'payment_accounts', 'price', 'quantity_scale'],
                'booth_manual_or.record_sale' => ['booth_policy', 'payment_accounts', 'price', 'quantity_scale'],
                'booth_counts.record' => ['quantity_scale'],
                'booth_returns.prepare', 'booth_returns.post' => ['booth_policy', 'reference_series', 'quantity_scale'],
                'booth_remittances.manage', 'booth_remittances.independent_verify', 'booth_remittances.review', 'booths.close' => ['booth_policy'],
                'adjs.manage', 'adjs.recount', 'adjs.inspect', 'adjs.approve', 'adjs.post', 'adjs.handover', 'adjs.dispose_quarantine' => ['adj_operational_policy', 'reference_series', 'quantity_scale'],
                'financial_resolutions.manage', 'financial_resolutions.approve' => ['adj_financial_policy'],
                'financial_resolutions.execute' => ['adj_financial_policy', 'reference_series', 'payment_accounts'],
                default => [],
            },
        ])->unique()->sort()->values();
        if ($keys->isNotEmpty()) {
            $this->chapter->policyRecords()->whereIn('policy_code', $keys)->orderBy('policy_code')->orderBy('id')->sharedLock()->get();
        }
    }

    public function chapterPolicyBlockers(Collection $policies): array
    {
        $byAction = [];
        $evidence = [];
        $resolved = [];
        $at = now();
        $duties = $this->duties();

        foreach (self::CHAPTER_POLICIES as $action => $settings) {
            if (! array_intersect($duties, self::ACTION_DUTIES[$action])) {
                continue;
            }

            foreach ($settings as $key => [$owner, $schema]) {
                if (! array_key_exists($schema, $resolved[$key] ?? [])) {
                    $states = $policies->where('policy_code', $key)->map(function (PolicyRecord $policy) use ($owner, $schema, $at, &$evidence) {
                        $approval = $evidence[$policy->id] ??= $policy->setupEvidence();

                        return self::policyState($policy, $owner, $schema, at: $at, evidence: $approval);
                    });
                    $resolved[$key][$schema] = self::blockerForStates($key, $owner, $states);
                }
                if ($blocker = $resolved[$key][$schema]) {
                    $byAction[$action][] = $blocker;
                }
            }
        }

        return $byAction;
    }

    public function routedRfApprover(InternalRf $rf): ?DutyGrant
    {
        if ($rf->requesting_unit_id === null || $rf->requester_user_id === $this->membership->user_id) {
            return null;
        }

        $policy = $this->chapter->policyRecords()->where('policy_code', 'rf_approval_route')
            ->orderByDesc('policy_version')->sharedLock()->get()
            ->first(fn (PolicyRecord $record) => self::policyState($record, 'CHAPTER_HEAD', 'RfApprovalRoutePolicyValue') === 'effective');
        $route = collect($policy?->rules_json['routes'] ?? [])->firstWhere('requesting_unit_id', $rf->requesting_unit_id);
        if (! $route) {
            return null;
        }

        $primaryId = $route['primary_approver_grant_id'] ?? null;
        $primary = $this->chapter->dutyGrants()->whereKey($primaryId)->where('is_alternate', false)
            ->where('duty_code', 'RF_APPROVER')->sharedLock()->first();
        if (! $primary || ! self::current($primary, now()) || ! self::covers($primary, $rf->requesting_unit_id)) {
            return null;
        }

        $decision = 'rf_approval_route:'.($policy->aggregate_id ?? $policy->id).':'.$rf->requesting_unit_id;

        return $this->grants->first(fn (DutyGrant $grant) => $grant->duty_code === 'RF_APPROVER'
            && self::covers($grant, $rf->requesting_unit_id)
            && ($grant->id === $primary->id || ($grant->is_alternate && $grant->replaces_user_id === $primary->user_id
                && in_array($grant->id, $route['alternate_authorization_ids'] ?? [], true)
                && ($this->alternateScopes[$grant->id] ?? null) === $decision)));
    }

    public function rfDecisionScope(InternalRf $rf): ?string
    {
        $grant = $this->routedRfApprover($rf);

        return $grant ? ($this->alternateScopes[$grant->id] ?? null) : null;
    }

    public static function policyState(PolicyRecord $policy, string $owner, string $schema, ?string $allowedSubjectId = null, ?CarbonInterface $at = null, ?array $evidence = null): ?string
    {
        $evidence ??= $policy->setupEvidence();
        $subject = $evidence['subject_id'] ?? null;
        $schemaReference = $evidence['value_schema_reference'] ?? null;
        if ($schemaReference === null && $policy->policy_code === 'reference_series') {
            $value = $policy->rules_json;
            $kind = $value['document_kind'] ?? null;
            $family = is_string($kind) ? (ReferenceSequenceService::NUMBERED_SERIES_SCHEMAS[$kind] ?? null) : null;
            if (isset($value['ipc_prefix'], $value['rm_prefix'])) {
                $family = 'OpeningReferencePolicyValue';
            }
            $schemaReference = $family === null ? null : '#/components/schemas/'.$family;
        }

        if (($subject !== null && ($allowedSubjectId === null || $subject !== $allowedSubjectId))
            || ($schemaReference !== null && $schemaReference !== '#/components/schemas/'.$schema)) {
            return null;
        }
        if (! isset($evidence['value_schema_reference'])
            || ! collect($evidence['approvals'] ?? [])->contains('authority', $owner)) {
            return 'unapproved';
        }
        $at ??= now();
        if (! $policy->effective_from || $policy->effective_from > $at) {
            return 'not_effective';
        }

        return $policy->effective_until && $policy->effective_until <= $at ? 'expired' : 'effective';
    }

    public static function setupBlocker(string $setting, string $owner, string $state): array
    {
        return [
            'setting_key' => $setting, 'subject_id' => null, 'state' => $state, 'approval_owner' => $owner,
            'message' => 'Current approved setup is required for this action.',
        ];
    }

    public function rfRouteBlocker(): ?array
    {
        $policies = $this->chapter->policyRecords()->where('policy_code', 'rf_approval_route')->sharedLock()->get();

        return self::policyBlocker($policies, 'rf_approval_route', 'CHAPTER_HEAD', 'RfApprovalRoutePolicyValue');
    }

    public static function policyBlocker(Collection $policies, string $key, string $owner, string $schema, ?CarbonInterface $at = null): ?array
    {
        $at ??= now();
        $states = $policies->where('policy_code', $key)->map(fn (PolicyRecord $policy) => self::policyState($policy, $owner, $schema, at: $at));

        return self::blockerForStates($key, $owner, $states);
    }

    private static function blockerForStates(string $key, string $owner, Collection $states): ?array
    {
        foreach (['effective', 'not_effective', 'expired', 'unapproved'] as $state) {
            if ($states->containsStrict($state)) {
                return $state === 'effective' ? null : self::setupBlocker($key, $owner, $state);
            }
        }

        return self::setupBlocker($key, $owner, 'missing');
    }

    public function allowsDuty(string $duty, ?string $unitId = null, ?string $decisionScope = null, ?string $amount = null): bool
    {
        return $this->grants->contains(function (DutyGrant $grant) use ($duty, $unitId, $decisionScope, $amount): bool {
            if ($grant->duty_code !== $duty || ! self::covers($grant, $unitId)) {
                return false;
            }
            if ($grant->is_alternate && ($this->alternateScopes[$grant->id] ?? null) !== $decisionScope) {
                return false;
            }
            $limit = $grant->scope['limit_php'] ?? null;

            return $amount === null || $limit === null || BigDecimal::of($amount)->compareTo($limit) <= 0;
        });
    }

    public function hasAdjAlternate(): bool
    {
        return $this->grants->contains(fn (DutyGrant $grant) => self::covers($grant, null)
            && str_starts_with($this->alternateScopes[$grant->id] ?? '', self::ADJ_DECISION_SCOPE));
    }

    /** @param list<string> $duties */
    public function adjApprovalGrant(string $adjId, array $duties, bool $allowHeadFinanceAlternates = false): ?DutyGrant
    {
        foreach ($duties as $duty) {
            $grant = $this->grants->first(fn (DutyGrant $grant) => ! $grant->is_alternate
                && $grant->duty_code === $duty && self::covers($grant, null));
            if ($grant) {
                return $grant;
            }
        }

        if ($allowHeadFinanceAlternates && $duties !== []) {
            $duties = array_merge($duties, ['CHAPTER_HEAD', 'FINANCE']);
        }

        return $this->adjAlternateGrant($adjId, $duties);
    }

    /** @param list<string> $duties */
    public function adjAlternateGrant(string $adjId, array $duties): ?DutyGrant
    {
        return $this->grants->first(fn (DutyGrant $grant) => ($this->alternateScopes[$grant->id] ?? null) === self::ADJ_DECISION_SCOPE.$adjId
            && self::covers($grant, null) && in_array($grant->duty_code, $duties, true));
    }

    /** @return list<string> */
    public static function varianceApprovalDuties(array $policy, ?string $slot = null): array
    {
        $fallback = array_values($policy['variance_fallback_approving_duties'] ?? []);

        return match ($slot) {
            'chapter_head' => ['CHAPTER_HEAD'],
            'finance' => ['FINANCE'],
            'independent_co_approver' => $fallback,
            null => array_merge(['CHAPTER_HEAD', 'FINANCE'], $fallback),
            default => [],
        };
    }

    public function canReadBooth(Booth $booth, string $action = 'booths.read'): bool
    {
        if ($booth->chapter_id !== $this->chapter->id) {
            return false;
        }

        $actionDuties = self::dutiesForAction($action);
        if ($actionDuties === []) {
            return false;
        }

        $userId = $this->membership->user_id;
        $isCurrentAssignee = $booth->custodian_id === $userId
            || $booth->cashier_id === $userId;
        $isDraftStatus = in_array($booth->status, ['draft', 'returned_for_revision'], true);
        $isDraftPreparer = $action === 'booths.read'
            && $isDraftStatus
            && $booth->prepared_by === $userId;

        return $this->grants->contains(function (DutyGrant $grant) use ($action, $actionDuties, $isCurrentAssignee, $isDraftStatus, $isDraftPreparer): bool {
            if (! in_array($grant->duty_code, $actionDuties, true) || ! self::covers($grant, null)
                || ($grant->is_alternate && str_starts_with($action, 'adjs.'))) {
                return false;
            }

            if (in_array($grant->duty_code, ['BOOTH_CUSTODIAN', 'BOOTH_CASHIER'], true)) {
                return $isCurrentAssignee || $isDraftPreparer;
            }

            // Draft or returned booths remain private to assigned booth actors unless oversight is reviewing.
            return ! $isDraftStatus || $isCurrentAssignee || $isDraftPreparer;
        });
    }

    public function canReadRf(InternalRf $rf): bool
    {
        return $this->grants->contains(function (DutyGrant $grant) use ($rf) {
            if (! self::covers($grant, $rf->requesting_unit_id)) {
                return false;
            }

            return match ($grant->duty_code) {
                'COMMITTEE_REQUESTER' => $rf->requester_user_id === $this->membership->user_id,
                'RF_APPROVER' => $rf->status !== 'draft' && $rf->submitted_at !== null && $this->routedRfApprover($rf) !== null,
                'INVENTORY', 'DISPATCH' => $rf->approved_at !== null || $rf->status === 'approved',
                default => false,
            };
        });
    }

    public function requireAction(string $action, ?string $unitId = null, ?string $decisionScope = null): void
    {
        if (! $this->allows($action, $unitId, $decisionScope)) {
            throw new ContractException(403, 'duty_denied', 'Current duty does not permit this action.');
        }
    }

    public function allows(string $action, ?string $unitId = null, ?string $decisionScope = null): bool
    {
        return collect(self::dutiesForAction($action))->contains(fn ($duty) => $this->allowsDuty($duty, $unitId, $decisionScope));
    }

    public static function covers(DutyGrant $grant, ?string $unitId, ?string $amount = null): bool
    {
        $scopeUnit = $grant->scope['unit_id'] ?? null;
        $limit = $grant->scope['limit_php'] ?? null;

        return ($scopeUnit === null || $scopeUnit === $unitId)
            && ($amount === null || ($limit !== null && self::cents($amount) <= self::cents($limit)));
    }

    private static function cents(string $amount): int
    {
        [$whole, $fraction] = array_pad(explode('.', $amount, 2), 2, '');

        return (int) $whole * 100 + (int) str_pad($fraction, 2, '0');
    }
}
