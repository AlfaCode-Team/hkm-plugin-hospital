<?php

declare(strict_types=1);

namespace Plugins\Hospital\Domain\ValueObjects;

/** One cell of the SRS 3.2 matrix: what a role may do, and how far it reaches. */
final readonly class Grant
{
    private function __construct(
        public AccessLevel $level,
        public Scope $scope,
    ) {
    }

    public static function none(): self
    {
        return new self(AccessLevel::None, Scope::OwnShift);
    }

    public static function of(AccessLevel $level, Scope $scope = Scope::Branch): self
    {
        return $level === AccessLevel::None ? self::none() : new self($level, $scope);
    }

    public function allows(AccessLevel $needed): bool
    {
        return $this->level->permits($needed);
    }

    public function denied(): bool
    {
        return $this->level === AccessLevel::None;
    }

    /**
     * The wider of two grants.
     *
     * A user may hold several roles (SRS 3.1), and holding one must never take
     * away what another gives. Level and scope widen INDEPENDENTLY: a doctor
     * who is also an owner reads reports globally at the owner's level, and
     * nothing about combining the two can produce a grant narrower than either.
     */
    public function widenedBy(self $other): self
    {
        if ($this->denied()) {
            return $other;
        }

        if ($other->denied()) {
            return $this;
        }

        return new self(
            $this->level->permits($other->level) ? $this->level : $other->level,
            $this->scope->reaches($other->scope) ? $this->scope : $other->scope,
        );
    }
}
