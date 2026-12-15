<?php

declare(strict_types=1);

namespace Plugins\Hospital\Infrastructure\Persistence;

use Plugins\Hospital\Application\Context\WriteStamp;

/**
 * The blood bank's tables, one repository, for the same reason
 * {@see RadiologyRepository} holds its three: a request, its crossmatches and
 * its transfusion are read as one picture, and splitting them would mean the
 * same joins written in four places.
 *
 * Every table is written through the base class's insert, update and void, so
 * the revision, the branch and the void columns are set in one place. The
 * table name is passed explicitly and is always a literal from this file.
 */
final class BloodBankRepository extends HospitalRepository
{
    protected function table(): string
    {
        return 'hms_blood_units';
    }

    // ── Donors ───────────────────────────────────────────────────────────────

    /**
     * @param  array{q: string, blood_group: ?string, donor_type: ?string, state: string} $filters
     * @return array{data: list<array<string, mixed>>, total: int}
     */
    public function listDonors(?string $branchId, array $filters, ?int $limit, int $offset): array
    {
        return $this->guard('list blood donors', function () use ($branchId, $filters, $limit, $offset): array {
            [$where, $params] = $this->donorWhere($branchId, $filters);

            $total = $this->db->queryOne('SELECT COUNT(*) AS total FROM hms_blood_donors d WHERE ' . $where, $params);

            $sql = 'SELECT d.* FROM hms_blood_donors d WHERE ' . $where . ' ORDER BY d.full_name ASC, d.id ASC';

            if ($limit !== null) {
                $sql .= $this->dialect()->page($limit, $offset);
            }

            return [
                'data'  => self::normaliseAll($this->db->query($sql, $params), ['is_deferred', 'is_active']),
                'total' => (int) ($total['total'] ?? 0),
            ];
        });
    }

    /** @return array<string, mixed>|null */
    public function findDonor(string $id, ?string $branchId): ?array
    {
        return $this->guard('read a blood donor', function () use ($id, $branchId): ?array {
            [$where, $params] = $this->liveIn($branchId, 'd');

            $row = $this->db->queryOne(
                'SELECT d.* FROM hms_blood_donors d WHERE d.id = :id AND ' . $where,
                $params + ['id' => $id],
            );

            return $row === null ? null : self::normalise($row, ['is_deferred', 'is_active']);
        });
    }

    /** @return array<string, mixed>|null */
    public function findDonorByNo(string $donorNo, ?string $branchId): ?array
    {
        return $this->guard('check a donor number', function () use ($donorNo, $branchId): ?array {
            [$where, $params] = $this->liveIn($branchId);

            $row = $this->db->queryOne(
                'SELECT * FROM hms_blood_donors WHERE donor_no = :no AND ' . $where,
                $params + ['no' => $donorNo],
            );

            return $row === null ? null : self::normalise($row, ['is_deferred', 'is_active']);
        });
    }

    /** @param array<string, mixed> $columns */
    public function insertDonor(array $columns, WriteStamp $stamp): void
    {
        $this->guard('register a blood donor', fn() => $this->insertRow($columns, $stamp, 'hms_blood_donors'));
    }

    /** @param array<string, mixed> $columns */
    public function updateDonor(string $id, array $columns, WriteStamp $stamp): void
    {
        $this->guard('update a blood donor', fn() => $this->updateRow($id, $columns, $stamp, 'hms_blood_donors'));
    }

    /** The next donor number on this branch, in the form BD-000001. */
    public function nextDonorNo(?string $branchId): string
    {
        return $this->guard('number a blood donor', function () use ($branchId): string {
            [$where, $params] = $this->liveIn($branchId);

            $row = $this->db->queryOne(
                'SELECT COUNT(*) AS n FROM hms_blood_donors WHERE ' . $where,
                $params,
            );

            return sprintf('BD-%06d', ((int) ($row['n'] ?? 0)) + 1);
        });
    }

    /**
     * @param  array{q: string, blood_group: ?string, donor_type: ?string, state: string} $filters
     * @return array{0: string, 1: array<string, mixed>}
     */
    private function donorWhere(?string $branchId, array $filters): array
    {
        [$where, $params] = $this->liveIn($branchId, 'd');

        if ($filters['state'] === 'active') {
            $where .= ' AND d.is_active = :active';
            $params['active'] = 1;
        } elseif ($filters['state'] === 'inactive') {
            $where .= ' AND d.is_active = :active';
            $params['active'] = 0;
        }

        if ($filters['blood_group'] !== null) {
            $where .= ' AND d.blood_group = :bgroup';
            $params['bgroup'] = $filters['blood_group'];
        }

        if ($filters['donor_type'] !== null) {
            $where .= ' AND d.donor_type = :dtype';
            $params['dtype'] = $filters['donor_type'];
        }

        if ($filters['q'] !== '') {
            $where .= ' AND (' . $this->dialect()->like('d.full_name', ':q') . ' OR '
                . $this->dialect()->like('d.donor_no', ':q') . ')';
            $params['q'] = $this->dialect()->likeValue($filters['q']);
        }

        return [$where, $params];
    }

    // ── Donations ────────────────────────────────────────────────────────────

    /**
     * @param  array{donor_id: ?string, from: ?string, until: ?string, release_decision: ?string} $filters
     * @return array{data: list<array<string, mixed>>, total: int}
     */
    public function listDonations(?string $branchId, array $filters, int $limit, int $offset): array
    {
        return $this->guard('list blood donations', function () use ($branchId, $filters, $limit, $offset): array {
            [$where, $params] = $this->liveIn($branchId, 'b');

            if ($filters['donor_id'] !== null) {
                $where .= ' AND b.donor_id = :donor';
                $params['donor'] = $filters['donor_id'];
            }

            if ($filters['release_decision'] !== null) {
                $where .= ' AND b.release_decision = :decision';
                $params['decision'] = $filters['release_decision'];
            }

            if ($filters['from'] !== null) {
                $where .= ' AND b.collected_at >= :from';
                $params['from'] = $filters['from'];
            }

            if ($filters['until'] !== null) {
                $where .= ' AND b.collected_at < :until';
                $params['until'] = $filters['until'];
            }

            $total = $this->db->queryOne('SELECT COUNT(*) AS total FROM hms_blood_donations b WHERE ' . $where, $params);

            $rows = $this->db->query(
                'SELECT b.*, d.full_name AS donor_name, d.donor_no FROM hms_blood_donations b'
                . ' INNER JOIN hms_blood_donors d ON d.id = b.donor_id'
                . ' WHERE ' . $where . ' ORDER BY b.collected_at DESC, b.rev DESC, b.id DESC'
                . $this->dialect()->page($limit, $offset),
                $params,
            );

            return [
                'data'  => self::normaliseAll($rows, ['is_voided']),
                'total' => (int) ($total['total'] ?? 0),
            ];
        });
    }

    /** @return array<string, mixed>|null */
    public function findDonation(string $id, ?string $branchId): ?array
    {
        return $this->guard('read a blood donation', function () use ($id, $branchId): ?array {
            [$where, $params] = $this->liveIn($branchId, 'b');

            $row = $this->db->queryOne(
                'SELECT b.*, d.full_name AS donor_name, d.donor_no FROM hms_blood_donations b'
                . ' INNER JOIN hms_blood_donors d ON d.id = b.donor_id'
                . ' WHERE b.id = :id AND ' . $where,
                $params + ['id' => $id],
            );

            return $row === null ? null : self::normalise($row, [], ['volume_ml']);
        });
    }

    /** @param array<string, mixed> $columns */
    public function insertDonation(array $columns, WriteStamp $stamp): void
    {
        $this->guard('record a blood donation', fn() => $this->insertRow($columns, $stamp, 'hms_blood_donations'));
    }

    /** @param array<string, mixed> $columns */
    public function updateDonation(string $id, array $columns, WriteStamp $stamp): void
    {
        $this->guard('update a blood donation', fn() => $this->updateRow($id, $columns, $stamp, 'hms_blood_donations'));
    }

    public function voidDonation(string $id, string $reason, WriteStamp $stamp): int
    {
        return $this->guard('void a blood donation', fn(): int => $this->voidRow($id, $reason, $stamp, 'hms_blood_donations'));
    }

    /** @return list<array<string, mixed>> */
    public function donationsOfDonor(string $donorId, ?string $branchId, int $limit = 20): array
    {
        return $this->guard('read a donor\'s donations', function () use ($donorId, $branchId, $limit): array {
            [$where, $params] = $this->liveIn($branchId);

            return self::normaliseAll($this->db->query(
                'SELECT * FROM hms_blood_donations WHERE donor_id = :donor AND ' . $where
                . ' ORDER BY collected_at DESC, rev DESC, id DESC' . $this->dialect()->page($limit),
                $params + ['donor' => $donorId],
            ));
        });
    }

    /** The live donation a donor last gave, by date, for the eligibility check. */
    public function lastCollectionOn(string $donorId, ?string $branchId): ?string
    {
        return $this->guard('read a donor\'s last collection', function () use ($donorId, $branchId): ?string {
            [$where, $params] = $this->liveIn($branchId);

            $row = $this->db->queryOne(
                'SELECT MAX(collected_at) AS last_at FROM hms_blood_donations WHERE donor_id = :donor AND ' . $where,
                $params + ['donor' => $donorId],
            );

            return $row === null || $row['last_at'] === null ? null : substr((string) $row['last_at'], 0, 10);
        });
    }

    /** @param array<string, mixed> $columns */
    public function recordDonorGift(string $donorId, array $columns, WriteStamp $stamp): void
    {
        $this->guard('record a donor\'s gift', fn() => $this->updateRow($donorId, $columns, $stamp, 'hms_blood_donors'));
    }

    // ── Units ────────────────────────────────────────────────────────────────

    /**
     * @param  array{blood_group: ?string, component: ?string, status: ?string, expiring_by: ?string, q: string} $filters
     * @return array{data: list<array<string, mixed>>, total: int}
     */
    public function listUnits(?string $branchId, array $filters, int $limit, int $offset): array
    {
        return $this->guard('list blood units', function () use ($branchId, $filters, $limit, $offset): array {
            [$where, $params] = $this->unitWhere($branchId, $filters);

            $total = $this->db->queryOne('SELECT COUNT(*) AS total FROM hms_blood_units u WHERE ' . $where, $params);

            $rows = $this->db->query(
                'SELECT u.* FROM hms_blood_units u WHERE ' . $where
                . ' ORDER BY u.expires_on ASC, u.unit_no ASC' . $this->dialect()->page($limit, $offset),
                $params,
            );

            return [
                'data'  => self::normaliseAll($rows, ['is_voided'], ['volume_ml']),
                'total' => (int) ($total['total'] ?? 0),
            ];
        });
    }

    /** @return array<string, mixed>|null */
    public function findUnit(string $id, ?string $branchId): ?array
    {
        return $this->guard('read a blood unit', function () use ($id, $branchId): ?array {
            [$where, $params] = $this->liveIn($branchId, 'u');

            $row = $this->db->queryOne(
                'SELECT u.* FROM hms_blood_units u WHERE u.id = :id AND ' . $where,
                $params + ['id' => $id],
            );

            return $row === null ? null : self::normalise($row, ['is_voided'], ['volume_ml']);
        });
    }

    /** @return array<string, mixed>|null */
    public function findUnitByNo(string $unitNo, ?string $branchId): ?array
    {
        return $this->guard('check a unit number', function () use ($unitNo, $branchId): ?array {
            [$where, $params] = $this->liveIn($branchId);

            $row = $this->db->queryOne(
                'SELECT * FROM hms_blood_units WHERE unit_no = :no AND ' . $where,
                $params + ['no' => $unitNo],
            );

            return $row === null ? null : self::normalise($row, ['is_voided'], ['volume_ml']);
        });
    }

    /** @param array<string, mixed> $columns */
    public function insertUnit(array $columns, WriteStamp $stamp): void
    {
        $this->guard('book a blood unit in', fn() => $this->insertRow($columns, $stamp, 'hms_blood_units'));
    }

    /** @param array<string, mixed> $columns */
    public function updateUnit(string $id, array $columns, WriteStamp $stamp): void
    {
        $this->guard('update a blood unit', fn() => $this->updateRow($id, $columns, $stamp, 'hms_blood_units'));
    }

    public function voidUnit(string $id, string $reason, WriteStamp $stamp): int
    {
        return $this->guard('void a blood unit', fn(): int => $this->voidRow($id, $reason, $stamp, 'hms_blood_units'));
    }

    /** @return list<array<string, mixed>> */
    public function unitsOfDonation(string $donationId, ?string $branchId): array
    {
        return $this->guard('read a donation\'s units', function () use ($donationId, $branchId): array {
            [$where, $params] = $this->liveIn($branchId);

            return self::normaliseAll(
                $this->db->query(
                    'SELECT * FROM hms_blood_units WHERE donation_id = :donation AND ' . $where
                    . ' ORDER BY unit_no ASC',
                    $params + ['donation' => $donationId],
                ),
                ['is_voided'],
                ['volume_ml'],
            );
        });
    }

    /**
     * Discard every unit of a donation still on the shelf, with one reason.
     * Used when a screen comes back reactive. Returns how many it discarded.
     */
    public function discardShelfUnitsOf(string $donationId, string $reason, WriteStamp $stamp): int
    {
        return $this->guard('discard a donation\'s units', fn(): int => $this->db->execute(
            'UPDATE hms_blood_units SET status = :to, discard_reason = :reason, reserved_for_request_id = NULL,'
            . ' rev = :rev, device_id = :device_id, updated_at = :updated_at, updated_by = :updated_by'
            . ' WHERE donation_id = :donation AND is_voided = :live AND status IN (:quarantine, :available)',
            [
                'to'         => 'discarded',
                'reason'     => $reason,
                'rev'        => $stamp->rev,
                'device_id'  => $stamp->deviceId,
                'updated_at' => $stamp->at,
                'updated_by' => $stamp->userId,
                'donation'   => $donationId,
                'live'       => 0,
                'quarantine' => 'quarantine',
                'available'  => 'available',
            ],
        ));
    }

    /** Let every quarantined unit of a donation out, once its screen has cleared. */
    public function releaseQuarantineOf(string $donationId, WriteStamp $stamp): int
    {
        return $this->guard('release a donation\'s units', fn(): int => $this->db->execute(
            'UPDATE hms_blood_units SET status = :to, rev = :rev, device_id = :device_id,'
            . ' updated_at = :updated_at, updated_by = :updated_by'
            . ' WHERE donation_id = :donation AND is_voided = :live AND status = :quarantine',
            [
                'to'         => 'available',
                'rev'        => $stamp->rev,
                'device_id'  => $stamp->deviceId,
                'updated_at' => $stamp->at,
                'updated_by' => $stamp->userId,
                'donation'   => $donationId,
                'live'       => 0,
                'quarantine' => 'quarantine',
            ],
        ));
    }

    /**
     * Mark every shelf unit whose date is behind `$today` as expired. Returns
     * how many. Units already issued or transfused are left alone: they have
     * left the fridge and their own record says what happened to them.
     */
    public function expireDue(?string $branchId, string $today, WriteStamp $stamp): int
    {
        return $this->guard('expire blood units', function () use ($branchId, $today, $stamp): int {
            [$where, $params] = $this->liveIn($branchId);

            return $this->db->execute(
                'UPDATE hms_blood_units SET status = :to, rev = :rev, device_id = :device_id,'
                . ' updated_at = :updated_at, updated_by = :updated_by'
                . ' WHERE ' . $where . ' AND expires_on < :today AND status IN (:s1, :s2, :s3)',
                $params + [
                    'to'         => 'expired',
                    'rev'        => $stamp->rev,
                    'device_id'  => $stamp->deviceId,
                    'updated_at' => $stamp->at,
                    'updated_by' => $stamp->userId,
                    'today'      => $today,
                    's1'         => 'quarantine',
                    's2'         => 'available',
                    's3'         => 'reserved',
                ],
            );
        });
    }

    /**
     * The fridge board's source: live units on the shelf and in the process
     * of leaving it, by group and component, with how many expire by a horizon.
     *
     * @return list<array<string, mixed>>
     */
    public function fridgeRows(?string $branchId, string $today, string $horizon): array
    {
        return $this->guard('read the fridge board', function () use ($branchId, $today, $horizon): array {
            [$where, $params] = $this->liveIn($branchId, 'u');

            return self::normaliseAll($this->db->query(
                'SELECT u.component, u.blood_group, u.rhesus, u.status, COUNT(*) AS units,'
                . ' SUM(CASE WHEN u.expires_on <= :horizon AND u.expires_on >= :today THEN 1 ELSE 0 END) AS expiring'
                . ' FROM hms_blood_units u WHERE ' . $where
                . " AND u.status IN ('quarantine', 'available', 'reserved')"
                . ' GROUP BY u.component, u.blood_group, u.rhesus, u.status'
                . ' ORDER BY u.component ASC, u.blood_group ASC, u.rhesus ASC',
                $params + ['horizon' => $horizon, 'today' => $today],
            ), [], ['units', 'expiring']);
        });
    }

    /** @return array{0: string, 1: array<string, mixed>} */
    private function unitWhere(?string $branchId, array $filters): array
    {
        [$where, $params] = $this->liveIn($branchId, 'u');

        if ($filters['blood_group'] !== null) {
            $where .= ' AND u.blood_group = :bgroup';
            $params['bgroup'] = $filters['blood_group'];
        }

        if ($filters['component'] !== null) {
            $where .= ' AND u.component = :component';
            $params['component'] = $filters['component'];
        }

        if ($filters['status'] !== null) {
            $where .= ' AND u.status = :status';
            $params['status'] = $filters['status'];
        }

        if ($filters['expiring_by'] !== null) {
            $where .= ' AND u.expires_on <= :by';
            $params['by'] = $filters['expiring_by'];
        }

        if ($filters['q'] !== '') {
            $where .= ' AND ' . $this->dialect()->like('u.unit_no', ':q');
            $params['q'] = $this->dialect()->likeValue($filters['q']);
        }

        return [$where, $params];
    }

    // ── Prices ───────────────────────────────────────────────────────────────

    /** @return list<array<string, mixed>> */
    public function priceRows(?string $branchId): array
    {
        return $this->guard('read blood prices', function () use ($branchId): array {
            [$where, $params] = $this->liveIn($branchId, 'p');

            return self::normaliseAll($this->db->query(
                'SELECT p.id, p.component, p.service_id, p.is_active, s.price, s.name, s.is_active AS service_active'
                . ' FROM hms_blood_component_prices p'
                . ' INNER JOIN hms_services s ON s.id = p.service_id'
                . ' WHERE ' . $where . ' AND s.is_voided = :svc_live ORDER BY p.component ASC',
                $params + ['svc_live' => 0],
            ), ['is_active', 'service_active'], ['price']);
        });
    }

    /**
     * The live, active price of one component, or null when it is not charged.
     *
     * @return array<string, mixed>|null
     */
    public function activePriceFor(string $component, ?string $branchId): ?array
    {
        return $this->guard('read a blood price', function () use ($component, $branchId): ?array {
            [$where, $params] = $this->liveIn($branchId, 'p');

            $row = $this->db->queryOne(
                'SELECT p.id, p.component, p.service_id, s.price, s.name FROM hms_blood_component_prices p'
                . ' INNER JOIN hms_services s ON s.id = p.service_id'
                . ' WHERE ' . $where . ' AND p.component = :component AND p.is_active = :active'
                . ' AND s.is_voided = :svc_live AND s.is_active = :svc_active',
                $params + ['component' => $component, 'active' => 1, 'svc_live' => 0, 'svc_active' => 1],
            );

            return $row === null ? null : self::normalise($row, [], ['price']);
        });
    }

    /** @return array<string, mixed>|null */
    public function findPrice(string $component, ?string $branchId): ?array
    {
        return $this->guard('read a blood price row', function () use ($component, $branchId): ?array {
            [$where, $params] = $this->liveIn($branchId);

            $row = $this->db->queryOne(
                'SELECT * FROM hms_blood_component_prices WHERE component = :component AND ' . $where,
                $params + ['component' => $component],
            );

            return $row === null ? null : self::normalise($row, ['is_active']);
        });
    }

    /** @param array<string, mixed> $columns */
    public function insertPrice(array $columns, WriteStamp $stamp): void
    {
        $this->guard('set a blood price', fn() => $this->insertRow($columns, $stamp, 'hms_blood_component_prices'));
    }

    /** @param array<string, mixed> $columns */
    public function updatePrice(string $id, array $columns, WriteStamp $stamp): void
    {
        $this->guard('change a blood price', fn() => $this->updateRow($id, $columns, $stamp, 'hms_blood_component_prices'));
    }

    // ── Requests ─────────────────────────────────────────────────────────────

    /**
     * @param  array{status: ?string, urgency: ?string, patient_id: ?string, from: ?string, until: ?string} $filters
     * @return array{data: list<array<string, mixed>>, total: int}
     */
    public function listRequests(?string $branchId, array $filters, int $limit, int $offset): array
    {
        return $this->guard('list blood requests', function () use ($branchId, $filters, $limit, $offset): array {
            [$where, $params] = $this->liveIn($branchId, 'r');

            foreach (['status', 'urgency', 'patient_id'] as $column) {
                if ($filters[$column] !== null) {
                    $where .= ' AND r.' . $column . ' = :f_' . $column;
                    $params['f_' . $column] = $filters[$column];
                }
            }

            if ($filters['from'] !== null) {
                $where .= ' AND r.created_at >= :f_from';
                $params['f_from'] = $filters['from'];
            }

            if ($filters['until'] !== null) {
                $where .= ' AND r.created_at < :f_until';
                $params['f_until'] = $filters['until'];
            }

            $total = $this->db->queryOne('SELECT COUNT(*) AS total FROM hms_blood_requests r WHERE ' . $where, $params);

            $rows = $this->db->query(
                $this->requestSelect() . ' WHERE ' . $where
                . " ORDER BY CASE r.urgency WHEN 'emergency' THEN 0 WHEN 'urgent' THEN 1 ELSE 2 END ASC,"
                . ' r.created_at DESC, r.id DESC' . $this->dialect()->page($limit, $offset),
                $params,
            );

            return [
                'data'  => self::normaliseAll($rows, ['is_voided'], ['units_requested', 'units_issued']),
                'total' => (int) ($total['total'] ?? 0),
            ];
        });
    }

    /** @return array<string, mixed>|null */
    public function findRequest(string $id, ?string $branchId): ?array
    {
        return $this->guard('read a blood request', function () use ($id, $branchId): ?array {
            [$where, $params] = $this->liveIn($branchId, 'r');

            $row = $this->db->queryOne(
                $this->requestSelect() . ' WHERE r.id = :id AND ' . $where,
                $params + ['id' => $id],
            );

            return $row === null ? null : self::normalise($row, ['is_voided'], ['units_requested', 'units_issued']);
        });
    }

    /** @param array<string, mixed> $columns */
    public function insertRequest(array $columns, WriteStamp $stamp): void
    {
        $this->guard('raise a blood request', fn() => $this->insertRow($columns, $stamp, 'hms_blood_requests'));
    }

    /** @param array<string, mixed> $columns */
    public function updateRequest(string $id, array $columns, WriteStamp $stamp): void
    {
        $this->guard('update a blood request', fn() => $this->updateRow($id, $columns, $stamp, 'hms_blood_requests'));
    }

    /** Let go of every unit reserved for a request. Returns how many were released. */
    public function releaseReservationsFor(string $requestId, WriteStamp $stamp): int
    {
        return $this->guard('release a request\'s reservations', fn(): int => $this->db->execute(
            'UPDATE hms_blood_units SET status = :to, reserved_for_request_id = NULL, rev = :rev,'
            . ' device_id = :device_id, updated_at = :updated_at, updated_by = :updated_by'
            . ' WHERE reserved_for_request_id = :request AND status = :reserved',
            [
                'to'         => 'available',
                'rev'        => $stamp->rev,
                'device_id'  => $stamp->deviceId,
                'updated_at' => $stamp->at,
                'updated_by' => $stamp->userId,
                'request'    => $requestId,
                'reserved'   => 'reserved',
            ],
        ));
    }

    private function requestSelect(): string
    {
        return 'SELECT r.*, p.patient_no, p.full_name AS patient_name, v.visit_no'
            . ' FROM hms_blood_requests r'
            . ' INNER JOIN hms_patients p ON p.id = r.patient_id'
            . ' INNER JOIN hms_visits v ON v.id = r.visit_id';
    }

    // ── Crossmatches ─────────────────────────────────────────────────────────

    /**
     * @param  array{request_id: ?string, unit_id: ?string, result: ?string} $filters
     * @return array{data: list<array<string, mixed>>, total: int}
     */
    public function listCrossmatches(?string $branchId, array $filters, int $limit, int $offset): array
    {
        return $this->guard('list crossmatches', function () use ($branchId, $filters, $limit, $offset): array {
            [$where, $params] = $this->liveIn($branchId, 'x');

            foreach (['request_id', 'unit_id', 'result'] as $column) {
                if ($filters[$column] !== null) {
                    $where .= ' AND x.' . $column . ' = :f_' . $column;
                    $params['f_' . $column] = $filters[$column];
                }
            }

            $total = $this->db->queryOne('SELECT COUNT(*) AS total FROM hms_crossmatches x WHERE ' . $where, $params);

            $rows = $this->db->query(
                'SELECT x.*, u.unit_no, u.component FROM hms_crossmatches x'
                . ' INNER JOIN hms_blood_units u ON u.id = x.unit_id WHERE ' . $where
                . ' ORDER BY x.crossmatched_at DESC, x.rev DESC, x.id DESC' . $this->dialect()->page($limit, $offset),
                $params,
            );

            return [
                'data'  => self::normaliseAll($rows, ['is_voided']),
                'total' => (int) ($total['total'] ?? 0),
            ];
        });
    }

    /** @return array<string, mixed>|null */
    public function findCrossmatch(string $id, ?string $branchId): ?array
    {
        return $this->guard('read a crossmatch', function () use ($id, $branchId): ?array {
            [$where, $params] = $this->liveIn($branchId, 'x');

            $row = $this->db->queryOne(
                'SELECT x.*, u.unit_no, u.component FROM hms_crossmatches x'
                . ' INNER JOIN hms_blood_units u ON u.id = x.unit_id'
                . ' WHERE x.id = :id AND ' . $where,
                $params + ['id' => $id],
            );

            return $row === null ? null : self::normalise($row, ['is_voided']);
        });
    }

    /** @param array<string, mixed> $columns */
    public function insertCrossmatch(array $columns, WriteStamp $stamp): void
    {
        $this->guard('record a crossmatch', fn() => $this->insertRow($columns, $stamp, 'hms_crossmatches'));
    }

    /** @param array<string, mixed> $columns */
    public function updateCrossmatch(string $id, array $columns, WriteStamp $stamp): void
    {
        $this->guard('update a crossmatch', fn() => $this->updateRow($id, $columns, $stamp, 'hms_crossmatches'));
    }

    public function voidCrossmatch(string $id, string $reason, WriteStamp $stamp): int
    {
        return $this->guard('void a crossmatch', fn(): int => $this->voidRow($id, $reason, $stamp, 'hms_crossmatches'));
    }

    /** @return list<array<string, mixed>> */
    public function crossmatchesOfRequest(string $requestId, ?string $branchId): array
    {
        return $this->guard('read a request\'s crossmatches', function () use ($requestId, $branchId): array {
            [$where, $params] = $this->liveIn($branchId, 'x');

            return self::normaliseAll($this->db->query(
                'SELECT x.*, u.unit_no, u.component FROM hms_crossmatches x'
                . ' INNER JOIN hms_blood_units u ON u.id = x.unit_id'
                . ' WHERE x.request_id = :request AND ' . $where . ' ORDER BY x.crossmatched_at DESC, x.rev DESC, x.id DESC',
                $params + ['request' => $requestId],
            ), ['is_voided']);
        });
    }

    /**
     * Is there ANY live incompatible crossmatch of this unit against this
     * patient, on any of the patient's requests? An incompatible result binds
     * the patient, not only the request it was run for.
     */
    public function hasIncompatibleForPatient(string $unitId, string $patientId, ?string $branchId): bool
    {
        return $this->guard('check incompatible crossmatches', function () use ($unitId, $patientId, $branchId): bool {
            [$where, $params] = $this->liveIn($branchId, 'x');

            $row = $this->db->queryOne(
                'SELECT x.id FROM hms_crossmatches x INNER JOIN hms_blood_requests r ON r.id = x.request_id'
                . ' WHERE x.unit_id = :unit AND r.patient_id = :patient AND x.result = :bad AND ' . $where
                . $this->dialect()->page(1),
                $params + ['unit' => $unitId, 'patient' => $patientId, 'bad' => 'incompatible'],
            );

            return $row !== null;
        });
    }

    /**
     * The newest live compatible crossmatch of this unit against this request,
     * still in date at `$now`. Its patient group is what issue re-checks the
     * unit's group against.
     *
     * @return array<string, mixed>|null
     */
    public function liveCompatibleFor(string $requestId, string $unitId, string $now, ?string $branchId): ?array
    {
        return $this->guard('read a live crossmatch', function () use ($requestId, $unitId, $now, $branchId): ?array {
            [$where, $params] = $this->liveIn($branchId, 'x');

            $row = $this->db->queryOne(
                'SELECT x.* FROM hms_crossmatches x WHERE x.request_id = :request AND x.unit_id = :unit'
                . ' AND x.result = :ok AND x.valid_until >= :now AND ' . $where
                . ' ORDER BY x.crossmatched_at DESC, x.rev DESC, x.id DESC' . $this->dialect()->page(1),
                $params + ['request' => $requestId, 'unit' => $unitId, 'ok' => 'compatible', 'now' => $now],
            );

            return $row === null ? null : self::normalise($row, ['is_voided']);
        });
    }

    /** Does this unit have any live compatible crossmatch against any request? */
    public function hasAnyCrossmatchOfUnit(string $unitId, ?string $branchId): bool
    {
        return $this->guard('check a unit\'s crossmatches', function () use ($unitId, $branchId): bool {
            [$where, $params] = $this->liveIn($branchId, 'x');

            return $this->db->queryOne(
                'SELECT x.id FROM hms_crossmatches x WHERE x.unit_id = :unit AND ' . $where . $this->dialect()->page(1),
                $params + ['unit' => $unitId],
            ) !== null;
        });
    }

    // ── Transfusions ─────────────────────────────────────────────────────────

    /**
     * @param  array{status: ?string, patient_id: ?string, request_id: ?string, unit_id: ?string} $filters
     * @return array{data: list<array<string, mixed>>, total: int}
     */
    public function listTransfusions(?string $branchId, array $filters, int $limit, int $offset): array
    {
        return $this->guard('list transfusions', function () use ($branchId, $filters, $limit, $offset): array {
            [$where, $params] = $this->liveIn($branchId, 't');

            foreach (['status', 'patient_id', 'request_id', 'unit_id'] as $column) {
                if ($filters[$column] !== null) {
                    $where .= ' AND t.' . $column . ' = :f_' . $column;
                    $params['f_' . $column] = $filters[$column];
                }
            }

            $total = $this->db->queryOne('SELECT COUNT(*) AS total FROM hms_transfusions t WHERE ' . $where, $params);

            $rows = $this->db->query(
                $this->transfusionSelect() . ' WHERE ' . $where
                . ' ORDER BY t.issued_at DESC, t.rev DESC, t.id DESC' . $this->dialect()->page($limit, $offset),
                $params,
            );

            return [
                'data'  => self::normaliseAll($rows, ['is_voided'], ['volume_transfused_ml']),
                'total' => (int) ($total['total'] ?? 0),
            ];
        });
    }

    /** @return array<string, mixed>|null */
    public function findTransfusion(string $id, ?string $branchId): ?array
    {
        return $this->guard('read a transfusion', function () use ($id, $branchId): ?array {
            [$where, $params] = $this->liveIn($branchId, 't');

            $row = $this->db->queryOne(
                $this->transfusionSelect() . ' WHERE t.id = :id AND ' . $where,
                $params + ['id' => $id],
            );

            return $row === null ? null : self::normalise($row, ['is_voided'], ['volume_transfused_ml']);
        });
    }

    /** @param array<string, mixed> $columns */
    public function insertTransfusion(array $columns, WriteStamp $stamp): void
    {
        $this->guard('open a transfusion', fn() => $this->insertRow($columns, $stamp, 'hms_transfusions'));
    }

    /** @param array<string, mixed> $columns */
    public function updateTransfusion(string $id, array $columns, WriteStamp $stamp): void
    {
        $this->guard('update a transfusion', fn() => $this->updateRow($id, $columns, $stamp, 'hms_transfusions'));
    }

    public function voidTransfusion(string $id, string $reason, WriteStamp $stamp): int
    {
        return $this->guard('void a transfusion', fn(): int => $this->voidRow($id, $reason, $stamp, 'hms_transfusions'));
    }

    /** @return list<array<string, mixed>> */
    public function transfusionsOfRequest(string $requestId, ?string $branchId): array
    {
        return $this->guard('read a request\'s transfusions', function () use ($requestId, $branchId): array {
            [$where, $params] = $this->liveIn($branchId, 't');

            return self::normaliseAll(
                $this->db->query(
                    $this->transfusionSelect() . ' WHERE t.request_id = :request AND ' . $where
                    . ' ORDER BY t.issued_at ASC, t.rev ASC, t.id ASC',
                    $params + ['request' => $requestId],
                ),
                ['is_voided'],
                ['volume_transfused_ml'],
            );
        });
    }

    private function transfusionSelect(): string
    {
        return 'SELECT t.*, u.unit_no, u.component, u.blood_group AS unit_blood_group, u.rhesus AS unit_rhesus,'
            . ' p.patient_no, p.full_name AS patient_name, v.visit_no'
            . ' FROM hms_transfusions t'
            . ' INNER JOIN hms_blood_units u ON u.id = t.unit_id'
            . ' INNER JOIN hms_patients p ON p.id = t.patient_id'
            . ' INNER JOIN hms_visits v ON v.id = t.visit_id';
    }

    // ── Reactions ────────────────────────────────────────────────────────────

    /**
     * @param  array{transfusion_id: ?string, severity: ?string} $filters
     * @return array{data: list<array<string, mixed>>, total: int}
     */
    public function listReactions(?string $branchId, array $filters, int $limit, int $offset): array
    {
        return $this->guard('list transfusion reactions', function () use ($branchId, $filters, $limit, $offset): array {
            [$where, $params] = $this->liveIn($branchId, 'rx');

            if ($filters['transfusion_id'] !== null) {
                $where .= ' AND rx.transfusion_id = :f_tx';
                $params['f_tx'] = $filters['transfusion_id'];
            }

            if ($filters['severity'] !== null) {
                $where .= ' AND rx.severity = :f_sev';
                $params['f_sev'] = $filters['severity'];
            }

            $total = $this->db->queryOne('SELECT COUNT(*) AS total FROM hms_transfusion_reactions rx WHERE ' . $where, $params);

            $rows = $this->db->query(
                'SELECT rx.* FROM hms_transfusion_reactions rx WHERE ' . $where
                . ' ORDER BY rx.reported_at DESC, rx.rev DESC, rx.id DESC' . $this->dialect()->page($limit, $offset),
                $params,
            );

            return [
                'data'  => self::normaliseAll($rows, ['is_voided']),
                'total' => (int) ($total['total'] ?? 0),
            ];
        });
    }

    /** @return array<string, mixed>|null */
    public function findReaction(string $id, ?string $branchId): ?array
    {
        return $this->guard('read a transfusion reaction', function () use ($id, $branchId): ?array {
            [$where, $params] = $this->liveIn($branchId, 'rx');

            $row = $this->db->queryOne(
                'SELECT rx.* FROM hms_transfusion_reactions rx WHERE rx.id = :id AND ' . $where,
                $params + ['id' => $id],
            );

            return $row === null ? null : self::normalise($row, ['is_voided']);
        });
    }

    /** @param array<string, mixed> $columns */
    public function insertReaction(array $columns, WriteStamp $stamp): void
    {
        $this->guard('record a transfusion reaction', fn() => $this->insertRow($columns, $stamp, 'hms_transfusion_reactions'));
    }

    /** @param array<string, mixed> $columns */
    public function updateReaction(string $id, array $columns, WriteStamp $stamp): void
    {
        $this->guard('update a transfusion reaction', fn() => $this->updateRow($id, $columns, $stamp, 'hms_transfusion_reactions'));
    }

    public function voidReaction(string $id, string $reason, WriteStamp $stamp): int
    {
        return $this->guard('void a transfusion reaction', fn(): int => $this->voidRow($id, $reason, $stamp, 'hms_transfusion_reactions'));
    }

    /** @return list<array<string, mixed>> */
    public function reactionsOf(string $transfusionId, ?string $branchId): array
    {
        return $this->guard('read a transfusion\'s reactions', function () use ($transfusionId, $branchId): array {
            [$where, $params] = $this->liveIn($branchId, 'rx');

            return self::normaliseAll($this->db->query(
                'SELECT rx.* FROM hms_transfusion_reactions rx WHERE rx.transfusion_id = :tx AND ' . $where
                . ' ORDER BY rx.onset ASC',
                $params + ['tx' => $transfusionId],
            ), ['is_voided']);
        });
    }
}
