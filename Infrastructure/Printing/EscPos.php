<?php

declare(strict_types=1);

namespace Plugins\Hospital\Infrastructure\Printing;

/**
 * ESC/POS for an 80mm thermal receipt printer — PRN-1.
 *
 * "Receipts print on an 80mm thermal receipt printer (ESC/POS, USB or
 * network), without a print dialog if possible."
 *
 * The SERVER builds the byte stream and the CLIENT pushes it at the printer,
 * because the printer is attached to the cashier's PC (PRN-6) and the server
 * may be in another room. Rendering here rather than on the client means the
 * receipt layout is one thing to get right, is identical on every till, and can
 * be reprinted months later exactly as it first appeared.
 *
 * WIDTH IS 48 CHARACTERS. That is 80mm at Font A on every ESC/POS printer in
 * common use. It is the single number this whole file is built around: get it
 * wrong and every line wraps, which on a thermal printer means a receipt twice
 * as long and unreadable.
 *
 * PRN-5: "If the printer is offline, the app shows an error and allows retry or
 * save as PDF. It never loses the sale." Nothing here talks to a printer, which
 * is what makes that promise keepable — the sale is committed before these
 * bytes are ever generated.
 */
final class EscPos
{
    public const int WIDTH = 48;

    private const string ESC = "\x1B";
    private const string GS  = "\x1D";

    /** @var list<string> */
    private array $buffer = [];

    public static function begin(): self
    {
        $printer = new self();
        $printer->raw(self::ESC . '@');          // initialise: clears any state the last job left

        return $printer;
    }

    public function raw(string $bytes): self
    {
        $this->buffer[] = $bytes;

        return $this;
    }

    public function align(string $where): self
    {
        return $this->raw(self::ESC . 'a' . \chr(match ($where) {
            'center' => 1,
            'right'  => 2,
            default  => 0,
        }));
    }

    public function bold(bool $on): self
    {
        return $this->raw(self::ESC . 'E' . \chr($on ? 1 : 0));
    }

    /** Double height and width — for the hospital's name and the DUPLICATE banner. */
    public function big(bool $on): self
    {
        return $this->raw(self::GS . '!' . \chr($on ? 0x11 : 0x00));
    }

    public function line(string $text = ''): self
    {
        return $this->raw($this->wrap($text) . "\n");
    }

    /** A rule across the paper. */
    public function rule(string $char = '-'): self
    {
        return $this->line(str_repeat($char, self::WIDTH));
    }

    /**
     * A label on the left, a value hard against the right.
     *
     * The value wins when the two do not fit: on a receipt the AMOUNT is what
     * must survive, and a truncated description is still recognisable while a
     * truncated figure is a different number.
     */
    public function pair(string $left, string $right): self
    {
        $right = trim($right);
        $room  = self::WIDTH - mb_strlen($right) - 1;

        if ($room < 1) {
            return $this->line($right);
        }

        $left = mb_substr(trim($left), 0, $room);

        return $this->line($left . str_repeat(' ', self::WIDTH - mb_strlen($left) - mb_strlen($right)) . $right);
    }

    /** An item line: description, then quantity × price right-aligned underneath when it will not fit. */
    public function item(string $description, int $quantity, string $amount): self
    {
        $label = $quantity > 1 ? sprintf('%s x%d', $description, $quantity) : $description;

        return $this->pair($label, $amount);
    }

    public function feed(int $lines = 1): self
    {
        return $this->raw(str_repeat("\n", max(1, $lines)));
    }

    /**
     * Cut the paper.
     *
     * Fed first: the cutter sits a few millimetres above the print head, so
     * cutting immediately slices through the last three lines of the receipt.
     */
    public function cut(): self
    {
        return $this->feed(4)->raw(self::GS . 'V' . \chr(66) . \chr(0));
    }

    /** Open the cash drawer, which is wired to the printer's kick port. */
    public function openDrawer(): self
    {
        return $this->raw(self::ESC . 'p' . \chr(0) . \chr(25) . \chr(250));
    }

    public function bytes(): string
    {
        return implode('', $this->buffer);
    }

    /**
     * The same document as plain text, for the PDF fallback (PRN-1, PRN-5) and
     * for anybody reading a receipt on screen.
     *
     * Built by stripping the control sequences rather than rendering twice, so
     * the two can never drift apart.
     */
    public function text(): string
    {
        return (string) preg_replace(
            ['/\x1B@/', '/\x1Ba./', '/\x1BE./', '/\x1Dp./', '/\x1D!./', '/\x1DV../', '/\x1Bp.../'],
            '',
            $this->bytes(),
        );
    }

    /** Wrap at the paper's width, breaking on spaces where it can. */
    private function wrap(string $text): string
    {
        if (mb_strlen($text) <= self::WIDTH) {
            return $text;
        }

        // wordwrap() is byte-based and would split a multi-byte character. The
        // hospital is English-only (UI-6), but a patient's name is not
        // guaranteed to be ASCII.
        $words = preg_split('/\s+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $lines = [];
        $line  = '';

        foreach ($words as $word) {
            while (mb_strlen($word) > self::WIDTH) {
                if ($line !== '') {
                    $lines[] = $line;
                    $line    = '';
                }

                $lines[] = mb_substr($word, 0, self::WIDTH);
                $word    = mb_substr($word, self::WIDTH);
            }

            $candidate = $line === '' ? $word : $line . ' ' . $word;

            if (mb_strlen($candidate) > self::WIDTH) {
                $lines[] = $line;
                $line    = $word;
                continue;
            }

            $line = $candidate;
        }

        if ($line !== '') {
            $lines[] = $line;
        }

        return implode("\n", $lines);
    }
}
