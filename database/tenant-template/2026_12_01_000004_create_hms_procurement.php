<?php

declare(strict_types=1);

use AlfaCode\LetMigrate\Contract\MigrationInterface;
use AlfaCode\LetMigrate\Schema\Blueprint;

/**
 * Where the stock comes from, where it is kept, and what state it is in.
 *
 * FR-7.7 put expiry, batches and purchase orders out of scope for v1, and the
 * stock ledger was built on one assumption that made that reasonable: a
 * medicine is a quantity. It is not. A medicine is a set of BATCHES, each with
 * its own expiry and its own cost, kept in one of several STORES.
 *
 * NOTHING HERE REPLACES `hms_stock_movements`.
 * -------------------------------------------
 * 6.2 is still the law: "Stock on hand for a medicine is calculated from
 * stock_movement. Do not store a separately editable quantity." Batches and
 * locations are two new COLUMNS on a movement, not a second ledger. So the
 * existing aggregate still returns the hospital's total, and the same
 * aggregate grouped by batch returns what is left of each delivery.
 *
 * Had this been a `hms_batch_quantities` table that movements updated, there
 * would be two numbers for the same stock and no way to tell which was right
 * the first time they disagreed. That is the mistake FR-7.7 was protecting the
 * v1 against, and it is avoided by adding columns rather than a table.
 *
 * THE TRANSFER IS FOUR-STEP ON PURPOSE
 * ------------------------------------
 * ordered → approved → dispatched → acknowledged. Two of those steps are the
 * whole reason the feature exists: the main store DISPATCHES twenty boxes and
 * the ward ACKNOWLEDGES eighteen, and the two boxes nobody can account for are
 * visible as a discrepancy instead of quietly becoming the ward's problem at
 * the next stock take.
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

        // A supplier IS a vendor. One table, used by the store for deliveries
        // and by the accounts office for bills — because they are the same
        // company, and two tables would mean two sets of bank details, one of
        // which is out of date.
        $schema->create('hms_vendors', function (Blueprint $table) use ($common) {
            $table->uuid('id');
            $table->string('code', 24);
            $table->string('name', 200);
            $table->string('contact_person', 160)->nullable();
            $table->string('phone', 40)->nullable();
            $table->string('email', 160)->nullable();
            $table->string('address', 255)->nullable();
            $table->string('tin', 40)->nullable();
            $table->unsignedInteger('payment_terms_days')->default(30);
            $table->string('bank_name', 120)->nullable();
            $table->string('bank_account', 64)->nullable();
            $table->boolean('is_active')->default(true);
            $table->text('notes')->nullable();
            $common($table);

            $table->unique(['branch_id', 'code'], 'uq_hms_vendor_code');
            $table->index(['branch_id', 'is_active'], 'idx_hms_vendor_active');
            $table->index(['branch_id', 'rev'], 'idx_hms_vendor_rev');
        });

        // Main store, dispensary, theatre, each ward.
        $schema->create('hms_stock_locations', function (Blueprint $table) use ($common) {
            $table->uuid('id');
            $table->string('code', 24);
            $table->string('name', 120);
            // main_store | pharmacy | ward | theatre | lab
            $table->string('location_type', 16)->default('main_store');
            // Where a sale takes stock from when nothing says otherwise. Exactly
            // one per branch, enforced in the service — two would mean the
            // pharmacy sold from whichever the query happened to return first.
            $table->boolean('is_default')->default(false);
            $table->boolean('is_active')->default(true);
            $table->char('ward_id', 36)->nullable();     // when it IS a ward's cupboard
            $table->string('notes', 255)->nullable();
            $common($table);

            $table->unique(['branch_id', 'code'], 'uq_hms_location_code');
            $table->index(['branch_id', 'is_active'], 'idx_hms_location_active');
            $table->index(['branch_id', 'rev'], 'idx_hms_location_rev');
        });

        $schema->create('hms_purchase_orders', function (Blueprint $table) use ($common) {
            $table->uuid('id');
            $table->string('po_no', 32);
            $table->char('vendor_id', 36);
            $table->char('location_id', 36)->nullable();   // where it is to be delivered
            $table->date('ordered_on');
            $table->date('expected_on')->nullable();
            // draft|submitted|approved|part_received|received|cancelled
            $table->string('status', 16)->default('draft');
            $table->unsignedBigInteger('total_amount')->default(0);
            $table->char('approved_by', 36)->nullable();
            $table->dateTime('approved_at')->nullable();
            $table->dateTime('cancelled_at')->nullable();
            $table->string('cancel_reason', 255)->nullable();
            $table->text('notes')->nullable();
            $common($table);

            $table->unique(['branch_id', 'po_no'], 'uq_hms_po_no');
            $table->index(['branch_id', 'status', 'ordered_on'], 'idx_hms_po_queue');
            $table->index(['vendor_id'], 'idx_hms_po_vendor');
            $table->index(['branch_id', 'rev'], 'idx_hms_po_rev');
        });

        $schema->create('hms_purchase_order_items', function (Blueprint $table) use ($common) {
            $table->uuid('id');
            $table->char('purchase_order_id', 36);
            $table->char('medicine_id', 36);
            $table->string('medicine_name', 160);      // snapshot
            $table->unsignedInteger('quantity');
            // Grows as deliveries arrive. A PO is `part_received` while this is
            // between one and `quantity`, which is how a store knows what is
            // still owed without re-reading every delivery note.
            $table->unsignedInteger('received_quantity')->default(0);
            $table->unsignedBigInteger('unit_cost')->default(0);
            $table->string('notes', 255)->nullable();
            $common($table);

            $table->index(['purchase_order_id'], 'idx_hms_poitem_po');
            $table->index(['medicine_id'], 'idx_hms_poitem_medicine');
            $table->index(['branch_id', 'rev'], 'idx_hms_poitem_rev');
        });

        // One delivery of one medicine: its own expiry and its own cost.
        $schema->create('hms_stock_batches', function (Blueprint $table) use ($common) {
            $table->uuid('id');
            $table->char('medicine_id', 36);
            $table->string('batch_no', 64)->nullable();
            $table->date('expires_on')->nullable();
            $table->char('location_id', 36)->nullable();
            $table->char('purchase_order_id', 36)->nullable();
            $table->char('vendor_id', 36)->nullable();
            $table->unsignedInteger('received_quantity')->default(0);
            $table->unsignedBigInteger('unit_cost')->default(0);
            $table->dateTime('received_at');
            $table->char('received_by', 36)->nullable();
            // Set when a batch is pulled from sale: recalled, or found expired
            // at a count. Quarantined stock still EXISTS — it is on the shelf
            // and in the valuation — so it is a flag, not a deletion.
            $table->boolean('is_quarantined')->default(false);
            $table->string('quarantine_reason', 255)->nullable();
            $common($table);

            // The picking query: this medicine, soonest to expire first.
            $table->index(['medicine_id', 'expires_on'], 'idx_hms_batch_fefo');
            $table->index(['branch_id', 'expires_on'], 'idx_hms_batch_expiry');
            $table->index(['location_id'], 'idx_hms_batch_location');
            $table->index(['branch_id', 'rev'], 'idx_hms_batch_rev');
        });

        $schema->create('hms_stock_transfers', function (Blueprint $table) use ($common) {
            $table->uuid('id');
            $table->string('transfer_no', 32);
            $table->char('from_location_id', 36);
            $table->char('to_location_id', 36);
            // ordered|approved|dispatched|acknowledged|cancelled
            $table->string('status', 16)->default('ordered');
            $table->char('requested_by', 36)->nullable();
            $table->dateTime('requested_at');
            $table->char('approved_by', 36)->nullable();
            $table->dateTime('approved_at')->nullable();
            $table->char('dispatched_by', 36)->nullable();
            $table->dateTime('dispatched_at')->nullable();
            $table->char('acknowledged_by', 36)->nullable();
            $table->dateTime('acknowledged_at')->nullable();
            $table->dateTime('cancelled_at')->nullable();
            $table->string('cancel_reason', 255)->nullable();
            // True when what arrived did not match what was sent. The whole
            // reason the four steps exist.
            $table->boolean('has_discrepancy')->default(false);
            $table->text('notes')->nullable();
            $common($table);

            $table->unique(['branch_id', 'transfer_no'], 'uq_hms_transfer_no');
            $table->index(['branch_id', 'status', 'requested_at'], 'idx_hms_transfer_queue');
            $table->index(['from_location_id'], 'idx_hms_transfer_from');
            $table->index(['to_location_id'], 'idx_hms_transfer_to');
            $table->index(['branch_id', 'rev'], 'idx_hms_transfer_rev');
        });

        $schema->create('hms_stock_transfer_items', function (Blueprint $table) use ($common) {
            $table->uuid('id');
            $table->char('stock_transfer_id', 36);
            $table->char('medicine_id', 36);
            $table->string('medicine_name', 160);
            $table->char('batch_id', 36)->nullable();
            // THREE quantities, and the gaps between them are the point:
            // asked for, actually sent, actually received.
            $table->unsignedInteger('requested_quantity');
            $table->unsignedInteger('issued_quantity')->default(0);
            $table->unsignedInteger('received_quantity')->default(0);
            $table->string('notes', 255)->nullable();
            $common($table);

            $table->index(['stock_transfer_id'], 'idx_hms_transferitem_transfer');
            $table->index(['medicine_id'], 'idx_hms_transferitem_medicine');
            $table->index(['branch_id', 'rev'], 'idx_hms_transferitem_rev');
        });

        $schema->create('hms_stock_counts', function (Blueprint $table) use ($common) {
            $table->uuid('id');
            $table->string('count_no', 32);
            $table->char('location_id', 36)->nullable();
            // open|counted|approved|cancelled. Adjustments are posted at
            // APPROVED and not before — a count in progress is a worksheet,
            // and posting from it would move stock on a half-finished number.
            $table->string('status', 16)->default('open');
            $table->dateTime('started_at');
            $table->char('started_by', 36)->nullable();
            $table->dateTime('counted_at')->nullable();
            $table->dateTime('approved_at')->nullable();
            $table->char('approved_by', 36)->nullable();
            $table->unsignedInteger('line_count')->default(0);
            $table->integer('variance_quantity')->default(0);
            $table->bigInteger('variance_value')->default(0);
            $table->text('notes')->nullable();
            $common($table);

            $table->unique(['branch_id', 'count_no'], 'uq_hms_count_no');
            $table->index(['branch_id', 'status', 'started_at'], 'idx_hms_count_queue');
            $table->index(['branch_id', 'rev'], 'idx_hms_count_rev');
        });

        $schema->create('hms_stock_count_items', function (Blueprint $table) use ($common) {
            $table->uuid('id');
            $table->char('stock_count_id', 36);
            $table->char('medicine_id', 36);
            $table->string('medicine_name', 160);
            // What the system believed AT THE MOMENT OF COUNTING, frozen. A
            // variance recomputed later against today's figure would change
            // every time somebody made a sale, and the count would never
            // reconcile to anything.
            $table->integer('system_quantity')->default(0);
            $table->integer('counted_quantity')->default(0);
            $table->integer('variance')->default(0);
            $table->unsignedBigInteger('unit_cost')->default(0);
            $table->string('reason', 255)->nullable();
            $table->char('counted_by', 36)->nullable();
            $table->dateTime('counted_at')->nullable();
            $common($table);

            $table->index(['stock_count_id'], 'idx_hms_countitem_count');
            $table->index(['medicine_id'], 'idx_hms_countitem_medicine');
            $table->index(['branch_id', 'rev'], 'idx_hms_countitem_rev');
        });

        // The movement learns where and which batch. Both nullable, so every
        // movement already recorded stays exactly what it is: stock in the one
        // place the hospital had before it had more than one.
        $schema->table('hms_stock_movements', function (Blueprint $table) {
            $table->char('location_id', 36)->nullable();
            $table->char('batch_id', 36)->nullable();
        });

        // The medicine learns which vendor usually supplies it, so a purchase
        // order can be drafted from the low-stock list in one step.
        $schema->table('hms_medicines', function (Blueprint $table) {
            $table->char('default_vendor_id', 36)->nullable();
            $table->boolean('track_batches')->default(false);
        });
    }

    public function down($schema): void
    {
        $schema->table('hms_medicines', function (Blueprint $table) {
            $table->dropColumn('default_vendor_id');
            $table->dropColumn('track_batches');
        });

        $schema->table('hms_stock_movements', function (Blueprint $table) {
            $table->dropColumn('location_id');
            $table->dropColumn('batch_id');
        });

        foreach ([
            'hms_stock_count_items', 'hms_stock_counts',
            'hms_stock_transfer_items', 'hms_stock_transfers',
            'hms_stock_batches',
            'hms_purchase_order_items', 'hms_purchase_orders',
            'hms_stock_locations', 'hms_vendors',
        ] as $table) {
            $schema->dropIfExists($table);
        }
    }
};
