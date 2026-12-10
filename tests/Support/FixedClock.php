<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins\Hospital\Support;

use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\ClockPort;

/**
 * A clock that does not move unless told to.
 *
 * Half this module's behaviour turns on WHEN: which shift a sale belongs to
 * (3.3), whether a session has gone idle (3.4), which business date a night
 * shift carries. Testing any of it against the wall clock means either waiting
 * until 20:00 or writing a test that passes in the morning and fails in the
 * evening — which is how time-dependent behaviour stops being tested at all.
 */
final class FixedClock implements ClockPort
{
    private \DateTimeImmutable $now;

    public function __construct(string $at = '2026-11-18 10:30:00', string $zone = 'Africa/Kampala')
    {
        $this->now = new \DateTimeImmutable($at, new \DateTimeZone($zone));
    }

    public function now(): \DateTimeImmutable
    {
        return $this->now;
    }

    public function timestamp(): int
    {
        return $this->now->getTimestamp();
    }

    /** Move the clock — "+3 hours", "+1 day". */
    public function travel(string $modifier): self
    {
        $this->now = $this->now->modify($modifier);

        return $this;
    }

    public function setTo(string $at): self
    {
        $this->now = new \DateTimeImmutable($at, $this->now->getTimezone());

        return $this;
    }
}
