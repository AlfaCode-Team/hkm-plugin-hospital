<?php

declare(strict_types=1);

namespace Plugins\Hospital;

use AlfacodeTeam\PhpServicePlatform\Kernel\Container\ModuleContainer;
use AlfacodeTeam\PhpServicePlatform\Kernel\Contracts\ModuleContract;
use AlfacodeTeam\PhpServicePlatform\Kernel\Database\TransactionManager;
use AlfacodeTeam\PhpServicePlatform\Kernel\Events\EventBus;
use AlfacodeTeam\PhpServicePlatform\Kernel\Pipelines\Cli\CliPipeline;
use AlfacodeTeam\PhpServicePlatform\Kernel\Pipelines\Http\HttpPipeline;
use AlfacodeTeam\PhpServicePlatform\Kernel\Pipelines\Worker\WorkerPipeline;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\ClockPort;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\DatabasePort;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\HttpClientPort;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\SystemClock;
use Plugins\Hospital\API\Contracts\AccountingServiceContract;
use Plugins\Hospital\API\Contracts\AdminServiceContract;
use Plugins\Hospital\API\Contracts\ApprovalServiceContract;
use Plugins\Hospital\API\Contracts\AssetServiceContract;
use Plugins\Hospital\API\Contracts\AuthServiceContract;
use Plugins\Hospital\API\Contracts\BillingServiceContract;
use Plugins\Hospital\API\Contracts\CatalogServiceContract;
use Plugins\Hospital\API\Contracts\CommsServiceContract;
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
use Plugins\Hospital\Application\Services\AccountingService;
use Plugins\Hospital\Application\Services\AdminService;
use Plugins\Hospital\Application\Services\ApprovalService;
use Plugins\Hospital\Application\Services\AssetService;
use Plugins\Hospital\Application\Services\AuthService;
use Plugins\Hospital\Application\Services\BillingService;
use Plugins\Hospital\Application\Services\CatalogService;
use Plugins\Hospital\Application\Services\CommsService;
use Plugins\Hospital\Application\Services\ClinicalService;
use Plugins\Hospital\Application\Services\InpatientService;
use Plugins\Hospital\Application\Services\LabService;
use Plugins\Hospital\Application\Services\PackageService;
use Plugins\Hospital\Application\Services\PatientService;
use Plugins\Hospital\Application\Services\PayerService;
use Plugins\Hospital\Application\Services\ProcurementService;
use Plugins\Hospital\Application\Services\PharmacyService;
use Plugins\Hospital\Application\Services\ReportService;
use Plugins\Hospital\Application\Services\ScheduleService;
use Plugins\Hospital\Application\Services\ShiftService;
use Plugins\Hospital\Application\Services\StockService;
use Plugins\Hospital\Application\Services\SyncService;
use Plugins\Hospital\Application\Services\VisitService;
use Plugins\Hospital\Application\Support\AuditTrail;
use Plugins\Hospital\Application\Support\UnitOfWork;
use Plugins\Hospital\Infrastructure\Http\Controllers;
use Plugins\Hospital\Infrastructure\Http\Stages\AuthenticateStage;
use Plugins\Hospital\Infrastructure\Http\Stages\AuthoriseStage;
use Plugins\Hospital\Infrastructure\Http\Stages\SyncKeyStage;
use Plugins\Hospital\Infrastructure\Persistence\AccountingRepository;
use Plugins\Hospital\Infrastructure\Persistence\ApprovalRepository;
use Plugins\Hospital\Infrastructure\Persistence\AssetRepository;
use Plugins\Hospital\Infrastructure\Persistence\AuditRepository;
use Plugins\Hospital\Infrastructure\Persistence\BillingRepository;
use Plugins\Hospital\Infrastructure\Persistence\BranchRepository;
use Plugins\Hospital\Infrastructure\Persistence\CatalogRepository;
use Plugins\Hospital\Infrastructure\Persistence\ClinicalRepository;
use Plugins\Hospital\Infrastructure\Persistence\CommsRepository;
use Plugins\Hospital\Infrastructure\Persistence\Connection;
use Plugins\Hospital\Infrastructure\Persistence\InpatientRepository;
use Plugins\Hospital\Infrastructure\Persistence\OrderRepository;
use Plugins\Hospital\Infrastructure\Persistence\PackageRepository;
use Plugins\Hospital\Infrastructure\Persistence\PatientRepository;
use Plugins\Hospital\Infrastructure\Persistence\PayerRepository;
use Plugins\Hospital\Infrastructure\Persistence\ProcurementRepository;
use Plugins\Hospital\Infrastructure\Persistence\ReportRepository;
use Plugins\Hospital\Infrastructure\Persistence\ScheduleRepository;
use Plugins\Hospital\Infrastructure\Persistence\SequenceRepository;
use Plugins\Hospital\Infrastructure\Persistence\SettingsRepository;
use Plugins\Hospital\Infrastructure\Persistence\ShiftRepository;
use Plugins\Hospital\Infrastructure\Persistence\StockRepository;
use Plugins\Hospital\Infrastructure\Persistence\SyncRepository;
use Plugins\Hospital\Infrastructure\Persistence\UserRepository;
use Plugins\Hospital\Infrastructure\Persistence\VisitRepository;
use Plugins\Hospital\Infrastructure\Printing\DocumentBuilder;

/**
 * Red Sea Specialized Medical Service — the v1 hospital management system.
 *
 * Owns `hospital.operations`: one bounded context, because a visit's bill
 * reaches across triage, the laboratory, nursing and the pharmacy, and those
 * four writes have to commit together or not at all (7.3). Splitting them into
 * separate modules would turn one transaction into four that can each
 * half-succeed.
 *
 * EVERY BINDING IS PER REQUEST, AGAINST THE REQUEST'S OWN `DatabasePort`.
 * Nothing here is an application-lifetime singleton holding a connection — on a
 * tenanted host that is how one hospital's request gets served from another's
 * database, and under OpenSwoole it is how state leaks between requests.
 *
 * THE REPOSITORIES ARE INTERNAL. A consumer reaches this module through the
 * twenty-two published contracts in `API/Contracts/` and cannot resolve a
 * repository at all — the container throws. That is what keeps patient data
 * behind the permission matrix rather than one `make()` away from it.
 */
final class Provider implements ModuleContract
{
    public function solves(): string
    {
        return 'hospital.operations';
    }

    /**
     * @return list<string>
     *
     * `http.client` is deliberately absent, and it is NOT declared on the
     * `/sync/now` route either. The kernel validates a route's `requires[]`
     * against the registered modules AT BOOT, so naming it there does not
     * make it optional — it makes the whole application refuse to start on
     * any deployment without the HttpClient plugin. Measured: boot fails at
     * CompileRouteManifestStage with "requires unknown module domain
     * [http.client]".
     *
     * So the dependency is expressed the only way that is actually optional:
     * {@see SyncService} takes a nullable `HttpClientPort`, resolved from the
     * container when something has bound one, and says so plainly when asked
     * to dial out without it. A branch the cloud polls — or a single-site
     * hospital still in phases 1 to 3 of 9.3 — installs no HTTP client and
     * boots perfectly well.
     */
    public function requires(): array
    {
        return ['database.management'];
    }

    /** @return list<class-string> */
    public function exposes(): array
    {
        return [
            AuthServiceContract::class,
            PatientServiceContract::class,
            VisitServiceContract::class,
            LabServiceContract::class,
            CatalogServiceContract::class,
            StockServiceContract::class,
            PharmacyServiceContract::class,
            BillingServiceContract::class,
            ShiftServiceContract::class,
            ReportServiceContract::class,
            AdminServiceContract::class,
            SyncServiceContract::class,
            InpatientServiceContract::class,
            PayerServiceContract::class,
            ScheduleServiceContract::class,
            ProcurementServiceContract::class,
            AccountingServiceContract::class,
            ApprovalServiceContract::class,
            ClinicalServiceContract::class,
            PackageServiceContract::class,
            CommsServiceContract::class,
            AssetServiceContract::class,
        ];
    }

    public function register(ModuleContainer $container): void
    {
        $this->registerRepositories($container);
        $this->registerSupport($container);
        $this->registerServices($container);
        $this->registerControllers($container);
    }

    public function boot(HttpPipeline $http, CliPipeline $cli, WorkerPipeline $worker, EventBus $events): void
    {
        // The three route filters this module publishes. They are declared on
        // routes in module.json and run at `after.load` — the first moment this
        // module's own repositories exist, which is why authentication is a
        // filter here and not a kernel SecurityLayer.
        //
        // Registered as filters ONLY, never also as global hooks: the kernel
        // would run them twice, and an authenticating stage running twice
        // slides the idle window twice per request.
        $http->filter('hms.auth', AuthenticateStage::class);
        $http->filter('hms.can', AuthoriseStage::class);
        $http->filter('hms.sync-key', SyncKeyStage::class);
    }

    private function registerRepositories(ModuleContainer $container): void
    {
        // Resolved once and shared for the rest of the request: `bindInternal`
        // is a singleton within the request, so one of these is one connection.
        $container->bindInternal(
            Connection::class,
            static fn($c): Connection => new Connection($c->make(DatabasePort::class)),
        );

        foreach ([
            BranchRepository::class,
            UserRepository::class,
            SettingsRepository::class,
            SequenceRepository::class,
            AuditRepository::class,
            PatientRepository::class,
            VisitRepository::class,
            CatalogRepository::class,
            OrderRepository::class,
            StockRepository::class,
            BillingRepository::class,
            ShiftRepository::class,
            ReportRepository::class,
            SyncRepository::class,
            InpatientRepository::class,
            PayerRepository::class,
            ScheduleRepository::class,
            ProcurementRepository::class,
            AccountingRepository::class,
            ApprovalRepository::class,
            ClinicalRepository::class,
            PackageRepository::class,
            CommsRepository::class,
            AssetRepository::class,
        ] as $repository) {
            // Internal: a repository is this module's business and nobody
            // else's. Resolving one from another scope throws
            // ScopeViolationException, which is the rule being enforced rather
            // than merely documented.
            $container->bindInternal(
                $repository,
                // Connection, not DatabasePort: one handle for the whole
                // request, so a transaction actually covers the writes. See
                // the class note on Connection — this is not a convenience.
                static fn($c): object => new $repository($c->make(Connection::class)->db),
            );
        }
    }

    private function registerSupport(ModuleContainer $container): void
    {
        $container->bindInternal(
            UnitOfWork::class,
            static fn($c): UnitOfWork => new UnitOfWork(
                // The module's OWN TransactionManager, over the module's own
                // connection. The kernel binds one too, but it is built from a
                // separate `make(DatabasePort::class)` in OnDemandLoader — a
                // different handle, and therefore a transaction around nothing.
                transaction: new TransactionManager($c->make(Connection::class)->db),
                sequences:   $c->make(SequenceRepository::class),
                // 7.3: "All timestamps are set by the branch server clock, not
                // the client PC." An injected clock is also what makes the
                // night-shift boundary testable without waiting until 20:00.
                clock:       $c->has(ClockPort::class) ? $c->make(ClockPort::class) : new SystemClock(),
            ),
        );

        // SRS 3.4's log, given a real revision so the owner's cloud can see it.
        // See the class note — a line written outside a transaction carries
        // rev 0, and `rev > cursor` is never true of zero.
        $container->bindInternal(
            AuditTrail::class,
            static fn($c): AuditTrail => new AuditTrail(
                audit: $c->make(AuditRepository::class),
                work:  $c->make(UnitOfWork::class),
            ),
        );

        $container->bindInternal(DocumentBuilder::class, static fn(): DocumentBuilder => new DocumentBuilder());
    }

    private function registerServices(ModuleContainer $container): void
    {
        $container->bind(AuthServiceContract::class, static fn($c): AuthService => new AuthService(
            users:              $c->make(UserRepository::class),
            branches:           $c->make(BranchRepository::class),
            shifts:             $c->make(ShiftRepository::class),
            visits:             $c->make(VisitRepository::class),
            settingsRepository: $c->make(SettingsRepository::class),
            audit:              $c->make(AuditTrail::class),
            work:               $c->make(UnitOfWork::class),
            // Temporary access, read at the door. See AuthService::grantsFor().
            approvals:          $c->make(ApprovalRepository::class),
        ));

        $container->bind(PatientServiceContract::class, static fn($c): PatientService => new PatientService(
            patients:  $c->make(PatientRepository::class),
            visits:    $c->make(VisitRepository::class),
            orders:    $c->make(OrderRepository::class),
            billing:   $c->make(BillingRepository::class),
            sequences: $c->make(SequenceRepository::class),
            audit:     $c->make(AuditTrail::class),
            work:      $c->make(UnitOfWork::class),
            // Opening a private record and merging two of them each need
            // somebody else's signature.
            approvals: $c->make(ApprovalServiceContract::class),
        ));

        $container->bind(BillingServiceContract::class, static fn($c): BillingService => new BillingService(
            bills:              $c->make(BillingRepository::class),
            visits:             $c->make(VisitRepository::class),
            sequences:          $c->make(SequenceRepository::class),
            settingsRepository: $c->make(SettingsRepository::class),
            audit:              $c->make(AuditTrail::class),
            documents:          $c->make(DocumentBuilder::class),
            work:               $c->make(UnitOfWork::class),
            // Writing a debt off needs a second signature. Optional, so a
            // deployment without the approvals tables still bills normally —
            // it simply cannot write anything off, which is the safe direction.
            approvals:          $c->make(ApprovalServiceContract::class),
        ));

        $container->bind(VisitServiceContract::class, static fn($c): VisitService => new VisitService(
            visits:             $c->make(VisitRepository::class),
            patients:           $c->make(PatientRepository::class),
            orders:             $c->make(OrderRepository::class),
            catalog:            $c->make(CatalogRepository::class),
            stock:              $c->make(StockRepository::class),
            bills:              $c->make(BillingRepository::class),
            // The billing CONTRACT, not its repository: charging a visit is
            // billing's rule to apply, and it is applied inside this service's
            // transaction by passing the stamp down.
            billing:            $c->make(BillingServiceContract::class),
            sequences:          $c->make(SequenceRepository::class),
            settingsRepository: $c->make(SettingsRepository::class),
            audit:              $c->make(AuditTrail::class),
            work:               $c->make(UnitOfWork::class),
            // Prescribing WARNS about allergies. Optional: a deployment
            // without the clinical tables prescribes exactly as v1 did.
            clinical:           $c->make(ClinicalServiceContract::class),
        ));

        $container->bind(LabServiceContract::class, static fn($c): LabService => new LabService(
            orders:             $c->make(OrderRepository::class),
            catalog:            $c->make(CatalogRepository::class),
            visits:             $c->make(VisitRepository::class),
            bills:              $c->make(BillingRepository::class),
            settingsRepository: $c->make(SettingsRepository::class),
            audit:              $c->make(AuditTrail::class),
            documents:          $c->make(DocumentBuilder::class),
            work:               $c->make(UnitOfWork::class),
        ));

        $container->bind(CatalogServiceContract::class, static fn($c): CatalogService => new CatalogService(
            catalog: $c->make(CatalogRepository::class),
            audit:   $c->make(AuditTrail::class),
            work:    $c->make(UnitOfWork::class),
        ));

        $container->bind(StockServiceContract::class, static fn($c): StockService => new StockService(
            stock:              $c->make(StockRepository::class),
            catalog:            $c->make(CatalogRepository::class),
            settingsRepository: $c->make(SettingsRepository::class),
            audit:              $c->make(AuditTrail::class),
            work:               $c->make(UnitOfWork::class),
        ));

        $container->bind(PharmacyServiceContract::class, static fn($c): PharmacyService => new PharmacyService(
            bills:              $c->make(BillingRepository::class),
            catalog:            $c->make(CatalogRepository::class),
            stock:              $c->make(StockRepository::class),
            stockService:       $c->make(StockServiceContract::class),
            orders:             $c->make(OrderRepository::class),
            shifts:             $c->make(ShiftRepository::class),
            sequences:          $c->make(SequenceRepository::class),
            settingsRepository: $c->make(SettingsRepository::class),
            audit:              $c->make(AuditTrail::class),
            documents:          $c->make(DocumentBuilder::class),
            work:               $c->make(UnitOfWork::class),
        ));

        $container->bind(ShiftServiceContract::class, static fn($c): ShiftService => new ShiftService(
            shifts:             $c->make(ShiftRepository::class),
            settingsRepository: $c->make(SettingsRepository::class),
            audit:              $c->make(AuditTrail::class),
            documents:          $c->make(DocumentBuilder::class),
            work:               $c->make(UnitOfWork::class),
        ));

        $container->bind(ReportServiceContract::class, static fn($c): ReportService => new ReportService(
            reports:            $c->make(ReportRepository::class),
            stock:              $c->make(StockRepository::class),
            shifts:             $c->make(ShiftRepository::class),
            bills:              $c->make(BillingRepository::class),
            orders:             $c->make(OrderRepository::class),
            visits:             $c->make(VisitRepository::class),
            users:              $c->make(UserRepository::class),
            settingsRepository: $c->make(SettingsRepository::class),
            work:               $c->make(UnitOfWork::class),
            // The later domains' repositories. Each report that needs one
            // refuses with a sentence when the tables are absent, so the list
            // of available reports shrinks rather than a screen failing.
            inpatient:          $c->make(InpatientRepository::class),
            payers:             $c->make(PayerRepository::class),
            procurement:        $c->make(ProcurementRepository::class),
            schedule:           $c->make(ScheduleRepository::class),
            assets:             $c->make(AssetRepository::class),
        ));

        $container->bind(AdminServiceContract::class, static fn($c): AdminService => new AdminService(
            users:              $c->make(UserRepository::class),
            branches:           $c->make(BranchRepository::class),
            settingsRepository: $c->make(SettingsRepository::class),
            audit:              $c->make(AuditTrail::class),
            work:               $c->make(UnitOfWork::class),
        ));

        $container->bind(SyncServiceContract::class, static fn($c): SyncService => new SyncService(
            sync:               $c->make(SyncRepository::class),
            sequences:          $c->make(SequenceRepository::class),
            branches:           $c->make(BranchRepository::class),
            settingsRepository: $c->make(SettingsRepository::class),
            work:               $c->make(UnitOfWork::class),
            // Optional on purpose — see requires(). Resolved only when the
            // HttpClient plugin is in this request's graph, which only
            // `/sync/now` asks for.
            http:               $c->has(HttpClientPort::class) ? $c->make(HttpClientPort::class) : null,
        ));

        // The ward. It takes the BILLING and STOCK contracts rather than their
        // repositories, for the reason VisitService does: the nights go on the
        // visit's bill under billing's own rules, and a dose given moves stock
        // under stock's — both inside this service's transaction, by passing
        // the stamp down.
        $container->bind(InpatientServiceContract::class, static fn($c): InpatientService => new InpatientService(
            inpatient:          $c->make(InpatientRepository::class),
            visits:             $c->make(VisitRepository::class),
            orders:             $c->make(OrderRepository::class),
            catalog:            $c->make(CatalogRepository::class),
            settingsRepository: $c->make(SettingsRepository::class),
            billing:            $c->make(BillingServiceContract::class),
            stockService:       $c->make(StockServiceContract::class),
            sequences:          $c->make(SequenceRepository::class),
            audit:              $c->make(AuditTrail::class),
            work:               $c->make(UnitOfWork::class),
        ));

        // Insurance and corporate billing. It takes the BILLING REPOSITORY
        // rather than the contract, which is the exception in this file and
        // deliberate: it does not raise charges, it credits the payer's share
        // as a payment and lets `recalculate()` move the patient's balance.
        // Going through the billing SERVICE would mean a second transaction
        // around a write that must land in this one.
        $container->bind(PayerServiceContract::class, static fn($c): PayerService => new PayerService(
            payers:             $c->make(PayerRepository::class),
            bills:              $c->make(BillingRepository::class),
            patients:           $c->make(PatientRepository::class),
            sequences:          $c->make(SequenceRepository::class),
            settingsRepository: $c->make(SettingsRepository::class),
            documents:          $c->make(DocumentBuilder::class),
            audit:              $c->make(AuditTrail::class),
            work:               $c->make(UnitOfWork::class),
        ));

        // The diary. It takes the VISIT CONTRACT because an arrival opens a
        // real visit — registration fee, status log, queue and all — rather
        // than a second kind of visit that behaves almost the same.
        $container->bind(ScheduleServiceContract::class, static fn($c): ScheduleService => new ScheduleService(
            schedule:  $c->make(ScheduleRepository::class),
            patients:  $c->make(PatientRepository::class),
            users:     $c->make(UserRepository::class),
            visits:    $c->make(VisitServiceContract::class),
            sequences: $c->make(SequenceRepository::class),
            audit:     $c->make(AuditTrail::class),
            work:      $c->make(UnitOfWork::class),
        ));

        // Buying and the store. It takes the STOCK REPOSITORY, not the stock
        // service: a delivery, a transfer leg and a stock-take adjustment all
        // have to land in THIS service's transaction, beside the batch and the
        // order they belong to. Going through the stock service would open a
        // second transaction around half the write.
        $container->bind(ProcurementServiceContract::class, static fn($c): ProcurementService => new ProcurementService(
            procurement: $c->make(ProcurementRepository::class),
            stock:       $c->make(StockRepository::class),
            catalog:     $c->make(CatalogRepository::class),
            sequences:   $c->make(SequenceRepository::class),
            audit:       $c->make(AuditTrail::class),
            work:        $c->make(UnitOfWork::class),
        ));

        // The accounts office. It reaches the PROCUREMENT repository only to
        // read a vendor — a supplier and a payee are the same company, and a
        // second vendor table would be a second set of bank details, one of
        // which is out of date.
        $container->bind(AccountingServiceContract::class, static fn($c): AccountingService => new AccountingService(
            accounting:  $c->make(AccountingRepository::class),
            procurement: $c->make(ProcurementRepository::class),
            sequences:   $c->make(SequenceRepository::class),
            audit:       $c->make(AuditTrail::class),
            work:        $c->make(UnitOfWork::class),
        ));

        // The approvals desk. Deliberately depends on nothing but its own
        // repository and the user list: every other service may consume an
        // approval, so this one must not reach back into any of them.
        $container->bind(ApprovalServiceContract::class, static fn($c): ApprovalService => new ApprovalService(
            approvals: $c->make(ApprovalRepository::class),
            users:     $c->make(UserRepository::class),
            sequences: $c->make(SequenceRepository::class),
            audit:     $c->make(AuditTrail::class),
            work:      $c->make(UnitOfWork::class),
        ));

        // Allergies, the national screenings and referrals. The allergy half
        // is the only part of this module whose failure mode is a dead
        // patient rather than a wrong number.
        $container->bind(ClinicalServiceContract::class, static fn($c): ClinicalService => new ClinicalService(
            clinical:  $c->make(ClinicalRepository::class),
            patients:  $c->make(PatientRepository::class),
            visits:    $c->make(VisitRepository::class),
            catalog:   $c->make(CatalogRepository::class),
            sequences: $c->make(SequenceRepository::class),
            audit:     $c->make(AuditTrail::class),
            work:      $c->make(UnitOfWork::class),
        ));

        // Packages. Takes the BILLING CONTRACT because selling one goes on the
        // visit's bill under billing's own rules — the same reasoning the ward
        // uses for bed charges.
        $container->bind(PackageServiceContract::class, static fn($c): PackageService => new PackageService(
            packages: $c->make(PackageRepository::class),
            patients: $c->make(PatientRepository::class),
            catalog:  $c->make(CatalogRepository::class),
            billing:  $c->make(BillingServiceContract::class),
            audit:    $c->make(AuditTrail::class),
            work:     $c->make(UnitOfWork::class),
        ));

        // The messenger, the board, reminders and the SMS queue. Sends
        // nothing: sending needs a gateway, credit and a long-running
        // process, none of which belong in a request.
        $container->bind(CommsServiceContract::class, static fn($c): CommsService => new CommsService(
            comms:    $c->make(CommsRepository::class),
            users:    $c->make(UserRepository::class),
            patients: $c->make(PatientRepository::class),
            audit:    $c->make(AuditTrail::class),
            work:     $c->make(UnitOfWork::class),
        ));

        // The asset register. Reaches procurement only to check a vendor —
        // the company that sold the autoclave is the company that services it.
        $container->bind(AssetServiceContract::class, static fn($c): AssetService => new AssetService(
            assets:      $c->make(AssetRepository::class),
            procurement: $c->make(ProcurementRepository::class),
            sequences:   $c->make(SequenceRepository::class),
            audit:       $c->make(AuditTrail::class),
            work:        $c->make(UnitOfWork::class),
        ));
    }

    private function registerControllers(ModuleContainer $container): void
    {
        $container->bind(Controllers\AuthController::class, static fn($c): Controllers\AuthController
            => new Controllers\AuthController($c->make(AuthServiceContract::class)));

        $container->bind(Controllers\PatientController::class, static fn($c): Controllers\PatientController
            => new Controllers\PatientController($c->make(PatientServiceContract::class)));

        $container->bind(Controllers\VisitController::class, static fn($c): Controllers\VisitController
            => new Controllers\VisitController($c->make(VisitServiceContract::class)));

        $container->bind(Controllers\LabController::class, static fn($c): Controllers\LabController
            => new Controllers\LabController($c->make(LabServiceContract::class)));

        $container->bind(Controllers\CatalogController::class, static fn($c): Controllers\CatalogController
            => new Controllers\CatalogController($c->make(CatalogServiceContract::class)));

        $container->bind(Controllers\StockController::class, static fn($c): Controllers\StockController
            => new Controllers\StockController($c->make(StockServiceContract::class)));

        $container->bind(Controllers\PharmacyController::class, static fn($c): Controllers\PharmacyController
            => new Controllers\PharmacyController($c->make(PharmacyServiceContract::class)));

        $container->bind(Controllers\BillingController::class, static fn($c): Controllers\BillingController
            => new Controllers\BillingController($c->make(BillingServiceContract::class)));

        $container->bind(Controllers\ShiftController::class, static fn($c): Controllers\ShiftController
            => new Controllers\ShiftController($c->make(ShiftServiceContract::class)));

        $container->bind(Controllers\ReportController::class, static fn($c): Controllers\ReportController
            => new Controllers\ReportController($c->make(ReportServiceContract::class)));

        $container->bind(Controllers\AdminController::class, static fn($c): Controllers\AdminController
            => new Controllers\AdminController($c->make(AdminServiceContract::class)));

        $container->bind(Controllers\SyncController::class, static fn($c): Controllers\SyncController
            => new Controllers\SyncController($c->make(SyncServiceContract::class)));

        $container->bind(Controllers\InpatientController::class, static fn($c): Controllers\InpatientController
            => new Controllers\InpatientController($c->make(InpatientServiceContract::class)));

        $container->bind(Controllers\PayerController::class, static fn($c): Controllers\PayerController
            => new Controllers\PayerController($c->make(PayerServiceContract::class)));

        $container->bind(Controllers\ScheduleController::class, static fn($c): Controllers\ScheduleController
            => new Controllers\ScheduleController($c->make(ScheduleServiceContract::class)));

        $container->bind(Controllers\ProcurementController::class, static fn($c): Controllers\ProcurementController
            => new Controllers\ProcurementController($c->make(ProcurementServiceContract::class)));

        $container->bind(Controllers\AccountingController::class, static fn($c): Controllers\AccountingController
            => new Controllers\AccountingController($c->make(AccountingServiceContract::class)));

        $container->bind(Controllers\ApprovalController::class, static fn($c): Controllers\ApprovalController
            => new Controllers\ApprovalController($c->make(ApprovalServiceContract::class)));

        $container->bind(Controllers\ClinicalController::class, static fn($c): Controllers\ClinicalController
            => new Controllers\ClinicalController($c->make(ClinicalServiceContract::class)));

        $container->bind(Controllers\PackageController::class, static fn($c): Controllers\PackageController
            => new Controllers\PackageController($c->make(PackageServiceContract::class)));

        $container->bind(Controllers\CommsController::class, static fn($c): Controllers\CommsController
            => new Controllers\CommsController($c->make(CommsServiceContract::class)));

        $container->bind(Controllers\AssetController::class, static fn($c): Controllers\AssetController
            => new Controllers\AssetController($c->make(AssetServiceContract::class)));
    }
}
