<?php

declare(strict_types=1);

namespace Plugins\Hospital\Infrastructure\Persistence;

use Plugins\Hospital\Application\Context\WriteStamp;

/**
 * The DHIS2 instance this branch sends to, and its credential.
 *
 * NOT SYNCED (see SyncCatalogue). The secret_enc column is ciphertext, and no
 * read in this repository returns it to a caller: {@see find()} hands back the
 * row for the service to strip, and the service never passes secret_enc out.
 */
final class Dhis2ConnectionRepository extends HospitalRepository
{
    protected function table(): string
    {
        return 'hms_dhis2_connections';
    }

    /** @param array<string, mixed> $columns */
    public function insert(array $columns, WriteStamp $stamp): void
    {
        $this->guard('save the DHIS2 connection', fn() => $this->insertRow($columns, $stamp));
    }

    /** @param array<string, mixed> $columns */
    public function update(string $id, array $columns, WriteStamp $stamp): void
    {
        $this->guard('update the DHIS2 connection', fn() => $this->updateRow($id, $columns, $stamp));
    }

    /** @return array<string, mixed>|null */
    public function find(?string $branchId): ?array
    {
        return $this->guard('read the DHIS2 connection', function () use ($branchId): ?array {
            [$where, $params] = $this->liveIn($branchId, 'c');

            $row = $this->db->queryOne(
                'SELECT c.* FROM hms_dhis2_connections c WHERE ' . $where . ' ORDER BY c.created_at ASC, c.rev ASC, c.id ASC',
                $params,
            );

            return $row === null ? null : self::normalise($row, ['is_active']);
        });
    }
}
