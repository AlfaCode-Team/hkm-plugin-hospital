<?php

declare(strict_types=1);

namespace Plugins\Hospital\Application\Support;

use Plugins\Hospital\Application\Context\HospitalContext;

/**
 * Whether the request now running changed anything, and whether it said so.
 *
 * WHY THIS EXISTS
 * ---------------
 * Services audit by name — `patient.registered`, `stock.adjusted`, `visit.opened`
 * — and those are the lines the owner wants to read. But coverage was never
 * complete and could not be made complete by inspection: measured across the 31
 * services in this module, some record one line for nine writes, and two record
 * none at all. A service written next year will be no different. The audit log's
 * value is that an unexplained change is impossible, and that is a property of
 * the write path, not of anybody's diligence.
 *
 * So this records the two facts a fallback needs: something was committed, and no
 * audit line was recorded for it. {@see \Plugins\Hospital\Infrastructure\Http\Stages\AuditFallbackStage}
 * reads them at the end of the request and writes the missing line.
 *
 * WHY AN OBJECT AND NOT A STATIC
 * ------------------------------
 * A static would be shared by every request in the worker. Under PHP-FPM that is
 * merely untidy; under a long-running worker it is wrong — one clerk's change
 * would be attributed to the next request to arrive, which is a FALSE audit line,
 * and a false line is worse than a missing one. This is bound per request, so it
 * cannot outlive the act it describes.
 *
 * {@see UnitOfWork} and {@see AuditTrail} are both `final readonly` and hold this
 * by reference: the reference never changes, the counters behind it do.
 *
 * NOTHING HERE TOUCHES THE DATABASE. It is two booleans and a string.
 */
final class WriteLedger
{
    private bool $wrote = false;

    private bool $audited = false;

    /**
     * What the first committed act of this request called itself.
     *
     * THE FIRST, NOT THE LAST. {@see AuditTrail::record()} writes its line through
     * {@see UnitOfWork::write()} as well, under the description "Recording an
     * audit line" — so the last act of a request is often the logging of the one
     * before it. The first is the one somebody actually asked for.
     */
    private ?string $what = null;

    private ?string $userId = null;

    private ?string $username = null;

    private ?string $branchId = null;

    private ?string $ip = null;

    /** Something was committed. Called by {@see UnitOfWork::write()}. */
    public function noteWrite(string $what, HospitalContext $context): void
    {
        $this->wrote = true;

        if ($this->what !== null) {
            return;
        }

        $this->what     = $what;
        $this->userId   = $context->userId === '' ? null : $context->userId;
        $this->username = $context->username === '' ? null : $context->username;
        $this->branchId = $context->branchId;
        $this->ip       = $context->ip;
    }

    /**
     * An audit line was written for this request.
     *
     * An audit line is itself a write, so this leaves {@see $wrote} alone rather
     * than trying to discount it: {@see isSilent()} asks whether the request was
     * EXPLAINED, and a line that explains it answers that whatever else happened.
     */
    public function noteAudit(): void
    {
        $this->audited = true;
    }

    public function wrote(): bool
    {
        return $this->wrote;
    }

    public function audited(): bool
    {
        return $this->audited;
    }

    /** A change was committed with no audit line to explain it. */
    public function isSilent(): bool
    {
        return $this->wrote && !$this->audited;
    }

    public function what(): ?string
    {
        return $this->what;
    }

    public function userId(): ?string
    {
        return $this->userId;
    }

    public function username(): ?string
    {
        return $this->username;
    }

    public function branchId(): ?string
    {
        return $this->branchId;
    }

    public function ip(): ?string
    {
        return $this->ip;
    }
}
