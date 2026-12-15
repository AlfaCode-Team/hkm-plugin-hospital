<?php

declare(strict_types=1);

use AlfaCode\LetMigrate\Contract\MigrationInterface;
use AlfaCode\LetMigrate\Schema\Blueprint;

/**
 * Clinical coding: the ICD-10 code book, and the codes put on a visit.
 *
 * WHY THIS IS A TABLE AND NOT A COLUMN ON hms_consultations
 * ---------------------------------------------------------
 * A consultation records a diagnosis as free text, and that text stays exactly
 * as it was written. A coded diagnosis is a different fact: a code, a role on
 * the visit, a certainty, and who put them there. Several of them belong to
 * one visit, and a payer, the Ministry and a morbidity report each read them
 * as rows. None of that fits in a column on the consultation, and the
 * consultation table is written by VisitService and read elsewhere, so it is
 * left as it is.
 *
 * TWO TABLES, TWO SYNC CLASSES
 * ----------------------------
 *   hms_icd10_codes  the code book. Setup data, owned by the records officer,
 *                    the same everywhere. SHARED for sync: the owner's edit
 *                    wins over a branch's.
 *   hms_diagnoses    one row per coded diagnosis on a visit. Written by one
 *                    branch, about its own patients. TRANSACTIONAL for sync.
 *
 * THE TITLE IS COPIED ONTO THE DIAGNOSIS
 * --------------------------------------
 * icd10_title and icd10_chapter are snapshots taken when the code was written.
 * A record from 2026 must still read "Typhoid fever" after the code book has
 * been re-imported with a new wording, and the morbidity count must not change
 * because a book was edited. The chapter is a function of the code, so it
 * cannot drift, but it is stored anyway so the count does not need the book
 * at all.
 *
 * NOTHING HERE IS BILLED. is_billable is a flag a payer can read; the price of
 * a consultation is still hms_services.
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

        $schema->create('hms_icd10_codes', function (Blueprint $table) use ($common) {
            $table->uuid('id');
            // 'K52.9'. Stored normalised (upper case, dotted) so the same
            // code typed two ways is one row.
            $table->string('code', 16);
            $table->string('title', 255);
            // The roman numeral, I..XXII. Derived from the code, never typed.
            $table->string('chapter', 8);
            // The WHO block, e.g. 'K50-K52', where the source gives one.
            $table->string('block', 64)->nullable();
            // A flag for a payer, not a price. See the class note.
            $table->boolean('is_billable')->default(false);
            // Deactivated, never deleted: a diagnosis coded from this code
            // last year still names it.
            $table->boolean('is_active')->default(true);
            $common($table);

            $table->unique(['branch_id', 'code'], 'uq_hms_icd10_code');
            $table->index(['branch_id', 'chapter'], 'idx_hms_icd10_chapter');
            $table->index(['branch_id', 'is_active'], 'idx_hms_icd10_active');
            $table->index(['branch_id', 'rev'], 'idx_hms_icd10_rev');
        });

        $schema->create('hms_diagnoses', function (Blueprint $table) use ($common) {
            $table->uuid('id');
            $table->char('visit_id', 36);
            // Copied from the visit at write time. Kept on the row so a
            // patient's diagnoses can be listed without the visit table.
            $table->char('patient_id', 36);
            $table->string('icd10_code', 16);
            // Snapshots. See the class note.
            $table->string('icd10_title', 255);
            $table->string('icd10_chapter', 8);
            // primary | secondary | complication | comorbidity
            $table->string('diagnosis_type', 16);
            // provisional | confirmed | ruled_out
            $table->string('certainty', 16);
            // When the condition began, when the clinician knows it. Not the
            // date it was coded: that is created_at.
            $table->date('onset_on')->nullable();
            $table->string('notes', 1000)->nullable();
            $common($table);

            // One visit's diagnoses, in the order they were coded.
            $table->index(['visit_id'], 'idx_hms_diagnosis_visit');
            // The morbidity count and the "which visits had this code" read.
            $table->index(['branch_id', 'icd10_code'], 'idx_hms_diagnosis_code');
            $table->index(['patient_id'], 'idx_hms_diagnosis_patient');
            $table->index(['branch_id', 'rev'], 'idx_hms_diagnosis_rev');
        });
    }

    public function down($schema): void
    {
        $schema->dropIfExists('hms_diagnoses');
        $schema->dropIfExists('hms_icd10_codes');
    }
};
