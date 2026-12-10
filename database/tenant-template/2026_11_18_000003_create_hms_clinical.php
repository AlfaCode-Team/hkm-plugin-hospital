<?php

declare(strict_types=1);

use AlfaCode\LetMigrate\Contract\MigrationInterface;
use AlfaCode\LetMigrate\Schema\Blueprint;

/**
 * SRS 4 and 5.1–5.5 — the patient's path through the building: registration,
 * triage, consultation, laboratory, procedures and the prescription.
 *
 * THE QUEUES ARE NOT A TABLE. A department's queue is a SELECT over
 * `hms_visits` by status (4.2). A separate queue table would be a second place
 * to record where a patient is, and the first time the two disagreed a patient
 * would be sitting in a corridor that no screen admits they are in.
 *
 * `hms_visit_status_log` is the other half of that decision: the visit holds
 * where the patient is NOW, and the log holds how they got there — "Each status
 * change is logged with user and time" (4.2). Waiting times on the doctor's
 * queue (FR-3.1) are computed from it.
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

        // FR-1.1 and the 6.2 `patient` row.
        $schema->create('hms_patients', function (Blueprint $table) use ($common) {
            $table->uuid('id');
            $table->string('patient_no', 32);            // RS-000123 (FR-1.2)
            $table->string('full_name', 200);
            $table->string('sex', 12)->nullable();        // male | female | other
            // FR-1.1 accepts "date of birth OR age". Both are kept: a date is
            // exact and ages silently, an age is what the patient actually
            // said. Deriving one from the other and storing only that loses
            // which of the two the hospital was told.
            $table->date('dob')->nullable();
            $table->unsignedInteger('age_years')->nullable();
            $table->string('phone', 40)->nullable();
            $table->string('address', 255)->nullable();
            $table->string('next_of_kin_name', 160)->nullable();
            $table->string('next_of_kin_phone', 40)->nullable();
            $table->string('national_id', 48)->nullable();
            $table->text('notes')->nullable();
            $common($table);

            // Unique per branch, not globally: RS-000123 and KB-000123 are two
            // different patients and both are correct (6.3).
            $table->unique(['branch_id', 'patient_no'], 'uq_hms_patient_no');
            $table->index(['branch_id', 'rev'], 'idx_hms_patient_rev');
            // FR-1.3 searches by name, phone or number, with partial matching;
            // UI-4 wants that answered in under two seconds against 50,000
            // patients.
            $table->index(['full_name'], 'idx_hms_patient_name');
            $table->index(['phone'], 'idx_hms_patient_phone');
        });

        $schema->create('hms_visits', function (Blueprint $table) use ($common) {
            $table->uuid('id');
            $table->string('visit_no', 32);
            $table->char('patient_id', 36);
            $table->string('type', 12);                   // walk_in | opd | ipd
            $table->string('status', 24)->default('registered');
            // FR-3.8: which doctor attended. Nullable — a visit may be closed
            // before any doctor opens it (a lab-only walk-in).
            $table->char('doctor_id', 36)->nullable();
            $table->dateTime('admitted_at')->nullable();   // IPD (4.3)
            $table->dateTime('discharged_at')->nullable();
            $table->string('complaint', 255)->nullable();  // what reception was told
            $common($table);

            $table->unique(['branch_id', 'visit_no'], 'uq_hms_visit_no');
            $table->index(['branch_id', 'rev'], 'idx_hms_visit_rev');
            // The queue query: this branch's live visits in one status, oldest
            // first (FR-2.1). One composite index serves every department.
            $table->index(['branch_id', 'status', 'created_at'], 'idx_hms_visit_queue');
            $table->index(['patient_id', 'created_at'], 'idx_hms_visit_patient');
            $table->index(['doctor_id'], 'idx_hms_visit_doctor');
        });

        $schema->create('hms_visit_status_log', function (Blueprint $table) use ($common) {
            $table->uuid('id');
            $table->char('visit_id', 36);
            $table->string('from_status', 24)->nullable();
            $table->string('status', 24);
            $table->char('changed_by', 36)->nullable();
            $table->dateTime('changed_at');
            $table->string('note', 255)->nullable();
            // True when a receptionist stepped outside the normal path (4.2).
            // Both are allowed; only one is worth asking about later.
            $table->boolean('is_manual')->default(false);
            $common($table);

            $table->index(['visit_id', 'changed_at'], 'idx_hms_vlog_visit');
            $table->index(['branch_id', 'rev'], 'idx_hms_vlog_rev');
        });

        // FR-2.2's list exactly, plus the BMI FR-2.3 derives.
        $schema->create('hms_vitals', function (Blueprint $table) use ($common) {
            $table->uuid('id');
            $table->char('visit_id', 36);
            $table->decimal('weight', 6, 2)->nullable();        // kg
            $table->decimal('height', 6, 2)->nullable();        // cm
            // Stored, though derived: the printed record must show the BMI that
            // was calculated at the time. Recomputing on read would silently
            // change a historical chart if the formula were ever corrected.
            $table->decimal('bmi', 6, 2)->nullable();
            $table->decimal('temperature', 5, 2)->nullable();   // °C
            $table->unsignedInteger('bp_systolic')->nullable();  // mmHg
            $table->unsignedInteger('bp_diastolic')->nullable();
            $table->unsignedInteger('pulse')->nullable();        // bpm
            $table->unsignedInteger('resp_rate')->nullable();
            $table->decimal('spo2', 5, 2)->nullable();          // %
            $table->decimal('blood_sugar', 6, 2)->nullable();   // mmol/L
            $table->text('notes')->nullable();
            $table->dateTime('recorded_at');
            $table->char('recorded_by', 36)->nullable();
            $common($table);

            $table->index(['visit_id', 'recorded_at'], 'idx_hms_vitals_visit');
            $table->index(['branch_id', 'rev'], 'idx_hms_vitals_rev');
        });

        // FR-3.3: complaints, examination findings, diagnosis, treatment notes.
        $schema->create('hms_consultations', function (Blueprint $table) use ($common) {
            $table->uuid('id');
            $table->char('visit_id', 36);
            $table->char('doctor_id', 36)->nullable();
            $table->text('complaints')->nullable();
            $table->text('examination')->nullable();
            $table->text('diagnosis')->nullable();
            $table->text('notes')->nullable();
            $table->dateTime('started_at');
            // Set when the doctor closes the consultation (4.1, step 3). A
            // consultation reopened after lab results (4.1, step 5) clears it
            // again, so "open consultations" is a question the doctor's
            // dashboard can answer.
            $table->dateTime('closed_at')->nullable();
            $common($table);

            $table->index(['visit_id'], 'idx_hms_consult_visit');
            $table->index(['doctor_id', 'started_at'], 'idx_hms_consult_doctor');
            $table->index(['branch_id', 'rev'], 'idx_hms_consult_rev');
        });

        // 6.2 `lab_order`. FR-4.1's queue reads this table joined to the test.
        $schema->create('hms_lab_orders', function (Blueprint $table) use ($common) {
            $table->uuid('id');
            $table->string('order_no', 32)->nullable();
            $table->char('visit_id', 36);
            $table->char('patient_id', 36);
            $table->char('lab_test_id', 36);
            $table->string('test_name', 160);      // snapshot — the catalogue may be renamed
            $table->char('ordered_by', 36)->nullable();
            // ordered -> collected -> done. Not a visit status: several tests
            // move independently while the visit sits in one queue.
            $table->string('status', 16)->default('ordered');
            $table->dateTime('ordered_at');
            $table->dateTime('collected_at')->nullable();
            $table->char('collected_by', 36)->nullable();
            $table->dateTime('completed_at')->nullable();
            $table->char('completed_by', 36)->nullable();
            // FR-4.6: the setting blocks RELEASE, not entry. Results are typed
            // and stored either way; this records when they were let out.
            $table->dateTime('released_at')->nullable();
            $table->string('notes', 500)->nullable();
            $common($table);

            $table->index(['branch_id', 'status', 'ordered_at'], 'idx_hms_lab_queue');
            $table->index(['visit_id'], 'idx_hms_lab_visit');
            $table->index(['branch_id', 'rev'], 'idx_hms_lab_rev');
        });

        $schema->create('hms_lab_results', function (Blueprint $table) use ($common) {
            $table->uuid('id');
            $table->char('lab_order_id', 36);
            $table->char('field_id', 36);
            $table->string('field_name', 120);     // snapshot, for the printed sheet
            $table->string('unit', 32)->nullable();
            // Text, whatever the field's type: a numeric field legitimately
            // receives "haemolysed", and a column that refused it would make
            // the technician lie or leave it blank. FR-4.4's flag is computed
            // and stored beside it.
            $table->string('value', 255)->nullable();
            $table->decimal('normal_min', 12, 4)->nullable();
            $table->decimal('normal_max', 12, 4)->nullable();
            $table->boolean('is_abnormal')->default(false);
            $table->dateTime('entered_at');
            $table->char('entered_by', 36)->nullable();
            $common($table);

            $table->index(['lab_order_id'], 'idx_hms_labres_order');
            $table->index(['branch_id', 'rev'], 'idx_hms_labres_rev');
        });

        // FR-5.2, FR-5.3: ordered by a doctor or added directly by a nurse,
        // then marked done with notes and who did it.
        $schema->create('hms_procedure_orders', function (Blueprint $table) use ($common) {
            $table->uuid('id');
            $table->char('visit_id', 36);
            $table->char('patient_id', 36);
            $table->char('procedure_id', 36);
            $table->string('procedure_name', 160);  // snapshot
            $table->char('ordered_by', 36)->nullable();
            $table->dateTime('ordered_at');
            $table->char('performed_by', 36)->nullable();
            $table->dateTime('performed_at')->nullable();
            $table->string('status', 16)->default('ordered');   // ordered | done
            $table->text('notes')->nullable();
            $common($table);

            $table->index(['branch_id', 'status', 'ordered_at'], 'idx_hms_proc_queue');
            $table->index(['visit_id'], 'idx_hms_proc_visit');
            $table->index(['branch_id', 'rev'], 'idx_hms_proc_rev');
        });

        // 6.2 `prescription` — a header, because one consultation prescribes
        // several medicines and they are dispensed together (4.1, step 7).
        $schema->create('hms_prescriptions', function (Blueprint $table) use ($common) {
            $table->uuid('id');
            $table->char('visit_id', 36);
            $table->char('patient_id', 36);
            $table->char('prescribed_by', 36)->nullable();
            $table->dateTime('prescribed_at');
            // pending -> dispensed. "After payment the pharmacy attendant sees
            // the paid prescription and dispenses" (4.1 step 7), so the
            // pharmacy queue is this status filtered by the bill being settled.
            $table->string('status', 16)->default('pending');
            $table->dateTime('dispensed_at')->nullable();
            $table->char('dispensed_by', 36)->nullable();
            $common($table);

            $table->index(['branch_id', 'status'], 'idx_hms_presc_queue');
            $table->index(['visit_id'], 'idx_hms_presc_visit');
            $table->index(['branch_id', 'rev'], 'idx_hms_presc_rev');
        });

        $schema->create('hms_prescription_items', function (Blueprint $table) use ($common) {
            $table->uuid('id');
            $table->char('prescription_id', 36);
            $table->char('medicine_id', 36);
            $table->string('medicine_name', 160);   // snapshot
            $table->unsignedInteger('quantity');
            $table->string('dose', 64)->nullable();        // "1 tablet"
            $table->string('frequency', 64)->nullable();   // "three times a day"
            $table->string('duration', 64)->nullable();    // "5 days"
            $table->unsignedBigInteger('unit_price')->default(0);  // snapshot at prescribing
            // Per ITEM, not per prescription: the pharmacy may be out of one of
            // four medicines, and the patient must still get the other three.
            $table->boolean('dispensed')->default(false);
            $table->unsignedInteger('dispensed_quantity')->default(0);
            $common($table);

            $table->index(['prescription_id'], 'idx_hms_prescitem_presc');
            $table->index(['medicine_id'], 'idx_hms_prescitem_med');
            $table->index(['branch_id', 'rev'], 'idx_hms_prescitem_rev');
        });
    }

    public function down($schema): void
    {
        foreach ([
            'hms_prescription_items', 'hms_prescriptions', 'hms_procedure_orders',
            'hms_lab_results', 'hms_lab_orders', 'hms_consultations',
            'hms_vitals', 'hms_visit_status_log', 'hms_visits', 'hms_patients',
        ] as $table) {
            $schema->dropIfExists($table);
        }
    }
};
