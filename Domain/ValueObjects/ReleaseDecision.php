<?php

declare(strict_types=1);

namespace Plugins\Hospital\Domain\ValueObjects;

/**
 * Whether a visit's work may be handed over, and on what grounds.
 *
 * ── WHY A VERDICT AND NOT A BOOLEAN ───────────────────────────────────────
 * The gates this replaces returned `true`/`false`, and every caller then had to
 * reconstruct WHY — which is how the pharmacy came to phrase "This prescription
 * has not been paid for (X outstanding). Send the patient to the cashier first"
 * from a bare `balance > 0`, a sentence that is wrong the moment a deposit
 * policy exists. A refused patient is told a number and sent somewhere, so the
 * number and the grounds travel with the answer.
 *
 * `because` is a machine word, deliberately not a sentence: the laboratory, the
 * pharmacy and the ward each say it differently to a different person, and a
 * domain object that wrote their copy for them would be a domain object
 * deciding what a screen says.
 *
 *   allowed    paid | approved | deposit | part_paid
 *   refused    no_bill | voided | owing | pay_first
 */
final readonly class ReleaseDecision
{
    private function __construct(
        /** True when the work may be handed over. */
        public bool $allowed,
        /** Why, as one machine word. See the list above. */
        public string $because,
        /**
         * What must STILL be paid to release, in minor units — never the whole
         * balance. Zero on an allowed verdict and on a refusal that money
         * cannot fix (`no_bill`, `voided`).
         */
        public int $shortfall,
        /**
         * The deposit this bill had to reach, in minor units. Zero where no
         * deposit decided it — a bill paid in full, or one an administrator
         * released.
         */
        public int $required,
    ) {
    }

    public static function allowed(string $because, int $required): self
    {
        return new self(true, $because, 0, $required);
    }

    public static function refused(string $because, int $shortfall, int $required): self
    {
        return new self(false, $because, max(0, $shortfall), $required);
    }

    /** True when paying `shortfall` would release the work. */
    public function payable(): bool
    {
        // ASKED OF THE MONEY, NOT OF THE WORD. This used to read
        // `because === 'owing'`, which silently answered "no" the day a second
        // refusal that money fixes was added (`pay_first`) — and answering no
        // means a screen that shows no shortfall and a cashier with no number
        // to collect. The two refusals money cannot fix carry a zero
        // shortfall by construction, so the amount is the whole question.
        return !$this->allowed && $this->shortfall > 0;
    }
}
