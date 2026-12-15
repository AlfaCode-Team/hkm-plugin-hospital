<?php

declare(strict_types=1);

use AlfaCode\LetMigrate\Contract\MigrationInterface;
use AlfaCode\LetMigrate\Schema\Blueprint;

/**
 * HMIS reporting to DHIS2 — the data sets this facility reports on, how each
 * data element's number is computed here, the returns generated for a period,
 * and the connection used to send them.
 *
 * WHY THE NUMBER IS A NAMED SOURCE, NOT A QUERY
 * ---------------------------------------------
 * A mapping row names WHICH figure this system computes ("deliveries", filtered
 * to caesarean) and never holds SQL. The closed set of names lives in
 * {@see \Plugins\Hospital\Domain\ValueObjects\Dhis2Source}, and a mapping that
 * names anything else is refused when it is SAVED, not discovered at report
 * time. Storing SQL in a row would let a configuration screen execute it.
 *
 * WHY A RETURN COPIES ITS IDENTIFIERS
 * -----------------------------------
 * A return records the DHIS2 uids it was generated against (dataset, facility,
 * element, option combo) on itself. Re-pointing a data set later must not change
 * what a return written last month says it was sent to.
 *
 * A RETURN KEEPS BOTH NUMBERS
 * ---------------------------
 * hms_dhis2_report_values holds the figure this system COUNTED and, separately,
 * an override a person typed with a reason. The override is what gets sent; the
 * computed figure is never overwritten, because it is the only evidence of what
 * the system actually counted.
 *
 * THE CONNECTION HOLDS A CREDENTIAL
 * ---------------------------------
 * hms_dhis2_connections carries the DHIS2 token or password, ENCRYPTED through
 * EncryptionPort (secret_enc) with only its last four characters kept for
 * display. It is NOT SYNCED: a branch replica must never hold the credential
 * that decides where this hospital's returns are sent. Same rule as
 * hms_momo_providers.
 *
 * SYNC CLASSES
 * ------------
 *   hms_dhis2_datasets     SHARED   setup data, owner-maintained
 *   hms_dhis2_elements     SHARED   setup data, owner-maintained
 *   hms_dhis2_reports      TRANSACTIONAL
 *   hms_dhis2_report_values TRANSACTIONAL
 *   hms_dhis2_connections  NOT SYNCED (credential)
 *
 * MONEY: none. Every figure in a return is a COUNT, a whole number.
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

        // The Ministry's reporting forms this facility fills in.
        $schema->create('hms_dhis2_datasets', function (Blueprint $table) use ($common) {
            $table->uuid('id');
            // The facility's own short code for the form, e.g. HMIS105. Letters,
            // digits, dash and underscore only: it names the downloaded file.
            $table->string('code', 32);
            $table->string('name', 160);
            // monthly | quarterly | weekly. Decides which period strings a
            // return on this data set may carry.
            $table->string('period_type', 12);
            // DHIS2 uids are 11 characters, letter first. PLACEHOLDERS until a
            // facility copies its own from its DHIS2 instance: uids are per
            // instance and cannot be guessed or shared between installations.
            $table->char('dhis2_dataset_uid', 11);
            // The facility's own organisation unit in that instance.
            $table->char('org_unit_uid', 11);
            // Deactivated, never deleted: a return generated from it last year
            // still names it.
            $table->boolean('is_active')->default(true);
            $common($table);

            $table->unique(['branch_id', 'code'], 'uq_hms_dhis2_dataset_code');
            $table->index(['branch_id', 'rev'], 'idx_hms_dhis2_dataset_rev');
        });

        // One DHIS2 data element (and option combo) and how this system counts it.
        $schema->create('hms_dhis2_elements', function (Blueprint $table) use ($common) {
            $table->uuid('id');
            $table->char('dataset_id', 36);
            // PLACEHOLDER uid. See hms_dhis2_datasets.
            $table->char('dhis2_element_uid', 11);
            // Nullable: when absent the payload omits it and DHIS2 applies the
            // default option combo. PLACEHOLDER uid when given.
            $table->char('category_option_combo_uid', 11)->nullable();
            // What the records officer sees on the screen.
            $table->string('label', 160);
            // A key from the closed Dhis2Source set. Refused on save when unknown.
            $table->string('source_key', 48);
            // Optional filter parameters, as a canonical JSON object such as
            // {"mode":"caesarean"}. Only keys the source declares are accepted.
            $table->text('source_filters')->nullable();
            $table->boolean('is_active')->default(true);
            $common($table);

            // One DHIS2 cell is mapped once per data set.
            $table->unique(
                ['branch_id', 'dataset_id', 'dhis2_element_uid', 'category_option_combo_uid'],
                'uq_hms_dhis2_element',
            );
            $table->index(['dataset_id'], 'idx_hms_dhis2_element_dataset');
            $table->index(['branch_id', 'rev'], 'idx_hms_dhis2_element_rev');
        });

        // One return: a data set, for one period, from one branch.
        $schema->create('hms_dhis2_reports', function (Blueprint $table) use ($common) {
            $table->uuid('id');
            $table->char('dataset_id', 36);
            // Snapshots, taken when the return was generated. See the class note.
            $table->string('dataset_code', 32);
            $table->string('dataset_name', 160);
            $table->char('dhis2_dataset_uid', 11);
            $table->char('org_unit_uid', 11);
            // The DHIS2 period string: 202612 monthly, 2026Q4 quarterly,
            // 2026W50 weekly.
            $table->string('period', 16);
            $table->date('period_from');
            $table->date('period_to');
            // draft | ready | submitted | accepted | rejected. The state machine
            // is in Dhis2ReturnStatus; a submitted return is never edited.
            $table->string('status', 12)->default('draft');
            $table->dateTime('generated_at');
            $table->char('generated_by', 36)->nullable();
            $table->dateTime('submitted_at')->nullable();
            $table->char('submitted_by', 36)->nullable();
            $table->dateTime('responded_at')->nullable();
            $table->char('responded_by', 36)->nullable();
            // What DHIS2 answered, as text, truncated. Never the credential.
            $table->text('response_text')->nullable();
            // Why the Ministry's system refused the return, in its own words.
            $table->string('rejection_reason', 500)->nullable();
            $common($table);

            $table->index(['branch_id', 'dataset_id', 'period'], 'idx_hms_dhis2_report_period');
            $table->index(['branch_id', 'status'], 'idx_hms_dhis2_report_status');
            $table->index(['branch_id', 'rev'], 'idx_hms_dhis2_report_rev');
        });

        // One figure on a return: what was computed, and what a person overrode it to.
        $schema->create('hms_dhis2_report_values', function (Blueprint $table) use ($common) {
            $table->uuid('id');
            $table->char('report_id', 36);
            $table->char('element_id', 36);
            // Snapshots of the element as it was when the return was generated.
            $table->string('element_label', 160);
            $table->char('dhis2_element_uid', 11);
            $table->char('category_option_combo_uid', 11)->nullable();
            $table->string('source_key', 48);
            // What this system counted. NULL means it could not be counted, and
            // unavailable_reason says why in words a records officer can act on.
            $table->bigInteger('computed_value')->nullable();
            $table->string('unavailable_reason', 255)->nullable();
            // A human's figure, with the reason. Kept beside computed_value,
            // never in place of it.
            $table->bigInteger('override_value')->nullable();
            $table->string('override_reason', 500)->nullable();
            $table->dateTime('overridden_at')->nullable();
            $table->char('overridden_by', 36)->nullable();
            $common($table);

            $table->unique(['report_id', 'element_id'], 'uq_hms_dhis2_value');
            $table->index(['report_id'], 'idx_hms_dhis2_value_report');
            $table->index(['branch_id', 'rev'], 'idx_hms_dhis2_value_rev');
        });

        // The DHIS2 instance this branch sends to. NOT SYNCED: it holds a credential.
        $schema->create('hms_dhis2_connections', function (Blueprint $table) use ($common) {
            $table->uuid('id');
            // https:// only, from the facility's own DHIS2 instance. The
            // /api/dataValueSets path is added at send time.
            $table->string('base_url', 255);
            // token (a Personal Access Token) | basic (username and password).
            $table->string('auth_mode', 8);
            // The account name for basic auth. Not a secret.
            $table->string('username', 160)->nullable();
            // The token or password, ENCRYPTED through EncryptionPort. Never
            // returned by any read.
            $table->text('secret_enc');
            // The last four characters of the secret, kept so a screen can show
            // "...a1b2" without decrypting anything.
            $table->char('secret_hint', 4);
            $table->boolean('is_active')->default(true);
            $common($table);

            // One connection per branch.
            $table->unique(['branch_id'], 'uq_hms_dhis2_connection');
            $table->index(['branch_id', 'rev'], 'idx_hms_dhis2_connection_rev');
        });
    }

    public function down($schema): void
    {
        $schema->dropIfExists('hms_dhis2_connections');
        $schema->dropIfExists('hms_dhis2_report_values');
        $schema->dropIfExists('hms_dhis2_reports');
        $schema->dropIfExists('hms_dhis2_elements');
        $schema->dropIfExists('hms_dhis2_datasets');
    }
};
