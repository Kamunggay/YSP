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
use App\Models\SalesOrder;
use App\Models\SalesOrderLine;
use App\Models\SoReservationLotInterval;
use App\Models\SoStockReservation;
use App\Models\User;
use App\Services\Inventory\PhysicalPostingService;
use App\Services\Shared\CanonicalJson;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use OTPHP\TOTP;

trait CustomerReleaseFixtures
{
    protected string $chapterId;

    protected string $headId;

    protected string $dispatchId;

    protected string $financeId;

    protected string $buyerId;

    protected string $itemId;

    protected string $variantId;

    protected string $unitId;

    protected string $locationId;

    protected string $lotId;

    protected string $basisSegmentId;

    protected function seedCustomerReleaseFixtures(): void
    {
        Storage::fake('evidence');

        $this->chapterId = (string) Str::uuid();
        Chapter::create(['id' => $this->chapterId, 'code' => 'CEB-3B-POST', 'name' => 'Cebu', 'status' => 'live', 'version' => 1]);
        $this->headId = $this->createOfficer('head.post@ysp.invalid', ['CHAPTER_HEAD']);
        $this->dispatchId = $this->createOfficer('dispatch.post@ysp.invalid', ['DISPATCH']);
        $this->financeId = $this->createOfficer('finance.post@ysp.invalid', ['FINANCE']);

        $this->buyerId = (string) Str::uuid();
        Buyer::create([
            'id' => $this->buyerId,
            'chapter_id' => $this->chapterId,
            'buyer_type' => 'external',
            'name' => 'Buyer Post',
            'display_name' => 'Buyer Post',
            'organization_name' => 'Buyer Post Coop',
            'contact_person' => 'Buyer Post',
            'phone' => '+63-917-555-0122',
            'email' => 'post@coop.invalid',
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
        $this->itemId = (string) Str::uuid();
        CatalogueItem::create([
            'id' => $this->itemId,
            'chapter_id' => $this->chapterId,
            'code' => 'SHIRT',
            'name' => 'Shirt',
            'unit_id' => $this->unitId,
            'state' => 'active',
            'material_version' => 1,
        ]);
        $this->variantId = (string) Str::uuid();
        CatalogueVariant::create([
            'id' => $this->variantId,
            'chapter_id' => $this->chapterId,
            'item_id' => $this->itemId,
            'code' => 'SHIRT-L',
            'sku' => 'SHIRT-L',
            'name' => 'Large',
            'label' => 'Large',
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
            'name' => 'Main Stockroom',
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
                'lot_code' => 'LOT-POST-1',
                'quantity' => 5,
            ]]
        );
        $lot = InventoryLot::where('chapter_id', $this->chapterId)->where('lot_code', 'LOT-POST-1')->firstOrFail();
        $this->lotId = $lot->id;
        $this->basisSegmentId = (string) $lot->basis_segment_id;

        $this->seedDrSeriesPolicy();
    }

    protected function signedRelease(string $soId, string $lineId, string $reservationId, string $quantity = '2', string $offset = '0', int $soVersion = 1): array
    {
        $base = "{$this->browserOrigin}/api/v1/chapters/{$this->chapterId}";
        $prepared = $this->asBrowserOfficer($this->dispatchId, (string) Str::uuid())
            ->postJson("{$base}/sales-orders/{$soId}/customer-releases", $this->preparePayload($lineId, $reservationId, $offset, $quantity, $soVersion))
            ->assertCreated();
        $releaseId = $prepared->json('data.id');
        $evidence = $this->uploadEvidence($releaseId, 'sig.png', 'image/png', $this->validPngBytes());
        $ack = $this->asBrowserOfficer($this->dispatchId, (string) Str::uuid())
            ->postJson("{$base}/customer-releases/{$releaseId}/acknowledgments", [
                'expected_version' => 1,
                'expected_material_version' => 1,
                'expected_snapshot' => $prepared->json('data.snapshot'),
                'evidence' => $evidence,
                'capture_mode' => 'canvas_signature',
                'attachment_media_type' => 'image/png',
                'canvas_stroke_metadata' => null,
                'handed_over_at' => '2026-12-04T02:00:00.000000Z',
                'acknowledged_at' => '2026-12-04T02:01:00.000000Z',
                'matches_recipient_proof' => true,
            ])->assertOk();

        return [$releaseId, [
            'expected_version' => 2,
            'expected_material_version' => 1,
            'expected_so_version' => $soVersion,
            'expected_so_material_version' => 1,
            'acknowledgment_id' => $ack->json('data.acknowledgment.acknowledgment_id'),
        ]];
    }

    /** @return array<string, mixed> */
    protected function uploadEvidence(string $releaseId, string $filename, string $mediaType, string $bytes): array
    {
        $res = $this->sendRawMultipartPaper(
            "/api/v1/chapters/{$this->chapterId}/evidence",
            $this->dispatchId,
            (string) Str::uuid(),
            ['purpose' => 'customer_dr_acknowledgment', 'record_id' => $releaseId],
            [['filename' => $filename, 'media_type' => $mediaType, 'bytes' => $bytes]],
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

    protected function validPngBytes(bool $painted = true): string
    {
        $img = imagecreatetruecolor(64, 32);
        if ($painted) {
            imageline($img, 4, 18, 50, 8, 0xFFFFFF);
        }
        ob_start();
        imagepng($img);
        $bytes = (string) ob_get_clean();
        imagedestroy($img);

        return $bytes;
    }

    protected function validJpegBytes(): string
    {
        $img = imagecreatetruecolor(64, 32);
        ob_start();
        imagejpeg($img);
        $bytes = (string) ob_get_clean();
        imagedestroy($img);

        return $bytes;
    }

    /** @return array<string, mixed> */
    protected function preparePayload(string $soLineId, string $resId, string $offset, string $qty, int $soVersion = 1): array
    {
        return [
            'expected_so_version' => $soVersion,
            'expected_so_material_version' => 1,
            'recipient_name' => 'Buyer Post',
            'recipient_relationship' => 'buyer_self',
            'recipient_id_presented' => null,
            'handed_over_at' => '2026-12-04T02:00:00.000000Z',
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
            'notes' => 'Posting batch',
        ];
    }

    protected function seedDrSeriesPolicy(): void
    {
        $this->seedApprovedPolicy('reference_series', 'DrReferenceSeriesPolicyValue', [
            'document_kind' => 'DR', 'prefix' => 'CEBDR', 'year_basis' => 'Asia/Manila', 'sequence_width' => 6,
        ]);
    }

    protected function seedApprovedPolicy(string $code, string $schema, array $rules, ?string $subject = null, bool $finance = false): void
    {
        $id = (string) Str::uuid();
        PolicyRecord::create([
            'id' => $id,
            'aggregate_id' => $id,
            'chapter_id' => $this->chapterId,
            'policy_code' => $code,
            'policy_version' => 1,
            'effective_from' => now()->subMinute(),
            'rules_json' => $rules,
        ]);
        $officer = $finance ? $this->financeId : $this->headId;
        AuditLog::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $this->chapterId,
            'user_id' => $officer,
            'action' => 'controlled:recordPolicy',
            'entity_type' => $schema === 'DrReferenceSeriesPolicyValue' ? 'policy_record' : 'policy',
            'entity_id' => $id,
            'details' => [
                'version' => 1,
                'value_sha256' => CanonicalJson::sha256($rules),
                'ownership' => $finance ? 'financial' : 'operational',
                'subject_id' => $subject,
                'value_schema_reference' => '#/components/schemas/'.$schema,
                'approvals' => [['authority' => $finance ? 'FINANCE' : 'CHAPTER_HEAD', 'user_id' => $officer]],
            ],
        ]);
    }

    /** @return array{so: SalesOrder, line: SalesOrderLine, reservation: SoStockReservation} */
    protected function seedProtectedSo(string $soRef, string $qty, string $unitPrice): array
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
                'display_name' => 'Buyer Post',
                'organization_name' => 'Buyer Post Coop',
                'contact_person' => 'Buyer Post',
                'phone' => '+63-917-555-0122',
                'email' => 'post@coop.invalid',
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
            'line_net_php' => '500.00',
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

    protected function seedSecondLineReservation(string $soId, string $soLineId, string $qty, string $offset): SoStockReservation
    {
        $res = SoStockReservation::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $this->chapterId,
            'so_id' => $soId,
            'so_line_id' => $soLineId,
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
            'so_id' => $soId,
            'so_line_id' => $soLineId,
            'lot_id' => $this->lotId,
            'basis_segment_id' => $this->basisSegmentId,
            'offset_quantity' => $offset,
            'quantity' => $qty,
            'consumed_quantity' => '0',
            'released_quantity' => '0',
            'status' => 'active',
        ]);

        return $res;
    }

    protected function seedVerifiedAllocation(string $soId, string $soLineId, string $amountPhp): PaymentCreditAllocation
    {
        $pay = Payment::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $this->chapterId,
            'so_id' => $soId,
            'so_reference' => 'SO-REF',
            'buyer_snapshot' => ['buyer_id' => $this->buyerId, 'display_name' => 'Buyer Post'],
            'payment_account_id' => (string) Str::uuid(),
            'payment_account_snapshot' => ['payment_account_id' => (string) Str::uuid(), 'channel' => 'cash', 'account_code' => 'CASH', 'label' => 'Cash'],
            'channel' => 'cash',
            'amount_php' => $amountPhp,
            'or_reference' => 'CEBOR-2026-'.random_int(100000, 999999),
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

        return PaymentCreditAllocation::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $this->chapterId,
            'payment_id' => $pay->id,
            'or_reference' => $pay->or_reference,
            'so_id' => $soId,
            'so_line_id' => $soLineId,
            'purpose' => 'release_coverage',
            'amount_php' => $amountPhp,
            'consumed_release_coverage_php' => '0.00',
            'unconsumed_release_coverage_php' => $amountPhp,
            'allocated_by' => $this->financeId,
            'allocated_by_json' => ['user_id' => $this->financeId, 'display_name' => 'Finance'],
            'allocated_at' => now('UTC'),
        ]);
    }

    /** @param list<string> $duties */
    protected function createOfficer(string $email, array $duties): string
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
