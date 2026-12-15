<?php

declare(strict_types=1);

namespace Plugins\Hospital\Infrastructure\Persistence;

use Plugins\Hospital\Application\Context\WriteStamp;

/**
 * Payers, their schemes, their members, and the claims against them.
 *
 * `memberFor()` IS THE HOT PATH. It runs at reception, in front of a queue,
 * every time a card is presented — so it is ONE query that returns the
 * membership with its scheme's and its payer's terms already joined, rather
 * than three lookups and a null check between each.
 */
final class PayerRepository extends HospitalRepository
{
    protected function table(): string
    {
        return 'hms_claims';
    }

    // ── Payers ───────────────────────────────────────────────────────────────

    /** @return array{data: list<array<string, mixed>>, total: int} */
    public function payers(?string $branchId, array $filters, int $limit, int $offset): array
    {
        return $this->guard('read the payers', function () use ($branchId, $filters, $limit, $offset): array {
            [$where, $params] = $this->liveIn($branchId);

            if (($filters['active_only'] ?? false) === true) {
                $where .= ' AND is_active = :active';
                $params['active'] = 1;
            }

            if (($filters['payer_type'] ?? null) !== null && $filters['payer_type'] !== '') {
                $where .= ' AND payer_type = :ptype';
                $params['ptype'] = (string) $filters['payer_type'];
            }

            if (($filters['q'] ?? null) !== null && trim((string) $filters['q']) !== '') {
                $dialect = $this->dialect();
                $where  .= ' AND (' . $dialect->like('name', ':q') . ' OR ' . $dialect->like('code', ':q2') . ')';
                $params['q']  = $dialect->likeValue((string) $filters['q']);
                $params['q2'] = $dialect->likeValue((string) $filters['q']);
            }

            $total = $this->db->queryOne('SELECT COUNT(*) AS n FROM hms_payers WHERE ' . $where, $params);

            $rows = $this->db->query(
                'SELECT * FROM hms_payers WHERE ' . $where . ' ORDER BY name ASC'
                . $this->dialect()->page($limit, $offset),
                $params,
            );

            return [
                'data'  => self::normaliseAll($rows, ['is_active', 'requires_preauth'],
                    ['credit_limit', 'copay_percent', 'copay_fixed', 'payment_terms_days']),
                'total' => (int) ($total['n'] ?? 0),
            ];
        });
    }

    /** @return array<string, mixed>|null */
    public function payer(string $id, ?string $branchId): ?array
    {
        return $this->guard('read a payer', function () use ($id, $branchId): ?array {
            [$where, $params] = $this->liveIn($branchId);

            $row = $this->db->queryOne(
                'SELECT * FROM hms_payers WHERE ' . $where . ' AND id = :id',
                $params + ['id' => $id],
            );

            return $row === null ? null : self::normalise($row, ['is_active', 'requires_preauth'],
                ['credit_limit', 'copay_percent', 'copay_fixed', 'payment_terms_days']);
        });
    }

    /** @param array<string, mixed> $columns */
    public function insertPayer(array $columns, WriteStamp $stamp): void
    {
        $this->guard('create a payer', fn() => $this->insertRow($columns, $stamp, 'hms_payers'));
    }

    /** @param array<string, mixed> $columns */
    public function updatePayer(string $id, array $columns, WriteStamp $stamp): void
    {
        $this->guard('update a payer', fn() => $this->updateRow($id, $columns, $stamp, 'hms_payers'));
    }

    // ── Schemes ──────────────────────────────────────────────────────────────

    /** @return list<array<string, mixed>> */
    public function schemes(?string $payerId, ?string $branchId): array
    {
        return $this->guard('read the schemes', function () use ($payerId, $branchId): array {
            [$where, $params] = $this->liveIn($branchId);

            if ($payerId !== null) {
                $where .= ' AND payer_id = :payer';
                $params['payer'] = $payerId;
            }

            return self::normaliseAll(
                $this->db->query('SELECT * FROM hms_payer_schemes WHERE ' . $where . ' ORDER BY name ASC', $params),
                ['is_active', 'requires_preauth'],
                ['copay_percent', 'copay_fixed', 'cover_limit'],
            );
        });
    }

    /** @return array<string, mixed>|null */
    public function scheme(string $id, ?string $branchId): ?array
    {
        return $this->guard('read a scheme', function () use ($id, $branchId): ?array {
            [$where, $params] = $this->liveIn($branchId);

            $row = $this->db->queryOne(
                'SELECT * FROM hms_payer_schemes WHERE ' . $where . ' AND id = :id',
                $params + ['id' => $id],
            );

            return $row === null ? null : self::normalise($row, ['is_active', 'requires_preauth'],
                ['copay_percent', 'copay_fixed', 'cover_limit']);
        });
    }

    /** @param array<string, mixed> $columns */
    public function insertScheme(array $columns, WriteStamp $stamp): void
    {
        $this->guard('create a scheme', fn() => $this->insertRow($columns, $stamp, 'hms_payer_schemes'));
    }

    /** @param array<string, mixed> $columns */
    public function updateScheme(string $id, array $columns, WriteStamp $stamp): void
    {
        $this->guard('update a scheme', fn() => $this->updateRow($id, $columns, $stamp, 'hms_payer_schemes'));
    }

    // ── Members ──────────────────────────────────────────────────────────────

    /**
     * One membership, with its scheme's and payer's terms already joined.
     *
     * THE HOT PATH — see the class note. Everything the desk needs to answer
     * "is this card good, and what does this patient pay" comes back in one
     * round trip.
     *
     * @return array<string, mixed>|null
     */
    public function member(string $id, ?string $branchId): ?array
    {
        return $this->guard('read a membership', function () use ($id, $branchId): ?array {
            [$where, $params] = $this->liveIn($branchId, 'm');

            $row = $this->db->queryOne($this->memberSelect() . ' WHERE ' . $where . ' AND m.id = :id',
                $params + ['id' => $id]);

            return $row === null ? null : $this->normaliseMember($row);
        });
    }

    /**
     * Every live membership a patient holds — usually one, occasionally two
     * (an employer scheme and a private policy).
     *
     * @return list<array<string, mixed>>
     */
    public function membersForPatient(string $patientId, ?string $branchId): array
    {
        return $this->guard('read a patient\'s cover', function () use ($patientId, $branchId): array {
            [$where, $params] = $this->liveIn($branchId, 'm');

            $rows = $this->db->query(
                $this->memberSelect() . ' WHERE ' . $where . ' AND m.patient_id = :patient'
                . ' ORDER BY m.status ASC, m.created_at DESC, m.rev DESC, m.id DESC',
                $params + ['patient' => $patientId],
            );

            return array_map(fn(array $r): array => $this->normaliseMember($r), $rows);
        });
    }

    /** @return array{data: list<array<string, mixed>>, total: int} */
    public function members(?string $branchId, array $filters, int $limit, int $offset): array
    {
        return $this->guard('read the members', function () use ($branchId, $filters, $limit, $offset): array {
            [$where, $params] = $this->liveIn($branchId, 'm');

            if (($filters['payer_id'] ?? null) !== null && $filters['payer_id'] !== '') {
                $where .= ' AND m.payer_id = :payer';
                $params['payer'] = (string) $filters['payer_id'];
            }

            if (($filters['scheme_id'] ?? null) !== null && $filters['scheme_id'] !== '') {
                $where .= ' AND m.scheme_id = :scheme';
                $params['scheme'] = (string) $filters['scheme_id'];
            }

            if (($filters['principal_member_id'] ?? null) !== null && $filters['principal_member_id'] !== '') {
                $where .= ' AND m.principal_member_id = :principal';
                $params['principal'] = (string) $filters['principal_member_id'];
            }

            if (($filters['status'] ?? null) !== null && $filters['status'] !== '') {
                $where .= ' AND m.status = :status';
                $params['status'] = (string) $filters['status'];
            }

            if (($filters['q'] ?? null) !== null && trim((string) $filters['q']) !== '') {
                $dialect = $this->dialect();
                $where  .= ' AND (' . $dialect->like('m.member_no', ':q')
                    . ' OR ' . $dialect->like('m.card_no', ':q2')
                    . ' OR ' . $dialect->like('p.full_name', ':q3') . ')';
                $value = $dialect->likeValue((string) $filters['q']);
                $params += ['q' => $value, 'q2' => $value, 'q3' => $value];
            }

            $total = $this->db->queryOne(
                'SELECT COUNT(*) AS n FROM hms_payer_members m'
                . ' INNER JOIN hms_patients p ON p.id = m.patient_id WHERE ' . $where,
                $params,
            );

            $rows = $this->db->query(
                $this->memberSelect() . ' WHERE ' . $where
                . ' ORDER BY p.full_name ASC' . $this->dialect()->page($limit, $offset),
                $params,
            );

            return [
                'data'  => array_map(fn(array $r): array => $this->normaliseMember($r), $rows),
                'total' => (int) ($total['n'] ?? 0),
            ];
        });
    }

    /** @param array<string, mixed> $columns */
    public function insertMember(array $columns, WriteStamp $stamp): void
    {
        $this->guard('register a member', fn() => $this->insertRow($columns, $stamp, 'hms_payer_members'));
    }

    /** @param array<string, mixed> $columns */
    public function updateMember(string $id, array $columns, WriteStamp $stamp): void
    {
        $this->guard('update a membership', fn() => $this->updateRow($id, $columns, $stamp, 'hms_payer_members'));
    }

    /**
     * Move a member's consumed cover by a delta, in SQL.
     *
     * Read-modify-write in PHP would lose one of two concurrent claims, and
     * the figure it loses is the one that decides whether the NEXT patient is
     * covered. `MAX(0, ...)` keeps a reversal from driving it negative.
     */
    public function addToUsedAmount(string $memberId, int $delta, WriteStamp $stamp): void
    {
        $this->guard('update the used cover', function () use ($memberId, $delta, $stamp): void {
            $this->db->execute(
                'UPDATE hms_payer_members SET'
                . ' used_amount = CASE WHEN used_amount + :delta < 0 THEN 0 ELSE used_amount + :delta2 END,'
                . ' rev = :rev, device_id = :device_id, updated_at = :updated_at, updated_by = :updated_by'
                . ' WHERE id = :id',
                [
                    'delta' => $delta, 'delta2' => $delta,
                    'rev' => $stamp->rev, 'device_id' => $stamp->deviceId,
                    'updated_at' => $stamp->at, 'updated_by' => $stamp->userId,
                    'id' => $memberId,
                ],
            );
        });
    }

    // ── Pre-authorisation ────────────────────────────────────────────────────

    /** @param array<string, mixed> $columns */
    public function insertPreauth(array $columns, WriteStamp $stamp): void
    {
        $this->guard('request a pre-authorisation', fn() => $this->insertRow($columns, $stamp, 'hms_preauthorizations'));
    }

    /** @param array<string, mixed> $columns */
    public function updatePreauth(string $id, array $columns, WriteStamp $stamp): void
    {
        $this->guard('record a pre-authorisation decision',
            fn() => $this->updateRow($id, $columns, $stamp, 'hms_preauthorizations'));
    }

    /** @return array<string, mixed>|null */
    public function preauth(string $id, ?string $branchId): ?array
    {
        return $this->guard('read a pre-authorisation', function () use ($id, $branchId): ?array {
            [$where, $params] = $this->liveIn($branchId);

            $row = $this->db->queryOne(
                'SELECT * FROM hms_preauthorizations WHERE ' . $where . ' AND id = :id',
                $params + ['id' => $id],
            );

            return $row === null ? null : self::normalise($row, [], ['requested_amount', 'approved_amount']);
        });
    }

    /** @return array{data: list<array<string, mixed>>, total: int} */
    public function preauths(?string $branchId, array $filters, int $limit, int $offset): array
    {
        return $this->guard('read the pre-authorisations', function () use ($branchId, $filters, $limit, $offset): array {
            [$where, $params] = $this->liveIn($branchId, 'a');

            foreach (['status' => 'status', 'payer_id' => 'payer_id', 'patient_id' => 'patient_id', 'visit_id' => 'visit_id'] as $key => $column) {
                if (($filters[$key] ?? null) !== null && $filters[$key] !== '') {
                    $where .= sprintf(' AND a.%s = :%s', $column, $key);
                    $params[$key] = (string) $filters[$key];
                }
            }

            $total = $this->db->queryOne('SELECT COUNT(*) AS n FROM hms_preauthorizations a WHERE ' . $where, $params);

            $rows = $this->db->query(
                'SELECT a.*, p.full_name AS patient_name, p.patient_no, y.name AS payer_name'
                . ' FROM hms_preauthorizations a'
                . ' INNER JOIN hms_patients p ON p.id = a.patient_id'
                . ' INNER JOIN hms_payers y ON y.id = a.payer_id'
                . ' WHERE ' . $where . ' ORDER BY a.requested_at DESC, a.rev DESC, a.id DESC' . $this->dialect()->page($limit, $offset),
                $params,
            );

            return [
                'data'  => self::normaliseAll($rows, [], ['requested_amount', 'approved_amount']),
                'total' => (int) ($total['n'] ?? 0),
            ];
        });
    }

    // ── Claims ───────────────────────────────────────────────────────────────

    /** @param array<string, mixed> $columns */
    public function insertClaim(array $columns, WriteStamp $stamp): void
    {
        $this->guard('raise a claim', fn() => $this->insertRow($columns, $stamp));
    }

    /** @param array<string, mixed> $columns */
    public function updateClaim(string $id, array $columns, WriteStamp $stamp): void
    {
        $this->guard('update a claim', fn() => $this->updateRow($id, $columns, $stamp));
    }

    /** @return array<string, mixed>|null */
    public function claim(string $id, ?string $branchId): ?array
    {
        return $this->guard('read a claim', function () use ($id, $branchId): ?array {
            [$where, $params] = $this->liveIn($branchId, 'c');

            $row = $this->db->queryOne(
                $this->claimSelect() . ' WHERE ' . $where . ' AND c.id = :id',
                $params + ['id' => $id],
            );

            return $row === null ? null : self::normalise($row, [],
                ['claimed_amount', 'approved_amount', 'copay_amount', 'paid_amount']);
        });
    }

    /** The claim already raised against a bill, if there is one. @return array<string, mixed>|null */
    public function claimForBill(string $billId, ?string $branchId): ?array
    {
        return $this->guard('read a bill\'s claim', function () use ($billId, $branchId): ?array {
            [$where, $params] = $this->liveIn($branchId, 'c');

            $row = $this->db->queryOne(
                $this->claimSelect() . ' WHERE ' . $where . ' AND c.bill_id = :bill',
                $params + ['bill' => $billId],
            );

            return $row === null ? null : self::normalise($row, [],
                ['claimed_amount', 'approved_amount', 'copay_amount', 'paid_amount']);
        });
    }

    /** @return array{data: list<array<string, mixed>>, total: int, claimed: int, approved: int} */
    public function claims(?string $branchId, array $filters, int $limit, int $offset): array
    {
        return $this->guard('read the claims', function () use ($branchId, $filters, $limit, $offset): array {
            [$where, $params] = $this->liveIn($branchId, 'c');

            foreach (['status' => 'status', 'payer_id' => 'payer_id', 'patient_id' => 'patient_id',
                      'payer_invoice_id' => 'payer_invoice_id'] as $key => $column) {
                if (($filters[$key] ?? null) !== null && $filters[$key] !== '') {
                    $where .= sprintf(' AND c.%s = :%s', $column, $key);
                    $params[$key] = (string) $filters[$key];
                }
            }

            // "Everything approved and not yet invoiced" — the monthly run.
            if (($filters['uninvoiced'] ?? false) === true) {
                $where .= ' AND c.payer_invoice_id IS NULL';
            }

            if (($filters['from'] ?? null) !== null && $filters['from'] !== '') {
                $where .= ' AND c.created_at >= :from';
                $params['from'] = (string) $filters['from'];
            }

            if (($filters['to'] ?? null) !== null && $filters['to'] !== '') {
                $where .= ' AND c.created_at < :to';
                $params['to'] = (string) $filters['to'];
            }

            $totals = $this->db->queryOne(
                'SELECT COUNT(*) AS n, COALESCE(SUM(c.claimed_amount), 0) AS claimed,'
                . ' COALESCE(SUM(c.approved_amount), 0) AS approved'
                . ' FROM hms_claims c WHERE ' . $where,
                $params,
            );

            $rows = $this->db->query(
                $this->claimSelect() . ' WHERE ' . $where
                . ' ORDER BY c.created_at DESC, c.rev DESC, c.id DESC' . $this->dialect()->page($limit, $offset),
                $params,
            );

            return [
                'data'     => self::normaliseAll($rows, [],
                    ['claimed_amount', 'approved_amount', 'copay_amount', 'paid_amount']),
                'total'    => (int) ($totals['n'] ?? 0),
                'claimed'  => (int) ($totals['claimed'] ?? 0),
                'approved' => (int) ($totals['approved'] ?? 0),
            ];
        });
    }

    // ── Invoices to the payer ────────────────────────────────────────────────

    /** @param array<string, mixed> $columns */
    public function insertInvoice(array $columns, WriteStamp $stamp): void
    {
        $this->guard('raise a payer invoice', fn() => $this->insertRow($columns, $stamp, 'hms_payer_invoices'));
    }

    /** @param array<string, mixed> $columns */
    public function updateInvoice(string $id, array $columns, WriteStamp $stamp): void
    {
        $this->guard('update a payer invoice', fn() => $this->updateRow($id, $columns, $stamp, 'hms_payer_invoices'));
    }

    /** @return array<string, mixed>|null */
    public function invoice(string $id, ?string $branchId): ?array
    {
        return $this->guard('read a payer invoice', function () use ($id, $branchId): ?array {
            [$where, $params] = $this->liveIn($branchId, 'i');

            $row = $this->db->queryOne(
                'SELECT i.*, y.name AS payer_name, y.code AS payer_code'
                . ' FROM hms_payer_invoices i INNER JOIN hms_payers y ON y.id = i.payer_id'
                . ' WHERE ' . $where . ' AND i.id = :id',
                $params + ['id' => $id],
            );

            return $row === null ? null : self::normalise($row, [],
                ['total_amount', 'paid_amount', 'claim_count']);
        });
    }

    /** @return array{data: list<array<string, mixed>>, total: int, outstanding: int} */
    public function invoices(?string $branchId, array $filters, int $limit, int $offset): array
    {
        return $this->guard('read the payer invoices', function () use ($branchId, $filters, $limit, $offset): array {
            [$where, $params] = $this->liveIn($branchId, 'i');

            foreach (['payer_id' => 'payer_id', 'status' => 'status'] as $key => $column) {
                if (($filters[$key] ?? null) !== null && $filters[$key] !== '') {
                    $where .= sprintf(' AND i.%s = :%s', $column, $key);
                    $params[$key] = (string) $filters[$key];
                }
            }

            $totals = $this->db->queryOne(
                'SELECT COUNT(*) AS n, COALESCE(SUM(i.total_amount - i.paid_amount), 0) AS outstanding'
                . ' FROM hms_payer_invoices i WHERE ' . $where,
                $params,
            );

            $rows = $this->db->query(
                'SELECT i.*, y.name AS payer_name, y.code AS payer_code'
                . ' FROM hms_payer_invoices i INNER JOIN hms_payers y ON y.id = i.payer_id'
                . ' WHERE ' . $where . ' ORDER BY i.period_to DESC, i.invoice_no DESC'
                . $this->dialect()->page($limit, $offset),
                $params,
            );

            return [
                'data'        => self::normaliseAll($rows, [], ['total_amount', 'paid_amount', 'claim_count']),
                'total'       => (int) ($totals['n'] ?? 0),
                'outstanding' => (int) ($totals['outstanding'] ?? 0),
            ];
        });
    }

    /**
     * Attach every named claim to an invoice, in one statement.
     *
     * @param list<string> $claimIds
     */
    public function attachClaimsToInvoice(array $claimIds, string $invoiceId, WriteStamp $stamp): int
    {
        if ($claimIds === []) {
            return 0;
        }

        return $this->guard('attach claims to an invoice', function () use ($claimIds, $invoiceId, $stamp): int {
            [$names, $params] = self::inClause('cl', $claimIds);

            return $this->db->execute(
                'UPDATE hms_claims SET payer_invoice_id = :invoice, rev = :rev, device_id = :device_id,'
                . ' updated_at = :updated_at, updated_by = :updated_by'
                . ' WHERE id IN (' . $names . ') AND payer_invoice_id IS NULL AND is_voided = :live',
                $params + [
                    'invoice' => $invoiceId, 'rev' => $stamp->rev, 'device_id' => $stamp->deviceId,
                    'updated_at' => $stamp->at, 'updated_by' => $stamp->userId, 'live' => 0,
                ],
            );
        });
    }

    /**
     * What each payer is owed: approved claims not yet settled.
     *
     * The corporate debtors list — the other half of FR-9.5, which only ever
     * knew about patients.
     *
     * @return list<array<string, mixed>>
     */
    public function payerBalances(?string $branchId): array
    {
        return $this->guard('read the payer balances', function () use ($branchId): array {
            [$where, $params] = $this->liveIn($branchId, 'c');

            $rows = $this->db->query(
                'SELECT y.id, y.code, y.name, y.credit_limit,'
                . ' COUNT(*) AS claims,'
                . ' COALESCE(SUM(c.approved_amount), 0) AS approved,'
                . ' COALESCE(SUM(c.paid_amount), 0) AS paid,'
                . ' COALESCE(SUM(c.approved_amount - c.paid_amount), 0) AS outstanding'
                . ' FROM hms_claims c INNER JOIN hms_payers y ON y.id = c.payer_id'
                . ' WHERE ' . $where . " AND c.status IN ('approved', 'partially_approved')"
                . ' GROUP BY y.id, y.code, y.name, y.credit_limit'
                . ' ORDER BY outstanding DESC',
                $params,
            );

            return array_map(static fn(array $r): array => [
                'payerId'     => (string) $r['id'],
                'code'        => (string) $r['code'],
                'name'        => (string) $r['name'],
                'creditLimit' => (int) $r['credit_limit'],
                'claims'      => (int) $r['claims'],
                'approved'    => (int) $r['approved'],
                'paid'        => (int) $r['paid'],
                'outstanding' => (int) $r['outstanding'],
            ], $rows);
        });
    }

    /** What a payer already owes, for the credit-limit check at reception. */
    public function outstandingFor(string $payerId, ?string $branchId): int
    {
        return $this->guard('read a payer\'s balance', function () use ($payerId, $branchId): int {
            [$where, $params] = $this->liveIn($branchId, 'c');

            $row = $this->db->queryOne(
                'SELECT COALESCE(SUM(c.claimed_amount - c.paid_amount), 0) AS owed'
                . ' FROM hms_claims c WHERE ' . $where . ' AND c.payer_id = :payer'
                . " AND c.status <> 'rejected' AND c.status <> 'paid'",
                $params + ['payer' => $payerId],
            );

            return (int) ($row['owed'] ?? 0);
        });
    }

    // ── Shared SQL ───────────────────────────────────────────────────────────

    private function memberSelect(): string
    {
        return 'SELECT m.*, p.full_name AS patient_name, p.patient_no,'
            . ' s.name AS scheme_name, s.code AS scheme_code,'
            . ' s.copay_percent AS scheme_copay_percent, s.copay_fixed AS scheme_copay_fixed,'
            . ' s.cover_limit AS scheme_cover_limit, s.requires_preauth AS scheme_requires_preauth,'
            . ' y.name AS payer_name, y.code AS payer_code, y.payer_type,'
            . ' y.copay_percent AS payer_copay_percent, y.copay_fixed AS payer_copay_fixed,'
            . ' y.requires_preauth AS payer_requires_preauth, y.is_active AS payer_active'
            . ' FROM hms_payer_members m'
            . ' INNER JOIN hms_patients p ON p.id = m.patient_id'
            . ' INNER JOIN hms_payers y ON y.id = m.payer_id'
            . ' LEFT JOIN hms_payer_schemes s ON s.id = m.scheme_id';
    }

    private function claimSelect(): string
    {
        return 'SELECT c.*, p.full_name AS patient_name, p.patient_no,'
            . ' y.name AS payer_name, y.code AS payer_code,'
            . ' b.bill_no, b.total AS bill_total, m.member_no'
            . ' FROM hms_claims c'
            . ' INNER JOIN hms_patients p ON p.id = c.patient_id'
            . ' INNER JOIN hms_payers y ON y.id = c.payer_id'
            . ' LEFT JOIN hms_bills b ON b.id = c.bill_id'
            . ' LEFT JOIN hms_payer_members m ON m.id = c.member_id';
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    private function normaliseMember(array $row): array
    {
        return self::normalise(
            $row,
            ['payer_active', 'scheme_requires_preauth', 'payer_requires_preauth'],
            [
                'cover_limit', 'used_amount', 'copay_percent', 'copay_fixed',
                'scheme_copay_percent', 'scheme_copay_fixed', 'scheme_cover_limit',
                'payer_copay_percent', 'payer_copay_fixed',
            ],
        );
    }
}
