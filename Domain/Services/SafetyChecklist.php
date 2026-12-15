<?php

declare(strict_types=1);

namespace Plugins\Hospital\Domain\Services;

use Plugins\Hospital\Domain\ValueObjects\ChecklistPhase;

/**
 * The questions of the WHO surgical safety checklist, by phase.
 *
 * The wording follows the WHO checklist. A branch that uses a locally
 * adapted version changes it here, and only here, so every phase is answered
 * against the same list.
 *
 * Codes are what is stored, never the wording: a question reworded next year
 * must not make last year's answers unreadable.
 */
final class SafetyChecklist
{
    /** @var array<string, array<string, string>> phase value => item code => question */
    private const array ITEMS = [
        'sign_in' => [
            'identity_site_procedure_consent' => 'Has the patient confirmed identity, site, procedure and consent?',
            'site_marked'                     => 'Is the operative site marked (or not applicable)?',
            'anaesthesia_machine_checked'     => 'Is the anaesthesia machine and medication check complete?',
            'oximeter_on_and_working'         => 'Is the pulse oximeter on the patient and working?',
            'known_allergy'                   => 'Does the patient have a known allergy?',
            'airway_or_aspiration_risk'       => 'Difficult airway or aspiration risk? (yes means equipment and help are needed)',
            'blood_loss_risk'                 => 'Risk of more than 500 ml blood loss, or 7 ml/kg in a child?',
        ],
        'time_out' => [
            'team_introduced'                 => 'Has every team member introduced themselves by name and role?',
            'patient_procedure_site_confirmed' => 'Are the patient, the procedure and the site confirmed?',
            'antibiotic_prophylaxis'          => 'Has antibiotic prophylaxis been given in the last 60 minutes?',
            'surgeon_critical_steps'          => 'Surgeon: what are the critical or non-routine steps?',
            'anaesthetist_concerns'           => 'Anaesthetist: is there any patient-specific concern?',
            'nursing_equipment_sterility'     => 'Nursing team: are equipment and sterility confirmed?',
            'imaging_displayed'               => 'Is the essential imaging displayed?',
        ],
        'sign_out' => [
            'procedure_recorded'              => 'Has the name of the procedure been recorded?',
            'counts_correct'                  => 'Are the instrument, swab and needle counts correct?',
            'specimen_labelled'               => 'Is the specimen labelled, with the label read aloud?',
            'equipment_problems'              => 'Are there equipment problems to address?',
            'recovery_concerns'               => 'Surgeon, anaesthetist and nurse: what are the key concerns for recovery?',
        ],
    ];

    /** @return array<string, string> item code => question */
    public static function itemsFor(ChecklistPhase $phase): array
    {
        return self::ITEMS[$phase->value];
    }

    public static function isItem(ChecklistPhase $phase, string $code): bool
    {
        return isset(self::ITEMS[$phase->value][$code]);
    }
}
