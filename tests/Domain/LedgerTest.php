<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins\Hospital\Domain;

use PHPUnit\Framework\TestCase;
use Plugins\Hospital\Domain\Services\Ledger;
use Plugins\Hospital\Domain\ValueObjects\AccountType;

/** Double entry, and which way each account runs. */
final class LedgerTest extends TestCase
{
    private function line(int $debit = 0, int $credit = 0): array
    {
        return ['debit' => $debit, 'credit' => $credit, 'account_id' => 'a'];
    }

    public function test_a_balanced_entry_is_accepted(): void
    {
        self::assertNull(Ledger::refuse([$this->line(debit: 50_000), $this->line(credit: 50_000)]));
    }

    public function test_an_entry_that_does_not_balance_says_by_how_much(): void
    {
        // No tolerance. A one-shilling difference is a typo somebody can fix
        // now; a rounding rule that absorbed it would let a real error through
        // one shilling at a time.
        $refusal = Ledger::refuse([$this->line(debit: 50_000), $this->line(credit: 49_999)]);

        self::assertSame(
            'This does not balance: 50,000 debited and 49,999 credited, a difference of 1.',
            $refusal,
        );
    }

    public function test_a_line_cannot_be_both_a_debit_and_a_credit(): void
    {
        // A line carrying both is two lines pretending to be one, and the net
        // of the pair hides which account was actually meant.
        self::assertSame(
            'Line 2 is both a debit and a credit. It has to be one or the other.',
            Ledger::refuse([$this->line(debit: 100), ['debit' => 50, 'credit' => 50]]),
        );
    }

    public function test_a_line_with_no_amount_is_refused(): void
    {
        self::assertSame('Line 2 has no amount.', Ledger::refuse([$this->line(debit: 100), $this->line()]));
    }

    public function test_an_entry_needs_two_sides(): void
    {
        self::assertSame('An entry needs at least two lines.', Ledger::refuse([$this->line(debit: 100)]));
        self::assertSame('An entry needs at least two lines.', Ledger::refuse([]));
    }

    public function test_a_many_sided_entry_balances_across_all_of_them(): void
    {
        self::assertNull(Ledger::refuse([
            $this->line(debit: 30_000),
            $this->line(debit: 20_000),
            $this->line(credit: 45_000),
            $this->line(credit: 5_000),
        ]));
    }

    public function test_totals_add_each_side_separately(): void
    {
        $totals = Ledger::totals([$this->line(debit: 30_000), $this->line(credit: 10_000), $this->line(credit: 20_000)]);

        self::assertSame(['debit' => 30_000, 'credit' => 30_000], $totals);
    }

    // ── Which way each account runs ──────────────────────────────────────────

    public function test_assets_and_expenses_grow_on_a_debit(): void
    {
        self::assertTrue(AccountType::Asset->increasesOnDebit());
        self::assertTrue(AccountType::Expense->increasesOnDebit());
    }

    public function test_liabilities_income_and_equity_grow_on_a_credit(): void
    {
        // Getting this backwards for ONE type is how a set of books balances
        // perfectly while saying the opposite of the truth.
        self::assertFalse(AccountType::Liability->increasesOnDebit());
        self::assertFalse(AccountType::Income->increasesOnDebit());
        self::assertFalse(AccountType::Equity->increasesOnDebit());
    }

    public function test_a_positive_balance_always_means_more_of_what_the_account_is_for(): void
    {
        // Cash in the bank: debited 500,000, credited 200,000 → 300,000 held.
        self::assertSame(300_000, Ledger::balanceOf(AccountType::Asset, 500_000, 200_000));

        // Owed to a supplier: credited 500,000, debited 200,000 → 300,000 owed.
        // The same two numbers, and both answers are "300,000", because a
        // manager should never have to remember the sign of the account they
        // happen to be looking at.
        self::assertSame(300_000, Ledger::balanceOf(AccountType::Liability, 200_000, 500_000));
    }

    public function test_the_opening_balance_is_carried(): void
    {
        self::assertSame(1_300_000, Ledger::balanceOf(AccountType::Asset, 500_000, 200_000, opening: 1_000_000));
    }

    public function test_an_overdrawn_asset_goes_negative_rather_than_clamping(): void
    {
        // An overdrawn account is a fact. Clamping at zero would hide it.
        self::assertSame(-50_000, Ledger::balanceOf(AccountType::Asset, 100_000, 150_000));
    }

    public function test_a_trial_balance_reports_the_difference_not_just_a_boolean(): void
    {
        $balanced = Ledger::trialBalance([
            ['account_type' => 'asset', 'debit' => 100_000, 'credit' => 0],
            ['account_type' => 'income', 'debit' => 0, 'credit' => 100_000],
        ]);

        self::assertTrue($balanced['balanced']);
        self::assertSame(0, $balanced['difference']);

        $broken = Ledger::trialBalance([
            ['account_type' => 'asset', 'debit' => 100_000, 'credit' => 0],
            ['account_type' => 'income', 'debit' => 0, 'credit' => 90_000],
        ]);

        self::assertFalse($broken['balanced']);
        // The number a bookkeeper actually hunts with.
        self::assertSame(10_000, $broken['difference']);
    }

    // ── The bank ─────────────────────────────────────────────────────────────

    public function test_a_reconciliation_agreeing_with_the_statement_has_no_difference(): void
    {
        // 1,000,000 opening, 400,000 of agreed movement, 50,000 still
        // outstanding. The statement says 1,400,000 — the outstanding cheque
        // has not been presented, and that is not a discrepancy.
        $r = Ledger::reconcile(
            opening: 1_000_000,
            reconciledTotal: 400_000,
            unreconciledTotal: -50_000,
            statementBalance: 1_400_000,
        );

        self::assertSame(1_350_000, $r['balance'], 'the hospital\'s own figure includes the cheque');
        self::assertSame(1_400_000, $r['reconciled']);
        self::assertSame(-50_000, $r['unreconciled']);
        self::assertSame(0, $r['difference']);
    }

    public function test_a_charge_nobody_told_the_hospital_about_shows_as_a_difference(): void
    {
        $r = Ledger::reconcile(
            opening: 1_000_000,
            reconciledTotal: 0,
            unreconciledTotal: 0,
            statementBalance: 985_000,
        );

        // The only number on a reconciliation worth looking at.
        self::assertSame(-15_000, $r['difference']);
    }
}
