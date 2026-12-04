<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Exceptions\ContractException;
use App\Services\Shared\BcMath;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use stdClass;

final class CustomerReleaseInput
{
    public const STATUSES = ['prepared', 'acknowledged', 'invalidated', 'posted', 'canceled'];

    public const ELIGIBLE_FOR = ['revise', 'acknowledge', 'post', 'cancel', 'reconcile', 'print'];

    public const RELATIONSHIPS = ['buyer_self', 'authorized_representative'];

    public const CAPTURE_MODES = ['canvas_signature', 'signed_paper_scan'];

    public const MEDIA_TYPES = ['image/png', 'image/jpeg', 'application/pdf'];

    public const RECONCILIATION_FINDINGS = ['no_handover', 'handed_over_unposted', 'committed', 'disputed'];

    public static function postRules(): array
    {
        $version = ['required', 'integer:strict', 'between:1,2147483647'];

        return [
            'expected_version' => $version,
            'expected_material_version' => $version,
            'expected_so_version' => $version,
            'expected_so_material_version' => $version,
            'acknowledgment_id' => ['required', 'string', 'regex:'.AuthInput::UUID],
        ];
    }

    public static function evidenceRules(string $snapshot, string $binding): array
    {
        $uuid = ['string', 'regex:'.AuthInput::UUID];
        $sha = ['string', 'regex:/\A[a-f0-9]{64}\z/'];

        return [
            $snapshot => ['required', 'array:target,material_version,sha256'],
            "{$snapshot}.target" => ['required', 'array:purpose,record_id'],
            "{$snapshot}.target.purpose" => ['required', 'string', 'in:customer_dr_acknowledgment'],
            "{$snapshot}.target.record_id" => ['required', ...$uuid],
            "{$snapshot}.material_version" => ['required', 'integer:strict', 'min:1'],
            "{$snapshot}.sha256" => ['required', ...$sha],
            $binding => ['required', 'array:evidence_id,version_id,attachments'],
            "{$binding}.evidence_id" => ['required', ...$uuid],
            "{$binding}.version_id" => ['required', ...$uuid],
            "{$binding}.attachments" => ['required', 'array', 'list', 'min:1'],
            "{$binding}.attachments.*" => ['required', 'array:attachment_id,sha256'],
            "{$binding}.attachments.*.attachment_id" => ['required', ...$uuid],
            "{$binding}.attachments.*.sha256" => ['required', ...$sha],
        ];
    }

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
            if ($operation === 'prepareCustomerRelease' || $operation === 'reviseCustomerRelease') {
                $lineKeys = ['so_line_id', 'reservation_id', 'release_quantity', 'intervals'];
                $intKeys = ['lot_id', 'basis_segment_id', 'offset_quantity', 'quantity'];
                $rules = [
                    'expected_so_version' => $version,
                    'expected_so_material_version' => $version,
                    'recipient_name' => ['required', ...$nonBlank, 'max:120'],
                    'recipient_relationship' => ['required', 'string', Rule::in(self::RELATIONSHIPS)],
                    'recipient_id_presented' => ['present', 'nullable', ...$nonBlank, 'max:120'],
                    'handed_over_at' => ['present', 'nullable', ...$instant],
                    'acknowledged_at' => ['present', 'nullable', ...$instant],
                    'recipient_accepts_partial' => ['required', 'boolean:strict'],
                    'lines' => ['required', 'array', 'list', 'min:1', 'max:100'],
                    'lines.*' => ['required', 'array:'.implode(',', $lineKeys)],
                    'lines.*.so_line_id' => ['required', ...$uuid],
                    'lines.*.reservation_id' => ['required', ...$uuid],
                    'lines.*.release_quantity' => ['required', ...$qty],
                    'lines.*.intervals' => ['required', 'array', 'list', 'min:1', 'max:50'],
                    'lines.*.intervals.*' => ['required', 'array:'.implode(',', $intKeys)],
                    'lines.*.intervals.*.lot_id' => ['required', ...$uuid],
                    'lines.*.intervals.*.basis_segment_id' => ['required', ...$uuid],
                    'lines.*.intervals.*.offset_quantity' => ['required', ...$qty],
                    'lines.*.intervals.*.quantity' => ['required', ...$qty],
                    'notes' => ['present', 'nullable', ...$nonBlank, 'max:500'],
                ];
                if ($operation === 'reviseCustomerRelease') {
                    $rules = [
                        'expected_version' => $version,
                        'expected_material_version' => $version,
                    ] + $rules + [
                        'reason' => ['required', ...$nonBlank, 'max:500'],
                    ];
                }
                self::rejectBlankStrings($raw, ['recipient_id_presented', 'notes'], '', $errors);
                self::validateLinesContainer($raw, $errors);
            } elseif ($operation === 'cancelCustomerRelease') {
                $rules = [
                    'expected_version' => $version,
                    'expected_material_version' => $version,
                    'reason' => ['required', ...$nonBlank, 'max:500'],
                ];
            } elseif ($operation === 'matchCustomerReleaseAcknowledgment') {
                $rules = [
                    'expected_version' => $version,
                    'expected_material_version' => $version,
                    ...self::evidenceRules('expected_snapshot', 'evidence'),
                    'capture_mode' => ['required', 'string', Rule::in(self::CAPTURE_MODES)],
                    'attachment_media_type' => ['required', 'string', Rule::in(self::MEDIA_TYPES)],
                    'canvas_stroke_metadata' => ['present', 'nullable', 'array:stroke_count,point_count,canvas_width_px,canvas_height_px,captured_duration_ms,ink_coverage_ratio'],
                    'canvas_stroke_metadata.stroke_count' => ['integer:strict', 'between:1,5000'],
                    'canvas_stroke_metadata.point_count' => ['integer:strict', 'between:2,200000'],
                    'canvas_stroke_metadata.canvas_width_px' => ['integer:strict', 'between:64,4096'],
                    'canvas_stroke_metadata.canvas_height_px' => ['integer:strict', 'between:32,2048'],
                    'canvas_stroke_metadata.captured_duration_ms' => ['integer:strict', 'between:1,3600000'],
                    'canvas_stroke_metadata.ink_coverage_ratio' => ['numeric', 'gt:0', 'lte:1'],
                    'handed_over_at' => ['required', ...$instant],
                    'acknowledged_at' => ['required', ...$instant],
                    'matches_recipient_proof' => ['required', 'boolean:strict', 'accepted'],
                ];
            } elseif ($operation === 'postCustomerRelease') {
                $rules = self::postRules();
            } elseif ($operation === 'recordCustomerReleaseReconciliation') {
                $rules = [
                    'expected_version' => $version,
                    'finding' => ['required', 'string', Rule::in(self::RECONCILIATION_FINDINGS)],
                    'reason' => ['required', ...$nonBlank, 'max:500'],
                    'evidence' => ['present', 'nullable', 'array:evidence_id,version_id,attachments'],
                    'evidence.evidence_id' => ['required_with:evidence', ...$uuid],
                    'evidence.version_id' => ['required_with:evidence', ...$uuid],
                    'evidence.attachments' => ['required_with:evidence', 'array', 'list', 'min:1', 'max:20'],
                    'evidence.attachments.*' => ['required', 'array:attachment_id,sha256'],
                    'evidence.attachments.*.attachment_id' => ['required', ...$uuid],
                    'evidence.attachments.*.sha256' => ['required', ...$sha],
                ];
            }

            $data = self::toArray($raw);
            self::detectUnexpectedKeys($raw, $rules, '', $errors);
            $validator = Validator::make($data, $rules);
            if ($validator->fails()) {
                foreach ($validator->errors()->messages() as $key => $messages) {
                    $ptr = '/'.str_replace('.', '/', $key);
                    $code = str_contains($messages[0], 'required') ? 'required' : 'invalid_format';
                    $errors[] = RepfInput::field($ptr, $messages[0], $code);
                }
            }

            if ($operation === 'prepareCustomerRelease' || $operation === 'reviseCustomerRelease') {
                foreach ($data['lines'] ?? [] as $i => $line) {
                    if (! is_array($line)) {
                        continue;
                    }
                    $qtyVal = $line['release_quantity'] ?? null;
                    if (is_string($qtyVal) && preg_match(OpeningDraftInput::STOCK_QTY, $qtyVal) && ! BcMath::isPositive($qtyVal)) {
                        $errors[] = RepfInput::field("/lines/{$i}/release_quantity", 'Release quantity must be positive.', 'invalid_format');
                    }
                    foreach ($line['intervals'] ?? [] as $j => $interval) {
                        if (! is_array($interval)) {
                            continue;
                        }
                        $intQty = $interval['quantity'] ?? null;
                        if (is_string($intQty) && preg_match(OpeningDraftInput::STOCK_QTY, $intQty) && ! BcMath::isPositive($intQty)) {
                            $errors[] = RepfInput::field("/lines/{$i}/intervals/{$j}/quantity", 'Interval quantity must be positive.', 'invalid_format');
                        }
                    }
                }
            }

            if ($operation === 'matchCustomerReleaseAcknowledgment') {
                $mode = $data['capture_mode'] ?? null;
                $media = $data['attachment_media_type'] ?? null;
                $strokes = $data['canvas_stroke_metadata'] ?? null;
                if ($mode === 'canvas_signature') {
                    if ($media !== 'image/png') {
                        $errors[] = RepfInput::field('/attachment_media_type', 'Canvas signature requires image/png media type.', 'invalid_format');
                    }
                    if (is_array($strokes) && isset($strokes['ink_coverage_ratio']) && is_string($strokes['ink_coverage_ratio'])) {
                        $errors[] = RepfInput::field('/canvas_stroke_metadata/ink_coverage_ratio', 'Ink coverage ratio must be a number.', 'invalid_type');
                    }
                    if (is_array($strokes)) {
                        foreach (['stroke_count', 'point_count', 'canvas_width_px', 'canvas_height_px', 'captured_duration_ms', 'ink_coverage_ratio'] as $sk) {
                            if (! array_key_exists($sk, $strokes)) {
                                $errors[] = RepfInput::field("/canvas_stroke_metadata/{$sk}", "{$sk} is required.", 'required');
                            }
                        }
                    }
                } elseif ($mode === 'signed_paper_scan' && $strokes !== null) {
                    $errors[] = RepfInput::field('/canvas_stroke_metadata', 'Signed paper scan must set canvas_stroke_metadata to null.', 'invalid_type');
                }
            }

            return $data;
        });

        if ($payload === []) {
            throw new ContractException(422, 'invalid_input', 'Validation failed.');
        }

        return $payload;
    }

    private static function validateLinesContainer(stdClass $raw, array &$errors): void
    {
        if (isset($raw->lines) && ! is_array($raw->lines)) {
            $errors[] = RepfInput::field('/lines', 'An array of release line selections is required.', 'invalid_type');

            return;
        }
        foreach (is_array($raw->lines ?? null) ? array_slice($raw->lines, 0, 100) : [] as $i => $line) {
            if (! $line instanceof stdClass) {
                $errors[] = RepfInput::field("/lines/{$i}", 'A line selection object is required.', 'invalid_type');
            }
        }
    }

    /** @param list<string> $nullableStringFields */
    private static function rejectBlankStrings(stdClass $raw, array $nullableStringFields, string $prefix, array &$errors): void
    {
        foreach ($nullableStringFields as $field) {
            if (property_exists($raw, $field) && is_string($raw->{$field}) && trim($raw->{$field}) === '') {
                $errors[] = RepfInput::field($prefix.'/'.$field, 'Value must be non-blank or null.', 'invalid_format');
            }
        }
    }

    /** @param array<string, mixed> $rules */
    private static function detectUnexpectedKeys(stdClass $raw, array $rules, string $prefix, array &$errors): void
    {
        $top = array_filter(array_keys($rules), static fn (string $k): bool => ! str_contains($k, '.'));
        foreach (get_object_vars($raw) as $key => $val) {
            if (! in_array($key, $top, true)) {
                $errors[] = RepfInput::field($prefix.'/'.$key, "Unexpected field {$key}.", 'unexpected_field');
            }
        }
    }

    private static function toArray(mixed $value): mixed
    {
        if ($value instanceof stdClass) {
            $out = [];
            foreach (get_object_vars($value) as $k => $v) {
                $out[$k] = self::toArray($v);
            }

            return $out;
        }
        if (is_array($value)) {
            return array_map(static fn ($item) => self::toArray($item), $value);
        }

        return $value;
    }
}
