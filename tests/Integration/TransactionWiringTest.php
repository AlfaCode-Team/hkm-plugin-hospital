<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins\Hospital\Integration;

use AlfacodeTeam\PhpServicePlatform\Kernel\Container\CoreContainer;
use AlfacodeTeam\PhpServicePlatform\Kernel\Container\ModuleContainer;
use AlfacodeTeam\PhpServicePlatform\Kernel\Database\TransactionManager;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\ClockPort;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\DatabasePort;
use AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\ValidationException;
use PHPUnit\Framework\TestCase;
use Plugins\Hospital\Domain\ValueObjects\Role;
use Plugins\Hospital\Application\Context\HospitalContext;
use Plugins\Hospital\Application\Support\UnitOfWork;
use Tests\Unit\Plugins\Hospital\Support\HospitalHarness;
use Plugins\Hospital\Infrastructure\Persistence\Connection;
use Plugins\Hospital\Infrastructure\Persistence\PatientRepository;
use Plugins\Hospital\Provider;
use Tests\Unit\Plugins\Hospital\Support\FixedClock;
use Tests\Unit\Plugins\Hospital\Support\TestDatabase;

/**
 * EVERY WRITE IN THIS MODULE IS ATOMIC ONLY IF ONE CONNECTION CARRIES IT ALL.
 *
 * `UnitOfWork::write()` brackets the work in a `TransactionManager`, and every
 * guarantee the SRS asks for rests on that bracket: 7.3's "a visit and its bill
 * commit together", 6.3's "a number is never reused", SYNC-4's ordered
 * revisions. A transaction, though, belongs to a CONNECTION. Begin it on one
 * handle and write on another and the writes are simply not in it — they commit
 * one by one as they are issued, and a failure half way through leaves the
 * first half behind.
 *
 * That is not hypothetical wiring. The Database plugin publishes the port with
 * `bind()`, not `singleton()`, so in a live request EVERY `make(DatabasePort)`
 * returns a NEW adapter with its own PDO handle. Fourteen repositories asking
 * for one each is fourteen connections, none of them the one the
 * `TransactionManager` holds.
 *
 * {@see HospitalHarness} binds a single shared instance, which is convenient
 * and is exactly why it cannot see this. So this test wires the container the
 * way production wires it — a transient `bind()` over a real second connection
 * — and asserts the module still gets one connection per request.
 */
final class TransactionWiringTest extends TestCase
{
    private TestDatabase $database;

    protected function setUp(): void
    {
        $this->database = TestDatabase::provision('hms_txwiring', [Provider::class]);
    }

    protected function tearDown(): void
    {
        $this->database->destroy();
    }

    public function test_a_second_connection_cannot_see_an_uncommitted_write(): void
    {
        // The premise, measured rather than assumed: two adapters really are
        // two connections. If this ever stops holding, the test below stops
        // proving anything and must be re-read.
        $a = $this->database->newPort();
        $b = $this->database->newPort();

        self::assertNotSame($a, $b);

        $a->beginTransaction();
        $a->execute(
            'INSERT INTO hms_branches (id, code, name, is_active, rev, is_voided, created_at, updated_at)'
            . ' VALUES (:id, :code, :name, :active, :rev, :voided, :now, :now2)',
            [
                'id' => '11111111-1111-4111-8111-111111111111', 'code' => 'TX', 'name' => 'Probe',
                'active' => 1, 'rev' => 1, 'voided' => 0, 'now' => '2026-11-18 10:00:00',
                'now2' => '2026-11-18 10:00:00',
            ],
        );

        $seenOnB = $b->queryOne("SELECT id FROM hms_branches WHERE code = 'TX'");

        $a->rollback();

        self::assertNull($seenOnB, 'the two adapters share a connection, so this test proves nothing');
    }

    public function test_the_module_runs_every_write_on_one_connection(): void
    {
        $container = $this->productionShapedContainer();

        // Resolved the way a service resolves them: separately, through the
        // container, exactly as Provider::register() wires them.
        $work      = $container->makeInScope(UnitOfWork::class, 'hospital.operations');
        $patients  = $container->makeInScope(PatientRepository::class, 'hospital.operations');

        $context = HospitalContext::machine('22222222-2222-4222-8222-222222222222', 'TX', 'probe');

        // A write that fails AFTER a row has been inserted. Under one
        // connection the insert is rolled back with it; under several, the row
        // stays and the hospital has a patient nobody ever finished
        // registering.
        try {
            $work->write($context, 'Probing atomicity', function ($stamp) use ($patients): void {
                $patients->insert([
                    'id'         => '33333333-3333-4333-8333-333333333333',
                    'patient_no' => 'TX-000001',
                    'full_name'  => 'Rollback Probe',
                    'sex'        => 'female',
                    'phone'      => null,
                ], $stamp);

                throw new \DomainException('deliberate');
            });

            self::fail('the write did not fail');
        } catch (\DomainException) {
            // Expected.
        }

        $left = $this->database->port->queryOne(
            'SELECT id FROM hms_patients WHERE patient_no = :no',
            ['no' => 'TX-000001'],
        );

        self::assertNull(
            $left,
            'a failed write left a patient behind: the transaction and the repository are on different connections',
        );
    }

    public function test_every_repository_in_the_request_holds_the_same_connection(): void
    {
        $container = $this->productionShapedContainer();

        // The structural form of the same guarantee, stated where a reader
        // will find it: one request, one Connection, whatever the port
        // binding's lifetime happens to be.
        self::assertSame(
            $container->makeInScope(Connection::class, 'hospital.operations'),
            $container->makeInScope(Connection::class, 'hospital.operations'),
            'the module resolves a fresh connection per repository',
        );

        // And the port underneath is NOT shared, which is what makes the
        // guarantee this module's own work rather than the container's.
        self::assertNotSame(
            $container->make(DatabasePort::class),
            $container->make(DatabasePort::class),
        );
    }

    public function test_a_write_that_succeeds_is_committed(): void
    {
        $container = $this->productionShapedContainer();
        $work      = $container->makeInScope(UnitOfWork::class, 'hospital.operations');
        $patients  = $container->makeInScope(PatientRepository::class, 'hospital.operations');
        $context   = HospitalContext::machine('22222222-2222-4222-8222-222222222222', 'TX', 'probe');

        $work->write($context, 'Probing a commit', function ($stamp) use ($patients): void {
            $patients->insert([
                'id'         => '44444444-4444-4444-8444-444444444444',
                'patient_no' => 'TX-000002',
                'full_name'  => 'Commit Probe',
                'sex'        => 'male',
                'phone'      => null,
            ], $stamp);
        });

        // Read back on a THIRD connection, so only a real commit satisfies it.
        self::assertNotNull(
            $this->database->newPort()->queryOne(
                'SELECT id FROM hms_patients WHERE patient_no = :no',
                ['no' => 'TX-000002'],
            ),
            'a successful write was never committed',
        );
    }

    /**
     * A container wired as the kernel + Database plugin wire one in a real
     * request: `DatabasePort` bound TRANSIENTLY, and `TransactionManager` built
     * the way `OnDemandLoader` builds it.
     */
    private function productionShapedContainer(): ModuleContainer
    {
        $core = new CoreContainer();
        $core->instance(ClockPort::class, new FixedClock('2026-11-18 10:30:00'));

        // What the Database plugin does, verbatim in shape: bind(), not
        // singleton(), so every resolution is a new adapter.
        $core->bind(DatabasePort::class, fn(): DatabasePort => $this->database->newPort());
        $core->singleton(
            TransactionManager::class,
            static fn($c): TransactionManager => new TransactionManager($c->make(DatabasePort::class)),
        );

        $container = new ModuleContainer($core);
        $container->setScope('hospital.operations');

        (new Provider())->register($container);

        return $container;
    }

    /**
     * A validation failure raised INSIDE a transaction keeps its message and
     * its field.
     *
     * Every service in this module reads some of its input inside the
     * transaction that writes it, so a `UnitOfWork` that wrapped a
     * ValidationException turned "Say why. This is recorded in the audit log."
     * into "Recording a referral could not be completed." — no field, nothing
     * actionable, and reading as a system fault for an empty text box.
     */
    public function test_a_validation_failure_inside_a_transaction_keeps_its_message(): void
    {
        $hms     = HospitalHarness::start('hms_txn_validation');
        $doctor  = $hms->user('mukasa', [Role::Doctor]);
        $cashier = $hms->user('nakato', [Role::Cashier]);

        $patient = $hms->patients()->register($cashier, ['full_name' => 'Validation Patient'])['patient'];

        try {
            // `reason` is read by Input::reason() inside the write.
            $hms->clinical()->refer($doctor, [
                'patient_id'    => $patient['id'],
                'facility_name' => 'Somewhere',
            ]);

            self::fail('a referral with no reason must be refused');
        } catch (ValidationException $e) {
            self::assertStringContainsString('Say why', $e->getMessage());
            self::assertArrayHasKey('reason', $e->errors);
        } finally {
            $hms->stop();
        }
    }
}
