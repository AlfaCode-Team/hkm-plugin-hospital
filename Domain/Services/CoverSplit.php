<?php

declare(strict_types=1);

namespace Plugins\Hospital\Domain\Services;

/**
 * How a bill divides between the payer and the patient.
 *
 * THE RULE, STATED ONCE:
 *
 *     patient = copay_fixed + round(total × copay_percent ÷ 100)
 *     payer   = total − patient,  then capped at what is left of the cover
 *
 * Both co-pay terms APPLY TOGETHER and are added. Almost every scheme uses one
 * or the other, so the unused one is zero and the sum is the single term — but
 * a scheme with "10% and the first 5,000" is a real product, and a rule of
 * "whichever is greater" would quietly charge the patient less than the
 * contract says on every bill above 50,000.
 *
 * WHERE EACH FIGURE COMES FROM
 * ----------------------------
 * The member's own terms, else the scheme's, else the payer's. Null means
 * INHERIT and zero means NONE, and keeping those apart is the whole reason
 * the columns are nullable: a staff scheme with no co-pay at all must be
 * expressible, and "0" has to mean that rather than "ask the payer".
 *
 * THE COVER LIMIT CANNOT BE OVERDRAWN
 * -----------------------------------
 * What the limit will not take falls to the PATIENT, who is standing at the
 * desk and can be told. The alternative — letting the payer's share exceed the
 * cover — produces a claim the insurer rejects weeks later, by which time the
 * patient has gone home believing they paid. That rejection is the single most
 * expensive thing a claims desk deals with, so it is designed out here.
 *
 * Pure: every figure is passed in. No database, no settings, no clock.
 */
final class CoverSplit
{
    /**
     * @param int      $total         the bill, in whole shillings
     * @param int|null $copayPercent  member → scheme → payer, already resolved
     * @param int|null $copayFixed    likewise
     * @param int      $coverLimit    0 means unlimited
     * @param int      $usedAmount    already consumed against that limit
     *
     * @return array{payer: int, patient: int, copayPercent: int, copayFixed: int, limited: bool, note: ?string}
     */
    public static function split(
        int $total,
        ?int $copayPercent,
        ?int $copayFixed,
        int $coverLimit = 0,
        int $usedAmount = 0,
    ): array {
        $total   = max(0, $total);
        $percent = max(0, min(100, $copayPercent ?? 0));
        $fixed   = max(0, $copayFixed ?? 0);

        // Rounded to the shilling. The hospital deals in whole shillings
        // (6.1) and a fraction here would be a rounding difference that turns
        // up on a claim reconciliation months later.
        $patient = $fixed + (int) round($total * $percent / 100);
        $patient = max(0, min($total, $patient));
        $payer   = $total - $patient;

        $limited = false;
        $note    = null;

        if ($coverLimit > 0) {
            $remaining = max(0, $coverLimit - max(0, $usedAmount));

            if ($payer > $remaining) {
                $over    = $payer - $remaining;
                $payer   = $remaining;
                $patient = $total - $payer;
                $limited = true;
                $note    = $remaining === 0
                    ? 'The cover limit is already used up, so the patient pays the whole bill.'
                    : sprintf(
                        'Only %s of cover is left, so %s falls to the patient.',
                        number_format($remaining),
                        number_format($over),
                    );
            }
        }

        return [
            'payer'        => $payer,
            'patient'      => $patient,
            'copayPercent' => $percent,
            'copayFixed'   => $fixed,
            'limited'      => $limited,
            'note'         => $note,
        ];
    }

    /**
     * Resolve one term down the chain: member, then scheme, then payer.
     *
     * Written out rather than inlined as `??` at three call sites, because the
     * direction is the thing that is easy to reverse and impossible to see
     * once it is wrong — a payer's default silently overriding the member's
     * negotiated rate looks completely normal on every screen.
     */
    public static function term(?int $member, ?int $scheme, ?int $payer): int
    {
        return $member ?? $scheme ?? $payer ?? 0;
    }

    /**
     * Why this membership cannot be used today, or null if it can.
     *
     * @param array<string, mixed> $member the membership row
     */
    public static function refuse(array $member, string $today): ?string
    {
        $status = strtolower(trim((string) ($member['status'] ?? 'active')));

        if ($status === 'suspended') {
            return 'That membership is suspended.';
        }

        if ($status === 'expired') {
            return 'That membership has expired.';
        }

        $from = trim((string) ($member['valid_from'] ?? ''));
        $to   = trim((string) ($member['valid_to'] ?? ''));

        if ($from !== '' && $today < substr($from, 0, 10)) {
            return sprintf('That cover does not start until %s.', substr($from, 0, 10));
        }

        // Compared as dates, not instants: a card valid "to 2026-12-31" is good
        // all of the 31st, and a datetime comparison would refuse it at one
        // minute past midnight on the 31st for everybody who still has a day.
        if ($to !== '' && $today > substr($to, 0, 10)) {
            return sprintf('That cover expired on %s.', substr($to, 0, 10));
        }

        return null;
    }
}
