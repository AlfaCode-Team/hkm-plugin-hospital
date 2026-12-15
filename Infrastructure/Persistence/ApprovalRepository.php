<?php

declare(strict_types=1);

namespace Plugins\Hospital\Infrastructure\Persistence;

use Plugins\Hospital\Application\Context\WriteStamp;

/**
 * Approval requests, and the temporary grants that widen somebody's matrix.
 *
 * `liveGrantsFor()` RUNS ON EVERY AUTHENTICATED REQUEST. It is one indexed
 * read of one user's rows and nothing else — no joins, no counts — because
 * every millisecond here is paid by every screen in the hospital.
 */
final class ApprovalRepository extends HospitalRepository
{
    protected function table(): string
    {
        return 'hms_approval_requests';
    }

    // ── Requests ─────────────────────────────────────────────────────────────

    /** @param array<string, mixed> $columns */
    public function insert(array $columns, WriteStamp $stamp): void
    {
        $this->guard('raise an approval request', fn() => $this->insertRow($columns, $stamp));
    }

    /** @param array<string, mixed> $columns */
    public function update(string $id, array $columns, WriteStamp $stamp): void
    {
        $this->guard('update an approval request', fn() => $this->updateRow($id, $columns, $stamp));
    }

    /** @return array<string, mixed>|null */
    public function find(string $id, ?string $branchId): ?array
    {
        return $this->guard('read an approval request', function () use ($id, $branchId): ?array {
            [$where, $params] = $this->liveIn($branchId);

            $row = $this->db->queryOne(
                'SELECT * FROM hms_approval_requests WHERE ' . $where . ' AND id = :id',
                $params + ['id' => $id],
            );

            return $row === null ? null : self::normalise($row);
        });
    }

    /**
     * An approval this person already holds for this exact thing.
     *
     * The lookup an operation makes before it refuses: "has somebody already
     * said yes to this?" Narrowed to the requester, so one clerk's approval
     * cannot be picked up by another standing at the next machine.
     *
     * @return array<string, mixed>|null
     */
    public function usableFor(
        string $action,
        ?string $entityId,
        string $requestedBy,
        ?string $branchId,
    ): ?array {
        return $this->guard('look for an approval', function () use ($action, $entityId, $requestedBy, $branchId): ?array {
            [$where, $params] = $this->liveIn($branchId);

            $where .= ' AND action = :action AND requested_by = :requester'
                . " AND status = :approved AND consumed_at IS NULL";
            $params += ['action' => $action, 'requester' => $requestedBy, 'approved' => 'approved'];

            if ($entityId === null) {
                $where .= ' AND entity_id IS NULL';
            } else {
                $where .= ' AND entity_id = :entity';
                $params['entity'] = $entityId;
            }

            $row = $this->db->queryOne(
                'SELECT * FROM hms_approval_requests WHERE ' . $where
                . ' ORDER BY decided_at DESC, rev DESC, id DESC' . $this->dialect()->page(1),
                $params,
            );

            return $row === null ? null : self::normalise($row);
        });
    }

    /** @return array{data: list<array<string, mixed>>, total: int} */
    public function search(?string $branchId, array $filters, int $limit, int $offset): array
    {
        return $this->guard('read the approvals', function () use ($branchId, $filters, $limit, $offset): array {
            [$where, $params] = $this->liveIn($branchId);

            foreach (['status' => 'status', 'action' => 'action', 'requested_by' => 'requested_by',
                      'entity_id' => 'entity_id'] as $key => $column) {
                if (($filters[$key] ?? null) !== null && $filters[$key] !== '') {
                    $where .= sprintf(' AND %s = :%s', $column, $key);
                    $params[$key] = (string) $filters[$key];
                }
            }

            if (($filters['from'] ?? null) !== null && $filters['from'] !== '') {
                $where .= ' AND requested_at >= :from';
                $params['from'] = (string) $filters['from'];
            }

            $total = $this->db->queryOne('SELECT COUNT(*) AS n FROM hms_approval_requests WHERE ' . $where, $params);

            $rows = $this->db->query(
                'SELECT * FROM hms_approval_requests WHERE ' . $where
                . ' ORDER BY requested_at DESC, rev DESC, id DESC' . $this->dialect()->page($limit, $offset),
                $params,
            );

            return ['data' => self::normaliseAll($rows), 'total' => (int) ($total['n'] ?? 0)];
        });
    }

    /**
     * Mark everything approved-but-unused and past its moment as expired.
     *
     * Done in SQL as a sweep rather than per row at read time, so an approval
     * that was never used stops appearing on the desk without anybody having
     * to open it first.
     */
    public function expireStale(?string $branchId, string $now, WriteStamp $stamp): int
    {
        return $this->guard('expire stale approvals', function () use ($branchId, $now, $stamp): int {
            [$where, $params] = $this->liveIn($branchId);

            return $this->db->execute(
                'UPDATE hms_approval_requests SET status = :expired, rev = :rev, device_id = :device_id,'
                . ' updated_at = :updated_at, updated_by = :updated_by'
                . ' WHERE ' . $where . ' AND status = :approved AND consumed_at IS NULL'
                . ' AND expires_at IS NOT NULL AND expires_at < :now',
                $params + [
                    'expired' => 'expired', 'approved' => 'approved', 'now' => $now,
                    'rev' => $stamp->rev, 'device_id' => $stamp->deviceId,
                    'updated_at' => $stamp->at, 'updated_by' => $stamp->userId,
                ],
            );
        });
    }

    // ── Temporary grants ─────────────────────────────────────────────────────

    /** @param array<string, mixed> $columns */
    public function insertGrant(array $columns, WriteStamp $stamp): void
    {
        $this->guard('grant temporary access', fn() => $this->insertRow($columns, $stamp, 'hms_access_grants'));
    }

    /** @param array<string, mixed> $columns */
    public function updateGrant(string $id, array $columns, WriteStamp $stamp): void
    {
        $this->guard('update a grant', fn() => $this->updateRow($id, $columns, $stamp, 'hms_access_grants'));
    }

    /** @return array<string, mixed>|null */
    public function grant(string $id, ?string $branchId): ?array
    {
        return $this->guard('read a grant', function () use ($id, $branchId): ?array {
            [$where, $params] = $this->liveIn($branchId);

            $row = $this->db->queryOne('SELECT * FROM hms_access_grants WHERE ' . $where . ' AND id = :id',
                $params + ['id' => $id]);

            return $row === null ? null : self::normalise($row);
        });
    }

    /**
     * One user's live grants. THE HOT PATH — see the class note.
     *
     * @return list<array<string, mixed>>
     */
    public function liveGrantsFor(string $userId, string $now): array
    {
        return $this->guard('read a user\'s temporary access', fn(): array => self::normaliseAll(
            $this->db->query(
                'SELECT module, level, expires_at, revoked_at FROM hms_access_grants'
                . ' WHERE user_id = :user AND is_voided = :live'
                . ' AND revoked_at IS NULL AND expires_at > :now',
                ['user' => $userId, 'live' => 0, 'now' => $now],
            ),
        ));
    }

    /** @return array{data: list<array<string, mixed>>, total: int} */
    public function grants(?string $branchId, array $filters, int $limit, int $offset): array
    {
        return $this->guard('read the grants', function () use ($branchId, $filters, $limit, $offset): array {
            [$where, $params] = $this->liveIn($branchId, 'g');

            if (($filters['user_id'] ?? null) !== null && $filters['user_id'] !== '') {
                $where .= ' AND g.user_id = :user';
                $params['user'] = (string) $filters['user_id'];
            }

            if (($filters['live_only'] ?? false) === true) {
                $where .= ' AND g.revoked_at IS NULL AND g.expires_at > :now';
                $params['now'] = (string) $filters['now'];
            }

            $total = $this->db->queryOne('SELECT COUNT(*) AS n FROM hms_access_grants g WHERE ' . $where, $params);

            $rows = $this->db->query(
                'SELECT g.*, u.full_name AS staff_name, u.username FROM hms_access_grants g'
                . ' INNER JOIN hms_users u ON u.id = g.user_id'
                . ' WHERE ' . $where . ' ORDER BY g.granted_at DESC, g.rev DESC, g.id DESC' . $this->dialect()->page($limit, $offset),
                $params,
            );

            return ['data' => self::normaliseAll($rows), 'total' => (int) ($total['n'] ?? 0)];
        });
    }
}
