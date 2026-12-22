<?php

declare(strict_types=1);

namespace Plugins\Hospital\Domain\Services;

use Plugins\Hospital\Domain\ValueObjects\CatalogKind;
use Plugins\Hospital\Domain\ValueObjects\LabResultType;
use Plugins\Hospital\Domain\ValueObjects\Money;

/**
 * FR-6.x: "The system ships empty. The Branch Admin enters all catalogs through
 * simple screens, with CSV import for large lists."
 *
 * A hospital's first day is somebody typing in four hundred medicines. This
 * reads the spreadsheet they already have.
 *
 * It parses and REPORTS; it never writes. Every row is validated and the bad
 * ones come back with their line number and what was wrong with them, so the
 * admin fixes the file rather than hunting for which of four hundred rows did
 * not arrive. A file with one bad row still imports the other 399 — refusing
 * the lot would mean a four-hundred-row file can never be imported at all.
 */
final class CsvCatalog
{
    /**
     * The columns each catalog accepts. The first entry of each pair is the
     * canonical name; a header is matched case-insensitively with spaces,
     * hyphens and underscores treated alike, because "Sell Price", "sell_price"
     * and "SELL-PRICE" are the same column to everyone except a computer.
     *
     * @var array<string, array{required: list<string>, optional: list<string>}>
     */
    private const array COLUMNS = [
        'medicines'  => [
            'required' => ['name', 'unit', 'sell_price'],
            'optional' => ['form', 'strength', 'category', 'buy_price', 'reorder_level'],
        ],
        'lab-tests'  => [
            'required' => ['name', 'price'],
            'optional' => ['sample_type', 'notes', 'result_fields'],
        ],
        'procedures' => [
            'required' => ['name', 'price'],
            'optional' => ['notes'],
        ],
        'services'   => [
            'required' => ['name', 'price'],
            'optional' => ['type', 'notes'],
        ],
    ];

    /**
     * @param  string $csv  the uploaded file's contents
     * @return array{rows: list<array<string, mixed>>, errors: list<array{line: int, message: string}>}
     */
    public static function parse(CatalogKind $kind, string $csv): array
    {
        $spec = self::COLUMNS[$kind->value];

        return self::read($spec, $csv, 'name', static fn(array $row): array => self::row($kind, $row, $spec));
    }

    /**
     * The parser itself, for any table whose rows are a list of columns.
     *
     * Header matching, the missing-column report, blank-line skipping, the
     * line number on every error, and "a name repeated in one file" all live
     * here, so an importer for another table (the ICD-10 code book, say) gets
     * the same behaviour without a second copy of it.
     *
     * `$shape` turns one row of trimmed text into the row to store, and throws
     * \DomainException to reject it. `$keyColumn` is the column that must be
     * unique within the file, compared case-insensitively.
     *
     * @param  array{required: list<string>, optional: list<string>} $spec
     * @param  callable(array<string, string>): array<string, mixed> $shape
     * @return array{rows: list<array<string, mixed>>, errors: list<array{line: int, message: string}>}
     */
    public static function read(array $spec, string $csv, string $keyColumn, callable $shape): array
    {
        $lines   = self::lines($csv);
        $rows    = [];
        $errors  = [];

        if ($lines === []) {
            return ['rows' => [], 'errors' => [['line' => 0, 'message' => 'The file is empty.']]];
        }

        $header  = self::header(array_shift($lines), $spec);
        $missing = array_diff($spec['required'], array_values($header));

        if ($missing !== []) {
            return ['rows' => [], 'errors' => [[
                'line'    => 1,
                'message' => sprintf(
                    'The file is missing these columns: %s. Expected a header row with at least: %s.',
                    implode(', ', $missing),
                    implode(', ', $spec['required']),
                ),
            ]]];
        }

        $seen = [];

        foreach ($lines as $offset => $fields) {
            $line = $offset + 2;                       // +1 for the header, +1 for 1-based
            $row  = [];

            foreach ($header as $index => $column) {
                $row[$column] = trim((string) ($fields[$index] ?? ''));
            }

            try {
                $parsed = $shape($row);
            } catch (\DomainException $e) {
                $errors[] = ['line' => $line, 'message' => $e->getMessage()];
                continue;
            }

            // A name repeated inside one file is a mistake in the file. Letting
            // it through would create two catalogue entries a user then has to
            // tell apart on the prescribing screen.
            $key = strtolower((string) ($parsed[$keyColumn] ?? ''));

            if (isset($seen[$key])) {
                $errors[] = ['line' => $line, 'message' => sprintf(
                    '"%s" also appears on line %d of this file.',
                    (string) $parsed[$keyColumn],
                    $seen[$key],
                )];
                continue;
            }

            $seen[$key] = $line;
            $rows[]     = $parsed;
        }

        return ['rows' => $rows, 'errors' => $errors];
    }

    /**
     * @param  array{required: list<string>, optional: list<string>} $spec
     * @return array<string, mixed>
     * @throws \DomainException
     */
    /**
     * `result_fields` — what an imported lab test reports, from one CSV cell.
     *
     * ── WHY THE CSV CARRIES THEM AT ALL ────────────────────────────────────
     * "Tests created earlier, or imported from CSV, cannot be given result
     * fields, so the laboratory cannot enter results. Please add Result fields
     * to the Edit form, and let the CSV import carry them."
     *
     * An imported test was given a generic default set so it was at least
     * reportable, which is not the same as reporting the right thing: a
     * sickling test reports "Sickling", and nobody imports two hundred tests in
     * order to open two hundred forms and say so.
     *
     * ── THE SHAPE, AND WHY IT IS THIS ONE ──────────────────────────────────
     *
     *   Sickling:boolean | Haemoglobin:numeric:g/dL:12:16 | Comment:text
     *
     * `|` between fields and `:` within one, because a spreadsheet writes a
     * cell containing a comma as a quoted cell and operators then lose the
     * quotes when they edit it by hand — and a semicolon is what some locales
     * use as the CSV delimiter itself. Parts after the name are positional and
     * every one is optional: type, unit, low, high.
     *
     * A field this cannot read is a REFUSAL and not a silent skip, because a
     * laboratory that is given half of what the file said reports half of what
     * the doctor ordered. The line number comes from the parser above.
     *
     * @return list<array<string, mixed>>
     */
    private static function resultFields(string $value): array
    {
        $out = [];

        foreach (explode('|', $value) as $index => $spec) {
            $parts = array_map(trim(...), explode(':', $spec));
            $name  = (string) ($parts[0] ?? '');

            if ($name === '') {
                throw new \DomainException(sprintf(
                    'result_fields entry %d has no name. Write "Sickling:boolean", separating fields with |.',
                    $index + 1,
                ));
            }

            $type = ($parts[1] ?? '') === '' ? 'text' : strtolower((string) $parts[1]);

            if (LabResultType::tryFrom($type) === null) {
                throw new \DomainException(sprintf(
                    'result_fields entry "%s" asks for an unknown type "%s". Use one of: %s.',
                    $name,
                    $type,
                    implode(', ', array_column(LabResultType::cases(), 'value')),
                ));
            }

            $field = ['field_name' => $name, 'result_type' => $type];

            if (($parts[2] ?? '') !== '') {
                $field['unit'] = (string) $parts[2];
            }

            // The range, which only means anything on a number. Given on a
            // boolean or a free-text field it is a mistake worth naming: a
            // "normal range" on a yes/no answer is somebody mis-reading the
            // format, and ignoring it would hide that.
            foreach (['normal_min' => 3, 'normal_max' => 4] as $key => $at) {
                if (($parts[$at] ?? '') === '') {
                    continue;
                }

                if ($type !== LabResultType::Numeric->value) {
                    throw new \DomainException(sprintf(
                        'result_fields entry "%s" gives a normal range, which only a numeric field has.',
                        $name,
                    ));
                }

                if (!is_numeric($parts[$at])) {
                    throw new \DomainException(sprintf(
                        'result_fields entry "%s" has a normal range that is not a number.',
                        $name,
                    ));
                }

                $field[$key] = (float) $parts[$at];
            }

            $out[] = $field;
        }

        return $out;
    }
    private static function row(CatalogKind $kind, array $row, array $spec): array
    {
        $name = trim((string) ($row['name'] ?? ''));

        if ($name === '') {
            throw new \DomainException('The name is blank.');
        }

        $out = ['name' => $name];

        foreach ([...$spec['required'], ...$spec['optional']] as $column) {
            if ($column === 'name') {
                continue;
            }

            $value = $row[$column] ?? '';

            if ($value === '') {
                continue;
            }

            // THE CSV'S NAME IS NOT ALWAYS THE COLUMN'S NAME. A services
            // file's header says `type`, which is what an operator writes and
            // what the import help offers — but the column
            // `CatalogService::columnsFrom()` reads is `service_type`. Emitted
            // under the header's own name, the value was parsed, validated and
            // then silently dropped: every service imported from a CSV had a
            // blank kind, and `CsvCatalogTest` passed because it asserted the
            // price and never the type.
            $key = $column === 'type' ? 'service_type' : $column;

            $out[$key] = match ($column) {
                'price', 'sell_price', 'buy_price' => Money::parse($value, $column)->amount,
                'reorder_level'                    => self::count($value),
                'result_fields'                    => self::resultFields($value),
                default                            => $value,
            };
        }

        foreach ($spec['required'] as $column) {
            if (!\array_key_exists($column, $out)) {
                throw new \DomainException(sprintf('%s is required and was blank.', $column));
            }
        }

        // A medicine with a selling price below its buying price is legal and
        // is almost always a transposed pair of columns. The profit report
        // (8.2) would otherwise show a loss on every sale of it.
        if ($kind === CatalogKind::Medicine
            && isset($out['buy_price'], $out['sell_price'])
            && $out['buy_price'] > $out['sell_price']) {
            throw new \DomainException(sprintf(
                'The buying price (%d) is above the selling price (%d). Check the columns are the right way round.',
                $out['buy_price'],
                $out['sell_price'],
            ));
        }

        return $out;
    }

    private static function count(string $value): int
    {
        $clean = str_replace([',', ' '], '', $value);

        if (preg_match('/^\d+$/', $clean) !== 1) {
            throw new \DomainException(sprintf('"%s" is not a whole number.', $value));
        }

        return (int) $clean;
    }

    /**
     * @param  array{required: list<string>, optional: list<string>} $spec
     * @return array<int, string>  column index => canonical name
     */
    private static function header(array $fields, array $spec): array
    {
        $known = [];

        foreach ([...$spec['required'], ...$spec['optional']] as $column) {
            $known[self::normalise($column)] = $column;
        }

        $header = [];

        foreach ($fields as $index => $raw) {
            $key = self::normalise((string) $raw);

            if (isset($known[$key])) {
                $header[$index] = $known[$key];
            }
        }

        return $header;
    }

    private static function normalise(string $value): string
    {
        // A UTF-8 BOM on the first header cell is what Excel writes, and it
        // would otherwise make column one unrecognisable in every exported file.
        $value = str_replace("\u{FEFF}", '', $value);

        return strtolower((string) preg_replace('/[^a-z0-9]+/i', '_', trim($value)));
    }

    /** @return list<list<string>> */
    private static function lines(string $csv): array
    {
        $handle = fopen('php://memory', 'r+');

        if ($handle === false) {
            throw new \RuntimeException('Could not open a buffer to read the CSV.');
        }

        fwrite($handle, $csv);
        rewind($handle);

        $rows = [];

        while (($fields = fgetcsv($handle, 0, ',', '"', '')) !== false) {
            // fgetcsv returns [null] for a blank line.
            if ($fields === [null] || $fields === []) {
                continue;
            }

            $rows[] = array_map(static fn(mixed $f): string => (string) $f, $fields);
        }

        fclose($handle);

        return $rows;
    }
}
