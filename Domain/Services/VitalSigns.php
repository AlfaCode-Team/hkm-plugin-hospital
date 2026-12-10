<?php

declare(strict_types=1);

namespace Plugins\Hospital\Domain\Services;

/**
 * FR-2.2 to FR-2.4: the triage measurements, the BMI derived from two of them,
 * and which of them should be shown in a warning colour.
 *
 * NOTHING HERE DIAGNOSES. A flag means "outside the range this hospital
 * configured", and the doctor reads the number, not the colour. That is why the
 * thresholds are data (FR-2.4: "thresholds editable by admin") and why an
 * out-of-range value is never refused — a temperature of 41 is exactly the
 * reading triage most needs to record.
 */
final class VitalSigns
{
    /**
     * The default windows, each [low, high] inclusive. FR-2.4 names only
     * "BP above 140/90"; the rest are ordinary adult reference values and are
     * expected to be tuned per hospital rather than trusted as shipped.
     *
     * @var array<string, array{0: float, 1: float}>
     */
    public const array DEFAULT_RANGES = [
        'temperature'  => [36.1, 37.5],   // °C
        'bp_systolic'  => [90.0, 140.0],  // mmHg
        'bp_diastolic' => [60.0, 90.0],   // mmHg
        'pulse'        => [60.0, 100.0],  // bpm
        'resp_rate'    => [12.0, 20.0],   // per minute
        'spo2'         => [95.0, 100.0],  // %
        'blood_sugar'  => [4.0, 7.8],     // mmol/L
    ];

    /**
     * FR-2.3: "Must calculate BMI automatically from weight and height."
     *
     * Returns null when either is missing or zero rather than a 0.0 that would
     * be read as a measurement. Height arrives in CENTIMETRES (FR-2.2); the
     * formula wants metres, and that conversion is the one thing this method
     * exists to never get wrong twice.
     */
    public static function bmi(?float $weightKg, ?float $heightCm): ?float
    {
        if ($weightKg === null || $heightCm === null || $weightKg <= 0.0 || $heightCm <= 0.0) {
            return null;
        }

        $metres = $heightCm / 100.0;

        return round($weightKg / ($metres * $metres), 1);
    }

    /**
     * Which recorded vitals fall outside their window.
     *
     * @param  array<string, float|int|string|null> $vitals  keyed as DEFAULT_RANGES
     * @param  array<string, array{0: float, 1: float}> $ranges  admin overrides, merged over the defaults
     * @return array<string, array{value: float, low: float, high: float, direction: string}>
     */
    public static function abnormal(array $vitals, array $ranges = []): array
    {
        $ranges = $ranges + self::DEFAULT_RANGES;
        $flags  = [];

        foreach ($ranges as $field => [$low, $high]) {
            $raw = $vitals[$field] ?? null;

            if ($raw === null || $raw === '' || !is_numeric($raw)) {
                continue;
            }

            $value = (float) $raw;

            if ($value < $low) {
                $flags[$field] = ['value' => $value, 'low' => $low, 'high' => $high, 'direction' => 'low'];
            } elseif ($value > $high) {
                $flags[$field] = ['value' => $value, 'low' => $low, 'high' => $high, 'direction' => 'high'];
            }
        }

        return $flags;
    }

    /**
     * Admin-configured ranges, as stored in the settings table.
     *
     * A malformed entry is DROPPED and the default kept, rather than throwing:
     * a typo in one threshold must not stop triage from recording vitals. The
     * settings screen validates on the way in; this is the last line.
     *
     * @param  mixed $stored  the decoded `vitals.ranges` setting
     * @return array<string, array{0: float, 1: float}>
     */
    public static function rangesFrom(mixed $stored): array
    {
        if (!\is_array($stored)) {
            return self::DEFAULT_RANGES;
        }

        $ranges = [];

        foreach (self::DEFAULT_RANGES as $field => $default) {
            $row = $stored[$field] ?? null;

            if (!\is_array($row) || !isset($row[0], $row[1]) || !is_numeric($row[0]) || !is_numeric($row[1])) {
                $ranges[$field] = $default;
                continue;
            }

            $low  = (float) $row[0];
            $high = (float) $row[1];

            $ranges[$field] = $low <= $high ? [$low, $high] : $default;
        }

        return $ranges;
    }
}
