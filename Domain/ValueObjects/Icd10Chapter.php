<?php

declare(strict_types=1);

namespace Plugins\Hospital\Domain\ValueObjects;

/**
 * The 22 chapters of ICD-10 (WHO), worked out from a code.
 *
 * A chapter is a function of the code, not a column anybody types. A CSV that
 * carried its own chapter column would be the one place a code book could be
 * filed under the wrong chapter, and the morbidity return would then be wrong
 * with no error anywhere. So the code book stores the roman numeral this
 * enum computes, and the morbidity read groups by it.
 *
 * Ranges are compared on the three-character category ("K52", not "K52.9"),
 * which is fixed-width (one letter, two digits), so a plain string comparison
 * is an ordering. Inclusive at both ends, as the WHO publishes them.
 */
enum Icd10Chapter: string
{
    case I    = 'I';
    case II   = 'II';
    case III  = 'III';
    case IV   = 'IV';
    case V    = 'V';
    case VI   = 'VI';
    case VII  = 'VII';
    case VIII = 'VIII';
    case IX   = 'IX';
    case X    = 'X';
    case XI   = 'XI';
    case XII  = 'XII';
    case XIII = 'XIII';
    case XIV  = 'XIV';
    case XV   = 'XV';
    case XVI  = 'XVI';
    case XVII = 'XVII';
    case XVIII = 'XVIII';
    case XIX  = 'XIX';
    case XX   = 'XX';
    case XXI  = 'XXI';
    case XXII = 'XXII';

    /** The first and last category of the chapter, inclusive. */
    public function range(): array
    {
        return match ($this) {
            self::I     => ['A00', 'B99'],
            self::II    => ['C00', 'D48'],
            self::III   => ['D50', 'D89'],
            self::IV    => ['E00', 'E90'],
            self::V     => ['F00', 'F99'],
            self::VI    => ['G00', 'G99'],
            self::VII   => ['H00', 'H59'],
            self::VIII  => ['H60', 'H95'],
            self::IX    => ['I00', 'I99'],
            self::X     => ['J00', 'J99'],
            self::XI    => ['K00', 'K93'],
            self::XII   => ['L00', 'L99'],
            self::XIII  => ['M00', 'M99'],
            self::XIV   => ['N00', 'N99'],
            self::XV    => ['O00', 'O99'],
            self::XVI   => ['P00', 'P96'],
            self::XVII  => ['Q00', 'Q99'],
            self::XVIII => ['R00', 'R99'],
            self::XIX   => ['S00', 'T98'],
            self::XX    => ['V01', 'Y98'],
            self::XXI   => ['Z00', 'Z99'],
            self::XXII  => ['U00', 'U99'],
        };
    }

    public function title(): string
    {
        return match ($this) {
            self::I     => 'Certain infectious and parasitic diseases',
            self::II    => 'Neoplasms',
            self::III   => 'Diseases of the blood and blood-forming organs',
            self::IV    => 'Endocrine, nutritional and metabolic diseases',
            self::V     => 'Mental and behavioural disorders',
            self::VI    => 'Diseases of the nervous system',
            self::VII   => 'Diseases of the eye and adnexa',
            self::VIII  => 'Diseases of the ear and mastoid process',
            self::IX    => 'Diseases of the circulatory system',
            self::X     => 'Diseases of the respiratory system',
            self::XI    => 'Diseases of the digestive system',
            self::XII   => 'Diseases of the skin and subcutaneous tissue',
            self::XIII  => 'Diseases of the musculoskeletal system and connective tissue',
            self::XIV   => 'Diseases of the genitourinary system',
            self::XV    => 'Pregnancy, childbirth and the puerperium',
            self::XVI   => 'Certain conditions originating in the perinatal period',
            self::XVII  => 'Congenital malformations, deformations and chromosomal abnormalities',
            self::XVIII => 'Symptoms, signs and abnormal clinical and laboratory findings',
            self::XIX   => 'Injury, poisoning and certain other consequences of external causes',
            self::XX    => 'External causes of morbidity and mortality',
            self::XXI   => 'Factors influencing health status and contact with health services',
            self::XXII  => 'Codes for special purposes',
        };
    }

    /**
     * The chapter a normalised code (`K52.9`, `A09`) falls in, or null when no
     * chapter claims its category — `V00`, `D49`, `Q` are not ICD-10.
     */
    public static function of(string $code): ?self
    {
        $category = substr($code, 0, 3);

        foreach (self::cases() as $chapter) {
            [$from, $to] = $chapter->range();

            if ($category >= $from && $category <= $to) {
                return $chapter;
            }
        }

        return null;
    }

    public static function parse(string $value): self
    {
        return self::tryFrom(strtoupper(trim($value)))
            ?? throw new \DomainException(sprintf('"%s" is not an ICD-10 chapter.', $value));
    }
}
