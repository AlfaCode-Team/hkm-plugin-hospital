<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins\Hospital\Support;

use AlfacodeTeam\PhpServicePlatform\Kernel\Container\CoreContainer;
use AlfacodeTeam\PhpServicePlatform\Kernel\Container\ModuleContainer;
use AlfacodeTeam\PhpServicePlatform\Kernel\Database\TransactionManager;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\ClockPort;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\DatabasePort;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\EncryptionPort;
use Plugins\Hospital\API\Contracts\AccountingServiceContract;
use Plugins\Hospital\API\Contracts\AdminServiceContract;
use Plugins\Hospital\API\Contracts\ApprovalServiceContract;
use Plugins\Hospital\API\Contracts\AssetServiceContract;
use Plugins\Hospital\API\Contracts\AuthServiceContract;
use Plugins\Hospital\API\Contracts\CommsServiceContract;
use Plugins\Hospital\API\Contracts\BillingServiceContract;
use Plugins\Hospital\API\Contracts\CatalogServiceContract;
use Plugins\Hospital\API\Contracts\ClinicalServiceContract;
use Plugins\Hospital\API\Contracts\InpatientServiceContract;
use Plugins\Hospital\API\Contracts\LabServiceContract;
use Plugins\Hospital\API\Contracts\PackageServiceContract;
use Plugins\Hospital\API\Contracts\PatientServiceContract;
use Plugins\Hospital\API\Contracts\PayerServiceContract;
use Plugins\Hospital\API\Contracts\ProcurementServiceContract;
use Plugins\Hospital\API\Contracts\PharmacyServiceContract;
use Plugins\Hospital\API\Contracts\ReportServiceContract;
use Plugins\Hospital\API\Contracts\ScheduleServiceContract;
use Plugins\Hospital\API\Contracts\ShiftServiceContract;
use Plugins\Hospital\API\Contracts\StockServiceContract;
use Plugins\Hospital\API\Contracts\SyncServiceContract;
use Plugins\Hospital\API\Contracts\VisitServiceContract;
use Plugins\Hospital\Application\Context\HospitalContext;
use Plugins\Hospital\Application\Context\WriteStamp;
use Plugins\Hospital\Domain\ValueObjects\Role;
use Plugins\Hospital\Domain\ValueObjects\Uuid;
use Plugins\Hospital\Infrastructure\Persistence\BranchRepository;
use Plugins\Hospital\Infrastructure\Persistence\SequenceRepository;
use Plugins\Hospital\Infrastructure\Persistence\UserRepository;
use Plugins\Hospital\Provider;

/**
 * A working hospital, on a throwaway database.
 *
 * Built THROUGH THE REAL PROVIDER and a real {@see ModuleContainer}, not by
 * `new`-ing the services by hand. That is deliberate: wiring is exactly the
 * kind of thing that type-checks perfectly and is still wrong, and a harness
 * that constructed the services itself would prove the services work while the
 * application that uses them cannot resolve one of them.
 *
 * It also means the scope rules are live here. A test that reaches for a
 * repository gets the ScopeViolationException a consumer would get.
 */
final class HospitalHarness
{
    /** The password every seeded user is given. */
    public const string PASSWORD = 'correct horse battery';

    private function __construct(
        public readonly TestDatabase $database,
        public readonly ModuleContainer $container,
        public readonly FixedClock $clock,
        public readonly string $branchId,
        public readonly string $branchCode,
        public readonly HospitalContext $owner,
    ) {
    }

    /**
     * A node with NOTHING seeded — no branch, no users.
     *
     * This is what a cloud looks like before its first branch reports in, and
     * it is the only honest way to test a push: a cloud pre-seeded with its own
     * branch `RS` and its own `owner` would collide with the branch's on the
     * unique indexes, and the test would be measuring the fixture rather than
     * the sync.
     */
    public static function startEmpty(string $label, string $at = '2026-11-18 10:30:00'): self
    {
        return self::start($label, $at, seed: false);
    }

    /**
     * @param string $label short [a-z0-9_] suite name, so a stray database says
     *                      which run left it behind
     */
    public static function start(string $label, string $at = '2026-11-18 10:30:00', bool $seed = true): self
    {
        $database = TestDatabase::provision($label, [Provider::class]);
        $clock    = new FixedClock($at);

        $core = new CoreContainer();
        $core->instance(ClockPort::class, $clock);

        // BOUND TRANSIENTLY, ON PURPOSE — this mirrors the Database plugin,
        // which publishes the port with `bind()` and so hands out a new
        // adapter, with its own PDO handle, on every resolution. A harness
        // that binds one shared instance makes every write look atomic
        // whether the module shares a connection or not, which is precisely
        // the defect it would then be unable to see. The module's own
        // `Connection` holder is what makes one request one connection; this
        // binding is what proves it, in every test in the suite.
        $core->bind(DatabasePort::class, static fn(): DatabasePort => $database->newPort());

        // THE ENCRYPTER IS A CORE PORT HERE BECAUSE IT IS ONE IN PRODUCTION.
        // `app/bootstrap/app.php` binds EncryptionPort unconditionally, and
        // MobileMoneyService requires it rather than accepting null: the
        // provider's API secret is stored through it, and an optional
        // encrypter is a plaintext fallback waiting to be taken.
        //
        // The real implementation is `Plugins\Crypto\Infrastructure\AesEncrypter`,
        // which this plugin cannot depend on from its own test suite, so the
        // fake stands in. It is NOT encryption and does not pretend to be —
        // see the note on the class — it is reversible with a visible marker,
        // which is what makes "the column does not hold the plaintext"
        // assertable at all.
        $core->instance(EncryptionPort::class, new FakeEncryption());

        // The kernel's own TransactionManager, wired the way OnDemandLoader
        // wires it: from a SEPARATE resolution of the port. The module does
        // not use it — it builds its own over its own connection — and it is
        // bound here so the shape a live request has is the shape tests have.
        $core->singleton(
            TransactionManager::class,
            static fn($c): TransactionManager => new TransactionManager($c->make(DatabasePort::class)),
        );

        $container = new ModuleContainer($core);
        $container->setScope('hospital.operations');

        (new Provider())->register($container);

        // The branch and its first administrator, which every other call needs:
        // 6.3 cannot mint a patient number without a branch code, and 3.2
        // refuses everything to a user with no roles.
        $branchId   = Uuid::v4()->value;
        $branchCode = 'RS';

        if (!$seed) {
            // An empty node still needs a machine identity to receive a push
            // with, and that identity is the Owner — a cross-branch write is
            // exactly what receiving is.
            return new self(
                $database,
                $container,
                $clock,
                $branchId,
                $branchCode,
                HospitalContext::machine($branchId, $branchCode, 'cloud'),
            );
        }

        $stamp = WriteStamp::of($branchId, null, 'test', $clock->now(), 1);

        /** @var BranchRepository $branches */
        $branches = $container->makeInScope(BranchRepository::class, 'hospital.operations');
        $branches->insert([
            'id'        => $branchId,
            'code'      => $branchCode,
            'name'      => 'Red Sea — Main',
            'address'   => 'Kampala',
            'phone'     => '+256700000000',
            'is_active' => 1,
        ], $stamp);

        /** @var SequenceRepository $sequences */
        $sequences = $container->makeInScope(SequenceRepository::class, 'hospital.operations');
        // Claim revision 1 so the branch row above and the module's own first
        // write do not both believe they are revision 1.
        $sequences->nextRevision($branchId, $clock->now()->format('Y-m-d H:i:s'));

        $owner = self::seedUser($container, $branchId, $branchCode, 'owner', [Role::Owner], $stamp);

        return new self($database, $container, $clock, $branchId, $branchCode, $owner);
    }

    /**
     * Another member of staff, with whatever roles the test needs.
     *
     * @param list<Role> $roles
     */
    public function user(string $username, array $roles): HospitalContext
    {
        $stamp = WriteStamp::of(
            $this->branchId,
            null,
            'test',
            $this->clock->now(),
            $this->makeInScope(SequenceRepository::class)->nextRevision(
                $this->branchId,
                $this->clock->now()->format('Y-m-d H:i:s'),
            ),
        );

        return self::seedUser($this->container, $this->branchId, $this->branchCode, $username, $roles, $stamp);
    }

    /** @param list<Role> $roles */
    private static function seedUser(
        ModuleContainer $container,
        string $branchId,
        string $branchCode,
        string $username,
        array $roles,
        WriteStamp $stamp,
    ): HospitalContext {
        $userId = Uuid::v4()->value;

        /** @var UserRepository $users */
        $users = $container->makeInScope(UserRepository::class, 'hospital.operations');

        $users->insert([
            'id'                   => $userId,
            'branch_id'            => $branchId,
            'username'             => $username,
            // The password every seeded user has, so an auth test can sign in.
            //
            // Hashed at the LOWEST bcrypt cost, not the production default.
            // PASSWORD_DEFAULT is cost 12 — about 0.35s per hash on this
            // hardware — and a suite that seeds six users per test spends more
            // time hashing than testing. password_verify() reads the cost from
            // the hash, so sign-in still works exactly as it does in
            // production; only the seeding is cheap.
            'password_hash'        => password_hash(self::PASSWORD, PASSWORD_BCRYPT, ['cost' => 4]),
            'full_name'            => ucfirst($username) . ' Test',
            'phone'                => null,
            'is_active'            => 1,
            'failed_attempts'      => 0,
            'locked_until'         => null,
            'last_login_at'        => null,
            'must_change_password' => 0,
        ], $stamp);

        $users->replaceRoles(
            $userId,
            array_map(static fn(Role $r): array => ['id' => Uuid::v4()->value, 'role' => $r->value], $roles),
            $stamp,
        );

        return HospitalContext::of(
            userId:     $userId,
            username:   $username,
            fullName:   ucfirst($username) . ' Test',
            branchId:   $branchId,
            branchCode: $branchCode,
            roles:      $roles,
            deviceId:   'test',
        );
    }

    public function auth(): AuthServiceContract           { return $this->resolve(AuthServiceContract::class); }
    public function patients(): PatientServiceContract    { return $this->resolve(PatientServiceContract::class); }
    public function visits(): VisitServiceContract        { return $this->resolve(VisitServiceContract::class); }
    public function lab(): LabServiceContract             { return $this->resolve(LabServiceContract::class); }
    public function catalog(): CatalogServiceContract     { return $this->resolve(CatalogServiceContract::class); }
    public function stock(): StockServiceContract         { return $this->resolve(StockServiceContract::class); }
    public function pharmacy(): PharmacyServiceContract   { return $this->resolve(PharmacyServiceContract::class); }
    public function billing(): BillingServiceContract     { return $this->resolve(BillingServiceContract::class); }
    public function shifts(): ShiftServiceContract        { return $this->resolve(ShiftServiceContract::class); }
    public function reports(): ReportServiceContract      { return $this->resolve(ReportServiceContract::class); }
    public function admin(): AdminServiceContract         { return $this->resolve(AdminServiceContract::class); }
    public function sync(): SyncServiceContract           { return $this->resolve(SyncServiceContract::class); }
    public function inpatient(): InpatientServiceContract { return $this->resolve(InpatientServiceContract::class); }
    public function payers(): PayerServiceContract        { return $this->resolve(PayerServiceContract::class); }
    public function schedule(): ScheduleServiceContract   { return $this->resolve(ScheduleServiceContract::class); }
    public function procurement(): ProcurementServiceContract { return $this->resolve(ProcurementServiceContract::class); }
    public function accounting(): AccountingServiceContract   { return $this->resolve(AccountingServiceContract::class); }
    public function approvals(): ApprovalServiceContract      { return $this->resolve(ApprovalServiceContract::class); }
    public function clinical(): ClinicalServiceContract       { return $this->resolve(ClinicalServiceContract::class); }
    public function packagesOf(): PackageServiceContract      { return $this->resolve(PackageServiceContract::class); }
    public function comms(): CommsServiceContract             { return $this->resolve(CommsServiceContract::class); }
    public function assetsOf(): AssetServiceContract          { return $this->resolve(AssetServiceContract::class); }

    /**
     * Resolve a published contract the way a consumer would — from outside the
     * module's scope, so a contract accidentally bound with bindInternal()
     * fails here rather than in production.
     *
     * @template T
     * @param  class-string<T> $contract
     * @return T
     */
    public function resolve(string $contract): object
    {
        return $this->container->make($contract);
    }

    /**
     * Resolve an INTERNAL binding, as the module itself would. Only for a test
     * that needs to look at a row directly.
     *
     * @template T
     * @param  class-string<T> $class
     * @return T
     */
    public function makeInScope(string $class): object
    {
        return $this->container->makeInScope($class, 'hospital.operations');
    }

    /** @return list<array<string, mixed>> */
    public function rows(string $sql, array $params = []): array
    {
        return $this->database->port->query($sql, $params);
    }

    /**
     * Write straight to the database, around every service.
     *
     * For setting up a state the services cannot reach from outside — ageing a
     * row past an expiry a fixed clock will never cross, say. Not for arranging
     * ordinary fixtures: a test that inserts its own rows stops proving that the
     * code which normally writes them writes them correctly.
     *
     * @param  array<string, mixed> $params
     * @return int rows affected
     */
    public function execute(string $sql, array $params = []): int
    {
        return $this->database->port->execute($sql, $params);
    }

    public function stop(): void
    {
        $this->database->destroy();
    }
}
