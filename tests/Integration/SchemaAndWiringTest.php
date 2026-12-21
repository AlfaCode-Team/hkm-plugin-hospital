<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins\Hospital\Integration;

use AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\ScopeViolationException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Plugins\Hospital\API\Contracts;
use Plugins\Hospital\Infrastructure\Persistence\PatientRepository;
use Plugins\Hospital\Infrastructure\Persistence\SyncCatalogue;
use Plugins\Hospital\Provider;
use Tests\Unit\Plugins\Hospital\Support\HospitalHarness;

/**
 * The schema the migrations actually produce, and the wiring the Provider
 * actually registers.
 *
 * Both are the class of thing that type-checks perfectly and is still wrong: a
 * column named in SQL that the migration never created, or a contract the
 * routes reference that nothing binds. Neither shows up until a request hits
 * it.
 */
final class SchemaAndWiringTest extends TestCase
{
    private static ?HospitalHarness $harness = null;

    public static function setUpBeforeClass(): void
    {
        self::$harness = HospitalHarness::start('hms_schema');
    }

    public static function tearDownAfterClass(): void
    {
        self::$harness?->stop();
        self::$harness = null;
    }

    /** @return list<array{string}> */
    public static function syncedTables(): array
    {
        return array_map(static fn(string $t): array => [$t], SyncCatalogue::all());
    }

    #[DataProvider('syncedTables')]
    public function test_every_synced_table_carries_the_srs_6_1_columns(string $table): void
    {
        $columns = self::$harness->database->columns($table);

        self::assertNotSame([], $columns, $table . ' does not exist');

        // "Every table has: branch_id, created_at, created_by, updated_at,
        // updated_by, is_voided and a sync version field."
        foreach (['branch_id', 'rev', 'created_at'] as $required) {
            self::assertContains($required, $columns, sprintf('%s is missing %s', $table, $required));
        }

        if (SyncCatalogue::isAppendOnly($table)) {
            // The audit log is the one exception, in the safe direction. 6.2
            // gives it its own shape — `user_id, action, entity, entity_id,
            // details, at` — and nothing ever rewrites a line of it, so it has
            // no updated_* pair and nothing to void. Its actor column is
            // `user_id`, which is the same fact `created_by` records elsewhere.
            self::assertContains('user_id', $columns, 'the audit log must name its actor');
            self::assertNotContains('updated_by', $columns, 'the audit log must not be updatable');
            self::assertNotContains('is_voided', $columns, 'an audit line must not be voidable');

            return;
        }

        foreach (['created_by', 'updated_at', 'updated_by', 'is_voided'] as $required) {
            self::assertContains($required, $columns, sprintf('%s is missing %s', $table, $required));
        }
    }

    public function test_the_tables_that_must_not_sync_are_absent_from_the_catalogue(): void
    {
        // Live sessions, the branch's own number counters and a held POS cart.
        // Each would cause real damage if it crossed: shipped credentials, a
        // receipt number issued twice, somebody else's basket.
        foreach (['hms_sessions', 'hms_number_sequences', 'hms_sync_state', 'hms_pos_carts'] as $table) {
            self::assertFalse(SyncCatalogue::isSynced($table), $table . ' must not sync');
            self::assertNotSame([], self::$harness->database->columns($table), $table . ' should still exist');
        }
    }

    public function test_a_table_outside_the_catalogue_cannot_be_named_in_a_push(): void
    {
        // A push arrives over the network and names its tables. The name cannot
        // be bound as a parameter, so membership of the fixed catalogue is what
        // stands between it and the SQL.
        $this->expectException(\DomainException::class);

        SyncCatalogue::assertSynced('hms_users; DROP TABLE hms_patients');
    }

    /** @return list<array{class-string}> */
    public static function exposedContracts(): array
    {
        return array_map(static fn(string $c): array => [$c], (new Provider())->exposes());
    }

    #[DataProvider('exposedContracts')]
    public function test_every_exposed_contract_resolves_from_outside_the_module(string $contract): void
    {
        // Exactly how a consumer reaches it: through the container, from the
        // kernel scope. A contract accidentally bound with bindInternal() fails
        // here rather than on a live request.
        $service = self::$harness->resolve($contract);

        self::assertInstanceOf($contract, $service);
    }

    public function test_module_json_exposes_exactly_what_the_provider_exposes(): void
    {
        $manifest = json_decode(
            (string) file_get_contents(\dirname(__DIR__, 2) . '/module.json'),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );

        $declared = $manifest['exposes'];
        $actual   = (new Provider())->exposes();

        sort($declared);
        sort($actual);

        // The manifest is what the kernel reads; the method is documentation.
        // They drift the moment a thirteenth contract is added to one of them.
        self::assertSame($actual, $declared);
        self::assertSame($manifest['solves'], (new Provider())->solves());
        self::assertSame($manifest['requires'], (new Provider())->requires());
    }

    public function test_every_route_handler_exists(): void
    {
        $manifest = json_decode(
            (string) file_get_contents(\dirname(__DIR__, 2) . '/module.json'),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );

        $routes = self::routesIn($manifest);

        // Asserted, not assumed. This test used to read `routes[]` alone, and
        // moving the authenticated routes into a `groups[]` entry quietly took
        // it from checking eighty-nine handlers to checking three — still
        // green, and no longer testing anything. A declared count is what makes
        // that kind of silent narrowing fail instead of pass. Raise it when
        // routes are added; never lower it to make a run go green.
        // 252 -> 406 across December 2026: clinical coding (+14), imaging
        // (+16), maternity (+26), theatre (+37), the blood bank (+46) and
        // mobile money (+15, of which one is the provider callback that sits
        // outside the hms.auth group — see test_which_routes_are_public) and
        // HMIS/DHIS2 reporting (+25).
        // 431 -> 432: GET /visits/doctors, so reception can name the doctor a
        // visit is for when it opens one.
        // 432 -> 433: GET /visits/consultation-fees, so the same clerk can pick
        // the consultation being charged for without reading the Services price
        // list, which is the administrator's screen.
        // 433 -> 436: GET /visits/lab-tests, /visits/procedures and
        // /visits/services. The three ordering forms identify catalogue entries
        // by uuid, and `CatalogService::moduleFor()` governs every catalogue
        // with `admin` — which a doctor, a nurse and a cashier all read as the
        // empty string. So each orderable catalogue now has a read gated on the
        // module that ORDERS from it; see `VisitService::orderable()`.
        // 436 -> 437: POST /shifts/extend. "Allow authorized staff to extend the
        // shift" — `admin`/all, because a cashier who could extend their own
        // till could keep a drawer open past every count.
        // 437 -> 439: GET /shifts/open-tills, so the `shift_id` picker can offer
        // tills that are actually extendable, and POST /print-log — PRN-4's
        // "every print is logged", which until now logged only lab results.
        // 439 -> 440: GET /prescriptions/{id}. Dispensing takes `items[]{item_id}`
        // and an item_id is a row on `hms_prescription_items` — a table no read
        // published, so the attendant was asked for an id no screen had shown
        // them. `pos`/view, because reading what is on a prescription is not
        // permission to hand it over; `dispense` still needs all and still
        // re-checks the bill.
        // 440 -> 441: POST /bills/{id}/release. A part-paid bill may be worked
        // on once a deposit is in or an administrator says so, and the approval
        // is a write somebody has to be able to make.
        // 441 -> 440: POST /admin/branches is GONE, and this is the first entry
        // here that takes a route AWAY. Creating a branch is a control-plane act
        // now, not a tenant one: a branch is commissioned with a sync key that a
        // hospital-cs node is built around, and the hospital's own console had
        // no way to express "the platform operator, and nobody in this hospital".
        // `mayRun()` gates on the route's `hms.can:` filter alone, so the owner-
        // only refusal inside AdminService could only ever fire AFTER the screen
        // had drawn the button. The write now lives in hkm-plugin-hospital-platform
        // (HospitalBranchesContract), which reaches in through the tenant
        // connection resolver. AdminService::createBranch() stays — it is still
        // this module's definition of what a branch row is, and this suite builds
        // second branches with it — it is simply no longer reachable over HTTP.
        self::assertCount(440, $routes, 'the manifest no longer declares 440 routes');

        foreach ($routes as $route) {
            [$class, $method] = explode('@', $route['handler']);

            self::assertTrue(class_exists($class), $route['handler'] . ' — no such class');
            self::assertTrue(
                method_exists($class, $method),
                $route['handler'] . ' — no such method',
            );

            // ROUTE_VERIFY_HANDLERS does this at boot in CI only. Here it is
            // unconditional, because a 404 on one of eighty-nine routes is
            // exactly the kind of thing nobody notices until a nurse does.
            $reflection = new \ReflectionMethod($class, $method);
            self::assertTrue($reflection->isPublic(), $route['handler'] . ' is not public');
        }
    }

    /**
     * Every route a manifest declares, however it is nested.
     *
     * `groups[]` is expanded by the kernel at boot, so a route inside one is a
     * route like any other — and anything that reads the manifest itself has to
     * descend, exactly as `GroupExpander` does.
     *
     * @param  array<string, mixed> $source
     * @return list<array<string, mixed>>
     */
    private static function routesIn(array $source): array
    {
        $routes = array_values($source['routes'] ?? []);

        foreach ($source['groups'] ?? [] as $group) {
            $routes = [...$routes, ...self::routesIn($group)];
        }

        return $routes;
    }

    public function test_only_the_three_public_routes_sit_outside_the_auth_group(): void
    {
        $manifest = json_decode(
            (string) file_get_contents(\dirname(__DIR__, 2) . '/module.json'),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );

        // WHICH ROUTES ARE UNAUTHENTICATED IS A SECURITY FACT, so it is stated
        // here rather than left to be inferred by reading eighty-nine entries.
        // Signing in cannot require a session; the two sync endpoints
        // authenticate the BRANCH with its own key (SYNC-10), not a person.
        $public = array_map(
            static fn(array $r): string => $r['method'] . ' ' . $r['path'],
            array_values($manifest['routes']),
        );

        sort($public);

        self::assertSame(
            ['POST /auth/login', 'POST /sync/pull', 'POST /sync/push'],
            $public,
            'a route was added outside the hms.auth group',
        );

        foreach ($manifest['routes'] as $route) {
            self::assertNotContains('hms.auth', $route['filters'] ?? []);
        }

        // And everything else is behind a gate, named once on its group.
        //
        // ── WHY THERE ARE NOW TWO GROUPS AND NOT ONE ────────────────────────
        //
        // This asserted `[['hms.auth']]` — a single group — until mobile money
        // arrived, and the change was made deliberately rather than to get a
        // run green. MTN and Airtel post the result of a collection back to us
        // asynchronously. They have no session and cannot be given one, so the
        // callback CANNOT sit behind `hms.auth`; a second group is the only
        // honest way to say that, and saying it here is the point.
        //
        // What makes it safe is not the group, it is three facts asserted
        // below and in MobileMoneyTest:
        //
        //   1. the route carries its OWN filter, `hms.momo-callback`, which
        //      matches the token in the path against the SHA-256 digest of a
        //      live provider using hash_equals;
        //   2. it carries no `hms.can`, because there is no person to gate —
        //      and a `hms.can` without `hms.auth` fails closed anyway, which is
        //      what AuthoriseStage does when the context is missing;
        //   3. PASSING THE GATE STILL CREDITS NOTHING. The callback body is
        //      stored as a record and believed for nothing; it yields only a
        //      reference, and the money is confirmed by asking the provider
        //      what that reference's status is. A forged callback therefore
        //      cannot mark a bill paid even if the token leaked.
        //
        // A THIRD group appearing here is a new unauthenticated surface and
        // must be argued for in the same terms, not appended to this list.
        self::assertSame([['hms.auth'], ['hms.momo-callback']], array_map(
            static fn(array $g): array => $g['filters'],
            $manifest['groups'],
        ));

        // The non-auth group holds exactly the callback, and nothing has been
        // smuggled in beside it.
        $callbackGroup = $manifest['groups'][1];

        self::assertCount(1, $callbackGroup['routes']);
        self::assertSame('POST', $callbackGroup['routes'][0]['method']);
        self::assertSame('/momo/callback/{token:alphanum}', $callbackGroup['routes'][0]['path']);

        // No `hms.can` on it, on the route or on the group: there is no person
        // to authorise, and naming one would be a gate that always refuses.
        foreach ($callbackGroup['routes'] as $route) {
            foreach ($route['filters'] ?? [] as $filter) {
                self::assertStringStartsNotWith('hms.can', $filter);
            }
        }
    }

    public function test_a_repository_cannot_be_reached_from_outside_the_module(): void
    {
        // This is what keeps patient data behind the permission matrix rather
        // than one make() away from it.
        $this->expectException(ScopeViolationException::class);

        self::$harness->container->make(PatientRepository::class);
    }

    public function test_the_module_owns_one_domain(): void
    {
        self::assertSame('hospital.operations', (new Provider())->solves());

        // `http.client` is deliberately NOT a requirement anywhere — not on the
        // module and not on a route either. A route's `requires[]` is validated
        // at BOOT, so naming a domain no installed plugin solves fails the whole
        // application's start-up; it narrows a request's dependency graph and
        // cannot soften a dependency. POST /sync/now takes the port as a
        // nullable constructor argument instead and refuses, in words, when it
        // is absent.
        self::assertSame(['database.management'], (new Provider())->requires());
    }

    public function test_the_twelve_contracts_are_all_interfaces_under_api_contracts(): void
    {
        foreach ((new Provider())->exposes() as $contract) {
            self::assertTrue(interface_exists($contract), $contract);
            self::assertStringStartsWith(
                'Plugins\\Hospital\\API\\Contracts\\',
                $contract,
                'a published contract must live in API/Contracts/',
            );
        }

        self::assertContains(Contracts\BillingServiceContract::class, (new Provider())->exposes());
    }
}
