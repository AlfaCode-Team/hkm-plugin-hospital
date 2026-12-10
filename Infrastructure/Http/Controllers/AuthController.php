<?php

declare(strict_types=1);

namespace Plugins\Hospital\Infrastructure\Http\Controllers;

use AlfacodeTeam\PhpServicePlatform\Kernel\Http\Request;
use AlfacodeTeam\PhpServicePlatform\Kernel\Http\Response;
use Plugins\Hospital\API\Contracts\AuthServiceContract;
use Plugins\Hospital\Application\Context\HospitalContext;

/**
 * Translation only: request in, service call, response out.
 *
 * Every controller in this module reads the {@see HospitalContext} off the
 * request and passes it down. That IS the translation a controller exists to
 * do — the context is attached by a route filter at `after.load`, and the
 * service layer must never see a Request.
 */
final class AuthController
{
    public function __construct(
        private readonly AuthServiceContract $auth,
    ) {
    }

    public function login(Request $request): Response
    {
        return Response::json($this->auth->login($request->all(), $request->ip()));
    }

    public function logout(Request $request): Response
    {
        $this->auth->logout(HospitalContext::fromRequest($request));

        return Response::noContent();
    }

    public function me(Request $request): Response
    {
        return Response::json($this->auth->me(HospitalContext::fromRequest($request)));
    }

    public function changePassword(Request $request): Response
    {
        $this->auth->changePassword(HospitalContext::fromRequest($request), $request->all());

        return Response::noContent();
    }
}
