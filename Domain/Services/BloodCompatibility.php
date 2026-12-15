<?php

declare(strict_types=1);

namespace Plugins\Hospital\Domain\Services;

use Plugins\Hospital\Domain\ValueObjects\BloodComponent;

/**
 * The ABO and Rh rules a crossmatch is checked against.
 *
 * A bench crossmatch is a physical test, and a technician can record
 * "compatible" against a unit the rules forbid — a mis-keyed group, a unit
 * scanned against the wrong patient. This class is the arithmetic that refuses
 * that record before it reaches the database. It does not replace the
 * crossmatch; it stops the one case where the bench result contradicts the
 * blood groups.
 *
 * Groups are 'O', 'A', 'B', 'AB'. Rh is 'pos' or 'neg'.
 *
 * Red cells: the donor's red cells must not carry an antigen the recipient's
 * antibodies attack. Plasma (and so platelets and cryoprecipitate, which this
 * system checks with the plasma rule): the donor's antibodies must not attack
 * the recipient's red cells. The two are mirror images, which is why AB is the
 * universal red-cell donor and the universal plasma recipient.
 */
final class BloodCompatibility
{
    /**
     * @return ?string the refusal in words, or null when the rules allow it
     */
    public static function check(
        BloodComponent $component,
        string $unitGroup,
        string $unitRh,
        string $recipientGroup,
        string $recipientRh,
    ): ?string {
        $unitGroup      = strtoupper(trim($unitGroup));
        $recipientGroup = strtoupper(trim($recipientGroup));

        if ($component->carriesRedCells()) {
            if (!self::redCellsGroupOk($unitGroup, $recipientGroup)) {
                return sprintf('%s blood cannot go to a group %s patient.', $unitGroup, $recipientGroup);
            }

            if (strtolower($unitRh) === 'pos' && strtolower($recipientRh) === 'neg') {
                return 'An Rh-positive unit cannot go to an Rh-negative patient.';
            }

            return null;
        }

        if (!self::plasmaOk($unitGroup, $recipientGroup)) {
            return sprintf('Group %s plasma cannot go to a group %s patient.', $unitGroup, $recipientGroup);
        }

        return null;
    }

    public static function redCellsGroupOk(string $unitGroup, string $recipientGroup): bool
    {
        return match ($recipientGroup) {
            'AB'    => true,
            'A'     => \in_array($unitGroup, ['O', 'A'], true),
            'B'     => \in_array($unitGroup, ['O', 'B'], true),
            'O'     => $unitGroup === 'O',
            default => false,
        };
    }

    public static function plasmaOk(string $unitGroup, string $recipientGroup): bool
    {
        return match ($unitGroup) {
            'AB'    => true,
            // A plasma carries anti-B; B plasma anti-A; O plasma both.
            'A'     => \in_array($recipientGroup, ['O', 'A'], true),
            'B'     => \in_array($recipientGroup, ['O', 'B'], true),
            'O'     => $recipientGroup === 'O',
            default => false,
        };
    }
}
