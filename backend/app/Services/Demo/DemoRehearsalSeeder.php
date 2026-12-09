<?php

namespace App\Services\Demo;

use App\Models\AuditLog;
use App\Models\CatalogueItem;
use App\Models\CatalogueLocation;
use App\Models\CatalogueUnit;
use App\Models\CatalogueVariant;
use App\Models\Chapter;
use App\Models\ChapterMembership;
use App\Models\DutyGrant;
use App\Models\PolicyRecord;
use App\Models\User;
use App\Models\UserMfaCredential;
use App\Services\Shared\CanonicalJson;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;

class DemoRehearsalSeeder
{
    public const CHAPTER_A_ID = 'c1000000-0000-4000-8000-000000000001';

    public const CHAPTER_B_ID = 'd863e0a1-4c04-4041-abee-b6dddc286901';

    public const LEADER_ID = '11111111-1111-4111-8111-111111111101';

    public const GLENN_ID = '11111111-1111-4111-8111-111111111102';

    public const EFREN_ID = '11111111-1111-4111-8111-111111111103';

    public const INVENTORY_ONLY_ID = '11111111-1111-4111-8111-111111111104';

    public const REQUESTER_ONLY_ID = '11111111-1111-4111-8111-111111111105';

    public const REVIEWER_ONLY_ID = '11111111-1111-4111-8111-111111111106';

    public const FINANCE_TWO_ID = '11111111-1111-4111-8111-111111111107';

    public const CHAPTER_B_LEAD_ID = '11111111-1111-4111-8111-111111111108';

    public const OPS_UNIT_A_ID = '22222222-2222-4222-8222-222222222201';

    public const EVENT_A_ID = '77777777-7777-4777-8777-777777777701';

    public const UNIT_PCS_A_ID = '33333333-3333-4333-8333-333333333301';

    public const ITEM_KIT_A_ID = '44444444-4444-4444-8444-444444444401';

    public const VARIANT_KIT_A_ID = '55555555-5555-4555-8555-555555555501';

    public const STOCKROOM_A_ID = '66666666-6666-4666-8666-666666666601';

    public const BOOTH_LOC_A_ID = '66666666-6666-4666-8666-666666666602';

    public const POLICY_IPC_AUTH_ID = 'f5e09dc1-90db-489f-9e7f-a5bc0b46d8d2';

    public const POLICY_OPENING_REF_ID = '7515a6fd-3343-4138-9e96-3092577d43df';

    public const POLICY_VALUATION_ID = '27106b4c-7a5b-47f1-8e73-250053ff955a';

    public const EFREN_RF_APPROVER_GRANT_ID = '01a255e8-a719-73dd-bfe0-679d3d00a66f';

    public const CASH_ACCOUNT_ID = '88888888-8888-4888-8888-888888888801';

    public const GCASH_ACCOUNT_ID = '88888888-8888-4888-8888-888888888802';

    /**
     * Reset non-production rehearsal tables and seed deterministic Stage 1-4 fixtures.
     *
     * @return array<string, mixed>
     */
    public function seed(bool $incompleteOpening = false): array
    {
        if (app()->environment('production')) {
            throw new RuntimeException('DemoRehearsalSeeder cannot run in the production environment.');
        }

        $now = now('UTC');
        $effectiveFrom = $now->copy()->subDays(7);
        $validFrom = $now->copy()->subDays(7);

        $this->resetDatabaseTables();

        Chapter::create([
            'id' => self::CHAPTER_A_ID,
            'code' => 'REH-CH-A',
            'name' => 'Chapter A (Primary Rehearsal)',
            'status' => 'live',
            'version' => 1,
        ]);

        Chapter::create([
            'id' => self::CHAPTER_B_ID,
            'code' => 'REH-CH-B',
            'name' => 'Chapter B (Secondary Rehearsal)',
            'status' => 'live',
            'version' => 1,
        ]);

        $accounts = [
            [
                'id' => self::LEADER_ID,
                'email' => 'leader@ysp.rehearsal.test',
                'name' => 'Leader (Rehearsal)',
                'password' => 'dd41128a79ccd41d888724c961f63f667080',
                'totp_secret' => 'W4VQIBHE6YJTQ2VZPP4DJ2KSAOSWG64W',
                'chapters' => [
                    self::CHAPTER_A_ID => ['CHAPTER_HEAD', 'INVENTORY'],
                    self::CHAPTER_B_ID => ['CHAPTER_HEAD', 'INVENTORY'],
                ],
            ],
            [
                'id' => self::GLENN_ID,
                'email' => 'glenn@ysp.rehearsal.test',
                'name' => 'Glenn (Rehearsal)',
                'password' => 'f5760c7027395026838ef40832d47bff868c',
                'totp_secret' => null,
                'chapters' => [
                    self::CHAPTER_A_ID => ['COMMITTEE_REQUESTER', 'PURCHASING', 'RECEIVING', 'SALES_OFFICER', 'BOOTH_CUSTODIAN', 'BOOTH_CASHIER'],
                    self::CHAPTER_B_ID => ['COMMITTEE_REQUESTER'],
                ],
            ],
            [
                'id' => self::EFREN_ID,
                'email' => 'efren@ysp.rehearsal.test',
                'name' => 'Efren (Rehearsal)',
                'password' => 'cd952305f0d53cc961142fb1d48078e6f528',
                'totp_secret' => 'I2LMSBJTOFC2QN7A67NHCXZD6SLTXDQK',
                'chapters' => [
                    self::CHAPTER_A_ID => ['FINANCE', 'INDEPENDENT_REVIEWER', 'RF_APPROVER', 'RECEIVING', 'DISPATCH', 'SALES_REVIEWER'],
                ],
            ],
            [
                'id' => self::INVENTORY_ONLY_ID,
                'email' => 'inventory.only@ysp.rehearsal.test',
                'name' => 'Inventory Only (Rehearsal)',
                'password' => 'RehearsalPass2026!Inv',
                'totp_secret' => null,
                'chapters' => [
                    self::CHAPTER_A_ID => ['INVENTORY'],
                ],
            ],
            [
                'id' => self::REQUESTER_ONLY_ID,
                'email' => 'requester.only@ysp.rehearsal.test',
                'name' => 'Requester Only (Rehearsal)',
                'password' => 'RehearsalPass2026!Req',
                'totp_secret' => null,
                'chapters' => [
                    self::CHAPTER_A_ID => ['COMMITTEE_REQUESTER'],
                ],
            ],
            [
                'id' => self::REVIEWER_ONLY_ID,
                'email' => 'reviewer.only@ysp.rehearsal.test',
                'name' => 'RF Approver Only (Rehearsal)',
                'password' => 'RehearsalPass2026!Rev',
                'totp_secret' => 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP',
                'chapters' => [
                    self::CHAPTER_A_ID => ['RF_APPROVER'],
                ],
            ],
            [
                'id' => self::FINANCE_TWO_ID,
                'email' => 'finance2@ysp.rehearsal.test',
                'name' => 'Second Finance (Rehearsal)',
                'password' => 'RehearsalPass2026!Fin2',
                'totp_secret' => 'KRSXG5CTMVRXEZLUKRSXG5CTMVRXEZLU',
                'chapters' => [
                    self::CHAPTER_A_ID => ['FINANCE'],
                ],
            ],
            [
                'id' => self::CHAPTER_B_LEAD_ID,
                'email' => 'chapterb.lead@ysp.rehearsal.test',
                'name' => 'Chapter B Lead (Rehearsal)',
                'password' => 'RehearsalPass2026!ChB',
                'totp_secret' => 'MZXW6YTBOIMZXW6YTBOIMZXW6YTBOIMZ',
                'chapters' => [
                    self::CHAPTER_B_ID => ['CHAPTER_HEAD', 'INVENTORY'],
                ],
            ],
        ];

        foreach ($accounts as $account) {
            User::create([
                'id' => $account['id'],
                'public_id' => $account['email'],
                'name' => $account['name'],
                'email' => $account['email'],
                'password_hash' => password_hash($account['password'], PASSWORD_BCRYPT),
                'status' => 'active',
                'version' => 1,
            ]);

            if ($account['totp_secret'] !== null) {
                UserMfaCredential::create([
                    'id' => (string) Str::uuid(),
                    'user_id' => $account['id'],
                    'secret' => '',
                    'encrypted_seed' => $account['totp_secret'],
                    'is_confirmed' => true,
                    'version' => 1,
                ]);
            }

            foreach ($account['chapters'] as $chapterId => $duties) {
                ChapterMembership::create([
                    'id' => (string) Str::uuid(),
                    'chapter_id' => $chapterId,
                    'user_id' => $account['id'],
                    'membership_status' => 'active',
                    'effective_from' => $effectiveFrom,
                    'version' => 1,
                ]);

                foreach ($duties as $duty) {
                    $grantId = ($account['id'] === self::EFREN_ID && $chapterId === self::CHAPTER_A_ID && $duty === 'RF_APPROVER')
                        ? self::EFREN_RF_APPROVER_GRANT_ID
                        : (string) Str::uuid();

                    $scope = in_array($duty, ['CHAPTER_HEAD', 'BUDGET_APPROVER', 'FINANCE'], true)
                        ? ['unit_id' => null, 'limit_php' => '100000.00']
                        : null;

                    DutyGrant::create([
                        'id' => $grantId,
                        'chapter_id' => $chapterId,
                        'user_id' => $account['id'],
                        'duty_code' => $duty,
                        'status' => 'active',
                        'is_alternate' => false,
                        'scope' => $scope,
                        'valid_from' => $validFrom,
                        'valid_until' => null,
                        'version' => 1,
                    ]);
                }
            }
        }

        DB::table('chapter_organizational_units')->insert([
            [
                'id' => self::OPS_UNIT_A_ID,
                'chapter_id' => self::CHAPTER_A_ID,
                'ended_at' => null,
                'code' => 'CEB-OPS',
                'name' => 'Cebu Operations Unit',
            ],
            [
                'id' => '22222222-2222-4222-8222-222222222202',
                'chapter_id' => self::CHAPTER_B_ID,
                'ended_at' => null,
                'code' => 'DVO-OPS',
                'name' => 'Chapter B Operations Unit',
            ],
        ]);

        DB::table('chapter_events')->insert([
            [
                'id' => self::EVENT_A_ID,
                'chapter_id' => self::CHAPTER_A_ID,
                'code' => 'CEB-FAIR-2026',
                'name' => 'YSP Cebu Annual Fair 2026',
                'status' => 'active',
                'starts_at' => $now->copy()->subDays(5)->format('Y-m-d H:i:s'),
                'ends_at' => $now->copy()->addDays(25)->format('Y-m-d H:i:s'),
            ],
        ]);

        CatalogueUnit::create([
            'id' => self::UNIT_PCS_A_ID,
            'chapter_id' => self::CHAPTER_A_ID,
            'code' => 'PCS',
            'name' => 'Pieces',
            'quantity_kind' => 'piece',
            'quantity_scale' => 0,
            'reason' => null,
            'quantity_identity_locked' => false,
            'state' => 'active',
            'material_version' => 1,
        ]);

        CatalogueItem::create([
            'id' => self::ITEM_KIT_A_ID,
            'chapter_id' => self::CHAPTER_A_ID,
            'code' => 'S1KIT',
            'name' => 'Stage 1 Demo Kit',
            'description' => 'Stage 1 Demo Kit for rehearsal testing',
            'category' => 'kits',
            'unit_id' => self::UNIT_PCS_A_ID,
            'settings' => null,
            'material_version' => 1,
            'is_active' => true,
            'state' => 'active',
        ]);

        CatalogueVariant::create([
            'id' => self::VARIANT_KIT_A_ID,
            'chapter_id' => self::CHAPTER_A_ID,
            'item_id' => self::ITEM_KIT_A_ID,
            'sku' => 'S1KITV2',
            'code' => 'S1KITV2',
            'name' => 'Stage 1 Demo Kit Standard',
            'label' => 'Stage 1 Demo Kit Standard',
            'unit_id' => self::UNIT_PCS_A_ID,
            'quantity_scale' => 0,
            'quantity_identity_locked' => false,
            'attributes_json' => null,
            'settings' => null,
            'material_version' => 1,
            'is_active' => true,
            'state' => 'active',
        ]);

        CatalogueLocation::create([
            'id' => self::STOCKROOM_A_ID,
            'chapter_id' => self::CHAPTER_A_ID,
            'code' => 'CEB-MAIN-STK',
            'name' => 'Cebu Main Stockroom',
            'kind' => 'stockroom',
            'zone' => null,
            'shelf' => null,
            'custodian_id' => self::LEADER_ID,
            'is_active' => true,
            'state' => 'active',
            'material_version' => 1,
        ]);

        CatalogueLocation::create([
            'id' => self::BOOTH_LOC_A_ID,
            'chapter_id' => self::CHAPTER_A_ID,
            'code' => 'CEB-BOOTH-1',
            'name' => 'Cebu Event Booth 1',
            'kind' => 'booth',
            'zone' => null,
            'shelf' => null,
            'custodian_id' => self::GLENN_ID,
            'is_active' => true,
            'state' => 'active',
            'material_version' => 1,
        ]);

        // Isolated Chapter B catalogue for cross-chapter verification
        CatalogueUnit::create([
            'id' => 'b3333333-3333-4333-8333-333333333301',
            'chapter_id' => self::CHAPTER_B_ID,
            'code' => 'PCS',
            'name' => 'Pieces',
            'quantity_kind' => 'piece',
            'quantity_scale' => 0,
            'reason' => null,
            'quantity_identity_locked' => false,
            'state' => 'active',
            'material_version' => 1,
        ]);
        CatalogueItem::create([
            'id' => 'b4444444-4444-4444-8444-444444444401',
            'chapter_id' => self::CHAPTER_B_ID,
            'code' => 'CHBKIT',
            'name' => 'Chapter B Isolated Kit',
            'description' => 'Chapter B isolated rehearsal item',
            'category' => 'kits',
            'unit_id' => 'b3333333-3333-4333-8333-333333333301',
            'settings' => null,
            'material_version' => 1,
            'is_active' => true,
            'state' => 'active',
        ]);
        CatalogueVariant::create([
            'id' => 'b5555555-5555-4555-8555-555555555501',
            'chapter_id' => self::CHAPTER_B_ID,
            'item_id' => 'b4444444-4444-4444-8444-444444444401',
            'sku' => 'CHBKIT-S',
            'code' => 'CHBKIT-S',
            'name' => 'Chapter B Kit Standard',
            'label' => 'Chapter B Kit Standard',
            'unit_id' => 'b3333333-3333-4333-8333-333333333301',
            'quantity_scale' => 0,
            'quantity_identity_locked' => false,
            'attributes_json' => null,
            'settings' => null,
            'material_version' => 1,
            'is_active' => true,
            'state' => 'active',
        ]);
        CatalogueLocation::create([
            'id' => 'b6666666-6666-4666-8666-666666666601',
            'chapter_id' => self::CHAPTER_B_ID,
            'code' => 'DVO-MAIN-STK',
            'name' => 'Chapter B Stockroom',
            'kind' => 'stockroom',
            'zone' => null,
            'shelf' => null,
            'custodian_id' => self::CHAPTER_B_LEAD_ID,
            'is_active' => true,
            'state' => 'active',
            'material_version' => 1,
        ]);

        // Opening policies
        if (! $incompleteOpening) {
            $this->seedPolicy(
                self::CHAPTER_A_ID,
                self::POLICY_IPC_AUTH_ID,
                'ipc_authorization',
                'CHAPTER_HEAD',
                self::LEADER_ID,
                'IpcAuthorizationPolicyValue',
                null,
                [
                    'cutoff_at' => $now->copy()->startOfDay()->format('Y-m-d\TH:i:s.u\Z'),
                    'count_team_ids' => [self::LEADER_ID, self::EFREN_ID, self::INVENTORY_ONLY_ID],
                    'suspension_record_reference' => 'REH-SUSP-001',
                ],
                $effectiveFrom,
            );
        }

        $this->seedPolicy(
            self::CHAPTER_A_ID,
            self::POLICY_OPENING_REF_ID,
            'reference_series',
            'CHAPTER_HEAD',
            self::LEADER_ID,
            'OpeningReferencePolicyValue',
            null,
            [
                'ipc_prefix' => 'REH-IPC',
                'rm_prefix' => 'REH-RM',
                'minimum_digits' => 6,
            ],
            $effectiveFrom,
        );

        $this->seedPolicy(
            self::CHAPTER_A_ID,
            self::POLICY_VALUATION_ID,
            'valuation_rounding',
            'FINANCE',
            self::EFREN_ID,
            'OpeningValuationPolicyValue',
            null,
            [
                'currency' => 'PHP',
                'round_at' => 'accepted_line',
                'rounding_mode' => 'half_up',
                'unit_value_scale' => 2,
                'valuation_basis_reference' => 'Synthetic acquisition cost',
            ],
            $effectiveFrom,
            approved: ! $incompleteOpening,
        );

        // Catalogue & Stage 1-4 policies for Chapter A
        $this->seedPolicy(
            self::CHAPTER_A_ID,
            '99000000-0000-4000-8000-000000000001',
            'quantity_scale',
            'CHAPTER_HEAD',
            self::LEADER_ID,
            'CatalogueQuantityPolicyValue',
            self::VARIANT_KIT_A_ID,
            [
                'unit_id' => self::UNIT_PCS_A_ID,
                'quantity_kind' => 'piece',
                'quantity_scale' => 0,
            ],
            $effectiveFrom,
        );
        $this->seedPolicy(
            self::CHAPTER_A_ID,
            '99000000-0000-4000-8000-000000000002',
            'rop',
            'CHAPTER_HEAD',
            self::LEADER_ID,
            'CatalogueThresholdPolicyValue',
            self::ITEM_KIT_A_ID,
            [
                'unit_id' => self::UNIT_PCS_A_ID,
                'quantity' => '10',
            ],
            $effectiveFrom,
        );
        $this->seedPolicy(
            self::CHAPTER_A_ID,
            '99000000-0000-4000-8000-000000000003',
            'target_level',
            'CHAPTER_HEAD',
            self::LEADER_ID,
            'CatalogueThresholdPolicyValue',
            self::ITEM_KIT_A_ID,
            [
                'unit_id' => self::UNIT_PCS_A_ID,
                'quantity' => '100',
            ],
            $effectiveFrom,
        );
        $this->seedPolicy(
            self::CHAPTER_A_ID,
            '99000000-0000-4000-8000-000000000004',
            'price',
            'FINANCE',
            self::EFREN_ID,
            'CataloguePricePolicyValue',
            self::VARIANT_KIT_A_ID,
            [
                'amount' => '25.00',
                'currency' => 'PHP',
            ],
            $effectiveFrom,
        );
        $this->seedPolicy(
            self::CHAPTER_A_ID,
            '99000000-0000-4000-8000-000000000005',
            'rf_approval_route',
            'CHAPTER_HEAD',
            self::LEADER_ID,
            'RfApprovalRoutePolicyValue',
            null,
            [
                'routes' => [
                    [
                        'requesting_unit_id' => self::OPS_UNIT_A_ID,
                        'primary_approver_grant_id' => self::EFREN_RF_APPROVER_GRANT_ID,
                        'alternate_authorization_ids' => [],
                    ],
                ],
            ],
            $effectiveFrom,
        );
        $this->seedPolicy(
            self::CHAPTER_A_ID,
            '99000000-0000-4000-8000-000000000006',
            'allocation_priority',
            'CHAPTER_HEAD',
            self::LEADER_ID,
            'AllocationPriorityPolicyValue',
            null,
            [
                'overrides' => [],
                'priorities' => [
                    [
                        'rank' => 1,
                        'requesting_unit_id' => self::OPS_UNIT_A_ID,
                    ],
                ],
            ],
            $effectiveFrom,
        );
        $this->seedPolicy(
            self::CHAPTER_A_ID,
            '99000000-0000-4000-8000-000000000007',
            'purchasing_quotation_policy',
            'CHAPTER_HEAD',
            self::LEADER_ID,
            'PurchasingQuotationPolicyValue',
            null,
            [
                'tiers' => [
                    [
                        'min_amount_php' => '0.00',
                        'max_amount_php' => null,
                        'minimum_comparable_quotes' => 1,
                    ],
                ],
                'currency' => 'PHP',
                'emergency_waiver' => [
                    'permitted' => true,
                    'require_reason' => true,
                    'approving_duties' => ['CHAPTER_HEAD'],
                    'minimum_quotes_when_waived' => 1,
                ],
            ],
            $effectiveFrom,
        );
        $this->seedPolicy(
            self::CHAPTER_A_ID,
            '99000000-0000-4000-8000-000000000008',
            'da_authorization',
            'CHAPTER_HEAD',
            self::LEADER_ID,
            'DaAuthorizationPolicyValue',
            null,
            [
                'acknowledge_duties' => ['CHAPTER_HEAD', 'FINANCE'],
                'restriction_resolve_duties' => ['CHAPTER_HEAD', 'FINANCE'],
                'require_preparer_independence' => true,
            ],
            $effectiveFrom,
        );
        $this->seedPolicy(
            self::CHAPTER_A_ID,
            '99000000-0000-4000-8000-000000000009',
            'so_sales_policy',
            'FINANCE',
            self::EFREN_ID,
            'SoSalesPolicyValue',
            null,
            [
                'default_pickup_window_days' => 3,
                'allow_custom_pickup_deadline' => false,
                'max_preparer_discount_percent' => '5.00',
                'max_reviewer_discount_percent' => '15.00',
                'require_independent_so_review' => true,
                'allow_unapproved_price_override' => false,
                'require_reason_above_discount_percent' => '2.00',
            ],
            $effectiveFrom,
        );
        $this->seedPolicy(
            self::CHAPTER_A_ID,
            '99000000-0000-4000-8000-000000000010',
            'payment_accounts',
            'FINANCE',
            self::EFREN_ID,
            'PaymentAccountsPolicyValue',
            null,
            [
                'accounts' => [
                    [
                        'payment_account_id' => self::CASH_ACCOUNT_ID,
                        'channel' => 'cash',
                        'account_code' => 'CEB-CASH-TREASURY',
                        'label' => 'YSP Cebu Cash Treasury',
                        'treasury_or_account_holder' => 'YSP Cebu Chapter',
                        'masked_account_number' => null,
                        'active' => true,
                    ],
                    [
                        'payment_account_id' => self::GCASH_ACCOUNT_ID,
                        'channel' => 'gcash',
                        'account_code' => 'CEB-GCASH-01',
                        'label' => 'YSP Cebu GCash',
                        'treasury_or_account_holder' => 'YSP Cebu Chapter',
                        'masked_account_number' => '0917****890',
                        'active' => true,
                    ],
                ],
            ],
            $effectiveFrom,
        );
        $this->seedPolicy(
            self::CHAPTER_A_ID,
            '99000000-0000-4000-8000-000000000011',
            'booth_policy',
            'FINANCE',
            self::EFREN_ID,
            'BoothPolicyValue',
            null,
            [
                'max_float_php' => '5000.00',
                'allow_manual_or_booklets' => true,
                'allow_event_price_override' => true,
                'max_manual_or_booklet_size' => 100,
                'default_remittance_window_hours' => 24,
                'require_independent_closeout_review' => true,
                'require_finance_approval_for_price_override' => true,
            ],
            $effectiveFrom,
        );
        $this->seedPolicy(
            self::CHAPTER_A_ID,
            '99000000-0000-4000-8000-000000000012',
            'adj_operational_policy',
            'CHAPTER_HEAD',
            self::LEADER_ID,
            'AdjOperationalPolicyValue',
            null,
            [
                'return_window_days' => 14,
                'ordinary_claim_approving_duties' => ['INVENTORY', 'SALES_REVIEWER'],
                'variance_fallback_approving_duties' => ['INDEPENDENT_REVIEWER', 'BUDGET_APPROVER'],
                'require_inspection_before_claim_approval' => true,
                'require_recount_before_variance_approval' => true,
            ],
            $effectiveFrom,
        );
        $this->seedPolicy(
            self::CHAPTER_A_ID,
            '99000000-0000-4000-8000-000000000013',
            'adj_financial_policy',
            'FINANCE',
            self::EFREN_ID,
            'AdjFinancialPolicyValue',
            null,
            [
                'allow_booth_cash_refunds' => true,
                'max_booth_cash_refund_php' => '1000.00',
                'require_refund_execution_proof' => true,
                'require_separate_refund_execution' => true,
                'allowed_refund_disbursement_sources' => ['chapter_treasury', 'booth_cash'],
            ],
            $effectiveFrom,
        );

        $seriesSpecs = [
            ['99000000-0000-4000-8000-000000000014', 'CHAPTER_HEAD', self::LEADER_ID, 'RfReferenceSeriesPolicyValue', 'RF', 'REH-RF'],
            ['99000000-0000-4000-8000-000000000015', 'CHAPTER_HEAD', self::LEADER_ID, 'IssueReferenceSeriesPolicyValue', 'IS_AR', 'REH-ISAR'],
            ['99000000-0000-4000-8000-000000000016', 'CHAPTER_HEAD', self::LEADER_ID, 'RepfReferenceSeriesPolicyValue', 'REPF', 'REH-REPF'],
            ['99000000-0000-4000-8000-000000000017', 'CHAPTER_HEAD', self::LEADER_ID, 'PoReferenceSeriesPolicyValue', 'PO', 'REH-PO'],
            ['99000000-0000-4000-8000-000000000018', 'CHAPTER_HEAD', self::LEADER_ID, 'DaReferenceSeriesPolicyValue', 'DA', 'REH-DA'],
            ['99000000-0000-4000-8000-000000000019', 'CHAPTER_HEAD', self::LEADER_ID, 'SoReferenceSeriesPolicyValue', 'SO', 'REH-SO'],
            ['99000000-0000-4000-8000-000000000020', 'CHAPTER_HEAD', self::LEADER_ID, 'DrReferenceSeriesPolicyValue', 'DR', 'REH-DR'],
            ['99000000-0000-4000-8000-000000000021', 'CHAPTER_HEAD', self::LEADER_ID, 'BoothReferenceSeriesPolicyValue', 'BOOTH', 'REH-BOOTH'],
            ['99000000-0000-4000-8000-000000000022', 'CHAPTER_HEAD', self::LEADER_ID, 'AdjReferenceSeriesPolicyValue', 'ADJ', 'REH-ADJ'],
            ['99000000-0000-4000-8000-000000000023', 'FINANCE', self::EFREN_ID, 'SiReferenceSeriesPolicyValue', 'SI', 'REH-SI'],
            ['99000000-0000-4000-8000-000000000024', 'FINANCE', self::EFREN_ID, 'OrReferenceSeriesPolicyValue', 'OR', 'REH-OR'],
            ['99000000-0000-4000-8000-000000000025', 'FINANCE', self::EFREN_ID, 'RfndReferenceSeriesPolicyValue', 'RFND', 'REH-RFND'],
        ];

        foreach ($seriesSpecs as [$pid, $owner, $actorId, $schema, $docKind, $prefix]) {
            $this->seedPolicy(
                self::CHAPTER_A_ID,
                $pid,
                'reference_series',
                $owner,
                $actorId,
                $schema,
                null,
                [
                    'prefix' => $prefix,
                    'year_basis' => 'Asia/Manila',
                    'document_kind' => $docKind,
                    'sequence_width' => 6,
                ],
                $effectiveFrom,
            );
        }

        return [
            'chapter_a_id' => self::CHAPTER_A_ID,
            'chapter_b_id' => self::CHAPTER_B_ID,
            'incomplete_opening' => $incompleteOpening,
            'users' => array_map(
                fn (array $a) => ['id' => $a['id'], 'email' => $a['email'], 'mfa' => $a['totp_secret'] !== null],
                $accounts,
            ),
        ];
    }

    private function seedPolicy(
        string $chapterId,
        string $policyId,
        string $policyCode,
        string $owner,
        string $actorId,
        string $schema,
        ?string $subjectId,
        array $rules,
        $effectiveFrom,
        bool $approved = true,
    ): void {
        PolicyRecord::create([
            'id' => $policyId,
            'aggregate_id' => $policyId,
            'chapter_id' => $chapterId,
            'policy_code' => $policyCode,
            'policy_version' => 1,
            'rules_json' => $rules,
            'effective_from' => $effectiveFrom,
            'effective_until' => null,
        ]);

        AuditLog::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $chapterId,
            'user_id' => $actorId,
            'action' => 'controlled:recordPolicy',
            'entity_type' => 'policy_record',
            'entity_id' => $policyId,
            'details' => [
                'version' => 1,
                'subject_id' => $subjectId,
                'ownership' => $owner === 'FINANCE' ? 'financial' : 'operational',
                'value_schema_reference' => '#/components/schemas/'.$schema,
                'value_sha256' => CanonicalJson::sha256($rules),
                'approvals' => $approved
                    ? [['authority' => $owner, 'approver_id' => $actorId]]
                    : [],
            ],
        ]);
    }

    private function resetDatabaseTables(): void
    {
        $driver = DB::getDriverName();
        $skip = ['migrations', 'sqlite_sequence', 'cache', 'cache_locks'];

        Schema::disableForeignKeyConstraints();
        try {
            if ($driver === 'mysql') {
                $tables = array_map(
                    static fn (object $row): string => (string) array_values((array) $row)[0],
                    DB::select('SHOW TABLES'),
                );
            } elseif ($driver === 'sqlite') {
                $tables = array_map(
                    static fn (object $row): string => (string) $row->name,
                    DB::select("SELECT name FROM sqlite_master WHERE type='table'"),
                );
            } else {
                $tables = [];
            }

            foreach ($tables as $table) {
                if (in_array($table, $skip, true)) {
                    continue;
                }
                DB::table($table)->delete();
            }
        } finally {
            Schema::enableForeignKeyConstraints();
        }
    }
}
