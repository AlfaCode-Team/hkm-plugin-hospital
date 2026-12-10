<?php

declare(strict_types=1);

namespace Plugins\Hospital\Domain\Services;

use Plugins\Hospital\Domain\ValueObjects\LabResultType;

/**
 * FR-4.4: "Must flag results outside the normal range."
 *
 * A lab test's fields are defined by the admin (FR-6.2, `lab_test_field`), so
 * every rule here has to cope with a half-filled definition: a numeric field
 * with only an upper bound, a text field with no range at all, a
 * positive/negative field where "abnormal" means positive.
 *
 * A field that cannot be judged is NOT abnormal. Printing a flag the hospital
 * never configured would teach the technician to ignore flags.
 */
final class ReferenceRange
{
    /**
     * @param array{result_type?: string|null, normal_min?: float|int|string|null, normal_max?: float|int|string|null} $field
     */
    public static function isAbnormal(array $field, ?string $value): bool
    {
        if ($value === null || trim($value) === '') {
            return false;
        }

        $type = LabResultType::tryFrom(strtolower(trim((string) ($field['result_type'] ?? 'text'))))
            ?? LabResultType::Text;

        return match ($type) {
            LabResultType::Boolean => self::isPositive($value),
            LabResultType::Numeric => self::outsideRange($field, $value),
            LabResultType::Text    => false,
        };
    }

    /**
     * How the range reads on the printed result sheet (FR-4.5), or null when
     * the field has none. "3.5 - 5.1", "< 200", "> 12".
     */
    public static function describe(array $field): ?string
    {
        $min = self::number($field['normal_min'] ?? null);
        $max = self::number($field['normal_max'] ?? null);

        return match (true) {
            $min !== null && $max !== null => self::trim($min) . ' - ' . self::trim($max),
            $max !== null                  => '< ' . self::trim($max),
            $min !== null                  => '> ' . self::trim($min),
            default                        => null,
        };
    }

    private static function outsideRange(array $field, string $value): bool
    {
        if (!is_numeric(trim($value))) {
            // A numeric field holding text cannot be compared. The result is
            // kept — a technician writing "haemolysed" is recording something
            // real — and simply not flagged.
            return false;
        }

        $reading = (float) trim($value);
        $min     = self::number($field['normal_min'] ?? null);
        $max     = self::number($field['normal_max'] ?? null);

        if ($min !== null && $reading < $min) {
            return true;
        }

        return $max !== null && $reading > $max;
    }

    private static function isPositive(string $value): bool
    {
        return \in_array(strtolower(trim($value)), ['positive', 'pos', 'reactive', 'detected', '+', 'yes', '1'], true);
    }

    private static function number(mixed $value): ?float
    {
        return $value === null || $value === '' || !is_numeric($value) ? null : (float) $value;
    }

    private static function trim(float $value): string
    {
        return rtrim(rtrim(number_format($value, 4, '.', ''), '0'), '.');
    }
}
