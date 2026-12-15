<?php

declare(strict_types=1);

namespace Plugins\Hospital\Infrastructure\Http\Stages;

use AlfacodeTeam\PhpServicePlatform\Kernel\Http\Request;
use AlfacodeTeam\PhpServicePlatform\Kernel\Http\Response;
use AlfacodeTeam\PhpServicePlatform\Kernel\Pipelines\Http\Contracts\HttpStageContract;
use Plugins\Hospital\API\Contracts\MobileMoneyServiceContract;

/**
 * The `hms.momo-callback` route filter — the mobile money provider's callback.
 *
 * THIS IS THE FIRST ROUTE IN THE MODULE THAT IS NOT BEHIND `hms.auth`, and the
 * reason it can be is the same reason `hms.sync-key` exists: the caller is a
 * machine with no session. It is therefore authenticated by a secret in the
 * path, and that secret is the whole of the check.
 *
 * WHY IT MUST BE EXACTLY THIS STRICT
 * ----------------------------------
 * An unauthenticated callback that marks a collection paid is a free-money
 * endpoint. So this stage:
 *
 *   1. accepts only a token whose SHA-256 digest matches the digest of a
 *      LIVE, ACTIVE provider — compared with hash_equals in the domain rules,
 *      never with ===;
 *   2. refuses with ONE sentence whichever check failed, so the response does
 *      not tell a caller which tokens exist or which providers are switched off;
 *   3. hands the provider id on as a request attribute, and the controller acts
 *      on nothing else from the path.
 *
 * Even a request that passes this stage credits nothing: the callback only starts
 * a status check, and the provider's answer to that check is what confirms money.
 *
 * THE TOKEN IS IN THE PATH, so it reaches access logs. The mitigation is that a
 * token can be rotated at once from the provider's screen; the alternative, a
 * header, is one that the providers may not let an administrator set.
 */
final class MomoCallbackStage implements HttpStageContract
{
    /** The request attribute carrying the authenticated provider id. */
    public const string ATTRIBUTE = 'hms_momo_provider';

    public function handle(Request $request, callable $next): Response
    {
        $params = $request->attribute('route_params', []);
        $token  = \is_array($params) ? trim((string) ($params['token'] ?? '')) : '';

        $container = $request->container();

        if ($token === '' || $container === null) {
            return $this->refuse();
        }

        /** @var MobileMoneyServiceContract $service */
        $service    = $container->make(MobileMoneyServiceContract::class);
        $providerId = $service->providerIdForCallbackToken($token);

        if ($providerId === null) {
            return $this->refuse();
        }

        return $next($request->withAttribute(self::ATTRIBUTE, $providerId));
    }

    private function refuse(): Response
    {
        return Response::json([
            'error' => ['code' => 'hms.momo_unrecognised', 'message' => 'That callback is not recognised.'],
        ], 401);
    }
}
