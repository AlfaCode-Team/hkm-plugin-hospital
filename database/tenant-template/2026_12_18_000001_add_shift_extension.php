<?php

declare(strict_types=1);

use AlfaCode\LetMigrate\Contract\MigrationInterface;
use AlfaCode\LetMigrate\Contract\SchemaBuilderInterface;
use AlfaCode\LetMigrate\Schema\Blueprint;

/**
 * How long a till may stay open past the end of its shift, and who said so.
 *
 * ────────────────────────────────────────────────────────────────────────────
 * WHY A SHIFT NEEDS AN END IT CAN BE LATE FOR
 * ────────────────────────────────────────────────────────────────────────────
 *
 * "Automatically close the day shift at 6:00 PM. Allow authorized staff to
 * extend the shift."
 *
 * The end of a shift was already computable and never recorded:
 * {@see \Plugins\Hospital\Domain\Services\ShiftWindow::spanOf()} turns a
 * business date and a type into the exact span, and 3.3's two boundaries are
 * settings. So "when should this shift have closed" needs no column.
 *
 * "When may it stay open until" does. An extension is a DECISION — a theatre
 * list that overran, a queue still at the counter at six — and a decision that
 * is not written down is one nobody can be asked about afterwards. Two columns:
 * until when, and on whose authority.
 *
 * ────────────────────────────────────────────────────────────────────────────
 * NULL IS NOT "NO EXTENSION GRANTED YET"; IT IS THE NORMAL CASE
 * ────────────────────────────────────────────────────────────────────────────
 *
 * Almost every shift ever closed will carry null in both, and that is why they
 * are nullable rather than defaulted to the window's own end. Defaulting them
 * would mean every historical row asserts an extension decision that was never
 * taken, and the sweep below could not tell a shift that was granted until
 * 18:00 from one nobody looked at.
 *
 * `extended_until` is a DATETIME and not a count of minutes, for the reason
 * `expected_cash` is frozen on close: a hospital that edits its shift
 * boundaries next month must not retrospectively move the deadline a
 * supervisor granted last Tuesday. The instant is the decision.
 *
 * ────────────────────────────────────────────────────────────────────────────
 * NO INDEX
 * ────────────────────────────────────────────────────────────────────────────
 *
 * The sweep that closes overdue tills selects on `closed_at IS NULL`, which
 * `idx_hms_shift_user` already serves, and then compares these columns in PHP
 * — the number of open tills in a hospital is the number of counters, not a
 * table scan. An index over a column that is null on all but a handful of rows
 * would not be chosen by any planner.
 *
 * ────────────────────────────────────────────────────────────────────────────
 * `hms_shifts` SYNCS
 * ────────────────────────────────────────────────────────────────────────────
 *
 * It is in {@see \Plugins\Hospital\Infrastructure\Persistence\SyncCatalogue},
 * so the offline branch node holds the same table. That node's schema
 * (`hospital-cs/src/Hospital.Data/Schema/hms-schema.sql`) is kept verbatim
 * against this one and must gain both columns, or a push carrying them meets a
 * branch table that has no such column.
 *
 * ────────────────────────────────────────────────────────────────────────────
 * ADDITIVE ONLY — SAFE FOR `hospital:schema --apply`
 * ────────────────────────────────────────────────────────────────────────────
 *
 * Guarded by hasTable/hasColumn. It adds what is missing, drops nothing and
 * rewrites no row. Apply the schema first, then the code that writes these.
 */
return new class implements MigrationInterface {

    public function up(SchemaBuilderInterface $schema): void
    {
        if (!$schema->hasTable('hms_shifts')) {
            return;
        }

        // Worked out BEFORE the closure, and the closure only opened when there
        // is something to add: `hasColumn()` asks the database, and an ALTER
        // built from an empty blueprint is not a statement any driver accepts.
        $missing = array_values(array_filter(
            ['extended_until', 'extended_by'],
            static fn(string $column): bool => !$schema->hasColumn('hms_shifts', $column),
        ));

        if ($missing === []) {
            return;
        }

        $schema->table('hms_shifts', static function (Blueprint $table) use ($missing): void {
            if (\in_array('extended_until', $missing, true)) {
                $table->dateTime('extended_until')->nullable();
            }

            if (\in_array('extended_by', $missing, true)) {
                $table->char('extended_by', 36)->nullable();
            }
        });
    }

    public function down(SchemaBuilderInterface $schema): void
    {
        if (!$schema->hasTable('hms_shifts')) {
            return;
        }

        $present = array_values(array_filter(
            ['extended_by', 'extended_until'],
            static fn(string $column): bool => $schema->hasColumn('hms_shifts', $column),
        ));

        if ($present === []) {
            return;
        }

        $schema->table('hms_shifts', static function (Blueprint $table) use ($present): void {
            foreach ($present as $column) {
                $table->dropColumn($column);
            }
        });
    }
};
