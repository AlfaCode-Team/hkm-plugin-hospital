<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins\Hospital\Domain;

use PHPUnit\Framework\TestCase;
use Plugins\Hospital\Domain\Services\BedBoard;
use Plugins\Hospital\Domain\Services\StayCalculator;
use Plugins\Hospital\Domain\ValueObjects\AdmissionStatus;
use Plugins\Hospital\Domain\ValueObjects\BedStatus;
use Plugins\Hospital\Domain\ValueObjects\DischargeType;
use Plugins\Hospital\Domain\ValueObjects\MedicationStatus;

/**
 * The ward's two rules: who may go in a bed, and what the nights cost.
 *
 * Both are pure functions, and both are the kind of arithmetic that is wrong
 * in production for months because every individual case "looks about right"
 * on a screen.
 */
final class InpatientRulesTest extends TestCase
{
    /** @return array<string, mixed> */
    private function assignment(string $from, ?string $to, int $rate, string $label = 'General / Bed 1'): array
    {
        return ['from_at' => $from, 'to_at' => $to, 'daily_rate' => $rate, 'bed_label' => $label];
    }

    // ── What a stay costs ────────────────────────────────────────────────────

    public function test_a_stay_that_crosses_no_midnight_is_one_day(): void
    {
        // In at nine, home by six. The family pays for a day, because the bed
        // was theirs for a day.
        $priced = StayCalculator::price(
            [$this->assignment('2026-12-01 09:00:00', '2026-12-01 18:00:00', 50_000)],
            '2026-12-01 18:00:00',
        );

        self::assertSame(1, $priced['days']);
        self::assertSame(50_000, $priced['amount']);
    }

    public function test_an_overnight_stay_is_one_night_not_two_days(): void
    {
        // The rule that makes the bill explainable: fourteen hours spanning one
        // midnight is ONE night. Counting calendar dates would charge two.
        $priced = StayCalculator::price(
            [$this->assignment('2026-12-01 20:00:00', '2026-12-02 10:00:00', 50_000)],
            '2026-12-02 10:00:00',
        );

        self::assertSame(1, $priced['days']);
        self::assertSame(50_000, $priced['amount']);
    }

    public function test_three_nights_are_three_days(): void
    {
        $priced = StayCalculator::price(
            [$this->assignment('2026-12-01 14:00:00', '2026-12-04 11:00:00', 40_000)],
            '2026-12-04 11:00:00',
        );

        self::assertSame(3, $priced['days']);
        self::assertSame(120_000, $priced['amount']);
    }

    public function test_moving_bed_mid_day_does_not_charge_both_beds_for_that_night(): void
    {
        // THE DEFECT THIS RULE EXISTS TO PREVENT. The patient moves at 14:00 on
        // the 2nd. A per-bed "minimum one day" would bill the general ward AND
        // the private room for the night of the 2nd — the patient paying to be
        // in two places. The midnight belongs to exactly one bed.
        $priced = StayCalculator::price([
            $this->assignment('2026-12-01 08:00:00', '2026-12-02 14:00:00', 30_000, 'General / Bed 1'),
            $this->assignment('2026-12-02 14:00:00', '2026-12-04 09:00:00', 90_000, 'Private / Bed 2'),
        ], '2026-12-04 09:00:00');

        // Nights: the 2nd (in the general ward at midnight), the 3rd and the
        // 4th (in the private room).
        self::assertSame(3, $priced['days']);
        self::assertSame(30_000 + 90_000 + 90_000, $priced['amount']);
        self::assertCount(2, $priced['lines']);
        self::assertSame(1, $priced['lines'][0]['days']);
        self::assertSame(2, $priced['lines'][1]['days']);
    }

    public function test_a_same_day_move_is_charged_once_at_the_first_bed(): void
    {
        // Moved at noon, home by evening, no midnight at all. One day, at the
        // rate of the bed they were admitted to — not whichever they happened
        // to be in when they left.
        $priced = StayCalculator::price([
            $this->assignment('2026-12-01 08:00:00', '2026-12-01 12:00:00', 30_000, 'General / Bed 1'),
            $this->assignment('2026-12-01 12:00:00', '2026-12-01 19:00:00', 90_000, 'Private / Bed 2'),
        ], '2026-12-01 19:00:00');

        self::assertSame(1, $priced['days']);
        self::assertSame(30_000, $priced['amount']);
    }

    public function test_a_live_admission_is_priced_up_to_now(): void
    {
        // An open assignment — to_at is null — so the ward board can show a
        // running balance that matches the bill printed at discharge.
        $priced = StayCalculator::price(
            [$this->assignment('2026-12-01 10:00:00', null, 25_000)],
            '2026-12-03 15:00:00',
        );

        self::assertSame(2, $priced['days']);
        self::assertSame(50_000, $priced['amount']);
    }

    public function test_an_assignment_open_past_the_discharge_is_clipped_to_it(): void
    {
        // Closing the last bed and ending the stay are one act, so the row is
        // routinely still open when the stay is priced. It must not run on.
        $priced = StayCalculator::price(
            [$this->assignment('2026-12-01 10:00:00', '2026-12-20 00:00:00', 25_000)],
            '2026-12-03 15:00:00',
        );

        self::assertSame(2, $priced['days']);
    }

    public function test_a_free_bed_costs_nothing_but_still_counts_days(): void
    {
        $priced = StayCalculator::price(
            [$this->assignment('2026-12-01 10:00:00', '2026-12-04 10:00:00', 0)],
            '2026-12-04 10:00:00',
        );

        self::assertSame(3, $priced['days']);
        self::assertSame(0, $priced['amount']);
    }

    public function test_no_assignments_cost_nothing(): void
    {
        self::assertSame(
            ['days' => 0, 'amount' => 0, 'lines' => []],
            StayCalculator::price([], '2026-12-04 10:00:00'),
        );
    }

    public function test_a_stay_over_the_end_of_a_year_is_counted_by_nights(): void
    {
        $priced = StayCalculator::price(
            [$this->assignment('2026-12-30 22:00:00', '2027-01-02 08:00:00', 10_000)],
            '2027-01-02 08:00:00',
        );

        self::assertSame(3, $priced['days']);
    }

    public function test_overstay_is_zero_until_the_expected_day_has_passed(): void
    {
        self::assertSame(0, StayCalculator::overstayDays('2026-12-05', '2026-12-04 23:00:00'));
        self::assertSame(0, StayCalculator::overstayDays('2026-12-05', '2026-12-05 23:00:00'));
        self::assertSame(2, StayCalculator::overstayDays('2026-12-05', '2026-12-07 06:00:00'));
        self::assertSame(0, StayCalculator::overstayDays(null, '2026-12-07 06:00:00'));
    }

    // ── Who may go in a bed ──────────────────────────────────────────────────

    /** @return array<string, mixed> */
    private function bed(array $overrides = []): array
    {
        return $overrides + [
            'bed_no'          => '4',
            'ward_name'       => 'Private',
            'status'          => 'available',
            'is_active'       => 1,
            'ward_active'     => 1,
            'sex_policy'      => null,
            'daily_rate'      => null,
            'ward_daily_rate' => 60_000,
        ];
    }

    public function test_an_empty_available_bed_accepts_the_patient(): void
    {
        self::assertNull(BedBoard::refuse($this->bed(), 'male', occupied: false));
    }

    public function test_an_occupied_bed_is_refused_by_name(): void
    {
        $refusal = BedBoard::refuse($this->bed(), 'male', occupied: true);

        // The nurse needs to know WHICH bed, so she can try the next one.
        self::assertSame('Private / Bed 4 already has a patient in it.', $refusal);
    }

    public function test_a_bed_out_of_service_is_refused_even_when_empty(): void
    {
        $refusal = BedBoard::refuse($this->bed(['status' => 'maintenance']), 'male', occupied: false);

        self::assertSame('Private / Bed 4 is out of service.', $refusal);
    }

    public function test_a_reserved_bed_still_admits_because_that_is_what_reserving_is_for(): void
    {
        self::assertNull(BedBoard::refuse($this->bed(['status' => 'reserved']), 'female', occupied: false));
    }

    public function test_a_single_sex_ward_refuses_the_other_sex(): void
    {
        $refusal = BedBoard::refuse(
            $this->bed(['sex_policy' => 'female', 'ward_name' => 'Maternity']),
            'male',
            occupied: false,
        );

        self::assertSame('Maternity / Bed 4 is a female ward.', $refusal);
    }

    public function test_an_unrecorded_sex_is_not_refused_a_bed(): void
    {
        // An incomplete registration must not become a clinical delay.
        self::assertNull(BedBoard::refuse($this->bed(['sex_policy' => 'female']), null, occupied: false));
        self::assertNull(BedBoard::refuse($this->bed(['sex_policy' => 'female']), '', occupied: false));
    }

    public function test_a_bed_inherits_the_wards_rate_but_a_zero_rate_is_free(): void
    {
        self::assertSame(60_000, BedBoard::dailyRate($this->bed()));
        self::assertSame(90_000, BedBoard::dailyRate($this->bed(['daily_rate' => 90_000])));
        // Zero is a VALUE, not an absent one — the bed is free and stays free.
        self::assertSame(0, BedBoard::dailyRate($this->bed(['daily_rate' => 0])));
    }

    public function test_occupancy_of_a_hospital_with_no_beds_is_not_a_division_by_zero(): void
    {
        self::assertSame(
            ['total' => 0, 'occupied' => 0, 'available' => 0, 'rate' => 0.0],
            BedBoard::occupancy(0, 0),
        );

        self::assertSame(
            ['total' => 8, 'occupied' => 6, 'available' => 2, 'rate' => 75.0],
            BedBoard::occupancy(8, 6),
        );
    }

    // ── The endings ──────────────────────────────────────────────────────────

    public function test_each_discharge_type_implies_its_admission_status(): void
    {
        // Recording a death must not leave the admission reading "discharged".
        self::assertSame(AdmissionStatus::Discharged,  DischargeType::Home->status());
        self::assertSame(AdmissionStatus::Discharged,  DischargeType::AgainstAdvice->status());
        self::assertSame(AdmissionStatus::Transferred, DischargeType::Referred->status());
        self::assertSame(AdmissionStatus::Absconded,   DischargeType::Absconded->status());
        self::assertSame(AdmissionStatus::Died,        DischargeType::Died->status());
    }

    public function test_only_an_admitted_patient_holds_a_bed(): void
    {
        self::assertTrue(AdmissionStatus::Admitted->isLive());

        foreach ([AdmissionStatus::Discharged, AdmissionStatus::Absconded,
                  AdmissionStatus::Transferred, AdmissionStatus::Died] as $status) {
            self::assertFalse($status->isLive(), $status->value . ' must free the bed');
            self::assertTrue($status->endsTheStay());
        }
    }

    public function test_an_absconder_still_owes_the_bill(): void
    {
        self::assertTrue(DischargeType::Absconded->stillBillable());
    }

    public function test_only_a_given_dose_consumes_stock(): void
    {
        self::assertTrue(MedicationStatus::Given->consumesStock());

        foreach ([MedicationStatus::Due, MedicationStatus::Missed,
                  MedicationStatus::Refused, MedicationStatus::Held] as $status) {
            self::assertFalse($status->consumesStock(), $status->value . ' must not move stock');
        }
    }

    public function test_missed_and_refused_stay_apart(): void
    {
        // One is the ward's failure, the other the patient's decision, and they
        // call for opposite responses.
        self::assertNotSame(MedicationStatus::Missed, MedicationStatus::Refused);
        self::assertSame('Refused by patient', MedicationStatus::Refused->label());
    }

    public function test_an_unknown_value_is_refused_with_the_list(): void
    {
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessageMatches('/Expected one of: available, cleaning/');

        BedStatus::parse('broken');
    }
}
