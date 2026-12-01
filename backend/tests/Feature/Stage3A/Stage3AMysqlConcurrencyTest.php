<?php

declare(strict_types=1);

namespace Tests\Feature\Stage3A;

use App\Models\AuditLog;
use App\Models\Buyer;
use App\Models\CatalogueItem;
use App\Models\CatalogueLocation;
use App\Models\CatalogueUnit;
use App\Models\CatalogueVariant;
use App\Models\Chapter;
use App\Models\ChapterMembership;
use App\Models\DutyGrant;
use App\Models\InventoryLot;
use App\Models\Payment;
use App\Models\SalesInvoice;
use App\Models\SalesOrder;
use App\Models\SalesOrderLine;
use App\Models\SoReservationLotInterval;
use App\Models\SoStockReservation;
use App\Models\User;
use App\Models\VerifiedPaymentReference;
use App\Services\Sales\Participants\ProcessDueSoDeadlinesParticipantInterface;
use App\Services\Shared\CanonicalJson;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use OTPHP\TOTP;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\Tester\CommandTester;
use Tests\Feature\Concerns\AuthenticatesBrowserOfficer;
use Tests\TestCase;

class Stage3AMysqlConcurrencyTest extends TestCase
{
    use AuthenticatesBrowserOfficer;
    use DatabaseTruncation;

    private string $origin = 'https://stage3a-concurrency.example.invalid';

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::connection()->getDriverName() !== 'mysql') {
            $this->markTestSkipped('Requires real MySQL connection.');
        }

        $this->browserOrigin = $this->origin;
        config(['app.url' => $this->origin]);
        app('url')->useOrigin($this->origin);
        app('url')->forceScheme('https');
    }

    protected function tearDown(): void
    {
        $this->truncateTablesForAllConnections();
        parent::tearDown();
    }

    private function runOverlappingWorkers(string $lockSql, array $lockParams, array $jobs, bool $waitForFirstWorker = false): array
    {
        $cfg = config('database.connections.mysql');
        $dsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $cfg['host'], $cfg['port'], $cfg['database']);
        $holder = new PDO($dsn, $cfg['username'], $cfg['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

        $rootPass = getenv('MYSQL_ROOT_PASSWORD');
        $observer = ($rootPass !== false && $rootPass !== '')
            ? new PDO($dsn, 'root', $rootPass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION])
            : new PDO($dsn, $cfg['username'], $cfg['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

        $holder->beginTransaction();
        $stmt = $holder->prepare($lockSql);
        $stmt->execute($lockParams);
        $this->assertNotFalse($stmt->fetch());

        $lockWaiters = static function () use ($observer, $rootPass): int {
            $trxWaiters = (int) $observer->query("SELECT COUNT(*) FROM information_schema.innodb_trx WHERE trx_state = 'LOCK WAIT'")->fetchColumn();
            $psWaiters = ($rootPass !== false && $rootPass !== '')
                ? (int) $observer->query('SELECT COUNT(DISTINCT REQUESTING_ENGINE_TRANSACTION_ID) FROM performance_schema.data_lock_waits')->fetchColumn()
                : 0;

            return max($trxWaiters, $psWaiters);
        };

        $workerScript = base_path('tests/Fixtures/opening-post-worker.php');
        $procs = [];
        $pipesList = [];
        foreach ($jobs as $i => $job) {
            $proc = proc_open(['php', $workerScript], [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ], $pipes);
            $this->assertIsResource($proc);
            fwrite($pipes[0], json_encode($job, JSON_THROW_ON_ERROR));
            fclose($pipes[0]);
            $procs[$i] = $proc;
            $pipesList[$i] = $pipes;
            if ($waitForFirstWorker && $i === 0) {
                $queuedBy = microtime(true) + 15.0;
                while ($lockWaiters() === 0 && microtime(true) < $queuedBy && proc_get_status($proc)['running']) {
                    usleep(50_000);
                }
            }
        }

        $targetCount = count($jobs);
        $observedWaiters = 0;
        $deadline = microtime(true) + 15.0;
        while (microtime(true) < $deadline) {
            $observedWaiters = max($observedWaiters, $lockWaiters());
            if ($observedWaiters >= $targetCount) {
                break;
            }
            $allDone = true;
            foreach ($procs as $proc) {
                if (proc_get_status($proc)['running']) {
                    $allDone = false;
                    break;
                }
            }
            if ($allDone) {
                break;
            }
            usleep(50_000);
        }

        $holder->rollBack();

        $results = [];
        foreach ($procs as $i => $proc) {
            $stdout = stream_get_contents($pipesList[$i][1]);
            $stderr = stream_get_contents($pipesList[$i][2]);
            fclose($pipesList[$i][1]);
            fclose($pipesList[$i][2]);
            $exit = proc_close($proc);
            $this->assertSame(0, $exit, "Worker {$i} exited {$exit}: {$stderr} {$stdout}");
            $results[$i] = json_decode((string) $stdout, true, flags: JSON_THROW_ON_ERROR);
        }

        return [$results, $observedWaiters];
    }

    /** @return array<string, mixed> */
    private function seedFinanceChapter(string $code, string $prefix, string $cashAccountId, string $gcashAccountId): array
    {
        $chapter = Chapter::create(['id' => (string) Str::uuid(), 'code' => $code, 'name' => "Chapter {$code}", 'status' => 'live', 'version' => 1]);
        $sales = $this->createOfficer($chapter->id, ['SALES_OFFICER']);
        $fin1 = $this->createOfficer($chapter->id, ['FINANCE']);
        $fin2 = $this->createOfficer($chapter->id, ['FINANCE']);

        $op = User::create([
            'id' => (string) Str::uuid(),
            'public_id' => 'op-'.$code.'@ysp.invalid',
            'name' => 'Op',
            'email' => 'op-'.$code.'@ysp.invalid',
            'password_hash' => Hash::make('CorrectHorseBattery!1'),
            'status' => 'active',
            'version' => 1,
        ]);
        $op->mfaCredential()->create(['secret' => '', 'encrypted_seed' => TOTP::generate()->getSecret(), 'is_confirmed' => true]);
        DB::table('chapter_setup_entitlements')->insert([
            'user_id' => $op->id,
            'chapter_id' => $chapter->id,
            'procedure_id' => 'recordPolicy',
            'starts_at' => now(),
        ]);

        $csrf = $this->call('GET', $this->origin.'/api/v1/auth/csrf', server: ['HTTP_SEC_FETCH_SITE' => 'same-origin'])->assertNoContent();
        $signIn = $this->call(
            'POST',
            $this->origin.'/api/v1/auth/sign-in',
            cookies: ['ysp_session' => $csrf->getCookie('ysp_session', false)->getValue()],
            server: ['HTTP_ORIGIN' => $this->origin, 'HTTP_X_ACTION_KEY' => (string) Str::uuid(), 'HTTP_X_XSRF_TOKEN' => $csrf->getCookie('XSRF-TOKEN', false)->getValue(), 'CONTENT_TYPE' => 'application/json'],
            content: json_encode(['login' => $op->email, 'password' => 'CorrectHorseBattery!1'], JSON_THROW_ON_ERROR),
        )->assertOk();
        $seed = $op->mfaCredential()->sole()->encrypted_seed;
        $full = $this->call(
            'POST',
            $this->origin.'/api/v1/auth/authenticator/challenge',
            cookies: ['ysp_session' => $signIn->getCookie('ysp_session', false)->getValue()],
            server: ['HTTP_ORIGIN' => $this->origin, 'HTTP_X_ACTION_KEY' => (string) Str::uuid(), 'HTTP_X_XSRF_TOKEN' => $signIn->getCookie('XSRF-TOKEN', false)->getValue(), 'CONTENT_TYPE' => 'application/json'],
            content: json_encode(['authenticator_code' => TOTP::createFromSecret($seed)->at(now()->timestamp)], JSON_THROW_ON_ERROR),
        )->assertOk();
        $opToken = $full->getCookie('ysp_session', false)->getValue();

        foreach ([
            ['reference_series', 'SiReferenceSeriesPolicyValue', ['document_kind' => 'SI', 'prefix' => "{$prefix}SI", 'sequence_width' => 6, 'year_basis' => 'Asia/Manila']],
            ['reference_series', 'OrReferenceSeriesPolicyValue', ['document_kind' => 'OR', 'prefix' => "{$prefix}OR", 'sequence_width' => 6, 'year_basis' => 'Asia/Manila']],
            ['payment_accounts', 'PaymentAccountsPolicyValue', ['accounts' => [
                ['payment_account_id' => $cashAccountId, 'channel' => 'cash', 'account_code' => 'CASH', 'label' => 'Cash', 'treasury_or_account_holder' => 'YSP', 'masked_account_number' => null, 'active' => true],
                ['payment_account_id' => $gcashAccountId, 'channel' => 'gcash', 'account_code' => 'GCASH', 'label' => 'GCash', 'treasury_or_account_holder' => 'YSP', 'masked_account_number' => '****-0188', 'active' => true],
            ]]],
        ] as [$k, $schema, $val]) {
            $tid = (string) Str::uuid();
            $intent = [
                'procedure_id' => 'recordPolicy',
                'action_key' => (string) Str::uuid(),
                'operator_id' => $op->id,
                'chapter_id' => $chapter->id,
                'target_id' => $tid,
                'expected_version' => 0,
                'reason' => 'Conc seed.',
                'input' => ['setting_key' => $k, 'subject_id' => null, 'ownership' => 'financial', 'value_schema_reference' => '#/components/schemas/'.$schema, 'value' => CanonicalJson::encode($val), 'effective_from' => now()->addSecond()->toISOString(), 'effective_until' => null],
                'approvals' => [],
            ];
            $app = ['id' => (string) Str::uuid(), 'approver_id' => $fin1->id, 'authority' => 'FINANCE', 'approved_at' => now()->toISOString(), 'evidence_reference' => 'ref:'.Str::uuid()];
            AuditLog::create(['id' => $app['id'], 'chapter_id' => $chapter->id, 'user_id' => $fin1->id, 'action' => 'setup:approval', 'entity_type' => 'recordPolicy', 'entity_id' => $tid, 'details' => ['approval' => $app, 'intent_sha256' => CanonicalJson::sha256(array_diff_key($intent, ['action_key' => true, 'approvals' => true]))]]);
            $intent['approvals'] = [$app];
            $tester = new CommandTester(Artisan::all()['app:record-policy']);
            $tester->setInputs([$opToken]);
            $tester->execute(['--payload' => json_encode($intent, JSON_THROW_ON_ERROR)], ['interactive' => true]);
        }

        $unit = CatalogueUnit::create(['id' => (string) Str::uuid(), 'chapter_id' => $chapter->id, 'code' => 'PCS', 'name' => 'Pieces', 'quantity_kind' => 'piece', 'quantity_scale' => 0, 'state' => 'active', 'material_version' => 1]);
        $item = CatalogueItem::create(['id' => (string) Str::uuid(), 'chapter_id' => $chapter->id, 'code' => 'ITM-'.$code, 'name' => 'Kit', 'unit_id' => $unit->id, 'state' => 'active', 'material_version' => 1]);
        $variant = CatalogueVariant::create(['id' => (string) Str::uuid(), 'chapter_id' => $chapter->id, 'item_id' => $item->id, 'code' => 'VAR-'.$code, 'sku' => 'VAR-'.$code, 'name' => 'Kit', 'label' => 'Kit', 'unit_id' => $unit->id, 'quantity_scale' => 0, 'state' => 'active', 'material_version' => 1]);
        $location = CatalogueLocation::create(['id' => (string) Str::uuid(), 'chapter_id' => $chapter->id, 'code' => 'LOC-'.$code, 'name' => 'Room', 'kind' => 'stockroom', 'state' => 'active', 'material_version' => 1]);

        $buyer = Buyer::create(['chapter_id' => $chapter->id, 'buyer_type' => 'external', 'status' => 'active', 'display_name' => 'Buyer '.$code, 'name' => 'Buyer '.$code, 'version' => 1, 'material_version' => 1, 'created_by' => $sales->id, 'updated_by' => $sales->id]);
        $so = SalesOrder::create([
            'id' => (string) Str::uuid(), 'chapter_id' => $chapter->id, 'buyer_id' => $buyer->id, 'so_number' => $prefix.'SO-001', 'so_reference' => $prefix.'SO-001',
            'buyer_snapshot' => ['buyer_id' => $buyer->id, 'buyer_material_version' => 1, 'buyer_type' => 'external', 'display_name' => $buyer->display_name, 'organization_name' => null, 'contact_person' => null, 'phone' => null, 'email' => null, 'address' => null, 'member_reference' => null, 'login_account_supported' => false],
            'order_kind' => 'normal', 'status' => 'approved', 'version' => 3, 'material_version' => 3, 'currency' => 'PHP', 'gross_total_php' => '500.00', 'discount_total_php' => '0.00', 'net_total_php' => '500.00', 'price_policy_status' => 'approved', 'prepared_by' => $sales->id,
        ]);
        $soLine = SalesOrderLine::create([
            'id' => (string) Str::uuid(), 'so_id' => $so->id, 'line_number' => 1, 'variant_id' => $variant->id, 'unit_id' => $unit->id, 'quantity_scale' => 0,
            'ordered_quantity' => '2', 'reserved_quantity' => '2', 'shortage_quantity' => '0', 'accepted_backorder_quantity' => '0', 'fulfilled_quantity' => '0', 'canceled_quantity' => '0',
            'demand_state' => 'reserved_unpaid', 'approved_unit_price_php' => '250.00', 'discount_percent' => '0.00', 'effective_unit_price_php' => '250.00', 'line_net_php' => '500.00',
            'rsv_01_expires_at' => now('UTC')->addHours(48),
        ]);

        return compact('chapter', 'sales', 'fin1', 'fin2', 'unit', 'variant', 'location', 'buyer', 'so', 'soLine');
    }

    private function createOfficer(string $chapterId, array $duties): User
    {
        $id = (string) Str::uuid();
        $user = User::create([
            'id' => $id, 'name' => 'Officer '.substr($id, 0, 6), 'public_id' => "s3a-{$id}@example.invalid",
            'email' => "s3a-{$id}@example.invalid", 'password_hash' => Hash::make('Password'), 'status' => 'active', 'version' => 1,
        ]);
        $user->mfaCredential()->create(['secret' => '', 'encrypted_seed' => TOTP::generate()->getSecret(), 'is_confirmed' => true]);
        ChapterMembership::create(['id' => (string) Str::uuid(), 'chapter_id' => $chapterId, 'user_id' => $id, 'membership_status' => 'active', 'version' => 1]);
        foreach ($duties as $duty) {
            DutyGrant::create(['id' => (string) Str::uuid(), 'chapter_id' => $chapterId, 'user_id' => $id, 'duty_code' => $duty, 'status' => 'active', 'is_alternate' => false, 'valid_from' => now()->subDay(), 'version' => 1]);
        }

        return $user;
    }

    public function test_concurrent_issue_sales_invoice_and_cross_chapter_payment_verification(): void
    {
        $cashAccountId = (string) Str::uuid();
        $gcashAccountId = (string) Str::uuid();

        $c1 = $this->seedFinanceChapter('CEB-C1', 'CEBC', $cashAccountId, $gcashAccountId);
        $c2 = $this->seedFinanceChapter('DVO-C2', 'DVOC', $cashAccountId, $gcashAccountId);
        sleep(2);

        // 1) Two concurrent issueSalesInvoice requests on the same SO -> exactly one 201 SI, contender gets 409
        $s1 = $this->browserSessionFor($c1['fin1']->id);
        $s2 = $this->browserSessionFor($c1['fin2']->id);
        [$siResults] = $this->runOverlappingWorkers(
            'SELECT id FROM sales_orders WHERE id = ? FOR UPDATE',
            [$c1['so']->id],
            [
                ['origin' => $this->origin, 'path' => "/api/v1/chapters/{$c1['chapter']->id}/sales-orders/{$c1['so']->id}/sales-invoices", 'token' => $s1['token'], 'csrf' => $s1['csrf'], 'action_key' => (string) Str::uuid(), 'body' => ['expected_so_version' => 3, 'expected_so_material_version' => 3, 'notes' => 'Race A']],
                ['origin' => $this->origin, 'path' => "/api/v1/chapters/{$c1['chapter']->id}/sales-orders/{$c1['so']->id}/sales-invoices", 'token' => $s2['token'], 'csrf' => $s2['csrf'], 'action_key' => (string) Str::uuid(), 'body' => ['expected_so_version' => 3, 'expected_so_material_version' => 3, 'notes' => 'Race B']],
            ]
        );
        $siStatuses = array_column($siResults, 'status');
        sort($siStatuses);
        $this->assertSame([201, 409], $siStatuses, json_encode($siResults));
        $this->assertSame(1, SalesInvoice::where('so_id', $c1['so']->id)->count());

        // 2) Two chapters concurrently verify payments using the exact same (payment_account_id, channel_transaction_reference)
        $sharedRef = 'CASH-CROSS-CHAPTER-DUP-888';
        $p1 = Payment::create([
            'id' => (string) Str::uuid(), 'chapter_id' => $c1['chapter']->id, 'so_id' => $c1['so']->id, 'so_reference' => $c1['so']->so_reference,
            'buyer_snapshot' => $c1['so']->buyer_snapshot, 'status' => 'pending_verification', 'version' => 1, 'material_version' => 1, 'currency' => 'PHP',
            'channel' => 'cash', 'payment_account_id' => $cashAccountId, 'payment_account_snapshot' => ['account_code' => 'CASH'],
            'amount_php' => '500.00', 'channel_transaction_reference' => $sharedRef, 'buyer_paid_at' => now('UTC'),
            'submitted_by' => $c1['sales']->id, 'submitted_by_json' => ['user_id' => $c1['sales']->id, 'display_name' => 'Sales'], 'submitted_at' => now('UTC'),
        ]);
        $p2 = Payment::create([
            'id' => (string) Str::uuid(), 'chapter_id' => $c2['chapter']->id, 'so_id' => $c2['so']->id, 'so_reference' => $c2['so']->so_reference,
            'buyer_snapshot' => $c2['so']->buyer_snapshot, 'status' => 'pending_verification', 'version' => 1, 'material_version' => 1, 'currency' => 'PHP',
            'channel' => 'cash', 'payment_account_id' => $cashAccountId, 'payment_account_snapshot' => ['account_code' => 'CASH'],
            'amount_php' => '500.00', 'channel_transaction_reference' => $sharedRef, 'buyer_paid_at' => now('UTC'),
            'submitted_by' => $c2['sales']->id, 'submitted_by_json' => ['user_id' => $c2['sales']->id, 'display_name' => 'Sales'], 'submitted_at' => now('UTC'),
        ]);

        $sv1 = $this->browserSessionFor($c1['fin1']->id);
        $sv2 = $this->browserSessionFor($c2['fin1']->id);
        [$verResults] = $this->runOverlappingWorkers(
            'SELECT id FROM policy_records WHERE chapter_id IN (?, ?) FOR UPDATE',
            [$c1['chapter']->id, $c2['chapter']->id],
            [
                ['origin' => $this->origin, 'path' => "/api/v1/chapters/{$c1['chapter']->id}/payments/{$p1->id}/verify", 'token' => $sv1['token'], 'csrf' => $sv1['csrf'], 'action_key' => (string) Str::uuid(), 'body' => ['expected_version' => 1, 'expected_material_version' => 1, 'payment_account_id' => $cashAccountId, 'channel' => 'cash', 'verified_amount_php' => '500.00', 'channel_transaction_reference' => $sharedRef, 'actual_received_at' => now('UTC')->format('Y-m-d\TH:i:s.u\Z'), 'direct_finance_cash_self_verification' => false, 'evidence_id' => null, 'evidence_version_id' => null, 'evidence_sha256' => null, 'verification_notes' => 'Verify C1']],
                ['origin' => $this->origin, 'path' => "/api/v1/chapters/{$c2['chapter']->id}/payments/{$p2->id}/verify", 'token' => $sv2['token'], 'csrf' => $sv2['csrf'], 'action_key' => (string) Str::uuid(), 'body' => ['expected_version' => 1, 'expected_material_version' => 1, 'payment_account_id' => $cashAccountId, 'channel' => 'cash', 'verified_amount_php' => '500.00', 'channel_transaction_reference' => $sharedRef, 'actual_received_at' => now('UTC')->format('Y-m-d\TH:i:s.u\Z'), 'direct_finance_cash_self_verification' => false, 'evidence_id' => null, 'evidence_version_id' => null, 'evidence_sha256' => null, 'verification_notes' => 'Verify C2']],
            ]
        );
        $verStatuses = array_column($verResults, 'status');
        sort($verStatuses);
        $this->assertSame([200, 409], $verStatuses, json_encode($verResults));
        $conflictBody = collect($verResults)->firstWhere('status', 409)['body'] ?? null;
        $this->assertSame('duplicate_payment_reference', $conflictBody['error']['code'] ?? null);
        $this->assertIsArray($conflictBody);
        $this->assertArrayHasKey('current', $conflictBody);
        $this->assertNull($conflictBody['current']);
        $this->assertSame(1, VerifiedPaymentReference::where('payment_account_id', $cashAccountId)->where('channel_transaction_reference', $sharedRef)->count());

        // 3) Deadline boundary race vs allocation: inline deadlines fire cleanly under lock
        $lot = InventoryLot::create(['id' => (string) Str::uuid(), 'chapter_id' => $c1['chapter']->id, 'variant_id' => $c1['variant']->id, 'location_id' => $c1['location']->id, 'unit_id' => $c1['unit']->id, 'lot_code' => 'LOT-C1', 'condition' => 'usable', 'custody' => 'stockroom', 'received_at' => now('UTC')->subDays(3), 'on_hand_quantity' => '2']);
        $dueAt = now('UTC')->subMinute();
        $res = SoStockReservation::create(['id' => (string) Str::uuid(), 'chapter_id' => $c1['chapter']->id, 'so_id' => $c1['so']->id, 'so_line_id' => $c1['soLine']->id, 'variant_id' => $c1['variant']->id, 'unit_id' => $c1['unit']->id, 'quantity_scale' => 0, 'status' => 'reserved_unpaid', 'quantity_reserved' => '2', 'quantity_consumed' => '0', 'quantity_released' => '0', 'quantity_active' => '2', 'rsv_01_expires_at' => $dueAt, 'version' => 1]);
        SoReservationLotInterval::create(['id' => (string) Str::uuid(), 'chapter_id' => $c1['chapter']->id, 'so_reservation_id' => $res->id, 'so_id' => $c1['so']->id, 'so_line_id' => $c1['soLine']->id, 'lot_id' => $lot->id, 'basis_segment_id' => (string) Str::uuid(), 'offset_quantity' => '0', 'quantity' => '2', 'consumed_quantity' => '0', 'released_quantity' => '0', 'status' => 'active']);
        $c1['soLine']->update(['rsv_01_expires_at' => $dueAt]);

        $deadlines = app(ProcessDueSoDeadlinesParticipantInterface::class);
        $resOut = $deadlines->processDueSoDeadlines([
            'chapter_id' => $c1['chapter']->id,
            'evaluated_at' => now('UTC')->format('Y-m-d\TH:i:s.u\Z'),
            'target_so_ids' => [$c1['so']->id],
            'candidate_commitments' => [],
        ]);
        $this->assertCount(1, $resOut['rsv_01_outcomes']);
        $this->assertSame('expired_full_unpaid', $resOut['rsv_01_outcomes'][0]['action']);
    }

    #[DataProvider('deadlineRaces')]
    public function test_payment_and_deadline_contend_for_the_same_sales_order(bool $funding, bool $atExpiry): void
    {
        $cashAccountId = (string) Str::uuid();
        $c = $this->seedFinanceChapter('CEB-RACE', 'CEBR', $cashAccountId, (string) Str::uuid());
        $chapter = $c['chapter']->id;
        $so = $c['so'];
        $line = $c['soLine'];
        $deadline = now('UTC')->addMinute()->startOfSecond();
        $instant = ($atExpiry ? $deadline : $deadline->copy()->subSecond())->toISOString();
        $reservation = null;

        if ($funding) {
            $line->update([
                'demand_state' => 'backorder_awaiting_deposit',
                'reserved_quantity' => '0',
                'shortage_quantity' => '2',
                'accepted_backorder_quantity' => '2',
                'approved_procurement_cost_php' => '500.00',
                'rsv_04_funding_expires_at' => $deadline,
            ]);
        } else {
            $line->update(['reserved_quantity' => '2', 'rsv_01_expires_at' => $deadline]);
            $reservation = SoStockReservation::create([
                'chapter_id' => $chapter, 'so_id' => $so->id, 'so_line_id' => $line->id,
                'variant_id' => $line->variant_id, 'unit_id' => $line->unit_id, 'quantity_scale' => 0,
                'status' => 'reserved_unpaid', 'quantity_reserved' => '2', 'quantity_active' => '2',
                'quantity_consumed' => '0', 'quantity_released' => '0', 'rsv_01_expires_at' => $deadline,
                'version' => 1,
            ]);
        }

        $payment = Payment::create([
            'chapter_id' => $chapter, 'so_id' => $so->id, 'so_reference' => $so->so_reference,
            'buyer_snapshot' => $so->buyer_snapshot, 'status' => $atExpiry ? 'pending_verification' : 'verified', 'version' => $atExpiry ? 1 : 2,
            'material_version' => $atExpiry ? 1 : 2, 'currency' => 'PHP', 'channel' => 'cash', 'payment_account_id' => $cashAccountId,
            'payment_account_snapshot' => ['account_code' => 'CASH'], 'amount_php' => '500.00',
            'buyer_paid_at' => now('UTC'), 'actual_received_at' => $atExpiry ? null : now('UTC'), 'or_reference' => $atExpiry ? null : 'CEBROR-2026-000001',
            'allocated_total_php' => '0.00', 'unallocated_credit_php' => '500.00',
            'submitted_by' => $c['sales']->id, 'submitted_by_json' => ['user_id' => $c['sales']->id, 'display_name' => 'Sales'],
            'submitted_at' => now('UTC'), 'verified_by' => $atExpiry ? null : $c['fin1']->id,
            'verified_by_json' => $atExpiry ? null : ['user_id' => $c['fin1']->id, 'display_name' => 'Finance'], 'verified_at' => $atExpiry ? null : now('UTC'),
        ]);
        $session = $this->browserSessionFor($c['fin1']->id);

        $allocation = [
            'expected_version' => 2, 'expected_material_version' => 2, 'so_id' => $so->id,
            'allocations' => [[
                'so_line_id' => $line->id, 'amount_php' => '500.00', 'notes' => null,
                'purpose' => $funding ? 'procurement_funding' : 'release_coverage',
            ]],
        ];
        $base = "/api/v1/chapters/{$chapter}/payments/{$payment->id}";
        [$results, $waiters] = $this->runOverlappingWorkers(
            'SELECT id FROM sales_orders WHERE id = ? FOR UPDATE',
            [$so->id],
            [
                [
                    'origin' => $this->origin, 'now' => $instant,
                    'path' => $base.($atExpiry ? '/verify' : '/allocations'),
                    'token' => $session['token'], 'csrf' => $session['csrf'], 'action_key' => (string) Str::uuid(),
                    'body' => $atExpiry ? [
                        'expected_version' => 1, 'expected_material_version' => 1, 'payment_account_id' => $cashAccountId,
                        'channel' => 'cash', 'verified_amount_php' => '500.00', 'channel_transaction_reference' => null,
                        'actual_received_at' => $instant, 'direct_finance_cash_self_verification' => false,
                        'evidence_id' => null, 'evidence_version_id' => null, 'evidence_sha256' => null, 'verification_notes' => 'Verify at expiry.',
                    ] : $allocation,
                ],
                [
                    'origin' => $this->origin,
                    'deadline_options' => ['--chapter' => $chapter, '--so' => [$so->id], '--evaluated-at' => $deadline->toISOString(), '--json' => true],
                ],
            ],
            waitForFirstWorker: ! $atExpiry,
        );

        $this->assertSame(2, $waiters);
        $this->assertSame(200, $results[0]['status'], json_encode($results[0]));
        if ($atExpiry) {
            $this->assertSame('verified', $payment->fresh()->status);
            $this->assertNotNull($payment->fresh()->or_reference);
            $this->assertSame($instant, $payment->fresh()->verified_at->toISOString());
            $this->travelTo(CarbonImmutable::parse($instant));
            $this->asBrowserOfficer($c['fin1']->id, (string) Str::uuid())
                ->postJson($base.'/allocations', $allocation)
                ->assertStatus($funding ? 409 : 200);
        }
        $this->assertSame('500.00', (string) $payment->fresh()->amount_php);
        $this->assertSame($funding && $atExpiry ? '500.00' : '0.00', (string) $payment->fresh()->unallocated_credit_php);
        if ($funding) {
            $this->assertSame($atExpiry ? 'backorder_unfunded_lapsed' : 'backorder_funded', $line->fresh()->demand_state);
        } else {
            $this->assertSame($atExpiry ? 'payment_hold_reservation_expired' : 'reserved_paid_protected', $reservation->fresh()->status);
            $this->assertSame($atExpiry ? 2 : 0, (int) $reservation->fresh()->quantity_released);
            $this->assertDatabaseHas('payment_credit_allocations', [
                'payment_id' => $payment->id, 'unconsumed_release_coverage_php' => '500.00',
            ]);
            if ($atExpiry) {
                $this->assertDatabaseHas('financial_resolution_obligations', [
                    'so_id' => $so->id, 'kind' => 'late_payment_no_stock', 'amount_php' => '500.00',
                ]);
            }
        }
        foreach ([...$results[1]['rsv_01_outcomes'], ...$results[1]['rsv_04_outcomes']] as $outcome) {
            $this->assertSame('0.00', $outcome['credit_forfeited_php']);
        }
    }

    public static function deadlineRaces(): array
    {
        return [
            'RSV-01 timely allocation' => [false, false],
            'RSV-01 verification at equality' => [false, true],
            'RSV-04 timely allocation' => [true, false],
            'RSV-04 verification at equality' => [true, true],
        ];
    }
}
