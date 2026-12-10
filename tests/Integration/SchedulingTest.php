<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins\Hospital\Integration;

use PHPUnit\Framework\TestCase;
use Plugins\Hospital\Application\Context\HospitalContext;
use Plugins\Hospital\Domain\ValueObjects\CatalogKind;
use Plugins\Hospital\Domain\ValueObjects\Role;
use Tests\Unit\Plugins\Hospital\Support\HospitalHarness;

/**
 * The diary, against the real schema.
 *
 * The claim: an appointment is a promise about somebody who is NOT HERE, and
 * it stays out of every queue until they walk in.
 */
final class SchedulingTest extends TestCase
{
    private HospitalHarness $hms;
    private HospitalContext $admin;
    private HospitalContext $cashier;
    private HospitalContext $doctor;

    private string $patientId;
    private string $doctorId;
    private string $consultationId;

    protected function setUp(): void
    {
        $this->hms = HospitalHarness::start('hms_diary', '2026-12-02 08:00:00');

        $this->admin   = $this->hms->user('batte', [Role::Admin]);
        $this->cashier = $this->hms->user('nakato', [Role::Cashier]);
        $this->doctor  = $this->hms->user('mukasa', [Role::Doctor]);
        $this->doctorId = $this->doctor->userId;

        $this->patientId = (string) $this->hms->patients()->register($this->cashier, [
            'full_name' => 'Joseph Ssali', 'sex' => 'male', 'age_years' => 52, 'phone' => '0772000111',
        ])['patient']['id'];

        $this->consultationId = (string) $this->hms->catalog()->create($this->admin, CatalogKind::Service, [
            'name' => 'Consultation', 'price' => 30_000,
        ])['id'];
    }

    protected function tearDown(): void
    {
        $this->hms->stop();
    }

    private function book(string $startsAt = '2026-12-02 10:00:00', array $extra = []): array
    {
        return $this->hms->schedule()->book($this->cashier, $extra + [
            'patient_id' => $this->patientId,
            'staff_id'   => $this->doctorId,
            'starts_at'  => $startsAt,
            'minutes'    => 30,
            'speciality' => 'General',
        ]);
    }

    // ── Booking ──────────────────────────────────────────────────────────────

    public function test_a_booking_gets_a_number_and_a_window(): void
    {
        $appointment = $this->book();

        self::assertStringStartsWith('RS-AP', (string) $appointment['appointment_no']);
        self::assertSame('booked', (string) $appointment['status']);
        self::assertSame('2026-12-02 10:00:00', (string) $appointment['starts_at']);
        self::assertSame('2026-12-02 10:30:00', (string) $appointment['ends_at']);
        self::assertSame('Joseph Ssali', (string) $appointment['patient_name']);
    }

    public function test_a_booking_does_not_appear_in_any_queue(): void
    {
        $this->book();

        // THE POINT. The triage queue must contain only people in the
        // building; a booking there would have a nurse calling the name of
        // somebody still at home.
        $queues = $this->hms->visits()->queueCounts($this->doctor);
        $total  = array_sum(array_map(static fn($n): int => (int) $n, array_values($queues)));

        self::assertSame(0, $total, 'a booking is not an attendance');
    }

    public function test_the_same_doctor_cannot_be_double_booked(): void
    {
        $this->book('2026-12-02 10:00:00');

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('That clashes with an appointment at 10:00.');

        $this->book('2026-12-02 10:15:00');
    }

    public function test_back_to_back_bookings_are_allowed(): void
    {
        $this->book('2026-12-02 10:00:00');
        $second = $this->book('2026-12-02 10:30:00');

        // A clinic running thirty-minute slots is not double-booking itself.
        self::assertSame('booked', (string) $second['status']);
    }

    public function test_a_cancelled_slot_can_be_given_to_somebody_else(): void
    {
        $first = $this->book('2026-12-02 10:00:00');

        $this->hms->schedule()->cancelAppointment($this->cashier, (string) $first['id'], [
            'reason' => 'Patient rang to say he cannot come.',
        ]);

        $second = $this->book('2026-12-02 10:00:00');
        self::assertSame('booked', (string) $second['status']);
    }

    public function test_an_unnamed_doctor_never_clashes(): void
    {
        // "A doctor, any doctor, on Tuesday" is how most bookings are made.
        $this->hms->schedule()->book($this->cashier, [
            'patient_id' => $this->patientId, 'starts_at' => '2026-12-02 10:00:00', 'minutes' => 30,
        ]);

        $second = $this->hms->schedule()->book($this->cashier, [
            'patient_id' => $this->patientId, 'starts_at' => '2026-12-02 10:00:00', 'minutes' => 30,
        ]);

        self::assertSame('booked', (string) $second['status']);
    }

    public function test_moving_a_booking_does_not_clash_with_the_slot_it_is_leaving(): void
    {
        $appointment = $this->book('2026-12-02 10:00:00');

        $moved = $this->hms->schedule()->reschedule($this->cashier, (string) $appointment['id'], [
            'starts_at' => '2026-12-02 10:10:00', 'minutes' => 30,
        ]);

        self::assertSame('2026-12-02 10:10:00', (string) $moved['starts_at']);
    }

    // ── Arrival ──────────────────────────────────────────────────────────────

    public function test_arriving_opens_a_real_visit_and_ties_the_two_together(): void
    {
        $appointment = $this->book();

        $arrived = $this->hms->schedule()->arrive($this->cashier, (string) $appointment['id'], [
            'type'        => 'opd',
            'service_ids' => [$this->consultationId],
        ]);

        self::assertSame('arrived', (string) $arrived['status']);
        self::assertNotNull($arrived['visit_id']);

        // A real visit: the registration fee was charged and the patient is in
        // a queue, exactly as if they had walked in off the street.
        $bill = $this->hms->billing()->forVisit($this->cashier, (string) $arrived['visit_id']);
        self::assertSame(30_000, (int) $bill['bill']['total']);

        $queues = $this->hms->visits()->queueCounts($this->doctor);
        self::assertGreaterThan(0, array_sum(array_map(static fn($n): int => (int) $n, array_values($queues))));
    }

    public function test_arriving_twice_does_not_open_a_second_visit(): void
    {
        $appointment = $this->book();

        $first  = $this->hms->schedule()->arrive($this->cashier, (string) $appointment['id'], []);
        $second = $this->hms->schedule()->arrive($this->cashier, (string) $appointment['id'], []);

        // A double-clicked "arrived" would otherwise be two visits and two
        // bills for one attendance.
        self::assertSame((string) $first['visit_id'], (string) $second['visit_id']);
    }

    public function test_a_cancelled_appointment_cannot_be_arrived(): void
    {
        $appointment = $this->book();
        $this->hms->schedule()->cancelAppointment($this->cashier, (string) $appointment['id'], [
            'reason' => 'Rang to cancel.',
        ]);

        $this->expectExceptionMessage('is marked "Cancelled"');

        $this->hms->schedule()->arrive($this->cashier, (string) $appointment['id'], []);
    }

    // ── No-shows ─────────────────────────────────────────────────────────────

    public function test_the_no_show_sweep_leaves_a_clinic_running_late_alone(): void
    {
        $this->book('2026-12-02 10:00:00');

        // Ten past ten. The clinic is late, the patient is in the corridor.
        $this->hms->clock->setTo('2026-12-02 10:10:00');

        $swept = $this->hms->schedule()->sweepNoShows($this->cashier, ['grace_minutes' => 30]);
        self::assertSame(0, $swept['marked']);
    }

    public function test_past_the_grace_period_the_booking_is_marked_missed(): void
    {
        $appointment = $this->book('2026-12-02 10:00:00');

        $this->hms->clock->setTo('2026-12-02 11:00:00');

        $swept = $this->hms->schedule()->sweepNoShows($this->cashier, ['grace_minutes' => 30]);
        self::assertSame(1, $swept['marked']);

        $after = $this->hms->schedule()->showAppointment($this->cashier, (string) $appointment['id']);
        self::assertSame('no_show', (string) $after['status']);
    }

    public function test_an_arrived_patient_is_never_swept(): void
    {
        $appointment = $this->book('2026-12-02 10:00:00');
        $this->hms->schedule()->arrive($this->cashier, (string) $appointment['id'], []);

        $this->hms->clock->setTo('2026-12-02 14:00:00');
        self::assertSame(0, $this->hms->schedule()->sweepNoShows($this->cashier, [])['marked']);
    }

    // ── The recall list ──────────────────────────────────────────────────────

    public function test_a_followup_is_not_an_appointment_until_somebody_agrees_a_day(): void
    {
        $followup = $this->hms->schedule()->recordFollowup($this->doctor, [
            'patient_id' => $this->patientId,
            'due_on'     => '2026-12-09',
            'reason'     => 'Review blood pressure after two weeks on amlodipine.',
        ]);

        self::assertSame('pending', (string) $followup['status']);
        self::assertNull($followup['appointment_id']);

        // The diary for that day is still empty — "review in two weeks" has no
        // time and no room, and inventing one would fill the book with slots
        // nobody agreed to.
        $diary = $this->hms->schedule()->appointments($this->cashier, [
            'from' => '2026-12-09', 'to' => '2026-12-09',
        ]);
        self::assertSame(0, $diary['total']);
    }

    public function test_the_recall_list_shows_who_is_due_today(): void
    {
        $this->hms->schedule()->recordFollowup($this->doctor, [
            'patient_id' => $this->patientId, 'due_on' => '2026-12-02', 'reason' => 'Due today',
        ]);
        $this->hms->schedule()->recordFollowup($this->doctor, [
            'patient_id' => $this->patientId, 'due_on' => '2027-06-01', 'reason' => 'Due next year',
        ]);

        $due = $this->hms->schedule()->followups($this->cashier, []);

        self::assertSame(1, $due['total'], 'the recall list is who to ring NOW');
        self::assertSame('Due today', (string) $due['data'][0]['reason']);
        self::assertSame('0772000111', (string) $due['data'][0]['patient_phone']);
    }

    public function test_booking_from_a_followup_takes_it_off_the_recall_list(): void
    {
        $followup = $this->hms->schedule()->recordFollowup($this->doctor, [
            'patient_id' => $this->patientId, 'due_on' => '2026-12-02', 'reason' => 'Review',
        ]);

        $this->book('2026-12-09 09:00:00', ['followup_id' => (string) $followup['id']]);

        // They have a day now, so they are no longer somebody to ring.
        self::assertSame(0, $this->hms->schedule()->followups($this->cashier, [])['total']);
    }

    // ── Rota ─────────────────────────────────────────────────────────────────

    public function test_a_rota_line_needs_a_weekday_or_a_date_and_not_both(): void
    {
        try {
            $this->hms->schedule()->addRotaLine($this->admin, [
                'user_id' => $this->doctorId, 'starts_at' => '08:00', 'ends_at' => '17:00',
            ]);
            self::fail('a line matching no day at all must be refused');
        } catch (\Throwable $e) {
            self::assertStringContainsString('weekday', $e->getMessage());
        }

        $this->expectExceptionMessage('not both');

        $this->hms->schedule()->addRotaLine($this->admin, [
            'user_id' => $this->doctorId, 'weekday' => 3, 'on_date' => '2026-12-02',
            'starts_at' => '08:00', 'ends_at' => '17:00',
        ]);
    }

    public function test_a_days_rota_is_the_standing_line_plus_that_days_exceptions(): void
    {
        // Wednesday, every week.
        $this->hms->schedule()->addRotaLine($this->admin, [
            'user_id' => $this->doctorId, 'weekday' => 3,
            'starts_at' => '08:00', 'ends_at' => '17:00', 'department' => 'OPD',
        ]);

        // This Wednesday only: an extra evening clinic.
        $this->hms->schedule()->addRotaLine($this->admin, [
            'user_id' => $this->doctorId, 'on_date' => '2026-12-02',
            'starts_at' => '18:00', 'ends_at' => '20:00', 'schedule_type' => 'clinic',
        ]);

        // 2026-12-02 is a Wednesday. Both lines apply — an exception adds to
        // the rota rather than replacing it.
        $rota = $this->hms->schedule()->rota($this->admin, ['on_date' => '2026-12-02']);
        self::assertCount(2, $rota);

        // Thursday: only the standing line is gone, and the exception with it.
        self::assertCount(0, $this->hms->schedule()->rota($this->admin, ['on_date' => '2026-12-03']));
    }

    public function test_a_shift_must_end_after_it_starts(): void
    {
        $this->expectExceptionMessage('has to end after it starts');

        $this->hms->schedule()->addRotaLine($this->admin, [
            'user_id' => $this->doctorId, 'weekday' => 1, 'starts_at' => '17:00', 'ends_at' => '08:00',
        ]);
    }

    // ── Leave ────────────────────────────────────────────────────────────────

    public function test_leave_counts_both_ends(): void
    {
        $leave = $this->hms->schedule()->applyForLeave($this->doctor, [
            'leave_type' => 'annual', 'from_date' => '2026-12-24', 'to_date' => '2026-12-26',
            'reason'     => 'Christmas with family',
        ]);

        self::assertSame(3, (int) $leave['days']);
        self::assertSame('pending', (string) $leave['status']);
    }

    public function test_staff_see_only_their_own_leave(): void
    {
        $this->hms->schedule()->applyForLeave($this->doctor, [
            'from_date' => '2026-12-24', 'to_date' => '2026-12-26',
        ]);
        $this->hms->schedule()->applyForLeave($this->cashier, [
            'from_date' => '2026-12-28', 'to_date' => '2026-12-29',
        ]);

        // Sick leave on a shared screen is a confidentiality problem, not a
        // feature.
        self::assertSame(1, $this->hms->schedule()->leaveRequests($this->doctor, [])['total']);
        self::assertSame(2, $this->hms->schedule()->leaveRequests($this->admin, [])['total']);
    }

    public function test_nobody_approves_their_own_leave(): void
    {
        $leave = $this->hms->schedule()->applyForLeave($this->admin, [
            'from_date' => '2026-12-24', 'to_date' => '2026-12-26',
        ]);

        $this->expectExceptionMessage('Somebody else has to approve your leave.');

        $this->hms->schedule()->decideLeave($this->admin, (string) $leave['id'], ['status' => 'approved']);
    }

    public function test_leave_cannot_overlap_leave_already_approved(): void
    {
        $leave = $this->hms->schedule()->applyForLeave($this->doctor, [
            'from_date' => '2026-12-24', 'to_date' => '2026-12-28',
        ]);

        $this->hms->schedule()->decideLeave($this->admin, (string) $leave['id'], ['status' => 'approved']);

        $this->expectExceptionMessage('overlaps leave already approved');

        $this->hms->schedule()->applyForLeave($this->doctor, [
            'from_date' => '2026-12-28', 'to_date' => '2026-12-30',
        ]);
    }

    public function test_a_declined_request_must_say_why(): void
    {
        $leave = $this->hms->schedule()->applyForLeave($this->doctor, [
            'from_date' => '2026-12-24', 'to_date' => '2026-12-26',
        ]);

        $this->expectExceptionMessageMatches('/Say why/');

        $this->hms->schedule()->decideLeave($this->admin, (string) $leave['id'], ['status' => 'declined']);
    }

    public function test_a_cashier_cannot_decide_leave(): void
    {
        $leave = $this->hms->schedule()->applyForLeave($this->doctor, [
            'from_date' => '2026-12-24', 'to_date' => '2026-12-26',
        ]);

        $this->expectException(\AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\SecurityException::class);

        $this->hms->schedule()->decideLeave($this->cashier, (string) $leave['id'], ['status' => 'approved']);
    }
}
