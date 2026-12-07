<?php

namespace App\Http\Controllers;

use App\Exceptions\ContractException;
use App\Http\Requests\AuthInput;
use App\Http\Requests\OpeningDraftInput;
use App\Http\Requests\RepfInput;
use App\Http\Requests\SupplierFollowupInput;
use App\Http\Resources\SupplierFollowupResource;
use App\Models\SupplierFollowup;
use App\Models\SupplierFollowupHistory;
use App\Services\Delivery\BoothSupport;
use App\Services\Shared\SnapshotPage;
use App\Services\Stage4\SupplierFollowupWorkflow;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;

final class SupplierFollowupController
{
    public function index(Request $request, string $chapterId): JsonResponse
    {
        $selectors = RepfInput::selectors($request, ['q', 'kind', 'status', 'adj_id', 'po_id', 'obligation_id', 'limit', 'cursor']);
        $limit = BoothSupport::parseLimit($selectors['limit'] ?? null);
        $search = isset($selectors['q']) ? mb_strtolower(trim($selectors['q'], ' ')) : null;
        if ($search !== null && (mb_strlen($search) > 80 || ! preg_match('/\S/u', $search))) {
            throw new ContractException(400, 'invalid_selector', 'Invalid search selector.');
        }

        $filters = Arr::except($selectors, ['limit', 'cursor', 'q']);
        foreach (Arr::only($filters, ['adj_id', 'po_id', 'obligation_id']) as $name => $value) {
            OpeningDraftInput::requireUuid($value, $name);
        }
        foreach (['kind' => SupplierFollowup::KINDS, 'status' => ['open', ...SupplierFollowup::CONTACT_STATUSES, 'resolved']] as $name => $values) {
            if (isset($filters[$name]) && ! in_array($filters[$name], $values, true)) {
                throw new ContractException(400, 'invalid_selector', 'Invalid '.$name.' selector.');
            }
        }

        $query = SupplierFollowup::where('supplier_followups.chapter_id', $chapterId);
        foreach ($filters as $name => $value) {
            $query->where('supplier_followups.'.$name, $value);
        }
        if ($search !== null) {
            $query->leftJoin('adjs as a', fn ($join) => $join->on('a.id', '=', 'supplier_followups.adj_id')->on('a.chapter_id', '=', 'supplier_followups.chapter_id'))
                ->leftJoin('repfs as r', fn ($join) => $join->on('r.id', '=', 'supplier_followups.repf_id')->on('r.chapter_id', '=', 'supplier_followups.chapter_id'))
                ->leftJoin('purchase_orders as p', fn ($join) => $join->on('p.id', '=', 'supplier_followups.po_id')->on('p.chapter_id', '=', 'supplier_followups.chapter_id'))
                ->leftJoin('financial_resolution_obligations as o', fn ($join) => $join->on('o.id', '=', 'supplier_followups.obligation_id')->on('o.chapter_id', '=', 'supplier_followups.chapter_id'))
                ->leftJoin('sales_orders as s', fn ($join) => $join->on('s.id', '=', 'o.so_id')->on('s.chapter_id', '=', 'o.chapter_id'))
                ->leftJoin('inventory_lots as l', fn ($join) => $join->on('l.id', '=', 'supplier_followups.quarantine_lot_id')->on('l.chapter_id', '=', 'supplier_followups.chapter_id'));
            $query->where(function (Builder $query) use ($search): void {
                $pattern = '%'.strtr($search, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
                foreach (['supplier_followups.id', 'supplier_followups.adj_id', 'supplier_followups.repf_id',
                    'supplier_followups.po_id', 'supplier_followups.obligation_id', 'supplier_followups.quarantine_lot_id',
                    'a.reference_number', 'r.repf_reference', 'p.po_reference', 's.so_reference', 'l.lot_code'] as $column) {
                    $query->orWhereRaw("LOWER({$column}) LIKE ? ESCAPE '!'", [$pattern]);
                }
            });
        }

        $items = $query->orderByDesc('supplier_followups.updated_at')->orderBy('supplier_followups.id')
            ->get(['supplier_followups.*'])->map(fn (SupplierFollowup $followup) => (new SupplierFollowupResource($followup))->resolve($request))->all();

        return SnapshotPage::response($request, $chapterId, 'supplier-followups', $filters + ['q' => $search], $limit,
            $selectors['cursor'] ?? null, $items, 1, filterMismatchIsStale: true);
    }

    public function show(Request $request, string $chapterId, string $id): JsonResponse
    {
        RepfInput::selectors($request);

        return response()->json(['data' => new SupplierFollowupResource($this->find($chapterId, $id))])
            ->header('Cache-Control', 'no-store');
    }

    public function history(Request $request, string $chapterId, string $id): JsonResponse
    {
        $selectors = RepfInput::selectors($request, ['limit', 'cursor']);
        $limit = BoothSupport::parseLimit($selectors['limit'] ?? null);
        $followup = $this->find($chapterId, $id);
        $items = SupplierFollowupHistory::where('chapter_id', $chapterId)
            ->where('followup_id', $followup->id)->orderByDesc('version')->get()
            ->map(fn ($row) => [
                'version' => (int) $row->version, 'actor_id' => $row->actor_user_id,
                'recorded_at' => $row->recorded_at->toISOString(),
                'action' => $row->action, 'status' => $row->status, 'reason' => $row->reason,
            ])->all();

        return SnapshotPage::response($request, $chapterId, 'supplier-followup-history', ['id' => $id], $limit,
            $selectors['cursor'] ?? null, $items, $followup->version, filterMismatchIsStale: true);
    }

    public function store(Request $request, string $chapterId, SupplierFollowupWorkflow $workflow): JsonResponse
    {
        [$key, $input] = SupplierFollowupInput::write($request, create: true);

        return $workflow->mutate($request, $chapterId, $key, $input);
    }

    public function contact(Request $request, string $chapterId, string $id, SupplierFollowupWorkflow $workflow): JsonResponse
    {
        if (! preg_match(AuthInput::UUID, $id)) {
            throw OpeningDraftInput::malformed('Invalid supplier follow-up identifier.');
        }
        [$key, $input] = SupplierFollowupInput::write($request, create: false);

        return $workflow->mutate($request, $chapterId, $key, $input, $id);
    }

    public function resolve(Request $request, string $chapterId, string $id, SupplierFollowupWorkflow $workflow): JsonResponse
    {
        if (! preg_match(AuthInput::UUID, $id)) {
            throw OpeningDraftInput::malformed('Invalid supplier follow-up identifier.');
        }
        [$key, $input] = SupplierFollowupInput::resolve($request);

        return $workflow->mutate($request, $chapterId, $key, $input, $id, resolve: true);
    }

    private function find(string $chapterId, string $id): SupplierFollowup
    {
        $followup = SupplierFollowup::where('supplier_followups.chapter_id', $chapterId)->whereKey(OpeningDraftInput::requireUuid($id))->first();
        if ($followup === null) {
            throw new ContractException(404, 'resource_not_found', 'Resource not found.');
        }

        return $followup;
    }
}
