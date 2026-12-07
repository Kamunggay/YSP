<?php

declare(strict_types=1);

namespace Tests\Feature\Stage3;

use App\Models\AuditLog;
use App\Models\Buyer;
use App\Models\CatalogueItem;
use App\Models\CatalogueUnit;
use App\Models\CatalogueVariant;
use App\Models\Chapter;
use App\Models\ChapterMembership;
use App\Models\DutyGrant;
use App\Models\PolicyRecord;
use App\Models\SalesOrder;
use App\Models\SalesOrderLine;
use App\Models\User;
use App\Services\Authority\SetupPolicy;
use App\Services\Evidence\PaperEvidenceTarget;
use App\Services\Shared\CanonicalJson;
use App\Services\Shared\ReferenceSequenceService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use OTPHP\TOTP;
use Tests\Feature\Concerns\AuthenticatesBrowserOfficer;
use Tests\TestCase;

class Stage3ALegacyMigrationAndScopeTest extends TestCase
{
    use AuthenticatesBrowserOfficer;
    use DatabaseTruncation;

    private const MIGRATION_PATH = 'database/migrations/2026_11_30_000001_create_stage3_sales_and_so_reservation_tables.php';

    private const FINANCE_MIGRATION_PATH = 'database/migrations/2026_11_30_000002_create_stage3_sales_finance_and_backorder_tables.php';

    private const STAGE4_MIGRATION_PATHS = [
        'database/migrations/2026_12_05_000001_add_stage4a_booth_queries_schema.php',
        'database/migrations/2026_12_06_000001_create_stage4a_booth_tables.php',
        'database/migrations/2026_12_06_000002_create_stage4b_booth_closeout_and_adj_tables.php',
        'database/migrations/2026_12_06_000003_create_stage4c_adj_claims_and_financial_resolutions_tables.php',
        'database/migrations/2026_12_06_000003_create_supplier_followups.php',
        'database/migrations/2026_12_07_000001_add_replacement_consumed_ranges_to_inventory_lots.php',
        'database/migrations/2026_12_07_000002_support_stage4c_payment_receipts_and_refund_credit.php',
    ];

    protected function beforeTruncatingDatabase(): void
    {
        if (DB::getDriverName() === 'sqlite' && ! Schema::hasTable('migrations')) {
            RefreshDatabaseState::$migrated = false;
            static::$allTables = [];
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('evidence');
    }

    protected function tearDown(): void
    {
        try {
            if (
                ! Schema::hasTable('so_stock_reservations')
                || ! Schema::hasTable('payments')
                || ! Schema::hasColumn('financial_resolution_obligations', 'resolved_at')
            ) {
                Artisan::call('migrate:fresh', ['--force' => true]);
            } elseif (
                ! Schema::hasTable('booths')
                || ! Schema::hasTable('adjs')
                || ! Schema::hasTable('financial_resolutions')
                || ! Schema::hasTable('supplier_followups')
                || ! Schema::hasColumn('inventory_lots', 'replacement_consumed_ranges')
                || ! Schema::hasColumn('payment_refund_adjustments', 'unallocated_credit_reduction_php')
            ) {
                Artisan::call('migrate', ['--force' => true]);
            }
            $this->truncateTablesForAllConnections();
        } finally {
            parent::tearDown();
        }
    }

    public function test_populated_upgrade_canonical_read_rollback_and_reapply_preserves_legacy_schema_uniqueness_and_records(): void
    {
        $this->assertTrue(Schema::hasTable('payments'));
        $this->assertSame(0, Artisan::call('migrate:rollback', ['--path' => self::FINANCE_MIGRATION_PATH, '--force' => true]));
        Artisan::call('migrate:rollback', ['--path' => self::MIGRATION_PATH, '--force' => true]);
        $this->assertFalse(Schema::hasTable('so_stock_reservations'));
        $this->assertFalse(Schema::hasColumn('sales_orders', 'so_reference'));

        $isMysql = DB::getDriverName() === 'mysql';
        $preColumns = $isMysql ? $this->mysqlColumnSnapshot() : [];
        $preUnique = $isMysql ? $this->mysqlSoNumberUniqueSnapshot() : [];
        if ($isMysql) {
            $this->assertNotEmpty($preUnique);
        }

        $chapterA = (string) Str::uuid();
        $chapterB = (string) Str::uuid();
        $officerId = (string) Str::uuid();
        $reviewerId = (string) Str::uuid();
        $headId = (string) Str::uuid();
        $financeId = (string) Str::uuid();

        Chapter::create(['id' => $chapterA, 'code' => 'CEB-MIG-A', 'name' => 'Cebu Migration A', 'status' => 'live', 'version' => 1]);
        Chapter::create(['id' => $chapterB, 'code' => 'DVO-MIG-B', 'name' => 'Davao Migration B', 'status' => 'live', 'version' => 1]);

        foreach ([
            $officerId => ['mig.officer@ysp.invalid', 'Migration Officer', [$chapterA, $chapterB], 'SALES_OFFICER'],
            $reviewerId => ['mig.reviewer@ysp.invalid', 'Migration Reviewer', [$chapterA], 'SALES_REVIEWER'],
            $headId => ['mig.head@ysp.invalid', 'Migration Head', [$chapterA, $chapterB], 'CHAPTER_HEAD'],
            $financeId => ['mig.finance@ysp.invalid', 'Migration Finance', [$chapterA, $chapterB], 'FINANCE'],
        ] as $uid => [$email, $name, $chapters, $duty]) {
            $user = User::create([
                'id' => $uid,
                'public_id' => $email,
                'name' => $name,
                'email' => $email,
                'password_hash' => hash('sha256', 'Password123!'),
                'status' => 'active',
                'version' => 1,
            ]);
            $user->mfaCredential()->create([
                'secret' => '',
                'encrypted_seed' => TOTP::generate()->getSecret(),
                'is_confirmed' => true,
            ]);
            foreach ($chapters as $cid) {
                ChapterMembership::create([
                    'id' => (string) Str::uuid(),
                    'chapter_id' => $cid,
                    'user_id' => $uid,
                    'membership_status' => 'active',
                    'version' => 1,
                ]);
                DutyGrant::create([
                    'id' => (string) Str::uuid(),
                    'chapter_id' => $cid,
                    'user_id' => $uid,
                    'duty_code' => $duty,
                    'status' => 'active',
                    'is_alternate' => false,
                    'valid_from' => now()->subDay(),
                    'version' => 1,
                ]);
            }
        }

        $pieceUnitA = (string) Str::uuid();
        $measuredUnitA = (string) Str::uuid();
        $pieceVariantA = (string) Str::uuid();
        $measuredVariantA = (string) Str::uuid();
        $this->seedCatalogue($chapterA, $pieceUnitA, $measuredUnitA, $pieceVariantA, $measuredVariantA);

        $pieceUnitB = (string) Str::uuid();
        $measuredUnitB = (string) Str::uuid();
        $pieceVariantB = (string) Str::uuid();
        $measuredVariantB = (string) Str::uuid();
        $this->seedCatalogue($chapterB, $pieceUnitB, $measuredUnitB, $pieceVariantB, $measuredVariantB);

        $buyerA = (string) Str::uuid();
        $buyerB = (string) Str::uuid();
        $legacyTs = '2026-11-01 08:00:00';
        $longAddress = str_repeat('Mango Avenue ', 26);

        DB::table('buyers')->insert([
            [
                'id' => $buyerA,
                'chapter_id' => $chapterA,
                'name' => 'St. Jude Parish',
                'organization_name' => 'Parish Youth Council',
                'contact_person' => '   ',
                'phone' => '+639171234567',
                'email' => 'not-a-valid-email',
                'address' => $longAddress,
                'created_at' => $legacyTs,
                'updated_at' => $legacyTs,
            ],
            [
                'id' => $buyerB,
                'chapter_id' => $chapterB,
                'name' => 'Davao Youth Org',
                'organization_name' => 'Davao Org',
                'contact_person' => 'Maria Cruz',
                'phone' => '+639181234567',
                'email' => 'davao@ysp.invalid',
                'address' => 'Davao City',
                'created_at' => $legacyTs,
                'updated_at' => $legacyTs,
            ],
        ]);

        $legacySoA = (string) Str::uuid();
        $crossBuyerSo = (string) Str::uuid();
        $lineA1 = (string) Str::uuid();
        $lineA2 = (string) Str::uuid();

        DB::table('sales_orders')->insert([
            [
                'id' => $legacySoA,
                'chapter_id' => $chapterA,
                'so_number' => 'CEB-LEGACY-2026-0001',
                'buyer_id' => $buyerA,
                'order_date' => '2026-11-02',
                'target_delivery_date' => '2026-11-10',
                'status' => 'APPROVED',
                'rejection_reason' => null,
                'terms_conditions' => 'Legacy payment terms',
                'terms_version' => 1,
                'version' => 2,
                'created_by' => $officerId,
                'approved_by' => $reviewerId,
                'created_at' => '2026-11-02 09:00:00',
                'updated_at' => '2026-11-02 10:00:00',
            ],
            [
                'id' => $crossBuyerSo,
                'chapter_id' => $chapterA,
                'so_number' => 'CEB-CROSS-2026-0002',
                'buyer_id' => $buyerB,
                'order_date' => '2026-11-03',
                'target_delivery_date' => '2026-11-11',
                'status' => 'DRAFT',
                'rejection_reason' => null,
                'terms_conditions' => null,
                'terms_version' => 1,
                'version' => 1,
                'created_by' => 'legacy-staff-non-uuid',
                'approved_by' => null,
                'created_at' => '2026-11-03 09:00:00',
                'updated_at' => '2026-11-03 09:00:00',
            ],
        ]);

        DB::table('sales_order_lines')->insert([
            [
                'id' => $lineA1,
                'so_id' => $legacySoA,
                'variant_id' => $measuredVariantA,
                'unit_id' => $measuredUnitA,
                'ordered_quantity' => 10.50,
                'unit_price' => 150.00,
                'line_total' => 1575.00,
                'reserved_quantity' => 3.25,
                'backordered_quantity' => 7.25,
                'delivered_quantity' => 0.00,
                'line_status' => 'ACTIVE',
                'material_version' => 1,
                'created_at' => '2026-11-02 09:00:01',
                'updated_at' => '2026-11-02 09:00:01',
            ],
            [
                'id' => $lineA2,
                'so_id' => $legacySoA,
                'variant_id' => $pieceVariantA,
                'unit_id' => $pieceUnitA,
                'ordered_quantity' => 4.00,
                'unit_price' => 100.00,
                'line_total' => 400.00,
                'reserved_quantity' => 4.00,
                'backordered_quantity' => 0.00,
                'delivered_quantity' => 4.00,
                'line_status' => 'ACTIVE',
                'material_version' => 1,
                'created_at' => '2026-11-02 09:00:02',
                'updated_at' => '2026-11-02 09:00:02',
            ],
        ]);

        // Upgrade populated database
        Artisan::call('migrate', ['--path' => self::MIGRATION_PATH, '--force' => true]);
        $this->assertTrue(Schema::hasTable('so_stock_reservations'));
        $this->assertTrue(Schema::hasColumn('sales_order_lines', 'canonical_ordered_quantity'));

        if ($isMysql) {
            $this->assertLegacyColumnsUnchanged($preColumns);
            $this->assertSame($preUnique, $this->mysqlSoNumberUniqueSnapshot());
        }

        // Legacy uniqueness constraint on sales_orders.so_number remains enforced
        $duplicateThrew = false;
        try {
            DB::table('sales_orders')->insert([
                'id' => (string) Str::uuid(),
                'chapter_id' => $chapterB,
                'so_number' => 'CEB-LEGACY-2026-0001',
                'buyer_id' => $buyerB,
                'order_date' => '2026-11-04',
                'target_delivery_date' => '2026-11-12',
                'status' => 'DRAFT',
                'version' => 1,
                'created_by' => $officerId,
                'created_at' => $legacyTs,
                'updated_at' => $legacyTs,
            ]);
        } catch (QueryException) {
            $duplicateThrew = true;
        }
        $this->assertTrue($duplicateThrew, 'Legacy sales_orders_so_number_unique constraint must remain enforced.');

        // Cross-chapter buyer on legacy SO must not leak foreign PII into buyer_snapshot; canonical read uses safe fallback & valid UUID prepared_by
        $this->assertNull(DB::table('sales_orders')->where('id', $crossBuyerSo)->value('buyer_snapshot'));
        $this->asBrowserOfficer($officerId)
            ->get("/api/v1/chapters/{$chapterA}/sales-orders/{$crossBuyerSo}")
            ->assertOk()
            ->assertJsonPath('data.buyer_snapshot.display_name', 'Legacy Buyer')
            ->assertJsonPath('data.buyer_snapshot.organization_name', null)
            ->assertJsonPath('data.prepared_by.user_id', '00000000-0000-0000-0000-000000000000');

        // Canonical list status filter includes migrated legacy uppercase SOs
        $this->asBrowserOfficer($officerId)
            ->get("/api/v1/chapters/{$chapterA}/sales-orders?status=approved")
            ->assertOk()
            ->assertJsonPath('data.0.id', $legacySoA);

        // Canonical Buyer and SO reads return migrated data with valid chapter-scoped BuyerSnapshot
        $this->asBrowserOfficer($officerId)
            ->get("/api/v1/chapters/{$chapterA}/buyers/{$buyerA}")
            ->assertOk()
            ->assertJsonPath('data.display_name', 'St. Jude Parish')
            ->assertJsonPath('data.status', 'active');

        $readSo = $this->asBrowserOfficer($officerId)
            ->get("/api/v1/chapters/{$chapterA}/sales-orders/{$legacySoA}")
            ->assertOk()
            ->assertJsonPath('data.so_reference', 'CEB-LEGACY-2026-0001')
            ->assertJsonPath('data.status', 'approved')
            ->assertJsonPath('data.buyer_snapshot.buyer_id', $buyerA)
            ->assertJsonPath('data.buyer_snapshot.display_name', 'St. Jude Parish')
            ->assertJsonPath('data.buyer_snapshot.contact_person', null)
            ->assertJsonPath('data.buyer_snapshot.email', null)
            ->assertJsonPath('data.buyer_snapshot.login_account_supported', false)
            ->assertJsonPath('data.prepared_by.user_id', $officerId)
            ->assertJsonPath('data.reviewed_by.user_id', $reviewerId)
            ->assertJsonPath('data.lines.0.line_number', 1)
            ->assertJsonPath('data.lines.0.ordered_quantity', '10.500000')
            ->assertJsonPath('data.lines.0.reserved_quantity', '3.250000')
            ->assertJsonPath('data.lines.0.shortage_quantity', '7.250000')
            ->assertJsonPath('data.lines.0.demand_state', 'reserved_unpaid')
            ->assertJsonPath('data.lines.1.line_number', 2)
            ->assertJsonPath('data.lines.1.ordered_quantity', '4')
            ->assertJsonPath('data.lines.1.fulfilled_quantity', '4')
            ->assertJsonPath('data.lines.1.demand_state', 'fulfilled')
            ->json('data');

        $this->assertSame(300, mb_strlen((string) $readSo['buyer_snapshot']['address']));

        // Canonical Stage 3 SO preserves 6-decimal precision via canonical_ordered_quantity & avoids global so_number collision across chapters
        $this->seedStage3SoPolicies($chapterA, $headId, $financeId, $measuredVariantA, $measuredUnitA, 6);
        $this->seedStage3SoPolicies($chapterB, $headId, $financeId, $measuredVariantB, $measuredUnitB, 6);

        $createdA = $this->asBrowserOfficer($officerId, (string) Str::uuid())
            ->postJson("/api/v1/chapters/{$chapterA}/sales-orders", [
                'buyer_id' => $buyerA,
                'buyer_material_version' => 1,
                'order_kind' => 'standard',
                'pickup_deadline_at' => null,
                'notes' => 'Scale 6 order',
                'lines' => [[
                    'variant_id' => $measuredVariantA,
                    'unit_id' => $measuredUnitA,
                    'ordered_quantity' => '1.234567',
                    'discount_percent' => '0.00',
                    'discount_reason' => null,
                    'notes' => null,
                ]],
            ])
            ->assertCreated()
            ->assertJsonPath('data.lines.0.ordered_quantity', '1.234567')
            ->json('data');

        $createdB = $this->asBrowserOfficer($officerId, (string) Str::uuid())
            ->postJson("/api/v1/chapters/{$chapterB}/sales-orders", [
                'buyer_id' => $buyerB,
                'buyer_material_version' => 1,
                'order_kind' => 'standard',
                'pickup_deadline_at' => null,
                'notes' => 'Chapter B order',
                'lines' => [[
                    'variant_id' => $measuredVariantB,
                    'unit_id' => $measuredUnitB,
                    'ordered_quantity' => '2.500000',
                    'discount_percent' => '0.00',
                    'discount_reason' => null,
                    'notes' => null,
                ]],
            ])
            ->assertCreated()
            ->json('data');

        $year = now('Asia/Manila')->year;
        $this->asBrowserOfficer($officerId, (string) Str::uuid())
            ->postJson("/api/v1/chapters/{$chapterA}/sales-orders/{$createdA['id']}/submit", [
                'expected_version' => 1, 'expected_material_version' => 1, 'notes' => null,
            ])
            ->assertOk()
            ->assertJsonPath('data.so_reference', "YSPSO-{$year}-000001");

        $this->asBrowserOfficer($officerId, (string) Str::uuid())
            ->postJson("/api/v1/chapters/{$chapterB}/sales-orders/{$createdB['id']}/submit", [
                'expected_version' => 1, 'expected_material_version' => 1, 'notes' => null,
            ])
            ->assertOk()
            ->assertJsonPath('data.so_reference', "YSPSO-{$year}-000001");

        // Rollback preserves legacy schema, uniqueness, and original legacy records verbatim
        Artisan::call('migrate:rollback', ['--path' => self::MIGRATION_PATH, '--force' => true]);
        $this->assertFalse(Schema::hasTable('so_stock_reservations'));
        $this->assertFalse(Schema::hasColumn('sales_orders', 'so_reference'));
        $this->assertFalse(Schema::hasColumn('sales_order_lines', 'canonical_ordered_quantity'));

        if ($isMysql) {
            $this->assertSame($preColumns, $this->mysqlColumnSnapshot());
            $this->assertSame($preUnique, $this->mysqlSoNumberUniqueSnapshot());
        }

        $rolledBuyer = DB::table('buyers')->where('id', $buyerA)->first();
        $this->assertSame('St. Jude Parish', $rolledBuyer->name);
        $this->assertSame($longAddress, $rolledBuyer->address);

        $rolledSo = DB::table('sales_orders')->where('id', $legacySoA)->first();
        $this->assertSame('CEB-LEGACY-2026-0001', $rolledSo->so_number);
        $this->assertSame('APPROVED', $rolledSo->status);
        $this->assertSame('2026-11-02', $rolledSo->order_date);
        $this->assertSame('2026-11-10', $rolledSo->target_delivery_date);
        $this->assertSame($officerId, $rolledSo->created_by);
        $this->assertSame($reviewerId, $rolledSo->approved_by);

        $rolledLine1 = DB::table('sales_order_lines')->where('id', $lineA1)->first();
        $this->assertSame('10.50', number_format((float) $rolledLine1->ordered_quantity, 2, '.', ''));
        $this->assertSame('3.25', number_format((float) $rolledLine1->reserved_quantity, 2, '.', ''));
        $this->assertSame('7.25', number_format((float) $rolledLine1->backordered_quantity, 2, '.', ''));
        $this->assertSame('150.00', number_format((float) $rolledLine1->unit_price, 2, '.', ''));
        $this->assertSame('1575.00', number_format((float) $rolledLine1->line_total, 2, '.', ''));

        // Reapply succeeds and canonical read still reflects backfilled legacy SO
        Artisan::call('migrate', ['--path' => self::MIGRATION_PATH, '--force' => true]);
        $this->assertTrue(Schema::hasTable('so_stock_reservations'));

        $this->asBrowserOfficer($officerId)
            ->get("/api/v1/chapters/{$chapterA}/sales-orders/{$legacySoA}")
            ->assertOk()
            ->assertJsonPath('data.so_reference', 'CEB-LEGACY-2026-0001')
            ->assertJsonPath('data.buyer_snapshot.buyer_id', $buyerA)
            ->assertJsonPath('data.lines.0.ordered_quantity', '10.500000');

        $tables = ['sales_orders', 'sales_order_lines'];
        $columns = $isMysql ? $this->mysqlColumnSnapshot() : [];
        $indexes = array_map(fn ($table) => Schema::getIndexes($table), $tables);
        $rows = array_map(fn ($table) => DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(), $tables);

        foreach (['migrate', 'migrate:rollback', 'migrate'] as $command) {
            $applied = $command === 'migrate';
            $this->assertSame(0, Artisan::call($command, ['--path' => self::FINANCE_MIGRATION_PATH, '--force' => true]));
            $this->assertSame($applied, Schema::hasTable('payments'));
            $this->assertSame($applied, Schema::hasTable('sales_invoices'));
            $this->assertSame($applied, Schema::hasColumn('sales_order_lines', 'expiry_alert_active'));
            if ($isMysql) {
                $this->assertLegacyColumnsUnchanged($columns);
            }
            foreach ($tables as $index => $table) {
                $this->assertSame($indexes[$index], Schema::getIndexes($table));
                $preserved = DB::table($table)->select(array_keys($rows[$index][0]))->orderBy('id')->get();
                $this->assertSame($rows[$index], $preserved->map(fn ($row) => (array) $row)->all());
            }
        }
    }

    public function test_finance_registers_sales_policy_and_leaves_so_series_and_acceptance_evidence_to_leader3(): void
    {
        $this->assertSame(['SoSalesPolicyValue'], SetupPolicy::SCHEMAS['so_sales_policy']);
        $this->assertNotContains('SoReferenceSeriesPolicyValue', SetupPolicy::SCHEMAS['reference_series']);
        $this->assertArrayNotHasKey('SO', ReferenceSequenceService::NUMBERED_SERIES_SCHEMAS);
        $this->assertTrue(PaperEvidenceTarget::supports('so_buyer_acceptance_evidence'));

        $chapterId = (string) Str::uuid();
        $officerId = (string) Str::uuid();
        Chapter::create(['id' => $chapterId, 'code' => 'CEB-SCOPE', 'name' => 'Scope Chapter', 'status' => 'live', 'version' => 1]);
        $user = User::create([
            'id' => $officerId, 'public_id' => 'scope@ysp.invalid', 'name' => 'Scope Officer',
            'email' => 'scope@ysp.invalid', 'password_hash' => hash('sha256', 'Password123!'),
            'status' => 'active', 'version' => 1,
        ]);
        $user->mfaCredential()->create(['secret' => '', 'encrypted_seed' => TOTP::generate()->getSecret(), 'is_confirmed' => true]);
        ChapterMembership::create(['id' => (string) Str::uuid(), 'chapter_id' => $chapterId, 'user_id' => $officerId, 'membership_status' => 'active', 'version' => 1]);
        DutyGrant::create(['id' => (string) Str::uuid(), 'chapter_id' => $chapterId, 'user_id' => $officerId, 'duty_code' => 'SALES_OFFICER', 'status' => 'active', 'is_alternate' => false, 'valid_from' => now()->subDay(), 'version' => 1]);

        $unitId = (string) Str::uuid();
        $variantId = (string) Str::uuid();
        $this->seedCatalogue($chapterId, $unitId, (string) Str::uuid(), $variantId, (string) Str::uuid());

        $buyer = Buyer::create([
            'chapter_id' => $chapterId, 'buyer_type' => 'external', 'status' => 'active',
            'display_name' => 'Scope Buyer', 'name' => 'Scope Buyer', 'version' => 1, 'material_version' => 1,
            'created_by' => $officerId,
        ]);
        $so = SalesOrder::create([
            'chapter_id' => $chapterId, 'so_reference' => 'SO-SCOPE-0001',
            'buyer_id' => $buyer->id, 'buyer_snapshot' => [
                'buyer_id' => $buyer->id, 'buyer_material_version' => 1, 'buyer_type' => 'external',
                'display_name' => 'Scope Buyer', 'organization_name' => null, 'contact_person' => null,
                'phone' => null, 'email' => null, 'address' => null, 'member_reference' => null,
                'login_account_supported' => false,
            ],
            'order_kind' => 'standard', 'status' => 'approved', 'version' => 1, 'material_version' => 1,
            'prepared_by' => $officerId, 'created_by' => $officerId,
        ]);
        $line = SalesOrderLine::create([
            'so_id' => $so->id, 'line_number' => 1, 'variant_id' => $variantId, 'unit_id' => $unitId,
            'quantity_scale' => 0, 'ordered_quantity' => '2', 'shortage_quantity' => '2',
            'demand_state' => 'backorder_awaiting_acceptance', 'approved_unit_price_php' => '100.00',
            'effective_unit_price_php' => '100.00', 'line_net_php' => '200.00', 'material_version' => 1,
        ]);

        [, $blob, $binding] = $this->storeReadyPaperEvidence(
            $chapterId,
            $officerId,
            'so_buyer_acceptance_evidence',
            $so->id,
            'Acceptance Conforme',
        );

        $this->asBrowserOfficer($officerId, (string) Str::uuid())
            ->postJson("/api/v1/chapters/{$chapterId}/sales-orders/{$so->id}/acceptance", [
                'expected_version' => 1, 'expected_material_version' => 1,
                'decision' => 'backorder', 'accepted_at' => '2026-11-26T09:00:00.000000Z',
                'channel' => 'in_person', 'evidence_id' => $binding['evidence_id'],
                'evidence_version_id' => $binding['version_id'], 'evidence_sha256' => $blob->sha256_hash,
                'line_decisions' => [[
                    'so_line_id' => $line->id,
                    'accepted_available_quantity' => '0',
                    'accepted_backorder_quantity' => '2',
                    'declined_quantity' => '0',
                ]],
                'notes' => 'Valid fixture binding.',
            ])
            ->assertOk()
            ->assertJsonPath('data.acceptance_summary.evidence_binding.bytes.evidence_id', $binding['evidence_id']);
    }

    private function seedCatalogue(
        string $chapterId,
        string $pieceUnitId,
        string $measuredUnitId,
        string $pieceVariantId,
        string $measuredVariantId,
    ): void {
        CatalogueUnit::create([
            'id' => $pieceUnitId, 'chapter_id' => $chapterId, 'code' => 'PCS', 'name' => 'Pieces',
            'quantity_kind' => 'piece', 'quantity_scale' => 0, 'state' => 'active', 'material_version' => 1,
        ]);
        CatalogueUnit::create([
            'id' => $measuredUnitId, 'chapter_id' => $chapterId, 'code' => 'KG', 'name' => 'Kilograms',
            'quantity_kind' => 'measured', 'quantity_scale' => 6, 'state' => 'active', 'material_version' => 1,
        ]);
        $itemId = (string) Str::uuid();
        CatalogueItem::create([
            'id' => $itemId, 'chapter_id' => $chapterId, 'code' => 'ITEM-MIG', 'name' => 'Migration Item',
            'unit_id' => $pieceUnitId, 'state' => 'active', 'material_version' => 1,
        ]);
        CatalogueVariant::create([
            'id' => $pieceVariantId, 'chapter_id' => $chapterId, 'item_id' => $itemId,
            'code' => 'VAR-PCS', 'sku' => 'VAR-PCS', 'name' => 'Piece Variant', 'label' => 'Piece Variant',
            'unit_id' => $pieceUnitId, 'quantity_scale' => 0, 'state' => 'active', 'material_version' => 1,
        ]);
        CatalogueVariant::create([
            'id' => $measuredVariantId, 'chapter_id' => $chapterId, 'item_id' => $itemId,
            'code' => 'VAR-KG', 'sku' => 'VAR-KG', 'name' => 'Measured Variant', 'label' => 'Measured Variant',
            'unit_id' => $measuredUnitId, 'quantity_scale' => 6, 'state' => 'active', 'material_version' => 1,
        ]);
    }

    private function seedStage3SoPolicies(
        string $chapterId,
        string $headId,
        string $financeId,
        string $variantId,
        string $unitId,
        int $scale,
    ): void {
        $records = [
            ['reference_series', 'CHAPTER_HEAD', 'SoReferenceSeriesPolicyValue', null, [
                'document_kind' => 'SO', 'prefix' => 'YSPSO', 'sequence_width' => 6, 'year_basis' => 'Asia/Manila',
            ], $headId],
            ['so_sales_policy', 'FINANCE', 'SoSalesPolicyValue', null, [
                'max_preparer_discount_percent' => '10.00',
                'max_reviewer_discount_percent' => '20.00',
                'require_reason_above_discount_percent' => '5.00',
                'allow_unapproved_price_override' => false,
                'require_independent_so_review' => true,
                'default_pickup_window_days' => 3,
                'allow_custom_pickup_deadline' => false,
            ], $financeId],
            ['quantity_scale', 'CHAPTER_HEAD', 'CatalogueQuantityPolicyValue', $variantId, [
                'unit_id' => $unitId, 'quantity_kind' => 'measured', 'quantity_scale' => $scale,
            ], $headId],
            ['price', 'FINANCE', 'CataloguePricePolicyValue', $variantId, [
                'currency' => 'PHP', 'amount' => '100.00',
            ], $financeId],
        ];

        foreach ($records as [$key, $owner, $schema, $subjectId, $value, $approverId]) {
            $id = (string) Str::uuid();
            PolicyRecord::create([
                'id' => $id, 'aggregate_id' => $id, 'chapter_id' => $chapterId, 'policy_code' => $key,
                'policy_version' => 1, 'rules_json' => $value, 'effective_from' => now()->subDay(), 'effective_until' => null,
            ]);
            AuditLog::create([
                'chapter_id' => $chapterId, 'user_id' => $approverId, 'action' => 'controlled:recordPolicy',
                'entity_type' => 'policy', 'entity_id' => $id,
                'details' => [
                    'version' => 1, 'subject_id' => $subjectId, 'value_schema_reference' => '#/components/schemas/'.$schema,
                    'value_sha256' => CanonicalJson::sha256($value), 'approvals' => [['authority' => $owner, 'approver_id' => $approverId]],
                ],
            ]);
        }
    }

    /** @return array<string, array<string, array<string, mixed>>> */
    private function mysqlColumnSnapshot(): array
    {
        $db = DB::getDatabaseName();
        $rows = DB::select(
            'SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT
             FROM INFORMATION_SCHEMA.COLUMNS
             WHERE TABLE_SCHEMA = ? AND TABLE_NAME IN (?, ?, ?)
             ORDER BY TABLE_NAME, ORDINAL_POSITION',
            [$db, 'buyers', 'sales_orders', 'sales_order_lines']
        );

        $snapshot = [];
        foreach ($rows as $row) {
            $snapshot[$row->TABLE_NAME][$row->COLUMN_NAME] = [
                'type' => $row->COLUMN_TYPE,
                'nullable' => $row->IS_NULLABLE,
                'default' => $row->COLUMN_DEFAULT,
            ];
        }

        return $snapshot;
    }

    /** @return list<array<string, mixed>> */
    private function mysqlSoNumberUniqueSnapshot(): array
    {
        $db = DB::getDatabaseName();

        return array_map(
            static fn ($row) => ['column' => $row->COLUMN_NAME, 'non_unique' => (int) $row->NON_UNIQUE, 'seq' => (int) $row->SEQ_IN_INDEX],
            DB::select(
                'SELECT COLUMN_NAME, NON_UNIQUE, SEQ_IN_INDEX
                 FROM INFORMATION_SCHEMA.STATISTICS
                 WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND INDEX_NAME = ?
                 ORDER BY SEQ_IN_INDEX',
                [$db, 'sales_orders', 'sales_orders_so_number_unique']
            )
        );
    }

    /** @param array<string, array<string, array<string, mixed>>> $preColumns */
    private function assertLegacyColumnsUnchanged(array $preColumns): void
    {
        $postColumns = $this->mysqlColumnSnapshot();
        foreach ($preColumns as $table => $columns) {
            foreach ($columns as $col => $definition) {
                $this->assertArrayHasKey($col, $postColumns[$table] ?? []);
                $this->assertSame($definition, $postColumns[$table][$col], "Legacy column {$table}.{$col} changed.");
            }
        }
    }

    public function test_populated_stage1_to_stage4_upgrade_and_repeat_migrate_preserves_records_and_is_noop(): void
    {
        foreach (array_reverse(self::STAGE4_MIGRATION_PATHS) as $migrationPath) {
            $this->assertSame(0, Artisan::call('migrate:reset', ['--path' => $migrationPath, '--force' => true]), $migrationPath);
        }

        foreach (['booths', 'booth_sales', 'adjs', 'financial_resolutions', 'supplier_followups', 'supplier_followup_histories'] as $table) {
            $this->assertFalse(Schema::hasTable($table), "Expected {$table} rolled back.");
        }
        $this->assertFalse(Schema::hasColumn('internal_rfs', 'booth_id'));
        $this->assertFalse(Schema::hasColumn('inventory_lots', 'replacement_consumed_ranges'));
        $this->assertFalse(Schema::hasColumn('financial_resolution_obligations', 'resolved_at'));

        $chapterId = (string) Str::uuid();
        $officerId = (string) Str::uuid();
        $unitId = (string) Str::uuid();
        $variantId = (string) Str::uuid();
        $locationId = (string) Str::uuid();
        $lotId = (string) Str::uuid();
        $rfId = (string) Str::uuid();
        $buyerId = (string) Str::uuid();
        $soId = (string) Str::uuid();
        $soLineId = (string) Str::uuid();
        $paymentId = (string) Str::uuid();
        $repfId = (string) Str::uuid();
        $obligationId = (string) Str::uuid();
        $ts = '2026-12-01 10:00:00.000000';

        Chapter::create(['id' => $chapterId, 'code' => 'CEB-S4UP', 'name' => 'Stage 4 Upgrade Chapter', 'status' => 'live', 'version' => 1]);
        User::create([
            'id' => $officerId, 'public_id' => 's4up@ysp.invalid', 'name' => 'Upgrade Officer',
            'email' => 's4up@ysp.invalid', 'password_hash' => hash('sha256', 'Password123!'),
            'status' => 'active', 'version' => 1,
        ]);
        $this->seedCatalogue($chapterId, $unitId, (string) Str::uuid(), $variantId, (string) Str::uuid());
        DB::table('catalogue_locations')->insert([
            'id' => $locationId, 'chapter_id' => $chapterId, 'code' => 'MAIN-UP', 'name' => 'Main Stockroom',
            'kind' => 'stockroom', 'is_active' => true, 'state' => 'active', 'material_version' => 1,
            'created_at' => $ts, 'updated_at' => $ts,
        ]);
        DB::table('inventory_lots')->insert([
            'id' => $lotId, 'chapter_id' => $chapterId, 'variant_id' => $variantId, 'unit_id' => $unitId,
            'location_id' => $locationId, 'lot_code' => 'LOT-UP-1', 'condition' => 'USABLE', 'custody' => 'STOCKROOM',
            'quantity_on_hand' => '15.0000', 'quantity_scale' => 0, 'stock_version' => 1, 'material_version' => 1,
            'created_at' => $ts, 'updated_at' => $ts,
        ]);
        DB::table('internal_rfs')->insert([
            'id' => $rfId, 'chapter_id' => $chapterId, 'rf_number' => 'YSPRF-2026-000001',
            'requester_user_id' => $officerId, 'purpose' => 'internal_use', 'status' => 'approved',
            'fulfillment_status' => 'outstanding', 'version' => 1, 'material_version' => 1, 'progress_version' => 1,
            'created_at' => $ts, 'updated_at' => $ts,
        ]);
        Buyer::create([
            'id' => $buyerId, 'chapter_id' => $chapterId, 'buyer_type' => 'member',
            'name' => 'Upgrade Buyer', 'display_name' => 'Upgrade Buyer', 'status' => 'active', 'version' => 1, 'material_version' => 1,
        ]);
        SalesOrder::create([
            'id' => $soId, 'chapter_id' => $chapterId, 'buyer_id' => $buyerId,
            'so_reference' => 'YSPSO-2026-000099', 'so_number' => 'YSPSO-2026-000099',
            'buyer_snapshot' => ['buyer_id' => $buyerId, 'display_name' => 'Upgrade Buyer'],
            'status' => 'canceled', 'prepared_by' => $officerId, 'blocks_so_closure' => true,
            'financial_resolution_status' => 'pending_stage4_resolution',
        ]);
        SalesOrderLine::create([
            'id' => $soLineId, 'so_id' => $soId, 'line_number' => 1, 'variant_id' => $variantId, 'unit_id' => $unitId,
            'quantity_scale' => 0, 'ordered_quantity' => '2', 'effective_unit_price_php' => '100.00',
            'line_net_php' => '200.00', 'demand_state' => 'canceled', 'material_version' => 1,
        ]);
        DB::table('payments')->insert([
            'id' => $paymentId, 'chapter_id' => $chapterId, 'so_id' => $soId, 'so_reference' => 'YSPSO-2026-000099',
            'buyer_snapshot' => json_encode(['buyer_id' => $buyerId, 'display_name' => 'Upgrade Buyer']),
            'status' => 'verified', 'version' => 1, 'material_version' => 1, 'currency' => 'PHP', 'channel' => 'cash',
            'payment_account_id' => (string) Str::uuid(), 'payment_account_snapshot' => json_encode(['channel' => 'cash']),
            'amount_php' => '200.00', 'allocated_total_php' => '0.00', 'unallocated_credit_php' => '200.00',
            'buyer_paid_at' => $ts, 'actual_received_at' => $ts, 'or_reference' => 'YSPOR-2026-000099',
            'submitted_by' => $officerId, 'submitted_by_json' => json_encode(['user_id' => $officerId]), 'submitted_at' => $ts,
            'verified_by' => $officerId, 'verified_by_json' => json_encode(['user_id' => $officerId]), 'verified_at' => $ts,
            'created_at' => $ts, 'updated_at' => $ts,
        ]);
        DB::table('repfs')->insert([
            'id' => $repfId, 'chapter_id' => $chapterId, 'status' => 'approved', 'version' => 1, 'material_version' => 1,
            'prepared_by' => $officerId, 'created_at' => $ts, 'updated_at' => $ts,
        ]);
        DB::table('financial_resolution_obligations')->insert([
            'id' => $obligationId, 'chapter_id' => $chapterId, 'so_id' => $soId, 'so_line_id' => $soLineId,
            'status' => 'pending_stage4_resolution', 'kind' => 'funded_so_cancellation', 'amount_php' => '200.00',
            'or_ids' => json_encode([$paymentId]), 'repf_id' => $repfId, 'reason' => 'Upgrade test obligation',
            'created_at' => $ts,
        ]);

        $preRows = [
            'chapters' => (array) DB::table('chapters')->where('id', $chapterId)->first(),
            'users' => (array) DB::table('users')->where('id', $officerId)->first(),
            'inventory_lots' => (array) DB::table('inventory_lots')->where('id', $lotId)->first(),
            'internal_rfs' => (array) DB::table('internal_rfs')->where('id', $rfId)->first(),
            'buyers' => (array) DB::table('buyers')->where('id', $buyerId)->first(),
            'sales_orders' => (array) DB::table('sales_orders')->where('id', $soId)->first(),
            'sales_order_lines' => (array) DB::table('sales_order_lines')->where('id', $soLineId)->first(),
            'payments' => (array) DB::table('payments')->where('id', $paymentId)->first(),
            'repfs' => (array) DB::table('repfs')->where('id', $repfId)->first(),
            'financial_resolution_obligations' => (array) DB::table('financial_resolution_obligations')->where('id', $obligationId)->first(),
        ];

        $this->assertSame(0, Artisan::call('migrate', ['--force' => true]));

        foreach (['booths', 'booth_sales', 'adjs', 'financial_resolutions', 'supplier_followups', 'supplier_followup_histories'] as $table) {
            $this->assertTrue(Schema::hasTable($table), "Expected {$table} created on upgrade.");
        }
        $this->assertTrue(Schema::hasColumn('internal_rfs', 'booth_id'));
        $this->assertTrue(Schema::hasColumn('inventory_lots', 'replacement_consumed_ranges'));
        $this->assertTrue(Schema::hasColumn('financial_resolution_obligations', 'resolved_at'));
        $this->assertTrue(Schema::hasColumn('payment_refund_adjustments', 'unallocated_credit_reduction_php'));

        foreach ($preRows as $table => $expectedRow) {
            $actualRow = (array) DB::table($table)->select(array_keys($expectedRow))->where('id', $expectedRow['id'])->first();
            $this->assertSame($expectedRow, $actualRow, "Pre-Stage-4 row in {$table} lost or mutated during upgrade.");
        }

        $this->assertSame(0, Artisan::call('migrate', ['--force' => true]));
        $this->assertStringContainsString('Nothing to migrate', Artisan::output());
    }
}
