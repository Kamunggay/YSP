<?php

namespace App\Services\Stage4;

use App\Exceptions\ContractException;
use App\Http\Resources\SupplierFollowupResource;
use App\Models\ActionReceipt;
use App\Models\Adj;
use App\Models\FinancialResolutionObligation;
use App\Models\InventoryLot;
use App\Models\PurchaseOrder;
use App\Models\Repf;
use App\Models\SalesOrder;
use App\Models\SupplierFollowup;
use App\Models\SupplierFollowupHistory;
use App\Services\Delivery\BoothSupport;
use App\Services\Notifications\DomainNotificationOutboxService;
use App\Services\Shared\BcMath;
use App\Services\Shared\CanonicalJson;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class SupplierFollowupWorkflow
{
    public const ACTIONS = [
        'createSupplierFollowup' => 'supplier_followups.manage',
        'recordSupplierFollowupContact' => 'supplier_followups.manage',
        'resolveSupplierFollowup' => 'supplier_followups.resolve',
    ];

    private const OPEN_REPF = ['draft', 'pending_budget_review', 'held', 'returned_for_revision', 'approved', 'partially_ordered'];

    private const OPEN_PO = ['draft', 'pending_approval', 'returned_for_revision', 'issued', 'partially_received'];

    public function __construct(private readonly DomainNotificationOutboxService $outbox) {}

    public function mutate(Request $request, string $chapter, string $key, array $input, ?string $id = null): JsonResponse
    {
        $operation = $id === null ? 'createSupplierFollowup' : 'recordSupplierFollowupContact';
        $actor = $request->user()->id;
        $scope = BoothSupport::actionScope($chapter, $actor, $operation, $key);
        $fingerprint = CanonicalJson::sha256([$id, $input]);

        try {
            return DB::transaction(function () use ($request, $chapter, $input, $id, $actor, $operation, $scope, $fingerprint): JsonResponse {
                $adj = $obligation = $repf = $po = $lot = null;
                if ($id !== null) {
                    $followup = SupplierFollowup::where('chapter_id', $chapter)->whereKey($id)->lockForUpdate()->first();
                    $this->requireVisible($followup);
                } else {
                    $adj = $this->lockAdj($chapter, $input['adj_id']);
                    $obligation = $this->lockObligation($chapter, $input['obligation_id']);
                    $repf = $this->lockRepf($chapter, $input['repf_id']);
                    $po = $this->lockPo($chapter, $input['po_id']);
                    $lot = $this->lockLot($chapter, $input['quarantine_lot_id']);
                }

                if ($receipt = ActionReceipt::where($scope)->sharedLock()->first()) {
                    return BoothSupport::replay($receipt, $fingerprint);
                }

                $now = now('UTC');
                if ($id === null) {
                    $this->validateSources($adj, $obligation, $repf, $po, $lot);
                    $identity = Arr::only($input, $adj !== null
                        ? ['kind', 'adj_id', 'quarantine_lot_id']
                        : ['kind', 'obligation_id', 'repf_id', 'po_id']);
                    if (SupplierFollowup::where('chapter_id', $chapter)->where($identity)->where('status', '!=', 'resolved')->sharedLock()->exists()) {
                        throw BoothSupport::conflict('supplier_followup_pending', 'An active follow-up already covers this source.');
                    }

                    $followup = SupplierFollowup::create($input + [
                        'chapter_id' => $chapter, 'prepared_by' => $actor, 'status' => 'open',
                        'created_at' => $now, 'updated_at' => $now,
                    ]);
                    if ($adj !== null && ! ($adj->followups_json['supplier_pending'] ?? false)) {
                        $adj->followups_json = array_replace($adj->followups_json, ['supplier_pending' => true]);
                        $adj->version++;
                        $adj->save();
                        $this->outbox->recordIntent('stage4.adj.changed.v1', $chapter, $adj->id, (int) $adj->version, (int) $adj->material_version, committedAt: $now);
                    }
                } else {
                    if ($followup->version !== $input['expected_version']) {
                        throw BoothSupport::conflict('version_conflict', 'Supplier follow-up version has changed.');
                    }
                    if ($followup->status === 'resolved') {
                        throw BoothSupport::conflict('invalid_transition', 'A resolved follow-up cannot record contact.');
                    }
                    $followup->update([
                        'status' => $input['status'], 'last_contact' => $input['notes'],
                        'version' => $followup->version + 1, 'updated_at' => $now,
                    ]);
                }

                $snapshot = (new SupplierFollowupResource($followup))->resolve($request);
                $status = $id === null ? 201 : 200;
                SupplierFollowupHistory::create([
                    'id' => (string) Str::uuid(), 'chapter_id' => $chapter, 'followup_id' => $followup->id,
                    'version' => $followup->version, 'actor_user_id' => $actor, 'action' => $operation,
                    'status' => $followup->status, 'reason' => $input['reason'] ?? null,
                    'snapshot_json' => $snapshot,
                    'recorded_at' => $now,
                ]);
                BoothSupport::storeReceipt($scope, $fingerprint, 'supplier_followup', $followup->id, $followup->version,
                    $followup->material_version, $snapshot, $status, $now, (string) Str::uuid());
                $this->outbox->recordIntent('stage4.supplier-followup.changed.v1', $chapter, $followup->id,
                    $followup->version, $followup->material_version, committedAt: $now);

                return BoothSupport::createdOrOk($snapshot, $status);
            }, 3);
        } catch (UniqueConstraintViolationException $exception) {
            $receipt = ActionReceipt::where($scope)->sharedLock()->first();
            if ($receipt === null) {
                throw $exception;
            }

            return BoothSupport::replay($receipt, $fingerprint);
        }
    }

    private function lockObligation(string $chapter, ?string $id): ?FinancialResolutionObligation
    {
        if ($id === null) {
            return null;
        }

        $query = FinancialResolutionObligation::where('chapter_id', $chapter)->whereKey($id);
        $soId = (clone $query)->value('so_id');
        $this->requireVisible($soId);
        $this->requireVisible(SalesOrder::where('chapter_id', $chapter)->whereKey($soId)->lockForUpdate()->first());
        $obligation = $query->lockForUpdate()->first();
        $this->requireVisible($obligation);

        return $obligation;
    }

    private function lockAdj(string $chapter, ?string $id): ?Adj
    {
        if ($id === null) {
            return null;
        }
        $adj = Adj::where('chapter_id', $chapter)->whereKey($id)->lockForUpdate()->first();
        $this->requireVisible($adj);

        return $adj;
    }

    private function lockRepf(string $chapter, ?string $id): ?Repf
    {
        if ($id === null) {
            return null;
        }
        $repf = Repf::where('chapter_id', $chapter)->whereKey($id)->lockForUpdate()->first();
        $this->requireVisible($repf);

        return $repf;
    }

    private function lockPo(string $chapter, ?string $id): ?PurchaseOrder
    {
        if ($id === null) {
            return null;
        }
        $po = PurchaseOrder::where('chapter_id', $chapter)->whereKey($id)->lockForUpdate()->first();
        $this->requireVisible($po);

        return $po;
    }

    private function lockLot(string $chapter, ?string $id): ?InventoryLot
    {
        if ($id === null) {
            return null;
        }
        $lot = InventoryLot::where('chapter_id', $chapter)->whereKey($id)->lockForUpdate()->first();
        $this->requireVisible($lot);

        return $lot;
    }

    private function validateSources(?Adj $adj, ?FinancialResolutionObligation $obligation, ?Repf $repf, ?PurchaseOrder $po, ?InventoryLot $lot): void
    {
        if ($repf !== null && $po !== null && $po->repf_id !== $repf->id) {
            throw BoothSupport::conflict('target_locked', 'The purchase order does not belong to the linked RepF.');
        }
        if ($adj !== null) {
            if ($adj->status !== 'posted_pending_followup' || $adj->posted_at === null
                || $lot?->condition !== 'QUARANTINE' || $lot->source_id !== $adj->id
                || ! str_starts_with((string) $lot->source_type, 'ADJ') || ! BcMath::isPositive($lot->quantity_on_hand)) {
                throw BoothSupport::conflict('target_locked', 'The ADJ does not have the linked open quarantine lot.');
            }

            return;
        }

        if ($obligation?->kind !== 'funded_so_cancellation' || $obligation->status !== 'pending_stage4_resolution'
            || ($repf !== null && $repf->id !== $obligation->repf_id)
            || ($po !== null && $po->id !== $obligation->po_id)
            || (! in_array($repf?->status, self::OPEN_REPF, true) && ! in_array($po?->status, self::OPEN_PO, true))) {
            throw BoothSupport::conflict('target_locked', 'The obligation does not have the linked open procurement commitment.');
        }
    }

    private function requireVisible(mixed $record): void
    {
        if ($record === null) {
            throw new ContractException(404, 'resource_not_found', 'Resource not found.');
        }
    }
}
