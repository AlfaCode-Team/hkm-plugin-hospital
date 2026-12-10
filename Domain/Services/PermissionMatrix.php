<?php

declare(strict_types=1);

namespace Plugins\Hospital\Domain\Services;

use Plugins\Hospital\Domain\ValueObjects\AccessLevel;
use Plugins\Hospital\Domain\ValueObjects\Grant;
use Plugins\Hospital\Domain\ValueObjects\Role;
use Plugins\Hospital\Domain\ValueObjects\Scope;

/**
 * SRS 3.2, transcribed cell for cell.
 *
 * This table is the ONLY place the matrix is written down. Every route in
 * module.json names a module and a level and gets its answer here, so "every
 * role sees only the screens allowed for it" (9.4, acceptance) is one object to
 * test rather than a judgement repeated in sixty controllers.
 *
 * A module that is not in the table denies everybody. That direction is
 * deliberate: a new feature whose permissions were forgotten is unreachable,
 * which somebody reports on the first day. The other default — unlisted means
 * open — is a feature that silently ships to the whole hospital, which nobody
 * reports at all.
 */
final class PermissionMatrix
{
    /**
     * A = all, C = create/edit, V = view, '' = no access.
     *
     * @var array<string, array<string, string>>
     */
    private const array MATRIX = [
        //                 owner admin cashier triage nurse doctor lab  pharmacy
        'patients'      => ['owner' => 'V', 'admin' => 'A', 'cashier' => 'A', 'triage' => 'V', 'nurse' => 'V', 'doctor' => 'V', 'lab' => 'V', 'pharmacy' => 'V'],
        'visits'        => ['owner' => 'V', 'admin' => 'A', 'cashier' => 'A', 'triage' => 'C', 'nurse' => 'C', 'doctor' => 'C', 'lab' => 'C', 'pharmacy' => 'C'],
        'vitals'        => ['owner' => 'V', 'admin' => 'V', 'cashier' => 'V', 'triage' => 'A', 'nurse' => 'A', 'doctor' => 'V', 'lab' => '',  'pharmacy' => ''],
        'consultations' => ['owner' => 'V', 'admin' => 'V', 'cashier' => '',  'triage' => '',  'nurse' => 'V', 'doctor' => 'A', 'lab' => '',  'pharmacy' => 'V'],
        'lab'           => ['owner' => 'V', 'admin' => 'V', 'cashier' => 'V', 'triage' => '',  'nurse' => 'V', 'doctor' => 'C', 'lab' => 'A', 'pharmacy' => ''],
        'procedures'    => ['owner' => 'V', 'admin' => 'A', 'cashier' => 'V', 'triage' => '',  'nurse' => 'A', 'doctor' => 'C', 'lab' => '',  'pharmacy' => ''],
        // The ward. A doctor admits and discharges; a nurse runs the bed board,
        // the rounds and the drug trolley all day, so nursing is 'A' here while
        // remaining 'C' on procedures — the ward IS the nurse's screen.
        'inpatient'     => ['owner' => 'V', 'admin' => 'A', 'cashier' => 'V', 'triage' => 'V', 'nurse' => 'A', 'doctor' => 'C', 'lab' => '',  'pharmacy' => 'V'],
        'billing'       => ['owner' => 'V', 'admin' => 'A', 'cashier' => 'A', 'triage' => '',  'nurse' => '',  'doctor' => '',  'lab' => '',  'pharmacy' => 'C'],
        // Who pays. The cashier runs it day to day — attaching a card at
        // reception is a C, and only an admin may DECIDE a claim or take a
        // bill back off a payer, because both move money between a company
        // and a patient after the fact.
        // The diary. Reception runs it; a doctor books a review from the
        // consulting room, so they create too. Only an admin edits the rota
        // or decides leave — both are management, not clinical, acts.
        'appointments'  => ['owner' => 'V', 'admin' => 'A', 'cashier' => 'C', 'triage' => 'V', 'nurse' => 'C', 'doctor' => 'C', 'lab' => '',  'pharmacy' => ''],
        'payers'        => ['owner' => 'V', 'admin' => 'A', 'cashier' => 'C', 'triage' => '',  'nurse' => '',  'doctor' => '',  'lab' => '',  'pharmacy' => ''],
        'debts'         => ['owner' => 'V', 'admin' => 'A', 'cashier' => 'A', 'triage' => '',  'nurse' => '',  'doctor' => '',  'lab' => '',  'pharmacy' => ''],
        'stock'         => ['owner' => 'V', 'admin' => 'A', 'cashier' => 'V', 'triage' => '',  'nurse' => '',  'doctor' => 'V', 'lab' => '',  'pharmacy' => 'A'],
        // Buying and the store. The pharmacy runs it — raising orders,
        // booking deliveries in, counting — and only an admin APPROVES:
        // an order is the hospital's money and a stock take posts
        // irreversible adjustments.
        'procurement'   => ['owner' => 'V', 'admin' => 'A', 'cashier' => '',  'triage' => '',  'nurse' => 'V', 'doctor' => '',  'lab' => 'V', 'pharmacy' => 'C'],
        'pos'           => ['owner' => 'V', 'admin' => 'A', 'cashier' => 'C', 'triage' => '',  'nurse' => '',  'doctor' => '',  'lab' => '',  'pharmacy' => 'A'],
        // The accounts office. Nobody clinical, and the cashier only looks:
        // a till reconciles against cash in a drawer (3.3), and the bank
        // reconciles against somebody else's statement. Different job.
        'accounting'    => ['owner' => 'V', 'admin' => 'A', 'cashier' => 'V', 'triage' => '',  'nurse' => '',  'doctor' => '',  'lab' => '',  'pharmacy' => ''],
        'expenses'      => ['owner' => 'V', 'admin' => 'A', 'cashier' => 'C', 'triage' => '',  'nurse' => '',  'doctor' => '',  'lab' => '',  'pharmacy' => ''],
        // The asset register. The pharmacy and the lab look after the
        // machines they use, so they can record a service; buying and
        // retiring equipment is the administrator's.
        'assets'        => ['owner' => 'V', 'admin' => 'A', 'cashier' => '',  'triage' => '',  'nurse' => 'C', 'doctor' => 'V', 'lab' => 'C', 'pharmacy' => 'C'],
        'reports'       => ['owner' => 'A', 'admin' => 'A', 'cashier' => 'V', 'triage' => '',  'nurse' => '',  'doctor' => '',  'lab' => '',  'pharmacy' => 'V'],
        // Asking somebody else first. EVERYBODY may raise a request — the
        // clerk who needs a visit reopened is the one who knows why — and
        // only an administrator decides one. A 'V' here is the right to
        // ask and to see your own; 'A' is the approvals desk.
        'approvals'     => ['owner' => 'A', 'admin' => 'A', 'cashier' => 'V', 'triage' => 'V', 'nurse' => 'V', 'doctor' => 'V', 'lab' => 'V', 'pharmacy' => 'V'],
        'admin'         => ['owner' => 'A', 'admin' => 'A', 'cashier' => '',  'triage' => '',  'nurse' => '',  'doctor' => '',  'lab' => '',  'pharmacy' => ''],
        // Not a row of the printed matrix. Sync is machine-to-machine (SRS 7)
        // and the branch server authenticates with its own key, not a login;
        // the row exists so the admin's "Sync now" button (SYNC-2) has a
        // permission to sit behind.
        'sync'          => ['owner' => 'A', 'admin' => 'A', 'cashier' => '',  'triage' => '',  'nurse' => '',  'doctor' => '',  'lab' => '',  'pharmacy' => ''],
    ];

    /**
     * The two cells the matrix writes in words rather than a letter.
     *
     * @var array<string, array<string, Scope>>
     */
    private const array SCOPES = [
        'reports' => ['cashier' => Scope::OwnShift, 'pharmacy' => Scope::OwnShift],
        'admin'   => ['admin' => Scope::Branch],   // "branch only"
    ];

    /** @return list<string> every module name the matrix knows */
    public static function modules(): array
    {
        return array_keys(self::MATRIX);
    }

    /** What ONE role may do with one module. */
    public static function forRole(Role $role, string $module): Grant
    {
        $row = self::MATRIX[strtolower(trim($module))] ?? null;

        if ($row === null) {
            return Grant::none();
        }

        $level = AccessLevel::parse($row[$role->value] ?? '');

        if ($level === AccessLevel::None) {
            return Grant::none();
        }

        $scope = self::SCOPES[strtolower(trim($module))][$role->value]
            ?? ($role->seesEveryBranch() ? Scope::Global : Scope::Branch);

        return Grant::of($level, $scope);
    }

    /**
     * What a PERSON may do, holding every role they hold (SRS 3.1: "One person
     * can hold more than one role if the Branch Admin allows it").
     *
     * @param list<Role> $roles
     */
    public static function forRoles(array $roles, string $module): Grant
    {
        $grant = Grant::none();

        foreach ($roles as $role) {
            $grant = $grant->widenedBy(self::forRole($role, $module));
        }

        return $grant;
    }

    /**
     * @param list<Role> $roles
     */
    public static function allows(array $roles, string $module, AccessLevel $needed): bool
    {
        return self::forRoles($roles, $module)->allows($needed);
    }

    /**
     * The whole matrix for one person, which is what UI-2 renders: "Left menu
     * showing only the modules allowed for the user's role."
     *
     * Sending it once at login means the client never guesses, and never shows
     * a menu item that answers 403.
     *
     * @param  list<Role> $roles
     * @return array<string, array{level: string, scope: string}>
     */
    public static function describe(array $roles): array
    {
        $out = [];

        foreach (self::modules() as $module) {
            $grant = self::forRoles($roles, $module);

            if ($grant->denied()) {
                continue;
            }

            $out[$module] = ['level' => $grant->level->value, 'scope' => $grant->scope->value];
        }

        return $out;
    }
}
