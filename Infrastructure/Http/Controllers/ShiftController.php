<?php

declare(strict_types=1);

namespace Plugins\Hospital\Infrastructure\Http\Controllers;

use AlfacodeTeam\PhpServicePlatform\Kernel\Http\Request;
use AlfacodeTeam\PhpServicePlatform\Kernel\Http\Response;
use Plugins\Hospital\API\Contracts\ShiftServiceContract;
use Plugins\Hospital\Application\Context\HospitalContext;

/** SRS 3.3 and 5.10. */
final class ShiftController
{
    public function __construct(
        private readonly ShiftServiceContract $shifts,
    ) {
    }

    public function open(Request $request): Response
    {
        return Response::json($this->shifts->open(HospitalContext::fromRequest($request), $request->all()), 201);
    }

    public function close(Request $request): Response
    {
        return Response::json($this->shifts->close(HospitalContext::fromRequest($request), $request->all()));
    }

    public function current(Request $request): Response
    {
        return Response::json($this->shifts->current(HospitalContext::fromRequest($request)));
    }

    public function openTills(Request $request): Response
    {
        return Response::json($this->shifts->openTills(HospitalContext::fromRequest($request)));
    }

    public function extend(Request $request): Response
    {
        return Response::json($this->shifts->extend(HospitalContext::fromRequest($request), $request->all()));
    }

    public function index(Request $request): Response
    {
        return Response::json($this->shifts->history(HospitalContext::fromRequest($request), $request->queryAll()));
    }

    public function recordExpense(Request $request): Response
    {
        return Response::json($this->shifts->recordExpense(HospitalContext::fromRequest($request), $request->all()), 201);
    }

    public function expenses(Request $request): Response
    {
        return Response::json($this->shifts->expenses(HospitalContext::fromRequest($request), $request->queryAll()));
    }

    public function voidExpense(Request $request, string $id): Response
    {
        $this->shifts->voidExpense(HospitalContext::fromRequest($request), $id, $request->all());

        return Response::noContent();
    }
}
