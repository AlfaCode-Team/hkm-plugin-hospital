<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins\Hospital\Domain;

use PHPUnit\Framework\TestCase;
use Plugins\Hospital\Domain\Services\BatchPicker;
use Plugins\Hospital\Domain\Services\BloodCompatibility;
use Plugins\Hospital\Domain\Services\BloodUnitRules;
use Plugins\Hospital\Domain\Services\DonorEligibility;
use Plugins\Hospital\Domain\ValueObjects\BloodComponent;
use Plugins\Hospital\Domain\ValueObjects\BloodUnitStatus;
use Plugins\Hospital\Domain\ValueObjects\ScreenResult;

/**
 * The blood bank's pure rules: who may give, what a unit is good for, what a
 * screen decides, and which ABO/Rh pairings the bench may record.
 */
final class BloodBankRulesTest extends TestCase
{
    private const string TODAY = '2026-12-01';

    // ── donor eligibility ────────────────────────────────────────────────────

    private function assess(
        bool $active = true,
        string $sex = 'male',
        string $dob = '1990-05-01',
        bool $deferred = false,
        ?string $until = null,
        ?string $last = null,
        string $today = self::TODAY,
    ): array {
        return DonorEligibility::assess($active, $sex, $dob, $deferred, $until, $last, $today);
    }

    public function test_a_donor_who_has_never_given_and_is_an_adult_is_eligible(): void
    {
        $result = $this->assess();

        $this->assertTrue($result['eligible']);
        $this->assertSame([], $result['reasons']);
        $this->assertNull($result['eligibleOn']);
    }

    public function test_a_donor_who_gave_inside_the_interval_is_not_eligible_and_is_told_the_day(): void
    {
        $result = $this->assess(last: '2026-11-20');

        $this->assertFalse($result['eligible']);
        $this->assertSame('2027-01-15', $result['eligibleOn']);   // 2026-11-20 + 56 days
        $this->assertStringContainsString('56 days', $result['reasons'][0]);
    }

    public function test_a_woman_waits_longer_than_a_man(): void
    {
        $this->assertSame(56, DonorEligibility::intervalFor('male'));
        $this->assertSame(84, DonorEligibility::intervalFor('female'));

        $this->assertTrue($this->assess(sex: 'male', last: '2026-10-06')['eligible'], 'male, 56 days exactly: eligible');
        $this->assertFalse($this->assess(sex: 'female', last: '2026-10-06')['eligible'], 'female, 56 days: not yet');
        $this->assertTrue($this->assess(sex: 'female', last: '2026-09-08')['eligible'], 'female, 84 days exactly: eligible');
    }

    public function test_the_interval_boundary_day_itself_is_eligible(): void
    {
        // Last gift + 56 days is the first eligible day, not the day after it.
        $this->assertTrue($this->assess(last: '2026-10-06', today: '2026-12-01')['eligible']);
        $this->assertFalse($this->assess(last: '2026-10-07', today: '2026-12-01')['eligible']);
    }

    public function test_a_deferral_ends_on_its_date(): void
    {
        $this->assertFalse($this->assess(deferred: true, until: '2026-12-10')['eligible']);
        $this->assertTrue($this->assess(deferred: true, until: '2026-12-01')['eligible'], 'until today: eligible today');
    }

    public function test_a_deferral_with_no_end_date_is_not_eligible_and_has_no_day(): void
    {
        $result = $this->assess(deferred: true, until: null);

        $this->assertFalse($result['eligible']);
        $this->assertNull($result['eligibleOn']);
        $this->assertStringContainsString('no end date', $result['reasons'][0]);
    }

    public function test_a_deactivated_record_is_never_eligible(): void
    {
        $result = $this->assess(active: false);

        $this->assertFalse($result['eligible']);
        $this->assertNull($result['eligibleOn']);
    }

    public function test_age_is_checked_at_eighteen_and_sixty_five(): void
    {
        $this->assertFalse($this->assess(dob: '2008-12-02')['eligible'], 'seventeen until tomorrow');
        $this->assertTrue($this->assess(dob: '2008-12-01')['eligible'], 'eighteen today');
        $this->assertTrue($this->assess(dob: '1961-12-01')['eligible'], 'sixty-five today');
        $this->assertFalse($this->assess(dob: '1960-11-30')['eligible'], 'sixty-six today');
    }

    // ── shelf life and expiry ────────────────────────────────────────────────

    public function test_shelf_life_is_per_component(): void
    {
        $this->assertSame(35, BloodComponent::PackedCells->shelfLifeDays());
        $this->assertSame(35, BloodComponent::WholeBlood->shelfLifeDays());
        $this->assertSame(5, BloodComponent::Platelets->shelfLifeDays());
        $this->assertSame(365, BloodComponent::Plasma->shelfLifeDays());
        $this->assertSame(365, BloodComponent::Cryoprecipitate->shelfLifeDays());
    }

    public function test_expiry_is_stored_from_the_collection_day_plus_the_shelf_life(): void
    {
        $this->assertSame('2027-01-05', BloodUnitRules::expiryFor(BloodComponent::PackedCells, '2026-12-01'));
        $this->assertSame('2026-12-06', BloodUnitRules::expiryFor(BloodComponent::Platelets, '2026-12-01'));
    }

    public function test_expiry_is_good_through_its_date_as_stock_is(): void
    {
        // The rule is the pharmacy's own: the blood bank asks BatchPicker, it does
        // not carry a second copy of the comparison.
        $this->assertFalse(BatchPicker::hasExpired('2026-12-01', self::TODAY), 'still good on the day');
        $this->assertTrue(BatchPicker::hasExpired('2026-11-30', self::TODAY), 'past its date');
    }

    // ── screening ────────────────────────────────────────────────────────────

    private function screens(
        ScreenResult $hiv = ScreenResult::NonReactive,
        ScreenResult $hbv = ScreenResult::NonReactive,
        ScreenResult $hcv = ScreenResult::NonReactive,
        ScreenResult $syp = ScreenResult::NonReactive,
    ): array {
        return ['hiv' => $hiv, 'hepatitis_b' => $hbv, 'hepatitis_c' => $hcv, 'syphilis' => $syp];
    }

    public function test_a_complete_non_reactive_screen_releases(): void
    {
        $verdict = BloodUnitRules::screenVerdict($this->screens());

        $this->assertSame(BloodUnitRules::DECISION_RELEASED, $verdict['decision']);
        $this->assertSame([], $verdict['missing']);
    }

    public function test_one_untested_marker_keeps_the_units_in_quarantine(): void
    {
        $verdict = BloodUnitRules::screenVerdict($this->screens(syp: ScreenResult::NotTested));

        $this->assertSame(BloodUnitRules::DECISION_PENDING, $verdict['decision']);
        $this->assertSame(['Syphilis'], $verdict['missing']);
    }

    public function test_one_reactive_marker_discards_whatever_the_others_say(): void
    {
        $verdict = BloodUnitRules::screenVerdict($this->screens(hbv: ScreenResult::Reactive, syp: ScreenResult::NotTested));

        $this->assertSame(BloodUnitRules::DECISION_DISCARDED, $verdict['decision']);
        $this->assertSame(['Hepatitis B'], $verdict['reactive']);
    }

    public function test_an_absent_marker_is_treated_as_not_tested(): void
    {
        $verdict = BloodUnitRules::screenVerdict(['hiv' => ScreenResult::NonReactive]);

        $this->assertSame(BloodUnitRules::DECISION_PENDING, $verdict['decision']);
        $this->assertCount(3, $verdict['missing']);
    }

    public function test_screen_results_parse_strictly(): void
    {
        $this->assertSame(ScreenResult::Reactive, ScreenResult::parse(' Reactive '));

        $this->expectException(\DomainException::class);
        ScreenResult::parse('positive');
    }

    // ── compatibility ────────────────────────────────────────────────────────

    public function test_red_cells_follow_the_recipient_antibodies(): void
    {
        $this->assertNull(BloodCompatibility::check(BloodComponent::PackedCells, 'O', 'neg', 'AB', 'pos'), 'O is the universal donor');
        $this->assertNull(BloodCompatibility::check(BloodComponent::PackedCells, 'A', 'pos', 'A', 'pos'));
        $this->assertNotNull(BloodCompatibility::check(BloodComponent::PackedCells, 'B', 'pos', 'A', 'pos'), 'a B unit to an A patient');
        $this->assertNotNull(BloodCompatibility::check(BloodComponent::PackedCells, 'AB', 'pos', 'O', 'pos'), 'AB carries both antigens');
    }

    public function test_an_rh_positive_unit_is_refused_for_an_rh_negative_patient(): void
    {
        $refusal = BloodCompatibility::check(BloodComponent::PackedCells, 'O', 'pos', 'O', 'neg');

        $this->assertSame('An Rh-positive unit cannot go to an Rh-negative patient.', $refusal);
        $this->assertNull(BloodCompatibility::check(BloodComponent::PackedCells, 'O', 'neg', 'O', 'neg'));
    }

    public function test_rh_is_not_checked_for_plasma(): void
    {
        $this->assertNull(BloodCompatibility::check(BloodComponent::Plasma, 'AB', 'pos', 'O', 'neg'));
    }

    public function test_plasma_is_the_mirror_image_of_red_cells(): void
    {
        // Group A plasma carries anti-B: it cannot go to a B or AB patient.
        $this->assertTrue(BloodCompatibility::plasmaOk('A', 'A'));
        $this->assertFalse(BloodCompatibility::plasmaOk('A', 'B'));
        $this->assertFalse(BloodCompatibility::plasmaOk('A', 'AB'));
        // AB plasma has no antibodies and goes to anyone.
        $this->assertTrue(BloodCompatibility::plasmaOk('AB', 'O'));
        $this->assertTrue(BloodCompatibility::plasmaOk('AB', 'AB'));
        // O plasma carries both and goes only to O.
        $this->assertFalse(BloodCompatibility::plasmaOk('O', 'A'));
        $this->assertTrue(BloodCompatibility::plasmaOk('O', 'O'));
    }

    // ── the unit's life ──────────────────────────────────────────────────────

    public function test_a_unit_leaves_quarantine_only_for_available(): void
    {
        $this->assertTrue(BloodUnitStatus::Quarantine->allows(BloodUnitStatus::Available));
        $this->assertFalse(BloodUnitStatus::Quarantine->allows(BloodUnitStatus::Issued), 'no skipping the shelf');
        $this->assertFalse(BloodUnitStatus::Quarantine->allows(BloodUnitStatus::Reserved), 'no crossmatch before release');
    }

    public function test_a_unit_is_issued_only_from_reserved(): void
    {
        $this->assertTrue(BloodUnitStatus::Reserved->allows(BloodUnitStatus::Issued));
        $this->assertFalse(BloodUnitStatus::Available->allows(BloodUnitStatus::Issued));
    }

    public function test_transfused_and_discarded_are_terminal(): void
    {
        foreach ([BloodUnitStatus::Transfused, BloodUnitStatus::Discarded] as $terminal) {
            foreach (BloodUnitStatus::cases() as $to) {
                $this->assertFalse($terminal->allows($to), $terminal->value . ' -> ' . $to->value);
            }
        }
    }

    public function test_an_issued_unit_returned_unused_goes_back_to_available(): void
    {
        $this->assertTrue(BloodUnitStatus::Issued->allows(BloodUnitStatus::Available));
    }

    public function test_unknown_status_and_component_are_refused_with_the_choices(): void
    {
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('Expected one of');

        BloodComponent::parse('serum');
    }
}
