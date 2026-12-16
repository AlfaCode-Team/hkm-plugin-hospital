<?php

declare(strict_types=1);

namespace Plugins\Hospital\Infrastructure\Http\Stages;

use AlfacodeTeam\PhpServicePlatform\Kernel\Http\Request;
use AlfacodeTeam\PhpServicePlatform\Kernel\Http\Response;
use AlfacodeTeam\PhpServicePlatform\Kernel\Pipelines\Http\Contracts\HttpStageContract;
use Plugins\Hospital\API\Contracts\AuditFallbackContract;

/**
 * The audit line that gets written when nothing else wrote one.
 *
 * WHAT IT GUARANTEES
 * ------------------
 * No request that changes this hospital's data goes unattributed. Services audit
 * by name and those lines are better — `patient.registered` says what happened
 * where this can only say that something did — so this never competes with them:
 * it fires only when {@see WriteLedger::isSilent()} reports a committed change
 * with no line to explain it.
 *
 * Measured before it existed: of the 31 services in this module, two recorded
 * nothing at all and several recorded one line for nine or more writes. Those
 * gaps are now covered without anybody having to find them.
 *
 * WHY THE ROUTE NAME IS THE ACTION
 * --------------------------------
 * Down in {@see \Plugins\Hospital\Application\Support\UnitOfWork} the only honest
 * description is "a transaction committed". Up here the request has a route name
 * — `hms.patients.store`, `hms.stock.adjust` — which is what the person did. It
 * is suffixed `.unnamed` so nobody mistakes one of these for a line a service
 * meant to write, and so they can be listed and turned into real ones.
 *
 * WHY A FILTER, AND WHY IT HOLDS ONLY A CONTRACT
 * ----------------------------------------------
 * A filter runs at `after.load`, which is the first moment this module is loaded
 * at all — but it is NOT inside this module's scope. It is kernel-scope code that
 * runs between the module's stages, and the kernel says so when asked for an
 * internal binding: "Cannot resolve internal [...WriteLedger] from scope
 * [kernel]". So the ledger and the trail stay internal and this holds
 * {@see AuditFallbackContract}, which is a published contract with one method.
 *
 * It is declared module-wide in `module.json` (`routeFilters`), so every route in
 * this module carries it, and it is registered as a filter ONLY — a stage wired
 * through both mechanisms runs twice, and a request that wrote once would collect
 * two fallback lines.
 *
 * ONE ROUTE NEEDED SAYING TWICE: `hms.auth.login` is vetoed by the project and
 * re-declared in `proj.json` to carry a rate limit, and a project re-declaration
 * does not inherit this module's `routeFilters`. It names `hms.audit` there. Sign-in
 * is also audited by name (`login.success`, `login.failed`), so it was covered
 * either way — but a re-declared route is the way a route can slip out of this.
 *
 * A filter still wraps the execute stage, so `$next()` returning is "the handler
 * has finished", which is the moment the ledger is complete.
 *
 * WHAT IT DOES NOT COVER: writes made outside an HTTP request. A worker job or a
 * CLI command has no route and no filter chain, so an unexplained write there is
 * still unexplained. Those paths are a much smaller surface and are listed in
 * `module.json` rather than being open-ended.
 *
 * IT HOLDS NO STATE. One instance per worker, shared by every request; everything
 * it reads comes off the request.
 */
final class AuditFallbackStage implements HttpStageContract
{
    public function handle(Request $request, callable $next): Response
    {
        $container = $request->container();

        if ($container === null || !$container->has(AuditFallbackContract::class)) {
            // Nothing to record with. This is not a failure: a request that never
            // loaded this module cannot have written any of its rows either.
            return $next($request);
        }

        // THE RESPONSE IS NOT CONSULTED, DELIBERATELY. A handler that committed a
        // change and then failed has still changed the data, and that is precisely
        // the case an audit log is kept for. A handler that failed before writing
        // anything leaves the ledger empty and produces no line.
        $response = $next($request);

        /** @var AuditFallbackContract $fallback */
        $fallback = $container->make(AuditFallbackContract::class);

        $fallback->recordIfSilent($this->action($request), [
            'method' => $request->method(),
            'path'   => $request->path(),
        ]);

        return $response;
    }

    /**
     * The action string for a line nobody named.
     *
     * The route NAME where there is one, because it is stable across a path
     * change and is what the rest of the system calls this endpoint. Method and
     * path are the fallback's fallback — a route declared without a name.
     */
    private function action(Request $request): string
    {
        $entry = $request->attribute('route_entry');
        $name  = is_array($entry) ? ($entry['name'] ?? null) : null;

        if (is_string($name) && $name !== '') {
            return $name . AuditFallbackContract::UNNAMED_SUFFIX;
        }

        return strtolower($request->method()) . ' ' . $request->path() . AuditFallbackContract::UNNAMED_SUFFIX;
    }
}
