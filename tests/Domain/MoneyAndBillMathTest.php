<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins\Hospital\Domain;

use PHPUnit\Framework\TestCase;
use Plugins\Hospital\Domain\Services\BillMath;
use Plugins\Hospital\Domain\ValueObjects\BillStatus;
use Plugins\Hospital\Domain\ValueObjects\Money;

/** SRS 6.1's integer shillings, and 5.9's arithmetic. */
final class MoneyAndBillMathTest extends TestCase
{
    public function test_money_refuses_a_float_rather_than_rounding_it(): void
    {
        // A caller that produced 1500.5 has a bug. Rounding it puts the
        // difference somewhere nobody will look for it.
        $this->expectException(\DomainException::class);

        Money::parse(1500.5, 'amount');
    }

    public function test_money_accepts_what_a_person_types(): void
    {
        self::assertSame(25000, Money::parse('25,000')->amount);
        self::assertSame(25000, Money::parse(' 25 000 ')->amount);
        self::assertSame(25000, Money::parse(25000)->amount);
    }

    public function test_money_formats_the_way_ui_6_asks(): void
    {
        self::assertSame('UGX 25,000', Money::of(25000)->format());
        self::assertSame('UGX 0', Money::zero()->format());
    }

    public function test_money_cannot_go_negative(): void
    {
        $this->expectException(\DomainException::class);

        Money::of(10000)->minus(Money::of(15000));
    }

    public function test_a_bill_totals_only_its_live_lines(): void
    {
        // 6.1: records are voided, not deleted — so every sum has to step over
        // the voided ones.
        $items = [
            ['line_total' => 10000, 'item_type' => 'service',  'is_voided' => false],
            ['line_total' => 25000, 'item_type' => 'lab_test', 'is_voided' => false],
            ['line_total' => 99000, 'item_type' => 'medicine', 'is_voided' => true],
        ];

        self::assertSame(35000, BillMath::total($items)->amount);
    }

    public function test_a_postgres_style_false_string_is_not_truthy(): void
    {
        // With PDO::ATTR_STRINGIFY_FETCHES a PostgreSQL BOOLEAN arrives as 'f',
        // and `(bool) 'f'` is TRUE. A live line would vanish from the total.
        $items = [['line_total' => 10000, 'item_type' => 'service', 'is_voided' => 'f']];

        self::assertSame(10000, BillMath::total($items)->amount);
    }

    public function test_an_overpayment_never_becomes_a_negative_balance(): void
    {
        // Change is handed back at the counter (FR-8.3); the hospital does not
        // carry a credit. A negative balance would reach the debtors list as
        // money owed TO a patient, which v1 has no concept of.
        $balance = BillMath::balance(Money::of(30000), Money::of(50000));

        self::assertSame(0, $balance->amount);
    }

    public function test_bill_status_follows_the_money(): void
    {
        self::assertSame(BillStatus::Open, BillMath::statusOf(Money::of(30000), Money::zero()));
        self::assertSame(BillStatus::Partial, BillMath::statusOf(Money::of(30000), Money::of(10000)));
        self::assertSame(BillStatus::Cleared, BillMath::statusOf(Money::of(30000), Money::of(30000)));
        self::assertSame(BillStatus::Voided, BillMath::statusOf(Money::of(30000), Money::of(30000), voided: true));
    }

    public function test_a_zero_total_bill_is_cleared_not_open(): void
    {
        // A visit that incurred no charge must not appear in the debtors list.
        self::assertSame(BillStatus::Cleared, BillMath::statusOf(Money::zero(), Money::zero()));
        self::assertFalse(BillStatus::Cleared->isDebt());
        self::assertTrue(BillStatus::Partial->isDebt());
    }

    public function test_a_part_payment_is_apportioned_across_the_categories(): void
    {
        // 8.2's daily summary splits CASH RECEIVED by category. Attributing a
        // part payment wholly to the first line would make the medicine column
        // wrong by exactly the consultation fee, every time somebody paid half.
        $items = [
            ['line_total' => 10000, 'item_type' => 'service',  'is_voided' => false],
            ['line_total' => 30000, 'item_type' => 'medicine', 'is_voided' => false],
        ];

        $split = BillMath::splitByCategory($items, Money::of(20000));

        self::assertSame(5000, $split['service']);
        self::assertSame(15000, $split['medicine']);
        self::assertSame(20000, array_sum($split));
    }

    public function test_the_split_always_adds_back_to_the_cash_taken(): void
    {
        // Three columns a shilling out is invisible; the total being out fails
        // 9.4's manual count. The remainder goes to the last category.
        $items = [
            ['line_total' => 3333, 'item_type' => 'service',   'is_voided' => false],
            ['line_total' => 3333, 'item_type' => 'lab_test',  'is_voided' => false],
            ['line_total' => 3334, 'item_type' => 'procedure', 'is_voided' => false],
        ];

        foreach ([1, 7, 999, 5000, 10000] as $paid) {
            $split = BillMath::splitByCategory($items, Money::of($paid));

            self::assertSame($paid, array_sum($split), 'cash taken ' . $paid);
        }
    }

    public function test_nothing_is_apportioned_when_nothing_was_paid(): void
    {
        $items = [['line_total' => 10000, 'item_type' => 'service', 'is_voided' => false]];

        self::assertSame(0, array_sum(BillMath::splitByCategory($items, Money::zero())));
    }
}
