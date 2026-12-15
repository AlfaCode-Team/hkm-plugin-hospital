<?php

declare(strict_types=1);

namespace Plugins\Hospital\Domain\Services;

use Plugins\Hospital\Domain\ValueObjects\BloodComponent;
use Plugins\Hospital\Domain\ValueObjects\ScreenResult;

/**
 * The rules a unit and its donation are judged by. Pure.
 *
 * EXPIRY is not decided here. {@see BatchPicker::hasExpired()} owns the
 * "good through the date" comparison for every expiring thing in this module,
 * blood included, so there is one expiry rule to get wrong, not two.
 *
 * THE SCREEN IS THE GATE. A unit comes out of quarantine only when the screen
 * on its donation is complete and every test is non-reactive. A reactive test
 * discards the donation's units with the reason recorded, whatever the other
 * tests say. An incomplete screen keeps the unit where it is — quarantine is
 * the default, so forgetting a test cannot make a bag available.
 */
final class BloodUnitRules
{
    public const string DECISION_PENDING    = 'pending';
    public const string DECISION_RELEASED   = 'released';
    public const string DECISION_DISCARDED  = 'discarded';

    /** The four markers the screen covers, in the order they are shown. */
    public const array MARKERS = [
        'hiv'        => 'HIV',
        'hepatitis_b' => 'Hepatitis B',
        'hepatitis_c' => 'Hepatitis C',
        'syphilis'   => 'Syphilis',
    ];

    /**
     * @param  array<string, ScreenResult> $results  keyed by a MARKERS key
     * @return array{decision: string, reactive: list<string>, missing: list<string>}
     */
    public static function screenVerdict(array $results): array
    {
        $reactive = [];
        $missing  = [];

        foreach (self::MARKERS as $key => $label) {
            $result = $results[$key] ?? ScreenResult::NotTested;

            if ($result === ScreenResult::Reactive) {
                $reactive[] = $label;
            } elseif (!$result->isComplete()) {
                $missing[] = $label;
            }
        }

        $decision = match (true) {
            $reactive !== []  => self::DECISION_DISCARDED,
            $missing === []   => self::DECISION_RELEASED,
            default           => self::DECISION_PENDING,
        };

        return ['decision' => $decision, 'reactive' => $reactive, 'missing' => $missing];
    }

    /**
     * The expiry date of a unit: its collection day plus the component's shelf
     * life. Stored on the unit when it is received.
     */
    public static function expiryFor(BloodComponent $component, string $collectedOn): string
    {
        return (new \DateTimeImmutable(substr($collectedOn, 0, 10)))
            ->modify(sprintf('+%d days', $component->shelfLifeDays()))
            ->format('Y-m-d');
    }
}
