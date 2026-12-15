<?php

declare(strict_types=1);

use AlfaCode\LetMigrate\Contract\MigrationInterface;
use AlfaCode\LetMigrate\Schema\Blueprint;

/**
 * Maternity: the antenatal register, the antenatal contacts, the delivery, the
 * newborns and the postnatal follow-up.
 *
 * ON TOP OF THE EXISTING SCHEMA, NOT BESIDE IT
 * --------------------------------------------
 * Nothing here duplicates a patient, a visit or an admission:
 *   - an antenatal contact IS a visit (`visit_id` points at `hms_visits`);
 *   - a delivery happens DURING an admission (`admission_id`), on the visit
 *     that admission belongs to;
 *   - a newborn IS a patient (`hms_births.patient_id` names a row in
 *     `hms_patients`, created through the patient contract in the same
 *     transaction as the birth).
 * The `patient_id` and `visit_id` columns that repeat across these tables are
 * copies of the link for the reports, not a second place the fact lives. The
 * link itself is always the one the existing tables already carry.
 *
 * THE HIV RESULT IS NOT HERE
 * --------------------------
 * `hms_anc_visits` records that an HIV test was DONE and whether its result is
 * KNOWN. The result is a screening, and screenings are `hms_screenings` under
 * the access control ClinicalService already applies to them. Copying the
 * result into this table would give it a second copy, and a second copy is the
 * one that gets corrected in one place and not the other.
 *
 * MONEY IS INTEGER SHILLINGS. `charged_amount` is what the delivery put on the
 * mother's bill, recorded so a delivery that has been charged cannot be voided
 * as if it had not.
 *
 * NOTHING IN THIS MIGRATION IS HARD-DELETED. Every table takes the 6.1 void
 * columns through `$common`. A maternal death, a stillbirth and an abandoned
 * pregnancy are facts the register must still show, so they are closed or
 * voided, never removed.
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

        // One row per pregnancy episode. `edd` is the STORED due date; age is
        // always read from it (see Domain\Services\Gestation).
        $schema->create('hms_pregnancies', function (Blueprint $table) use ($common) {
            $table->uuid('id');
            $table->char('patient_id', 36);
            // Counts this pregnancy: gravida >= 1 and gravida > para.
            $table->unsignedInteger('gravida');
            $table->unsignedInteger('para')->default(0);
            // Null when the woman does not know her LMP. Then `edd` must come
            // from a scan, and `edd_source` says so.
            $table->date('lmp')->nullable();
            $table->date('edd');
            // lmp | scan | entered
            $table->string('edd_source', 12);
            // The last dating scan that revised the date, and the date it gave.
            $table->date('edd_scan_date')->nullable();
            // The due date BEFORE the most recent revision, so a revision
            // replaces the number without losing what it replaced.
            $table->date('edd_revised_from')->nullable();
            $table->string('edd_revision_reason', 255)->nullable();
            $table->dateTime('edd_revised_at')->nullable();
            $table->boolean('high_risk')->default(false);
            $table->text('risk_factors')->nullable();
            $table->string('blood_group', 8)->nullable();
            // active | delivered | terminated | lost_to_followup
            $table->string('status', 24)->default('active');
            $table->dateTime('closed_at')->nullable();
            $table->text('outcome_note')->nullable();
            $table->text('notes')->nullable();
            $common($table);

            $table->index(['branch_id', 'rev'], 'idx_hms_pregnancy_rev');
            // The ANC register: this branch's open episodes, by due date.
            $table->index(['branch_id', 'status', 'edd'], 'idx_hms_pregnancy_register');
            $table->index(['patient_id', 'status'], 'idx_hms_pregnancy_patient');
        });

        // One row per antenatal contact. The visit it hangs off is the real
        // visit; the contact adds the clinical facts the visit does not hold.
        $schema->create('hms_anc_visits', function (Blueprint $table) use ($common) {
            $table->uuid('id');
            $table->char('pregnancy_id', 36);
            $table->char('visit_id', 36);
            $table->char('patient_id', 36);
            // The contact number, 1 to 8 under the WHO model. Counted per
            // pregnancy and reported by number on the DHIS2 return.
            $table->unsignedInteger('contact_no');
            $table->date('contact_date');
            // Snapshot: the weeks at THIS contact, worked from the stored EDD
            // when the contact was written. It does not move when the date does.
            $table->unsignedInteger('gestation_weeks');
            $table->unsignedInteger('fundal_height_cm')->nullable();
            // cephalic | breech | transverse | oblique | other
            $table->string('presentation', 16)->nullable();
            $table->unsignedInteger('fetal_heart_rate')->nullable();
            // Doses given AT this contact, as facts.
            $table->unsignedInteger('iptp_dose')->nullable();
            $table->unsignedInteger('tt_dose')->nullable();
            $table->boolean('iron_folate_given')->default(false);
            $table->boolean('itn_given')->default(false);
            // Test DONE, and the result KNOWN. The result itself is a screening.
            $table->boolean('hiv_test_done')->default(false);
            $table->boolean('hiv_result_known')->default(false);
            $table->boolean('syphilis_test_done')->default(false);
            $table->date('next_appointment_on')->nullable();
            $table->text('notes')->nullable();
            $common($table);

            // Not unique: a voided contact keeps its number and a corrected one
            // is written after it. Uniqueness among LIVE rows is the service's
            // job, which can say so in words.
            $table->index(['pregnancy_id', 'contact_no'], 'idx_hms_anc_contact');
            $table->index(['visit_id'], 'idx_hms_anc_visit');
            // The DHIS2 read: contacts by number over a date range, per branch.
            $table->index(['branch_id', 'contact_date'], 'idx_hms_anc_report');
            $table->index(['branch_id', 'rev'], 'idx_hms_anc_rev');
        });

        // One row per delivery. A pregnancy can have one live delivery; the
        // newborns hang off it in hms_births.
        $schema->create('hms_deliveries', function (Blueprint $table) use ($common) {
            $table->uuid('id');
            $table->char('pregnancy_id', 36);
            $table->char('admission_id', 36);
            // Copied from the admission, so the reports do not need the join.
            $table->char('visit_id', 36);
            $table->char('patient_id', 36);
            $table->dateTime('labour_onset_at')->nullable();
            $table->dateTime('delivered_at');
            // svd | assisted_vaginal | caesarean | breech
            $table->string('mode', 24);
            // labour_ward | theatre | maternity_ward | home | transit | other
            $table->string('place', 24);
            $table->char('conducted_by_id', 36)->nullable();
            // Free text for an attendant who has no account here (a TBA, a
            // visiting clinician), so the name is kept as written.
            $table->string('conducted_by_name', 160)->nullable();
            $table->unsignedInteger('first_stage_minutes')->nullable();
            $table->unsignedInteger('second_stage_minutes')->nullable();
            $table->unsignedInteger('third_stage_minutes')->nullable();
            $table->unsignedInteger('blood_loss_ml')->nullable();
            // Null is "not recorded", which is not the same as "incomplete".
            $table->boolean('placenta_complete')->nullable();
            // none | first | second | third | fourth
            $table->string('perineal_tear', 16)->nullable();
            $table->text('complications')->nullable();
            // alive | died
            $table->string('maternal_outcome', 12)->default('alive');
            $table->text('maternal_death_reason')->nullable();
            // The referral written when the woman was transferred out. Its own
            // record lives in hms_referrals (ClinicalService owns it).
            $table->char('referral_id', 36)->nullable();
            // What the delivery added to the mother's bill, so a charged
            // delivery cannot be voided as though the fee never happened.
            $table->unsignedBigInteger('charged_amount')->default(0);
            // WHICH bill lines those were — a JSON list of the `source_id`
            // values the charge was raised under.
            //
            // The amount alone is not enough and leaving it at that was a
            // one-way door: `charged_amount` is written once and nothing ever
            // resets it, so a delivery charged by mistake could never be
            // voided again, not even after the cashier had reversed the
            // charge at the billing desk — the refusal read a column that no
            // longer described the bill. Keeping the sources lets the void
            // withdraw its own charges through
            // `BillingServiceContract::withdrawCharge()`, which refuses in
            // turn if the mother has already paid. The money and the record
            // then move together or not at all.
            $table->text('charged_sources')->nullable();
            $common($table);

            $table->index(['branch_id', 'rev'], 'idx_hms_delivery_rev');
            // DHIS2: deliveries by mode over a date range, per branch.
            $table->index(['branch_id', 'mode', 'delivered_at'], 'idx_hms_delivery_report');
            $table->index(['pregnancy_id'], 'idx_hms_delivery_pregnancy');
            $table->index(['admission_id'], 'idx_hms_delivery_admission');
        });

        // One row per BABY. A delivery has as many births as it has babies,
        // so twins are two rows here and one row in hms_deliveries.
        $schema->create('hms_births', function (Blueprint $table) use ($common) {
            $table->uuid('id');
            $table->char('delivery_id', 36);
            // The baby's own patient record, created with the birth.
            $table->char('patient_id', 36);
            // 1 for the first born, 2 for the second. Never reused, voided or not.
            $table->unsignedInteger('birth_order');
            // Copied from the delivery, so the perinatal read is one table.
            $table->dateTime('birth_at');
            // male | female | indeterminate
            $table->string('sex', 16);
            // live_birth | fresh_stillbirth | macerated_stillbirth | neonatal_death
            $table->string('outcome', 24);
            $table->unsignedInteger('birth_weight_g')->nullable();
            $table->unsignedInteger('apgar_1')->nullable();
            $table->unsignedInteger('apgar_5')->nullable();
            $table->boolean('resuscitation_required')->default(false);
            $table->text('congenital_abnormality')->nullable();
            // Null is "not recorded"; false is "was not breastfed within the hour".
            $table->boolean('breastfed_within_1h')->nullable();
            $table->boolean('bcg_given')->default(false);
            $table->boolean('polio0_given')->default(false);
            $common($table);

            // A delivery never has two babies with the same order. The number is
            // never reused, so this holds across voids too.
            $table->unique(['delivery_id', 'birth_order'], 'uq_hms_birth_order');
            $table->index(['branch_id', 'birth_at', 'outcome'], 'idx_hms_birth_report');
            $table->index(['patient_id'], 'idx_hms_birth_patient');
            $table->index(['branch_id', 'rev'], 'idx_hms_birth_rev');
        });

        // One row per postnatal contact, for the mother AND the newborn. The
        // newborn's own observations sit beside the mother's because the
        // postnatal visit is the one time the two are assessed together.
        $schema->create('hms_postnatal_visits', function (Blueprint $table) use ($common) {
            $table->uuid('id');
            $table->char('delivery_id', 36);
            $table->char('visit_id', 36);
            $table->char('patient_id', 36);
            $table->date('contact_date');
            // Snapshot from the delivery's own date when the contact was written.
            $table->unsignedInteger('day_since_delivery');
            $table->decimal('maternal_temp_c', 4, 1)->nullable();
            $table->unsignedInteger('maternal_pulse')->nullable();
            $table->string('maternal_bp', 12)->nullable();
            // well_contracted | boggy | subinvoluted
            $table->string('uterus', 24)->nullable();
            // normal | heavy | offensive
            $table->string('lochia', 24)->nullable();
            $table->text('maternal_notes')->nullable();
            $table->unsignedInteger('newborn_weight_g')->nullable();
            // exclusive_breastfeeding | mixed | formula | not_feeding
            $table->string('newborn_feeding', 24)->nullable();
            // dry_clean | wet | infected | separated
            $table->string('cord', 24)->nullable();
            $table->boolean('jaundice')->default(false);
            $table->text('newborn_notes')->nullable();
            // none | pop | coc | implant | injectable | iud | condom | lam | sterilisation | other
            $table->string('family_planning', 24)->nullable();
            $table->boolean('counselling_given')->default(false);
            $table->text('counselling_notes')->nullable();
            $common($table);

            $table->index(['delivery_id', 'day_since_delivery'], 'idx_hms_pnc_delivery');
            $table->index(['visit_id'], 'idx_hms_pnc_visit');
            $table->index(['branch_id', 'contact_date'], 'idx_hms_pnc_report');
            $table->index(['branch_id', 'rev'], 'idx_hms_pnc_rev');
        });
    }

    public function down($schema): void
    {
        foreach ([
            'hms_postnatal_visits', 'hms_births', 'hms_deliveries', 'hms_anc_visits', 'hms_pregnancies',
        ] as $table) {
            $schema->dropIfExists($table);
        }
    }
};
