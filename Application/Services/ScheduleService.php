<?php

declare(strict_types=1);

namespace Plugins\Hospital\Application\Services;

use Plugins\Hospital\API\Contracts\ScheduleServiceContract;
use Plugins\Hospital\API\Contracts\VisitServiceContract;
use Plugins\Hospital\Application\Context\HospitalContext;
use Plugins\Hospital\Application\Context\WriteStamp;
use Plugins\Hospital\Application\Support\AuditTrail;
use Plugins\Hospital\Application\Support\Input;
use Plugins\Hospital\Application\Support\UnitOfWork;
use Plugins\Hospital\Domain\Services\Diary;
use Plugins\Hospital\Domain\ValueObjects\AccessLevel;
use Plugins\Hospital\Domain\ValueObjects\AppointmentStatus;
use Plugins\Hospital\Domain\ValueObjects\Uuid;
use Plugins\Hospital\Infrastructure\Persistence\PatientRepository;
use Plugins\Hospital\Infrastructure\Persistence\ScheduleRepository;
use Plugins\Hospital\Infrastructure\Persistence\SequenceRepository;
use Plugins\Hospital\Infrastructure\Persistence\UserRepository;

/**
 * The appointment book, the recall list, the rota and leave.
 *
 * TWO DECISIONS WORTH KNOWING
 * ---------------------------
 * 1. An appointment NEVER enters a queue. It becomes a visit at {@see arrive()}
 *    and not a moment before, because the triage queue is the one screen that
 *    must contain only people who are in the building. A booking that appeared
 *    there would have a nurse calling the name of somebody at home.
 *
 * 2. No-shows are swept BY A PERSON opening the diary, not by a timer. A clinic
 *    running ninety minutes late would otherwise have its whole morning marked
 *    absent while those patients are sitting in the corridor.
 */
final readonly class ScheduleService implements ScheduleServiceContract
{
    public function __construct(
        private ScheduleRepository $schedule,
        private PatientRepository $patients,
        private UserRepository $users,
        private VisitServiceContract $visits,
        private SequenceRepository $sequences,
        private AuditTrail $audit,
        private UnitOfWork $work,
    ) {
    }

    // ── Appointments ─────────────────────────────────────────────────────────

    public function appointments(HospitalContext $context, array $filters): array
    {
        $context->assertCan('appointments', AccessLevel::View);

        $paging = Input::paging($filters, default: 100);
        $where  = [
            'status'     => Input::optionalString($filters, 'status', 16),
            'staff_id'   => Input::optionalUuid($filters, 'staff_id'),
            'patient_id' => Input::optionalUuid($filters, 'patient_id'),
            'speciality' => Input::optionalString($filters, 'speciality', 80),
        ];

        // A diary with no window is the whole history, which is never what the
        // clinic wants and is the one query that gets slower every month. The
        // default is today.
        $from = Input::date($filters, 'from', required: false) ?? $this->work->today();
        $to   = Input::date($filters, 'to', required: false) ?? $from;

        $where['from'] = $from . ' 00:00:00';
        $where['to']   = (new \DateTimeImmutable($to))->modify('+1 day')->format('Y-m-d 00:00:00');

        $page = $this->schedule->appointments(
            $context->branchFilterFor('appointments'),
            $where,
            $paging['perPage'],
            $paging['offset'],
        );

        return ['data' => $page['data'], 'page' => $paging['page'],
                'perPage' => $paging['perPage'], 'total' => $page['total']];
    }

    public function showAppointment(HospitalContext $context, string $appointmentId): array
    {
        $context->assertCan('appointments', AccessLevel::View);

        return $this->requireAppointment($context, $appointmentId);
    }

    public function book(HospitalContext $context, array $input): array
    {
        $context->assertCan('appointments', AccessLevel::Create);

        $branch    = $context->branchFilterFor('appointments');
        $patientId = Input::uuid($input, 'patient_id');

        if ($this->patients->find($patientId, $branch) === null) {
            throw Input::refuse('patient_id', 'That patient was not found.');
        }

        [$startsAt, $endsAt] = $this->window($input);

        $staffId = $this->staffId($context, $input);
        $id      = Uuid::v4()->value;

        $this->work->write($context, 'Booking an appointment', function (WriteStamp $stamp) use (
            $context, $id, $patientId, $staffId, $startsAt, $endsAt, $input, $branch
        ): void {
            // THE CLASH CHECK, INSIDE THE TRANSACTION. Two clerks booking the
            // same consultant for the same 10:00 is the ordinary race on a
            // four-PC LAN, and a check made before the transaction opens does
            // not see the other one.
            $this->assertFree($branch, $staffId, $startsAt, $endsAt);

            $this->schedule->insertAppointment([
                'id'               => $id,
                'appointment_no'   => $this->sequences->nextNumber(
                    (string) $context->branchId, $context->branchCode, 'appointment', $stamp->at,
                ),
                'patient_id'       => $patientId,
                'staff_id'         => $staffId,
                'speciality'       => Input::optionalString($input, 'speciality', 80),
                'starts_at'        => $startsAt,
                'ends_at'          => $endsAt,
                'status'           => AppointmentStatus::Booked->value,
                'category'         => Input::optionalString($input, 'category', 48),
                'notes'            => Input::optionalString($input, 'notes', 2000),
                'visit_id'         => null,
                'arrived_at'       => null,
                'followup_id'      => Input::optionalUuid($input, 'followup_id'),
                'reminder_sent_at' => null,
                'cancelled_at'     => null,
                'cancelled_by'     => null,
                'cancel_reason'    => null,
            ], $stamp);

            // A booking made from the recall list closes it: the patient has a
            // day, so they are no longer somebody to ring.
            $followupId = Input::optionalUuid($input, 'followup_id');

            if ($followupId !== null) {
                $this->schedule->updateFollowup($followupId, [
                    'status'         => 'booked',
                    'appointment_id' => $id,
                    'contacted_at'   => $stamp->at,
                    'contacted_by'   => $context->userId === '' ? null : $context->userId,
                ], $stamp);
            }
        });

        $this->log($context, 'appointment.booked', 'appointment', $id, [
            'patient_id' => $patientId, 'starts_at' => $startsAt,
        ]);

        return $this->requireAppointment($context, $id);
    }

    public function reschedule(HospitalContext $context, string $appointmentId, array $input): array
    {
        $context->assertCan('appointments', AccessLevel::Create);

        $branch      = $context->branchFilterFor('appointments');
        $appointment = $this->requireAppointment($context, $appointmentId);
        $status      = AppointmentStatus::parse((string) $appointment['status']);

        if (!$status->isChangeable()) {
            throw Input::refuse('appointment', sprintf(
                'That appointment cannot be moved — it is already marked "%s".',
                $status->label(),
            ));
        }

        [$startsAt, $endsAt] = $this->window($input);

        $staffId = \array_key_exists('staff_id', $input)
            ? $this->staffId($context, $input)
            : ($appointment['staff_id'] === null ? null : (string) $appointment['staff_id']);

        $this->work->write($context, 'Moving an appointment', function (WriteStamp $stamp) use (
            $appointmentId, $staffId, $startsAt, $endsAt, $branch
        ): void {
            // Ignoring ITSELF, or a booking nudged by ten minutes would clash
            // with the slot it is leaving.
            $this->assertFree($branch, $staffId, $startsAt, $endsAt, $appointmentId);

            $this->schedule->updateAppointment($appointmentId, [
                'staff_id'  => $staffId,
                'starts_at' => $startsAt,
                'ends_at'   => $endsAt,
            ], $stamp);
        });

        $this->log($context, 'appointment.moved', 'appointment', $appointmentId, ['starts_at' => $startsAt]);

        return $this->requireAppointment($context, $appointmentId);
    }

    public function cancelAppointment(HospitalContext $context, string $appointmentId, array $input): array
    {
        $context->assertCan('appointments', AccessLevel::Create);

        $appointment = $this->requireAppointment($context, $appointmentId);
        $status      = AppointmentStatus::parse((string) $appointment['status']);

        if ($status->isClosed()) {
            throw Input::refuse('appointment', 'That appointment is already closed.');
        }

        $reason = Input::reason($input);

        $this->work->write($context, 'Cancelling an appointment', function (WriteStamp $stamp) use (
            $context, $appointmentId, $reason
        ): void {
            $this->schedule->updateAppointment($appointmentId, [
                'status'        => AppointmentStatus::Cancelled->value,
                'cancelled_at'  => $stamp->at,
                'cancelled_by'  => $context->userId === '' ? null : $context->userId,
                'cancel_reason' => $reason,
            ], $stamp);
        });

        $this->log($context, 'appointment.cancelled', 'appointment', $appointmentId, ['reason' => $reason]);

        return $this->requireAppointment($context, $appointmentId);
    }

    public function arrive(HospitalContext $context, string $appointmentId, array $input): array
    {
        $context->assertCan('appointments', AccessLevel::Create);
        $context->assertCan('visits', AccessLevel::Create);

        $appointment = $this->requireAppointment($context, $appointmentId);
        $status      = AppointmentStatus::parse((string) $appointment['status']);

        if ($status === AppointmentStatus::Arrived && $appointment['visit_id'] !== null) {
            // Already here. Hand back the visit rather than opening a second
            // one — a double-clicked "arrived" is a thing that happens, and two
            // visits for one attendance is two bills.
            return $this->requireAppointment($context, $appointmentId);
        }

        if ($status->isClosed()) {
            throw Input::refuse('appointment', sprintf(
                'That appointment is marked "%s".',
                $status->label(),
            ));
        }

        // The visit is opened through the VISIT SERVICE, so registration fees,
        // the status log and the queue all behave exactly as they do for a
        // patient who walked in off the street. An appointment is not a
        // different kind of visit.
        $visit = $this->visits->open($context, [
            'patient_id'  => (string) $appointment['patient_id'],
            'type'        => Input::oneOf($input, 'type', ['walk_in', 'opd', 'ipd'], default: 'opd'),
            'complaint'   => Input::optionalString($input, 'complaint', 255)
                ?? ($appointment['notes'] === null ? null : mb_substr((string) $appointment['notes'], 0, 255)),
            'service_ids' => $input['service_ids'] ?? [],
            'doctor_id'   => $appointment['staff_id'],
        ]);

        $visitId = (string) ($visit['visit']['id'] ?? $visit['id']);

        $this->work->write($context, 'Recording an arrival', function (WriteStamp $stamp) use (
            $appointmentId, $visitId
        ): void {
            $this->schedule->updateAppointment($appointmentId, [
                'status'     => AppointmentStatus::Arrived->value,
                'arrived_at' => $stamp->at,
                'visit_id'   => $visitId,
            ], $stamp);
        });

        $this->log($context, 'appointment.arrived', 'appointment', $appointmentId, ['visit_id' => $visitId]);

        return $this->requireAppointment($context, $appointmentId) + ['visit' => $visit];
    }

    public function sweepNoShows(HospitalContext $context, array $input): array
    {
        $context->assertCan('appointments', AccessLevel::Create);

        $grace  = Input::int($input, 'grace_minutes', min: 0, max: 1440, required: false) ?? 30;
        $cutoff = $this->work->now()->modify('-' . $grace . ' minutes')->format('Y-m-d H:i:s');

        $missed = $this->schedule->appointments(
            $context->branchFilterFor('appointments'),
            ['missed_before' => $cutoff],
            500,
            0,
        )['data'];

        if ($missed === []) {
            return ['marked' => 0, 'appointments' => []];
        }

        $this->work->write($context, 'Marking no-shows', function (WriteStamp $stamp) use ($missed): void {
            foreach ($missed as $appointment) {
                $this->schedule->updateAppointment((string) $appointment['id'], [
                    'status' => AppointmentStatus::NoShow->value,
                ], $stamp);
            }
        });

        $this->log($context, 'appointment.no_show_sweep', 'appointment', '', ['marked' => \count($missed)]);

        return ['marked' => \count($missed), 'appointments' => $missed];
    }

    // ── The recall list ──────────────────────────────────────────────────────

    public function followups(HospitalContext $context, array $filters): array
    {
        $context->assertCan('appointments', AccessLevel::View);

        $paging = Input::paging($filters, default: 50);
        $where  = [
            'status'      => Input::optionalString($filters, 'status', 16) ?? 'pending',
            'patient_id'  => Input::optionalUuid($filters, 'patient_id'),
            'assigned_to' => Input::optionalUuid($filters, 'assigned_to'),
        ];

        // "Due by" defaults to today: the recall list is who to ring NOW, not
        // everybody who will ever need calling.
        $where['due_by'] = Input::date($filters, 'due_by', required: false) ?? $this->work->today();

        $page = $this->schedule->followups(
            $context->branchFilterFor('appointments'),
            $where,
            $paging['perPage'],
            $paging['offset'],
        );

        return ['data' => $page['data'], 'page' => $paging['page'],
                'perPage' => $paging['perPage'], 'total' => $page['total']];
    }

    public function recordFollowup(HospitalContext $context, array $input): array
    {
        $context->assertCan('appointments', AccessLevel::Create);

        $branch    = $context->branchFilterFor('appointments');
        $patientId = Input::uuid($input, 'patient_id');

        if ($this->patients->find($patientId, $branch) === null) {
            throw Input::refuse('patient_id', 'That patient was not found.');
        }

        $id = Uuid::v4()->value;

        $columns = [
            'id'             => $id,
            'patient_id'     => $patientId,
            'visit_id'       => Input::optionalUuid($input, 'visit_id'),
            'due_on'         => Input::date($input, 'due_on'),
            'reason'         => Input::string($input, 'reason', 500),
            'status'         => 'pending',
            'assigned_to'    => Input::optionalUuid($input, 'assigned_to'),
            'appointment_id' => null,
            'contacted_at'   => null,
            'contacted_by'   => null,
            'outcome'        => null,
        ];

        $this->work->write($context, 'Recording a follow-up', function (WriteStamp $stamp) use ($columns): void {
            $this->schedule->insertFollowup($columns, $stamp);
        });

        $this->log($context, 'followup.recorded', 'followup', $id, ['due_on' => $columns['due_on']]);

        return $this->schedule->followup($id, $branch) ?? [];
    }

    public function closeFollowup(HospitalContext $context, string $followupId, array $input): array
    {
        $context->assertCan('appointments', AccessLevel::Create);

        $branch    = $context->branchFilterFor('appointments');
        $followup  = $this->schedule->followup($followupId, $branch);

        if ($followup === null) {
            throw Input::refuse('followup_id', 'That follow-up was not found.');
        }

        $status = Input::oneOf($input, 'status', ['done', 'cancelled'], default: 'done');

        $this->work->write($context, 'Closing a follow-up', function (WriteStamp $stamp) use (
            $context, $followupId, $status, $input
        ): void {
            $this->schedule->updateFollowup($followupId, [
                'status'       => $status,
                'outcome'      => Input::optionalString($input, 'outcome', 2000),
                'contacted_at' => $stamp->at,
                'contacted_by' => $context->userId === '' ? null : $context->userId,
            ], $stamp);
        });

        $this->log($context, 'followup.closed', 'followup', $followupId, ['status' => $status]);

        return $this->schedule->followup($followupId, $branch) ?? [];
    }

    // ── Rota ─────────────────────────────────────────────────────────────────

    public function rota(HospitalContext $context, array $filters): array
    {
        $context->assertCan('appointments', AccessLevel::View);

        return $this->schedule->rota($context->branchFilterFor('appointments'), [
            'user_id'    => Input::optionalUuid($filters, 'user_id'),
            'department' => Input::optionalString($filters, 'department', 80),
            'on_date'    => Input::date($filters, 'on_date', required: false),
        ]);
    }

    public function addRotaLine(HospitalContext $context, array $input): array
    {
        $context->assertCan('appointments', AccessLevel::All);

        $branch = $context->branchFilterFor('appointments');
        $userId = Input::uuid($input, 'user_id');

        if ($this->users->find($userId) === null) {
            throw Input::refuse('user_id', 'That member of staff was not found.');
        }

        $onDate  = Input::date($input, 'on_date', required: false);
        $weekday = Input::int($input, 'weekday', min: 0, max: 6, required: false);

        // EXACTLY ONE. A line with neither matches no day at all and would sit
        // in the rota looking like a shift nobody ever works; a line with both
        // is two different claims about when somebody is on duty.
        if ($onDate === null && $weekday === null) {
            throw Input::refuse('weekday', 'Give either a weekday for a standing rota, or a date for one day.');
        }

        if ($onDate !== null && $weekday !== null) {
            throw Input::refuse('on_date', 'Give a weekday or a date, not both.');
        }

        $id = Uuid::v4()->value;

        $columns = [
            'id'            => $id,
            'user_id'       => $userId,
            'weekday'       => $weekday,
            'on_date'       => $onDate,
            'starts_at'     => $this->timeOfDay($input, 'starts_at'),
            'ends_at'       => $this->timeOfDay($input, 'ends_at'),
            'department'    => Input::optionalString($input, 'department', 80),
            'schedule_type' => Input::oneOf($input, 'schedule_type', ['shift', 'clinic', 'on_call'], default: 'shift'),
            'is_active'     => 1,
            'notes'         => Input::optionalString($input, 'notes', 255),
        ];

        if ($columns['ends_at'] <= $columns['starts_at']) {
            throw Input::refuse('ends_at', 'A shift has to end after it starts.');
        }

        $this->work->write($context, 'Adding a rota line', function (WriteStamp $stamp) use ($columns): void {
            $this->schedule->insertRota($columns, $stamp);
        });

        $this->log($context, 'rota.added', 'rota', $id, ['user_id' => $userId]);

        return $columns;
    }

    public function removeRotaLine(HospitalContext $context, string $rotaId, array $input): void
    {
        $context->assertCan('appointments', AccessLevel::All);

        $reason = Input::reason($input);

        $this->work->write($context, 'Removing a rota line', function (WriteStamp $stamp) use ($rotaId, $reason): void {
            $this->schedule->voidRota($rotaId, $reason, $stamp);
        });

        $this->log($context, 'rota.removed', 'rota', $rotaId, ['reason' => $reason]);
    }

    // ── Leave ────────────────────────────────────────────────────────────────

    public function leaveRequests(HospitalContext $context, array $filters): array
    {
        $context->assertCan('appointments', AccessLevel::View);

        $paging = Input::paging($filters, default: 50);
        $where  = [
            'status'     => Input::optionalString($filters, 'status', 16),
            'leave_type' => Input::optionalString($filters, 'leave_type', 24),
            'user_id'    => Input::optionalUuid($filters, 'user_id'),
        ];

        // Staff who are not administrative see only their OWN requests. Leave
        // is personal, and a rota screen that listed everybody's sick leave
        // would be a confidentiality problem rather than a feature.
        if (!$context->isAdministrative()) {
            $where['user_id'] = $context->userId;
        }

        $page = $this->schedule->leaveRequests(
            $context->branchFilterFor('appointments'),
            $where,
            $paging['perPage'],
            $paging['offset'],
        );

        return ['data' => $page['data'], 'page' => $paging['page'],
                'perPage' => $paging['perPage'], 'total' => $page['total']];
    }

    public function applyForLeave(HospitalContext $context, array $input): array
    {
        $context->assertCan('appointments', AccessLevel::View);

        $branch = $context->branchFilterFor('appointments');

        // Anybody may apply for THEIR OWN leave; only an administrator may
        // file it on somebody else's behalf.
        $userId = Input::optionalUuid($input, 'user_id') ?? $context->userId;

        if ($userId !== $context->userId && !$context->isAdministrative()) {
            throw Input::refuse('user_id', 'You can only apply for your own leave.');
        }

        $from = Input::date($input, 'from_date');
        $to   = Input::date($input, 'to_date');
        $days = Diary::leaveDays($from, $to);

        if ($days === 0) {
            throw Input::refuse('to_date', 'Leave has to end on or after the day it starts.');
        }

        $clashes = $this->schedule->leaveRequests($branch, [
            'user_id'          => $userId,
            'status'           => 'approved',
            'overlapping_from' => $from,
            'overlapping_to'   => $to,
        ], 5, 0);

        if ($clashes['total'] > 0) {
            throw Input::refuse('from_date', 'That overlaps leave already approved for those days.');
        }

        $id = Uuid::v4()->value;

        $columns = [
            'id'             => $id,
            'user_id'        => $userId,
            'leave_type'     => Input::oneOf($input, 'leave_type',
                ['annual', 'sick', 'maternity', 'compassionate', 'unpaid'], default: 'annual'),
            'from_date'      => $from,
            'to_date'        => $to,
            'days'           => $days,
            'reason'         => Input::optionalString($input, 'reason', 2000),
            'status'         => 'pending',
            'decided_at'     => null,
            'decided_by'     => null,
            'decision_notes' => null,
        ];

        $this->work->write($context, 'Applying for leave', function (WriteStamp $stamp) use ($columns): void {
            $this->schedule->insertLeave($columns, $stamp);
        });

        $this->log($context, 'leave.applied', 'leave', $id, ['days' => $days, 'type' => $columns['leave_type']]);

        return $this->schedule->leave($id, $branch) ?? [];
    }

    public function decideLeave(HospitalContext $context, string $leaveId, array $input): array
    {
        $context->assertCan('appointments', AccessLevel::All);

        $branch = $context->branchFilterFor('appointments');
        $leave  = $this->schedule->leave($leaveId, $branch);

        if ($leave === null) {
            throw Input::refuse('leave_id', 'That leave request was not found.');
        }

        if ((string) $leave['status'] !== 'pending') {
            throw Input::refuse('status', 'That request has already been decided.');
        }

        // Nobody signs off their own leave. It is the one approval where the
        // applicant is always in the room.
        if ((string) $leave['user_id'] === $context->userId) {
            throw Input::refuse('leave_id', 'Somebody else has to approve your leave.');
        }

        $status = Input::oneOf($input, 'status', ['approved', 'declined', 'cancelled']);

        $notes = $status === 'approved'
            ? Input::optionalString($input, 'notes', 2000)
            : Input::reason($input, 'notes');

        $this->work->write($context, 'Deciding a leave request', function (WriteStamp $stamp) use (
            $context, $leaveId, $status, $notes
        ): void {
            $this->schedule->updateLeave($leaveId, [
                'status'         => $status,
                'decided_at'     => $stamp->at,
                'decided_by'     => $context->userId === '' ? null : $context->userId,
                'decision_notes' => $notes,
            ], $stamp);
        });

        $this->log($context, 'leave.decided', 'leave', $leaveId, ['status' => $status]);

        return $this->schedule->leave($leaveId, $branch) ?? [];
    }

    // ── Internals ────────────────────────────────────────────────────────────

    /**
     * @param  array<string, mixed> $input
     * @return array{0: string, 1: string}
     */
    private function window(array $input): array
    {
        $raw = trim((string) ($input['starts_at'] ?? ''));

        if ($raw === '') {
            throw Input::refuse('starts_at', 'A start time is required.');
        }

        try {
            $start = new \DateTimeImmutable($raw);
        } catch (\Throwable) {
            throw Input::refuse('starts_at', 'Write the time as YYYY-MM-DD HH:MM.');
        }

        $endsAt = trim((string) ($input['ends_at'] ?? ''));

        if ($endsAt !== '') {
            try {
                $end = new \DateTimeImmutable($endsAt);
            } catch (\Throwable) {
                throw Input::refuse('ends_at', 'Write the time as YYYY-MM-DD HH:MM.');
            }
        } else {
            $minutes = Input::int($input, 'minutes', min: 5, max: 480, required: false) ?? 30;
            $end     = $start->modify('+' . $minutes . ' minutes');
        }

        if ($end <= $start) {
            throw Input::refuse('ends_at', 'An appointment has to end after it starts.');
        }

        return [$start->format('Y-m-d H:i:s'), $end->format('Y-m-d H:i:s')];
    }

    /** @param array<string, mixed> $input */
    private function staffId(HospitalContext $context, array $input): ?string
    {
        $staffId = Input::optionalUuid($input, 'staff_id');

        if ($staffId !== null && $this->users->find($staffId) === null) {
            throw Input::refuse('staff_id', 'That member of staff was not found.');
        }

        return $staffId;
    }

    private function assertFree(
        ?string $branch,
        ?string $staffId,
        string $startsAt,
        string $endsAt,
        ?string $ignoreId = null,
    ): void {
        $refusal = Diary::refuse(
            $this->schedule->slotsHeldBy($staffId, $branch, $startsAt, $endsAt),
            $startsAt,
            $endsAt,
            $ignoreId,
        );

        if ($refusal !== null) {
            throw new \DomainException($refusal);
        }
    }

    /** @param array<string, mixed> $input */
    private function timeOfDay(array $input, string $field): string
    {
        $value = Input::string($input, $field, 5);

        if (preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $value) !== 1) {
            throw Input::refuse($field, 'Write the time as HH:MM, in 24-hour form.');
        }

        return $value;
    }

    /** @return array<string, mixed> */
    private function requireAppointment(HospitalContext $context, string $appointmentId): array
    {
        $appointment = $this->schedule->appointment($appointmentId, $context->branchFilterFor('appointments'));

        if ($appointment === null) {
            throw Input::refuse('appointment_id', 'That appointment was not found.');
        }

        return $appointment;
    }

    /** @param array<string, mixed> $details */
    private function log(HospitalContext $context, string $action, string $entity, string $id, array $details): void
    {
        $this->audit->record(
            $context->branchId, $context->userId, $context->username, $action,
            $entity, $id === '' ? null : $id, $details, $context->ip, $this->work->stampedNow(),
        );
    }
}
