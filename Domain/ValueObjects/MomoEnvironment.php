<?php

declare(strict_types=1);

namespace Plugins\Hospital\Domain\ValueObjects;

/** Which side of a provider's API a configuration points at. */
enum MomoEnvironment: string
{
    case Sandbox = 'sandbox';
    case Live    = 'live';
}
