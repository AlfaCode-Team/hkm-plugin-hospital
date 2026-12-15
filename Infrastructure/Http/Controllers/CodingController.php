<?php

declare(strict_types=1);

namespace Plugins\Hospital\Infrastructure\Http\Controllers;

use AlfacodeTeam\PhpServicePlatform\Kernel\Http\Request;
use AlfacodeTeam\PhpServicePlatform\Kernel\Http\Response;
use Plugins\Hospital\API\Contracts\CodingServiceContract;
use Plugins\Hospital\Application\Context\HospitalContext;

/**
 * ICD-10: the code book, and the diagnoses coded on a visit.
 *
 * Three lines a method at most — DTO, service, Response — with the one
 * exception `import`, which has to read an uploaded file before it can hand
 * the text to the service. A service never receives a Request.
 */
final class CodingController
{
    public function __construct(
        private readonly CodingServiceContract $service,
    ) {
    }

    public function codeBook(Request $request): Response
    {
        return Response::json($this->service->codeBook(HospitalContext::fromRequest($request), $request->queryAll()));
    }

    public function showCode(Request $request, string $id): Response
    {
        return Response::json($this->service->showCode(HospitalContext::fromRequest($request), $id));
    }

    public function createCode(Request $request): Response
    {
        return Response::json($this->service->createCode(HospitalContext::fromRequest($request), $request->all()), 201);
    }

    public function updateCode(Request $request, string $id): Response
    {
        return Response::json($this->service->updateCode(HospitalContext::fromRequest($request), $id, $request->all()));
    }

    public function deactivateCode(Request $request, string $id): Response
    {
        return Response::json($this->service->setCodeActive(HospitalContext::fromRequest($request), $id, false));
    }

    public function activateCode(Request $request, string $id): Response
    {
        return Response::json($this->service->setCodeActive(HospitalContext::fromRequest($request), $id, true));
    }

    public function importCodes(Request $request): Response
    {
        $input = $request->all();

        // The upload is read here, not in the service: reading a file is the
        // translation a controller is for. The pasted body is the fallback.
        $file = $request->file('file');

        if ($file !== null && $file->isValid()) {
            $input['csv'] = $file->contents();
        }

        return Response::json($this->service->importCodes(HospitalContext::fromRequest($request), $input));
    }

    public function visitDiagnoses(Request $request, string $id): Response
    {
        return Response::json($this->service->visitDiagnoses(HospitalContext::fromRequest($request), $id));
    }

    public function addDiagnosis(Request $request, string $id): Response
    {
        return Response::json($this->service->addDiagnosis(HospitalContext::fromRequest($request), $id, $request->all()), 201);
    }

    public function diagnoses(Request $request): Response
    {
        return Response::json($this->service->diagnoses(HospitalContext::fromRequest($request), $request->queryAll()));
    }

    public function showDiagnosis(Request $request, string $id): Response
    {
        return Response::json($this->service->showDiagnosis(HospitalContext::fromRequest($request), $id));
    }

    public function amendDiagnosis(Request $request, string $id): Response
    {
        return Response::json($this->service->amendDiagnosis(HospitalContext::fromRequest($request), $id, $request->all()));
    }

    public function voidDiagnosis(Request $request, string $id): Response
    {
        return Response::json($this->service->voidDiagnosis(HospitalContext::fromRequest($request), $id, $request->all()));
    }

    public function morbidity(Request $request): Response
    {
        return Response::json($this->service->morbidity(HospitalContext::fromRequest($request), $request->queryAll()));
    }
}
