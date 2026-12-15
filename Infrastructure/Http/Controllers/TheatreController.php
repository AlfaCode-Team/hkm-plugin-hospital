<?php

declare(strict_types=1);

namespace Plugins\Hospital\Infrastructure\Http\Controllers;

use AlfacodeTeam\PhpServicePlatform\Kernel\Http\Request;
use AlfacodeTeam\PhpServicePlatform\Kernel\Http\Response;
use Plugins\Hospital\API\Contracts\TheatreServiceContract;
use Plugins\Hospital\Application\Context\HospitalContext;

/** The operating theatre. Every action is DTO → service → Response. */
final class TheatreController
{
    public function __construct(
        private readonly TheatreServiceContract $theatre,
    ) {
    }

    public function theatres(Request $request): Response
    {
        return Response::json($this->theatre->theatres(HospitalContext::fromRequest($request), $request->queryAll()));
    }

    public function storeTheatre(Request $request): Response
    {
        return Response::json($this->theatre->createTheatre(HospitalContext::fromRequest($request), $request->all()), 201);
    }

    public function showTheatre(Request $request, string $id): Response
    {
        return Response::json($this->theatre->showTheatre(HospitalContext::fromRequest($request), $id));
    }

    public function updateTheatre(Request $request, string $id): Response
    {
        return Response::json($this->theatre->updateTheatre(HospitalContext::fromRequest($request), $id, $request->all()));
    }

    public function deactivateTheatre(Request $request, string $id): Response
    {
        return Response::json($this->theatre->setTheatreActive(HospitalContext::fromRequest($request), $id, false));
    }

    public function activateTheatre(Request $request, string $id): Response
    {
        return Response::json($this->theatre->setTheatreActive(HospitalContext::fromRequest($request), $id, true));
    }

    public function cases(Request $request): Response
    {
        return Response::json($this->theatre->cases(HospitalContext::fromRequest($request), $request->queryAll()));
    }

    public function book(Request $request): Response
    {
        return Response::json($this->theatre->book(HospitalContext::fromRequest($request), $request->all()), 201);
    }

    public function showCase(Request $request, string $id): Response
    {
        return Response::json($this->theatre->showCase(HospitalContext::fromRequest($request), $id));
    }

    public function updateCase(Request $request, string $id): Response
    {
        return Response::json($this->theatre->updateCase(HospitalContext::fromRequest($request), $id, $request->all()));
    }

    public function reschedule(Request $request, string $id): Response
    {
        return Response::json($this->theatre->reschedule(HospitalContext::fromRequest($request), $id, $request->all()));
    }

    public function postpone(Request $request, string $id): Response
    {
        return Response::json($this->theatre->postpone(HospitalContext::fromRequest($request), $id, $request->all()));
    }

    public function cancelCase(Request $request, string $id): Response
    {
        return Response::json($this->theatre->cancelCase(HospitalContext::fromRequest($request), $id, $request->all()));
    }

    public function advance(Request $request, string $id): Response
    {
        return Response::json($this->theatre->advance(HospitalContext::fromRequest($request), $id, $request->all()));
    }

    public function voidCase(Request $request, string $id): Response
    {
        return Response::json($this->theatre->voidCase(HospitalContext::fromRequest($request), $id, $request->all()));
    }

    public function consents(Request $request, string $id): Response
    {
        return Response::json($this->theatre->consents(HospitalContext::fromRequest($request), $id));
    }

    public function recordConsent(Request $request, string $id): Response
    {
        return Response::json($this->theatre->recordConsent(HospitalContext::fromRequest($request), $id, $request->all()), 201);
    }

    public function showConsent(Request $request, string $id): Response
    {
        return Response::json($this->theatre->showConsent(HospitalContext::fromRequest($request), $id));
    }

    public function updateConsent(Request $request, string $id): Response
    {
        return Response::json($this->theatre->updateConsent(HospitalContext::fromRequest($request), $id, $request->all()));
    }

    public function voidConsent(Request $request, string $id): Response
    {
        return Response::json($this->theatre->voidConsent(HospitalContext::fromRequest($request), $id, $request->all()));
    }

    public function checklists(Request $request, string $id): Response
    {
        return Response::json($this->theatre->checklists(HospitalContext::fromRequest($request), $id));
    }

    public function recordChecklistItem(Request $request, string $id): Response
    {
        return Response::json($this->theatre->recordChecklistItem(HospitalContext::fromRequest($request), $id, $request->all()), 201);
    }

    public function showChecklistItem(Request $request, string $id): Response
    {
        return Response::json($this->theatre->showChecklistItem(HospitalContext::fromRequest($request), $id));
    }

    public function updateChecklistItem(Request $request, string $id): Response
    {
        return Response::json($this->theatre->updateChecklistItem(HospitalContext::fromRequest($request), $id, $request->all()));
    }

    public function voidChecklistItem(Request $request, string $id): Response
    {
        return Response::json($this->theatre->voidChecklistItem(HospitalContext::fromRequest($request), $id, $request->all()));
    }

    public function counts(Request $request, string $id): Response
    {
        return Response::json($this->theatre->counts(HospitalContext::fromRequest($request), $id));
    }

    public function unreconciledCounts(Request $request, string $id): Response
    {
        return Response::json($this->theatre->unreconciledCounts(HospitalContext::fromRequest($request), $id));
    }

    public function recordCount(Request $request, string $id): Response
    {
        return Response::json($this->theatre->recordCount(HospitalContext::fromRequest($request), $id, $request->all()), 201);
    }

    public function showCount(Request $request, string $id): Response
    {
        return Response::json($this->theatre->showCount(HospitalContext::fromRequest($request), $id));
    }

    public function updateCount(Request $request, string $id): Response
    {
        return Response::json($this->theatre->updateCount(HospitalContext::fromRequest($request), $id, $request->all()));
    }

    public function voidCount(Request $request, string $id): Response
    {
        return Response::json($this->theatre->voidCount(HospitalContext::fromRequest($request), $id, $request->all()));
    }

    public function operationNoteOf(Request $request, string $id): Response
    {
        return Response::json($this->theatre->operationNoteOf(HospitalContext::fromRequest($request), $id) ?? []);
    }

    public function recordOperationNote(Request $request, string $id): Response
    {
        return Response::json($this->theatre->recordOperationNote(HospitalContext::fromRequest($request), $id, $request->all()), 201);
    }

    public function operationNotes(Request $request): Response
    {
        return Response::json($this->theatre->operationNotes(HospitalContext::fromRequest($request), $request->queryAll()));
    }

    public function showOperationNote(Request $request, string $id): Response
    {
        return Response::json($this->theatre->showOperationNote(HospitalContext::fromRequest($request), $id));
    }

    public function amendOperationNote(Request $request, string $id): Response
    {
        return Response::json($this->theatre->amendOperationNote(HospitalContext::fromRequest($request), $id, $request->all()));
    }

    public function voidOperationNote(Request $request, string $id): Response
    {
        return Response::json($this->theatre->voidOperationNote(HospitalContext::fromRequest($request), $id, $request->all()));
    }
}
