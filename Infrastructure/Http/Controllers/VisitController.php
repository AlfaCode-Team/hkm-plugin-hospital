<?php

declare(strict_types=1);

namespace Plugins\Hospital\Infrastructure\Http\Controllers;

use AlfacodeTeam\PhpServicePlatform\Kernel\Http\Request;
use AlfacodeTeam\PhpServicePlatform\Kernel\Http\Response;
use Plugins\Hospital\API\Contracts\VisitServiceContract;
use Plugins\Hospital\Application\Context\HospitalContext;

/** SRS 4, 5.2, 5.3, 5.5. */
final class VisitController
{
    public function __construct(
        private readonly VisitServiceContract $visits,
    ) {
    }

    public function index(Request $request): Response
    {
        return Response::json($this->visits->search(HospitalContext::fromRequest($request), $request->queryAll()));
    }

    public function show(Request $request, string $id): Response
    {
        return Response::json($this->visits->show(HospitalContext::fromRequest($request), $id));
    }

    public function store(Request $request): Response
    {
        return Response::json($this->visits->open(HospitalContext::fromRequest($request), $request->all()), 201);
    }

    public function move(Request $request, string $id): Response
    {
        return Response::json($this->visits->moveTo(HospitalContext::fromRequest($request), $id, $request->all()));
    }

    public function queue(Request $request, string $queue): Response
    {
        return Response::json($this->visits->queue(HospitalContext::fromRequest($request), $queue));
    }

    public function queueCounts(Request $request): Response
    {
        return Response::json($this->visits->queueCounts(HospitalContext::fromRequest($request)));
    }

    public function doctors(Request $request): Response
    {
        return Response::json($this->visits->doctors(HospitalContext::fromRequest($request)));
    }

    public function consultationFees(Request $request): Response
    {
        return Response::json($this->visits->consultationFees(HospitalContext::fromRequest($request)));
    }

    public function orderableLabTests(Request $request): Response
    {
        return Response::json($this->visits->orderableLabTests(HospitalContext::fromRequest($request)));
    }

    public function orderableProcedures(Request $request): Response
    {
        return Response::json($this->visits->orderableProcedures(HospitalContext::fromRequest($request)));
    }

    public function orderableServices(Request $request): Response
    {
        return Response::json($this->visits->orderableServices(HospitalContext::fromRequest($request)));
    }

    public function recordVitals(Request $request, string $id): Response
    {
        return Response::json($this->visits->recordVitals(HospitalContext::fromRequest($request), $id, $request->all()), 201);
    }

    public function saveConsultation(Request $request, string $id): Response
    {
        return Response::json($this->visits->saveConsultation(HospitalContext::fromRequest($request), $id, $request->all()));
    }

    public function orderLabTests(Request $request, string $id): Response
    {
        return Response::json($this->visits->orderLabTests(HospitalContext::fromRequest($request), $id, $request->all()), 201);
    }

    public function orderProcedures(Request $request, string $id): Response
    {
        return Response::json($this->visits->orderProcedures(HospitalContext::fromRequest($request), $id, $request->all()), 201);
    }

    public function prescribe(Request $request, string $id): Response
    {
        return Response::json($this->visits->prescribe(HospitalContext::fromRequest($request), $id, $request->all()), 201);
    }

    public function chargeServices(Request $request, string $id): Response
    {
        return Response::json($this->visits->chargeServices(HospitalContext::fromRequest($request), $id, $request->all()));
    }

    public function procedureQueue(Request $request): Response
    {
        return Response::json($this->visits->procedureQueue(HospitalContext::fromRequest($request)));
    }

    public function performProcedure(Request $request, string $id): Response
    {
        return Response::json($this->visits->performProcedure(HospitalContext::fromRequest($request), $id, $request->all()));
    }
}
