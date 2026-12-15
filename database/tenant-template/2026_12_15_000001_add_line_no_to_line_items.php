<?php

declare(strict_types=1);

use AlfaCode\LetMigrate\Contract\MigrationInterface;
use AlfaCode\LetMigrate\Contract\SchemaBuilderInterface;
use AlfaCode\LetMigrate\Schema\Blueprint;

/**
 * The order a document's lines were entered in.
 *
 * ────────────────────────────────────────────────────────────────────────────
 * WHY A COLUMN AND NOT A SORT
 * ────────────────────────────────────────────────────────────────────────────
 *
 * Six tables hold the LINES of a document somebody typed in order: a bill, a
 * prescription, a package, a supplier bill, a purchase order, a stock
 * transfer. Every one of them was read back with `ORDER BY created_at ASC`,
 * and that is not an order.
 *
 * `UnitOfWork::write()` reserves ONE `rev` per transaction and stamps every row
 * it writes with the SAME `created_at`, formatted 'Y-m-d H:i:s' — seconds, no
 * fractional part. A document created in one call therefore has every line
 * tied on both columns, and `id` is a random UUIDv4, so nothing in the row
 * records which line was first.
 *
 * On SQLite the tie resolved by rowid, which happens to equal insert order, so
 * the defect was invisible for the entire life of the project. On MySQL and
 * MariaDB InnoDB resolves it by the clustered index — the UUID — and the lines
 * come back shuffled. It was found by running the suite against MariaDB:
 * PackagesTest asserted that the first remaining line was the 4-unit item and
 * got the 1-unit one.
 *
 * A tiebreaker on `id` (which several of these queries already carried) makes
 * the result STABLE but still arbitrary. Only a stored number can reproduce
 * the order a human typed, which is the order they expect to read back — and
 * on a bill, the order the printed receipt must match.
 *
 * ────────────────────────────────────────────────────────────────────────────
 * WHY IT DEFAULTS TO 0 AND IS NOT UNIQUE
 * ────────────────────────────────────────────────────────────────────────────
 *
 * DEFAULT 0 is what makes this safe to apply to hospitals that already hold
 * records. Every existing line gets 0, so every existing document's lines stay
 * tied exactly as they are today and fall through to the `id` tiebreaker —
 * no better than before, but no worse, and no row is rewritten. Lines added
 * after this migration are numbered from 1 and therefore sort AFTER the
 * unnumbered ones, which is the truthful order for an appended line.
 *
 * NOT UNIQUE per parent, deliberately. The number is assigned as
 * `MAX(line_no) + 1` within the enclosing transaction, and two clerks adding a
 * charge to one open bill at the same moment can both read the same maximum.
 * A unique index would turn that race into a failed charge; a duplicate merely
 * puts two lines at the same position, where the `id` tiebreaker that every
 * one of these reads still carries settles them. Display order is not worth
 * refusing a clinical write for.
 *
 * ────────────────────────────────────────────────────────────────────────────
 * THE INDEX
 * ────────────────────────────────────────────────────────────────────────────
 *
 * `(parent_id, line_no)` serves both halves: the `ORDER BY` on read, and the
 * `MAX(line_no)` lookup on write, which would otherwise scan every line of
 * every document in the table to append one row.
 *
 * ────────────────────────────────────────────────────────────────────────────
 * THESE SIX TABLES ALL SYNC
 * ────────────────────────────────────────────────────────────────────────────
 *
 * Every one is in {@see \Plugins\Hospital\Infrastructure\Persistence\SyncCatalogue},
 * so a branch node holds the same tables. The offline node's schema
 * (`hospital-cs/src/Hospital.Data/Schema/hms-schema.sql`) is kept verbatim
 * against this one and must gain the column too, or a push carrying `line_no`
 * meets a branch table that has no such column.
 *
 * ────────────────────────────────────────────────────────────────────────────
 * ADDITIVE ONLY — SAFE FOR `hospital:schema --apply`
 * ────────────────────────────────────────────────────────────────────────────
 *
 * Every statement is guarded by hasTable/hasColumn. It adds what is missing,
 * drops nothing and rewrites no row.
 *
 * DEPLOYMENT ORDER MATTERS. The repositories write `line_no` on every insert
 * once the new code is live, so this migration must reach every hospital
 * BEFORE that code does: run `hospital:schema --apply` first, then deploy.
 * A hospital still on the old schema would refuse every new line with an
 * unknown-column error.
 */
return new class implements MigrationInterface {

    /**
     * table => [the column naming the document the line belongs to, index name].
     *
     * The index names follow the SHORTENED convention this schema already uses
     * — `idx_hms_billitem_*`, not `idx_hms_bill_items_*` — because index names
     * share one namespace per database on MySQL and every other index on these
     * six tables is already spelled that way. Inventing a second spelling here
     * would leave two conventions in one table.
     *
     * @var array<string, array{0: string, 1: string}>
     */
    private const array LINE_TABLES = [
        'hms_bill_items'           => ['bill_id',           'idx_hms_billitem_line'],
        'hms_prescription_items'   => ['prescription_id',   'idx_hms_prescitem_line'],
        'hms_package_items'        => ['package_id',        'idx_hms_packageitem_line'],
        'hms_vendor_bill_items'    => ['vendor_bill_id',    'idx_hms_vbillitem_line'],
        'hms_purchase_order_items' => ['purchase_order_id', 'idx_hms_poitem_line'],
        'hms_stock_transfer_items' => ['stock_transfer_id', 'idx_hms_transferitem_line'],
    ];

    public function up(SchemaBuilderInterface $schema): void
    {
        foreach (self::LINE_TABLES as $table => [$parent, $index]) {
            if (!$schema->hasTable($table) || $schema->hasColumn($table, 'line_no')) {
                continue;
            }

            $schema->table($table, static function (Blueprint $blueprint) use ($parent, $index): void {
                $blueprint->unsignedInteger('line_no')->default(0);
                $blueprint->index([$parent, 'line_no'], $index);
            });
        }
    }

    public function down(SchemaBuilderInterface $schema): void
    {
        foreach (self::LINE_TABLES as $table => [, $index]) {
            if (!$schema->hasTable($table) || !$schema->hasColumn($table, 'line_no')) {
                continue;
            }

            $schema->table($table, static function (Blueprint $blueprint) use ($index): void {
                $blueprint->dropIndex($index);
                $blueprint->dropColumn('line_no');
            });
        }
    }
};
