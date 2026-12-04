<?php

declare(strict_types=1);

namespace Tests\Feature\Stage3B;

use App\Services\Inventory\Participants\CustomerReleaseInventoryParticipant;
use App\Services\Inventory\Participants\PrepareCustomerReleaseInventoryParticipant;
use Illuminate\Routing\Route as LaravelRoute;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;
use Tests\TestCase;

class Stage3BInventoryContractTest extends TestCase
{
    private const FORBIDDEN_PUBLIC_FRAGMENTS = [
        '/prepare-customer-release-inventory',
        '/reserve-so-stock',
        '/consume-so-reservation',
        '/stock-movements/post',
    ];

    public function test_forbidden_inventory_participant_routes_absent_and_stage1_stock_reads_intact(): void
    {
        $uris = collect(Route::getRoutes()->getRoutes())
            ->map(fn (LaravelRoute $route) => '/'.ltrim($route->uri(), '/'))
            ->all();

        foreach (self::FORBIDDEN_PUBLIC_FRAGMENTS as $fragment) {
            foreach ($uris as $uri) {
                $this->assertStringNotContainsString($fragment, $uri);
            }
        }

        foreach ([
            '/api/v1/chapters/{chapter_id}/stock',
            '/api/v1/chapters/{chapter_id}/stock/lots',
            '/api/v1/chapters/{chapter_id}/stock/lots/{stock_lot_id}/eligibility',
            '/api/v1/chapters/{chapter_id}/stock/variants/{variant_id}',
        ] as $preserved) {
            $this->assertContains($preserved, $uris);
        }
    }

    public function test_prepare_customer_release_inventory_enforces_closed_io_and_outer_transaction(): void
    {
        $participant = app(CustomerReleaseInventoryParticipant::class);
        $this->assertInstanceOf(PrepareCustomerReleaseInventoryParticipant::class, $participant);

        $validInput = $this->sampleInput();

        // Rejects calls outside an active outer MySQL transaction
        try {
            $participant->prepareCustomerReleaseInventory($validInput);
            $this->fail('Expected LogicException outside transaction.');
        } catch (LogicException $e) {
            $this->assertStringContainsString('active database transaction', $e->getMessage());
        }

        // Rejects unexpected top-level fields (additionalProperties: false)
        try {
            $bad = $validInput + ['unexpected_field' => 'nope'];
            DB::transaction(fn () => $participant->prepareCustomerReleaseInventory($bad));
            $this->fail('Expected InvalidArgumentException on unexpected field.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('closed schema', $e->getMessage());
        }

        foreach (['commit_request' => ['committed_at' => '2026-12-04T02:00:00.000000Z'], 'evidence_check' => ['unexpected' => true]] as $field => $extra) {
            $bad = $validInput;
            $bad[$field] += $extra;
            try {
                DB::transaction(fn () => $participant->prepareCustomerReleaseInventory($bad));
                $this->fail("Expected closed schema rejection for {$field}.");
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('closed schema', $e->getMessage());
            }
        }

        // Closed rejection outcomes map deterministically
        $alreadyPosted = $validInput;
        $alreadyPosted['release']['status'] = 'posted';
        $this->assertSame(
            ['outcome' => 'rejected', 'reason' => 'already_posted'],
            DB::transaction(fn () => $participant->prepareCustomerReleaseInventory($alreadyPosted))
        );

        $badEvidence = $validInput;
        $badEvidence['evidence_check'] = ['outcome' => 'mismatched', 'reason' => 'snapshot_changed'];
        $this->assertSame(
            ['outcome' => 'rejected', 'reason' => 'evidence_mismatch'],
            DB::transaction(fn () => $participant->prepareCustomerReleaseInventory($badEvidence))
        );

        $badCoverage = $validInput;
        $badCoverage['coverage_check'] = ['outcome' => 'rejected'];
        $this->assertSame(
            ['outcome' => 'rejected', 'reason' => 'insufficient_release_coverage'],
            DB::transaction(fn () => $participant->prepareCustomerReleaseInventory($badCoverage))
        );

        $badRes = $validInput;
        $badRes['reservation_check'] = ['outcome' => 'rejected'];
        $this->assertSame(
            ['outcome' => 'rejected', 'reason' => 'reservation_conflict'],
            DB::transaction(fn () => $participant->prepareCustomerReleaseInventory($badRes))
        );
    }

    /** @return array<string, mixed> */
    private function sampleInput(): array
    {
        $ackId = (string) Str::uuid();

        return [
            'chapter_id' => (string) Str::uuid(),
            'actor_id' => (string) Str::uuid(),
            'operation_id' => (string) Str::uuid(),
            'release' => [
                'status' => 'acknowledged',
                'handover_fence' => 'none',
                'acknowledgment' => ['acknowledgment_id' => $ackId],
            ],
            'commit_request' => [
                'expected_version' => 2,
                'expected_material_version' => 1,
                'expected_so_version' => 1,
                'expected_so_material_version' => 1,
                'acknowledgment_id' => $ackId,
            ],
            'evidence_check' => [
                'outcome' => 'ready',
                'binding' => [
                    'evidence_id' => (string) Str::uuid(),
                    'version_id' => (string) Str::uuid(),
                    'attachments' => [['attachment_id' => (string) Str::uuid(), 'sha256' => str_repeat('b', 64)]],
                ],
                'snapshot' => [
                    'target' => ['purpose' => 'customer_dr_acknowledgment', 'record_id' => (string) Str::uuid()],
                    'material_version' => 1,
                    'sha256' => str_repeat('a', 64),
                ],
                'acknowledgment_id' => $ackId,
            ],
            'coverage_check' => ['outcome' => 'ready'],
            'reservation_check' => ['outcome' => 'ready'],
            'lines' => [
                [
                    'so_line_id' => (string) Str::uuid(),
                    'reservation_id' => (string) Str::uuid(),
                    'variant_id' => (string) Str::uuid(),
                    'unit_id' => (string) Str::uuid(),
                    'location_id' => (string) Str::uuid(),
                    'quantity' => '2',
                    'intervals' => [
                        [
                            'lot_id' => (string) Str::uuid(),
                            'basis_segment_id' => (string) Str::uuid(),
                            'offset_quantity' => '0',
                            'quantity' => '2',
                        ],
                    ],
                ],
            ],
        ];
    }
}
