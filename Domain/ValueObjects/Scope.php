<?php

declare(strict_types=1);

namespace Plugins\Hospital\Domain\ValueObjects;

/**
 * How WIDE a grant reaches, which the SRS 3.2 matrix states in two cells that
 * are not a letter at all:
 *
 *   Reports and dashboards │ Cashier: "own shift"  Pharmacy: "own shift"
 *   Users, branches…       │ Admin:   "branch only"
 *
 * Those two are the whole reason this type exists. Collapsing them into the
 * letter grid would have made the cashier's reports either invisible (wrong:
 * 8.3 gives the cashier a dashboard) or the whole branch's (wrong, and the kind
 * of wrong nobody notices until a cashier reads the hospital's takings).
 *
 * A scope NARROWS; it never widens. A level of None with any scope is still no
 * access.
 */
enum Scope: string
{
    case Global   = 'global';     // every branch — the Owner, and only the Owner
    case Branch   = 'branch';     // this branch's rows
    case OwnShift = 'own_shift';  // only what this user recorded on this shift

    private function rank(): int
    {
        return match ($this) {
            self::OwnShift => 0,
            self::Branch   => 1,
            self::Global   => 2,
        };
    }

    public function reaches(self $needed): bool
    {
        return $this->rank() >= $needed->rank();
    }
}
