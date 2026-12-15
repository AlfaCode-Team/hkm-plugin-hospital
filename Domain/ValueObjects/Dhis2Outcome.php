<?php

declare(strict_types=1);

namespace Plugins\Hospital\Domain\ValueObjects;

/**
 * What DHIS2 answered when a return was sent.
 *
 * `unknown` is its own outcome and not a failure: a timeout or a server error
 * may have stored the data anyway. Such a return stays "sent" until a person
 * checks DHIS2 and records what it shows, rather than being sent a second time
 * and counted twice.
 */
enum Dhis2Outcome: string
{
    case Accepted = 'accepted';
    case Rejected = 'rejected';
    case Unknown  = 'unknown';
}
