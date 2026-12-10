<?php

declare(strict_types=1);

namespace Plugins\Hospital\Application\Context;

/**
 * The six SRS 6.1 columns, carried as one value so no write can forget one.
 *
 * "Every table has: branch_id, created_at, created_by, updated_at, updated_by,
 * is_voided and a sync version field."
 *
 * A stamp is minted ONCE per transaction, with the revision taken under the
 * sync lock, and every row written in that transaction carries the same one.
 * That is deliberate and load-bearing: a visit, its first status-log entry and
 * its bill all belong to one act and must cross to the cloud together. Split
 * across two revisions, a pull page could cut between them and leave the cloud
 * holding a bill whose visit has not arrived.
 */
final readonly class WriteStamp
{
    private function __construct(
        public ?string $branchId,
        public ?string $userId,
        public string $deviceId,
        /** 'Y-m-d H:i:s', from the BRANCH SERVER's clock — see the class note. */
        public string $at,
        public int $rev,
    ) {
    }

    /**
     * @param int $rev the revision reserved for this transaction, inside it
     */
    public static function of(
        ?string $branchId,
        ?string $userId,
        string $deviceId,
        \DateTimeImmutable $at,
        int $rev,
    ): self {
        return new self($branchId, $userId, $deviceId, $at->format('Y-m-d H:i:s'), $rev);
    }

    /**
     * A stamp for a row that is being written on behalf of another machine —
     * a sync push, where `created_by` is the original author and the revision
     * is this branch's own.
     */
    public function asDevice(string $deviceId): self
    {
        return new self($this->branchId, $this->userId, $deviceId, $this->at, $this->rev);
    }

    public function withRev(int $rev): self
    {
        return new self($this->branchId, $this->userId, $this->deviceId, $this->at, $rev);
    }

    /** @return array<string, mixed> */
    public function insertColumns(): array
    {
        return [
            'branch_id'  => $this->branchId,
            'rev'        => $this->rev,
            'device_id'  => $this->deviceId,
            'is_voided'  => 0,
            'created_at' => $this->at,
            'created_by' => $this->userId,
            'updated_at' => $this->at,
            'updated_by' => $this->userId,
        ];
    }

    /**
     * @return array<string, mixed>
     *
     * `created_at` and `created_by` are absent ON PURPOSE: an update that
     * rewrote them would erase who registered a patient the first time a
     * receptionist corrected a spelling.
     */
    public function updateColumns(): array
    {
        return [
            'rev'        => $this->rev,
            'device_id'  => $this->deviceId,
            'updated_at' => $this->at,
            'updated_by' => $this->userId,
        ];
    }

    public function instant(): \DateTimeImmutable
    {
        return new \DateTimeImmutable($this->at);
    }

    public function date(): string
    {
        return substr($this->at, 0, 10);
    }
}
