<?php

declare(strict_types=1);

namespace Plugins\Hospital\Infrastructure\Persistence;

use Plugins\Hospital\Domain\Services\SequenceFormat;
use Plugins\Hospital\Domain\ValueObjects\Uuid;

/**
 * The two counters every write depends on: this branch's sync revision, and the
 * printed number sequences.
 *
 * BOTH ARE TAKEN UNDER A ROW LOCK, INSIDE THE CALLER'S TRANSACTION.
 *
 * That sentence is the whole design. SRS 6.3 says "Offline numbering must never
 * reuse a number", and 1.2 puts four client PCs on one LAN. Read-then-increment
 * without a lock gives two cashiers the same receipt number perhaps once a week
 * — and nothing detects it until the shift count, by which point two patients
 * are holding the same receipt.
 *
 * Taking the REVISION lock first has a second effect that matters as much: it
 * serialises every writer on this branch for the rest of the transaction. The
 * number sequence lock that follows is then uncontended, and more importantly
 * the revisions handed out are strictly ordered, which is what lets SYNC-4 pull
 * "everything above the cursor" and be sure it missed nothing. A revision
 * reserved by a transaction that commits LATER than a higher one would leave a
 * permanent hole in the cloud's copy.
 */
final class SequenceRepository extends HospitalRepository
{
    protected function table(): string
    {
        return 'hms_sync_state';
    }

    /**
     * Reserve the next revision for this branch. Call INSIDE a transaction,
     * FIRST, before any other write.
     */
    public function nextRevision(?string $branchId, string $now): int
    {
        return $this->guard('reserve a sync revision', function () use ($branchId, $now): int {
            $dialect = $this->dialect();
            $key     = $branchId ?? '';

            $row = $this->db->queryOne(
                'SELECT id, current_rev FROM hms_sync_state' . $dialect->tableLock()
                . ' WHERE branch_id = :branch' . $dialect->rowLock(),
                ['branch' => $key],
            );

            if ($row === null) {
                // First write this branch has ever made. Create the row at 1 and
                // take it; a concurrent creator loses on the unique index and
                // the caller's transaction rolls back, which is correct — it
                // will be retried with the row now present.
                $this->db->execute(
                    'INSERT INTO hms_sync_state (id, branch_id, current_rev, pulled_through, created_at, updated_at)'
                    . ' VALUES (:id, :branch, :rev, :pulled, :now, :now2)',
                    [
                        'id'     => Uuid::v4()->value,
                        'branch' => $key,
                        'rev'    => 1,
                        'pulled' => 0,
                        'now'    => $now,
                        'now2'   => $now,
                    ],
                );

                return 1;
            }

            $next = ((int) $row['current_rev']) + 1;

            $this->db->execute(
                'UPDATE hms_sync_state SET current_rev = :rev, updated_at = :now WHERE id = :id',
                ['rev' => $next, 'now' => $now, 'id' => (string) $row['id']],
            );

            return $next;
        });
    }

    /**
     * The next printed number for one counter, already formatted — RS-000123.
     *
     * @throws \DomainException on an unknown counter or a blank branch code
     */
    public function nextNumber(string $branchId, string $branchCode, string $kind, string $now): string
    {
        $kind = SequenceFormat::assertKind($kind);

        $sequence = $this->guard('reserve a ' . $kind . ' number', function () use ($branchId, $kind, $now): int {
            $dialect = $this->dialect();

            $row = $this->db->queryOne(
                'SELECT id, last_number FROM hms_number_sequences' . $dialect->tableLock()
                . ' WHERE branch_id = :branch AND kind = :kind' . $dialect->rowLock(),
                ['branch' => $branchId, 'kind' => $kind],
            );

            if ($row === null) {
                $this->db->execute(
                    'INSERT INTO hms_number_sequences (id, branch_id, kind, last_number, created_at, updated_at)'
                    . ' VALUES (:id, :branch, :kind, :n, :now, :now2)',
                    [
                        'id'     => Uuid::v4()->value,
                        'branch' => $branchId,
                        'kind'   => $kind,
                        'n'      => 1,
                        'now'    => $now,
                        'now2'   => $now,
                    ],
                );

                return 1;
            }

            $next = ((int) $row['last_number']) + 1;

            $this->db->execute(
                'UPDATE hms_number_sequences SET last_number = :n, updated_at = :now WHERE id = :id',
                ['n' => $next, 'now' => $now, 'id' => (string) $row['id']],
            );

            return $next;
        });

        return SequenceFormat::render($branchCode, $kind, $sequence);
    }

    /**
     * The sync state as the Admin screen reads it (FR-11.4, SYNC-9).
     *
     * @return array<string, mixed>
     */
    public function state(?string $branchId): array
    {
        return $this->guard('read the sync state', function () use ($branchId): array {
            $row = $this->db->queryOne(
                'SELECT * FROM hms_sync_state WHERE branch_id = :branch',
                ['branch' => $branchId ?? ''],
            );

            return $row === null
                ? [
                    'current_rev'     => 0,
                    'pushed_through'  => 0,
                    'pulled_through'  => 0,
                    'last_push_at'    => null,
                    'last_pull_at'    => null,
                    'last_success_at' => null,
                    'last_error'      => null,
                    'last_error_at'   => null,
                ]
                : self::normalise($row, [], ['current_rev', 'pushed_through', 'pulled_through']);
        });
    }

    /** Record a successful exchange with the cloud. */
    public function recordSuccess(?string $branchId, string $direction, int $throughRev, string $now): void
    {
        $this->guard('record a successful sync', function () use ($branchId, $direction, $throughRev, $now): void {
            $column = $direction === 'pull' ? 'last_pull_at' : 'last_push_at';

            $sql = sprintf(
                'UPDATE hms_sync_state SET %s = :now, last_success_at = :now2, last_error = :cleared,'
                . ' last_error_at = :cleared2, updated_at = :now3%s WHERE branch_id = :branch',
                $column,
                $direction === 'pull' ? ', pulled_through = :through' : ', pushed_through = :through',
            );

            $params = [
                'now'      => $now,
                'now2'     => $now,
                'now3'     => $now,
                'cleared'  => null,
                'cleared2' => null,
                'branch'   => $branchId ?? '',
            ];

            // Both directions carry a cursor now, and they are different
            // cursors — see the column comment in the core migration.
            $params['through'] = $throughRev;

            $this->db->execute($sql, $params);
        });
    }

    /**
     * SYNC-9: "Sync problems must show in plain words to the Admin … never
     * silently fail."
     *
     * The error is RECORDED, not thrown onwards: the sync service runs on a
     * timer in the background (SYNC-2), so there is nobody on the stack to
     * catch it. The Admin screen is where it has to surface.
     */
    public function recordError(?string $branchId, string $message, string $now): void
    {
        $this->guard('record a sync failure', function () use ($branchId, $message, $now): void {
            $this->db->execute(
                'UPDATE hms_sync_state SET last_error = :error, last_error_at = :now, updated_at = :now2'
                . ' WHERE branch_id = :branch',
                [
                    'error'  => mb_substr($message, 0, 2000),
                    'now'    => $now,
                    'now2'   => $now,
                    'branch' => $branchId ?? '',
                ],
            );
        });
    }
}
