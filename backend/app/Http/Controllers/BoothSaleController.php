<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\Delivery\BoothSaleService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class BoothSaleController extends Controller
{
    public function __construct(private readonly BoothSaleService $sales) {}

    public function index(Request $request, string $chapterId, string $boothId): JsonResponse
    {
        return $this->sales->list($request, $boothId);
    }

    public function storeLive(Request $request, string $chapterId, string $boothId): JsonResponse
    {
        return $this->sales->recordLiveSale($request, $boothId);
    }

    public function show(Request $request, string $chapterId, string $boothId, string $saleId): JsonResponse
    {
        return $this->sales->show($request, $boothId, $saleId);
    }

    public function print(Request $request, string $chapterId, string $boothId, string $saleId): Response
    {
        return $this->sales->print($request, $boothId, $saleId);
    }
}
