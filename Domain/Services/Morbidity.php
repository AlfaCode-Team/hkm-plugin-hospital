<?php

declare(strict_types=1);

namespace Plugins\Hospital\Domain\Services;

use Plugins\Hospital\Domain\ValueObjects\Icd10Chapter;

/**
 * Shapes the morbidity aggregate into the table a return is compiled from.
 *
 * The repository returns one row per (chapter, code). This groups them into
 * chapters in the WHO order — which a SQL ORDER BY cannot give, because roman
 * numerals sort wrongly as text ("IX" before "V", "X" before "XI" but "IV"
 * after "IX"). Each code's rows are ordered by cases, most first.
 *
 * Patients are counted per code, and NOT summed across codes or chapters: a
 * patient with two codes in one chapter is one patient there and two cases,
 * so a chapter's patient figure is not the sum of its codes and is not given.
 */
final class Morbidity
{
    /**
     * @param  list<array{chapter: string, code: string, title: string, cases: int, patients: int}> $rows
     * @return array{total_cases: int, chapters: list<array<string, mixed>>}
     */
    public static function shape(array $rows): array
    {
        $chapters = [];
        $total    = 0;

        foreach ($rows as $row) {
            $chapter = (string) $row['chapter'];

            $chapters[$chapter]['chapter'] = $chapter;
            $chapters[$chapter]['title']   = self::titleOf($chapter);
            $chapters[$chapter]['cases']   = ($chapters[$chapter]['cases'] ?? 0) + (int) $row['cases'];
            $chapters[$chapter]['codes'][] = [
                'code'     => (string) $row['code'],
                'title'    => (string) $row['title'],
                'cases'    => (int) $row['cases'],
                'patients' => (int) $row['patients'],
            ];

            $total += (int) $row['cases'];
        }

        foreach ($chapters as &$chapter) {
            usort($chapter['codes'], static fn(array $a, array $b): int
                => [$b['cases'], $a['code']] <=> [$a['cases'], $b['code']]);
        }
        unset($chapter);

        $ordered = [];

        foreach (Icd10Chapter::cases() as $case) {
            if (isset($chapters[$case->value])) {
                $ordered[] = $chapters[$case->value];
            }
        }

        return ['total_cases' => $total, 'chapters' => $ordered];
    }

    private static function titleOf(string $chapter): string
    {
        return Icd10Chapter::tryFrom($chapter)?->title() ?? $chapter;
    }
}
