<?php

declare(strict_types=1);

use AlfaCode\LetMigrate\Contract\MigrationInterface;
use AlfaCode\LetMigrate\Schema\Blueprint;

/**
 * The operating theatre — the rooms, the list, the consent, the safety
 * checklist, the instrument and swab count, and the operation note.
 *
 * THE CASE REFERENCES THE PROCEDURE ORDER; IT DOES NOT RESTATE IT.
 * A surgeon's order for an appendicectomy already exists in hms_procedure_orders
 * and already sits on the visit's bill (FR-5.3). The case points at that row
 * and copies only its name into `planned_procedure`, a snapshot for the list.
 * Restating the procedure would be a second record of the same decision, and
 * the two would drift.
 *
 * A case with no order names a catalogue procedure instead (`procedure_id`),
 * and that is what the bill is raised from when the patient goes to theatre.
 *
 * THE CHARGE IS RAISED LATE. For a case with no order it lands at `in_theatre`,
 * not at booking, so a cancelled list never has a charge to take back. The
 * procedure order's own charge is made when the order is placed (VisitService)
 * and is not this table's to undo.
 *
 * NO BLOOD TABLE HERE. `blood_request_id` is a plain nullable reference for the
 * blood bank department to wire up; nothing in this file creates or depends on
 * a `hms_blood_*` table.
 *
 * Every table is void-not-delete, carries the SRS 6.1 block and a revision, so
 * the whole department replicates with the rest of the branch.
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

        // ── The rooms ────────────────────────────────────────────────────────

        // SHARED setup data: the owner configures the rooms once. Editing a
        // room's name is a catalogue change, not a clinical act.
        $schema->create('hms_theatres', function (Blueprint $table) use ($common) {
            $table->uuid('id');
            $table->string('code', 16);
            $table->string('name', 120);
            // major | minor | day_case | emergency
            $table->string('theatre_type', 16)->default('major');
            $table->boolean('is_active')->default(true);
            $table->string('notes', 255)->nullable();
            $common($table);

            $table->unique(['branch_id', 'code'], 'uq_hms_theatre_code');
            $table->index(['branch_id', 'is_active'], 'idx_hms_theatre_active');
            $table->index(['branch_id', 'rev'], 'idx_hms_theatre_rev');
        });

        // ── The list ─────────────────────────────────────────────────────────

        $schema->create('hms_theatre_cases', function (Blueprint $table) use ($common) {
            $table->uuid('id');
            $table->char('patient_id', 36);
            $table->char('visit_id', 36);
            // Nullable: a day case goes home without an admission.
            $table->char('admission_id', 36)->nullable();
            $table->char('theatre_id', 36);
            // Exactly one of these two says what is being done: the order it
            // came from, or the catalogue procedure it will be charged as.
            $table->char('procedure_order_id', 36)->nullable();
            $table->char('procedure_id', 36)->nullable();
            // Snapshot of the procedure's name at booking, for the list.
            $table->string('planned_procedure', 255);
            // left | right | bilateral | not_applicable. The wrong-side
            // operation is the never-event this column exists to make visible.
            $table->string('laterality', 16);
            $table->char('surgeon_id', 36)->nullable();
            $table->char('anaesthetist_id', 36)->nullable();
            $table->char('scrub_nurse_id', 36)->nullable();
            // general | spinal | regional | local | sedation
            $table->string('anaesthesia_type', 16);
            // elective | urgent | emergency
            $table->string('priority', 16)->default('elective');
            $table->dateTime('scheduled_start');
            $table->dateTime('scheduled_end');
            $table->unsignedInteger('estimated_minutes');
            // booked | consented | in_theatre | recovery | completed | cancelled | postponed
            $table->string('status', 16)->default('booked');
            $table->dateTime('actual_start')->nullable();
            $table->dateTime('actual_end')->nullable();
            // Set when the procedure charge lands on the visit bill.
            $table->dateTime('charged_at')->nullable();
            $table->dateTime('cancelled_at')->nullable();
            $table->char('cancelled_by', 36)->nullable();
            $table->string('cancel_reason', 255)->nullable();
            $table->dateTime('postponed_at')->nullable();
            $table->char('postponed_by', 36)->nullable();
            $table->string('postpone_reason', 255)->nullable();
            // Plain reference for the blood bank. Not a foreign key, and not
            // created by this department: the blood bank owns the request.
            $table->char('blood_request_id', 36)->nullable();
            $table->text('notes')->nullable();
            $common($table);

            // The clash check reads one theatre over one window, every time a
            // case is booked or moved, so this index is the hot path.
            $table->index(['branch_id', 'theatre_id', 'scheduled_start'], 'idx_hms_tcase_room');
            $table->index(['branch_id', 'scheduled_start'], 'idx_hms_tcase_list');
            $table->index(['branch_id', 'status'], 'idx_hms_tcase_status');
            $table->index(['patient_id'], 'idx_hms_tcase_patient');
            $table->index(['visit_id'], 'idx_hms_tcase_visit');
            $table->index(['branch_id', 'rev'], 'idx_hms_tcase_rev');
        });

        // ── Consent ──────────────────────────────────────────────────────────

        // Evidence, not a form field: a correction is an update with the reason
        // kept by the audit trail, and a wrong consent is voided and re-taken.
        $schema->create('hms_theatre_consents', function (Blueprint $table) use ($common) {
            $table->uuid('id');
            $table->char('case_id', 36);
            // patient | guardian | next_of_kin
            $table->string('consent_by', 16);
            $table->string('consenter_name', 160);
            $table->string('relationship', 80)->nullable();
            $table->text('procedure_explained');
            $table->boolean('risks_explained')->default(false);
            $table->string('witnessed_by', 160)->nullable();
            $table->dateTime('consented_at');
            $common($table);

            $table->index(['case_id'], 'idx_hms_tconsent_case');
            $table->index(['branch_id', 'rev'], 'idx_hms_tconsent_rev');
        });

        // ── The safety checklist ─────────────────────────────────────────────

        // One row per question per phase. The phase is a column, so a case that
        // has answered sign-in and not sign-out shows exactly that.
        $schema->create('hms_theatre_checklists', function (Blueprint $table) use ($common) {
            $table->uuid('id');
            $table->char('case_id', 36);
            // sign_in | time_out | sign_out
            $table->string('phase', 16);
            // A code from Domain/Services/SafetyChecklist, never the wording.
            $table->string('item_code', 48);
            // yes | no | not_applicable
            $table->string('answer', 16);
            $table->string('notes', 255)->nullable();
            $table->char('completed_by', 36)->nullable();
            $table->dateTime('completed_at');
            $common($table);

            $table->index(['case_id', 'phase'], 'idx_hms_tcheck_case_phase');
            $table->index(['branch_id', 'rev'], 'idx_hms_tcheck_rev');
        });

        // ── Instrument, swab and needle counts ───────────────────────────────

        $schema->create('hms_theatre_counts', function (Blueprint $table) use ($common) {
            $table->uuid('id');
            $table->char('case_id', 36);
            // swabs | instruments | needles | sharps
            $table->string('item', 16);
            $table->unsignedInteger('count_before');
            $table->unsignedInteger('count_after');
            // Computed from the two counts, never typed: see TheatreRules.
            $table->boolean('reconciled')->default(false);
            $table->string('notes', 255)->nullable();
            $table->char('counted_by', 36)->nullable();
            $table->dateTime('counted_at');
            $common($table);

            $table->index(['case_id'], 'idx_hms_tcount_case');
            $table->index(['branch_id', 'reconciled'], 'idx_hms_tcount_open');
            $table->index(['branch_id', 'rev'], 'idx_hms_tcount_rev');
        });

        // ── The operation note ───────────────────────────────────────────────

        // One live note per case, enforced in the service: a void leaves the row
        // on the record, so a database uniqueness rule would forbid re-writing.
        $schema->create('hms_operation_notes', function (Blueprint $table) use ($common) {
            $table->uuid('id');
            $table->char('case_id', 36);
            $table->text('findings');
            // What was actually done. May differ from the planned procedure,
            // and when it does `differs_from_planned` says so.
            $table->string('procedure_performed', 255);
            $table->boolean('differs_from_planned')->default(false);
            $table->text('implants')->nullable();
            $table->text('specimens')->nullable();
            $table->unsignedInteger('blood_loss_ml')->nullable();
            $table->text('complications')->nullable();
            $table->text('post_op_instructions')->nullable();
            $table->char('written_by', 36)->nullable();
            $table->dateTime('written_at');
            $table->unsignedInteger('amendment_count')->default(0);
            $common($table);

            $table->index(['case_id'], 'idx_hms_opnote_case');
            $table->index(['branch_id', 'differs_from_planned'], 'idx_hms_opnote_differs');
            $table->index(['branch_id', 'rev'], 'idx_hms_opnote_rev');
        });

        // Every change to a written note, one row per field changed. The note
        // is never overwritten silently: the old wording is kept here.
        $schema->create('hms_operation_note_amendments', function (Blueprint $table) use ($common) {
            $table->uuid('id');
            $table->char('note_id', 36);
            $table->string('field', 32);
            $table->text('old_value')->nullable();
            $table->text('new_value')->nullable();
            $table->string('reason', 255);
            $table->char('amended_by', 36)->nullable();
            $table->dateTime('amended_at');
            $common($table);

            $table->index(['note_id'], 'idx_hms_opnote_amend_note');
            $table->index(['branch_id', 'rev'], 'idx_hms_opnote_amend_rev');
        });
    }

    public function down($schema): void
    {
        foreach ([
            'hms_operation_note_amendments', 'hms_operation_notes',
            'hms_theatre_counts', 'hms_theatre_checklists',
            'hms_theatre_consents', 'hms_theatre_cases', 'hms_theatres',
        ] as $table) {
            $schema->dropIfExists($table);
        }
    }
};
