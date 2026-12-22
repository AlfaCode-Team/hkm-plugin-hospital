<?php

declare(strict_types=1);

namespace Plugins\Hospital\Domain\Services;

use Plugins\Hospital\Domain\ValueObjects\BillItemType;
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
 *   4. PAY-FIRST  every charge that must be settled in full is covered, and
 *                 something has been paid. What is left stands as the
 *                 patient's debt. See `BillItemType::mustBePaidInFull()`.
 *
 * ────────────────────────────────────────────────────────────────────────────
 * THE DEPOSIT PERCENTAGE IS NO LONGER WHAT DECIDES — READ THIS BEFORE EDITING
 * ────────────────────────────────────────────────────────────────────────────
 *
 * This changed after testing, and the change is deliberate. It used to be that
 * at the default of 100 per cent nothing released until the balance was zero,
 * and a hospital that never touched the setting saw no change at all. That
 * default is what refused a 619,500 bill with 350,000 handed over, and the
 * answer from the hospital was that it is the wrong rule, not the wrong number:
 *
 *   "The consultation fee (paid before the doctor) and lab tests (paid before
 *   the laboratory is notified) must still be paid in full. Treatment and
 *   medicine should accept part payment. The balance should be recorded
 *   against the patient as a debt, to collect later."
 *
 * So WHAT is being paid for now decides, not how much. A bill releases once
 * every pay-in-full charge on it is covered and any money at all has been
 * taken; the shortfall a refusal reports is the gated amount, which is what the
 * cashier has to collect to get the work moving.
 *
 * `hospital.deposit_release_percent` survives as a FLOOR for a bill with
 * nothing gated and nothing paid — 0 still means "treat first, bill after", and
 * it is spelled out because a guard "rejecting" 0 as unset would silently turn
 * that policy into 100. What it can no longer do is hold medicine back from a
 * patient who has paid for every test they were given.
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

        // ── WHAT MUST BE SETTLED IN FULL, WHATEVER THE DEPOSIT POLICY SAYS ──
        //
        // The consultation, registration and admission fees and every lab test
        // — {@see BillItemType::mustBePaidInFull()} carries which, and why.
        // This OUTRANKS the deposit rule rather than averaging with it: a
        // hospital that set a 30% deposit did not thereby say "run a 90,000
        // panel on 27,000", and a reagent spent is not a debt anybody can
        // collect.
        //
        // Absent from the array — a fixture, a sync payload, a bill read by a
        // path that predates the column — it is 0 and nothing is gated, which
        // is exactly the behaviour this replaced.
        //
        // The payment is allocated to these lines FIRST. That is not a choice
        // so much as the only reading that matches a patient's: money handed
        // over at the door pays for the door.
        $payFirst = max(0, min($total, (int) ($bill['pay_first'] ?? 0)));

        if ($paid < $payFirst) {
            return ReleaseDecision::refused('pay_first', $payFirst - $paid, $payFirst);
        }

        $required = max(self::depositOn($total, $percent), $payFirst);

        // THE PART PAYMENT THAT RELEASES. Once everything gated is covered,
        // treatment and medicine go out on what has been paid and the rest
        // stands as the patient's debt — "the balance should be recorded
        // against the patient as a debt, to collect later". The deposit policy
        // remains a floor a hospital may raise above the gated amount; what it
        // can no longer do is hold back medicine from a patient who has paid
        // for every test they were given.
        if ($paid > 0) {
            return ReleaseDecision::allowed('part_paid', $payFirst);
        }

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
