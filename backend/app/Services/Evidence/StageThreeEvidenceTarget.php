<?php

declare(strict_types=1);

namespace App\Services\Evidence;

use App\Models\EvidenceBlob;
use App\Models\EvidenceRecord;
use App\Models\Payment;
use App\Models\PaymentHistory;
use App\Models\User;
use App\Services\Authority\ChapterAuthority;
use App\Services\Notifications\DomainNotificationOutboxService;
use App\Services\Stage3\Stage3Support;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Authorizes Stage 3 paper/canvas evidence targets and synchronizes
 * payment proof re-uploads without creating duplicate payment rows.
 */
final class StageThreeEvidenceTarget
{
    public const PURPOSES = [
        'payment_submission_proof',
        'payment_verification_proof',
        'customer_dr_acknowledgment',
    ];

    public static function supports(string $purpose): bool
    {
        return in_array($purpose, self::PURPOSES, true);
    }

    public static function authorize(
        ChapterAuthority $authority,
        string $purpose,
        string $recordId,
        bool $editing,
        ?EvidenceRecord $evidence,
    ): ?bool {
        $chapter = $authority->chapter->id;

        if ($purpose === 'payment_submission_proof') {
            $action = $editing ? 'payments.submit' : 'payments.read';
            if (! $authority->allows($action)) {
                return null;
            }
            $payment = Payment::where('chapter_id', $chapter)
                ->where(fn ($q) => $q->where('id', $recordId)->orWhere('submission_evidence_binding->bytes->evidence_id', $evidence?->id ?? ''))
                ->sharedLock()
                ->first();
            if ($payment !== null) {
                return $payment->status === 'pending_verification';
            }
            $so = DB::table('sales_orders')->where('chapter_id', $chapter)->where('id', $recordId)->sharedLock()->first();

            return $so !== null ? ! in_array(strtolower((string) $so->status), ['canceled', 'closed', 'draft'], true) : null;
        }

        if ($purpose === 'payment_verification_proof') {
            $action = $editing ? 'payments.verify' : 'payments.read';
            if (! $authority->allows($action)) {
                return null;
            }
            $payment = Payment::where('chapter_id', $chapter)->whereKey($recordId)->sharedLock()->first();

            return $payment !== null ? $payment->status === 'pending_verification' : null;
        }

        if ($purpose === 'customer_dr_acknowledgment') {
            $action = $editing ? 'customer_releases.acknowledge' : 'customer_releases.read';
            if (! $authority->allows($action)) {
                return null;
            }
            $release = DB::table('customer_releases')->where('chapter_id', $chapter)->where('id', $recordId)->sharedLock()->first();

            return $release !== null ? in_array((string) $release->status, ['prepared', 'acknowledged', 'invalidated'], true) : null;
        }

        return null;
    }

    /**
     * Append immutable evidence_reuploaded history when a pending payment's proof is replaced via /evidence.
     *
     * @param  EloquentCollection<int, EvidenceBlob>  $blobs
     */
    public static function onEvidenceReplaced(
        EvidenceRecord $record,
        EloquentCollection $blobs,
        User $actor,
        string $reason,
        DomainNotificationOutboxService $outbox,
    ): void {
        if ($record->purpose !== 'payment_submission_proof') {
            return;
        }

        $payment = Payment::where('chapter_id', $record->chapter_id)
            ->where(fn ($q) => $q->where('id', $record->record_id)
                ->orWhere('submission_evidence_binding->bytes->evidence_id', $record->id))
            ->lockForUpdate()
            ->first();

        if (! $payment || $payment->status !== 'pending_verification') {
            return;
        }

        $firstBlob = $blobs->first();
        if (! $firstBlob) {
            return;
        }

        $binding = $payment->submission_evidence_binding ?? [];
        $binding['bytes'] = [
            'evidence_id' => $record->id,
            'version_id' => $firstBlob->version_id,
            'attachments' => $blobs->map(fn (EvidenceBlob $b) => [
                'attachment_id' => $b->id,
                'sha256' => $b->sha256_hash,
            ])->values()->all(),
        ];
        $binding['matched_by'] = $actor->id;
        $binding['matched_at'] = Stage3Support::instant(now('UTC'));

        $payment->submission_evidence_binding = $binding;
        $payment->save();

        $nextSeq = (int) PaymentHistory::where('payment_id', $payment->id)->lockForUpdate()->max('sequence_no') + 1;
        PaymentHistory::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $payment->chapter_id,
            'payment_id' => $payment->id,
            'sequence_no' => $nextSeq,
            'version' => (int) $payment->version,
            'material_version' => (int) $payment->material_version,
            'action' => 'evidence_reuploaded',
            'from_status' => 'pending_verification',
            'to_status' => 'pending_verification',
            'actor' => Stage3Support::actorSummary($actor),
            'reason' => $reason,
            'or_reference' => null,
            'occurred_at' => now('UTC'),
        ]);

        $outbox->recordIntent(
            'stage3.payment.changed.v1',
            $payment->chapter_id,
            $payment->id,
            (int) $payment->version,
            (int) $payment->material_version
        );
    }
}
