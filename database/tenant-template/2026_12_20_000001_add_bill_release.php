<?php

declare(strict_types=1);

use AlfaCode\LetMigrate\Contract\MigrationInterface;
use AlfaCode\LetMigrate\Contract\SchemaBuilderInterface;
use AlfaCode\LetMigrate\Schema\Blueprint;

/**
 * A bill that may be worked on before it is paid off, and on whose authority.
 *
 * ────────────────────────────────────────────────────────────────────────────
 * WHAT WAS WRONG WITH WAITING FOR ZERO
 * ────────────────────────────────────────────────────────────────────────────
 *
 * "Let a patient pay part of a bill now and the rest later. The bill stays open
 * with the balance owing and who owes it. The lab, pharmacy or nurse should be
 * released once a set deposit is paid, or when an administrator approves it.
 * Today they are released only when the whole bill reaches zero."
 *
 * Part payment itself already worked: `BillingService::pay()` takes any amount
 * up to the balance, `recalculate()` derives `paid` and `balance` from the
 * payments rather than incrementing them, and `status` already has `partial` in
 * its vocabulary. What did not work is what a part payment is FOR. Two places
 * asked "is the balance zero" and refused everything until it was:
 *
 *   `PharmacyService::dispense()`   402, "Send the patient to the cashier"
 *   `LabService::isPaid()`          the release gate on a specimen
 *
 * So a patient who paid 30,000 of a 50,000 bill had paid for nothing: the
 * malaria slide was not run, the medicines were not handed over, and the money
 * sat against a bill that released no work. A hospital that takes a deposit and
 * treats is the normal case; one that treats only on a zero balance is a
 * hospital with a queue of people who cannot pay today and will not be seen.
 *
 * ────────────────────────────────────────────────────────────────────────────
 * THE DEPOSIT IS A SETTING; THE APPROVAL IS A ROW
 * ────────────────────────────────────────────────────────────────────────────
 *
 * Those are two different kinds of fact and only one of them belongs here.
 *
 * "Once a set deposit is paid" is a standing rule of the hospital — the same
 * fraction for everybody, changed by whoever runs the place, with no row of its
 * own. That is `hospital.deposit_release_percent`, a SETTING, and it needs no
 * column: `paid`, `total` and a percentage answer it on every read.
 *
 * "When an administrator approves it" is a DECISION about one bill, taken by a
 * named person, for a reason, at a moment — an exception to the standing rule
 * and therefore exactly the thing that must be written down. Three columns:
 * when, who, and why.
 *
 * ────────────────────────────────────────────────────────────────────────────
 * NULL IS THE NORMAL CASE, AND `released_at` IS AN INSTANT
 * ────────────────────────────────────────────────────────────────────────────
 *
 * Almost every bill ever raised will carry null in all three. They are nullable
 * rather than defaulted for the reason `extended_until` is: a default would
 * make every bill in the database assert a decision nobody took, and there
 * would be no way to tell a bill an administrator released from one nobody
 * looked at.
 *
 * `released_at` is a DATETIME rather than a boolean for the same reason the
 * shift extension is: the hospital may change its deposit percentage next
 * month, and that must not retrospectively rewrite what a supervisor authorised
 * last Tuesday. The instant is the decision, and the reason beside it is what
 * an auditor asks for.
 *
 * ────────────────────────────────────────────────────────────────────────────
 * NO INDEX
 * ────────────────────────────────────────────────────────────────────────────
 *
 * Every read of these is already holding the bill — the gates look up one bill
 * by its visit and then ask. Nothing lists bills BY release, and an index over
 * a column that is null on all but a handful of rows would not be chosen by any
 * planner.
 *
 * ────────────────────────────────────────────────────────────────────────────
 * `hms_bills` SYNCS
 * ────────────────────────────────────────────────────────────────────────────
 *
 * It is in {@see \Plugins\Hospital\Infrastructure\Persistence\SyncCatalogue}, so
 * the offline branch node holds the same table and its schema
 * (`hospital-cs/src/Hospital.Data/Schema/hms-schema.sql`) must gain all three
 * columns, or a push carrying them meets a branch table that has no such
 * column.
 *
 * ────────────────────────────────────────────────────────────────────────────
 * ADDITIVE ONLY — SAFE FOR `hospital:schema --apply`
 * ────────────────────────────────────────────────────────────────────────────
 *
 * Guarded by hasTable/hasColumn. It adds what is missing, drops nothing and
 * rewrites no row. Apply the schema first, then the code that writes these.
 */
return new class implements MigrationInterface {

    private const COLUMNS = ['released_at', 'released_by', 'release_reason'];

    public function up(SchemaBuilderInterface $schema): void
    {
        if (!$schema->hasTable('hms_bills')) {
            return;
        }

        // Worked out BEFORE the closure, and the closure only opened when there
        // is something to add: `hasColumn()` asks the database, and an ALTER
        // built from an empty blueprint is not a statement any driver accepts.
        $missing = array_values(array_filter(
            self::COLUMNS,
            static fn(string $column): bool => !$schema->hasColumn('hms_bills', $column),
        ));

        if ($missing === []) {
            return;
        }

        $schema->table('hms_bills', static function (Blueprint $table) use ($missing): void {
            if (\in_array('released_at', $missing, true)) {
                $table->dateTime('released_at')->nullable();
            }

            if (\in_array('released_by', $missing, true)) {
                $table->char('released_by', 36)->nullable();
            }

            if (\in_array('release_reason', $missing, true)) {
                $table->string('release_reason', 255)->nullable();
            }
        });
    }

    public function down(SchemaBuilderInterface $schema): void
    {
        if (!$schema->hasTable('hms_bills')) {
            return;
        }

        $present = array_values(array_filter(
            array_reverse(self::COLUMNS),
            static fn(string $column): bool => $schema->hasColumn('hms_bills', $column),
        ));

        if ($present === []) {
            return;
        }

        $schema->table('hms_bills', static function (Blueprint $table) use ($present): void {
            foreach ($present as $column) {
                $table->dropColumn($column);
            }
        });
    }
};
