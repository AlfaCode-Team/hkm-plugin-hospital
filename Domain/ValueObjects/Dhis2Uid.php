<?php

declare(strict_types=1);

namespace Plugins\Hospital\Domain\ValueObjects;

/**
 * A DHIS2 identifier: 11 characters, a letter first, then letters and digits.
 *
 * Checked by shape only. Whether a uid EXISTS is a question for the instance,
 * which this code cannot ask without a network call, so a wrong uid of the right
 * shape is caught at submission, by DHIS2, and reported back.
 */
final class Dhis2Uid
{
    private const string PATTERN = '/^[A-Za-z][A-Za-z0-9]{10}$/';

    public static function isValid(string $raw): bool
    {
        return preg_match(self::PATTERN, $raw) === 1;
    }

    /** @throws \DomainException */
    public static function parse(string $raw): string
    {
        $value = trim($raw);

        if (!self::isValid($value)) {
            throw new \DomainException(
                'A DHIS2 identifier is 11 letters and digits, starting with a letter. Copy it from your DHIS2 instance.',
            );
        }

        return $value;
    }
}
