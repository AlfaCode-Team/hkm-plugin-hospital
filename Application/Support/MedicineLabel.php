<?php

declare(strict_types=1);

namespace Plugins\Hospital\Application\Support;

/**
 * How a medicine is NAMED to a person: "Coartem 20/120mg tablet".
 *
 * Snapshotted onto prescription lines and sale lines at the moment of writing,
 * because a medicine that is renamed or re-strengthed later must not rewrite
 * what a patient was handed last year.
 *
 * It lives here, once, because it was written twice — in
 * {@see \Plugins\Hospital\Application\Services\VisitService} for a prescription
 * line and in {@see \Plugins\Hospital\Application\Services\PharmacyService} for
 * a counter sale — and both copies read
 *
 *     trim(sprintf('%s %s %s', $name, $strength, $form))
 *
 * which `trim` cannot fix: it strips the ENDS. A medicine with no strength
 * recorded — most of them, in a hospital that fills the catalogue in a hurry —
 * came out as "Coartem  tablet" with two spaces, on the prescription, on the
 * dispensing screen, and printed on the receipt. Nobody noticed while the
 * label was only stored; the console's line picker shows it to the attendant.
 */
final readonly class MedicineLabel
{
    /**
     * @param array<string, mixed> $medicine  a catalogue row: name, strength, form
     */
    public static function of(array $medicine): string
    {
        $parts = [
            (string) ($medicine['name'] ?? ''),
            (string) ($medicine['strength'] ?? ''),
            (string) ($medicine['form'] ?? ''),
        ];

        // Only the parts that are THERE, so a missing strength closes up
        // instead of leaving a hole.
        return implode(' ', array_filter(
            array_map(trim(...), $parts),
            static fn(string $part): bool => $part !== '',
        ));
    }
}
