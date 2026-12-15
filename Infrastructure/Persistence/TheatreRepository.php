<?php

declare(strict_types=1);

namespace Plugins\Hospital\Infrastructure\Persistence;

use Plugins\Hospital\Application\Context\WriteStamp;
use Plugins\Hospital\Domain\ValueObjects\TheatreCaseStatus;

/**
 * The operating list, the rooms, the consent, the safety checklist, the count
 * and the operation note.
 *
 * `holdersOf()` is the double-booking check and it is narrow on purpose: one
 * room, one window, the cases that hold it. It runs inside the booking
 * transaction, so two clerks booking the same room at the same moment cannot
 * both succeed on a check made a second earlier.
 *
 * Column names are written here, never taken from a request. Every table is
 * void-not-delete: nothing in this file issues DELETE.
 */
final class TheatreRepository extends HospitalRepository
{
    private const string CASE_SELECT =
        'SELECT c.*, p.full_name AS patient_name, p.patient_no, t.name AS theatre_name, t.code AS theatre_code,'
        . ' su.full_name AS surgeon_name, an.full_name AS anaesthetist_name, sn.full_name AS scrub_nurse_name,'
        . ' v.visit_no'
        . ' FROM hms_theatre_cases c'
        . ' INNER JOIN hms_patients p ON p.id = c.patient_id'
        . ' INNER JOIN hms_theatres t ON t.id = c.theatre_id'
        . ' LEFT JOIN hms_users su ON su.id = c.surgeon_id'
        . ' LEFT JOIN hms_users an ON an.id = c.anaesthetist_id'
        . ' LEFT JOIN hms_users sn ON sn.id = c.scrub_nurse_id'
        . ' LEFT JOIN hms_visits v ON v.id = c.visit_id';

    protected function table(): string
    {
        return 'hms_theatre_cases';
    }

    // ── Rooms ────────────────────────────────────────────────────────────────

    /** @return array{data: list<array<string, mixed>>, total: int} */
    public function theatres(?string $branchId, array $filters, int $limit, int $offset): array
    {
        return $this->guard('read the theatres', function () use ($branchId, $filters, $limit, $offset): array {
            [$where, $params] = $this->liveIn($branchId, 't');

            if (($filters['is_active'] ?? null) !== null) {
                $where .= ' AND t.is_active = :active';
                $params['active'] = $filters['is_active'] ? 1 : 0;
            }

            if (($filters['theatre_type'] ?? null) !== null && $filters['theatre_type'] !== '') {
                $where .= ' AND t.theatre_type = :theatre_type';
                $params['theatre_type'] = (string) $filters['theatre_type'];
            }

            $total = $this->db->queryOne('SELECT COUNT(*) AS n FROM hms_theatres t WHERE ' . $where, $params);

            $rows = $this->db->query(
                'SELECT t.* FROM hms_theatres t WHERE ' . $where
                . ' ORDER BY t.code ASC' . $this->dialect()->page($limit, $offset),
                $params,
            );

            return ['data' => self::normaliseAll($rows, ['is_active']), 'total' => (int) ($total['n'] ?? 0)];
        });
    }

    /** @return array<string, mixed>|null */
    public function theatre(string $id, ?string $branchId): ?array
    {
        return $this->guard('read a theatre', function () use ($id, $branchId): ?array {
            [$where, $params] = $this->liveIn($branchId, 't');

            $row = $this->db->queryOne(
                'SELECT t.* FROM hms_theatres t WHERE ' . $where . ' AND t.id = :id',
                $params + ['id' => $id],
            );

            return $row === null ? null : self::normalise($row, ['is_active']);
        });
    }

    /** A code is unique per branch even after a void, so this does not filter on is_voided. */
    public function theatreCodeTaken(string $code, ?string $branchId): bool
    {
        return $this->guard('check a theatre code', function () use ($code, $branchId): bool {
            $row = $this->db->queryOne(
                'SELECT COUNT(*) AS n FROM hms_theatres WHERE code = :code AND branch_id ' . ($branchId === null ? 'IS NULL' : '= :branch'),
                ['code' => $code] + ($branchId === null ? [] : ['branch' => $branchId]),
            );

            return (int) ($row['n'] ?? 0) > 0;
        });
    }

    /** @param array<string, mixed> $columns */
    public function insertTheatre(array $columns, WriteStamp $stamp): void
    {
        $this->guard('add a theatre', fn() => $this->insertRow($columns, $stamp, 'hms_theatres'));
    }

    /** @param array<string, mixed> $columns */
    public function updateTheatre(string $id, array $columns, WriteStamp $stamp): void
    {
        $this->guard('update a theatre', fn() => $this->updateRow($id, $columns, $stamp, 'hms_theatres'));
    }

    // ── Cases ────────────────────────────────────────────────────────────────

    /** @return array{data: list<array<string, mixed>>, total: int} */
    public function cases(?string $branchId, array $filters, int $limit, int $offset): array
    {
        return $this->guard('read the theatre list', function () use ($branchId, $filters, $limit, $offset): array {
            [$where, $params] = $this->liveIn($branchId, 'c');

            if (($filters['from'] ?? null) !== null && $filters['from'] !== '') {
                $where .= ' AND c.scheduled_start >= :from';
                $params['from'] = (string) $filters['from'] . ' 00:00:00';
            }

            if (($filters['to'] ?? null) !== null && $filters['to'] !== '') {
                $where .= ' AND c.scheduled_start < :to';
                $params['to'] = (string) $filters['to'] . ' 23:59:59';
            }

            foreach (['theatre_id' => 'theatre_id', 'status' => 'status', 'surgeon_id' => 'surgeon_id', 'priority' => 'priority'] as $key => $column) {
                if (($filters[$key] ?? null) !== null && $filters[$key] !== '') {
                    $where .= sprintf(' AND c.%s = :%s', $column, $key);
                    $params[$key] = (string) $filters[$key];
                }
            }

            $total = $this->db->queryOne('SELECT COUNT(*) AS n FROM hms_theatre_cases c WHERE ' . $where, $params);

            $rows = $this->db->query(
                self::CASE_SELECT . ' WHERE ' . $where
                . ' ORDER BY c.scheduled_start ASC' . $this->dialect()->page($limit, $offset),
                $params,
            );

            return ['data' => self::normaliseAll($rows, [], ['estimated_minutes']), 'total' => (int) ($total['n'] ?? 0)];
        });
    }

    /** @return array<string, mixed>|null */
    public function findCase(string $id, ?string $branchId): ?array
    {
        return $this->guard('read a theatre case', function () use ($id, $branchId): ?array {
            [$where, $params] = $this->liveIn($branchId, 'c');

            $row = $this->db->queryOne(
                self::CASE_SELECT . ' WHERE ' . $where . ' AND c.id = :id',
                $params + ['id' => $id],
            );

            return $row === null ? null : self::normalise($row, [], ['estimated_minutes']);
        });
    }

    /**
     * The cases that hold a room over a window. Only the ones still holding it:
     * a postponed or cancelled case has given the room back.
     *
     * @return list<array<string, mixed>>
     */
    public function holdersOf(string $theatreId, ?string $branchId, string $from, string $to): array
    {
        return $this->guard('read a theatre list', function () use ($theatreId, $branchId, $from, $to): array {
            [$where, $params] = $this->liveIn($branchId, 'c');
            [$names, $statusParams] = self::inClause('hold', self::holdingStatuses());

            return self::normaliseAll($this->db->query(
                'SELECT c.id, c.scheduled_start, c.scheduled_end, c.status FROM hms_theatre_cases c'
                . ' WHERE ' . $where . ' AND c.theatre_id = :theatre'
                . ' AND c.scheduled_start < :to AND c.scheduled_end > :from'
                . ' AND c.status IN (' . $names . ')'
                . ' ORDER BY c.scheduled_start ASC',
                $params + $statusParams + ['theatre' => $theatreId, 'from' => $from, 'to' => $to],
            ));
        });
    }

    /** @param array<string, mixed> $columns */
    public function insertCase(array $columns, WriteStamp $stamp): void
    {
        $this->guard('book a theatre case', fn() => $this->insertRow($columns, $stamp));
    }

    /** @param array<string, mixed> $columns */
    public function updateCase(string $id, array $columns, WriteStamp $stamp): void
    {
        $this->guard('update a theatre case', fn() => $this->updateRow($id, $columns, $stamp));
    }

    public function voidCase(string $id, string $reason, WriteStamp $stamp): int
    {
        return $this->guard('void a theatre case', fn(): int => $this->voidRow($id, $reason, $stamp));
    }

    // ── Consent ──────────────────────────────────────────────────────────────

    /** @return list<array<string, mixed>> */
    public function consents(string $caseId, ?string $branchId): array
    {
        return $this->guard('read consent', function () use ($caseId, $branchId): array {
            [$where, $params] = $this->liveIn($branchId, 'k');

            return self::normaliseAll($this->db->query(
                'SELECT k.* FROM hms_theatre_consents k WHERE ' . $where . ' AND k.case_id = :case'
                . ' ORDER BY k.consented_at ASC, k.rev ASC, k.id ASC',
                $params + ['case' => $caseId],
            ), ['risks_explained']);
        });
    }

    /** @return array<string, mixed>|null */
    public function consent(string $id, ?string $branchId): ?array
    {
        return $this->guard('read a consent', function () use ($id, $branchId): ?array {
            [$where, $params] = $this->liveIn($branchId, 'k');

            $row = $this->db->queryOne(
                'SELECT k.* FROM hms_theatre_consents k WHERE ' . $where . ' AND k.id = :id',
                $params + ['id' => $id],
            );

            return $row === null ? null : self::normalise($row, ['risks_explained']);
        });
    }

    /** @param array<string, mixed> $columns */
    public function insertConsent(array $columns, WriteStamp $stamp): void
    {
        $this->guard('record consent', fn() => $this->insertRow($columns, $stamp, 'hms_theatre_consents'));
    }

    /** @param array<string, mixed> $columns */
    public function updateConsent(string $id, array $columns, WriteStamp $stamp): void
    {
        $this->guard('update consent', fn() => $this->updateRow($id, $columns, $stamp, 'hms_theatre_consents'));
    }

    public function voidConsent(string $id, string $reason, WriteStamp $stamp): int
    {
        return $this->guard('void consent', fn(): int => $this->voidRow($id, $reason, $stamp, 'hms_theatre_consents'));
    }

    // ── Safety checklist ─────────────────────────────────────────────────────

    /** @return list<array<string, mixed>> */
    public function checklists(string $caseId, ?string $branchId): array
    {
        return $this->guard('read the safety checklist', function () use ($caseId, $branchId): array {
            [$where, $params] = $this->liveIn($branchId, 'k');

            return self::normaliseAll($this->db->query(
                'SELECT k.* FROM hms_theatre_checklists k WHERE ' . $where . ' AND k.case_id = :case'
                . ' ORDER BY k.completed_at ASC, k.rev ASC, k.id ASC',
                $params + ['case' => $caseId],
            ));
        });
    }

    /** @return array<string, mixed>|null */
    public function checklist(string $id, ?string $branchId): ?array
    {
        return $this->guard('read a checklist answer', function () use ($id, $branchId): ?array {
            [$where, $params] = $this->liveIn($branchId, 'k');

            $row = $this->db->queryOne(
                'SELECT k.* FROM hms_theatre_checklists k WHERE ' . $where . ' AND k.id = :id',
                $params + ['id' => $id],
            );

            return $row === null ? null : self::normalise($row);
        });
    }

    /** The live answer to one question in one phase, if one was recorded. */
    public function checklistItem(string $caseId, string $phase, string $code, ?string $branchId): ?array
    {
        return $this->guard('read a checklist answer', function () use ($caseId, $phase, $code, $branchId): ?array {
            [$where, $params] = $this->liveIn($branchId, 'k');

            $row = $this->db->queryOne(
                'SELECT k.* FROM hms_theatre_checklists k WHERE ' . $where
                . ' AND k.case_id = :case AND k.phase = :phase AND k.item_code = :code',
                $params + ['case' => $caseId, 'phase' => $phase, 'code' => $code],
            );

            return $row === null ? null : self::normalise($row);
        });
    }

    /** @param array<string, mixed> $columns */
    public function insertChecklist(array $columns, WriteStamp $stamp): void
    {
        $this->guard('record a checklist answer', fn() => $this->insertRow($columns, $stamp, 'hms_theatre_checklists'));
    }

    /** @param array<string, mixed> $columns */
    public function updateChecklist(string $id, array $columns, WriteStamp $stamp): void
    {
        $this->guard('update a checklist answer', fn() => $this->updateRow($id, $columns, $stamp, 'hms_theatre_checklists'));
    }

    public function voidChecklist(string $id, string $reason, WriteStamp $stamp): int
    {
        return $this->guard('void a checklist answer', fn(): int => $this->voidRow($id, $reason, $stamp, 'hms_theatre_checklists'));
    }

    // ── Counts ───────────────────────────────────────────────────────────────

    /** @return list<array<string, mixed>> */
    public function counts(string $caseId, ?string $branchId, bool $unreconciledOnly = false): array
    {
        return $this->guard('read the counts', function () use ($caseId, $branchId, $unreconciledOnly): array {
            [$where, $params] = $this->liveIn($branchId, 'k');

            if ($unreconciledOnly) {
                $where .= ' AND k.reconciled = :reconciled';
                $params['reconciled'] = 0;
            }

            return self::normaliseAll($this->db->query(
                'SELECT k.* FROM hms_theatre_counts k WHERE ' . $where . ' AND k.case_id = :case'
                . ' ORDER BY k.counted_at ASC, k.rev ASC, k.id ASC',
                $params + ['case' => $caseId],
            ), ['reconciled'], ['count_before', 'count_after']);
        });
    }

    /** @return array<string, mixed>|null */
    public function count(string $id, ?string $branchId): ?array
    {
        return $this->guard('read a count', function () use ($id, $branchId): ?array {
            [$where, $params] = $this->liveIn($branchId, 'k');

            $row = $this->db->queryOne(
                'SELECT k.* FROM hms_theatre_counts k WHERE ' . $where . ' AND k.id = :id',
                $params + ['id' => $id],
            );

            return $row === null ? null : self::normalise($row, ['reconciled'], ['count_before', 'count_after']);
        });
    }

    /** @param array<string, mixed> $columns */
    public function insertCount(array $columns, WriteStamp $stamp): void
    {
        $this->guard('record a count', fn() => $this->insertRow($columns, $stamp, 'hms_theatre_counts'));
    }

    /** @param array<string, mixed> $columns */
    public function updateCount(string $id, array $columns, WriteStamp $stamp): void
    {
        $this->guard('update a count', fn() => $this->updateRow($id, $columns, $stamp, 'hms_theatre_counts'));
    }

    public function voidCount(string $id, string $reason, WriteStamp $stamp): int
    {
        return $this->guard('void a count', fn(): int => $this->voidRow($id, $reason, $stamp, 'hms_theatre_counts'));
    }

    // ── Operation notes ──────────────────────────────────────────────────────

    /** @return array<string, mixed>|null */
    public function noteOfCase(string $caseId, ?string $branchId): ?array
    {
        return $this->guard('read the operation note', function () use ($caseId, $branchId): ?array {
            [$where, $params] = $this->liveIn($branchId, 'n');

            $row = $this->db->queryOne(
                'SELECT n.* FROM hms_operation_notes n WHERE ' . $where . ' AND n.case_id = :case',
                $params + ['case' => $caseId],
            );

            return $row === null ? null : self::normalise($row, ['differs_from_planned'], ['blood_loss_ml', 'amendment_count']);
        });
    }

    /** @return array<string, mixed>|null */
    public function note(string $id, ?string $branchId): ?array
    {
        return $this->guard('read an operation note', function () use ($id, $branchId): ?array {
            [$where, $params] = $this->liveIn($branchId, 'n');

            $row = $this->db->queryOne(
                'SELECT n.*, c.planned_procedure, c.scheduled_start, c.theatre_id, p.full_name AS patient_name'
                . ' FROM hms_operation_notes n'
                . ' INNER JOIN hms_theatre_cases c ON c.id = n.case_id'
                . ' INNER JOIN hms_patients p ON p.id = c.patient_id'
                . ' WHERE ' . $where . ' AND n.id = :id',
                $params + ['id' => $id],
            );

            return $row === null ? null : self::normalise($row, ['differs_from_planned'], ['blood_loss_ml', 'amendment_count']);
        });
    }

    /** @return array{data: list<array<string, mixed>>, total: int} */
    public function notes(?string $branchId, array $filters, int $limit, int $offset): array
    {
        return $this->guard('read the operation notes', function () use ($branchId, $filters, $limit, $offset): array {
            [$where, $params] = $this->liveIn($branchId, 'n');

            if (($filters['from'] ?? null) !== null && $filters['from'] !== '') {
                $where .= ' AND n.written_at >= :from';
                $params['from'] = (string) $filters['from'] . ' 00:00:00';
            }

            if (($filters['to'] ?? null) !== null && $filters['to'] !== '') {
                $where .= ' AND n.written_at < :to';
                $params['to'] = (string) $filters['to'] . ' 23:59:59';
            }

            if (($filters['differs_only'] ?? false) === true) {
                $where .= ' AND n.differs_from_planned = :differs';
                $params['differs'] = 1;
            }

            $from = ' FROM hms_operation_notes n'
                . ' INNER JOIN hms_theatre_cases c ON c.id = n.case_id'
                . ' INNER JOIN hms_patients p ON p.id = c.patient_id'
                . ' WHERE ' . $where;

            $total = $this->db->queryOne('SELECT COUNT(*) AS n' . $from, $params);

            $rows = $this->db->query(
                'SELECT n.*, c.planned_procedure, c.scheduled_start, p.full_name AS patient_name' . $from
                . ' ORDER BY n.written_at DESC, n.rev DESC, n.id DESC' . $this->dialect()->page($limit, $offset),
                $params,
            );

            return [
                'data'  => self::normaliseAll($rows, ['differs_from_planned'], ['blood_loss_ml', 'amendment_count']),
                'total' => (int) ($total['n'] ?? 0),
            ];
        });
    }

    /** @param array<string, mixed> $columns */
    public function insertNote(array $columns, WriteStamp $stamp): void
    {
        $this->guard('write the operation note', fn() => $this->insertRow($columns, $stamp, 'hms_operation_notes'));
    }

    /** @param array<string, mixed> $columns */
    public function updateNote(string $id, array $columns, WriteStamp $stamp): void
    {
        $this->guard('amend the operation note', fn() => $this->updateRow($id, $columns, $stamp, 'hms_operation_notes'));
    }

    public function voidNote(string $id, string $reason, WriteStamp $stamp): int
    {
        return $this->guard('void the operation note', fn(): int => $this->voidRow($id, $reason, $stamp, 'hms_operation_notes'));
    }

    /** @return list<array<string, mixed>> */
    public function amendments(string $noteId): array
    {
        return $this->guard('read the amendment trail', fn(): array => self::normaliseAll($this->db->query(
            'SELECT a.* FROM hms_operation_note_amendments a'
            . ' WHERE a.note_id = :note AND a.is_voided = :live ORDER BY a.amended_at ASC, a.rev ASC, a.id ASC',
            ['note' => $noteId, 'live' => 0],
        )));
    }

    /** @param array<string, mixed> $columns */
    public function insertAmendment(array $columns, WriteStamp $stamp): void
    {
        $this->guard('record an amendment', fn() => $this->insertRow($columns, $stamp, 'hms_operation_note_amendments'));
    }

    // ── Internals ────────────────────────────────────────────────────────────

    /** @return list<string> */
    private static function holdingStatuses(): array
    {
        return array_values(array_map(
            static fn(TheatreCaseStatus $s): string => $s->value,
            array_filter(TheatreCaseStatus::cases(), static fn(TheatreCaseStatus $s): bool => $s->holdsTheatre()),
        ));
    }
}
