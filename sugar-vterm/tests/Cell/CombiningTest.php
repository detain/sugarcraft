<?php

declare(strict_types=1);

namespace SugarCraft\Vterm\Tests\Cell;

use PHPUnit\Framework\TestCase;
use SugarCraft\Vterm\Cell;
use SugarCraft\Vterm\Color\Color;
use SugarCraft\Vterm\Cursor\Cursor;
use SugarCraft\Vterm\Handler\ScreenHandler;
use SugarCraft\Vterm\Sgr\Sgr;
use SugarCraft\Vterm\Buffer\Buffer;
use SugarCraft\Vterm\Parser\CsiHandlerImpl;
use SugarCraft\Vterm\Theme;

/**
 * Tests for Unicode combining character composition — combining marks
 * (U+0300–U+036F) attach to the prior base cell's $combining field rather
 * than occupying a new cell.
 *
 * Mirrors charmbracelet/x/vt ScreenHandler.printChar combining tests.
 */
final class CombiningTest extends TestCase
{
    /** Helper: build a ScreenHandler on a 10x2 buffer. */
    private function makeHandler(): ScreenHandler
    {
        return new ScreenHandler(new Buffer(10, 2));
    }

    // ─── Cell::$combining field ─────────────────────────────────────────────────

    public function testCellWithCombiningStoresMarks(): void
    {
        $base = new Cell(grapheme: 'A');
        $combined = $base->withCombining("\xcc\x81"); // U+0301 COMBINING ACUTE
        $this->assertSame('A', $combined->grapheme);
        $this->assertSame("\xcc\x81", $combined->combining);
    }

    public function testCellWithCombiningAccumulatesMultipleMarks(): void
    {
        $base = new Cell(grapheme: 'A');
        $c1 = $base->withCombining("\xcc\x80"); // U+0300 COMBINING GRAVE
        $c2 = $c1->withCombining("\xcc\x81"); // U+0301 COMBINING ACUTE
        $this->assertSame("\xcc\x80\xcc\x81", $c2->combining);
        $this->assertSame(2, mb_strlen($c2->combining, 'UTF-8'));
    }

    public function testCellEqualsComparesCombining(): void
    {
        $a = new Cell(grapheme: 'A', combining: "\xcc\x81");
        $b = new Cell(grapheme: 'A', combining: "\xcc\x81");
        $c = new Cell(grapheme: 'A', combining: "\xcc\x80");
        $this->assertTrue($a->equals($b));
        $this->assertFalse($a->equals($c));
    }

    public function testCellEmptyHasEmptyCombining(): void
    {
        $empty = Cell::empty();
        $this->assertSame('', $empty->combining);
    }

    public function testCellContinuationInheritsNoCombining(): void
    {
        $prev = new Cell(grapheme: 'A', combining: "\xcc\x81");
        $cont = Cell::continuation($prev);
        // Continuation cell only inherits sgr and hyperlink, not combining.
        $this->assertSame('', $cont->combining);
    }

    // ─── combining-mark classification (via the public printChar path; the
    // old private isCombiningChar helper was replaced by Width::string()) ─────

    public function testCombiningAcuteIsDetected(): void
    {
        $h = $this->makeHandler();
        $h->printChar('e');
        $h->printChar("\xcc\x81"); // U+0301 COMBINING ACUTE ACCENT
        $this->assertSame("\xcc\x81", $h->buffer->cell(0, 0)->combining);
    }

    public function testCombiningGraveIsDetected(): void
    {
        $h = $this->makeHandler();
        $h->printChar('e');
        $h->printChar("\xcc\x80"); // U+0300 COMBINING GRAVE ACCENT
        $this->assertSame("\xcc\x80", $h->buffer->cell(0, 0)->combining);
    }

    public function testAsciiLetterIsNotCombining(): void
    {
        $h = $this->makeHandler();
        $h->printChar('A');
        $h->printChar('z');
        // 'z' occupies its own cell instead of attaching to 'A'.
        $this->assertSame('', $h->buffer->cell(0, 0)->combining);
        $this->assertSame('z', $h->buffer->cell(0, 1)->grapheme);
    }

    public function testOtherUnicodeIsNotCombining(): void
    {
        $h = $this->makeHandler();
        $h->printChar('A');
        $h->printChar("\xe4\xb8\xad"); // U+4E2D (CJK, wide — not combining)
        $this->assertSame('', $h->buffer->cell(0, 0)->combining);
        $this->assertSame("\xe4\xb8\xad", $h->buffer->cell(0, 1)->grapheme);
    }

    // ─── attachCombiningChar ───────────────────────────────────────────────────

    public function testCombiningAttachesToPreviousCell(): void
    {
        $buf = new Buffer(5, 1);
        $buf->put(0, 0, new Cell(grapheme: 'A'));
        $h = new ScreenHandler($buf);
        // Advance cursor to col 1 so that col-1=0 is the cell with 'A'.
        $h->cursor = $h->cursor->withCol(1);

        $ref = new \ReflectionClass($h);
        $meth = $ref->getMethod('attachCombiningChar');
        $meth->setAccessible(true);
        $meth->invoke($h, "\xcc\x81"); // U+0301

        $cell = $buf->cell(0, 0);
        $this->assertSame('A', $cell->grapheme);
        $this->assertSame("\xcc\x81", $cell->combining);
    }

    public function testCombiningAtColumnZeroIsDropped(): void
    {
        $buf = new Buffer(5, 1);
        $h = new ScreenHandler($buf);
        $h->cursor = $h->cursor->withCol(0);

        $ref = new \ReflectionClass($h);
        $meth = $ref->getMethod('attachCombiningChar');
        $meth->setAccessible(true);
        $meth->invoke($h, "\xcc\x81");

        // Nothing to attach to; cursor is at column 0.
        $this->assertSame(' ', $buf->cell(0, 0)->grapheme);
        $this->assertSame('', $buf->cell(0, 0)->combining);
    }

    public function testCombiningOnContinuationCellIsDropped(): void
    {
        $buf = new Buffer(5, 1);
        $base = new Cell(grapheme: "\xe4\xb8\x96", sgr: Sgr::empty()); // wide char
        $buf->put(0, 0, $base);
        $buf->put(0, 1, Cell::continuation($base));
        $h = new ScreenHandler($buf);
        $h->cursor = $h->cursor->withCol(2);

        $ref = new \ReflectionClass($h);
        $meth = $ref->getMethod('attachCombiningChar');
        $meth->setAccessible(true);
        $meth->invoke($h, "\xcc\x81");

        // Continuation cell is skipped; combining is dropped.
        $this->assertSame('', $buf->cell(0, 0)->combining);
        $this->assertSame('', $buf->cell(0, 1)->combining);
    }

    public function testMultipleCombiningMarksAccumulateOnSameCell(): void
    {
        $buf = new Buffer(5, 1);
        $buf->put(0, 0, new Cell(grapheme: 'A'));
        $h = new ScreenHandler($buf);
        $h->cursor = $h->cursor->withCol(1); // col 1 so col-1=0 (the 'A' cell)

        $ref = new \ReflectionClass($h);
        $meth = $ref->getMethod('attachCombiningChar');
        $meth->setAccessible(true);
        $meth->invoke($h, "\xcc\x80"); // grave
        $meth->invoke($h, "\xcc\x81"); // acute

        $cell = $buf->cell(0, 0);
        $this->assertSame("\xcc\x80\xcc\x81", $cell->combining);
    }

    // ─── printChar combining integration ─────────────────────────────────────

    public function testPrintCharAcceptsCombiningAfterBaseChar(): void
    {
        $h = $this->makeHandler();
        // Print base character 'e'.
        $h->printChar('e');
        $this->assertSame('e', $h->buffer->cell(0, 0)->grapheme);
        $this->assertSame('', $h->buffer->cell(0, 0)->combining);

        // Advance cursor and send combining acute.
        $h->cursor = $h->cursor->withCol(1);
        $h->printChar("\xcc\x81"); // U+0301

        $cell = $h->buffer->cell(0, 0);
        $this->assertSame('e', $cell->grapheme);
        $this->assertSame("\xcc\x81", $cell->combining);
    }

    public function testPrintCharCombiningWithSgrCarriesStyle(): void
    {
        $h = $this->makeHandler();
        $h->sgr = Sgr::empty()->withForeground(Color::indexed16(1));
        $h->printChar('A');
        $h->cursor = $h->cursor->withCol(1);
        $h->printChar("\xcc\x81");

        $cell = $h->buffer->cell(0, 0);
        $this->assertSame('A', $cell->grapheme);
        $this->assertSame("\xcc\x81", $cell->combining);
        $this->assertTrue($cell->foreground()?->equals(Color::indexed16(1)) ?? false);
    }

    // ─── incremental held-mark count (audit sugar-vterm-038/041) ─────────────

    public function testCombiningCountIncrementsPerAttach(): void
    {
        // The ceiling reads the carried int, so it must track the stored
        // marks exactly — one increment per attach, never a re-walk drift.
        $c = (new Cell(grapheme: 'A'))->withCombining("\xcc\x80");
        $this->assertSame(1, $c->combiningCount);
        $c = $c->withCombining("\xcc\x81");
        $this->assertSame(2, $c->combiningCount);
        $this->assertSame(2, Cell::codepointCount($c->combining), 'carried count agrees with the stored string');
    }

    public function testCombiningCountCountsWholeBursts(): void
    {
        // A multi-mark burst in one attach is counted once (the burst walk),
        // not once per re-walk of the growing held string.
        $burst = "\xcc\x80\xcc\x81\xcc\x82";
        $c = (new Cell(grapheme: 'A'))->withCombining($burst);
        $this->assertSame(3, $c->combiningCount);
    }

    public function testCombiningCountSurvivesUnrelatedMutation(): void
    {
        // withFg() must not re-walk or reset the count — it rides along.
        $c = (new Cell(grapheme: 'A'))->withCombining("\xcc\x80")->withFg(4);
        $this->assertSame(1, $c->combiningCount);
        $this->assertSame(4, $c->fg);
    }

    public function testDirectConstructionCountsSuppliedCombining(): void
    {
        // A cell built with a combining payload but no explicit count gets
        // the one-time constructor walk, so its ceiling still binds.
        $c = new Cell(grapheme: 'A', combining: str_repeat("\xcc\x80", Cell::MAX_COMBINING_PER_CELL));
        $this->assertSame(Cell::MAX_COMBINING_PER_CELL, $c->combiningCount);
        $this->assertSame($c, $c->withCombining("\xcc\x81"), 'at the ceiling the attach is a no-op');
    }

    public function testCeilingBindsOnCarriedCountNotStringLength(): void
    {
        // Feed marks one at a time: the count must cap at exactly
        // MAX_COMBINING_PER_CELL and the retained string stay the same length.
        $c = new Cell(grapheme: 'e');
        for ($i = 0; $i < Cell::MAX_COMBINING_PER_CELL + 5; $i++) {
            $c = $c->withCombining("\xcc\x80");
        }
        $this->assertSame(Cell::MAX_COMBINING_PER_CELL, $c->combiningCount);
        $this->assertSame(Cell::MAX_COMBINING_PER_CELL, Cell::codepointCount($c->combining));
    }

    public function testRendererMarkAttachCarriesCountWithoutStringWalk(): void
    {
        // The renderer path stores marks in `char` and now reads/writes the
        // carried int: 32 marks land, the 33rd is dropped at the ceiling, and
        // the display string is byte-identical to the pre-STEP-38 walk.
        $grave = "\xcc\x80";
        $grid = new Buffer(20, 2);
        // FQCN: this file's `Cursor` import is the emulator's Cursor\Cursor,
        // while CsiHandlerImpl takes the renderer's SugarCraft\Vterm\Cursor.
        $csi = new CsiHandlerImpl($grid, new \SugarCraft\Vterm\Cursor(), new Theme());
        $csi->printable('e');
        for ($i = 0; $i < Cell::MAX_COMBINING_PER_CELL + 1; $i++) {
            $csi->printable($grave);
        }

        $host = $grid->cell(0, 0);
        $this->assertSame(
            'e' . str_repeat($grave, Cell::MAX_COMBINING_PER_CELL),
            $host->char,
            'renderer display string caps at the shared ceiling',
        );
        $this->assertSame(Cell::MAX_COMBINING_PER_CELL, $host->combiningCount, 'count tracks the marks in char');
    }
}
