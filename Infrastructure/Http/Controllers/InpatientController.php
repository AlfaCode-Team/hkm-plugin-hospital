<?php

declare(strict_types=1);

namespace Plugins\Hospital\Infrastructure\Http\Controllers;

use AlfacodeTeam\PhpServicePlatform\Kernel\Http\Request;
use AlfacodeTeam\PhpServicePlatform\Kernel\Http\Response;
use Plugins\Hospital\API\Contracts\InpatientServiceContract;
use Plugins\Hospital\Application\Context\HospitalContext;

/** The ward: beds, admissions, nursing rounds and the medication record. */
final class InpatientController
{
    public function __construct(
        private readonly InpatientServiceContract $inpatient,
    ) {
    }

    public function wards(Request $request): Response
    {
        return Response::json($this->inpatient->wards(HospitalContext::fromRequest($request), $request->queryAll()));
    }

    public function createWard(Request $request): Response
    {
        return Response::json($this->inpatient->createWard(HospitalContext::fromRequest($request), $request->all()), 201);
    }

    public function updateWard(Request $request, string $id): Response
    {
        return Response::json($this->inpatient->updateWard(HospitalContext::fromRequest($request), $id, $request->all()));
    }

    public function beds(Request $request): Response
    {
        return Response::json($this->inpatient->beds(HospitalContext::fromRequest($request), $request->queryAll()));
    }

    public function createBed(Request $request): Response
    {
        return Response::json($this->inpatient->createBed(HospitalContext::fromRequest($request), $request->all()), 201);
    }

    public function updateBed(Request $request, string $id): Response
    {
        return Response::json($this->inpatient->updateBed(HospitalContext::fromRequest($request), $id, $request->all()));
    }

    public function board(Request $request): Response
    {
        return Response::json($this->inpatient->board(HospitalContext::fromRequest($request), $request->queryAll()));
    }

    public function admissions(Request $request): Response
    {
        return Response::json($this->inpatient->admissions(HospitalContext::fromRequest($request), $request->queryAll()));
    }

    public function admit(Request $request): Response
    {
        return Response::json($this->inpatient->admit(HospitalContext::fromRequest($request), $request->all()), 201);
    }

    public function show(Request $request, string $id): Response
    {
        return Response::json($this->inpatient->show(HospitalContext::fromRequest($request), $id));
    }

    public function transferBed(Request $request, string $id): Response
    {
        return Response::json($this->inpatient->transferBed(HospitalContext::fromRequest($request), $id, $request->all()));
    }

    public function discharge(Request $request, string $id): Response
    {
        return Response::json($this->inpatient->discharge(HospitalContext::fromRequest($request), $id, $request->all()));
    }

    public function rounds(Request $request, string $id): Response
    {
        return Response::json($this->inpatient->rounds(HospitalContext::fromRequest($request), $id, $request->queryAll()));
    }

    public function recordRound(Request $request, string $id): Response
    {
        return Response::json($this->inpatient->recordRound(HospitalContext::fromRequest($request), $id, $request->all()), 201);
    }

    public function handover(Request $request): Response
    {
        return Response::json($this->inpatient->handover(HospitalContext::fromRequest($request), $request->queryAll()));
    }

    public function doses(Request $request): Response
    {
        return Response::json($this->inpatient->doses(HospitalContext::fromRequest($request), $request->queryAll()));
    }

    public function scheduleDoses(Request $request, string $id): Response
    {
        return Response::json($this->inpatient->scheduleDoses(HospitalContext::fromRequest($request), $id, $request->all()), 201);
    }

    public function recordDose(Request $request, string $id): Response
    {
        return Response::json($this->inpatient->recordDose(HospitalContext::fromRequest($request), $id, $request->all()));
    }

    public function doseBalances(Request $request, string $id): Response
    {
        return Response::json($this->inpatient->doseBalances(HospitalContext::fromRequest($request), $id));
    }
}
