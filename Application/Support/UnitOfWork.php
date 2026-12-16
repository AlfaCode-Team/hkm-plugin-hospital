<?php

declare(strict_types=1);

namespace Plugins\Hospital\Application\Support;

use AlfacodeTeam\PhpServicePlatform\Kernel\Database\TransactionManager;
use AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\ServiceException;
use AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\ValidationException;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\ClockPort;
use Plugins\Hospital\Application\Context\HospitalContext;
use Plugins\Hospital\Application\Context\WriteStamp;
use Plugins\Hospital\Infrastructure\Persistence\SequenceRepository;

/**
 * The write shape, in one place: begin, reserve the revision INSIDE the
 * transaction, hand the caller a stamp, commit — or roll back and translate.
 *
 * Every mutating method in this module goes through here, and that is the point.
 * The SRS asks for three things that are each easy to get right once and easy
 * to forget on the fourteenth service method:
 *
 *   7.3   "Power cut mid-transaction → Database transactions are atomic. A
 *          half-saved sale must never exist."
 *   SYNC-4 a row with no revision never reaches the cloud.
 *   7.3   "Client clock is wrong → All timestamps are set by the branch server
 *          clock, not the client PC."
 *
 * The revision is taken FIRST, before any other statement, because that row
 * lock is also what serialises writers on this branch — which is what makes the
 * printed number counters safe (6.3) and what guarantees revisions commit in
 * the order they were issued. A revision reserved by a transaction that commits
 * LATER than a higher one would leave a permanent hole in the cloud's copy: the
 * cursor would step past it and nothing would ever look back.
 */
final readonly class UnitOfWork
{
    public function __construct(
        private TransactionManager $transaction,
        private SequenceRepository $sequences,
        private ClockPort $clock,

        /**
         * The request's write ledger, when one is bound.
         *
         * NULLABLE BECAUSE A WRITE DOES NOT DEPEND ON BEING COUNTED. A worker
         * job, a CLI command and a test that builds this class by hand all write
         * legitimately with nothing watching, and none of them should have to
         * construct a ledger to be allowed to. See {@see WriteLedger}.
         */
        private ?WriteLedger $ledger = null,
    ) {
    }

    /**
     * Run $work inside a transaction, with a stamp carrying this branch's next
     * revision.
     *
     * @template T
     * @param  callable(WriteStamp): T $work
     * @return T
     * @throws ServiceException
     */
    public function write(HospitalContext $context, string $what, callable $work): mixed
    {
        $now = $this->now();

        $this->transaction->begin();

        try {
            $stamp = WriteStamp::of(
                branchId: $context->branchId,
                userId:   $context->userId === '' ? null : $context->userId,
                deviceId: $context->deviceId,
                at:       $now,
                rev:      $this->sequences->nextRevision($context->branchId, $now->format('Y-m-d H:i:s')),
            );

            $result = $work($stamp);

            $this->transaction->commit();

            // AFTER THE COMMIT, NEVER BEFORE THE BODY. A rolled-back act changed
            // nothing, and marking it earlier would have the fallback write a
            // "something happened here" line for a transaction that did not
            // happen — a false entry in the one table that must not hold any.
            $this->ledger?->noteWrite($what, $context);

            return $result;
        } catch (\Throwable $e) {
            $this->transaction->rollback();

            // A domain refusal is the user being told "no" in words they can
            // act on — "only 3 in stock, 5 requested". Wrapping it in a generic
            // service failure would replace that with "something went wrong",
            // which is the one message nobody can do anything about.
            if ($e instanceof \DomainException) {
                throw $e;
            }

            if ($e instanceof ServiceException) {
                throw $e;
            }

            // A VALIDATION failure is the same kind of thing as a domain
            // refusal: the user being told which box is wrong, in words they
            // can act on, with the FIELD attached so the client can put the
            // message under it.
            //
            // Wrapping it replaced "Say why. This is recorded in the audit
            // log." with "Recording a referral could not be completed." —
            // which names no field, says nothing actionable, and reads as a
            // system fault for what is an empty text box. Every service in
            // this module reads some input inside its transaction, so this
            // affected all of them.
            if ($e instanceof ValidationException) {
                throw $e;
            }

            throw new ServiceException(
                $what . ' could not be completed.',
                layer:    'service.hospital',
                context:  ['action' => $what],
                previous: $e,
            );
        }
    }

    /**
     * The branch server's clock, in the hospital's own timezone.
     *
     * 7.3 is explicit that the client PC's clock is not to be trusted — four
     * Windows machines on a LAN with no internet drift, and one of them is
     * always an hour out. Every timestamp this module writes comes from here.
     */
    public function now(): \DateTimeImmutable
    {
        return $this->clock->now()->setTimezone($this->zone());
    }

    public function zone(): \DateTimeZone
    {
        $name = (string) (env('HMS_TIMEZONE') ?: 'Africa/Kampala');

        try {
            return new \DateTimeZone($name);
        } catch (\Throwable) {
            // A mistyped HMS_TIMEZONE must not stop the hospital working. The
            // fallback is the client's own zone, and the shift boundaries then
            // land where the SRS says they do (3.3).
            return new \DateTimeZone('Africa/Kampala');
        }
    }

    public function today(): string
    {
        return $this->now()->format('Y-m-d');
    }

    public function stampedNow(): string
    {
        return $this->now()->format('Y-m-d H:i:s');
    }
}
