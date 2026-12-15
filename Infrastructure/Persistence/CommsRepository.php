<?php

declare(strict_types=1);

namespace Plugins\Hospital\Infrastructure\Persistence;

use Plugins\Hospital\Application\Context\WriteStamp;

/**
 * The staff messenger, the notice board, personal reminders, and the SMS queue.
 *
 * `inboxFor()` is written as ONE query with a LEFT JOIN to the read-tracking
 * table rather than two reads and a diff in PHP. A broadcast to eight nurses
 * is one message row and eight independent answers to "have you read it", and
 * computing that per user in PHP would be a second query per message on a
 * screen somebody refreshes all day.
 */
final class CommsRepository extends HospitalRepository
{
    protected function table(): string
    {
        return 'hms_messages';
    }

    // ── Messages ─────────────────────────────────────────────────────────────

    /** @param array<string, mixed> $columns */
    public function insertMessage(array $columns, WriteStamp $stamp): void
    {
        $this->guard('send a message', fn() => $this->insertRow($columns, $stamp));
    }

    /** @return array<string, mixed>|null */
    public function message(string $id, ?string $branchId): ?array
    {
        return $this->guard('read a message', function () use ($id, $branchId): ?array {
            [$where, $params] = $this->liveIn($branchId);

            $row = $this->db->queryOne('SELECT * FROM hms_messages WHERE ' . $where . ' AND id = :id',
                $params + ['id' => $id]);

            return $row === null ? null : self::normalise($row, ['is_broadcast']);
        });
    }

    /**
     * What this user should see: addressed to them, or to a role they hold.
     *
     * @param  list<string> $roles
     * @return array{data: list<array<string, mixed>>, total: int}
     */
    public function inboxFor(string $userId, array $roles, ?string $branchId, bool $unreadOnly, int $limit, int $offset): array
    {
        return $this->guard('read the inbox', function () use ($userId, $roles, $branchId, $unreadOnly, $limit, $offset): array {
            [$where, $params] = $this->liveIn($branchId, 'm');

            $audience = 'm.to_user_id = :user';
            $params['user'] = $userId;

            if ($roles !== []) {
                [$names, $roleParams] = self::inClause('role', $roles);
                $audience .= ' OR m.to_role IN (' . $names . ')';
                $params   += $roleParams;
            }

            $where .= ' AND (' . $audience . ')';

            $readJoin = ' LEFT JOIN hms_message_reads r ON r.message_id = m.id'
                . ' AND r.user_id = :readuser AND r.is_voided = :readlive';
            $params['readuser'] = $userId;
            $params['readlive'] = 0;

            if ($unreadOnly) {
                $where .= ' AND r.id IS NULL';
            }

            $total = $this->db->queryOne(
                'SELECT COUNT(*) AS n FROM hms_messages m' . $readJoin . ' WHERE ' . $where,
                $params,
            );

            $rows = $this->db->query(
                'SELECT m.*, r.read_at FROM hms_messages m' . $readJoin
                . ' WHERE ' . $where . ' ORDER BY m.sent_at DESC, m.rev DESC, m.id DESC' . $this->dialect()->page($limit, $offset),
                $params,
            );

            return ['data' => self::normaliseAll($rows, ['is_broadcast']), 'total' => (int) ($total['n'] ?? 0)];
        });
    }

    /** @return array{data: list<array<string, mixed>>, total: int} */
    public function outboxFor(string $userId, ?string $branchId, int $limit, int $offset): array
    {
        return $this->guard('read the outbox', function () use ($userId, $branchId, $limit, $offset): array {
            [$where, $params] = $this->liveIn($branchId);
            $where .= ' AND from_user_id = :user';
            $params['user'] = $userId;

            $total = $this->db->queryOne('SELECT COUNT(*) AS n FROM hms_messages WHERE ' . $where, $params);

            $rows = $this->db->query(
                'SELECT * FROM hms_messages WHERE ' . $where . ' ORDER BY sent_at DESC, rev DESC, id DESC'
                . $this->dialect()->page($limit, $offset),
                $params,
            );

            return ['data' => self::normaliseAll($rows, ['is_broadcast']), 'total' => (int) ($total['n'] ?? 0)];
        });
    }

    /**
     * Mark one message read by one user.
     *
     * An UPSERT against the unique (message, user) index, so reading the same
     * message twice — two tabs, a refresh — is harmless rather than a
     * duplicate-key failure in front of somebody reading a message.
     *
     * @param array<string, mixed> $columns
     */
    public function markRead(array $columns, WriteStamp $stamp): void
    {
        $this->guard('mark a message read', function () use ($columns, $stamp): void {
            try {
                $this->insertRow($columns, $stamp, 'hms_message_reads');
            } catch (\Throwable) {
                // Already read. The unique index did its job and there is
                // nothing to correct.
            }
        });
    }

    public function unreadCountFor(string $userId, array $roles, ?string $branchId): int
    {
        return $this->inboxFor($userId, $roles, $branchId, true, 1, 0)['total'];
    }

    // ── Notices ──────────────────────────────────────────────────────────────

    /** @param array<string, mixed> $columns */
    public function insertNotice(array $columns, WriteStamp $stamp): void
    {
        $this->guard('post a notice', fn() => $this->insertRow($columns, $stamp, 'hms_notices'));
    }

    public function voidNotice(string $id, string $reason, WriteStamp $stamp): int
    {
        return $this->guard('take a notice down', fn(): int => $this->voidRow($id, $reason, $stamp, 'hms_notices'));
    }

    /**
     * The board: live notices for this person, pinned ones first.
     *
     * @param  list<string> $roles
     * @return list<array<string, mixed>>
     */
    public function noticesFor(array $roles, ?string $branchId, string $today, int $limit): array
    {
        return $this->guard('read the notice board', function () use ($roles, $branchId, $today, $limit): array {
            [$where, $params] = $this->liveIn($branchId);

            // Expired notices drop off by themselves. A board nobody prunes is
            // a board nobody reads.
            $where .= ' AND (expires_on IS NULL OR expires_on >= :today)';
            $params['today'] = $today;

            $audience = 'audience_role IS NULL';

            if ($roles !== []) {
                [$names, $roleParams] = self::inClause('role', $roles);
                $audience .= ' OR audience_role IN (' . $names . ')';
                $params   += $roleParams;
            }

            $where .= ' AND (' . $audience . ')';

            return self::normaliseAll(
                $this->db->query(
                    'SELECT * FROM hms_notices WHERE ' . $where
                    . ' ORDER BY is_pinned DESC, posted_at DESC, rev DESC, id DESC' . $this->dialect()->page($limit),
                    $params,
                ),
                ['is_pinned'],
            );
        });
    }

    // ── Reminders ────────────────────────────────────────────────────────────

    /** @param array<string, mixed> $columns */
    public function insertReminder(array $columns, WriteStamp $stamp): void
    {
        $this->guard('set a reminder', fn() => $this->insertRow($columns, $stamp, 'hms_reminders'));
    }

    /** @param array<string, mixed> $columns */
    public function updateReminder(string $id, array $columns, WriteStamp $stamp): void
    {
        $this->guard('update a reminder', fn() => $this->updateRow($id, $columns, $stamp, 'hms_reminders'));
    }

    /** @return array<string, mixed>|null */
    public function reminder(string $id, ?string $branchId): ?array
    {
        return $this->guard('read a reminder', function () use ($id, $branchId): ?array {
            [$where, $params] = $this->liveIn($branchId);

            $row = $this->db->queryOne('SELECT * FROM hms_reminders WHERE ' . $where . ' AND id = :id',
                $params + ['id' => $id]);

            return $row === null ? null : self::normalise($row);
        });
    }

    /** @return list<array<string, mixed>> */
    public function remindersFor(string $userId, ?string $branchId, bool $dueOnly, string $now, int $limit): array
    {
        return $this->guard('read the reminders', function () use ($userId, $branchId, $dueOnly, $now, $limit): array {
            [$where, $params] = $this->liveIn($branchId);
            $where .= ' AND user_id = :user';
            $params['user'] = $userId;

            // DONE IS NEVER OUTSTANDING, whatever the filter says. `done_at
            // IS NULL` used to live inside the `$dueOnly` branch, so clearing
            // the "due now only" box — which an operator reads as "show the
            // ones set for later too" — also brought back every reminder they
            // had ever completed, for good. The list grew without bound and the
            // row's own "Done" button looked like it did nothing.
            //
            // `$dueOnly` now means exactly what it says and nothing else.
            $where .= ' AND done_at IS NULL';

            if ($dueOnly) {
                $where .= ' AND remind_at <= :now';
                $params['now'] = $now;
            }

            return self::normaliseAll(
                $this->db->query(
                    'SELECT * FROM hms_reminders WHERE ' . $where . ' ORDER BY remind_at ASC, rev ASC, id ASC'
                    . $this->dialect()->page($limit),
                    $params,
                ),
            );
        });
    }

    // ── SMS ──────────────────────────────────────────────────────────────────

    /** @param array<string, mixed> $columns */
    public function queueSms(array $columns, WriteStamp $stamp): void
    {
        $this->guard('queue an SMS', fn() => $this->insertRow($columns, $stamp, 'hms_sms_messages'));
    }

    /** @param array<string, mixed> $columns */
    public function updateSms(string $id, array $columns, WriteStamp $stamp): void
    {
        $this->guard('update an SMS', fn() => $this->updateRow($id, $columns, $stamp, 'hms_sms_messages'));
    }

    /** @return array<string, mixed>|null */
    public function sms(string $id, ?string $branchId): ?array
    {
        return $this->guard('read an SMS', function () use ($id, $branchId): ?array {
            [$where, $params] = $this->liveIn($branchId);

            $row = $this->db->queryOne('SELECT * FROM hms_sms_messages WHERE ' . $where . ' AND id = :id',
                $params + ['id' => $id]);

            return $row === null ? null : self::normalise($row, [], ['attempts']);
        });
    }

    /**
     * What a sender should pick up: queued, due, oldest first.
     *
     * @return list<array<string, mixed>>
     */
    public function dueSms(?string $branchId, string $now, int $limit): array
    {
        return $this->guard('read the SMS queue', function () use ($branchId, $now, $limit): array {
            [$where, $params] = $this->liveIn($branchId);

            return self::normaliseAll(
                $this->db->query(
                    'SELECT * FROM hms_sms_messages WHERE ' . $where . ' AND status = :queued'
                    . ' AND (send_after IS NULL OR send_after <= :now)'
                    . ' ORDER BY queued_at ASC, rev ASC, id ASC' . $this->dialect()->page($limit),
                    $params + ['queued' => 'queued', 'now' => $now],
                ),
                [],
                ['attempts'],
            );
        });
    }

    /** @return array{data: list<array<string, mixed>>, total: int} */
    public function smsMessages(?string $branchId, array $filters, int $limit, int $offset): array
    {
        return $this->guard('read the SMS log', function () use ($branchId, $filters, $limit, $offset): array {
            [$where, $params] = $this->liveIn($branchId);

            foreach (['status' => 'status', 'kind' => 'kind', 'patient_id' => 'patient_id'] as $key => $column) {
                if (($filters[$key] ?? null) !== null && $filters[$key] !== '') {
                    $where .= sprintf(' AND %s = :%s', $column, $key);
                    $params[$key] = (string) $filters[$key];
                }
            }

            $total = $this->db->queryOne('SELECT COUNT(*) AS n FROM hms_sms_messages WHERE ' . $where, $params);

            $rows = $this->db->query(
                'SELECT * FROM hms_sms_messages WHERE ' . $where . ' ORDER BY queued_at DESC, rev DESC, id DESC'
                . $this->dialect()->page($limit, $offset),
                $params,
            );

            return ['data' => self::normaliseAll($rows, [], ['attempts']), 'total' => (int) ($total['n'] ?? 0)];
        });
    }
}
