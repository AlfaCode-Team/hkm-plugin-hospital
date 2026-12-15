<?php

declare(strict_types=1);

namespace Plugins\Hospital\Domain\ValueObjects;

/**
 * An ICD-10 code, normalised, and proven to belong to a chapter.
 *
 * What is accepted: a letter, two digits, and an optional subcategory after a
 * dot of one to four letters or digits (`A09`, `K52.9`, `B20.0`). Written
 * without the dot (`K529`, `A099`) it is normalised to the dotted form, because
 * both are how people write the same code and the book stores one of them.
 *
 * What is NOT checked here is whether the category is in the WHO list — this
 * class does not hold the list, and the code book is the authority. What it
 * refuses is anything no chapter can hold, which is most typos ("K52.9" is
 * fine; "D49" and "V00" are not in any chapter and are refused).
 */
final readonly class Icd10Code
{
    private const string PATTERN = '/^[A-Z][0-9]{2}(\.[0-9A-Z]{1,4})?$/';

    private function __construct(
        public string $value,
        public Icd10Chapter $chapter,
    ) {
    }

    /** @throws \DomainException */
    public static function parse(string $raw): self
    {
        $code = strtoupper((string) preg_replace('/\s+/', '', $raw));

        // `A099` -> `A09.9`. Only when there is no dot yet and something follows
        // the category, so `A09` itself is left alone.
        if (strlen($code) > 3 && !str_contains($code, '.') && preg_match('/^[A-Z][0-9]{2}[0-9A-Z]{1,4}$/', $code) === 1) {
            $code = substr($code, 0, 3) . '.' . substr($code, 3);
        }

        if (preg_match(self::PATTERN, $code) !== 1) {
            throw new \DomainException(sprintf(
                '"%s" does not look like an ICD-10 code. Write a letter, two digits and an optional ".x", for example K52.9.',
                $raw,
            ));
        }

        $chapter = Icd10Chapter::of($code);

        if ($chapter === null) {
            throw new \DomainException(sprintf('"%s" is not in any ICD-10 chapter.', $code));
        }

        return new self($code, $chapter);
    }
}
