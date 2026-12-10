<?php

declare(strict_types=1);

namespace Plugins\Hospital\Domain\Services;

use Plugins\Hospital\Domain\ValueObjects\Role;
use Plugins\Hospital\Domain\ValueObjects\VisitStatus;

/**
 * SRS 4.2: who moves a visit forward, and where it may go.
 *
 * Two rules sit in tension here and both are in the document:
 *
 *   "Each status change is logged with user and time."  — so the path matters;
 *   "A receptionist can manually send a patient to any queue at any time."
 *
 * The second is not an exception to be worked around. A hospital is not a state
 * machine, and the receptionist is the person who knows the lab closed early or
 * that this patient must see the doctor now. So the graph below describes the
 * NORMAL path, and {@see mayMove()} lets a receptionist (and an admin) step
 * outside it — while still refusing the two moves that would corrupt data
 * rather than merely reorder a day: reopening a finished visit, and moving one
 * that was cancelled.
 */
final class VisitTransition
{
    /**
     * The ordinary onward moves, per 4.2's "Who moves it forward" column.
     *
     * @var array<string, list<string>>
     */
    private const array ONWARD = [
        'registered'       => ['waiting_triage', 'waiting_doctor', 'waiting_lab', 'cancelled'],
        'waiting_triage'   => ['waiting_doctor', 'cancelled'],
        'waiting_doctor'   => ['in_consultation', 'cancelled'],
        'in_consultation'  => ['waiting_lab', 'waiting_payment', 'waiting_pharmacy', 'closed', 'cancelled'],
        'waiting_lab'      => ['lab_done', 'cancelled'],
        'lab_done'         => ['in_consultation', 'waiting_doctor', 'waiting_payment', 'cancelled'],
        'waiting_payment'  => ['waiting_pharmacy', 'closed', 'cancelled'],
        'waiting_pharmacy' => ['closed', 'cancelled'],
        'closed'           => [],
        'cancelled'        => [],
    ];

    /**
     * The role the SRS names as moving a visit OUT of each status. Held for the
     * audit trail and for explaining a refusal in words a user understands —
     * enforcement itself is the permission matrix's job, not this table's.
     *
     * @var array<string, string>
     */
    private const array OWNER = [
        'registered'       => 'the receptionist',
        'waiting_triage'   => 'the triage nurse',
        'waiting_doctor'   => 'the doctor',
        'in_consultation'  => 'the doctor',
        'waiting_lab'      => 'the lab technician',
        'lab_done'         => 'the doctor',
        'waiting_payment'  => 'the cashier',
        'waiting_pharmacy' => 'the cashier',
    ];

    public static function isOnward(VisitStatus $from, VisitStatus $to): bool
    {
        return \in_array($to->value, self::ONWARD[$from->value] ?? [], true);
    }

    /**
     * May this person make this move?
     *
     * @param list<Role> $roles
     */
    public static function mayMove(VisitStatus $from, VisitStatus $to, array $roles): bool
    {
        if ($from === $to) {
            return false;
        }

        // A finished visit stays finished. Its bill is settled or written off
        // and its receipts are printed; reopening it would put new charges
        // behind a receipt the patient is already holding. Corrections are made
        // the way FR-9.8 says: void with a reason, and issue a new one.
        if ($from->isFinal()) {
            return false;
        }

        if (self::isOnward($from, $to)) {
            return true;
        }

        return self::mayOverride($roles);
    }

    /** 4.2: the receptionist's manual send, and an admin's cancel. */
    public static function mayOverride(array $roles): bool
    {
        foreach ($roles as $role) {
            if ($role === Role::Cashier || $role->isAdministrative()) {
                return true;
            }
        }

        return false;
    }

    /** Why a refused move was refused, in a sentence a receptionist can act on. */
    public static function explain(VisitStatus $from, VisitStatus $to): string
    {
        if ($from === $to) {
            return sprintf('This visit is already %s.', $from->label());
        }

        if ($from->isFinal()) {
            return sprintf(
                'This visit is %s and cannot be reopened. Register a new visit for the patient instead.',
                $from->label(),
            );
        }

        return sprintf(
            'A visit at "%s" normally moves to %s, and only %s or an administrator may send it to "%s".',
            $from->label(),
            self::readable(self::ONWARD[$from->value] ?? []),
            self::OWNER[$from->value] ?? 'the department holding it',
            $to->label(),
        );
    }

    /** @param list<string> $statuses */
    private static function readable(array $statuses): string
    {
        $labels = array_map(
            static fn(string $s): string => '"' . VisitStatus::from($s)->label() . '"',
            $statuses,
        );

        if ($labels === []) {
            return 'nowhere';
        }

        if (\count($labels) === 1) {
            return $labels[0];
        }

        $last = array_pop($labels);

        return implode(', ', $labels) . ' or ' . $last;
    }
}
