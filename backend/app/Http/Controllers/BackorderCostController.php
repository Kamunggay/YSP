<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\OpeningDraftInput;
use App\Services\Sales\BackorderCostWorkflow;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class BackorderCostController extends Controller
{
    public function __construct(
        private readonly BackorderCostWorkflow $workflow,
    ) {}

    public function approve(Request $request, string $chapterId, string $soId): JsonResponse
    {
        $actionKey = OpeningDraftInput::requireUuid((string) $request->header('X-Action-Key', ''), 'X-Action-Key header');

        return $this->workflow->approve($request, $soId, $actionKey);
    }

    public function resolve(Request $request, string $chapterId, string $soId): JsonResponse
    {
        $actionKey = OpeningDraftInput::requireUuid((string) $request->header('X-Action-Key', ''), 'X-Action-Key header');

        return $this->workflow->resolve($request, $soId, $actionKey);
    }
}
