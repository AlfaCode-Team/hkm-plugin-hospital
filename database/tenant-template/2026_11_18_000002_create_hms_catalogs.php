<?php

declare(strict_types=1);

use AlfaCode\LetMigrate\Contract\MigrationInterface;
use AlfaCode\LetMigrate\Schema\Blueprint;

/**
 * SRS 5.6 — the four catalogs the hospital fills in before go-live, and the
 * price history behind them.
 *
 * FR-6.5: "Every catalog item can be edited, deactivated (not deleted) and has
 * a price history." Deactivated rather than deleted because a lab test removed
 * from the catalogue is still named on last month's bills, and a price history
 * because the profit report (8.2) compares what a medicine sold for against
 * what it cost on the day — not against today's cost.
 *
 * The bill does NOT read these tables when it is printed. `hms_bill_items`
 * snapshots description and unit price at the moment of sale (6.2, "Snapshot of
 * price at sale time"), so raising a price tomorrow cannot change what a
 * receipt printed today says.
 */
return new class implements MigrationInterface {

    public function up($schema): void
    {
        $common = static function (Blueprint $table): void {
            $table->char('branch_id', 36)->nullable();
            $table->unsignedBigInteger('rev')->default(0);
            $table->string('device_id', 64)->nullable();
            $table->boolean('is_voided')->default(false);
            $table->string('void_reason', 255)->nullable();
            $table->char('voided_by', 36)->nullable();
            $table->dateTime('voided_at')->nullable();
            $table->dateTime('created_at');
            $table->char('created_by', 36)->nullable();
            $table->dateTime('updated_at');
            $table->char('updated_by', 36)->nullable();
        };

        // FR-6.4: registration, general consultation, specialist consultation,
        // admission "and others" — so `type` is a free label, not an enum.
        $schema->create('hms_services', function (Blueprint $table) use ($common) {
            $table->uuid('id');
            $table->string('name', 160);
            $table->string('service_type', 48)->nullable();
            $table->unsignedBigInteger('price')->default(0);
            $table->string('notes', 255)->nullable();
            $table->boolean('is_active')->default(true);
            $common($table);

            $table->index(['branch_id', 'rev'], 'idx_hms_service_rev');
            $table->index(['branch_id', 'is_active'], 'idx_hms_service_active');
        });

        // FR-6.1: "name, strength/form (for example Paracetamol 500mg tablet),
        // category, unit of sale (tablet, strip, bottle, vial), buying price,
        // selling price, reorder level."
        //
        // FR-7.7 puts expiry dates, batch numbers and purchase orders out of
        // scope for v1 — so there is deliberately no batch table here. The
        // movement log (next migration) is per medicine, and adding batches
        // later means a column on the movement, not a reshape of this one.
        $schema->create('hms_medicines', function (Blueprint $table) use ($common) {
            $table->uuid('id');
            $table->string('name', 160);
            $table->string('form', 48)->nullable();        // tablet, syrup, injection
            $table->string('strength', 48)->nullable();    // 500mg
            $table->string('category', 64)->nullable();
            $table->string('unit', 32);                    // tablet | strip | bottle | vial
            $table->unsignedBigInteger('buy_price')->default(0);
            $table->unsignedBigInteger('sell_price')->default(0);
            $table->unsignedInteger('reorder_level')->default(0);
            $table->boolean('is_active')->default(true);
            $common($table);

            $table->index(['branch_id', 'rev'], 'idx_hms_medicine_rev');
            $table->index(['branch_id', 'is_active'], 'idx_hms_medicine_active');
            // FR-8.2: "fast search by medicine name" is the single most-used
            // query in the building — the POS runs it on every keystroke.
            $table->index(['name'], 'idx_hms_medicine_name');
        });

        // FR-6.2: "test name, price, sample type, result fields with units and
        // normal ranges."
        $schema->create('hms_lab_tests', function (Blueprint $table) use ($common) {
            $table->uuid('id');
            $table->string('name', 160);
            $table->unsignedBigInteger('price')->default(0);
            $table->string('sample_type', 64)->nullable();  // blood, urine, stool
            $table->string('notes', 255)->nullable();
            $table->boolean('is_active')->default(true);
            $common($table);

            $table->index(['branch_id', 'rev'], 'idx_hms_labtest_rev');
            $table->index(['branch_id', 'is_active'], 'idx_hms_labtest_active');
        });

        /**
         * FR-4.3: each test "defines its result fields: numeric (with unit and
         * normal range), text, or positive/negative".
         *
         * A separate table rather than a JSON blob on the test, because a
         * result row points at ONE field (6.2, `lab_result.field_id`) and a
         * blob has no identity to point at. A full blood count has twelve of
         * these; each needs its own value, its own flag and its own line on the
         * printed sheet.
         */
        $schema->create('hms_lab_test_fields', function (Blueprint $table) use ($common) {
            $table->uuid('id');
            $table->char('lab_test_id', 36);
            $table->string('field_name', 120);
            $table->string('unit', 32)->nullable();
            // The bounds are a measurement, not money: decimal, and nullable
            // because a field may have only one side (FR-4.4 "< 200").
            $table->decimal('normal_min', 12, 4)->nullable();
            $table->decimal('normal_max', 12, 4)->nullable();
            $table->string('result_type', 16)->default('numeric');  // numeric | text | boolean
            $table->unsignedInteger('sort_order')->default(0);
            $common($table);

            $table->index(['lab_test_id', 'sort_order'], 'idx_hms_labfield_test');
            $table->index(['branch_id', 'rev'], 'idx_hms_labfield_rev');
        });

        // FR-6.3: "name, price, notes (wound dressing and others)."
        $schema->create('hms_procedures', function (Blueprint $table) use ($common) {
            $table->uuid('id');
            $table->string('name', 160);
            $table->unsignedBigInteger('price')->default(0);
            $table->string('notes', 255)->nullable();
            $table->boolean('is_active')->default(true);
            $common($table);

            $table->index(['branch_id', 'rev'], 'idx_hms_procedure_rev');
            $table->index(['branch_id', 'is_active'], 'idx_hms_procedure_active');
        });

        /**
         * FR-6.5's price history, and 3.4's "audit log of … price changes".
         *
         * Append-only, one row per change, naming the catalogue it belongs to
         * so four catalogues share one history instead of four near-identical
         * tables. `catalog` holds the CatalogKind value; it is written from the
         * enum and never from a request.
         */
        $schema->create('hms_price_history', function (Blueprint $table) use ($common) {
            $table->uuid('id');
            $table->string('catalog', 24);                 // medicines | lab-tests | procedures | services
            $table->char('item_id', 36);
            $table->string('field', 24)->default('price'); // price | sell_price | buy_price
            $table->unsignedBigInteger('old_price')->default(0);
            $table->unsignedBigInteger('new_price')->default(0);
            $table->string('reason', 255)->nullable();
            $table->dateTime('changed_at');
            $table->char('changed_by', 36)->nullable();
            $common($table);

            $table->index(['catalog', 'item_id', 'changed_at'], 'idx_hms_price_item');
            $table->index(['branch_id', 'rev'], 'idx_hms_price_rev');
        });
    }

    public function down($schema): void
    {
        foreach ([
            'hms_price_history', 'hms_procedures', 'hms_lab_test_fields',
            'hms_lab_tests', 'hms_medicines', 'hms_services',
        ] as $table) {
            $schema->dropIfExists($table);
        }
    }
};
