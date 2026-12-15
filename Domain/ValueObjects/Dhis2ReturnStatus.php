<?php

declare(strict_types=1);

namespace Plugins\Hospital\Domain\ValueObjects;

/**
 * Where a return stands. The transitions are the whole rule, and they are here
 * rather than in the service so they can be read and tested on their own.
 *
 *   draft      --ready-->      ready
 *   ready      --amend-->      draft      (a changed figure needs checking again)
 *   ready      --submit-->     submitted
 *   submitted  --response-->   accepted | rejected
 *   rejected   --reopen-->     draft
 *
 * A submitted, accepted or rejected return is NEVER edited and never voided. A
 * rejected one is reopened into a draft and sent again; the rejection stays on
 * the record. Nothing in this enum deletes anything.
 */
enum Dhis2ReturnStatus: string
{
    case Draft     = 'draft';
    case Ready     = 'ready';
    case Submitted = 'submitted';
    case Accepted  = 'accepted';
    case Rejected  = 'rejected';

    public function label(): string
    {
        return match ($this) {
            self::Draft     => 'Draft',
            self::Ready     => 'Ready to send',
            self::Submitted => 'Sent, awaiting DHIS2',
            self::Accepted  => 'Accepted',
            self::Rejected  => 'Rejected',
        };
    }

    /** Figures and overrides may still be changed. */
    public function isEditable(): bool
    {
        return $this === self::Draft || $this === self::Ready;
    }

    /** Only a return nobody has sent may be voided. */
    public function isVoidable(): bool
    {
        return $this->isEditable();
    }

    /**
     * Counts against "one return per period". A rejected return does not: the
     * facility may generate a fresh one, although reopening is usually better.
     */
    public function isLive(): bool
    {
        return $this !== self::Rejected;
    }

    public function canBecome(self $to): bool
    {
        return match ($this) {
            self::Draft     => $to === self::Ready,
            self::Ready     => $to === self::Draft || $to === self::Submitted,
            self::Submitted => $to === self::Accepted || $to === self::Rejected,
            self::Rejected  => $to === self::Draft,
            self::Accepted  => false,
        };
    }

    /** @throws \DomainException  in words a records officer can act on */
    public function assertCanBecome(self $to): void
    {
        if (!$this->canBecome($to)) {
            throw new \DomainException(sprintf(
                'A return that is %s cannot become %s.',
                strtolower($this->label()),
                strtolower($to->label()),
            ));
        }
    }
}
