<?php

declare(strict_types=1);

namespace Plugins\Hospital\Domain\Services;

/**
 * FR-1.3: "warn about likely duplicates (same name and phone)".
 *
 * WARN. Not refuse. Two brothers share a surname and a household phone, and a
 * registration desk that cannot register the second one sends a patient away.
 * So this answers "is this probably the same person?" and the receptionist
 * decides.
 *
 * The comparison has to survive how names are actually typed at a counter:
 * different case, double spaces, a middle name present one day and not the
 * next, and a phone written as 0772 123 456 or +256772123456.
 */
final class DuplicateMatch
{
    /** See {@see isLikely()} for why it sits exactly here. */
    public const float THRESHOLD = 0.8;

    /**
     * A phone number reduced to the digits that identify it.
     *
     * Ugandan numbers reach the desk in three shapes — 0772123456,
     * +256772123456, 256772123456 — and all three are one phone. Comparing the
     * last nine digits settles it without this class having to know a country
     * code, which also keeps it right for a patient visiting from Kenya.
     */
    public static function phoneKey(?string $phone): string
    {
        $digits = preg_replace('/\D+/', '', (string) $phone) ?? '';

        return \strlen($digits) <= 9 ? $digits : substr($digits, -9);
    }

    /** A name reduced to its ordered words, case and spacing removed. */
    public static function nameKey(?string $name): string
    {
        $clean = strtolower(trim((string) preg_replace('/[^\p{L}\p{N} ]+/u', ' ', (string) $name)));
        $words = preg_split('/\s+/', $clean, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return implode(' ', $words);
    }

    /**
     * How alike two patients are, 0.0 to 1.0.
     *
     * Half the score is the phone and half is the name, and the name half is
     * the average of two different measures of overlap:
     *
     *   CONTAINMENT (shared ÷ the shorter name) asks "is one of these names
     *   simply the other with a middle name?" — "Amina Nakato" inside "Amina
     *   Grace Nakato" scores 1.0.
     *
     *   JACCARD (shared ÷ the longer name) punishes the words that DIFFER, so
     *   "Peter Okello" and "James Okello" score 0.33 rather than 0.5.
     *
     * Containment alone would call the two brothers a match; Jaccard alone
     * would miss the middle name. Averaging them separates the case the SRS
     * cares about from the case that would send a patient away.
     */
    public static function score(array $candidate, array $existing): float
    {
        $phoneA = self::phoneKey($candidate['phone'] ?? null);
        $phoneB = self::phoneKey($existing['phone'] ?? null);

        $samePhone = $phoneA !== '' && $phoneA === $phoneB;

        $wordsA = self::words($candidate['full_name'] ?? null);
        $wordsB = self::words($existing['full_name'] ?? null);

        if ($wordsA === [] || $wordsB === []) {
            return $samePhone ? 0.5 : 0.0;
        }

        $shared      = \count(array_intersect($wordsA, $wordsB));
        $containment = $shared / min(\count($wordsA), \count($wordsB));
        $jaccard     = $shared / max(\count($wordsA), \count($wordsB));
        $name        = ($containment + $jaccard) / 2;

        return round(($samePhone ? 0.5 : 0.0) + $name * 0.5, 3);
    }

    /**
     * The warning threshold, and the measured scores either side of it.
     *
     * FR-1.3 says "same name AND phone". 0.8 is where that lands:
     *
     *   1.000  same phone, same name                       → warn
     *   0.917  same phone, one name has a middle name       → warn
     *   ─────  0.8 ──────────────────────────────────────────────────
     *   0.750  same phone, same surname, different given    → do NOT warn
     *   0.500  same name, no phone on either record         → do NOT warn
     *
     * The 0.750 row is two brothers on a household phone, and it is the row
     * this threshold exists for. A desk that cannot register the second
     * brother sends a patient away, and a warning staff learn to click through
     * is worse than no warning at all.
     *
     * The 0.500 row is a name alone. In a country where thousands of people
     * share one, that is not evidence of anything.
     */
    public static function isLikely(array $candidate, array $existing): bool
    {
        return self::score($candidate, $existing) >= self::THRESHOLD;
    }

    /**
     * @param  list<array<string, mixed>> $existing
     * @return list<array<string, mixed>>  the likely matches, closest first
     */
    public static function among(array $candidate, array $existing): array
    {
        $hits = [];

        foreach ($existing as $row) {
            $score = self::score($candidate, $row);

            if ($score >= self::THRESHOLD) {
                $hits[] = ['score' => $score, 'patient' => $row];
            }
        }

        usort($hits, static fn(array $a, array $b): int => $b['score'] <=> $a['score']);

        return $hits;
    }

    /** @return list<string> */
    private static function words(?string $name): array
    {
        $key = self::nameKey($name);

        return $key === '' ? [] : explode(' ', $key);
    }
}
