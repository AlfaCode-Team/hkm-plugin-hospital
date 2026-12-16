<?php

declare(strict_types=1);

namespace Plugins\Hospital\Domain\Entities;

use Plugins\Hospital\Domain\Services\VisitTransition;
use Plugins\Hospital\Domain\ValueObjects\Role;
use Plugins\Hospital\Domain\ValueObjects\Uuid;
use Plugins\Hospital\Domain\ValueObjects\VisitStatus;
use Plugins\Hospital\Domain\ValueObjects\VisitType;

/**
 * One encounter, from registration to payment and discharge (SRS 1.3).
 *
 * The visit is where the whole system meets: the queues are its status, the
 * bill hangs off it, and every department's work is attached to it. So the
 * rules that must never be broken live here rather than in the four services
 * that move it —
 *
 *   a finished visit cannot be reopened,
 *   every status change is recorded with who made it and when (4.2), and
 *   a consultation that was charged for is not opened until it is paid for.
 *
 * The second is why `moveTo()` returns the log entry instead of the caller
 * writing one: a move that is recorded in `visits.status` but not in
 * `visit_status_log` is a gap in the audit trail that nothing would ever
 * detect.
 */
final class Visit
{
    /** @var list<array<string, mixed>> */
    private array $statusChanges = [];

    private function __construct(
        public readonly Uuid $id,
        public readonly string $visitNumber,
        public readonly Uuid $patientId,
        public readonly VisitType $type,
        private VisitStatus $status,
        private ?string $doctorId,
        private readonly ?string $admittedAt,
        private ?string $dischargedAt,
        private readonly ?string $consultationServiceId,
        private readonly int $consultationFee,
        private readonly bool $feeRequired,
    ) {
    }

    public static function open(
        Uuid $id,
        string $visitNumber,
        Uuid $patientId,
        VisitType $type,
        \DateTimeImmutable $at,
        ?string $consultationServiceId = null,
        int $consultationFee = 0,
        bool $feeRequired = false,
    ): self {
        return new self(
            id:           $id,
            visitNumber:  $visitNumber,
            patientId:    $patientId,
            type:         $type,
            status:       VisitStatus::Registered,
            doctorId:     null,
            // 4.3: an inpatient's admission date is stored from day one "so a
            // ward module can be added later" without a migration that has to
            // invent dates for the visits already in the database.
            admittedAt:   $type === VisitType::Inpatient ? $at->format('Y-m-d H:i:s') : null,
            dischargedAt: null,
            consultationServiceId: $consultationServiceId,
            consultationFee:       $consultationFee,
            // A fee of nothing is never "required": a free consultation that
            // claimed to be awaiting payment would stop a doctor for ever,
            // since no payment can clear a zero balance.
            feeRequired:           $feeRequired && $consultationFee > 0,
        );
    }

    /** @param array<string, mixed> $row */
    public static function reconstitute(array $row): self
    {
        return new self(
            id:           Uuid::from((string) $row['id']),
            visitNumber:  (string) $row['visit_no'],
            patientId:    Uuid::from((string) $row['patient_id']),
            type:         VisitType::parse((string) $row['type']),
            status:       VisitStatus::parse((string) $row['status']),
            doctorId:     isset($row['doctor_id']) && $row['doctor_id'] !== null ? (string) $row['doctor_id'] : null,
            admittedAt:   isset($row['admitted_at']) && $row['admitted_at'] !== null ? (string) $row['admitted_at'] : null,
            dischargedAt: isset($row['discharged_at']) && $row['discharged_at'] !== null ? (string) $row['discharged_at'] : null,
            consultationServiceId: isset($row['consultation_service_id']) && $row['consultation_service_id'] !== null
                ? (string) $row['consultation_service_id']
                : null,
            // Absent keys rather than null ones, because this also reconstitutes
            // rows read before the columns existed — a `SELECT` written against
            // the old schema, and a push from a branch node that has not taken
            // the migration yet. Both mean "no fee was recorded", which is the
            // same thing as an ungated visit.
            consultationFee: (int) ($row['consultation_fee'] ?? 0),
            feeRequired:     (bool) ($row['fee_required'] ?? false),
        );
    }

    public function status(): VisitStatus
    {
        return $this->status;
    }

    public function doctorId(): ?string
    {
        return $this->doctorId;
    }

    public function dischargedAt(): ?string
    {
        return $this->dischargedAt;
    }

    /**
     * Move the visit, recording who moved it.
     *
     * @param  list<Role> $roles  the mover's roles — a receptionist may step
     *                            outside the normal path (4.2)
     * @throws \DomainException   when the move is refused, with the reason in words
     */
    public function moveTo(VisitStatus $to, string $byUserId, array $roles, \DateTimeImmutable $at, string $note = ''): void
    {
        if (!VisitTransition::mayMove($this->status, $to, $roles)) {
            throw new \DomainException(VisitTransition::explain($this->status, $to));
        }

        $from         = $this->status;
        $this->status = $to;

        if ($to === VisitStatus::Closed || $to === VisitStatus::Cancelled) {
            $this->dischargedAt = $at->format('Y-m-d H:i:s');
        }

        $this->statusChanges[] = [
            'from'       => $from->value,
            'status'     => $to->value,
            'changed_by' => $byUserId,
            'changed_at' => $at->format('Y-m-d H:i:s'),
            'note'       => $note,
            // Recorded so an audit can tell a normal handover from a
            // receptionist reaching in. Both are allowed; they are not the same
            // event, and only one of them is worth asking about later.
            'manual'     => !VisitTransition::isOnward($from, $to),
        ];
    }

    /**
     * FR-3.8: "Must record which doctor attended each visit, since several
     * doctors may work at once."
     *
     * First one to open the consultation owns it. A later doctor picking the
     * visit up does not silently take the first one's name off the record —
     * that would rewrite who saw the patient.
     */
    public function attendedBy(string $doctorId): void
    {
        $this->doctorId ??= $doctorId;
    }

    public function consultationServiceId(): ?string
    {
        return $this->consultationServiceId;
    }

    public function consultationFee(): int
    {
        return $this->consultationFee;
    }

    public function feeRequired(): bool
    {
        return $this->feeRequired;
    }

    /**
     * What is still owed on the consultation fee, given what the visit's bill
     * has taken.
     *
     * MEASURED AGAINST THE BILL'S `paid`, NOT ITS `balance`. The balance is the
     * whole visit's: a doctor who orders two lab tests raises it, and a visit
     * opened with a procedure charge beside the consultation starts with both
     * in it. Neither tells anybody whether the fee at the door was settled.
     * `paid` does, because the consultation fee is the FIRST thing charged on a
     * visit — reception puts it on the bill as the visit is opened, before any
     * department has ordered anything — so the first money the cashier takes is
     * money against it.
     *
     * Zero when nothing was required, when the fee was free, and when enough
     * has been taken.
     */
    public function feeOutstanding(int $paidOnBill): int
    {
        if (!$this->feeRequired) {
            return 0;
        }

        return max(0, $this->consultationFee - max(0, $paidOnBill));
    }

    /**
     * The gate on the doctor's door.
     *
     * A hospital that charges for a consultation needs the money collected
     * before the consultation, not after it: once the patient has been seen
     * there is nothing left to withhold, and a bill chased afterwards is the
     * debt the debtors report (8.4) exists to list. So the visit refuses to be
     * opened rather than the doctor being trusted to check — a doctor reading a
     * queue of thirty cannot be asked to cross-reference a bill for each one.
     *
     * It is deliberately NOT a permission: an administrator is not more
     * entitled to treat an unpaid patient than a doctor is. Waiving the fee is
     * its own, visible gesture — reception opens the visit without the tick, or
     * the cashier settles the bill — and both leave a record. A permission
     * check here would have let the gate be stepped over silently.
     *
     * @throws \DomainException with the shortfall in words
     */
    public function assertConsultationFeeCleared(int $paidOnBill): void
    {
        $owed = $this->feeOutstanding($paidOnBill);

        if ($owed === 0) {
            return;
        }

        throw new \DomainException(sprintf(
            'The consultation fee on this visit has not been cleared. %s of %s is still owed, '
            . 'so the patient has to settle it at the cashier before a doctor can open the visit.',
            number_format($owed),
            number_format($this->consultationFee),
        ));
    }

    public function assertOpen(string $action): void
    {
        if ($this->status->isFinal()) {
            throw new \DomainException(sprintf(
                'This visit is %s. %s is not possible on a finished visit.',
                $this->status->label(),
                $action,
            ));
        }
    }

    /** @return list<array<string, mixed>>  returns AND clears */
    public function releaseStatusChanges(): array
    {
        $changes             = $this->statusChanges;
        $this->statusChanges = [];

        return $changes;
    }

    /** @return array<string, mixed> */
    public function toRow(): array
    {
        return [
            'id'            => $this->id->value,
            'visit_no'      => $this->visitNumber,
            'patient_id'    => $this->patientId->value,
            'type'          => $this->type->value,
            'status'        => $this->status->value,
            'doctor_id'     => $this->doctorId,
            'admitted_at'   => $this->admittedAt,
            'discharged_at' => $this->dischargedAt,
            'consultation_service_id' => $this->consultationServiceId,
            'consultation_fee'        => $this->consultationFee,
            'fee_required'            => $this->feeRequired ? 1 : 0,
        ];
    }
}
