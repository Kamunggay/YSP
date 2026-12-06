<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\Sales\FinancialResolutionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class FinancialResolutionController extends Controller
{
    public function __construct(private readonly FinancialResolutionService $resolutions) {}

    public function obligationCandidates(Request $request, string $chapterId): JsonResponse
    {
        return $this->resolutions->obligationCandidates($request, $chapterId);
    }

    public function index(Request $request, string $chapterId): JsonResponse
    {
        return $this->resolutions->list($request, $chapterId);
    }

    public function store(Request $request, string $chapterId): JsonResponse
    {
        return $this->resolutions->create($request, $chapterId);
    }

    public function show(Request $request, string $chapterId, string $resolutionId): JsonResponse
    {
        return $this->resolutions->show($request, $chapterId, $resolutionId);
    }

    public function history(Request $request, string $chapterId, string $resolutionId): JsonResponse
    {
        return $this->resolutions->history($request, $chapterId, $resolutionId);
    }

    public function related(Request $request, string $chapterId, string $resolutionId): JsonResponse
    {
        return $this->resolutions->related($request, $chapterId, $resolutionId);
    }

    public function print(Request $request, string $chapterId, string $resolutionId): Response
    {
        return $this->resolutions->print($request, $chapterId, $resolutionId);
    }

    public function approve(Request $request, string $chapterId, string $resolutionId): JsonResponse
    {
        return $this->resolutions->approve($request, $chapterId, $resolutionId);
    }

    public function reject(Request $request, string $chapterId, string $resolutionId): JsonResponse
    {
        return $this->resolutions->reject($request, $chapterId, $resolutionId);
    }

    public function execute(Request $request, string $chapterId, string $resolutionId): JsonResponse
    {
        return $this->resolutions->execute($request, $chapterId, $resolutionId);
    }

    public function collectAdditionalPayment(Request $request, string $chapterId, string $resolutionId): JsonResponse
    {
        return $this->resolutions->collectAdditionalPayment($request, $chapterId, $resolutionId);
    }
}
