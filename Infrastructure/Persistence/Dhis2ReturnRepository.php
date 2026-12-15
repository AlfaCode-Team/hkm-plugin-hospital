<?php

declare(strict_types=1);

namespace Plugins\Hospital\Infrastructure\Persistence;

use Plugins\Hospital\Application\Context\WriteStamp;
use Plugins\Hospital\Domain\ValueObjects\Dhis2ReturnStatus;

/**
 * Returns to DHIS2 and the figures on them.
 *
 * Transactional: one branch writes its own returns and they travel up to the
 * owner. A return is voided while it is still a draft and never deleted, so a
 * rejected or accepted return is always there to explain itself.
 */
final class Dhis2ReturnRepository extends HospitalRepository
{
    protected function table(): string
    {
        return 'hms_dhis2_reports';
    }

    /** @param array<string, mixed> $columns */
    public function insertReturn(array $columns, WriteStamp $stamp): void
    {
        $this->guard('generate a return', fn() => $this->insertRow($columns, $stamp));
    }

    /** @param array<string, mixed> $columns */
    public function updateReturn(string $id, array $columns, WriteStamp $stamp): void
    {
        $this->guard('update a return', fn() => $this->updateRow($id, $columns, $stamp));
    }

    public function voidReturn(string $id, string $reason, WriteStamp $stamp): int
    {
        return $this->guard('void a return', fn(): int => $this->voidRow($id, $reason, $stamp));
    }

    /** @param array<string, mixed> $columns */
    public function insertValue(array $columns, WriteStamp $stamp): void
    {
        $this->guard('record a return figure', fn() => $this->insertRow($columns, $stamp, 'hms_dhis2_report_values'));
    }

    /** @param array<string, mixed> $columns */
    public function updateValue(string $id, array $columns, WriteStamp $stamp): void
    {
        $this->guard('update a return figure', fn() => $this->updateRow($id, $columns, $stamp, 'hms_dhis2_report_values'));
    }

    public function voidValue(string $id, string $reason, WriteStamp $stamp): int
    {
        return $this->guard('void a return figure', fn(): int => $this->voidRow($id, $reason, $stamp, 'hms_dhis2_report_values'));
    }

    /** @return array<string, mixed>|null */
    public function find(string $id, ?string $branchId): ?array
    {
        return $this->guard('read a return', function () use ($id, $branchId): ?array {
            [$where, $params] = $this->liveIn($branchId, 'r');

            $row = $this->db->queryOne(
                'SELECT r.* FROM hms_dhis2_reports r WHERE ' . $where . ' AND r.id = :id',
                $params + ['id' => $id],
            );

            return $row === null ? null : self::normalise($row);
        });
    }

    /**
     * A return for this data set and period that is still in play, if there is
     * one. Two live returns for one period would be two numbers for one count.
     *
     * @return array<string, mixed>|null
     */
    public function liveFor(string $datasetId, string $period, ?string $branchId): ?array
    {
        return $this->guard('look for a return for the period', function () use ($datasetId, $period, $branchId): ?array {
            [$where, $params] = $this->liveIn($branchId, 'r');

            $row = $this->db->queryOne(
                'SELECT r.* FROM hms_dhis2_reports r WHERE ' . $where
                . ' AND r.dataset_id = :dataset AND r.period = :period'
                . ' AND r.status IN (:s1, :s2, :s3, :s4) ORDER BY r.generated_at DESC, r.rev DESC, r.id DESC',
                $params + [
                    'dataset' => $datasetId,
                    'period'  => $period,
                    's1' => Dhis2ReturnStatus::Draft->value,
                    's2' => Dhis2ReturnStatus::Ready->value,
                    's3' => Dhis2ReturnStatus::Submitted->value,
                    's4' => Dhis2ReturnStatus::Accepted->value,
                ],
            );

            return $row === null ? null : self::normalise($row);
        });
    }

    /** @return array{data: list<array<string, mixed>>, total: int} */
    public function search(?string $branchId, array $filters, int $limit, int $offset): array
    {
        return $this->guard('read the returns', function () use ($branchId, $filters, $limit, $offset): array {
            [$where, $params] = $this->liveIn($branchId, 'r');

            foreach (['dataset_id' => 'dataset_id', 'period' => 'period', 'status' => 'status'] as $key => $column) {
                if (($filters[$key] ?? null) !== null && $filters[$key] !== '') {
                    $where .= sprintf(' AND r.%s = :%s', $column, $key);
                    $params[$key] = (string) $filters[$key];
                }
            }

            $count = $this->db->queryOne(
                'SELECT COUNT(*) AS n FROM hms_dhis2_reports r WHERE ' . $where,
                $params,
            );

            $rows = $this->db->query(
                'SELECT r.* FROM hms_dhis2_reports r WHERE ' . $where
                . ' ORDER BY r.period DESC, r.generated_at DESC, r.rev DESC, r.id DESC' . $this->dialect()->page($limit, $offset),
                $params,
            );

            return [
                'data'  => self::normaliseAll($rows),
                'total' => (int) ($count['n'] ?? 0),
            ];
        });
    }

    /** @return array<string, mixed>|null */
    public function findValue(string $valueId, string $reportId, ?string $branchId): ?array
    {
        return $this->guard('read a return figure', function () use ($valueId, $reportId, $branchId): ?array {
            [$where, $params] = $this->liveIn($branchId, 'v');

            $row = $this->db->queryOne(
                'SELECT v.* FROM hms_dhis2_report_values v WHERE ' . $where
                . ' AND v.id = :id AND v.report_id = :report',
                $params + ['id' => $valueId, 'report' => $reportId],
            );

            return $row === null ? null : self::normalise($row, [], ['computed_value', 'override_value']);
        });
    }

    /**
     * The live figures on a return, in the order the form lists them.
     *
     * @return list<array<string, mixed>>
     */
    public function valuesOf(string $reportId, ?string $branchId): array
    {
        return $this->guard('read the return figures', function () use ($reportId, $branchId): array {
            [$where, $params] = $this->liveIn($branchId, 'v');

            $rows = $this->db->query(
                'SELECT v.* FROM hms_dhis2_report_values v WHERE ' . $where . ' AND v.report_id = :report'
                . ' ORDER BY v.element_label ASC',
                $params + ['report' => $reportId],
            );

            return self::normaliseAll($rows, [], ['computed_value', 'override_value']);
        });
    }
}
