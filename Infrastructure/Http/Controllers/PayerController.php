<?php

declare(strict_types=1);

namespace Plugins\Hospital\Infrastructure\Http\Controllers;

use AlfacodeTeam\PhpServicePlatform\Kernel\Http\Request;
use AlfacodeTeam\PhpServicePlatform\Kernel\Http\Response;
use Plugins\Hospital\API\Contracts\PayerServiceContract;
use Plugins\Hospital\Application\Context\HospitalContext;

/** Companies, insurers, schemes, claims and the invoices sent to them. */
final class PayerController
{
    public function __construct(
        private readonly PayerServiceContract $payers,
    ) {
    }

    public function index(Request $request): Response
    {
        return Response::json($this->payers->payers(HospitalContext::fromRequest($request), $request->queryAll()));
    }

    public function create(Request $request): Response
    {
        return Response::json($this->payers->createPayer(HospitalContext::fromRequest($request), $request->all()), 201);
    }

    public function update(Request $request, string $id): Response
    {
        return Response::json($this->payers->updatePayer(HospitalContext::fromRequest($request), $id, $request->all()));
    }

    public function show(Request $request, string $id): Response
    {
        return Response::json($this->payers->showPayer(HospitalContext::fromRequest($request), $id));
    }

    public function createScheme(Request $request): Response
    {
        return Response::json($this->payers->createScheme(HospitalContext::fromRequest($request), $request->all()), 201);
    }

    public function updateScheme(Request $request, string $id): Response
    {
        return Response::json($this->payers->updateScheme(HospitalContext::fromRequest($request), $id, $request->all()));
    }

    public function members(Request $request): Response
    {
        return Response::json($this->payers->members(HospitalContext::fromRequest($request), $request->queryAll()));
    }

    public function registerMember(Request $request): Response
    {
        return Response::json($this->payers->registerMember(HospitalContext::fromRequest($request), $request->all()), 201);
    }

    public function updateMember(Request $request, string $id): Response
    {
        return Response::json($this->payers->updateMember(HospitalContext::fromRequest($request), $id, $request->all()));
    }

    public function coverFor(Request $request, string $id): Response
    {
        return Response::json($this->payers->coverFor(HospitalContext::fromRequest($request), $id));
    }

    public function preauthorizations(Request $request): Response
    {
        return Response::json($this->payers->preauthorizations(HospitalContext::fromRequest($request), $request->queryAll()));
    }

    public function requestPreauth(Request $request): Response
    {
        return Response::json($this->payers->requestPreauth(HospitalContext::fromRequest($request), $request->all()), 201);
    }

    public function decidePreauth(Request $request, string $id): Response
    {
        return Response::json($this->payers->decidePreauth(HospitalContext::fromRequest($request), $id, $request->all()));
    }

    public function quote(Request $request, string $id): Response
    {
        return Response::json($this->payers->quote(
            HospitalContext::fromRequest($request),
            $id,
            (string) $request->query('member_id', ''),
        ));
    }

    public function attach(Request $request, string $id): Response
    {
        return Response::json($this->payers->attachToBill(HospitalContext::fromRequest($request), $id, $request->all()), 201);
    }

    public function detach(Request $request, string $id): Response
    {
        return Response::json($this->payers->detachFromBill(HospitalContext::fromRequest($request), $id, $request->all()));
    }

    public function claims(Request $request): Response
    {
        return Response::json($this->payers->claims(HospitalContext::fromRequest($request), $request->queryAll()));
    }

    public function showClaim(Request $request, string $id): Response
    {
        return Response::json($this->payers->showClaim(HospitalContext::fromRequest($request), $id));
    }

    public function submitClaim(Request $request, string $id): Response
    {
        return Response::json($this->payers->submitClaim(HospitalContext::fromRequest($request), $id, $request->all()));
    }

    public function decideClaim(Request $request, string $id): Response
    {
        return Response::json($this->payers->decideClaim(HospitalContext::fromRequest($request), $id, $request->all()));
    }

    public function generateInvoice(Request $request): Response
    {
        return Response::json($this->payers->generateInvoice(HospitalContext::fromRequest($request), $request->all()), 201);
    }

    public function invoices(Request $request): Response
    {
        return Response::json($this->payers->invoices(HospitalContext::fromRequest($request), $request->queryAll()));
    }

    public function showInvoice(Request $request, string $id): Response
    {
        return Response::json($this->payers->showInvoice(HospitalContext::fromRequest($request), $id));
    }

    public function recordInvoicePayment(Request $request, string $id): Response
    {
        return Response::json($this->payers->recordInvoicePayment(HospitalContext::fromRequest($request), $id, $request->all()));
    }

    public function balances(Request $request): Response
    {
        return Response::json($this->payers->balances(HospitalContext::fromRequest($request)));
    }

    public function claimForm(Request $request, string $id): Response
    {
        return Response::json($this->payers->claimForm(HospitalContext::fromRequest($request), $id));
    }
}
