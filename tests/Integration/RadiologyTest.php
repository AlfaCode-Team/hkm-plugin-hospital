<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins\Hospital\Integration;

use AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\ValidationException;
use PHPUnit\Framework\TestCase;
use Plugins\Hospital\Application\Context\HospitalContext;
use Plugins\Hospital\Application\Services\RadiologyService;
use Plugins\Hospital\Domain\ValueObjects\Role;
use Plugins\Hospital\Infrastructure\Persistence\BillingRepository;
use Plugins\Hospital\Infrastructure\Persistence\CatalogRepository;
use Plugins\Hospital\Infrastructure\Persistence\Connection;
use Plugins\Hospital\Infrastructure\Persistence\RadiologyRepository;
use Plugins\Hospital\Infrastructure\Persistence\VisitRepository;
use Plugins\Hospital\Application\Support\AuditTrail;
use Plugins\Hospital\Application\Support\UnitOfWork;
use Tests\Unit\Plugins\Hospital\Support\HospitalHarness;

/**
 * Imaging on the real schema: a request is charged to the visit's bill in the
 * same write, the worklist is urgent-first, and a report is written once and
 * amended, never overwritten.
 *
 * The service is built here from the same collaborators Provider uses, because
 * Provider does not yet bind it. Once it does, these tests should resolve it
 * through the container instead.
 */
final class RadiologyTest extends TestCase
{
    private HospitalHarness $hms;
    private RadiologyService $radiology;

    private HospitalContext $admin;
    private HospitalContext $doctor;
    private HospitalContext $radiographer;
    private HospitalContext $nurse;
    private HospitalContext $cashier;

    private string $visitId;
    private string $patientId;

    protected function setUp(): void
    {
        $this->hms = HospitalHarness::start('hms_radiology', '2026-12-01 09:00:00');

        $this->admin        = $this->hms->user('batte', [Role::Admin]);
        $this->doctor       = $this->hms->user('okello', [Role::Doctor]);
        $this->radiographer = $this->hms->user('apio', [Role::Radiographer]);
        $this->nurse        = $this->hms->user('nakato', [Role::Nurse]);
        $this->cashier      = $this->hms->user('namara', [Role::Cashier]);

        $db = $this->hms->makeInScope(Connection::class)->db;

        $this->radiology = new RadiologyService(
            radiology: new RadiologyRepository($db),
            catalog:   $this->hms->makeInScope(CatalogRepository::class),
            visits:    $this->hms->makeInScope(VisitRepository::class),
            bills:     $this->hms->makeInScope(BillingRepository::class),
            billing:   $this->hms->billing(),
            audit:     $this->hms->makeInScope(AuditTrail::class),
            work:      $this->hms->makeInScope(UnitOfWork::class),
        );

        $patient = $this->hms->patients()->register($this->cashier, [
            'full_name' => 'Grace Achieng', 'sex' => 'female', 'age_years' => 41,
        ])['patient'];
        $this->patientId = (string) $patient['id'];

        $visit = $this->hms->visits()->open($this->cashier, [
            'patient_id' => $this->patientId, 'type' => 'opd',
        ]);
        $this->visitId = (string) ($visit['visit']['id'] ?? $visit['id']);
    }

    protected function tearDown(): void
    {
        $this->hms->stop();
    }

    private function modality(string $name, string $code, int $price, string $type = 'xray'): string
    {
        return (string) $this->radiology->createModality($this->admin, [
            'name' => $name, 'code' => $code, 'modality_type' => $type, 'price' => $price,
        ])['id'];
    }

    private function request(string $modalityId, string $urgency = 'routine', ?string $visitId = null): string
    {
        return (string) $this->radiology->raise($this->doctor, $visitId ?? $this->visitId, [
            'modality_id'         => $modalityId,
            'clinical_indication' => 'Cough for three weeks, weight loss',
            'urgency'             => $urgency,
        ])['order']['id'];
    }

    private function billItems(): array
    {
        return $this->hms->billing()->forVisit($this->cashier, $this->visitId)['items'];
    }

    // ── modalities ───────────────────────────────────────────────────────────

    public function test_a_modality_owns_a_catalogue_row_carrying_its_price(): void
    {
        $id = $this->modality('Chest X-ray', 'cxr', 50_000);

        $modality = $this->radiology->showModality($this->admin, $id);

        $this->assertSame('CXR', $modality['code']);
        $this->assertSame('Chest X-ray', $modality['name']);
        $this->assertSame(50_000, $modality['price']);
        $this->assertSame('imaging', $modality['service_type']);
        $this->assertTrue($modality['is_active']);
    }

    public function test_the_opening_price_is_in_the_price_history(): void
    {
        $id = $this->modality('Chest X-ray', 'cxr', 50_000);

        $history = $this->hms->rows(
            'SELECT * FROM hms_price_history WHERE catalog = :c AND item_id = :i',
            ['c' => 'services', 'i' => $this->radiology->showModality($this->admin, $id)['service_id']],
        );

        $this->assertCount(1, $history);
        $this->assertSame(0, (int) $history[0]['old_price']);
        $this->assertSame(50_000, (int) $history[0]['new_price']);
    }

    public function test_a_duplicate_code_on_the_branch_is_refused(): void
    {
        $this->modality('Chest X-ray', 'cxr', 50_000);

        $this->expectException(ValidationException::class);

        $this->modality('Chest film, portable', 'CXR', 60_000);
    }

    public function test_a_price_change_is_recorded_and_bills_at_the_new_price(): void
    {
        $id = $this->modality('Chest X-ray', 'cxr', 50_000);

        $this->radiology->updateModality($this->admin, $id, ['price' => 65_000]);

        $orderId = $this->request($id);
        $item    = array_values(array_filter(
            $this->billItems(),
            static fn(array $i): bool => (string) $i['source_id'] === $orderId,
        ))[0];

        $this->assertSame(65_000, (int) $item['unit_price']);
    }

    public function test_switching_a_modality_off_takes_it_off_offer_and_refuses_a_request(): void
    {
        $id = $this->modality('Chest X-ray', 'cxr', 50_000);

        $this->radiology->setModalityActive($this->admin, $id, false, ['reason' => 'Tube failed, awaiting part']);

        $this->expectException(ValidationException::class);

        $this->request($id);
    }

    public function test_switching_off_needs_a_reason(): void
    {
        $id = $this->modality('Chest X-ray', 'cxr', 50_000);

        $this->expectException(ValidationException::class);

        $this->radiology->setModalityActive($this->admin, $id, false, []);
    }

    // ── requests and the charge ─────────────────────────────────────────────

    public function test_a_request_is_charged_to_the_visit_in_the_same_write(): void
    {
        $id      = $this->modality('CT head', 'ct-head', 300_000, 'ct');
        $orderId = $this->request($id);

        $items = $this->billItems();

        $this->assertCount(1, $items);
        $this->assertSame($orderId, (string) $items[0]['source_id']);
        $this->assertSame('service', (string) $items[0]['item_type']);
        $this->assertSame(300_000, (int) $items[0]['line_total']);
    }

    public function test_a_request_without_a_clinical_indication_is_refused(): void
    {
        $id = $this->modality('Chest X-ray', 'cxr', 50_000);

        try {
            $this->radiology->raise($this->doctor, $this->visitId, [
                'modality_id' => $id, 'clinical_indication' => '   ',
            ]);
            $this->fail('A request with no indication was accepted.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('clinical_indication', $e->errors);
        }

        $this->assertSame([], $this->billItems(), 'A refused request must not charge anybody.');
    }

    public function test_a_nurse_may_read_but_not_request(): void
    {
        $id = $this->modality('Chest X-ray', 'cxr', 50_000);

        $this->expectException(\AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\SecurityException::class);

        $this->radiology->raise($this->nurse, $this->visitId, [
            'modality_id' => $id, 'clinical_indication' => 'Chest pain',
        ]);
    }

    public function test_a_stat_request_is_on_the_worklist_ahead_of_routine_ones(): void
    {
        $id = $this->modality('Chest X-ray', 'cxr', 50_000);

        $this->request($id, 'routine');
        $stat = $this->request($id, 'stat');

        $worklist = $this->radiology->worklist($this->radiographer);

        $this->assertSame($stat, (string) $worklist[0]['id']);
        $this->assertSame(['stat', 'routine'], array_column($worklist, 'urgency'));
    }

    public function test_a_study_booked_for_a_later_day_is_not_on_today_s_worklist(): void
    {
        $id      = $this->modality('Chest X-ray', 'cxr', 50_000);
        $today   = $this->request($id);
        $future  = $this->request($id);

        $this->radiology->reschedule($this->radiographer, $future, ['scheduled_date' => '2026-12-05']);

        $ids = array_column($this->radiology->worklist($this->radiographer), 'id');

        $this->assertContains($today, $ids);
        $this->assertNotContains($future, $ids);
    }

    public function test_a_study_booked_for_today_is_on_the_worklist(): void
    {
        $id     = $this->modality('Chest X-ray', 'cxr', 50_000);
        $booked = $this->request($id);

        $this->radiology->reschedule($this->radiographer, $booked, ['scheduled_date' => '2026-12-01']);

        $this->assertContains($booked, array_column($this->radiology->worklist($this->radiographer), 'id'));
    }

    // ── the report ──────────────────────────────────────────────────────────

    public function test_a_study_must_be_performed_before_it_is_reported(): void
    {
        $orderId = $this->request($this->modality('Chest X-ray', 'cxr', 50_000));

        $this->expectException(\DomainException::class);

        $this->radiology->report($this->radiographer, $orderId, [
            'findings' => 'Clear.', 'impression' => 'Normal.',
        ]);
    }

    public function test_a_report_is_written_once_with_findings_and_impression_apart(): void
    {
        $orderId = $this->request($this->modality('Chest X-ray', 'cxr', 50_000));
        $this->radiology->perform($this->radiographer, $orderId, ['notes' => 'PA view']);

        $view = $this->radiology->report($this->radiographer, $orderId, [
            'findings'       => 'Clear lung fields. Heart size normal.',
            'impression'     => 'No acute chest pathology.',
            'recommendation' => 'Review if symptoms persist.',
        ]);

        $this->assertSame('reported', $view['order']['status']);
        $this->assertSame('Clear lung fields. Heart size normal.', $view['report']['findings']);
        $this->assertSame('No acute chest pathology.', $view['report']['impression']);
        $this->assertSame(1, $view['report']['version']);
        $this->assertCount(1, $view['reports']);
    }

    public function test_a_reported_study_is_corrected_by_amendment_and_the_old_report_is_kept(): void
    {
        $orderId = $this->request($this->modality('Chest X-ray', 'cxr', 50_000));
        $this->radiology->perform($this->radiographer, $orderId, []);
        $this->radiology->report($this->radiographer, $orderId, [
            'findings' => 'Opacity right base.', 'impression' => 'Possible consolidation.',
        ]);

        $view = $this->radiology->amendReport($this->radiographer, $orderId, [
            'findings'   => 'Opacity right base, improved.',
            'impression' => 'Resolving consolidation.',
            'reason'     => 'Compared with the earlier film',
        ]);

        $this->assertSame(2, $view['report']['version']);
        $this->assertSame('Compared with the earlier film', $view['report']['amendment_reason']);
        $this->assertCount(2, $view['reports']);
        $this->assertSame(1, $view['reports'][0]['version']);
        $this->assertTrue($view['reports'][0]['is_voided']);
        $this->assertSame('Superseded by an amendment', $view['reports'][0]['void_reason']);
        $this->assertFalse($view['reports'][1]['is_voided']);
    }

    public function test_an_amendment_needs_a_reason(): void
    {
        $orderId = $this->request($this->modality('Chest X-ray', 'cxr', 50_000));
        $this->radiology->perform($this->radiographer, $orderId, []);
        $this->radiology->report($this->radiographer, $orderId, [
            'findings' => 'Clear.', 'impression' => 'Normal.',
        ]);

        $this->expectException(ValidationException::class);

        $this->radiology->amendReport($this->radiographer, $orderId, [
            'findings' => 'Clear.', 'impression' => 'Normal.', 'reason' => '',
        ]);
    }

    public function test_a_study_not_yet_reported_is_written_not_amended(): void
    {
        $orderId = $this->request($this->modality('Chest X-ray', 'cxr', 50_000));
        $this->radiology->perform($this->radiographer, $orderId, []);

        $this->expectException(\DomainException::class);

        $this->radiology->amendReport($this->radiographer, $orderId, [
            'findings' => 'Clear.', 'impression' => 'Normal.', 'reason' => 'Typo',
        ]);
    }

    // ── cancel and void ─────────────────────────────────────────────────────

    public function test_a_charged_request_cannot_be_cancelled_while_the_charge_stands(): void
    {
        $orderId = $this->request($this->modality('Chest X-ray', 'cxr', 50_000));

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('still charged');

        $this->radiology->cancel($this->radiographer, $orderId, ['reason' => 'Patient went home']);
    }

    public function test_a_charged_request_cannot_be_voided_while_the_charge_stands(): void
    {
        $orderId = $this->request($this->modality('Chest X-ray', 'cxr', 50_000));

        $this->expectException(\DomainException::class);

        $this->radiology->voidOrder($this->radiographer, $orderId, ['reason' => 'Entered for the wrong patient']);
    }

    public function test_a_performed_study_cannot_be_voided(): void
    {
        $orderId = $this->request($this->modality('Chest X-ray', 'cxr', 50_000));
        $this->radiology->perform($this->radiographer, $orderId, []);

        $this->expectException(\DomainException::class);

        $this->radiology->voidOrder($this->radiographer, $orderId, ['reason' => 'Entered for the wrong patient']);
    }

    // ── lists ───────────────────────────────────────────────────────────────

    public function test_the_order_list_filters_by_status_and_urgency(): void
    {
        $id     = $this->modality('Chest X-ray', 'cxr', 50_000);
        $this->request($id, 'routine');
        $stat = $this->request($id, 'stat');

        $result = $this->radiology->listOrders($this->radiographer, ['urgency' => 'stat']);

        $this->assertSame(1, $result['total']);
        $this->assertSame($stat, (string) $result['data'][0]['id']);
    }

    public function test_the_order_list_refuses_a_range_that_ends_before_it_starts(): void
    {
        $this->expectException(ValidationException::class);

        $this->radiology->listOrders($this->radiographer, ['from' => '2026-12-05', 'to' => '2026-12-01']);
    }

    public function test_a_nurse_can_read_the_report_she_is_nursing_from(): void
    {
        $orderId = $this->request($this->modality('Chest X-ray', 'cxr', 50_000));
        $this->radiology->perform($this->radiographer, $orderId, []);
        $this->radiology->report($this->radiographer, $orderId, [
            'findings' => 'Clear.', 'impression' => 'Normal.',
        ]);

        $view = $this->radiology->showOrder($this->nurse, $orderId);

        $this->assertSame('Normal.', $view['report']['impression']);
    }
}
