<?php

declare(strict_types=1);

namespace Plugins\Hospital\Infrastructure\Http\Stages;

use AlfacodeTeam\PhpServicePlatform\Kernel\Http\Request;
use AlfacodeTeam\PhpServicePlatform\Kernel\Http\Response;
use AlfacodeTeam\PhpServicePlatform\Kernel\Pipelines\Http\Contracts\HttpStageContract;
use Plugins\Hospital\API\Contracts\SyncServiceContract;
use Plugins\Hospital\Application\Context\HospitalContext;

/**
 * The `hms.sync-key` route filter — SYNC-10's "Each branch server
 * authenticates to the cloud with its own key."
 *
 * Sync is machine to machine. There is no person signing in, so the ordinary
 * bearer session does not apply: the peer presents a pre-shared key in
 * `X-Branch-Key` and names the branch it is acting for.
 *
 * THE KEY IDENTIFIES THE BRANCH. IT IS NOT A PASSWORD BESIDE A CLAIM.
 * --------------------------------------------------------------------
 * This used to check one deployment-wide `HMS_SYNC_KEY` and then take the
 * branch from the `X-Branch-Code` header. Both halves worked, and together they
 * meant that anybody holding that key — every branch server, plus whoever has
 * read one of their `.env` files — could push rows claiming to be any other
 * branch. One branch's takings could be written into its neighbour's books, and
 * nothing in the data would say so. SYNC-10 says "each branch server
 * authenticates with ITS OWN key", and this is why.
 *
 * So the branch is now looked up BY the key
 * ({@see SyncServiceContract::machineContextForKey()}), and `X-Branch-Code` is
 * not consulted at all on that path.
 *
 * THE SHARED KEY SURVIVES FOR EXACTLY ONE SHAPE: a deployment where no branch
 * has been issued a key and there is only one branch. That is a fresh install,
 * and it is the only arrangement in which naming your own branch cannot be a
 * lie. Issue one branch key, or add a second branch, and it is retired — the
 * endpoint then refuses the shared key and says what to do.
 *
 * THREE MORE THINGS HERE ARE SECURITY, NOT PLUMBING
 * -------------------------------------------------
 * 1. The comparison is `hash_equals`. A `===` on a secret leaks its length and,
 *    byte by byte, its content to anybody who can time the response — and this
 *    endpoint is, by definition, reachable from the internet.
 *
 * 2. An unconfigured key FAILS CLOSED. If no branch key matches and
 *    `HMS_SYNC_KEY` is empty, the endpoint refuses everything rather than
 *    accepting everything.
 *
 * 3. The refusal never says WHICH check failed. "That key is not recognised"
 *    covers an unknown key, a retired shared key and an inactive branch alike;
 *    telling them apart would let a caller enumerate which branches exist.
 */
final class SyncKeyStage implements HttpStageContract
{
    public function handle(Request $request, callable $next): Response
    {
        $presented = trim((string) ($request->header('X-Branch-Key') ?? ''));

        if ($presented === '') {
            return $this->refuse('That key is not recognised.');
        }

        $container = $request->container();

        if ($container === null) {
            return $this->refuse('This endpoint is not available.');
        }

        /** @var SyncServiceContract $sync */
        $sync = $container->make(SyncServiceContract::class);

        // The machine context holds the Owner role, because a cross-branch read
        // is exactly what sync does. It is built here and in the scheduled
        // entry points, and nowhere else — an HTTP caller without the key
        // cannot reach it.
        $context = $sync->machineContextForKey($presented);

        if ($context !== null) {
            return $next($request->withAttribute(HospitalContext::ATTRIBUTE, $context));
        }

        // The fresh-install path. See the class note for why it is this narrow.
        $shared = trim((string) (env('HMS_SYNC_KEY') ?: ''));

        if ($shared === '' || !hash_equals($shared, $presented)) {
            return $this->refuse('That key is not recognised.');
        }

        if (!$sync->sharedKeyIsAcceptable()) {
            return $this->refuse(
                'This server has more than one branch, so each one must present its own key. '
                . 'Issue one from Administration → Branches.',
            );
        }

        $code    = trim((string) (env('HMS_BRANCH_CODE') ?: ''));
        $context = $sync->machineContextFor($code);

        if ($context === null) {
            return $this->refuse('That key is not recognised.');
        }

        return $next($request->withAttribute(HospitalContext::ATTRIBUTE, $context));
    }

    private function refuse(string $message): Response
    {
        return Response::json([
            'error' => ['code' => 'hms.sync_unauthorised', 'message' => $message],
        ], 401);
    }
}
