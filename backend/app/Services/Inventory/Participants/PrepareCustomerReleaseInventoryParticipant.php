<?php

declare(strict_types=1);

namespace App\Services\Inventory\Participants;

use App\Http\Requests\AuthInput;
use App\Http\Requests\OpeningDraftInput;
use App\Services\Shared\BcMath;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

final class PrepareCustomerReleaseInventoryParticipant implements CustomerReleaseInventoryParticipant
{
    public const REJECTION_REASONS = [
        'authority_denied',
        'version_conflict',
        'reservation_conflict',
        'stock_held',
        'stock_ineligible',
        'insufficient_release_coverage',
        'evidence_mismatch',
        'already_posted',
        'handover_unresolved',
    ];

    private const TOP_KEYS = [
        'chapter_id',
        'actor_id',
        'operation_id',
        'release',
        'commit_request',
        'evidence_check',
        'coverage_check',
        'reservation_check',
        'lines',
    ];

    private const LINE_KEYS = [
        'so_line_id',
        'reservation_id',
        'variant_id',
        'unit_id',
        'location_id',
        'quantity',
        'intervals',
    ];

    private const INTERVAL_KEYS = [
        'lot_id',
        'basis_segment_id',
        'offset_quantity',
        'quantity',
    ];

    public function prepareCustomerReleaseInventory(array $input): array
    {
        $this->assertClosedInput($input);

        // Enforce single outer commit owned by postCustomerRelease; never create nested transactions.
        if (DB::transactionLevel() === 0) {
            throw new LogicException('prepareCustomerReleaseInventory must execute inside an active database transaction.');
        }

        $release = $input['release'];
        $fence = (string) ($release['handover_fence'] ?? 'none');
        $status = (string) ($release['status'] ?? '');

        if ($status === 'posted' || $fence === 'committed') {
            return $this->rejected('already_posted');
        }
        if ($fence === 'disputed' || $fence === 'unresolved') {
            return $this->rejected('handover_unresolved');
        }
        if ($status !== 'acknowledged' || empty($release['acknowledgment']['acknowledgment_id'])) {
            return $this->rejected('evidence_mismatch');
        }
        if (($input['evidence_check']['outcome'] ?? null) !== 'ready') {
            return $this->rejected('evidence_mismatch');
        }
        if (($input['coverage_check']['outcome'] ?? null) !== 'ready') {
            return $this->rejected('insufficient_release_coverage');
        }
        if (($input['reservation_check']['outcome'] ?? null) !== 'ready') {
            return $this->rejected('reservation_conflict');
        }

        return $this->rejected('handover_unresolved');
    }

    /** @param array<string, mixed> $input */
    private function assertClosedInput(array $input): void
    {
        $this->assertExactKeys($input, self::TOP_KEYS, 'PrepareCustomerReleaseInventoryInput');
        foreach (['chapter_id', 'actor_id', 'operation_id'] as $uuidField) {
            $this->assertUuid($input[$uuidField] ?? null, $uuidField);
        }
        foreach (['release', 'commit_request', 'evidence_check', 'coverage_check', 'reservation_check'] as $objField) {
            if (! is_array($input[$objField] ?? null)) {
                throw new InvalidArgumentException("Invalid object for {$objField}.");
            }
        }

        $lines = $input['lines'] ?? null;
        if (! is_array($lines) || ! array_is_list($lines) || count($lines) < 1 || count($lines) > 100) {
            throw new InvalidArgumentException('lines must be a list of 1..100 CustomerReleaseInventoryLineInput entries.');
        }

        foreach ($lines as $idx => $line) {
            if (! is_array($line)) {
                throw new InvalidArgumentException("lines[{$idx}] must be an object.");
            }
            $this->assertExactKeys($line, self::LINE_KEYS, "lines[{$idx}]");
            foreach (['so_line_id', 'reservation_id', 'variant_id', 'unit_id', 'location_id'] as $idKey) {
                $this->assertUuid($line[$idKey] ?? null, "lines[{$idx}].{$idKey}");
            }
            $this->assertPositiveQty($line['quantity'] ?? null, "lines[{$idx}].quantity");

            $intervals = $line['intervals'] ?? null;
            if (! is_array($intervals) || ! array_is_list($intervals) || count($intervals) < 1 || count($intervals) > 50) {
                throw new InvalidArgumentException("lines[{$idx}].intervals must be a list of 1..50 intervals.");
            }
            foreach ($intervals as $j => $interval) {
                if (! is_array($interval)) {
                    throw new InvalidArgumentException("lines[{$idx}].intervals[{$j}] must be an object.");
                }
                $this->assertExactKeys($interval, self::INTERVAL_KEYS, "lines[{$idx}].intervals[{$j}]");
                $this->assertUuid($interval['lot_id'] ?? null, "lines[{$idx}].intervals[{$j}].lot_id");
                $this->assertUuid($interval['basis_segment_id'] ?? null, "lines[{$idx}].intervals[{$j}].basis_segment_id");
                $this->assertNonNegativeQty($interval['offset_quantity'] ?? null, "lines[{$idx}].intervals[{$j}].offset_quantity");
                $this->assertPositiveQty($interval['quantity'] ?? null, "lines[{$idx}].intervals[{$j}].quantity");
            }
        }
    }

    /** @param list<string> $allowed */
    private function assertExactKeys(array $data, array $allowed, string $context): void
    {
        $keys = array_keys($data);
        $missing = array_diff($allowed, $keys);
        $extra = array_diff($keys, $allowed);
        if ($missing !== [] || $extra !== []) {
            throw new InvalidArgumentException("{$context} closed schema violation.");
        }
    }

    private function assertUuid(mixed $value, string $field): void
    {
        if (! is_string($value) || ! preg_match(AuthInput::UUID, $value)) {
            throw new InvalidArgumentException("{$field} must be a lowercase UUID.");
        }
    }

    private function assertNonNegativeQty(mixed $value, string $field): void
    {
        if (! is_string($value) || ! preg_match(OpeningDraftInput::STOCK_QTY, $value)) {
            throw new InvalidArgumentException("{$field} must be a valid StockQuantity.");
        }
    }

    private function assertPositiveQty(mixed $value, string $field): void
    {
        $this->assertNonNegativeQty($value, $field);
        if (! BcMath::isPositive((string) $value)) {
            throw new InvalidArgumentException("{$field} must be positive.");
        }
    }

    /** @return array{outcome: string, reason: string} */
    private function rejected(string $reason): array
    {
        if (! in_array($reason, self::REJECTION_REASONS, true)) {
            throw new InvalidArgumentException("Unsupported rejection reason: {$reason}");
        }

        return [
            'outcome' => 'rejected',
            'reason' => $reason,
        ];
    }
}
