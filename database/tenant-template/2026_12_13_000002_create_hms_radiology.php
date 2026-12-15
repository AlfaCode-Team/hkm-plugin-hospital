<?php

declare(strict_types=1);

use AlfaCode\LetMigrate\Contract\MigrationInterface;
use AlfaCode\LetMigrate\Schema\Blueprint;

/**
 * Imaging: the modality list, the request, the study and the report.
 *
 * NO PACS. No DICOM, no image storage, no viewer. What is recorded is the
 * request, the performance and the written report, because that is the part a
 * hospital bills for and a clinician reads.
 *
 * PRICE. A study's price is NOT a column here. Each modality owns a row of
 * `hms_services` (the catalogue every other charge is priced from), so the price
 * has one home, gets the same price history as every other catalogue item, and
 * bills as a service line. `hms_imaging_modalities` holds the imaging-specific
 * attributes only.
 *
 * AMENDMENT. A report is written once. A correction voids it and writes the next
 * `version` beside it, so the first report stays readable with who wrote it and
 * when (the lab's rule for corrected results, FR-9.8 applied to clinical data).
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

        // SHARED setup data: the machines and studies a branch offers. The
        // price and the display name live on the linked hms_services row.
        $schema->create('hms_imaging_modalities', function (Blueprint $table) use ($common) {
            $table->uuid('id');
            $table->char('service_id', 36);                 // hms_services.id — the price and the name
            $table->string('code', 16);                     // CXR, USS-ABD, CT-HEAD; unique per branch
            $table->string('modality_type', 16);            // xray | ultrasound | ct | mri | echo | mammography | fluoroscopy
            $table->string('body_region', 64)->nullable();
            $table->text('preparation')->nullable();        // "fast 6 hours", "full bladder"
            $table->boolean('is_active')->default(true);
            $common($table);

            $table->index(['service_id'], 'idx_hms_imaging_mod_service');
            $table->index(['branch_id', 'is_active'], 'idx_hms_imaging_mod_active');
            $table->index(['branch_id', 'rev'], 'idx_hms_imaging_mod_rev');
        });

        // TRANSACTIONAL: a request raised at one branch, worked at that branch.
        $schema->create('hms_imaging_orders', function (Blueprint $table) use ($common) {
            $table->uuid('id');
            $table->char('visit_id', 36);
            $table->char('patient_id', 36);
            $table->char('modality_id', 36);
            // Snapshots, as the lab's test_name is: renaming the study or
            // changing its modality tomorrow must not change what this request says.
            $table->string('study_name', 160);
            $table->string('modality_type', 16);
            // Why the clinician wants it. Mandatory: an unindicated scan is the
            // request a radiographer turns back.
            $table->string('clinical_indication', 500);
            $table->string('urgency', 16)->default('routine');    // routine | urgent | stat
            // requested -> scheduled -> performed -> reported; cancelled before performance.
            $table->string('status', 16)->default('requested');
            $table->char('requested_by', 36)->nullable();
            $table->dateTime('requested_at');
            $table->dateTime('scheduled_at')->nullable();
            $table->char('performed_by', 36)->nullable();
            $table->dateTime('performed_at')->nullable();
            $table->string('notes', 500)->nullable();             // technical notes from the scan
            $table->char('cancelled_by', 36)->nullable();
            $table->dateTime('cancelled_at')->nullable();
            $table->string('cancel_reason', 255)->nullable();
            $common($table);

            $table->index(['branch_id', 'status', 'requested_at'], 'idx_hms_imaging_queue');
            $table->index(['visit_id'], 'idx_hms_imaging_visit');
            $table->index(['branch_id', 'rev'], 'idx_hms_imaging_rev');
        });

        // TRANSACTIONAL: one row per report version. The live one is is_voided = 0;
        // superseded versions are voided with a reason and kept.
        $schema->create('hms_imaging_reports', function (Blueprint $table) use ($common) {
            $table->uuid('id');
            $table->char('order_id', 36);
            $table->unsignedInteger('version')->default(1);
            $table->text('findings');                         // what is seen
            $table->text('impression');                       // what it means — a separate box, by design
            $table->text('recommendation')->nullable();
            $table->string('amendment_reason', 255)->nullable();  // set on version > 1
            $table->char('reported_by', 36)->nullable();
            $table->dateTime('reported_at');
            $common($table);

            $table->index(['order_id', 'version'], 'idx_hms_imaging_report_order');
            $table->index(['branch_id', 'rev'], 'idx_hms_imaging_report_rev');
        });
    }

    public function down($schema): void
    {
        foreach ([
            'hms_imaging_reports', 'hms_imaging_orders', 'hms_imaging_modalities',
        ] as $table) {
            $schema->dropIfExists($table);
        }
    }
};
