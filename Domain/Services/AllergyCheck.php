<?php

declare(strict_types=1);

namespace Plugins\Hospital\Domain\Services;

/**
 * Whether this patient should be given this medicine.
 *
 * THE CASE THIS EXISTS FOR
 * ------------------------
 * A patient reacted to AUGMENTIN two years ago. Today a different doctor
 * prescribes AMOXIL. Different brand, different shelf, different name — and
 * the same molecule. A brand-keyed allergy list says nothing, and the patient
 * gets the drug that put them in hospital last time.
 *
 * So a match is attempted three ways, and any one of them warns:
 *
 *   1. the same catalogued medicine, by id — exact, and the cheapest;
 *   2. the same NAME, normalised — catches a brand recorded as free text;
 *   3. the same COMPOSITION — catches the Augmentin/Amoxil case, which is
 *      the only one of the three that saves anybody.
 *
 * IT WARNS; IT DOES NOT REFUSE. A doctor who knows the patient tolerated a
 * test dose last month must be able to prescribe anyway, and a system that
 * made that impossible would be worked around within a week — by turning the
 * allergy off, which loses the warning for everybody afterwards. The severity
 * is returned so the client can make an anaphylaxis warning impossible to
 * click past and a mild rash merely visible.
 *
 * Pure.
 */
final class AllergyCheck
{
    /**
     * Normalise a substance name for comparison.
     *
     * Lower-cased, punctuation and spacing removed, and the strength stripped:
     * "Amoxicillin 500mg", "amoxicillin-500 mg" and "AMOXICILLIN" are one
     * substance, and a patient allergic to one is allergic to all three.
     */
    public static function key(string $substance): string
    {
        $value = mb_strtolower(trim($substance));

        // Dose and pack information, which is not part of the molecule.
        $value = (string) preg_replace('/\b\d+(\.\d+)?\s*(mg|mcg|g|ml|iu|%)\b/u', ' ', $value);
        // Anything that is not a letter or a digit.
        $value = (string) preg_replace('/[^a-z0-9]+/u', ' ', $value);

        return trim((string) preg_replace('/\s+/', ' ', $value));
    }

    /**
     * The allergies that bear on giving this medicine, worst first.
     *
     * @param  list<array<string, mixed>> $allergies    the patient's recorded allergies
     * @param  array<string, mixed>       $medicine     id, name, composition
     * @return list<array<string, mixed>> each with `matchedOn`
     */
    public static function against(array $allergies, array $medicine): array
    {
        $medicineId  = trim((string) ($medicine['id'] ?? ''));
        $nameKey     = self::key((string) ($medicine['name'] ?? ''));
        $compositionKey = self::key((string) ($medicine['composition'] ?? ''));

        $hits = [];

        foreach ($allergies as $allergy) {
            $matchedOn = self::matchOf($allergy, $medicineId, $nameKey, $compositionKey);

            if ($matchedOn === null) {
                continue;
            }

            $hits[] = $allergy + ['matchedOn' => $matchedOn];
        }

        usort($hits, static fn(array $a, array $b): int
            => self::rank((string) ($b['severity'] ?? '')) <=> self::rank((string) ($a['severity'] ?? '')));

        return $hits;
    }

    /**
     * The sentence a prescriber reads, or null when there is nothing to say.
     *
     * @param list<array<string, mixed>> $hits from {@see against()}
     */
    public static function warning(array $hits, string $medicineName): ?string
    {
        if ($hits === []) {
            return null;
        }

        $worst = $hits[0];

        return sprintf(
            '%s: this patient has a recorded %s reaction to %s%s.',
            $medicineName,
            mb_strtolower(self::severityLabel((string) ($worst['severity'] ?? ''))),
            (string) ($worst['substance'] ?? 'it'),
            ($worst['matchedOn'] ?? '') === 'composition'
                // The whole point, spelled out: the prescriber has to be told
                // it is the same molecule under another name.
                ? ' — the same composition under a different name'
                : '',
        );
    }

    /** Is any of these severe enough that a client should make it hard to dismiss? */
    public static function isCritical(array $hits): bool
    {
        foreach ($hits as $hit) {
            if (self::rank((string) ($hit['severity'] ?? '')) >= 3) {
                return true;
            }
        }

        return false;
    }

    /** @param array<string, mixed> $allergy */
    private static function matchOf(array $allergy, string $medicineId, string $nameKey, string $compositionKey): ?string
    {
        $allergyMedicine = trim((string) ($allergy['medicine_id'] ?? ''));

        if ($medicineId !== '' && $allergyMedicine !== '' && $allergyMedicine === $medicineId) {
            return 'medicine';
        }

        $key = trim((string) ($allergy['substance_key'] ?? ''));

        if ($key === '') {
            $key = self::key((string) ($allergy['substance'] ?? ''));
        }

        if ($key === '') {
            return null;
        }

        if ($nameKey !== '' && self::overlaps($key, $nameKey)) {
            return 'name';
        }

        if ($compositionKey !== '' && self::overlaps($key, $compositionKey)) {
            return 'composition';
        }

        return null;
    }

    /**
     * Do two normalised names refer to the same thing?
     *
     * Containment either way, on a whole-word boundary. A composition recorded
     * as "amoxicillin clavulanic acid" must match an allergy to
     * "amoxicillin", and "amoxicillin" must match a composition of
     * "amoxicillin trihydrate".
     *
     * The word boundary is what stops "ace" matching "paracetamol", which is
     * the false positive that trains people to ignore the warning.
     */
    private static function overlaps(string $a, string $b): bool
    {
        if ($a === $b) {
            return true;
        }

        foreach ([[$a, $b], [$b, $a]] as [$needle, $haystack]) {
            if (mb_strlen($needle) < 4) {
                // Too short to be safe as a substring. "ace", "sod", "hcl".
                continue;
            }

            if (preg_match('/\b' . preg_quote($needle, '/') . '\b/u', $haystack) === 1) {
                return true;
            }
        }

        return false;
    }

    private static function rank(string $severity): int
    {
        return match (mb_strtolower(trim($severity))) {
            'anaphylaxis' => 4,
            'severe'      => 3,
            'moderate'    => 2,
            'mild'        => 1,
            default       => 2,
        };
    }

    public static function severityLabel(string $severity): string
    {
        return match (mb_strtolower(trim($severity))) {
            'anaphylaxis' => 'Anaphylactic',
            'severe'      => 'Severe',
            'mild'        => 'Mild',
            default       => 'Moderate',
        };
    }
}
