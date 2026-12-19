<?php

declare(strict_types=1);

namespace Plugins\Hospital\Infrastructure\Http\Controllers;

use AlfacodeTeam\PhpServicePlatform\Kernel\Http\Request;
use AlfacodeTeam\PhpServicePlatform\Kernel\Http\Response;
use Plugins\Hospital\API\Contracts\PharmacyServiceContract;
use Plugins\Hospital\Application\Context\HospitalContext;

/** SRS 5.8. */
final class PharmacyController
{
    public function __construct(
        private readonly PharmacyServiceContract $pharmacy,
    ) {
    }

    public function sell(Request $request): Response
    {
        return Response::json($this->pharmacy->sell(HospitalContext::fromRequest($request), $request->all()), 201);
    }

    public function voidSale(Request $request, string $id): Response
    {
        $this->pharmacy->voidSale(HospitalContext::fromRequest($request), $id, $request->all());

        return Response::noContent();
    }

    public function dispense(Request $request, string $id): Response
    {
        return Response::json($this->pharmacy->dispense(HospitalContext::fromRequest($request), $id, $request->all()));
    }

    public function showPrescription(Request $request, string $id): Response
    {
        return Response::json($this->pharmacy->showPrescription(HospitalContext::fromRequest($request), $id));
    }

    public function queue(Request $request): Response
    {
        return Response::json($this->pharmacy->queue(HospitalContext::fromRequest($request)));
    }

    public function searchMedicines(Request $request): Response
    {
        return Response::json($this->pharmacy->searchMedicines(HospitalContext::fromRequest($request), $request->queryAll()));
    }

    public function holdCart(Request $request): Response
    {
        return Response::json($this->pharmacy->holdCart(HospitalContext::fromRequest($request), $request->all()), 201);
    }

    public function heldCarts(Request $request): Response
    {
        return Response::json($this->pharmacy->heldCarts(HospitalContext::fromRequest($request)));
    }

    public function resumeCart(Request $request, string $id): Response
    {
        return Response::json($this->pharmacy->resumeCart(HospitalContext::fromRequest($request), $id));
    }

    public function discardCart(Request $request, string $id): Response
    {
        $this->pharmacy->discardCart(HospitalContext::fromRequest($request), $id, $request->all());

        return Response::noContent();
    }

    public function salesSummary(Request $request): Response
    {
        return Response::json($this->pharmacy->salesSummary(HospitalContext::fromRequest($request), $request->queryAll()));
    }
}
