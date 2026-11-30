<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\OpeningDraftInput;
use App\Services\Sales\PaymentWorkflow;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class PaymentController extends Controller
{
    public function __construct(
        private readonly PaymentWorkflow $workflow,
    ) {}

    public function index(Request $request, string $chapterId): JsonResponse
    {
        return $this->workflow->list($request);
    }

    public function store(Request $request, string $chapterId): JsonResponse
    {
        $actionKey = OpeningDraftInput::requireUuid((string) $request->header('X-Action-Key', ''), 'X-Action-Key header');

        return $this->workflow->submit($request, $actionKey);
    }

    public function show(Request $request, string $chapterId, string $paymentId): JsonResponse
    {
        return $this->workflow->show($request, $paymentId);
    }

    public function verify(Request $request, string $chapterId, string $paymentId): JsonResponse
    {
        $actionKey = OpeningDraftInput::requireUuid((string) $request->header('X-Action-Key', ''), 'X-Action-Key header');

        return $this->workflow->verify($request, $paymentId, $actionKey);
    }

    public function reject(Request $request, string $chapterId, string $paymentId): JsonResponse
    {
        $actionKey = OpeningDraftInput::requireUuid((string) $request->header('X-Action-Key', ''), 'X-Action-Key header');

        return $this->workflow->reject($request, $paymentId, $actionKey);
    }

    public function allocate(Request $request, string $chapterId, string $paymentId): JsonResponse
    {
        $actionKey = OpeningDraftInput::requireUuid((string) $request->header('X-Action-Key', ''), 'X-Action-Key header');

        return $this->workflow->allocate($request, $paymentId, $actionKey);
    }

    public function financialSummary(Request $request, string $chapterId, string $soId): JsonResponse
    {
        return $this->workflow->financialSummary($request, $soId);
    }

    public function history(Request $request, string $chapterId, string $paymentId): JsonResponse
    {
        return $this->workflow->history($request, $paymentId);
    }

    public function related(Request $request, string $chapterId, string $paymentId): JsonResponse
    {
        return $this->workflow->related($request, $paymentId);
    }

    public function print(Request $request, string $chapterId, string $paymentId): Response
    {
        return $this->workflow->printHtml($request, $paymentId);
    }
}
