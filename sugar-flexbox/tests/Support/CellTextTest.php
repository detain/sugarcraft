<?php

declare(strict_types=1);

namespace SugarCraft\Flexbox\Tests\Support;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Core\Util\Ansi;
use SugarCraft\Core\Util\Sanitize;
use SugarCraft\Flexbox\Support\CellText;

/**
 * The FBX-S19 acceptance contract: the hoisted single home is
 * BYTE-IDENTICAL to the two private copies FlexBox and Column each
 * deleted, forever. Like CellPadTest, this differential is the permanent
 * guard — CellText may get faster or gain legs, but it may never drift
 * from the sweep and wrapper the render loops were built on. The legacy
 * pairing is re-spelled INLINE here (the canonical Sanitize::untrusted
 * plus the str_replace fold, and the raw CSI wrap) so the test keeps its
 * own memory of the old code even after the last copy is gone from src/.
 */
final class CellTextTest extends TestCase
{
    /**
     * The deleted private bodies, spelled inline as the oracle.
     *
     * Byte-for-byte the code that lived at FlexBox::sanitize()/
     * Column::sanitize() and FlexBox::applyStyle()/Table::applyStyle()
     * until the hoist.
     */
    private static function legacySweep(string $s): string
    {
        return \str_replace(
            ["\r\n", "\n", "\t", "\r"],
            [' ', ' ', ' ', ''],
            Sanitize::untrusted($s),
        );
    }

    private static function legacyWrap(string $s, string $style): string
    {
        if ($style === '') {
            return $s;
        }

        return Ansi::CSI . $style . 'm' . $s . Ansi::reset();
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function corpus(): array
    {
        return [
            'empty'      => ['', 'empty'],
            'plain'      => ['hello world', 'plain'],
            'cjk'        => ['東京東京東京', 'cjk'],
            'emoji'      => ['🙂🙂🙂🙂', 'emoji'],
            'styled'     => ["\x1b[31mred text\x1b[0m", 'styled'],
            'crlf'       => ["a\r\nb", 'crlf'],
            'lone-cr'    => ["a\rb", 'lone-cr'],
            'lf'         => ["a\nb", 'lf'],
            'tab'        => ["a\tb", 'tab'],
            'osc'        => ["a\x1b]0;pwned\x07b", 'osc'],
            'dcs'        => ["x\x1bP1;2|q\x1b\\y\x01z", 'dcs'],
            'csi-c1'     => ["a\x9b31;1mb", 'csi-c1'],
            'osc-c1'     => ["a\x9d0;pwned\x9bb", 'osc-c1'],
            'bare-esc'   => ["a\x1bb", 'bare-esc'],
            'nul'        => ["a\x00b", 'nul'],
            'del'        => ["a\x7fb", 'del'],
            'unterminated-dcs' => ["a\x1bP0;1|leak-me", 'unterminated-dcs'],
        ];
    }

    #[DataProvider('corpus')]
    public function testSweepEqualsTheDeletedPrivateCopies(string $input, string $label): void
    {
        $this->assertSame(
            self::legacySweep($input),
            CellText::sanitize($input),
            "{$label}: the hoist must sweep exactly like the deleted privates"
        );
    }

    #[DataProvider('corpus')]
    public function testSweepIsIdempotentOnItsOwnOutput(string $input, string $label): void
    {
        // Polarity one of the sweep: a second pass over already-clean
        // output is a fixed point — the strip never rewrites its own work.
        $swept = CellText::sanitize($input);
        $this->assertSame(
            $swept,
            CellText::sanitize($swept),
            "{$label}: the sweep is idempotent on its own output"
        );
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function styleCorpus(): array
    {
        return [
            'cleared'     => ['1;31', ''],
            'bold'        => ['cell', '1'],
            'fg'          => ['cell', '31'],
            'compound'    => ['cell', '1;31;48;5;226'],
            'truecolor'   => ['cell', '38;2;255;0;0'],
        ];
    }

    #[DataProvider('styleCorpus')]
    public function testWrapEqualsTheDeletedPrivateCopies(string $line, string $style): void
    {
        // Polarity two of the wrapper: a set style wraps, the door's
        // cleared '' spelling passes through untouched.
        $this->assertSame(
            self::legacyWrap($line, $style),
            CellText::applyStyle($line, $style),
            "style '{$style}': the hoist must wrap exactly like the deleted privates"
        );
    }

    public function testEmptyStyleIsANoOpByteIdentically(): void
    {
        $this->assertSame('plain', CellText::applyStyle('plain', ''));
        $this->assertSame(
            "\x1b[31mstyled\x1b[0m",
            CellText::applyStyle("\x1b[31mstyled\x1b[0m", ''),
            'an empty style never double-wraps or strips'
        );
    }

    public function testSetStyleEmitsTheFullFramePair(): void
    {
        $this->assertSame(
            Ansi::CSI . '1m' . 'x' . Ansi::reset(),
            CellText::applyStyle('x', '1'),
            'the wrapper is CSI <style> m … reset, nothing else'
        );
    }

    public function testSweepKeepsTheLibraryStyleAppliedDownstream(): void
    {
        // The documented ordering: sanitize first, wrap after — a hostile
        // SGR inside the data is stripped while the box's own colour
        // survives, because applyStyle runs downstream of the sweep.
        $hostile = "a\x1b[32mGREEN\x1b[0mb";
        $wrapped = CellText::applyStyle(CellText::sanitize($hostile), '31');
        $this->assertStringNotContainsString('32m', $wrapped, 'data-carried SGR must not survive');
        $this->assertStringStartsWith(Ansi::CSI . '31m', $wrapped, 'library style is the only SGR');
        $this->assertStringEndsWith(Ansi::reset(), $wrapped, 'exactly one reset closes the frame');
    }
}
