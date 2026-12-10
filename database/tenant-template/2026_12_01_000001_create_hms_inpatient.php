<?php

declare(strict_types=1);

use AlfaCode\LetMigrate\Contract\MigrationInterface;
use AlfaCode\LetMigrate\Schema\Blueprint;

/**
 * The ward: admissions, beds, nursing rounds and the medication record.
 *
 * SRS 4.3 stored `admitted_at` and `discharged_at` on the visit and said "no
 * beds in v1, but the dates are stored so a ward module can be added". This is
 * that module, and it keeps the promise literally: `hms_visits` is untouched,
 * an admission POINTS AT a visit, and a deployment that never admits anybody
 * carries six empty tables and behaves exactly as it did before.
 *
 * WHY THE BED IS NOT A COLUMN ON THE ADMISSION
 * --------------------------------------------
 * It is, for "where is this patient now" — and `hms_bed_assignments` holds how
 * they got there. A patient moves: general ward to private, private to HDU,
 * HDU back again, and every move changes the daily rate from that moment. A
 * single `bed_id` would answer "where is Mr Okello" correctly and "what does he
 * owe" wrongly, and the second question is the one asked at discharge.
 *
 * So the assignment rows are the billing record and the bed column is the
 * index. {@see \Plugins\Hospital\Domain\Services\StayCalculator} prices the
 * assignments; nothing prices the column.
 *
 * WHY A BED HAS NO `is_occupied`
 * -------------------------------
 * Occupancy is `SELECT ... WHERE to_at IS NULL`, for the same reason stock on
 * hand is a SUM (6.2): a flag is a second place to record where a patient is,
 * and the first time the two disagree somebody is discharged from a bed the
 * board still shows full. `status` here is about the BED — clean, broken,
 * reserved — which no assignment can tell you.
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

        $schema->create('hms_wards', function (Blueprint $table) use ($common) {
            $table->uuid('id');
            $table->string('code', 24);
            $table->string('name', 120);
            // general | private | maternity | paediatric | hdu | icu | isolation
            $table->string('ward_type', 24)->default('general');
            // '' = mixed. A maternity ward that accepted men would be a bug
            // discovered by a family, not by a test.
            $table->string('sex_policy', 12)->nullable();
            $table->string('floor', 32)->nullable();
            // The ward's default, copied onto a bed that does not set its own.
            $table->unsignedBigInteger('daily_rate')->default(0);
            $table->boolean('is_active')->default(true);
            $table->text('notes')->nullable();
            $common($table);

            $table->unique(['branch_id', 'code'], 'uq_hms_ward_code');
            $table->index(['branch_id', 'rev'], 'idx_hms_ward_rev');
            $table->index(['branch_id', 'is_active'], 'idx_hms_ward_active');
        });

        $schema->create('hms_beds', function (Blueprint $table) use ($common) {
            $table->uuid('id');
            $table->char('ward_id', 36);
            $table->string('bed_no', 24);
            // available | cleaning | maintenance | reserved. NOT 'occupied' —
            // see the class note: occupancy is an open assignment, not a flag.
            $table->string('status', 16)->default('available');
            // Nullable, not zero: zero is a free bed, and "inherits the ward's
            // rate" and "costs nothing" are different facts about a bed.
            $table->unsignedBigInteger('daily_rate')->nullable();
            $table->boolean('is_active')->default(true);
            $table->string('notes', 255)->nullable();
            $common($table);

            $table->unique(['branch_id', 'ward_id', 'bed_no'], 'uq_hms_bed_no');
            $table->index(['branch_id', 'rev'], 'idx_hms_bed_rev');
            $table->index(['ward_id', 'is_active'], 'idx_hms_bed_ward');
        });

        $schema->create('hms_admissions', function (Blueprint $table) use ($common) {
            $table->uuid('id');
            $table->string('admission_no', 32);
            $table->char('visit_id', 36);
            $table->char('patient_id', 36);
            // Where the patient is NOW. The assignment rows are the history.
            $table->char('ward_id', 36)->nullable();
            $table->char('bed_id', 36)->nullable();
            $table->char('admitting_doctor_id', 36)->nullable();
            $table->char('attending_doctor_id', 36)->nullable();
            $table->dateTime('admitted_at');
            $table->char('admitted_by', 36)->nullable();
            $table->text('admission_reason')->nullable();
            // What reception promised the family, and what "Over Stay
            // Admissions" measures against.
            $table->unsignedInteger('expected_days')->nullable();
            $table->date('expected_discharge_on')->nullable();
            // admitted | discharged | absconded | transferred | died
            $table->string('status', 16)->default('admitted');
            $table->dateTime('discharged_at')->nullable();
            $table->char('discharged_by', 36)->nullable();
            // home | referred | absconded | died | against_advice
            $table->string('discharge_type', 24)->nullable();
            $table->text('discharge_notes')->nullable();
            // Set when the stay is charged, so discharging twice — a double
            // click, a retried request — cannot bill the bed twice.
            $table->dateTime('charged_at')->nullable();
            $table->unsignedBigInteger('charged_amount')->default(0);
            $table->unsignedInteger('charged_days')->default(0);
            $common($table);

            $table->unique(['branch_id', 'admission_no'], 'uq_hms_admission_no');
            $table->index(['branch_id', 'rev'], 'idx_hms_admission_rev');
            // The ward board: this branch's live admissions, newest first.
            $table->index(['branch_id', 'status', 'admitted_at'], 'idx_hms_admission_board');
            $table->index(['patient_id', 'admitted_at'], 'idx_hms_admission_patient');
            $table->index(['visit_id'], 'idx_hms_admission_visit');
            $table->index(['bed_id', 'status'], 'idx_hms_admission_bed');
        });

        // One row per bed the patient occupied, with the rate that applied
        // while they were in it. Priced by StayCalculator; this is the only
        // record of what a stay cost.
        $schema->create('hms_bed_assignments', function (Blueprint $table) use ($common) {
            $table->uuid('id');
            $table->char('admission_id', 36);
            $table->char('bed_id', 36);
            $table->char('ward_id', 36);
            $table->string('bed_label', 80);          // snapshot: "Private 2 / Bed 4"
            $table->unsignedBigInteger('daily_rate')->default(0);
            $table->dateTime('from_at');
            // NULL means "still in it". The whole occupancy query is this.
            $table->dateTime('to_at')->nullable();
            $table->string('reason', 255)->nullable();
            $table->char('moved_by', 36)->nullable();
            $common($table);

            $table->index(['admission_id', 'from_at'], 'idx_hms_bedassign_admission');
            // The occupancy check, which runs before every admission and move.
            $table->index(['bed_id', 'to_at'], 'idx_hms_bedassign_bed');
            $table->index(['branch_id', 'rev'], 'idx_hms_bedassign_rev');
        });

        // The nurse's shift note — "Client HandOver Report" and "Admitted Care
        // List" in the system this replaces.
        $schema->create('hms_nursing_rounds', function (Blueprint $table) use ($common) {
            $table->uuid('id');
            $table->char('admission_id', 36);
            $table->char('visit_id', 36);
            $table->dateTime('rounded_at');
            $table->char('rounded_by', 36)->nullable();
            $table->string('shift', 16)->nullable();   // day | night, from ShiftWindow
            $table->text('observations')->nullable();
            $table->text('care_given')->nullable();
            // What the next nurse must know. The whole reason the report exists.
            $table->text('handover_notes')->nullable();
            $table->boolean('is_handover')->default(false);
            $common($table);

            $table->index(['admission_id', 'rounded_at'], 'idx_hms_round_admission');
            $table->index(['branch_id', 'rounded_at'], 'idx_hms_round_branch');
            $table->index(['branch_id', 'rev'], 'idx_hms_round_rev');
        });

        // The MAR. "Today's Undispensed Drug Administration" and "Drug
        // Administration Balances" are two queries over this one table.
        //
        // A due dose is a ROW, written when the prescription is scheduled, not
        // a calculation done at read time. A missed dose has to be a fact
        // somebody can see and sign for; a dose that exists only as a gap in a
        // list is a dose nobody can be asked about.
        $schema->create('hms_medication_administrations', function (Blueprint $table) use ($common) {
            $table->uuid('id');
            $table->char('admission_id', 36);
            $table->char('prescription_item_id', 36)->nullable();
            $table->char('medicine_id', 36)->nullable();
            $table->string('medicine_name', 160);      // snapshot
            $table->string('dose', 64)->nullable();
            $table->dateTime('due_at');
            // due | given | missed | refused | held
            $table->string('status', 16)->default('due');
            $table->dateTime('administered_at')->nullable();
            $table->char('administered_by', 36)->nullable();
            $table->unsignedInteger('quantity')->default(1);
            $table->string('route', 32)->nullable();   // oral | iv | im | topical
            $table->text('notes')->nullable();
            $common($table);

            // The round list: what is due on this ward in this hour.
            $table->index(['branch_id', 'status', 'due_at'], 'idx_hms_mar_due');
            $table->index(['admission_id', 'due_at'], 'idx_hms_mar_admission');
            $table->index(['prescription_item_id'], 'idx_hms_mar_item');
            $table->index(['branch_id', 'rev'], 'idx_hms_mar_rev');
        });
    }

    public function down($schema): void
    {
        foreach ([
            'hms_medication_administrations', 'hms_nursing_rounds',
            'hms_bed_assignments', 'hms_admissions', 'hms_beds', 'hms_wards',
        ] as $table) {
            $schema->dropIfExists($table);
        }
    }
};
