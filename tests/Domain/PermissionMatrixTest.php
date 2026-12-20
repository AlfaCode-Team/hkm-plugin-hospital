<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins\Hospital\Domain;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Plugins\Hospital\Domain\Services\PermissionMatrix;
use Plugins\Hospital\Domain\ValueObjects\AccessLevel;
use Plugins\Hospital\Domain\ValueObjects\Role;
use Plugins\Hospital\Domain\ValueObjects\Scope;

/**
 * SRS 3.2, cell by cell.
 *
 * 9.4's acceptance list contains "Every role sees only the screens allowed for
 * it", and this is where that is proved. The cases below are read straight off
 * the printed matrix; if one of them ever has to change, the document has
 * changed, not the code.
 */
final class PermissionMatrixTest extends TestCase
{
    /** @return list<array{string, string, string}> role, module, expected letter */
    public static function cells(): array
    {
        return [
            // The ones that carry real consequence if they drift.
            ['doctor', 'consultations', 'all'],
            ['doctor', 'lab', 'create'],      // orders tests, does not enter results
            ['lab', 'lab', 'all'],
            ['lab', 'vitals', ''],            // no business in triage's record
            ['cashier', 'patients', 'create'],  // registers and corrects, may NOT merge
            ['records', 'patients', 'all'],      // the office that undoes
            ['cashier', 'pos', 'create'],     // may sell, may NOT void
            ['pharmacy', 'pos', 'all'],
            ['pharmacy', 'stock', 'all'],
            ['pharmacy', 'consultations', 'view'],  // reads the prescription
            ['nurse', 'procedures', 'all'],
            ['nurse', 'vitals', 'all'],
            ['nurse', 'billing', ''],
            ['triage', 'vitals', 'all'],
            ['triage', 'consultations', ''],
            ['admin', 'admin', 'all'],
            ['owner', 'admin', 'all'],
            // The owner and the administrator hold every module outright. The
            // two differ by SCOPE, not level — asserted in full below.
            ['owner', 'billing', 'all'],
            ['owner', 'consultations', 'all'],
            ['doctor', 'admin', ''],
        ];
    }

    #[DataProvider('cells')]
    public function test_each_cell_matches_the_printed_matrix(string $role, string $module, string $expected): void
    {
        $grant = PermissionMatrix::forRole(Role::parse($role), $module);

        self::assertSame($expected, $grant->level->value, sprintf('%s / %s', $role, $module));
    }

    public function test_an_unknown_module_denies_everybody(): void
    {
        // Fail closed. A feature whose permissions were forgotten is
        // unreachable and somebody reports it on the first day; the other
        // default ships it to the whole hospital and nobody reports anything.
        foreach (Role::cases() as $role) {
            self::assertTrue(
                PermissionMatrix::forRole($role, 'a_module_nobody_added')->denied(),
                $role->value . ' reached an unknown module',
            );
        }
    }

    public function test_several_roles_widen_and_never_narrow(): void
    {
        // 3.1: "One person can hold more than one role if the Branch Admin
        // allows it." Holding one must never take away what another gives.
        $doctorOnly = PermissionMatrix::forRoles([Role::Doctor], 'lab');
        $both       = PermissionMatrix::forRoles([Role::Doctor, Role::Lab], 'lab');

        self::assertSame(AccessLevel::Create, $doctorOnly->level);
        self::assertSame(AccessLevel::All, $both->level);

        // And the other way round: adding a weaker role changes nothing.
        $labThenDoctor = PermissionMatrix::forRoles([Role::Lab, Role::Doctor], 'lab');
        self::assertSame(AccessLevel::All, $labThenDoctor->level);
    }

    public function test_the_two_cells_written_in_words_are_scopes(): void
    {
        // "Reports and dashboards │ Cashier: own shift"
        self::assertSame(Scope::OwnShift, PermissionMatrix::forRole(Role::Cashier, 'reports')->scope);
        self::assertSame(Scope::OwnShift, PermissionMatrix::forRole(Role::Pharmacy, 'reports')->scope);

        // "Users, branches, settings │ Admin: branch only"
        self::assertSame(Scope::Branch, PermissionMatrix::forRole(Role::Admin, 'admin')->scope);

        // The owner is the only role that crosses branches (3.1).
        self::assertSame(Scope::Global, PermissionMatrix::forRole(Role::Owner, 'admin')->scope);
    }

    public function test_the_owner_and_the_administrator_hold_every_module(): void
    {
        // The two accounts that run the hospital can finish any job in it.
        // Asserted over EVERY module rather than a sample, because the failure
        // this guards against is a new module added with a thoughtful clinical
        // row and a forgotten owner cell — which reads as "the owner cannot
        // use the feature they paid for" and is reported as a bug, not as a
        // permission.
        foreach (PermissionMatrix::modules() as $module) {
            self::assertSame(
                AccessLevel::All,
                PermissionMatrix::forRole(Role::Owner, $module)->level,
                "owner / {$module}",
            );
            self::assertSame(
                AccessLevel::All,
                PermissionMatrix::forRole(Role::Admin, $module)->level,
                "admin / {$module}",
            );
        }
    }

    public function test_the_owner_and_the_administrator_differ_by_scope_not_level(): void
    {
        // Having widened both to 'A' everywhere, SCOPE is the only thing left
        // telling them apart — so it is the thing worth asserting. The owner
        // sees every branch; the administrator sees the one they are signed in
        // to. Collapse that and the two roles become the same role.
        foreach (PermissionMatrix::modules() as $module) {
            self::assertSame(
                Scope::Global,
                PermissionMatrix::forRole(Role::Owner, $module)->scope,
                "owner / {$module} should reach every branch",
            );
            self::assertSame(
                Scope::Branch,
                PermissionMatrix::forRole(Role::Admin, $module)->scope,
                "admin / {$module} should stop at their own branch",
            );
        }
    }

    public function test_an_owner_who_is_also_a_cashier_still_reads_every_shift(): void
    {
        // Level and scope widen INDEPENDENTLY. A cashier's own-shift limit must
        // not clip the owner's global view just because they share a login.
        $grant = PermissionMatrix::forRoles([Role::Cashier, Role::Owner], 'reports');

        self::assertSame(AccessLevel::All, $grant->level);
        self::assertSame(Scope::Global, $grant->scope);
    }

    public function test_access_levels_are_ordered_by_power(): void
    {
        self::assertTrue(AccessLevel::All->permits(AccessLevel::Create));
        self::assertTrue(AccessLevel::All->permits(AccessLevel::View));
        self::assertTrue(AccessLevel::Create->permits(AccessLevel::View));

        // A C may record; only an A may destroy. A nurse records a dressing;
        // she does not unrecord it.
        self::assertFalse(AccessLevel::Create->permits(AccessLevel::All));
        self::assertFalse(AccessLevel::View->permits(AccessLevel::Create));
        self::assertFalse(AccessLevel::None->permits(AccessLevel::View));
    }

    public function test_describe_lists_only_what_a_person_may_reach(): void
    {
        $menu = PermissionMatrix::describe([Role::Triage]);

        // UI-2: "Left menu showing only the modules allowed for the user's role."
        self::assertArrayHasKey('vitals', $menu);
        self::assertArrayHasKey('visits', $menu);
        self::assertArrayNotHasKey('billing', $menu);
        self::assertArrayNotHasKey('admin', $menu);
        self::assertSame('all', $menu['vitals']['level']);
    }
}
