<?php

declare(strict_types=1);

namespace Plugins\Hospital\Infrastructure\Persistence;

use Plugins\Hospital\Application\Context\WriteStamp;

/**
 * The data sets a facility reports on, and the data elements mapped into them.
 *
 * Both are SHARED setup data: maintained by the owner, and deactivated rather
 * than deleted, because a return generated from one last year still names it.
 */
final class Dhis2Repository extends HospitalRepository
{
    protected function table(): string
    {
        return 'hms_dhis2_datasets';
    }

    /** @param array<string, mixed> $columns */
    public function insertDataset(array $columns, WriteStamp $stamp): void
    {
        $this->guard('save a data set', fn() => $this->insertRow($columns, $stamp));
    }

    /** @param array<string, mixed> $columns */
    public function updateDataset(string $id, array $columns, WriteStamp $stamp): void
    {
        $this->guard('update a data set', fn() => $this->updateRow($id, $columns, $stamp));
    }

    /** @return array<string, mixed>|null */
    public function findDataset(string $id, ?string $branchId): ?array
    {
        return $this->guard('read a data set', function () use ($id, $branchId): ?array {
            [$where, $params] = $this->liveIn($branchId, 'd');

            $row = $this->db->queryOne(
                'SELECT d.* FROM hms_dhis2_datasets d WHERE ' . $where . ' AND d.id = :id',
                $params + ['id' => $id],
            );

            return $row === null ? null : self::normalise($row, ['is_active']);
        });
    }

    /** @return array<string, mixed>|null */
    public function findDatasetByCode(string $code, ?string $branchId): ?array
    {
        return $this->guard('look up a data set code', function () use ($code, $branchId): ?array {
            [$where, $params] = $this->liveIn($branchId, 'd');

            $row = $this->db->queryOne(
                'SELECT d.* FROM hms_dhis2_datasets d WHERE ' . $where . ' AND d.code = :code',
                $params + ['code' => $code],
            );

            return $row === null ? null : self::normalise($row, ['is_active']);
        });
    }

    /** @return array{data: list<array<string, mixed>>, total: int} */
    public function datasets(?string $branchId, array $filters, int $limit, int $offset): array
    {
        return $this->guard('read the data sets', function () use ($branchId, $filters, $limit, $offset): array {
            [$where, $params] = $this->liveIn($branchId, 'd');

            if (($filters['active_only'] ?? false) === true) {
                $where .= ' AND d.is_active = :active';
                $params['active'] = 1;
            }

            if (($filters['period_type'] ?? null) !== null && $filters['period_type'] !== '') {
                $where .= ' AND d.period_type = :period_type';
                $params['period_type'] = (string) $filters['period_type'];
            }

            if (($filters['q'] ?? null) !== null && trim((string) $filters['q']) !== '') {
                $dialect = $this->dialect();
                $where  .= ' AND (' . $dialect->like('d.name', ':q') . ' OR ' . $dialect->like('d.code', ':q2') . ')';
                $value   = $dialect->likeValue((string) $filters['q']);
                $params += ['q' => $value, 'q2' => $value];
            }

            $count = $this->db->queryOne(
                'SELECT COUNT(*) AS n FROM hms_dhis2_datasets d WHERE ' . $where,
                $params,
            );

            $rows = $this->db->query(
                'SELECT d.* FROM hms_dhis2_datasets d WHERE ' . $where
                . ' ORDER BY d.code ASC' . $this->dialect()->page($limit, $offset),
                $params,
            );

            return [
                'data'  => self::normaliseAll($rows, ['is_active']),
                'total' => (int) ($count['n'] ?? 0),
            ];
        });
    }

    /** @param array<string, mixed> $columns */
    public function insertElement(array $columns, WriteStamp $stamp): void
    {
        $this->guard('map a data element', fn() => $this->insertRow($columns, $stamp, 'hms_dhis2_elements'));
    }

    /** @param array<string, mixed> $columns */
    public function updateElement(string $id, array $columns, WriteStamp $stamp): void
    {
        $this->guard('update a data element', fn() => $this->updateRow($id, $columns, $stamp, 'hms_dhis2_elements'));
    }

    /** @return array<string, mixed>|null */
    public function findElement(string $id, ?string $branchId): ?array
    {
        return $this->guard('read a data element', function () use ($id, $branchId): ?array {
            [$where, $params] = $this->liveIn($branchId, 'e');

            $row = $this->db->queryOne(
                'SELECT e.* FROM hms_dhis2_elements e WHERE ' . $where . ' AND e.id = :id',
                $params + ['id' => $id],
            );

            return $row === null ? null : self::normalise($row, ['is_active']);
        });
    }

    /**
     * The data elements of one data set, in the order the form lists them.
     *
     * @return list<array<string, mixed>>
     */
    public function elementsOf(string $datasetId, ?string $branchId, bool $activeOnly): array
    {
        return $this->guard('read the data elements', function () use ($datasetId, $branchId, $activeOnly): array {
            [$where, $params] = $this->liveIn($branchId, 'e');

            if ($activeOnly) {
                $where .= ' AND e.is_active = :active';
                $params['active'] = 1;
            }

            $rows = $this->db->query(
                'SELECT e.* FROM hms_dhis2_elements e WHERE ' . $where . ' AND e.dataset_id = :dataset'
                . ' ORDER BY e.label ASC',
                $params + ['dataset' => $datasetId],
            );

            return self::normaliseAll($rows, ['is_active']);
        });
    }

    /**
     * The mapping already holding one DHIS2 cell in this data set, if any.
     * `$exceptId` lets an update find itself and not count as a duplicate.
     *
     * @return array<string, mixed>|null
     */
    public function elementByCell(string $datasetId, string $elementUid, ?string $optionComboUid, ?string $branchId, ?string $exceptId): ?array
    {
        return $this->guard('look up a data element mapping', function () use ($datasetId, $elementUid, $optionComboUid, $branchId, $exceptId): ?array {
            [$where, $params] = $this->liveIn($branchId, 'e');

            $cell = $optionComboUid === null
                ? 'e.category_option_combo_uid IS NULL'
                : 'e.category_option_combo_uid = :coc';

            if ($optionComboUid !== null) {
                $params['coc'] = $optionComboUid;
            }

            $row = $this->db->queryOne(
                'SELECT e.* FROM hms_dhis2_elements e WHERE ' . $where
                . ' AND e.dataset_id = :dataset AND e.dhis2_element_uid = :uid AND ' . $cell
                . ($exceptId === null ? '' : ' AND e.id <> :except'),
                $params + ['dataset' => $datasetId, 'uid' => $elementUid]
                    + ($exceptId === null ? [] : ['except' => $exceptId]),
            );

            return $row === null ? null : self::normalise($row, ['is_active']);
        });
    }
}
