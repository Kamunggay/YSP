<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\Delivery\BoothReturnService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class BoothReturnController extends Controller
{
    public function __construct(private readonly BoothReturnService $service) {}

    public function index(Request $request, string $chapterId, string $boothId): JsonResponse
    {
        return $this->service->list($request, $chapterId, $boothId);
    }

    public function store(Request $request, string $chapterId, string $boothId): JsonResponse
    {
        return $this->service->prepare($request, $chapterId, $boothId);
    }

    public function acknowledge(Request $request, string $chapterId, string $boothId, string $returnId): JsonResponse
    {
        return $this->service->matchAcknowledgment($request, $chapterId, $boothId, $returnId);
    }

    public function post(Request $request, string $chapterId, string $boothId, string $returnId): JsonResponse
    {
        return $this->service->post($request, $chapterId, $boothId, $returnId);
    }

    public function cancel(Request $request, string $chapterId, string $boothId, string $returnId): JsonResponse
    {
        return $this->service->cancel($request, $chapterId, $boothId, $returnId);
    }

    public function print(Request $request, string $chapterId, string $boothId, string $returnId): Response
    {
        return $this->service->print($request, $chapterId, $boothId, $returnId);
    }
}
