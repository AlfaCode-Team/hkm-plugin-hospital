<?php

declare(strict_types=1);

namespace Plugins\Hospital\Domain\ValueObjects;

/**
 * Money, in whole Uganda shillings.
 *
 * SRS 6.1: "Money is stored as whole UGX integers. No decimals." There is no
 * sub-unit in circulation, so a decimal place would only ever hold a rounding
 * error — and a float would hold one even without decimals: 0.1 + 0.2 is not
 * 0.3 in any language on any machine, and a day's takings are thousands of
 * additions.
 *
 * Every amount in this module is an int from end to end: the column is an
 * INTEGER, the DTO is an int, the receipt renders an int. A float handed to
 * {@see of()} is REFUSED rather than rounded, because a caller that produced
 * 1500.0000001 has a bug worth seeing.
 */
final readonly class Money
{
    private function __construct(public int $amount)
    {
    }

    public static function zero(): self
    {
        return new self(0);
    }

    /** @throws \DomainException */
    public static function of(int $amount): self
    {
        if ($amount < 0) {
            throw new \DomainException('Money cannot be negative.');
        }

        return new self($amount);
    }

    /**
     * Money arriving from a request or a CSV.
     *
     * Accepts an int, or a string of digits (with the thousands separators a
     * person types). Refuses a float, a decimal, and anything else — see the
     * class note.
     *
     * @throws \DomainException
     */
    public static function parse(mixed $value, string $field = 'amount'): self
    {
        if (\is_int($value)) {
            return self::of($value);
        }

        if (\is_string($value)) {
            $clean = str_replace([',', ' ', "\u{00A0}"], '', trim($value));

            if ($clean !== '' && preg_match('/^\d+$/', $clean) === 1) {
                return self::of((int) $clean);
            }
        }

        throw new \DomainException(sprintf(
            '%s must be a whole number of shillings. Received: %s',
            $field,
            \is_scalar($value) ? var_export($value, true) : get_debug_type($value),
        ));
    }

    public function plus(self $other): self
    {
        return new self($this->amount + $other->amount);
    }

    /** @throws \DomainException when the result would go below zero */
    public function minus(self $other): self
    {
        return self::of($this->amount - $other->amount);
    }

    public function times(int $quantity): self
    {
        if ($quantity < 0) {
            throw new \DomainException('A quantity cannot be negative.');
        }

        return new self($this->amount * $quantity);
    }

    public function isZero(): bool
    {
        return $this->amount === 0;
    }

    public function isMoreThan(self $other): bool
    {
        return $this->amount > $other->amount;
    }

    /** UI-6: "money as UGX with thousands separators (UGX 25,000)". */
    public function format(): string
    {
        return 'UGX ' . number_format($this->amount, 0, '.', ',');
    }
}
