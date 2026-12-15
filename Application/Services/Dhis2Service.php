<?php

declare(strict_types=1);

namespace Plugins\Hospital\Application\Services;

use AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\ServiceException;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\EncryptionPort;
use Plugins\Hospital\API\Contracts\Dhis2ServiceContract;
use Plugins\Hospital\Application\Context\HospitalContext;
use Plugins\Hospital\Application\Context\WriteStamp;
use Plugins\Hospital\Application\Support\AuditTrail;
use Plugins\Hospital\Application\Support\Dhis2Figures;
use Plugins\Hospital\Application\Support\Input;
use Plugins\Hospital\Application\Support\UnitOfWork;
use Plugins\Hospital\Domain\Services\Dhis2Csv;
use Plugins\Hospital\Domain\Services\Dhis2Payload;
use Plugins\Hospital\Domain\Services\Dhis2ReturnRules;
use Plugins\Hospital\Domain\ValueObjects\AccessLevel;
use Plugins\Hospital\Domain\ValueObjects\Dhis2AuthMode;
use Plugins\Hospital\Domain\ValueObjects\Dhis2Outcome;
use Plugins\Hospital\Domain\ValueObjects\Dhis2Period;
use Plugins\Hospital\Domain\ValueObjects\Dhis2PeriodType;
use Plugins\Hospital\Domain\ValueObjects\Dhis2ReturnStatus;
use Plugins\Hospital\Domain\ValueObjects\Dhis2Source;
use Plugins\Hospital\Domain\ValueObjects\Dhis2Uid;
use Plugins\Hospital\Domain\ValueObjects\Uuid;
use Plugins\Hospital\Infrastructure\Gateways\Dhis2Answer;
use Plugins\Hospital\Infrastructure\Gateways\Dhis2Gateway;
use Plugins\Hospital\Infrastructure\Persistence\Dhis2ConnectionRepository;
use Plugins\Hospital\Infrastructure\Persistence\Dhis2Repository;
use Plugins\Hospital\Infrastructure\Persistence\Dhis2ReturnRepository;

/**
 * HMIS reporting to DHIS2, from the data set down to the send.
 *
 * THE RETURN IS A SNAPSHOT
 * ------------------------
 * Generating a return copies the data set's identifiers, the period's dates
 * and each element's label and uids onto the return, and counts every figure
 * once. Changing the setup afterwards does not change a return already made.
 *
 * AN OVERRIDE NEVER REPLACES A COUNT
 * ----------------------------------
 * A human's figure is kept beside the computed one, with its reason and who set
 * it. The count stays on the row. A reviewer can always see what the system
 * counted and what a person chose to send instead.
 *
 * NOTHING IS DELETED
 * ------------------
 * A return is voided while nobody has sent it, and never after. A rejected
 * return is reopened, corrected and sent again, and its rejection stays on
 * record. Setup data is deactivated.
 *
 * NO NETWORK INSIDE A TRANSACTION
 * -------------------------------
 * Submission writes "sent" first, commits, then calls the instance, then writes
 * the answer. A slow or silent instance can therefore never hold a database
 * lock, and a crash mid-call leaves a return that says "sent" and waits for its
 * answer rather than one that looks unsent and is sent twice.
 *
 * WHO MAY DO WHAT
 * ---------------
 *   read anything                       dhis2 V
 *   set up data sets, elements, the     dhis2 A   (administrator, records officer)
 *     connection and its credential
 *   generate, recount, amend, ready,    dhis2 C
 *     reopen
 *   send, record an answer, void        dhis2 A   (sending is an administrative act)
 */
final readonly class Dhis2Service implements Dhis2ServiceContract
{
    private const string MODULE = 'dhis2';

    private const array PERIOD_TYPES = ['monthly', 'quarterly', 'weekly'];

    public function __construct(
        private Dhis2Repository $sets,
        private Dhis2ReturnRepository $returns,
        private Dhis2ConnectionRepository $connections,
        private Dhis2Figures $figures,
        private Dhis2Gateway $gateway,
        private AuditTrail $audit,
        private UnitOfWork $work,
        /**
         * Encrypts the DHIS2 credential. Optional, so a deployment without an
         * encryption adapter still generates and downloads returns; it simply
         * cannot save a credential or send, and says so before writing anything.
         */
        private ?EncryptionPort $crypto = null,
    ) {
    }

    // ── Sources ──────────────────────────────────────────────────────────────

    public function sources(HospitalContext $context): array
    {
        $context->assertCan(self::MODULE, AccessLevel::View);

        return array_map(static fn(Dhis2Source $s): array => [
            'key'     => $s->value,
            'label'   => $s->label(),
            'filters' => $s->filters(),
        ], Dhis2Source::cases());
    }

    // ── Data sets ────────────────────────────────────────────────────────────

    public function datasets(HospitalContext $context, array $filters): array
    {
        $context->assertCan(self::MODULE, AccessLevel::View);

        $paging = Input::paging($filters);
        $page   = $this->sets->datasets($context->branchFilterFor(self::MODULE), [
            'q'           => Input::optionalString($filters, 'q', 120),
            'active_only' => Input::bool($filters, 'active_only'),
            'period_type' => $this->optionalPeriodType($filters),
        ], $paging['perPage'], $paging['offset']);

        return [
            'data'    => $page['data'],
            'page'    => $paging['page'],
            'perPage' => $paging['perPage'],
            'total'   => $page['total'],
        ];
    }

    public function showDataset(HospitalContext $context, string $datasetId): array
    {
        $context->assertCan(self::MODULE, AccessLevel::View);

        return $this->datasetView($context, $datasetId, $context->branchFilterFor(self::MODULE));
    }

    public function createDataset(HospitalContext $context, array $input): array
    {
        $context->assertCan(self::MODULE, AccessLevel::All);

        $columns = $this->datasetColumns($input, complete: true);
        $id      = Uuid::v4()->value;

        $this->work->write($context, 'Adding a data set', function (WriteStamp $stamp) use ($context, $id, $columns): void {
            $this->assertCodeFree($columns['code'], $context->branchId, null);

            $this->sets->insertDataset(['id' => $id, 'is_active' => 1] + $columns, $stamp);
        });

        $this->log($context, 'dhis2.dataset.created', 'dhis2_dataset', $id, ['code' => $columns['code']]);

        return $this->datasetView($context, $id, $context->branchId);
    }

    public function updateDataset(HospitalContext $context, string $datasetId, array $input): array
    {
        $context->assertCan(self::MODULE, AccessLevel::All);

        $before  = $this->requireDataset($context, $datasetId, $context->branchId);
        $columns = $this->datasetColumns($input, complete: false);

        if ($columns !== []) {
            $this->work->write($context, 'Editing a data set', function (WriteStamp $stamp) use ($context, $datasetId, $columns): void {
                if (isset($columns['code'])) {
                    $this->assertCodeFree($columns['code'], $context->branchId, $datasetId);
                }

                $this->sets->updateDataset($datasetId, $columns, $stamp);
            });

            $this->log($context, 'dhis2.dataset.updated', 'dhis2_dataset', $datasetId, [
                'changed' => array_keys($columns), 'was' => (string) $before['code'],
            ]);
        }

        return $this->datasetView($context, $datasetId, $context->branchId);
    }

    public function setDatasetActive(HospitalContext $context, string $datasetId, bool $active): array
    {
        $context->assertCan(self::MODULE, AccessLevel::All);

        $this->requireDataset($context, $datasetId, $context->branchId);

        $this->work->write($context, 'Changing a data set', function (WriteStamp $stamp) use ($datasetId, $active): void {
            $this->sets->updateDataset($datasetId, ['is_active' => $active ? 1 : 0], $stamp);
        });

        $this->log($context, $active ? 'dhis2.dataset.activated' : 'dhis2.dataset.deactivated', 'dhis2_dataset', $datasetId, []);

        return $this->datasetView($context, $datasetId, $context->branchId);
    }

    // ── Data elements ────────────────────────────────────────────────────────

    public function addElement(HospitalContext $context, string $datasetId, array $input): array
    {
        $context->assertCan(self::MODULE, AccessLevel::All);

        $set     = $this->requireDataset($context, $datasetId, $context->branchId);
        $this->assertSetOn($set);
        $columns = $this->elementColumns($input);
        $id      = Uuid::v4()->value;

        $this->work->write($context, 'Mapping a data element', function (WriteStamp $stamp) use ($context, $datasetId, $id, $columns): void {
            $this->assertCellFree($datasetId, $columns, $context->branchId, null);

            $this->sets->insertElement(['id' => $id, 'dataset_id' => $datasetId, 'is_active' => 1] + $columns, $stamp);
        });

        $this->log($context, 'dhis2.element.mapped', 'dhis2_element', $id, [
            'dataset_id' => $datasetId, 'source_key' => $columns['source_key'],
        ]);

        return $this->presentElement($this->requireElement($context, $id, $context->branchId));
    }

    public function updateElement(HospitalContext $context, string $elementId, array $input): array
    {
        $context->assertCan(self::MODULE, AccessLevel::All);

        $current = $this->requireElement($context, $elementId, $context->branchId);

        // Merged, then validated whole: an update that changes only the label must
        // still satisfy every rule the source and its filters carry.
        $merged = $input + [
            'dhis2_element_uid'          => (string) $current['dhis2_element_uid'],
            'category_option_combo_uid'  => $current['category_option_combo_uid'],
            'label'                      => (string) $current['label'],
            'source_key'                 => (string) $current['source_key'],
            'source_filters'             => $this->decodeFilters($current['source_filters']),
        ];

        $columns = $this->elementColumns($merged);

        $this->work->write($context, 'Changing a data element', function (WriteStamp $stamp) use ($context, $current, $elementId, $columns): void {
            $this->assertCellFree((string) $current['dataset_id'], $columns, $context->branchId, $elementId);

            $this->sets->updateElement($elementId, $columns, $stamp);
        });

        $this->log($context, 'dhis2.element.updated', 'dhis2_element', $elementId, ['changed' => array_keys($input)]);

        return $this->presentElement($this->requireElement($context, $elementId, $context->branchId));
    }

    public function setElementActive(HospitalContext $context, string $elementId, bool $active): array
    {
        $context->assertCan(self::MODULE, AccessLevel::All);

        $this->requireElement($context, $elementId, $context->branchId);

        $this->work->write($context, 'Changing a data element', function (WriteStamp $stamp) use ($elementId, $active): void {
            $this->sets->updateElement($elementId, ['is_active' => $active ? 1 : 0], $stamp);
        });

        $this->log($context, $active ? 'dhis2.element.activated' : 'dhis2.element.deactivated', 'dhis2_element', $elementId, []);

        return $this->presentElement($this->requireElement($context, $elementId, $context->branchId));
    }

    // ── The connection ───────────────────────────────────────────────────────

    public function connection(HospitalContext $context): array
    {
        $context->assertCan(self::MODULE, AccessLevel::View);

        return $this->presentConnection($this->connections->find($context->branchFilterFor(self::MODULE)));
    }

    public function saveConnection(HospitalContext $context, array $input): array
    {
        $context->assertCan(self::MODULE, AccessLevel::All);

        $existing = $this->connections->find($context->branchId);
        $baseUrl  = $this->baseUrlOf($input);
        $mode     = $this->authModeOf($input);
        // Basic sign-in needs the account name; a token does not use one.
        $username = $mode === Dhis2AuthMode::Basic
            ? Input::string($input, 'username', 160)
            : null;

        $columns = [
            'base_url'  => $baseUrl,
            'auth_mode' => $mode->value,
            'username'  => $username,
            // The default is the STORED value, not `true`. The console draws
            // this as a three-way select whose "Leave as it is" posts an empty
            // string, and `Input::bool` reads an empty string as the default —
            // so defaulting to `true` would silently resume a connection an
            // administrator had paused, every time anybody corrected the URL.
            // A connection being set up for the first time has nothing to keep
            // and starts active.
            'is_active' => Input::bool(
                $input,
                'is_active',
                default: $existing === null || (int) $existing['is_active'] === 1,
            ) ? 1 : 0,
        ];

        $secret = trim((string) ($input['secret'] ?? ''));
        $changed = false;

        if ($secret !== '' || $existing === null) {
            if ($secret === '') {
                throw Input::refuse('secret', 'Enter the DHIS2 access token, or the password for the account.');
            }

            // Refused before anything is written: a credential that cannot be
            // encrypted must never be stored in the clear as a fallback.
            if ($this->crypto === null) {
                throw new ServiceException(
                    'Saving the DHIS2 credential needs an encryption adapter, and none is installed on this server. Nothing was saved.',
                    layer: 'service.hospital.dhis2',
                );
            }

            $columns['secret_enc']  = $this->crypto->encryptString($secret);
            // Never the whole secret: a short one would be shown in full.
            $columns['secret_hint'] = strlen($secret) >= 12 ? substr($secret, -4) : '****';
            $changed = true;
        }

        $this->work->write($context, 'Saving the DHIS2 connection', function (WriteStamp $stamp) use ($context, $existing, $columns): void {
            if ($existing === null) {
                $this->connections->insert(['id' => Uuid::v4()->value] + $columns, $stamp);

                return;
            }

            $this->connections->update((string) $existing['id'], $columns, $stamp);
        });

        // The credential is not in these details, and neither is the address's path.
        $this->log($context, 'dhis2.connection.saved', 'dhis2_connection', null, [
            'auth_mode' => $mode->value, 'secret_changed' => $changed,
        ]);

        return $this->presentConnection($this->connections->find($context->branchId));
    }

    // ── Returns ──────────────────────────────────────────────────────────────

    public function returns(HospitalContext $context, array $filters): array
    {
        $context->assertCan(self::MODULE, AccessLevel::View);

        $paging = Input::paging($filters);
        $page   = $this->returns->search($context->branchFilterFor(self::MODULE), [
            'dataset_id' => Input::optionalUuid($filters, 'dataset_id'),
            'period'     => Input::optionalString($filters, 'period', 16),
            'status'     => $this->optionalStatus($filters),
        ], $paging['perPage'], $paging['offset']);

        return [
            'data'    => array_map($this->presentReturn(...), $page['data']),
            'page'    => $paging['page'],
            'perPage' => $paging['perPage'],
            'total'   => $page['total'],
        ];
    }

    public function showReturn(HospitalContext $context, string $returnId): array
    {
        $context->assertCan(self::MODULE, AccessLevel::View);

        return $this->returnView($context, $returnId, $context->branchFilterFor(self::MODULE));
    }

    public function generate(HospitalContext $context, array $input): array
    {
        $context->assertCan(self::MODULE, AccessLevel::Create);

        $branch  = $context->branchId;
        $set     = $this->requireDataset($context, Input::uuid($input, 'dataset_id'), $branch);
        $this->assertSetOn($set);

        $period = $this->periodOf($set, $input);

        $this->assertNoLiveReturn((string) $set['id'], $period, $branch);

        $elements = $this->sets->elementsOf((string) $set['id'], $branch, activeOnly: true);

        if ($elements === []) {
            throw Input::refuse('dataset_id', 'This data set has no data elements. Map them into it first.');
        }

        // Counted BEFORE the write: a department's read is not part of this
        // transaction, and a return is never half-counted.
        $counted = $this->figures->read($context, $this->countable($elements), $period->from, $period->to);

        $id = Uuid::v4()->value;

        $this->work->write($context, 'Generating a return', function (WriteStamp $stamp) use ($context, $set, $period, $id, $elements, $counted, $branch): void {
            // Re-checked inside the write: two officers generating the same period
            // at the same moment must not both succeed.
            $this->assertNoLiveReturn((string) $set['id'], $period, $branch);

            $this->returns->insertReturn([
                'id'                => $id,
                'dataset_id'        => (string) $set['id'],
                'dataset_code'      => (string) $set['code'],
                'dataset_name'      => (string) $set['name'],
                'dhis2_dataset_uid' => (string) $set['dhis2_dataset_uid'],
                'org_unit_uid'      => (string) $set['org_unit_uid'],
                'period'            => $period->code,
                'period_from'       => $period->from,
                'period_to'         => $period->to,
                'status'            => Dhis2ReturnStatus::Draft->value,
                'generated_at'      => $stamp->at,
                'generated_by'      => $stamp->userId,
            ], $stamp);

            foreach ($elements as $element) {
                $this->returns->insertValue(
                    ['id' => Uuid::v4()->value, 'report_id' => $id] + $this->valueColumns($element, $counted[$element['id']]),
                    $stamp,
                );
            }
        });

        $unavailable = count(array_filter($counted, static fn(array $c): bool => $c['value'] === null));

        $this->log($context, 'dhis2.return.generated', 'dhis2_return', $id, [
            'dataset' => (string) $set['code'], 'period' => $period->code, 'elements' => count($elements),
            'unavailable' => $unavailable,
        ]);

        return $this->returnView($context, $id, $branch);
    }

    public function refresh(HospitalContext $context, string $returnId): array
    {
        $context->assertCan(self::MODULE, AccessLevel::Create);

        $branch = $context->branchId;
        $report = $this->requireReturn($context, $returnId, $branch);
        $status = $this->statusOf($report);

        if (!$status->isEditable()) {
            throw Input::refuse('id', 'A sent return keeps the figures it was sent with. Only a draft or a ready return can be recounted.');
        }

        $all    = $this->sets->elementsOf((string) $report['dataset_id'], $branch, activeOnly: false);
        $active = array_values(array_filter($all, static fn(array $e): bool => (int) $e['is_active'] === 1));

        $counted = $this->figures->read(
            $context,
            $this->countable($active),
            (string) $report['period_from'],
            (string) $report['period_to'],
        );

        $existing = [];

        foreach ($this->returns->valuesOf($returnId, $branch) as $value) {
            $existing[(string) $value['element_id']] = $value;
        }

        $activeIds = array_map(static fn(array $e): string => (string) $e['id'], $active);

        $this->work->write($context, 'Recounting a return', function (WriteStamp $stamp) use ($returnId, $active, $counted, $existing, $activeIds, $status): void {
            foreach ($active as $element) {
                $figure = $counted[$element['id']];

                if (isset($existing[$element['id']])) {
                    $this->returns->updateValue((string) $existing[$element['id']]['id'], [
                        'element_label'            => (string) $element['label'],
                        'dhis2_element_uid'        => (string) $element['dhis2_element_uid'],
                        'category_option_combo_uid' => $element['category_option_combo_uid'],
                        'source_key'               => (string) $element['source_key'],
                        'computed_value'           => $figure['value'],
                        'unavailable_reason'       => $figure['reason'],
                    ], $stamp);

                    continue;
                }

                $this->returns->insertValue(
                    ['id' => Uuid::v4()->value, 'report_id' => $returnId] + $this->valueColumns($element, $figure),
                    $stamp,
                );
            }

            // A figure whose element was switched off since generation leaves the
            // return: voided, not deleted, so the record shows it was removed.
            foreach ($existing as $elementId => $value) {
                if (!\in_array((string) $elementId, $activeIds, true)) {
                    $this->returns->voidValue(
                        (string) $value['id'],
                        'The data element was switched off after this return was generated.',
                        $stamp,
                    );
                }
            }

            if ($status === Dhis2ReturnStatus::Ready) {
                $this->returns->updateReturn($returnId, ['status' => Dhis2ReturnStatus::Draft->value], $stamp);
            }
        });

        $this->log($context, 'dhis2.return.recounted', 'dhis2_return', $returnId, ['elements' => count($active)]);

        return $this->returnView($context, $returnId, $branch);
    }

    public function amendValue(HospitalContext $context, string $returnId, string $valueId, array $input): array
    {
        $context->assertCan(self::MODULE, AccessLevel::Create);

        $branch = $context->branchId;
        $report = $this->requireReturn($context, $returnId, $branch);
        $status = $this->statusOf($report);

        if (!$status->isEditable()) {
            throw Input::refuse('id', 'A sent return is not changed. Its figures stay as they were sent.');
        }

        $value = $this->returns->findValue($valueId, $returnId, $branch);

        if ($value === null) {
            throw Input::refuse('value_id', 'That figure was not found on this return.');
        }

        // Blank clears the override. A figure must then stand on its own count.
        $override = Input::int($input, 'override_value', min: 0, max: 999999999, required: false);

        $columns = $override === null
            ? ['override_value' => null, 'override_reason' => null, 'overridden_at' => null, 'overridden_by' => null]
            : [
                'override_value'  => $override,
                'override_reason' => Input::reason($input),
                'overridden_by'   => $context->userId === '' ? null : $context->userId,
            ];

        $this->work->write($context, 'Amending a return figure', function (WriteStamp $stamp) use ($valueId, $columns, $returnId, $status): void {
            if ($columns['override_value'] !== null) {
                $columns['overridden_at'] = $stamp->at;
            }

            $this->returns->updateValue($valueId, $columns, $stamp);

            // A changed figure means the ready check no longer describes the return.
            if ($status === Dhis2ReturnStatus::Ready) {
                $this->returns->updateReturn($returnId, ['status' => Dhis2ReturnStatus::Draft->value], $stamp);
            }
        });

        $this->log($context, 'dhis2.return.amended', 'dhis2_return', $returnId, [
            'element'    => (string) $value['element_label'],
            'computed'   => $value['computed_value'],
            'override'   => $override,
            'reason_set' => $override !== null,
        ]);

        return $this->returnView($context, $returnId, $branch);
    }

    public function markReady(HospitalContext $context, string $returnId): array
    {
        $context->assertCan(self::MODULE, AccessLevel::Create);

        $branch = $context->branchId;
        $report = $this->requireReturn($context, $returnId, $branch);
        $this->transition($report, Dhis2ReturnStatus::Ready);

        $values = $this->returns->valuesOf($returnId, $branch);

        if ($values === []) {
            throw Input::refuse('id', 'This return has no figures. Map the data elements into its data set first.');
        }

        $gaps = Dhis2ReturnRules::gaps($this->gapRows($values));

        if ($gaps !== []) {
            throw Input::refuse('id', sprintf(
                'Not ready: these figures have no value: %s. Enter a figure for each. Where the service was not offered, enter 0 and say why.',
                implode(', ', $gaps),
            ));
        }

        $this->work->write($context, 'Marking a return ready', function (WriteStamp $stamp) use ($returnId): void {
            $this->returns->updateReturn($returnId, ['status' => Dhis2ReturnStatus::Ready->value], $stamp);
        });

        $this->log($context, 'dhis2.return.ready', 'dhis2_return', $returnId, []);

        return $this->returnView($context, $returnId, $branch);
    }

    public function reopen(HospitalContext $context, string $returnId, array $input): array
    {
        $context->assertCan(self::MODULE, AccessLevel::Create);

        $reason = Input::reason($input);
        $branch = $context->branchId;
        $report = $this->requireReturn($context, $returnId, $branch);
        $this->transition($report, Dhis2ReturnStatus::Draft);

        $this->work->write($context, 'Reopening a return', function (WriteStamp $stamp) use ($returnId): void {
            // The rejection stays on the row. Only the status moves.
            $this->returns->updateReturn($returnId, ['status' => Dhis2ReturnStatus::Draft->value], $stamp);
        });

        $this->log($context, 'dhis2.return.reopened', 'dhis2_return', $returnId, ['reason' => $reason]);

        return $this->returnView($context, $returnId, $branch);
    }

    public function submit(HospitalContext $context, string $returnId): array
    {
        $context->assertCan(self::MODULE, AccessLevel::All);

        $branch     = $context->branchId;
        $report     = $this->requireReturn($context, $returnId, $branch);
        $this->transition($report, Dhis2ReturnStatus::Submitted);

        $connection = $this->connections->find($branch);

        if ($connection === null || (int) $connection['is_active'] !== 1) {
            throw Input::refuse('connection', 'Set up the DHIS2 connection first: the instance address and its credential. Nothing was sent.');
        }

        // Every refusal that can be known in advance is made BEFORE anything is written.
        if (!$this->gateway->available()) {
            throw Input::refuse('connection', 'Sending to DHIS2 needs an HTTP client on this server, and none is installed. Nothing was sent. Download the CSV or the DHIS2 JSON and send it from a machine that can reach the instance.');
        }

        if ($this->crypto === null) {
            throw Input::refuse('connection', 'The DHIS2 credential cannot be read: no encryption adapter is installed on this server. Nothing was sent.');
        }

        $values = $this->returns->valuesOf($returnId, $branch);
        $gaps   = Dhis2ReturnRules::gaps($this->gapRows($values));

        if ($values === [] || $gaps !== []) {
            throw Input::refuse('id', $values === []
                ? 'This return has no figures to send.'
                : sprintf('Not sent: these figures have no value: %s.', implode(', ', $gaps)));
        }

        $payload = $this->payloadOf($report, $values);

        try {
            $secret = $this->crypto->decryptString((string) $connection['secret_enc']);
        } catch (\Throwable $e) {
            throw new ServiceException(
                'The DHIS2 credential could not be read. Save the connection again. Nothing was sent.',
                layer: 'service.hospital.dhis2',
                previous: $e,
            );
        }

        $this->work->write($context, 'Sending a return', function (WriteStamp $stamp) use ($returnId): void {
            $this->returns->updateReturn($returnId, [
                'status'       => Dhis2ReturnStatus::Submitted->value,
                'submitted_at' => $stamp->at,
                'submitted_by' => $stamp->userId,
            ], $stamp);
        });

        $this->log($context, 'dhis2.return.sent', 'dhis2_return', $returnId, [
            'period' => (string) $report['period'], 'figures' => \count($payload['dataValues']),
        ]);

        // The network call. Outside every transaction, and after "sent" is on record.
        $answer = $this->gateway->postDataValues(
            (string) $connection['base_url'],
            Dhis2AuthMode::from((string) $connection['auth_mode']),
            $connection['username'] === null ? null : (string) $connection['username'],
            $secret,
            $payload,
        );

        $this->recordAnswer($context, $returnId, $answer);

        if ($answer->outcome === Dhis2Outcome::Unknown) {
            throw new ServiceException(
                $answer->summary . ' The return stays "sent" until its answer is recorded. Check the instance before sending it again.',
                layer: 'service.hospital.dhis2',
                context: ['http_status' => $answer->httpStatus],
            );
        }

        return $this->returnView($context, $returnId, $branch);
    }

    public function recordResponse(HospitalContext $context, string $returnId, array $input): array
    {
        $context->assertCan(self::MODULE, AccessLevel::All);

        $branch   = $context->branchId;
        $report   = $this->requireReturn($context, $returnId, $branch);
        $status   = Input::oneOf($input, 'status', ['accepted', 'rejected']);
        $target   = Dhis2ReturnStatus::from($status);
        $this->transition($report, $target);

        $response = Input::optionalString($input, 'response', Dhis2Answer::BODY_LIMIT);
        $reason   = $target === Dhis2ReturnStatus::Rejected
            ? Input::string($input, 'reason', 500)
            : null;

        $this->work->write($context, 'Recording the answer', function (WriteStamp $stamp) use ($returnId, $target, $response, $reason): void {
            $this->returns->updateReturn($returnId, [
                'status'           => $target->value,
                'response_text'    => $response,
                'rejection_reason' => $reason,
                'responded_at'     => $stamp->at,
                'responded_by'     => $stamp->userId,
            ], $stamp);
        });

        $this->log($context, 'dhis2.return.answer_recorded', 'dhis2_return', $returnId, ['status' => $status]);

        return $this->returnView($context, $returnId, $branch);
    }

    public function voidReturn(HospitalContext $context, string $returnId, array $input): array
    {
        $context->assertCan(self::MODULE, AccessLevel::All);

        $branch = $context->branchId;
        $report = $this->requireReturn($context, $returnId, $branch);
        $status = $this->statusOf($report);

        if (!$status->isVoidable()) {
            throw Input::refuse('id', 'A return that was sent cannot be voided. It stays on record with its answer.');
        }

        $reason = Input::reason($input);

        $this->work->write($context, 'Voiding a return', function (WriteStamp $stamp) use ($returnId, $reason): void {
            // Zero rows means it was already void: success, so a double click is harmless.
            $this->returns->voidReturn($returnId, $reason, $stamp);
        });

        $this->log($context, 'dhis2.return.voided', 'dhis2_return', $returnId, [
            'period' => (string) $report['period'], 'reason' => $reason,
        ]);

        return ['voided' => $returnId];
    }

    public function csv(HospitalContext $context, string $returnId): array
    {
        $context->assertCan(self::MODULE, AccessLevel::View);

        $report = $this->requireReturn($context, $returnId, $context->branchFilterFor(self::MODULE));
        $values = $this->presentValues($this->returns->valuesOf($returnId, $context->branchFilterFor(self::MODULE)));

        $rows = [[
            'Data set', 'Period', 'Facility org unit', 'Data element', 'Option combo', 'Element',
            'Value to report', 'Counted', 'Overridden to', 'Reason for override', 'Note',
        ]];

        foreach ($values as $value) {
            $unavailable = $value['computed_value'] === null && $value['override_value'] === null;

            $rows[] = [
                (string) $report['dataset_code'],
                (string) $report['period'],
                (string) $report['org_unit_uid'],
                (string) $value['dhis2_element_uid'],
                $value['category_option_combo_uid'],
                (string) $value['element_label'],
                $value['effective'],
                $value['computed_value'],
                $value['override_value'],
                $value['override_reason'],
                $unavailable ? (string) $value['unavailable_reason'] : null,
            ];
        }

        $this->log($context, 'dhis2.return.exported', 'dhis2_return', $returnId, ['format' => 'csv']);

        return [
            'filename' => sprintf(
                'dhis2-%s-%s.csv',
                $this->safeName((string) $report['dataset_code']),
                $this->safeName((string) $report['period']),
            ),
            'body' => Dhis2Csv::render($rows),
        ];
    }

    public function payload(HospitalContext $context, string $returnId): array
    {
        $context->assertCan(self::MODULE, AccessLevel::View);

        $branch = $context->branchFilterFor(self::MODULE);
        $report = $this->requireReturn($context, $returnId, $branch);
        $body   = $this->payloadOf($report, $this->returns->valuesOf($returnId, $branch));

        $this->log($context, 'dhis2.return.exported', 'dhis2_return', $returnId, ['format' => 'dataValueSets']);

        return $body;
    }

    // ── Recording an answer ──────────────────────────────────────────────────

    /**
     * Writes what the instance said. An accepted or rejected answer moves the
     * return on; an unknown one is recorded as text and leaves it "sent".
     */
    private function recordAnswer(HospitalContext $context, string $returnId, Dhis2Answer $answer): void
    {
        $this->work->write($context, 'Recording the answer', function (WriteStamp $stamp) use ($returnId, $answer): void {
            $body = $answer->body === '' ? $answer->summary : $answer->body;

            $columns = match ($answer->outcome) {
                Dhis2Outcome::Accepted => [
                    'status' => Dhis2ReturnStatus::Accepted->value, 'response_text' => $body,
                    'rejection_reason' => null, 'responded_at' => $stamp->at, 'responded_by' => $stamp->userId,
                ],
                Dhis2Outcome::Rejected => [
                    'status' => Dhis2ReturnStatus::Rejected->value, 'response_text' => $body,
                    'rejection_reason' => mb_substr($answer->summary, 0, Dhis2Answer::SUMMARY_LIMIT),
                    'responded_at' => $stamp->at, 'responded_by' => $stamp->userId,
                ],
                Dhis2Outcome::Unknown => [
                    'response_text' => $body,
                ],
            };

            $this->returns->updateReturn($returnId, $columns, $stamp);
        });

        $this->log($context, 'dhis2.return.answered', 'dhis2_return', $returnId, [
            'outcome' => $answer->outcome->value, 'http_status' => $answer->httpStatus,
        ]);
    }

    // ── Validation ───────────────────────────────────────────────────────────

    /**
     * The columns a data set takes. A create takes all of them; an update takes
     * only those present, so a rename does not have to restate the uids.
     *
     * @param  array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function datasetColumns(array $input, bool $complete): array
    {
        $columns = [];

        if ($complete || \array_key_exists('code', $input)) {
            $code = Input::string($input, 'code', 32);

            if (preg_match('/^[A-Za-z0-9_-]+$/', $code) !== 1) {
                throw Input::refuse('code', 'Use letters, digits, dash and underscore only. The code names the downloaded file.');
            }

            $columns['code'] = $code;
        }

        if ($complete || \array_key_exists('name', $input)) {
            $columns['name'] = Input::string($input, 'name', 160);
        }

        if ($complete || \array_key_exists('period_type', $input)) {
            $columns['period_type'] = $this->periodTypeOf($input);
        }

        if ($complete || \array_key_exists('dhis2_dataset_uid', $input)) {
            $columns['dhis2_dataset_uid'] = $this->uidOf($input, 'dhis2_dataset_uid');
        }

        if ($complete || \array_key_exists('org_unit_uid', $input)) {
            $columns['org_unit_uid'] = $this->uidOf($input, 'org_unit_uid');
        }

        return $columns;
    }

    /**
     * The columns a data element takes, validated whole against its source.
     *
     * @param  array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function elementColumns(array $input): array
    {
        $source = $this->sourceOf($input);

        try {
            $filters = $source->normaliseFilters($this->filtersOf($input));
        } catch (\DomainException $e) {
            throw Input::refuse('source_filters', $e->getMessage());
        }

        $optionCombo = trim((string) ($input['category_option_combo_uid'] ?? ''));

        return [
            'dhis2_element_uid'         => $this->uidOf($input, 'dhis2_element_uid'),
            'category_option_combo_uid' => $optionCombo === '' ? null : $this->uidOf($input, 'category_option_combo_uid'),
            'label'                     => Input::string($input, 'label', 160),
            'source_key'                => $source->value,
            'source_filters'            => $filters === [] ? null : json_encode($filters, JSON_UNESCAPED_SLASHES),
        ];
    }

    /** @param array<string, mixed> $input */
    private function sourceOf(array $input): Dhis2Source
    {
        try {
            return Dhis2Source::parse(Input::string($input, 'source_key', 48));
        } catch (\DomainException $e) {
            throw Input::refuse('source_key', $e->getMessage());
        }
    }

    /**
     * Filters arrive as an object, or as the JSON text of one from a form.
     *
     * @param  array<string, mixed> $input
     * @return array<mixed>
     */
    private function filtersOf(array $input): array
    {
        $raw = $input['source_filters'] ?? null;

        if ($raw === null || (\is_string($raw) && trim($raw) === '')) {
            return [];
        }

        if (\is_string($raw)) {
            $decoded = json_decode($raw, true);

            if (!\is_array($decoded)) {
                throw Input::refuse('source_filters', 'Write the filters as name and value pairs, for example {"mode":"caesarean"}.');
            }

            return $decoded;
        }

        if (!\is_array($raw)) {
            throw Input::refuse('source_filters', 'Write the filters as name and value pairs, for example {"mode":"caesarean"}.');
        }

        return $raw;
    }

    /** @return array<mixed> */
    private function decodeFilters(mixed $stored): array
    {
        if (!\is_string($stored) || $stored === '') {
            return [];
        }

        $decoded = json_decode($stored, true);

        return \is_array($decoded) ? $decoded : [];
    }

    /** @param array<string, mixed> $input */
    private function uidOf(array $input, string $field): string
    {
        $raw = trim((string) ($input[$field] ?? ''));

        if ($raw === '') {
            throw Input::refuse($field, 'This is required.');
        }

        try {
            return Dhis2Uid::parse($raw);
        } catch (\DomainException $e) {
            throw Input::refuse($field, $e->getMessage());
        }
    }

    /** @param array<string, mixed> $input */
    private function periodTypeOf(array $input): string
    {
        try {
            return Dhis2PeriodType::parse((string) ($input['period_type'] ?? ''))->value;
        } catch (\DomainException $e) {
            throw Input::refuse('period_type', $e->getMessage());
        }
    }

    /** @param array<string, mixed> $filters */
    private function optionalPeriodType(array $filters): ?string
    {
        return trim((string) ($filters['period_type'] ?? '')) === ''
            ? null
            : Input::oneOf($filters, 'period_type', self::PERIOD_TYPES);
    }

    /** @param array<string, mixed> $filters */
    private function optionalStatus(array $filters): ?string
    {
        $allowed = array_map(static fn(Dhis2ReturnStatus $s): string => $s->value, Dhis2ReturnStatus::cases());

        return trim((string) ($filters['status'] ?? '')) === ''
            ? null
            : Input::oneOf($filters, 'status', $allowed);
    }

    /** @param array<string, mixed> $input */
    private function baseUrlOf(array $input): string
    {
        $url = rtrim(Input::string($input, 'base_url', 255), '/');

        if (preg_match('#^https://[^\s/]+(/\S*)?$#i', $url) !== 1) {
            throw Input::refuse('base_url', 'Write the address as https://, for example https://dhis2.example.org. DHIS2 is reached over HTTPS only.');
        }

        return $url;
    }

    /** @param array<string, mixed> $input */
    private function authModeOf(array $input): Dhis2AuthMode
    {
        try {
            return Dhis2AuthMode::parse((string) ($input['auth_mode'] ?? ''));
        } catch (\DomainException $e) {
            throw Input::refuse('auth_mode', $e->getMessage());
        }
    }

    /** @param array<string, mixed> $set */
    private function assertSetOn(array $set): void
    {
        if ((int) $set['is_active'] !== 1) {
            throw Input::refuse('id', 'This data set is switched off. Switch it on before changing its data elements or generating a return from it.');
        }
    }

    private function assertCodeFree(string $code, ?string $branch, ?string $exceptId): void
    {
        $found = $this->sets->findDatasetByCode($code, $branch);

        if ($found !== null && (string) $found['id'] !== $exceptId) {
            throw Input::refuse('code', sprintf('A data set with the code %s already exists.', $code));
        }
    }

    /** @param array<string, mixed> $columns */
    private function assertCellFree(string $datasetId, array $columns, ?string $branch, ?string $exceptId): void
    {
        $found = $this->sets->elementByCell(
            $datasetId,
            (string) $columns['dhis2_element_uid'],
            $columns['category_option_combo_uid'],
            $branch,
            $exceptId,
        );

        if ($found !== null) {
            throw Input::refuse('dhis2_element_uid', sprintf(
                'This DHIS2 data element is already mapped in this data set, as "%s".',
                (string) $found['label'],
            ));
        }
    }

    /**
     * The period the request names, validated for the data set's period type.
     *
     * @param array<string, mixed> $set
     * @param array<string, mixed> $input
     */
    private function periodOf(array $set, array $input): Dhis2Period
    {
        try {
            return Dhis2Period::parse(
                Dhis2PeriodType::from((string) $set['period_type']),
                (string) ($input['period'] ?? ''),
            );
        } catch (\DomainException $e) {
            $type = Dhis2PeriodType::from((string) $set['period_type']);

            throw Input::refuse('period', sprintf('%s Example for this data set: %s.', $e->getMessage(), $type->periodExample()));
        }
    }

    /** Refuses a second live return for the same data set and period. */
    private function assertNoLiveReturn(string $datasetId, Dhis2Period $period, ?string $branch): void
    {
        $live = $this->returns->liveFor($datasetId, $period->code, $branch);

        if ($live !== null) {
            throw Input::refuse('period', sprintf(
                'A return for %s is already on record, and it is %s. Open it, or void it if it was never sent.',
                $period->code,
                strtolower($this->statusOf($live)->label()),
            ));
        }
    }

    /**
     * Moves a return to a new status, or refuses with the rule that forbids it.
     *
     * @param array<string, mixed> $report
     */
    private function transition(array $report, Dhis2ReturnStatus $to): void
    {
        try {
            $this->statusOf($report)->assertCanBecome($to);
        } catch (\DomainException $e) {
            throw Input::refuse('id', $e->getMessage());
        }
    }

    // ── Reads and shapes ─────────────────────────────────────────────────────

    /** @return array<string, mixed> */
    private function requireDataset(HospitalContext $context, string $id, ?string $branch): array
    {
        $row = $this->sets->findDataset($id, $branch);

        if ($row === null) {
            throw Input::refuse('id', 'That data set was not found.');
        }

        return $row;
    }

    /** @return array<string, mixed> */
    private function requireElement(HospitalContext $context, string $id, ?string $branch): array
    {
        $row = $this->sets->findElement($id, $branch);

        if ($row === null) {
            throw Input::refuse('id', 'That data element was not found.');
        }

        return $row;
    }

    /** @return array<string, mixed> */
    private function requireReturn(HospitalContext $context, string $id, ?string $branch): array
    {
        $row = $this->returns->find($id, $branch);

        if ($row === null) {
            throw Input::refuse('id', 'That return was not found.');
        }

        return $row;
    }

    /** @param array<string, mixed> $report */
    private function statusOf(array $report): Dhis2ReturnStatus
    {
        return Dhis2ReturnStatus::from((string) $report['status']);
    }

    /** @return array<string, mixed> */
    private function datasetView(HospitalContext $context, string $id, ?string $branch): array
    {
        $set = $this->requireDataset($context, $id, $branch);

        return [
            'dataset'  => $set,
            'elements' => array_map(
                $this->presentElement(...),
                $this->sets->elementsOf($id, $branch, activeOnly: false),
            ),
        ];
    }

    /**
     * The return, its figures, the gaps in it, and what may be done next.
     *
     * @return array<string, mixed>
     */
    private function returnView(HospitalContext $context, string $id, ?string $branch): array
    {
        $report = $this->requireReturn($context, $id, $branch);
        $values = $this->presentValues($this->returns->valuesOf($id, $branch));
        $status = $this->statusOf($report);
        $gaps   = Dhis2ReturnRules::gaps($this->gapRows($values));

        return [
            'return'  => $this->presentReturn($report),
            'values'  => $values,
            'gaps'    => $gaps,
            'actions' => [
                'editable'         => $status->isEditable(),
                'refresh'          => $status->isEditable(),
                'mark_ready'       => $status === Dhis2ReturnStatus::Draft && $values !== [] && $gaps === [],
                'submit'           => $status === Dhis2ReturnStatus::Ready,
                'record_response'  => $status === Dhis2ReturnStatus::Submitted,
                'reopen'           => $status === Dhis2ReturnStatus::Rejected,
                'void'             => $status->isVoidable(),
            ],
        ];
    }

    /**
     * @param  array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function presentReturn(array $row): array
    {
        $row['status_label'] = $this->statusOf($row)->label();

        return $row;
    }

    /**
     * @param  list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function presentValues(array $rows): array
    {
        return array_map(static function (array $row): array {
            $source = Dhis2Source::tryFrom((string) $row['source_key']);

            return $row + [
                'source_label' => $source?->label() ?? (string) $row['source_key'],
                'effective'    => Dhis2ReturnRules::effective($row['computed_value'], $row['override_value']),
            ];
        }, $rows);
    }

    /**
     * @param  array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function presentElement(array $row): array
    {
        $source = Dhis2Source::tryFrom((string) $row['source_key']);

        $row['filters']      = $this->decodeFilters($row['source_filters']);
        $row['source_label'] = $source?->label() ?? (string) $row['source_key'];
        unset($row['source_filters']);

        return $row;
    }

    /**
     * What a connection row may show. The credential never leaves this method.
     *
     * @param  array<string, mixed>|null $row
     * @return array<string, mixed>
     */
    private function presentConnection(?array $row): array
    {
        if ($row === null) {
            return ['configured' => false];
        }

        return [
            'configured'  => true,
            'id'          => (string) $row['id'],
            'base_url'    => (string) $row['base_url'],
            'auth_mode'   => (string) $row['auth_mode'],
            'username'    => $row['username'] === null ? null : (string) $row['username'],
            'secret_hint' => (string) $row['secret_hint'],
            'is_active'   => (bool) $row['is_active'],
            'updated_at'  => (string) $row['updated_at'],
        ];
    }

    /**
     * @param  list<array<string, mixed>> $values
     * @return list<array{label: string, computed_value: ?int, override_value: ?int}>
     */
    private function gapRows(array $values): array
    {
        return array_map(static fn(array $v): array => [
            'label'          => (string) $v['element_label'],
            'computed_value' => $v['computed_value'] === null ? null : (int) $v['computed_value'],
            'override_value' => $v['override_value'] === null ? null : (int) $v['override_value'],
        ], $values);
    }

    /**
     * The elements as the figures module reads them.
     *
     * @param  list<array<string, mixed>> $elements
     * @return list<array{id: string, source: Dhis2Source, filters: array<string, string>}>
     */
    private function countable(array $elements): array
    {
        return array_map(function (array $element): array {
            $source = Dhis2Source::from((string) $element['source_key']);

            return [
                'id'      => (string) $element['id'],
                'source'  => $source,
                'filters' => $source->normaliseFilters($this->decodeFilters($element['source_filters'])),
            ];
        }, $elements);
    }

    /**
     * The columns one figure takes on a return.
     *
     * @param  array<string, mixed>                $element  a data element row
     * @param  array{value: ?int, reason: ?string} $figure
     * @return array<string, mixed>
     */
    private function valueColumns(array $element, array $figure): array
    {
        return [
            'element_id'                => (string) $element['id'],
            'element_label'             => (string) $element['label'],
            'dhis2_element_uid'         => (string) $element['dhis2_element_uid'],
            'category_option_combo_uid' => $element['category_option_combo_uid'] ?? null,
            'source_key'                => (string) $element['source_key'],
            'computed_value'            => $figure['value'],
            'unavailable_reason'        => $figure['reason'],
            'override_value'            => null,
            'override_reason'           => null,
            'overridden_at'             => null,
            'overridden_by'             => null,
        ];
    }

    /**
     * The DHIS2 body for a return, built from the figures stored on it.
     *
     * @param  array<string, mixed>        $report
     * @param  list<array<string, mixed>>  $values
     * @return array<string, mixed>
     */
    private function payloadOf(array $report, array $values): array
    {
        return Dhis2Payload::dataValueSets(
            (string) $report['dhis2_dataset_uid'],
            (string) $report['org_unit_uid'],
            (string) $report['period'],
            array_map(static fn(array $v): array => [
                'element_uid'                => (string) $v['dhis2_element_uid'],
                'category_option_combo_uid'  => $v['category_option_combo_uid'] === null ? null : (string) $v['category_option_combo_uid'],
                'value'                      => Dhis2ReturnRules::effective(
                    $v['computed_value'] === null ? null : (int) $v['computed_value'],
                    $v['override_value'] === null ? null : (int) $v['override_value'],
                ),
            ], $values),
        );
    }

    private function safeName(string $raw): string
    {
        return preg_replace('/[^A-Za-z0-9_-]+/', '-', $raw) ?? 'return';
    }

    /** @param array<string, mixed> $details */
    private function log(HospitalContext $context, string $action, string $entity, ?string $id, array $details): void
    {
        $this->audit->record(
            $context->branchId, $context->userId, $context->username, $action,
            $entity, $id, $details, $context->ip, $this->work->stampedNow(),
        );
    }
}
