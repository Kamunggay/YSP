<?php

namespace App\Http\Requests;

use App\Models\SupplierFollowup;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use stdClass;

final class SupplierFollowupInput
{
    public static function write(Request $request, bool $create): array
    {
        return OpeningDraftInput::parseWrite($request, static function (stdClass $raw, array &$errors) use ($create): array {
            $text = ['required', 'string', 'max:500', 'regex:/\S/u'];
            $body = (array) $raw;
            if ($create) {
                $rules = [
                    'kind' => ['required', Rule::in(SupplierFollowup::KINDS)],
                    'reason' => $text,
                ];
                $uuid = ['present', 'nullable', 'string', 'regex:'.AuthInput::UUID];
                foreach (SupplierFollowup::LINKS as $link) {
                    $rules[$link] = isset($body[$link]) ? [...$uuid, 'required'] : $uuid;
                }
                if (($body['kind'] ?? null) === 'defective_return_claim') {
                    $rules['adj_id'][] = 'required';
                    $rules['quarantine_lot_id'][] = 'required';
                    $rules['obligation_id'][] = 'prohibited';
                } elseif (($body['kind'] ?? null) === 'funded_cancellation_commitment') {
                    $rules['adj_id'][] = 'prohibited';
                    $rules['quarantine_lot_id'][] = 'prohibited';
                    $rules['obligation_id'][] = 'required';
                    $rules['repf_id'][] = 'required_without:po_id';
                }
            } else {
                $rules = [
                    'expected_version' => ['required', 'integer:strict', 'between:1,2147483647'],
                    'status' => ['required', Rule::in(SupplierFollowup::CONTACT_STATUSES)],
                    'notes' => $text,
                ];
            }

            foreach (array_diff_key($body, $rules) as $key => $_) {
                $errors[] = RepfInput::field('/'.str_replace(['~', '/'], ['~0', '~1'], (string) $key), 'Unexpected field.', 'unexpected_field');
            }
            foreach (Validator::make($body, $rules)->errors()->messages() as $key => $messages) {
                $errors[] = RepfInput::field('/'.$key, $messages[0]);
            }

            return $body;
        });
    }
}
