<?php

declare(strict_types=1);

namespace Plugins\Hospital\Infrastructure\Persistence;

use Plugins\Hospital\Application\Context\WriteStamp;

/** Packages, what a patient bought, and what they have used of it. */
final class PackageRepository extends HospitalRepository
{
    protected function table(): string
    {
        return 'hms_patient_packages';
    }

    // ── The catalogue of packages ────────────────────────────────────────────

    /** @return list<array<string, mixed>> */
    public function packages(?string $branchId, bool $activeOnly = false): array
    {
        return $this->guard('read the packages', function () use ($branchId, $activeOnly): array {
            [$where, $params] = $this->liveIn($branchId);

            if ($activeOnly) {
                $where .= ' AND is_active = :active';
                $params['active'] = 1;
            }

            return self::normaliseAll(
                $this->db->query('SELECT * FROM hms_packages WHERE ' . $where . ' ORDER BY name ASC', $params),
                ['is_active'],
                ['price', 'validity_days'],
            );
        });
    }

    /** @return array<string, mixed>|null */
    public function package(string $id, ?string $branchId): ?array
    {
        return $this->guard('read a package', function () use ($id, $branchId): ?array {
            [$where, $params] = $this->liveIn($branchId);

            $row = $this->db->queryOne('SELECT * FROM hms_packages WHERE ' . $where . ' AND id = :id',
                $params + ['id' => $id]);

            return $row === null ? null : self::normalise($row, ['is_active'], ['price', 'validity_days']);
        });
    }

    /** @param array<string, mixed> $columns */
    public function insertPackage(array $columns, WriteStamp $stamp): void
    {
        $this->guard('create a package', fn() => $this->insertRow($columns, $stamp, 'hms_packages'));
    }

    /** @param array<string, mixed> $columns */
    public function updatePackage(string $id, array $columns, WriteStamp $stamp): void
    {
        $this->guard('update a package', fn() => $this->updateRow($id, $columns, $stamp, 'hms_packages'));
    }

    /** @param array<string, mixed> $columns */
    public function insertPackageItem(array $columns, WriteStamp $stamp): void
    {
        $columns = $this->withLineNo($columns, 'hms_package_items', 'package_id');

        $this->guard('add an item to a package', fn() => $this->insertRow($columns, $stamp, 'hms_package_items'));
    }

    public function voidPackageItems(string $packageId, string $reason, WriteStamp $stamp): int
    {
        return $this->guard('replace a package\'s items', fn(): int => $this->voidWhere(
            'package_id = :pkg', ['pkg' => $packageId], $reason, $stamp, 'hms_package_items',
        ));
    }

    /** @return list<array<string, mixed>> */
    public function packageItems(string $packageId): array
    {
        return $this->guard('read a package\'s items', fn(): array => self::normaliseAll(
            $this->db->query(
                'SELECT * FROM hms_package_items WHERE package_id = :pkg AND is_voided = :live'
                . ' ORDER BY line_no ASC, created_at ASC, id ASC',
                ['pkg' => $packageId, 'live' => 0],
            ),
            [],
            ['quantity'],
        ));
    }

    // ── What a patient holds ─────────────────────────────────────────────────

    /** @param array<string, mixed> $columns */
    public function insertPatientPackage(array $columns, WriteStamp $stamp): void
    {
        $this->guard('sell a package', fn() => $this->insertRow($columns, $stamp));
    }

    /** @param array<string, mixed> $columns */
    public function updatePatientPackage(string $id, array $columns, WriteStamp $stamp): void
    {
        $this->guard('update a patient package', fn() => $this->updateRow($id, $columns, $stamp));
    }

    /** @return array<string, mixed>|null */
    public function patientPackage(string $id, ?string $branchId): ?array
    {
        return $this->guard('read a patient package', function () use ($id, $branchId): ?array {
            [$where, $params] = $this->liveIn($branchId, 'pp');

            $row = $this->db->queryOne(
                'SELECT pp.*, p.full_name AS patient_name, p.patient_no'
                . ' FROM hms_patient_packages pp INNER JOIN hms_patients p ON p.id = pp.patient_id'
                . ' WHERE ' . $where . ' AND pp.id = :id',
                $params + ['id' => $id],
            );

            return $row === null ? null : self::normalise($row, [], ['price']);
        });
    }

    /**
     * The packages a patient can draw on — live ones only.
     *
     * @return list<array<string, mixed>>
     */
    public function activeFor(string $patientId, ?string $branchId): array
    {
        return $this->guard('read a patient\'s packages', function () use ($patientId, $branchId): array {
            [$where, $params] = $this->liveIn($branchId, 'pp');

            return self::normaliseAll(
                $this->db->query(
                    'SELECT pp.* FROM hms_patient_packages pp WHERE ' . $where
                    . ' AND pp.patient_id = :patient AND pp.status = :active'
                    . ' ORDER BY pp.purchased_at ASC, pp.rev ASC, pp.id ASC',
                    $params + ['patient' => $patientId, 'active' => 'active'],
                ),
                [],
                ['price'],
            );
        });
    }

    /** @return array{data: list<array<string, mixed>>, total: int} */
    public function patientPackages(?string $branchId, array $filters, int $limit, int $offset): array
    {
        return $this->guard('read the patient packages', function () use ($branchId, $filters, $limit, $offset): array {
            [$where, $params] = $this->liveIn($branchId, 'pp');

            foreach (['patient_id' => 'patient_id', 'status' => 'status', 'package_id' => 'package_id'] as $key => $column) {
                if (($filters[$key] ?? null) !== null && $filters[$key] !== '') {
                    $where .= sprintf(' AND pp.%s = :%s', $column, $key);
                    $params[$key] = (string) $filters[$key];
                }
            }

            $total = $this->db->queryOne('SELECT COUNT(*) AS n FROM hms_patient_packages pp WHERE ' . $where, $params);

            $rows = $this->db->query(
                'SELECT pp.*, p.full_name AS patient_name, p.patient_no'
                . ' FROM hms_patient_packages pp INNER JOIN hms_patients p ON p.id = pp.patient_id'
                . ' WHERE ' . $where . ' ORDER BY pp.purchased_at DESC, pp.rev DESC, pp.id DESC' . $this->dialect()->page($limit, $offset),
                $params,
            );

            return ['data' => self::normaliseAll($rows, [], ['price']), 'total' => (int) ($total['n'] ?? 0)];
        });
    }

    // ── Usage ────────────────────────────────────────────────────────────────

    /** @param array<string, mixed> $columns */
    public function insertUsage(array $columns, WriteStamp $stamp): void
    {
        $this->guard('record package usage', fn() => $this->insertRow($columns, $stamp, 'hms_patient_package_usage'));
    }

    /** @return list<array<string, mixed>> */
    public function usageOf(string $patientPackageId): array
    {
        return $this->guard('read package usage', fn(): array => self::normaliseAll(
            $this->db->query(
                'SELECT * FROM hms_patient_package_usage WHERE patient_package_id = :pp AND is_voided = :live'
                . ' ORDER BY used_at ASC, rev ASC, id ASC',
                ['pp' => $patientPackageId, 'live' => 0],
            ),
            [],
            ['quantity'],
        ));
    }

    /**
     * Usage for several packages at once, keyed by package.
     *
     * One query when a desk checks everything a patient holds, rather than one
     * per package while somebody waits.
     *
     * @param  list<string> $ids
     * @return array<string, list<array<string, mixed>>>
     */
    public function usageForMany(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return $this->guard('read package usage', function () use ($ids): array {
            [$names, $params] = self::inClause('pp', array_values(array_unique($ids)));

            $rows = $this->db->query(
                'SELECT * FROM hms_patient_package_usage WHERE patient_package_id IN (' . $names . ')'
                . ' AND is_voided = :live ORDER BY used_at ASC, rev ASC, id ASC',
                $params + ['live' => 0],
            );

            $byPackage = array_fill_keys($ids, []);

            foreach (self::normaliseAll($rows, [], ['quantity']) as $row) {
                $byPackage[(string) $row['patient_package_id']][] = $row;
            }

            return $byPackage;
        });
    }
}
