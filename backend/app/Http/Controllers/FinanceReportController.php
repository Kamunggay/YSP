<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\Authority\ChapterAuthority;
use App\Services\Sales\FinanceReportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class FinanceReportController extends Controller
{
    public function __construct(
        private readonly FinanceReportService $service,
    ) {}

    public function show(Request $request, string $chapterId): JsonResponse
    {
        return response()
            ->json($this->service->buildStage4Report($request))
            ->header('Cache-Control', 'no-store');
    }

    public function print(Request $request, string $chapterId): Response
    {
        $authority = $request->attributes->get(ChapterAuthority::class);
        $report = $this->service->buildStage4Report($request);
        $html = view('sales.finance-report-print', [
            'report' => $report,
            'chapter' => (string) ($authority->chapter->name ?? $authority->chapter->code),
        ])->render();

        return response($html, 200, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Cache-Control' => 'no-store',
            'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; frame-ancestors 'none'; base-uri 'none'; form-action 'none'",
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
