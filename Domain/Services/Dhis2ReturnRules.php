<?php

declare(strict_types=1);

namespace Plugins\Hospital\Domain\Services;

/**
 * The arithmetic of a return: which figure is sent, and which are missing.
 *
 * An override WINS over the computed figure when it is present, and it is never
 * added to it or summed with it. A figure with neither a computed value nor an
 * override is a GAP, and a return with a gap is not ready to send.
 */
final class Dhis2ReturnRules
{
    /** The figure that is sent: the override if a person set one, else the count. */
    public static function effective(?int $computed, ?int $override): ?int
    {
        return $override ?? $computed;
    }

    /**
     * Labels of the figures that have no value at all, in the order given.
     *
     * @param  list<array{label: string, computed_value: ?int, override_value: ?int}> $values
     * @return list<string>
     */
    public static function gaps(array $values): array
    {
        $gaps = [];

        foreach ($values as $value) {
            if (self::effective($value['computed_value'], $value['override_value']) === null) {
                $gaps[] = $value['label'];
            }
        }

        return $gaps;
    }
}
