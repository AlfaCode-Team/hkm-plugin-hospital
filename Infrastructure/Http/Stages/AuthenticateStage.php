<?php

declare(strict_types=1);

namespace Plugins\Hospital\Infrastructure\Http\Stages;

use AlfacodeTeam\PhpServicePlatform\Kernel\Http\Request;
use AlfacodeTeam\PhpServicePlatform\Kernel\Http\Response;
use AlfacodeTeam\PhpServicePlatform\Kernel\Pipelines\Http\Contracts\HttpStageContract;
use Plugins\Hospital\API\Contracts\AuthServiceContract;
use Plugins\Hospital\Application\Context\HospitalContext;

/**
 * The `hms.auth` route filter: resolve the bearer token into a
 * {@see HospitalContext} and attach it to the request.
 *
 * WHY A FILTER AND NOT A SECURITY LAYER. The kernel's SecurityGateway runs
 * BEFORE any module loads — which is the whole point of it, and exactly why it
 * cannot be used here: resolving one of this hospital's own users needs this
 * module's repositories, and those do not exist until the module is in the
 * request's dependency graph. A route filter runs at `after.load`, which is the
 * first moment they do.
 *
 * THIS STAGE IS SHARED ACROSS REQUESTS. The kernel memoizes a filter's stage
 * instance per worker, so it holds NO state: everything it needs comes off the
 * request, and everything it produces goes back onto it.
 */
final class AuthenticateStage implements HttpStageContract
{
    public function handle(Request $request, callable $next): Response
    {
        $container = $request->container();

        if ($container === null) {
            // Nothing is loaded, so nothing can be resolved. Refusing is the
            // only honest answer; carrying on would run the request as nobody.
            return $this->refuse('This endpoint is not available.');
        }

        $token = $request->bearerToken();

        if ($token === null || trim($token) === '') {
            return $this->refuse('Sign in to continue.');
        }

        /** @var AuthServiceContract $auth */
        $auth    = $container->make(AuthServiceContract::class);
        $context = $auth->resolve($token, $request->ip());

        if ($context === null) {
            // One message for an unknown token, an expired one and a
            // deactivated user alike. Telling them apart would say which
            // tokens exist.
            return $this->refuse('Your session has ended. Sign in again.');
        }

        if ($context->mustChangePassword && !self::isPasswordWork($request)) {
            // 3.4: "Admin can reset a password; the user must change it at next
            // login." Enforced HERE rather than trusted to the client, because
            // a temporary password an administrator typed and may have written
            // on a note is a credential two people know. A client that simply
            // skipped its own dialog would otherwise work normally.
            return Response::json([
                'error' => [
                    'code'    => 'hms.password_change_required',
                    'message' => 'Choose your own password before continuing.',
                ],
            ], 403);
        }

        return $next($request->withAttribute(HospitalContext::ATTRIBUTE, $context));
    }

    /**
     * The three things a session may still do while its password is owed:
     * change it, read who it is, and sign out.
     *
     * Matched on the ROUTE NAME, not the path. A path match would have to know
     * the module's `routePrefix`, and would start admitting things the day a
     * deployment mounted the module somewhere else.
     */
    private static function isPasswordWork(Request $request): bool
    {
        $entry = $request->attribute('route_entry');
        $name  = \is_array($entry) ? (string) ($entry['name'] ?? '') : '';

        return \in_array($name, ['hms.auth.password', 'hms.auth.me', 'hms.auth.logout'], true);
    }

    private function refuse(string $message): Response
    {
        return Response::json([
            'error' => [
                'code'    => 'hms.unauthenticated',
                'message' => $message,
            ],
        ], 401);
    }
}
