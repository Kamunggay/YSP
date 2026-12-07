<?php

namespace App\Services\Stage4;

use App\Exceptions\ContractException;
use App\Http\Resources\SupplierFollowupResource;
use App\Models\ActionReceipt;
use App\Models\Adj;
use App\Models\Booth;
use App\Models\FinancialResolutionObligation;
use App\Models\InventoryLot;
use App\Models\PurchaseOrder;
use App\Models\ReceivingReport;
use App\Models\Repf;
use App\Models\SalesOrder;
use App\Models\SupplierFollowup;
use App\Models\SupplierFollowupHistory;
use App\Services\Authority\ChapterAuthority;
use App\Services\Delivery\AdjSupport;
use App\Services\Delivery\BoothSupport;
use App\Services\Inventory\AdjAndFinanceHistoryReadService;
use App\Services\Notifications\DomainNotificationOutboxService;
use App\Services\Shared\CanonicalJson;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class SupplierFollowupWorkflow
{
    public const CREATE = 'createSupplierFollowup';

    public const ACTIONS = [
        self::CREATE => 'supplier_followups.manage',
        'recordSupplierFollowupContact' => 'supplier_followups.manage',
        'resolveSupplierFollowup' => 'supplier_followups.resolve',
    ];

    public function __construct(
        private readonly DomainNotificationOutboxService $outbox,
        private readonly AdjAndFinanceHistoryReadService $adjHistory,
        private readonly SupplierObligationClosureCoordinator $closure,
        private readonly CheckAndLinkSupplierCommitment $commitment,
    ) {}

    public function mutate(Request $request, string $chapter, string $key, array $input, ?string $id = null, bool $resolve = false): JsonResponse
    {
        $operation = $resolve ? 'resolveSupplierFollowup' : ($id === null ? self::CREATE : 'recordSupplierFollowupContact');
        $actor = $request->user()->id;
        $scope = BoothSupport::actionScope($chapter, $actor, $operation, $key);
        $fingerprint = CanonicalJson::sha256([$id, $input]);
        $source = $resolve ? SupplierFollowup::where('chapter_id', $chapter)->whereKey($id)->first() : null;
        if ($resolve) {
            $this->requireVisible($source);
        }
        $soId = $source?->obligation_id === null ? null
            : FinancialResolutionObligation::where('chapter_id', $chapter)->whereKey($source->obligation_id)->value('so_id');

        try {
            return DB::transaction(function () use ($request, $chapter, $input, $id, $actor, $operation, $scope, $fingerprint, $source, $soId, $resolve): JsonResponse {
                $adj = $obligation = $repf = $po = $lot = null;
                $duplicate = false;
                if ($source !== null) {
                    $so = $this->lockSource(SalesOrder::class, $chapter, $soId);
                    $obligations = $so === null ? collect() : $this->closure->lockObligations($so);
                    $obligation = $obligations->get($source->obligation_id);
                    if ($source->obligation_id !== null) {
                        $this->requireVisible($obligation);
                    }
                    $financial = $so === null ? collect() : $this->closure->lockFinancialResolutions($so, $obligations);
                    $adj = $this->lockSource(Adj::class, $chapter, $source->adj_id);
                    $this->authorizeAdj($request, $adj, $operation);
                    $followups = SupplierFollowup::where('chapter_id', $chapter)
                        ->when($obligation !== null, fn ($query) => $query->whereIn('obligation_id', $obligations->keys()))
                        ->when($adj !== null, fn ($query) => $query->where('adj_id', $adj->id))
                        ->when($obligation === null && $adj === null, fn ($query) => $query->whereKey($id))
                        ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
                    $followup = $followups->get($id);
                    $this->requireVisible($followup);
                } elseif ($id !== null) {
                    $followup = SupplierFollowup::where('chapter_id', $chapter)->whereKey($id)->lockForUpdate()->first();
                    $this->requireVisible($followup);
                } else {
                    $adj = $this->lockSource(Adj::class, $chapter, $input['adj_id']);
                    $obligation = $this->lockObligation($chapter, $input['obligation_id']);
                    $this->authorizeAdj($request, $adj, $operation);

                    $identity = Arr::only($input, $adj !== null
                        ? ['kind', 'adj_id', 'quarantine_lot_id']
                        : ['kind', 'obligation_id', 'repf_id', 'po_id']);
                    $duplicate = SupplierFollowup::where('chapter_id', $chapter)
                        ->where($identity)->where('status', '!=', 'resolved')->sharedLock()->exists();
                    $repfId = $input['repf_id'] ?? PurchaseOrder::where('chapter_id', $chapter)->whereKey($input['po_id'])->value('repf_id');
                    $repf = $this->lockSource(Repf::class, $chapter, $repfId);
                    $po = $this->lockSource(PurchaseOrder::class, $chapter, $input['po_id']);
                    $lot = $this->lockSource(InventoryLot::class, $chapter, $input['quarantine_lot_id']);
                }

                if ($receipt = ActionReceipt::where($scope)->sharedLock()->first()) {
                    return BoothSupport::replay($receipt, $fingerprint);
                }

                $now = now('UTC');
                if ($id === null) {
                    $this->commitment->validateSources($adj, $obligation, $input['repf_id'] === null ? null : $repf, $po, $lot);
                    if ($duplicate) {
                        throw BoothSupport::conflict('supplier_followup_pending', 'An active follow-up already covers this source.');
                    }

                    $followup = SupplierFollowup::create($input + [
                        'chapter_id' => $chapter, 'prepared_by' => $actor, 'status' => 'open',
                        'created_at' => $now, 'updated_at' => $now,
                    ]);
                    if ($adj !== null) {
                        $this->updateAdj($adj, true, self::CREATE, $actor, $now, $input['reason']);
                    }
                } else {
                    if ($followup->version !== $input['expected_version']) {
                        throw BoothSupport::conflict('version_conflict', 'Supplier follow-up version has changed.');
                    }
                    if ($followup->status === 'resolved' || ($resolve && $followup->status === 'open')) {
                        throw BoothSupport::conflict('invalid_transition', 'The follow-up cannot make this transition.');
                    }
                    if ($resolve) {
                        ['changes' => $changes, 'commitments' => $commitments] = $this->resolveChanges(
                            $followup, $obligation, $obligations, $followups, $input, $actor, $now,
                        );
                    } else {
                        $changes = ['status' => $input['status'], 'last_contact' => $input['notes']];
                    }
                    $followup->update($changes + [
                        'version' => $followup->version + 1, 'updated_at' => $now,
                    ]);
                    if ($resolve && $so !== null && $obligation !== null) {
                        $this->closure->recalculate($so, $obligations, $financial, $followups, $commitments, $actor, $now);
                    }
                    if ($resolve && $adj !== null) {
                        $this->updateAdj($adj, $followups->contains('status', '!=', 'resolved'), $operation, $actor, $now, $input['reason']);
                    }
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

    private function resolveChanges(SupplierFollowup $followup, ?FinancialResolutionObligation $obligation, Collection $obligations, Collection $followups,
        array $input, string $actor, CarbonInterface $now): array
    {
        $chapter = $followup->chapter_id;
        $receipt = ReceivingReport::where('chapter_id', $chapter)->whereKey($input['rm_id']);
        $receiptPo = $input['rm_id'] === null ? null : (clone $receipt)->where('source_kind', 'po')->value('source_id');
        $commitments = $this->closure->lockCommitments($chapter, $obligations, $followups, $receiptPo);
        $rm = $input['rm_id'] === null ? null : $receipt->lockForUpdate()->first();
        $lot = $followup->quarantine_lot_id === null ? null : InventoryLot::where('chapter_id', $chapter)->whereKey($followup->quarantine_lot_id)
            ->where('source_id', $followup->adj_id)->lockForUpdate()->first();
        $resolution = $this->commitment->resolve($followup, $obligation, $input, $commitments['repfs'], $commitments['purchaseOrders'], $rm, $lot, $actor, $now);

        return ['changes' => ['status' => 'resolved', 'resolution_json' => $resolution], 'commitments' => $commitments];
    }

    private function updateAdj(Adj $adj, bool $pending, string $operation, string $actor, CarbonInterface $now, string $reason): void
    {
        if ((bool) ($adj->followups_json['supplier_pending'] ?? false) === $pending) {
            return;
        }

        $followups = array_replace($adj->followups_json ?? [], ['supplier_pending' => $pending]);
        $previous = $adj->histories()->where('chapter_id', $adj->chapter_id)
            ->where('version', $adj->version)->sharedLock()->first()?->snapshot_json;
        $adj->followups_json = $followups;
        if ($adj->status === 'posted_pending_followup' && ! in_array(true, $followups, true)) {
            $adj->status = 'resolved';
        }
        $adj->version++;
        $adj->save();
        if ($previous !== null) {
            $previous['version'] = $adj->version;
            $previous['updated_at'] = BoothSupport::formatUtc($adj->updated_at);
            $previous['status'] = $adj->status;
            $previous['followups']['supplier_pending'] = $pending;
        }
        AdjSupport::recordHistory($adj, $operation, $actor, $now, $reason, $this->adjHistory, snapshot: $previous);
        $this->outbox->recordIntent('stage4.adj.changed.v1', $adj->chapter_id, $adj->id,
            (int) $adj->version, (int) $adj->material_version, committedAt: $now);
    }

    private function authorizeAdj(Request $request, ?Adj $adj, string $operation): void
    {
        if ($adj?->booth_id !== null) {
            $booth = Booth::where('chapter_id', $adj->chapter_id)->find($adj->booth_id);
            $authority = $request->attributes->get(ChapterAuthority::class);
            $this->requireVisible($booth && $authority->canReadBooth($booth, self::ACTIONS[$operation]) ? $booth : null);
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

    /**
     * @template T of Model
     *
     * @param  class-string<T>  $model
     * @return T|null
     */
    private function lockSource(string $model, string $chapter, ?string $id): ?Model
    {
        if ($id === null) {
            return null;
        }
        $record = $model::where('chapter_id', $chapter)->whereKey($id)->lockForUpdate()->first();
        $this->requireVisible($record);

        return $record;
    }

    private function requireVisible(mixed $record): void
    {
        if ($record === null) {
            throw new ContractException(404, 'resource_not_found', 'Resource not found.');
        }
    }
}
