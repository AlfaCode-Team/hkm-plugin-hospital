<?php

declare(strict_types=1);

namespace Plugins\Hospital\Domain\Services;

use Plugins\Hospital\Domain\ValueObjects\AccountType;

/**
 * Double entry, as three rules.
 *
 * 1. AN ENTRY BALANCES OR IT IS NOT POSTED. Debits equal credits, exactly, to
 *    the shilling. There is no tolerance: a one-shilling difference is a typo
 *    somebody can fix now, and a rounding rule that absorbed it would let a
 *    real error of any size through one shilling at a time.
 *
 * 2. A LINE IS A DEBIT OR A CREDIT, NEVER BOTH. A line carrying both is two
 *    lines pretending to be one, and the net of the pair hides which account
 *    was actually meant.
 *
 * 3. A BALANCE DEPENDS ON WHICH WAY THE ACCOUNT RUNS. An asset grows on a
 *    debit; a liability grows on a credit. {@see AccountType::increasesOnDebit()}
 *    holds that, and this class is the only caller — so the sign is decided
 *    once rather than at every report.
 *
 * Pure.
 */
final class Ledger
{
    /**
     * Why these lines cannot be posted, or null if they can.
     *
     * @param list<array{debit?: int|string, credit?: int|string, account_id?: string}> $lines
     */
    public static function refuse(array $lines): ?string
    {
        if (\count($lines) < 2) {
            return 'An entry needs at least two lines.';
        }

        $debit  = 0;
        $credit = 0;

        foreach ($lines as $i => $line) {
            $d = max(0, (int) ($line['debit'] ?? 0));
            $c = max(0, (int) ($line['credit'] ?? 0));

            if ($d > 0 && $c > 0) {
                return sprintf('Line %d is both a debit and a credit. It has to be one or the other.', $i + 1);
            }

            if ($d === 0 && $c === 0) {
                return sprintf('Line %d has no amount.', $i + 1);
            }

            $debit  += $d;
            $credit += $c;
        }

        if ($debit !== $credit) {
            return sprintf(
                'This does not balance: %s debited and %s credited, a difference of %s.',
                number_format($debit),
                number_format($credit),
                number_format(abs($debit - $credit)),
            );
        }

        return null;
    }

    /**
     * @param  list<array{debit?: int|string, credit?: int|string}> $lines
     * @return array{debit: int, credit: int}
     */
    public static function totals(array $lines): array
    {
        $debit  = 0;
        $credit = 0;

        foreach ($lines as $line) {
            $debit  += max(0, (int) ($line['debit'] ?? 0));
            $credit += max(0, (int) ($line['credit'] ?? 0));
        }

        return ['debit' => $debit, 'credit' => $credit];
    }

    /**
     * The balance of an account, given its totals and which way it runs.
     *
     * Positive always means "more of what this account is for": more cash in
     * an asset, more owed on a liability. A manager reading a report should
     * never have to remember the sign convention of the account they are
     * looking at.
     */
    public static function balanceOf(AccountType $type, int $debit, int $credit, int $opening = 0): int
    {
        return $opening + ($type->increasesOnDebit() ? $debit - $credit : $credit - $debit);
    }

    /**
     * A trial balance: every account, and whether the whole thing balances.
     *
     * @param  list<array{account_type: string, debit: int|string, credit: int|string}> $rows
     * @return array{debit: int, credit: int, balanced: bool, difference: int}
     */
    public static function trialBalance(array $rows): array
    {
        $debit  = 0;
        $credit = 0;

        foreach ($rows as $row) {
            $debit  += max(0, (int) $row['debit']);
            $credit += max(0, (int) $row['credit']);
        }

        return [
            'debit'      => $debit,
            'credit'     => $credit,
            'balanced'   => $debit === $credit,
            'difference' => $debit - $credit,
        ];
    }

    /**
     * How a bank account stands against the bank's own figure.
     *
     * The `difference` is what is NOT agreed — cheques written and not yet
     * presented, deposits in transit, charges nobody told the hospital about.
     * It is the only number on a reconciliation worth looking at, so it is
     * returned rather than left to be worked out from two others.
     *
     * @return array{opening: int, movements: int, balance: int, reconciled: int, unreconciled: int, difference: int}
     */
    public static function reconcile(int $opening, int $reconciledTotal, int $unreconciledTotal, int $statementBalance): array
    {
        $balance = $opening + $reconciledTotal + $unreconciledTotal;

        return [
            'opening'      => $opening,
            'movements'    => $reconciledTotal + $unreconciledTotal,
            'balance'      => $balance,
            'reconciled'   => $opening + $reconciledTotal,
            'unreconciled' => $unreconciledTotal,
            // What the statement says, minus what the hospital has agreed.
            // Zero means the only gap is the transactions still outstanding.
            'difference'   => $statementBalance - ($opening + $reconciledTotal),
        ];
    }
}
