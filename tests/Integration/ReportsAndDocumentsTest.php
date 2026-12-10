<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins\Hospital\Integration;

use PHPUnit\Framework\TestCase;
use Plugins\Hospital\Application\Context\HospitalContext;
use Plugins\Hospital\Domain\ValueObjects\CatalogKind;
use Plugins\Hospital\Domain\ValueObjects\Role;
use Tests\Unit\Plugins\Hospital\Support\HospitalHarness;

/**
 * The reports the later domains made possible, and the two documents Medic
 * prints that v1 did not.
 */
final class ReportsAndDocumentsTest extends TestCase
{
    private HospitalHarness $hms;
    private HospitalContext $admin;
    private HospitalContext $cashier;
    private HospitalContext $doctor;

    private string $serviceId;

    protected function setUp(): void
    {
        $this->hms = HospitalHarness::start('hms_reports2', '2026-12-01 09:00:00');

        $this->admin   = $this->hms->user('batte', [Role::Admin]);
        $this->cashier = $this->hms->user('nakato', [Role::Cashier]);
        $this->doctor  = $this->hms->user('mukasa', [Role::Doctor]);

        $this->serviceId = (string) $this->hms->catalog()->create($this->admin, CatalogKind::Service, [
            'name' => 'Consultation', 'price' => 60_000,
        ])['id'];
    }

    protected function tearDown(): void
    {
        $this->hms->stop();
    }

    /** @return array{patient: string, visit: string, bill: string} */
    private function visit(string $name = 'Report Patient'): array
    {
        $patient = $this->hms->patients()->register($this->cashier, ['full_name' => $name])['patient'];

        $visit = $this->hms->visits()->open($this->cashier, [
            'patient_id' => $patient['id'], 'type' => 'opd', 'service_ids' => [$this->serviceId],
        ]);

        $visitId = (string) ($visit['visit']['id'] ?? $visit['id']);

        return [
            'patient' => (string) $patient['id'],
            'visit'   => $visitId,
            'bill'    => (string) $this->hms->billing()->forVisit($this->cashier, $visitId)['bill']['id'],
        ];
    }

    // ── The new reports ──────────────────────────────────────────────────────

    public function test_every_declared_report_actually_runs(): void
    {
        // The list and the dispatcher drift the moment one is added to only
        // one of them, and the result is a report name that answers 500.
        foreach ($this->hms->reports()->available() as $name) {
            $result = $this->hms->reports()->run($this->admin, $name, []);

            self::assertSame($name, $result['report']);
            self::assertArrayHasKey('data', $result);
        }
    }

    public function test_the_ward_report_counts_beds_and_does_not_divide_by_zero(): void
    {
        // A hospital with no ward yet.
        $empty = $this->hms->reports()->run($this->admin, 'ward_occupancy', []);
        self::assertSame(0.0, $empty['data']['total']['rate']);

        $ward = $this->hms->inpatient()->createWard($this->admin, [
            'code' => 'GEN', 'name' => 'General', 'daily_rate' => 30_000,
        ]);
        $bedA = $this->hms->inpatient()->createBed($this->admin,
            ['ward_id' => (string) $ward['id'], 'bed_no' => '1'])['id'];
        $this->hms->inpatient()->createBed($this->admin,
            ['ward_id' => (string) $ward['id'], 'bed_no' => '2']);

        $case = $this->visit('Admitted Patient');
        $this->hms->inpatient()->admit($this->doctor, [
            'visit_id' => $case['visit'], 'bed_id' => (string) $bedA,
        ]);

        $report = $this->hms->reports()->run($this->admin, 'ward_occupancy', []);

        self::assertSame(2, $report['data']['total']['total']);
        self::assertSame(1, $report['data']['total']['occupied']);
        self::assertSame(50.0, $report['data']['total']['rate']);
        self::assertSame('General', (string) $report['data']['wards'][0]['ward']);
    }

    public function test_the_claims_report_reports_the_shortfall(): void
    {
        $payerId = (string) $this->hms->payers()->createPayer($this->admin, [
            'code' => 'UAP', 'name' => 'UAP', 'copay_percent' => 0,
        ])['id'];

        $case   = $this->visit('Insured Patient');
        $member = $this->hms->payers()->registerMember($this->cashier, [
            'payer_id' => $payerId, 'patient_id' => $case['patient'], 'member_no' => 'M-1',
        ]);

        $claimId = (string) $this->hms->payers()->attachToBill($this->cashier, $case['bill'],
            ['member_id' => (string) $member['id']])['claim']['id'];

        $this->hms->payers()->decideClaim($this->admin, $claimId, [
            'status' => 'partially_approved', 'approved_amount' => 40_000,
            'notes'  => 'Allowed at panel rate.',
        ]);

        $report = $this->hms->reports()->run($this->admin, 'claims_summary', []);

        self::assertSame(60_000, $report['data']['claimed']);
        self::assertSame(40_000, $report['data']['approved']);
        // The number a claims desk is measured on, and the one nobody
        // computes by hand.
        self::assertSame(20_000, $report['data']['shortfall']);
    }

    public function test_the_attendance_report_gives_a_no_show_rate(): void
    {
        $patient = $this->hms->patients()->register($this->cashier, ['full_name' => 'Booked Patient'])['patient'];

        foreach (['09:00:00', '10:00:00', '11:00:00', '12:00:00'] as $at) {
            $this->hms->schedule()->book($this->cashier, [
                'patient_id' => $patient['id'], 'starts_at' => '2026-12-01 ' . $at, 'minutes' => 30,
            ]);
        }

        $this->hms->clock->setTo('2026-12-01 23:00:00');
        $this->hms->schedule()->sweepNoShows($this->cashier, []);

        $report = $this->hms->reports()->run($this->admin, 'appointment_attendance', [
            'from' => '2026-12-01', 'to' => '2026-12-01',
        ]);

        self::assertSame(4, $report['data']['total']);
        self::assertSame(100.0, $report['data']['noShowRate']);
    }

    public function test_the_expiry_report_values_what_is_at_risk_at_cost(): void
    {
        $vendorId = (string) $this->hms->procurement()->createVendor($this->admin,
            ['code' => 'ABC', 'name' => 'Abacus'])['id'];
        $this->hms->procurement()->createLocation($this->admin,
            ['code' => 'MAIN', 'name' => 'Main store', 'is_default' => true]);

        $medicineId = (string) $this->hms->catalog()->create($this->admin, CatalogKind::Medicine, [
            'name' => 'Short-dated drug', 'unit' => 'tablet', 'sell_price' => 900, 'buy_price' => 400,
        ])['id'];

        $order = $this->hms->procurement()->createPurchaseOrder($this->admin, [
            'vendor_id' => $vendorId,
            'items'     => [['medicine_id' => $medicineId, 'quantity' => 100, 'unit_cost' => 400]],
        ]);
        $orderId = (string) $order['order']['id'];
        $this->hms->procurement()->approvePurchaseOrder($this->admin, $orderId, []);
        $this->hms->procurement()->receiveDelivery($this->admin, $orderId, [
            'items' => [[
                'item_id' => (string) $order['items'][0]['id'], 'quantity' => 100,
                'batch_no' => 'SHORT', 'expires_on' => '2027-01-15',
            ]],
        ]);

        $report = $this->hms->reports()->run($this->admin, 'expiring_stock', []);

        self::assertCount(1, $report['data']['rows']);
        // At COST: medicine about to be thrown away has cost the hospital
        // what it paid, not what it hoped to sell it for.
        self::assertSame(40_000, $report['data']['valueAtRisk']);
        self::assertSame(45, $report['data']['rows'][0]['daysToExpiry']);
    }

    // ── The two documents ────────────────────────────────────────────────────

    public function test_the_gate_pass_says_cleared_only_when_nothing_is_owed(): void
    {
        $case = $this->visit('Leaving Patient');

        $unpaid = $this->hms->billing()->gatePass($this->cashier, $case['visit']);
        self::assertStringContainsString('BALANCE OUTSTANDING', $unpaid['text']);
        self::assertStringContainsString('60,000 still to pay', $unpaid['text']);
        self::assertFalse($unpaid['meta']['cleared']);

        $cashier = $this->cashier->withShift(
            (string) $this->hms->shifts()->open($this->cashier, ['opening_float' => 0])['id'],
        );
        $this->hms->billing()->pay($cashier, $case['bill'], ['amount' => 60_000, 'tendered' => 60_000]);

        $cleared = $this->hms->billing()->gatePass($cashier, $case['visit']);
        self::assertStringContainsString('CLEARED', $cleared['text']);
        self::assertTrue($cleared['meta']['cleared']);
    }

    public function test_the_gate_pass_carries_no_clinical_detail(): void
    {
        $case = $this->visit('Private Matter');

        $this->hms->visits()->saveConsultation($this->doctor, $case['visit'], [
            'diagnosis' => 'Something the guard has no business knowing',
        ]);

        $pass = $this->hms->billing()->gatePass($this->cashier, $case['visit']);

        // Read by somebody at a gate. It carries one fact and nothing else.
        self::assertStringNotContainsString('no business knowing', $pass['text']);
        self::assertStringContainsString('GATE PASS', $pass['text']);
    }

    public function test_the_claim_form_carries_a_signature_block(): void
    {
        $payerId = (string) $this->hms->payers()->createPayer($this->admin, [
            'code' => 'JUB', 'name' => 'Jubilee Insurance', 'copay_percent' => 10,
        ])['id'];

        $case   = $this->visit('Claiming Patient');
        $member = $this->hms->payers()->registerMember($this->cashier, [
            'payer_id' => $payerId, 'patient_id' => $case['patient'], 'member_no' => 'JUB-7781',
        ]);

        $claimId = (string) $this->hms->payers()->attachToBill($this->cashier, $case['bill'],
            ['member_id' => (string) $member['id']])['claim']['id'];

        $form = $this->hms->payers()->claimForm($this->cashier, $claimId);

        self::assertStringContainsString('INSURANCE CLAIM', $form['text']);
        self::assertStringContainsString('Jubilee Insurance', $form['text']);
        self::assertStringContainsString('JUB-7781', $form['text']);
        // A claim returned for want of a signature is a claim paid two months
        // late, or not at all.
        self::assertStringContainsString('Patient signature', $form['text']);
        self::assertStringContainsString('Consultation', $form['text']);
    }
}
