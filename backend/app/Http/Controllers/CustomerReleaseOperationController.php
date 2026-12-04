<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Exceptions\ContractException;
use App\Http\Requests\OpeningDraftInput;
use App\Http\Requests\RepfInput;
use App\Models\ActionReceipt;
use App\Services\Authority\ChapterAuthority;
use App\Services\Delivery\CustomerReleaseService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class CustomerReleaseOperationController extends Controller
{
    public function byKey(Request $request, string $chapterId): JsonResponse
    {
        $selectors = RepfInput::selectors($request, ['operation_name', 'action_key']);
        $operation = $selectors['operation_name'] ?? '';
        $key = OpeningDraftInput::requireUuid($selectors['action_key'] ?? '', 'action key');
        if (! isset(CustomerReleaseService::ACTIONS[$operation])) {
            throw new ContractException(400, 'invalid_selector', 'Invalid customer release operation.');
        }

        return $this->recover($request, ['operation' => $operation, 'key' => $key]);
    }

    public function show(Request $request, string $chapterId, string $operationId): JsonResponse
    {
        RepfInput::selectors($request);

        return $this->recover($request, ['id' => OpeningDraftInput::requireUuid($operationId, 'operation identifier')]);
    }

    /** @param array<string, mixed> $selector */
    private function recover(Request $request, array $selector): JsonResponse
    {
        $authority = $request->attributes->get(ChapterAuthority::class);
        $receipt = ActionReceipt::where([
            'chapter_id' => $authority->chapter->id,
            'user_id' => $request->user()->id,
            'evidence_scope' => '',
        ] + $selector)->whereIn('operation', array_keys(CustomerReleaseService::ACTIONS))->first();

        if ($receipt === null
            || ($receipt->result['data']['outcome'] ?? null) !== 'committed'
            || ! $authority->allows(CustomerReleaseService::ACTIONS[$receipt->operation])) {
            throw new ContractException(404, 'operation_not_found', 'Operation not found.');
        }

        return response()
            ->json($receipt->result)
            ->header('Cache-Control', 'no-store');
    }
}
