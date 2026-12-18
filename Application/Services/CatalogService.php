<?php

declare(strict_types=1);

namespace Plugins\Hospital\Application\Services;

use AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\ServiceException;
use Plugins\Hospital\API\Contracts\CatalogServiceContract;
use Plugins\Hospital\Application\Context\HospitalContext;
use Plugins\Hospital\Application\Context\WriteStamp;
use Plugins\Hospital\Application\Support\Input;
use Plugins\Hospital\Application\Support\UnitOfWork;
use Plugins\Hospital\Domain\Services\CsvCatalog;
use Plugins\Hospital\Domain\ValueObjects\AccessLevel;
use Plugins\Hospital\Domain\ValueObjects\CatalogKind;
use Plugins\Hospital\Domain\ValueObjects\LabResultType;
use Plugins\Hospital\Domain\ValueObjects\Uuid;
use Plugins\Hospital\Application\Support\AuditTrail;
use Plugins\Hospital\Infrastructure\Persistence\CatalogRepository;

/**
 * SRS 5.6 — medicines, lab tests, procedures and consultation fees.
 *
 * WHICH MODULE'S PERMISSION GUARDS WHICH CATALOGUE
 * ------------------------------------------------
 * The 3.2 matrix has no "catalogue" row, because the catalogues are not one
 * thing to the people who use them: the pharmacy attendant maintains medicines
 * (`stock`: A), while the lab test and procedure catalogues are the branch
 * admin's (`admin`). Mapping each catalogue to the module that owns it is what
 * lets a pharmacy attendant add a medicine without also being able to change
 * the consultation fee.
 *
 * A PRICE CHANGE IS NEVER JUST AN UPDATE. FR-6.5 wants a price history and 3.4
 * wants price changes in the audit log, so the two are written in the same
 * transaction as the change itself — otherwise the one thing an owner asks
 * about ("who put the price up?") is the one thing that can be missing.
 */
final readonly class CatalogService implements CatalogServiceContract
{
    public function __construct(
        private CatalogRepository $catalog,
        private AuditTrail $audit,
        private UnitOfWork $work,
    ) {
    }

    public function list(HospitalContext $context, CatalogKind $kind, array $filters): array
    {
        $context->assertCan($this->moduleFor($kind), AccessLevel::View);

        $paging = Input::paging($filters, default: 50);

        $result = $this->catalog->search(
            $kind,
            $context->branchFilterFor($this->moduleFor($kind)),
            [
                'q'           => (string) ($filters['q'] ?? ''),
                'category'    => (string) ($filters['category'] ?? ''),
                // Services only; the repository ignores it for the other three.
                // FR-6.4 makes this a free label, so it is passed through
                // rather than validated against a set — a hospital that calls
                // its consultations something else must still be able to find
                // them.
                'service_type' => (string) ($filters['service_type'] ?? ''),
                // The default is ACTIVE ONLY, because every clinical screen
                // picking from a catalogue wants what the hospital currently
                // offers. The admin screen asks for everything explicitly.
                'active_only' => Input::bool($filters, 'active_only', default: true),
            ],
            $paging['perPage'],
            $paging['offset'],
        );

        return [
            'data'    => $result['data'],
            'page'    => $paging['page'],
            'perPage' => $paging['perPage'],
            'total'   => $result['total'],
        ];
    }

    public function show(HospitalContext $context, CatalogKind $kind, string $id): array
    {
        $context->assertCan($this->moduleFor($kind), AccessLevel::View);

        $entry = $this->require($context, $kind, $id);

        if ($kind === CatalogKind::LabTest) {
            $entry['fields'] = $this->catalog->fieldsOf($id);
        }

        return $entry;
    }

    public function create(HospitalContext $context, CatalogKind $kind, array $input): array
    {
        $context->assertCan($this->moduleFor($kind), AccessLevel::All);

        $columns = $this->columnsFrom($kind, $input, required: true);
        $fields  = $kind === CatalogKind::LabTest ? $this->resultFieldsFrom($input) : [];

        if ($kind === CatalogKind::LabTest && $fields === []) {
            $fields = $this->defaultResultFields();
        }

        $id = $this->work->write($context, 'Adding a catalogue entry', function (WriteStamp $stamp) use ($context, $kind, $columns, $fields): string {
            $id = Uuid::v4()->value;

            $this->catalog->insert($kind, ['id' => $id, 'is_active' => 1] + $columns, $stamp);

            foreach ($fields as $order => $field) {
                $this->catalog->insertField([
                    'id'          => Uuid::v4()->value,
                    'lab_test_id' => $id,
                    'sort_order'  => $order,
                ] + $field, $stamp);
            }

            // The opening price is recorded as a history entry from zero, so
            // the history of an item is complete from its first day rather
            // than starting at its first CHANGE.
            $this->recordPrices($context, $kind, $id, [], $columns, $stamp);

            return $id;
        });

        $this->audit->record(
            $context->branchId, $context->userId, $context->username, 'catalog.created',
            $kind->value, $id, ['name' => $columns['name'] ?? ''],
            $context->ip, $this->work->stampedNow(),
        );

        return $this->show($context, $kind, $id);
    }

    public function update(HospitalContext $context, CatalogKind $kind, string $id, array $changes): array
    {
        $context->assertCan($this->moduleFor($kind), AccessLevel::All);

        $before  = $this->require($context, $kind, $id);
        $columns = $this->columnsFrom($kind, $changes, required: false);
        $fields  = $kind === CatalogKind::LabTest && \array_key_exists('fields', $changes)
            ? $this->resultFieldsFrom($changes)
            : null;

        if ($columns === [] && $fields === null) {
            return $this->show($context, $kind, $id);
        }

        $this->work->write($context, 'Editing a catalogue entry', function (WriteStamp $stamp) use ($context, $kind, $id, $before, $columns, $fields): void {
            if ($columns !== []) {
                $this->catalog->update($kind, $id, $columns, $stamp);
                $this->recordPrices($context, $kind, $id, $before, $columns, $stamp);
            }

            if ($fields !== null) {
                // Replaced wholesale rather than diffed. A result FIELD is
                // referenced by every result row ever entered, and the rows
                // snapshot the field's name, unit and range — so voiding the
                // old definitions changes nothing that has already been
                // reported.
                $this->catalog->voidFieldsOf($id, 'Result fields redefined', $stamp);

                foreach ($fields as $order => $field) {
                    $this->catalog->insertField([
                        'id'          => Uuid::v4()->value,
                        'lab_test_id' => $id,
                        'sort_order'  => $order,
                    ] + $field, $stamp);
                }
            }
        });

        return $this->show($context, $kind, $id);
    }

    public function setActive(HospitalContext $context, CatalogKind $kind, string $id, bool $active): array
    {
        $context->assertCan($this->moduleFor($kind), AccessLevel::All);

        $this->require($context, $kind, $id);

        $this->work->write($context, 'Changing a catalogue entry', function (WriteStamp $stamp) use ($kind, $id, $active): void {
            $this->catalog->setActive($kind, $id, $active, $stamp);
        });

        $this->audit->record(
            $context->branchId, $context->userId, $context->username,
            $active ? 'catalog.activated' : 'catalog.deactivated',
            $kind->value, $id, [], $context->ip, $this->work->stampedNow(),
        );

        return $this->show($context, $kind, $id);
    }

    public function import(HospitalContext $context, CatalogKind $kind, array $input): array
    {
        $context->assertCan($this->moduleFor($kind), AccessLevel::All);

        $csv = (string) ($input['csv'] ?? '');

        if (trim($csv) === '') {
            throw Input::refuse('csv', 'Choose a CSV file to import.');
        }

        // Bounded before parsing. A catalogue is a few hundred rows; a
        // multi-megabyte upload is a mistake or an attack, and either way the
        // branch server has 8 GB and four other machines depending on it.
        if (\strlen($csv) > 4 * 1024 * 1024) {
            throw Input::refuse('csv', 'That file is too large. Split it into smaller batches.');
        }

        ['rows' => $rows, 'errors' => $errors] = CsvCatalog::parse($kind, $csv);

        if ($rows === []) {
            return ['imported' => 0, 'skipped' => \count($errors), 'errors' => $errors];
        }

        // Existing names, so a re-run of the same file UPDATES rather than
        // creating a second "Paracetamol 500mg". An import that is not safe to
        // repeat is an import nobody dares re-run after fixing three rows.
        $existing = [];

        foreach ($this->catalog->search($kind, $context->branchFilterFor($this->moduleFor($kind)), ['active_only' => false], 5000, 0)['data'] as $row) {
            $existing[strtolower((string) $row['name'])] = $row;
        }

        $imported = $this->work->write($context, 'Importing a catalogue', function (WriteStamp $stamp) use ($context, $kind, $rows, $existing): int {
            $count = 0;

            foreach ($rows as $row) {
                $key     = strtolower((string) $row['name']);
                $columns = $this->columnsFrom($kind, $row, required: true);

                if (isset($existing[$key])) {
                    $id = (string) $existing[$key]['id'];
                    $this->catalog->update($kind, $id, $columns, $stamp);
                    $this->recordPrices($context, $kind, $id, $existing[$key], $columns, $stamp);
                } else {
                    $id = Uuid::v4()->value;
                    $this->catalog->insert($kind, ['id' => $id, 'is_active' => 1] + $columns, $stamp);

                    // A CSV carries no result fields, so an imported test used
                    // to arrive unreportable. Only on the INSERT branch: a
                    // re-run of the same file must not resurrect fields an
                    // administrator has since replaced.
                    if ($kind === CatalogKind::LabTest) {
                        foreach ($this->defaultResultFields() as $order => $field) {
                            $this->catalog->insertField([
                                'id'          => Uuid::v4()->value,
                                'lab_test_id' => $id,
                                'sort_order'  => $order,
                            ] + $field, $stamp);
                        }
                    }

                    $this->recordPrices($context, $kind, $id, [], $columns, $stamp);
                }

                $count++;
            }

            return $count;
        });

        $this->audit->record(
            $context->branchId, $context->userId, $context->username, 'catalog.imported',
            $kind->value, null, ['imported' => $imported, 'rejected' => \count($errors)],
            $context->ip, $this->work->stampedNow(),
        );

        return ['imported' => $imported, 'skipped' => \count($errors), 'errors' => $errors];
    }

    public function priceHistory(HospitalContext $context, CatalogKind $kind, string $id): array
    {
        $context->assertCan($this->moduleFor($kind), AccessLevel::View);

        $this->require($context, $kind, $id);

        return $this->catalog->priceHistory($kind, $id);
    }

    /**
     * Which 3.2 module governs each catalogue. See the class note.
     */
    private function moduleFor(CatalogKind $kind): string
    {
        return $kind === CatalogKind::Medicine ? 'stock' : 'admin';
    }

    /**
     * @param  array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function columnsFrom(CatalogKind $kind, array $input, bool $required): array
    {
        $columns = [];

        if ($required || \array_key_exists('name', $input)) {
            $columns['name'] = Input::string($input, 'name', 160);
        }

        if ($kind === CatalogKind::Medicine) {
            // `composition` is what {@see AllergyCheck} matches on, and the
            // only field that catches the same molecule under another brand.
            // A catalogue entered without it still works; it simply cannot
            // answer the question that matters.
            foreach (['form' => 48, 'strength' => 48, 'category' => 64, 'composition' => 255] as $field => $max) {
                if (\array_key_exists($field, $input)) {
                    $columns[$field] = Input::optionalString($input, $field, $max);
                }
            }

            if ($required || \array_key_exists('unit', $input)) {
                $columns['unit'] = Input::string($input, 'unit', 32);
            }

            if ($required || \array_key_exists('sell_price', $input)) {
                $columns['sell_price'] = Input::money($input, 'sell_price');
            }

            if (\array_key_exists('buy_price', $input)) {
                $columns['buy_price'] = Input::money($input, 'buy_price', required: false) ?? 0;
            }

            if (\array_key_exists('reorder_level', $input)) {
                $columns['reorder_level'] = Input::int($input, 'reorder_level', min: 0, max: 1_000_000, required: false) ?? 0;
            }

            return $columns;
        }

        if ($required || \array_key_exists('price', $input)) {
            $columns['price'] = Input::money($input, 'price');
        }

        if (\array_key_exists('notes', $input)) {
            $columns['notes'] = Input::optionalString($input, 'notes', 255);
        }

        if ($kind === CatalogKind::LabTest && \array_key_exists('sample_type', $input)) {
            $columns['sample_type'] = Input::optionalString($input, 'sample_type', 64);
        }

        if ($kind === CatalogKind::Service && \array_key_exists('service_type', $input)) {
            $columns['service_type'] = Input::optionalString($input, 'service_type', 48);
        }

        return $columns;
    }

    /**
     * FR-4.3's result fields.
     *
     * @param  array<string, mixed> $input
     * @return list<array<string, mixed>>
     */
    /**
     * The one field a lab test falls back to when nobody defined any.
     *
     * WITHOUT THIS a test is orderable, billable and NOT REPORTABLE:
     * `LabService::enterResults()` refuses a test with no fields, and by then
     * the patient has paid. Neither route into the catalogue could supply them
     * — `import()` reads only the CSV's columns, and the console had no input
     * for them at all — so in practice every lab test reached the laboratory
     * stuck, and the only way out was a direct API call.
     *
     * Free text, because a placeholder that invented a unit or a normal range
     * would be a clinical claim nobody made. An administrator replaces it
     * through "Set what a lab test reports", which swaps the set wholesale.
     *
     * @return list<array<string, mixed>>
     */
    private function defaultResultFields(): array
    {
        return [[
            'field_name'  => 'Result',
            'unit'        => null,
            'normal_min'  => null,
            'normal_max'  => null,
            'result_type' => LabResultType::Text->value,
        ]];
    }

    private function resultFieldsFrom(array $input): array
    {
        $rows   = \is_array($input['fields'] ?? null) ? $input['fields'] : [];
        $fields = [];

        foreach (array_values($rows) as $i => $row) {
            if (!\is_array($row)) {
                continue;
            }

            $type = LabResultType::parse((string) ($row['result_type'] ?? 'numeric'));

            $min = Input::decimal($row, 'normal_min');
            $max = Input::decimal($row, 'normal_max');

            if ($min !== null && $max !== null && $min > $max) {
                throw Input::refuse('fields', sprintf('Field %d has a minimum above its maximum.', $i + 1));
            }

            $fields[] = [
                'field_name'  => Input::string($row, 'field_name', 120),
                'unit'        => Input::optionalString($row, 'unit', 32),
                // A range on a text field would never be compared against
                // anything, and leaving it populated makes the printed sheet
                // claim a normal range that means nothing.
                'normal_min'  => $type->hasRange() ? $min : null,
                'normal_max'  => $type->hasRange() ? $max : null,
                'result_type' => $type->value,
            ];
        }

        return $fields;
    }

    /**
     * FR-6.5's price history, written inside the caller's transaction.
     *
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     */
    private function recordPrices(
        HospitalContext $context,
        CatalogKind $kind,
        string $id,
        array $before,
        array $after,
        WriteStamp $stamp,
    ): void {
        foreach (['price', 'sell_price', 'buy_price'] as $field) {
            if (!\array_key_exists($field, $after)) {
                continue;
            }

            $old = (int) ($before[$field] ?? 0);
            $new = (int) $after[$field];

            if ($old === $new) {
                continue;
            }

            $this->catalog->recordPriceChange([
                'id'         => Uuid::v4()->value,
                'catalog'    => $kind->value,
                'item_id'    => $id,
                'field'      => $field,
                'old_price'  => $old,
                'new_price'  => $new,
                'reason'     => null,
                'changed_at' => $stamp->at,
                'changed_by' => $context->userId === '' ? null : $context->userId,
            ], $stamp);
        }
    }

    /** @return array<string, mixed> */
    private function require(HospitalContext $context, CatalogKind $kind, string $id): array
    {
        $entry = $this->catalog->find($kind, $id, $context->branchFilterFor($this->moduleFor($kind)));

        if ($entry === null) {
            throw new ServiceException(
                'That catalogue entry was not found.',
                layer:   'service.hospital.catalog',
                context: ['catalog' => $kind->value, 'id' => $id],
                code:    404,
            );
        }

        return $entry;
    }
}
