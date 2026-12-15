<?php

declare(strict_types=1);

namespace Plugins\Hospital\Infrastructure\Http\Controllers;

use AlfacodeTeam\PhpServicePlatform\Kernel\Http\Request;
use AlfacodeTeam\PhpServicePlatform\Kernel\Http\Response;
use Plugins\Hospital\API\Contracts\MaternityServiceContract;
use Plugins\Hospital\Application\Context\HospitalContext;

/**
 * Maternity. Three lines at most per action: the request becomes a context and
 * an input, the service does the work, the response carries the result.
 */
final class MaternityController
{
    public function __construct(
        private readonly MaternityServiceContract $maternity,
    ) {
    }

    public function pregnancies(Request $request): Response
    {
        return Response::json($this->maternity->pregnancies(HospitalContext::fromRequest($request), $request->queryAll()));
    }

    public function openPregnancy(Request $request): Response
    {
        return Response::json($this->maternity->openPregnancy(HospitalContext::fromRequest($request), $request->all()), 201);
    }

    public function pregnancy(Request $request, string $id): Response
    {
        return Response::json($this->maternity->pregnancy(HospitalContext::fromRequest($request), $id));
    }

    public function updatePregnancy(Request $request, string $id): Response
    {
        return Response::json($this->maternity->updatePregnancy(HospitalContext::fromRequest($request), $id, $request->all()));
    }

    public function reviseDueDate(Request $request, string $id): Response
    {
        return Response::json($this->maternity->reviseDueDate(HospitalContext::fromRequest($request), $id, $request->all()));
    }

    public function closePregnancy(Request $request, string $id): Response
    {
        return Response::json($this->maternity->closePregnancy(HospitalContext::fromRequest($request), $id, $request->all()));
    }

    public function voidPregnancy(Request $request, string $id): Response
    {
        return Response::json($this->maternity->voidPregnancy(HospitalContext::fromRequest($request), $id, $request->all()));
    }

    public function ancContacts(Request $request): Response
    {
        return Response::json($this->maternity->ancContacts(HospitalContext::fromRequest($request), $request->queryAll()));
    }

    public function recordAncContact(Request $request, string $id): Response
    {
        return Response::json($this->maternity->recordAncContact(HospitalContext::fromRequest($request), $id, $request->all()), 201);
    }

    public function ancContact(Request $request, string $id): Response
    {
        return Response::json($this->maternity->ancContact(HospitalContext::fromRequest($request), $id));
    }

    public function updateAncContact(Request $request, string $id): Response
    {
        return Response::json($this->maternity->updateAncContact(HospitalContext::fromRequest($request), $id, $request->all()));
    }

    public function voidAncContact(Request $request, string $id): Response
    {
        return Response::json($this->maternity->voidAncContact(HospitalContext::fromRequest($request), $id, $request->all()));
    }

    public function deliveries(Request $request): Response
    {
        return Response::json($this->maternity->deliveries(HospitalContext::fromRequest($request), $request->queryAll()));
    }

    public function recordDelivery(Request $request, string $id): Response
    {
        return Response::json($this->maternity->recordDelivery(HospitalContext::fromRequest($request), $id, $request->all()), 201);
    }

    public function delivery(Request $request, string $id): Response
    {
        return Response::json($this->maternity->delivery(HospitalContext::fromRequest($request), $id));
    }

    public function updateDelivery(Request $request, string $id): Response
    {
        return Response::json($this->maternity->updateDelivery(HospitalContext::fromRequest($request), $id, $request->all()));
    }

    public function voidDelivery(Request $request, string $id): Response
    {
        return Response::json($this->maternity->voidDelivery(HospitalContext::fromRequest($request), $id, $request->all()));
    }

    public function registerBirth(Request $request, string $id): Response
    {
        return Response::json($this->maternity->registerBirth(HospitalContext::fromRequest($request), $id, $request->all()), 201);
    }

    public function updateBirth(Request $request, string $id): Response
    {
        return Response::json($this->maternity->updateBirth(HospitalContext::fromRequest($request), $id, $request->all()));
    }

    public function voidBirth(Request $request, string $id): Response
    {
        return Response::json($this->maternity->voidBirth(HospitalContext::fromRequest($request), $id, $request->all()));
    }

    public function postnatalVisits(Request $request): Response
    {
        return Response::json($this->maternity->postnatalVisits(HospitalContext::fromRequest($request), $request->queryAll()));
    }

    public function postnatalVisit(Request $request, string $id): Response
    {
        return Response::json($this->maternity->postnatalVisit(HospitalContext::fromRequest($request), $id));
    }

    public function recordPostnatal(Request $request, string $id): Response
    {
        return Response::json($this->maternity->recordPostnatal(HospitalContext::fromRequest($request), $id, $request->all()), 201);
    }

    public function updatePostnatal(Request $request, string $id): Response
    {
        return Response::json($this->maternity->updatePostnatal(HospitalContext::fromRequest($request), $id, $request->all()));
    }

    public function voidPostnatal(Request $request, string $id): Response
    {
        return Response::json($this->maternity->voidPostnatal(HospitalContext::fromRequest($request), $id, $request->all()));
    }

    public function indicators(Request $request): Response
    {
        return Response::json($this->maternity->indicators(HospitalContext::fromRequest($request), $request->queryAll()));
    }
}
