<?php

declare(strict_types=1);

namespace Plugins\Hospital\Domain\Services;

/**
 * The numbers a PERSON reads: patient, visit, bill, receipt.
 *
 * SRS 6.3: "Patient numbers, visit numbers, bill numbers and receipt numbers
 * run in sequence per branch with a branch code prefix, so two branches never
 * produce the same number. Offline numbering must never reuse a number."
 *
 * The prefix is what makes the second half of that sentence achievable without
 * the internet: the branch owns its own counter, and RS-000123 can never
 * collide with KB-000123 however long either has been offline. The UUID key
 * (6.1) solves collisions for the machine; this solves them for the receipt.
 *
 * FR-1.2 gives the shape: "for example RS-000123".
 */
final class SequenceFormat
{
    /** Six digits: a million visits at one branch before the format widens. */
    private const int WIDTH = 6;

    /**
     * The counters a branch keeps. Each is independent — receipt 1 and visit 1
     * are both issued on the first day, and that is correct.
     *
     * A counter is created the first time it is asked for, so a hospital that
     * never admits anybody never has an admission counter, and adding a kind
     * here costs an existing deployment nothing.
     *
     * @var list<string>
     */
    public const array KINDS = [
        // The original six (6.3).
        'patient', 'visit', 'bill', 'receipt', 'sale', 'lab_order',
        // The ward.
        'admission',
        // Appointments and the clinic diary.
        'appointment', 'referral',
        // Insurance and corporate billing.
        'claim', 'preauth', 'payer_invoice',
        // Procurement and the store.
        'purchase_order', 'stock_transfer', 'stock_count',
        // Accounting.
        'vendor_bill', 'journal',
        // Everything that needs a reference a person reads back to you.
        'approval', 'gate_pass', 'asset',
    ];

    /**
     * @throws \DomainException on an unknown counter
     */
    public static function assertKind(string $kind): string
    {
        $kind = strtolower(trim($kind));

        if (!\in_array($kind, self::KINDS, true)) {
            throw new \DomainException(sprintf(
                'Unknown number sequence "%s". Expected one of: %s.',
                $kind,
                implode(', ', self::KINDS),
            ));
        }

        return $kind;
    }

    /**
     * Render one number.
     *
     * The branch code is upper-cased and stripped to A-Z0-9 — it reaches a
     * printed receipt and a filename, and a branch named with a slash in it
     * would otherwise produce something no one can type back into the search
     * box (FR-1.3).
     */
    public static function render(string $branchCode, string $kind, int $sequence): string
    {
        if ($sequence < 1) {
            throw new \DomainException('A sequence number starts at 1.');
        }

        $code = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $branchCode));

        if ($code === '') {
            // Never silently fall back to an empty prefix: that is exactly the
            // collision 6.3 exists to prevent, and it would only show up the
            // day a second branch opened.
            throw new \DomainException('The branch code is required to issue a number (SRS 6.3).');
        }

        return sprintf('%s-%s%0' . self::WIDTH . 'd', $code, self::tag($kind), $sequence);
    }

    /**
     * The letter between the branch code and the digits, so a number says what
     * it is. A patient keeps RS-000123 as FR-1.2 prints it; everything else is
     * tagged, because a receipt and a bill issued the same minute otherwise
     * read identically on paper.
     *
     * The six original tags are single letters and MUST NOT CHANGE — they are
     * printed on every receipt the hospital has ever issued, and a number that
     * cannot be typed back into the search box is a number that cannot be
     * found. Everything added since takes two letters, which keeps the old
     * ones free and says plainly what the new document is.
     */
    private static function tag(string $kind): string
    {
        return match (self::assertKind($kind)) {
            'patient'        => '',
            'visit'          => 'V',
            'bill'           => 'B',
            'receipt'        => 'R',
            'sale'           => 'S',
            'lab_order'      => 'L',
            'admission'      => 'AD',
            'appointment'    => 'AP',
            'referral'       => 'RF',
            'claim'          => 'CL',
            'preauth'        => 'PA',
            'payer_invoice'  => 'PI',
            'purchase_order' => 'PO',
            'stock_transfer' => 'TR',
            'stock_count'    => 'SC',
            'vendor_bill'    => 'VB',
            'journal'        => 'JE',
            'approval'       => 'AR',
            'gate_pass'      => 'GP',
            'asset'          => 'AS',
        };
    }
}
