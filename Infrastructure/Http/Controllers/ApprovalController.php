<?php

declare(strict_types=1);

namespace Plugins\Hospital\Infrastructure\Http\Controllers;

use AlfacodeTeam\PhpServicePlatform\Kernel\Http\Request;
use AlfacodeTeam\PhpServicePlatform\Kernel\Http\Response;
use Plugins\Hospital\API\Contracts\ApprovalServiceContract;
use Plugins\Hospital\Application\Context\HospitalContext;

/** The approvals desk, and temporary access. */
final class ApprovalController
{
    public function __construct(
        private readonly ApprovalServiceContract $approvals,
    ) {
    }

    public function index(Request $request): Response
    {
        return Response::json($this->approvals->requests(HospitalContext::fromRequest($request), $request->queryAll()));
    }

    public function show(Request $request, string $id): Response
    {
        return Response::json($this->approvals->show(HospitalContext::fromRequest($request), $id));
    }

    public function create(Request $request): Response
    {
        return Response::json($this->approvals->request(HospitalContext::fromRequest($request), $request->all()), 201);
    }

    public function decide(Request $request, string $id): Response
    {
        return Response::json($this->approvals->decide(HospitalContext::fromRequest($request), $id, $request->all()));
    }

    public function grants(Request $request): Response
    {
        return Response::json($this->approvals->grants(HospitalContext::fromRequest($request), $request->queryAll()));
    }

    public function grantAccess(Request $request): Response
    {
        return Response::json($this->approvals->grantAccess(HospitalContext::fromRequest($request), $request->all()), 201);
    }

    public function revokeAccess(Request $request, string $id): Response
    {
        return Response::json($this->approvals->revokeAccess(HospitalContext::fromRequest($request), $id, $request->all()));
    }
}
