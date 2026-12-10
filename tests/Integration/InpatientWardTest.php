<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins\Hospital\Integration;

use AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\SecurityException;
use PHPUnit\Framework\TestCase;
use Plugins\Hospital\Application\Context\HospitalContext;
use Plugins\Hospital\Domain\ValueObjects\CatalogKind;
use Plugins\Hospital\Domain\ValueObjects\Role;
use Tests\Unit\Plugins\Hospital\Support\HospitalHarness;

/**
 * The ward, end to end against the real schema.
 *
 * SRS 4.3 deferred beds to "a ward module"; this is that module admitting a
 * patient, moving them, feeding them their medicine and sending them home with
 * the nights on the bill.
 *
 * The three things worth a test rather than a glance:
 *
 *   • two admissions cannot share a bed, and the refusal names the bed;
 *   • a stay is charged ONCE, however many times discharge is pressed;
 *   • a dose moves stock only when it is actually given.
 */
final class InpatientWardTest extends TestCase
{
    private HospitalHarness $hms;
    private HospitalContext $admin;
    private HospitalContext $cashier;
    private HospitalContext $doctor;
    private HospitalContext $nurse;

    private string $wardId;
    private string $bedA;
    private string $bedB;
    private string $privateBed;
    private string $medicineId;

    protected function setUp(): void
    {
        $this->hms = HospitalHarness::start('hms_ward', '2026-12-01 09:00:00');

        $this->admin   = $this->hms->user('batte', [Role::Admin]);
        $this->cashier = $this->hms->user('nakato', [Role::Cashier]);
        $this->doctor  = $this->hms->user('mukasa', [Role::Doctor]);
        $this->nurse   = $this->hms->user('achieng', [Role::Nurse]);

        $general = $this->hms->inpatient()->createWard($this->admin, [
            'code' => 'GEN', 'name' => 'General', 'daily_rate' => 30_000,
        ]);
        $this->wardId = (string) $general['id'];

        $private = $this->hms->inpatient()->createWard($this->admin, [
            'code' => 'PRV', 'name' => 'Private', 'daily_rate' => 90_000,
        ]);

        $this->bedA = (string) $this->hms->inpatient()
            ->createBed($this->admin, ['ward_id' => $this->wardId, 'bed_no' => '1'])['id'];
        $this->bedB = (string) $this->hms->inpatient()
            ->createBed($this->admin, ['ward_id' => $this->wardId, 'bed_no' => '2'])['id'];
        $this->privateBed = (string) $this->hms->inpatient()
            ->createBed($this->admin, ['ward_id' => (string) $private['id'], 'bed_no' => '1'])['id'];

        $this->medicineId = (string) $this->hms->catalog()->create($this->admin, CatalogKind::Medicine, [
            'name' => 'Ceftriaxone 1g', 'unit' => 'vial', 'sell_price' => 12_000, 'buy_price' => 8_000,
        ])['id'];

        $this->hms->stock()->receive($this->admin, [
            'medicine_id' => $this->medicineId, 'quantity' => 100, 'unit_cost' => 8_000,
        ]);
    }

    protected function tearDown(): void
    {
        $this->hms->stop();
    }

    /** @return array{0: string, 1: string} the visit id and the admission id */
    private function admitSomebody(string $name = 'Okello Peter', ?string $bedId = null): array
    {
        $patient = $this->hms->patients()->register($this->cashier, [
            'full_name' => $name, 'sex' => 'male', 'age_years' => 44,
        ])['patient'];

        $visit = $this->hms->visits()->open($this->cashier, [
            'patient_id' => $patient['id'],
            'type'       => 'opd',
            'complaint'  => 'Severe malaria',
        ]);

        $visitId = (string) ($visit['visit']['id'] ?? $visit['id']);

        $admission = $this->hms->inpatient()->admit($this->doctor, [
            'visit_id'      => $visitId,
            'bed_id'        => $bedId ?? $this->bedA,
            'expected_days' => 3,
            'reason'        => 'For IV antimalarials',
        ]);

        return [$visitId, (string) $admission['admission']['id']];
    }

    // ── Admitting ────────────────────────────────────────────────────────────

    public function test_admitting_fills_the_bed_and_turns_the_visit_into_an_inpatient_one(): void
    {
        [$visitId, $admissionId] = $this->admitSomebody();

        $shown = $this->hms->inpatient()->show($this->nurse, $admissionId);

        self::assertSame('admitted', $shown['admission']['status']);
        self::assertStringStartsWith('RS-AD', (string) $shown['admission']['admission_no']);
        self::assertSame($this->bedA, (string) $shown['admission']['bed_id']);
        self::assertCount(1, $shown['beds']);
        self::assertNull($shown['beds'][0]['to_at'], 'the bed assignment stays open while they are in it');

        // 4.3's two columns on the visit are what the queues read.
        $visit = $this->hms->rows('SELECT type, admitted_at FROM hms_visits WHERE id = :id', ['id' => $visitId])[0];
        self::assertSame('ipd', $visit['type']);
        self::assertNotNull($visit['admitted_at']);

        $board = $this->hms->inpatient()->board($this->nurse, []);
        self::assertSame(3, $board['occupancy']['total']);
        self::assertSame(1, $board['occupancy']['occupied']);
    }

    public function test_a_second_patient_cannot_be_put_in_an_occupied_bed(): void
    {
        $this->admitSomebody('First Patient');

        $this->expectException(\DomainException::class);
        // Named, so the clerk knows which bed to stop trying.
        $this->expectExceptionMessage('General / Bed 1 already has a patient in it.');

        $this->admitSomebody('Second Patient');
    }

    public function test_one_visit_cannot_be_admitted_twice(): void
    {
        [$visitId] = $this->admitSomebody();

        $this->expectExceptionMessage('This visit already has a patient on the ward.');

        $this->hms->inpatient()->admit($this->doctor, ['visit_id' => $visitId, 'bed_id' => $this->bedB]);
    }

    public function test_a_bed_out_of_service_refuses_an_admission(): void
    {
        $this->hms->inpatient()->updateBed($this->admin, $this->bedB, ['status' => 'maintenance']);

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('is out of service');

        $this->admitSomebody('Third Patient', $this->bedB);
    }

    public function test_a_bed_cannot_be_taken_out_of_service_under_a_patient(): void
    {
        $this->admitSomebody();

        $this->expectExceptionMessage('There is a patient in General / Bed 1');

        $this->hms->inpatient()->updateBed($this->admin, $this->bedA, ['status' => 'maintenance']);
    }

    // ── Moving ───────────────────────────────────────────────────────────────

    public function test_moving_closes_one_assignment_and_opens_another(): void
    {
        [, $admissionId] = $this->admitSomebody();

        $this->hms->clock->setTo('2026-12-02 14:00:00');

        $moved = $this->hms->inpatient()->transferBed($this->nurse, $admissionId, [
            'bed_id' => $this->privateBed,
            'reason' => 'Family asked for a private room',
        ]);

        self::assertSame($this->privateBed, (string) $moved['admission']['bed_id']);
        self::assertCount(2, $moved['beds']);
        self::assertSame('2026-12-02 14:00:00', (string) $moved['beds'][0]['to_at']);
        self::assertNull($moved['beds'][1]['to_at']);

        // The bed they left is free again, immediately.
        $free = array_values(array_filter(
            $this->hms->inpatient()->beds($this->nurse, ['free_only' => true]),
            static fn(array $b): bool => (string) $b['bed_no'] === '1' && $b['ward_name'] === 'General',
        ));
        self::assertCount(1, $free);
    }

    public function test_moving_a_discharged_patient_is_refused(): void
    {
        [, $admissionId] = $this->admitSomebody();
        $this->hms->inpatient()->discharge($this->doctor, $admissionId, ['discharge_type' => 'home']);

        $this->expectExceptionMessage('That patient is no longer on the ward.');

        $this->hms->inpatient()->transferBed($this->nurse, $admissionId, ['bed_id' => $this->bedB]);
    }

    // ── Discharging and the bill ─────────────────────────────────────────────

    public function test_the_nights_land_on_the_visits_own_bill(): void
    {
        [$visitId, $admissionId] = $this->admitSomebody();

        // In on the 1st, out on the 4th: three midnights, three nights.
        $this->hms->clock->setTo('2026-12-04 11:00:00');

        $discharged = $this->hms->inpatient()->discharge($this->doctor, $admissionId, [
            'discharge_type' => 'home',
            'notes'          => 'Afebrile for 48 hours.',
        ]);

        self::assertSame('discharged', $discharged['admission']['status']);
        self::assertSame(3, $discharged['charged']['days']);
        self::assertSame(90_000, $discharged['charged']['amount']);

        // ONE bill for the visit — not a second one for the bed.
        $bill = $this->hms->billing()->forVisit($this->cashier, $visitId);
        $bed  = array_values(array_filter(
            $bill['items'],
            static fn(array $i): bool => str_starts_with((string) $i['description'], 'Bed —'),
        ));

        self::assertCount(1, $bed);
        self::assertSame(90_000, (int) $bed[0]['line_total']);
        self::assertSame('service', (string) $bed[0]['item_type']);
    }

    public function test_a_stay_is_charged_once_however_many_times_discharge_is_pressed(): void
    {
        [$visitId, $admissionId] = $this->admitSomebody();
        $this->hms->clock->setTo('2026-12-03 11:00:00');

        $this->hms->inpatient()->discharge($this->doctor, $admissionId, ['discharge_type' => 'home']);

        // The second press. A double-clicked button is a thing that happens.
        try {
            $this->hms->inpatient()->discharge($this->doctor, $admissionId, ['discharge_type' => 'home']);
            self::fail('a discharged patient must not be discharged again');
        } catch (\Throwable $e) {
            self::assertStringContainsString('already been discharged', $e->getMessage());
        }

        $bill  = $this->hms->billing()->forVisit($this->cashier, $visitId);
        $beds  = array_filter($bill['items'], static fn(array $i): bool => str_starts_with((string) $i['description'], 'Bed —'));

        self::assertCount(1, $beds, 'the bed must appear on the bill exactly once');
    }

    public function test_a_move_bills_each_bed_for_the_nights_it_actually_held_the_patient(): void
    {
        [$visitId, $admissionId] = $this->admitSomebody();

        // Moved to the private room at 14:00 on the 2nd...
        $this->hms->clock->setTo('2026-12-02 14:00:00');
        $this->hms->inpatient()->transferBed($this->nurse, $admissionId, ['bed_id' => $this->privateBed]);

        // ...and home on the 4th. Nights: the 2nd in General, the 3rd and 4th
        // in Private. The 2nd must NOT be billed twice.
        $this->hms->clock->setTo('2026-12-04 09:00:00');
        $discharged = $this->hms->inpatient()->discharge($this->doctor, $admissionId, ['discharge_type' => 'home']);

        self::assertSame(3, $discharged['charged']['days']);
        self::assertSame(30_000 + 90_000 + 90_000, $discharged['charged']['amount']);

        $bill = $this->hms->billing()->forVisit($this->cashier, $visitId);
        $beds = array_values(array_filter(
            $bill['items'],
            static fn(array $i): bool => str_starts_with((string) $i['description'], 'Bed —'),
        ));

        self::assertCount(2, $beds, 'one line per bed, so the bill explains itself');

        $totals = array_map(static fn(array $i): int => (int) $i['line_total'], $beds);
        sort($totals);

        // One night in General at 30,000 and two in Private at 90,000 — and
        // the night of the move charged once, not to both beds.
        self::assertSame([30_000, 180_000], $totals);
    }

    public function test_a_death_does_not_read_as_a_discharge(): void
    {
        [, $admissionId] = $this->admitSomebody();
        $this->hms->clock->setTo('2026-12-02 03:00:00');

        $ended = $this->hms->inpatient()->discharge($this->doctor, $admissionId, [
            'discharge_type' => 'died',
            'notes'          => 'Certified at 02:50.',
        ]);

        self::assertSame('died', $ended['admission']['status']);
        self::assertSame('died', $ended['admission']['discharge_type']);
    }

    public function test_the_overstay_list_only_holds_patients_past_their_expected_day(): void
    {
        [, $admissionId] = $this->admitSomebody();   // expected out on the 4th

        $this->hms->clock->setTo('2026-12-03 10:00:00');
        self::assertSame(0, $this->hms->inpatient()->admissions($this->nurse, ['overstay_only' => true])['total']);

        $this->hms->clock->setTo('2026-12-07 10:00:00');
        $over = $this->hms->inpatient()->admissions($this->nurse, ['overstay_only' => true]);

        self::assertSame(1, $over['total']);
        self::assertSame($admissionId, (string) $over['data'][0]['id']);
        self::assertSame(3, $over['data'][0]['overstayDays']);
    }

    // ── Nursing and the drug trolley ─────────────────────────────────────────

    public function test_the_handover_lists_every_patient_including_the_ones_with_no_note(): void
    {
        [, $first]  = $this->admitSomebody('Has A Note');
        [, $second] = $this->admitSomebody('Has No Note', $this->bedB);

        $this->hms->inpatient()->recordRound($this->nurse, $first, [
            'observations'   => 'Settled. Passing urine well.',
            'handover_notes' => 'Needs the cannula resited in the morning.',
            'is_handover'    => true,
        ]);

        $handover = $this->hms->inpatient()->handover($this->nurse, []);

        self::assertCount(2, $handover, 'a patient nobody wrote about is the one most worth listing');

        $byAdmission = array_column($handover, null, 'admission_id');
        self::assertSame(
            'Needs the cannula resited in the morning.',
            (string) $byAdmission[$first]['handover_notes'],
        );
        self::assertNull($byAdmission[$second]['handover_notes']);
    }

    public function test_scheduling_doses_from_a_prescription_charts_every_item(): void
    {
        [$visitId, $admissionId] = $this->admitSomebody();

        $prescribed = $this->hms->visits()->prescribe($this->doctor, $visitId, [
            'items' => [[
                'medicine_id' => $this->medicineId,
                'quantity'    => 6,
                'dose'        => '1 vial',
                'frequency'   => 'twice a day',
                'duration'    => '3 days',
            ]],
        ]);

        $prescriptionId = (string) $prescribed['prescriptionId'];

        $doses = $this->hms->inpatient()->scheduleDoses($this->nurse, $admissionId, [
            'prescription_id' => $prescriptionId,
            'times_per_day'   => 2,
            'days'            => 3,
        ]);

        self::assertCount(6, $doses);
        self::assertSame('due', (string) $doses[0]['status']);
        self::assertSame('Ceftriaxone 1g', (string) $doses[0]['medicine_name']);
    }

    public function test_only_a_dose_actually_given_moves_stock(): void
    {
        [, $admissionId] = $this->admitSomebody();

        $doses = $this->hms->inpatient()->scheduleDoses($this->nurse, $admissionId, [
            'medicine_id'   => $this->medicineId,
            'dose'          => '1 vial',
            'times_per_day' => 3,
            'days'          => 1,
        ]);

        $before = $this->onHand();

        // A missed dose: the ward's failure, and it must be recorded as one —
        // but the vial is still in the fridge.
        $this->hms->inpatient()->recordDose($this->nurse, (string) $doses[0]['id'], [
            'status' => 'missed',
            'notes'  => 'Patient was in theatre.',
        ]);
        self::assertSame($before, $this->onHand(), 'a missed dose must not empty the shelf');

        // A refusal: the patient's decision, and a different fact.
        $this->hms->inpatient()->recordDose($this->nurse, (string) $doses[1]['id'], [
            'status' => 'refused',
            'notes'  => 'Patient declined the injection.',
        ]);
        self::assertSame($before, $this->onHand());

        // Given. Now the vial leaves.
        $this->hms->inpatient()->recordDose($this->nurse, (string) $doses[2]['id'], [
            'status'   => 'given',
            'quantity' => 1,
            'route'    => 'iv',
        ]);
        self::assertSame($before - 1, $this->onHand());

        $balances = $this->hms->inpatient()->doseBalances($this->nurse, $admissionId);
        self::assertCount(1, $balances);
        self::assertSame(3, $balances[0]['scheduled']);
        self::assertSame(1, $balances[0]['given']);
        self::assertSame(1, $balances[0]['missed']);
        self::assertSame(1, $balances[0]['refused']);
        self::assertSame(0, $balances[0]['due']);
    }

    public function test_a_dose_cannot_be_signed_for_twice(): void
    {
        [, $admissionId] = $this->admitSomebody();

        $doses = $this->hms->inpatient()->scheduleDoses($this->nurse, $admissionId, [
            'medicine_id' => $this->medicineId, 'times_per_day' => 1, 'days' => 1,
        ]);

        $this->hms->inpatient()->recordDose($this->nurse, (string) $doses[0]['id'], ['status' => 'given']);

        $this->expectExceptionMessage('already recorded as Given');

        $this->hms->inpatient()->recordDose($this->nurse, (string) $doses[0]['id'], ['status' => 'given']);
    }

    public function test_a_dose_not_given_must_say_why(): void
    {
        [, $admissionId] = $this->admitSomebody();

        $doses = $this->hms->inpatient()->scheduleDoses($this->nurse, $admissionId, [
            'medicine_id' => $this->medicineId, 'times_per_day' => 1, 'days' => 1,
        ]);

        // "Missed" with no explanation is a line a doctor cannot act on.
        $this->expectExceptionMessageMatches('/Say why/');

        $this->hms->inpatient()->recordDose($this->nurse, (string) $doses[0]['id'], ['status' => 'missed']);
    }

    public function test_discharging_closes_the_doses_still_due(): void
    {
        [, $admissionId] = $this->admitSomebody();

        $this->hms->inpatient()->scheduleDoses($this->nurse, $admissionId, [
            'medicine_id' => $this->medicineId, 'times_per_day' => 3, 'days' => 5,
        ]);

        $this->hms->clock->setTo('2026-12-02 11:00:00');
        $this->hms->inpatient()->discharge($this->doctor, $admissionId, ['discharge_type' => 'home']);

        // A chart that says "due" for ever cannot be read.
        $still = $this->hms->inpatient()->doses($this->nurse, [
            'admission_id' => $admissionId,
            'status'       => 'due',
            'from'         => '2026-11-01 00:00:00',
            'to'           => '2027-01-01 00:00:00',
        ]);

        self::assertSame([], $still);
    }

    // ── The matrix still holds ───────────────────────────────────────────────

    public function test_the_laboratory_cannot_see_the_ward(): void
    {
        $lab = $this->hms->user('kato', [Role::Lab]);

        $this->expectException(SecurityException::class);

        $this->hms->inpatient()->board($lab, []);
    }

    public function test_a_cashier_may_read_the_ward_but_not_admit(): void
    {
        $this->hms->inpatient()->board($this->cashier, []);   // allowed: V

        $this->expectException(SecurityException::class);

        $this->hms->inpatient()->admit($this->cashier, ['visit_id' => '', 'bed_id' => '']);
    }

    private function onHand(): int
    {
        $report = $this->hms->stock()->report($this->admin, []);

        foreach ($report as $row) {
            if ((string) $row['id'] === $this->medicineId) {
                return (int) $row['onHand'];
            }
        }

        return 0;
    }
}
