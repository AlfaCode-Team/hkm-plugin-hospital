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
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\EncryptionPort;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\HttpClientPort;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\SystemClock;
use Plugins\Hospital\API\Contracts\AccountingServiceContract;
use Plugins\Hospital\API\Contracts\AdminServiceContract;
use Plugins\Hospital\API\Contracts\ApprovalServiceContract;
use Plugins\Hospital\API\Contracts\AssetServiceContract;
use Plugins\Hospital\API\Contracts\AuditFallbackContract;
use Plugins\Hospital\API\Contracts\AuthServiceContract;
use Plugins\Hospital\API\Contracts\BillingServiceContract;
use Plugins\Hospital\API\Contracts\BloodBankServiceContract;
use Plugins\Hospital\API\Contracts\CatalogServiceContract;
use Plugins\Hospital\API\Contracts\ClinicalServiceContract;
use Plugins\Hospital\API\Contracts\CodingServiceContract;
use Plugins\Hospital\API\Contracts\CommsServiceContract;
use Plugins\Hospital\API\Contracts\Dhis2ServiceContract;
use Plugins\Hospital\API\Contracts\InpatientServiceContract;
use Plugins\Hospital\API\Contracts\LabServiceContract;
use Plugins\Hospital\API\Contracts\MaternityServiceContract;
use Plugins\Hospital\API\Contracts\MobileMoneyServiceContract;
use Plugins\Hospital\API\Contracts\PackageServiceContract;
use Plugins\Hospital\API\Contracts\PasswordSetupContract;
use Plugins\Hospital\API\Contracts\PatientServiceContract;
use Plugins\Hospital\API\Contracts\PayerServiceContract;
use Plugins\Hospital\API\Contracts\PharmacyServiceContract;
use Plugins\Hospital\API\Contracts\ProcurementServiceContract;
use Plugins\Hospital\API\Contracts\RadiologyServiceContract;
use Plugins\Hospital\API\Contracts\ReportServiceContract;
use Plugins\Hospital\API\Contracts\ScheduleServiceContract;
use Plugins\Hospital\API\Contracts\ShiftServiceContract;
use Plugins\Hospital\API\Contracts\StockServiceContract;
use Plugins\Hospital\API\Contracts\SyncServiceContract;
use Plugins\Hospital\API\Contracts\TheatreServiceContract;
use Plugins\Hospital\API\Contracts\VisitServiceContract;
use Plugins\Hospital\Application\Services\AccountingService;
use Plugins\Hospital\Application\Services\AdminService;
use Plugins\Hospital\Application\Services\ApprovalService;
use Plugins\Hospital\Application\Services\AssetService;
use Plugins\Hospital\Application\Services\AuthService;
use Plugins\Hospital\Application\Services\BillingService;
use Plugins\Hospital\Application\Services\BloodBankService;
use Plugins\Hospital\Application\Services\CatalogService;
use Plugins\Hospital\Application\Services\ClinicalService;
use Plugins\Hospital\Application\Services\CodingService;
use Plugins\Hospital\Application\Services\CommsService;
use Plugins\Hospital\Application\Services\Dhis2Service;
use Plugins\Hospital\Application\Services\InpatientService;
use Plugins\Hospital\Application\Services\LabService;
use Plugins\Hospital\Application\Services\MaternityService;
use Plugins\Hospital\Application\Services\MobileMoneyService;
use Plugins\Hospital\Application\Services\PackageService;
use Plugins\Hospital\Application\Services\PasswordSetupService;
use Plugins\Hospital\Application\Services\PatientService;
use Plugins\Hospital\Application\Services\PayerService;
use Plugins\Hospital\Application\Services\PharmacyService;
use Plugins\Hospital\Application\Services\ProcurementService;
use Plugins\Hospital\Application\Services\RadiologyService;
use Plugins\Hospital\Application\Services\ReportService;
use Plugins\Hospital\Application\Services\ScheduleService;
use Plugins\Hospital\Application\Services\ShiftService;
use Plugins\Hospital\Application\Services\StockService;
use Plugins\Hospital\Application\Services\SyncService;
use Plugins\Hospital\Application\Services\TheatreService;
use Plugins\Hospital\Application\Services\VisitService;
use Plugins\Hospital\Application\Support\AuditFallback;
use Plugins\Hospital\Application\Support\AuditTrail;
use Plugins\Hospital\Application\Support\Dhis2Figures;
use Plugins\Hospital\Application\Support\UnitOfWork;
use Plugins\Hospital\Application\Support\WriteLedger;
use Plugins\Hospital\Infrastructure\Gateways\Dhis2Gateway;
use Plugins\Hospital\Infrastructure\Gateways\MobileMoneyGateway;
use Plugins\Hospital\Infrastructure\Http\Controllers;
use Plugins\Hospital\Infrastructure\Http\Stages\AuditFallbackStage;
use Plugins\Hospital\Infrastructure\Http\Stages\AuthenticateStage;
use Plugins\Hospital\Infrastructure\Http\Stages\AuthoriseStage;
use Plugins\Hospital\Infrastructure\Http\Stages\MomoCallbackStage;
use Plugins\Hospital\Infrastructure\Http\Stages\SyncKeyStage;
use Plugins\Hospital\Infrastructure\Persistence\AccountingRepository;
use Plugins\Hospital\Infrastructure\Persistence\ApprovalRepository;
use Plugins\Hospital\Infrastructure\Persistence\AssetRepository;
use Plugins\Hospital\Infrastructure\Persistence\AuditRepository;
use Plugins\Hospital\Infrastructure\Persistence\BillingRepository;
use Plugins\Hospital\Infrastructure\Persistence\BloodBankRepository;
use Plugins\Hospital\Infrastructure\Persistence\BranchRepository;
use Plugins\Hospital\Infrastructure\Persistence\CatalogRepository;
use Plugins\Hospital\Infrastructure\Persistence\ClinicalRepository;
use Plugins\Hospital\Infrastructure\Persistence\CommsRepository;
use Plugins\Hospital\Infrastructure\Persistence\Connection;
use Plugins\Hospital\Infrastructure\Persistence\Dhis2ConnectionRepository;
use Plugins\Hospital\Infrastructure\Persistence\Dhis2FigureRepository;
use Plugins\Hospital\Infrastructure\Persistence\Dhis2Repository;
use Plugins\Hospital\Infrastructure\Persistence\Dhis2ReturnRepository;
use Plugins\Hospital\Infrastructure\Persistence\DiagnosisRepository;
use Plugins\Hospital\Infrastructure\Persistence\Icd10CodeRepository;
use Plugins\Hospital\Infrastructure\Persistence\InpatientRepository;
use Plugins\Hospital\Infrastructure\Persistence\MaternityRepository;
use Plugins\Hospital\Infrastructure\Persistence\MobileMoneyRepository;
use Plugins\Hospital\Infrastructure\Persistence\OrderRepository;
use Plugins\Hospital\Infrastructure\Persistence\PackageRepository;
use Plugins\Hospital\Infrastructure\Persistence\PatientRepository;
use Plugins\Hospital\Infrastructure\Persistence\PayerRepository;
use Plugins\Hospital\Infrastructure\Persistence\ProcurementRepository;
use Plugins\Hospital\Infrastructure\Persistence\RadiologyRepository;
use Plugins\Hospital\Infrastructure\Persistence\ReportRepository;
use Plugins\Hospital\Infrastructure\Persistence\ScheduleRepository;
use Plugins\Hospital\Infrastructure\Persistence\SequenceRepository;
use Plugins\Hospital\Infrastructure\Persistence\SettingsRepository;
use Plugins\Hospital\Infrastructure\Persistence\ShiftRepository;
use Plugins\Hospital\Infrastructure\Persistence\StockRepository;
use Plugins\Hospital\Infrastructure\Persistence\SyncRepository;
use Plugins\Hospital\Infrastructure\Persistence\TheatreRepository;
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
            // Published so AuditFallbackStage, which runs in the kernel's scope,
            // can ask one question per request without reaching into this module.
            AuditFallbackContract::class,
            AuthServiceContract::class,
            // Published beside AuthServiceContract because it is the other half
            // of the same story: AuthService verifies a password somebody has,
            // this one hands out the way to choose a password they do not.
            PasswordSetupContract::class,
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
            Dhis2ServiceContract::class,
            MobileMoneyServiceContract::class,
            BloodBankServiceContract::class,
            TheatreServiceContract::class,
            MaternityServiceContract::class,
            RadiologyServiceContract::class,
            CodingServiceContract::class,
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

        // THE ONE THAT RUNS ON EVERY ROUTE IN THIS MODULE. Declared module-wide in
        // module.json's `routeFilters`, so there is no route it can be forgotten
        // on — which is the whole point, since what it guards against is somebody
        // forgetting. A filter and NOT also a global hook, for the reason above:
        // wired through both, the kernel runs it twice and a request that wrote
        // once would collect two fallback lines.
        $http->filter('hms.audit', AuditFallbackStage::class);

        // The provider's callback. NOT behind `hms.auth` — the caller is MTN or
        // Airtel and has no session — so the token in the path is the whole of
        // the credential, checked with hash_equals against the digest of a live
        // provider. Even past the gate it credits nothing: the callback only
        // triggers a status query, and the provider's answer to THAT is what
        // confirms money.
        $http->filter('hms.momo-callback', MomoCallbackStage::class);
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
            Icd10CodeRepository::class,
            DiagnosisRepository::class,
            RadiologyRepository::class,
            MaternityRepository::class,
            TheatreRepository::class,
            BloodBankRepository::class,
            MobileMoneyRepository::class,
            Dhis2Repository::class,
            Dhis2ReturnRepository::class,
            Dhis2ConnectionRepository::class,
            Dhis2FigureRepository::class,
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
        // ONE PER REQUEST, SHARED BY THE WRITE PATH AND THE LOG. Both UnitOfWork
        // and AuditTrail take it, and the container hands the same instance to
        // each, which is what lets "something was written" and "it was explained"
        // be two facts about one request. See WriteLedger for why it is an object
        // rather than a static: a static would attribute one clerk's change to
        // whichever request arrived next in the worker.
        $container->bindInternal(WriteLedger::class, static fn(): WriteLedger => new WriteLedger());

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
                ledger:      $c->make(WriteLedger::class),
            ),
        );

        // SRS 3.4's log, given a real revision so the owner's cloud can see it.
        // See the class note — a line written outside a transaction carries
        // rev 0, and `rev > cursor` is never true of zero.
        $container->bindInternal(
            AuditTrail::class,
            static fn($c): AuditTrail => new AuditTrail(
                audit:  $c->make(AuditRepository::class),
                work:   $c->make(UnitOfWork::class),
                ledger: $c->make(WriteLedger::class),
            ),
        );

        // THE ONE PIECE OF THIS MODULE A PIPELINE STAGE MAY HOLD. bind(), not
        // bindInternal(): AuditFallbackStage runs in the kernel's scope, and the
        // kernel refuses an internal binding from there in as many words. The
        // ledger and the trail behind this stay internal; one method crosses out.
        $container->bind(
            AuditFallbackContract::class,
            static fn($c): AuditFallback => new AuditFallback(
                ledger: $c->make(WriteLedger::class),
                audit:  $c->make(AuditTrail::class),
                work:   $c->make(UnitOfWork::class),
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
            // The Lab orders badge, which counts ORDERS and not visits. The
            // parameter is nullable so a sign-in survives without it; passing
            // it here is what makes the number appear.
            orders:             $c->make(OrderRepository::class),
        ));

        // No MailPort here, deliberately. This mints tokens; the project
        // decides what the mail says and whether it is sent at all — see
        // PasswordSetupContract, "what the caller still owes".
        $container->bind(PasswordSetupContract::class, static fn($c): PasswordSetupService => new PasswordSetupService(
            users: $c->make(UserRepository::class),
            work:  $c->make(UnitOfWork::class),
            audit: $c->make(AuditTrail::class),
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
            // So a settled bill can tell the lab and the pharmacy. Read only.
            orders:             $c->make(OrderRepository::class),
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
            // Naming the doctor a visit is FOR. The repository rather than
            // AdminServiceContract, because that service gates on `admin` and
            // the person who needs this list is reception — see
            // VisitService::doctors() for why `visits` is the right gate.
            users:              $c->make(UserRepository::class),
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
            orders:  $c->make(OrderRepository::class),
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
            // The radiographer dashboard panel. See ReportService::dashboard().
            radiology:          $c->make(RadiologyRepository::class),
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

        $container->bind(CodingServiceContract::class, static fn($c): CodingService => new CodingService(
            codes:               $c->make(Icd10CodeRepository::class),
            diagnoses:           $c->make(DiagnosisRepository::class),
            visits:              $c->make(VisitRepository::class),
            audit:               $c->make(AuditTrail::class),
            work:                $c->make(UnitOfWork::class),
        ));

        $container->bind(RadiologyServiceContract::class, static fn($c): RadiologyService => new RadiologyService(
            radiology:           $c->make(RadiologyRepository::class),
            catalog:             $c->make(CatalogRepository::class),
            visits:              $c->make(VisitRepository::class),
            bills:               $c->make(BillingRepository::class),
            billing:             $c->make(BillingServiceContract::class),
            audit:               $c->make(AuditTrail::class),
            work:                $c->make(UnitOfWork::class),
        ));

        $container->bind(MaternityServiceContract::class, static fn($c): MaternityService => new MaternityService(
            maternity:           $c->make(MaternityRepository::class),
            visits:              $c->make(VisitRepository::class),
            catalog:             $c->make(CatalogRepository::class),
            inpatient:           $c->make(InpatientServiceContract::class),
            patients:            $c->make(PatientServiceContract::class),
            clinical:            $c->make(ClinicalServiceContract::class),
            billing:             $c->make(BillingServiceContract::class),
            audit:               $c->make(AuditTrail::class),
            work:                $c->make(UnitOfWork::class),
        ));

        $container->bind(TheatreServiceContract::class, static fn($c): TheatreService => new TheatreService(
            theatre:             $c->make(TheatreRepository::class),
            visits:              $c->make(VisitRepository::class),
            inpatient:           $c->make(InpatientRepository::class),
            orders:              $c->make(OrderRepository::class),
            catalog:             $c->make(CatalogRepository::class),
            users:               $c->make(UserRepository::class),
            billing:             $c->make(BillingServiceContract::class),
            audit:               $c->make(AuditTrail::class),
            work:                $c->make(UnitOfWork::class),
        ));

        $container->bind(BloodBankServiceContract::class, static fn($c): BloodBankService => new BloodBankService(
            bloodbank:           $c->make(BloodBankRepository::class),
            catalog:             $c->make(CatalogRepository::class),
            visits:              $c->make(VisitRepository::class),
            billing:             $c->make(BillingServiceContract::class),
            audit:               $c->make(AuditTrail::class),
            work:                $c->make(UnitOfWork::class),
        ));

        // Mobile money. Two dependencies here are unlike every other service
        // in this file, and both are deliberate.
        //
        // THE GATEWAY IS CONSTRUCTED, NOT RESOLVED. It is the vendor-HTTP half
        // and holds no state worth sharing, so binding it would only add a name
        // for something with one caller.
        //
        // IT TAKES A NULLABLE HttpClientPort, for the reason written out on
        // requires(): naming `http.client` there would make the whole
        // application refuse to boot wherever the HttpClient plugin is absent.
        // A hospital that has not configured mobile money installs no client
        // and works perfectly; asked to dial out without one, the gateway says
        // so in a sentence.
        //
        // THE ENCRYPTER IS THE KERNEL'S EncryptionPort, which app.php always
        // binds. The provider's API secret is stored through it and never in
        // plaintext — the same rule `tenants.db_password_enc` follows — so
        // this is the one service here that would be WRONG to make optional.
        $container->bind(MobileMoneyServiceContract::class, static fn($c): MobileMoneyService => new MobileMoneyService(
            momo:       $c->make(MobileMoneyRepository::class),
            bills:      $c->make(BillingRepository::class),
            sequences:  $c->make(SequenceRepository::class),
            branches:   $c->make(BranchRepository::class),
            gateway:    new MobileMoneyGateway($c->has(HttpClientPort::class) ? $c->make(HttpClientPort::class) : null),
            encryption: $c->make(EncryptionPort::class),
            audit:      $c->make(AuditTrail::class),
            work:       $c->make(UnitOfWork::class),
        ));

        // HMIS reporting. It READS four other departments through their
        // published contracts rather than querying their tables, which is the
        // whole point: a second query over the same rows is a second definition
        // of the indicator, and the two disagree the first time either is
        // corrected. (That is not hypothetical here — the maternity counts this
        // consumes had a date-boundary defect that dropped the last day of
        // every period, and it was found precisely because this department was
        // reading them rather than re-deriving them.)
        //
        // THE GATEWAY AND THE ENCRYPTER ARE BOTH OPTIONAL, and for once that is
        // right rather than lax: generating a return and downloading it as CSV
        // is what a records officer actually walks into a district office with,
        // and it must work on a site with no HTTP client and no encryption
        // adapter at all. Only SAVING A CREDENTIAL and SENDING need them, and
        // the service refuses both with a sentence before writing anything.
        $container->bind(Dhis2ServiceContract::class, static fn($c): Dhis2Service => new Dhis2Service(
            sets:        $c->make(Dhis2Repository::class),
            returns:     $c->make(Dhis2ReturnRepository::class),
            connections: $c->make(Dhis2ConnectionRepository::class),
            figures:     new Dhis2Figures(
                maternity: $c->make(MaternityServiceContract::class),
                coding:    $c->make(CodingServiceContract::class),
                inpatient: $c->make(InpatientServiceContract::class),
                reports:   $c->make(ReportServiceContract::class),
                visits:    $c->make(Dhis2FigureRepository::class),
            ),
            gateway:     new Dhis2Gateway($c->has(HttpClientPort::class) ? $c->make(HttpClientPort::class) : null),
            audit:       $c->make(AuditTrail::class),
            work:        $c->make(UnitOfWork::class),
            crypto:      $c->has(EncryptionPort::class) ? $c->make(EncryptionPort::class) : null,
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

        $container->bind(Controllers\Dhis2Controller::class, static fn($c): Controllers\Dhis2Controller
            => new Controllers\Dhis2Controller($c->make(Dhis2ServiceContract::class)));

        $container->bind(Controllers\MobileMoneyController::class, static fn($c): Controllers\MobileMoneyController
            => new Controllers\MobileMoneyController($c->make(MobileMoneyServiceContract::class)));

        $container->bind(Controllers\BloodBankController::class, static fn($c): Controllers\BloodBankController
            => new Controllers\BloodBankController($c->make(BloodBankServiceContract::class)));

        $container->bind(Controllers\TheatreController::class, static fn($c): Controllers\TheatreController
            => new Controllers\TheatreController($c->make(TheatreServiceContract::class)));

        $container->bind(Controllers\MaternityController::class, static fn($c): Controllers\MaternityController
            => new Controllers\MaternityController($c->make(MaternityServiceContract::class)));

        $container->bind(Controllers\RadiologyController::class, static fn($c): Controllers\RadiologyController
            => new Controllers\RadiologyController($c->make(RadiologyServiceContract::class)));

        $container->bind(Controllers\CodingController::class, static fn($c): Controllers\CodingController
            => new Controllers\CodingController($c->make(CodingServiceContract::class)));
    }
}
