<?php

declare(strict_types=1);

namespace Plugins\Hospital\Infrastructure\Http\Controllers;

use AlfacodeTeam\PhpServicePlatform\Kernel\Http\Request;
use AlfacodeTeam\PhpServicePlatform\Kernel\Http\Response;
use Plugins\Hospital\API\Contracts\PatientServiceContract;
use Plugins\Hospital\Application\Context\HospitalContext;

/** SRS 5.1. */
final class PatientController
{
    public function __construct(
        private readonly PatientServiceContract $patients,
    ) {
    }

    public function index(Request $request): Response
    {
        return Response::json($this->patients->search(HospitalContext::fromRequest($request), $request->queryAll()));
    }

    public function show(Request $request, string $id): Response
    {
        return Response::json($this->patients->find(HospitalContext::fromRequest($request), $id));
    }

    public function store(Request $request): Response
    {
        return Response::json($this->patients->register(HospitalContext::fromRequest($request), $request->all()), 201);
    }

    public function update(Request $request, string $id): Response
    {
        return Response::json($this->patients->update(HospitalContext::fromRequest($request), $id, $request->all()));
    }

    public function history(Request $request, string $id): Response
    {
        return Response::json($this->patients->history(HospitalContext::fromRequest($request), $id));
    }

    /** FR-1.3's warning, asked for as the desk types. */
    public function duplicates(Request $request): Response
    {
        return Response::json($this->patients->possibleDuplicates(HospitalContext::fromRequest($request), $request->queryAll()));
    }

    public function setPrivate(Request $request, string $id): Response
    {
        return Response::json($this->patients->setPrivate(HospitalContext::fromRequest($request), $id, $request->all()));
    }

    public function privatePatients(Request $request): Response
    {
        return Response::json($this->patients->privatePatients(HospitalContext::fromRequest($request), $request->queryAll()));
    }

    public function merge(Request $request, string $id): Response
    {
        return Response::json($this->patients->merge(HospitalContext::fromRequest($request), $id, $request->all()));
    }
}
