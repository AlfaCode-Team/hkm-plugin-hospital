<?php

declare(strict_types=1);

namespace Plugins\Hospital\Application\Services;

use Plugins\Hospital\API\Contracts\CodingServiceContract;
use Plugins\Hospital\Application\Context\HospitalContext;
use Plugins\Hospital\Application\Context\WriteStamp;
use Plugins\Hospital\Application\Support\AuditTrail;
use Plugins\Hospital\Application\Support\Input;
use Plugins\Hospital\Application\Support\UnitOfWork;
use Plugins\Hospital\Domain\Services\DiagnosisRules;
use Plugins\Hospital\Domain\Services\Icd10Catalog;
use Plugins\Hospital\Domain\Services\Morbidity;
use Plugins\Hospital\Domain\ValueObjects\AccessLevel;
use Plugins\Hospital\Domain\ValueObjects\DiagnosisCertainty;
use Plugins\Hospital\Domain\ValueObjects\DiagnosisType;
use Plugins\Hospital\Domain\ValueObjects\Icd10Chapter;
use Plugins\Hospital\Domain\ValueObjects\Icd10Code;
use Plugins\Hospital\Domain\ValueObjects\Uuid;
use Plugins\Hospital\Infrastructure\Persistence\DiagnosisRepository;
use Plugins\Hospital\Infrastructure\Persistence\Icd10CodeRepository;
use Plugins\Hospital\Infrastructure\Persistence\VisitRepository;

/**
 * ICD-10 coding (SRS: the diagnosis that a payer, the Ministry and a morbidity
 * report can all read).
 *
 * THE PRIMARY RULE
 * ----------------
 * A visit has at most one standing primary diagnosis. A second one is REFUSED,
 * with the code that is in the way named in the message. The check runs INSIDE
 * the write, after {@see UnitOfWork::write()} has reserved the branch revision
 * — the same row lock that serialises every writer on the branch — so two
 * clinicians coding the same visit at once cannot both see "no primary yet".
 * {@see DiagnosisRules} says why refusal and not demotion.
 *
 * THE CODE BOOK IS SNAPSHOTTED
 * ----------------------------
 * A diagnosis copies the code's title and chapter onto itself when it is
 * written. Re-titling a code in the book changes nothing already coded; an
 * amendment that keeps the same code keeps the snapshot it was written with.
 *
 * WHO MAY DO WHAT
 * ---------------
 *   code book read, diagnosis read    coding V
 *   code a diagnosis, amend it        coding C   (the clinician, for their own)
 *   maintain the code book, void      coding A   (the records officer)
 *
 * A void is an A, because it removes a clinical fact from the record, and the
 * matrix reserves that for the administrative level everywhere else (a bill, a
 * payment, a sale). A clinician who codes the wrong thing corrects it by
 * amending; only a records officer takes it off the record.
 */
final readonly class CodingService implements CodingServiceContract
{
    private const string MODULE = 'coding';

    /** Upper bound on an import file. A full ICD-10 list is well under 1 MB. */
    private const int MAX_IMPORT_BYTES = 8 * 1024 * 1024;

    public function __construct(
        private Icd10CodeRepository $codes,
        private DiagnosisRepository $diagnoses,
        private VisitRepository $visits,
        private AuditTrail $audit,
        private UnitOfWork $work,
    ) {
    }

    public function codeBook(HospitalContext $context, array $filters): array
    {
        $context->assertCan(self::MODULE, AccessLevel::View);

        $paging = Input::paging($filters);
        $page   = $this->codes->search($context->branchFilterFor(self::MODULE), [
            'q'           => (string) (Input::optionalString($filters, 'q', 120) ?? ''),
            'chapter'     => $this->chapterFilter($filters),
            'active_only' => Input::bool($filters, 'active_only', default: true),
        ], $paging['perPage'], $paging['offset']);

        return [
            'data'    => array_map($this->withChapterTitle(...), $page['data']),
            'page'    => $paging['page'],
            'perPage' => $paging['perPage'],
            'total'   => $page['total'],
        ];
    }

    public function showCode(HospitalContext $context, string $codeId): array
    {
        $context->assertCan(self::MODULE, AccessLevel::View);

        return $this->withChapterTitle($this->requireCode($context, $codeId, $context->branchFilterFor(self::MODULE)));
    }

    public function createCode(HospitalContext $context, array $input): array
    {
        $context->assertCan(self::MODULE, AccessLevel::All);

        $code    = $this->codeFrom($input, 'code');
        $columns = [
            'code'        => $code->value,
            'title'       => Input::string($input, 'title', 255),
            'chapter'     => $code->chapter->value,
            'block'       => Input::optionalString($input, 'block', 64),
            'is_billable' => Input::bool($input, 'is_billable') ? 1 : 0,
            'is_active'   => 1,
        ];

        $id = Uuid::v4()->value;

        $this->work->write($context, 'Adding an ICD-10 code', function (WriteStamp $stamp) use ($context, $code, $id, $columns): void {
            // Inside the write: the book is the same to every writer on this
            // branch, and a duplicate would otherwise be found only by the
            // unique index, as an error with no field attached.
            if ($this->codes->byCodes([$code->value], $context->branchId) !== []) {
                throw Input::refuse('code', sprintf('%s is already in the code book.', $code->value));
            }

            $this->codes->insert(['id' => $id] + $columns, $stamp);
        });

        $this->log($context, 'coding.icd10.created', 'icd10_code', $id, ['code' => $code->value]);

        return $this->showCode($context, $id);
    }

    public function updateCode(HospitalContext $context, string $codeId, array $input): array
    {
        $context->assertCan(self::MODULE, AccessLevel::All);

        $before  = $this->requireCode($context, $codeId, $context->branchId);
        $columns = [];

        // A code is the book's identity: diagnoses name it by its text. Renaming
        // one would leave every existing diagnosis pointing at a code that no
        // longer exists, so the way to change a code is to switch it off and
        // add the new one.
        if (\array_key_exists('code', $input)
            && $this->codeFrom($input, 'code')->value !== (string) $before['code']) {
            throw Input::refuse('code', 'A code cannot be renamed. Switch this one off and add the new code.');
        }

        if (\array_key_exists('title', $input)) {
            $columns['title'] = Input::string($input, 'title', 255);
        }

        if (\array_key_exists('block', $input)) {
            $columns['block'] = Input::optionalString($input, 'block', 64);
        }

        // Present AND not empty. The console draws this as a three-way select
        // whose "leave as it is" posts an empty string, so a key test alone
        // would read that as "no" and quietly make a billable code unbillable
        // every time anybody corrected its title.
        if (($input['is_billable'] ?? '') !== '') {
            $columns['is_billable'] = Input::bool($input, 'is_billable') ? 1 : 0;
        }

        if ($columns !== []) {
            $this->work->write($context, 'Editing an ICD-10 code', function (WriteStamp $stamp) use ($codeId, $columns): void {
                $this->codes->update($codeId, $columns, $stamp);
            });

            $this->log($context, 'coding.icd10.updated', 'icd10_code', $codeId, array_keys($columns));
        }

        return $this->showCode($context, $codeId);
    }

    public function setCodeActive(HospitalContext $context, string $codeId, bool $active): array
    {
        $context->assertCan(self::MODULE, AccessLevel::All);

        $this->requireCode($context, $codeId, $context->branchId);

        $this->work->write($context, 'Changing an ICD-10 code', function (WriteStamp $stamp) use ($codeId, $active): void {
            $this->codes->update($codeId, ['is_active' => $active ? 1 : 0], $stamp);
        });

        $this->log($context, $active ? 'coding.icd10.activated' : 'coding.icd10.deactivated', 'icd10_code', $codeId, []);

        return $this->showCode($context, $codeId);
    }

    public function importCodes(HospitalContext $context, array $input): array
    {
        $context->assertCan(self::MODULE, AccessLevel::All);

        $csv = (string) ($input['csv'] ?? '');

        if (trim($csv) === '') {
            throw Input::refuse('csv', 'Choose a CSV file to import.');
        }

        if (\strlen($csv) > self::MAX_IMPORT_BYTES) {
            throw Input::refuse('csv', 'That file is too large. Split it into smaller files.');
        }

        ['rows' => $rows, 'errors' => $errors] = Icd10Catalog::parse($csv);

        if ($rows === []) {
            return ['imported' => 0, 'created' => 0, 'updated' => 0, 'skipped' => \count($errors), 'errors' => $errors];
        }

        $created = 0;
        $updated = 0;

        $this->work->write($context, 'Importing the ICD-10 code book', function (WriteStamp $stamp) use ($context, $rows, &$created, &$updated): void {
            // Read inside the write, so a second import running at the same
            // moment cannot insert a code this one is about to insert.
            $existing = $this->codes->byCodes(array_column($rows, 'code'), $context->branchId);

            foreach ($rows as $row) {
                $columns = [
                    'title'       => $row['title'],
                    'chapter'     => $row['chapter'],
                    'block'       => $row['block'],
                    'is_billable' => $row['is_billable'] ? 1 : 0,
                ];

                // A re-run refreshes the wording and the flags. It does NOT
                // switch a code back on that the records officer switched off.
                if (isset($existing[$row['code']])) {
                    $this->codes->update((string) $existing[$row['code']]['id'], $columns, $stamp);
                    $updated++;

                    continue;
                }

                $this->codes->insert(
                    ['id' => Uuid::v4()->value, 'code' => $row['code'], 'is_active' => 1] + $columns,
                    $stamp,
                );
                $created++;
            }
        });

        $this->log($context, 'coding.icd10.imported', 'icd10_code', null, [
            'created' => $created, 'updated' => $updated, 'rejected' => \count($errors),
        ]);

        return [
            'imported' => $created + $updated,
            'created'  => $created,
            'updated'  => $updated,
            'skipped'  => \count($errors),
            'errors'   => $errors,
        ];
    }

    public function visitDiagnoses(HospitalContext $context, string $visitId): array
    {
        $context->assertCan(self::MODULE, AccessLevel::View);

        $this->requireVisit($context, $visitId, $context->branchFilterFor(self::MODULE));

        $rows = $this->diagnoses->forVisit($visitId, $context->branchFilterFor(self::MODULE));

        return [
            'visit_id'    => $visitId,
            'has_primary' => DiagnosisRules::hasPrimary($rows),
            'data'        => $rows,
        ];
    }

    public function addDiagnosis(HospitalContext $context, string $visitId, array $input): array
    {
        $context->assertCan(self::MODULE, AccessLevel::Create);

        $visit = $this->requireVisit($context, $visitId, $context->branchId);
        $code  = $this->codeFrom($input, 'icd10_code');
        $book  = $this->bookEntry($context, $code);
        $type  = DiagnosisType::from(Input::oneOf($input, 'diagnosis_type',
            ['primary', 'secondary', 'complication', 'comorbidity']));
        // Provisional by default: a diagnosis written down without a stated
        // certainty claims the least, and a clinician who is sure says so.
        $certainty = DiagnosisCertainty::from(Input::oneOf($input, 'certainty',
            ['provisional', 'confirmed', 'ruled_out'], default: 'provisional'));

        $columns = [
            'visit_id'       => $visitId,
            'patient_id'     => (string) $visit['patient_id'],
            'icd10_code'     => $code->value,
            'icd10_title'    => (string) $book['title'],
            'icd10_chapter'  => (string) $book['chapter'],
            'diagnosis_type' => $type->value,
            'certainty'      => $certainty->value,
            'onset_on'       => Input::date($input, 'onset_on', required: false),
            'notes'          => Input::optionalString($input, 'notes', 1000),
        ];

        $id = Uuid::v4()->value;

        $this->work->write($context, 'Adding a diagnosis', function (WriteStamp $stamp) use ($context, $visitId, $id, $type, $certainty, $columns): void {
            $this->assertPrimaryFree($this->diagnoses->forVisit($visitId, $context->branchId), null, $type, $certainty);

            $this->diagnoses->insert(['id' => $id] + $columns, $stamp);
        });

        $this->log($context, 'coding.diagnosis.added', 'diagnosis', $id, [
            'visit_id' => $visitId, 'icd10_code' => $code->value, 'diagnosis_type' => $type->value,
        ]);

        return $this->showDiagnosis($context, $id);
    }

    public function showDiagnosis(HospitalContext $context, string $diagnosisId): array
    {
        $context->assertCan(self::MODULE, AccessLevel::View);

        return $this->requireDiagnosis($context, $diagnosisId, $context->branchFilterFor(self::MODULE));
    }

    public function diagnoses(HospitalContext $context, array $filters): array
    {
        $context->assertCan(self::MODULE, AccessLevel::View);

        $from = Input::date($filters, 'from', required: false);
        $to   = Input::date($filters, 'to', required: false);

        if ($from !== null && $to !== null && $to < $from) {
            throw Input::refuse('to', 'The end date is before the start date.');
        }

        $paging = Input::paging($filters);
        $page   = $this->diagnoses->search($context->branchFilterFor(self::MODULE), [
            'from'       => $from,
            'to'         => $to,
            'code'       => $this->optionalCode($filters, 'code'),
            'type'       => $this->optionalOneOf($filters, 'type', ['primary', 'secondary', 'complication', 'comorbidity']),
            'certainty'  => $this->optionalOneOf($filters, 'certainty', ['provisional', 'confirmed', 'ruled_out']),
            'patient_id' => Input::optionalUuid($filters, 'patient_id'),
        ], $paging['perPage'], $paging['offset']);

        return [
            'data'    => $page['data'],
            'page'    => $paging['page'],
            'perPage' => $paging['perPage'],
            'total'   => $page['total'],
        ];
    }

    public function amendDiagnosis(HospitalContext $context, string $diagnosisId, array $input): array
    {
        $context->assertCan(self::MODULE, AccessLevel::Create);

        $before  = $this->requireDiagnosis($context, $diagnosisId, $context->branchId);
        $columns = [];

        // The code is re-checked and re-snapshotted only when it CHANGES. A
        // diagnosis written under a code that was switched off since still
        // amends its certainty and notes; it is only a NEW code that must be live.
        if (\array_key_exists('icd10_code', $input)) {
            $code = $this->codeFrom($input, 'icd10_code');

            if ($code->value !== (string) $before['icd10_code']) {
                $book = $this->bookEntry($context, $code);

                $columns['icd10_code']    = $code->value;
                $columns['icd10_title']   = (string) $book['title'];
                $columns['icd10_chapter'] = (string) $book['chapter'];
            }
        }

        if (\array_key_exists('diagnosis_type', $input)) {
            $columns['diagnosis_type'] = DiagnosisType::from(Input::oneOf($input, 'diagnosis_type',
                ['primary', 'secondary', 'complication', 'comorbidity']))->value;
        }

        if (\array_key_exists('certainty', $input)) {
            $columns['certainty'] = DiagnosisCertainty::from(Input::oneOf($input, 'certainty',
                ['provisional', 'confirmed', 'ruled_out']))->value;
        }

        if (\array_key_exists('onset_on', $input)) {
            $columns['onset_on'] = Input::date($input, 'onset_on', required: false);
        }

        if (\array_key_exists('notes', $input)) {
            $columns['notes'] = Input::optionalString($input, 'notes', 1000);
        }

        if ($columns === []) {
            return $this->showDiagnosis($context, $diagnosisId);
        }

        // The rule is re-run on the EFFECTIVE values — the amended ones where
        // they changed, the stored ones where they did not — with this row
        // excluded from its own count.
        $type      = DiagnosisType::from((string) ($columns['diagnosis_type'] ?? $before['diagnosis_type']));
        $certainty = DiagnosisCertainty::from((string) ($columns['certainty'] ?? $before['certainty']));
        $visitId   = (string) $before['visit_id'];

        $this->work->write($context, 'Amending a diagnosis', function (WriteStamp $stamp) use ($context, $visitId, $diagnosisId, $type, $certainty, $columns): void {
            $this->assertPrimaryFree($this->diagnoses->forVisit($visitId, $context->branchId), $diagnosisId, $type, $certainty);

            $this->diagnoses->update($diagnosisId, $columns, $stamp);
        });

        $this->log($context, 'coding.diagnosis.amended', 'diagnosis', $diagnosisId, ['changed' => array_keys($columns)]);

        return $this->showDiagnosis($context, $diagnosisId);
    }

    public function voidDiagnosis(HospitalContext $context, string $diagnosisId, array $input): array
    {
        $context->assertCan(self::MODULE, AccessLevel::All);

        $before = $this->requireDiagnosis($context, $diagnosisId, $context->branchId);
        $reason = Input::reason($input);

        $this->work->write($context, 'Voiding a diagnosis', function (WriteStamp $stamp) use ($diagnosisId, $reason): void {
            // Zero rows affected means it was already void, which is success:
            // a double-clicked button is not an error.
            $this->diagnoses->void($diagnosisId, $reason, $stamp);
        });

        $this->log($context, 'coding.diagnosis.voided', 'diagnosis', $diagnosisId, [
            'visit_id' => (string) $before['visit_id'], 'icd10_code' => (string) $before['icd10_code'], 'reason' => $reason,
        ]);

        return ['voided' => $diagnosisId];
    }

    public function morbidity(HospitalContext $context, array $filters): array
    {
        $context->assertCan(self::MODULE, AccessLevel::View);

        $from = Input::date($filters, 'from');
        $to   = Input::date($filters, 'to');

        if ($to < $from) {
            throw Input::refuse('to', 'The end date is before the start date.');
        }

        $type = $this->optionalOneOf($filters, 'type', ['primary', 'secondary', 'complication', 'comorbidity']);

        // The branch this read is scoped to, returned so the caller can see
        // whether it is one branch's return or the whole estate's.
        $branch = $context->branchFilterFor(self::MODULE);

        return [
            'from'        => $from,
            'to'          => $to,
            'type'        => $type,
            'branch_id'   => $branch,
        ] + Morbidity::shape($this->diagnoses->morbidity($branch, $from, $to, $type));
    }

    /**
     * The code book entry for a code, which must exist and be switched on.
     *
     * @return array<string, mixed>
     */
    private function bookEntry(HospitalContext $context, Icd10Code $code): array
    {
        $book = $this->codes->byCodes([$code->value], $context->branchId)[$code->value] ?? null;

        if ($book === null) {
            throw Input::refuse('icd10_code', sprintf(
                '%s is not in the code book. The records officer adds codes to it.',
                $code->value,
            ));
        }

        if ($book['is_active'] !== true) {
            throw Input::refuse('icd10_code', sprintf('%s has been switched off in the code book.', $code->value));
        }

        return $book;
    }

    /**
     * Refuse a second standing primary, reporting the first in the message.
     *
     * The domain's \DomainException is translated here, not left to escape:
     * as a ValidationException it is put under the field that caused it.
     *
     * @param list<array<string, mixed>> $existing
     */
    private function assertPrimaryFree(array $existing, ?string $ignoreId, DiagnosisType $type, DiagnosisCertainty $certainty): void
    {
        try {
            DiagnosisRules::assertSinglePrimary($existing, $ignoreId, $type, $certainty);
        } catch (\DomainException $e) {
            throw Input::refuse('diagnosis_type', $e->getMessage());
        }
    }

    /**
     * A code from the request, normalised, or refused against its field.
     *
     * @param array<string, mixed> $input
     */
    private function codeFrom(array $input, string $field): Icd10Code
    {
        $raw = Input::string($input, $field, 16);

        try {
            return Icd10Code::parse($raw);
        } catch (\DomainException $e) {
            throw Input::refuse($field, $e->getMessage());
        }
    }

    /** @param array<string, mixed> $input */
    private function optionalCode(array $input, string $field): ?string
    {
        if (trim($this->stringOf($input, $field)) === '') {
            return null;
        }

        return $this->codeFrom($input, $field)->value;
    }

    /**
     * @param array<string, mixed> $input
     * @param list<string>         $allowed
     */
    private function optionalOneOf(array $input, string $field, array $allowed): ?string
    {
        if (trim($this->stringOf($input, $field)) === '') {
            return null;
        }

        return Input::oneOf([$field => $input[$field]], $field, $allowed);
    }

    /** @param array<string, mixed> $filters */
    private function chapterFilter(array $filters): string
    {
        $raw = trim((string) ($filters['chapter'] ?? ''));

        if ($raw === '') {
            return '';
        }

        try {
            return Icd10Chapter::parse($raw)->value;
        } catch (\DomainException $e) {
            throw Input::refuse('chapter', $e->getMessage());
        }
    }

    /**
     * A filter value read as text. Non-scalars are refused rather than
     * stringified, so `type[]=x` cannot slip past the enum check as "Array".
     *
     * @param array<string, mixed> $input
     */
    private function stringOf(array $input, string $field): string
    {
        $value = $input[$field] ?? '';

        if (!\is_scalar($value)) {
            throw Input::refuse($field, 'Choose one value.');
        }

        return (string) $value;
    }

    /**
     * @param  array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function withChapterTitle(array $row): array
    {
        $row['chapter_title'] = Icd10Chapter::tryFrom((string) $row['chapter'])?->title() ?? (string) $row['chapter'];

        return $row;
    }

    /** @return array<string, mixed> */
    private function requireCode(HospitalContext $context, string $codeId, ?string $branchId): array
    {
        $row = $this->codes->find($codeId, $branchId);

        if ($row === null) {
            throw Input::refuse('id', 'That code was not found in the code book.');
        }

        return $row;
    }

    /** @return array<string, mixed> */
    private function requireVisit(HospitalContext $context, string $visitId, ?string $branchId): array
    {
        $visit = $this->visits->find($visitId, $branchId);

        if ($visit === null) {
            throw Input::refuse('visit_id', 'That visit was not found.');
        }

        return $visit;
    }

    /** @return array<string, mixed> */
    private function requireDiagnosis(HospitalContext $context, string $diagnosisId, ?string $branchId): array
    {
        $row = $this->diagnoses->find($diagnosisId, $branchId);

        if ($row === null) {
            throw Input::refuse('id', 'That diagnosis was not found.');
        }

        return $row;
    }

    /** @param array<string, mixed> $details */
    private function log(HospitalContext $context, string $action, string $entity, ?string $id, array $details): void
    {
        $this->audit->record(
            $context->branchId, $context->userId, $context->username, $action,
            $entity, $id, $details, $context->ip, $this->work->stampedNow(),
        );
    }
}
