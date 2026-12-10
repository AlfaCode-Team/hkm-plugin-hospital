<?php

declare(strict_types=1);

namespace Plugins\Hospital\Infrastructure\Http\Controllers;

use AlfacodeTeam\PhpServicePlatform\Kernel\Http\Request;
use AlfacodeTeam\PhpServicePlatform\Kernel\Http\Response;
use Plugins\Hospital\API\Contracts\ProcurementServiceContract;
use Plugins\Hospital\Application\Context\HospitalContext;

/** Vendors, stores, purchase orders, batches, transfers and stock takes. */
final class ProcurementController
{
    public function __construct(
        private readonly ProcurementServiceContract $procurement,
    ) {
    }

    public function vendors(Request $request): Response
    {
        return Response::json($this->procurement->vendors(HospitalContext::fromRequest($request), $request->queryAll()));
    }

    public function createVendor(Request $request): Response
    {
        return Response::json($this->procurement->createVendor(HospitalContext::fromRequest($request), $request->all()), 201);
    }

    public function updateVendor(Request $request, string $id): Response
    {
        return Response::json($this->procurement->updateVendor(HospitalContext::fromRequest($request), $id, $request->all()));
    }

    public function locations(Request $request): Response
    {
        return Response::json($this->procurement->locations(HospitalContext::fromRequest($request), $request->queryAll()));
    }

    public function createLocation(Request $request): Response
    {
        return Response::json($this->procurement->createLocation(HospitalContext::fromRequest($request), $request->all()), 201);
    }

    public function updateLocation(Request $request, string $id): Response
    {
        return Response::json($this->procurement->updateLocation(HospitalContext::fromRequest($request), $id, $request->all()));
    }

    public function purchaseOrders(Request $request): Response
    {
        return Response::json($this->procurement->purchaseOrders(HospitalContext::fromRequest($request), $request->queryAll()));
    }

    public function showPurchaseOrder(Request $request, string $id): Response
    {
        return Response::json($this->procurement->showPurchaseOrder(HospitalContext::fromRequest($request), $id));
    }

    public function createPurchaseOrder(Request $request): Response
    {
        return Response::json($this->procurement->createPurchaseOrder(HospitalContext::fromRequest($request), $request->all()), 201);
    }

    public function updatePurchaseOrder(Request $request, string $id): Response
    {
        return Response::json($this->procurement->updatePurchaseOrder(HospitalContext::fromRequest($request), $id, $request->all()));
    }

    public function submitPurchaseOrder(Request $request, string $id): Response
    {
        return Response::json($this->procurement->submitPurchaseOrder(HospitalContext::fromRequest($request), $id, $request->all()));
    }

    public function approvePurchaseOrder(Request $request, string $id): Response
    {
        return Response::json($this->procurement->approvePurchaseOrder(HospitalContext::fromRequest($request), $id, $request->all()));
    }

    public function receiveDelivery(Request $request, string $id): Response
    {
        return Response::json($this->procurement->receiveDelivery(HospitalContext::fromRequest($request), $id, $request->all()), 201);
    }

    public function cancelPurchaseOrder(Request $request, string $id): Response
    {
        return Response::json($this->procurement->cancelPurchaseOrder(HospitalContext::fromRequest($request), $id, $request->all()));
    }

    public function batchesOf(Request $request, string $id): Response
    {
        return Response::json($this->procurement->batchesOf(HospitalContext::fromRequest($request), $id, $request->queryAll()));
    }

    public function expiring(Request $request): Response
    {
        return Response::json($this->procurement->expiring(HospitalContext::fromRequest($request), $request->queryAll()));
    }

    public function quarantineBatch(Request $request, string $id): Response
    {
        return Response::json($this->procurement->quarantineBatch(HospitalContext::fromRequest($request), $id, $request->all()));
    }

    public function transfers(Request $request): Response
    {
        return Response::json($this->procurement->transfers(HospitalContext::fromRequest($request), $request->queryAll()));
    }

    public function showTransfer(Request $request, string $id): Response
    {
        return Response::json($this->procurement->showTransfer(HospitalContext::fromRequest($request), $id));
    }

    public function requestTransfer(Request $request): Response
    {
        return Response::json($this->procurement->requestTransfer(HospitalContext::fromRequest($request), $request->all()), 201);
    }

    public function approveTransfer(Request $request, string $id): Response
    {
        return Response::json($this->procurement->approveTransfer(HospitalContext::fromRequest($request), $id, $request->all()));
    }

    public function dispatchTransfer(Request $request, string $id): Response
    {
        return Response::json($this->procurement->dispatchTransfer(HospitalContext::fromRequest($request), $id, $request->all()));
    }

    public function acknowledgeTransfer(Request $request, string $id): Response
    {
        return Response::json($this->procurement->acknowledgeTransfer(HospitalContext::fromRequest($request), $id, $request->all()));
    }

    public function cancelTransfer(Request $request, string $id): Response
    {
        return Response::json($this->procurement->cancelTransfer(HospitalContext::fromRequest($request), $id, $request->all()));
    }

    public function stockCounts(Request $request): Response
    {
        return Response::json($this->procurement->stockCounts(HospitalContext::fromRequest($request), $request->queryAll()));
    }

    public function showStockCount(Request $request, string $id): Response
    {
        return Response::json($this->procurement->showStockCount(HospitalContext::fromRequest($request), $id));
    }

    public function startStockCount(Request $request): Response
    {
        return Response::json($this->procurement->startStockCount(HospitalContext::fromRequest($request), $request->all()), 201);
    }

    public function recordCount(Request $request, string $id): Response
    {
        return Response::json($this->procurement->recordCount(HospitalContext::fromRequest($request), $id, $request->all()));
    }

    public function approveStockCount(Request $request, string $id): Response
    {
        return Response::json($this->procurement->approveStockCount(HospitalContext::fromRequest($request), $id, $request->all()));
    }
}
