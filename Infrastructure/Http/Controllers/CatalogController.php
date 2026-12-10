<?php

declare(strict_types=1);

namespace Plugins\Hospital\Infrastructure\Http\Controllers;

use AlfacodeTeam\PhpServicePlatform\Kernel\Http\Request;
use AlfacodeTeam\PhpServicePlatform\Kernel\Http\Response;
use Plugins\Hospital\API\Contracts\CatalogServiceContract;
use Plugins\Hospital\Application\Context\HospitalContext;
use Plugins\Hospital\Domain\ValueObjects\CatalogKind;

/**
 * SRS 5.6 — one set of routes for all four catalogues.
 *
 * The `{catalog}` path parameter is parsed into an ENUM before it goes
 * anywhere, so the table name reaching SQL comes from a match over a closed set
 * and never from the URL.
 */
final class CatalogController
{
    public function __construct(
        private readonly CatalogServiceContract $catalog,
    ) {
    }

    public function index(Request $request, string $catalog): Response
    {
        return Response::json($this->catalog->list(
            HospitalContext::fromRequest($request),
            CatalogKind::parse($catalog),
            $request->queryAll(),
        ));
    }

    public function show(Request $request, string $catalog, string $id): Response
    {
        return Response::json($this->catalog->show(
            HospitalContext::fromRequest($request),
            CatalogKind::parse($catalog),
            $id,
        ));
    }

    public function store(Request $request, string $catalog): Response
    {
        return Response::json($this->catalog->create(
            HospitalContext::fromRequest($request),
            CatalogKind::parse($catalog),
            $request->all(),
        ), 201);
    }

    public function update(Request $request, string $catalog, string $id): Response
    {
        return Response::json($this->catalog->update(
            HospitalContext::fromRequest($request),
            CatalogKind::parse($catalog),
            $id,
            $request->all(),
        ));
    }

    public function deactivate(Request $request, string $catalog, string $id): Response
    {
        return Response::json($this->catalog->setActive(
            HospitalContext::fromRequest($request),
            CatalogKind::parse($catalog),
            $id,
            false,
        ));
    }

    public function activate(Request $request, string $catalog, string $id): Response
    {
        return Response::json($this->catalog->setActive(
            HospitalContext::fromRequest($request),
            CatalogKind::parse($catalog),
            $id,
            true,
        ));
    }

    public function import(Request $request, string $catalog): Response
    {
        $input = $request->all();

        // The file may arrive as an upload or as a pasted body. Read here
        // rather than in the service: a service must never be handed a Request,
        // and reading an uploaded file is exactly the translation a controller
        // is for.
        $file = $request->file('file');

        if ($file !== null && $file->isValid()) {
            // The kernel's own accessor, not Symfony's getPathname(): modules
            // depend on the kernel's method surface so the eventual
            // dependency-free rewrite is a non-breaking change.
            $input['csv'] = $file->contents();
        }

        return Response::json($this->catalog->import(
            HospitalContext::fromRequest($request),
            CatalogKind::parse($catalog),
            $input,
        ));
    }

    public function priceHistory(Request $request, string $catalog, string $id): Response
    {
        return Response::json($this->catalog->priceHistory(
            HospitalContext::fromRequest($request),
            CatalogKind::parse($catalog),
            $id,
        ));
    }
}
