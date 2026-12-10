<?php

declare(strict_types=1);

namespace Plugins\Hospital\Infrastructure\Http\Controllers;

use AlfacodeTeam\PhpServicePlatform\Kernel\Http\Request;
use AlfacodeTeam\PhpServicePlatform\Kernel\Http\Response;
use Plugins\Hospital\API\Contracts\AssetServiceContract;
use Plugins\Hospital\Application\Context\HospitalContext;

/** The asset register and the service schedule. */
final class AssetController
{
    public function __construct(
        private readonly AssetServiceContract $assets,
    ) {
    }

    public function index(Request $request): Response
    {
        return Response::json($this->assets->assets(HospitalContext::fromRequest($request), $request->queryAll()));
    }

    public function show(Request $request, string $id): Response
    {
        return Response::json($this->assets->show(HospitalContext::fromRequest($request), $id));
    }

    public function register(Request $request): Response
    {
        return Response::json($this->assets->register(HospitalContext::fromRequest($request), $request->all()), 201);
    }

    public function update(Request $request, string $id): Response
    {
        return Response::json($this->assets->update(HospitalContext::fromRequest($request), $id, $request->all()));
    }

    public function recordService(Request $request, string $id): Response
    {
        return Response::json($this->assets->recordService(HospitalContext::fromRequest($request), $id, $request->all()), 201);
    }

    public function dueForService(Request $request): Response
    {
        return Response::json($this->assets->dueForService(HospitalContext::fromRequest($request), $request->queryAll()));
    }
}
