<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins\Hospital\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Plugins\Hospital\Application\Context\HospitalContext;
use Plugins\Hospital\Domain\ValueObjects\CatalogKind;
use Plugins\Hospital\Domain\ValueObjects\Role;
use Plugins\Hospital\Infrastructure\Persistence\SyncCatalogue;
use Tests\Unit\Plugins\Hospital\Support\HospitalHarness;

/**
 * SYNC-4 says a push is "incremental, batched, resumable". Resumable means the
 * cursor only ever advances past work that has actually been sent — so paging
 * through a backlog in small pages must deliver exactly what one enormous page
 * would, and nothing less.
 */
final class SyncPagingTest extends TestCase
{
    private HospitalHarness $branch;
    private HospitalContext $admin;
    private HospitalContext $cashier;

    protected function setUp(): void
    {
        $this->branch = HospitalHarness::start('hms_paging');
        $this->admin  = $this->branch->user('batte', [Role::Admin]);

        $cashier       = $this->branch->user('nakato', [Role::Cashier]);
        $this->cashier = $cashier->withShift(
            (string) $this->branch->shifts()->open($cashier, ['opening_float' => 0])['id'],
        );
    }

    protected function tearDown(): void
    {
        $this->branch->stop();
    }

    /** @return array<string, array{int}> */
    public static function pageSizes(): array
    {
        // One row per page is the extreme the cursor has to survive: a single
        // revision is indivisible, so a page of one is a page of one REVISION.
        return [
            'one at a time'  => [1],
            'three'          => [3],
            'five'           => [5],
            'thirteen'       => [13],
        ];
    }

    #[DataProvider('pageSizes')]
    public function test_paging_in_small_pages_delivers_every_row_one_big_page_would(int $pageSize): void
    {
        // A catalogue big enough to fill a small page on its own, written
        // BEFORE the day's work — which is the ordinary case, since a
        // hospital sets its price list up on day one and then starts selling.
        for ($i = 1; $i <= 12; $i++) {
            $this->branch->catalog()->create($this->admin, CatalogKind::Service, [
                'name'  => 'Service ' . $i,
                'price' => 1_000 * $i,
            ]);
        }

        $consultation = (string) $this->branch->catalog()->create($this->admin, CatalogKind::Service, [
            'name'  => 'Consultation',
            'price' => 20_000,
        ])['id'];

        foreach (['Amina Nakato', 'Joseph Ssemakula', 'Grace Akello'] as $name) {
            $patient = $this->branch->patients()->register($this->cashier, ['full_name' => $name])['patient'];
            $visit   = $this->branch->visits()->open($this->cashier, [
                'patient_id'  => $patient['id'],
                'type'        => 'opd',
                'service_ids' => [$consultation],
            ]);
            $this->branch->billing()->pay($this->cashier, (string) $visit['bill']['id'], ['amount' => 20_000]);
        }

        $everything = $this->idsIn($this->branch->sync()->changesSince($this->admin, ['since' => 0, 'limit' => 5000]));

        self::assertNotSame([], $everything['hms_bills'] ?? [], 'the fixture wrote no bills');
        self::assertNotSame([], $everything['hms_payments'] ?? [], 'the fixture wrote no payments');

        // Now the same backlog, in pages small enough that the catalogue fills
        // one on its own.
        $paged = [];
        $since = 0;

        for ($page = 0; $page < 400; $page++) {
            $batch = $this->branch->sync()->changesSince($this->admin, ['since' => $since, 'limit' => $pageSize]);

            foreach ($this->idsIn($batch) as $table => $ids) {
                $paged[$table] = [...($paged[$table] ?? []), ...$ids];
            }

            $since = (int) $batch['through'];

            if ($batch['hasMore'] !== true) {
                break;
            }

            self::assertGreaterThan(0, $batch['count'], 'a page claiming more rows delivered none');
        }

        self::assertFalse($batch['hasMore'], 'paging never finished');

        foreach ($everything as $table => $ids) {
            sort($ids);
            $got = $paged[$table] ?? [];
            sort($got);

            self::assertSame($ids, $got, sprintf('paging lost rows from %s', $table));
        }
    }

    /**
     * @param  array<string, mixed> $batch
     * @return array<string, list<string>>
     */
    private function idsIn(array $batch): array
    {
        $ids = [];

        foreach (SyncCatalogue::all() as $table) {
            $rows = $batch['rows'][$table] ?? [];

            if (\is_array($rows) && $rows !== []) {
                $ids[$table] = array_map(static fn(array $r): string => (string) $r['id'], $rows);
            }
        }

        return $ids;
    }
}
