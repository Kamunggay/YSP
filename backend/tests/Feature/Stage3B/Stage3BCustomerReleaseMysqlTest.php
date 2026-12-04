<?php

declare(strict_types=1);

namespace Tests\Feature\Stage3B;

use App\Http\Middleware\EnforceStageOneAction;
use App\Models\ActionReceipt;
use App\Models\CustomerRelease;
use App\Models\CustomerReleaseHistory;
use App\Models\CustomerReleaseMovement;
use App\Models\DomainNotificationOutbox;
use App\Models\InventoryLot;
use App\Services\Shared\CanonicalJson;
use Closure;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Concerns\AuthenticatesBrowserOfficer;
use Tests\Feature\Concerns\RunsOverlappingMysqlWorkers;
use Tests\TestCase;

final class Stage3BCustomerReleaseMysqlTest extends TestCase
{
    use AuthenticatesBrowserOfficer;
    use CustomerReleaseFixtures;
    use DatabaseTruncation;
    use RunsOverlappingMysqlWorkers;

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::getDriverName() !== 'mysql') {
            $this->markTestSkipped('Requires independent MySQL transactions.');
        }

        $this->seedCustomerReleaseFixtures();
    }

    protected function tearDown(): void
    {
        if (isset($this->chapterId)) {
            $this->truncateTablesForAllConnections();
        }

        parent::tearDown();
    }

    public function test_retry_keeps_read_committed_and_the_original_operation_identity(): void
    {
        ['so' => $so, 'line' => $line, 'reservation' => $reservation] = $this->seedProtectedSo('CEBSO-2026-000212', '2', '100.00');
        $this->seedVerifiedAllocation($so->id, $line->id, '200.00');
        [$id, $payload] = $this->signedRelease($so->id, $line->id, $reservation->id);
        $originalIsolation = DB::scalar('SELECT @@SESSION.transaction_isolation');
        $attempts = new class extends EnforceStageOneAction
        {
            public array $ids = [];

            public array $isolation = [];

            public function handle(Request $request, Closure $next, string ...$actions): Response
            {
                return parent::handle($request, function (Request $request) use ($next) {
                    $this->isolation[] = DB::scalar('SELECT @@SESSION.transaction_isolation');
                    $response = $next($request);
                    $this->ids[] = $request->attributes->get('customer_release_operation_id');
                    if (count($this->ids) === 1) {
                        throw new PDOException('Deadlock found when trying to get lock; try restarting transaction', 1213);
                    }

                    return $response;
                }, ...$actions);
            }
        };
        $this->app->instance(EnforceStageOneAction::class, $attempts);
        $this->asBrowserOfficer($this->dispatchId, (string) Str::uuid())
            ->postJson("{$this->browserOrigin}/api/v1/chapters/{$this->chapterId}/customer-releases/{$id}/post", $payload)
            ->assertOk()->assertHeader('X-Action-Replayed', 'false');
        $receipt = ActionReceipt::where('operation', 'postCustomerRelease')->sole();
        $this->assertSame([$receipt->id, $receipt->id], $attempts->ids);
        $this->assertSame(['READ-COMMITTED', 'READ-COMMITTED'], $attempts->isolation);
        $this->assertSame($originalIsolation, DB::scalar('SELECT @@SESSION.transaction_isolation'));
        $this->assertDatabaseCount('customer_release_movements', 1);
    }

    #[DataProvider('races')]
    public function test_customer_release_races(string $race): void
    {
        ['so' => $so, 'line' => $line, 'reservation' => $reservation] = $this->seedProtectedSo('CEBSO-2026-000206', '2', '100.00');
        $allocation = $this->seedVerifiedAllocation($so->id, $line->id, '200.00');
        [$id, $body] = $this->signedRelease($so->id, $line->id, $reservation->id);
        $base = "/api/v1/chapters/{$this->chapterId}";
        $key = (string) Str::uuid();
        $post = fn ($releaseId, $payload, $actionKey) => $this->job(
            $this->dispatchId, "{$base}/customer-releases/{$releaseId}/post", $payload, $actionKey,
        );
        $jobs = [$post($id, $body, $key)];
        $lock = 'SELECT id FROM sales_orders WHERE id = ? FOR UPDATE';
        $lockId = $so->id;
        $beforeUnlock = null;

        if ($race === 'duplicate') {
            $jobs[] = $post($id, $body, $key);
            $lock = 'SELECT id FROM customer_releases WHERE id = ? FOR UPDATE';
            $lockId = $id;
        } elseif ($race === 'competing') {
            [$other, $otherBody] = $this->signedRelease($so->id, $line->id, $reservation->id);
            $jobs[] = $post($other, $otherBody, (string) Str::uuid());
        } elseif ($race === 'coverage') {
            $beforeUnlock = function (PDO $holder) use ($allocation): void {
                // Model a Finance writer withdrawing availability under the shared SO root.
                $holder->prepare('UPDATE payment_credit_allocations SET unconsumed_release_coverage_php = 0 WHERE id = ?')
                    ->execute([$allocation->id]);
            };
        } else {
            $lock = 'SELECT id FROM inventory_lots WHERE id = ? FOR UPDATE';
            $lockId = $this->lotId;
            $inventory = $this->createOfficer('hold.post@ysp.invalid', ['INVENTORY']);
            array_unshift($jobs, $this->job($inventory, "{$base}/stock-holds", [
                'reason_code' => 'damage_review',
                'reason' => 'Examine the signed interval',
                'targets' => [[
                    'stock_lot_id' => $this->lotId,
                    'basis_segment_id' => $this->basisSegmentId,
                    'offset_quantity' => '0',
                    'quantity' => '2',
                ]],
            ], (string) Str::uuid()));
        }

        $outbox = DomainNotificationOutbox::count();
        $history = CustomerReleaseHistory::count();
        [$results, $waiters] = $this->runOverlappingWorkers($lock, [$lockId], $jobs, $race === 'hold', $beforeUnlock);
        $this->assertSame(count($jobs), $waiters, json_encode($results));

        $committed = in_array($race, ['duplicate', 'competing'], true);
        if ($race === 'duplicate') {
            $this->assertSame([200, 200], array_column($results, 'status'));
            $this->assertSame(['false', 'true'], collect($results)->pluck('replayed')->sort()->values()->all());
            $this->assertSame(CanonicalJson::encode($results[0]['body']), CanonicalJson::encode($results[1]['body']));
        } elseif ($race === 'competing') {
            $this->assertSame([200, 409], collect($results)->pluck('status')->sort()->values()->all());
            $this->assertSame('so_version_conflict', collect($results)->firstWhere('status', 409)['body']['error']['code']);
        } elseif ($race === 'coverage') {
            $this->assertSame([409], array_column($results, 'status'));
            $this->assertSame('insufficient_release_coverage', $results[0]['body']['error']['code']);
        } else {
            $this->assertSame([201, 409], array_column($results, 'status'));
            $this->assertContains($results[1]['body']['error']['code'], ['reservation_conflict', 'stock_held']);
        }

        $this->assertSame($committed ? '200.00' : '0.00', $allocation->fresh()->consumed_release_coverage_php);
        $this->assertSame($committed || $race === 'coverage' ? '0.00' : '200.00', $allocation->fresh()->unconsumed_release_coverage_php);
        $this->assertSame($committed ? '0.000000' : '2.000000', $reservation->fresh()->quantity_active);
        $this->assertSame($committed ? '2.000000' : '0.000000', $line->fresh()->fulfilled_quantity);
        $this->assertSame($committed ? '3.000000' : '5.000000', InventoryLot::findOrFail($this->lotId)->quantity_on_hand);
        $this->assertSame($committed ? 2 : 1, $so->fresh()->version);
        $this->assertSame((int) $committed, CustomerRelease::where('status', 'posted')->count());
        $this->assertSame((int) $committed, CustomerReleaseMovement::count());
        $this->assertSame($history + (int) $committed, CustomerReleaseHistory::count());
        $this->assertSame((int) $committed, ActionReceipt::where('operation', 'postCustomerRelease')->count());

        if ($committed) {
            $release = CustomerRelease::where('status', 'posted')->sole();
            $this->assertSame($outbox + 3, DomainNotificationOutbox::count());
            foreach ([
                'stage3.customer-release.changed.v1' => ['customer_release', $release->id, 3],
                'stage3.sales-order.changed.v1' => ['sales_order', $so->id, 2],
                'stage1.stock-lot.changed.v1' => ['stock_lot', $this->lotId, 2],
            ] as $event => [$kind, $resource, $version]) {
                $notice = DomainNotificationOutbox::where('event_name', $event)
                    ->where('resource_id', $resource)->where('resource_version', $version)->sole();
                $this->assertSame($this->chapterId, $notice->chapter_id);
                $this->assertSame("private-stage1.chapter.{$this->chapterId}", $notice->channel_name);
                $this->assertSame(CanonicalJson::encode([
                    'event_name' => $event,
                    'event_id' => $notice->id,
                    'chapter_id' => $this->chapterId,
                    'resource_kind' => $kind,
                    'resource_id' => $resource,
                    'resource_version' => $version,
                    'material_version' => $notice->material_version,
                    'committed_at' => $release->posted_at->format('Y-m-d\TH:i:s.u\Z'),
                ]), CanonicalJson::encode($notice->payload_json));
            }
        } else {
            if ($race === 'coverage') {
                $this->assertSame($outbox, DomainNotificationOutbox::count());
            }
            $this->assertSame(0, DomainNotificationOutbox::where('event_name', 'stage3.sales-order.changed.v1')->count());
            $this->assertSame(0, DomainNotificationOutbox::where('event_name', 'stage3.customer-release.changed.v1')
                ->where('resource_version', 3)->count());
        }
    }

    public static function races(): array
    {
        return ['duplicate' => ['duplicate'], 'competing' => ['competing'], 'coverage' => ['coverage'], 'hold' => ['hold']];
    }

    private function job(string $actor, string $path, array $body, string $actionKey): array
    {
        return $this->browserSessionFor($actor) + [
            'origin' => $this->browserOrigin,
            'path' => $path,
            'body' => $body,
            'action_key' => $actionKey,
            'evidence_root' => Storage::disk('evidence')->path(''),
        ];
    }
}
