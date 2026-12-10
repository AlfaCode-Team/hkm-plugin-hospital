<?php

declare(strict_types=1);

namespace Plugins\Hospital\Infrastructure\Persistence;

use Plugins\Hospital\Application\Context\WriteStamp;

/**
 * `hms_branches` — FR-11.3, and 2.3's "Every record carries a branch id from
 * day one, even though only one branch exists at launch."
 *
 * That is the sentence this table exists to honour. Retrofitting a branch
 * column after a year of trading means guessing which branch a year of history
 * belonged to, and there is no way to guess right.
 *
 * The branch CODE is the prefix on every printed number (6.3) and is therefore
 * effectively immutable once the first receipt is issued: changing it would
 * leave yesterday's receipts and today's in two unrelated series.
 */
final class BranchRepository extends HospitalRepository
{
    protected function table(): string
    {
        return 'hms_branches';
    }

    /** @return array<string, mixed>|null */
    public function find(string $id): ?array
    {
        return $this->guard('read a branch', function () use ($id): ?array {
            $row = $this->db->queryOne(
                'SELECT * FROM hms_branches WHERE id = :id AND is_voided = :live',
                ['id' => $id, 'live' => 0],
            );

            return $row === null ? null : self::normalise($row, ['is_active']);
        });
    }

    /** @return array<string, mixed>|null */
    public function findByCode(string $code): ?array
    {
        return $this->guard('read a branch by code', function () use ($code): ?array {
            $row = $this->db->queryOne(
                'SELECT * FROM hms_branches WHERE code = :code AND is_voided = :live',
                ['code' => strtoupper(trim($code)), 'live' => 0],
            );

            return $row === null ? null : self::normalise($row, ['is_active']);
        });
    }

    /**
     * The branch a presented sync key belongs to — SYNC-10.
     *
     * Looked up BY DIGEST, so there is no secret compared in PHP and nothing
     * to leak by timing. Same reasoning as the session token in
     * {@see UserRepository::findSession()}.
     *
     * @return array<string, mixed>|null
     */
    public function findBySyncKey(string $presented): ?array
    {
        $presented = trim($presented);

        if ($presented === '') {
            return null;
        }

        return $this->guard('read a branch by sync key', function () use ($presented): ?array {
            $row = $this->db->queryOne(
                'SELECT * FROM hms_branches WHERE sync_key_hash = :hash AND is_active = :active'
                . ' AND is_voided = :live',
                ['hash' => hash('sha256', $presented), 'active' => 1, 'live' => 0],
            );

            return $row === null ? null : self::normalise($row, ['is_active']);
        });
    }

    /** How many branches have a key of their own. Decides whether the shared
     *  fallback key is still allowed — see {@see \Plugins\Hospital\Infrastructure\Http\Stages\SyncKeyStage}. */
    public function countWithSyncKey(): int
    {
        return $this->guard('count branches with a sync key', function (): int {
            $row = $this->db->queryOne(
                'SELECT COUNT(*) AS total FROM hms_branches WHERE sync_key_hash IS NOT NULL AND is_voided = :live',
                ['live' => 0],
            );

            return (int) ($row['total'] ?? 0);
        });
    }

    public function countLive(): int
    {
        return $this->guard('count branches', function (): int {
            $row = $this->db->queryOne(
                'SELECT COUNT(*) AS total FROM hms_branches WHERE is_voided = :live',
                ['live' => 0],
            );

            return (int) ($row['total'] ?? 0);
        });
    }

    /** @return list<array<string, mixed>> */
    public function all(bool $activeOnly = true): array
    {
        return $this->guard('list branches', function () use ($activeOnly): array {
            $sql    = 'SELECT * FROM hms_branches WHERE is_voided = :live';
            $params = ['live' => 0];

            if ($activeOnly) {
                $sql             .= ' AND is_active = :active';
                $params['active'] = 1;
            }

            return self::normaliseAll($this->db->query($sql . ' ORDER BY name ASC', $params), ['is_active']);
        });
    }

    /** @param array<string, mixed> $columns */
    public function insert(array $columns, WriteStamp $stamp): void
    {
        $this->guard('create a branch', fn() => $this->insertRow($columns, $stamp));
    }

    /** @param array<string, mixed> $columns */
    public function update(string $id, array $columns, WriteStamp $stamp): void
    {
        $this->guard('update a branch', fn() => $this->updateRow($id, $columns, $stamp));
    }
}
