<?php

declare(strict_types=1);

namespace Plugins\Hospital\Infrastructure\Http\Controllers;

use AlfacodeTeam\PhpServicePlatform\Kernel\Http\Request;
use AlfacodeTeam\PhpServicePlatform\Kernel\Http\Response;
use Plugins\Hospital\API\Contracts\StockServiceContract;
use Plugins\Hospital\Application\Context\HospitalContext;

/** SRS 5.7. */
final class StockController
{
    public function __construct(
        private readonly StockServiceContract $stock,
    ) {
    }

    public function index(Request $request): Response
    {
        return Response::json($this->stock->report(HospitalContext::fromRequest($request), $request->queryAll()));
    }

    public function low(Request $request): Response
    {
        return Response::json($this->stock->lowStock(HospitalContext::fromRequest($request)));
    }

    public function receive(Request $request): Response
    {
        return Response::json($this->stock->receive(HospitalContext::fromRequest($request), $request->all()), 201);
    }

    public function adjust(Request $request): Response
    {
        return Response::json($this->stock->adjust(HospitalContext::fromRequest($request), $request->all()), 201);
    }

    public function movements(Request $request, string $id): Response
    {
        return Response::json($this->stock->movements(HospitalContext::fromRequest($request), $id, $request->queryAll()));
    }
}
