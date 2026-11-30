<?php

declare(strict_types=1);

namespace App\Services\Inventory\Participants;

use App\Exceptions\ContractException;
use App\Http\Requests\AuthInput;
use App\Http\Requests\OpeningDraftInput;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Stage 3 internal physical inventory deduction participant contract & boundary validator.
 * Executes synchronously inside postCustomerRelease's single database transaction (zero public HTTP routes).
 */
class PrepareCustomerReleaseInventoryParticipant implements CustomerReleaseInventoryParticipant
{
    private const INPUT_KEYS = [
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

    private const POSTING_KEYS = [
        'posting_id',
        'release_id',
        'so_id',
        'so_status_before',
        'so_status_after',
        'so_version_after',
        'acknowledgment_id',
        'posted_at',
        'posted_by',
        'rop_visibility_refreshed',
        'movements',
        'line_outcomes',
        'rop_snapshots',
    ];

    public function prepareCustomerReleaseInventory(array $input): array
    {
        $validated = self::validateInput($input);

        if (DB::transactionLevel() === 0) {
            throw new LogicException('prepareCustomerReleaseInventory must execute inside an active transaction.');
        }

        if (($validated['evidence_check']['outcome'] ?? null) !== 'ready') {
            return self::rejected('evidence_mismatch');
        }
        if (($validated['coverage_check']['outcome'] ?? null) !== 'ready') {
            return self::rejected('insufficient_release_coverage');
        }
        if (($validated['reservation_check']['outcome'] ?? null) !== 'ready') {
            return self::rejected('reservation_conflict');
        }

        // Day 2 implements steps 1-9 stockroom locking, ADR 0004 eligibility, movements, ROP refresh, and outbox.
        throw new LogicException('Customer release physical stock deduction is scheduled for Stage 3 Day 2.');
    }

    /**
     * Validate closed PrepareCustomerReleaseInventoryInput (additionalProperties: false).
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public static function validateInput(array $input): array
    {
        self::assertClosedKeys($input, self::INPUT_KEYS, 'PrepareCustomerReleaseInventoryInput');

        foreach (['chapter_id', 'actor_id', 'operation_id'] as $uuidField) {
            self::assertUuid($input[$uuidField] ?? null, $uuidField);
        }

        foreach (['release', 'commit_request', 'evidence_check', 'coverage_check', 'reservation_check'] as $objectField) {
            if (! is_array($input[$objectField]) || array_is_list($input[$objectField])) {
                throw new ContractException(422, 'invalid_input', "{$objectField} must be an object.");
            }
        }

        $lines = $input['lines'];
        if (! is_array($lines) || ! array_is_list($lines) || count($lines) < 1 || count($lines) > 100) {
            throw new ContractException(422, 'invalid_input', 'lines must contain between 1 and 100 entries.');
        }

        foreach ($lines as $index => $line) {
            if (! is_array($line)) {
                throw new ContractException(422, 'invalid_input', "lines.{$index} must be an object.");
            }
            self::validateLine($line, $index);
        }

        return $input;
    }

    /**
     * Build and verify a closed ready PrepareCustomerReleaseInventoryResult envelope.
     *
     * @param  array<string, mixed>  $posting
     * @return array{outcome: 'ready', posting: array<string, mixed>}
     */
    public static function ready(array $posting): array
    {
        self::assertClosedKeys($posting, self::POSTING_KEYS, 'CustomerReleasePostingOutcome');

        $result = ['outcome' => 'ready', 'posting' => $posting];
        self::validateResult($result);

        return $result;
    }

    /**
     * Build and verify a closed rejected PrepareCustomerReleaseInventoryResult envelope.
     *
     * @return array{outcome: 'rejected', reason: string}
     */
    public static function rejected(string $reason): array
    {
        if (! in_array($reason, self::REJECTION_REASONS, true)) {
            throw new ContractException(422, 'invalid_input', "Unsupported inventory participant rejection reason: {$reason}.");
        }

        return ['outcome' => 'rejected', 'reason' => $reason];
    }

    /**
     * Validate closed PrepareCustomerReleaseInventoryResult (additionalProperties: false).
     *
     * @param  array<string, mixed>  $result
     * @return array<string, mixed>
     */
    public static function validateResult(array $result): array
    {
        $outcome = $result['outcome'] ?? null;
        if ($outcome === 'ready') {
            self::assertClosedKeys($result, ['outcome', 'posting'], 'PrepareCustomerReleaseInventoryResult');
            if (! is_array($result['posting']) || array_is_list($result['posting'])) {
                throw new ContractException(422, 'invalid_input', 'posting must be an object.');
            }
            self::assertClosedKeys($result['posting'], self::POSTING_KEYS, 'CustomerReleasePostingOutcome');
            self::assertUuid($result['posting']['posting_id'] ?? null, 'posting.posting_id');
            self::assertUuid($result['posting']['release_id'] ?? null, 'posting.release_id');
            self::assertUuid($result['posting']['so_id'] ?? null, 'posting.so_id');
            self::assertUuid($result['posting']['acknowledgment_id'] ?? null, 'posting.acknowledgment_id');
            if (! is_bool($result['posting']['rop_visibility_refreshed'] ?? null) || ! $result['posting']['rop_visibility_refreshed']) {
                throw new ContractException(422, 'invalid_input', 'rop_visibility_refreshed must be true.');
            }

            return $result;
        }

        if ($outcome === 'rejected') {
            self::assertClosedKeys($result, ['outcome', 'reason'], 'PrepareCustomerReleaseInventoryResult');
            if (! in_array($result['reason'] ?? null, self::REJECTION_REASONS, true)) {
                throw new ContractException(422, 'invalid_input', 'Invalid PrepareCustomerReleaseInventoryResult rejection reason.');
            }

            return $result;
        }

        throw new ContractException(422, 'invalid_input', 'PrepareCustomerReleaseInventoryResult outcome must be ready or rejected.');
    }

    /** @param array<string, mixed> $line */
    private static function validateLine(array $line, int $index): void
    {
        self::assertClosedKeys($line, self::LINE_KEYS, "lines.{$index}");

        foreach (['so_line_id', 'reservation_id', 'variant_id', 'unit_id', 'location_id'] as $uuidField) {
            self::assertUuid($line[$uuidField] ?? null, "lines.{$index}.{$uuidField}");
        }

        $lineQty = self::assertQuantity($line['quantity'] ?? null, positive: true, label: "lines.{$index}.quantity");
        $intervals = $line['intervals'];
        if (! is_array($intervals) || ! array_is_list($intervals) || count($intervals) < 1 || count($intervals) > 50) {
            throw new ContractException(422, 'invalid_input', "lines.{$index}.intervals must contain 1 to 50 items.");
        }

        $intervalSum = BigDecimal::zero();
        foreach ($intervals as $intervalIdx => $interval) {
            if (! is_array($interval)) {
                throw new ContractException(422, 'invalid_input', "lines.{$index}.intervals.{$intervalIdx} must be an object.");
            }
            self::assertClosedKeys($interval, self::INTERVAL_KEYS, "lines.{$index}.intervals.{$intervalIdx}");
            self::assertUuid($interval['lot_id'] ?? null, "lines.{$index}.intervals.{$intervalIdx}.lot_id");
            self::assertUuid($interval['basis_segment_id'] ?? null, "lines.{$index}.intervals.{$intervalIdx}.basis_segment_id");
            self::assertQuantity($interval['offset_quantity'] ?? null, positive: false, label: "lines.{$index}.intervals.{$intervalIdx}.offset_quantity");
            $intervalQty = self::assertQuantity($interval['quantity'] ?? null, positive: true, label: "lines.{$index}.intervals.{$intervalIdx}.quantity");
            $intervalSum = $intervalSum->plus($intervalQty);
        }

        if (! $intervalSum->isEqualTo($lineQty)) {
            throw new ContractException(422, 'invalid_input', "lines.{$index}.intervals sum must equal line quantity.");
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  list<string>  $expectedKeys
     */
    private static function assertClosedKeys(array $data, array $expectedKeys, string $schema): void
    {
        if (array_is_list($data) && $data !== []) {
            throw new ContractException(422, 'invalid_input', "{$schema} must be a JSON object.");
        }
        $missing = array_diff($expectedKeys, array_keys($data));
        $extra = array_diff(array_keys($data), $expectedKeys);
        if ($missing !== [] || $extra !== []) {
            throw new ContractException(422, 'invalid_input', "{$schema} violates closed object schema.");
        }
    }

    private static function assertUuid(mixed $value, string $label): void
    {
        if (! is_string($value) || ! preg_match(AuthInput::UUID, $value)) {
            throw new ContractException(422, 'invalid_input', "{$label} must be a valid UUID.");
        }
    }

    private static function assertQuantity(mixed $value, bool $positive, string $label): string
    {
        if (! is_string($value) || ! preg_match(OpeningDraftInput::STOCK_QTY, $value)) {
            throw new ContractException(422, 'invalid_input', "{$label} must be a canonical stock quantity string.");
        }
        $decimal = BigDecimal::of($value);
        if ($positive && ! $decimal->isPositive()) {
            throw new ContractException(422, 'invalid_input', "{$label} must be greater than zero.");
        }

        return $value;
    }
}
