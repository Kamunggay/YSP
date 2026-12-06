<?php

declare(strict_types=1);

namespace App\Services\Sales;

use App\Exceptions\ContractException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class FinancialResolutionService
{
    public const ACTIONS = [
        'createFinancialResolution' => 'financial_resolutions.manage',
        'approveFinancialResolution' => 'financial_resolutions.approve',
        'rejectFinancialResolution' => 'financial_resolutions.approve',
        'executeFinancialResolution' => 'financial_resolutions.execute',
        'collectUnequalExchangePayment' => 'financial_resolutions.execute',
    ];

    public function obligationCandidates(Request $request, string $chapterId): JsonResponse
    {
        throw new ContractException(501, 'not_implemented', 'Not implemented yet.');
    }

    public function list(Request $request, string $chapterId): JsonResponse
    {
        throw new ContractException(501, 'not_implemented', 'Not implemented yet.');
    }

    public function create(Request $request, string $chapterId): JsonResponse
    {
        throw new ContractException(501, 'not_implemented', 'Not implemented yet.');
    }

    public function show(Request $request, string $chapterId, string $resolutionId): JsonResponse
    {
        throw new ContractException(501, 'not_implemented', 'Not implemented yet.');
    }

    public function history(Request $request, string $chapterId, string $resolutionId): JsonResponse
    {
        throw new ContractException(501, 'not_implemented', 'Not implemented yet.');
    }

    public function related(Request $request, string $chapterId, string $resolutionId): JsonResponse
    {
        throw new ContractException(501, 'not_implemented', 'Not implemented yet.');
    }

    public function print(Request $request, string $chapterId, string $resolutionId): Response
    {
        throw new ContractException(501, 'not_implemented', 'Not implemented yet.');
    }

    public function approve(Request $request, string $chapterId, string $resolutionId): JsonResponse
    {
        throw new ContractException(501, 'not_implemented', 'Not implemented yet.');
    }

    public function reject(Request $request, string $chapterId, string $resolutionId): JsonResponse
    {
        throw new ContractException(501, 'not_implemented', 'Not implemented yet.');
    }

    public function execute(Request $request, string $chapterId, string $resolutionId): JsonResponse
    {
        throw new ContractException(501, 'not_implemented', 'Not implemented yet.');
    }

    public function collectAdditionalPayment(Request $request, string $chapterId, string $resolutionId): JsonResponse
    {
        throw new ContractException(501, 'not_implemented', 'Not implemented yet.');
    }
}
