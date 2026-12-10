<?php

declare(strict_types=1);

namespace Plugins\Hospital\Infrastructure\Http\Controllers;

use AlfacodeTeam\PhpServicePlatform\Kernel\Http\Request;
use AlfacodeTeam\PhpServicePlatform\Kernel\Http\Response;
use Plugins\Hospital\API\Contracts\ClinicalServiceContract;
use Plugins\Hospital\Application\Context\HospitalContext;

/** Allergies, the national screenings, and referrals. */
final class ClinicalController
{
    public function __construct(
        private readonly ClinicalServiceContract $clinical,
    ) {
    }

    public function allergies(Request $request, string $id): Response
    {
        return Response::json($this->clinical->allergiesOf(HospitalContext::fromRequest($request), $id));
    }

    public function recordAllergy(Request $request, string $id): Response
    {
        return Response::json($this->clinical->recordAllergy(HospitalContext::fromRequest($request), $id, $request->all()), 201);
    }

    public function removeAllergy(Request $request, string $id): Response
    {
        $this->clinical->removeAllergy(HospitalContext::fromRequest($request), $id, $request->all());

        return Response::empty(204);
    }

    public function screenings(Request $request, string $id): Response
    {
        return Response::json($this->clinical->screeningsFor(HospitalContext::fromRequest($request), $id));
    }

    public function recordScreening(Request $request, string $id): Response
    {
        return Response::json($this->clinical->recordScreening(HospitalContext::fromRequest($request), $id, $request->all()), 201);
    }

    public function screeningSummary(Request $request): Response
    {
        return Response::json($this->clinical->screeningSummary(HospitalContext::fromRequest($request), $request->queryAll()));
    }

    public function referrals(Request $request): Response
    {
        return Response::json($this->clinical->referrals(HospitalContext::fromRequest($request), $request->queryAll()));
    }

    public function showReferral(Request $request, string $id): Response
    {
        return Response::json($this->clinical->showReferral(HospitalContext::fromRequest($request), $id));
    }

    public function refer(Request $request): Response
    {
        return Response::json($this->clinical->refer(HospitalContext::fromRequest($request), $request->all()), 201);
    }

    public function closeReferral(Request $request, string $id): Response
    {
        return Response::json($this->clinical->closeReferral(HospitalContext::fromRequest($request), $id, $request->all()));
    }

    public function referralPartners(Request $request): Response
    {
        return Response::json($this->clinical->referralPartners(HospitalContext::fromRequest($request), $request->queryAll()));
    }
}
