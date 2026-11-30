<?php

namespace App\Http\Requests;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use stdClass;

final class SalesOrderInput
{
    public const PERCENT = '/\A(100\.00|(0|[1-9][0-9]?)\.[0-9]{2})\z/';

    public const STATUSES = [
        'draft', 'pending_review', 'returned_for_revision', 'approved',
        'partially_fulfilled', 'fulfilled', 'canceled', 'closed',
    ];

    public const ELIGIBLE_FOR = [
        'review', 'reserve', 'acceptance', 'invoice', 'payment', 'customer_release', 'cancel',
    ];

    public const CHANNELS = ['in_person', 'phone', 'sms', 'email', 'chat'];

    public const PURPOSES = [
        'shortage_lead_time_notice', 'payment_hold_notice', 'reservation_expiry_notice',
        'overdue_pickup_followup', 'general_followup',
    ];

    public const OUTCOMES = [
        'reached_confirmed', 'reached_pending_decision', 'unreachable_no_answer', 'message_sent',
    ];

    public static function write(Request $request, string $operation): array
    {
        return OpeningDraftInput::parseWrite($request, static function (stdClass $raw, array &$errors) use ($operation): array {
            $nonBlank = ['string', 'regex:/\S/u'];
            $uuid = ['string', 'regex:'.AuthInput::UUID];
            $version = ['required', 'integer:strict', 'between:1,2147483647'];
            $instant = ['string', 'regex:'.OpeningDraftInput::UTC_INSTANT, 'date_format:Y-m-d\TH:i:s.u\Z'];
            $qty = ['string', 'regex:'.OpeningDraftInput::STOCK_QTY];

            $rules = [];

            if (in_array($operation, ['createSalesOrder', 'replaceSalesOrder'], true)) {
                if ($operation === 'replaceSalesOrder') {
                    $rules['expected_version'] = $version;
                    $rules['expected_material_version'] = $version;
                }
                $lineKeys = ['variant_id', 'unit_id', 'ordered_quantity', 'discount_percent', 'discount_reason', 'notes'];
                $rules += [
                    'buyer_id' => ['required', ...$uuid],
                    'buyer_material_version' => $version,
                    'order_kind' => ['required', 'string', Rule::in(['standard', 'preorder'])],
                    'pickup_deadline_at' => ['present', 'nullable', ...$instant],
                    'lines' => ['required', 'array', 'list', 'min:1', 'max:100'],
                    'lines.*' => ['required', 'array:'.implode(',', $lineKeys)],
                    'lines.*.variant_id' => ['required', ...$uuid],
                    'lines.*.unit_id' => ['required', ...$uuid],
                    'lines.*.ordered_quantity' => ['required', ...$qty, 'not_regex:/\A0(?:\.0+)?\z/'],
                    'lines.*.discount_percent' => ['required', 'string', 'regex:'.self::PERCENT],
                    'lines.*.discount_reason' => ['present', 'nullable', ...$nonBlank, 'max:300'],
                    'lines.*.notes' => ['present', 'nullable', ...$nonBlank, 'max:300'],
                    'notes' => ['present', 'nullable', ...$nonBlank, 'max:500'],
                ];
                if (isset($raw->lines) && ! is_array($raw->lines)) {
                    $errors[] = RepfInput::field('/lines', 'An array of line objects is required.', 'invalid_type');
                }
                self::rejectBlankStrings($raw, ['pickup_deadline_at', 'notes'], '', $errors);
                foreach (is_array($raw->lines ?? null) ? array_slice($raw->lines, 0, 100) : [] as $i => $line) {
                    if (! $line instanceof stdClass) {
                        $errors[] = RepfInput::field("/lines/$i", 'A line object is required.', 'invalid_type');

                        continue;
                    }
                    self::rejectBlankStrings($line, ['discount_reason', 'notes'], "/lines/$i", $errors);
                }
            } elseif ($operation === 'submitSalesOrder') {
                $rules = [
                    'expected_version' => $version,
                    'expected_material_version' => $version,
                    'notes' => ['present', 'nullable', ...$nonBlank, 'max:500'],
                ];
                self::rejectBlankStrings($raw, ['notes'], '', $errors);
            } elseif ($operation === 'reviewSalesOrder') {
                $isReturn = ($raw->decision ?? null) === 'return';
                $rules = [
                    'expected_version' => $version,
                    'expected_material_version' => $version,
                    'decision' => ['required', 'string', Rule::in(['approve', 'return'])],
                    'reason' => $isReturn
                        ? ['required', ...$nonBlank, 'max:500']
                        : ['present', 'nullable', ...$nonBlank, 'max:500'],
                ];
                if ($isReturn && ($raw->reason ?? null) === null) {
                    $errors[] = RepfInput::field('/reason', 'Reason is required when decision is return.', 'required');
                } else {
                    self::rejectBlankStrings($raw, ['reason'], '', $errors);
                }
            } elseif ($operation === 'reviseSalesOrder') {
                $rules = [
                    'expected_version' => $version,
                    'expected_material_version' => $version,
                    'reason' => ['present', 'nullable', ...$nonBlank, 'max:500'],
                ];
                self::rejectBlankStrings($raw, ['reason'], '', $errors);
            } elseif ($operation === 'reserveSalesOrderStock') {
                $mode = $raw->mode ?? null;
                $rules = [
                    'expected_version' => $version,
                    'expected_material_version' => $version,
                    'mode' => ['required', 'string', Rule::in(['deterministic', 'targeted'])],
                    'targets' => array_merge(
                        ['present', 'array', 'list'],
                        $mode === 'targeted' ? ['min:1', 'max:100'] : ['max:0']
                    ),
                    'targets.*' => ['required', 'array:so_line_id,preferred_lot_ids'],
                    'targets.*.so_line_id' => ['required', ...$uuid],
                    'targets.*.preferred_lot_ids' => ['required', 'array', 'list', 'min:1', 'max:50'],
                    'targets.*.preferred_lot_ids.*' => ['required', ...$uuid, 'distinct:strict'],
                ];
                if (isset($raw->targets) && ! is_array($raw->targets)) {
                    $errors[] = RepfInput::field('/targets', 'Targets must be an array.', 'invalid_type');
                }
                if ($mode === 'targeted') {
                    foreach (is_array($raw->targets ?? null) ? array_slice($raw->targets, 0, 100) : [] as $i => $target) {
                        if (! $target instanceof stdClass) {
                            $errors[] = RepfInput::field("/targets/$i", 'Target entry must be an object.', 'invalid_type');

                            continue;
                        }
                        if (isset($target->preferred_lot_ids) && ! is_array($target->preferred_lot_ids)) {
                            $errors[] = RepfInput::field("/targets/$i/preferred_lot_ids", 'preferred_lot_ids must be an array.', 'invalid_type');
                        }
                    }
                }
            } elseif ($operation === 'recordSalesOrderAcceptance') {
                $lineKeys = ['so_line_id', 'accepted_available_quantity', 'accepted_backorder_quantity', 'declined_quantity'];
                $rules = [
                    'expected_version' => $version,
                    'expected_material_version' => $version,
                    'decision' => ['required', 'string', Rule::in(['full', 'partial', 'backorder', 'decline'])],
                    'accepted_at' => ['required', ...$instant],
                    'channel' => ['required', 'string', Rule::in(self::CHANNELS)],
                    'evidence_id' => ['present', 'nullable', ...$uuid],
                    'evidence_version_id' => ['present', 'nullable', ...$uuid],
                    'evidence_sha256' => ['present', 'nullable', 'string', 'regex:'.OpeningDraftInput::SHA256],
                    'line_decisions' => ['required', 'array', 'list', 'min:1', 'max:100'],
                    'line_decisions.*' => ['required', 'array:'.implode(',', $lineKeys)],
                    'line_decisions.*.so_line_id' => ['required', ...$uuid],
                    'line_decisions.*.accepted_available_quantity' => ['required', ...$qty],
                    'line_decisions.*.accepted_backorder_quantity' => ['required', ...$qty],
                    'line_decisions.*.declined_quantity' => ['required', ...$qty],
                    'notes' => ['present', 'nullable', ...$nonBlank, 'max:500'],
                ];
                self::rejectBlankStrings($raw, ['notes'], '', $errors);
                $evPresent = [
                    ($raw->evidence_id ?? null) !== null,
                    ($raw->evidence_version_id ?? null) !== null,
                    ($raw->evidence_sha256 ?? null) !== null,
                ];
                if (count(array_unique($evPresent)) > 1) {
                    $errors[] = RepfInput::field('/evidence_id', 'evidence_id, evidence_version_id, and evidence_sha256 must all be supplied or all be null.', 'invalid_format');
                }
                if (isset($raw->line_decisions) && ! is_array($raw->line_decisions)) {
                    $errors[] = RepfInput::field('/line_decisions', 'line_decisions must be an array.', 'invalid_type');
                }
                foreach (is_array($raw->line_decisions ?? null) ? array_slice($raw->line_decisions, 0, 100) : [] as $i => $ld) {
                    if (! $ld instanceof stdClass) {
                        $errors[] = RepfInput::field("/line_decisions/$i", 'Line decision entry must be an object.', 'invalid_type');
                    }
                }
            } elseif ($operation === 'recordSalesOrderCommunication') {
                $rules = [
                    'expected_so_version' => $version,
                    'channel' => ['required', 'string', Rule::in(self::CHANNELS)],
                    'purpose' => ['required', 'string', Rule::in(self::PURPOSES)],
                    'outcome' => ['required', 'string', Rule::in(self::OUTCOMES)],
                    'communicated_at' => ['required', ...$instant],
                    'summary' => ['required', ...$nonBlank, 'max:500'],
                    'next_follow_up_at' => ['present', 'nullable', ...$instant],
                ];
                self::rejectBlankStrings($raw, ['next_follow_up_at'], '', $errors);
            } elseif ($operation === 'cancelSalesOrder') {
                $rules = [
                    'expected_version' => $version,
                    'expected_material_version' => $version,
                    'reason' => ['required', ...$nonBlank, 'max:500'],
                    'cancel_line_ids' => ['present', 'nullable', 'array', 'list', 'min:1', 'max:100'],
                    'cancel_line_ids.*' => ['required', ...$uuid, 'distinct:strict'],
                ];
                if (property_exists($raw, 'cancel_line_ids') && $raw->cancel_line_ids !== null && ! is_array($raw->cancel_line_ids)) {
                    $errors[] = RepfInput::field('/cancel_line_ids', 'cancel_line_ids must be an array or null.', 'invalid_type');
                }
            }

            foreach (['lines', 'targets', 'line_decisions'] as $list) {
                $itemRule = $rules["$list.*"][1] ?? null;
                if ($itemRule === null || ! is_array($raw->$list ?? null)) {
                    continue;
                }
                $allowed = explode(',', substr($itemRule, strlen('array:')));
                $rules["$list.*"][1] = 'array';
                foreach (array_slice($raw->$list, 0, 100) as $index => $item) {
                    if ($item instanceof stdClass) {
                        self::rejectUnknownFields((array) $item, $allowed, "/$list/$index", $errors);
                    } elseif ($list === 'targets' && ($raw->mode ?? null) !== 'targeted') {
                        $errors[] = RepfInput::field("/$list/$index", 'Target entry must be an object.', 'invalid_type');
                    }
                }
            }

            $payload = json_decode(json_encode($raw, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
            self::rejectUnknownFields($payload, array_keys($rules), '', $errors);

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
    }

    private static function rejectUnknownFields(array $object, array $allowed, string $prefix, array &$errors): void
    {
        foreach (array_diff(array_keys($object), $allowed) as $extra) {
            $key = str_replace(['~', '/'], ['~0', '~1'], (string) $extra);
            $errors[] = RepfInput::field("$prefix/$key", 'This field is not accepted.', 'unexpected_field');
        }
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
}
