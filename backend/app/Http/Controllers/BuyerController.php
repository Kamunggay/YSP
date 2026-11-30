<?php

namespace App\Http\Controllers;

use App\Http\Requests\BuyerInput;
use App\Services\Sales\BuyerWorkflow;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class BuyerController extends Controller
{
    public function __construct(private readonly BuyerWorkflow $buyers) {}

    public function index(Request $request, string $chapterId): JsonResponse
    {
        return $this->buyers->list($request, $chapterId);
    }

    public function store(Request $request, string $chapterId): JsonResponse
    {
        [$key, $input] = BuyerInput::write($request, 'createBuyer');

        return $this->buyers->mutate($request, $chapterId, null, 'createBuyer', $key, $input);
    }

    public function show(Request $request, string $chapterId, string $buyerId): JsonResponse
    {
        return $this->buyers->show($request, $chapterId, $buyerId);
    }

    public function update(Request $request, string $chapterId, string $buyerId): JsonResponse
    {
        [$key, $input] = BuyerInput::write($request, 'replaceBuyer');

        return $this->buyers->mutate($request, $chapterId, $buyerId, 'replaceBuyer', $key, $input);
    }
}
