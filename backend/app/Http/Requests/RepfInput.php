<?php

namespace App\Http\Requests;

use App\Exceptions\ContractException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use stdClass;

final class RepfInput
{
    public const TRIGGERS = ['rf_shortage', 'rop_replenishment', 'so_shortage'];

    public const STATUSES = [
        'draft', 'pending_budget_review', 'approved', 'held', 'returned_for_revision',
        'rejected', 'partially_ordered', 'ordered', 'canceled',
    ];

    public static function selectors(Request $request, array $allowed = []): array
    {
        if (preg_match('/%(?![0-9a-f]{2})/i', (string) $request->server('QUERY_STRING', ''))) {
            throw new ContractException(400, 'invalid_selector', 'Invalid query selector encoding.');
        }

        return OpeningDraftInput::selectors($request, $allowed);
    }

    public static function write(Request $request, string $operation): array
    {
        return OpeningDraftInput::parseWrite($request, static function (stdClass $raw, array &$errors) use ($operation): array {
            $text = ['string', 'regex:/\S/u'];
            $uuid = ['string', 'regex:'.AuthInput::UUID];
            $version = ['required', 'integer:strict', 'between:1,2147483647'];
            $rules = $operation === 'createRepf' ? [] : [
                'expected_version' => $version,
                'expected_material_version' => $version,
            ];

            if (in_array($operation, ['createRepf', 'replaceRepf'], true)) {
                $lineKeys = [
                    'trigger_kind', 'variant_id', 'unit_id', 'rf_id', 'rf_line_id', 'requested_quantity',
                    'estimated_unit_cost_php', 'needed_by', 'additional_purchase_reason', 'notes',
                    'so_id', 'so_line_id', 'funding_designation_ids', 'funding_source',
                ];
                $rules += [
                    'funding_source' => ['required', 'string', Rule::in(['chapter_funds', 'buyer_or_deposit', 'mixed'])],
                    'urgency' => ['required', 'string', Rule::in(['normal', 'urgent', 'critical'])],
                    'justification' => ['required', ...$text, 'max:1000'],
                    'lines' => ['required', 'array', 'list', 'min:1', 'max:100'],
                    'lines.*' => ['required', 'array:'.implode(',', $lineKeys)],
                    'lines.*.trigger_kind' => ['required', 'string', Rule::in(self::TRIGGERS)],
                    'lines.*.variant_id' => ['required', ...$uuid],
                    'lines.*.unit_id' => ['required', ...$uuid],
                    'lines.*.rf_id' => ['present', 'nullable', ...$uuid],
                    'lines.*.rf_line_id' => ['present', 'nullable', ...$uuid],
                    'lines.*.so_id' => ['nullable', ...$uuid],
                    'lines.*.so_line_id' => ['nullable', ...$uuid],
                    'lines.*.funding_source' => ['string', Rule::in(['chapter_funds', 'buyer_or_deposit'])],
                    'lines.*.funding_designation_ids' => ['array', 'list', 'max:100'],
                    'lines.*.requested_quantity' => ['required', 'string', 'regex:'.OpeningDraftInput::STOCK_QTY, 'not_regex:/\A0(?:\.0+)?\z/'],
                    'lines.*.estimated_unit_cost_php' => ['required', 'string', 'regex:'.OpeningDraftInput::PHP_MONEY],
                    'lines.*.needed_by' => ['present', 'nullable', 'string', 'regex:'.OpeningDraftInput::UTC_INSTANT, 'date_format:Y-m-d\TH:i:s.u\Z'],
                    'lines.*.additional_purchase_reason' => ['present', 'nullable', 'array:category,referenced_source_ids,explanation'],
                    'lines.*.notes' => ['present', 'nullable', ...$text, 'max:500'],
                ];
                if (isset($raw->lines) && ! is_array($raw->lines)) {
                    $errors[] = self::field('/lines', 'An array of line objects is required.');
                }

                foreach (is_array($raw->lines ?? null) ? array_slice($raw->lines, 0, 100) : [] as $i => $line) {
                    if (! $line instanceof stdClass) {
                        $errors[] = self::field("/lines/$i", 'A line object is required.');

                        continue;
                    }
                    $trigger = $line->trigger_kind ?? null;
                    $rf = $trigger === 'rf_shortage';
                    $so = $trigger === 'so_shortage';
                    $funding = $so ? 'buyer_or_deposit' : 'chapter_funds';
                    if (in_array($raw->funding_source ?? null, ['buyer_or_deposit', 'mixed'], true)
                        && ($line->estimated_unit_cost_php ?? null) === '0.00') {
                        $errors[] = self::field("/lines/$i/estimated_unit_cost_php", 'An estimated cost above zero is required.');
                    }
                    if (($line->funding_source ?? $funding) !== $funding) {
                        $errors[] = self::field("/lines/$i/funding_source", 'Funding source must match the trigger.');
                    }
                    foreach (['so_id', 'so_line_id'] as $link) {
                        if ($so !== (($line->$link ?? null) !== null)) {
                            $errors[] = self::field("/lines/$i/$link", 'SO linkage must match the trigger.');
                        }
                    }
                    $ids = $line->funding_designation_ids ?? [];
                    if (! is_array($ids) || ($so ? $ids === [] : $ids !== [])) {
                        $errors[] = self::field("/lines/$i/funding_designation_ids", 'Funding designations must match the trigger.');
                    }
                    $rules["lines.$i.funding_designation_ids.*"] = ['required', ...$uuid, 'distinct:strict'];
                    if ($so && ($line->additional_purchase_reason ?? null) !== null) {
                        $errors[] = self::field("/lines/$i/additional_purchase_reason", 'SO-funded need cannot be overridden.');
                    }
                    foreach (['rf_id', 'rf_line_id'] as $link) {
                        if (($rf && ($line->$link ?? null) === null) || (! $rf && ($line->$link ?? null) !== null)) {
                            $errors[] = self::field("/lines/$i/$link", 'RF linkage must match the trigger.');
                        }
                    }
                    foreach (['rf_id', 'rf_line_id', 'needed_by', 'additional_purchase_reason', 'notes'] as $field) {
                        if (is_string($line->$field ?? null) && ! preg_match('/\S/u', $line->$field)) {
                            $errors[] = self::field("/lines/$i/$field", 'Use null or a non-blank value of the expected type.');
                        }
                    }
                    $reason = $line->additional_purchase_reason ?? null;
                    if ($reason !== null) {
                        if (! $reason instanceof stdClass || ! is_array($reason->referenced_source_ids ?? null)) {
                            $errors[] = self::field("/lines/$i/additional_purchase_reason", 'A reason object with a referenced source list is required.');
                        }
                        $prefix = "lines.$i.additional_purchase_reason";
                        $rules += [
                            "$prefix.category" => ['required', 'string', Rule::in(['late_supply', 'disputed_supply', 'ineligible_supply'])],
                            "$prefix.referenced_source_ids" => ['present', 'array', 'list', 'max:50'],
                            "$prefix.referenced_source_ids.*" => ['required', ...$uuid, 'distinct:strict'],
                            "$prefix.explanation" => ['required', ...$text, 'max:500'],
                        ];
                    }
                }
            }

            if ($operation === 'reviewRepfBudget') {
                $rules['decision'] = ['required', 'string', Rule::in(['approve', 'hold', 'return', 'reject'])];
            }
            if (in_array($operation, ['reviewRepfBudget', 'resumeRepfReview', 'reviseRepf', 'cancelRepf'], true)) {
                $required = $operation === 'cancelRepf'
                    || ($operation === 'reviewRepfBudget' && ($raw->decision ?? null) !== 'approve');
                if (! $required && is_string($raw->reason ?? null) && ! preg_match('/\S/u', $raw->reason)) {
                    $errors[] = self::field('/reason', 'Use null or a non-blank reason.');
                }
                $rules['reason'] = [$required ? 'required' : 'present', ...($required ? [] : ['nullable']), ...$text, 'max:500'];
            }

            $payload = json_decode(json_encode($raw, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
            foreach (array_diff(array_keys($payload), array_keys($rules)) as $key) {
                $errors[] = self::field('/'.str_replace(['~', '/'], ['~0', '~1'], $key), 'This field is not accepted.', 'unexpected_field');
            }

            $validator = Validator::make($payload, $rules);
            foreach ($validator->errors()->messages() as $field => $messages) {
                $rule = array_key_first($validator->failed()[$field]);
                $code = match ($rule) {
                    'Required', 'Present' => 'required',
                    'String', 'Integer', 'Array', 'List' => 'invalid_type',
                    'Max' => 'too_long',
                    default => 'invalid_format',
                };
                $errors[] = self::field('/'.str_replace('.', '/', $field), $messages[0], $code);
            }

            return $payload;
        });
    }

    public static function field(string $pointer, string $message, string $code = 'invalid_format'): array
    {
        return compact('pointer', 'code', 'message');
    }
}
