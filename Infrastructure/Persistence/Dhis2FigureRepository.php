<?php

declare(strict_types=1);

namespace Plugins\Hospital\Infrastructure\Persistence;

/**
 * The one count a DHIS2 return needs that no department publishes: outpatient
 * attendances, with the patient's age on the day they attended.
 *
 * READ ONLY, and over the VISIT and PATIENT tables, which are the visits
 * department's own tables. It is here, not in VisitService, because the figure
 * is a reporting definition ("walk-ins and OPD visits, not cancelled") that
 * belongs to the return, and no other screen reads it.
 */
final class Dhis2FigureRepository extends HospitalRepository
{
    protected function table(): string
    {
        return 'hms_visits';
    }

    /**
     * Outpatient attendances in [from, to): walk-ins and OPD visits that were
     * not cancelled. Returns the visit time and the patient's age data; the
     * age band is worked out in the domain, not in SQL.
     *
     * @return list<array{created_at: string, dob: ?string, age_years: ?int}>
     */
    public function outpatientAttendances(?string $branchId, string $from, string $toExclusive): array
    {
        return $this->guard('count outpatient attendances', function () use ($branchId, $from, $toExclusive): array {
            [$where, $params]  = $this->liveIn($branchId, 'v');
            [$types, $typeIn]  = self::inClause('t', ['walk_in', 'opd']);

            $rows = $this->db->query(
                'SELECT v.created_at, p.dob, p.age_years FROM hms_visits v'
                . ' INNER JOIN hms_patients p ON p.id = v.patient_id'
                . ' WHERE ' . $where
                . ' AND p.is_voided = :pvoid'
                . ' AND v.type IN (' . $types . ') AND v.status <> :cancelled'
                . ' AND v.created_at >= :from AND v.created_at < :to',
                $params + $typeIn + [
                    'pvoid'     => 0,
                    'cancelled' => 'cancelled',
                    'from'      => $from,
                    'to'        => $toExclusive,
                ],
            );

            return array_map(static fn(array $r): array => [
                'created_at' => (string) $r['created_at'],
                'dob'        => $r['dob'] === null ? null : substr((string) $r['dob'], 0, 10),
                'age_years'  => $r['age_years'] === null ? null : (int) $r['age_years'],
            ], $rows);
        });
    }
}
