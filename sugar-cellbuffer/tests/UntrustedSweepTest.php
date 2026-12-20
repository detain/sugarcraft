<?php

declare(strict_types=1);

namespace SugarCraft\CellBuffer\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\CellBuffer\Cell;
use SugarCraft\CellBuffer\Hyperlink;
use SugarCraft\CellBuffer\Style;
use SugarCraft\Core\Util\Sanitize;

/**
 * sugar-cellbuffer-007 — the executable untrusted-rune sweep seam.
 *
 * The CONTROL-BYTE CONTRACT always put the C0/DEL strip on the caller;
 * these pins freeze the in-library form of that duty: Cell::swept() and
 * its intent-named twin Cell::fromUntrusted() exit with no control byte
 * riding the rune, while the constructor's verbatim pass-through (the
 * span-fill border runes / chart compositors' door) stays untouched —
 * the polarity twin below is the regression guard against anyone
 * "helpfully" default-rejecting at construction.
 */
final class UntrustedSweepTest extends TestCase
{
    // ─── The acceptance pin: embedded controls exit swept ────────────────

    /**
     * ESC, CSI, NUL, BEL and DEL are dropped exactly as sugar-core
     * Sanitize::untrusted() drops them — the C0-class shapes agree
     * byte-for-byte.
     */
    #[DataProvider('sweptRunes')]
    public function testSweptEqualsUntrustedShapeForC0Class(string $rune, string $expected): void
    {
        self::assertSame($expected, Cell::swept($rune)->rune());
        self::assertSame(Sanitize::untrusted($rune), Cell::swept($rune)->rune());
    }

    public static function sweptRunes(): array
    {
        return [
            'lone ESC introducer pair' => ["a\x1bb", 'ab'],
            'CSI SGR sequence' => ["\x1b[31mred", 'red'],
            'CSI erase display' => ["\x1b[2J", ''],
            'NUL and BEL' => ["a\x00b\x07c", 'abc'],
            'DEL' => ["a\x7fb", 'ab'],
            'SO and US strays' => ["a\x0eb\x1fb", 'abb'],
            'OSC 8 frame terminated by BEL' => ["\x1b]8;;http://e\x07link", 'link'],
            'bare ESC' => ["\x1b", ''],
            'DC1 through CAN strays' => ["a\x11b\x18c", 'abc'],
        ];
    }

    public function testCarriageReturnIsSweptAtTheCellBoundary(): void
    {
        // Stricter than untrusted() on purpose: CR survives a whole-stream
        // sweep because a stream may want it, but a Cell is one grid
        // position and CR there is a live cursor-to-column-0 motion — the
        // fromStyledText door (the library's own cell boundary) skips every
        // stray C0 byte, CR included. The deviation from a bare "equals
        // untrusted()" reading of the acceptance is disclosed here and in
        // the swept() docblock.
        self::assertSame('ab', Cell::swept("a\rb")->rune());
        self::assertSame('ab', Cell::swept("a\r\nb")->rune());
        self::assertSame('ab', Cell::swept("a\tb")->rune());
        self::assertSame("a\rb", Sanitize::untrusted("a\rb"), 'the stream duty keeps CR — the cell seam does not');
    }

    // ─── Polarity twin: the trusted raw ctor still accepts verbatim ──────

    public function testConstructorStillAcceptsControlBytesVerbatim(): void
    {
        // The pass-through door span-fill border runes and chart label
        // compositors rely on: a control riding a measuring base is stored
        // and emitted exactly as given. Do NOT default-reject.
        $cell = new Cell("\x1b[0mA", null, null, 1);

        self::assertSame("\x1b[0mA", $cell->rune());
        self::assertSame(1, $cell->width());

        // The seam is opt-in: the same bytes through swept() come out
        // swept, proving the two doors are genuinely different.
        self::assertSame('A', Cell::swept("\x1b[0mA")->rune());
    }

    // ─── The intent-named twin ───────────────────────────────────────────

    public function testFromUntrustedIsTheSameSweep(): void
    {
        foreach (["a\x1b[31mb", "x\x00y\x7f", "\x1b[2J"] as $rune) {
            self::assertTrue(
                Cell::fromUntrusted($rune)->equals(Cell::swept($rune)),
                'fromUntrusted and swept must agree on ' . bin2hex($rune),
            );
        }
    }

    // ─── The rest of the cell shape rides through untouched ──────────────

    public function testStyleLinkAndDeclaredWidthRideThrough(): void
    {
        $style = Style::new(fg: 1);
        $link = Hyperlink::new('https://example.test');

        $cell = Cell::swept("a\x07", $style, $link);

        self::assertSame('a', $cell->rune());
        self::assertSame(1, $cell->width());
        self::assertSame($style, $cell->style());
        self::assertSame($link, $cell->link());

        $wide = Cell::fromUntrusted("\x1b[1mあ", width: 2);
        self::assertSame('あ', $wide->rune());
        self::assertSame(2, $wide->width());
    }

    public function testDeclaredWidthIsCheckedAgainstTheSweptBytes(): void
    {
        // A caller-declared width binds the PAIRING on the swept result,
        // never on the pre-sweep bytes: the contract re-fires as `new` does.
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('cannot hold a rune 2 display columns wide');

        Cell::swept("\x1b[31mAB", width: 1);
    }

    // ─── The C1 leg is the optional one ──────────────────────────────────

    public function testC1Utf8SpellingIsSweptByDefault(): void
    {
        // U+009B CSI in well-formed UTF-8: the terminal decodes and runs
        // it, so the default sweep drops it exactly like untrusted().
        $rune = "\xC2\x9B" . '2J';

        self::assertSame('2J', Cell::swept($rune)->rune());
        self::assertSame(Sanitize::untrusted($rune), Cell::swept($rune)->rune());
    }

    public function testC1OptOutKeepsTheWellFormedSpelling(): void
    {
        $rune = "\xC2\x9B" . '2J';

        self::assertSame($rune, Cell::swept($rune, sweepC1: false)->rune());
        self::assertSame(2, Cell::swept($rune, sweepC1: false)->width());
    }

    public function testRawC1IntroducerIsDroppedRegardlessOfTheFlag(): void
    {
        // The 8-bit spelling is a live introducer: Ansi::strip consumes it
        // and its sequence on leg 1, before the optional leg 3 exists.
        self::assertSame('', Cell::swept("\x9b" . '2J', sweepC1: false)->rune());
    }

    // ─── Sweep residue still obeys the total rune-vs-width contract ──────

    public function testSweptAwayRuneYieldsAContinuationCell(): void
    {
        $cell = Cell::swept("\x1b[2J");

        self::assertSame('', $cell->rune());
        self::assertSame(0, $cell->width());
        self::assertTrue($cell->equals(Cell::continuation()));
    }

    public function testZeroMeasuringNonEmptyResidueIsRefused(): void
    {
        // A bare combining mark survives the sweep but measures zero
        // columns — the total contract refuses the pairing instead of
        // minting an illegal cell.
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('must carry the empty rune');

        Cell::swept("\u{0301}");
    }
}
