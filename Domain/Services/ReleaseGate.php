<?php

declare(strict_types=1);

namespace Plugins\Hospital\Domain\Services;

use Plugins\Hospital\Domain\ValueObjects\ReleaseDecision;

/**
 * MAY THE WORK BE HANDED OVER YET?
 *
 * ────────────────────────────────────────────────────────────────────────────
 * ONE QUESTION, ASKED IN FOUR PLACES, ANSWERED HERE
 * ────────────────────────────────────────────────────────────────────────────
 *
 * "The lab, pharmacy or nurse should be released once a set deposit is paid, or
 * when an administrator approves it. Today they are released only when the
 * whole bill reaches zero."
 *
 * Before this, each gate asked the question in its own words and they all asked
 * the same wrong one:
 *
 *   `PharmacyService::dispense()`  `(int) $bill['balance'] > 0` → 402
 *   `LabService::isPaid()`         `balance <= 0 && status !== 'voided'`
 *   `LabService::queue()`          `balance <= 0 ? 'paid' : …` for the screen
 *
 * Three copies of one rule is three places for the next change to be made in
 * two of them. The list above is also the reason this is a DOMAIN service and
 * not a method on the billing service: the laboratory and the pharmacy must not
 * have to call into billing to find out whether to work, and a rule about money
 * that reads no database is exactly what the domain layer is for.
 *
 * ────────────────────────────────────────────────────────────────────────────
 * THE THREE WAYS A BILL RELEASES, IN THE ORDER THEY ARE ASKED
 * ────────────────────────────────────────────────────────────────────────────
 *
 *   1. PAID       the balance is zero. The old rule, and still the common one.
 *   2. APPROVED   an administrator released it: `released_at` is set, with the
 *                 name and the reason beside it. An exception to the rule
 *                 below, which is why it is a row and not a setting.
 *   3. DEPOSIT    `paid` has reached `hospital.deposit_release_percent` of
 *                 `total`. A standing policy of the hospital, the same for
 *                 everybody.
 *
 * ────────────────────────────────────────────────────────────────────────────
 * 100 PER CENT IS THE DEFAULT, AND IT IS EXACTLY TODAY'S BEHAVIOUR
 * ────────────────────────────────────────────────────────────────────────────
 *
 * At 100 the required deposit IS the total, so rule 3 can only pass when the
 * balance is zero, which rule 1 has already allowed. A hospital that never
 * touches the setting therefore sees no change at all — which is the only safe
 * way to ship a change to the rule that decides whether a patient is treated.
 *
 * 0 is a real answer and not a mistake: a hospital that treats first and bills
 * afterwards sets 0 and every bill releases. It is spelled out here because a
 * guard "rejecting" 0 as unset would silently turn that policy into 100.
 *
 * ────────────────────────────────────────────────────────────────────────────
 * THE SHORTFALL IS WHAT IS NEEDED *NOW*, NOT WHAT IS OWED
 * ────────────────────────────────────────────────────────────────────────────
 *
 * A refusal carries `shortfall` — what must still be paid to RELEASE — while
 * the bill's own `balance` stays what is owed in total. On a 50,000 bill with a
 * 50% deposit and 10,000 paid, those are 15,000 and 40,000, and the cashier
 * needs the first one to answer "how much to get the medicines out". Telling
 * somebody who may leave owing 40,000 that they must pay 40,000 is the bug this
 * distinction exists to avoid.
 *
 * The deposit rounds UP: half of 999 is 500, not 499. "At least half" is what a
 * hospital setting a deposit means, and a rounding that lets a bill release one
 * unit short is a rounding somebody will find.
 */
final class ReleaseGate
{
    /** What a hospital that has never set a deposit policy uses. */
    public const DEFAULT_PERCENT = 100;

    /**
     * @param array<string, mixed>|null $bill    the visit's live bill, or null
     * @param int                       $percent `hospital.deposit_release_percent`
     */
    public static function decide(?array $bill, int $percent = self::DEFAULT_PERCENT): ReleaseDecision
    {
        if ($bill === null) {
            return ReleaseDecision::refused('no_bill', 0, 0);
        }

        // Voided is not "unpaid": the bill was reversed, so there is nothing to
        // pay and nothing to release against. A hospital wanting the work done
        // raises a new bill.
        if ((string) ($bill['status'] ?? '') === 'voided' || (int) ($bill['is_voided'] ?? 0) === 1) {
            return ReleaseDecision::refused('voided', 0, 0);
        }

        $total = max(0, (int) ($bill['total'] ?? 0));
        $paid  = max(0, (int) ($bill['paid'] ?? 0));

        if ((int) ($bill['balance'] ?? 0) <= 0) {
            return ReleaseDecision::allowed('paid', 0);
        }

        // An approval outranks the deposit rule, because it was taken in
        // knowledge of it. Checked for emptiness as well as null: a sync that
        // round-trips a datetime through a driver that writes '' for NULL
        // must not read as an authorisation nobody gave.
        if (trim((string) ($bill['released_at'] ?? '')) !== '') {
            return ReleaseDecision::allowed('approved', 0);
        }

        $required = self::depositOn($total, $percent);

        if ($paid >= $required) {
            return ReleaseDecision::allowed('deposit', $required);
        }

        return ReleaseDecision::refused('owing', $required - $paid, $required);
    }

    /**
     * The deposit a bill of this size has to reach, in minor units.
     *
     * Rounded UP, and clamped to the total: a percentage above 100 — which a
     * settings box can be typed into — must not demand more than the bill.
     */
    public static function depositOn(int $total, int $percent): int
    {
        $percent = max(0, min(100, $percent));

        if ($percent === 0 || $total <= 0) {
            return 0;
        }

        return min($total, intdiv($total * $percent + 99, 100));
    }
}
