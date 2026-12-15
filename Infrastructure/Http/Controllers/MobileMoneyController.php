<?php

declare(strict_types=1);

namespace Plugins\Hospital\Infrastructure\Http\Controllers;

use AlfacodeTeam\PhpServicePlatform\Kernel\Http\Request;
use AlfacodeTeam\PhpServicePlatform\Kernel\Http\Response;
use Plugins\Hospital\API\Contracts\MobileMoneyServiceContract;
use Plugins\Hospital\Application\Context\HospitalContext;
use Plugins\Hospital\Infrastructure\Http\Stages\MomoCallbackStage;

/**
 * Mobile money — provider accounts, collections, reconciliation, and the callback.
 *
 * Three lines a method at most: context or input, the service, the Response.
 */
final class MobileMoneyController
{
    public function __construct(
        private readonly MobileMoneyServiceContract $service,
    ) {
    }

    public function providers(Request $request): Response
    {
        return Response::json($this->service->providers(HospitalContext::fromRequest($request), $request->queryAll()));
    }

    public function storeProvider(Request $request): Response
    {
        return Response::json($this->service->createProvider(HospitalContext::fromRequest($request), $request->all()), 201);
    }

    public function showProvider(Request $request, string $id): Response
    {
        return Response::json($this->service->showProvider(HospitalContext::fromRequest($request), $id));
    }

    public function updateProvider(Request $request, string $id): Response
    {
        return Response::json($this->service->updateProvider(HospitalContext::fromRequest($request), $id, $request->all()));
    }

    public function rotateCallbackToken(Request $request, string $id): Response
    {
        return Response::json($this->service->rotateCallbackToken(HospitalContext::fromRequest($request), $id));
    }

    public function verifyProvider(Request $request, string $id): Response
    {
        return Response::json($this->service->verifyProvider(HospitalContext::fromRequest($request), $id));
    }

    public function collections(Request $request): Response
    {
        return Response::json($this->service->collections(HospitalContext::fromRequest($request), $request->queryAll()));
    }

    public function showCollection(Request $request, string $id): Response
    {
        return Response::json($this->service->showCollection(HospitalContext::fromRequest($request), $id));
    }

    public function initiate(Request $request): Response
    {
        return Response::json($this->service->initiate(HospitalContext::fromRequest($request), $request->all()), 201);
    }

    public function checkStatus(Request $request, string $id): Response
    {
        return Response::json($this->service->checkStatus(HospitalContext::fromRequest($request), $id));
    }

    public function cancel(Request $request, string $id): Response
    {
        return Response::json($this->service->cancel(HospitalContext::fromRequest($request), $id, $request->all()));
    }

    public function reconcile(Request $request, string $id): Response
    {
        return Response::json($this->service->reconcile(HospitalContext::fromRequest($request), $id));
    }

    public function voidCollection(Request $request, string $id): Response
    {
        return Response::json($this->service->voidCollection(HospitalContext::fromRequest($request), $id, $request->all()));
    }

    public function reconciliation(Request $request): Response
    {
        return Response::json($this->service->reconciliation(HospitalContext::fromRequest($request), $request->queryAll()));
    }

    /**
     * The provider's callback. Authenticated by {@see MomoCallbackStage}, which has
     * already put the provider id on the request. Answers the same way whatever the
     * body says, so a caller learns nothing from the response.
     */
    public function callback(Request $request): Response
    {
        $this->service->acceptCallback((string) $request->attribute(MomoCallbackStage::ATTRIBUTE, ''), $request->rawBody());

        return Response::json(['received' => true]);
    }
}
