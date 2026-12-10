<?php

declare(strict_types=1);

namespace Plugins\Hospital\Domain\ValueObjects;

/**
 * The four cells of the SRS 3.2 matrix: "A = full access, V = view only,
 * C = create/edit, blank = no access."
 *
 * The order below is the order of POWER, and `permits()` depends on it:
 * everything a C may do a V may not, and everything a C may do an A may.
 *
 * C and A differ in one thing only, and it is the thing that matters: an A may
 * DESTROY — void a sale, cancel a visit, adjust stock downwards. A nurse (C on
 * procedures) records what she did; she does not unrecord it.
 */
enum AccessLevel: string
{
    case None   = '';
    case View   = 'view';
    case Create = 'create';
    case All    = 'all';

    private function rank(): int
    {
        return match ($this) {
            self::None   => 0,
            self::View   => 1,
            self::Create => 2,
            self::All    => 3,
        };
    }

    /** Does holding this level satisfy a requirement for `$needed`? */
    public function permits(self $needed): bool
    {
        return $this->rank() >= $needed->rank() && $this !== self::None;
    }

    public static function parse(string $value): self
    {
        return match (strtolower(trim($value))) {
            'a', 'all', 'write', 'manage' => self::All,
            'c', 'create', 'edit'         => self::Create,
            'v', 'view', 'read'           => self::View,
            '', 'none'                    => self::None,
            default => throw new \DomainException(sprintf(
                'Unknown access level "%s". Expected one of: view, create, all.',
                $value,
            )),
        };
    }
}
