<?php

declare(strict_types=1);

namespace Plugins\Hospital\Infrastructure\Http\Controllers;

use AlfacodeTeam\PhpServicePlatform\Kernel\Http\Request;
use AlfacodeTeam\PhpServicePlatform\Kernel\Http\Response;
use Plugins\Hospital\API\Contracts\PackageServiceContract;
use Plugins\Hospital\Application\Context\HospitalContext;

/** Packages: paid once, consumed over months. */
final class PackageController
{
    public function __construct(
        private readonly PackageServiceContract $packages,
    ) {
    }

    public function index(Request $request): Response
    {
        return Response::json($this->packages->packages(HospitalContext::fromRequest($request), $request->queryAll()));
    }

    public function show(Request $request, string $id): Response
    {
        return Response::json($this->packages->showPackage(HospitalContext::fromRequest($request), $id));
    }

    public function create(Request $request): Response
    {
        return Response::json($this->packages->createPackage(HospitalContext::fromRequest($request), $request->all()), 201);
    }

    public function update(Request $request, string $id): Response
    {
        return Response::json($this->packages->updatePackage(HospitalContext::fromRequest($request), $id, $request->all()));
    }

    public function patientPackages(Request $request): Response
    {
        return Response::json($this->packages->patientPackages(HospitalContext::fromRequest($request), $request->queryAll()));
    }

    public function showPatientPackage(Request $request, string $id): Response
    {
        return Response::json($this->packages->showPatientPackage(HospitalContext::fromRequest($request), $id));
    }

    public function sell(Request $request): Response
    {
        return Response::json($this->packages->sell(HospitalContext::fromRequest($request), $request->all()), 201);
    }

    public function coverFor(Request $request, string $id): Response
    {
        return Response::json($this->packages->coverFor(HospitalContext::fromRequest($request), $id));
    }

    public function consume(Request $request, string $id): Response
    {
        return Response::json($this->packages->consume(HospitalContext::fromRequest($request), $id, $request->all()), 201);
    }

    public function exitPackage(Request $request, string $id): Response
    {
        return Response::json($this->packages->exit(HospitalContext::fromRequest($request), $id, $request->all()));
    }
}
