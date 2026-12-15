<?php

declare(strict_types=1);

namespace Plugins\Hospital\Domain\Services;

/**
 * The rules of the operating list. Pure: nothing here reads a clock or a table.
 *
 * Clashes use the diary's own half-open intervals ({@see Diary::overlaps()}),
 * so a case that ends at 10:00 and one that starts at 10:00 do not clash, the
 * same as two back-to-back appointments.
 */
final class TheatreRules
{
    /**
     * Does a count reconcile? A swab counted out and not counted back in is a
     * retained foreign body, and it is a difference of one, not a rounding
     * question — so the test is exact equality.
     */
    public static function countReconciles(int $before, int $after): bool
    {
        return $before === $after;
    }

    /**
     * Is the procedure actually performed different from the one planned?
     *
     * Compared after case and spacing are normalised, so "Appendicectomy" and
     * "appendicectomy " are the same operation. A genuine change of operation
     * is the thing this flag exists to surface, so it must not be hidden by
     * typing.
     */
    public static function procedureDiffers(string $planned, string $performed): bool
    {
        return self::normalise($planned) !== self::normalise($performed);
    }

    /**
     * The first holder of the room that overlaps the window, or null.
     *
     * @param  list<array<string, mixed>> $holders  rows with id, scheduled_start, scheduled_end
     * @return array<string, mixed>|null
     */
    public static function clash(array $holders, string $startsAt, string $endsAt, ?string $ignoreId = null): ?array
    {
        foreach ($holders as $holder) {
            if ($ignoreId !== null && (string) ($holder['id'] ?? '') === $ignoreId) {
                continue;
            }

            if (Diary::overlaps($startsAt, $endsAt, (string) $holder['scheduled_start'], (string) $holder['scheduled_end'])) {
                return $holder;
            }
        }

        return null;
    }

    private static function normalise(string $value): string
    {
        return mb_strtolower((string) preg_replace('/\s+/', ' ', trim($value)));
    }
}
