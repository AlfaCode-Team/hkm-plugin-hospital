<?php

declare(strict_types=1);

namespace Plugins\Hospital\Infrastructure\Http\Controllers;

use AlfacodeTeam\PhpServicePlatform\Kernel\Http\Request;
use AlfacodeTeam\PhpServicePlatform\Kernel\Http\Response;
use Plugins\Hospital\API\Contracts\LabServiceContract;
use Plugins\Hospital\Application\Context\HospitalContext;

/** SRS 5.4. */
final class LabController
{
    public function __construct(
        private readonly LabServiceContract $lab,
    ) {
    }

    public function queue(Request $request): Response
    {
        return Response::json($this->lab->queue(HospitalContext::fromRequest($request), $request->queryAll()));
    }

    public function show(Request $request, string $id): Response
    {
        return Response::json($this->lab->show(HospitalContext::fromRequest($request), $id));
    }

    public function collect(Request $request, string $id): Response
    {
        return Response::json($this->lab->collect(HospitalContext::fromRequest($request), $id));
    }

    public function enterResults(Request $request, string $id): Response
    {
        return Response::json($this->lab->enterResults(HospitalContext::fromRequest($request), $id, $request->all()));
    }

    public function resultSheet(Request $request, string $id): Response
    {
        return Response::json($this->lab->resultSheet(HospitalContext::fromRequest($request), $id));
    }
}
