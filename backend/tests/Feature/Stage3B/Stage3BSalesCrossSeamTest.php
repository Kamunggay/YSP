<?php

declare(strict_types=1);

namespace Tests\Feature\Stage3B;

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
use App\Models\PaymentCreditAllocation;
use App\Models\PolicyRecord;
use App\Models\SalesInvoice;
use App\Models\SalesOrder;
use App\Models\SalesOrderLine;
use App\Models\SoReservationLotInterval;
use App\Models\SoStockReservation;
use App\Models\User;
use App\Services\Inventory\PhysicalPostingService;
use App\Services\Shared\CanonicalJson;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use OTPHP\TOTP;
use Tests\Feature\Concerns\AuthenticatesBrowserOfficer;
use Tests\TestCase;

class Stage3BSalesCrossSeamTest extends TestCase
{
    use AuthenticatesBrowserOfficer;
    use RefreshDatabase;

    private string $chapterId;

    private string $headId;

    private string $dispatchId;

    private string $financeId;

    private string $buyerId;

    private string $variantId;

    private string $unitId;

    private string $locationId;

    private string $lotId;

    private string $basisSegmentId;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('evidence');

        $this->chapterId = (string) Str::uuid();
        Chapter::create(['id' => $this->chapterId, 'code' => 'CEB-3B-SLS', 'name' => 'Cebu', 'status' => 'live', 'version' => 1]);
        $this->headId = $this->createOfficer('head.sls@ysp.invalid', ['CHAPTER_HEAD']);
        $this->dispatchId = $this->createOfficer('dispatch.sls@ysp.invalid', ['DISPATCH']);
        $this->financeId = $this->createOfficer('finance.sls@ysp.invalid', ['FINANCE']);

        $this->buyerId = (string) Str::uuid();
        Buyer::create([
            'id' => $this->buyerId,
            'chapter_id' => $this->chapterId,
            'buyer_type' => 'external',
            'name' => 'Installment Buyer',
            'display_name' => 'Installment Buyer',
            'organization_name' => 'Installment Coop',
            'contact_person' => 'Installment Buyer',
            'phone' => '+63-917-555-0144',
            'email' => 'sls@coop.invalid',
            'address' => 'Cebu',
            'status' => 'active',
            'version' => 1,
            'material_version' => 1,
            'created_by' => $this->dispatchId,
        ]);

        $this->unitId = (string) Str::uuid();
        CatalogueUnit::create([
            'id' => $this->unitId,
            'chapter_id' => $this->chapterId,
            'code' => 'PCS',
            'name' => 'Pieces',
            'quantity_kind' => 'piece',
            'quantity_scale' => 0,
            'state' => 'active',
            'material_version' => 1,
        ]);
        $itemId = (string) Str::uuid();
        CatalogueItem::create([
            'id' => $itemId,
            'chapter_id' => $this->chapterId,
            'code' => 'KIT',
            'name' => 'Kit',
            'unit_id' => $this->unitId,
            'state' => 'active',
            'material_version' => 1,
        ]);
        $this->variantId = (string) Str::uuid();
        CatalogueVariant::create([
            'id' => $this->variantId,
            'chapter_id' => $this->chapterId,
            'item_id' => $itemId,
            'code' => 'KIT-1',
            'sku' => 'KIT-1',
            'name' => 'Kit 1',
            'label' => 'Kit 1',
            'unit_id' => $this->unitId,
            'quantity_scale' => 0,
            'state' => 'active',
            'material_version' => 1,
        ]);
        $this->locationId = (string) Str::uuid();
        CatalogueLocation::create([
            'id' => $this->locationId,
            'chapter_id' => $this->chapterId,
            'code' => 'STK-A',
            'name' => 'Stockroom',
            'kind' => 'stockroom',
            'state' => 'active',
            'material_version' => 1,
        ]);

        app(PhysicalPostingService::class)->createPosting(
            $this->chapterId,
            'IPC',
            (string) Str::uuid(),
            $this->dispatchId,
            [[
                'variant_id' => $this->variantId,
                'unit_id' => $this->unitId,
                'location_id' => $this->locationId,
                'condition' => 'USABLE',
                'custody' => 'STOCKROOM',
                'lot_code' => 'LOT-SLS-1',
                'quantity' => 5,
            ]]
        );
        $lot = InventoryLot::where('chapter_id', $this->chapterId)->where('lot_code', 'LOT-SLS-1')->firstOrFail();
        $this->lotId = $lot->id;
        $this->basisSegmentId = (string) $lot->basis_segment_id;

        $this->seedDrSeriesPolicy();
    }

    public function test_finance_report_payment_related_summary_and_installment_coverage_reconcile_posted_releases(): void
    {
        // SO total PHP 1,000.00 (5 units @ 200.00), paid via PHP 400.00 deposit + PHP 600.00 installment
        ['so' => $so, 'line' => $line, 'reservation' => $res] = $this->seedProtectedSo('CEBSO-2026-000401', '5', '200.00', '1000.00');
        $pay1 = $this->seedVerifiedPayment($so->id, $line->id, '400.00', 'CEBOR-2026-000401', 'procurement_funding');
        $pay2 = $this->seedVerifiedPayment($so->id, $line->id, '600.00', 'CEBOR-2026-000402', 'release_coverage');
        $pay1->allocations()->update(['allocated_at' => now('UTC')->subMinute()]);

        SalesInvoice::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $this->chapterId,
            'so_id' => $so->id,
            'so_reference' => $so->so_reference,
            'si_reference' => 'CEBSI-2026-000401',
            'status' => 'issued',
            'version' => 1,
            'material_version' => 1,
            'currency' => 'PHP',
            'buyer_snapshot' => $so->buyer_snapshot,
            'original_invoice_total_php' => '1000.00',
            'adjustments_total_php' => '0.00',
            'net_invoice_due_php' => '1000.00',
            'is_proof_of_payment' => false,
            'authorizes_release' => false,
            'issued_by' => $this->financeId,
            'issued_by_json' => ['user_id' => $this->financeId, 'display_name' => 'Finance'],
            'issued_at' => now('UTC'),
        ]);

        $base = "{$this->browserOrigin}/api/v1/chapters/{$this->chapterId}";

        // Batch 1: 2 units (PHP 400.00) consumes procurement_funding credit once (PAY-06 single count)
        $r1 = $this->prepareAckAndPost($so->id, $line->id, $res->id, '0', '2', 1);
        // Batch 2: 2 units (PHP 400.00) consumes installment credit once
        $r2 = $this->prepareAckAndPost($so->id, $line->id, $res->id, '2', '2', 2);

        // Prepare Batch 3 for 1 unit (PHP 200.00), then exhaust remaining credit in another allocation/check or verify summary
        // First check Finance Report, Print Report, Payment Related, and SO Financial Summary after 2 posted DRs (PHP 800.00 consumed, PHP 200.00 available)
        $this->asBrowserOfficer($this->financeId)
            ->get("{$base}/sales-orders/{$so->id}/financial-summary")
            ->assertOk()
            ->assertJsonPath('data.total_verified_received_php', '1000.00')
            ->assertJsonPath('data.total_procurement_funding_designated_php', '400.00')
            ->assertJsonPath('data.total_release_coverage_consumed_php', '800.00')
            ->assertJsonPath('data.total_release_coverage_available_php', '200.00');

        $today = now('Asia/Manila')->format('Y-m-d');
        $report = $this->asBrowserOfficer($this->financeId)
            ->get("{$base}/reports/finance?date_from={$today}&date_to={$today}&so_id={$so->id}")
            ->assertOk()
            ->assertJsonCount(2, 'orders.0.posted_customer_releases')
            ->assertJsonPath('orders.0.posted_customer_releases.0.id', $r1['id'])
            ->assertJsonPath('orders.0.posted_customer_releases.0.dr_reference', $r1['dr_reference'])
            ->assertJsonPath('orders.0.posted_customer_releases.0.status', 'posted')
            ->assertJsonPath('orders.0.posted_customer_releases.0.release_coverage_consumed_php', '400.00')
            ->assertJsonPath('orders.0.posted_customer_releases.1.id', $r2['id'])
            ->assertJsonPath('orders.0.posted_customer_releases.1.release_coverage_consumed_php', '400.00');

        $printHtml = (string) $this->asBrowserOfficer($this->financeId)
            ->get("{$base}/reports/finance/print?date_from={$today}&date_to={$today}&so_id={$so->id}")
            ->assertOk()
            ->getContent();
        $this->assertStringContainsString($r1['dr_reference'], $printHtml);
        $this->assertStringContainsString($r2['dr_reference'], $printHtml);

        foreach ([[$pay1, $r1], [$pay2, $r2]] as [$payment, $release]) {
            $related = $this->asBrowserOfficer($this->financeId)
                ->get("{$base}/payments/{$payment->id}/related")
                ->assertOk();
            $releaseIds = collect($related->json('data'))->where('kind', 'customer_release')->pluck('id')->all();
            $this->assertSame([$release['id']], $releaseIds);
        }

        // Post-time insufficient coverage test: prepare Batch 3 (1 unit = PHP 200.00), then simulate credit consumed -> post fails with 409 insufficient_release_coverage
        $prep3 = $this->asBrowserOfficer($this->dispatchId, (string) Str::uuid())
            ->postJson("{$base}/sales-orders/{$so->id}/customer-releases", $this->preparePayload($line->id, $res->id, '4', '1', 3))
            ->assertCreated();
        $r3Id = $prep3->json('data.id');
        $up3 = $this->uploadEvidence($r3Id);
        $ack3 = $this->asBrowserOfficer($this->dispatchId, (string) Str::uuid())
            ->postJson("{$base}/customer-releases/{$r3Id}/acknowledgments", [
                'expected_version' => 1,
                'expected_material_version' => 1,
                'expected_snapshot' => $prep3->json('data.snapshot'),
                'evidence' => $up3,
                'capture_mode' => 'canvas_signature',
                'attachment_media_type' => 'image/png',
                'canvas_stroke_metadata' => [
                    'stroke_count' => 1,
                    'point_count' => 8,
                    'canvas_width_px' => 200,
                    'canvas_height_px' => 80,
                    'captured_duration_ms' => 200,
                    'ink_coverage_ratio' => 0.1,
                ],
                'handed_over_at' => '2026-12-04T06:00:00.000000Z',
                'acknowledged_at' => '2026-12-04T06:01:00.000000Z',
                'matches_recipient_proof' => true,
            ])
            ->assertOk();

        // Exhaust allocation credit prior to post -> postCustomerRelease Step 6 must reject 409 insufficient_release_coverage
        PaymentCreditAllocation::where('payment_id', $pay2->id)->update([
            'consumed_release_coverage_php' => '600.00',
            'unconsumed_release_coverage_php' => '0.00',
        ]);
        $this->asBrowserOfficer($this->dispatchId, (string) Str::uuid())
            ->postJson("{$base}/customer-releases/{$r3Id}/post", [
                'expected_version' => 2,
                'expected_material_version' => 1,
                'expected_so_version' => 3,
                'expected_so_material_version' => 1,
                'acknowledgment_id' => $ack3->json('data.acknowledgment.acknowledgment_id'),
            ])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'insufficient_release_coverage')
            ->assertJsonPath('failed_intent_committed', false);
    }

    /** @return array<string, mixed> */
    private function prepareAckAndPost(string $soId, string $lineId, string $resId, string $offset, string $qty, int $soVersion): array
    {
        $base = "{$this->browserOrigin}/api/v1/chapters/{$this->chapterId}";
        $prep = $this->asBrowserOfficer($this->dispatchId, (string) Str::uuid())
            ->postJson("{$base}/sales-orders/{$soId}/customer-releases", $this->preparePayload($lineId, $resId, $offset, $qty, $soVersion))
            ->assertCreated();
        $relId = $prep->json('data.id');
        $up = $this->uploadEvidence($relId);
        $ack = $this->asBrowserOfficer($this->dispatchId, (string) Str::uuid())
            ->postJson("{$base}/customer-releases/{$relId}/acknowledgments", [
                'expected_version' => 1,
                'expected_material_version' => 1,
                'expected_snapshot' => $prep->json('data.snapshot'),
                'evidence' => $up,
                'capture_mode' => 'canvas_signature',
                'attachment_media_type' => 'image/png',
                'canvas_stroke_metadata' => [
                    'stroke_count' => 1,
                    'point_count' => 10,
                    'canvas_width_px' => 200,
                    'canvas_height_px' => 80,
                    'captured_duration_ms' => 250,
                    'ink_coverage_ratio' => 0.1,
                ],
                'handed_over_at' => '2026-12-04T05:00:00.000000Z',
                'acknowledged_at' => '2026-12-04T05:01:00.000000Z',
                'matches_recipient_proof' => true,
            ])
            ->assertOk();

        return $this->asBrowserOfficer($this->dispatchId, (string) Str::uuid())
            ->postJson("{$base}/customer-releases/{$relId}/post", [
                'expected_version' => 2,
                'expected_material_version' => 1,
                'expected_so_version' => $soVersion,
                'expected_so_material_version' => 1,
                'acknowledgment_id' => $ack->json('data.acknowledgment.acknowledgment_id'),
            ])
            ->assertOk()
            ->json('data');
    }

    /** @return array<string, mixed> */
    private function uploadEvidence(string $releaseId): array
    {
        $img = imagecreatetruecolor(64, 32);
        ob_start();
        imageline($img, 4, 18, 50, 8, 0xFFFFFF);
        imagepng($img);
        $bytes = (string) ob_get_clean();
        imagedestroy($img);

        $res = $this->sendRawMultipartPaper(
            "/api/v1/chapters/{$this->chapterId}/evidence",
            $this->dispatchId,
            (string) Str::uuid(),
            ['purpose' => 'customer_dr_acknowledgment', 'record_id' => $releaseId],
            [['filename' => 'sig.png', 'media_type' => 'image/png', 'bytes' => $bytes]],
        )->assertCreated()->json('data');

        return [
            'evidence_id' => $res['evidence_id'],
            'version_id' => $res['version_id'],
            'attachments' => [[
                'attachment_id' => $res['attachments'][0]['attachment_id'],
                'sha256' => $res['attachments'][0]['sha256'],
            ]],
        ];
    }

    /** @return array<string, mixed> */
    private function preparePayload(string $soLineId, string $resId, string $offset, string $qty, int $soVersion): array
    {
        return [
            'expected_so_version' => $soVersion,
            'expected_so_material_version' => 1,
            'recipient_name' => 'Installment Buyer',
            'recipient_relationship' => 'buyer_self',
            'recipient_id_presented' => null,
            'handed_over_at' => '2026-12-04T05:00:00.000000Z',
            'acknowledged_at' => null,
            'recipient_accepts_partial' => true,
            'lines' => [[
                'so_line_id' => $soLineId,
                'reservation_id' => $resId,
                'release_quantity' => $qty,
                'intervals' => [[
                    'lot_id' => $this->lotId,
                    'basis_segment_id' => $this->basisSegmentId,
                    'offset_quantity' => $offset,
                    'quantity' => $qty,
                ]],
            ]],
            'notes' => 'Installment batch',
        ];
    }

    private function seedDrSeriesPolicy(): void
    {
        $policyId = (string) Str::uuid();
        $rules = ['document_kind' => 'DR', 'prefix' => 'CEBDR', 'year_basis' => 'Asia/Manila', 'sequence_width' => 6];
        PolicyRecord::create([
            'id' => $policyId,
            'aggregate_id' => $policyId,
            'chapter_id' => $this->chapterId,
            'policy_code' => 'reference_series',
            'policy_version' => 1,
            'effective_from' => now()->subMinute(),
            'effective_until' => null,
            'rules_json' => $rules,
        ]);
        AuditLog::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $this->chapterId,
            'user_id' => $this->headId,
            'action' => 'controlled:recordPolicy',
            'entity_type' => 'policy_record',
            'entity_id' => $policyId,
            'details' => [
                'version' => 1,
                'value_sha256' => CanonicalJson::sha256($rules),
                'ownership' => 'operational',
                'subject_id' => null,
                'value_schema_reference' => '#/components/schemas/DrReferenceSeriesPolicyValue',
                'approvals' => [['authority' => 'CHAPTER_HEAD', 'user_id' => $this->headId]],
            ],
        ]);
    }

    /** @return array{so: SalesOrder, line: SalesOrderLine, reservation: SoStockReservation} */
    private function seedProtectedSo(string $soRef, string $qty, string $unitPrice, string $lineNet): array
    {
        $so = SalesOrder::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $this->chapterId,
            'buyer_id' => $this->buyerId,
            'so_number' => $soRef,
            'so_reference' => $soRef,
            'buyer_snapshot' => [
                'buyer_id' => $this->buyerId,
                'buyer_material_version' => 1,
                'buyer_type' => 'external',
                'display_name' => 'Installment Buyer',
                'organization_name' => 'Installment Coop',
                'contact_person' => 'Installment Buyer',
                'phone' => '+63-917-555-0144',
                'email' => 'sls@coop.invalid',
                'address' => 'Cebu',
                'member_reference' => null,
                'login_account_supported' => false,
            ],
            'status' => 'approved',
            'version' => 1,
            'material_version' => 1,
            'created_by' => $this->dispatchId,
        ]);
        $line = SalesOrderLine::create([
            'id' => (string) Str::uuid(),
            'so_id' => $so->id,
            'line_number' => 1,
            'variant_id' => $this->variantId,
            'unit_id' => $this->unitId,
            'quantity_scale' => 0,
            'ordered_quantity' => $qty,
            'canonical_ordered_quantity' => $qty,
            'reserved_quantity' => $qty,
            'canonical_reserved_quantity' => $qty,
            'demand_state' => 'reserved_paid_protected',
            'approved_unit_price_php' => $unitPrice,
            'effective_unit_price_php' => $unitPrice,
            'line_net_php' => $lineNet,
        ]);
        $res = SoStockReservation::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $this->chapterId,
            'so_id' => $so->id,
            'so_line_id' => $line->id,
            'variant_id' => $this->variantId,
            'unit_id' => $this->unitId,
            'quantity_scale' => 0,
            'status' => 'reserved_paid_protected',
            'quantity_reserved' => $qty,
            'quantity_consumed' => '0',
            'quantity_released' => '0',
            'quantity_active' => $qty,
            'version' => 1,
        ]);
        SoReservationLotInterval::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $this->chapterId,
            'so_reservation_id' => $res->id,
            'so_id' => $so->id,
            'so_line_id' => $line->id,
            'lot_id' => $this->lotId,
            'basis_segment_id' => $this->basisSegmentId,
            'offset_quantity' => '0',
            'quantity' => $qty,
            'consumed_quantity' => '0',
            'released_quantity' => '0',
            'status' => 'active',
        ]);

        return ['so' => $so, 'line' => $line, 'reservation' => $res];
    }

    private function seedVerifiedPayment(string $soId, string $soLineId, string $amountPhp, string $orRef, string $purpose): Payment
    {
        $accountId = (string) Str::uuid();
        $pay = Payment::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $this->chapterId,
            'so_id' => $soId,
            'so_reference' => 'CEBSO-2026-000401',
            'buyer_snapshot' => ['buyer_id' => $this->buyerId, 'display_name' => 'Installment Buyer'],
            'payment_account_id' => $accountId,
            'payment_account_snapshot' => ['payment_account_id' => $accountId, 'channel' => 'cash', 'account_code' => 'CASH', 'label' => 'Cash'],
            'channel' => 'cash',
            'amount_php' => $amountPhp,
            'or_reference' => $orRef,
            'allocated_total_php' => $amountPhp,
            'unallocated_credit_php' => '0.00',
            'status' => 'verified',
            'version' => 1,
            'material_version' => 1,
            'buyer_paid_at' => now('UTC'),
            'actual_received_at' => now('UTC'),
            'submitted_by' => $this->dispatchId,
            'submitted_by_json' => ['user_id' => $this->dispatchId, 'display_name' => 'Dispatch'],
            'submitted_at' => now('UTC'),
            'verified_by' => $this->financeId,
            'verified_by_json' => ['user_id' => $this->financeId, 'display_name' => 'Finance'],
            'verified_at' => now('UTC'),
        ]);
        PaymentCreditAllocation::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $this->chapterId,
            'payment_id' => $pay->id,
            'or_reference' => $orRef,
            'so_id' => $soId,
            'so_line_id' => $soLineId,
            'purpose' => $purpose,
            'amount_php' => $amountPhp,
            'consumed_release_coverage_php' => '0.00',
            'unconsumed_release_coverage_php' => $amountPhp,
            'allocated_by' => $this->financeId,
            'allocated_by_json' => ['user_id' => $this->financeId, 'display_name' => 'Finance'],
            'allocated_at' => now('UTC'),
        ]);

        return $pay;
    }

    /** @param list<string> $duties */
    private function createOfficer(string $email, array $duties): string
    {
        $id = (string) Str::uuid();
        $user = User::create([
            'id' => $id,
            'public_id' => $email,
            'name' => $email,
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
        ChapterMembership::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $this->chapterId,
            'user_id' => $id,
            'membership_status' => 'active',
            'version' => 1,
        ]);
        foreach ($duties as $duty) {
            DutyGrant::create([
                'id' => (string) Str::uuid(),
                'chapter_id' => $this->chapterId,
                'user_id' => $id,
                'duty_code' => $duty,
                'status' => 'active',
                'is_alternate' => false,
                'valid_from' => now()->subDay(),
                'valid_until' => null,
            ]);
        }

        return $id;
    }
}
