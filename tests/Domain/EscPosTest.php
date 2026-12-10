<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins\Hospital\Domain;

use PHPUnit\Framework\TestCase;
use Plugins\Hospital\Infrastructure\Printing\EscPos;

/**
 * SRS 8.1 — the 80mm receipt.
 *
 * Width is the whole game. 48 characters is 80mm at Font A; get it wrong and
 * every line wraps, which on thermal paper means a receipt twice as long and
 * unreadable.
 */
final class EscPosTest extends TestCase
{
    public function test_a_pair_puts_the_amount_hard_against_the_right(): void
    {
        $text = EscPos::begin()->pair('TOTAL', 'UGX 25,000')->text();

        $line = trim($text, "\n");
        self::assertSame(EscPos::WIDTH, mb_strlen($line));
        self::assertStringStartsWith('TOTAL', $line);
        self::assertStringEndsWith('UGX 25,000', $line);
    }

    public function test_the_amount_survives_when_the_description_will_not_fit(): void
    {
        // A truncated description is still recognisable; a truncated figure is
        // a different number.
        $long = str_repeat('Amoxicillin 250mg capsule ', 4);
        $line = trim(EscPos::begin()->pair($long, 'UGX 1,200,000')->text(), "\n");

        self::assertSame(EscPos::WIDTH, mb_strlen($line));
        self::assertStringEndsWith('UGX 1,200,000', $line);
    }

    public function test_long_text_wraps_at_the_paper_width(): void
    {
        $text  = EscPos::begin()->line(str_repeat('word ', 30))->text();
        $lines = array_filter(explode("\n", $text));

        self::assertGreaterThan(1, \count($lines));

        foreach ($lines as $line) {
            self::assertLessThanOrEqual(EscPos::WIDTH, mb_strlen($line));
        }
    }

    public function test_a_word_longer_than_the_paper_is_broken_rather_than_dropped(): void
    {
        $text  = EscPos::begin()->line(str_repeat('X', 120))->text();
        $lines = array_filter(explode("\n", $text));

        self::assertSame(120, mb_strlen(implode('', $lines)));

        foreach ($lines as $line) {
            self::assertLessThanOrEqual(EscPos::WIDTH, mb_strlen($line));
        }
    }

    public function test_a_multibyte_name_is_not_split_down_the_middle(): void
    {
        // wordwrap() is byte-based. A patient's name is not guaranteed ASCII.
        $text = EscPos::begin()->line(str_repeat('é', 60))->text();

        self::assertSame(60, mb_strlen(str_replace("\n", '', $text)));
        self::assertTrue(mb_check_encoding($text, 'UTF-8'));
    }

    public function test_the_byte_stream_carries_the_control_codes_and_the_text_does_not(): void
    {
        $printer = EscPos::begin()->bold(true)->line('TOTAL')->bold(false)->cut();

        self::assertStringContainsString("\x1BE", $printer->bytes(), 'bold is missing from the stream');
        self::assertStringContainsString("\x1DV", $printer->bytes(), 'the cut is missing from the stream');

        // The text form is the same document, stripped — built from one pass so
        // the two can never drift apart.
        self::assertStringNotContainsString("\x1B", $printer->text());
        self::assertStringContainsString('TOTAL', $printer->text());
    }

    public function test_the_cut_feeds_before_it_cuts(): void
    {
        // The cutter sits a few millimetres above the print head; cutting
        // immediately slices through the last lines of the receipt.
        $bytes = EscPos::begin()->line('last line')->cut()->bytes();
        $cutAt = strpos($bytes, "\x1DV");

        self::assertNotFalse($cutAt);
        self::assertStringContainsString("\n\n\n\n", substr($bytes, 0, $cutAt));
    }

    public function test_an_item_line_shows_its_quantity_only_when_there_is_more_than_one(): void
    {
        $one  = trim(EscPos::begin()->item('Paracetamol', 1, 'UGX 200')->text(), "\n");
        $many = trim(EscPos::begin()->item('Paracetamol', 6, 'UGX 1,200')->text(), "\n");

        self::assertStringNotContainsString('x1', $one);
        self::assertStringContainsString('x6', $many);
    }
}
