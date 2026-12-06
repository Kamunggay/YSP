<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\Delivery\BoothReportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class BoothReportController extends Controller
{
    public function __construct(private readonly BoothReportService $service) {}

    public function show(Request $request, string $chapterId): JsonResponse
    {
        return response()
            ->json($this->service->build($request, $chapterId))
            ->header('Cache-Control', 'no-store');
    }

    public function print(Request $request, string $chapterId): Response
    {
        return $this->service->print($request, $chapterId);
    }
}
