<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\Delivery\BoothManualOrService;
use App\Services\Delivery\BoothSaleService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class BoothSaleController extends Controller
{
    public function __construct(
        private readonly BoothSaleService $sales,
        private readonly BoothManualOrService $manualOr,
    ) {}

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

    public function listManualOrBooks(Request $request, string $chapterId, string $boothId): JsonResponse
    {
        return $this->manualOr->listBooks($request, $boothId);
    }

    public function allocateManualOrBook(Request $request, string $chapterId, string $boothId): JsonResponse
    {
        return $this->manualOr->allocateBook($request, $boothId);
    }

    public function voidManualOrReceipt(Request $request, string $chapterId, string $boothId, string $bookId): JsonResponse
    {
        return $this->manualOr->voidReceipt($request, $boothId, $bookId);
    }

    public function reconcileManualOrBook(Request $request, string $chapterId, string $boothId, string $bookId): JsonResponse
    {
        return $this->manualOr->reconcileBook($request, $boothId, $bookId);
    }

    public function storeManualSale(Request $request, string $chapterId, string $boothId): JsonResponse
    {
        return $this->manualOr->recordManualSale($request, $boothId);
    }
}
