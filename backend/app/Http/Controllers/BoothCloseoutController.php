<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\Delivery\BoothCloseoutService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class BoothCloseoutController extends Controller
{
    public function __construct(private readonly BoothCloseoutService $service) {}

    public function listRemittances(Request $request, string $chapterId, string $boothId): JsonResponse
    {
        return $this->service->listRemittances($request, $chapterId, $boothId);
    }

    public function recordRemittance(Request $request, string $chapterId, string $boothId): JsonResponse
    {
        return $this->service->recordRemittance($request, $chapterId, $boothId);
    }

    public function recordCloseoutReview(Request $request, string $chapterId, string $boothId): JsonResponse
    {
        return $this->service->recordCloseoutReview($request, $chapterId, $boothId);
    }

    public function close(Request $request, string $chapterId, string $boothId): JsonResponse
    {
        return $this->service->close($request, $chapterId, $boothId);
    }
}
