<?php

declare(strict_types=1);

namespace Plugins\Hospital\Infrastructure\Persistence;

use Plugins\Hospital\Application\Context\WriteStamp;
use Plugins\Hospital\Domain\ValueObjects\Uuid;

/**
 * `hms_audit_log`, `hms_notifications` and `hms_print_log`.
 *
 * 3.4: "Audit log of logins, edits, voids, price changes and stock
 * adjustments."
 *
 * APPEND ONLY. There is no update method and no delete method on the audit log,
 * and that is not an oversight — a log a user can edit is not a log. A
 * correction is another line.
 *
 * {@see record()} never throws. An audit write that failed and took the
 * business operation down with it would mean a hospital that cannot sell
 * medicine because its logging is unhappy; a missing audit line is bad, and a
 * till that will not open is worse. The failure is re-raised as nothing and the
 * operation continues.
 */
final class AuditRepository extends HospitalRepository
{
    protected function table(): string
    {
        return 'hms_audit_log';
    }

    /**
     * @param array<string, mixed> $details
     */
    public function record(
        ?string $branchId,
        ?string $userId,
        ?string $username,
        string $action,
        ?string $entity,
        ?string $entityId,
        array $details,
        ?string $ip,
        string $now,
        int $rev = 0,
    ): void {
        try {
            $this->db->execute(
                'INSERT INTO hms_audit_log (id, branch_id, user_id, username, action, entity, entity_id,'
                . ' details, ip, rev, created_at)'
                . ' VALUES (:id, :branch, :user, :username, :action, :entity, :entity_id, :details, :ip, :rev, :now)',
                [
                    'id'        => Uuid::v4()->value,
                    'branch'    => $branchId,
                    'user'      => $userId === '' ? null : $userId,
                    'username'  => $username,
                    'action'    => $action,
                    'entity'    => $entity,
                    'entity_id' => $entityId,
                    'details'   => $details === [] ? null : json_encode($details, JSON_UNESCAPED_UNICODE),
                    'ip'        => $ip,
                    'rev'       => $rev,
                    'now'       => $now,
                ],
            );
        } catch (\Throwable) {
            // See the class note. Deliberately swallowed.
        }
    }

    /**
     * @param  array<string, mixed> $filters  from, to, user_id, action, entity, page, per_page
     * @return array{data: list<array<string, mixed>>, total: int}
     */
    public function search(?string $branchId, array $filters, int $limit, int $offset): array
    {
        return $this->guard('read the audit log', function () use ($branchId, $filters, $limit, $offset): array {
            $where  = ['1 = 1'];
            $params = [];

            if ($branchId !== null) {
                $where[]          = 'branch_id = :branch';
                $params['branch'] = $branchId;
            }

            foreach (['user_id' => 'user_id', 'action' => 'action', 'entity' => 'entity'] as $key => $column) {
                if (($filters[$key] ?? null) !== null && $filters[$key] !== '') {
                    $where[]        = $column . ' = :' . $key;
                    $params[$key]   = $filters[$key];
                }
            }

            if (($filters['from'] ?? null) !== null) {
                $where[]        = 'created_at >= :from';
                $params['from'] = $filters['from'] . ' 00:00:00';
            }

            if (($filters['to'] ?? null) !== null) {
                $where[]      = 'created_at <= :to';
                $params['to'] = $filters['to'] . ' 23:59:59';
            }

            $clause = implode(' AND ', $where);
            $total  = $this->db->queryOne('SELECT COUNT(*) AS total FROM hms_audit_log WHERE ' . $clause, $params);

            $rows = $this->db->query(
                'SELECT * FROM hms_audit_log WHERE ' . $clause . ' ORDER BY created_at DESC, rev DESC, id DESC'
                . $this->dialect()->page($limit, $offset),
                $params,
            );

            return [
                'data'  => array_map(static function (array $row): array {
                    $row['details'] = $row['details'] === null
                        ? null
                        : json_decode((string) $row['details'], true);

                    return self::normalise($row);
                }, $rows),
                'total' => (int) ($total['total'] ?? 0),
            ];
        });
    }

    // ── Notifications (5.12, in-app only — no SMS, no email, no cost) ────────

    /** @param array<string, mixed> $columns */
    public function notify(array $columns, WriteStamp $stamp): void
    {
        // Same reasoning as record(): a notification is a courtesy, and a
        // failed one must not roll back the sale that prompted it.
        try {
            $this->insertRow($columns, $stamp, 'hms_notifications');
        } catch (\Throwable) {
        }
    }

    /**
     * @param  list<string> $roles  the signed-in user's roles
     * @return list<array<string, mixed>>
     */
    public function unreadFor(?string $branchId, string $userId, array $roles, int $limit = 50): array
    {
        return $this->guard('read notifications', function () use ($branchId, $userId, $roles, $limit): array {
            [$where, $params] = $this->liveIn($branchId);

            $audience = ['audience_user_id = :me'];
            $params['me'] = $userId;

            if ($roles !== []) {
                [$names, $roleParams] = self::inClause('role', $roles);
                $audience[]           = 'audience_role IN (' . $names . ')';
                $params              += $roleParams;
            }

            $rows = $this->db->query(
                'SELECT * FROM hms_notifications WHERE ' . $where
                . ' AND read_at IS NULL AND (' . implode(' OR ', $audience) . ')'
                . ' ORDER BY created_at DESC, rev DESC, id DESC' . $this->dialect()->page($limit),
                $params,
            );

            return self::normaliseAll($rows);
        });
    }

    /**
     * HOW MANY are unread, for the chip beside the menu row.
     *
     * The same WHERE as {@see unreadFor()} and deliberately not that method's
     * `count()`: `unreadFor()` stops at 50 rows, so counting what it returns
     * reports 50 for a desk with 300 waiting and, worse, reports it as a
     * settled fact. It also reads every column of every row to arrive at one
     * integer, on every page render of every open tab.
     *
     * @param  list<string> $roles  the signed-in user's roles
     */
    public function unreadCountFor(?string $branchId, string $userId, array $roles): int
    {
        return $this->guard('count notifications', function () use ($branchId, $userId, $roles): int {
            [$where, $params] = $this->liveIn($branchId);

            $audience     = ['audience_user_id = :me'];
            $params['me'] = $userId;

            if ($roles !== []) {
                [$names, $roleParams] = self::inClause('role', $roles);
                $audience[]           = 'audience_role IN (' . $names . ')';
                $params              += $roleParams;
            }

            $row = $this->db->queryOne(
                'SELECT COUNT(*) AS total FROM hms_notifications WHERE ' . $where
                . ' AND read_at IS NULL AND (' . implode(' OR ', $audience) . ')',
                $params,
            );

            return (int) ($row['total'] ?? 0);
        });
    }

    public function markRead(string $id, string $userId, string $now): int
    {
        return $this->guard('mark a notification read', fn(): int => $this->db->execute(
            'UPDATE hms_notifications SET read_at = :now, read_by = :by, updated_at = :now2'
            . ' WHERE id = :id AND read_at IS NULL',
            ['now' => $now, 'by' => $userId, 'now2' => $now, 'id' => $id],
        ));
    }

    // ── Print log (PRN-4) ────────────────────────────────────────────────────

    /**
     * How many times this document has already been printed.
     *
     * PRN-4: "Reprints are labelled DUPLICATE." The count IS the decision, so
     * this read happens on every print rather than a flag being kept somewhere.
     */
    public function printCount(string $document, string $documentId): int
    {
        return $this->guard('count prior prints', function () use ($document, $documentId): int {
            $row = $this->db->queryOne(
                'SELECT COUNT(*) AS total FROM hms_print_log'
                . ' WHERE document = :doc AND document_id = :id AND is_voided = :live',
                ['doc' => $document, 'id' => $documentId, 'live' => 0],
            );

            return (int) ($row['total'] ?? 0);
        });
    }

    /** @param array<string, mixed> $columns */
    public function recordPrint(array $columns, WriteStamp $stamp): void
    {
        $this->guard('log a print', fn() => $this->insertRow($columns, $stamp, 'hms_print_log'));
    }
}
