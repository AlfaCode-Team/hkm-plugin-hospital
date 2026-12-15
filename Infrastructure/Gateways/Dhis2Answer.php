<?php

declare(strict_types=1);

namespace Plugins\Hospital\Infrastructure\Gateways;

use Plugins\Hospital\Domain\ValueObjects\Dhis2Outcome;

/**
 * What came back from one send to DHIS2, already read into words.
 *
 * `summary` is short, for the rejection reason; `body` is the raw answer,
 * truncated, kept on the return as the evidence. Neither ever contains the
 * credential: the gateway does not echo a request, only an answer.
 */
final readonly class Dhis2Answer
{
    public const int SUMMARY_LIMIT = 500;
    public const int BODY_LIMIT    = 4000;

    public function __construct(
        public Dhis2Outcome $outcome,
        public string $summary,
        public string $body,
        public int $httpStatus,
    ) {
    }
}
