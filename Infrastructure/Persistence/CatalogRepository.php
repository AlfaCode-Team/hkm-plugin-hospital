<?php

declare(strict_types=1);

namespace Plugins\Hospital\Infrastructure\Persistence;

use Plugins\Hospital\Application\Context\WriteStamp;
use Plugins\Hospital\Domain\ValueObjects\CatalogKind;

/**
 * The four catalogs of SRS 5.6, plus lab test fields and the price history.
 *
 * ONE CLASS FOR FOUR TABLES, because the operations are genuinely identical —
 * list, find, create, edit, deactivate, change a price — and the only
 * difference is which columns exist. Four near-identical repositories would be
 * four places to fix the next thing found wrong with the price history.
 *
 * The table name is NEVER a request value. It comes from
 * {@see CatalogKind::table()}, a match over an enum, so there is no path by
 * which a URL segment reaches SQL.
 */
final class CatalogRepository extends HospitalRepository
{
    protected function table(): string
    {
        return 'hms_medicines';   // the layer label; every method names its own
    }

    /**
     * @param  array<string, mixed> $filters  q, active_only, low_stock is NOT here (see StockRepository)
     * @return array{data: list<array<string, mixed>>, total: int}
     */
    public function search(CatalogKind $kind, ?string $branchId, array $filters, int $limit, int $offset): array
    {
        return $this->guard('list the ' . $kind->value . ' catalogue', function () use ($kind, $branchId, $filters, $limit, $offset): array {
            $table            = $kind->table();
            $dialect          = $this->dialect();
            [$where, $params] = $this->liveIn($branchId);

            if (($filters['active_only'] ?? true) === true) {
                $where .= ' AND is_active = :active';
                $params['active'] = 1;
            }

            if (($filters['q'] ?? '') !== '') {
                $params['q'] = $dialect->likeValue((string) $filters['q']);
                $where      .= ' AND ' . $dialect->like('name', ':q');
            }

            if ($kind === CatalogKind::Medicine && ($filters['category'] ?? '') !== '') {
                $where .= ' AND category = :category';
                $params['category'] = $filters['category'];
            }

            // FR-6.4's `service_type` — "registration, general consultation,
            // specialist consultation, admission and others". Matched exactly
            // but case-folded on BOTH sides, for the reason
            // {@see SqlDialect::like()} folds: the column is a free label an
            // administrator typed, and PostgreSQL's `=` is the one comparison of
            // the four drivers that would not find `Consultation` when asked
            // for `consultation`. LOWER() on the column costs an index it never
            // had — the catalogue is indexed on `(branch_id, is_active)` — and
            // a price list is tens of rows.
            //
            // The caller that needs this is the consultation-fee picker:
            // reception must be offered the consultations, and not the
            // admission fee and the registration fee alongside them.
            if ($kind === CatalogKind::Service && ($filters['service_type'] ?? '') !== '') {
                $where .= ' AND LOWER(service_type) = :service_type';
                $params['service_type'] = strtolower(trim((string) $filters['service_type']));
            }

            $total = $this->db->queryOne('SELECT COUNT(*) AS total FROM ' . $table . ' WHERE ' . $where, $params);

            $rows = $this->db->query(
                'SELECT * FROM ' . $table . ' WHERE ' . $where . ' ORDER BY name ASC'
                . $dialect->page($limit, $offset),
                $params,
            );

            return [
                'data'  => self::normaliseAll($rows, ['is_active'], self::moneyColumns($kind)),
                'total' => (int) ($total['total'] ?? 0),
            ];
        });
    }

    /** @return array<string, mixed>|null */
    public function find(CatalogKind $kind, string $id, ?string $branchId): ?array
    {
        return $this->guard('read a ' . $kind->value . ' entry', function () use ($kind, $id, $branchId): ?array {
            [$where, $params] = $this->liveIn($branchId);

            $row = $this->db->queryOne(
                'SELECT * FROM ' . $kind->table() . ' WHERE id = :id AND ' . $where,
                $params + ['id' => $id],
            );

            return $row === null ? null : self::normalise($row, ['is_active'], self::moneyColumns($kind));
        });
    }

    /**
     * Several entries at once, keyed by id.
     *
     * Used wherever a bill is raised from a list of orders: one query instead
     * of one per line, which matters on a prescription of eight medicines.
     *
     * @param  list<string> $ids
     * @return array<string, array<string, mixed>>
     */
    public function findMany(CatalogKind $kind, array $ids, ?string $branchId): array
    {
        if ($ids === []) {
            return [];
        }

        return $this->guard('read ' . $kind->value . ' entries', function () use ($kind, $ids, $branchId): array {
            [$where, $params]  = $this->liveIn($branchId);
            [$names, $idParams] = self::inClause('cat', array_values(array_unique($ids)));

            $rows = $this->db->query(
                'SELECT * FROM ' . $kind->table() . ' WHERE ' . $where . ' AND id IN (' . $names . ')',
                $params + $idParams,
            );

            $keyed = [];

            foreach (self::normaliseAll($rows, ['is_active'], self::moneyColumns($kind)) as $row) {
                $keyed[(string) $row['id']] = $row;
            }

            return $keyed;
        });
    }

    /** @param array<string, mixed> $columns */
    public function insert(CatalogKind $kind, array $columns, WriteStamp $stamp): void
    {
        $this->guard('add a ' . $kind->value . ' entry', fn() => $this->insertRow($columns, $stamp, $kind->table()));
    }

    /** @param array<string, mixed> $columns */
    public function update(CatalogKind $kind, string $id, array $columns, WriteStamp $stamp): void
    {
        $this->guard('edit a ' . $kind->value . ' entry', fn() => $this->updateRow($id, $columns, $stamp, $kind->table()));
    }

    /**
     * FR-6.5: "deactivated (not deleted)".
     *
     * Deactivating flips `is_active`; it does NOT void the row. The difference
     * matters: a lab test taken off the menu is still named on last month's
     * bills and must still resolve when one is reprinted. Voiding is for an
     * entry created in error.
     */
    public function setActive(CatalogKind $kind, string $id, bool $active, WriteStamp $stamp): void
    {
        $this->update($kind, $id, ['is_active' => $active ? 1 : 0], $stamp);
    }

    // ── Lab test fields (FR-4.3, FR-6.2) ─────────────────────────────────────

    /** @return list<array<string, mixed>> */
    public function fieldsOf(string $labTestId): array
    {
        return $this->guard('read a test\'s result fields', function () use ($labTestId): array {
            return self::normaliseAll(
                $this->db->query(
                    'SELECT * FROM hms_lab_test_fields WHERE lab_test_id = :test AND is_voided = :live'
                    . ' ORDER BY sort_order ASC, field_name ASC',
                    ['test' => $labTestId, 'live' => 0],
                ),
                [],
                ['sort_order'],
            );
        });
    }

    /**
     * Live lab tests that have NO live result field — SRS 4.3's broken state.
     *
     * A test like this is orderable and unreportable: a doctor can order it,
     * the cashier can take the money, and `LabService::enterResults()` then
     * refuses outright because there is nothing to report against.
     *
     * There is one way to arrive here, and it is not creation: `create()` and
     * `import()` both fall back to a default field, so a test is reportable
     * from the moment it exists. Only `update()` could empty one, by voiding
     * every definition and inserting no replacement — see the guard it now
     * carries. So a row returned here is damage from before that guard, and
     * `lastVoidedFieldsOf()` is what it had.
     *
     * `voided` tells recovery from a lost cause: with voided rows the
     * definitions are still on disk and can be put back; with none, the test
     * never had any and somebody has to type them.
     *
     * @return list<array{id: string, name: string, is_active: int, branch_id: ?string, voided: int}>
     */
    public function testsWithNoLiveFields(): array
    {
        return $this->guard('find lab tests with no result fields', function (): array {
            return self::normaliseAll(
                $this->db->query(
                    'SELECT t.id, t.name, t.is_active, t.branch_id,'
                    . ' (SELECT COUNT(*) FROM hms_lab_test_fields f'
                    . '   WHERE f.lab_test_id = t.id AND f.is_voided = :v1) AS voided'
                    . ' FROM hms_lab_tests t'
                    . ' WHERE t.is_voided = :v2'
                    . '   AND (SELECT COUNT(*) FROM hms_lab_test_fields f2'
                    . '         WHERE f2.lab_test_id = t.id AND f2.is_voided = :v3) = 0'
                    . ' ORDER BY t.name ASC',
                    ['v1' => 1, 'v2' => 0, 'v3' => 0],
                ),
                ['is_active'],
                ['voided'],
            );
        });
    }

    /**
     * The LAST set of result fields a test had before they were voided.
     *
     * Only the most recent batch, matched on `voided_at`. A test redefined
     * several times legitimately has several generations of voided rows, and
     * restoring all of them would resurrect definitions an administrator
     * deliberately replaced — the one thing `update()`'s wholesale replacement
     * exists to avoid.
     *
     * Voiding never touches the definition itself: {@see HospitalRepository::voidWhere()}
     * writes only `is_voided`, the void columns and the sync tail, so every
     * name, unit, range and type comes back exactly as it was.
     *
     * @return list<array<string, mixed>>
     */
    public function lastVoidedFieldsOf(string $labTestId): array
    {
        return $this->guard('read a test\'s voided result fields', function () use ($labTestId): array {
            $last = $this->db->queryOne(
                'SELECT MAX(voided_at) AS at FROM hms_lab_test_fields'
                . ' WHERE lab_test_id = :test AND is_voided = :voided',
                ['test' => $labTestId, 'voided' => 1],
            );

            $at = (string) ($last['at'] ?? '');

            if ($at === '') {
                return [];
            }

            return self::normaliseAll(
                $this->db->query(
                    'SELECT * FROM hms_lab_test_fields'
                    . ' WHERE lab_test_id = :test AND is_voided = :voided AND voided_at = :at'
                    . ' ORDER BY sort_order ASC, field_name ASC',
                    ['test' => $labTestId, 'voided' => 1, 'at' => $at],
                ),
                [],
                ['sort_order'],
            );
        });
    }
    /**
     * @param  list<string> $labTestIds
     * @return array<string, list<array<string, mixed>>>  keyed by lab_test_id
     */
    public function fieldsOfMany(array $labTestIds): array
    {
        if ($labTestIds === []) {
            return [];
        }

        return $this->guard('read result fields', function () use ($labTestIds): array {
            [$names, $params] = self::inClause('test', array_values(array_unique($labTestIds)));

            $rows = $this->db->query(
                'SELECT * FROM hms_lab_test_fields WHERE is_voided = :live AND lab_test_id IN (' . $names . ')'
                . ' ORDER BY sort_order ASC, field_name ASC',
                $params + ['live' => 0],
            );

            $grouped = [];

            foreach (self::normaliseAll($rows, [], ['sort_order']) as $row) {
                $grouped[(string) $row['lab_test_id']][] = $row;
            }

            return $grouped;
        });
    }

    /** @param array<string, mixed> $columns */
    public function insertField(array $columns, WriteStamp $stamp): void
    {
        $this->guard('add a result field', fn() => $this->insertRow($columns, $stamp, 'hms_lab_test_fields'));
    }

    public function voidFieldsOf(string $labTestId, string $reason, WriteStamp $stamp): int
    {
        return $this->guard('replace a test\'s result fields', fn(): int => $this->voidWhere(
            'lab_test_id = :test',
            ['test' => $labTestId],
            $reason,
            $stamp,
            'hms_lab_test_fields',
        ));
    }

    // ── Price history (FR-6.5, and 3.4's "price changes") ────────────────────

    /** @param array<string, mixed> $columns */
    public function recordPriceChange(array $columns, WriteStamp $stamp): void
    {
        $this->guard('record a price change', fn() => $this->insertRow($columns, $stamp, 'hms_price_history'));
    }

    /** @return list<array<string, mixed>> */
    public function priceHistory(CatalogKind $kind, string $itemId, int $limit = 50): array
    {
        return $this->guard('read a price history', function () use ($kind, $itemId, $limit): array {
            return self::normaliseAll(
                $this->db->query(
                    'SELECT * FROM hms_price_history WHERE catalog = :catalog AND item_id = :item'
                    . ' AND is_voided = :live ORDER BY changed_at DESC, rev DESC, id DESC' . $this->dialect()->page($limit),
                    ['catalog' => $kind->value, 'item' => $itemId, 'live' => 0],
                ),
                [],
                ['old_price', 'new_price'],
            );
        });
    }

    /** @return list<string> the integer columns of this catalogue */
    private static function moneyColumns(CatalogKind $kind): array
    {
        return $kind === CatalogKind::Medicine
            ? ['buy_price', 'sell_price', 'reorder_level']
            : ['price'];
    }
}
