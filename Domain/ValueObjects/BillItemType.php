<?php

declare(strict_types=1);

namespace Plugins\Hospital\Domain\ValueObjects;

/**
 * The four things a bill can charge for (FR-9.1), which are also the four
 * categories the daily sales summary splits cash by (8.2).
 *
 * The two lists being the same list is not a coincidence and must stay true: a
 * fifth chargeable kind added here without a column in that report is revenue
 * that silently stops being counted anywhere.
 */
enum BillItemType: string
{
    case Service   = 'service';     // consultation, registration, admission (FR-6.4)
    case LabTest   = 'lab_test';
    case Procedure = 'procedure';
    case Medicine  = 'medicine';

    public static function parse(string $value): self
    {
        return self::tryFrom(strtolower(trim($value)))
            ?? throw new \DomainException(sprintf(
                'Unknown bill item type "%s". Expected one of: %s.',
                $value,
                implode(', ', array_column(self::cases(), 'value')),
            ));
    }

    /**
     * Must this charge be settled IN FULL before the work is handed over?
     *
     * ── WHY THE FOUR TYPES SPLIT TWO AND TWO ───────────────────────────────
     * "The consultation fee (paid before the doctor) and lab tests (paid before
     * the laboratory is notified) must still be paid in full. Treatment and
     * medicine should accept part payment. The balance should be recorded
     * against the patient as a debt, to collect later."
     *
     * The split is not arbitrary and it is not about the amounts. A
     * consultation and a lab test are bought BEFORE they are delivered: the
     * doctor's time and the reagent are spent the moment the work starts, and a
     * hospital that releases them on a part payment has already given away the
     * thing it was holding. Treatment and medicine are delivered to a patient
     * who is in front of you and whose debt can be collected — and refusing
     * them over an unpaid balance means sending a diagnosed patient home
     * untreated, which is what the reported fault did on a 619,500 bill with
     * 350,000 handed over.
     *
     * `Service` covers the consultation, registration and admission fees
     * (FR-6.4). The consultation has its own door gate on the visit as well —
     * {@see \Plugins\Hospital\Domain\Entities\Visit::feeOutstanding()} — and
     * the two agree rather than duplicate: that one holds the DOCTOR, this one
     * holds the laboratory and the pharmacy.
     */
    public function mustBePaidInFull(): bool
    {
        return match ($this) {
            self::Service, self::LabTest => true,
            self::Procedure, self::Medicine => false,
        };
    }

    /**
     * The types that must be settled in full, as the strings a query binds.
     *
     * @return list<string>
     */
    public static function paidInFullValues(): array
    {
        return array_values(array_map(
            static fn (self $case): string => $case->value,
            array_filter(self::cases(), static fn (self $case): bool => $case->mustBePaidInFull()),
        ));
    }

    public function label(): string
    {
        return match ($this) {
            self::Service   => 'Consultation and fees',
            self::LabTest   => 'Laboratory',
            self::Procedure => 'Procedures',
            self::Medicine  => 'Medicine',
        };
    }
}
