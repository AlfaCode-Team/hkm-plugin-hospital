<?php

declare(strict_types=1);

namespace Plugins\Hospital\Domain\ValueObjects;

/**
 * The five kinds of account, and which way each one increases.
 *
 * `increasesOnDebit()` is the whole reason this is a type and not a string.
 * An asset grows when it is debited and a liability grows when it is
 * credited, and getting that backwards for one account type is how a set of
 * books balances perfectly while saying the opposite of the truth.
 */
enum AccountType: string
{
    case Asset     = 'asset';
    case Liability = 'liability';
    case Equity    = 'equity';
    case Income    = 'income';
    case Expense   = 'expense';

    public static function parse(string $value): self
    {
        return self::tryFrom(strtolower(trim($value)))
            ?? throw new \DomainException(sprintf(
                'Unknown account type "%s". Expected one of: %s.',
                $value,
                implode(', ', array_column(self::cases(), 'value')),
            ));
    }

    /** Does a debit make this account's balance bigger? */
    public function increasesOnDebit(): bool
    {
        return $this === self::Asset || $this === self::Expense;
    }

    /**
     * Does this account belong on the balance sheet (rather than the profit
     * and loss)?
     */
    public function isBalanceSheet(): bool
    {
        return $this === self::Asset || $this === self::Liability || $this === self::Equity;
    }

    public function label(): string
    {
        return match ($this) {
            self::Asset     => 'Asset',
            self::Liability => 'Liability',
            self::Equity    => 'Equity',
            self::Income    => 'Income',
            self::Expense   => 'Expense',
        };
    }
}
