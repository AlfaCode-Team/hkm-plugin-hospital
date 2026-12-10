<?php

declare(strict_types=1);

namespace Plugins\Hospital\API\Contracts;

use Plugins\Hospital\Application\Context\HospitalContext;

/**
 * SRS 8.2 and 8.3 — the nine reports and the six dashboards.
 *
 * Read only. 9.4 asks that "every report in 8.2 gives totals that match a
 * manual count on test data", which is a promise only an aggregate over
 * unmodified rows can keep.
 */
interface ReportServiceContract
{
    /** @return list<string> the report names this service answers to */
    public function available(): array;

    /**
     * One report.
     *
     * @param  string $name  one of {@see available()}
     * @param  array<string, mixed> $filters  from, to, shift_id, user_id, shift_type
     * @return array<string, mixed>
     */
    public function run(HospitalContext $context, string $name, array $filters): array;

    /**
     * 8.3 — the dashboard for whoever is asking, assembled from their roles.
     *
     * @param  array<string, mixed> $filters  date
     * @return array<string, mixed>
     */
    public function dashboard(HospitalContext $context, array $filters): array;
}
