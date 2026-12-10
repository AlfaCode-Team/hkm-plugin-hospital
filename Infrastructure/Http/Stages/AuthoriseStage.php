<?php

declare(strict_types=1);

namespace Plugins\Hospital\Infrastructure\Http\Stages;

use AlfacodeTeam\PhpServicePlatform\Kernel\Http\Request;
use AlfacodeTeam\PhpServicePlatform\Kernel\Http\Response;
use AlfacodeTeam\PhpServicePlatform\Kernel\Pipelines\Http\Contracts\HttpStageContract;
use Plugins\Hospital\Application\Context\HospitalContext;
use Plugins\Hospital\Domain\Services\PermissionMatrix;
use Plugins\Hospital\Domain\ValueObjects\AccessLevel;

/**
 * The `hms.can:<module>,<level>` route filter — SRS 3.2 at the door.
 *
 *   { "method": "POST", "path": "/pos/sales", "filters": ["hms.auth", "hms.can:pos,create"] }
 *
 * WHY HERE AS WELL AS IN THE SERVICE. Every service method already calls
 * `assertCan()`, and that is the authority — a CLI command or a queued job
 * reaches the same code and must be checked too. This stage is the cheap
 * outer gate: it refuses before the controller is constructed and before a
 * single row is read, and it puts the permission a route needs in
 * `module.json` where it can be READ rather than inferred by opening fourteen
 * services.
 *
 * Two gates agreeing is not duplication here; it is the difference between a
 * rule that is enforced and a rule that is merely written down.
 */
final class AuthoriseStage implements HttpStageContract
{
    public function handle(Request $request, callable $next): Response
    {
        $context = $request->attribute(HospitalContext::ATTRIBUTE);

        if (!$context instanceof HospitalContext) {
            // The route declared `hms.can` without `hms.auth`. A misconfigured
            // route must fail closed.
            return $this->refuse('Sign in to continue.', 401, 'hms.unauthenticated');
        }

        [$module, $level] = $this->requirement($request);

        if ($module === null) {
            // `hms.can` with no argument. Refusing is right: silently allowing
            // would turn a typo in module.json into an open endpoint.
            return $this->refuse('This endpoint is not configured correctly.', 403, 'hms.forbidden');
        }

        if ($context->can($module, $level)) {
            return $next($request);
        }

        return $this->refuse(
            sprintf('Your role does not allow this (%s).', $module),
            403,
            'hms.forbidden',
            [
                'module' => $module,
                'needed' => $level->value,
                // What they DO have, so a client can explain it rather than
                // just saying no.
                'held'   => PermissionMatrix::describe($context->roles)[$module]['level'] ?? null,
            ],
        );
    }

    /**
     * The module and level this route asked for.
     *
     * @return array{0: ?string, 1: AccessLevel}
     */
    private function requirement(Request $request): array
    {
        $args = $request->attribute('filter_args');
        $mine = \is_array($args) ? ($args['hms.can'] ?? []) : [];

        $module = isset($mine[0]) ? strtolower(trim((string) $mine[0])) : '';

        if ($module === '' || !\in_array($module, PermissionMatrix::modules(), true)) {
            return [null, AccessLevel::None];
        }

        try {
            // The default is the STRICTEST useful level. A route that forgets
            // to say what it needs demands full access rather than a view.
            $level = AccessLevel::parse((string) ($mine[1] ?? 'all'));
        } catch (\DomainException) {
            return [null, AccessLevel::None];
        }

        return [$module, $level === AccessLevel::None ? AccessLevel::All : $level];
    }

    /** @param array<string, mixed> $context */
    private function refuse(string $message, int $status, string $code, array $context = []): Response
    {
        return Response::json([
            'error' => ['code' => $code, 'message' => $message] + $context,
        ], $status);
    }
}
