<?php

declare(strict_types=1);

namespace Plugins\Hospital\Infrastructure\Persistence;

/**
 * Which tables cross to the cloud, and which rule settles a collision.
 *
 * SRS 7 draws the line twice, and the two halves need opposite rules:
 *
 *   SYNC-6  "Transactional data (visits, bills, payments, stock movements) is
 *            written only by its own branch, so branches cannot conflict with
 *            each other."
 *   SYNC-7  "Shared setup data (catalogs, prices, settings): last write wins,
 *            using server timestamp, and the owner's cloud edit wins over a
 *            branch edit when both changed the same record."
 *
 * So a bill never has a conflict to resolve — only one machine in the world
 * ever writes it — while a medicine's price genuinely can, and the owner wins.
 *
 * A TABLE NOT IN THIS LIST DOES NOT SYNC, and four of them deliberately do
 * not:
 *
 *   hms_sessions          live logins. Shipping credentials between sites is a
 *                         way to lose them, and a session on the branch server
 *                         means nothing in the cloud.
 *   hms_password_resets   unspent password-setup links — a credential in
 *                         flight, for the same reason. Copying one to every
 *                         branch multiplies the databases it can be read out
 *                         of by the number of branches, and buys nothing: the
 *                         flow only ever completes against the cloud, because
 *                         the branch node signs in online and has no local
 *                         password store to set.
 *   hms_number_sequences  each branch owns its counters (6.3). A cloud copy
 *                         overwriting one would issue a receipt number twice,
 *                         which is the single failure 6.3 exists to prevent.
 *   hms_pos_carts         a held basket (FR-8.4) belongs to the attendant
 *                         standing at that till for the next ten minutes.
 */
final class SyncCatalogue
{
    /**
     * Branch-owned. Pushed up, never written down.
     *
     * Ordered so that a batch applied in sequence never lands a child before
     * its parent — patients before visits, bills before their items and
     * payments. Nothing enforces it at the database (there are no foreign
     * keys, by design), but a receiving service that walks the tables in order
     * can report a genuinely orphaned row instead of creating one.
     *
     * @var list<string>
     */
    public const array TRANSACTIONAL = [
        'hms_shifts',
        'hms_patients',
        'hms_visits',
        'hms_visit_status_log',
        'hms_vitals',
        'hms_consultations',
        'hms_lab_orders',
        'hms_lab_results',
        'hms_procedure_orders',
        'hms_prescriptions',
        'hms_prescription_items',
        'hms_admissions',
        'hms_bed_assignments',
        'hms_nursing_rounds',
        'hms_medication_administrations',
        'hms_preauthorizations',
        'hms_claims',
        'hms_payer_invoices',
        'hms_appointments',
        'hms_followups',
        'hms_leave_requests',
        'hms_purchase_orders',
        'hms_purchase_order_items',
        'hms_stock_batches',
        'hms_stock_transfers',
        'hms_stock_transfer_items',
        'hms_stock_counts',
        'hms_stock_count_items',
        'hms_journal_entries',
        'hms_journal_lines',
        'hms_vendor_bills',
        'hms_vendor_bill_items',
        'hms_bank_transactions',
        'hms_approval_requests',
        'hms_access_grants',
        'hms_patient_allergies',
        'hms_screenings',
        'hms_referrals',
        'hms_patient_packages',
        'hms_patient_package_usage',
        'hms_messages',
        'hms_message_reads',
        'hms_notices',
        'hms_reminders',
        'hms_sms_messages',
        'hms_asset_services',
        'hms_bills',
        'hms_bill_items',
        'hms_payments',
        'hms_stock_movements',
        'hms_expenses',
        'hms_notifications',
        'hms_print_log',
        'hms_audit_log',
        'hms_diagnoses',
        'hms_imaging_orders',
        'hms_imaging_reports',
        'hms_pregnancies',
        'hms_anc_visits',
        'hms_deliveries',
        'hms_births',
        'hms_postnatal_visits',
        'hms_theatre_cases',
        'hms_theatre_consents',
        'hms_theatre_checklists',
        'hms_theatre_counts',
        'hms_operation_notes',
        'hms_operation_note_amendments',
        'hms_blood_donations',
        'hms_blood_units',
        'hms_blood_requests',
        'hms_crossmatches',
        'hms_transfusions',
        'hms_transfusion_reactions',
        'hms_momo_transactions',
        'hms_dhis2_reports',
        'hms_dhis2_report_values',
    ];

    /**
     * Owner-owned. Flows DOWN from the cloud as well as up (SYNC-3: "shared
     * data goes down … catalogs and prices set by the owner, user accounts").
     *
     * @var list<string>
     */
    public const array SHARED = [
        'hms_branches',
        'hms_users',
        'hms_user_roles',
        'hms_settings',
        'hms_services',
        'hms_medicines',
        'hms_lab_tests',
        'hms_lab_test_fields',
        'hms_procedures',
        'hms_price_history',
        // The ward's furniture: configured once, rarely changed, and the
        // owner may well set it up centrally for a new branch.
        'hms_wards',
        'hms_beds',
        // Who pays, and on what terms. The owner negotiates these
        // centrally and every branch must honour the same ones.
        'hms_payers',
        'hms_payer_schemes',
        'hms_payer_members',
        // The rota is setup data: who works which shift is agreed once
        // and the owner may well set it centrally.
        'hms_staff_schedules',
        // Who supplies the hospital and where stock is kept: agreed
        // centrally, the same at every branch.
        'hms_vendors',
        'hms_stock_locations',
        // The chart of accounts: the owner's, and the same everywhere,
        // or two branches cannot be added together.
        'hms_accounts',
        // What a package contains is priced centrally, like a catalogue.
        'hms_packages',
        'hms_package_items',
        // The asset register is the owner's inventory of what the
        // hospital owns, wherever it stands.
        'hms_assets',
        'hms_icd10_codes',
        'hms_imaging_modalities',
        'hms_theatres',
        'hms_blood_donors',
        'hms_blood_component_prices',
        'hms_dhis2_datasets',
        'hms_dhis2_elements',
    ];

    /** @return list<string> every table that crosses, parents first */
    public static function all(): array
    {
        return [...self::SHARED, ...self::TRANSACTIONAL];
    }

    public static function isSynced(string $table): bool
    {
        return \in_array($table, self::all(), true);
    }

    public static function isShared(string $table): bool
    {
        return \in_array($table, self::SHARED, true);
    }

    /**
     * `hms_audit_log` has no `updated_at`, no `is_voided` and no `updated_by` —
     * it is append-only (3.4) and nothing ever rewrites a line of it. Every
     * other table carries the full SRS 6.1 set.
     */
    public static function isAppendOnly(string $table): bool
    {
        return $table === 'hms_audit_log';
    }

    /**
     * Guard a table name that is about to be written into SQL.
     *
     * A push names its tables, and a push arrives over the network. The name
     * cannot be bound as a parameter, so it is checked against this list —
     * membership of a fixed array, not a pattern — before it is concatenated.
     *
     * @throws \DomainException
     */
    public static function assertSynced(string $table): string
    {
        if (!self::isSynced($table)) {
            throw new \DomainException(sprintf('"%s" is not a table this branch synchronises.', $table));
        }

        return $table;
    }
}
