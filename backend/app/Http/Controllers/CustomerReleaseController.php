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
}
