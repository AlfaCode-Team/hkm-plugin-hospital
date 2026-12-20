<?php

declare(strict_types=1);

namespace Plugins\Hospital\Infrastructure\Persistence;

use Plugins\Hospital\Application\Context\WriteStamp;

/**
 * `hms_patients` — SRS 5.1.
 *
 * FR-1.3 is the demanding one: "Must search by name, phone or patient number,
 * with partial matching". UI-4 adds the budget: under two seconds "with 50,000
 * patients in the database", on the hospital's own hardware (9.1: 8 GB, a
 * dual-core CPU).
 *
 * So the search is a single indexed query with a bounded page, and the
 * duplicate check (FR-1.3's second half) runs over the handful of rows that
 * query returns rather than over the table.
 */
final class PatientRepository extends HospitalRepository
{
    protected function table(): string
    {
        return 'hms_patients';
    }

    /** @return array<string, mixed>|null */
    public function find(string $id, ?string $branchId): ?array
    {
        return $this->guard('read a patient', function () use ($id, $branchId): ?array {
            [$where, $params] = $this->liveIn($branchId);

            $row = $this->db->queryOne(
                'SELECT * FROM hms_patients WHERE id = :id AND ' . $where,
                $params + ['id' => $id],
            );

            return $row === null ? null : self::normalise($row, [], ['age_years']);
        });
    }

    /** @return array<string, mixed>|null */
    public function findByNumber(string $patientNo, ?string $branchId): ?array
    {
        return $this->guard('read a patient by number', function () use ($patientNo, $branchId): ?array {
            [$where, $params] = $this->liveIn($branchId);

            $row = $this->db->queryOne(
                'SELECT * FROM hms_patients WHERE patient_no = :no AND ' . $where,
                $params + ['no' => $patientNo],
            );

            return $row === null ? null : self::normalise($row, [], ['age_years']);
        });
    }

    /**
     * FR-1.3's search.
     *
     * A blank term lists the most recently registered rather than everybody —
     * which is what a receptionist opening the screen actually wants, and
     * bounds the query on an empty box.
     *
     * @return array{data: list<array<string, mixed>>, total: int}
     */
    public function search(
        ?string $branchId,
        string $term,
        int $limit,
        int $offset,
        /**
         * PRIVATE RECORDS ARE OUT BY DEFAULT.
         *
         * A VIP or a member of staff marked private does not appear in the
         * general search, which is the only way "private" means anything: a
         * list that shows them to whoever types three letters of a surname is
         * not private, it is merely unmarked.
         *
         * Defaulting to FALSE is the load-bearing half. A caller that forgets
         * to think about it gets the safe answer, and the only way to see a
         * private record in a list is to ask for it on purpose — which
         * {@see \Plugins\Hospital\Application\Services\PatientService}
         * gates behind an approval.
         */
        bool $includePrivate = false,
    ): array {
        return $this->guard('search patients', function () use ($branchId, $term, $limit, $offset, $includePrivate): array {
            $dialect          = $this->dialect();
            [$where, $params] = $this->liveIn($branchId);
            $term             = trim($term);

            if (!$includePrivate) {
                $where .= ' AND (is_private IS NULL OR is_private = :notprivate)';
                $params['notprivate'] = 0;
            }

            if ($term !== '') {
                // ── ONE PLACEHOLDER PER COLUMN, AND THAT IS NOT TIDINESS ──
                //
                // This clause used to bind a single `:term` and name it three
                // times. SQLite accepts that; MySQL and PostgreSQL, prepared
                // NATIVELY, do not — PDO counts the placeholders in the SQL,
                // finds three, is handed one, and throws
                // `SQLSTATE[HY093]: Invalid parameter number`.
                //
                // Native prepares are the DEFAULT (`MultiDriverDatabaseAdapter`
                // emulates only when `DB_EMULATE_PREPARES` is on), so on every
                // MySQL deployment searching a patient by name answered 500 —
                // and did so from the day this was written, invisibly, because
                // the console had no search box to send `q` from. The test
                // suites run on SQLite, where it passes.
                $value   = $dialect->likeValue($term);
                $clauses = [];

                foreach (['full_name', 'phone', 'patient_no'] as $i => $column) {
                    $placeholder          = 'term' . $i;
                    $params[$placeholder] = $value;
                    $clauses[]            = $dialect->like($column, ':' . $placeholder);
                }

                $where .= ' AND (' . implode(' OR ', $clauses) . ')';
            }

            $total = $this->db->queryOne('SELECT COUNT(*) AS total FROM hms_patients WHERE ' . $where, $params);

            // ── WHO IS LOOKING AFTER THIS PATIENT ────────────────────────
            //
            // "Add a Doctor column showing the assigned doctor, so any role
            // viewing patients knows who will work on each one."
            //
            // A patient has no doctor; a VISIT does. So the answer is the
            // doctor on their most recent visit that has one — and "that has
            // one" is the part that matters: a patient registered this
            // morning and not yet seen has a visit with a null doctor_id, and
            // taking the latest visit unconditionally would then report NO
            // doctor for somebody who has been under the same one for a year.
            //
            // A correlated subquery rather than a join: a join to "the latest
            // visit" needs either a window function or a GROUP BY the four
            // drivers spell differently, and this runs once per row of a page
            // of twenty-five.
            //
            // `$dialect->page(1)`, not a literal LIMIT: SQL Server has none
            // and spells it OFFSET/FETCH — which is also why the ORDER BY
            // above it is mandatory there rather than merely correct.
            //
            // The placeholder is added AFTER the COUNT above, which does not
            // name it: a native prepare counts the placeholders in its own SQL
            // and throws HY093 when it is handed one too many.
            $params['livevisit'] = 0;

            $doctor = '(SELECT u.full_name FROM hms_visits v'
                . ' INNER JOIN hms_users u ON u.id = v.doctor_id'
                . ' WHERE v.patient_id = hms_patients.id'
                . ' AND v.doctor_id IS NOT NULL AND v.is_voided = :livevisit'
                . ' ORDER BY v.created_at DESC, v.rev DESC, v.id DESC'
                . $dialect->page(1) . ') AS doctor_name';

            $rows = $this->db->query(
                'SELECT *, ' . $doctor . ' FROM hms_patients WHERE ' . $where
                . ' ORDER BY created_at DESC, rev DESC, id DESC' . $dialect->page($limit, $offset),
                $params,
            );

            return [
                'data'  => self::normaliseAll($rows, [], ['age_years']),
                'total' => (int) ($total['total'] ?? 0),
            ];
        });
    }

    /**
     * The rows FR-1.3's duplicate warning is judged against.
     *
     * Narrowed in SQL by the two things a duplicate shares — the phone's last
     * nine digits, or any word of the name — and then scored in PHP by
     * {@see \Plugins\Hospital\Domain\Services\DuplicateMatch}. Scoring the
     * whole table would be correct and would also take the registration desk
     * out of its two-second budget on the day the hospital hits 50,000
     * patients, which is precisely when duplicates start mattering.
     *
     * @return list<array<string, mixed>>
     */
    public function similarTo(?string $branchId, string $fullName, ?string $phone, int $limit = 25): array
    {
        return $this->guard('look for duplicate patients', function () use ($branchId, $fullName, $phone, $limit): array {
            $dialect          = $this->dialect();
            [$where, $params] = $this->liveIn($branchId);

            $clauses = [];

            $digits = preg_replace('/\D+/', '', (string) $phone) ?? '';

            if (\strlen($digits) >= 6) {
                // The last nine digits identify a Ugandan number however it was
                // typed — 0772…, +256772…, 256772…
                $params['phone'] = $dialect->likeValue(substr($digits, -9));
                $clauses[]       = $dialect->like('phone', ':phone');
            }

            $words = preg_split('/\s+/', trim($fullName), -1, PREG_SPLIT_NO_EMPTY) ?: [];

            foreach (array_slice($words, 0, 3) as $i => $word) {
                if (mb_strlen($word) < 3) {
                    continue;   // initials match everybody
                }

                $params['name' . $i] = $dialect->likeValue($word);
                $clauses[]           = $dialect->like('full_name', ':name' . $i);
            }

            if ($clauses === []) {
                return [];
            }

            return self::normaliseAll(
                $this->db->query(
                    'SELECT id, patient_no, full_name, phone, sex, dob, age_years FROM hms_patients'
                    . ' WHERE ' . $where . ' AND (' . implode(' OR ', $clauses) . ')'
                    . ' ORDER BY created_at DESC, rev DESC, id DESC' . $dialect->page($limit),
                    $params,
                ),
                [],
                ['age_years'],
            );
        });
    }

    /**
     * Find a patient EVEN IF it has been merged away.
     *
     * {@see find()} excludes voided rows, and a merged record is voided — so
     * a second attempt to merge the same duplicate would be told "that
     * patient was not found", which is true and useless. The point of keeping
     * `merged_into_id` is to be able to say where the history went, and that
     * needs a lookup that can still see the row.
     *
     * @return array<string, mixed>|null
     */
    public function findEvenIfMerged(string $id, ?string $branchId): ?array
    {
        return $this->guard('read a patient', function () use ($id, $branchId): ?array {
            $where  = 'id = :id';
            $params = ['id' => $id];

            if ($branchId !== null) {
                $where .= ' AND branch_id = :branch';
                $params['branch'] = $branchId;
            }

            $row = $this->db->queryOne('SELECT * FROM hms_patients WHERE ' . $where, $params);

            return $row === null ? null : self::normalise($row, ['is_private'], ['age_years']);
        });
    }

    /**
     * The private records only — the second of the two menu items the system
     * this replaces had under Privacy Settings.
     *
     * @return array{data: list<array<string, mixed>>, total: int}
     */
    public function privateOnly(?string $branchId, int $limit, int $offset): array
    {
        return $this->guard('list private patients', function () use ($branchId, $limit, $offset): array {
            [$where, $params] = $this->liveIn($branchId);
            $where .= ' AND is_private = :private';
            $params['private'] = 1;

            $total = $this->db->queryOne('SELECT COUNT(*) AS total FROM hms_patients WHERE ' . $where, $params);

            $rows = $this->db->query(
                'SELECT * FROM hms_patients WHERE ' . $where
                . ' ORDER BY full_name ASC' . $this->dialect()->page($limit, $offset),
                $params,
            );

            return [
                'data'  => self::normaliseAll($rows, ['is_private'], ['age_years']),
                'total' => (int) ($total['total'] ?? 0),
            ];
        });
    }

    /**
     * Move every row that points at one patient to another.
     *
     * Done in SQL, table by table, inside the caller's transaction. The
     * alternative — reading each row and rewriting it — would be thousands of
     * statements for a patient with a long history, and a half-finished merge
     * is a patient whose record is in two places.
     *
     * @param  list<string> $tables  table => the column naming a patient
     * @return array<string, int>    how many rows moved, per table
     */
    public function repointPatient(string $fromId, string $toId, WriteStamp $stamp): array
    {
        return $this->guard('merge patient records', function () use ($fromId, $toId, $stamp): array {
            // Named here, in this file, and never from a request — the
            // HospitalRepository rule about column and table names.
            $tables = [
                'hms_visits'              => 'patient_id',
                'hms_lab_orders'          => 'patient_id',
                'hms_procedure_orders'    => 'patient_id',
                'hms_prescriptions'       => 'patient_id',
                'hms_bills'               => 'patient_id',
                'hms_admissions'          => 'patient_id',
                'hms_appointments'        => 'patient_id',
                'hms_followups'           => 'patient_id',
                'hms_patient_allergies'   => 'patient_id',
                'hms_screenings'          => 'patient_id',
                'hms_referrals'           => 'patient_id',
                'hms_payer_members'       => 'patient_id',
                'hms_claims'              => 'patient_id',
                'hms_preauthorizations'   => 'patient_id',
                'hms_patient_packages'    => 'patient_id',
                'hms_sms_messages'        => 'patient_id',
                // ── The departments added in December 2026 ───────────────
                // A table that carries `patient_id` and is NOT listed here
                // keeps pointing at the record that was merged away. The
                // reads in those departments take the patient from the visit,
                // so a screen answers correctly either way — which is exactly
                // what makes the omission invisible until somebody reports on
                // the stored column instead.
                'hms_diagnoses'           => 'patient_id',
                'hms_imaging_orders'      => 'patient_id',
                'hms_theatre_cases'       => 'patient_id',
            ];

            $moved = [];

            foreach ($tables as $table => $column) {
                $moved[$table] = $this->db->execute(
                    sprintf(
                        'UPDATE %s SET %s = :to, rev = :rev, device_id = :device_id,'
                        . ' updated_at = :updated_at, updated_by = :updated_by'
                        . ' WHERE %s = :from',
                        $table, $column, $column,
                    ),
                    [
                        'to' => $toId, 'from' => $fromId,
                        'rev' => $stamp->rev, 'device_id' => $stamp->deviceId,
                        'updated_at' => $stamp->at, 'updated_by' => $stamp->userId,
                    ],
                );
            }

            return $moved;
        });
    }

    /** @param array<string, mixed> $columns */
    public function insert(array $columns, WriteStamp $stamp): void
    {
        $this->guard('register a patient', fn() => $this->insertRow($columns, $stamp));
    }

    /** @param array<string, mixed> $columns */
    public function update(string $id, array $columns, WriteStamp $stamp): void
    {
        $this->guard('update a patient', fn() => $this->updateRow($id, $columns, $stamp));
    }

    public function void(string $id, string $reason, WriteStamp $stamp): int
    {
        return $this->guard('void a patient', fn(): int => $this->voidRow($id, $reason, $stamp));
    }

    /** 8.3: new patients registered in a window. */
    public function countRegisteredBetween(?string $branchId, string $from, string $to): int
    {
        return $this->guard('count new patients', function () use ($branchId, $from, $to): int {
            [$where, $params] = $this->liveIn($branchId);

            $row = $this->db->queryOne(
                'SELECT COUNT(*) AS total FROM hms_patients WHERE ' . $where
                . ' AND created_at >= :from AND created_at < :to',
                $params + ['from' => $from, 'to' => $to],
            );

            return (int) ($row['total'] ?? 0);
        });
    }
}
