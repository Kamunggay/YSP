<?php

namespace App\Http\Requests;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use stdClass;

final class BuyerInput
{
    public const TYPES = ['member', 'external'];

    public const STATUSES = ['active', 'archived'];

    public static function write(Request $request, string $operation): array
    {
        return OpeningDraftInput::parseWrite($request, static function (stdClass $raw, array &$errors) use ($operation): array {
            $nonBlank = ['string', 'regex:/\S/u'];
            $version = ['required', 'integer:strict', 'between:1,2147483647'];

            $rules = [
                'buyer_type' => ['required', 'string', Rule::in(self::TYPES)],
                'display_name' => ['required', ...$nonBlank, 'max:160'],
                'organization_name' => ['present', 'nullable', ...$nonBlank, 'max:160'],
                'contact_person' => ['present', 'nullable', ...$nonBlank, 'max:120'],
                'phone' => ['present', 'nullable', ...$nonBlank, 'max:40'],
                'email' => ['present', 'nullable', 'string', 'email:rfc', 'max:160'],
                'address' => ['present', 'nullable', ...$nonBlank, 'max:300'],
                'member_reference' => ['present', 'nullable', ...$nonBlank, 'max:80'],
                'notes' => ['present', 'nullable', ...$nonBlank, 'max:500'],
            ];

            if ($operation === 'replaceBuyer') {
                $rules = [
                    'expected_version' => $version,
                    'expected_material_version' => $version,
                    'status' => ['required', 'string', Rule::in(self::STATUSES)],
                ] + $rules;
            }

            foreach (['organization_name', 'contact_person', 'phone', 'email', 'address', 'member_reference', 'notes'] as $nullableText) {
                $val = $raw->$nullableText ?? null;
                if (is_string($val) && ! preg_match('/\S/u', $val)) {
                    $errors[] = RepfInput::field("/$nullableText", "Use null or a non-blank value for $nullableText.");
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
                    'Regex', 'Email' => ($field === 'display_name' ? 'required' : 'invalid_format'),
                    default => 'invalid_format',
                };
                $errors[] = RepfInput::field('/'.str_replace('.', '/', $field), $messages[0], $code);
            }

            return $payload;
        });
    }
}
