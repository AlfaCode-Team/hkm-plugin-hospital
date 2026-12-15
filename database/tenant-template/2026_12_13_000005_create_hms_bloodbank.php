<?php

declare(strict_types=1);

use AlfaCode\LetMigrate\Contract\MigrationInterface;
use AlfaCode\LetMigrate\Schema\Blueprint;

/**
 * The blood bank: donors, donations, units in the fridge, the requests that
 * want them, the bench crossmatch, the transfusion and its reactions.
 *
 * WHY A UNIT IS NOT A STOCK BATCH
 * -------------------------------
 * {@see hms_stock_batches} is a quantity of one medicine. Its expiry and its
 * quarantine flag are right for a box of tablets, where the box is
 * interchangeable with the next. A bag of blood is not interchangeable: it has
 * its own number, its own blood group, its own donor and its own history, and
 * it is given to one named patient after a crossmatch against that patient.
 * Forcing a unit into a batch would mean a fake medicine per component and
 * group, and a movement ledger that could not say which patient a bag went to.
 *
 * What IS shared with pharmacy is the expiry arithmetic
 * ({@see \Plugins\Hospital\Domain\Services\BatchPicker::hasExpired()} is what
 * the service asks) — not a second expiry engine.
 *
 * SYNC CLASSIFICATION (see SyncCatalogue)
 * ---------------------------------------
 *   SHARED        hms_blood_donors, hms_blood_component_prices
 *   TRANSACTIONAL hms_blood_donations, hms_blood_units, hms_blood_requests,
 *                 hms_crossmatches, hms_transfusions, hms_transfusion_reactions
 *
 * NO FOREIGN KEYS, by the same rule as every table in this module. The visit,
 * patient and service a row points at are referenced by id and checked by the
 * service.
 *
 * NOTHING HERE IS DELETED. Every table takes the void columns from $common.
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

        // ── Donors (SHARED) ─────────────────────────────────────────────────
        // A donor is a person the hospital knows, not a transaction, so the
        // record is setup data. Deferral and last-gift are the two fields a
        // branch writes into it; a cloud edit to the same record wins (SYNC-7).
        $schema->create('hms_blood_donors', function (Blueprint $table) use ($common) {
            $table->uuid('id');
            $table->string('donor_no', 24);
            $table->string('full_name', 160);
            $table->date('date_of_birth');
            $table->string('sex', 8);                       // male | female
            $table->string('blood_group', 2)->nullable();   // O | A | B | AB, once grouped
            $table->string('rhesus', 3)->nullable();        // pos | neg
            $table->string('phone', 40)->nullable();
            $table->string('address', 255)->nullable();
            // voluntary | replacement | directed | autologous
            $table->string('donor_type', 16)->default('voluntary');
            $table->date('last_donated_on')->nullable();
            $table->boolean('is_deferred')->default(false);
            $table->date('deferred_until')->nullable();     // null with is_deferred = permanent
            $table->string('deferral_reason', 255)->nullable();
            $table->boolean('is_active')->default(true);
            // The reason for the last deactivation or reinstatement.
            $table->string('status_reason', 255)->nullable();
            $common($table);

            $table->unique(['branch_id', 'donor_no'], 'uq_hms_bb_donor_no');
            $table->index(['branch_id', 'is_active'], 'idx_hms_bb_donor_active');
            $table->index(['branch_id', 'blood_group'], 'idx_hms_bb_donor_group');
            $table->index(['branch_id', 'rev'], 'idx_hms_bb_donor_rev');
        });

        // ── Donations (TRANSACTIONAL) ───────────────────────────────────────
        // One collection from one donor. The four screens sit on the donation
        // because the units made from it share one set of results.
        $schema->create('hms_blood_donations', function (Blueprint $table) use ($common) {
            $table->uuid('id');
            $table->char('donor_id', 36);
            $table->dateTime('collected_at');
            $table->char('collected_by', 36)->nullable();
            $table->unsignedInteger('volume_ml');
            // The bench grouping of this donation's sample. Units take it.
            $table->string('blood_group', 2);
            $table->string('rhesus', 3);
            // not_tested | non_reactive | reactive — see ScreenResult.
            $table->string('screen_hiv', 12)->default('not_tested');
            $table->string('screen_hepatitis_b', 12)->default('not_tested');
            $table->string('screen_hepatitis_c', 12)->default('not_tested');
            $table->string('screen_syphilis', 12)->default('not_tested');
            $table->dateTime('screened_at')->nullable();
            $table->char('screened_by', 36)->nullable();
            // pending | released | discarded — BloodUnitRules::screenVerdict().
            $table->string('release_decision', 12)->default('pending');
            $table->string('decision_reason', 255)->nullable();
            $table->text('notes')->nullable();
            $common($table);

            $table->index(['donor_id', 'collected_at'], 'idx_hms_bb_donation_donor');
            $table->index(['branch_id', 'release_decision'], 'idx_hms_bb_donation_decision');
            $table->index(['branch_id', 'rev'], 'idx_hms_bb_donation_rev');
        });

        // ── Units (TRANSACTIONAL) ───────────────────────────────────────────
        // One bag. expires_on is STORED, because it depends on the component
        // and the component's shelf life may be changed for future units.
        $schema->create('hms_blood_units', function (Blueprint $table) use ($common) {
            $table->uuid('id');
            $table->char('donation_id', 36);
            $table->string('unit_no', 32);                  // the number on the bag
            // whole_blood | packed_cells | plasma | platelets | cryoprecipitate
            $table->string('component', 20);
            $table->string('blood_group', 2);
            $table->string('rhesus', 3);
            $table->unsignedInteger('volume_ml');
            $table->date('collected_on');
            $table->date('expires_on');
            $table->string('storage_location', 120)->nullable();
            // quarantine | available | reserved | issued | transfused | expired | discarded
            $table->string('status', 16)->default('quarantine');
            $table->string('discard_reason', 255)->nullable();
            // Set while crossmatched for one request; cleared when it lets go.
            $table->char('reserved_for_request_id', 36)->nullable();
            $common($table);

            $table->unique(['branch_id', 'unit_no'], 'uq_hms_bb_unit_no');
            $table->index(['branch_id', 'component', 'blood_group', 'status'], 'idx_hms_bb_unit_fridge');
            $table->index(['branch_id', 'status', 'expires_on'], 'idx_hms_bb_unit_expiry');
            $table->index(['donation_id'], 'idx_hms_bb_unit_donation');
            $table->index(['reserved_for_request_id'], 'idx_hms_bb_unit_reserved');
            $table->index(['branch_id', 'rev'], 'idx_hms_bb_unit_rev');
        });

        // ── Component prices (SHARED) ───────────────────────────────────────
        // Which component the hospital charges for, and the service row that
        // carries the price — the same arrangement as an imaging modality, so
        // the price sits in one place and its history is kept. A component with
        // no row, or an inactive one, is not charged.
        $schema->create('hms_blood_component_prices', function (Blueprint $table) use ($common) {
            $table->uuid('id');
            $table->string('component', 20);
            $table->char('service_id', 36);
            $table->boolean('is_active')->default(true);
            $common($table);

            $table->unique(['branch_id', 'component'], 'uq_hms_bb_price_component');
            $table->index(['branch_id', 'rev'], 'idx_hms_bb_price_rev');
        });

        // ── Requests (TRANSACTIONAL) ────────────────────────────────────────
        $schema->create('hms_blood_requests', function (Blueprint $table) use ($common) {
            $table->uuid('id');
            $table->char('patient_id', 36);
            $table->char('visit_id', 36);
            $table->char('requested_by', 36)->nullable();
            $table->string('component', 20);
            $table->unsignedInteger('units_requested');
            $table->unsignedInteger('units_issued')->default(0);
            $table->string('indication', 500);
            // routine | urgent | emergency
            $table->string('urgency', 12)->default('routine');
            $table->date('required_by')->nullable();
            // requested | partly_issued | issued | cancelled
            $table->string('status', 16)->default('requested');
            $table->dateTime('cancelled_at')->nullable();
            $table->char('cancelled_by', 36)->nullable();
            $table->string('cancel_reason', 255)->nullable();
            $common($table);

            $table->index(['branch_id', 'status', 'urgency', 'required_by'], 'idx_hms_bb_request_queue');
            $table->index(['visit_id'], 'idx_hms_bb_request_visit');
            $table->index(['patient_id'], 'idx_hms_bb_request_patient');
            $table->index(['branch_id', 'rev'], 'idx_hms_bb_request_rev');
        });

        // ── Crossmatches (TRANSACTIONAL) ────────────────────────────────────
        // The patient's group and Rh AS GROUPED AT THE BENCH, from a fresh
        // sample. They are not copied from the patient record: regrouping the
        // recipient is the safety step, and a copied group would skip it.
        $schema->create('hms_crossmatches', function (Blueprint $table) use ($common) {
            $table->uuid('id');
            $table->char('request_id', 36);
            $table->char('unit_id', 36);
            $table->string('patient_blood_group', 2);
            $table->string('patient_rhesus', 3);
            // tube | gel | automated
            $table->string('method', 16);
            // compatible | incompatible
            $table->string('result', 14);
            // The sample's validity. A compatible crossmatch lapses; issue refuses after it.
            $table->dateTime('valid_until');
            $table->char('crossmatched_by', 36)->nullable();
            $table->dateTime('crossmatched_at');
            $table->string('notes', 255)->nullable();
            $common($table);

            $table->index(['request_id'], 'idx_hms_bb_xm_request');
            $table->index(['unit_id', 'result'], 'idx_hms_bb_xm_unit');
            $table->index(['branch_id', 'rev'], 'idx_hms_bb_xm_rev');
        });

        // ── Transfusions (TRANSACTIONAL) ────────────────────────────────────
        // Created when a unit leaves the fridge for a patient (issued), then
        // recorded by the nurse or midwife at the bedside (started, completed).
        // The charge for the unit is keyed on this row's id.
        $schema->create('hms_transfusions', function (Blueprint $table) use ($common) {
            $table->uuid('id');
            $table->char('request_id', 36);
            $table->char('unit_id', 36);
            $table->char('patient_id', 36);
            $table->char('visit_id', 36);
            // issued | started | completed
            $table->string('status', 16)->default('issued');
            $table->char('issued_by', 36)->nullable();
            $table->dateTime('issued_at');
            // Two people check a unit at the bedside. administered_by is the one
            // who hangs it; checked_by is the second. Never the same person.
            $table->char('administered_by', 36)->nullable();
            $table->char('checked_by', 36)->nullable();
            $table->dateTime('started_at')->nullable();
            $table->dateTime('completed_at')->nullable();
            $table->unsignedInteger('volume_transfused_ml')->nullable();
            $table->text('observations')->nullable();
            $common($table);

            $table->index(['request_id'], 'idx_hms_bb_tx_request');
            $table->index(['unit_id'], 'idx_hms_bb_tx_unit');
            $table->index(['patient_id'], 'idx_hms_bb_tx_patient');
            $table->index(['branch_id', 'status'], 'idx_hms_bb_tx_queue');
            $table->index(['branch_id', 'rev'], 'idx_hms_bb_tx_rev');
        });

        // ── Reactions (TRANSACTIONAL) ───────────────────────────────────────
        $schema->create('hms_transfusion_reactions', function (Blueprint $table) use ($common) {
            $table->uuid('id');
            $table->char('transfusion_id', 36);
            $table->dateTime('onset');
            // febrile | allergic | haemolytic | anaphylactic | circulatory_overload | other
            $table->string('reaction_type', 24);
            // mild | moderate | severe | life_threatening
            $table->string('severity', 16);
            $table->text('action_taken');
            $table->char('reported_by', 36)->nullable();
            $table->dateTime('reported_at');
            $common($table);

            $table->index(['transfusion_id'], 'idx_hms_bb_rx_transfusion');
            $table->index(['branch_id', 'rev'], 'idx_hms_bb_rx_rev');
        });
    }

    public function down($schema): void
    {
        foreach ([
            'hms_transfusion_reactions',
            'hms_transfusions',
            'hms_crossmatches',
            'hms_blood_requests',
            'hms_blood_component_prices',
            'hms_blood_units',
            'hms_blood_donations',
            'hms_blood_donors',
        ] as $table) {
            $schema->dropIfExists($table);
        }
    }
};
