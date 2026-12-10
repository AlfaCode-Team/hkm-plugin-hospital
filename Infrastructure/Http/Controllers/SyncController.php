<?php

declare(strict_types=1);

namespace Plugins\Hospital\Infrastructure\Http\Controllers;

use AlfacodeTeam\PhpServicePlatform\Kernel\Http\Request;
use AlfacodeTeam\PhpServicePlatform\Kernel\Http\Response;
use Plugins\Hospital\API\Contracts\SyncServiceContract;
use Plugins\Hospital\Application\Context\HospitalContext;

/**
 * SRS 7.
 *
 * `/sync/pull` and `/sync/push` are the two halves a PEER calls, behind the
 * branch-key filter (SYNC-10). `/sync/status` and `/sync/now` are the Admin's,
 * behind the ordinary session.
 */
final class SyncController
{
    public function __construct(
        private readonly SyncServiceContract $sync,
    ) {
    }

    public function pull(Request $request): Response
    {
        // Both query string and body are accepted: a cursor is naturally a
        // query parameter, and some HTTP clients will not send a body on a
        // request they consider a read.
        return Response::json($this->sync->changesSince(
            HospitalContext::fromRequest($request),
            $request->all(),
        ));
    }

    public function push(Request $request): Response
    {
        return Response::json($this->sync->receive(HospitalContext::fromRequest($request), $request->all()));
    }

    public function status(Request $request): Response
    {
        return Response::json($this->sync->status(HospitalContext::fromRequest($request)));
    }

    public function now(Request $request): Response
    {
        return Response::json($this->sync->syncNow(HospitalContext::fromRequest($request)));
    }
}
