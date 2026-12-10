<?php

declare(strict_types=1);

use AlfaCode\LetMigrate\Contract\MigrationInterface;
use AlfaCode\LetMigrate\Schema\Blueprint;

/**
 * The clinical fields the ministry asks for, and the one that saves a life.
 *
 * ALLERGIES ARE RECORDED TWICE, AND THAT IS THE POINT.
 * ----------------------------------------------------
 * By DRUG — "reacts to Augmentin" — and by COMPOSITION — "reacts to
 * amoxicillin". They are not the same fact, and only the second one catches
 * the case that kills people: a patient who reacted to Augmentin two years ago
 * is prescribed Amoxil today, because it is a different brand on a different
 * shelf with a different name, and nothing in a brand-keyed allergy list says
 * a word about it.
 *
 * So `substance` is free text and `medicine_id` is optional, and a check runs
 * against BOTH. The system this replaces had two separate tabs for exactly
 * this reason, which is a decade of somebody learning it the hard way.
 *
 * THE SCREENING TABLE IS DELIBERATELY SHAPELESS.
 * ----------------------------------------------
 * `answers` is JSON. An Intensified TB Finding questionnaire has four
 * questions this year and six next year when the national guideline changes,
 * and a hospital cannot wait for a release to record the new one. A column per
 * question would make every guideline revision a migration; a row per answer
 * would make "has this patient been screened" a join nobody writes correctly.
 *
 * What IS a column is the OUTCOME, because that is what gets reported and
 * counted, and a number that comes out of parsed JSON is a number nobody
 * trusts.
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

        $schema->create('hms_patient_allergies', function (Blueprint $table) use ($common) {
            $table->uuid('id');
            $table->char('patient_id', 36);
            // drug | composition | food | environmental | other
            $table->string('allergy_type', 16)->default('drug');
            // Set when the allergy is to a CATALOGUED medicine. Null for a
            // composition or for a brand the hospital does not stock — which
            // is most of what patients actually report.
            $table->char('medicine_id', 36)->nullable();
            // The name as the patient said it, or the molecule. Always
            // present, because this is what a search matches on.
            $table->string('substance', 160);
            // Normalised for matching: lower-cased, stripped of punctuation.
            // Stored rather than computed, so the check is an indexed read and
            // not a scan with a function on every row.
            $table->string('substance_key', 160);
            $table->string('reaction', 255)->nullable();
            // mild | moderate | severe | anaphylaxis
            $table->string('severity', 16)->default('moderate');
            $table->dateTime('noted_at');
            $table->char('noted_by', 36)->nullable();
            $table->text('notes')->nullable();
            $common($table);

            // The check that runs before every prescription.
            $table->index(['patient_id', 'substance_key'], 'idx_hms_allergy_check');
            $table->index(['patient_id'], 'idx_hms_allergy_patient');
            $table->index(['medicine_id'], 'idx_hms_allergy_medicine');
            $table->index(['branch_id', 'rev'], 'idx_hms_allergy_rev');
        });

        $schema->create('hms_screenings', function (Blueprint $table) use ($common) {
            $table->uuid('id');
            $table->char('visit_id', 36);
            $table->char('patient_id', 36);
            // tb | nutrition | hiv | anc | other
            $table->string('screening_type', 24);
            // See the class note: shapeless on purpose.
            $table->text('answers')->nullable();
            // negative | presumptive | positive | referred | not_done
            $table->string('outcome', 24)->default('negative');
            $table->text('notes')->nullable();
            $table->dateTime('screened_at');
            $table->char('screened_by', 36)->nullable();
            $common($table);

            // The statutory report: this branch's screenings of one kind over
            // a period, by outcome.
            $table->index(['branch_id', 'screening_type', 'screened_at'], 'idx_hms_screening_report');
            $table->index(['visit_id'], 'idx_hms_screening_visit');
            $table->index(['patient_id'], 'idx_hms_screening_patient');
            $table->index(['branch_id', 'rev'], 'idx_hms_screening_rev');
        });

        $schema->create('hms_referrals', function (Blueprint $table) use ($common) {
            $table->uuid('id');
            $table->string('referral_no', 32);
            // out — we sent them somewhere; in — somebody sent them to us.
            // One table, because the useful report is "who do we exchange
            // patients with", and that is both columns of one list.
            $table->string('direction', 8)->default('out');
            $table->char('patient_id', 36);
            $table->char('visit_id', 36)->nullable();
            $table->string('facility_name', 200);
            $table->string('facility_contact', 160)->nullable();
            $table->string('speciality', 120)->nullable();
            $table->char('referred_by', 36)->nullable();
            $table->string('referred_by_name', 160)->nullable();  // free text for an INBOUND one
            $table->dateTime('referred_at');
            $table->text('reason');
            // routine | urgent | emergency
            $table->string('urgency', 16)->default('routine');
            $table->text('clinical_summary')->nullable();
            // pending | accepted | completed | declined | returned
            $table->string('status', 16)->default('pending');
            $table->text('outcome')->nullable();
            $table->dateTime('closed_at')->nullable();
            $common($table);

            $table->unique(['branch_id', 'referral_no'], 'uq_hms_referral_no');
            $table->index(['branch_id', 'direction', 'referred_at'], 'idx_hms_referral_list');
            $table->index(['patient_id'], 'idx_hms_referral_patient');
            $table->index(['branch_id', 'rev'], 'idx_hms_referral_rev');
        });

        // The triage fields the national protocols need. FR-2.2 listed the
        // generic vitals; these are what the ministry counts.
        $schema->table('hms_vitals', function (Blueprint $table) {
            // Mid-upper arm circumference, in cm — the IMAM malnutrition
            // measure, and the one that decides whether a child is admitted.
            $table->decimal('muac', 5, 2)->nullable();
            // none | mild | moderate | severe. A word, not a number: it is
            // graded by looking, and a 0-3 integer would invite arithmetic
            // nobody should be doing on it.
            $table->string('oedema', 16)->nullable();
            // normal | at_risk | moderate_acute | severe_acute
            $table->string('nutrition_status', 24)->nullable();
            $table->string('nutrition_reason', 255)->nullable();
            // emergency | priority | queue — the triage category a nurse
            // assigns, which decides who is seen next.
            $table->string('triage_category', 16)->nullable();
            $table->boolean('has_fever')->nullable();
            $table->boolean('pv_bleeding')->nullable();
        });

        // THE COLUMN THE ALLERGY CHECK NEEDS.
        //
        // Without it, `AllergyCheck` can only ever match brand names, and the
        // Augmentin/Amoxil case — the only one of the three matches that saves
        // anybody — cannot fire at all. A catalogue of brand names with no
        // molecules is a catalogue that cannot answer "is this the same drug".
        $schema->table('hms_medicines', function (Blueprint $table) {
            $table->string('composition', 255)->nullable();
        });

        // Registration fields the old system had and v1 did not.
        $schema->table('hms_patients', function (Blueprint $table) {
            $table->string('occupation', 120)->nullable();
            $table->string('marital_status', 24)->nullable();
            $table->string('blood_group', 8)->nullable();
            // national | refugee | expatriate | staff — what the ministry
            // reports by, and what some price lists key on.
            $table->string('patient_category', 32)->nullable();
            $table->string('next_of_kin_relation', 64)->nullable();
            $table->string('card_no', 64)->nullable();
            $table->boolean('sms_opt_in')->default(false);
            // A path into the StoragePort, never the bytes. A photograph in a
            // row is a row nobody can page through.
            $table->string('photo_path', 255)->nullable();
            // A template, not an image: what a reader returns and compares.
            $table->text('fingerprint_template')->nullable();
            // VIP and staff records, kept out of general search (see
            // ApprovalAction::ViewPrivatePatient).
            $table->boolean('is_private')->default(false);
            // Set when this record was merged INTO another. The row stays —
            // 6.1 voids, never deletes — and points at where the history went.
            $table->char('merged_into_id', 36)->nullable();
        });
    }

    public function down($schema): void
    {
        $schema->table('hms_patients', function (Blueprint $table) {
            foreach ([
                'occupation', 'marital_status', 'blood_group', 'patient_category',
                'next_of_kin_relation', 'card_no', 'sms_opt_in', 'photo_path',
                'fingerprint_template', 'is_private', 'merged_into_id',
            ] as $column) {
                $table->dropColumn($column);
            }
        });

        $schema->table('hms_vitals', function (Blueprint $table) {
            foreach ([
                'muac', 'oedema', 'nutrition_status', 'nutrition_reason',
                'triage_category', 'has_fever', 'pv_bleeding',
            ] as $column) {
                $table->dropColumn($column);
            }
        });

        $schema->table('hms_medicines', function (Blueprint $table) {
            $table->dropColumn('composition');
        });

        foreach (['hms_referrals', 'hms_screenings', 'hms_patient_allergies'] as $table) {
            $schema->dropIfExists($table);
        }
    }
};
