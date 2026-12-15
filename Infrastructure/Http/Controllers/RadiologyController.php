<?php

declare(strict_types=1);

namespace Plugins\Hospital\Infrastructure\Http\Controllers;

use AlfacodeTeam\PhpServicePlatform\Kernel\Http\Request;
use AlfacodeTeam\PhpServicePlatform\Kernel\Http\Response;
use Plugins\Hospital\API\Contracts\RadiologyServiceContract;
use Plugins\Hospital\Application\Context\HospitalContext;

/** Imaging — modalities, requests, the worklist, performance and reports. */
final class RadiologyController
{
    public function __construct(
        private readonly RadiologyServiceContract $radiology,
    ) {
    }

    public function modalities(Request $request): Response
    {
        return Response::json($this->radiology->listModalities(HospitalContext::fromRequest($request), $request->queryAll()));
    }

    public function showModality(Request $request, string $id): Response
    {
        return Response::json($this->radiology->showModality(HospitalContext::fromRequest($request), $id));
    }

    public function storeModality(Request $request): Response
    {
        return Response::json($this->radiology->createModality(HospitalContext::fromRequest($request), $request->all()), 201);
    }

    public function updateModality(Request $request, string $id): Response
    {
        return Response::json($this->radiology->updateModality(HospitalContext::fromRequest($request), $id, $request->all()));
    }

    public function deactivateModality(Request $request, string $id): Response
    {
        return Response::json($this->radiology->setModalityActive(HospitalContext::fromRequest($request), $id, false, $request->all()));
    }

    public function activateModality(Request $request, string $id): Response
    {
        return Response::json($this->radiology->setModalityActive(HospitalContext::fromRequest($request), $id, true, $request->all()));
    }

    public function orders(Request $request): Response
    {
        return Response::json($this->radiology->listOrders(HospitalContext::fromRequest($request), $request->queryAll()));
    }

    public function showOrder(Request $request, string $id): Response
    {
        return Response::json($this->radiology->showOrder(HospitalContext::fromRequest($request), $id));
    }

    public function worklist(Request $request): Response
    {
        return Response::json($this->radiology->worklist(HospitalContext::fromRequest($request)));
    }

    public function raise(Request $request, string $id): Response
    {
        return Response::json($this->radiology->raise(HospitalContext::fromRequest($request), $id, $request->all()), 201);
    }

    public function reschedule(Request $request, string $id): Response
    {
        return Response::json($this->radiology->reschedule(HospitalContext::fromRequest($request), $id, $request->all()));
    }

    public function cancel(Request $request, string $id): Response
    {
        return Response::json($this->radiology->cancel(HospitalContext::fromRequest($request), $id, $request->all()));
    }

    public function voidOrder(Request $request, string $id): Response
    {
        $this->radiology->voidOrder(HospitalContext::fromRequest($request), $id, $request->all());

        return Response::json(['voided' => true]);
    }

    public function perform(Request $request, string $id): Response
    {
        return Response::json($this->radiology->perform(HospitalContext::fromRequest($request), $id, $request->all()));
    }

    public function report(Request $request, string $id): Response
    {
        return Response::json($this->radiology->report(HospitalContext::fromRequest($request), $id, $request->all()), 201);
    }

    public function amendReport(Request $request, string $id): Response
    {
        return Response::json($this->radiology->amendReport(HospitalContext::fromRequest($request), $id, $request->all()), 201);
    }
}
