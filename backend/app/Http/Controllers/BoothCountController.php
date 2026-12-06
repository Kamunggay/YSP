<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\Delivery\BoothCountService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class BoothCountController extends Controller
{
    public function __construct(private readonly BoothCountService $service) {}

    public function index(Request $request, string $chapterId, string $boothId): JsonResponse
    {
        return $this->service->list($request, $chapterId, $boothId);
    }

    public function store(Request $request, string $chapterId, string $boothId): JsonResponse
    {
        return $this->service->record($request, $chapterId, $boothId);
    }
}
