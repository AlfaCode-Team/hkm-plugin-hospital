<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins\Hospital\Integration;

use PHPUnit\Framework\TestCase;
use Plugins\Hospital\Application\Context\HospitalContext;
use Plugins\Hospital\Domain\ValueObjects\CatalogKind;
use Plugins\Hospital\Domain\ValueObjects\Role;
use Tests\Unit\Plugins\Hospital\Support\HospitalHarness;

/**
 * PAY PART NOW, BE TREATED NOW.
 *
 * "Let a patient pay part of a bill now and the rest later. The bill stays open
 * with the balance owing and who owes it. The lab, pharmacy or nurse should be
 * released once a set deposit is paid, or when an administrator approves it.
 * Today they are released only when the whole bill reaches zero."
 *
 * ────────────────────────────────────────────────────────────────────────────
 * WHAT THESE TESTS ARE ACTUALLY GUARDING
 * ────────────────────────────────────────────────────────────────────────────
 *
 * The rule itself is covered by `ReleaseGateTest`, which is a pure unit test of
 * the arithmetic. What cannot be tested there, and is the part that would break
 * a hospital, is whether the FOUR PLACES that ask it all now get the same
 * answer: the pharmacy's refusal, the laboratory's release, and the two queues
 * whose one-word `feeState` is what an attendant actually reads.
 *
 * The first test is the most important in the file: at the shipped default of
 * 100 per cent, nothing may change. Every existing hospital upgrades into that
 * default, and a change to the rule that decides whether a patient is treated
 * must not arrive unannounced.
 */
final class PartPaymentReleaseTest extends TestCase
{
    private HospitalHarness $hms;
    private HospitalContext $admin;
    private HospitalContext $cashier;
    private HospitalContext $doctor;
    private HospitalContext $lab;
    private HospitalContext $pharmacy;

    /** @var array<string, string> */
    private array $catalogue = [];

    protected function setUp(): void
    {
        $this->hms = HospitalHarness::start('hms_part_payment');

        $this->admin    = $this->hms->user('batte', [Role::Admin]);
        $this->cashier  = $this->hms->user('nakato', [Role::Cashier]);
        $this->doctor   = $this->hms->user('mukasa', [Role::Doctor]);
        $this->lab      = $this->hms->user('kato', [Role::Lab]);
        $this->pharmacy = $this->hms->user('achan', [Role::Pharmacy]);

        $this->seedCatalogue();
    }

    protected function tearDown(): void
    {
        $this->hms->stop();
    }

    // ── 1. The default changes nothing ──────────────────────────────────────

    public function test_a_part_payment_that_covers_the_lab_releases_the_work(): void
    {
        // The bill is a 15,000 test and 15,000 of medicine, so 60 per cent —
        // 18,000 — covers the laboratory with 3,000 towards the medicine. The
        // test runs and the medicine goes out; the 12,000 left is the patient's
        // debt. This test used to assert the opposite, at a time when the
        // deposit percentage decided and its default held everything back.
        $visit = $this->visitWithALabOrder();

        $this->payPartOf($visit, 0.6);

        self::assertSame('part_paid', $this->labRowFor($visit)['feeState']);
        self::assertNull(
            $this->refusalOfDispensing($visit),
            'the medicine must go out once the laboratory charges are covered',
        );
    }

    public function test_a_part_payment_short_of_the_lab_releases_nothing(): void
    {
        // 20 per cent of the same bill is 6,000 against a 15,000 test. A
        // reagent is spent the moment the work starts, so it is not a debt
        // anybody can collect — the refusal names the gated charges rather
        // than the balance.
        $visit = $this->visitWithALabOrder();

        $this->payPartOf($visit, 0.2);

        self::assertSame('unpaid', $this->labRowFor($visit)['feeState']);
        self::assertSame(9_000, $this->labRowFor($visit)['feeShortfall']);
        self::assertStringContainsString(
            'paid in full first',
            (string) $this->refusalOfDispensing($visit),
        );
    }

    public function test_at_the_default_settling_the_bill_releases_the_work(): void
    {
        $visit = $this->visitWithALabOrder();

        $this->payPartOf($visit, 1.0);

        self::assertSame('paid', $this->labRowFor($visit)['feeState']);
        self::assertNull($this->refusalOfDispensing($visit), 'a settled bill must dispense');
    }

    // ── 2. A deposit releases the work ──────────────────────────────────────

    public function test_a_deposit_releases_the_lab_and_the_pharmacy(): void
    {
        $this->hms->admin()->saveSettings($this->hms->owner, ['billing.deposit_release_percent' => 50]);

        $visit = $this->visitWithALabOrder();

        // Not enough yet, and the row says what is missing rather than what is
        // owed — the number a cashier reads out at the window.
        $this->payPartOf($visit, 0.2);

        $row = $this->labRowFor($visit);

        self::assertSame('unpaid', $row['feeState']);
        self::assertGreaterThan(0, $row['feeShortfall']);
        self::assertLessThan(
            (int) $this->billOf($visit)['balance'],
            $row['feeShortfall'],
            'the shortfall must be what releases the work, not what is still owed',
        );

        // Over the line. The BILL IS STILL OPEN — that is the whole point.
        $this->payPartOf($visit, 0.5);

        // `part_paid`, not `deposit`: the laboratory charges are covered, and
        // that is now what releases the work. The deposit percentage is a
        // floor beneath it, and 70 per cent is over both.
        self::assertSame('part_paid', $this->labRowFor($visit)['feeState']);
        self::assertSame(0, $this->labRowFor($visit)['feeShortfall']);
        self::assertGreaterThan(0, (int) $this->billOf($visit)['balance']);
        self::assertNull($this->refusalOfDispensing($visit), 'a deposit must release the pharmacy');
    }

    public function test_crossing_the_deposit_tells_the_departments(): void
    {
        $this->hms->admin()->saveSettings($this->hms->owner, ['billing.deposit_release_percent' => 50]);

        $visit = $this->visitWithALabOrder();

        $this->payPartOf($visit, 0.2);

        self::assertSame(
            0,
            $this->unreadOf($this->lab, 'lab.cleared_for_collection'),
            'nothing was released, so nobody should have been told',
        );

        $this->payPartOf($visit, 0.5);

        self::assertSame(
            1,
            $this->unreadOf($this->lab, 'lab.cleared_for_collection'),
            'the lab was never told the deposit had been paid',
        );
    }

    // ── 3. An administrator releases it ─────────────────────────────────────

    public function test_an_administrator_releases_a_bill_without_taking_any_money(): void
    {
        $visit = $this->visitWithALabOrder();
        $bill  = $this->billOf($visit);
        $owed  = (int) $bill['balance'];

        $released = $this->hms->billing()->release($this->admin, (string) $bill['id'], [
            'reason' => 'Staff member; recovered from salary at month end.',
        ]);

        // The money did not move.
        $after = $this->billOf($visit);

        self::assertSame($owed, (int) $after['balance'], 'a release must not pay anything off');
        self::assertSame((int) $bill['paid'], (int) $after['paid']);
        self::assertNotNull($after['released_at'] ?? null);
        self::assertSame($this->admin->userId, (string) ($after['released_by'] ?? ''));
        self::assertStringContainsString('salary', (string) ($after['release_reason'] ?? ''));
        self::assertIsArray($released);

        // And the work goes ahead.
        self::assertSame('approved', $this->labRowFor($visit)['feeState']);
        self::assertNull($this->refusalOfDispensing($visit));
    }

    public function test_a_cashier_may_not_release_a_bill(): void
    {
        // The reason this is gated on `admin` and not on `billing`: a cashier
        // holds `A` on billing, so a `billing` gate would let the person at the
        // window grant herself the exception the report asks an ADMINISTRATOR
        // to grant.
        $visit = $this->visitWithALabOrder();

        $this->expectExceptionMessageMatches('/does not allow|permission|forbidden/i');

        $this->hms->billing()->release($this->cashier, (string) $this->billOf($visit)['id'], [
            'reason' => 'The patient is a neighbour.',
        ]);
    }

    public function test_a_release_is_refused_on_a_settled_bill_and_on_a_released_one(): void
    {
        $visit = $this->visitWithALabOrder();
        $billId = (string) $this->billOf($visit)['id'];

        $this->hms->billing()->release($this->admin, $billId, ['reason' => 'Treat now, pay Friday.']);

        try {
            $this->hms->billing()->release($this->admin, $billId, ['reason' => 'Again, for no reason.']);
            self::fail('a second release should have been refused');
        } catch (\Throwable $e) {
            self::assertStringContainsStringIgnoringCase('already been released', $e->getMessage());
        }

        $settled = $this->visitWithALabOrder('Joseph Ssemakula');
        $this->payPartOf($settled, 1.0);

        try {
            $this->hms->billing()->release($this->admin, (string) $this->billOf($settled)['id'], [
                'reason' => 'Nothing to release.',
            ]);
            self::fail('releasing a settled bill should have been refused');
        } catch (\Throwable $e) {
            self::assertStringContainsStringIgnoringCase('settled', $e->getMessage());
        }
    }

    // ── Helpers ─────────────────────────────────────────────────────────────

    /** @return string the visit id */
    private function visitWithALabOrder(string $name = 'Amina Nakato'): string
    {
        $patient = (string) $this->hms->patients()->register($this->cashier, [
            'full_name' => $name,
            'sex'       => 'female',
            'age_years' => 29,
        ])['patient']['id'];

        $visit = (string) $this->hms->visits()->open($this->cashier, [
            'patient_id'  => $patient,
            'type'        => 'walk_in',
            'skip_triage' => true,
            'doctor_id'   => $this->doctor->userId,
        ])['visit']['id'];

        $this->hms->visits()->saveConsultation($this->doctor, $visit, [
            'complaints' => 'Fever for three days',
            'close'      => false,
        ]);

        $this->hms->visits()->orderLabTests($this->doctor, $visit, [
            'lab_test_ids' => [$this->catalogue['Malaria slide']],
        ]);

        $this->hms->visits()->prescribe($this->doctor, $visit, [
            'items' => [[
                'medicine_id' => $this->catalogue['Coartem'],
                'dosage'      => '1 tablet',
                'frequency'   => 'Twice a day',
                'duration'    => '3 days',
                'quantity'    => 6,
            ]],
        ]);

        return $visit;
    }

    /** Pay a fraction of what the bill currently says is owed. */
    private function payPartOf(string $visitId, float $fraction): void
    {
        $bill  = $this->billOf($visitId);
        $total = (int) $bill['total'];
        $paid  = (int) $bill['paid'];
        $want  = (int) round($total * $fraction) - $paid;

        if ($want <= 0) {
            return;
        }

        $this->hms->billing()->pay($this->payingCashier(), (string) $bill['id'], ['amount' => $want]);
    }

    private function payingCashier(): HospitalContext
    {
        if ($this->cashier->shiftId === null) {
            $this->cashier = $this->cashier->withShift(
                (string) $this->hms->shifts()->open($this->cashier, ['opening_float' => 50_000])['id'],
            );
        }

        return $this->cashier;
    }

    /** @return array<string, mixed> */
    private function billOf(string $visitId): array
    {
        return (array) $this->hms->billing()->forVisit($this->cashier, $visitId)['bill'];
    }

    /** The refusal message dispensing gives, or null when it went through. */
    private function refusalOfDispensing(string $visitId): ?string
    {

        foreach ($this->hms->pharmacy()->queue($this->pharmacy) as $row) {
            if ((string) $row['visit_id'] !== $visitId) {
                continue;
            }

            $items = $this->hms->pharmacy()->showPrescription($this->pharmacy, (string) $row['id'])['items'];

            try {
                $this->hms->pharmacy()->dispense($this->pharmacy, (string) $row['id'], [
                    'items' => [[
                        'item_id'  => (string) $items[0]['id'],
                        'quantity' => 1,
                    ]],
                ]);

                return null;
            } catch (\Throwable $e) {
                return $e->getMessage();
            }
        }

        self::fail('that visit has no prescription on the pharmacy queue');
    }

    /** @return array<string, mixed> the lab queue row for this visit */
    private function labRowFor(string $visitId): array
    {
        foreach ($this->hms->lab()->queue($this->lab) as $row) {
            if ((string) $row['visit_id'] === $visitId) {
                return $row;
            }
        }

        self::fail('that visit has no lab order on the queue');
    }

    private function unreadOf(HospitalContext $context, string $kind): int
    {
        $unread = $this->hms->admin()->notifications($context);
        $rows   = $unread['data'] ?? $unread;

        return \count(array_filter(
            (array) $rows,
            static fn(array $row): bool => (string) ($row['kind'] ?? '') === $kind,
        ));
    }

    private function seedCatalogue(): void
    {
        $this->catalogue['Consultation'] = (string) $this->hms->catalog()->create($this->admin, CatalogKind::Service, [
            'name'         => 'Consultation',
            'service_type' => 'consultation',
            'price'        => 20_000,
        ])['id'];

        $this->catalogue['Malaria slide'] = (string) $this->hms->catalog()->create($this->admin, CatalogKind::LabTest, [
            'name'        => 'Malaria slide',
            'price'       => 15_000,
            'sample_type' => 'blood',
            'fields'      => [['field_name' => 'Parasites', 'result_type' => 'boolean']],
        ])['id'];

        $this->catalogue['Coartem'] = (string) $this->hms->catalog()->create($this->admin, CatalogKind::Medicine, [
            'name'       => 'Coartem',
            'form'       => 'tablet',
            'strength'   => '20/120mg',
            'unit'       => 'tablet',
            'buy_price'  => 300,
            'sell_price' => 2_500,
        ])['id'];

        // Dispensing takes stock off the shelf, so there has to be stock.
        $this->hms->stock()->receive($this->admin, [
            'medicine_id'   => $this->catalogue['Coartem'],
            'movement_type' => 'opening',
            'quantity'      => 500,
            'unit_cost'     => 300,
        ]);
    }
}
