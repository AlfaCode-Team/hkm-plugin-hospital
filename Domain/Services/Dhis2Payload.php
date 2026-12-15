<?php

declare(strict_types=1);

namespace Plugins\Hospital\Domain\Services;

/**
 * The DHIS2 `dataValueSets` body: the shape `POST /api/dataValueSets` accepts.
 *
 * A value with no figure is LEFT OUT, not sent as an empty string. DHIS2 treats
 * a blank as a deletion of the value already stored for that cell, which would
 * silently erase a figure a previous return reported.
 *
 * ASSUMPTION, NOT VERIFIED AGAINST A LIVE INSTANCE: period and orgUnit at the top
 * level of the set apply to every value, and categoryOptionCombo is omitted when
 * none was mapped (DHIS2 then applies the default combination). Confirm against
 * the target instance's API version before the first live submission.
 */
final class Dhis2Payload
{
    /**
     * @param  list<array{element_uid: string, category_option_combo_uid: ?string, value: ?int}> $values
     * @return array<string, mixed>
     */
    public static function dataValueSets(string $dataSetUid, string $orgUnitUid, string $period, array $values): array
    {
        $dataValues = [];

        foreach ($values as $value) {
            if ($value['value'] === null) {
                continue;
            }

            $row = ['dataElement' => $value['element_uid']];

            if ($value['category_option_combo_uid'] !== null) {
                $row['categoryOptionCombo'] = $value['category_option_combo_uid'];
            }

            $row['value'] = (string) $value['value'];
            $dataValues[] = $row;
        }

        return [
            'dataSet'    => $dataSetUid,
            'orgUnit'    => $orgUnitUid,
            'period'     => $period,
            'dataValues' => $dataValues,
        ];
    }
}
