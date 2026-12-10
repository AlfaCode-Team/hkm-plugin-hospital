<?php

declare(strict_types=1);

namespace Plugins\Hospital\Domain\Services;

use Plugins\Hospital\Domain\ValueObjects\BedStatus;

/**
 * Whether a patient may be put in a bed, and what the ward board shows.
 *
 * Every refusal is a SENTENCE, not a code, for the reason {@see StockLedger}
 * gives its own: the nurse at the board needs to know which bed to try next,
 * and "ADMISSION_REFUSED" does not tell her.
 *
 * Pure. The caller supplies the bed's row and whether it is occupied; this
 * decides. That split is what lets the occupancy check run inside the
 * admitting transaction — where it has to be, or two clerks admit two patients
 * to one bed in the same second — while the rule itself stays testable.
 */
final class BedBoard
{
    /**
     * Why this bed cannot take this patient, or null if it can.
     *
     * @param array<string, mixed> $bed  the bed row, joined to its ward
     */
    public static function refuse(array $bed, ?string $patientSex, bool $occupied): ?string
    {
        $label = self::label($bed);

        if ($occupied) {
            return sprintf('%s already has a patient in it.', $label);
        }

        if (!self::truthy($bed['is_active'] ?? true)) {
            return sprintf('%s is not in use.', $label);
        }

        if (!self::truthy($bed['ward_active'] ?? true)) {
            return sprintf('%s is on a ward that is closed.', $label);
        }

        $status = BedStatus::tryFrom(strtolower(trim((string) ($bed['status'] ?? 'available'))))
            ?? BedStatus::Available;

        if (!$status->admitsPatients()) {
            return sprintf('%s is %s.', $label, strtolower($status->label()));
        }

        $policy = strtolower(trim((string) ($bed['sex_policy'] ?? '')));
        $sex    = strtolower(trim((string) ($patientSex ?? '')));

        // A ward with no policy takes anybody; a patient whose sex was never
        // recorded is not refused a bed over it. Refusing on missing data
        // would turn an incomplete registration into a clinical delay.
        if ($policy !== '' && $sex !== '' && $policy !== $sex) {
            return sprintf('%s is a %s ward.', $label, $policy);
        }

        return null;
    }

    /**
     * What a bed costs per day: its own rate, or the ward's when it has none.
     *
     * Null and zero are different here — see the migration note. A bed with no
     * rate of its own inherits; a bed set to zero is free and stays free.
     *
     * @param array<string, mixed> $bed
     */
    public static function dailyRate(array $bed): int
    {
        $own = $bed['daily_rate'] ?? null;

        if ($own !== null && trim((string) $own) !== '') {
            return max(0, (int) $own);
        }

        return max(0, (int) ($bed['ward_daily_rate'] ?? 0));
    }

    /** @param array<string, mixed> $bed */
    public static function label(array $bed): string
    {
        $ward = trim((string) ($bed['ward_name'] ?? ''));
        $no   = trim((string) ($bed['bed_no'] ?? ''));

        return match (true) {
            $ward !== '' && $no !== '' => $ward . ' / Bed ' . $no,
            $no !== ''                 => 'Bed ' . $no,
            default                    => 'That bed',
        };
    }

    /**
     * The occupancy figures, with the division done once.
     *
     * @return array{total: int, occupied: int, available: int, rate: float}
     */
    public static function occupancy(int $total, int $occupied): array
    {
        $total    = max(0, $total);
        $occupied = max(0, min($occupied, $total));

        return [
            'total'     => $total,
            'occupied'  => $occupied,
            'available' => $total - $occupied,
            // A hospital with no beds is 0% full, not a division by zero on
            // the dashboard of every clinic that never opened a ward.
            'rate'      => $total === 0 ? 0.0 : round($occupied / $total * 100, 1),
        ];
    }

    private static function truthy(mixed $value): bool
    {
        return \in_array($value, [true, 1, '1', 't', 'true', 'y'], true) || $value === 1.0;
    }
}
