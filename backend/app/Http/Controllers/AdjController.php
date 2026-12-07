<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\Delivery\AdjService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class AdjController extends Controller
{
    public function __construct(private readonly AdjService $service) {}

    public function index(Request $request, string $chapterId): JsonResponse
    {
        return $this->service->list($request, $chapterId);
    }

    public function claimSourceCandidates(Request $request, string $chapterId): JsonResponse
    {
        return $this->service->claimSourceCandidates($request, $chapterId);
    }

    public function store(Request $request, string $chapterId): JsonResponse
    {
        return $this->service->create($request, $chapterId);
    }

    public function show(Request $request, string $chapterId, string $adjId): JsonResponse
    {
        return $this->service->show($request, $chapterId, $adjId);
    }

    public function replace(Request $request, string $chapterId, string $adjId): JsonResponse
    {
        return $this->service->replace($request, $chapterId, $adjId);
    }

    public function history(Request $request, string $chapterId, string $adjId): JsonResponse
    {
        return $this->service->history($request, $chapterId, $adjId);
    }

    public function showVersion(Request $request, string $chapterId, string $adjId, string $version): JsonResponse
    {
        return $this->service->showVersion($request, $chapterId, $adjId, $version);
    }

    public function related(Request $request, string $chapterId, string $adjId): JsonResponse
    {
        return $this->service->related($request, $chapterId, $adjId);
    }

    public function print(Request $request, string $chapterId, string $adjId): Response
    {
        return $this->service->print($request, $chapterId, $adjId);
    }

    public function submit(Request $request, string $chapterId, string $adjId): JsonResponse
    {
        return $this->service->submit($request, $chapterId, $adjId);
    }

    public function recount(Request $request, string $chapterId, string $adjId): JsonResponse
    {
        return $this->service->recordRecount($request, $chapterId, $adjId);
    }

    public function approve(Request $request, string $chapterId, string $adjId): JsonResponse
    {
        return $this->service->approve($request, $chapterId, $adjId);
    }

    public function post(Request $request, string $chapterId, string $adjId): JsonResponse
    {
        return $this->service->post($request, $chapterId, $adjId);
    }

    public function returnForRevision(Request $request, string $chapterId, string $adjId): JsonResponse
    {
        return $this->service->returnForRevision($request, $chapterId, $adjId);
    }

    public function reject(Request $request, string $chapterId, string $adjId): JsonResponse
    {
        return $this->service->reject($request, $chapterId, $adjId);
    }

    public function revise(Request $request, string $chapterId, string $adjId): JsonResponse
    {
        return $this->service->revise($request, $chapterId, $adjId);
    }

    public function cancel(Request $request, string $chapterId, string $adjId): JsonResponse
    {
        return $this->service->cancel($request, $chapterId, $adjId);
    }

    public function inspect(Request $request, string $chapterId, string $adjId): JsonResponse
    {
        return $this->service->inspect($request, $chapterId, $adjId);
    }

    public function prepareReplacementHandover(Request $request, string $chapterId, string $adjId): JsonResponse
    {
        return $this->service->prepareReplacementHandover($request, $chapterId, $adjId);
    }

    public function matchReplacementAcknowledgment(Request $request, string $chapterId, string $adjId): JsonResponse
    {
        return $this->service->matchReplacementAcknowledgment($request, $chapterId, $adjId);
    }

    public function postReplacementHandover(Request $request, string $chapterId, string $adjId): JsonResponse
    {
        return $this->service->postReplacementHandover($request, $chapterId, $adjId);
    }

    public function disposeQuarantine(Request $request, string $chapterId, string $adjId): JsonResponse
    {
        return $this->service->disposeQuarantine($request, $chapterId, $adjId);
    }
}
