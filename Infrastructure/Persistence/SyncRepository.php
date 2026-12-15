<?php

declare(strict_types=1);

namespace Plugins\Hospital\Infrastructure\Persistence;

use Plugins\Hospital\Application\Context\WriteStamp;

/**
 * Reading rows OUT for a push, and writing rows IN from a pull — SRS 7.
 *
 * The exchange is deliberately dumb: whole rows, by revision, in order. All the
 * judgement is in the two rules {@see SyncCatalogue} encodes and in the upsert
 * below.
 *
 * SYNC-5, IDEMPOTENCE, IS THE ONE THAT MATTERS MOST. "Sending the same change
 * twice must not duplicate a record." Every row arrives with the primary key it
 * was born with (6.1's UUID), so applying it twice is an UPDATE of the row it
 * already created. There is no insert-if-not-exists race to lose, and no
 * generated key to diverge. A dropped connection mid-batch (SYNC-4) is
 * therefore safe to simply retry from the last cursor.
 *
 * SYNC-7's tie-break lives in {@see applyIncoming()}: for shared setup data,
 * the cloud's edit wins. Not "the newest wins" — the OWNER wins, because the
 * owner is who the SRS says is right.
 */
final class SyncRepository extends HospitalRepository
{
    protected function table(): string
    {
        return 'hms_sync_state';
    }

    /**
     * How many rows are waiting to go up — SYNC-9's "number of records
     * waiting", which the Admin screen shows in plain words.
     */
    public function pendingCount(?string $branchId, int $sinceRev): int
    {
        return $this->guard('count rows waiting to sync', function () use ($branchId, $sinceRev): int {
            $pending = 0;

            foreach (SyncCatalogue::all() as $table) {
                $sql    = sprintf('SELECT COUNT(*) AS total FROM %s WHERE rev > :rev', $table);
                $params = ['rev' => $sinceRev];

                if ($branchId !== null) {
                    $sql            .= ' AND branch_id = :branch';
                    $params['branch'] = $branchId;
                }

                $pending += (int) ($this->db->queryOne($sql, $params)['total'] ?? 0);
            }

            return $pending;
        });
    }

    /**
     * One page of changes to send up (SYNC-4: incremental, batched, resumable).
     *
     * THE CURSOR IS A REVISION, AND THAT IS WHY THIS IS NOT A ROW WINDOW.
     *
     * The caller records `through` and the next page asks for everything above
     * it, so `through` may only advance past a revision whose rows have ALL
     * been handed over — every row, in every table. A revision spans tables by
     * design: one transaction writes a visit, its bill and the bill's lines,
     * and {@see \Plugins\Hospital\Application\Context\WriteStamp} gives them
     * one revision so they travel together.
     *
     * A page built by walking table by table until a row budget runs out
     * cannot honour that. Fill the budget on `hms_medicines` and the loop stops
     * before it ever looks at `hms_bills` — yet `through` has moved to the
     * highest medicine revision taken, so every bill at or below it is skipped
     * for ever. Silent, permanent, and invisible until the owner's cloud is
     * short a day's takings. {@see \Tests\Unit\Plugins\Hospital\Integration\SyncPagingTest}
     * pins it.
     *
     * So the page is chosen as a set of WHOLE REVISIONS:
     *
     *   1. ask every table which revisions it holds above the cursor;
     *   2. merge them, ascending — these are the candidates;
     *   3. read every row of every candidate revision from every table;
     *   4. keep revisions from the bottom while the row budget allows, and
     *      always keep the first one, because a transaction larger than the
     *      budget still has to cross whole;
     *   5. `through` is the last revision kept.
     *
     * `$limit` therefore bounds the page approximately rather than exactly: a
     * single revision is indivisible. That is the right trade — a page one row
     * over budget costs nothing, and a cursor one revision ahead of what was
     * sent loses data.
     *
     * @return array{rows: array<string, list<array<string, mixed>>>, through: int, count: int, hasMore: bool}
     */
    public function changesSince(?string $branchId, int $sinceRev, int $limit): array
    {
        $limit = max(1, $limit);

        return $this->guard('read changes to sync', function () use ($branchId, $sinceRev, $limit): array {
            // One more candidate than the budget, so "is there anything after
            // this page" is answered without a second count over every table.
            $candidates = $this->revisionsAfter($branchId, $sinceRev, $limit + 1);

            if ($candidates === []) {
                return ['rows' => [], 'through' => $sinceRev, 'count' => 0, 'hasMore' => false];
            }

            $truncated  = \count($candidates) > $limit;
            $candidates = \array_slice($candidates, 0, $limit);
            $highest    = $candidates[\count($candidates) - 1];

            // Every row of every candidate revision, table by table. The window
            // is closed at both ends, so this reads no more than the candidates
            // cover however much work sits above them.
            $fetched = [];

            foreach (SyncCatalogue::all() as $table) {
                $sql    = sprintf('SELECT * FROM %s WHERE rev > :since AND rev <= :through', $table);
                $params = ['since' => $sinceRev, 'through' => $highest];

                if ($branchId !== null) {
                    $sql             .= ' AND branch_id = :branch';
                    $params['branch'] = $branchId;
                }

                $rows = $this->db->query($sql . ' ORDER BY rev ASC, id ASC', $params);

                if ($rows !== []) {
                    $fetched[$table] = $rows;
                }
            }

            // How many rows each candidate revision carries, so the budget is
            // spent on whole revisions.
            $perRevision = array_fill_keys($candidates, 0);

            foreach ($fetched as $rows) {
                foreach ($rows as $row) {
                    $rev = (int) $row['rev'];

                    if (\array_key_exists($rev, $perRevision)) {
                        $perRevision[$rev]++;
                    }
                }
            }

            $through = $candidates[0];
            $taken   = $perRevision[$candidates[0]];

            foreach (\array_slice($candidates, 1) as $rev) {
                if ($taken + $perRevision[$rev] > $limit) {
                    break;
                }

                $through = $rev;
                $taken  += $perRevision[$rev];
            }

            $batch = [];
            $count = 0;

            foreach ($fetched as $table => $rows) {
                $kept = array_values(array_filter(
                    $rows,
                    static fn(array $row): bool => (int) $row['rev'] <= $through,
                ));

                if ($kept !== []) {
                    $batch[$table] = self::normaliseAll($kept);
                    $count        += \count($kept);
                }
            }

            return [
                'rows'    => $batch,
                'through' => $through,
                'count'   => $count,
                // Either a candidate was left behind by the budget, or there
                // were more candidates than this page asked to see.
                'hasMore' => $truncated || $through < $highest,
            ];
        });
    }

    /**
     * The revisions this branch holds above a cursor, ascending, across every
     * synchronised table.
     *
     * Each table is asked for its own next few revisions and the answers are
     * merged here rather than in one UNION: the tables are named from a fixed
     * list, but a 29-way UNION whose shape changes with the catalogue is a
     * statement no driver plans well, and each arm of it is the same indexed
     * range scan this does one at a time.
     *
     * @return list<int> ascending, distinct
     */
    private function revisionsAfter(?string $branchId, int $sinceRev, int $wanted): array
    {
        $wanted = max(1, $wanted);
        $revs   = [];

        foreach (SyncCatalogue::all() as $table) {
            $sql    = sprintf('SELECT DISTINCT rev FROM %s WHERE rev > :since', $table);
            $params = ['since' => $sinceRev];

            if ($branchId !== null) {
                $sql             .= ' AND branch_id = :branch';
                $params['branch'] = $branchId;
            }

            foreach ($this->db->query($sql . ' ORDER BY rev ASC' . $this->dialect()->page($wanted), $params) as $row) {
                $revs[(int) $row['rev']] = true;
            }
        }

        $revs = array_keys($revs);
        sort($revs);

        return \array_slice($revs, 0, $wanted);
    }

    /**
     * Apply one incoming row.
     *
     * Returns what it did — 'inserted', 'updated' or 'ignored' — so the caller
     * can report a batch honestly rather than claiming a count it did not
     * achieve.
     *
     * THE CONFLICT RULE, in one place:
     *
     *   SYNC-6, transactional data: only the owning branch ever writes it, so
     *   an incoming row is simply applied. There is nothing to resolve.
     *
     *   SYNC-7, shared setup data: last write wins by server timestamp, EXCEPT
     *   that a cloud edit beats a branch edit on the same record. `$fromCloud`
     *   says which side this row came from; when it is true the row is applied
     *   whatever the local timestamp says, and when it is false a local row
     *   that is strictly newer is kept.
     *
     * @param  array<string, mixed> $row  a whole row, including its id
     * @return string 'inserted' | 'updated' | 'ignored'
     */
    /**
     * Tables a BRANCH may never write, however new its row claims to be.
     *
     * The cloud owns staff accounts and role assignments: there is no screen on
     * a branch node that edits either, so nothing legitimate is lost by
     * refusing them, and what is gained is the end of a very bad failure.
     *
     * A branch replica deliberately holds `hms_users` with the password hash
     * blanked — it never authenticates anybody locally, so a real hash there
     * would be a credential that is never read and can still be stolen off a
     * machine that sits in a back office. That makes a redacted row a row that
     * is NO LONGER TRUE, and {@see applyIncoming()} settles a shared-table
     * collision from a branch on `updated_at`: a redacted row with a newer
     * stamp WINS and overwrites the real bcrypt hash with an empty string.
     * Every member of staff is then locked out of the whole system, from a node
     * that was only syncing as designed.
     *
     * The node's own `SyncRedaction` already declines to send these, so a
     * correct branch never reaches this check. That is exactly why the check
     * belongs here as well: the cloud is the side that cannot be reinstalled
     * from a backup in an afternoon, and it must not depend on every branch
     * server in the country running the build that behaves.
     */
    private const array BRANCH_MAY_NOT_WRITE = [
        'hms_users',
        'hms_user_roles',
    ];

    /**
     * Columns a BRANCH may never write on a table it is otherwise allowed to.
     *
     * `hms_branches.sync_key_hash` is the digest of the credential a branch
     * server authenticates with. Only the Owner issues one
     * ({@see \Plugins\Hospital\Application\Services\AdminService::issueBranchSyncKey()}),
     * and a branch that could write the column could grant itself — or revoke
     * another branch's — access to the cloud.
     */
    private const array BRANCH_MAY_NOT_WRITE_COLUMNS = [
        'hms_branches' => ['sync_key_hash'],
    ];

    public function applyIncoming(string $table, array $row, WriteStamp $stamp, bool $fromCloud): string
    {
        SyncCatalogue::assertSynced($table);

        if (!$fromCloud) {
            // This node is the cloud and the row came up from a branch.
            if (\in_array($table, self::BRANCH_MAY_NOT_WRITE, true)) {
                return 'ignored';
            }

            foreach (self::BRANCH_MAY_NOT_WRITE_COLUMNS[$table] ?? [] as $column) {
                unset($row[$column]);
            }
        }

        return $this->guard('apply an incoming row', function () use ($table, $row, $stamp, $fromCloud): string {
            $id = (string) ($row['id'] ?? '');

            if ($id === '') {
                throw new \DomainException('An incoming row has no id.');
            }

            // `hms_audit_log` has no `updated_at` — it is append-only (3.4) and
            // nothing ever rewrites a line, so the column would be dead weight.
            // Selecting it anyway is an error on that one table, and it stayed
            // hidden for as long as audit rows were written with rev 0 and
            // therefore never reached a push. See
            // {@see \Plugins\Hospital\Application\Support\AuditTrail}.
            $existing = $this->db->queryOne(
                SyncCatalogue::isAppendOnly($table)
                    ? sprintf('SELECT id FROM %s WHERE id = :id', $table)
                    : sprintf('SELECT id, updated_at, rev FROM %s WHERE id = :id', $table),
                ['id' => $id],
            );

            // The revision is ALWAYS this branch's own, never the sender's.
            // Two branches' counters are unrelated, and storing a foreign one
            // would make this branch's own pull cursor meaningless.
            $columns        = $row;
            $columns['rev'] = $stamp->rev;
            unset($columns['id']);

            if ($existing === null) {
                $dialect = $this->dialect();

                // Identifiers quoted for the same reason as in
                // {@see HospitalRepository::insertRow()}: a column named after
                // a reserved word is a syntax error unquoted on MySQL and
                // MariaDB. No SYNCED table carries such a name today
                // (`hms_pos_carts`, which does, stays local) — this keeps it
                // that way by construction rather than by remembering.
                $this->db->execute(
                    sprintf(
                        'INSERT INTO %s (%s) VALUES (%s)',
                        $dialect->quoteId($table),
                        implode(', ', array_map(
                            static fn(string $n): string => $dialect->quoteId($n),
                            ['id', ...array_keys($columns)],
                        )),
                        implode(', ', array_map(
                            static fn(string $n): string => ':' . $n,
                            ['id', ...array_keys($columns)],
                        )),
                    ),
                    ['id' => $id] + $columns,
                );

                return 'inserted';
            }

            if (SyncCatalogue::isShared($table) && !$fromCloud) {
                // A branch's edit of shared data loses to a local row that is
                // already newer (SYNC-7's "last write wins, using server
                // timestamp"). A cloud row skips this check entirely.
                $incoming = (string) ($row['updated_at'] ?? '');
                $local    = (string) ($existing['updated_at'] ?? '');

                if ($incoming !== '' && $local !== '' && $incoming <= $local) {
                    return 'ignored';
                }
            }

            if (SyncCatalogue::isAppendOnly($table)) {
                // The audit log is never rewritten (3.4). A line that already
                // exists is a retried batch, which is exactly what SYNC-5 says
                // must be harmless.
                return 'ignored';
            }

            $dialect = $this->dialect();

            $assignments = implode(', ', array_map(
                static fn(string $c): string => sprintf('%s = :%s', $dialect->quoteId($c), $c),
                array_keys($columns),
            ));

            $this->db->execute(
                sprintf(
                    'UPDATE %s SET %s WHERE id = :where_id',
                    $dialect->quoteId($table),
                    $assignments,
                ),
                $columns + ['where_id' => $id],
            );

            return 'updated';
        });
    }

    /**
     * The columns a table actually has, so an incoming row carrying a column
     * this deployment does not know about is trimmed rather than killing the
     * batch.
     *
     * A branch on an older release pushing to an upgraded cloud is the normal
     * case during a rollout, not an error — 2.3 has the installer upgrading
     * machines one at a time. The unknown value is dropped and the row still
     * applied; losing one new column is recoverable, and refusing every batch
     * until the last machine is upgraded is not.
     *
     * Read from the catalogue the driver keeps, not from a sample row: an
     * EMPTY table would otherwise report no columns at all, and a caller
     * trimming against that would discard every value in the row — turning a
     * first sync into a batch of blank records.
     *
     * @return list<string>
     */
    public function columnsOf(string $table): array
    {
        SyncCatalogue::assertSynced($table);

        return $this->guard('read a table\'s columns', function () use ($table): array {
            $driver = $this->dialect()->name;

            $rows = $driver === SqlDialect::SQLITE
                // PRAGMA takes no parameters; the name came from the catalogue,
                // which is a fixed array of literals, not from a request.
                ? $this->db->query(sprintf('PRAGMA table_info(%s)', $table))
                : $this->db->query(
                    'SELECT column_name FROM information_schema.columns WHERE table_name = :t',
                    ['t' => $table],
                );

            $columns = [];

            foreach ($rows as $row) {
                // PRAGMA calls it `name`; information_schema calls it
                // `column_name`, and MySQL may upper-case the key depending on
                // how the connection was configured.
                $name = $row['name'] ?? $row['column_name'] ?? $row['COLUMN_NAME'] ?? null;

                if (\is_string($name) && $name !== '') {
                    $columns[] = $name;
                }
            }

            return $columns;
        });
    }
}
