<?php

namespace Tests\Feature\Stage3;

use App\Exceptions\ContractException;
use App\Services\Inventory\Participants\CustomerReleaseInventoryParticipant;
use App\Services\Inventory\Participants\PrepareCustomerReleaseInventoryParticipant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use Tests\TestCase;

class InventoryDay1ParticipantContractTest extends TestCase
{
    public function test_container_resolves_closed_customer_release_inventory_participant(): void
    {
        $resolved = $this->app->make(CustomerReleaseInventoryParticipant::class);
        $this->assertInstanceOf(PrepareCustomerReleaseInventoryParticipant::class, $resolved);
    }

    public function test_input_validation_enforces_closed_schema_bounds_and_interval_totals(): void
    {
        $valid = $this->validInput();
        $this->assertSame($valid, PrepareCustomerReleaseInventoryParticipant::validateInput($valid));

        // Unknown top-level property rejected (additionalProperties: false).
        try {
            PrepareCustomerReleaseInventoryParticipant::validateInput($valid + ['unexpected' => true]);
            $this->fail('Expected ContractException for unknown property.');
        } catch (ContractException $e) {
            $this->assertSame(422, $e->statusCode);
            $this->assertSame('invalid_input', $e->errorCode);
        }

        // Empty lines rejected.
        try {
            $emptyLines = $valid;
            $emptyLines['lines'] = [];
            PrepareCustomerReleaseInventoryParticipant::validateInput($emptyLines);
            $this->fail('Expected ContractException for empty lines.');
        } catch (ContractException $e) {
            $this->assertSame(422, $e->statusCode);
        }

        // Interval sum mismatch rejected.
        try {
            $mismatch = $valid;
            $mismatch['lines'][0]['quantity'] = '5';
            PrepareCustomerReleaseInventoryParticipant::validateInput($mismatch);
            $this->fail('Expected ContractException for interval sum mismatch.');
        } catch (ContractException $e) {
            $this->assertSame(422, $e->statusCode);
        }
    }

    public function test_result_validation_and_upstream_rejection_outcomes_follow_closed_contract(): void
    {
        foreach (CustomerReleaseInventoryParticipant::REJECTION_REASONS as $reason) {
            $rejected = PrepareCustomerReleaseInventoryParticipant::rejected($reason);
            $this->assertSame(['outcome' => 'rejected', 'reason' => $reason], $rejected);
            $this->assertSame($rejected, PrepareCustomerReleaseInventoryParticipant::validateResult($rejected));
        }

        $ready = PrepareCustomerReleaseInventoryParticipant::ready([
            'posting_id' => (string) Str::uuid(),
            'release_id' => (string) Str::uuid(),
            'so_id' => (string) Str::uuid(),
            'so_status_before' => 'approved',
            'so_status_after' => 'fulfilled',
            'so_version_after' => 2,
            'acknowledgment_id' => (string) Str::uuid(),
            'posted_at' => '2026-11-30T00:00:00.000000Z',
            'posted_by' => ['user_id' => (string) Str::uuid(), 'display_name' => 'Efren Dispatch'],
            'rop_visibility_refreshed' => true,
            'movements' => [],
            'line_outcomes' => [],
            'rop_snapshots' => [],
        ]);
        $this->assertSame('ready', $ready['outcome']);

        $participant = $this->app->make(CustomerReleaseInventoryParticipant::class);

        // Must fail closed when called outside an outer commit transaction.
        try {
            $participant->prepareCustomerReleaseInventory($this->validInput());
            $this->fail('Expected LogicException outside transaction.');
        } catch (LogicException) {
            $this->addToAssertionCount(1);
        }

        DB::transaction(function () use ($participant): void {
            $ev = $this->validInput();
            $ev['evidence_check'] = ['outcome' => 'mismatched', 'reason' => 'bytes_changed'];
            $this->assertSame(['outcome' => 'rejected', 'reason' => 'evidence_mismatch'], $participant->prepareCustomerReleaseInventory($ev));

            $cov = $this->validInput();
            $cov['coverage_check'] = ['outcome' => 'rejected', 'rejection_code' => 'insufficient_release_coverage', 'consumed_items' => []];
            $this->assertSame(['outcome' => 'rejected', 'reason' => 'insufficient_release_coverage'], $participant->prepareCustomerReleaseInventory($cov));

            $res = $this->validInput();
            $res['reservation_check'] = ['outcome' => 'rejected', 'reason' => 'reservation_conflict'];
            $this->assertSame(['outcome' => 'rejected', 'reason' => 'reservation_conflict'], $participant->prepareCustomerReleaseInventory($res));
        });
    }

    /** @return array<string, mixed> */
    private function validInput(): array
    {
        return [
            'chapter_id' => (string) Str::uuid(),
            'actor_id' => (string) Str::uuid(),
            'operation_id' => (string) Str::uuid(),
            'release' => ['id' => (string) Str::uuid()],
            'commit_request' => ['expected_version' => 2],
            'evidence_check' => ['outcome' => 'ready'],
            'coverage_check' => ['outcome' => 'ready', 'rejection_code' => null, 'consumed_items' => []],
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
