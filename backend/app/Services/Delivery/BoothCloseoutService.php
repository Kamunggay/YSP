<?php

declare(strict_types=1);

namespace App\Services\Delivery;

use App\Exceptions\ContractException;
use App\Http\Requests\OpeningDraftInput;
use App\Http\Requests\RepfInput;
use App\Models\ActionReceipt;
use App\Models\Booth;
use App\Models\BoothCheckout;
use App\Models\BoothCloseoutReview;
use App\Models\BoothFloatMovement;
use App\Models\BoothRemittance;
use App\Models\BoothSale;
use App\Models\EvidenceRecord;
use App\Models\InternalRf;
use App\Models\InternalRfVersion;
use App\Services\Authority\ChapterAuthority;
use App\Services\Evidence\Participants\CheckEvidenceBindingParticipant;
use App\Services\Inventory\InternalRfService;
use App\Services\Notifications\DomainNotificationOutboxService;
use App\Services\Sales\BoothReconciliationReadService;
use App\Services\Shared\BcMath;
use App\Services\Shared\CanonicalJson;
use App\Services\Shared\SnapshotPage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

final class BoothCloseoutService
{
    public function __construct(
        private readonly CheckEvidenceBindingParticipant $evidence,
        private readonly BoothReconciliationReadService $reconciliationRead,
        private readonly InternalRfService $rfService,
        private readonly DomainNotificationOutboxService $outbox,
    ) {}

    public function listRemittances(Request $request, string $chapterId, string $boothId): JsonResponse
    {
        $authority = $request->attributes->get(ChapterAuthority::class);
        $boothUuid = OpeningDraftInput::requireUuid($boothId, 'booth identifier');
        $selectors = RepfInput::selectors($request, ['limit', 'cursor']);
        $limit = BoothSupport::parseLimit($selectors['limit'] ?? null);

        return DB::transaction(function () use ($request, $authority, $chapterId, $boothUuid, $selectors, $limit): JsonResponse {
            $booth = BoothSupport::findBooth($chapterId, $boothUuid);
            if (! $authority->canReadBooth($booth, 'booth_remittances.read')) {
                throw new ContractException(404, 'resource_not_found', 'Booth not found.');
            }

            $rows = BoothRemittance::where('chapter_id', $chapterId)
                ->where('booth_id', $booth->id)
                ->orderBy('verified_at')
                ->orderBy('id')
                ->sharedLock()
                ->get();

            $items = $rows->map(fn (BoothRemittance $r): array => $this->serializeRemittance($r))->all();
            $projection = $this->reconciliationRead->projectBooth($booth, lock: true);

            $pageResp = SnapshotPage::response(
                $request,
                $chapterId,
                'booth_remittances.list',
                ['booth_id' => $booth->id],
                $limit,
                $selectors['cursor'] ?? null,
                $items,
                max(1, (int) $booth->version),
            );
            $payload = $pageResp->getData(true);
            $payload['reconciliation'] = $projection['cash_reconciliation'];

            return response()
                ->json($payload, 200)
                ->header('Cache-Control', 'no-store');
        });
    }

    public function recordRemittance(Request $request, string $chapterId, string $boothId): JsonResponse
    {
        $actionKey = BoothSupport::requireActionKey($request);
        $actor = $request->user();
        $boothUuid = OpeningDraftInput::requireUuid($boothId, 'booth identifier');
        $raw = $request->all();
        BoothSupport::rejectUnexpectedFields($raw, ['expected_booth_version', 'channel', 'amount_php', 'transfer_reference', 'verified_at', 'evidence']);

        $expectedBoothVersion = $raw['expected_booth_version'] ?? null;
        if (! is_int($expectedBoothVersion) || $expectedBoothVersion < 1) {
            throw BoothSupport::validationError('/expected_booth_version', 'invalid_type', 'expected_booth_version must be a positive integer.');
        }
        $channel = $raw['channel'] ?? null;
        if (! in_array($channel, ['cash', 'gcash'], true)) {
            throw BoothSupport::validationError('/channel', 'invalid_format', 'channel must be cash or gcash.');
        }
        $amountPhp = $this->requirePhpAmount($raw['amount_php'] ?? null, '/amount_php', requirePositive: true);
        $refRaw = $raw['transfer_reference'] ?? null;
        if (! is_string($refRaw) || trim($refRaw) === '' || mb_strlen($refRaw) > 500) {
            throw BoothSupport::validationError('/transfer_reference', 'required', 'transfer_reference must be a non-empty string up to 500 chars.');
        }
        $transferRef = trim($refRaw);
        $normalizedRefSha = hash('sha256', strtoupper((string) preg_replace('/\s+/', ' ', $transferRef)));
        $verifiedAt = BoothSupport::parseUtcInstant($raw['verified_at'] ?? null, '/verified_at');
        $evidenceBytes = BoothSupport::validateEvidenceBytes($raw['evidence'] ?? null, '/evidence');

        $fingerprint = CanonicalJson::sha256(['op' => 'recordBoothRemittance', 'booth_id' => $boothUuid, 'body' => $raw]);
        $scope = BoothSupport::actionScope($chapterId, $actor->id, 'recordBoothRemittance', $actionKey);
        if ($existing = ActionReceipt::where($scope)->first()) {
            return BoothSupport::replay($existing, $fingerprint);
        }

        return DB::transaction(function () use ($scope, $fingerprint, $chapterId, $boothUuid, $actor, $expectedBoothVersion, $channel, $amountPhp, $transferRef, $normalizedRefSha, $verifiedAt, $evidenceBytes): JsonResponse {
            $authority = ChapterAuthority::forChapter($actor, $chapterId);
            if (! $authority->allows('booth_remittances.manage') && ! $authority->allows('booth_remittances.independent_verify')) {
                throw new ContractException(403, 'duty_denied', 'Current authority does not permit recording booth remittances.');
            }
            $authority->lockPoliciesFor(['booth_remittances.manage', 'booth_remittances.independent_verify']);

            $booth = BoothSupport::findBooth($chapterId, $boothUuid, forUpdate: true);
            if ($existing = ActionReceipt::where($scope)->sharedLock()->first()) {
                return BoothSupport::replay($existing, $fingerprint);
            }

            if (in_array($actor->id, BoothSupport::historicalBoothActorIds($booth), true)) {
                throw new ContractException(403, 'independence_required', 'Current or former booth custodians and cashiers cannot verify sales remittances.');
            }

            if ((int) $booth->version !== $expectedBoothVersion) {
                throw BoothSupport::conflict('version_conflict', 'Booth version mismatch.', BoothSupport::serializeBooth($booth));
            }
            if (! in_array($booth->status, ['checked_out', 'trading', 'closing_in_progress'], true)) {
                throw BoothSupport::conflict('invalid_transition', 'Booth status does not permit recording remittances.', BoothSupport::serializeBooth($booth));
            }

            BoothSupport::requireBoothPolicy($chapterId);

            if (BoothRemittance::where('chapter_id', $chapterId)
                ->where('booth_id', $booth->id)
                ->where('channel', $channel)
                ->where('transfer_reference_sha256', $normalizedRefSha)
                ->lockForUpdate()
                ->exists()) {
                throw BoothSupport::conflict('duplicate_payment_reference', 'Transfer reference already verified for this booth and channel.');
            }

            $remittanceId = (string) Str::uuid();
            try {
                $this->evidence->verifyCurrentBytes(
                    $chapterId,
                    $evidenceBytes,
                    'booth_remittance_proof',
                    fn (EvidenceRecord $r): bool => $r->record_id === $booth->id,
                );
            } catch (ContractException $e) {
                if ($e->statusCode === 409) {
                    throw BoothSupport::conflict($e->errorCode, $e->getMessage(), BoothSupport::serializeBooth($booth));
                }
                throw $e;
            }

            if (BoothRemittance::where('evidence_version_id', $evidenceBytes['version_id'])->lockForUpdate()->exists()) {
                throw BoothSupport::conflict('evidence_mismatch', 'Evidence version already used for another remittance.', BoothSupport::serializeBooth($booth));
            }

            // Acquire shared locks on cash/float/sale/remittance/refund rows before reconciling limits.
            BoothFloatMovement::where('chapter_id', $chapterId)->where('booth_id', $booth->id)->orderBy('id')->sharedLock()->get();
            BoothSale::where('chapter_id', $chapterId)->where('booth_id', $booth->id)->orderBy('id')->sharedLock()->get();
            BoothRemittance::where('chapter_id', $chapterId)->where('booth_id', $booth->id)->orderBy('id')->sharedLock()->get();
            if (Schema::hasTable('financial_resolutions')) {
                DB::table('financial_resolutions')->where('chapter_id', $chapterId)->where('booth_id', $booth->id)->orderBy('id')->lock('for share')->get();
            }

            $recon = $this->reconciliationRead->projectBooth($booth, lock: true)['cash_reconciliation'];
            if ($channel === 'cash') {
                if (BcMath::comp($amountPhp, $recon['sales_cash_still_due_php'], 2) > 0) {
                    throw BoothSupport::conflict('booth_payment_unverified', 'Cash remittance exceeds remaining sales_cash_still_due_php.', BoothSupport::serializeBooth($booth));
                }
            } else {
                $gcashRemaining = BcMath::sub($recon['gcash_expected_total_php'], $recon['gcash_verified_total_php'], 2);
                if (BcMath::comp($amountPhp, $gcashRemaining, 2) > 0) {
                    throw BoothSupport::conflict('booth_payment_unverified', 'GCash verification exceeds expected unverified official-account GCash sales.', BoothSupport::serializeBooth($booth));
                }
            }

            $now = now('UTC');
            $material = [
                'chapter_id' => $chapterId,
                'booth_id' => $booth->id,
                'remittance_id' => $remittanceId,
                'channel' => $channel,
                'amount_php' => $amountPhp,
                'transfer_reference' => $transferRef,
                'verified_at' => BoothSupport::formatUtc($verifiedAt),
            ];
            $snapshot = [
                'target' => ['purpose' => 'booth_remittance_proof', 'record_id' => $booth->id],
                'material_version' => 1,
                'sha256' => CanonicalJson::sha256($material),
            ];
            $binding = $this->evidence->recordMatch(
                $chapterId,
                $actor->id,
                $snapshot,
                $evidenceBytes,
                null,
                $actor->id,
                BoothSupport::formatUtc($now),
                BoothSupport::serializeBooth($booth),
            );

            $remittance = BoothRemittance::create([
                'id' => $remittanceId,
                'chapter_id' => $chapterId,
                'booth_id' => $booth->id,
                'version' => 1,
                'material_version' => 1,
                'status' => 'verified',
                'channel' => $channel,
                'amount_php' => $amountPhp,
                'transfer_reference' => $transferRef,
                'transfer_reference_sha256' => $normalizedRefSha,
                'verified_at' => $verifiedAt,
                'verified_by' => $actor->id,
                'evidence_json' => $evidenceBytes,
                'snapshot_json' => $snapshot,
                'evidence_confirmation_id' => $binding->id,
                'evidence_version_id' => $evidenceBytes['version_id'],
            ]);

            $booth->version += 1;
            $booth->save();
            BoothSupport::recordBoothHistory($booth, $actor->id, $now, "remittance_verified:{$channel}:{$amountPhp}");

            $serialized = $this->serializeRemittance($remittance);
            BoothSupport::storeReceipt($scope, $fingerprint, 'booth_remittance', $remittance->id, 1, 1, $serialized, 201, $now, (string) Str::uuid());
            $this->outbox->recordIntent('stage4.booth.changed.v1', $chapterId, $booth->id, (int) $booth->version, (int) $booth->material_version, committedAt: $now);

            return BoothSupport::createdOrOk($serialized, 201);
        });
    }

    public function recordCloseoutReview(Request $request, string $chapterId, string $boothId): JsonResponse
    {
        $actionKey = BoothSupport::requireActionKey($request);
        $actor = $request->user();
        $boothUuid = OpeningDraftInput::requireUuid($boothId, 'booth identifier');
        $raw = $request->all();
        BoothSupport::rejectUnexpectedFields($raw, ['expected_booth_version', 'actual_counted_cash_php']);

        $expectedBoothVersion = $raw['expected_booth_version'] ?? null;
        if (! is_int($expectedBoothVersion) || $expectedBoothVersion < 1) {
            throw BoothSupport::validationError('/expected_booth_version', 'invalid_type', 'expected_booth_version must be a positive integer.');
        }
        $actualCountedCashPhp = $this->requirePhpAmount($raw['actual_counted_cash_php'] ?? null, '/actual_counted_cash_php', requirePositive: false);

        $fingerprint = CanonicalJson::sha256(['op' => 'recordBoothCloseoutReview', 'booth_id' => $boothUuid, 'body' => $raw]);
        $scope = BoothSupport::actionScope($chapterId, $actor->id, 'recordBoothCloseoutReview', $actionKey);
        if ($existing = ActionReceipt::where($scope)->first()) {
            return BoothSupport::replay($existing, $fingerprint);
        }

        return DB::transaction(function () use ($scope, $fingerprint, $chapterId, $boothUuid, $actor, $expectedBoothVersion, $actualCountedCashPhp): JsonResponse {
            $authority = ChapterAuthority::forChapter($actor, $chapterId);
            $authority->requireAction('booth_remittances.review');
            $authority->lockPoliciesFor(['booth_remittances.review']);

            $booth = BoothSupport::findBooth($chapterId, $boothUuid, forUpdate: true);
            if ($existing = ActionReceipt::where($scope)->sharedLock()->first()) {
                return BoothSupport::replay($existing, $fingerprint);
            }

            if (in_array($actor->id, BoothSupport::historicalBoothActorIds($booth), true)) {
                throw new ContractException(403, 'independence_required', 'Current or former booth custodians and cashiers cannot sign independent close-out review.');
            }
            if ((int) $booth->version !== $expectedBoothVersion) {
                throw BoothSupport::conflict('version_conflict', 'Booth version mismatch.', BoothSupport::serializeBooth($booth));
            }
            if (! in_array($booth->status, ['checked_out', 'trading', 'closing_in_progress'], true)) {
                throw BoothSupport::conflict('invalid_transition', 'Booth status does not permit close-out review.', BoothSupport::serializeBooth($booth));
            }

            $summary = $this->reconciliationRead->projectBooth($booth, lock: true)['cash_reconciliation'];
            $summary['actual_counted_cash_php'] = $actualCountedCashPhp;
            $summary['cash_difference_php'] = BcMath::format(BcMath::sub($actualCountedCashPhp, $summary['expected_cash_due_php'], 2), 2);

            $now = now('UTC');
            $nextVer = (int) BoothCloseoutReview::where('chapter_id', $chapterId)->where('booth_id', $booth->id)->lockForUpdate()->max('version') + 1;

            $review = BoothCloseoutReview::create([
                'id' => (string) Str::uuid(),
                'chapter_id' => $chapterId,
                'booth_id' => $booth->id,
                'version' => $nextVer,
                'material_version' => null,
                'reviewed_by' => $actor->id,
                'reviewed_at' => $now,
                'reviewed_booth_version' => (int) $booth->version,
                'actual_counted_cash_php' => $actualCountedCashPhp,
                'reconciliation_json' => $summary,
            ]);

            $serialized = [
                'id' => $review->id,
                'booth_id' => $review->booth_id,
                'version' => (int) $review->version,
                'material_version' => null,
                'reviewed_by' => $review->reviewed_by,
                'reviewed_at' => BoothSupport::formatUtc($review->reviewed_at),
                'reviewed_booth_version' => (int) $review->reviewed_booth_version,
                'reconciliation' => $review->reconciliation_json,
            ];

            BoothSupport::storeReceipt($scope, $fingerprint, 'booth_closeout_review', $review->id, (int) $review->version, null, $serialized, 201, $now, (string) Str::uuid());
            $this->outbox->recordIntent('stage4.booth.changed.v1', $chapterId, $booth->id, (int) $booth->version, (int) $booth->material_version, committedAt: $now);

            return BoothSupport::createdOrOk($serialized, 201);
        });
    }

    public function close(Request $request, string $chapterId, string $boothId): JsonResponse
    {
        $actionKey = BoothSupport::requireActionKey($request);
        $actor = $request->user();
        $boothUuid = OpeningDraftInput::requireUuid($boothId, 'booth identifier');
        $raw = $request->all();
        BoothSupport::rejectUnexpectedFields($raw, ['expected_version']);
        $expectedVersion = $raw['expected_version'] ?? null;
        if (! is_int($expectedVersion) || $expectedVersion < 1) {
            throw BoothSupport::validationError('/expected_version', 'invalid_type', 'expected_version must be a positive integer.');
        }

        $fingerprint = CanonicalJson::sha256(['op' => 'closeBooth', 'booth_id' => $boothUuid, 'expected_version' => $expectedVersion]);
        $scope = BoothSupport::actionScope($chapterId, $actor->id, 'closeBooth', $actionKey);
        if ($existing = ActionReceipt::where($scope)->first()) {
            return BoothSupport::replay($existing, $fingerprint);
        }

        return DB::transaction(function () use ($scope, $fingerprint, $chapterId, $boothUuid, $actor, $expectedVersion): JsonResponse {
            $authority = ChapterAuthority::forChapter($actor, $chapterId);
            $authority->requireAction('booths.close');
            $authority->lockPoliciesFor(['booths.close']);

            $booth = BoothSupport::findBooth($chapterId, $boothUuid, forUpdate: true);
            if ($existing = ActionReceipt::where($scope)->sharedLock()->first()) {
                return BoothSupport::replay($existing, $fingerprint);
            }

            BoothSupport::requireBoothPolicy($chapterId);

            if ((int) $booth->version !== $expectedVersion) {
                throw BoothSupport::conflict('version_conflict', 'Booth version mismatch.', BoothSupport::serializeBooth($booth));
            }
            if ($booth->status !== 'closing_in_progress') {
                throw BoothSupport::conflict('invalid_transition', 'Booth must be in closing_in_progress status to close.', BoothSupport::serializeBooth($booth));
            }

            // Evaluate all 9 BoothClosureBlocker rules under lock (using deterministic Booth -> Adj order).
            $projection = $this->reconciliationRead->projectBooth($booth, lock: true);
            $blockers = $projection['closure_blockers'] ?? [];
            if ($blockers !== []) {
                throw new ContractException(409, 'booth_closure_blocked', 'Booth has unresolved closure blockers.', [
                    'failed_intent_committed' => false,
                    'current' => BoothSupport::serializeBooth($booth),
                    'setup_blockers' => [],
                    'closure_blockers' => array_values($blockers),
                ]);
            }

            $now = now('UTC');

            // Apply RF-08 closure to linked booth_checkout InternalRf(s) while preserving all links.
            $rfIds = array_values(array_unique(array_merge(
                BoothCheckout::where('chapter_id', $chapterId)->where('booth_id', $booth->id)->where('status', 'posted')->pluck('rf_id')->all(),
                InternalRf::where('chapter_id', $chapterId)->where('booth_id', $booth->id)->where('purpose', 'booth_checkout')->pluck('id')->all(),
            )));
            sort($rfIds);
            foreach ($rfIds as $rfId) {
                $rf = InternalRf::where('chapter_id', $chapterId)->whereKey($rfId)->with('lines')->lockForUpdate()->first();
                if (! $rf || $rf->status === 'canceled') {
                    continue;
                }
                if ($rf->closed_at === null) {
                    $totalCanceled = '0';
                    foreach ($rf->lines as $rfLine) {
                        $rem = BcMath::sub(
                            BcMath::sub((string) $rfLine->approved_quantity, (string) $rfLine->issued_quantity),
                            (string) $rfLine->canceled_quantity,
                        );
                        if (BcMath::isPositive($rem)) {
                            $rfLine->canceled_quantity = BcMath::add((string) $rfLine->canceled_quantity, $rem);
                            $rfLine->reserved_quantity = '0';
                            $rfLine->blocked_reserved_quantity = '0';
                            $rfLine->save();
                        }
                        $totalCanceled = BcMath::add($totalCanceled, (string) $rfLine->canceled_quantity);
                    }
                    $rf->fulfillment_status = BcMath::isPositive($totalCanceled) ? 'closed_canceled' : 'fulfilled';
                    $rf->closed_at = $now;
                    $rf->version += 1;
                    $rf->progress_version += 1;
                    $rf->save();

                    $freshRf = $rf->fresh('lines');
                    InternalRfVersion::create([
                        'id' => (string) Str::uuid(),
                        'rf_id' => $freshRf->id,
                        'chapter_id' => $chapterId,
                        'version' => (int) $freshRf->version,
                        'material_version' => (int) $freshRf->material_version,
                        'progress_version' => (int) $freshRf->progress_version,
                        'event_type' => 'booth_closed',
                        'actor_user_id' => $actor->id,
                        'reason' => "Booth {$booth->reference} closed.",
                        'snapshot_json' => $this->rfService->formatRf($freshRf),
                        'created_at' => $now,
                    ]);
                    $this->outbox->recordIntent('stage1.internal-rf.changed.v1', $chapterId, $freshRf->id, (int) $freshRf->version, (int) $freshRf->material_version, committedAt: $now);
                }
            }

            $booth->status = 'closed';
            $booth->closed_at = $now;
            $booth->version += 1;
            $booth->save();
            BoothSupport::recordBoothHistory($booth, $actor->id, $now, 'Booth closed cleanly.');

            $serialized = BoothSupport::serializeBooth($booth);
            BoothSupport::storeReceipt($scope, $fingerprint, 'booth', $booth->id, (int) $booth->version, (int) $booth->material_version, $serialized, 200, $now, (string) Str::uuid());
            $this->outbox->recordIntent('stage4.booth.changed.v1', $chapterId, $booth->id, (int) $booth->version, (int) $booth->material_version, committedAt: $now);

            return BoothSupport::createdOrOk($serialized, 200);
        });
    }

    /** @return array<string, mixed> */
    private function serializeRemittance(BoothRemittance $rem): array
    {
        return [
            'id' => $rem->id,
            'booth_id' => $rem->booth_id,
            'version' => (int) $rem->version,
            'material_version' => (int) $rem->material_version,
            'channel' => $rem->channel,
            'amount_php' => BcMath::format((string) $rem->amount_php, 2),
            'transfer_reference' => $rem->transfer_reference,
            'verified_at' => BoothSupport::formatUtc($rem->verified_at),
            'evidence' => $rem->evidence_json,
            'verified_by' => $rem->verified_by,
            'snapshot' => $rem->snapshot_json,
            'evidence_confirmation_id' => $rem->evidence_confirmation_id,
        ];
    }

    private function requirePhpAmount(mixed $raw, string $pointer, bool $requirePositive): string
    {
        if (! is_string($raw) || preg_match('/\A(?:0|[1-9][0-9]*)\.[0-9]{2}\z/', $raw) !== 1) {
            throw BoothSupport::validationError($pointer, 'invalid_format', "{$pointer} must be a non-negative two-decimal PHP amount.");
        }
        if ($requirePositive && BcMath::comp($raw, '0.00', 2) <= 0) {
            throw BoothSupport::validationError($pointer, 'invalid_format', "{$pointer} must be greater than 0.00.");
        }

        return $raw;
    }
}
