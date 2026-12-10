<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins\Hospital\Integration;

use PHPUnit\Framework\TestCase;
use Plugins\Hospital\Application\Context\HospitalContext;
use Plugins\Hospital\Domain\ValueObjects\Role;
use Tests\Unit\Plugins\Hospital\Support\HospitalHarness;

/**
 * The accounts office, against the real schema.
 *
 * The claim: every posting in this module goes through one function that
 * refuses an unbalanced entry, so there is no path that can write half of one.
 */
final class AccountingTest extends TestCase
{
    private HospitalHarness $hms;
    private HospitalContext $admin;
    private HospitalContext $cashier;

    /** @var array<string, string> account ids by code */
    private array $accounts = [];

    private string $vendorId;

    protected function setUp(): void
    {
        $this->hms = HospitalHarness::start('hms_accounts', '2026-12-01 09:00:00');

        $this->admin   = $this->hms->user('batte', [Role::Admin]);
        $this->cashier = $this->hms->user('nakato', [Role::Cashier]);

        foreach ($this->hms->accounting()->seedChartOfAccounts($this->admin, []) as $account) {
            $this->accounts[(string) $account['code']] = (string) $account['id'];
        }

        $this->vendorId = (string) $this->hms->procurement()->createVendor($this->admin, [
            'code' => 'ABC', 'name' => 'Abacus Pharma', 'payment_terms_days' => 30,
        ])['id'];
    }

    protected function tearDown(): void
    {
        $this->hms->stop();
    }

    // ── Chart of accounts ────────────────────────────────────────────────────

    public function test_the_seed_creates_the_accounts_a_hospital_needs_on_day_one(): void
    {
        self::assertCount(10, $this->accounts);
        self::assertArrayHasKey('12000', $this->accounts);   // receivables
        self::assertArrayHasKey('20000', $this->accounts);   // payables
    }

    public function test_seeding_twice_creates_nothing_the_second_time(): void
    {
        $again = $this->hms->accounting()->seedChartOfAccounts($this->admin, []);

        self::assertCount(10, $again);
    }

    public function test_only_an_asset_can_be_marked_as_a_bank_account(): void
    {
        // Marking receivables as a bank would put it on a reconciliation
        // screen that has no statement to agree it against.
        $account = $this->hms->accounting()->createAccount($this->admin, [
            'code' => '40200', 'name' => 'Lab income', 'account_type' => 'income', 'is_bank' => true,
        ]);

        self::assertFalse($account['is_bank']);
    }

    // ── The posting rule ─────────────────────────────────────────────────────

    public function test_an_unbalanced_entry_is_refused_with_the_difference(): void
    {
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('a difference of 1');

        $this->hms->accounting()->postEntry($this->admin, [
            'memo'  => 'Wrong by a shilling',
            'lines' => [
                ['account_id' => $this->accounts['10000'], 'debit' => 50_000],
                ['account_id' => $this->accounts['40000'], 'credit' => 49_999],
            ],
        ]);
    }

    public function test_a_balanced_entry_posts_and_its_lines_come_back(): void
    {
        $entry = $this->hms->accounting()->postEntry($this->admin, [
            'entry_date' => '2026-12-01',
            'memo'       => 'Opening the till',
            'lines'      => [
                ['account_id' => $this->accounts['10000'], 'debit' => 200_000, 'memo' => 'Float'],
                ['account_id' => $this->accounts['30000'], 'credit' => 200_000, 'memo' => 'Owner'],
            ],
        ]);

        self::assertStringStartsWith('RS-JE', (string) $entry['entry']['entry_no']);
        self::assertSame(200_000, (int) $entry['entry']['total_debit']);
        self::assertSame(200_000, (int) $entry['entry']['total_credit']);
        self::assertCount(2, $entry['lines']);
    }

    public function test_the_trial_balance_balances_after_any_sequence_of_postings(): void
    {
        $this->hms->accounting()->postEntry($this->admin, [
            'lines' => [
                ['account_id' => $this->accounts['10000'], 'debit' => 500_000],
                ['account_id' => $this->accounts['30000'], 'credit' => 500_000],
            ],
        ]);

        $this->hms->accounting()->postEntry($this->admin, [
            'lines' => [
                ['account_id' => $this->accounts['50100'], 'debit' => 120_000],
                ['account_id' => $this->accounts['10000'], 'credit' => 120_000],
            ],
        ]);

        $trial = $this->hms->accounting()->trialBalance($this->admin, []);

        self::assertTrue($trial['summary']['balanced']);
        self::assertSame(0, $trial['summary']['difference']);

        $byCode = array_column($trial['accounts'], null, 'code');
        // Cash: 500,000 in, 120,000 out.
        self::assertSame(380_000, $byCode['10000']['balance']);
        // Equity grows on a CREDIT, and a positive balance still means "more
        // of what this account is for".
        self::assertSame(500_000, $byCode['30000']['balance']);
    }

    public function test_an_account_ledger_carries_a_running_balance(): void
    {
        $this->hms->accounting()->postEntry($this->admin, [
            'entry_date' => '2026-12-01',
            'lines'      => [
                ['account_id' => $this->accounts['10000'], 'debit' => 300_000],
                ['account_id' => $this->accounts['30000'], 'credit' => 300_000],
            ],
        ]);

        $this->hms->accounting()->postEntry($this->admin, [
            'entry_date' => '2026-12-02',
            'lines'      => [
                ['account_id' => $this->accounts['50000'], 'debit' => 100_000],
                ['account_id' => $this->accounts['10000'], 'credit' => 100_000],
            ],
        ]);

        $ledger = $this->hms->accounting()->ledger($this->admin, $this->accounts['10000'], []);

        self::assertCount(2, $ledger);
        self::assertSame(300_000, $ledger[0]['balance']);
        self::assertSame(200_000, $ledger[1]['balance']);
    }

    // ── Supplier bills ───────────────────────────────────────────────────────

    private function bill(int $amount = 450_000): array
    {
        return $this->hms->accounting()->recordVendorBill($this->admin, [
            'vendor_id'  => $this->vendorId,
            'vendor_ref' => 'INV-8842',
            'bill_date'  => '2026-12-01',
            'items'      => [[
                'account_id'  => $this->accounts['13000'],
                'description' => 'Amoxicillin, 30 boxes',
                'amount'      => $amount,
            ]],
        ]);
    }

    public function test_a_bill_is_money_owed_and_posts_to_payables(): void
    {
        $bill = $this->bill();

        self::assertStringStartsWith('RS-VB', (string) $bill['bill']['bill_no']);
        self::assertSame('open', (string) $bill['bill']['status']);
        self::assertSame(450_000, (int) $bill['bill']['total_amount']);
        // Thirty-day terms, taken from the vendor.
        self::assertSame('2026-12-31', (string) $bill['bill']['due_on']);

        $trial  = $this->hms->accounting()->trialBalance($this->admin, []);
        $byCode = array_column($trial['accounts'], null, 'code');

        // The hospital now OWES 450,000 and holds 450,000 more stock.
        self::assertSame(450_000, $byCode['20000']['balance'], 'payables');
        self::assertSame(450_000, $byCode['13000']['balance'], 'stock');
        self::assertTrue($trial['summary']['balanced']);
    }

    public function test_the_payables_list_totals_what_is_owed(): void
    {
        $this->bill(450_000);
        $this->bill(120_000);

        $payables = $this->hms->accounting()->vendorBills($this->admin, ['unpaid_only' => true]);

        self::assertSame(2, $payables['total']);
        self::assertSame(570_000, $payables['owed']);
    }

    public function test_paying_a_bill_moves_money_out_of_the_bank_and_off_payables(): void
    {
        $billId = (string) $this->bill()['bill']['id'];

        // Put money in the bank first.
        $this->hms->accounting()->postEntry($this->admin, [
            'lines' => [
                ['account_id' => $this->accounts['10100'], 'debit' => 1_000_000],
                ['account_id' => $this->accounts['30000'], 'credit' => 1_000_000],
            ],
        ]);

        $paid = $this->hms->accounting()->payVendorBill($this->admin, $billId, [
            'amount'     => 450_000,
            'account_id' => $this->accounts['10100'],
            'reference'  => '000431',
        ]);

        self::assertSame('paid', (string) $paid['bill']['status']);

        $trial  = $this->hms->accounting()->trialBalance($this->admin, []);
        $byCode = array_column($trial['accounts'], null, 'code');

        self::assertSame(0, $byCode['20000']['balance'], 'nothing owed any more');
        self::assertSame(550_000, $byCode['10100']['balance'], 'bank');
        self::assertTrue($trial['summary']['balanced']);
    }

    public function test_a_part_payment_leaves_the_bill_open(): void
    {
        $billId = (string) $this->bill()['bill']['id'];

        $paid = $this->hms->accounting()->payVendorBill($this->admin, $billId, [
            'amount' => 200_000, 'account_id' => $this->accounts['10100'],
        ]);

        self::assertSame('part_paid', (string) $paid['bill']['status']);
        self::assertSame(200_000, (int) $paid['bill']['paid_amount']);
    }

    public function test_a_bill_cannot_be_overpaid(): void
    {
        $billId = (string) $this->bill(100_000)['bill']['id'];

        $this->expectExceptionMessage('more than is outstanding');

        $this->hms->accounting()->payVendorBill($this->admin, $billId, [
            'amount' => 200_000, 'account_id' => $this->accounts['10100'],
        ]);
    }

    public function test_a_bill_with_money_against_it_cannot_simply_be_cancelled(): void
    {
        $billId = (string) $this->bill()['bill']['id'];
        $this->hms->accounting()->payVendorBill($this->admin, $billId, [
            'amount' => 50_000, 'account_id' => $this->accounts['10100'],
        ]);

        $this->expectExceptionMessage('Raise a credit note instead');

        $this->hms->accounting()->cancelVendorBill($this->admin, $billId, ['reason' => 'Wrong supplier.']);
    }

    public function test_a_payment_must_come_from_a_bank_account(): void
    {
        $billId = (string) $this->bill()['bill']['id'];

        $this->expectExceptionMessage('is not a bank or cash account');

        $this->hms->accounting()->payVendorBill($this->admin, $billId, [
            'amount' => 10_000, 'account_id' => $this->accounts['50100'],
        ]);
    }

    // ── The bank ─────────────────────────────────────────────────────────────

    public function test_the_kind_decides_the_direction_not_the_sign_the_caller_typed(): void
    {
        $deposit = $this->hms->accounting()->recordBankTransaction($this->admin, [
            'account_id'         => $this->accounts['10100'],
            'counter_account_id' => $this->accounts['40000'],
            'txn_type'           => 'deposit',
            'amount'             => 300_000,
        ]);

        $withdrawal = $this->hms->accounting()->recordBankTransaction($this->admin, [
            'account_id'         => $this->accounts['10100'],
            'counter_account_id' => $this->accounts['50100'],
            'txn_type'           => 'withdrawal',
            'amount'             => 50_000,
        ]);

        self::assertSame(300_000, (int) $deposit['amount']);
        // A client that sent a negative deposit would otherwise take money out.
        self::assertSame(-50_000, (int) $withdrawal['amount']);
    }

    public function test_a_transfer_writes_two_rows_that_add_to_zero(): void
    {
        $this->hms->accounting()->recordBankTransaction($this->admin, [
            'account_id'         => $this->accounts['10100'],
            'counter_account_id' => $this->accounts['30000'],
            'txn_type'           => 'deposit',
            'amount'             => 500_000,
        ]);

        $this->hms->accounting()->transferBetweenAccounts($this->admin, [
            'from_account_id' => $this->accounts['10100'],
            'to_account_id'   => $this->accounts['10000'],
            'amount'          => 120_000,
        ]);

        $rows = $this->hms->rows(
            "SELECT account_id, amount FROM hms_bank_transactions WHERE txn_type = 'transfer' ORDER BY amount ASC",
        );

        self::assertCount(2, $rows);
        self::assertSame(0, (int) $rows[0]['amount'] + (int) $rows[1]['amount'],
            'the bank total must not change when money moves between two of its own accounts');

        $trial  = $this->hms->accounting()->trialBalance($this->admin, []);
        $byCode = array_column($trial['accounts'], null, 'code');

        self::assertSame(380_000, $byCode['10100']['balance']);
        self::assertSame(120_000, $byCode['10000']['balance']);
        self::assertTrue($trial['summary']['balanced']);
    }

    public function test_a_transfer_has_to_go_to_a_different_account(): void
    {
        $this->expectExceptionMessage('different account');

        $this->hms->accounting()->transferBetweenAccounts($this->admin, [
            'from_account_id' => $this->accounts['10100'],
            'to_account_id'   => $this->accounts['10100'],
            'amount'          => 1_000,
        ]);
    }

    public function test_reconciling_leaves_the_outstanding_items_outstanding(): void
    {
        $agreed = $this->hms->accounting()->recordBankTransaction($this->admin, [
            'account_id'         => $this->accounts['10100'],
            'counter_account_id' => $this->accounts['40000'],
            'txn_type'           => 'deposit',
            'amount'             => 400_000,
        ]);

        // A cheque written and not yet presented.
        $this->hms->accounting()->recordBankTransaction($this->admin, [
            'account_id'         => $this->accounts['10100'],
            'counter_account_id' => $this->accounts['50100'],
            'txn_type'           => 'cheque',
            'amount'             => 50_000,
        ]);

        $this->hms->accounting()->reconcile($this->admin, [
            'ids'           => [(string) $agreed['id']],
            'statement_ref' => 'STMT-2026-12',
        ]);

        $recon = $this->hms->accounting()->reconciliation($this->admin, $this->accounts['10100'], [
            'statement_balance' => 400_000,
        ]);

        self::assertSame(350_000, $recon['summary']['balance'], 'the hospital\'s own figure includes the cheque');
        self::assertSame(400_000, $recon['summary']['reconciled']);
        self::assertSame(-50_000, $recon['summary']['unreconciled']);
        // The statement agrees with everything that has been presented, so the
        // only gap is the outstanding cheque — which is not a discrepancy.
        self::assertSame(0, $recon['summary']['difference']);
        self::assertCount(1, $recon['outstanding']);
    }

    public function test_a_charge_nobody_told_the_hospital_about_shows_up_as_a_difference(): void
    {
        $deposit = $this->hms->accounting()->recordBankTransaction($this->admin, [
            'account_id'         => $this->accounts['10100'],
            'counter_account_id' => $this->accounts['40000'],
            'txn_type'           => 'deposit',
            'amount'             => 400_000,
        ]);

        // The deposit has been agreed, so the hospital's own agreed balance is
        // 400,000. The statement says 385,000 — the bank took 15,000 in
        // charges and told nobody.
        $this->hms->accounting()->reconcile($this->admin, ['ids' => [(string) $deposit['id']]]);

        $recon = $this->hms->accounting()->reconciliation($this->admin, $this->accounts['10100'], [
            'statement_balance' => 385_000,
        ]);

        self::assertSame(-15_000, $recon['summary']['difference']);
    }

    public function test_reconciling_the_same_transaction_twice_is_harmless(): void
    {
        $txn = $this->hms->accounting()->recordBankTransaction($this->admin, [
            'account_id'         => $this->accounts['10100'],
            'counter_account_id' => $this->accounts['40000'],
            'txn_type'           => 'deposit',
            'amount'             => 100_000,
        ]);

        self::assertSame(1, $this->hms->accounting()->reconcile($this->admin, ['ids' => [(string) $txn['id']]])['reconciled']);
        self::assertSame(0, $this->hms->accounting()->reconcile($this->admin, ['ids' => [(string) $txn['id']]])['reconciled']);
    }

    // ── The matrix ───────────────────────────────────────────────────────────

    public function test_a_cashier_may_read_the_books_but_not_post_to_them(): void
    {
        $this->hms->accounting()->accounts($this->cashier, []);   // allowed: V

        $this->expectException(\AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\SecurityException::class);

        $this->hms->accounting()->postEntry($this->cashier, [
            'lines' => [
                ['account_id' => $this->accounts['10000'], 'debit' => 1_000],
                ['account_id' => $this->accounts['30000'], 'credit' => 1_000],
            ],
        ]);
    }

    public function test_clinical_staff_cannot_see_the_books_at_all(): void
    {
        $doctor = $this->hms->user('mukasa', [Role::Doctor]);

        $this->expectException(\AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\SecurityException::class);

        $this->hms->accounting()->accounts($doctor, []);
    }
}
