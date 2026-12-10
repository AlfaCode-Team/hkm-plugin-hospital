<?php

declare(strict_types=1);

namespace Plugins\Hospital\API\Contracts;

use Plugins\Hospital\Application\Context\HospitalContext;

/**
 * The diary: appointments, the recall list, the rota and leave.
 *
 * An appointment is a promise about a patient who is not here. It becomes a
 * VISIT when they walk in — see {@see arrive()} — and until then it stays out
 * of every queue, because the queues must only contain people in the building.
 */
interface ScheduleServiceContract
{
    // ── Appointments ─────────────────────────────────────────────────────────

    /** @return array{data: list<array<string, mixed>>, page: int, perPage: int, total: int} */
    public function appointments(HospitalContext $context, array $filters): array;

    /** @return array<string, mixed> */
    public function showAppointment(HospitalContext $context, string $appointmentId): array;

    /**
     * @param  array<string, mixed> $input  patient_id, staff_id, starts_at, minutes, speciality
     * @return array<string, mixed>
     */
    public function book(HospitalContext $context, array $input): array;

    /** @param array<string, mixed> $input  starts_at, minutes, staff_id @return array<string, mixed> */
    public function reschedule(HospitalContext $context, string $appointmentId, array $input): array;

    /** @param array<string, mixed> $input  reason @return array<string, mixed> */
    public function cancelAppointment(HospitalContext $context, string $appointmentId, array $input): array;

    /**
     * The patient walked in. Opens a visit from the booking and ties the two
     * together, so the clinic can later say which bookings became attendances.
     *
     * @param  array<string, mixed> $input  type, complaint, service_ids
     * @return array<string, mixed>
     */
    public function arrive(HospitalContext $context, string $appointmentId, array $input): array;

    /**
     * Mark everything long past its slot as a no-show.
     *
     * Run from the diary screen rather than a cron, so a clinic that is simply
     * running late does not have its morning marked absent by a timer.
     *
     * @param  array<string, mixed> $input  grace_minutes
     * @return array{marked: int, appointments: list<array<string, mixed>>}
     */
    public function sweepNoShows(HospitalContext $context, array $input): array;

    // ── The recall list ──────────────────────────────────────────────────────

    /** @return array{data: list<array<string, mixed>>, page: int, perPage: int, total: int} */
    public function followups(HospitalContext $context, array $filters): array;

    /** @param array<string, mixed> $input  patient_id, visit_id, due_on, reason @return array<string, mixed> */
    public function recordFollowup(HospitalContext $context, array $input): array;

    /** @param array<string, mixed> $input  outcome, status @return array<string, mixed> */
    public function closeFollowup(HospitalContext $context, string $followupId, array $input): array;

    // ── Rota and leave ───────────────────────────────────────────────────────

    /** @return list<array<string, mixed>> */
    public function rota(HospitalContext $context, array $filters): array;

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function addRotaLine(HospitalContext $context, array $input): array;

    /** @param array<string, mixed> $input  reason */
    public function removeRotaLine(HospitalContext $context, string $rotaId, array $input): void;

    /** @return array{data: list<array<string, mixed>>, page: int, perPage: int, total: int} */
    public function leaveRequests(HospitalContext $context, array $filters): array;

    /** @param array<string, mixed> $input  leave_type, from_date, to_date, reason @return array<string, mixed> */
    public function applyForLeave(HospitalContext $context, array $input): array;

    /** @param array<string, mixed> $input  status, notes @return array<string, mixed> */
    public function decideLeave(HospitalContext $context, string $leaveId, array $input): array;
}
