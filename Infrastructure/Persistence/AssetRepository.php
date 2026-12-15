<?php

declare(strict_types=1);

namespace Plugins\Hospital\Infrastructure\Persistence;

use Plugins\Hospital\Application\Context\WriteStamp;

/**
 * The generator, the autoclave, the ultrasound.
 *
 * `next_service_on` is denormalised onto the asset, which is the one place in
 * this module that caches a derived value. The justification is narrow and
 * worth stating: it changes only when a service is recorded — once or twice a
 * year per asset — and the question it answers ("what is due") is a list read
 * every morning. Recomputing it from the service history would be an
 * aggregate per asset on every reading of that list.
 */
final class AssetRepository extends HospitalRepository
{
    protected function table(): string
    {
        return 'hms_assets';
    }

    /** @param array<string, mixed> $columns */
    public function insert(array $columns, WriteStamp $stamp): void
    {
        $this->guard('register an asset', fn() => $this->insertRow($columns, $stamp));
    }

    /** @param array<string, mixed> $columns */
    public function update(string $id, array $columns, WriteStamp $stamp): void
    {
        $this->guard('update an asset', fn() => $this->updateRow($id, $columns, $stamp));
    }

    /** @return array<string, mixed>|null */
    public function find(string $id, ?string $branchId): ?array
    {
        return $this->guard('read an asset', function () use ($id, $branchId): ?array {
            [$where, $params] = $this->liveIn($branchId, 'a');

            $row = $this->db->queryOne(
                'SELECT a.*, v.name AS vendor_name, u.full_name AS assigned_to_name'
                . ' FROM hms_assets a'
                . ' LEFT JOIN hms_vendors v ON v.id = a.vendor_id'
                . ' LEFT JOIN hms_users u ON u.id = a.assigned_to'
                . ' WHERE ' . $where . ' AND a.id = :id',
                $params + ['id' => $id],
            );

            return $row === null ? null : self::normalise($row, [],
                ['purchase_cost', 'service_interval_days']);
        });
    }

    /** @return array{data: list<array<string, mixed>>, total: int, value: int} */
    public function search(?string $branchId, array $filters, int $limit, int $offset): array
    {
        return $this->guard('read the asset register', function () use ($branchId, $filters, $limit, $offset): array {
            [$where, $params] = $this->liveIn($branchId, 'a');

            foreach (['status' => 'status', 'category' => 'category', 'assigned_to' => 'assigned_to'] as $key => $column) {
                if (($filters[$key] ?? null) !== null && $filters[$key] !== '') {
                    $where .= sprintf(' AND a.%s = :%s', $column, $key);
                    $params[$key] = (string) $filters[$key];
                }
            }

            // "What is due for service" — the list somebody reads every
            // morning, and the reason the column is denormalised.
            if (($filters['due_by'] ?? null) !== null && $filters['due_by'] !== '') {
                $where .= ' AND a.next_service_on IS NOT NULL AND a.next_service_on <= :due_by';
                $params['due_by'] = (string) $filters['due_by'];
            }

            if (($filters['q'] ?? null) !== null && trim((string) $filters['q']) !== '') {
                $dialect = $this->dialect();
                $where  .= ' AND (' . $dialect->like('a.name', ':q')
                    . ' OR ' . $dialect->like('a.asset_no', ':q2')
                    . ' OR ' . $dialect->like('a.serial_no', ':q3') . ')';
                $value = $dialect->likeValue((string) $filters['q']);
                $params += ['q' => $value, 'q2' => $value, 'q3' => $value];
            }

            $totals = $this->db->queryOne(
                'SELECT COUNT(*) AS n, COALESCE(SUM(a.purchase_cost), 0) AS value'
                . ' FROM hms_assets a WHERE ' . $where,
                $params,
            );

            $rows = $this->db->query(
                'SELECT a.*, v.name AS vendor_name, u.full_name AS assigned_to_name'
                . ' FROM hms_assets a'
                . ' LEFT JOIN hms_vendors v ON v.id = a.vendor_id'
                . ' LEFT JOIN hms_users u ON u.id = a.assigned_to'
                . ' WHERE ' . $where . ' ORDER BY a.name ASC' . $this->dialect()->page($limit, $offset),
                $params,
            );

            return [
                'data'  => self::normaliseAll($rows, [], ['purchase_cost', 'service_interval_days']),
                'total' => (int) ($totals['n'] ?? 0),
                'value' => (int) ($totals['value'] ?? 0),
            ];
        });
    }

    /** @param array<string, mixed> $columns */
    public function insertService(array $columns, WriteStamp $stamp): void
    {
        $this->guard('record a service', fn() => $this->insertRow($columns, $stamp, 'hms_asset_services'));
    }

    /** @return list<array<string, mixed>> */
    public function servicesOf(string $assetId, int $limit, int $offset): array
    {
        return $this->guard('read the service history', fn(): array => self::normaliseAll(
            $this->db->query(
                'SELECT s.*, u.full_name AS performed_by_name FROM hms_asset_services s'
                . ' LEFT JOIN hms_users u ON u.id = s.performed_by'
                . ' WHERE s.asset_id = :a AND s.is_voided = :live'
                . ' ORDER BY s.performed_on DESC, s.rev DESC, s.id DESC' . $this->dialect()->page($limit, $offset),
                ['a' => $assetId, 'live' => 0],
            ),
            [],
            ['cost'],
        ));
    }
}
