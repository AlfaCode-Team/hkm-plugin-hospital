<?php

declare(strict_types=1);

namespace Plugins\Hospital\Infrastructure\Http\Controllers;

use AlfacodeTeam\PhpServicePlatform\Kernel\Http\Request;
use AlfacodeTeam\PhpServicePlatform\Kernel\Http\Response;
use Plugins\Hospital\API\Contracts\CommsServiceContract;
use Plugins\Hospital\Application\Context\HospitalContext;

/** The messenger, the notice board, reminders and the SMS queue. */
final class CommsController
{
    public function __construct(
        private readonly CommsServiceContract $comms,
    ) {
    }

    public function inbox(Request $request): Response
    {
        return Response::json($this->comms->inbox(HospitalContext::fromRequest($request), $request->queryAll()));
    }

    public function outbox(Request $request): Response
    {
        return Response::json($this->comms->outbox(HospitalContext::fromRequest($request), $request->queryAll()));
    }

    public function send(Request $request): Response
    {
        return Response::json($this->comms->send(HospitalContext::fromRequest($request), $request->all()), 201);
    }

    public function markRead(Request $request, string $id): Response
    {
        $this->comms->markRead(HospitalContext::fromRequest($request), $id);

        return Response::empty(204);
    }

    public function notices(Request $request): Response
    {
        return Response::json($this->comms->notices(HospitalContext::fromRequest($request), $request->queryAll()));
    }

    public function postNotice(Request $request): Response
    {
        return Response::json($this->comms->postNotice(HospitalContext::fromRequest($request), $request->all()), 201);
    }

    public function removeNotice(Request $request, string $id): Response
    {
        $this->comms->removeNotice(HospitalContext::fromRequest($request), $id, $request->all());

        return Response::empty(204);
    }

    public function reminders(Request $request): Response
    {
        return Response::json($this->comms->reminders(HospitalContext::fromRequest($request), $request->queryAll()));
    }

    public function setReminder(Request $request): Response
    {
        return Response::json($this->comms->setReminder(HospitalContext::fromRequest($request), $request->all()), 201);
    }

    public function completeReminder(Request $request, string $id): Response
    {
        return Response::json($this->comms->completeReminder(HospitalContext::fromRequest($request), $id));
    }

    public function smsLog(Request $request): Response
    {
        return Response::json($this->comms->smsLog(HospitalContext::fromRequest($request), $request->queryAll()));
    }

    public function queueSms(Request $request): Response
    {
        return Response::json($this->comms->queueSms(HospitalContext::fromRequest($request), $request->all()), 201);
    }

    public function dueSms(Request $request): Response
    {
        return Response::json($this->comms->dueSms(HospitalContext::fromRequest($request), $request->queryAll()));
    }

    public function recordSmsResult(Request $request, string $id): Response
    {
        return Response::json($this->comms->recordSmsResult(HospitalContext::fromRequest($request), $id, $request->all()));
    }
}
