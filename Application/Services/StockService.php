<?php

declare(strict_types=1);

namespace Plugins\Hospital\Application\Services;

use Plugins\Hospital\API\Contracts\StockServiceContract;
use Plugins\Hospital\Application\Context\HospitalContext;
use Plugins\Hospital\Application\Context\WriteStamp;
use Plugins\Hospital\Application\Support\HospitalSettings;
use Plugins\Hospital\Application\Support\Input;
use Plugins\Hospital\Application\Support\UnitOfWork;
use Plugins\Hospital\Domain\Services\StockLedger;
use Plugins\Hospital\Domain\ValueObjects\AccessLevel;
use Plugins\Hospital\Domain\ValueObjects\CatalogKind;
use Plugins\Hospital\Domain\ValueObjects\Role;
use Plugins\Hospital\Domain\ValueObjects\StockMovementType;
use Plugins\Hospital\Domain\ValueObjects\Uuid;
use Plugins\Hospital\Application\Support\AuditTrail;
use Plugins\Hospital\Infrastructure\Persistence\CatalogRepository;
use Plugins\Hospital\Infrastructure\Persistence\SettingsRepository;
use Plugins\Hospital\Infrastructure\Persistence\StockRepository;

/**
 * SRS 5.7 — stock, as a log of what happened rather than a number somebody
 * edits.
 *
 * {@see take()} and {@see restore()} take the caller's {@see WriteStamp}
 * because stock must move in the SAME transaction as the sale that moved it.
 * A sale whose stock movement failed is a shelf the system believes is fuller
 * than it is; a movement whose sale failed is medicine that vanished. Both are
 * silent, and both are discovered at a stock-take weeks later.
 */
final readonly class StockService implements StockServiceContract
{
    public function __construct(
        private StockRepository $stock,
        private CatalogRepository $catalog,
        private SettingsRepository $settingsRepository,
        private AuditTrail $audit,
        private UnitOfWork $work,
    ) {
    }

    public function report(HospitalContext $context, array $filters): array
    {
        $context->assertCan('stock', AccessLevel::View);

        $from = Input::date($filters, 'from', required: false);
        $to   = Input::date($filters, 'to', required: false);

        return $this->stock->stockReport(
            $context->branchFilterFor('stock'),
            $from === null ? null : $from . ' 00:00:00',
            // Half-open on the far end: `<= '2026-11-18'` on a datetime column
            // matches nothing after midnight and silently drops the last day.
            $to === null ? null : (new \DateTimeImmutable($to))->modify('+1 day')->format('Y-m-d 00:00:00'),
            Input::bool($filters, 'low_only'),
        );
    }

    public function lowStock(HospitalContext $context): array
    {
        $context->assertCan('stock', AccessLevel::View);

        return $this->stock->stockReport($context->branchFilterFor('stock'), null, null, lowOnly: true);
    }

    public function receive(HospitalContext $context, array $input): array
    {
        $context->assertCan('stock', AccessLevel::All);

        $medicineId = Input::uuid($input, 'medicine_id');
        $medicine   = $this->requireMedicine($context, $medicineId);
        $quantity   = (int) Input::int($input, 'quantity', min: 1, max: 10_000_000);
        $unitCost   = Input::money($input, 'unit_cost', required: false) ?? (int) $medicine['buy_price'];

        $type = StockMovementType::parse(
            Input::oneOf($input, 'movement_type', ['opening', 'receive'], default: 'receive'),
        );

        $movementId = $this->work->write($context, 'Receiving stock', function (WriteStamp $stamp) use ($context, $medicineId, $quantity, $unitCost, $type, $input): string {
            $id = Uuid::v4()->value;

            $this->stock->insert([
                'id'            => $id,
                'medicine_id'   => $medicineId,
                'movement_type' => $type->value,
                'quantity'      => $quantity,
                'unit_cost'     => $unitCost,
                'supplier'      => Input::optionalString($input, 'supplier', 160),
                'reason'        => Input::optionalString($input, 'reason', 255),
                'ref_id'        => null,
                'ref_type'      => null,
                'moved_at'      => Input::date($input, 'received_on', required: false) !== null
                    ? Input::date($input, 'received_on') . ' 00:00:00'
                    : $stamp->at,
                'moved_by'      => $context->userId,
            ], $stamp);

            // FR-7.1 records the buying price of the delivery. The catalogue's
            // buy_price follows it, so the profit report's margin uses what the
            // hospital most recently paid rather than a figure typed once at
            // go-live and never touched again.
            if ($unitCost > 0) {
                $this->catalog->update(CatalogKind::Medicine, $medicineId, ['buy_price' => $unitCost], $stamp);
            }

            return $id;
        });

        $this->audit->record(
            $context->branchId, $context->userId, $context->username, 'stock.received',
            'medicine', $medicineId,
            ['quantity' => $quantity, 'unit_cost' => $unitCost, 'movement_id' => $movementId],
            $context->ip, $this->work->stampedNow(),
        );

        return $this->medicineState($context, $medicineId);
    }

    public function adjust(HospitalContext $context, array $input): array
    {
        $context->assertCan('stock', AccessLevel::All);

        $medicineId = Input::uuid($input, 'medicine_id');
        $medicine   = $this->requireMedicine($context, $medicineId);

        // SIGNED. FR-7.5 covers damage and loss (negative) and a correction
        // upwards after a stock-take (positive), and forcing one direction
        // would mean a count that nets to zero becomes two rows to get right.
        $quantity = (int) Input::int($input, 'quantity', min: -10_000_000, max: 10_000_000);

        if ($quantity === 0) {
            throw Input::refuse('quantity', 'An adjustment of zero changes nothing.');
        }

        // FR-7.5: "with a mandatory reason, logged to the audit trail."
        $reason = Input::reason($input);

        $onHand = $this->stock->onHand($medicineId, $context->branchFilterFor('stock'));

        $settings = HospitalSettings::load($this->settingsRepository, $context->branchId);

        if (!$settings->allowNegativeStock() && $onHand + $quantity < 0) {
            throw Input::refuse('quantity', sprintf(
                    'That would take %s below zero (%d in stock).',
                    (string) $medicine['name'],
                    $onHand,
                ));
        }

        $this->work->write($context, 'Adjusting stock', function (WriteStamp $stamp) use ($context, $medicineId, $quantity, $reason): void {
            $this->stock->insert([
                'id'            => Uuid::v4()->value,
                'medicine_id'   => $medicineId,
                'movement_type' => StockMovementType::Adjust->value,
                'quantity'      => $quantity,
                'unit_cost'     => 0,
                'supplier'      => null,
                'reason'        => $reason,
                'ref_id'        => null,
                'ref_type'      => null,
                'moved_at'      => $stamp->at,
                'moved_by'      => $context->userId,
            ], $stamp);
        });

        $this->audit->record(
            $context->branchId, $context->userId, $context->username, 'stock.adjusted',
            'medicine', $medicineId,
            ['quantity' => $quantity, 'reason' => $reason, 'was' => $onHand, 'now' => $onHand + $quantity],
            $context->ip, $this->work->stampedNow(),
        );

        return $this->medicineState($context, $medicineId);
    }

    public function take(HospitalContext $context, WriteStamp $stamp, array $lines, string $refId, string $refType): void
    {
        if ($lines === []) {
            return;
        }

        $branch      = $context->branchFilterFor('stock');
        $medicineIds = array_map(static fn(array $l): string => (string) $l['medicine_id'], $lines);
        $medicines   = $this->catalog->findMany(CatalogKind::Medicine, $medicineIds, $branch);
        $onHand      = $this->stock->onHandFor($medicineIds, $branch);
        $settings    = HospitalSettings::load($this->settingsRepository, $context->branchId);

        // Wanted quantities are totalled FIRST, so a cart listing the same
        // medicine on two lines is checked against the sum rather than passing
        // twice against the same stock.
        $wanted = [];

        foreach ($lines as $line) {
            $id           = (string) $line['medicine_id'];
            $wanted[$id]  = ($wanted[$id] ?? 0) + (int) $line['quantity'];
        }

        foreach ($wanted as $medicineId => $quantity) {
            $refusal = StockLedger::refuseSale(
                (string) ($medicines[$medicineId]['name'] ?? 'That medicine'),
                $quantity,
                $onHand[$medicineId] ?? 0,
                $settings->allowNegativeStock(),
            );

            if ($refusal !== null) {
                // A DomainException, not a validation error: it carries the
                // numbers the attendant needs and reaches them as written.
                throw new \DomainException($refusal);
            }
        }

        foreach ($lines as $line) {
            $medicineId = (string) $line['medicine_id'];

            $this->stock->insert([
                'id'            => Uuid::v4()->value,
                'medicine_id'   => $medicineId,
                'movement_type' => StockMovementType::Sale->value,
                'quantity'      => abs((int) $line['quantity']),
                'unit_cost'     => (int) ($line['unit_cost'] ?? $medicines[$medicineId]['buy_price'] ?? 0),
                'supplier'      => null,
                'reason'        => null,
                'ref_id'        => $refId,
                'ref_type'      => $refType,
                'moved_at'      => $stamp->at,
                'moved_by'      => $context->userId,
            ], $stamp);
        }

        // 5.12: "Admin and Owner: low stock". Raised once per dispensing rather
        // than per line, and only for what actually crossed the threshold on
        // this sale.
        $this->warnOnLowStock($context, $stamp, array_keys($wanted), $medicines);
    }

    public function restore(HospitalContext $context, WriteStamp $stamp, array $lines, string $refId, string $refType, string $reason): void
    {
        foreach ($lines as $line) {
            $this->stock->insert([
                'id'            => Uuid::v4()->value,
                'medicine_id'   => (string) $line['medicine_id'],
                'movement_type' => StockMovementType::Void->value,
                'quantity'      => abs((int) $line['quantity']),
                'unit_cost'     => (int) ($line['unit_cost'] ?? 0),
                'supplier'      => null,
                'reason'        => $reason,
                'ref_id'        => $refId,
                'ref_type'      => $refType,
                'moved_at'      => $stamp->at,
                'moved_by'      => $context->userId,
            ], $stamp);
        }
    }

    public function movements(HospitalContext $context, string $medicineId, array $filters): array
    {
        $context->assertCan('stock', AccessLevel::View);

        $this->requireMedicine($context, $medicineId);
        $paging = Input::paging($filters, default: 50);

        return [
            'data'   => $this->stock->movementsFor(
                $medicineId,
                $context->branchFilterFor('stock'),
                $paging['perPage'],
                $paging['offset'],
            ),
            'onHand' => $this->stock->onHand($medicineId, $context->branchFilterFor('stock')),
        ];
    }

    /**
     * @param list<string>                        $medicineIds
     * @param array<string, array<string, mixed>> $medicines
     */
    private function warnOnLowStock(HospitalContext $context, WriteStamp $stamp, array $medicineIds, array $medicines): void
    {
        $after = $this->stock->onHandFor($medicineIds, $context->branchFilterFor('stock'));

        foreach ($medicineIds as $medicineId) {
            $medicine = $medicines[$medicineId] ?? null;

            if ($medicine === null) {
                continue;
            }

            $level = (int) ($medicine['reorder_level'] ?? 0);

            if (!StockLedger::isLow($after[$medicineId] ?? 0, $level)) {
                continue;
            }

            $this->audit->notify([
                'id'               => Uuid::v4()->value,
                'audience_role'    => Role::Pharmacy->value,
                'audience_user_id' => null,
                'kind'             => 'stock.low',
                'title'            => sprintf('Low stock: %s', (string) $medicine['name']),
                'body'             => sprintf(
                    '%d left, reorder level %d.',
                    $after[$medicineId] ?? 0,
                    $level,
                ),
                'entity'           => 'medicine',
                'entity_id'        => $medicineId,
                'read_at'          => null,
                'read_by'          => null,
            ], $stamp);
        }
    }

    /** @return array<string, mixed> */
    private function medicineState(HospitalContext $context, string $medicineId): array
    {
        $branch = $context->branchFilterFor('stock');

        return [
            'medicine' => $this->catalog->find(CatalogKind::Medicine, $medicineId, $branch),
            'onHand'   => $this->stock->onHand($medicineId, $branch),
        ];
    }

    /** @return array<string, mixed> */
    private function requireMedicine(HospitalContext $context, string $medicineId): array
    {
        $medicine = $this->catalog->find(CatalogKind::Medicine, $medicineId, $context->branchFilterFor('stock'));

        if ($medicine === null) {
            throw Input::refuse('medicine_id', 'That medicine is not in the catalogue.');
        }

        return $medicine;
    }
}
