<?php

declare(strict_types=1);

namespace Plugins\Hospital\Application\Services;

use Plugins\Hospital\Domain\ValueObjects\BillItemType;
use Plugins\Hospital\Domain\ValueObjects\Money;
use Plugins\Hospital\Domain\ValueObjects\Uuid;

/**
 * One line about to be put on a bill.
 *
 * 6.2 calls `bill_item` a "Snapshot of price at sale time", and this is the
 * snapshot being taken. The description and the unit price are COPIED from the
 * catalogue here and never read back from it, so raising a price tomorrow
 * cannot change what a receipt printed today says.
 *
 * `unitCost` rides along on a medicine line for the same reason in reverse:
 * 8.2's profit summary wants "medicine margin (sell minus buy price)", and the
 * buy price it must use is the one that applied on the day — not whatever the
 * supplier charges by the time the report is run.
 *
 * `sourceId` is what makes charging idempotent. It is the id of the thing that
 * caused the charge — the lab order, the procedure order, the prescription
 * item — so a double-clicked "order test" button charges once.
 */
final readonly class ChargeLine
{
    private function __construct(
        public string $id,
        public BillItemType $type,
        public ?string $itemId,
        public ?string $sourceId,
        public string $description,
        public int $quantity,
        public Money $unitPrice,
        public Money $unitCost,
    ) {
    }

    public static function of(
        BillItemType $type,
        ?string $itemId,
        string $description,
        int $quantity,
        Money $unitPrice,
        ?string $sourceId = null,
        ?Money $unitCost = null,
    ): self {
        if ($quantity < 1) {
            throw new \DomainException('A charge needs a quantity of at least one.');
        }

        return new self(
            id:          Uuid::v4()->value,
            type:        $type,
            itemId:      $itemId,
            sourceId:    $sourceId,
            description: mb_substr(trim($description), 0, 255),
            quantity:    $quantity,
            unitPrice:   $unitPrice,
            unitCost:    $unitCost ?? Money::zero(),
        );
    }

    public function total(): Money
    {
        return $this->unitPrice->times($this->quantity);
    }

    /** @return array<string, mixed> */
    public function toRow(string $billId): array
    {
        return [
            'id'          => $this->id,
            'bill_id'     => $billId,
            'item_type'   => $this->type->value,
            'item_id'     => $this->itemId,
            'source_id'   => $this->sourceId,
            'description' => $this->description,
            'quantity'    => $this->quantity,
            'unit_price'  => $this->unitPrice->amount,
            'line_total'  => $this->total()->amount,
            'unit_cost'   => $this->unitCost->amount,
        ];
    }

}
