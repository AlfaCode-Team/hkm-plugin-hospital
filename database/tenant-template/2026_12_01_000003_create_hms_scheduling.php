<?php

declare(strict_types=1);

use AlfaCode\LetMigrate\Contract\MigrationInterface;
use AlfaCode\LetMigrate\Schema\Blueprint;

/**
 * The diary: appointments, follow-ups, who is on duty, and who is on leave.
 *
 * WHY AN APPOINTMENT IS NOT A VISIT
 * ---------------------------------
 * A visit is a patient who is HERE. An appointment is a promise about a
 * patient who is not. Most appointments become visits, some are cancelled, and
 * a stubborn few become neither — the patient simply does not come, and the
 * no-show is the single most useful thing in this table.
 *
 * Making an appointment a visit with a future date would put every booking
 * into the triage queue, and the queue is the one screen that must only ever
 * contain people who are in the building. So an appointment POINTS AT the
 * visit it became (`visit_id`), and is null until somebody walks in.
 *
 * `hms_followups` is the other direction: a visit that is over, with a reason
 * to come back. It is deliberately not an appointment — "review in three
 * months" has no time, no doctor and no room, and forcing one would fill the
 * diary with fictional slots. A follow-up BECOMES an appointment when
 * somebody rings the patient and agrees a day.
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

        $schema->create('hms_appointments', function (Blueprint $table) use ($common) {
            $table->uuid('id');
            $table->string('appointment_no', 32);
            $table->char('patient_id', 36);
            // Who they are coming to see. Both nullable: "a doctor, any
            // doctor, on Tuesday" is how most bookings are actually made, and
            // a schema that insisted on a named person would have the clerk
            // picking one at random to get past the screen.
            $table->char('staff_id', 36)->nullable();
            $table->string('speciality', 80)->nullable();
            $table->dateTime('starts_at');
            $table->dateTime('ends_at');
            // booked | confirmed | arrived | completed | cancelled | no_show
            $table->string('status', 16)->default('booked');
            $table->string('category', 48)->nullable();   // review | procedure | scan | antenatal
            $table->text('notes')->nullable();
            // Set when the patient walks in and a visit is opened from it.
            $table->char('visit_id', 36)->nullable();
            $table->dateTime('arrived_at')->nullable();
            // Which follow-up this booking came from, when it came from one.
            $table->char('followup_id', 36)->nullable();
            $table->dateTime('reminder_sent_at')->nullable();
            $table->dateTime('cancelled_at')->nullable();
            $table->char('cancelled_by', 36)->nullable();
            $table->string('cancel_reason', 255)->nullable();
            $common($table);

            $table->unique(['branch_id', 'appointment_no'], 'uq_hms_appointment_no');
            // The diary: this branch's bookings over a window. Every calendar
            // read is this index.
            $table->index(['branch_id', 'starts_at'], 'idx_hms_appt_diary');
            $table->index(['branch_id', 'status', 'starts_at'], 'idx_hms_appt_status');
            $table->index(['staff_id', 'starts_at'], 'idx_hms_appt_staff');
            $table->index(['patient_id', 'starts_at'], 'idx_hms_appt_patient');
            $table->index(['branch_id', 'rev'], 'idx_hms_appt_rev');
        });

        // "Come back in three months." No time, no room, no doctor.
        $schema->create('hms_followups', function (Blueprint $table) use ($common) {
            $table->uuid('id');
            $table->char('patient_id', 36);
            $table->char('visit_id', 36)->nullable();
            $table->date('due_on');
            $table->string('reason', 500);
            // pending | booked | done | cancelled
            $table->string('status', 16)->default('pending');
            $table->char('assigned_to', 36)->nullable();
            $table->char('appointment_id', 36)->nullable();
            $table->dateTime('contacted_at')->nullable();
            $table->char('contacted_by', 36)->nullable();
            $table->text('outcome')->nullable();
            $common($table);

            // The recall list: what is due, oldest first.
            $table->index(['branch_id', 'status', 'due_on'], 'idx_hms_followup_due');
            $table->index(['patient_id'], 'idx_hms_followup_patient');
            $table->index(['branch_id', 'rev'], 'idx_hms_followup_rev');
        });

        // Who is on duty. A rota line, not a contract.
        $schema->create('hms_staff_schedules', function (Blueprint $table) use ($common) {
            $table->uuid('id');
            $table->char('user_id', 36);
            // EITHER a weekday (a standing rota) OR a date (this Saturday
            // only). Both nullable and exactly one is set — enforced in the
            // service, because a CHECK constraint differs on all four drivers
            // and a rota line with neither is a line that matches no day at
            // all, which is silent.
            $table->unsignedTinyInteger('weekday')->nullable();   // 0 = Sunday
            $table->date('on_date')->nullable();
            $table->string('starts_at', 5);                        // '08:00'
            $table->string('ends_at', 5);                          // '17:00'
            $table->string('department', 80)->nullable();
            $table->string('schedule_type', 16)->default('shift'); // shift|clinic|on_call
            $table->boolean('is_active')->default(true);
            $table->string('notes', 255)->nullable();
            $common($table);

            $table->index(['branch_id', 'user_id'], 'idx_hms_rota_user');
            $table->index(['branch_id', 'weekday'], 'idx_hms_rota_weekday');
            $table->index(['branch_id', 'on_date'], 'idx_hms_rota_date');
            $table->index(['branch_id', 'rev'], 'idx_hms_rota_rev');
        });

        $schema->create('hms_leave_requests', function (Blueprint $table) use ($common) {
            $table->uuid('id');
            $table->char('user_id', 36);
            $table->string('leave_type', 24)->default('annual');  // annual|sick|maternity|compassionate|unpaid
            $table->date('from_date');
            $table->date('to_date');
            $table->unsignedInteger('days')->default(1);
            $table->text('reason')->nullable();
            // pending | approved | declined | cancelled
            $table->string('status', 16)->default('pending');
            $table->dateTime('decided_at')->nullable();
            $table->char('decided_by', 36)->nullable();
            $table->text('decision_notes')->nullable();
            $common($table);

            $table->index(['branch_id', 'status', 'from_date'], 'idx_hms_leave_queue');
            $table->index(['user_id', 'from_date'], 'idx_hms_leave_user');
            $table->index(['branch_id', 'rev'], 'idx_hms_leave_rev');
        });
    }

    public function down($schema): void
    {
        foreach ([
            'hms_leave_requests', 'hms_staff_schedules', 'hms_followups', 'hms_appointments',
        ] as $table) {
            $schema->dropIfExists($table);
        }
    }
};
