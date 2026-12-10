<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins\Hospital\Domain;

use PHPUnit\Framework\TestCase;
use Plugins\Hospital\Domain\Services\ReferenceRange;
use Plugins\Hospital\Domain\Services\VitalSigns;

/** SRS 5.2's vitals and 5.4's result flagging. */
final class ClinicalRulesTest extends TestCase
{
    public function test_bmi_converts_centimetres_to_metres(): void
    {
        // FR-2.2 records height in cm; the formula wants metres. Getting this
        // wrong is off by a factor of ten thousand and still looks like a
        // number.
        self::assertSame(22.9, VitalSigns::bmi(70.0, 175.0));
        self::assertSame(31.2, VitalSigns::bmi(80.0, 160.0));
    }

    public function test_bmi_is_null_rather_than_zero_when_it_cannot_be_computed(): void
    {
        // A 0.0 would be read as a measurement.
        self::assertNull(VitalSigns::bmi(null, 175.0));
        self::assertNull(VitalSigns::bmi(70.0, null));
        self::assertNull(VitalSigns::bmi(70.0, 0.0));
    }

    public function test_the_srs_example_threshold_flags(): void
    {
        // FR-2.4: "for example BP above 140/90".
        $flags = VitalSigns::abnormal(['bp_systolic' => 150, 'bp_diastolic' => 95]);

        self::assertArrayHasKey('bp_systolic', $flags);
        self::assertSame('high', $flags['bp_systolic']['direction']);
        self::assertArrayHasKey('bp_diastolic', $flags);
    }

    public function test_a_normal_reading_is_not_flagged(): void
    {
        self::assertSame([], VitalSigns::abnormal([
            'temperature' => 36.8,
            'bp_systolic' => 120,
            'bp_diastolic' => 80,
            'pulse' => 72,
            'spo2' => 98,
        ]));
    }

    public function test_a_missing_measurement_is_not_abnormal(): void
    {
        // Triage records what it took. A blank is silence, not an alarm.
        self::assertSame([], VitalSigns::abnormal([
            'temperature' => null,
            'pulse'       => '',
            'spo2'        => 'not taken',
        ]));
    }

    public function test_an_admin_can_move_the_thresholds(): void
    {
        // FR-2.4: "with thresholds editable by admin."
        $ranges = VitalSigns::rangesFrom(['pulse' => [50, 110]]);

        self::assertSame([], VitalSigns::abnormal(['pulse' => 105], $ranges));
        self::assertArrayHasKey('pulse', VitalSigns::abnormal(['pulse' => 115], $ranges));
    }

    public function test_a_malformed_threshold_falls_back_rather_than_throwing(): void
    {
        // A typo in one setting must not stop triage recording vitals.
        $ranges = VitalSigns::rangesFrom(['pulse' => ['fast', 'slow'], 'spo2' => [99, 90]]);

        self::assertSame(VitalSigns::DEFAULT_RANGES['pulse'], $ranges['pulse']);
        // min above max is nonsense: the default is kept.
        self::assertSame(VitalSigns::DEFAULT_RANGES['spo2'], $ranges['spo2']);
    }

    public function test_a_numeric_result_outside_its_range_is_flagged(): void
    {
        $field = ['result_type' => 'numeric', 'normal_min' => 4.0, 'normal_max' => 11.0];

        self::assertTrue(ReferenceRange::isAbnormal($field, '13.2'));
        self::assertTrue(ReferenceRange::isAbnormal($field, '2.1'));
        self::assertFalse(ReferenceRange::isAbnormal($field, '7.5'));
    }

    public function test_a_one_sided_range_still_works(): void
    {
        // FR-4.4 against a field the admin only gave an upper bound.
        $field = ['result_type' => 'numeric', 'normal_min' => null, 'normal_max' => 200.0];

        self::assertTrue(ReferenceRange::isAbnormal($field, '240'));
        self::assertFalse(ReferenceRange::isAbnormal($field, '10'));
        self::assertSame('< 200', ReferenceRange::describe($field));
    }

    public function test_a_numeric_field_holding_a_word_is_kept_and_not_flagged(): void
    {
        // A technician writing "haemolysed" is recording something real. It
        // cannot be compared, so it is not flagged — and it is not discarded.
        $field = ['result_type' => 'numeric', 'normal_min' => 4.0, 'normal_max' => 11.0];

        self::assertFalse(ReferenceRange::isAbnormal($field, 'haemolysed'));
    }

    public function test_a_positive_result_is_abnormal(): void
    {
        $field = ['result_type' => 'boolean'];

        self::assertTrue(ReferenceRange::isAbnormal($field, 'Positive'));
        self::assertTrue(ReferenceRange::isAbnormal($field, 'reactive'));
        self::assertFalse(ReferenceRange::isAbnormal($field, 'Negative'));
    }

    public function test_a_field_that_cannot_be_judged_is_never_flagged(): void
    {
        // Printing a flag the hospital never configured teaches the technician
        // to ignore flags.
        self::assertFalse(ReferenceRange::isAbnormal(['result_type' => 'text'], 'Scanty growth'));
        self::assertFalse(ReferenceRange::isAbnormal(['result_type' => 'numeric'], '42'));
        self::assertNull(ReferenceRange::describe(['result_type' => 'numeric']));
    }

    public function test_a_range_reads_the_way_it_prints(): void
    {
        self::assertSame('3.5 - 5.1', ReferenceRange::describe([
            'normal_min' => 3.5, 'normal_max' => 5.1,
        ]));
        self::assertSame('> 12', ReferenceRange::describe(['normal_min' => 12.0, 'normal_max' => null]));
    }
}
