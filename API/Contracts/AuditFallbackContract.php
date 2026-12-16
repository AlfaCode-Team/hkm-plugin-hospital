<?php

declare(strict_types=1);

namespace Plugins\Hospital\API\Contracts;

/**
 * The guarantee that no change to this hospital's data goes unattributed.
 *
 * WHY THIS IS PUBLISHED AND THE REST IS NOT
 * -----------------------------------------
 * The decision and the writing both belong inside this module, next to the
 * `WriteStamp` and the revision counter that make an audit line reach the owner's
 * cloud. What has to reach OUT is a single question asked once per request, by a
 * pipeline stage that runs in the kernel's scope: "did this request change
 * anything without saying so, and if it did, write the line."
 *
 * The first attempt had the stage resolve the ledger and the trail directly, and
 * the kernel refused it in as many words:
 *
 *     Cannot resolve internal [Plugins\Hospital\Application\Support\WriteLedger]
 *     from scope [kernel]. It is internal to scope [hospital.operations].
 *     Use the module's published contract from API/Contracts/ instead.
 *
 * Which is the right answer. A filter stage is NOT inside the module whose routes
 * it decorates — it is kernel-scope code that happens to run between that
 * module's stages — so the only thing it may hold is a contract. One method is
 * all it needs, and keeping it to one method is what stops this becoming a second
 * way into the audit log.
 */
interface AuditFallbackContract
{
    /**
     * What a fallback action name ends with.
     *
     * PUBLISHED, because every caller that builds an action string is outside
     * this module and there is now more than one of them: the pipeline stage,
     * which knows the route name, and the tenant console, which sub-dispatches
     * a controller and so never reaches the stage at all. A second copy of the
     * literal in the project would be a second thing to keep true, and the
     * whole value of the suffix is that one query finds every fallback line.
     */
    public const string UNNAMED_SUFFIX = '.unnamed';

    /**
     * Write a fallback audit line if this request committed a change that nothing
     * else recorded; otherwise do nothing.
     *
     * NEVER THROWS. A request that has already committed and already answered must
     * not be turned into a failure because the line explaining it could not be
     * written — the same rule the rest of the audit trail follows.
     *
     * @param  string               $action  Action string for the line, already
     *                                       suffixed so a fallback is recognisable.
     * @param  array<string, mixed> $details Recorded as JSON beside it.
     * @return bool                 Whether a line was written. For the tests; a
     *                              caller has nothing useful to do with it.
     */
    public function recordIfSilent(string $action, array $details = []): bool;
}
