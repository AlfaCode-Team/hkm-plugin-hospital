<?php

declare(strict_types=1);

namespace Plugins\Hospital\Infrastructure\Persistence;

use AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\RepositoryException;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\DatabasePort;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\DriverAware;

/**
 * The handful of things portable SQL cannot express without knowing the driver.
 *
 * The SRS recommends PostgreSQL on both sides (2.2) and allows the developer to
 * propose alternatives; the kernel supports MySQL, PostgreSQL, SQLite and SQL
 * Server. Those four disagree on exactly the constructs this module cannot
 * avoid: how a page is taken, how a row is locked for update, how a boolean
 * reads back, and how two strings are compared without regard to case.
 *
 * Everything else in this module is written once and runs on all four.
 *
 * THE ROW LOCK IS NOT OPTIONAL HERE. 6.3: "Offline numbering must never reuse a
 * number." With four client PCs on one LAN (1.2) hitting one branch server, two
 * cashiers taking a receipt number at the same instant is a weekly event, not a
 * theoretical one. Dropping `FOR UPDATE` on MySQL fails silently — two
 * receipts, one number, and the discovery comes at the shift count.
 */
final readonly class SqlDialect
{
    public const string MYSQL  = 'mysql';
    public const string PGSQL  = 'pgsql';
    public const string SQLITE = 'sqlite';
    public const string SQLSRV = 'sqlsrv';

    private function __construct(public string $name)
    {
    }

    /**
     * Name the driver behind a port, or refuse.
     *
     * Three steps, in this order:
     *
     *  1. the declared `DriverAware` capability;
     *  2. a `driver()` method on the port. The Database plugin's adapter HAS
     *     this method but does not declare the interface, so `instanceof` alone
     *     misses the one adapter this actually runs against;
     *  3. `DB_DRIVER`, for a port offering neither.
     *
     * When nothing can name the driver it THROWS. There is no safe default:
     * guessing wrong writes `LIMIT` to SQL Server (a syntax error, loud) or
     * drops a `FOR UPDATE` on MySQL (silent, and the reason this class exists).
     *
     * @throws RepositoryException
     */
    public static function of(DatabasePort $db): self
    {
        $raw = match (true) {
            $db instanceof DriverAware   => $db->driver(),
            method_exists($db, 'driver') => (string) $db->driver(),
            default                      => (string) (env('DB_DRIVER') ?: ''),
        };

        return self::named($raw);
    }

    /** @throws RepositoryException */
    public static function named(string $driver): self
    {
        $name = match (strtolower(trim($driver))) {
            'mysql', 'mariadb'                      => self::MYSQL,
            'pgsql', 'postgres', 'postgresql'       => self::PGSQL,
            'sqlite', 'sqlite3'                     => self::SQLITE,
            'sqlsrv', 'mssql', 'sqlserver', 'dblib' => self::SQLSRV,
            default                                 => '',
        };

        if ($name === '') {
            throw new RepositoryException(
                $driver === ''
                    ? 'Cannot determine the SQL driver. Bind a DatabasePort that implements DriverAware '
                      . 'or exposes driver(), or set DB_DRIVER.'
                    : sprintf('Unsupported SQL driver "%s". Supported: mysql, pgsql, sqlite, sqlsrv.', $driver),
                layer: 'repository.hospital.dialect',
            );
        }

        return new self($name);
    }

    /**
     * The paging clause, for a query that ALREADY ends in an ORDER BY.
     *
     * Both numbers are clamped and written into the SQL rather than bound:
     * MySQL will not accept a placeholder in LIMIT under native prepares, and
     * SQL Server will not accept one in FETCH NEXT.
     */
    /**
     * Wrap an identifier so a column named after a reserved word still parses.
     *
     * `hms_pos_carts.lines` is why this exists. `LINES` is RESERVED on MySQL
     * and MariaDB (it belongs to `LOAD DATA ... LINES TERMINATED BY`), so the
     * generated `INSERT INTO hms_pos_carts (..., lines, ...)` is a 1064 syntax
     * error there and holding a POS cart fails outright. On SQLite the same
     * statement parses, which is why it was invisible until the suite was run
     * against MariaDB.
     *
     * NOT the same question as "is this a keyword". `status` is a keyword on
     * MySQL too and needs no quoting, because it is NON-reserved; `lines`,
     * `rows` and `range` are reserved and do. Maintaining a list of which is
     * which, per driver and per version, is a losing game — quoting every
     * identifier is cheaper and cannot drift.
     *
     * THE NAME MUST NOT COME FROM A REQUEST. Callers pass identifiers written
     * in their own source ({@see HospitalRepository}'s class docblock states
     * the rule). The guard below is a backstop against a future caller
     * forgetting, not a sanitiser that makes untrusted input safe: a quoted
     * identifier containing the closing delimiter would still break out, so the
     * delimiter is doubled the way each driver specifies.
     *
     * @throws RepositoryException on an identifier that could not be a column
     */
    public function quoteId(string $name): string
    {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name) !== 1) {
            throw new RepositoryException(
                sprintf('Refusing to quote [%s] as an identifier.', $name),
                layer: 'repository.hospital.dialect',
            );
        }

        return match ($this->name) {
            self::MYSQL  => '`' . $name . '`',
            self::SQLSRV => '[' . $name . ']',
            // SQLite and PostgreSQL both take the SQL-standard double quote.
            // On PostgreSQL this also PINS THE CASE: an unquoted identifier is
            // folded to lower case, and every column in this schema is already
            // lower case, so quoting changes nothing there.
            default      => '"' . $name . '"',
        };
    }

    public function page(int $limit, int $offset = 0): string
    {
        $limit  = max(1, $limit);
        $offset = max(0, $offset);

        return $this->name === self::SQLSRV
            ? sprintf(' OFFSET %d ROWS FETCH NEXT %d ROWS ONLY', $offset, $limit)
            : sprintf(' LIMIT %d OFFSET %d', $limit, $offset);
    }

    /**
     * The lock hint that goes immediately AFTER a table name in FROM.
     *
     * SQL Server spells a row lock as a table hint, and UPDLOCK alone is not
     * enough: without HOLDLOCK the lock is released at the end of the statement
     * rather than the transaction, so a second writer reads the same counter.
     */
    public function tableLock(): string
    {
        return $this->name === self::SQLSRV ? ' WITH (UPDLOCK, HOLDLOCK)' : '';
    }

    /** The lock clause at the very END of a SELECT. */
    public function rowLock(): string
    {
        return match ($this->name) {
            self::MYSQL, self::PGSQL => ' FOR UPDATE',
            // SQLite serialises writers for the whole transaction anyway, and
            // SQL Server took its lock in tableLock().
            default                  => '',
        };
    }

    /**
     * A case-insensitive LIKE, for FR-1.3's partial patient search.
     *
     * PostgreSQL's LIKE is case-SENSITIVE and has ILIKE; the other three fold
     * case in their default collations. Searching for "nakato" and being told
     * there is no such patient — because she was registered as "Nakato" — is a
     * duplicate registration waiting to happen.
     */
    public function like(string $column, string $placeholder): string
    {
        return $this->name === self::PGSQL
            ? sprintf('%s ILIKE %s', $column, $placeholder)
            : sprintf('LOWER(%s) LIKE %s', $column, $placeholder);
    }

    /** The value to bind alongside {@see like()} — lower-cased except on PostgreSQL. */
    public function likeValue(string $term): string
    {
        // The wildcards a user types must not act as wildcards: a patient
        // called "100%" is not a search for everything.
        $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], trim($term));
        $pattern = '%' . $escaped . '%';

        return $this->name === self::PGSQL ? $pattern : strtolower($pattern);
    }

    /**
     * A fetched SQL boolean, as PHP, from any driver.
     *
     * PostgreSQL is the one that bites: with PDO::ATTR_STRINGIFY_FETCHES on, a
     * BOOLEAN column arrives as the string 'f', and `(bool) 'f'` is TRUE. A
     * voided payment would then read as live, and the day's cash would be out
     * by exactly the amount somebody had already cancelled.
     */
    public static function bool(mixed $value): bool
    {
        if (\is_bool($value)) {
            return $value;
        }

        if ($value === null) {
            return false;
        }

        if (\is_string($value)) {
            return match (strtolower(trim($value))) {
                '', '0', 'f', 'false', 'off', 'no' => false,
                default                            => true,
            };
        }

        return (bool) $value;
    }

    /**
     * The canonical value to WRITE into a boolean column: 1 or 0.
     *
     * Sent as an int on every driver. PostgreSQL accepts it, and a sync push
     * carrying `true` from one deployment and `1` from another would otherwise
     * depend on where the server happened to be installed.
     */
    public static function boolToDb(mixed $value): int
    {
        return self::bool($value) ? 1 : 0;
    }
}
