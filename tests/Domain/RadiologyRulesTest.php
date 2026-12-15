<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins\Hospital\Domain;

use PHPUnit\Framework\TestCase;
use Plugins\Hospital\Domain\ValueObjects\ImagingModalityType;
use Plugins\Hospital\Domain\ValueObjects\ImagingStatus;
use Plugins\Hospital\Domain\ValueObjects\ImagingUrgency;

/**
 * The imaging vocabulary: what a study can be, how urgent it is, and which
 * states still owe the radiographer work.
 */
final class RadiologyRulesTest extends TestCase
{
    public function test_modality_types_are_the_seven_the_sr_names(): void
    {
        $this->assertSame(
            ['xray', 'ultrasound', 'ct', 'mri', 'echo', 'mammography', 'fluoroscopy'],
            ImagingModalityType::values(),
        );
    }

    public function test_an_unknown_modality_type_is_refused_with_the_choices(): void
    {
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('Expected one of: xray, ultrasound');

        ImagingModalityType::parse('pet');
    }

    public function test_modality_type_parse_is_case_and_space_tolerant(): void
    {
        $this->assertSame(ImagingModalityType::Ct, ImagingModalityType::parse('  CT '));
    }

    public function test_stat_sorts_ahead_of_urgent_and_routine(): void
    {
        $ranks = [
            ImagingUrgency::Routine->value => ImagingUrgency::Routine->rank(),
            ImagingUrgency::Urgent->value  => ImagingUrgency::Urgent->rank(),
            ImagingUrgency::Stat->value    => ImagingUrgency::Stat->rank(),
        ];

        asort($ranks);

        $this->assertSame(['stat', 'urgent', 'routine'], array_keys($ranks));
    }

    public function test_only_requested_and_scheduled_are_pending(): void
    {
        $pending = array_filter(
            ImagingStatus::cases(),
            static fn(ImagingStatus $s): bool => $s->isPending(),
        );

        $this->assertSame(
            ['requested', 'scheduled'],
            array_map(static fn(ImagingStatus $s): string => $s->value, array_values($pending)),
        );
    }

    public function test_the_status_vocabulary_is_the_five_states_in_the_brief(): void
    {
        $this->assertSame(
            ['requested', 'scheduled', 'performed', 'reported', 'cancelled'],
            ImagingStatus::values(),
        );
    }
}
