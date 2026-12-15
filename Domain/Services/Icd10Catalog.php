<?php

declare(strict_types=1);

namespace Plugins\Hospital\Domain\Services;

use Plugins\Hospital\Domain\ValueObjects\Icd10Code;

/**
 * The ICD-10 code book's CSV: the same parser as the four catalogues, with
 * this table's columns and this table's rules.
 *
 * Columns: `code` and `title` are required. `block` and `is_billable` are
 * optional. The chapter is NOT a column — it is worked out from the code (see
 * {@see \Plugins\Hospital\Domain\ValueObjects\Icd10Chapter}), so no file can
 * file a code under the wrong chapter.
 */
final class Icd10Catalog
{
    /** @var array{required: list<string>, optional: list<string>} */
    private const array COLUMNS = [
        'required' => ['code', 'title'],
        'optional' => ['block', 'is_billable'],
    ];

    /**
     * @return array{rows: list<array<string, mixed>>, errors: list<array{line: int, message: string}>}
     *         each row carries `code` (normalised), `title`, `chapter`, `block`, `is_billable`
     */
    public static function parse(string $csv): array
    {
        return CsvCatalog::read(self::COLUMNS, $csv, 'code', self::row(...));
    }

    /**
     * @param  array<string, string> $row
     * @return array<string, mixed>
     * @throws \DomainException  rejects this row only; the rest of the file still imports
     */
    private static function row(array $row): array
    {
        $code = Icd10Code::parse((string) ($row['code'] ?? ''));

        $title = trim((string) ($row['title'] ?? ''));

        if ($title === '') {
            throw new \DomainException(sprintf('%s has no title.', $code->value));
        }

        if (mb_strlen($title) > 255) {
            throw new \DomainException(sprintf('The title of %s is longer than 255 characters.', $code->value));
        }

        $block = trim((string) ($row['block'] ?? ''));

        if (mb_strlen($block) > 64) {
            throw new \DomainException(sprintf('The block of %s is longer than 64 characters.', $code->value));
        }

        return [
            'code'        => $code->value,
            'title'       => $title,
            'chapter'     => $code->chapter->value,
            'block'       => $block === '' ? null : $block,
            'is_billable' => self::flag((string) ($row['is_billable'] ?? ''), $code->value),
        ];
    }

    /**
     * A billable flag is a flag, not a price (see the ICD-10 table's docblock).
     * Blank means no. Anything else that is not a recognised yes or no is
     * refused rather than guessed, because "maybe" in a billing column is a
     * claim that gets rejected by the payer.
     */
    private static function flag(string $value, string $code): bool
    {
        return match (strtolower(trim($value))) {
            '', 'no', 'n', 'false', '0'        => false,
            'yes', 'y', 'true', '1'            => true,
            default => throw new \DomainException(sprintf(
                'is_billable for %s must be yes or no, not "%s".',
                $code,
                $value,
            )),
        };
    }
}
