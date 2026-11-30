<?php

namespace App\Http\Controllers;

use App\Http\Requests\SalesOrderInput;
use App\Services\Sales\SalesOrderWorkflow;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class SalesOrderController extends Controller
{
    public function __construct(private readonly SalesOrderWorkflow $salesOrders) {}

    public function index(Request $request, string $chapterId): JsonResponse
    {
        return $this->salesOrders->list($request, $chapterId);
    }

    public function store(Request $request, string $chapterId): JsonResponse
    {
        [$key, $input] = SalesOrderInput::write($request, 'createSalesOrder');

        return $this->salesOrders->mutate($request, $chapterId, null, 'createSalesOrder', $key, $input);
    }

    public function show(Request $request, string $chapterId, string $soId): JsonResponse
    {
        return $this->salesOrders->show($request, $chapterId, $soId);
    }

    public function update(Request $request, string $chapterId, string $soId): JsonResponse
    {
        [$key, $input] = SalesOrderInput::write($request, 'replaceSalesOrder');

        return $this->salesOrders->mutate($request, $chapterId, $soId, 'replaceSalesOrder', $key, $input);
    }

    public function submit(Request $request, string $chapterId, string $soId): JsonResponse
    {
        [$key, $input] = SalesOrderInput::write($request, 'submitSalesOrder');

        return $this->salesOrders->mutate($request, $chapterId, $soId, 'submitSalesOrder', $key, $input);
    }

    public function review(Request $request, string $chapterId, string $soId): JsonResponse
    {
        [$key, $input] = SalesOrderInput::write($request, 'reviewSalesOrder');

        return $this->salesOrders->mutate($request, $chapterId, $soId, 'reviewSalesOrder', $key, $input);
    }

    public function revise(Request $request, string $chapterId, string $soId): JsonResponse
    {
        [$key, $input] = SalesOrderInput::write($request, 'reviseSalesOrder');

        return $this->salesOrders->mutate($request, $chapterId, $soId, 'reviseSalesOrder', $key, $input);
    }

    public function reserve(Request $request, string $chapterId, string $soId): JsonResponse
    {
        [$key, $input] = SalesOrderInput::write($request, 'reserveSalesOrderStock');

        return $this->salesOrders->mutate($request, $chapterId, $soId, 'reserveSalesOrderStock', $key, $input);
    }

    public function acceptance(Request $request, string $chapterId, string $soId): JsonResponse
    {
        [$key, $input] = SalesOrderInput::write($request, 'recordSalesOrderAcceptance');

        return $this->salesOrders->mutate($request, $chapterId, $soId, 'recordSalesOrderAcceptance', $key, $input);
    }

    public function listCommunications(Request $request, string $chapterId, string $soId): JsonResponse
    {
        return $this->salesOrders->listCommunications($request, $chapterId, $soId);
    }

    public function storeCommunication(Request $request, string $chapterId, string $soId): JsonResponse
    {
        [$key, $input] = SalesOrderInput::write($request, 'recordSalesOrderCommunication');

        return $this->salesOrders->mutate($request, $chapterId, $soId, 'recordSalesOrderCommunication', $key, $input);
    }

    public function cancel(Request $request, string $chapterId, string $soId): JsonResponse
    {
        [$key, $input] = SalesOrderInput::write($request, 'cancelSalesOrder');

        return $this->salesOrders->mutate($request, $chapterId, $soId, 'cancelSalesOrder', $key, $input);
    }

    public function history(Request $request, string $chapterId, string $soId): JsonResponse
    {
        return $this->salesOrders->listHistory($request, $chapterId, $soId);
    }

    public function version(Request $request, string $chapterId, string $soId, string $version): JsonResponse
    {
        return $this->salesOrders->readVersion($request, $chapterId, $soId, $version);
    }

    public function related(Request $request, string $chapterId, string $soId): JsonResponse
    {
        return $this->salesOrders->related($request, $chapterId, $soId);
    }

    public function print(Request $request, string $chapterId, string $soId): Response
    {
        return $this->salesOrders->print($request, $chapterId, $soId);
    }
}
