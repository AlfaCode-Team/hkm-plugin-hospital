<?php

declare(strict_types=1);

namespace Plugins\Hospital\Infrastructure\Http\Controllers;

use AlfacodeTeam\PhpServicePlatform\Kernel\Http\Request;
use AlfacodeTeam\PhpServicePlatform\Kernel\Http\Response;
use Plugins\Hospital\API\Contracts\BillingServiceContract;
use Plugins\Hospital\Application\Context\HospitalContext;

/** SRS 5.9. */
final class BillingController
{
    public function __construct(
        private readonly BillingServiceContract $billing,
    ) {
    }

    public function index(Request $request): Response
    {
        return Response::json($this->billing->listBills(HospitalContext::fromRequest($request), $request->queryAll()));
    }

    public function show(Request $request, string $id): Response
    {
        return Response::json($this->billing->show(HospitalContext::fromRequest($request), $id));
    }

    public function forVisit(Request $request, string $id): Response
    {
        return Response::json($this->billing->forVisit(HospitalContext::fromRequest($request), $id));
    }

    public function pay(Request $request, string $id): Response
    {
        return Response::json($this->billing->pay(HospitalContext::fromRequest($request), $id, $request->all()), 201);
    }

    public function invoice(Request $request, string $id): Response
    {
        return Response::json($this->billing->invoice(HospitalContext::fromRequest($request), $id));
    }

    public function recordPrint(Request $request): Response
    {
        return Response::json($this->billing->recordPrint(HospitalContext::fromRequest($request), $request->all()), 201);
    }

    public function receipt(Request $request, string $id): Response
    {
        return Response::json($this->billing->receipt(HospitalContext::fromRequest($request), $id));
    }

    public function voidBill(Request $request, string $id): Response
    {
        $this->billing->voidBill(HospitalContext::fromRequest($request), $id, $request->all());

        return Response::noContent();
    }

    public function writeOff(Request $request, string $id): Response
    {
        return Response::json($this->billing->writeOff(HospitalContext::fromRequest($request), $id, $request->all()));
    }

    public function release(Request $request, string $id): Response
    {
        return Response::json($this->billing->release(HospitalContext::fromRequest($request), $id, $request->all()));
    }

    public function voidPayment(Request $request, string $id): Response
    {
        $this->billing->voidPayment(HospitalContext::fromRequest($request), $id, $request->all());

        return Response::noContent();
    }

    public function debtors(Request $request): Response
    {
        return Response::json($this->billing->debtors(HospitalContext::fromRequest($request), $request->queryAll()));
    }

    public function closeVisit(Request $request, string $id): Response
    {
        return Response::json($this->billing->closeVisit(HospitalContext::fromRequest($request), $id, $request->all()));
    }

    public function gatePass(Request $request, string $id): Response
    {
        return Response::json($this->billing->gatePass(HospitalContext::fromRequest($request), $id));
    }
}
