<?php

declare(strict_types=1);

use AlfaCode\LetMigrate\Contract\MigrationInterface;
use AlfaCode\LetMigrate\Contract\SchemaBuilderInterface;
use AlfaCode\LetMigrate\Schema\Blueprint;

/**
 * The consultation a visit was opened for, its fee, and whether that fee has
 * to be cleared before a doctor may open the visit.
 *
 * ────────────────────────────────────────────────────────────────────────────
 * WHY THE VISIT CARRIES THE FEE AND NOT JUST THE BILL
 * ────────────────────────────────────────────────────────────────────────────
 *
 * The fee itself was always chargeable: `VisitService::open()` has taken
 * `service_ids` since the first release and puts each one on the visit's bill
 * (4.1 step 1, "charge the registration or consultation fee if applicable").
 * What the bill cannot answer is the question the doctor's door asks —
 *
 *     "is the consultation paid for?"
 *
 * A bill holds `total`, `paid` and `balance` for the WHOLE visit. By the time a
 * doctor has ordered two lab tests the balance is money that is not yet due and
 * says nothing about the fee at the gate; before that, a visit opened with a
 * procedure charge as well as a consultation has one balance covering both. So
 * the amount that has to be cleared is recorded on the visit, once, at the
 * moment the fee is set.
 *
 * `consultation_fee` is a SNAPSHOT, for the reason `hms_bill_items` snapshots
 * its unit price (5.6): raising the consultation fee tomorrow must not change
 * what today's visit was gated on. `consultation_service_id` keeps the
 * catalogue row it came from, so a report can say which consultation was sold
 * and the detail screen can name it.
 *
 * ────────────────────────────────────────────────────────────────────────────
 * WHY `fee_required` DEFAULTS TO FALSE
 * ────────────────────────────────────────────────────────────────────────────
 *
 * Not because an unpaid consultation is normally fine — reception's form
 * defaults the tick ON — but because this column also lands on visits that
 * already exist. Every visit in every hospital that applies this migration was
 * opened before there was a gate, and a default of true would shut the doctor
 * out of a live queue the moment the schema changed. A patient already in the
 * building, already seen by triage, would be turned back to the cashier for a
 * fee nobody recorded.
 *
 * So the gate applies to visits opened AFTER it exists, and the column says so
 * truthfully: false means "nothing was required of this visit", which is
 * exactly what was true of it.
 *
 * ────────────────────────────────────────────────────────────────────────────
 * NO INDEX
 * ────────────────────────────────────────────────────────────────────────────
 *
 * Nothing selects visits BY these columns. The queue query is still
 * `(branch_id, status, created_at)`; the three columns ride along on rows that
 * index already found, and the paid-against-fee comparison is made per visit
 * from its own bill. An index on `fee_required` would be two values across a
 * whole table, which no planner would use.
 *
 * ────────────────────────────────────────────────────────────────────────────
 * `hms_visits` SYNCS
 * ────────────────────────────────────────────────────────────────────────────
 *
 * It is in {@see \Plugins\Hospital\Infrastructure\Persistence\SyncCatalogue}
 * TRANSACTIONAL, so the offline branch node holds the same table. That node's
 * schema (`hospital-cs/src/Hospital.Data/Schema/hms-schema.sql`) is kept
 * verbatim against this one and must gain all three columns, or a push
 * carrying them meets a branch table that has no such column.
 *
 * ────────────────────────────────────────────────────────────────────────────
 * ADDITIVE ONLY — SAFE FOR `hospital:schema --apply`
 * ────────────────────────────────────────────────────────────────────────────
 *
 * Guarded by hasTable/hasColumn. It adds what is missing, drops nothing and
 * rewrites no row. Deployment order is the usual one: apply the schema first,
 * then the code that writes these columns.
 */
return new class implements MigrationInterface {

    public function up(SchemaBuilderInterface $schema): void
    {
        if (!$schema->hasTable('hms_visits')) {
            return;
        }

        // Worked out BEFORE the closure, and the closure is only opened when
        // there is something to add. `hasColumn()` asks the database, and an
        // ALTER built from an empty blueprint is not a statement any driver
        // accepts — so a second run of this migration must reach neither.
        $missing = array_values(array_filter(
            ['consultation_service_id', 'consultation_fee', 'fee_required'],
            static fn(string $column): bool => !$schema->hasColumn('hms_visits', $column),
        ));

        if ($missing === []) {
            return;
        }

        $schema->table('hms_visits', static function (Blueprint $table) use ($missing): void {
            if (\in_array('consultation_service_id', $missing, true)) {
                $table->char('consultation_service_id', 36)->nullable();
            }

            if (\in_array('consultation_fee', $missing, true)) {
                $table->unsignedBigInteger('consultation_fee')->default(0);
            }

            if (\in_array('fee_required', $missing, true)) {
                $table->boolean('fee_required')->default(false);
            }
        });
    }

    public function down(SchemaBuilderInterface $schema): void
    {
        if (!$schema->hasTable('hms_visits')) {
            return;
        }

        $present = array_values(array_filter(
            ['fee_required', 'consultation_fee', 'consultation_service_id'],
            static fn(string $column): bool => $schema->hasColumn('hms_visits', $column),
        ));

        if ($present === []) {
            return;
        }

        $schema->table('hms_visits', static function (Blueprint $table) use ($present): void {
            foreach ($present as $column) {
                $table->dropColumn($column);
            }
        });
    }
};
