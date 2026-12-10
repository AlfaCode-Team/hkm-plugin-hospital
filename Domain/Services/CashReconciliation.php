<?php

declare(strict_types=1);

namespace Plugins\Hospital\Domain\Services;

use Plugins\Hospital\Domain\ValueObjects\Money;

/**
 * SRS 3.3: "the cashier opens a shift with an opening float and closes it with
 * a count. The system shows expected cash against counted cash and the
 * difference."
 *
 * And FR-10.2: an expense paid out of the drawer "reduces expected cash at
 * shift close". That is the line that makes this arithmetic rather than a
 * subtraction — the drawer is float plus takings minus what was paid out of it,
 * and an expense recorded against the shift but paid from somewhere else must
 * NOT be subtracted.
 *
 * The difference is signed and is never hidden: a surplus is as much a
 * discrepancy as a shortfall, and rounding it away is how a float that is
 * quietly wrong every day stays quietly wrong.
 */
final readonly class CashReconciliation
{
    private function __construct(
        public Money $openingFloat,
        public Money $received,
        public Money $paidOut,
        public Money $expected,
        public ?Money $counted,
        /** counted − expected. Positive is a surplus, negative a shortfall. */
        public ?int $difference,
    ) {
    }

    /**
     * @param Money  $openingFloat the float the drawer started with
     * @param Money  $received     cash taken in on this shift: payments + POS sales + debt clearings
     * @param Money  $paidOut      expenses paid FROM this shift's cash (FR-10.2)
     * @param ?Money $counted      null while the shift is still open
     */
    public static function of(Money $openingFloat, Money $received, Money $paidOut, ?Money $counted = null): self
    {
        // Not Money::minus(): the drawer CAN be short, and a float of 50,000
        // against 60,000 of expenses is a real (if alarming) state that must be
        // reportable rather than throw.
        $expected = $openingFloat->amount + $received->amount - $paidOut->amount;

        return new self(
            openingFloat: $openingFloat,
            received:     $received,
            paidOut:      $paidOut,
            expected:     Money::of(max(0, $expected)),
            counted:      $counted,
            difference:   $counted === null ? null : $counted->amount - $expected,
        );
    }

    public function isBalanced(): bool
    {
        return $this->difference === 0;
    }

    /** 5.12: the Admin and Owner are notified of a "shift closed with a cash difference". */
    public function needsAttention(): bool
    {
        return $this->difference !== null && $this->difference !== 0;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'openingFloat' => $this->openingFloat->amount,
            'received'     => $this->received->amount,
            'paidOut'      => $this->paidOut->amount,
            'expected'     => $this->expected->amount,
            'counted'      => $this->counted?->amount,
            'difference'   => $this->difference,
            'balanced'     => $this->counted !== null && $this->isBalanced(),
        ];
    }
}
