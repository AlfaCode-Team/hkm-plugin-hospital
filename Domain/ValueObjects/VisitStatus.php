<?php

declare(strict_types=1);

namespace Plugins\Hospital\Domain\ValueObjects;

/**
 * SRS 4.2, exactly.
 *
 * The queue a department sees IS a status: the triage queue is every live visit
 * sitting on `waiting_triage`. There is no second "queue" table to drift out of
 * step with the visit it describes.
 */
enum VisitStatus: string
{
    case Registered     = 'registered';
    case WaitingTriage  = 'waiting_triage';
    case WaitingDoctor  = 'waiting_doctor';
    case InConsultation = 'in_consultation';
    case WaitingLab     = 'waiting_lab';
    case LabDone        = 'lab_done';
    case WaitingPayment = 'waiting_payment';
    case WaitingPharmacy = 'waiting_pharmacy';
    case Closed         = 'closed';
    case Cancelled      = 'cancelled';

    public static function parse(string $value): self
    {
        return self::tryFrom(strtolower(trim($value)))
            ?? throw new \DomainException(sprintf(
                'Unknown visit status "%s". Expected one of: %s.',
                $value,
                implode(', ', array_column(self::cases(), 'value')),
            ));
    }

    /** A visit that is finished. Nothing may be ordered or charged on it. */
    public function isFinal(): bool
    {
        return $this === self::Closed || $this === self::Cancelled;
    }

    /** The queue name a department asks for, where this status is one. */
    public static function forQueue(string $queue): self
    {
        return match (strtolower(trim($queue))) {
            'triage'   => self::WaitingTriage,
            'doctor'   => self::WaitingDoctor,
            'lab'      => self::WaitingLab,
            'payment'  => self::WaitingPayment,
            'pharmacy' => self::WaitingPharmacy,
            default    => throw new \DomainException(
                'Unknown queue. Expected one of: triage, doctor, lab, payment, pharmacy.',
            ),
        };
    }

    public function label(): string
    {
        return ucfirst(str_replace('_', ' ', $this->value));
    }
}
