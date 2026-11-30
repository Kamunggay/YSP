<?php

namespace App\Http\Controllers;

use App\Exceptions\ContractException;
use App\Http\Requests\OpeningDraftInput;
use App\Http\Requests\RepfInput;
use App\Http\Resources\SalesOrderResource;
use App\Models\ActionReceipt;
use App\Services\Authority\ChapterAuthority;
use App\Services\Sales\BuyerWorkflow;
use App\Services\Sales\SalesOrderWorkflow;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SalesOperationController extends Controller
{
    private const ACTIONS = BuyerWorkflow::ACTIONS + SalesOrderWorkflow::ACTIONS;

    public function byKey(Request $request, string $chapterId): JsonResponse
    {
        $selectors = RepfInput::selectors($request, ['operation_name', 'action_key']);
        $operation = $selectors['operation_name'] ?? '';
        $key = OpeningDraftInput::requireUuid($selectors['action_key'] ?? '', 'action key');
        if (! isset(self::ACTIONS[$operation])) {
            throw new ContractException(400, 'invalid_selector', 'Invalid sales operation.');
        }

        return $this->recover($request, ['operation' => $operation, 'key' => $key]);
    }

    public function show(Request $request, string $chapterId, string $operationId): JsonResponse
    {
        RepfInput::selectors($request);

        return $this->recover($request, ['id' => OpeningDraftInput::requireUuid($operationId, 'operation identifier')]);
    }

    private function recover(Request $request, array $selector): JsonResponse
    {
        $authority = $request->attributes->get(ChapterAuthority::class);
        $receipt = ActionReceipt::where([
            'chapter_id' => $authority->chapter->id,
            'user_id' => $request->user()->id,
            'evidence_scope' => '',
        ] + $selector)->whereIn('operation', array_keys(self::ACTIONS))->first();

        if ($receipt === null || ! $authority->allows(self::ACTIONS[$receipt->operation])) {
            throw new ContractException(404, 'operation_not_found', 'Operation not found.');
        }

        $payload = $receipt->result;
        if (($payload['data']['resource_kind'] ?? null) === 'sales_order'
            && is_array($payload['data']['result'] ?? null)) {
            $payload['data']['result'] = SalesOrderResource::redactEvidence($payload['data']['result'], $authority);
        }

        return response()->json($payload);
    }
}
