<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\Sales\PaymentWorkflow;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PaymentAccountCandidateController extends Controller
{
    public function __construct(
        private readonly PaymentWorkflow $workflow,
    ) {}

    public function index(Request $request, string $chapterId): JsonResponse
    {
        return $this->workflow->listPaymentAccountCandidates($request);
    }
}
