<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\OpeningDraftInput;
use App\Http\Requests\Stage3Input;
use App\Services\Sales\PaymentSubmissionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use stdClass;

class PaymentController extends Controller
{
    public function __construct(private readonly PaymentSubmissionService $service) {}

    public function store(Request $request, string $chapterId): JsonResponse
    {
        [$actionKey, $input] = Stage3Input::write($request, static function (stdClass $raw, array &$errors): array {
            $vals = Stage3Input::closedObject($raw, [
                'so_id',
                'payment_account_id',
                'channel',
                'amount_php',
                'channel_transaction_reference',
                'buyer_paid_at',
                'direct_finance_cash_collection',
                'evidence_id',
                'evidence_version_id',
                'evidence_sha256',
                'notes',
            ], '', $errors);

            $evidenceId = Stage3Input::uuid($vals['evidence_id'] ?? null, '/evidence_id', $errors, nullable: true);
            $evidenceVersionId = Stage3Input::uuid($vals['evidence_version_id'] ?? null, '/evidence_version_id', $errors, nullable: true);
            $rawSha = $vals['evidence_sha256'] ?? null;
            if ($rawSha !== null && (! is_string($rawSha) || ! preg_match(OpeningDraftInput::SHA256, $rawSha))) {
                $errors[] = Stage3Input::error('/evidence_sha256', 'invalid_sha256', 'Expected 64-character lowercase SHA-256 hex digest.');
            }
            $providedEvidenceParts = count(array_filter([$evidenceId, $evidenceVersionId, $rawSha], fn ($v) => $v !== null));
            if ($providedEvidenceParts !== 0 && $providedEvidenceParts !== 3) {
                $errors[] = Stage3Input::error('/evidence_id', 'invalid_evidence_tuple', 'Supply evidence_id, evidence_version_id, and evidence_sha256 together.');
            }

            return [
                'so_id' => Stage3Input::uuid($vals['so_id'] ?? null, '/so_id', $errors) ?? '',
                'payment_account_id' => Stage3Input::uuid($vals['payment_account_id'] ?? null, '/payment_account_id', $errors) ?? '',
                'channel' => Stage3Input::enum($vals['channel'] ?? null, ['cash', 'gcash'], '/channel', $errors),
                'amount_php' => Stage3Input::money($vals['amount_php'] ?? null, '/amount_php', $errors, positive: true),
                'channel_transaction_reference' => Stage3Input::text($vals['channel_transaction_reference'] ?? null, '/channel_transaction_reference', $errors, 120, nullable: true),
                'buyer_paid_at' => Stage3Input::instant($vals['buyer_paid_at'] ?? null, '/buyer_paid_at', $errors, nullable: false),
                'direct_finance_cash_collection' => Stage3Input::boolField($vals['direct_finance_cash_collection'] ?? null, '/direct_finance_cash_collection', $errors),
                'evidence_id' => $evidenceId,
                'evidence_version_id' => $evidenceVersionId,
                'evidence_sha256' => is_string($rawSha) ? $rawSha : null,
                'notes' => Stage3Input::text($vals['notes'] ?? null, '/notes', $errors, 500, nullable: true),
            ];
        });

        return $this->service->submit($chapterId, $request->user(), $actionKey, $input);
    }

    public function reject(Request $request, string $chapterId, string $paymentId): JsonResponse
    {
        $paymentId = Stage3Input::requireUuid($paymentId, 'payment_id');
        [$actionKey, $input] = Stage3Input::write($request, static function (stdClass $raw, array &$errors): array {
            $vals = Stage3Input::closedObject($raw, ['expected_version', 'expected_material_version', 'reason'], '', $errors);

            return [
                'expected_version' => Stage3Input::positiveInt($vals['expected_version'] ?? null, '/expected_version', $errors),
                'expected_material_version' => Stage3Input::positiveInt($vals['expected_material_version'] ?? null, '/expected_material_version', $errors),
                'reason' => Stage3Input::text($vals['reason'] ?? null, '/reason', $errors, 500, nullable: false) ?? '',
            ];
        });

        return $this->service->reject($chapterId, $paymentId, $request->user(), $actionKey, $input);
    }
}
