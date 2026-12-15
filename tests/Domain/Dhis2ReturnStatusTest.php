<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins\Hospital\Domain;

use PHPUnit\Framework\TestCase;
use Plugins\Hospital\Domain\ValueObjects\Dhis2ReturnStatus;

/**
 * The return's state machine. The transitions are the whole rule, so they are
 * tested as a table: every pair, and the pairs that must stay closed.
 */
final class Dhis2ReturnStatusTest extends TestCase
{
    /** @return iterable<string, array{Dhis2ReturnStatus, Dhis2ReturnStatus, bool}> */
    public static function transitions(): iterable
    {
        $d = Dhis2ReturnStatus::Draft;
        $r = Dhis2ReturnStatus::Ready;
        $s = Dhis2ReturnStatus::Submitted;
        $a = Dhis2ReturnStatus::Accepted;
        $j = Dhis2ReturnStatus::Rejected;

        yield 'draft to ready'         => [$d, $r, true];
        yield 'ready back to draft'    => [$r, $d, true];
        yield 'ready to submitted'     => [$r, $s, true];
        yield 'draft straight to sent' => [$d, $s, false];
        yield 'submitted to accepted'  => [$s, $a, true];
        yield 'submitted to rejected'  => [$s, $j, true];
        yield 'rejected to draft'      => [$j, $d, true];
        yield 'accepted is final'      => [$a, $d, false];
        yield 'accepted to rejected'   => [$a, $j, false];
        yield 'submitted cannot be edited back' => [$s, $d, false];
        yield 'rejected cannot be sent without reopening' => [$j, $s, false];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('transitions')]
    public function test_each_transition(Dhis2ReturnStatus $from, Dhis2ReturnStatus $to, bool $allowed): void
    {
        $this->assertSame($allowed, $from->canBecome($to));
    }

    public function test_only_a_draft_or_ready_return_is_editable_and_voidable(): void
    {
        foreach (Dhis2ReturnStatus::cases() as $status) {
            $open = $status === Dhis2ReturnStatus::Draft || $status === Dhis2ReturnStatus::Ready;

            $this->assertSame($open, $status->isEditable(), $status->value);
            $this->assertSame($open, $status->isVoidable(), $status->value);
        }
    }

    public function test_a_rejected_return_does_not_hold_its_period(): void
    {
        $this->assertFalse(Dhis2ReturnStatus::Rejected->isLive());
        $this->assertTrue(Dhis2ReturnStatus::Accepted->isLive());
        $this->assertTrue(Dhis2ReturnStatus::Submitted->isLive());
    }

    public function test_a_refused_move_says_both_states_in_words(): void
    {
        try {
            Dhis2ReturnStatus::Accepted->assertCanBecome(Dhis2ReturnStatus::Draft);
            $this->fail('An accepted return must not move.');
        } catch (\DomainException $e) {
            $this->assertSame('A return that is accepted cannot become draft.', $e->getMessage());
        }
    }
}
