<?php

declare(strict_types=1);

namespace Plugins\Hospital\Infrastructure\Http\Controllers;

use AlfacodeTeam\PhpServicePlatform\Kernel\Http\Request;
use AlfacodeTeam\PhpServicePlatform\Kernel\Http\Response;
use Plugins\Hospital\API\Contracts\AdminServiceContract;
use Plugins\Hospital\Application\Context\HospitalContext;

/** SRS 5.11 and 5.12. */
final class AdminController
{
    public function __construct(
        private readonly AdminServiceContract $admin,
    ) {
    }

    public function users(Request $request): Response
    {
        return Response::json($this->admin->users(HospitalContext::fromRequest($request)));
    }

    public function createUser(Request $request): Response
    {
        return Response::json($this->admin->createUser(HospitalContext::fromRequest($request), $request->all()), 201);
    }

    public function updateUser(Request $request, string $id): Response
    {
        return Response::json($this->admin->updateUser(HospitalContext::fromRequest($request), $id, $request->all()));
    }

    public function resetPassword(Request $request, string $id): Response
    {
        return Response::json($this->admin->resetPassword(HospitalContext::fromRequest($request), $id, $request->all()));
    }

    public function unlockUser(Request $request, string $id): Response
    {
        return Response::json($this->admin->unlockUser(HospitalContext::fromRequest($request), $id));
    }

    public function settings(Request $request): Response
    {
        return Response::json($this->admin->settings(HospitalContext::fromRequest($request)));
    }

    public function saveSettings(Request $request): Response
    {
        return Response::json($this->admin->saveSettings(HospitalContext::fromRequest($request), $request->all()));
    }

    public function branches(Request $request): Response
    {
        return Response::json($this->admin->branches(HospitalContext::fromRequest($request)));
    }

    public function createBranch(Request $request): Response
    {
        return Response::json($this->admin->createBranch(HospitalContext::fromRequest($request), $request->all()), 201);
    }

    public function updateBranch(Request $request, string $id): Response
    {
        return Response::json($this->admin->updateBranch(HospitalContext::fromRequest($request), $id, $request->all()));
    }

    public function issueBranchSyncKey(Request $request, string $id): Response
    {
        return Response::json($this->admin->issueBranchSyncKey(HospitalContext::fromRequest($request), $id));
    }

    public function auditLog(Request $request): Response
    {
        return Response::json($this->admin->auditLog(HospitalContext::fromRequest($request), $request->queryAll()));
    }

    public function notifications(Request $request): Response
    {
        return Response::json($this->admin->notifications(HospitalContext::fromRequest($request)));
    }

    public function markNotificationRead(Request $request, string $id): Response
    {
        $this->admin->markNotificationRead(HospitalContext::fromRequest($request), $id);

        return Response::noContent();
    }
}
