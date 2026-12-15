<?php

declare(strict_types=1);

namespace Plugins\Hospital\Infrastructure\Http\Controllers;

use AlfacodeTeam\PhpServicePlatform\Kernel\Http\Request;
use AlfacodeTeam\PhpServicePlatform\Kernel\Http\Response;
use Plugins\Hospital\API\Contracts\BloodBankServiceContract;
use Plugins\Hospital\Application\Context\HospitalContext;

/** The blood bank — donors, donations, units, requests, crossmatch, transfusion, reactions and the fridge. */
final class BloodBankController
{
    public function __construct(
        private readonly BloodBankServiceContract $bloodbank,
    ) {
    }

    public function donors(Request $request): Response
    {
        return Response::json($this->bloodbank->donors(HospitalContext::fromRequest($request), $request->queryAll()));
    }

    public function showDonor(Request $request, string $id): Response
    {
        return Response::json($this->bloodbank->showDonor(HospitalContext::fromRequest($request), $id));
    }

    public function storeDonor(Request $request): Response
    {
        return Response::json($this->bloodbank->registerDonor(HospitalContext::fromRequest($request), $request->all()), 201);
    }

    public function updateDonor(Request $request, string $id): Response
    {
        return Response::json($this->bloodbank->updateDonor(HospitalContext::fromRequest($request), $id, $request->all()));
    }

    public function deferDonor(Request $request, string $id): Response
    {
        return Response::json($this->bloodbank->deferDonor(HospitalContext::fromRequest($request), $id, $request->all()));
    }

    public function reinstateDonor(Request $request, string $id): Response
    {
        return Response::json($this->bloodbank->reinstateDonor(HospitalContext::fromRequest($request), $id, $request->all()));
    }

    public function deactivateDonor(Request $request, string $id): Response
    {
        return Response::json($this->bloodbank->deactivateDonor(HospitalContext::fromRequest($request), $id, $request->all()));
    }

    public function donations(Request $request): Response
    {
        return Response::json($this->bloodbank->donations(HospitalContext::fromRequest($request), $request->queryAll()));
    }

    public function showDonation(Request $request, string $id): Response
    {
        return Response::json($this->bloodbank->showDonation(HospitalContext::fromRequest($request), $id));
    }

    public function collect(Request $request): Response
    {
        return Response::json($this->bloodbank->collect(HospitalContext::fromRequest($request), $request->all()), 201);
    }

    public function updateDonation(Request $request, string $id): Response
    {
        return Response::json($this->bloodbank->updateDonation(HospitalContext::fromRequest($request), $id, $request->all()));
    }

    public function screen(Request $request, string $id): Response
    {
        return Response::json($this->bloodbank->screen(HospitalContext::fromRequest($request), $id, $request->all()));
    }

    public function voidDonation(Request $request, string $id): Response
    {
        $this->bloodbank->voidDonation(HospitalContext::fromRequest($request), $id, $request->all());

        return Response::json(['voided' => true]);
    }

    public function units(Request $request): Response
    {
        return Response::json($this->bloodbank->units(HospitalContext::fromRequest($request), $request->queryAll()));
    }

    public function showUnit(Request $request, string $id): Response
    {
        return Response::json($this->bloodbank->showUnit(HospitalContext::fromRequest($request), $id));
    }

    public function receiveUnits(Request $request, string $id): Response
    {
        return Response::json(['units' => $this->bloodbank->receiveUnits(HospitalContext::fromRequest($request), $id, $request->all())], 201);
    }

    public function moveUnit(Request $request, string $id): Response
    {
        return Response::json($this->bloodbank->moveUnit(HospitalContext::fromRequest($request), $id, $request->all()));
    }

    public function quarantineUnit(Request $request, string $id): Response
    {
        return Response::json($this->bloodbank->quarantineUnit(HospitalContext::fromRequest($request), $id, $request->all()));
    }

    public function releaseUnit(Request $request, string $id): Response
    {
        return Response::json($this->bloodbank->releaseUnit(HospitalContext::fromRequest($request), $id, $request->all()));
    }

    public function discardUnit(Request $request, string $id): Response
    {
        return Response::json($this->bloodbank->discardUnit(HospitalContext::fromRequest($request), $id, $request->all()));
    }

    public function voidUnit(Request $request, string $id): Response
    {
        $this->bloodbank->voidUnit(HospitalContext::fromRequest($request), $id, $request->all());

        return Response::json(['voided' => true]);
    }

    public function sweepExpired(Request $request): Response
    {
        return Response::json($this->bloodbank->sweepExpired(HospitalContext::fromRequest($request)));
    }

    public function fridge(Request $request): Response
    {
        return Response::json($this->bloodbank->fridge(HospitalContext::fromRequest($request)));
    }

    public function requests(Request $request): Response
    {
        return Response::json($this->bloodbank->requests(HospitalContext::fromRequest($request), $request->queryAll()));
    }

    public function showRequest(Request $request, string $id): Response
    {
        return Response::json($this->bloodbank->showRequest(HospitalContext::fromRequest($request), $id));
    }

    public function raise(Request $request, string $id): Response
    {
        return Response::json($this->bloodbank->raise(HospitalContext::fromRequest($request), $id, $request->all()), 201);
    }

    public function cancelRequest(Request $request, string $id): Response
    {
        return Response::json($this->bloodbank->cancelRequest(HospitalContext::fromRequest($request), $id, $request->all()));
    }

    public function crossmatches(Request $request): Response
    {
        return Response::json($this->bloodbank->crossmatches(HospitalContext::fromRequest($request), $request->queryAll()));
    }

    public function showCrossmatch(Request $request, string $id): Response
    {
        return Response::json($this->bloodbank->showCrossmatch(HospitalContext::fromRequest($request), $id));
    }

    public function recordCrossmatch(Request $request, string $id): Response
    {
        return Response::json($this->bloodbank->recordCrossmatch(HospitalContext::fromRequest($request), $id, $request->all()), 201);
    }

    public function updateCrossmatch(Request $request, string $id): Response
    {
        return Response::json($this->bloodbank->updateCrossmatch(HospitalContext::fromRequest($request), $id, $request->all()));
    }

    public function voidCrossmatch(Request $request, string $id): Response
    {
        $this->bloodbank->voidCrossmatch(HospitalContext::fromRequest($request), $id, $request->all());

        return Response::json(['voided' => true]);
    }

    public function issue(Request $request, string $id): Response
    {
        return Response::json($this->bloodbank->issue(HospitalContext::fromRequest($request), $id, $request->all()), 201);
    }

    public function transfusions(Request $request): Response
    {
        return Response::json($this->bloodbank->transfusions(HospitalContext::fromRequest($request), $request->queryAll()));
    }

    public function showTransfusion(Request $request, string $id): Response
    {
        return Response::json($this->bloodbank->showTransfusion(HospitalContext::fromRequest($request), $id));
    }

    public function updateTransfusion(Request $request, string $id): Response
    {
        return Response::json($this->bloodbank->updateTransfusion(HospitalContext::fromRequest($request), $id, $request->all()));
    }

    public function startTransfusion(Request $request, string $id): Response
    {
        return Response::json($this->bloodbank->startTransfusion(HospitalContext::fromRequest($request), $id, $request->all()));
    }

    public function completeTransfusion(Request $request, string $id): Response
    {
        return Response::json($this->bloodbank->completeTransfusion(HospitalContext::fromRequest($request), $id, $request->all()));
    }

    public function voidTransfusion(Request $request, string $id): Response
    {
        $this->bloodbank->voidTransfusion(HospitalContext::fromRequest($request), $id, $request->all());

        return Response::json(['voided' => true]);
    }

    public function reactions(Request $request): Response
    {
        return Response::json($this->bloodbank->reactions(HospitalContext::fromRequest($request), $request->queryAll()));
    }

    public function showReaction(Request $request, string $id): Response
    {
        return Response::json($this->bloodbank->showReaction(HospitalContext::fromRequest($request), $id));
    }

    public function recordReaction(Request $request, string $id): Response
    {
        return Response::json($this->bloodbank->recordReaction(HospitalContext::fromRequest($request), $id, $request->all()), 201);
    }

    public function updateReaction(Request $request, string $id): Response
    {
        return Response::json($this->bloodbank->updateReaction(HospitalContext::fromRequest($request), $id, $request->all()));
    }

    public function voidReaction(Request $request, string $id): Response
    {
        $this->bloodbank->voidReaction(HospitalContext::fromRequest($request), $id, $request->all());

        return Response::json(['voided' => true]);
    }

    public function prices(Request $request): Response
    {
        return Response::json(['prices' => $this->bloodbank->prices(HospitalContext::fromRequest($request))]);
    }

    public function setPrice(Request $request, string $component): Response
    {
        return Response::json($this->bloodbank->setPrice(HospitalContext::fromRequest($request), $component, $request->all()));
    }
}
