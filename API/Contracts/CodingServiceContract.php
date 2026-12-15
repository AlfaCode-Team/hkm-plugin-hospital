<?php

declare(strict_types=1);

namespace Plugins\Hospital\API\Contracts;

use Plugins\Hospital\Application\Context\HospitalContext;

/**
 * Clinical coding: the ICD-10 code book, and the codes put on a visit.
 *
 * Other departments depend on the diagnosis rows this contract writes — the
 * Ministry return aggregates them and the insurance claim adjudicates them —
 * so the shapes returned here are the ones those readers are built against.
 *
 * Access is split by who does the work: a clinician writes a diagnosis
 * (`coding` C), the records officer owns the code book and voids a diagnosis
 * (`coding` A). Everybody clinical may read both.
 */
interface CodingServiceContract
{
    /** @return array{data: list<array<string, mixed>>, page: int, perPage: int, total: int} */
    public function codeBook(HospitalContext $context, array $filters): array;

    /** @return array<string, mixed> */
    public function showCode(HospitalContext $context, string $codeId): array;

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function createCode(HospitalContext $context, array $input): array;

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function updateCode(HospitalContext $context, string $codeId, array $input): array;

    /** @return array<string, mixed> */
    public function setCodeActive(HospitalContext $context, string $codeId, bool $active): array;

    /**
     * Import codes from CSV. Re-running the same file updates the codes it
     * already holds, and creates the rest. Rows that fail are reported with
     * their line number; the rest still import.
     *
     * @param  array<string, mixed> $input  `csv`: the file's text
     * @return array{imported: int, created: int, updated: int, skipped: int, errors: list<array{line: int, message: string}>}
     */
    public function importCodes(HospitalContext $context, array $input): array;

    /**
     * The diagnoses on one visit, and whether the visit has its primary yet.
     *
     * @return array{visit_id: string, has_primary: bool, data: list<array<string, mixed>>}
     */
    public function visitDiagnoses(HospitalContext $context, string $visitId): array;

    /**
     * Code a diagnosis on a visit.
     *
     * @param  array<string, mixed> $input  icd10_code, diagnosis_type, certainty, onset_on, notes
     * @return array<string, mixed>
     */
    public function addDiagnosis(HospitalContext $context, string $visitId, array $input): array;

    /** @return array<string, mixed> */
    public function showDiagnosis(HospitalContext $context, string $diagnosisId): array;

    /** @param array<string, mixed> $filters  from, to, code, type, certainty, patient_id, page, per_page */
    public function diagnoses(HospitalContext $context, array $filters): array;

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function amendDiagnosis(HospitalContext $context, string $diagnosisId, array $input): array;

    /**
     * Void a diagnosis. A reason is required; the row is kept.
     *
     * @param  array<string, mixed> $input  reason
     * @return array{voided: string}
     */
    public function voidDiagnosis(HospitalContext $context, string $diagnosisId, array $input): array;

    /**
     * Coded diagnoses counted by chapter and code over a range of visit dates.
     *
     * @param  array<string, mixed> $filters  from (required), to (required), type
     * @return array{from: string, to: string, type: ?string, branch_id: ?string, total_cases: int, chapters: list<array<string, mixed>>}
     */
    public function morbidity(HospitalContext $context, array $filters): array;
}
