<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins\Hospital\Domain;

use PHPUnit\Framework\TestCase;
use Plugins\Hospital\Domain\Services\Diary;
use Plugins\Hospital\Domain\ValueObjects\AppointmentStatus;

/** The appointment book's arithmetic. */
final class DiaryTest extends TestCase
{
    private function booking(string $start, string $end, string $status = 'booked', string $id = 'a'): array
    {
        return ['id' => $id, 'starts_at' => $start, 'ends_at' => $end, 'status' => $status];
    }

    public function test_back_to_back_appointments_do_not_clash(): void
    {
        // THE REASON INTERVALS ARE HALF-OPEN. 09:00–09:30 and 09:30–10:00 is
        // a clinic running thirty-minute slots, not a double booking. A clerk
        // warned about every consecutive pair stops reading the warnings.
        self::assertFalse(Diary::overlaps(
            '2026-12-02 09:00:00', '2026-12-02 09:30:00',
            '2026-12-02 09:30:00', '2026-12-02 10:00:00',
        ));
    }

    public function test_a_real_overlap_is_caught(): void
    {
        self::assertTrue(Diary::overlaps(
            '2026-12-02 09:00:00', '2026-12-02 09:30:00',
            '2026-12-02 09:15:00', '2026-12-02 09:45:00',
        ));
    }

    public function test_a_booking_wholly_inside_another_overlaps(): void
    {
        self::assertTrue(Diary::overlaps(
            '2026-12-02 09:00:00', '2026-12-02 10:00:00',
            '2026-12-02 09:15:00', '2026-12-02 09:30:00',
        ));
    }

    public function test_bookings_on_different_days_never_clash(): void
    {
        self::assertFalse(Diary::overlaps(
            '2026-12-02 09:00:00', '2026-12-02 09:30:00',
            '2026-12-03 09:00:00', '2026-12-03 09:30:00',
        ));
    }

    public function test_a_clash_is_refused_with_the_time_of_the_other_booking(): void
    {
        $refusal = Diary::refuse(
            [$this->booking('2026-12-02 09:00:00', '2026-12-02 09:30:00')],
            '2026-12-02 09:15:00',
            '2026-12-02 09:45:00',
        );

        self::assertSame('That clashes with an appointment at 09:00.', $refusal);
    }

    public function test_a_cancelled_booking_frees_its_slot(): void
    {
        foreach (['cancelled', 'no_show', 'completed'] as $status) {
            self::assertNull(
                Diary::refuse(
                    [$this->booking('2026-12-02 09:00:00', '2026-12-02 09:30:00', $status)],
                    '2026-12-02 09:00:00',
                    '2026-12-02 09:30:00',
                ),
                $status . ' must give the slot back',
            );
        }
    }

    public function test_moving_a_booking_does_not_clash_with_itself(): void
    {
        $existing = [$this->booking('2026-12-02 09:00:00', '2026-12-02 09:30:00', 'booked', 'self')];

        self::assertNull(Diary::refuse($existing, '2026-12-02 09:10:00', '2026-12-02 09:40:00', ignoreId: 'self'));
        self::assertNotNull(Diary::refuse($existing, '2026-12-02 09:10:00', '2026-12-02 09:40:00'));
    }

    public function test_an_appointment_must_end_after_it_starts(): void
    {
        self::assertSame(
            'An appointment has to end after it starts.',
            Diary::refuse([], '2026-12-02 10:00:00', '2026-12-02 09:00:00'),
        );

        self::assertSame(
            'An appointment has to end after it starts.',
            Diary::refuse([], '2026-12-02 10:00:00', '2026-12-02 10:00:00'),
        );
    }

    public function test_an_unreadable_time_is_refused_rather_than_silently_accepted(): void
    {
        self::assertSame('That is not a time I can read.', Diary::refuse([], 'next tuesday-ish', ''));
    }

    // ── No-shows ─────────────────────────────────────────────────────────────

    public function test_a_patient_still_parking_is_not_a_no_show(): void
    {
        self::assertFalse(Diary::isMissed('2026-12-02 09:00:00', '2026-12-02 09:20:00', graceMinutes: 30));
    }

    public function test_past_the_grace_period_it_is_a_no_show(): void
    {
        self::assertTrue(Diary::isMissed('2026-12-02 09:00:00', '2026-12-02 09:31:00', graceMinutes: 30));
    }

    public function test_the_grace_runs_from_the_start_not_the_end(): void
    {
        // A patient who turns up at the END of a thirty-minute slot has still
        // missed it.
        self::assertTrue(Diary::isMissed('2026-12-02 09:00:00', '2026-12-02 09:45:00', graceMinutes: 15));
    }

    // ── Leave ────────────────────────────────────────────────────────────────

    public function test_a_single_day_of_leave_is_one_day(): void
    {
        // The arithmetic everybody gets wrong once, and it always shortchanges
        // the member of staff.
        self::assertSame(1, Diary::leaveDays('2026-12-24', '2026-12-24'));
    }

    public function test_leave_counts_both_ends(): void
    {
        self::assertSame(3, Diary::leaveDays('2026-12-24', '2026-12-26'));
        self::assertSame(8, Diary::leaveDays('2026-12-28', '2027-01-04'));
    }

    public function test_leave_that_ends_before_it_starts_is_zero_days(): void
    {
        self::assertSame(0, Diary::leaveDays('2026-12-26', '2026-12-24'));
    }

    public function test_leave_sharing_a_single_day_clashes(): void
    {
        // Inclusive at both ends, unlike an appointment: leave is whole days.
        self::assertTrue(Diary::leaveClashes('2026-12-01', '2026-12-05', '2026-12-05', '2026-12-09'));
        self::assertFalse(Diary::leaveClashes('2026-12-01', '2026-12-04', '2026-12-05', '2026-12-09'));
    }

    // ── Statuses ─────────────────────────────────────────────────────────────

    public function test_only_live_bookings_hold_a_slot(): void
    {
        foreach ([AppointmentStatus::Booked, AppointmentStatus::Confirmed, AppointmentStatus::Arrived] as $s) {
            self::assertTrue($s->holdsASlot(), $s->value);
        }

        foreach ([AppointmentStatus::Completed, AppointmentStatus::Cancelled, AppointmentStatus::NoShow] as $s) {
            self::assertFalse($s->holdsASlot(), $s->value);
            self::assertTrue($s->isClosed());
        }
    }

    public function test_an_arrived_patient_can_no_longer_be_moved(): void
    {
        self::assertTrue(AppointmentStatus::Booked->isChangeable());
        self::assertTrue(AppointmentStatus::Confirmed->isChangeable());
        self::assertFalse(AppointmentStatus::Arrived->isChangeable());
    }

    public function test_a_no_show_and_a_cancellation_stay_apart(): void
    {
        // One is a slot the clinic got back; the other is a patient to chase.
        self::assertSame('Did not attend', AppointmentStatus::NoShow->label());
        self::assertSame('Cancelled', AppointmentStatus::Cancelled->label());
    }
}
