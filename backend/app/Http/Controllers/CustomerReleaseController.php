<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\Delivery\CustomerReleaseService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class CustomerReleaseController extends Controller
{
    public function __construct(private readonly CustomerReleaseService $service) {}

    public function index(Request $request, string $chapterId, string $soId): JsonResponse
    {
        return $this->service->list($request, $soId);
    }

    public function show(Request $request, string $chapterId, string $releaseId): JsonResponse
    {
        return $this->service->show($request, $releaseId);
    }

    public function prepare(Request $request, string $chapterId, string $soId): JsonResponse
    {
        return $this->service->prepare($request, $soId, (string) $request->header('X-Action-Key'));
    }

    public function revise(Request $request, string $chapterId, string $releaseId): JsonResponse
    {
        return $this->service->revise($request, $releaseId, (string) $request->header('X-Action-Key'));
    }

    public function cancel(Request $request, string $chapterId, string $releaseId): JsonResponse
    {
        return $this->service->cancel($request, $releaseId, (string) $request->header('X-Action-Key'));
    }

    public function acknowledge(Request $request, string $chapterId, string $releaseId): JsonResponse
    {
        return $this->service->matchAcknowledgment($request, $releaseId, (string) $request->header('X-Action-Key'));
    }

    public function post(Request $request, string $chapterId, string $releaseId): JsonResponse
    {
        return $this->service->post($request, $releaseId, (string) $request->header('X-Action-Key'));
    }

    public function reconciliation(Request $request, string $chapterId, string $releaseId): JsonResponse
    {
        return $this->service->readReconciliation($request, $releaseId);
    }

    public function recordReconciliation(Request $request, string $chapterId, string $releaseId): JsonResponse
    {
        return $this->service->recordReconciliation($request, $releaseId, (string) $request->header('X-Action-Key'));
    }

    public function history(Request $request, string $chapterId, string $releaseId): JsonResponse
    {
        return $this->service->history($request, $releaseId);
    }

    public function movements(Request $request, string $chapterId, string $releaseId): JsonResponse
    {
        return $this->service->movements($request, $releaseId);
    }

    public function related(Request $request, string $chapterId, string $releaseId): JsonResponse
    {
        return $this->service->related($request, $releaseId);
    }

    public function print(Request $request, string $chapterId, string $releaseId)
    {
        return $this->service->printHtml($request, $releaseId);
    }
}
