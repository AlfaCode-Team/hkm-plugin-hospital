<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins\Hospital\Integration;

use PHPUnit\Framework\TestCase;
use Plugins\Hospital\Application\Context\HospitalContext;
use Plugins\Hospital\Domain\ValueObjects\CatalogKind;
use Plugins\Hospital\Domain\ValueObjects\Role;
use Tests\Unit\Plugins\Hospital\Support\HospitalHarness;

/**
 * SRS 9.4, acceptance criteria three and four:
 *
 *   "A partial payment creates a debt, and a later payment clears it with a
 *    receipt."
 *   "Day and night shifts are recorded and closing shows expected vs counted
 *    cash."
 */
final class DebtsAndShiftsTest extends TestCase
{
    private HospitalHarness $hms;
    private HospitalContext $admin;
    private HospitalContext $cashier;
    private string $consultation;

    protected function setUp(): void
    {
        $this->hms   = HospitalHarness::start('hms_money');
        $this->admin = $this->hms->user('batte', [Role::Admin]);

        $this->consultation = (string) $this->hms->catalog()->create($this->admin, CatalogKind::Service, [
            'name'  => 'Consultation',
            'price' => 30_000,
        ])['id'];

        $cashier       = $this->hms->user('nakato', [Role::Cashier]);
        $this->cashier = $cashier->withShift(
            (string) $this->hms->shifts()->open($cashier, ['opening_float' => 50_000])['id'],
        );
    }

    protected function tearDown(): void
    {
        $this->hms->stop();
    }

    public function test_a_partial_payment_becomes_a_debt_and_a_later_payment_clears_it(): void
    {
        $billId = $this->billFor('Joseph Ssemakula');

        // FR-9.2: "Must take full or partial cash payment. Any unpaid balance
        // is recorded as the patient's debt."
        $first = $this->hms->billing()->pay($this->cashier, $billId, ['amount' => 10_000]);

        self::assertSame('partial', $first['bill']['status']);
        self::assertSame(20_000, (int) $first['bill']['balance']);
        self::assertStringContainsString('RS-R000001', $first['receipt']['text']);
        self::assertStringContainsString('UGX 20,000', $first['receipt']['text'], 'the balance must be on the receipt');

        // FR-9.5: the debtors list.
        $debtors = $this->hms->billing()->debtors($this->cashier, []);

        self::assertSame(1, $debtors['total']);
        self::assertSame(20_000, $debtors['owed']);
        self::assertSame('Joseph Ssemakula', $debtors['data'][0]['patient_name']);
        self::assertSame(0, $debtors['data'][0]['age_days'], 'raised today');

        // FR-9.6: "clear a bill" — a later payment, with its own receipt.
        $second = $this->hms->billing()->pay($this->cashier, $billId, ['amount' => 20_000]);

        self::assertSame('cleared', $second['bill']['status']);
        self::assertSame(0, (int) $second['bill']['balance']);
        self::assertStringContainsString('RS-R000002', $second['receipt']['text']);

        self::assertSame(0, $this->hms->billing()->debtors($this->cashier, [])['total']);
    }

    public function test_a_debt_ages_from_the_day_the_bill_was_raised(): void
    {
        // 8.2's debtors report: "Patients with balances, ageing in days."
        $billId = $this->billFor('Old Debt');
        $this->hms->billing()->pay($this->cashier, $billId, ['amount' => 5_000]);

        $this->hms->clock->travel('+17 days');

        $debtors = $this->hms->billing()->debtors($this->cashier, []);

        self::assertSame(17, $debtors['data'][0]['age_days']);
    }

    public function test_paying_more_than_is_owed_is_refused(): void
    {
        // Change is worked out from the CASH HANDED OVER (FR-8.3), not from an
        // over-large payment. Recording 50,000 against a 30,000 balance would
        // put 20,000 of phantom revenue in the day's takings and leave the
        // drawer 20,000 short at the count.
        $billId = $this->billFor('Overpayer');

        $this->expectExceptionMessageMatches('/more than the UGX 30,000 still owed/');

        $this->hms->billing()->pay($this->cashier, $billId, ['amount' => 50_000, 'tendered' => 50_000]);
    }

    public function test_change_is_worked_out_from_the_cash_handed_over(): void
    {
        $billId = $this->billFor('Correct Payer');

        $paid = $this->hms->billing()->pay($this->cashier, $billId, [
            'amount'   => 30_000,
            'tendered' => 50_000,
        ]);

        self::assertSame(20_000, $paid['change']);
        self::assertSame(30_000, (int) $paid['payment']['amount'], 'only what was owed is revenue');
    }

    public function test_a_visit_cannot_be_closed_with_money_outstanding_unless_it_is_said(): void
    {
        // 4.1 step 8: closed "when everything is paid (or the balance is moved
        // to debt)". Moving it to debt is somebody's decision, so it is stated
        // rather than inferred.
        $patient = $this->hms->patients()->register($this->cashier, ['full_name' => 'Unpaid Patient'])['patient'];
        $visit   = $this->hms->visits()->open($this->cashier, [
            'patient_id'  => $patient['id'],
            'type'        => 'opd',
            'service_ids' => [$this->consultation],
        ]);

        $visitId = (string) $visit['visit']['id'];

        try {
            $this->hms->billing()->closeVisit($this->cashier, $visitId, []);
            self::fail('a visit with an unpaid balance closed silently');
        } catch (\Throwable $e) {
            self::assertStringContainsString('UGX 30,000 is still owed', $e->getMessage());
        }

        $closed = $this->hms->billing()->closeVisit($this->cashier, $visitId, ['move_balance_to_debt' => true]);

        self::assertSame('closed', $closed['visit']['status']);
        self::assertSame(30_000, $this->hms->billing()->debtors($this->cashier, [])['owed']);
    }

    public function test_a_shift_closes_with_expected_against_counted(): void
    {
        // 3.3: "The system shows expected cash against counted cash and the
        // difference."
        $this->hms->billing()->pay($this->cashier, $this->billFor('Patient A'), ['amount' => 30_000]);
        $this->hms->billing()->pay($this->cashier, $this->billFor('Patient B'), ['amount' => 25_000]);

        // FR-10.2: paid out of the drawer, so it reduces expected cash.
        $this->hms->shifts()->recordExpense($this->cashier, [
            'amount'          => 15_000,
            'category'        => 'transport',
            'description'     => 'Fuel for the ambulance',
            'paid_from_shift' => true,
        ]);

        // And one paid by transfer, which must NOT.
        $this->hms->shifts()->recordExpense($this->admin, [
            'amount'      => 400_000,
            'category'    => 'salaries',
            'description' => 'Nurse salary, paid by bank transfer',
        ]);

        $current = $this->hms->shifts()->current($this->cashier);

        // 50,000 float + 55,000 taken − 15,000 paid out.
        self::assertSame(90_000, $current['reconciliation']['expected']);
        self::assertNull($current['reconciliation']['counted'], 'an open drawer has not been counted');

        $closed = $this->hms->shifts()->close($this->cashier, [
            'counted_cash' => 88_000,
            'note'         => 'Two thousand short, recounted twice.',
        ]);

        self::assertSame(90_000, $closed['reconciliation']['expected']);
        self::assertSame(88_000, $closed['reconciliation']['counted']);
        self::assertSame(-2_000, $closed['reconciliation']['difference']);
        self::assertFalse($closed['reconciliation']['balanced']);

        // PRN-3: the shift closing summary, which the cashier signs.
        self::assertStringContainsString('SHORT BY', $closed['document']['text']);
        self::assertStringContainsString('UGX 2,000', $closed['document']['text']);
        self::assertStringContainsString('signature', $closed['document']['text']);

        // 5.12: "Admin and Owner: … shift closed with a cash difference."
        $kinds = array_column($this->hms->admin()->notifications($this->admin), 'kind');
        self::assertContains('shift.cash_difference', $kinds);
    }

    public function test_a_balanced_shift_raises_no_notice(): void
    {
        // A notification on every close would train everybody to ignore the bell.
        $this->hms->billing()->pay($this->cashier, $this->billFor('Patient C'), ['amount' => 30_000]);

        $closed = $this->hms->shifts()->close($this->cashier, ['counted_cash' => 80_000]);

        self::assertTrue($closed['reconciliation']['balanced']);
        self::assertStringContainsString('BALANCED', $closed['document']['text']);

        $kinds = array_column($this->hms->admin()->notifications($this->admin), 'kind');
        self::assertNotContains('shift.cash_difference', $kinds);
    }

    public function test_a_shift_opened_at_night_is_a_night_shift_dated_yesterday(): void
    {
        // 3.3, the sentence that costs money when it is wrong: "A night shift
        // that crosses midnight is one shift with one date: the date it
        // started."
        $this->hms->clock->setTo('2026-11-19 02:15:00');

        $night = $this->hms->user('night_nurse', [Role::Cashier]);
        $shift = $this->hms->shifts()->open($night, ['opening_float' => 10_000]);

        self::assertSame('night', $shift['shift_type']);
        self::assertSame('2026-11-18', $shift['business_date'], 'a 02:15 shift belongs to the 18th');
    }

    public function test_a_shift_opened_in_the_morning_is_a_day_shift(): void
    {
        $this->hms->clock->setTo('2026-11-19 09:00:00');

        $shift = $this->hms->shifts()->open($this->hms->user('day_nurse', [Role::Cashier]), []);

        self::assertSame('day', $shift['shift_type']);
        self::assertSame('2026-11-19', $shift['business_date']);
    }

    public function test_a_second_shift_cannot_be_opened_while_one_is_running(): void
    {
        // One drawer, one expected-cash figure. A second would leave no way to
        // say which the count belongs to.
        $this->expectExceptionMessageMatches('/already have a shift open/');

        $this->hms->shifts()->open($this->cashier, ['opening_float' => 1_000]);
    }

    public function test_numbers_are_never_reissued(): void
    {
        // 6.3: "Offline numbering must never reuse a number."
        $receipts = [];

        for ($i = 0; $i < 5; $i++) {
            $billId     = $this->billFor('Patient ' . $i);
            $paid       = $this->hms->billing()->pay($this->cashier, $billId, ['amount' => 30_000]);
            $receipts[] = (string) $paid['payment']['receipt_no'];
        }

        self::assertSame(
            ['RS-R000001', 'RS-R000002', 'RS-R000003', 'RS-R000004', 'RS-R000005'],
            $receipts,
        );
        self::assertSame($receipts, array_unique($receipts));

        // Voiding one does not free its number for reuse.
        $voidable = $this->billFor('Voided Patient');
        $this->hms->billing()->voidBill($this->admin, $voidable, ['reason' => 'Raised on the wrong patient']);

        $next = $this->hms->billing()->pay($this->cashier, $this->billFor('Patient 6'), ['amount' => 30_000]);

        self::assertSame('RS-R000006', $next['payment']['receipt_no']);
    }

    public function test_every_kind_of_number_counts_independently(): void
    {
        // A patient number and a receipt number are both 1 on the first day,
        // and that is correct.
        $this->billFor('First Patient');

        self::assertSame(
            'RS-000001',
            $this->hms->rows('SELECT patient_no FROM hms_patients ORDER BY created_at, rev, id')[0]['patient_no'],
        );
        self::assertSame(
            'RS-V000001',
            $this->hms->rows('SELECT visit_no FROM hms_visits ORDER BY created_at, rev, id')[0]['visit_no'],
        );
        self::assertSame(
            'RS-B000001',
            $this->hms->rows('SELECT bill_no FROM hms_bills ORDER BY created_at, rev, id')[0]['bill_no'],
        );
    }

    /** Register a patient, open a visit with a 30,000 consultation, return the bill id. */
    private function billFor(string $name): string
    {
        $patient = $this->hms->patients()->register($this->cashier, ['full_name' => $name])['patient'];

        $visit = $this->hms->visits()->open($this->cashier, [
            'patient_id'  => $patient['id'],
            'type'        => 'opd',
            'service_ids' => [$this->consultation],
        ]);

        return (string) $visit['bill']['id'];
    }
}
