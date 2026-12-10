<?php

declare(strict_types=1);

use AlfaCode\LetMigrate\Contract\MigrationInterface;
use AlfaCode\LetMigrate\Schema\Blueprint;

/**
 * Three small domains that share nothing except being small.
 *
 * PACKAGES — paying up front for a course of care.
 * ------------------------------------------------
 * "Four antenatal visits and a delivery for 600,000." The money arrives on day
 * one and the care is consumed over months, so the thing that has to be right
 * is the BALANCE: what is left of the package when the patient walks in.
 *
 * That balance is `quantity − used`, counted from `hms_patient_package_usage`
 * rows — the same decision 6.2 makes for stock, for the same reason. A column
 * somebody decrements is a column that can disagree with the visits that
 * actually happened, and the patient is the one who finds out.
 *
 * COMMUNICATIONS — the staff messenger, the notice board, and SMS.
 * ----------------------------------------------------------------
 * 5.12 said "in-app only, no SMS, no email, so there is no running cost", and
 * that remains the default. `hms_sms_messages` is a QUEUE, not a sender: rows
 * sit in it until something with a gateway and credit picks them up, and a
 * hospital that never configures one simply accumulates nothing, because
 * nothing is queued unless the sending is switched on.
 *
 * ASSETS — the generator, the autoclave, the ultrasound.
 * ------------------------------------------------------
 * Not stock. Stock is consumed and counted; an asset is owned, serviced, and
 * eventually breaks on a Friday night. The useful question is "what is due for
 * service", which is a date on a row.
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

        // ── Packages ─────────────────────────────────────────────────────────

        $schema->create('hms_packages', function (Blueprint $table) use ($common) {
            $table->uuid('id');
            $table->string('code', 24);
            $table->string('name', 160);
            $table->text('description')->nullable();
            $table->unsignedBigInteger('price')->default(0);
            // How long it stays usable. Zero means for ever, which is what a
            // dental package sold as "five cleanings, no expiry" needs.
            $table->unsignedInteger('validity_days')->default(0);
            $table->boolean('is_active')->default(true);
            $common($table);

            $table->unique(['branch_id', 'code'], 'uq_hms_package_code');
            $table->index(['branch_id', 'is_active'], 'idx_hms_package_active');
            $table->index(['branch_id', 'rev'], 'idx_hms_package_rev');
        });

        $schema->create('hms_package_items', function (Blueprint $table) use ($common) {
            $table->uuid('id');
            $table->char('package_id', 36);
            // service | lab_test | procedure | medicine — the four BillItemType
            // kinds, because a package is a pre-paid bill.
            $table->string('item_type', 16);
            $table->char('item_id', 36);
            $table->string('description', 255);
            $table->unsignedInteger('quantity')->default(1);
            $common($table);

            $table->index(['package_id'], 'idx_hms_packageitem_package');
            $table->index(['item_type', 'item_id'], 'idx_hms_packageitem_item');
            $table->index(['branch_id', 'rev'], 'idx_hms_packageitem_rev');
        });

        $schema->create('hms_patient_packages', function (Blueprint $table) use ($common) {
            $table->uuid('id');
            $table->char('patient_id', 36);
            $table->char('package_id', 36);
            $table->string('package_name', 160);   // snapshot
            // The bill the patient paid it on, so a refund can find it.
            $table->char('bill_id', 36)->nullable();
            $table->unsignedBigInteger('price')->default(0);
            $table->dateTime('purchased_at');
            $table->date('expires_on')->nullable();
            // active | exhausted | expired | exited
            $table->string('status', 16)->default('active');
            // "Package Exit" in the system this replaces: the patient stops
            // mid-course and whatever is left is settled.
            $table->dateTime('exited_at')->nullable();
            $table->string('exit_reason', 255)->nullable();
            $common($table);

            $table->index(['patient_id', 'status'], 'idx_hms_patientpkg_patient');
            $table->index(['branch_id', 'status'], 'idx_hms_patientpkg_status');
            $table->index(['branch_id', 'rev'], 'idx_hms_patientpkg_rev');
        });

        // One row per thing actually consumed. The balance is counted from
        // these — see the class note.
        $schema->create('hms_patient_package_usage', function (Blueprint $table) use ($common) {
            $table->uuid('id');
            $table->char('patient_package_id', 36);
            $table->char('visit_id', 36)->nullable();
            $table->string('item_type', 16);
            $table->char('item_id', 36);
            $table->string('description', 255);
            $table->unsignedInteger('quantity')->default(1);
            $table->dateTime('used_at');
            $table->char('used_by', 36)->nullable();
            $common($table);

            $table->index(['patient_package_id'], 'idx_hms_pkgusage_package');
            $table->index(['visit_id'], 'idx_hms_pkgusage_visit');
            $table->index(['branch_id', 'rev'], 'idx_hms_pkgusage_rev');
        });

        // ── Communications ───────────────────────────────────────────────────

        $schema->create('hms_messages', function (Blueprint $table) use ($common) {
            $table->uuid('id');
            $table->char('from_user_id', 36)->nullable();
            $table->string('from_name', 160)->nullable();
            // EITHER a person or a whole role — a broadcast to "every nurse"
            // is one row, not forty.
            $table->char('to_user_id', 36)->nullable();
            $table->string('to_role', 24)->nullable();
            $table->string('subject', 200)->nullable();
            $table->text('body');
            $table->dateTime('sent_at');
            // Per RECIPIENT would need a second table; this is the sender's
            // copy and a role broadcast is read-tracked per user in
            // hms_message_reads.
            $table->boolean('is_broadcast')->default(false);
            $common($table);

            $table->index(['to_user_id', 'sent_at'], 'idx_hms_message_inbox');
            $table->index(['to_role', 'sent_at'], 'idx_hms_message_role');
            $table->index(['from_user_id', 'sent_at'], 'idx_hms_message_outbox');
            $table->index(['branch_id', 'rev'], 'idx_hms_message_rev');
        });

        // Who has read what. Separate, because a broadcast to eight nurses is
        // one message and eight independent answers to "have you read it".
        $schema->create('hms_message_reads', function (Blueprint $table) use ($common) {
            $table->uuid('id');
            $table->char('message_id', 36);
            $table->char('user_id', 36);
            $table->dateTime('read_at');
            $common($table);

            $table->unique(['message_id', 'user_id'], 'uq_hms_message_read');
            $table->index(['user_id'], 'idx_hms_messageread_user');
            $table->index(['branch_id', 'rev'], 'idx_hms_messageread_rev');
        });

        $schema->create('hms_notices', function (Blueprint $table) use ($common) {
            $table->uuid('id');
            $table->string('title', 200);
            $table->text('body');
            $table->char('posted_by', 36)->nullable();
            $table->string('posted_by_name', 160)->nullable();
            $table->dateTime('posted_at');
            // Null means it stays up. A notice board nobody prunes is a notice
            // board nobody reads, so most of these should have one.
            $table->date('expires_on')->nullable();
            $table->string('audience_role', 24)->nullable();   // null = everybody
            $table->boolean('is_pinned')->default(false);
            $common($table);

            $table->index(['branch_id', 'posted_at'], 'idx_hms_notice_board');
            $table->index(['branch_id', 'expires_on'], 'idx_hms_notice_expiry');
            $table->index(['branch_id', 'rev'], 'idx_hms_notice_rev');
        });

        $schema->create('hms_reminders', function (Blueprint $table) use ($common) {
            $table->uuid('id');
            $table->char('user_id', 36);
            $table->string('title', 200);
            $table->text('body')->nullable();
            $table->dateTime('remind_at');
            $table->dateTime('done_at')->nullable();
            // What it is about, so a reminder can open the thing it concerns.
            $table->string('entity', 48)->nullable();
            $table->char('entity_id', 36)->nullable();
            $common($table);

            $table->index(['user_id', 'remind_at'], 'idx_hms_reminder_due');
            $table->index(['branch_id', 'rev'], 'idx_hms_reminder_rev');
        });

        // A QUEUE, not a sender. See the class note.
        $schema->create('hms_sms_messages', function (Blueprint $table) use ($common) {
            $table->uuid('id');
            $table->string('to_phone', 40);
            $table->char('patient_id', 36)->nullable();
            $table->text('body');
            // appointment_reminder | followup | result_ready | balance | manual
            $table->string('kind', 32)->default('manual');
            // queued | sent | failed | cancelled
            $table->string('status', 16)->default('queued');
            $table->dateTime('queued_at');
            $table->dateTime('send_after')->nullable();   // a reminder for tomorrow
            $table->dateTime('sent_at')->nullable();
            $table->unsignedInteger('attempts')->default(0);
            $table->string('provider_ref', 120)->nullable();
            $table->string('error', 500)->nullable();
            $table->char('entity_id', 36)->nullable();
            $common($table);

            // What a sender picks up: queued, due, oldest first.
            $table->index(['branch_id', 'status', 'send_after'], 'idx_hms_sms_queue');
            $table->index(['patient_id'], 'idx_hms_sms_patient');
            $table->index(['branch_id', 'rev'], 'idx_hms_sms_rev');
        });

        // ── Assets ───────────────────────────────────────────────────────────

        $schema->create('hms_assets', function (Blueprint $table) use ($common) {
            $table->uuid('id');
            $table->string('asset_no', 32);
            $table->string('name', 200);
            $table->string('category', 64)->nullable();
            $table->string('serial_no', 120)->nullable();
            $table->string('location', 160)->nullable();
            $table->char('vendor_id', 36)->nullable();
            $table->date('purchased_on')->nullable();
            $table->unsignedBigInteger('purchase_cost')->default(0);
            $table->date('warranty_until')->nullable();
            // in_service | under_repair | retired | lost
            $table->string('status', 16)->default('in_service');
            $table->char('assigned_to', 36)->nullable();
            // Every how many days. Zero means it is not on a schedule.
            $table->unsignedInteger('service_interval_days')->default(0);
            // Denormalised from the service history so "what is due" is an
            // indexed read and not an aggregate per asset. Recomputed whenever
            // a service is recorded, which is the only time it can change.
            $table->date('next_service_on')->nullable();
            $table->text('notes')->nullable();
            $common($table);

            $table->unique(['branch_id', 'asset_no'], 'uq_hms_asset_no');
            // The service-due list.
            $table->index(['branch_id', 'next_service_on'], 'idx_hms_asset_due');
            $table->index(['branch_id', 'status'], 'idx_hms_asset_status');
            $table->index(['branch_id', 'rev'], 'idx_hms_asset_rev');
        });

        $schema->create('hms_asset_services', function (Blueprint $table) use ($common) {
            $table->uuid('id');
            $table->char('asset_id', 36);
            // routine | repair | calibration | inspection
            $table->string('service_type', 24)->default('routine');
            $table->date('performed_on');
            $table->char('performed_by', 36)->nullable();
            $table->string('provider', 160)->nullable();     // the outside engineer
            $table->unsignedBigInteger('cost')->default(0);
            $table->text('notes')->nullable();
            $table->date('next_due_on')->nullable();
            $common($table);

            $table->index(['asset_id', 'performed_on'], 'idx_hms_assetservice_asset');
            $table->index(['branch_id', 'rev'], 'idx_hms_assetservice_rev');
        });
    }

    public function down($schema): void
    {
        foreach ([
            'hms_asset_services', 'hms_assets',
            'hms_sms_messages', 'hms_reminders', 'hms_notices',
            'hms_message_reads', 'hms_messages',
            'hms_patient_package_usage', 'hms_patient_packages',
            'hms_package_items', 'hms_packages',
        ] as $table) {
            $schema->dropIfExists($table);
        }
    }
};
