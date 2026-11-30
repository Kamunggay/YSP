<?php

declare(strict_types=1);

namespace App\Services\Sales;

use App\Exceptions\ContractException;
use App\Http\Resources\PaymentResource;
use App\Models\ActionReceipt;
use App\Models\EvidenceRecord;
use App\Models\Payment;
use App\Models\PaymentHistory;
use App\Models\SalesInvoice;
use App\Models\SalesOrder;
use App\Models\User;
use App\Services\Evidence\Participants\CheckEvidenceBindingParticipant;
use App\Services\Notifications\DomainNotificationOutboxService;
use App\Services\Shared\CanonicalJson;
use App\Services\Stage3\Stage3Support;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class PaymentSubmissionService
{
    public function __construct(
        private readonly CheckEvidenceBindingParticipant $checkEvidenceBinding,
        private readonly DomainNotificationOutboxService $outbox,
    ) {}

    /** @param array<string, mixed> $input */
    public function submit(string $chapterId, User $actor, string $actionKey, array $input): JsonResponse
    {
        $scope = [
            'chapter_id' => $chapterId,
            'user_id' => $actor->id,
            'operation' => 'recordPaymentSubmission',
            'key' => $actionKey,
            'evidence_scope' => '',
        ];
        $fingerprint = CanonicalJson::sha256($input);

        return DB::transaction(function () use ($chapterId, $actor, $input, $scope, $fingerprint): JsonResponse {
            if ($existing = ActionReceipt::where($scope)->sharedLock()->first()) {
                return Stage3Support::replayResponse($existing, $fingerprint);
            }

            /** @var SalesOrder $so */
            $so = SalesOrder::where('chapter_id', $chapterId)->whereKey($input['so_id'])->sharedLock()->first()
                ?? throw Stage3Support::notFound();

            if (in_array(strtolower((string) $so->status), ['draft', 'pending_review', 'returned_for_revision', 'canceled', 'closed', 'rejected'], true)) {
                throw Stage3Support::conflict('invalid_transition', 'Payments cannot be submitted for this Sales Order status.');
            }

            $policy = Stage3Support::resolveEffectivePolicy(
                $chapterId,
                'payment_accounts',
                'FINANCE',
                'PaymentAccountsPolicyValue',
                asConflict: true,
            );
            $policyId = (string) ($policy->aggregate_id ?? $policy->id);
            $policyVersion = (int) $policy->policy_version;
            $account = collect($policy->rules_json['accounts'] ?? [])
                ->firstWhere('payment_account_id', $input['payment_account_id']);

            if (! is_array($account) || ($account['active'] ?? false) !== true || $account['channel'] !== $input['channel']) {
                throw new ContractException(422, 'invalid_input', 'Select an active approved payment account matching the channel.');
            }
            if ($input['channel'] === 'gcash' && (! is_string($input['channel_transaction_reference']) || trim($input['channel_transaction_reference']) === '')) {
                throw new ContractException(422, 'invalid_input', 'channel_transaction_reference is required for GCash submissions.');
            }

            $paymentId = (string) Str::uuid();
            $now = CarbonImmutable::now('UTC');
            $binding = null;
            if ($input['evidence_id'] !== null) {
                $binding = $this->bindSubmissionEvidence(
                    $chapterId,
                    $actor->id,
                    $so->id,
                    $paymentId,
                    (string) $input['evidence_id'],
                    (string) $input['evidence_version_id'],
                    (string) $input['evidence_sha256'],
                    $input['buyer_paid_at'],
                    $now,
                );
            }

            $siId = SalesInvoice::where('chapter_id', $chapterId)->where('so_id', $so->id)->sharedLock()->value('id');
            $actorSummary = Stage3Support::actorSummary($actor);
            $accountSnapshot = [
                'payment_account_id' => (string) $account['payment_account_id'],
                'policy_id' => $policyId,
                'policy_version' => $policyVersion,
                'channel' => (string) $account['channel'],
                'account_code' => (string) $account['account_code'],
                'label' => (string) $account['label'],
                'treasury_or_account_holder' => (string) $account['treasury_or_account_holder'],
                'masked_account_number' => $account['masked_account_number'],
            ];

            $payment = Payment::create([
                'id' => $paymentId,
                'chapter_id' => $chapterId,
                'so_id' => $so->id,
                'so_reference' => Stage3Support::soReference($so),
                'si_id' => $siId,
                'buyer_snapshot' => Stage3Support::buyerSnapshotForSo($so),
                'status' => 'pending_verification',
                'version' => 1,
                'material_version' => 1,
                'currency' => 'PHP',
                'channel' => $input['channel'],
                'payment_account_id' => $input['payment_account_id'],
                'payment_account_snapshot' => $accountSnapshot,
                'amount_php' => $input['amount_php'],
                'channel_transaction_reference' => $input['channel_transaction_reference'],
                'verified_reference_key' => null,
                'buyer_paid_at' => $input['buyer_paid_at'],
                'actual_received_at' => null,
                'or_reference' => null,
                'direct_finance_cash_collection' => $input['direct_finance_cash_collection'],
                'independent_reconciliation_required' => false,
                'grants_credit_authority' => false,
                'grants_funding_authority' => false,
                'grants_release_authority' => false,
                'allocated_total_php' => '0.00',
                'unallocated_credit_php' => '0.00',
                'submission_evidence_binding' => $binding,
                'verification_evidence_binding' => null,
                'submitted_by' => $actorSummary,
                'submitted_at' => $now,
                'so_line_effects' => [],
                'notes' => $input['notes'],
            ]);

            PaymentHistory::create([
                'id' => (string) Str::uuid(),
                'chapter_id' => $chapterId,
                'payment_id' => $payment->id,
                'sequence_no' => 1,
                'version' => 1,
                'material_version' => 1,
                'action' => 'submitted',
                'from_status' => null,
                'to_status' => 'pending_verification',
                'actor' => $actorSummary,
                'reason' => null,
                'or_reference' => null,
                'occurred_at' => $now,
            ]);

            $payload = ['data' => PaymentResource::format($payment->refresh()->load('allocations'))];
            ActionReceipt::record($scope, $fingerprint, 201, $payload);
            $this->outbox->recordIntent('stage3.payment.changed.v1', $chapterId, $payment->id, 1, 1);

            return response()->json($payload, 201, ['X-Action-Replayed' => 'false']);
        });
    }

    /** @param array{expected_version: int, expected_material_version: int, reason: string} $input */
    public function reject(string $chapterId, string $paymentId, User $actor, string $actionKey, array $input): JsonResponse
    {
        $scope = [
            'chapter_id' => $chapterId,
            'user_id' => $actor->id,
            'operation' => 'rejectPaymentSubmission',
            'key' => $actionKey,
            'evidence_scope' => '',
        ];
        $fingerprint = CanonicalJson::sha256([$paymentId, $input]);

        return DB::transaction(function () use ($chapterId, $paymentId, $actor, $input, $scope, $fingerprint): JsonResponse {
            if ($existing = ActionReceipt::where($scope)->sharedLock()->first()) {
                return Stage3Support::replayResponse($existing, $fingerprint);
            }

            /** @var Payment $payment */
            $payment = Payment::where('chapter_id', $chapterId)->whereKey($paymentId)->lockForUpdate()->first()
                ?? throw Stage3Support::notFound();
            $currentFormatted = PaymentResource::format($payment->load('allocations'));

            if ((int) $payment->version !== $input['expected_version']) {
                throw Stage3Support::conflict('version_conflict', 'Payment version is stale.', $currentFormatted);
            }
            if ((int) $payment->material_version !== $input['expected_material_version']) {
                throw Stage3Support::conflict('material_version_conflict', 'Payment material version is stale.', $currentFormatted);
            }
            if ($payment->status !== 'pending_verification') {
                throw Stage3Support::conflict('invalid_transition', 'Only pending_verification payments can be rejected.', $currentFormatted);
            }

            $now = now('UTC');
            $actorSummary = Stage3Support::actorSummary($actor);
            $nextSeq = (int) PaymentHistory::where('payment_id', $payment->id)->lockForUpdate()->max('sequence_no') + 1;

            $payment->status = 'rejected';
            $payment->version = (int) $payment->version + 1;
            $payment->material_version = (int) $payment->material_version + 1;
            $payment->rejected_by = $actorSummary;
            $payment->rejected_at = $now;
            $payment->rejection_reason = $input['reason'];
            $payment->or_reference = null;
            $payment->grants_credit_authority = false;
            $payment->grants_funding_authority = false;
            $payment->grants_release_authority = false;
            $payment->save();

            PaymentHistory::create([
                'id' => (string) Str::uuid(),
                'chapter_id' => $chapterId,
                'payment_id' => $payment->id,
                'sequence_no' => $nextSeq,
                'version' => (int) $payment->version,
                'material_version' => (int) $payment->material_version,
                'action' => 'rejected',
                'from_status' => 'pending_verification',
                'to_status' => 'rejected',
                'actor' => $actorSummary,
                'reason' => $input['reason'],
                'or_reference' => null,
                'occurred_at' => $now,
            ]);

            $payload = ['data' => PaymentResource::format($payment->refresh()->load('allocations'))];
            ActionReceipt::record($scope, $fingerprint, 200, $payload);
            $this->outbox->recordIntent(
                'stage3.payment.changed.v1',
                $chapterId,
                $payment->id,
                (int) $payment->version,
                (int) $payment->material_version
            );

            return response()->json($payload, 200, ['X-Action-Replayed' => 'false']);
        });
    }

    /** @return array<string, mixed> */
    private function bindSubmissionEvidence(
        string $chapterId,
        string $actorId,
        string $soId,
        string $paymentId,
        string $evidenceId,
        string $versionId,
        string $sha256,
        CarbonImmutable $buyerPaidAt,
        CarbonImmutable $matchedAt,
    ): array {
        $record = EvidenceRecord::where('chapter_id', $chapterId)->whereKey($evidenceId)->sharedLock()->first();
        if (! $record) {
            throw Stage3Support::conflict('evidence_missing', 'Payment submission proof was not found.');
        }
        $blobs = $record->exactVersion($versionId);
        $attachment = $blobs->first();
        if (! $attachment) {
            throw Stage3Support::conflict('evidence_mismatch', 'Payment submission proof version does not match.');
        }

        $verified = $this->checkEvidenceBinding->verifyCurrentBytes(
            $chapterId,
            [
                'evidence_id' => $evidenceId,
                'version_id' => $versionId,
                'attachments' => $blobs->map(fn ($b) => [
                    'attachment_id' => $b->id,
                    'sha256' => $b->sha256_hash,
                ])->values()->all(),
            ],
            'payment_submission_proof',
            fn (EvidenceRecord $rec) => in_array($rec->record_id, [$soId, $paymentId], true),
        );

        if (! $blobs->contains('sha256_hash', $sha256)) {
            throw Stage3Support::conflict('evidence_mismatch', 'Supplied evidence SHA-256 does not match the current attachment.');
        }

        $targetRecordId = $record->record_id;

        return [
            'acknowledgment_id' => (string) Str::uuid(),
            'matched_by' => $actorId,
            'matched_at' => Stage3Support::instant($matchedAt),
            'recipient_id' => null,
            'acknowledged_at' => Stage3Support::instant($buyerPaidAt),
            'snapshot' => [
                'target' => ['purpose' => 'payment_submission_proof', 'record_id' => $targetRecordId],
                'material_version' => 1,
                'sha256' => CanonicalJson::sha256([
                    'so_id' => $soId,
                    'payment_id' => $paymentId,
                    'evidence_sha256' => $sha256,
                ]),
            ],
            'bytes' => $verified,
        ];
    }
}
