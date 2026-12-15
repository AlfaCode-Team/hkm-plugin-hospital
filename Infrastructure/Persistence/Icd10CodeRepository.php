<?php

declare(strict_types=1);

namespace Plugins\Hospital\Infrastructure\Persistence;

use Plugins\Hospital\Application\Context\WriteStamp;

/**
 * `hms_icd10_codes` — the code book.
 *
 * A code is never deleted (6.1, and the diagnoses that name it outlive any
 * edition of the book). Withdrawing one flips `is_active`, which the diagnosis
 * picker honours and the historical record does not need to.
 */
final class Icd10CodeRepository extends HospitalRepository
{
    protected function table(): string
    {
        return 'hms_icd10_codes';
    }

    /** @param array<string, mixed> $columns */
    public function insert(array $columns, WriteStamp $stamp): void
    {
        $this->guard('add an ICD-10 code', fn() => $this->insertRow($columns, $stamp));
    }

    /** @param array<string, mixed> $columns */
    public function update(string $id, array $columns, WriteStamp $stamp): void
    {
        $this->guard('edit an ICD-10 code', fn() => $this->updateRow($id, $columns, $stamp));
    }

    /** @return array<string, mixed>|null */
    public function find(string $id, ?string $branchId): ?array
    {
        return $this->guard('read an ICD-10 code', function () use ($id, $branchId): ?array {
            [$where, $params] = $this->liveIn($branchId);

            $row = $this->db->queryOne(
                'SELECT * FROM hms_icd10_codes WHERE id = :id AND ' . $where,
                $params + ['id' => $id],
            );

            return $row === null ? null : self::normalise($row, ['is_active', 'is_billable']);
        });
    }

    /**
     * Several codes at once, keyed by code. Chunked, because a file of
     * fourteen thousand codes would otherwise bind fourteen thousand
     * placeholders in one statement, which is more than some drivers accept.
     *
     * @param  list<string> $codes
     * @return array<string, array<string, mixed>>
     */
    public function byCodes(array $codes, ?string $branchId): array
    {
        if ($codes === []) {
            return [];
        }

        return $this->guard('read ICD-10 codes', function () use ($codes, $branchId): array {
            $keyed = [];

            foreach (array_chunk(array_values(array_unique($codes)), 400) as $chunk) {
                [$where, $params]  = $this->liveIn($branchId);
                [$names, $codeParams] = self::inClause('code', $chunk);

                $rows = $this->db->query(
                    'SELECT * FROM hms_icd10_codes WHERE ' . $where . ' AND code IN (' . $names . ')',
                    $params + $codeParams,
                );

                foreach (self::normaliseAll($rows, ['is_active', 'is_billable']) as $row) {
                    $keyed[(string) $row['code']] = $row;
                }
            }

            return $keyed;
        });
    }

    /**
     * Paged search on code and title. The default caller asks for active codes
     * only, because the picker wants what can be used today.
     *
     * @param  array{q?: string, chapter?: string, active_only?: bool} $filters
     * @return array{data: list<array<string, mixed>>, total: int}
     */
    public function search(?string $branchId, array $filters, int $limit, int $offset): array
    {
        return $this->guard('list the ICD-10 code book', function () use ($branchId, $filters, $limit, $offset): array {
            $dialect          = $this->dialect();
            [$where, $params] = $this->liveIn($branchId);

            if (($filters['active_only'] ?? true) === true) {
                $where .= ' AND is_active = :active';
                $params['active'] = 1;
            }

            if (($filters['chapter'] ?? '') !== '') {
                $where .= ' AND chapter = :chapter';
                $params['chapter'] = (string) $filters['chapter'];
            }

            if (($filters['q'] ?? '') !== '') {
                // Two placeholders, one per column — see the note on
                // VisitRepository::search(): a repeated named placeholder is
                // refused by a native prepare on MySQL and PostgreSQL.
                $value            = $dialect->likeValue((string) $filters['q']);
                $params['q_code'] = $value;
                $params['q_title'] = $value;
                $where .= ' AND (' . $dialect->like('code', ':q_code') . ' OR ' . $dialect->like('title', ':q_title') . ')';
            }

            $total = $this->db->queryOne(
                'SELECT COUNT(*) AS n FROM hms_icd10_codes WHERE ' . $where,
                $params,
            );

            $rows = $this->db->query(
                'SELECT * FROM hms_icd10_codes WHERE ' . $where . ' ORDER BY code ASC' . $dialect->page($limit, $offset),
                $params,
            );

            return [
                'data'  => self::normaliseAll($rows, ['is_active', 'is_billable']),
                'total' => (int) ($total['n'] ?? 0),
            ];
        });
    }
}
