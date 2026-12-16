<?php

declare(strict_types=1);

namespace Plugins\Hospital\Application\Support;

use Plugins\Hospital\Application\Context\HospitalContext;
use Plugins\Hospital\Application\Context\WriteStamp;
use Plugins\Hospital\Infrastructure\Persistence\AuditRepository;

/**
 * SRS 3.4's audit log, written so that it actually reaches the owner.
 *
 * WHY THIS EXISTS AND IS NOT JUST AuditRepository::record()
 * ---------------------------------------------------------
 * `hms_audit_log` is in {@see \Plugins\Hospital\Infrastructure\Persistence\SyncCatalogue}
 * TRANSACTIONAL list, because 3.4's log is for the OWNER and the owner reads
 * the cloud. A pull is "every row whose `rev` is above the cursor you hold", and
 * the lowest cursor anybody can hold is zero.
 *
 * So a line written with `rev = 0` satisfies `rev > 0` never, and stays on the
 * branch for ever. Every one of the thirty-three audit calls in this module
 * used to be exactly that: they ran AFTER their transaction had committed,
 * where no `WriteStamp` exists, so they took the parameter's default of zero.
 * Thirty-three lines a day, none of which the owner could see, and nothing
 * anywhere reported a problem.
 *
 * Writing the line inside the operation's own transaction was the obvious fix
 * and is the wrong one: `AuditRepository::record()` deliberately swallows its
 * failures, so an audit insert that poisoned a transaction would roll back a
 * sale and report success. The log must not be able to do that.
 *
 * So each line gets its OWN transaction, and therefore its own revision,
 * reserved under the same lock as everything else — which also keeps the
 * revisions strictly ordered, the property {@see SequenceRepository} exists to
 * protect. A logged action is a human one (a sign-in, a void, a price change),
 * never a loop, so one short transaction per line costs nothing.
 *
 * {@see \Tests\Unit\Plugins\Hospital\Integration\AuditAndPasswordPolicyTest}
 * fails if a line is ever written with no revision again.
 */
final readonly class AuditTrail
{
    public function __construct(
        private AuditRepository $audit,
        private UnitOfWork $work,

        /**
         * The request's write ledger, when one is bound. Marked once a line is
         * actually in the table, so that a request which explained itself does not
         * also collect a fallback line. Nullable for the same reason as
         * {@see UnitOfWork}'s: logging must not depend on being counted.
         */
        private ?WriteLedger $ledger = null,
    ) {
    }

    /**
     * Record one line. The signature is {@see AuditRepository::record()}'s
     * without the revision, which is this class's whole job.
     *
     * NEVER THROWS. A hospital that cannot sell medicine because its logging is
     * unhappy has been made worse by its audit trail; a missing line is bad and
     * a till that will not open is worse.
     *
     * @param array<string, mixed> $details
     */
    public function record(
        ?string $branchId,
        ?string $userId,
        ?string $username,
        string $action,
        ?string $entity,
        ?string $entityId,
        array $details,
        ?string $ip,
        string $now,
    ): void {
        $context = HospitalContext::machine($branchId, '', 'audit');

        try {
            $this->work->write($context, 'Recording an audit line', function ($stamp) use (
                $branchId, $userId, $username, $action, $entity, $entityId, $details, $ip, $now
            ): void {
                $this->audit->record(
                    $branchId, $userId, $username, $action, $entity, $entityId,
                    $details, $ip, $now, $stamp->rev,
                );
            });

            // THE REQUEST IS NOW EXPLAINED. Only once the line is in the table:
            // marked before the write, the swallowed failure below would leave the
            // request recorded as audited and the fallback would not fire — turning
            // a deliberately swallowed failure into a silent one.
            $this->ledger?->noteAudit();
        } catch (\Throwable) {
            // See the class note. The log never breaks the hospital.
        }
    }

    // ── Pass-throughs ────────────────────────────────────────────────────────
    //
    // `AuditRepository` fronts THREE tables — the audit log, the in-app
    // notifications of 5.12 and the print log of PRN-4 — because all three are
    // records *about* the hospital's work rather than part of it. Only the
    // audit log has the revision problem this class exists to solve: a
    // notification and a print line are written by a service that already holds
    // a `WriteStamp`, inside its own transaction, with a real revision already.
    //
    // They are forwarded verbatim, and said to be forwarded, so that a service
    // takes ONE collaborator for that repository rather than two that differ
    // only in which method it may call.

    /** @param array<string, mixed> $columns */
    public function notify(array $columns, WriteStamp $stamp): void
    {
        $this->audit->notify($columns, $stamp);
    }

    /**
     * @param  list<string> $roles
     * @return list<array<string, mixed>>
     */
    public function unreadFor(?string $branchId, string $userId, array $roles, int $limit = 50): array
    {
        return $this->audit->unreadFor($branchId, $userId, $roles, $limit);
    }

    public function markRead(string $id, string $userId, string $now): int
    {
        return $this->audit->markRead($id, $userId, $now);
    }

    public function printCount(string $document, string $documentId): int
    {
        return $this->audit->printCount($document, $documentId);
    }

    /** @param array<string, mixed> $columns */
    public function recordPrint(array $columns, WriteStamp $stamp): void
    {
        $this->audit->recordPrint($columns, $stamp);
    }

    /**
     * @param  array<string, mixed> $filters
     * @return array{data: list<array<string, mixed>>, total: int}
     */
    public function search(?string $branchId, array $filters, int $limit, int $offset): array
    {
        return $this->audit->search($branchId, $filters, $limit, $offset);
    }
}
