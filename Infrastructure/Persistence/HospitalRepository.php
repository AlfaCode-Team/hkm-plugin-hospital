<?php

declare(strict_types=1);

namespace Plugins\Hospital\Infrastructure\Persistence;

use AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\RepositoryException;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\DatabasePort;
use Plugins\Hospital\Application\Context\WriteStamp;

/**
 * What every table in this module shares: the SRS 6.1 columns, the void rule,
 * and the single place a vendor exception is translated.
 *
 * THE WRITE SHAPE
 * ---------------
 * Every insert and update takes a {@see WriteStamp}: the branch, the user, the
 * device, the instant and the sync revision. There is no second way to write a
 * row. A row written without a revision would never reach the cloud (SYNC-4
 * pulls by revision), and a row written without a branch could not be told
 * apart from another branch's after a sync — both failures are invisible until
 * the owner's dashboard is quietly missing a day's work.
 *
 * NOTHING HERE ISSUES DELETE
 * --------------------------
 * 6.1: "Records are voided, not deleted." A void sets `is_voided`, the reason
 * and who did it, and takes a fresh revision so the void itself travels. A row
 * that was DELETEd would simply stop appearing in pull pages, and the cloud
 * would keep its copy for ever with no way to learn it was cancelled.
 *
 * COLUMN NAMES NEVER COME FROM A REQUEST. They are written in the calling
 * repository's own source; values are always bound.
 */
abstract class HospitalRepository
{
    public function __construct(
        protected readonly DatabasePort $db,
    ) {
    }

    /** The table this repository owns. Returned from a literal, never a parameter. */
    abstract protected function table(): string;

    protected function dialect(): SqlDialect
    {
        return SqlDialect::of($this->db);
    }

    /** The layer name on a RepositoryException — `repository.hospital.patients`. */
    protected function layer(): string
    {
        return 'repository.hospital.' . str_replace('hms_', '', $this->table());
    }

    /**
     * Stamp a document line with its position, so the lines of one bill,
     * prescription or package read back in the order they were entered.
     *
     * WHY THIS IS NEEDED AT ALL. {@see WriteStamp} carries ONE `rev` and ONE
     * `created_at` for a whole transaction, and `created_at` is formatted to
     * the second. Every line of a document written in one call is therefore
     * tied on both, and `id` is a random UUIDv4. Nothing else in the row
     * records which line came first: SQLite happened to return them in rowid
     * order, which hid this for the life of the project, while MySQL and
     * MariaDB return them in clustered-index — that is, UUID — order.
     *
     * READS ITS OWN WRITES. The MAX runs on the same connection inside the
     * caller's open transaction, so numbering a document's lines in a loop
     * sees the rows the earlier iterations inserted and yields 1, 2, 3.
     *
     * NOT RACE-FREE, AND DELIBERATELY NOT LOCKED. Two clerks charging one open
     * bill can read the same maximum and both write that number. The column
     * carries no unique index for exactly that reason, and every read that
     * orders by it keeps `id` as a final tiebreaker, so a collision costs two
     * lines sharing a position — never a refused clinical write.
     *
     * An explicit `line_no` already in $columns is kept, so a caller that
     * numbers a batch itself pays no per-row query.
     *
     * $table and $parentColumn are written in the calling repository's own
     * source, never taken from a request — the rule stated in the class
     * docblock above. The parent VALUE is bound.
     *
     * @param  array<string, mixed> $columns
     * @return array<string, mixed>
     */
    protected function withLineNo(array $columns, string $table, string $parentColumn): array
    {
        if (isset($columns['line_no'])) {
            return $columns;
        }

        $parent = (string) ($columns[$parentColumn] ?? '');

        if ($parent === '') {
            return $columns;
        }

        $dialect = $this->dialect();

        $row = $this->db->queryOne(
            sprintf(
                'SELECT MAX(%s) AS high FROM %s WHERE %s = :parent',
                $dialect->quoteId('line_no'),
                $dialect->quoteId($table),
                $dialect->quoteId($parentColumn),
            ),
            ['parent' => $parent],
        );

        $columns['line_no'] = (int) ($row['high'] ?? 0) + 1;

        return $columns;
    }

    /**
     * @param array<string, mixed> $columns  including `id`
     */
    protected function insertRow(array $columns, WriteStamp $stamp, ?string $table = null): void
    {
        $values  = $columns + $stamp->insertColumns();
        $names   = array_keys($values);
        $dialect = $this->dialect();

        // Identifiers are QUOTED, placeholders are not. `hms_pos_carts.lines`
        // is the column that forced this: LINES is reserved on MySQL/MariaDB,
        // so the unquoted form was a 1064 syntax error there while parsing
        // cleanly on SQLite. See {@see SqlDialect::quoteId()}.
        $this->db->execute(
            sprintf(
                'INSERT INTO %s (%s) VALUES (%s)',
                $dialect->quoteId($table ?? $this->table()),
                implode(', ', array_map(
                    static fn(string $n): string => $dialect->quoteId($n),
                    $names,
                )),
                implode(', ', array_map(static fn(string $n): string => ':' . $n, $names)),
            ),
            $values,
        );
    }

    /**
     * @param array<string, mixed> $columns  WITHOUT `id`: a key is never rewritten
     */
    protected function updateRow(string $id, array $columns, WriteStamp $stamp, ?string $table = null): void
    {
        $values  = $columns + $stamp->updateColumns();
        $dialect = $this->dialect();

        $assignments = implode(', ', array_map(
            static fn(string $c): string => sprintf('%s = :%s', $dialect->quoteId($c), $c),
            array_keys($values),
        ));

        $this->db->execute(
            sprintf(
                'UPDATE %s SET %s WHERE id = :where_id',
                $dialect->quoteId($table ?? $this->table()),
                $assignments,
            ),
            $values + ['where_id' => $id],
        );
    }

    /**
     * Void a row (6.1). Returns how many rows it voided — zero means it was
     * already void, which callers treat as success rather than an error, so a
     * retried sync push or a double-clicked button is harmless.
     */
    protected function voidRow(string $id, string $reason, WriteStamp $stamp, ?string $table = null): int
    {
        return $this->db->execute(
            sprintf(
                'UPDATE %s SET is_voided = :voided, void_reason = :reason, voided_by = :voided_by,'
                . ' voided_at = :voided_at, rev = :rev, device_id = :device_id, updated_at = :updated_at,'
                . ' updated_by = :updated_by'
                . ' WHERE id = :where_id AND is_voided = :not_voided',
                $table ?? $this->table(),
            ),
            [
                'voided'     => 1,
                'reason'     => $reason,
                'voided_by'  => $stamp->userId,
                'voided_at'  => $stamp->at,
                'rev'        => $stamp->rev,
                'device_id'  => $stamp->deviceId,
                'updated_at' => $stamp->at,
                'updated_by' => $stamp->userId,
                'where_id'   => $id,
                'not_voided' => 0,
            ],
        );
    }

    /**
     * Void every row of a table matching a condition — a bill's lines when the
     * bill is voided, a test's fields when it is replaced.
     *
     * @param array<string, mixed> $params  must not use the names this method binds
     */
    protected function voidWhere(string $where, array $params, string $reason, WriteStamp $stamp, ?string $table = null): int
    {
        return $this->db->execute(
            sprintf(
                'UPDATE %s SET is_voided = :voided, void_reason = :reason, voided_by = :voided_by,'
                . ' voided_at = :voided_at, rev = :rev, device_id = :device_id, updated_at = :updated_at,'
                . ' updated_by = :updated_by'
                . ' WHERE %s AND is_voided = :not_voided',
                $table ?? $this->table(),
                $where,
            ),
            $params + [
                'voided'     => 1,
                'reason'     => $reason,
                'voided_by'  => $stamp->userId,
                'voided_at'  => $stamp->at,
                'rev'        => $stamp->rev,
                'device_id'  => $stamp->deviceId,
                'updated_at' => $stamp->at,
                'updated_by' => $stamp->userId,
                'not_voided' => 0,
            ],
        );
    }

    /**
     * The clause every read starts from: live rows of this branch.
     *
     * Branch scoping is applied in SQL rather than filtered in PHP, so a report
     * that forgets it returns nothing rather than another branch's patients.
     *
     * @return array{0: string, 1: array<string, mixed>}
     */
    protected function liveIn(?string $branchId, string $alias = ''): array
    {
        $prefix = $alias === '' ? '' : $alias . '.';
        $where  = $prefix . 'is_voided = :live_not_voided';
        $params = ['live_not_voided' => 0];

        if ($branchId !== null) {
            $where .= ' AND ' . $prefix . 'branch_id = :live_branch';
            $params['live_branch'] = $branchId;
        }

        return [$where, $params];
    }

    /**
     * Turn a driver failure into this layer's own exception, so no vendor
     * exception escapes the repository.
     *
     * The Database plugin's adapter wraps PDOException in its own
     * ConnectionException, so catching \PDOException here would catch nothing.
     * \Throwable is the only catch that works against the adapter this
     * actually runs on.
     *
     * @template T
     * @param  callable(): T $work
     * @return T
     */
    protected function guard(string $what, callable $work): mixed
    {
        try {
            return $work();
        } catch (RepositoryException $e) {
            throw $e;                       // already translated, deeper down
        } catch (\Throwable $e) {
            throw new RepositoryException(
                'Failed to ' . $what . '.',
                layer:   $this->layer(),
                context: ['table' => $this->table()],
                previous: $e,
            );
        }
    }

    /**
     * Normalise a fetched row: booleans become PHP booleans, integers become
     * ints.
     *
     * Every driver returns something different — PostgreSQL may hand back 'f',
     * MySQL 0, SQLite 0, SQL Server a BIT — and a row that reaches JSON
     * untouched would serialise differently depending on where the hospital
     * installed its server. A desktop client parsing `"0"` as truthy is not a
     * hypothetical bug; it is the usual one.
     *
     * @param  array<string, mixed> $row
     * @param  list<string>         $booleans
     * @param  list<string>         $integers
     * @return array<string, mixed>
     */
    protected static function normalise(array $row, array $booleans = [], array $integers = []): array
    {
        foreach (['is_voided', ...$booleans] as $column) {
            if (\array_key_exists($column, $row)) {
                $row[$column] = SqlDialect::bool($row[$column]);
            }
        }

        foreach (['rev', ...$integers] as $column) {
            if (\array_key_exists($column, $row) && $row[$column] !== null) {
                $row[$column] = (int) $row[$column];
            }
        }

        return $row;
    }

    /** @param list<array<string, mixed>> $rows */
    protected static function normaliseAll(array $rows, array $booleans = [], array $integers = []): array
    {
        return array_map(
            static fn(array $row): array => self::normalise($row, $booleans, $integers),
            $rows,
        );
    }

    /**
     * Bind a list of values into an IN clause.
     *
     * Named placeholders rather than `?`, because SQLite rewrites a repeated
     * named placeholder and the other three do not — a difference that only
     * ever shows up as a query returning the wrong rows on one driver.
     *
     * @param  list<string|int> $values
     * @return array{0: string, 1: array<string, mixed>}
     */
    protected static function inClause(string $prefix, array $values): array
    {
        $names  = [];
        $params = [];

        foreach (array_values($values) as $i => $value) {
            $name          = $prefix . $i;
            $names[]       = ':' . $name;
            $params[$name] = $value;
        }

        return [implode(', ', $names), $params];
    }
}
