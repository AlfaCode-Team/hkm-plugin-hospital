<?php

declare(strict_types=1);

namespace Plugins\Hospital\Infrastructure\Persistence;

use Plugins\Hospital\Application\Context\WriteStamp;

/**
 * The diary, the recall list and the rota.
 *
 * `slotsHeldBy()` is the double-booking check, and it is narrow on purpose: it
 * asks only for the bookings that could possibly clash — one staff member, one
 * day — rather than reading the diary and filtering in PHP. The clash test
 * runs while a clerk is on the phone to a patient.
 */
final class ScheduleRepository extends HospitalRepository
{
    protected function table(): string
    {
        return 'hms_appointments';
    }

    // ── Appointments ─────────────────────────────────────────────────────────

    /** @param array<string, mixed> $columns */
    public function insertAppointment(array $columns, WriteStamp $stamp): void
    {
        $this->guard('book an appointment', fn() => $this->insertRow($columns, $stamp));
    }

    /** @param array<string, mixed> $columns */
    public function updateAppointment(string $id, array $columns, WriteStamp $stamp): void
    {
        $this->guard('update an appointment', fn() => $this->updateRow($id, $columns, $stamp));
    }

    /** @return array<string, mixed>|null */
    public function appointment(string $id, ?string $branchId): ?array
    {
        return $this->guard('read an appointment', function () use ($id, $branchId): ?array {
            [$where, $params] = $this->liveIn($branchId, 'a');

            $row = $this->db->queryOne(
                $this->appointmentSelect() . ' WHERE ' . $where . ' AND a.id = :id',
                $params + ['id' => $id],
            );

            return $row === null ? null : self::normalise($row);
        });
    }

    /**
     * The bookings one staff member already holds over a window.
     *
     * Only the live ones: a cancelled slot is a slot the clinic got back, and
     * including it would refuse a booking on the grounds of one that is not
     * happening.
     *
     * @return list<array<string, mixed>>
     */
    public function slotsHeldBy(?string $staffId, ?string $branchId, string $from, string $to): array
    {
        if ($staffId === null) {
            // Nobody named means nobody to double-book. A clinic that books
            // "a doctor, any doctor" is telling you it will sort the person
            // out on the day, and inventing a clash there would refuse the
            // way most appointments are actually made.
            return [];
        }

        return $this->guard('read a staff diary', function () use ($staffId, $branchId, $from, $to): array {
            [$where, $params] = $this->liveIn($branchId, 'a');

            return self::normaliseAll($this->db->query(
                'SELECT a.id, a.starts_at, a.ends_at, a.status FROM hms_appointments a'
                . ' WHERE ' . $where . ' AND a.staff_id = :staff'
                . ' AND a.starts_at < :to AND a.ends_at > :from'
                . " AND a.status IN ('booked', 'confirmed', 'arrived')"
                . ' ORDER BY a.starts_at ASC, a.rev ASC, a.id ASC',
                $params + ['staff' => $staffId, 'from' => $from, 'to' => $to],
            ));
        });
    }

    /** @return array{data: list<array<string, mixed>>, total: int} */
    public function appointments(?string $branchId, array $filters, int $limit, int $offset): array
    {
        return $this->guard('read the diary', function () use ($branchId, $filters, $limit, $offset): array {
            [$where, $params] = $this->liveIn($branchId, 'a');

            foreach (['status' => 'status', 'staff_id' => 'staff_id', 'patient_id' => 'patient_id'] as $key => $column) {
                if (($filters[$key] ?? null) !== null && $filters[$key] !== '') {
                    $where .= sprintf(' AND a.%s = :%s', $column, $key);
                    $params[$key] = (string) $filters[$key];
                }
            }

            if (($filters['speciality'] ?? null) !== null && $filters['speciality'] !== '') {
                $where .= ' AND a.speciality = :speciality';
                $params['speciality'] = (string) $filters['speciality'];
            }

            if (($filters['from'] ?? null) !== null && $filters['from'] !== '') {
                $where .= ' AND a.starts_at >= :from';
                $params['from'] = (string) $filters['from'];
            }

            if (($filters['to'] ?? null) !== null && $filters['to'] !== '') {
                $where .= ' AND a.starts_at < :to';
                $params['to'] = (string) $filters['to'];
            }

            // The missed-appointment sweep: still holding a slot, long past.
            if (($filters['missed_before'] ?? null) !== null && $filters['missed_before'] !== '') {
                $where .= " AND a.status IN ('booked', 'confirmed') AND a.starts_at < :missed";
                $params['missed'] = (string) $filters['missed_before'];
            }

            $total = $this->db->queryOne('SELECT COUNT(*) AS n FROM hms_appointments a WHERE ' . $where, $params);

            $rows = $this->db->query(
                $this->appointmentSelect() . ' WHERE ' . $where
                . ' ORDER BY a.starts_at ASC, a.rev ASC, a.id ASC' . $this->dialect()->page($limit, $offset),
                $params,
            );

            return ['data' => self::normaliseAll($rows), 'total' => (int) ($total['n'] ?? 0)];
        });
    }

    // ── Follow-ups ───────────────────────────────────────────────────────────

    /** @param array<string, mixed> $columns */
    public function insertFollowup(array $columns, WriteStamp $stamp): void
    {
        $this->guard('record a follow-up', fn() => $this->insertRow($columns, $stamp, 'hms_followups'));
    }

    /** @param array<string, mixed> $columns */
    public function updateFollowup(string $id, array $columns, WriteStamp $stamp): void
    {
        $this->guard('update a follow-up', fn() => $this->updateRow($id, $columns, $stamp, 'hms_followups'));
    }

    /** @return array<string, mixed>|null */
    public function followup(string $id, ?string $branchId): ?array
    {
        return $this->guard('read a follow-up', function () use ($id, $branchId): ?array {
            [$where, $params] = $this->liveIn($branchId, 'f');

            $row = $this->db->queryOne(
                'SELECT f.*, p.full_name AS patient_name, p.patient_no, p.phone AS patient_phone'
                . ' FROM hms_followups f INNER JOIN hms_patients p ON p.id = f.patient_id'
                . ' WHERE ' . $where . ' AND f.id = :id',
                $params + ['id' => $id],
            );

            return $row === null ? null : self::normalise($row);
        });
    }

    /** @return array{data: list<array<string, mixed>>, total: int} */
    public function followups(?string $branchId, array $filters, int $limit, int $offset): array
    {
        return $this->guard('read the recall list', function () use ($branchId, $filters, $limit, $offset): array {
            [$where, $params] = $this->liveIn($branchId, 'f');

            foreach (['status' => 'status', 'patient_id' => 'patient_id', 'assigned_to' => 'assigned_to'] as $key => $column) {
                if (($filters[$key] ?? null) !== null && $filters[$key] !== '') {
                    $where .= sprintf(' AND f.%s = :%s', $column, $key);
                    $params[$key] = (string) $filters[$key];
                }
            }

            if (($filters['due_by'] ?? null) !== null && $filters['due_by'] !== '') {
                $where .= ' AND f.due_on <= :due_by';
                $params['due_by'] = (string) $filters['due_by'];
            }

            $total = $this->db->queryOne('SELECT COUNT(*) AS n FROM hms_followups f WHERE ' . $where, $params);

            $rows = $this->db->query(
                'SELECT f.*, p.full_name AS patient_name, p.patient_no, p.phone AS patient_phone'
                . ' FROM hms_followups f INNER JOIN hms_patients p ON p.id = f.patient_id'
                . ' WHERE ' . $where . ' ORDER BY f.due_on ASC, f.rev ASC, f.id ASC' . $this->dialect()->page($limit, $offset),
                $params,
            );

            return ['data' => self::normaliseAll($rows), 'total' => (int) ($total['n'] ?? 0)];
        });
    }

    // ── Rota ─────────────────────────────────────────────────────────────────

    /** @param array<string, mixed> $columns */
    public function insertRota(array $columns, WriteStamp $stamp): void
    {
        $this->guard('add a rota line', fn() => $this->insertRow($columns, $stamp, 'hms_staff_schedules'));
    }

    /** @param array<string, mixed> $columns */
    public function updateRota(string $id, array $columns, WriteStamp $stamp): void
    {
        $this->guard('update a rota line', fn() => $this->updateRow($id, $columns, $stamp, 'hms_staff_schedules'));
    }

    public function voidRota(string $id, string $reason, WriteStamp $stamp): int
    {
        return $this->guard('remove a rota line',
            fn(): int => $this->voidRow($id, $reason, $stamp, 'hms_staff_schedules'));
    }

    /** @return list<array<string, mixed>> */
    public function rota(?string $branchId, array $filters): array
    {
        return $this->guard('read the rota', function () use ($branchId, $filters): array {
            [$where, $params] = $this->liveIn($branchId, 's');

            if (($filters['user_id'] ?? null) !== null && $filters['user_id'] !== '') {
                $where .= ' AND s.user_id = :user';
                $params['user'] = (string) $filters['user_id'];
            }

            if (($filters['department'] ?? null) !== null && $filters['department'] !== '') {
                $where .= ' AND s.department = :department';
                $params['department'] = (string) $filters['department'];
            }

            // One day: the standing rota line for that weekday, PLUS anything
            // dated to that exact day. Both, because a Saturday clinic is an
            // exception to a rota and not a replacement for it.
            if (($filters['on_date'] ?? null) !== null && $filters['on_date'] !== '') {
                $where .= ' AND (s.on_date = :on_date OR (s.on_date IS NULL AND s.weekday = :weekday))';
                $params['on_date'] = (string) $filters['on_date'];
                $params['weekday'] = (int) (new \DateTimeImmutable((string) $filters['on_date']))->format('w');
            }

            return self::normaliseAll(
                $this->db->query(
                    'SELECT s.*, u.full_name AS staff_name, u.username FROM hms_staff_schedules s'
                    . ' INNER JOIN hms_users u ON u.id = s.user_id'
                    . ' WHERE ' . $where . ' ORDER BY s.weekday ASC, s.on_date ASC, s.starts_at ASC, s.rev ASC, s.id ASC',
                    $params,
                ),
                ['is_active'],
                ['weekday'],
            );
        });
    }

    // ── Leave ────────────────────────────────────────────────────────────────

    /** @param array<string, mixed> $columns */
    public function insertLeave(array $columns, WriteStamp $stamp): void
    {
        $this->guard('apply for leave', fn() => $this->insertRow($columns, $stamp, 'hms_leave_requests'));
    }

    /** @param array<string, mixed> $columns */
    public function updateLeave(string $id, array $columns, WriteStamp $stamp): void
    {
        $this->guard('decide a leave request', fn() => $this->updateRow($id, $columns, $stamp, 'hms_leave_requests'));
    }

    /** @return array<string, mixed>|null */
    public function leave(string $id, ?string $branchId): ?array
    {
        return $this->guard('read a leave request', function () use ($id, $branchId): ?array {
            [$where, $params] = $this->liveIn($branchId, 'l');

            $row = $this->db->queryOne(
                'SELECT l.*, u.full_name AS staff_name, u.username FROM hms_leave_requests l'
                . ' INNER JOIN hms_users u ON u.id = l.user_id'
                . ' WHERE ' . $where . ' AND l.id = :id',
                $params + ['id' => $id],
            );

            return $row === null ? null : self::normalise($row, [], ['days']);
        });
    }

    /** @return array{data: list<array<string, mixed>>, total: int} */
    public function leaveRequests(?string $branchId, array $filters, int $limit, int $offset): array
    {
        return $this->guard('read the leave requests', function () use ($branchId, $filters, $limit, $offset): array {
            [$where, $params] = $this->liveIn($branchId, 'l');

            foreach (['status' => 'status', 'user_id' => 'user_id', 'leave_type' => 'leave_type'] as $key => $column) {
                if (($filters[$key] ?? null) !== null && $filters[$key] !== '') {
                    $where .= sprintf(' AND l.%s = :%s', $column, $key);
                    $params[$key] = (string) $filters[$key];
                }
            }

            if (($filters['overlapping_from'] ?? null) !== null && $filters['overlapping_from'] !== '') {
                $where .= ' AND l.to_date >= :ofrom AND l.from_date <= :oto';
                $params['ofrom'] = (string) $filters['overlapping_from'];
                $params['oto']   = (string) $filters['overlapping_to'];
            }

            $total = $this->db->queryOne('SELECT COUNT(*) AS n FROM hms_leave_requests l WHERE ' . $where, $params);

            $rows = $this->db->query(
                'SELECT l.*, u.full_name AS staff_name, u.username FROM hms_leave_requests l'
                . ' INNER JOIN hms_users u ON u.id = l.user_id'
                . ' WHERE ' . $where . ' ORDER BY l.from_date DESC, l.rev DESC, l.id DESC' . $this->dialect()->page($limit, $offset),
                $params,
            );

            return ['data' => self::normaliseAll($rows, [], ['days']), 'total' => (int) ($total['n'] ?? 0)];
        });
    }

    private function appointmentSelect(): string
    {
        return 'SELECT a.*, p.full_name AS patient_name, p.patient_no, p.phone AS patient_phone,'
            . ' u.full_name AS staff_name'
            . ' FROM hms_appointments a'
            . ' INNER JOIN hms_patients p ON p.id = a.patient_id'
            . ' LEFT JOIN hms_users u ON u.id = a.staff_id';
    }
}
