<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\OpeningDraftInput;
use App\Services\Sales\SalesInvoiceWorkflow;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class SalesInvoiceController extends Controller
{
    public function __construct(
        private readonly SalesInvoiceWorkflow $workflow,
    ) {}

    public function index(Request $request, string $chapterId): JsonResponse
    {
        return $this->workflow->list($request);
    }

    public function store(Request $request, string $chapterId, string $soId): JsonResponse
    {
        $actionKey = OpeningDraftInput::requireUuid((string) $request->header('X-Action-Key', ''), 'X-Action-Key header');

        return $this->workflow->issueSalesInvoice($request, $soId, $actionKey);
    }

    public function show(Request $request, string $chapterId, string $siId): JsonResponse
    {
        return $this->workflow->show($request, $siId);
    }

    public function adjust(Request $request, string $chapterId, string $siId): JsonResponse
    {
        $actionKey = OpeningDraftInput::requireUuid((string) $request->header('X-Action-Key', ''), 'X-Action-Key header');

        return $this->workflow->recordSalesInvoiceAdjustment($request, $siId, $actionKey);
    }

    public function history(Request $request, string $chapterId, string $siId): JsonResponse
    {
        return $this->workflow->history($request, $siId);
    }

    public function related(Request $request, string $chapterId, string $siId): JsonResponse
    {
        return $this->workflow->related($request, $siId);
    }

    public function print(Request $request, string $chapterId, string $siId): Response
    {
        return $this->workflow->printHtml($request, $siId);
    }
}
