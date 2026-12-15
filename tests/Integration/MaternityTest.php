<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins\Hospital\Integration;

use AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\ValidationException;
use PHPUnit\Framework\TestCase;
use Plugins\Hospital\Application\Context\HospitalContext;
use Plugins\Hospital\Application\Services\MaternityService;
use Plugins\Hospital\Domain\ValueObjects\CatalogKind;
use Plugins\Hospital\Domain\ValueObjects\Role;
use Plugins\Hospital\Infrastructure\Persistence\CatalogRepository;
use Plugins\Hospital\Infrastructure\Persistence\Connection;
use Plugins\Hospital\Infrastructure\Persistence\MaternityRepository;
use Plugins\Hospital\Infrastructure\Persistence\VisitRepository;
use Plugins\Hospital\Application\Support\AuditTrail;
use Plugins\Hospital\Application\Support\UnitOfWork;
use Tests\Unit\Plugins\Hospital\Support\HospitalHarness;

/**
 * The maternity department on the real schema: the ANC register, antenatal
 * contacts, deliveries during an admission, newborns registered as patients,
 * postnatal checks and the DHIS2 counts.
 *
 * The service is built here from the collaborators Provider resolves, because
 * Provider does not bind MaternityServiceContract yet (see the merge notes).
 */
final class MaternityTest extends TestCase
{
    private HospitalHarness $hms;
    private MaternityService $maternity;

    private HospitalContext $admin;
    private HospitalContext $midwife;
    private HospitalContext $doctor;
    private HospitalContext $cashier;
    private HospitalContext $triage;

    private string $wardId;
    private string $bedId;

    protected function setUp(): void
    {
        $this->hms = HospitalHarness::start('hms_maternity', '2026-12-01 09:00:00');

        $this->admin   = $this->hms->user('batte', [Role::Admin]);
        $this->midwife = $this->hms->user('apio', [Role::Midwife]);
        $this->doctor  = $this->hms->user('okello', [Role::Doctor]);
        $this->cashier = $this->hms->user('namara', [Role::Cashier]);
        $this->triage  = $this->hms->user('nakato', [Role::Triage]);

        $ward = $this->hms->inpatient()->createWard($this->admin, [
            'code' => 'MAT', 'name' => 'Maternity', 'daily_rate' => 30_000,
        ]);
        $this->wardId = (string) $ward['id'];
        $this->bedId  = (string) $this->hms->inpatient()
            ->createBed($this->admin, ['ward_id' => $this->wardId, 'bed_no' => '1'])['id'];

        $db = $this->hms->makeInScope(Connection::class)->db;

        $this->maternity = new MaternityService(
            maternity: new MaternityRepository($db),
            visits:    $this->hms->makeInScope(VisitRepository::class),
            catalog:   $this->hms->makeInScope(CatalogRepository::class),
            inpatient: $this->hms->inpatient(),
            patients:  $this->hms->patients(),
            clinical:  $this->hms->clinical(),
            billing:   $this->hms->billing(),
            audit:     $this->hms->makeInScope(AuditTrail::class),
            work:      $this->hms->makeInScope(UnitOfWork::class),
        );
    }

    protected function tearDown(): void
    {
        $this->hms->stop();
    }

    /** A registered woman with an OPD visit, and her pregnancy opened on the register. */
    private function openedPregnancy(string $name = 'Grace Achieng'): array
    {
        $patient = $this->hms->patients()->register($this->cashier, [
            'full_name' => $name, 'sex' => 'female', 'age_years' => 26,
        ])['patient'];
        $patientId = (string) $patient['id'];

        $visit   = $this->hms->visits()->open($this->cashier, ['patient_id' => $patientId, 'type' => 'opd']);
        $visitId = (string) ($visit['visit']['id'] ?? $visit['id']);

        $pregnancy = $this->maternity->openPregnancy($this->midwife, [
            'patient_id' => $patientId, 'gravida' => 2, 'para' => 1, 'lmp' => '2026-08-01',
        ])['pregnancy'];

        return [$patientId, $visitId, (string) $pregnancy['id']];
    }

    /** An admission for a woman in labour, on the maternity ward. */
    private function admittedFor(string $patientId): string
    {
        $visit = $this->hms->visits()->open($this->cashier, ['patient_id' => $patientId, 'type' => 'opd', 'complaint' => 'Labour']);
        $visitId = (string) ($visit['visit']['id'] ?? $visit['id']);

        $admission = $this->hms->inpatient()->admit($this->doctor, [
            'visit_id' => $visitId, 'bed_id' => $this->bedId, 'expected_days' => 2, 'reason' => 'In labour',
        ]);

        return (string) ($admission['admission']['id'] ?? $admission['id']);
    }

    // ── The register ─────────────────────────────────────────────────────────

    public function test_opening_a_pregnancy_from_the_lmp_stores_naegeles_due_date(): void
    {
        [, , $id] = $this->openedPregnancy();

        $row = $this->maternity->pregnancy($this->midwife, $id)['pregnancy'];

        $this->assertSame('2027-05-08', $row['edd']); // 1 Aug 2026 + 280 days
        $this->assertSame('lmp', $row['edd_source']);
        $this->assertSame('active', $row['status']);
    }

    public function test_a_second_open_pregnancy_for_the_same_woman_is_refused(): void
    {
        [$patientId] = $this->openedPregnancy();

        $this->expectException(ValidationException::class);
        $this->maternity->openPregnancy($this->midwife, [
            'patient_id' => $patientId, 'gravida' => 3, 'lmp' => '2026-09-01',
        ]);
    }

    public function test_a_typed_due_date_beside_an_lmp_is_refused(): void
    {
        $patient = $this->hms->patients()->register($this->cashier, [
            'full_name' => 'Mary Auma', 'sex' => 'female', 'age_years' => 30,
        ])['patient'];

        $this->expectException(ValidationException::class);
        $this->maternity->openPregnancy($this->midwife, [
            'patient_id' => (string) $patient['id'], 'gravida' => 1, 'lmp' => '2026-08-01', 'edd' => '2027-01-01',
        ]);
    }

    public function test_a_scan_revision_is_recorded_with_the_date_it_replaced(): void
    {
        [, , $id] = $this->openedPregnancy();

        $this->maternity->reviseDueDate($this->midwife, $id, [
            'edd' => '2027-05-16', 'scan_date' => '2026-11-20', 'reason' => 'Dating scan at 16 weeks',
        ]);

        $row = $this->maternity->pregnancy($this->midwife, $id)['pregnancy'];
        $this->assertSame('2027-05-16', $row['edd']);
        $this->assertSame('scan', $row['edd_source']);
        $this->assertSame('2027-05-08', $row['edd_revised_from']);
    }

    public function test_the_register_reads_gestation_from_the_stored_due_date(): void
    {
        [, , $id] = $this->openedPregnancy();

        $gestation = $this->maternity->pregnancy($this->midwife, $id)['pregnancy']['gestation'];

        // 1 Dec 2026 is 122 days after the LMP: 17 weeks and 3 days.
        $this->assertSame(17, $gestation['weeks']);
        $this->assertSame(3, $gestation['days']);
        $this->assertSame(2, $gestation['trimester']);
    }

    // ── Antenatal contacts ───────────────────────────────────────────────────

    public function test_an_antenatal_contact_needs_a_real_visit_of_the_same_patient(): void
    {
        [, , $pregnancyId] = $this->openedPregnancy();
        [, $otherVisitId] = $this->openedPregnancy('Sarah Nabirye');

        $this->expectException(ValidationException::class);
        $this->maternity->recordAncContact($this->midwife, $pregnancyId, [
            'visit_id' => $otherVisitId, 'contact_no' => 1,
        ]);
    }

    public function test_hiv_result_known_without_a_screening_is_refused(): void
    {
        [$patientId, $visitId, $pregnancyId] = $this->openedPregnancy();

        $this->expectException(ValidationException::class);
        $this->maternity->recordAncContact($this->midwife, $pregnancyId, [
            'visit_id' => $visitId, 'contact_no' => 1, 'hiv_test_done' => '1', 'hiv_result_known' => '1',
        ]);
    }

    public function test_a_contact_records_the_gestation_it_was_at(): void
    {
        [, $visitId, $pregnancyId] = $this->openedPregnancy();

        $result = $this->maternity->recordAncContact($this->midwife, $pregnancyId, [
            'visit_id' => $visitId, 'contact_no' => 1, 'contact_date' => '2026-12-01', 'fundal_height_cm' => 18,
        ]);

        $this->assertSame(17, $result['gestation_weeks']);
        $this->assertSame(1, $result['contact_no']);
    }

    public function test_a_contact_number_is_used_once_per_pregnancy(): void
    {
        [, $visitId, $pregnancyId] = $this->openedPregnancy();
        $this->maternity->recordAncContact($this->midwife, $pregnancyId, [
            'visit_id' => $visitId, 'contact_no' => 1,
        ]);

        $this->expectException(ValidationException::class);
        $this->maternity->recordAncContact($this->midwife, $pregnancyId, [
            'visit_id' => $visitId, 'contact_no' => 1,
        ]);
    }

    // ── Deliveries, newborns and postnatal care ──────────────────────────────

    public function test_a_delivery_is_recorded_during_an_admission_and_closes_the_pregnancy(): void
    {
        [$patientId, , $pregnancyId] = $this->openedPregnancy();
        $admissionId = $this->admittedFor($patientId);

        $delivery = $this->maternity->recordDelivery($this->midwife, $pregnancyId, [
            'admission_id' => $admissionId, 'delivered_at' => '2026-12-01 09:00:00', 'mode' => 'svd',
        ]);

        $this->assertSame('svd', $delivery['mode']);
        $this->assertSame('delivered', $this->maternity->pregnancy($this->midwife, $pregnancyId)['pregnancy']['status']);
    }

    public function test_one_admission_takes_one_delivery(): void
    {
        [$patientId, , $pregnancyId] = $this->openedPregnancy();
        $admissionId = $this->admittedFor($patientId);

        $this->maternity->recordDelivery($this->midwife, $pregnancyId, [
            'admission_id' => $admissionId, 'delivered_at' => '2026-12-01 09:00:00', 'mode' => 'svd',
        ]);

        $this->expectException(ValidationException::class);
        $this->maternity->recordDelivery($this->midwife, $pregnancyId, [
            'admission_id' => $admissionId, 'delivered_at' => '2026-12-01 09:00:00', 'mode' => 'svd',
        ]);
    }

    public function test_the_last_day_of_a_period_is_counted(): void
    {
        // THE REGRESSION THIS PINS. The windows bound `delivered_at < :to` and
        // bound `:to` as the raw end date, so a delivery at 08:00 on the last
        // day of the window was not less than midnight on that day and vanished
        // — from the midwife's list and from the DHIS2 return built on the same
        // queries. Found by the DHIS2 department, which was reading these
        // counts; verified here against the real schema.
        [$patientId, , $pregnancyId] = $this->openedPregnancy();

        $this->maternity->recordDelivery($this->midwife, $pregnancyId, [
            'admission_id'     => $this->admittedFor($patientId),
            'delivered_at'     => '2026-12-01 09:00:00',
            'mode'             => 'caesarean',
            'maternal_outcome' => 'died',
            'maternal_death_reason' => 'Haemorrhage',
        ]);

        // A period ending ON that date must include it.
        $figures = $this->maternity->indicators($this->admin, [
            'from' => '2026-11-01', 'to' => '2026-12-01',
        ]);

        $byMode = [];

        foreach ((array) $figures['deliveriesByMode'] as $row) {
            $byMode[(string) $row['mode']] = (int) $row['count'];
        }

        self::assertSame(1, $byMode['caesarean'] ?? 0, 'the last day of the period was dropped');
        self::assertSame(
            1,
            (int) $figures['totals']['maternalDeaths'],
            'a maternal death on the last day was dropped',
        );

        // And the midwife's own list agrees with the figures.
        $listed = $this->maternity->deliveries($this->midwife, [
            'from' => '2026-11-01', 'to' => '2026-12-01',
        ]);

        self::assertSame(1, (int) $listed['total'], 'the deliveries list dropped the last day');
    }

    // ── The delivery fee, and taking it back ─────────────────────────────────
    //
    // The charging path had NO coverage at all when this department was
    // written — the author said so plainly — and voiding a charged delivery
    // was then changed to withdraw the fee rather than refuse. Changed
    // behaviour on an untested path is exactly the combination that ships a
    // wrong bill, so these four exercise it end to end against the real
    // billing service.

    /** @return array{0: string, 1: string, 2: string} delivery id, visit id, bill id */
    private function chargedDelivery(int $price = 120_000): array
    {
        $serviceId = (string) $this->hms->catalog()->create($this->admin, CatalogKind::Service, [
            'name' => 'Normal delivery', 'price' => $price,
        ])['id'];

        [$patientId, , $pregnancyId] = $this->openedPregnancy();
        $admissionId = $this->admittedFor($patientId);

        $delivery = $this->maternity->recordDelivery($this->midwife, $pregnancyId, [
            'admission_id' => $admissionId,
            'delivered_at' => '2026-12-01 09:00:00',
            'mode'         => 'svd',
            'service_ids'  => $serviceId,
        ]);

        $deliveryId = (string) $delivery['id'];
        $visitId    = (string) $this->maternity->delivery($this->midwife, $deliveryId)['visit_id'];
        $bill       = $this->hms->billing()->forVisit($this->cashier, $visitId);

        self::assertNotNull($bill['bill'], 'the delivery raised no bill at all');

        return [$deliveryId, $visitId, (string) $bill['bill']['id']];
    }

    public function test_a_delivery_fee_lands_on_the_mothers_bill(): void
    {
        [$deliveryId, , $billId] = $this->chargedDelivery();

        $bill = $this->hms->billing()->show($this->cashier, $billId);

        // The ward's daily rate is on this bill too, so the delivery fee is
        // asserted as its own line rather than as the bill's total.
        $lines = array_values(array_filter(
            (array) $bill['items'],
            static fn(array $i): bool => (string) $i['description'] === 'Normal delivery',
        ));

        self::assertCount(1, $lines, 'the delivery fee is not on the bill');
        self::assertSame(120_000, (int) $lines[0]['line_total']);
        self::assertSame(
            120_000,
            (int) $this->maternity->delivery($this->midwife, $deliveryId)['charged_amount'],
        );
    }

    public function test_voiding_a_delivery_withdraws_the_fee_it_raised(): void
    {
        [$deliveryId, , $billId] = $this->chargedDelivery();

        $before = (int) $this->hms->billing()->show($this->cashier, $billId)['bill']['total'];

        $this->maternity->voidDelivery($this->midwife, $deliveryId, ['reason' => 'Recorded on the wrong mother']);

        $after = $this->hms->billing()->show($this->cashier, $billId);

        self::assertSame($before - 120_000, (int) $after['bill']['total'], 'the fee was not withdrawn');

        // And the line is gone from the live items, not merely subtracted.
        $live = array_filter(
            (array) $after['items'],
            static fn(array $i): bool => (string) $i['description'] === 'Normal delivery',
        );

        self::assertSame([], array_values($live), 'the withdrawn line is still live on the bill');
    }

    public function test_a_voided_delivery_no_longer_claims_a_charge(): void
    {
        // The defect this replaced: `charged_amount` was written once and
        // never reset, so a delivery stayed unvoidable for ever once charged.
        [$deliveryId, , ] = $this->chargedDelivery();

        $this->maternity->voidDelivery($this->midwife, $deliveryId, ['reason' => 'Duplicate record']);

        // Read straight from the table: the service will not return a voided
        // delivery, which is correct and is also why the stale column was
        // invisible in the first place.
        $rows = $this->hms->rows(
            'SELECT charged_amount, charged_sources, is_voided FROM hms_deliveries WHERE id = :id',
            ['id' => $deliveryId],
        );

        self::assertCount(1, $rows);
        self::assertSame(0, (int) $rows[0]['charged_amount']);
        self::assertNull($rows[0]['charged_sources']);
        self::assertTrue((bool) $rows[0]['is_voided']);
    }

    public function test_a_paid_delivery_fee_cannot_be_quietly_withdrawn(): void
    {
        // The one case that really is a refund. Billing refuses, and the
        // refusal must reach the midwife rather than leaving the mother paid
        // against a bill smaller than what she handed over.
        [$deliveryId, , $billId] = $this->chargedDelivery();

        $total = (int) $this->hms->billing()->show($this->cashier, $billId)['bill']['total'];

        $cashier = $this->hms->user('paying', [Role::Cashier]);
        $cashier = $cashier->withShift((string) $this->hms->shifts()->open($cashier, ['opening_float' => 0])['id']);
        $this->hms->billing()->pay($cashier, $billId, ['amount' => $total, 'tendered' => $total]);

        $this->expectException(\DomainException::class);
        $this->maternity->voidDelivery($this->midwife, $deliveryId, ['reason' => 'Recorded in error']);
    }

    public function test_a_live_birth_needs_apgar_scores(): void
    {
        [$patientId, , $pregnancyId] = $this->openedPregnancy();
        $deliveryId = (string) $this->maternity->recordDelivery($this->midwife, $pregnancyId, [
            'admission_id' => $this->admittedFor($patientId), 'delivered_at' => '2026-12-01 09:00:00', 'mode' => 'svd',
        ])['id'];

        $this->expectException(ValidationException::class);
        $this->maternity->registerBirth($this->midwife, $deliveryId, [
            'sex' => 'female', 'outcome' => 'live_birth',
        ]);
    }

    public function test_twins_are_each_registered_as_a_patient_in_order(): void
    {
        [$patientId, , $pregnancyId] = $this->openedPregnancy();
        $deliveryId = (string) $this->maternity->recordDelivery($this->midwife, $pregnancyId, [
            'admission_id' => $this->admittedFor($patientId), 'delivered_at' => '2026-12-01 09:00:00', 'mode' => 'assisted_vaginal',
        ])['id'];

        $first = $this->maternity->registerBirth($this->midwife, $deliveryId, [
            'sex' => 'male', 'outcome' => 'live_birth', 'apgar_1' => 8, 'apgar_5' => 9,
        ]);
        $second = $this->maternity->registerBirth($this->midwife, $deliveryId, [
            'sex' => 'female', 'outcome' => 'live_birth', 'apgar_1' => 7, 'apgar_5' => 9,
        ]);

        $births = $this->maternity->delivery($this->midwife, $deliveryId)['births'];
        $this->assertCount(2, $births);
        $this->assertSame([1, 2], array_map(static fn(array $b): int => (int) $b['birth_order'], $births));
        $this->assertNotSame($first['patient_id'] ?? null, $second['patient_id'] ?? null);
    }

    public function test_a_delivery_with_babies_cannot_be_voided(): void
    {
        [$patientId, , $pregnancyId] = $this->openedPregnancy();
        $deliveryId = (string) $this->maternity->recordDelivery($this->midwife, $pregnancyId, [
            'admission_id' => $this->admittedFor($patientId), 'delivered_at' => '2026-12-01 09:00:00', 'mode' => 'svd',
        ])['id'];
        $this->maternity->registerBirth($this->midwife, $deliveryId, [
            'sex' => 'male', 'outcome' => 'fresh_stillbirth',
        ]);

        $this->expectException(ValidationException::class);
        $this->maternity->voidDelivery($this->admin, $deliveryId, ['reason' => 'Recorded in error']);
    }

    public function test_a_maternal_death_needs_its_cause(): void
    {
        [$patientId, , $pregnancyId] = $this->openedPregnancy();

        $this->expectException(ValidationException::class);
        $this->maternity->recordDelivery($this->midwife, $pregnancyId, [
            'admission_id' => $this->admittedFor($patientId), 'delivered_at' => '2026-12-01 09:00:00',
            'mode' => 'caesarean', 'maternal_outcome' => 'died',
        ]);
    }

    public function test_a_postnatal_visit_is_counted_from_the_delivery_date(): void
    {
        [$patientId, $visitId, $pregnancyId] = $this->openedPregnancy();
        $deliveryId = (string) $this->maternity->recordDelivery($this->midwife, $pregnancyId, [
            'admission_id' => $this->admittedFor($patientId), 'delivered_at' => '2026-12-01 09:00:00', 'mode' => 'svd',
        ])['id'];

        $visit = $this->hms->visits()->open($this->cashier, ['patient_id' => $patientId, 'type' => 'opd']);
        $postnatalVisitId = (string) ($visit['visit']['id'] ?? $visit['id']);

        $record = $this->maternity->recordPostnatal($this->midwife, $deliveryId, [
            'visit_id' => $postnatalVisitId, 'contact_date' => '2026-12-01', 'uterus' => 'well_contracted',
        ]);

        $this->assertSame(0, $record['day_since_delivery']); // the harness clock is the delivery day
    }

    // ── Figures ──────────────────────────────────────────────────────────────

    public function test_the_figures_count_contacts_and_deliveries_by_mode_for_the_period(): void
    {
        [$patientId, $visitId, $pregnancyId] = $this->openedPregnancy();
        $this->maternity->recordAncContact($this->midwife, $pregnancyId, [
            'visit_id' => $visitId, 'contact_no' => 1, 'contact_date' => '2026-12-01',
        ]);
        $this->maternity->recordDelivery($this->midwife, $pregnancyId, [
            'admission_id' => $this->admittedFor($patientId), 'delivered_at' => '2026-12-01 09:00:00', 'mode' => 'caesarean',
        ]);

        $figures = $this->maternity->indicators($this->admin, ['from' => '2026-12-01', 'to' => '2026-12-31']);

        $this->assertSame(1, $figures['totals']['deliveries']);
        $this->assertSame(1, array_sum(array_column($figures['ancByContactNumber'], 'count')));
    }

    public function test_the_figures_refuse_a_period_that_ends_before_it_starts(): void
    {
        $this->expectException(ValidationException::class);
        $this->maternity->indicators($this->admin, ['from' => '2026-12-31', 'to' => '2026-12-01']);
    }

    public function test_a_triage_nurse_cannot_open_a_pregnancy(): void
    {
        $patient = $this->hms->patients()->register($this->cashier, [
            'full_name' => 'Rose Adong', 'sex' => 'female', 'age_years' => 22,
        ])['patient'];

        $this->expectException(\Throwable::class);
        $this->maternity->openPregnancy($this->triage, [
            'patient_id' => (string) $patient['id'], 'gravida' => 1, 'lmp' => '2026-08-01',
        ]);
    }
}
