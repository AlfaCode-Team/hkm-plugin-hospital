<?php

declare(strict_types=1);

namespace Plugins\Hospital\Infrastructure\Http\Controllers;

use AlfacodeTeam\PhpServicePlatform\Kernel\Http\Request;
use AlfacodeTeam\PhpServicePlatform\Kernel\Http\Response;
use Plugins\Hospital\API\Contracts\ScheduleServiceContract;
use Plugins\Hospital\Application\Context\HospitalContext;

/** The diary, the recall list, the rota and leave. */
final class ScheduleController
{
    public function __construct(
        private readonly ScheduleServiceContract $schedule,
    ) {
    }

    public function appointments(Request $request): Response
    {
        return Response::json($this->schedule->appointments(HospitalContext::fromRequest($request), $request->queryAll()));
    }

    public function showAppointment(Request $request, string $id): Response
    {
        return Response::json($this->schedule->showAppointment(HospitalContext::fromRequest($request), $id));
    }

    public function book(Request $request): Response
    {
        return Response::json($this->schedule->book(HospitalContext::fromRequest($request), $request->all()), 201);
    }

    public function reschedule(Request $request, string $id): Response
    {
        return Response::json($this->schedule->reschedule(HospitalContext::fromRequest($request), $id, $request->all()));
    }

    public function cancel(Request $request, string $id): Response
    {
        return Response::json($this->schedule->cancelAppointment(HospitalContext::fromRequest($request), $id, $request->all()));
    }

    public function arrive(Request $request, string $id): Response
    {
        return Response::json($this->schedule->arrive(HospitalContext::fromRequest($request), $id, $request->all()), 201);
    }

    public function sweepNoShows(Request $request): Response
    {
        return Response::json($this->schedule->sweepNoShows(HospitalContext::fromRequest($request), $request->all()));
    }

    public function followups(Request $request): Response
    {
        return Response::json($this->schedule->followups(HospitalContext::fromRequest($request), $request->queryAll()));
    }

    public function recordFollowup(Request $request): Response
    {
        return Response::json($this->schedule->recordFollowup(HospitalContext::fromRequest($request), $request->all()), 201);
    }

    public function closeFollowup(Request $request, string $id): Response
    {
        return Response::json($this->schedule->closeFollowup(HospitalContext::fromRequest($request), $id, $request->all()));
    }

    public function rota(Request $request): Response
    {
        return Response::json($this->schedule->rota(HospitalContext::fromRequest($request), $request->queryAll()));
    }

    public function addRotaLine(Request $request): Response
    {
        return Response::json($this->schedule->addRotaLine(HospitalContext::fromRequest($request), $request->all()), 201);
    }

    public function removeRotaLine(Request $request, string $id): Response
    {
        $this->schedule->removeRotaLine(HospitalContext::fromRequest($request), $id, $request->all());

        return Response::empty(204);
    }

    public function leaveRequests(Request $request): Response
    {
        return Response::json($this->schedule->leaveRequests(HospitalContext::fromRequest($request), $request->queryAll()));
    }

    public function applyForLeave(Request $request): Response
    {
        return Response::json($this->schedule->applyForLeave(HospitalContext::fromRequest($request), $request->all()), 201);
    }

    public function decideLeave(Request $request, string $id): Response
    {
        return Response::json($this->schedule->decideLeave(HospitalContext::fromRequest($request), $id, $request->all()));
    }
}
