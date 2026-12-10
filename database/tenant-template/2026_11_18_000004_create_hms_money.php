<?php

declare(strict_types=1);

use AlfaCode\LetMigrate\Contract\MigrationInterface;
use AlfaCode\LetMigrate\Schema\Blueprint;

/**
 * SRS 5.7–5.10 — the money and the stock: shifts, bills, payments, debts,
 * the pharmacy POS, the stock movement log and expenditures.
 *
 * TWO DECISIONS RUN THROUGH ALL OF IT
 * -----------------------------------
 * 1. Every amount is an INTEGER of shillings (6.1). A DECIMAL would be
 *    defensible; a FLOAT would not, and a day's takings is thousands of
 *    additions.
 *
 * 2. Nothing stores a running total that could drift. A bill's `total`, `paid`
 *    and `balance` ARE stored — the debtors list (FR-9.5) and the cashier's
 *    screen would otherwise aggregate on every read — but they are always
 *    rewritten as a SUM over the live lines and payments, never incremented.
 *    The sum is the authority; the columns are a cache of it, and 9.4's "every
 *    report gives totals that match a manual count" depends on that order.
 *
 * Stock has no cached column at all (6.2's closing line), because the movement
 * log is also what syncs (SYNC-8) and a cached quantity would have to be
 * reconciled across branches rather than simply added up.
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

        /**
         * 3.3: a cash session. One cashier, one drawer, one float, one count.
         *
         * `business_date` is the date the shift STARTED, which for a night
         * shift is not the calendar date of half the work done on it. Every
         * report that groups by day groups by this column; using created_at
         * would split one night's takings across two days.
         */
        $schema->create('hms_shifts', function (Blueprint $table) use ($common) {
            $table->uuid('id');
            $table->char('user_id', 36);
            $table->string('shift_type', 8);                 // day | night
            $table->date('business_date');
            $table->dateTime('opened_at');
            $table->dateTime('closed_at')->nullable();
            $table->unsignedBigInteger('opening_float')->default(0);
            $table->unsignedBigInteger('counted_cash')->nullable();
            // Frozen at close. Recomputing it later would move the historical
            // difference every time a voided payment changed the sums behind it.
            $table->unsignedBigInteger('expected_cash')->nullable();
            $table->bigInteger('difference')->nullable();     // counted − expected; SIGNED
            $table->string('close_note', 500)->nullable();
            $common($table);

            $table->index(['branch_id', 'business_date', 'shift_type'], 'idx_hms_shift_day');
            $table->index(['user_id', 'closed_at'], 'idx_hms_shift_user');
            $table->index(['branch_id', 'rev'], 'idx_hms_shift_rev');
        });

        /**
         * FR-9.1: "Each visit has one bill that collects all charges."
         *
         * `visit_id` is nullable, and that nullability IS FR-8.1: an
         * over-the-counter medicine sale has a bill and no visit, because the
         * customer is not a patient. 6.2 says the same thing — "nullable for
         * over-the-counter".
         */
        $schema->create('hms_bills', function (Blueprint $table) use ($common) {
            $table->uuid('id');
            $table->string('bill_no', 32);
            $table->char('visit_id', 36)->nullable();
            $table->char('patient_id', 36)->nullable();
            $table->string('patient_name', 200)->nullable();  // snapshot for the receipt
            $table->unsignedBigInteger('total')->default(0);
            $table->unsignedBigInteger('paid')->default(0);
            $table->unsignedBigInteger('balance')->default(0);
            $table->string('status', 16)->default('open');    // open | partial | cleared | voided
            // Set for an over-the-counter sale so the POS reports (FR-8.6) can
            // separate counter trade from a patient's visit bill.
            $table->boolean('is_counter_sale')->default(false);
            $table->char('shift_id', 36)->nullable();         // the shift it was RAISED on
            $table->dateTime('closed_at')->nullable();
            $common($table);

            $table->unique(['branch_id', 'bill_no'], 'uq_hms_bill_no');
            $table->index(['visit_id'], 'idx_hms_bill_visit');
            // The debtors list (FR-9.5) and its ageing: unpaid bills, oldest
            // first.
            $table->index(['branch_id', 'status', 'created_at'], 'idx_hms_bill_status');
            $table->index(['patient_id'], 'idx_hms_bill_patient');
            $table->index(['branch_id', 'rev'], 'idx_hms_bill_rev');
        });

        /**
         * 6.2: "Snapshot of price at sale time."
         *
         * description and unit_price are copied from the catalogue when the
         * line is raised and never read back from it. Raising a price tomorrow
         * cannot change what a receipt printed today says, and the profit
         * report compares against the buy price of the day, held here too.
         */
        $schema->create('hms_bill_items', function (Blueprint $table) use ($common) {
            $table->uuid('id');
            $table->char('bill_id', 36);
            $table->string('item_type', 16);                  // service | lab_test | procedure | medicine
            $table->char('item_id', 36)->nullable();          // the catalogue row, for reports
            $table->char('source_id', 36)->nullable();        // the lab order / procedure order / prescription item
            $table->string('description', 255);
            $table->unsignedInteger('quantity')->default(1);
            $table->unsignedBigInteger('unit_price')->default(0);
            $table->unsignedBigInteger('line_total')->default(0);
            // Only for a medicine line: what it cost us, snapshotted, so the
            // profit summary's "medicine margin (sell minus buy price)" is the
            // margin that actually applied.
            $table->unsignedBigInteger('unit_cost')->default(0);
            $common($table);

            $table->index(['bill_id'], 'idx_hms_billitem_bill');
            $table->index(['item_type', 'item_id'], 'idx_hms_billitem_item');
            $table->index(['source_id'], 'idx_hms_billitem_source');
            $table->index(['branch_id', 'rev'], 'idx_hms_billitem_rev');
        });

        /**
         * FR-9.3, and 6.2's note: "Includes later debt payments."
         *
         * A debt cleared three weeks later is a payment row like any other,
         * stamped with the shift that received it (FR-9.6). That is why the
         * cash reconciliation sums payments by shift rather than by bill date —
         * the money arrived on the later shift, and that drawer has to balance.
         */
        $schema->create('hms_payments', function (Blueprint $table) use ($common) {
            $table->uuid('id');
            $table->string('receipt_no', 32);
            $table->char('bill_id', 36);
            $table->unsignedBigInteger('amount');
            // Cash only in v1 (1.2, FR-9.9). The column exists so mobile money
            // is a value rather than a migration.
            $table->string('method', 16)->default('cash');
            $table->unsignedBigInteger('tendered')->nullable();  // what the patient handed over
            $table->unsignedBigInteger('change_given')->nullable();
            $table->char('shift_id', 36)->nullable();
            $table->char('received_by', 36)->nullable();
            $table->dateTime('paid_at');
            $table->string('note', 255)->nullable();
            $common($table);

            $table->unique(['branch_id', 'receipt_no'], 'uq_hms_receipt_no');
            $table->index(['bill_id'], 'idx_hms_payment_bill');
            $table->index(['shift_id'], 'idx_hms_payment_shift');
            $table->index(['branch_id', 'paid_at'], 'idx_hms_payment_when');
            $table->index(['branch_id', 'rev'], 'idx_hms_payment_rev');
        });

        /**
         * FR-7.1 to FR-7.6, and the only record of stock there is.
         *
         * `quantity` is positive for every type except `adjust`, which is
         * SIGNED because a correction goes both ways (FR-7.5: damage, loss,
         * correction). `ref_id` points at whatever caused it — a bill item for
         * a sale, a voided bill for a restock.
         */
        $schema->create('hms_stock_movements', function (Blueprint $table) use ($common) {
            $table->uuid('id');
            $table->char('medicine_id', 36);
            $table->string('movement_type', 16);              // opening | receive | sale | adjust | void
            $table->bigInteger('quantity');                    // SIGNED: see above
            $table->unsignedBigInteger('unit_cost')->default(0);
            $table->string('supplier', 160)->nullable();       // FR-7.1: "supplier name as text"
            $table->string('reason', 255)->nullable();         // FR-7.5: mandatory on an adjust
            $table->char('ref_id', 36)->nullable();
            $table->string('ref_type', 32)->nullable();
            $table->dateTime('moved_at');
            $table->char('moved_by', 36)->nullable();
            $common($table);

            // On hand is a SUM over this index for one medicine. It is the
            // hottest read in the pharmacy — FR-3.6 runs it while the doctor
            // types a prescription.
            $table->index(['medicine_id', 'is_voided'], 'idx_hms_stock_medicine');
            $table->index(['branch_id', 'moved_at'], 'idx_hms_stock_when');
            $table->index(['movement_type'], 'idx_hms_stock_type');
            $table->index(['branch_id', 'rev'], 'idx_hms_stock_rev');
        });

        /**
         * FR-8.4: "Must let the cashier hold a cart and resume it."
         *
         * A queue forms, somebody has forgotten their money, and the attendant
         * must serve the next person without losing the first one's basket.
         * The lines are a JSON document because a held cart has no accounting
         * meaning — nothing is sold, no stock has moved, and nothing here is
         * ever summed. It becomes rows when it is checked out.
         *
         * `longText`, not `json`: the four supported drivers disagree about
         * what a `json` column validates, and SQL Server has no such type at
         * all. Nothing queries inside it; it is decoded in PHP.
         */
        $schema->create('hms_pos_carts', function (Blueprint $table) use ($common) {
            $table->uuid('id');
            $table->string('label', 120)->nullable();          // "the lady in blue"
            $table->char('held_by', 36);
            $table->char('shift_id', 36)->nullable();
            $table->longText('lines');
            $table->unsignedBigInteger('total')->default(0);
            $table->dateTime('held_at');
            $table->dateTime('resumed_at')->nullable();
            $common($table);

            $table->index(['branch_id', 'held_by', 'resumed_at'], 'idx_hms_cart_open');
        });

        // FR-10.1 to FR-10.3.
        $schema->create('hms_expenses', function (Blueprint $table) use ($common) {
            $table->uuid('id');
            $table->date('spent_on');
            $table->string('category', 24);                    // supplies | utilities | salaries | transport | other
            $table->string('description', 255);
            $table->unsignedBigInteger('amount');
            // FR-10.2: set only when the money came OUT OF THE DRAWER, which
            // is what reduces expected cash at close. An expense paid by bank
            // transfer still belongs in the profit report and must NOT reduce
            // the drawer, so this is nullable rather than always the current
            // shift.
            $table->char('paid_from_shift_id', 36)->nullable();
            $table->char('recorded_by', 36)->nullable();
            $table->dateTime('recorded_at');
            $common($table);

            $table->index(['branch_id', 'spent_on'], 'idx_hms_expense_date');
            $table->index(['category'], 'idx_hms_expense_category');
            $table->index(['paid_from_shift_id'], 'idx_hms_expense_shift');
            $table->index(['branch_id', 'rev'], 'idx_hms_expense_rev');
        });
    }

    public function down($schema): void
    {
        foreach ([
            'hms_expenses', 'hms_pos_carts', 'hms_stock_movements',
            'hms_payments', 'hms_bill_items', 'hms_bills', 'hms_shifts',
        ] as $table) {
            $schema->dropIfExists($table);
        }
    }
};
