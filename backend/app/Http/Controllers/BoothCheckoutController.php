<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\Delivery\BoothCheckoutService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class BoothCheckoutController extends Controller
{
    public function __construct(private readonly BoothCheckoutService $service) {}

    public function index(Request $request, string $chapterId, string $boothId): JsonResponse
    {
        return $this->service->list($request, $boothId);
    }

    public function store(Request $request, string $chapterId, string $boothId): JsonResponse
    {
        return $this->service->prepare($request, $boothId);
    }

    public function show(Request $request, string $chapterId, string $boothId, string $checkoutId): JsonResponse
    {
        return $this->service->show($request, $boothId, $checkoutId);
    }

    public function acknowledge(Request $request, string $chapterId, string $boothId, string $checkoutId): JsonResponse
    {
        return $this->service->matchAcknowledgment($request, $boothId, $checkoutId);
    }

    public function post(Request $request, string $chapterId, string $boothId, string $checkoutId): JsonResponse
    {
        return $this->service->post($request, $boothId, $checkoutId);
    }

    public function cancel(Request $request, string $chapterId, string $boothId, string $checkoutId): JsonResponse
    {
        return $this->service->cancel($request, $boothId, $checkoutId);
    }

    public function print(Request $request, string $chapterId, string $boothId, string $checkoutId): Response
    {
        return $this->service->print($request, $boothId, $checkoutId);
    }
}
