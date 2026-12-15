<?php

declare(strict_types=1);

namespace Plugins\Hospital\Application\Support;

use AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\RepositoryException;
use Plugins\Hospital\API\Contracts\CodingServiceContract;
use Plugins\Hospital\API\Contracts\InpatientServiceContract;
use Plugins\Hospital\API\Contracts\MaternityServiceContract;
use Plugins\Hospital\API\Contracts\ReportServiceContract;
use Plugins\Hospital\Application\Context\HospitalContext;
use Plugins\Hospital\Domain\ValueObjects\Dhis2AgeBand;
use Plugins\Hospital\Domain\ValueObjects\Dhis2Source;
use Plugins\Hospital\Infrastructure\Persistence\Dhis2FigureRepository;

/**
 * Counts the figures a return needs, each through the department that owns it.
 *
 * THE INDICATOR IS DEFINED ONCE, IN THE DEPARTMENT. Maternity's counts come from
 * MaternityServiceContract::indicators(), so the DHIS2 return and the maternity
 * screen cannot disagree; coding's from CodingServiceContract::morbidity();
 * admissions from InpatientServiceContract; laboratory from the reports
 * contract's lab_statistics. Only outpatient attendances have no published
 * count, and are counted here from the visit table, with the definition stated
 * on that repository.
 *
 * WHAT COUNTS AS "UNAVAILABLE", AND WHAT DOES NOT
 * -----------------------------------------------
 * A RepositoryException means the department's tables are not there on this
 * branch, or a query on them failed. That figure is reported as not available,
 * by name, and the rest of the return is still counted. Any OTHER exception —
 * a refused permission, a bad date — is not a missing department and is NOT
 * swallowed: it reaches the caller and the return is not generated.
 */
final readonly class Dhis2Figures
{
    public function __construct(
        private MaternityServiceContract $maternity,
        private CodingServiceContract $coding,
        private InpatientServiceContract $inpatient,
        private ReportServiceContract $reports,
        private Dhis2FigureRepository $visits,
    ) {
    }

    /**
     * The figure for each element, keyed by the element's id.
     *
     * @param  list<array{id: string, source: Dhis2Source, filters: array<string, string>}> $elements
     * @return array<string, array{value: ?int, reason: ?string}>
     */
    public function read(HospitalContext $context, array $elements, string $from, string $to): array
    {
        // One call to each department per return, however many elements draw on
        // it: the memo is what keeps a 40-element return from querying maternity 40 times.
        $memo    = [];
        $grouped = [];

        foreach ($elements as $element) {
            $grouped[$element['source']->value][] = $element;
        }

        $out = [];

        foreach ($grouped as $key => $group) {
            $source = Dhis2Source::from((string) $key);

            try {
                $figures = $this->figuresFor($context, $source, $from, $to, $memo);
            } catch (RepositoryException) {
                foreach ($group as $element) {
                    $out[$element['id']] = ['value' => null, 'reason' => $source->unavailableReason()];
                }

                continue;
            }

            foreach ($group as $element) {
                $out[$element['id']] = [
                    'value'  => $this->pick($figures, $element['filters']),
                    'reason' => null,
                ];
            }
        }

        return $out;
    }

    /**
     * @param  array<string, mixed> $memo
     * @return array{total: int, by: array<string, int>}  `by` is keyed by the one filter value a source takes
     */
    private function figuresFor(HospitalContext $context, Dhis2Source $source, string $from, string $to, array &$memo): array
    {
        return match ($source) {
            Dhis2Source::AncContacts => $this->byKey(
                $this->indicators($context, $from, $to, $memo)['ancByContactNumber'], 'contact_no', 'count',
            ),
            Dhis2Source::Deliveries => $this->byKey(
                $this->indicators($context, $from, $to, $memo)['deliveriesByMode'], 'mode', 'count',
            ),
            Dhis2Source::Births => $this->byKey(
                $this->indicators($context, $from, $to, $memo)['birthsByOutcome'], 'outcome', 'count',
            ),
            Dhis2Source::LowWeightLiveBirths => $this->total(
                (int) $this->indicators($context, $from, $to, $memo)['totals']['lowBirthWeightLive'],
            ),
            Dhis2Source::MaternalDeaths => $this->total(
                (int) $this->indicators($context, $from, $to, $memo)['totals']['maternalDeaths'],
            ),
            Dhis2Source::OpdAttendances => $this->outpatientBands($context, $from, $to),
            Dhis2Source::Admissions     => $this->total((int) $this->inpatient->admissions($context, [
                'from' => $from, 'to' => $to, 'per_page' => 1,
            ])['total']),
            Dhis2Source::LabTests => $this->labTests($context, $from, $to),
            Dhis2Source::MorbidityCases => $this->morbidity($context, $from, $to),
        };
    }

    /**
     * @param  array<string, mixed> $memo
     * @return array<string, mixed>
     */
    private function indicators(HospitalContext $context, string $from, string $to, array &$memo): array
    {
        return $memo['maternity'] ??= $this->maternity->indicators($context, ['from' => $from, 'to' => $to]);
    }

    /**
     * @param  list<array<string, mixed>> $rows
     * @return array{total: int, by: array<string, int>}
     */
    private function byKey(array $rows, string $keyField, string $countField): array
    {
        $by    = [];
        $total = 0;

        foreach ($rows as $row) {
            $count = (int) $row[$countField];
            $by[(string) $row[$keyField]] = $count;
            $total += $count;
        }

        return ['total' => $total, 'by' => $by];
    }

    /** @return array{total: int, by: array<string, int>} */
    private function total(int $total): array
    {
        return ['total' => $total, 'by' => []];
    }

    /** @return array{total: int, by: array<string, int>} */
    private function outpatientBands(HospitalContext $context, string $from, string $to): array
    {
        $toExclusive = (new \DateTimeImmutable($to))->modify('+1 day')->format('Y-m-d 00:00:00');
        $visits      = $this->visits->outpatientAttendances($context->branchId, $from . ' 00:00:00', $toExclusive);

        $by = ['under_5' => 0, '5_14' => 0, '15_49' => 0, '50_plus' => 0, 'unknown' => 0];

        foreach ($visits as $visit) {
            $band = Dhis2AgeBand::of($visit['dob'], $visit['age_years'], substr($visit['created_at'], 0, 10));
            $by[$band]++;
        }

        return ['total' => \count($visits), 'by' => $by];
    }

    /** @return array{total: int, by: array<string, int>} */
    private function labTests(HospitalContext $context, string $from, string $to): array
    {
        // The reports contract, not the order repository: lab_statistics is the
        // one definition of "tests done" the hospital already reads from.
        $body = $this->reports->run($context, 'lab_statistics', ['from' => $from, 'to' => $to])['data'];

        return $this->total(array_sum(array_map(
            static fn(array $row): int => (int) $row['total'],
            $body['byTest'] ?? [],
        )));
    }

    /** @return array{total: int, by: array<string, int>} */
    private function morbidity(HospitalContext $context, string $from, string $to): array
    {
        $shape = $this->coding->morbidity($context, ['from' => $from, 'to' => $to]);

        $by = [];

        foreach ($shape['chapters'] as $chapter) {
            $by[(string) $chapter['chapter']] = (int) $chapter['cases'];
        }

        return ['total' => (int) $shape['total_cases'], 'by' => $by];
    }

    /**
     * @param  array{total: int, by: array<string, int>} $figures
     * @param  array<string, string>                     $filters
     */
    private function pick(array $figures, array $filters): int
    {
        if ($filters === []) {
            return $figures['total'];
        }

        // Every source takes at most one filter; the value it names is the key.
        return $figures['by'][(string) reset($filters)] ?? 0;
    }
}
