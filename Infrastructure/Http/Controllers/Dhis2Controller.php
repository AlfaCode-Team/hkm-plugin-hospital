<?php

declare(strict_types=1);

namespace Plugins\Hospital\Infrastructure\Http\Controllers;

use AlfacodeTeam\PhpServicePlatform\Kernel\Http\Request;
use AlfacodeTeam\PhpServicePlatform\Kernel\Http\Response;
use Plugins\Hospital\API\Contracts\Dhis2ServiceContract;
use Plugins\Hospital\Application\Context\HospitalContext;

/**
 * HMIS reporting to DHIS2: the data sets, their data elements, the connection,
 * and the returns.
 *
 * Three lines a method at most — DTO, service, Response. The two downloads are
 * the one place a controller builds more than a body: a file is a response
 * with headers, and that is a translation a controller is for.
 */
final class Dhis2Controller
{
    public function __construct(
        private readonly Dhis2ServiceContract $service,
    ) {
    }

    public function sources(Request $request): Response
    {
        return Response::json($this->service->sources(HospitalContext::fromRequest($request)));
    }

    public function datasets(Request $request): Response
    {
        return Response::json($this->service->datasets(HospitalContext::fromRequest($request), $request->queryAll()));
    }

    public function createDataset(Request $request): Response
    {
        return Response::json($this->service->createDataset(HospitalContext::fromRequest($request), $request->all()), 201);
    }

    public function showDataset(Request $request, string $id): Response
    {
        return Response::json($this->service->showDataset(HospitalContext::fromRequest($request), $id));
    }

    public function updateDataset(Request $request, string $id): Response
    {
        return Response::json($this->service->updateDataset(HospitalContext::fromRequest($request), $id, $request->all()));
    }

    public function deactivateDataset(Request $request, string $id): Response
    {
        return Response::json($this->service->setDatasetActive(HospitalContext::fromRequest($request), $id, false));
    }

    public function activateDataset(Request $request, string $id): Response
    {
        return Response::json($this->service->setDatasetActive(HospitalContext::fromRequest($request), $id, true));
    }

    public function addElement(Request $request, string $id): Response
    {
        return Response::json($this->service->addElement(HospitalContext::fromRequest($request), $id, $request->all()), 201);
    }

    public function updateElement(Request $request, string $id): Response
    {
        return Response::json($this->service->updateElement(HospitalContext::fromRequest($request), $id, $request->all()));
    }

    public function deactivateElement(Request $request, string $id): Response
    {
        return Response::json($this->service->setElementActive(HospitalContext::fromRequest($request), $id, false));
    }

    public function activateElement(Request $request, string $id): Response
    {
        return Response::json($this->service->setElementActive(HospitalContext::fromRequest($request), $id, true));
    }

    public function connection(Request $request): Response
    {
        return Response::json($this->service->connection(HospitalContext::fromRequest($request)));
    }

    public function saveConnection(Request $request): Response
    {
        return Response::json($this->service->saveConnection(HospitalContext::fromRequest($request), $request->all()));
    }

    public function returns(Request $request): Response
    {
        return Response::json($this->service->returns(HospitalContext::fromRequest($request), $request->queryAll()));
    }

    public function generate(Request $request): Response
    {
        return Response::json($this->service->generate(HospitalContext::fromRequest($request), $request->all()), 201);
    }

    public function showReturn(Request $request, string $id): Response
    {
        return Response::json($this->service->showReturn(HospitalContext::fromRequest($request), $id));
    }

    public function refresh(Request $request, string $id): Response
    {
        return Response::json($this->service->refresh(HospitalContext::fromRequest($request), $id));
    }

    public function amendValue(Request $request, string $id, string $valueId): Response
    {
        return Response::json($this->service->amendValue(HospitalContext::fromRequest($request), $id, $valueId, $request->all()));
    }

    public function markReady(Request $request, string $id): Response
    {
        return Response::json($this->service->markReady(HospitalContext::fromRequest($request), $id));
    }

    public function reopen(Request $request, string $id): Response
    {
        return Response::json($this->service->reopen(HospitalContext::fromRequest($request), $id, $request->all()));
    }

    public function submit(Request $request, string $id): Response
    {
        return Response::json($this->service->submit(HospitalContext::fromRequest($request), $id));
    }

    public function recordResponse(Request $request, string $id): Response
    {
        return Response::json($this->service->recordResponse(HospitalContext::fromRequest($request), $id, $request->all()));
    }

    public function voidReturn(Request $request, string $id): Response
    {
        return Response::json($this->service->voidReturn(HospitalContext::fromRequest($request), $id, $request->all()));
    }

    public function csv(Request $request, string $id): Response
    {
        $file = $this->service->csv(HospitalContext::fromRequest($request), $id);

        return $this->download($file['body'], $file['filename'], 'text/csv; charset=utf-8');
    }

    public function payload(Request $request, string $id): Response
    {
        return Response::json($this->service->payload(HospitalContext::fromRequest($request), $id));
    }

    /** A file the browser saves rather than shows. */
    private function download(string $body, string $filename, string $contentType): Response
    {
        $response = Response::text($body);
        $response->headers->set('Content-Type', $contentType);
        $response->headers->set('Content-Disposition', 'attachment; filename="' . $filename . '"');

        return $response;
    }
}
