<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Exceptions\ContractException;
use App\Services\Shared\BcMath;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use stdClass;

final class Stage3FinanceInput
{
    public const POSITIVE_PHP = '/\A(0\.(0[1-9]|[1-9][0-9])|[1-9][0-9]{0,11}\.[0-9]{2})\z/';

    public const NEGATIVE_PHP = '/\A-(0\.(0[1-9]|[1-9][0-9])|[1-9][0-9]{0,11}\.[0-9]{2})\z/';

    public const CHANNELS = ['cash', 'gcash'];

    public const SI_STATUSES = ['issued', 'adjusted'];

    public const SI_ELIGIBLE_FOR = ['payment', 'adjust', 'print'];

    public const SI_ADJUSTMENT_KINDS = ['unfunded_backorder_lapse', 'partial_cancellation', 'full_cancellation'];

    public const PAYMENT_STATUSES = ['pending_verification', 'verified', 'rejected'];

    public const PAYMENT_ELIGIBLE_FOR = ['verify', 'reject', 'allocate', 'print'];

    public const ALLOCATION_PURPOSES = ['release_coverage', 'procurement_funding'];

    public const EXCEEDANCE_DECISIONS = ['revise_terms_require_fresh_buyer_acceptance', 'cancel_backorder_line'];

    public static function write(Request $request, string $operation): array
    {
        [, $payload] = OpeningDraftInput::parseWrite($request, static function (stdClass $raw, array &$errors) use ($operation): array {
            $nonBlank = ['string', 'regex:/\S/u'];
            $uuid = ['string', 'regex:'.AuthInput::UUID];
            $version = ['required', 'integer:strict', 'between:1,2147483647'];
            $instant = ['string', 'regex:'.OpeningDraftInput::UTC_INSTANT, 'date_format:Y-m-d\TH:i:s.u\Z'];
            $qty = ['string', 'regex:'.OpeningDraftInput::STOCK_QTY];
            $sha = ['string', 'regex:/\A[a-f0-9]{64}\z/'];

            $rules = [];

            if ($operation === 'issueSalesInvoice') {
                $rules = [
                    'expected_so_version' => $version,
                    'expected_so_material_version' => $version,
                    'notes' => ['present', 'nullable', ...$nonBlank, 'max:500'],
                ];
                self::rejectBlankStrings($raw, ['notes'], '', $errors);
            } elseif ($operation === 'recordSalesInvoiceAdjustment') {
                $lineKeys = ['si_line_id', 'quantity_reduced', 'adjustment_amount_php'];
                $rules = [
                    'expected_version' => $version,
                    'expected_material_version' => $version,
                    'kind' => ['required', 'string', Rule::in(self::SI_ADJUSTMENT_KINDS)],
                    'reason' => ['required', ...$nonBlank, 'max:500'],
                    'lines' => ['required', 'array', 'list', 'min:1', 'max:100'],
                    'lines.*' => ['required', 'array:'.implode(',', $lineKeys)],
                    'lines.*.si_line_id' => ['required', ...$uuid],
                    'lines.*.quantity_reduced' => ['required', ...$qty],
                    'lines.*.adjustment_amount_php' => ['required', 'string', 'regex:'.self::NEGATIVE_PHP],
                ];
                if (isset($raw->lines) && ! is_array($raw->lines)) {
                    $errors[] = RepfInput::field('/lines', 'An array of adjustment line objects is required.', 'invalid_type');
                }
                foreach (is_array($raw->lines ?? null) ? array_slice($raw->lines, 0, 100) : [] as $i => $line) {
                    if (! $line instanceof stdClass) {
                        $errors[] = RepfInput::field("/lines/$i", 'An adjustment line object is required.', 'invalid_type');
                    }
                }
            } elseif ($operation === 'recordPaymentSubmission') {
                $isGcash = ($raw->channel ?? null) === 'gcash';
                $hasEvidence = ($raw->evidence_id ?? null) !== null;
                $rules = [
                    'so_id' => ['required', ...$uuid],
                    'payment_account_id' => ['required', ...$uuid],
                    'channel' => ['required', 'string', Rule::in(self::CHANNELS)],
                    'amount_php' => ['required', 'string', 'regex:'.self::POSITIVE_PHP],
                    'channel_transaction_reference' => $isGcash
                        ? ['required', ...$nonBlank, 'max:120']
                        : ['present', 'nullable', ...$nonBlank, 'max:120'],
                    'buyer_paid_at' => ['required', ...$instant],
                    'direct_finance_cash_collection' => ['required', 'boolean:strict'],
                    'evidence_id' => ['present', 'nullable', ...$uuid],
                    'evidence_version_id' => $hasEvidence ? ['required', ...$uuid] : ['present', 'nullable', 'in:__null__'],
                    'evidence_sha256' => $hasEvidence ? ['required', ...$sha] : ['present', 'nullable', 'in:__null__'],
                    'notes' => ['present', 'nullable', ...$nonBlank, 'max:500'],
                ];
                if ($isGcash && ($raw->direct_finance_cash_collection ?? null) === true) {
                    $errors[] = RepfInput::field('/direct_finance_cash_collection', 'Direct Finance cash collection is only allowed for cash payments.', 'invalid_format');
                }
                if (! $hasEvidence) {
                    if (property_exists($raw, 'evidence_version_id') && $raw->evidence_version_id !== null) {
                        $errors[] = RepfInput::field('/evidence_version_id', 'Must be null when evidence_id is null.', 'invalid_format');
                    }
                    if (property_exists($raw, 'evidence_sha256') && $raw->evidence_sha256 !== null) {
                        $errors[] = RepfInput::field('/evidence_sha256', 'Must be null when evidence_id is null.', 'invalid_format');
                    }
                    unset($rules['evidence_version_id'], $rules['evidence_sha256']);
                    $rules['evidence_version_id'] = ['present', 'nullable'];
                    $rules['evidence_sha256'] = ['present', 'nullable'];
                }
                self::rejectBlankStrings($raw, ['channel_transaction_reference', 'notes'], '', $errors);
            } elseif ($operation === 'verifyPaymentAndIssueOr') {
                $isGcash = ($raw->channel ?? null) === 'gcash';
                $hasEvidence = ($raw->evidence_id ?? null) !== null;
                $rules = [
                    'expected_version' => $version,
                    'expected_material_version' => $version,
                    'payment_account_id' => ['required', ...$uuid],
                    'channel' => ['required', 'string', Rule::in(self::CHANNELS)],
                    'verified_amount_php' => ['required', 'string', 'regex:'.self::POSITIVE_PHP],
                    'channel_transaction_reference' => $isGcash
                        ? ['required', ...$nonBlank, 'max:120']
                        : ['present', 'nullable', ...$nonBlank, 'max:120'],
                    'actual_received_at' => ['required', ...$instant],
                    'direct_finance_cash_self_verification' => ['required', 'boolean:strict'],
                    'evidence_id' => ['present', 'nullable', ...$uuid],
                    'evidence_version_id' => $hasEvidence ? ['required', ...$uuid] : ['present', 'nullable'],
                    'evidence_sha256' => $hasEvidence ? ['required', ...$sha] : ['present', 'nullable'],
                    'verification_notes' => ['present', 'nullable', ...$nonBlank, 'max:500'],
                ];
                if ($isGcash && ($raw->direct_finance_cash_self_verification ?? null) === true) {
                    $errors[] = RepfInput::field('/direct_finance_cash_self_verification', 'Direct cash self-verification is only allowed for cash payments.', 'invalid_format');
                }
                if (! $hasEvidence) {
                    if (property_exists($raw, 'evidence_version_id') && $raw->evidence_version_id !== null) {
                        $errors[] = RepfInput::field('/evidence_version_id', 'Must be null when evidence_id is null.', 'invalid_format');
                    }
                    if (property_exists($raw, 'evidence_sha256') && $raw->evidence_sha256 !== null) {
                        $errors[] = RepfInput::field('/evidence_sha256', 'Must be null when evidence_id is null.', 'invalid_format');
                    }
                }
                self::rejectBlankStrings($raw, ['channel_transaction_reference', 'verification_notes'], '', $errors);
            } elseif ($operation === 'rejectPaymentSubmission') {
                $rules = [
                    'expected_version' => $version,
                    'expected_material_version' => $version,
                    'reason' => ['required', ...$nonBlank, 'max:500'],
                ];
            } elseif ($operation === 'allocatePaymentCredit') {
                $allocKeys = ['so_line_id', 'purpose', 'amount_php', 'notes'];
                $rules = [
                    'expected_version' => $version,
                    'expected_material_version' => $version,
                    'so_id' => ['required', ...$uuid],
                    'allocations' => ['required', 'array', 'list', 'min:1', 'max:100'],
                    'allocations.*' => ['required', 'array:'.implode(',', $allocKeys)],
                    'allocations.*.so_line_id' => ['required', ...$uuid],
                    'allocations.*.purpose' => ['required', 'string', Rule::in(self::ALLOCATION_PURPOSES)],
                    'allocations.*.amount_php' => ['required', 'string', 'regex:'.self::POSITIVE_PHP],
                    'allocations.*.notes' => ['present', 'nullable', ...$nonBlank, 'max:300'],
                ];
                if (isset($raw->allocations) && ! is_array($raw->allocations)) {
                    $errors[] = RepfInput::field('/allocations', 'An array of allocation items is required.', 'invalid_type');
                }
                foreach (is_array($raw->allocations ?? null) ? array_slice($raw->allocations, 0, 100) : [] as $i => $alloc) {
                    if (! $alloc instanceof stdClass) {
                        $errors[] = RepfInput::field("/allocations/$i", 'An allocation object is required.', 'invalid_type');

                        continue;
                    }
                    self::rejectBlankStrings($alloc, ['notes'], "/allocations/$i", $errors);
                }
            } elseif ($operation === 'approveBackorderProcurementCost') {
                $rules = [
                    'expected_version' => $version,
                    'expected_material_version' => $version,
                    'so_line_id' => ['required', ...$uuid],
                    'estimated_procurement_cost_php' => ['required', 'string', 'regex:'.self::POSITIVE_PHP],
                    'cost_basis_notes' => ['required', ...$nonBlank, 'max:500'],
                    'supplier_quote_reference' => ['present', 'nullable', ...$nonBlank, 'max:120'],
                ];
                self::rejectBlankStrings($raw, ['supplier_quote_reference'], '', $errors);
            } elseif ($operation === 'resolveBackorderCostExceedance') {
                $isRevise = ($raw->decision ?? null) === 'revise_terms_require_fresh_buyer_acceptance';
                $isCancel = ($raw->decision ?? null) === 'cancel_backorder_line';
                $rules = [
                    'expected_version' => $version,
                    'expected_material_version' => $version,
                    'so_line_id' => ['required', ...$uuid],
                    'decision' => ['required', 'string', Rule::in(self::EXCEEDANCE_DECISIONS)],
                    'revised_unit_price_php' => $isRevise ? ['required', 'string', 'regex:'.self::POSITIVE_PHP] : ['present', 'nullable'],
                    'revised_price_policy_id' => $isRevise ? ['required', ...$uuid] : ['present', 'nullable'],
                    'revised_price_policy_version' => $isRevise ? $version : ['present', 'nullable'],
                    'reason' => ['required', ...$nonBlank, 'max:500'],
                ];
                if ($isCancel) {
                    foreach (['revised_unit_price_php', 'revised_price_policy_id', 'revised_price_policy_version'] as $field) {
                        if (property_exists($raw, $field) && $raw->$field !== null) {
                            $errors[] = RepfInput::field("/$field", 'Must be null when decision is cancel_backorder_line.', 'invalid_format');
                        }
                    }
                }
            }

            $payload = json_decode(json_encode($raw, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
            foreach (array_diff(array_keys($payload), array_keys($rules)) as $extra) {
                $errors[] = RepfInput::field('/'.str_replace(['~', '/'], ['~0', '~1'], $extra), 'This field is not accepted.', 'unexpected_field');
            }

            $validator = Validator::make($payload, $rules);
            foreach ($validator->errors()->messages() as $field => $messages) {
                $rule = array_key_first($validator->failed()[$field]);
                $code = match ($rule) {
                    'Required', 'Present' => 'required',
                    'String', 'Integer', 'Array', 'List', 'Boolean' => 'invalid_type',
                    'Max' => 'too_long',
                    default => 'invalid_format',
                };
                $errors[] = RepfInput::field('/'.str_replace('.', '/', $field), $messages[0], $code);
            }

            return $payload;
        });

        return $payload;
    }

    /**
     * Validate FinanceReportDate query filters strictly for readFinanceReport & printFinanceReport.
     *
     * @return array{date_from: string, date_to: string, buyer_id: ?string, so_id: ?string, payment_account_id: ?string, channel: ?string, status: ?string}
     */
    public static function financeReportFilters(Request $request): array
    {
        $selectors = RepfInput::selectors($request, [
            'date_from', 'date_to', 'buyer_id', 'so_id', 'payment_account_id', 'channel', 'status',
        ]);

        $dateFrom = $selectors['date_from'] ?? '';
        $dateTo = $selectors['date_to'] ?? '';
        $from = self::parseManilaDate($dateFrom);
        $to = self::parseManilaDate($dateTo);
        if (! $from || ! $to || $from->gt($to) || $from->diffInDays($to) + 1 > 366) {
            throw new ContractException(400, 'invalid_selector', 'Supply valid date_from and date_to within a 366-day range.');
        }

        $buyerId = isset($selectors['buyer_id']) ? OpeningDraftInput::requireUuid($selectors['buyer_id'], 'buyer identifier') : null;
        $soId = isset($selectors['so_id']) ? OpeningDraftInput::requireUuid($selectors['so_id'], 'sales order identifier') : null;
        $accountId = isset($selectors['payment_account_id']) ? OpeningDraftInput::requireUuid($selectors['payment_account_id'], 'payment account identifier') : null;

        $channel = $selectors['channel'] ?? null;
        if ($channel !== null && ! in_array($channel, self::CHANNELS, true)) {
            throw new ContractException(400, 'invalid_selector', 'Invalid payment channel selector.');
        }

        $status = $selectors['status'] ?? null;
        if ($status !== null && ! in_array($status, SalesOrderInput::STATUSES, true)) {
            throw new ContractException(400, 'invalid_selector', 'Invalid sales order status selector.');
        }

        return [
            'date_from' => $dateFrom,
            'date_to' => $dateTo,
            'buyer_id' => $buyerId,
            'so_id' => $soId,
            'payment_account_id' => $accountId,
            'channel' => $channel,
            'status' => $status,
        ];
    }

    /**
     * Exact variant-scale floor quantity from monetary credit / effective unit price (ADD-AC-02).
     */
    public static function floorQuantityForCredit(string $creditPhp, string $unitPricePhp, int $quantityScale): string
    {
        if (BcMath::comp($unitPricePhp, '0.00') <= 0 || BcMath::comp($creditPhp, '0.00') <= 0) {
            return BcMath::format('0', $quantityScale);
        }

        $floored = BigDecimal::of($creditPhp)
            ->dividedBy(BigDecimal::of($unitPricePhp), max(0, $quantityScale), RoundingMode::Down)
            ->__toString();

        return BcMath::format($floored, $quantityScale);
    }

    /** @param list<string> $fields */
    private static function rejectBlankStrings(stdClass $obj, array $fields, string $prefix, array &$errors): void
    {
        foreach ($fields as $field) {
            if (is_string($obj->$field ?? null) && ! preg_match('/\S/u', $obj->$field)) {
                $errors[] = RepfInput::field("$prefix/$field", 'Use null or a non-blank value.', 'invalid_format');
            }
        }
    }

    private static function parseManilaDate(string $value): ?CarbonImmutable
    {
        if (! preg_match('/\A([0-9]{4})-([0-9]{2})-([0-9]{2})\z/', $value, $parts)
            || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            return null;
        }

        return CarbonImmutable::parse($value, 'Asia/Manila');
    }
}
