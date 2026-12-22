<?php

declare(strict_types=1);

namespace Plugins\Hospital\Application\Services;

use Plugins\Hospital\API\Contracts\ReportServiceContract;
use Plugins\Hospital\Application\Context\HospitalContext;
use Plugins\Hospital\Application\Support\HospitalSettings;
use Plugins\Hospital\Application\Support\Input;
use Plugins\Hospital\Application\Support\UnitOfWork;
use Plugins\Hospital\Domain\Services\BatchPicker;
use Plugins\Hospital\Domain\Services\BedBoard;
use Plugins\Hospital\Domain\ValueObjects\AccessLevel;
use Plugins\Hospital\Domain\ValueObjects\Role;
use Plugins\Hospital\Domain\ValueObjects\Scope;
use Plugins\Hospital\Domain\ValueObjects\ShiftType;
use Plugins\Hospital\Infrastructure\Persistence\BillingRepository;
use Plugins\Hospital\Infrastructure\Persistence\AssetRepository;
use Plugins\Hospital\Infrastructure\Persistence\InpatientRepository;
use Plugins\Hospital\Infrastructure\Persistence\OrderRepository;
use Plugins\Hospital\Infrastructure\Persistence\PayerRepository;
use Plugins\Hospital\Infrastructure\Persistence\ProcurementRepository;
use Plugins\Hospital\Infrastructure\Persistence\ScheduleRepository;
use Plugins\Hospital\Infrastructure\Persistence\RadiologyRepository;
use Plugins\Hospital\Infrastructure\Persistence\ReportRepository;
use Plugins\Hospital\Infrastructure\Persistence\SettingsRepository;
use Plugins\Hospital\Infrastructure\Persistence\ShiftRepository;
use Plugins\Hospital\Infrastructure\Persistence\StockRepository;
use Plugins\Hospital\Infrastructure\Persistence\UserRepository;
use Plugins\Hospital\Infrastructure\Persistence\VisitRepository;

/**
 * SRS 8.2's nine reports and 8.3's six dashboards.
 *
 * THE "OWN SHIFT" CELLS ARE ENFORCED HERE, NOT TRUSTED TO THE CLIENT.
 *
 * The 3.2 matrix gives the cashier and the pharmacy attendant reports for their
 * "own shift" only. {@see narrow()} turns that into filters the queries are
 * actually run with, so asking for somebody else's day returns your own rather
 * than being refused — the screen stays usable and nothing leaks.
 *
 * EVERY WINDOW IS HALF-OPEN on datetimes: [from 00:00:00, to+1day 00:00:00).
 * `created_at <= '2026-11-18'` matches nothing after midnight and silently
 * drops the last day of every range, which is the single most common way a
 * report quietly understates a month.
 */
final readonly class ReportService implements ReportServiceContract
{
    private const array REPORTS = [
        'sales_summary',        // 8.2 daily and shift sales summary
        'medicine_sales',       // 8.2 items sold, quantities, revenue per medicine
        'stock_status',         // 8.2 quantity on hand, stock value, low stock
        'cash_reconciliation',  // 8.2 expected vs counted per shift
        'debtors',              // 8.2 patients with balances, ageing
        'expenditure',          // 8.2 by category and date
        'profit_summary',       // 8.2 revenue minus expenses, plus medicine margin
        'patient_statistics',   // 8.2 new patients, visits by type, visits per doctor
        'lab_statistics',       // 8.2 tests done per test and per technician
        'user_activity',        // 8.2 sales and records per user and per shift
        // Added with the later domains. Each one is refused with a sentence
        // when its tables are not present — see the constructor note.
        'ward_occupancy',
        'admissions',
        'claims_summary',
        'payer_balances',
        'purchase_orders',
        'expiring_stock',
        'appointment_attendance',
        'assets_due',
    ];

    public function __construct(
        private ReportRepository $reports,
        private StockRepository $stock,
        private ShiftRepository $shifts,
        private BillingRepository $bills,
        private OrderRepository $orders,
        private VisitRepository $visits,
        private UserRepository $users,
        private SettingsRepository $settingsRepository,
        private UnitOfWork $work,
        /**
         * The repositories the later domains brought. ALL NULLABLE, and each
         * report that needs one refuses politely when it is absent — so a
         * deployment that migrated only the v1 tables still runs the ten
         * reports it always had, and the list of available reports shrinks
         * rather than the whole screen failing.
         */
        private ?InpatientRepository $inpatient = null,
        private ?PayerRepository $payers = null,
        private ?ProcurementRepository $procurement = null,
        private ?ScheduleRepository $schedule = null,
        private ?AssetRepository $assets = null,
        /** The radiographer's own worklist count. See `dashboard()`. */
        private ?RadiologyRepository $radiology = null,
    ) {
    }

    public function available(): array
    {
        return self::REPORTS;
    }

    public function run(HospitalContext $context, string $name, array $filters): array
    {
        $context->assertCan('reports', AccessLevel::View);

        $name = strtolower(trim($name));

        if (!\in_array($name, self::REPORTS, true)) {
            throw Input::refuse('report', sprintf('Unknown report. Choose one of: %s.', implode(', ', self::REPORTS)));
        }

        [$from, $to, $fromDate, $toDate] = $this->window($context, $filters);

        $branch  = $context->branchFilterFor('reports');
        $narrow  = $this->narrow($context, $filters);

        $body = match ($name) {
            'sales_summary'       => $this->reports->cashByCategory($branch, $from, $to, $narrow),
            'medicine_sales'      => ['rows' => $this->stock->medicineSales($branch, $from, $to)],
            'stock_status'        => ['rows' => $this->stock->stockReport($branch, $from, $to)],
            'cash_reconciliation' => ['rows' => $this->filterShifts(
                $this->reports->reconciliations($branch, $fromDate, $toDate),
                $narrow,
                $filters,
            )],
            'debtors'             => $this->bills->debtors($branch, $this->work->today(), 500, 0),
            'expenditure'         => [
                'rows'  => $this->shifts->expensesByCategory($branch, $fromDate, $toDate),
                'total' => array_sum(array_map(
                    static fn(array $r): int => (int) $r['total'],
                    $this->shifts->expensesByCategory($branch, $fromDate, $toDate),
                )),
            ],
            'profit_summary'      => $this->reports->profitSummary($branch, $from, $to),
            'patient_statistics'  => $this->reports->patientStatistics($branch, $from, $to),
            'lab_statistics'      => $this->orders->labStatistics($branch, $from, $to),
            'user_activity'       => ['rows' => $this->filterActivity($this->reports->userActivity($branch, $from, $to), $narrow)],

            'ward_occupancy'      => $this->wardOccupancy($branch),
            'admissions'          => $this->admissions($branch, $from, $to),
            'claims_summary'      => $this->claims($branch, $from, $to),
            'payer_balances'      => ['rows' => $this->needs($this->payers, 'payer')->payerBalances($branch)],
            'purchase_orders'     => $this->purchaseOrders($branch),
            'expiring_stock'      => $this->expiringStock($branch),
            'appointment_attendance' => $this->attendance($branch, $from, $to),
            'assets_due'          => $this->assetsDue($branch),
        };

        return [
            'report'  => $name,
            // Echoed back so an exported CSV or PDF carries the window it
            // covers. A report printed without its dates is a page of numbers
            // nobody can check later.
            'from'    => $fromDate,
            'to'      => $toDate,
            'scope'   => $context->scopeFor('reports')->value,
            'branchId' => $branch,
            'data'    => $body,
        ];
    }

    public function dashboard(HospitalContext $context, array $filters): array
    {
        $context->assertCan('reports', AccessLevel::View);

        $date     = Input::date($filters, 'date', required: false) ?? $this->work->today();
        $branch   = $context->branchFilterFor('reports');
        $settings = HospitalSettings::load($this->settingsRepository, $context->branchId);
        $window   = $settings->shiftWindow();
        $zone     = $this->work->zone();

        $dayStart   = $date . ' 00:00:00';
        $dayEnd     = (new \DateTimeImmutable($date, $zone))->modify('+1 day')->format('Y-m-d 00:00:00');
        $monthStart = (new \DateTimeImmutable($date, $zone))->modify('first day of this month')->format('Y-m-d 00:00:00');

        $panels = ['date' => $date, 'roles' => array_map(static fn(Role $r): string => $r->value, $context->roles)];

        // ── WHO SEES MONEY, AND WHO SEES THE BUSINESS ───────────────────────
        //
        // REPORTED FAULT: "The radiographer, theatre, midwife and records
        // officer see money taken today, the month's performance, sales and
        // best-selling medicines. This belongs to the owner."
        //
        // They did, and the matrix says why: `reports` is 'V' for radiographer,
        // midwife, theatre and blood bank and 'A' for records, and none of them
        // carries a scope override — so `scopeFor('reports')` returned the
        // default Branch, and the test below passed for a radiographer exactly
        // as it did for an owner. The permission was never wrong about who may
        // open a REPORT; it was being asked a question it does not answer,
        // which is who may see the hospital's takings.
        //
        // So the business figures are gated on being administrative — owner or
        // branch admin, {@see Role::isAdministrative()} — which is the hospital's
        // own answer: "Owner and Administrator: everything."
        $seesTheBusiness = $context->isAdministrative();

        // Money at all. The cashier is the third person who needs it: "Cashier:
        // money taken today and unpaid bills."
        $seesMoney = $seesTheBusiness || $context->hasRole(Role::Cashier);

        // The cashier's and pharmacy attendant's dashboards are their own shift
        // (3.2). Everything wider is gated on a grant they do not hold.
        $narrow = $this->narrow($context, []);

        if ($seesMoney) {
            $panels['today'] = $this->reports->cashByCategory($branch, $dayStart, $dayEnd, $narrow);
        }

        // THE OWN TILL IS NOT "THE BUSINESS", and it stays with whoever is
        // holding the drawer. A pharmacy attendant is told no money figures by
        // the list above, but they take cash at the counter and have to balance
        // it at the end of the shift; `Scope::OwnShift` is what keeps that to
        // their own takings. Removing it would not hide anything from them —
        // it would stop them closing their shift.
        if ($context->shiftId !== null) {
            $panels['shift'] = [
                'id'      => $context->shiftId,
                'summary' => $this->shifts->salesSummary($context->shiftId),
                'cash'    => $this->shifts->cashReceived($context->shiftId),
                'paidOut' => $this->shifts->cashPaidOut($context->shiftId),
            ];
        }

        // Unpaid bills are the cashier's work, not a business figure: they are
        // the list of people to chase, and chasing them is the job.
        if ($seesMoney) {
            $panels['debt'] = $this->reports->outstandingDebt($branch);
        }

        if ($seesTheBusiness) {
            // 8.3 Owner and Branch Admin: month revenue, expenses, profit,
            // outstanding debts, top medicines, patients seen, low stock, and
            // the staff on shift.
            $panels['month']        = $this->reports->profitSummary($branch, $monthStart, $dayEnd);
            $panels['topMedicines'] = $this->reports->topMedicines($branch, $monthStart, $dayEnd);
            $panels['lowStock']     = $this->stock->lowStockCount($branch);
            $panels['patientsSeen'] = $this->reports->visitsSeen($branch, $dayStart, $dayEnd);
            $panels['queues']       = $this->visits->queueCounts($branch);
            $panels['staffOnShift'] = $this->users->activeSessionCount($branch, $this->work->stampedNow());
            $panels['openShifts']   = $this->shifts->search($branch, ['open_only' => true], 20, 0)['data'];
        }

        if ($context->hasRole(Role::Doctor)) {
            // 8.3 Doctor: "my queue, waiting time, lab results ready."
            $panels['doctor'] = [
                'queue'      => $this->visits->queue($branch, \Plugins\Hospital\Domain\ValueObjects\VisitStatus::WaitingDoctor, 50),
                'labDone'    => $this->visits->queue($branch, \Plugins\Hospital\Domain\ValueObjects\VisitStatus::LabDone, 50),
            ];
        }

        if ($context->hasRole(Role::Lab)) {
            // 8.3 Lab: "pending tests and completed today."
            $panels['lab'] = [
                'pending'        => \count($this->orders->labQueue($branch, ['ordered', 'collected'], 200)),
                'completedToday' => $this->orders->labStatistics($branch, $dayStart, $dayEnd),
            ];
        }

        if ($context->hasRole(Role::Pharmacy)) {
            // "Pharmacy: best-selling medicines, low stock and prescriptions
            // waiting." Best-selling is here rather than only in the business
            // block because it is what an attendant stocks the shelf from, and
            // it names medicines rather than money.
            $panels['pharmacy'] = [
                'prescriptionsWaiting' => \count($this->orders->pharmacyQueue($branch, 200)),
                'lowStock'             => $this->stock->lowStockCount($branch),
                'topMedicines'         => $this->reports->topMedicines($branch, $monthStart, $dayEnd),
            ];
        }

        // ── THE DEPARTMENTS THAT HAD NO PANEL OF THEIR OWN ──────────────────
        //
        // "Triage, Nurse, Midwife, Doctor, Laboratory, Radiographer and Theatre:
        // only their own waiting patients or orders, no money."
        //
        // Before this, four of those seven were given the hospital's takings and
        // nothing about their own work: a radiographer signed in and was shown
        // the month's profit, with no mention of the scans waiting for them.
        // The queue counts are the same read the menu badges use, so this adds
        // no query a dashboard was not already making.
        if ($context->hasRole(Role::Triage) || $context->hasRole(Role::Nurse)) {
            $panels['ward'] = [
                'queues' => $this->visits->queueCounts($branch),
            ];
        }

        if ($context->hasRole(Role::Midwife)) {
            $panels['maternity'] = [
                'queues' => $this->visits->queueCounts($branch),
            ];
        }

        if ($context->hasRole(Role::Radiographer) && $this->radiology !== null) {
            // `worklistFor()` is what the radiology worklist screen itself
            // reads, bounded the same way: everything due before tomorrow.
            // Nullable like the five dependencies above it, so a wiring this
            // panel is missing costs the panel and not the dashboard.
            $panels['radiology'] = [
                'pending' => \count($this->radiology->worklistFor($branch, $dayEnd)),
            ];
        }

        if ($context->hasRole(Role::Theatre)) {
            $panels['theatre'] = [
                'queues' => $this->visits->queueCounts($branch),
            ];
        }

        // "Records officer: patient and diagnosis reports, no money." They hold
        // `reports: 'A'`, the widest grant in that row, which is correct for the
        // reports SCREEN and was never a reason to show them the takings.
        if ($context->hasRole(Role::Records)) {
            $panels['records'] = [
                'patients'     => $this->reports->patientStatistics($branch, $monthStart, $dayEnd),
                'patientsSeen' => $this->reports->visitsSeen($branch, $dayStart, $dayEnd),
            ];
        }

        $panels['shiftNow'] = [
            'type'         => $window->typeAt($this->work->now())->value,
            'businessDate' => $window->businessDate($this->work->now()),
        ];

        return $panels;
    }

    /**
     * The window, as both datetimes and dates.
     *
     * Defaults to TODAY rather than to everything: 8.3's dashboards are a
     * day's view, and a report screen that opens by aggregating five years is
     * how UI-4's two seconds are lost on the very first click.
     *
     * @return array{0: string, 1: string, 2: string, 3: string}
     */
    private function window(HospitalContext $context, array $filters): array
    {
        $today    = $this->work->today();
        $fromDate = Input::date($filters, 'from', required: false) ?? $today;
        $toDate   = Input::date($filters, 'to', required: false) ?? $fromDate;

        if ($toDate < $fromDate) {
            throw Input::refuse('to', 'The end of the range is before its start.');
        }

        $settings = HospitalSettings::load($this->settingsRepository, $context->branchId);
        $zone     = $this->work->zone();

        // A SHIFT-scoped report uses the shift's own span, which for a night
        // shift ENDS on the following calendar day. Using midnight to midnight
        // would split one night's takings across two reports.
        $shiftType = ($filters['shift_type'] ?? '') === ''
            ? null
            : ShiftType::parse((string) $filters['shift_type']);

        if ($shiftType !== null && $fromDate === $toDate) {
            [$start, $end] = $settings->shiftWindow()->spanOf($fromDate, $shiftType, $zone);

            return [$start->format('Y-m-d H:i:s'), $end->format('Y-m-d H:i:s'), $fromDate, $toDate];
        }

        return [
            $fromDate . ' 00:00:00',
            (new \DateTimeImmutable($toDate, $zone))->modify('+1 day')->format('Y-m-d 00:00:00'),
            $fromDate,
            $toDate,
        ];
    }

    /**
     * The 3.2 "own shift" cells, as query filters.
     *
     * @return array<string, mixed>
     */
    private function narrow(HospitalContext $context, array $filters): array
    {
        if ($context->scopeFor('reports')->reaches(Scope::Branch)) {
            return array_filter([
                'shift_id' => $filters['shift_id'] ?? null,
                'user_id'  => $filters['user_id'] ?? null,
            ], static fn(mixed $v): bool => $v !== null && $v !== '');
        }

        // Narrowed, not refused: the screen stays usable and shows the user
        // their own figures.
        return array_filter([
            'user_id'  => $context->userId,
            'shift_id' => $context->shiftId,
        ], static fn(mixed $v): bool => $v !== null && $v !== '');
    }

    /**
     * @param  list<array<string, mixed>> $rows
     * @param  array<string, mixed>       $narrow
     * @return list<array<string, mixed>>
     */
    private function filterShifts(array $rows, array $narrow, array $filters): array
    {
        $userId    = $narrow['user_id'] ?? null;
        $shiftType = ($filters['shift_type'] ?? '') === '' ? null : (string) $filters['shift_type'];

        return array_values(array_filter($rows, static function (array $row) use ($userId, $shiftType): bool {
            if ($userId !== null && (string) $row['user_id'] !== $userId) {
                return false;
            }

            return $shiftType === null || (string) $row['shift_type'] === $shiftType;
        }));
    }

    /**
     * @param  list<array<string, mixed>> $rows
     * @param  array<string, mixed>       $narrow
     * @return list<array<string, mixed>>
     */
    private function filterActivity(array $rows, array $narrow): array
    {
        $userId = $narrow['user_id'] ?? null;

        if ($userId === null) {
            return $rows;
        }

        return array_values(array_filter(
            $rows,
            static fn(array $row): bool => ($row['userId'] ?? null) === $userId,
        ));
    }

    // ── The reports the later domains made possible ──────────────────────────

    /**
     * The repository a report needs, or a refusal naming what is missing.
     *
     * A sentence a person can act on — "the ward tables are not installed" —
     * rather than a null-pointer three frames down in a report renderer.
     *
     * @template T of object
     * @param  T|null $repository
     * @return T
     */
    private function needs(?object $repository, string $what): object
    {
        if ($repository === null) {
            throw new \DomainException(sprintf(
                'That report needs the %s tables, which are not installed on this branch.',
                $what,
            ));
        }

        return $repository;
    }

    /** @return array<string, mixed> */
    private function wardOccupancy(?string $branch): array
    {
        $inpatient = $this->needs($this->inpatient, 'ward');
        $counts    = $inpatient->bedCounts($branch);
        $wards     = [];

        foreach ($inpatient->wards($branch, activeOnly: true) as $ward) {
            $per = $inpatient->bedCounts($branch, (string) $ward['id']);

            $wards[] = [
                'ward'      => (string) $ward['name'],
                'occupancy' => BedBoard::occupancy($per['total'], $per['occupied']),
            ];
        }

        return ['total' => BedBoard::occupancy($counts['total'], $counts['occupied']), 'wards' => $wards];
    }

    /** @return array<string, mixed> */
    private function admissions(?string $branch, string $from, string $to): array
    {
        $inpatient = $this->needs($this->inpatient, 'ward');
        $page      = $inpatient->admissions($branch, ['from' => $from, 'to' => $to], 500, 0);

        $byOutcome = [];
        $nights    = 0;

        foreach ($page['data'] as $admission) {
            $status = (string) $admission['status'];
            $byOutcome[$status] = ($byOutcome[$status] ?? 0) + 1;
            $nights += (int) $admission['charged_days'];
        }

        return [
            'rows'      => $page['data'],
            'total'     => $page['total'],
            'byOutcome' => $byOutcome,
            // The figure a manager reads: how much bed time the period used.
            'bedDays'   => $nights,
        ];
    }

    /** @return array<string, mixed> */
    private function claims(?string $branch, string $from, string $to): array
    {
        $payers = $this->needs($this->payers, 'insurance');
        $page   = $payers->claims($branch, ['from' => $from, 'to' => $to], 500, 0);

        $byStatus = [];

        foreach ($page['data'] as $claim) {
            $status = (string) $claim['status'];
            $byStatus[$status] = ($byStatus[$status] ?? 0) + 1;
        }

        return [
            'rows'     => $page['data'],
            'total'    => $page['total'],
            'claimed'  => $page['claimed'],
            'approved' => $page['approved'],
            // What the payers would not pay. The number a claims desk is
            // measured on, and the one nobody computes by hand.
            'shortfall' => max(0, $page['claimed'] - $page['approved']),
            'byStatus' => $byStatus,
        ];
    }

    /** @return array<string, mixed> */
    private function purchaseOrders(?string $branch): array
    {
        $procurement = $this->needs($this->procurement, 'procurement');
        $page        = $procurement->purchaseOrders($branch, ['outstanding' => true], 500, 0);

        return [
            'rows'        => $page['data'],
            'total'       => $page['total'],
            'committed'   => array_sum(array_map(
                static fn(array $o): int => (int) $o['total_amount'],
                $page['data'],
            )),
        ];
    }

    /** @return array<string, mixed> */
    private function expiringStock(?string $branch): array
    {
        $procurement = $this->needs($this->procurement, 'procurement');
        $today       = $this->work->today();
        $batches     = $procurement->expiringBatches(
            $branch,
            $this->work->now()->modify('+90 days')->format('Y-m-d'),
            500,
            0,
        );

        $rows  = [];
        $value = 0;

        foreach ($batches as $batch) {
            $atCost = max(0, (int) $batch['on_hand']) * (int) $batch['unit_cost'];
            $value += $atCost;

            $rows[] = $batch + [
                'daysToExpiry' => BatchPicker::daysUntilExpiry($batch['expires_on'] ?? null, $today),
                'hasExpired'   => BatchPicker::hasExpired($batch['expires_on'] ?? null, $today),
                'valueAtCost'  => $atCost,
            ];
        }

        // Valued at COST, like the stock report: medicine about to be thrown
        // away has cost the hospital what it paid, not what it hoped to sell
        // it for.
        return ['rows' => $rows, 'valueAtRisk' => $value];
    }

    /** @return array<string, mixed> */
    private function attendance(?string $branch, string $from, string $to): array
    {
        $schedule = $this->needs($this->schedule, 'appointment');
        $page     = $schedule->appointments($branch, ['from' => $from, 'to' => $to], 1000, 0);

        $byStatus = [];

        foreach ($page['data'] as $appointment) {
            $status = (string) $appointment['status'];
            $byStatus[$status] = ($byStatus[$status] ?? 0) + 1;
        }

        $booked  = $page['total'];
        $noShows = $byStatus['no_show'] ?? 0;

        return [
            'total'    => $booked,
            'byStatus' => $byStatus,
            // The figure a clinic manager actually wants, computed once here
            // rather than in every screen that shows it.
            'noShowRate' => $booked === 0 ? 0.0 : round($noShows / $booked * 100, 1),
        ];
    }

    /** @return array<string, mixed> */
    private function assetsDue(?string $branch): array
    {
        $assets = $this->needs($this->assets, 'asset');
        $page   = $assets->search($branch, [
            'due_by' => $this->work->now()->modify('+30 days')->format('Y-m-d'),
        ], 500, 0);

        return ['rows' => $page['data'], 'total' => $page['total']];
    }
}
