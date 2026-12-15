<?php

declare(strict_types=1);

namespace Plugins\Hospital\API\Contracts;

use Plugins\Hospital\Application\Context\HospitalContext;

/** SRS 5.1 — registering and finding patients, and reading one's whole history. */
interface PatientServiceContract
{
    /**
     * FR-1.3: search by name, phone or patient number, with partial matching.
     *
     * @param  array<string, mixed> $filters  q, page, per_page
     * @return array{data: list<array<string, mixed>>, page: int, perPage: int, total: int}
     */
    public function search(HospitalContext $context, array $filters): array;

    /** @return array<string, mixed> */
    public function find(HospitalContext $context, string $id): array;

    /**
     * FR-1.1 + FR-1.2: register a patient and mint their number.
     *
     * Returns the patient AND any likely duplicates it noticed (FR-1.3). The
     * registration is NOT refused on a duplicate — two brothers share a surname
     * and a household phone, and a desk that cannot register the second one
     * sends a patient away.
     *
     * @param  array<string, mixed> $input
     * @return array{patient: array<string, mixed>, possibleDuplicates: list<array<string, mixed>>}
     */
    public function register(HospitalContext $context, array $input): array;

    /**
     * Who this might already be, before anything is written. The desk calls it
     * as the name and phone are typed.
     *
     * @param  array<string, mixed> $input  full_name, phone
     * @return list<array{score: float, patient: array<string, mixed>}>
     */
    public function possibleDuplicates(HospitalContext $context, array $input): array;

    /**
     * The same search, flattened to one row per patient, for a SCREEN.
     *
     * Each row is the patient's own columns plus `match_score` and
     * `matched_on`. See the implementation for why this is a second method and
     * not a change to the one above: the registration form and `register()`
     * both read the nested shape.
     *
     * @param  array<string, mixed> $filters  full_name, phone
     * @return list<array<string, mixed>>
     */
    public function duplicateSearch(HospitalContext $context, array $filters): array;

    /**
     * FR-1.6: "editing patient details with an audit trail."
     *
     * @param array<string, mixed> $changes
     * @return array<string, mixed>
     */
    public function update(HospitalContext $context, string $id, array $changes): array;

    /**
     * FR-1.4: "a patient's full history: visits, vitals, diagnoses, tests,
     * prescriptions, bills and debts."
     *
     * @return array<string, mixed>
     */
    public function history(HospitalContext $context, string $id): array;

    /**
     * Mark a record private, or unmark it.
     *
     * A private patient does not appear in the general search. That is the
     * only way "private" means anything — a list that shows them to whoever
     * types three letters of a surname is not private, it is unmarked.
     *
     * @param  array<string, mixed> $input  private, reason
     * @return array<string, mixed>
     */
    public function setPrivate(HospitalContext $context, string $id, array $input): array;

    /**
     * The private records. Requires a consumed approval, which is what makes
     * opening the list an event somebody can be asked about.
     *
     * @return array{data: list<array<string, mixed>>, page: int, perPage: int, total: int}
     */
    public function privatePatients(HospitalContext $context, array $filters): array;

    /**
     * Merge one record into another.
     *
     * Everything that pointed at the duplicate is repointed; the duplicate is
     * VOIDED, not deleted (6.1), and keeps a pointer to where its history
     * went. Requires an owner's approval — it is irreversible in the way that
     * matters, because it loses a history.
     *
     * @param  array<string, mixed> $input  merge_id, reason
     * @return array<string, mixed>
     */
    public function merge(HospitalContext $context, string $keepId, array $input): array;
}
