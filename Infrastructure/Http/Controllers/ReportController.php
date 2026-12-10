<?php

declare(strict_types=1);

namespace Plugins\Hospital\Infrastructure\Http\Controllers;

use AlfacodeTeam\PhpServicePlatform\Kernel\Http\Request;
use AlfacodeTeam\PhpServicePlatform\Kernel\Http\Response;
use Plugins\Hospital\API\Contracts\ReportServiceContract;
use Plugins\Hospital\Application\Context\HospitalContext;

/** SRS 8.2 and 8.3. */
final class ReportController
{
    public function __construct(
        private readonly ReportServiceContract $reports,
    ) {
    }

    public function index(Request $request): Response
    {
        return Response::json(['reports' => $this->reports->available()]);
    }

    public function run(Request $request, string $name): Response
    {
        return Response::json($this->reports->run(HospitalContext::fromRequest($request), $name, $request->queryAll()));
    }

    public function dashboard(Request $request): Response
    {
        return Response::json($this->reports->dashboard(HospitalContext::fromRequest($request), $request->queryAll()));
    }
}
