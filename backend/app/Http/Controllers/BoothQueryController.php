<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\Inventory\BoothEligibleStockQueryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class BoothQueryController extends Controller
{
    public function __construct(
        private readonly BoothEligibleStockQueryService $eligibleStockService,
    ) {}

    public function eligibleStock(Request $request, string $chapterId, string $boothId): JsonResponse
    {
        return $this->eligibleStockService->list($request, $chapterId, $boothId);
    }
}
