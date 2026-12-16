<?php

declare(strict_types=1);

namespace Plugins\Hospital\Application\Support;

use Plugins\Hospital\API\Contracts\AuditFallbackContract;

/**
 * Decides whether this request owes the audit log a line, and writes it.
 *
 * This is the whole of the fallback's thinking. The stage that calls it is glue:
 * it supplies the action string, because only the pipeline knows the route name.
 *
 * Everything it needs is internal to this module — the ledger that the write path
 * marks, and the trail that reserves a revision per line — which is exactly why
 * {@see AuditFallbackContract} exists rather than the stage holding these two.
 */
final readonly class AuditFallback implements AuditFallbackContract
{
    public function __construct(
        private WriteLedger $ledger,
        private AuditTrail $audit,

        /**
         * Only for its clock. Every other line in `hms_audit_log` is stamped
         * `$this->work->now()` by the service that writes it, which in a test is
         * a fixed clock and in Kampala is `HMS_TIMEZONE` — so a fallback line
         * reading the machine's wall clock instead would be the one row in the
         * table whose time means something different from its neighbours'.
         */
        private UnitOfWork $work,
    ) {
    }

    public function recordIfSilent(string $action, array $details = []): bool
    {
        if (!$this->ledger->isSilent()) {
            return false;
        }

        try {
            $this->audit->record(
                $this->ledger->branchId(),
                $this->ledger->userId(),
                $this->ledger->username(),
                $action,
                // THE LOG ITSELF IS THE ENTITY. There is no single row to point at
                // — the request may have written several tables — so naming one
                // would be a guess presented as a fact.
                'hms_audit_log',
                null,
                $details + [
                    // The prose UnitOfWork already had for its failure message
                    // ("Recording a referral"), which is the nearest thing to a
                    // statement of what the request was trying to do.
                    'act'  => $this->ledger->what(),
                    'note' => 'No service recorded an audit line for this request.',
                ],
                $this->ledger->ip(),
                $this->work->now()->format('Y-m-d H:i:s'),
            );

            return true;
        } catch (\Throwable) {
            // {@see AuditTrail::record()} already swallows its own failures; this
            // is belt and braces for the construction above, and keeps the promise
            // the contract makes.
            return false;
        }
    }
}
