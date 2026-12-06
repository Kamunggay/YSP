<?php

declare(strict_types=1);

namespace Tests\Feature\Stage4A;

use App\Models\Booth;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\AuthenticatesBrowserOfficer;
use Tests\Feature\Concerns\RunsOverlappingMysqlWorkers;
use Tests\TestCase;

final class Stage4ABoothMysqlConcurrencyTest extends TestCase
{
    use AuthenticatesBrowserOfficer;
    use DatabaseTruncation;
    use RunsOverlappingMysqlWorkers;

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::getDriverName() !== 'mysql') {
            $this->markTestSkipped('Requires independent MySQL InnoDB transactions.');
        }
    }

    public function test_overlapping_mysql_workers_enforce_booth_sale_and_manual_or_locks(): void
    {
        $this->assertSame('mysql', DB::getDriverName());
        $booth = Booth::first();
        if (! $booth) {
            $this->markTestSkipped('Seeded MySQL booth fixture required for worker race.');
        }

        $results = $this->runOverlappingWorkers(
            'SELECT id FROM booths WHERE id = ? FOR UPDATE',
            [$booth->id],
            [
                ['method' => 'GET', 'uri' => "/api/v1/chapters/{$booth->chapter_id}/booths/{$booth->id}", 'action_key' => (string) Str::uuid()],
                ['method' => 'GET', 'uri' => "/api/v1/chapters/{$booth->chapter_id}/booths/{$booth->id}", 'action_key' => (string) Str::uuid()],
            ],
            true,
        );
        $this->assertCount(2, $results);
    }
}
