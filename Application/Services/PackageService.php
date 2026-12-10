<?php

declare(strict_types=1);

namespace Plugins\Hospital\Application\Services;

use Plugins\Hospital\API\Contracts\BillingServiceContract;
use Plugins\Hospital\API\Contracts\PackageServiceContract;
use Plugins\Hospital\Application\Context\HospitalContext;
use Plugins\Hospital\Application\Context\WriteStamp;
use Plugins\Hospital\Application\Support\AuditTrail;
use Plugins\Hospital\Application\Support\Input;
use Plugins\Hospital\Application\Support\UnitOfWork;
use Plugins\Hospital\Domain\Services\PackageBalance;
use Plugins\Hospital\Domain\ValueObjects\AccessLevel;
use Plugins\Hospital\Domain\ValueObjects\BillItemType;
use Plugins\Hospital\Domain\ValueObjects\CatalogKind;
use Plugins\Hospital\Domain\ValueObjects\Money;
use Plugins\Hospital\Domain\ValueObjects\Uuid;
use Plugins\Hospital\Infrastructure\Persistence\CatalogRepository;
use Plugins\Hospital\Infrastructure\Persistence\PackageRepository;
use Plugins\Hospital\Infrastructure\Persistence\PatientRepository;

/**
 * Packages: paid once, consumed over months.
 *
 * SELLING ONE GOES ON THE VISIT'S BILL.
 * -------------------------------------
 * Not on a bill of its own. A patient buying an antenatal package at
 * registration has one visit, one bill and one balance to settle, and a
 * second bill for the package would be a second debt nobody reconciles — the
 * same reasoning the ward uses for bed charges.
 *
 * CONSUMING ONE CHARGES NOTHING.
 * ------------------------------
 * That is the whole point: the item was paid for in advance. The usage row is
 * the record, and the absence of a bill line is what the patient paid for.
 */
final readonly class PackageService implements PackageServiceContract
{
    /** The four kinds a package may contain — the BillItemType list. */
    private const array KINDS = ['service', 'lab_test', 'procedure', 'medicine'];

    public function __construct(
        private PackageRepository $packages,
        private PatientRepository $patients,
        private CatalogRepository $catalog,
        private BillingServiceContract $billing,
        private AuditTrail $audit,
        private UnitOfWork $work,
    ) {
    }

    // ── The catalogue ────────────────────────────────────────────────────────

    public function packages(HospitalContext $context, array $filters): array
    {
        $context->assertCan('billing', AccessLevel::View);

        return $this->packages->packages(
            $context->branchFilterFor('billing'),
            Input::bool($filters, 'active_only'),
        );
    }

    public function showPackage(HospitalContext $context, string $packageId): array
    {
        $context->assertCan('billing', AccessLevel::View);

        return [
            'package' => $this->requirePackage($context, $packageId),
            'items'   => $this->packages->packageItems($packageId),
        ];
    }

    public function createPackage(HospitalContext $context, array $input): array
    {
        $context->assertCan('billing', AccessLevel::All);

        $items = $this->packageLines($context, Input::rows($input, 'items', min: 1, max: 100));
        $id    = Uuid::v4()->value;

        $columns = [
            'id'            => $id,
            'code'          => strtoupper(Input::string($input, 'code', 24)),
            'name'          => Input::string($input, 'name', 160),
            'description'   => Input::optionalString($input, 'description', 2000),
            'price'         => (int) Input::money($input, 'price'),
            'validity_days' => Input::int($input, 'validity_days', min: 0, max: 3650, required: false) ?? 0,
            'is_active'     => 1,
        ];

        $this->work->write($context, 'Creating a package', function (WriteStamp $stamp) use ($id, $columns, $items): void {
            $this->packages->insertPackage($columns, $stamp);

            foreach ($items as $item) {
                $this->packages->insertPackageItem(['id' => Uuid::v4()->value, 'package_id' => $id] + $item, $stamp);
            }
        });

        $this->log($context, 'package.created', 'package', $id, [
            'name' => $columns['name'], 'items' => \count($items),
        ]);

        return $this->showPackage($context, $id);
    }

    public function updatePackage(HospitalContext $context, string $packageId, array $input): array
    {
        $context->assertCan('billing', AccessLevel::All);
        $this->requirePackage($context, $packageId);

        $columns = [];

        foreach (['name' => 160, 'description' => 2000] as $column => $max) {
            if (\array_key_exists($column, $input)) {
                $columns[$column] = Input::optionalString($input, $column, $max);
            }
        }

        if (\array_key_exists('price', $input)) {
            $columns['price'] = (int) Input::money($input, 'price');
        }

        if (\array_key_exists('validity_days', $input)) {
            $columns['validity_days'] = Input::int($input, 'validity_days', min: 0, max: 3650, required: false) ?? 0;
        }

        if (\array_key_exists('is_active', $input)) {
            $columns['is_active'] = Input::bool($input, 'is_active', true) ? 1 : 0;
        }

        $items = \array_key_exists('items', $input)
            ? $this->packageLines($context, Input::rows($input, 'items', min: 1, max: 100))
            : null;

        if ($columns !== [] || $items !== null) {
            $this->work->write($context, 'Updating a package', function (WriteStamp $stamp) use (
                $packageId, $columns, $items
            ): void {
                if ($columns !== []) {
                    $this->packages->updatePackage($packageId, $columns, $stamp);
                }

                // Replaced wholesale, and the old lines VOIDED rather than
                // deleted (6.1). Packages already sold keep their own usage
                // rows, so changing what a package contains cannot alter what
                // somebody has already drawn on it.
                if ($items !== null) {
                    $this->packages->voidPackageItems($packageId, 'Package contents replaced', $stamp);

                    foreach ($items as $item) {
                        $this->packages->insertPackageItem(
                            ['id' => Uuid::v4()->value, 'package_id' => $packageId] + $item,
                            $stamp,
                        );
                    }
                }
            });

            $this->log($context, 'package.updated', 'package', $packageId, array_keys($columns));
        }

        return $this->showPackage($context, $packageId);
    }

    // ── What a patient holds ─────────────────────────────────────────────────

    public function patientPackages(HospitalContext $context, array $filters): array
    {
        $context->assertCan('billing', AccessLevel::View);

        $paging = Input::paging($filters);
        $page   = $this->packages->patientPackages($context->branchFilterFor('billing'), [
            'patient_id' => Input::optionalUuid($filters, 'patient_id'),
            'package_id' => Input::optionalUuid($filters, 'package_id'),
            'status'     => Input::optionalString($filters, 'status', 16),
        ], $paging['perPage'], $paging['offset']);

        return ['data' => $page['data'], 'page' => $paging['page'],
                'perPage' => $paging['perPage'], 'total' => $page['total']];
    }

    public function showPatientPackage(HospitalContext $context, string $patientPackageId): array
    {
        $context->assertCan('billing', AccessLevel::View);

        $held      = $this->requirePatientPackage($context, $patientPackageId);
        $items     = $this->packages->packageItems((string) $held['package_id']);
        $usage     = $this->packages->usageOf($patientPackageId);
        $remaining = PackageBalance::remaining($items, $usage);

        return [
            'patientPackage' => $held,
            'remaining'      => $remaining,
            'usage'          => $usage,
            'exhausted'      => PackageBalance::isExhausted($remaining),
            'refusal'        => PackageBalance::refuse($held, $remaining, $this->work->today()),
        ];
    }

    public function sell(HospitalContext $context, array $input): array
    {
        $context->assertCan('billing', AccessLevel::Create);

        $branch    = $context->branchFilterFor('billing');
        $patientId = Input::uuid($input, 'patient_id');

        if ($this->patients->find($patientId, $branch) === null) {
            throw Input::refuse('patient_id', 'That patient was not found.');
        }

        $packageId = Input::uuid($input, 'package_id');
        $package   = $this->requirePackage($context, $packageId);

        if (($package['is_active'] ?? true) !== true) {
            throw Input::refuse('package_id', 'That package is no longer on sale.');
        }

        $visitId = Input::optionalUuid($input, 'visit_id');
        $id      = Uuid::v4()->value;
        $price   = (int) $package['price'];
        $days    = (int) $package['validity_days'];

        $billId = $this->work->write($context, 'Selling a package', function (WriteStamp $stamp) use (
            $context, $id, $patientId, $packageId, $package, $visitId, $price, $days
        ): ?string {
            $billId = null;

            // On the VISIT's bill, so it is collected at the till like
            // anything else — see the class note.
            if ($visitId !== null && $price > 0) {
                $billId = $this->billing->charge($context, $stamp, $visitId, [
                    ChargeLine::of(
                        BillItemType::Service,
                        $packageId,
                        'Package — ' . (string) $package['name'],
                        1,
                        Money::of($price),
                        sourceId: $id,
                    ),
                ]);
            }

            $this->packages->insertPatientPackage([
                'id'           => $id,
                'patient_id'   => $patientId,
                'package_id'   => $packageId,
                'package_name' => (string) $package['name'],
                'bill_id'      => $billId,
                'price'        => $price,
                'purchased_at' => $stamp->at,
                'expires_on'   => $days > 0
                    ? $stamp->instant()->modify('+' . $days . ' days')->format('Y-m-d')
                    : null,
                'status'       => 'active',
                'exited_at'    => null,
                'exit_reason'  => null,
            ], $stamp);

            return $billId;
        });

        $this->log($context, 'package.sold', 'patient', $patientId, [
            'package'  => (string) $package['name'],
            'price'    => $price,
            'bill_id'  => $billId,
        ]);

        return $this->showPatientPackage($context, $id);
    }

    public function coverFor(HospitalContext $context, string $patientId): array
    {
        $context->assertCan('billing', AccessLevel::View);

        $held = $this->packages->activeFor($patientId, $context->branchFilterFor('billing'));

        if ($held === []) {
            return [];
        }

        $usage = $this->packages->usageForMany(array_map(
            static fn(array $h): string => (string) $h['id'],
            $held,
        ));

        $today = $this->work->today();
        $out   = [];

        foreach ($held as $package) {
            $items     = $this->packages->packageItems((string) $package['package_id']);
            $remaining = PackageBalance::remaining($items, $usage[(string) $package['id']] ?? []);
            $refusal   = PackageBalance::refuse($package, $remaining, $today);

            $out[] = $package + [
                'remaining' => $remaining,
                'usable'    => $refusal === null,
                'refusal'   => $refusal,
            ];
        }

        return $out;
    }

    public function consume(HospitalContext $context, string $patientPackageId, array $input): array
    {
        $context->assertCan('billing', AccessLevel::Create);

        $held      = $this->requirePatientPackage($context, $patientPackageId);
        $items     = $this->packages->packageItems((string) $held['package_id']);
        $usage     = $this->packages->usageOf($patientPackageId);
        $remaining = PackageBalance::remaining($items, $usage);

        $refusal = PackageBalance::refuse($held, $remaining, $this->work->today());

        if ($refusal !== null) {
            throw new \DomainException($refusal);
        }

        $itemType = Input::oneOf($input, 'item_type', self::KINDS);
        $itemId   = Input::uuid($input, 'item_id');
        $quantity = (int) (Input::int($input, 'quantity', min: 1, max: 100, required: false) ?? 1);
        $covers   = PackageBalance::covers($remaining, $itemType, $itemId);

        if ($covers < $quantity) {
            // Three different sentences, because they are three different
            // conversations at the desk — see PackageBalance::includes().
            throw new \DomainException(match (true) {
                !PackageBalance::includes($remaining, $itemType, $itemId)
                    => 'That is not covered by this package.',
                $covers === 0
                    => 'This package has no more of that left.',
                default
                    => sprintf('This package covers only %d more of that.', $covers),
            });
        }

        $description = $this->describe($remaining, $itemType, $itemId);

        $this->work->write($context, 'Drawing on a package', function (WriteStamp $stamp) use (
            $context, $patientPackageId, $itemType, $itemId, $quantity, $description, $input
        ): void {
            // CHARGES NOTHING. The absence of a bill line is what the patient
            // paid for — see the class note.
            $this->packages->insertUsage([
                'id'                 => Uuid::v4()->value,
                'patient_package_id' => $patientPackageId,
                'visit_id'           => Input::optionalUuid($input, 'visit_id'),
                'item_type'          => $itemType,
                'item_id'            => $itemId,
                'description'        => $description,
                'quantity'           => $quantity,
                'used_at'            => $stamp->at,
                'used_by'            => $context->userId === '' ? null : $context->userId,
            ], $stamp);
        });

        $view = $this->showPatientPackage($context, $patientPackageId);

        // Marked exhausted the moment the last line goes, so the list of live
        // packages stays short. The BALANCE is still what decides usability —
        // the status is a convenience, not the authority.
        if ($view['exhausted'] && (string) $held['status'] === 'active') {
            $this->work->write($context, 'Closing an exhausted package', function (WriteStamp $stamp) use ($patientPackageId): void {
                $this->packages->updatePatientPackage($patientPackageId, ['status' => 'exhausted'], $stamp);
            });

            $view = $this->showPatientPackage($context, $patientPackageId);
        }

        $this->log($context, 'package.used', 'patient_package', $patientPackageId, [
            'item' => $description, 'quantity' => $quantity,
        ]);

        return $view;
    }

    public function exit(HospitalContext $context, string $patientPackageId, array $input): array
    {
        $context->assertCan('billing', AccessLevel::All);

        $held = $this->requirePatientPackage($context, $patientPackageId);

        if (\in_array((string) $held['status'], ['exited'], true)) {
            throw Input::refuse('patient_package_id', 'That package is already closed.');
        }

        $items     = $this->packages->packageItems((string) $held['package_id']);
        $usage     = $this->packages->usageOf($patientPackageId);
        $remaining = $this->priced($context, PackageBalance::remaining($items, $usage));
        $reason    = Input::reason($input);

        $suggested = PackageBalance::refundDue((int) $held['price'], $remaining);

        $this->work->write($context, 'Closing a package', function (WriteStamp $stamp) use (
            $patientPackageId, $reason
        ): void {
            $this->packages->updatePatientPackage($patientPackageId, [
                'status'      => 'exited',
                'exited_at'   => $stamp->at,
                'exit_reason' => $reason,
            ], $stamp);
        });

        $this->log($context, 'package.exited', 'patient_package', $patientPackageId, [
            'reason' => $reason, 'refund_due' => $suggested,
        ]);

        // The refund is REPORTED, not paid. Money leaving the till is the
        // cashier's act on a shift, and a package service that could move cash
        // would be a second path to the drawer that no reconciliation watches.
        return $this->showPatientPackage($context, $patientPackageId) + ['refundDue' => $suggested];
    }

    // ── Internals ────────────────────────────────────────────────────────────

    /**
     * @param  list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function packageLines(HospitalContext $context, array $rows): array
    {
        $branch = $context->branchFilterFor('billing');
        $lines  = [];

        foreach ($rows as $row) {
            $type   = Input::oneOf($row, 'item_type', self::KINDS);
            $itemId = Input::uuid($row, 'item_id');
            $kind   = $this->kindOf($type);
            $item   = $this->catalog->find($kind, $itemId, $branch);

            if ($item === null) {
                throw Input::refuse('item_id', 'One of those items is not in the catalogue.');
            }

            $lines[] = [
                'item_type'   => $type,
                'item_id'     => $itemId,
                'description' => (string) $item['name'],
                'quantity'    => (int) (Input::int($row, 'quantity', min: 1, max: 1000, required: false) ?? 1),
            ];
        }

        return $lines;
    }

    /**
     * Put a unit price on each remaining line, for the refund arithmetic.
     *
     * @param  list<array<string, mixed>> $remaining
     * @return list<array<string, mixed>>
     */
    private function priced(HospitalContext $context, array $remaining): array
    {
        $branch = $context->branchFilterFor('billing');

        foreach ($remaining as $i => $line) {
            $item = $this->catalog->find($this->kindOf((string) $line['itemType']), (string) $line['itemId'], $branch);

            $remaining[$i]['unitPrice'] = $item === null
                ? 0
                : (int) ($item['price'] ?? $item['sell_price'] ?? 0);
        }

        return $remaining;
    }

    private function kindOf(string $itemType): CatalogKind
    {
        return match ($itemType) {
            'lab_test'  => CatalogKind::LabTest,
            'procedure' => CatalogKind::Procedure,
            'medicine'  => CatalogKind::Medicine,
            default     => CatalogKind::Service,
        };
    }

    /** @param list<array<string, mixed>> $remaining */
    private function describe(array $remaining, string $itemType, string $itemId): string
    {
        foreach ($remaining as $line) {
            if ((string) $line['itemType'] === $itemType && (string) $line['itemId'] === $itemId) {
                return (string) $line['description'];
            }
        }

        return 'Package item';
    }

    /** @return array<string, mixed> */
    private function requirePackage(HospitalContext $context, string $packageId): array
    {
        $package = $this->packages->package($packageId, $context->branchFilterFor('billing'));

        if ($package === null) {
            throw Input::refuse('package_id', 'That package was not found.');
        }

        return $package;
    }

    /** @return array<string, mixed> */
    private function requirePatientPackage(HospitalContext $context, string $id): array
    {
        $held = $this->packages->patientPackage($id, $context->branchFilterFor('billing'));

        if ($held === null) {
            throw Input::refuse('patient_package_id', 'That package was not found.');
        }

        return $held;
    }

    /** @param array<string, mixed> $details */
    private function log(HospitalContext $context, string $action, string $entity, string $id, array $details): void
    {
        $this->audit->record(
            $context->branchId, $context->userId, $context->username, $action,
            $entity, $id, $details, $context->ip, $this->work->stampedNow(),
        );
    }
}
