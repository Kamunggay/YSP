<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\Delivery\BoothService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class BoothController extends Controller
{
    public function __construct(private readonly BoothService $service) {}

    public function index(Request $request): JsonResponse
    {
        return $this->service->list($request);
    }

    public function candidates(Request $request): JsonResponse
    {
        return $this->service->candidates($request);
    }

    public function store(Request $request): JsonResponse
    {
        return $this->service->create($request);
    }

    public function show(Request $request, string $chapterId, string $boothId): JsonResponse
    {
        return $this->service->show($request, $boothId);
    }

    public function update(Request $request, string $chapterId, string $boothId): JsonResponse
    {
        return $this->service->replace($request, $boothId);
    }

    public function submit(Request $request, string $chapterId, string $boothId): JsonResponse
    {
        return $this->service->submit($request, $boothId);
    }

    public function approveOperational(Request $request, string $chapterId, string $boothId): JsonResponse
    {
        return $this->service->approveOperational($request, $boothId);
    }

    public function approveFinancial(Request $request, string $chapterId, string $boothId): JsonResponse
    {
        return $this->service->approveFinancial($request, $boothId);
    }

    public function returnForRevision(Request $request, string $chapterId, string $boothId): JsonResponse
    {
        return $this->service->returnForRevision($request, $boothId);
    }

    public function revise(Request $request, string $chapterId, string $boothId): JsonResponse
    {
        return $this->service->revise($request, $boothId);
    }

    public function cancel(Request $request, string $chapterId, string $boothId): JsonResponse
    {
        return $this->service->cancel($request, $boothId);
    }

    public function history(Request $request, string $chapterId, string $boothId): JsonResponse
    {
        return $this->service->history($request, $boothId);
    }

    public function related(Request $request, string $chapterId, string $boothId): JsonResponse
    {
        return $this->service->related($request, $boothId);
    }

    public function print(Request $request, string $chapterId, string $boothId): Response
    {
        return $this->service->print($request, $boothId);
    }

    public function listFloatMovements(Request $request, string $chapterId, string $boothId): JsonResponse
    {
        return $this->service->listFloatMovements($request, $boothId);
    }

    public function recordFloatMovement(Request $request, string $chapterId, string $boothId): JsonResponse
    {
        return $this->service->recordFloatMovement($request, $boothId);
    }
}
