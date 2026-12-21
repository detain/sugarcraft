<?php

declare(strict_types=1);

namespace SugarCraft\Vterm\Tests;

use PHPUnit\Framework\TestCase;
use SplObjectStorage;
use SugarCraft\AnsiParser\Parser\HandlerAdapter;
use SugarCraft\AnsiParser\Parser\Parser;
use SugarCraft\AnsiParser\Parser\State;
use SugarCraft\Vterm\Buffer\Buffer;
use SugarCraft\Vterm\Cell as RendererCell;
use SugarCraft\Vterm\Cell;
use SugarCraft\Vterm\Cursor;
use SugarCraft\Vterm\Color\Color;
use SugarCraft\Vterm\Parser\CsiHandlerImpl;
use SugarCraft\Vterm\Parser\PenForwardingOscHandler;
use SugarCraft\Vterm\Sgr\Sgr;
use SugarCraft\Vterm\Screen\Screen;
use SugarCraft\Vterm\Screen\Scrollback;
use SugarCraft\Vterm\Terminal as RendererTerminal;
use SugarCraft\Vterm\Terminal\Terminal;
use SugarCraft\Vterm\Tests\Support\NullHandler;
use SugarCraft\Vterm\Theme;

/**
 * Allocation-growth proof for the grid/Buffer/Screen/Parser surfaces.
 *
 * Every test here is a *boundedness* statement, expressed two ways so that
 * neither a heap leak nor a silently growing data structure can pass:
 *
 *  1. Exact structural counts — grid row counts, per-row cell counts,
 *     distinct live Cell objects, scrollback ring occupancy, parser state —
 *     asserted with `assertSame`, independent of the environment.
 *  2. Settled live-heap measurements — `memory_get_usage()` after
 *     `gc_collect_cycles()` + `gc_mem_caches()`, compared across warm and
 *     cold phases of a long churn loop. A retained reference per iteration
 *     (the failure mode this guards) is megabytes at these grid sizes and
 *     trips the ceiling immediately; allocator bookkeeping slack does not.
 *
 * The churn loops deliberately re-allocate the SAME shapes hundreds of
 * times so an allocator reuse story cannot mask a retention bug either:
 * growth would have to come from objects still reachable from the
 * terminal/buffer/screen/parser, which is exactly what the brief forbids.
 *
 * `SugarCraft\Vterm\Grid\Grid` and `ScrollingBuffer`/`FixedBuffer` named in the
 * source audit do not exist in this lib; the real allocation surfaces are
 * {@see Buffer} — the one grid, shared by the emulator (ScreenHandler) and
 *   the vcr renderer path, `Cell\Cell` singleton-filled —
 * {@see Screen}/{@see Scrollback} (snapshot + ring), and the sugar-ansi-parser
 * {@see Parser} driving {@see ScreenHandler} via {@see Terminal}. The Parser
 * itself has no resize — resize lives on Buffer and is exercised
 * through Terminal::resize(); parser churn is therefore feed()+reset().
 */
final class AllocationTest extends TestCase
{
    /**
     * Live-heap growth ceiling allowed across a full churn phase, in bytes.
     *
     * The warm baseline and the cold measurement hold the same steady-state
     * live set (one grid of the current geometry), so that shared instance
     * cancels out of the delta — what the ceiling actually bounds is
     * *per-iteration retention*. A genuine leak overshoots it immediately:
     * one leaked 320x120 Buffer clone is ~1.5 MB and one leaked 160x50
     * clone ~0.7 MB, i.e. an order of magnitude over this 256 KiB slack,
     * which is sized only for allocator metadata on a shared CI runner.
     */
    private const GROWTH_CEILING_BYTES = 262_144;

    /**
     * Peak-usage ceiling across a churn phase, in bytes — deliberately an
     * order of magnitude looser than {@see GROWTH_CEILING_BYTES} because it
     * measures a different thing: the working set, not the retained set.
     *
     * Healthy churn transiently holds one extra full grid: `resize()` and
     * `Screen::fromBuffer()` build the new structure before the old one is
     * released, so peak sits ~one grid above the settled value by design
     * (measured ~1.3-3.0 MB for the 320x120 Buffer path, ~0.7 MB for the
     * 160x50 renderer-grid path). 8 MiB covers the largest such transient with
     * slack; a per-iteration retention (≥1.5 MB leaked clone × dozens of
     * cycles) smashes straight through it. Each test scopes this to its own
     * phase via {@see capturePeakBaseline()} resetting the monotone mark.
     */
    private const PEAK_CEILING_BYTES = 8_388_608;

    /**
     * Settled-heap ceiling for the base-16 rgb() memo pin, in bytes.
     *
     * 1000 held low-index queries pre-memo retain 1000 distinct triples
     * (measured 236,536 B at the pre-fix tip); with the memo they retain
     * only the list of references into 16 cached arrays (measured 20,536 B).
     * 96 KiB sits between the two with a 2.4x trip margin and a 4.8x pass
     * margin.
     */
    private const RGB_MEMO_CEILING_BYTES = 98_304;

    // ─── Structural counts: grids are exactly cols x rows, never more ───

    public function testBufferGridHoldsExactlyColsTimesRows(): void
    {
        $buffer = new Buffer(320, 120);

        $copy = $buffer->copy();
        $this->assertCount(120, $copy, 'a fresh Buffer must expose exactly `rows` row arrays');
        foreach ($copy as $row => $cells) {
            $this->assertCount(320, $cells, "row {$row} must expose exactly `cols` cells");
        }

        // Churn: 120 alternating resize round-trips. The live structure is
        // re-created every call, so a widening grid or an appended stray row
        // would show up here even if the heap numbers stayed flat.
        for ($i = 0; $i < 120; $i++) {
            $buffer = $buffer->withSize($i % 2 === 0 ? 321 : 320, 120);
            $copy = $buffer->copy();
            $this->assertCount(120, $copy);
            $this->assertCount($i % 2 === 0 ? 321 : 320, $copy[0]);
        }
    }

    public function testPristineBufferSharesTheEmptyCellSingletonAcrossAllSlots(): void
    {
        // Cell::empty() memoises one instance per PHP process, so an empty
        // 320x120 grid allocates 38400 array *slots* but exactly one cell
        // object. This is the strongest available guard against a future
        // change that re-instantiates empty cells per slot: the count below
        // would jump from 1 to 38400 (~6 MB) and this test would fail.
        $buffer = new Buffer(320, 120);

        $distinct = new SplObjectStorage();
        foreach ($buffer->each() as $slot) {
            $distinct->attach($slot['cell']);
        }

        $this->assertSame(1, $distinct->count(), 'all empty slots must be one shared immutable Cell');
    }

    public function testSgrEmptyIsMemoisedSingleton(): void
    {
        // The Sgr twin of the Cell::empty() pin above. Sgr::empty() used to
        // `new Sgr()` on every call while the emulator seeds its pen from it
        // on every reset — the same allocation asymmetry, now closed by a
        // process-wide memoised singleton (Sgr is a fully readonly VO, so one
        // shared default instance is safe for every consumer). A regression
        // that re-instantiates per call jumps this census from 1 to N and
        // reddens here.
        $distinct = new SplObjectStorage();
        for ($i = 0; $i < 500; $i++) {
            $distinct->attach(Sgr::empty());
        }

        $this->assertSame(1, $distinct->count(), 'Sgr::empty() must hand out one shared immutable pen');
    }

    public function testColorHeavySequenceConstructsExactlyOneSgr(): void
    {
        // Structural counter pin (finding 030): a color-heavy
        // `CSI 1;4;7;38;5;196;48;5;21m` walk must allocate EXACTLY one Sgr,
        // not a throwaway pen per matched parameter. applyParams accumulates
        // onto plain pen fields and constructs once at the end; the ledger
        // census proves it. The singleton is warmed first so its lazy
        // construction is outside the measured window.
        Sgr::empty();
        Sgr::resetConstructionCount();

        $sgr = Sgr::applyParams([1, 4, 7, 38, 5, 196, 48, 5, 21]);

        $this->assertSame(1, Sgr::constructionCount(), 'one SGR sequence must build exactly one pen');
        // Liveness: the single pen must actually carry the whole sequence,
        // else the assertion above would pass on a walk that built nothing.
        $this->assertTrue($sgr->bold);
        $this->assertTrue($sgr->underline);
        $this->assertTrue($sgr->reverse);
        $this->assertTrue(Color::equalsOrBothNull(Color::indexed256(196), $sgr->foreground), 'fg 38;5;196');
        $this->assertTrue(Color::equalsOrBothNull(Color::indexed256(21), $sgr->background), 'bg 48;5;21');
    }

    public function testSgrResetAndThreadedPenEachConstructExactlyOneSgr(): void
    {
        // The reset arm (SGR 0) and the threaded-pen form both fold onto the
        // same single construction: seeding from the memoised empty() or from
        // a carried $current adds no pen, and the walk builds one at the end.
        Sgr::empty();

        Sgr::resetConstructionCount();
        $reset = Sgr::applyParams([0]);
        $this->assertSame(1, Sgr::constructionCount(), 'a bare reset builds one pen');
        $this->assertTrue($reset->equals(Sgr::empty()));

        $current = Sgr::empty()->withBold(true)->withBackground(Color::indexed16(1));
        Sgr::resetConstructionCount();
        $threaded = Sgr::applyParams([3, 7], $current);
        $this->assertSame(1, Sgr::constructionCount(), 'threading an existing pen adds no intermediate');
        $this->assertTrue($threaded->bold, 'carried bold survives the walk');
        $this->assertTrue($threaded->italic);
        $this->assertTrue($threaded->reverse);
        $this->assertTrue(Color::equalsOrBothNull(Color::indexed16(1), $threaded->background), 'carried bg survives');
    }

    // ─── Theme::rgb() base-16 memo (SV-36) ───

    public function testLowIndexRgbQueriesBuildZeroArrays(): void
    {
        // Allocation pin: rgb() over the base-16 block must serve a
        // process-lifetime memo of decoded triples, so 1000 low-index
        // queries build zero arrays — the only settled growth is the list
        // of references itself. Pre-memo, each query rebuilt the 16-entry
        // base literal, unioned a fresh 256-entry palette and returned a
        // new triple; 1000 held triples blow through the ceiling.
        for ($i = 0; $i < 16; $i++) {
            Theme::rgb($i);
        }

        $settledWarm = $this->settledUsage();
        $held = [];
        for ($n = 0; $n < 1000; $n++) {
            $held[] = Theme::rgb($n % 16);
        }

        $growth = $this->settledUsage() - $settledWarm;
        $this->assertLessThan(
            self::RGB_MEMO_CEILING_BYTES,
            $growth,
            "1000 low-index rgb() queries grew the settled heap by {$growth} bytes — the base triples must be memoised",
        );

        // Liveness: the pin collected real answers, not an empty loop.
        $this->assertSame([0, 0, 0], $held[0]);
        $this->assertSame([128, 0, 0], $held[1]);
        $this->assertSame([192, 192, 192], $held[7]);
        $this->assertSame([255, 255, 255], $held[15]);

        // COW guard: a caller write separates from the cache, never corrupts it.
        $held[2][0] = 999;
        $this->assertSame([0, 128, 0], Theme::rgb(2), 'caller mutation must not reach the memo');
    }

    // ─── Bulk-erase dirty-write census (VT-PERF-003, sugar-vterm-STEP-30) ───

    public function testFillRectIsOneDirtyWriteForTheWholeRectangle(): void
    {
        // The op-counter pin: a 100-cell rect extends the dirty box ONCE,
        // while put() still counts one extension per cell. The pre-STEP-30
        // walk dirtied rows*cols times for the same work.
        Buffer::resetDirtyWriteCount();
        $buffer = new Buffer(10, 10);
        $buffer->fillRect(0, 9, 0, 9, Cell::empty());
        $this->assertSame(1, Buffer::dirtyWriteCount(), 'one rect is ONE dirty-box extension');

        $buffer->put(5, 5, new Cell(grapheme: 'x'));
        $this->assertSame(2, Buffer::dirtyWriteCount(), 'put() remains one dirty write per cell');
    }

    /**
     * Feed content, home the cursor, zero the census, then run one erase
     * sequence through either façade and read the dirty-write count back.
     *
     * @param Terminal|RendererTerminal $terminal
     */
    private function dirtyWritesForErase(object $terminal, string $sequence): int
    {
        $terminal->feed(str_repeat("abcdefghij\r\n", 4) . 'abcdefghij');
        $terminal->feed("\x1b[3;4H"); // row 2, col 3 — mid-grid, mid-row
        Buffer::resetDirtyWriteCount();
        $terminal->feed($sequence);

        return Buffer::dirtyWriteCount();
    }

    public function testRendererEraseModesExtendTheDirtyBoxOncePerSpan(): void
    {
        // ED(0/1) = widened cursor-row span + full-width block = 2 spans;
        // EL(0/1/2) = one row span = 1; ED 2 = the Buffer::withCleared() mint —
        // zero extensions on the swapped-in pristine grid (pre-existing arm).
        $expected = [
            "\x1b[K" => 1,
            "\x1b[1K" => 1,
            "\x1b[2K" => 1,
            "\x1b[0J" => 2,
            "\x1b[1J" => 2,
            "\x1b[2J" => 0,
        ];
        foreach ($expected as $sequence => $count) {
            $terminal = RendererTerminal::new(10, 5);
            $this->assertSame($count, $this->dirtyWritesForErase($terminal, $sequence), "renderer {$sequence}");
        }
    }

    public function testEmulatorEraseModesExtendTheDirtyBoxOncePerSpan(): void
    {
        // Same span census through the emulator's EraseHandler. ED 2 differs
        // from the renderer by design: this engine erases in place via one
        // full-grid rect (1 extension) instead of minting a fresh Buffer.
        $expected = [
            "\x1b[K" => 1,
            "\x1b[1K" => 1,
            "\x1b[2K" => 1,
            "\x1b[0J" => 2,
            "\x1b[1J" => 2,
            "\x1b[2J" => 1,
        ];
        foreach ($expected as $sequence => $count) {
            $terminal = Terminal::new(10, 5);
            $this->assertSame($count, $this->dirtyWritesForErase($terminal, $sequence), "emulator {$sequence}");
        }
    }

    public function testDchIchShiftsStayPerCellWhileTheBlankRunIsOneRect(): void
    {
        // The pair-atomic shift still moves live cells per-cell (the
        // widening logic reads them); the uniform blank run behind it lands
        // as ONE fillRect. DCH 3 from col 3 on a 10-wide row: 4 shift puts
        // + 1 rect = 5; ICH 3: 4 shift puts + 1 rect = 5 (pre-STEP-30 both
        // were 10 dirty writes). Identical census on both engines.
        foreach ([RendererTerminal::class, Terminal::class] as $facade) {
            foreach (["\x1b[3P" => 5, "\x1b[3@" => 5] as $sequence => $count) {
                $terminal = $facade::new(10, 5);
                $this->assertSame(
                    $count,
                    $this->dirtyWritesForErase($terminal, $sequence),
                    "{$facade} {$sequence}: live moves per-cell, blank run one rect"
                );
            }
        }
    }

    public function testCopyAndRowDetachAtTheCallerViaCopyOnWrite(): void
    {
        // Buffer::copy()/row() hand out the grid by value: PHP separates on
        // write and Cell is readonly, so a per-cell identity closure over
        // the whole grid buys nothing.  This is the COW semantics pin —
        // caller-side writes must never reach the grid, and later grid
        // writes must never reach an earlier copy.
        $buffer = new Buffer(4, 2);
        $buffer->put(0, 0, new Cell(grapheme: 'A'));

        $copy = $buffer->copy();
        $row = $buffer->row(0);
        $row[1] = new Cell(grapheme: 'Z');
        $copy[1][0] = new Cell(grapheme: 'Z');
        $copy[0][] = Cell::empty();

        $this->assertSame(' ', $buffer->cell(0, 1)->grapheme, 'caller write must not reach the grid');
        $this->assertSame(4, count($buffer->row(0)), 'grid rows must not grow from a copied row');

        $buffer->put(0, 1, new Cell(grapheme: 'B'));
        $this->assertSame(' ', $copy[0][1]->grapheme, 'grid write after the copy must not reach it');
    }

    public function testRowHonoursTheCellBoundsPolicy(): void
    {
        $buffer = new Buffer(3, 2);

        foreach ([-1, 2, 7] as $y) {
            $oob = $buffer->row($y);
            $this->assertSame(3, count($oob), "out-of-range row {$y} returns a full empty row");
            foreach ($oob as $cell) {
                $this->assertSame(' ', $cell->grapheme);
            }
        }
    }

    public function testWrittenCellsDoNotAccumulateAcrossRepeatedFeedOfTheSameStream(): void
    {
        // The exact per-cell object census, re-measured every cycle: one
        // shared singleton + exactly the printed cells. Feeding the same
        // stream 80 times must NOT raise the count — overwritten cells are
        // dropped on the floor, and the singleton keeps the blanks at one.
        $stream = "\x1b[2;3H" . str_repeat('x', 60) . "\x1b[3;1H" . '你好 world';

        $terminal = Terminal::new(320, 120);
        $baseline = null;

        for ($cycle = 0; $cycle < 80; $cycle++) {
            $terminal->feed($stream);
            $distinct = $this->distinctLiveCells($this->flattenCells($terminal->screen()));
            if ($baseline === null) {
                $baseline = $distinct;
            }
            $this->assertSame($baseline, $distinct, "cycle {$cycle}: written-cell census must not drift");
            $terminal->resize(320, 120);
        }
    }

    public function testUnifiedGridStaysExactlyColsTimesRowsAcrossClearAndResizeChurn(): void
    {
        // The retired CellGrid pinned this census through per-slot object
        // identity; the unified Buffer shares the empty() singleton, so the
        // same no-slack guarantee is asserted structurally: every cycle —
        // resize round-trips AND clear re-allocation — exposes exactly
        // rows arrays of exactly cols cells, never rows×cols plus retained
        // geometry from the discarded shape.
        $grid = new Buffer(160, 50);
        $this->assertSameGridSize($grid);

        for ($i = 0; $i < 80; $i++) {
            $grid = $grid->withSize(161, 51)->withSize(160, 50);
            $grid = $grid->withCleared();
            $this->assertSameGridSize($grid, "cycle {$i}");
        }
    }

    private function assertSameGridSize(Buffer $grid, string $context = 'initial'): void
    {
        $copy = $grid->copy();
        $this->assertCount(50, $copy, "{$context}: exactly rows row arrays");
        foreach ($copy as $row => $cells) {
            $this->assertCount(160, $cells, "{$context}: row {$row} has exactly cols cells");
        }
    }

    public function testDirtyRegionBoundsStayInsideGridAcrossChurn(): void
    {
        $grid = new Buffer(160, 50);
        $handler = new HandlerAdapter(
            new CsiHandlerImpl($grid, new Cursor(), new Theme()),
            new PenForwardingOscHandler(),
        );
        $parser = new Parser($handler, maxStringBuffer: 65536);

        for ($i = 0; $i < 150; $i++) {
            $row = $i % 50;
            $col = $i % 160;
            $parser->feed("\x1b[" . ($row + 1) . ';' . ($col + 1) . 'H' . 'z');
            $dirty = $grid->dirtyRegion();
            // The sentinel values (min=PHP_INT_MAX, max=-1) would satisfy a
            // bare `0 <= x < rows` check forever; pin them to real, written
            // bounds so the test can't pass on an empty grid.
            $this->assertNotSame(PHP_INT_MAX, $dirty['minRow'], 'dirty region must open after a write');
            $this->assertNotSame(PHP_INT_MAX, $dirty['minCol'], 'dirty region must open after a write');
            $this->assertLessThanOrEqual($row, $dirty['minRow']);
            $this->assertGreaterThanOrEqual($row, $dirty['maxRow']);
            $this->assertLessThan(50, $dirty['maxRow'], 'dirty region must never exceed the grid');
            $this->assertGreaterThanOrEqual(0, $dirty['minCol']);
            $this->assertLessThan(160, $dirty['maxCol'], 'dirty region must never exceed the grid');
            $this->assertSame('z', $grid->cell($row, $col)->char, 'the dispatched write must land in the grid');
        }
    }

    // ─── Scrollback ring: bounded occupancy regardless of push volume ───

    public function testScrollbackRingOccupancyStaysPinnedAtMaxSize(): void
    {
        $maxSize = 500;
        $scrollback = new Scrollback($maxSize);
        $row = array_fill(0, 80, Cell::empty());

        $this->assertSame(0, $scrollback->count());
        $this->assertSame($maxSize, $scrollback->maxSize());

        for ($i = 0; $i < $maxSize; $i++) {
            $scrollback->push($row);
            $this->assertSame($i + 1, $scrollback->count(), 'ring fills one-for-one before saturation');
        }

        $settledFull = $this->settledUsage();

        // Another 4 * maxSize pushes past saturation: occupancy must stay
        // pinned at maxSize and the settled heap must not move (the ring
        // overwrites in place, it never appends).
        for ($i = 0; $i < $maxSize * 4; $i++) {
            $scrollback->push($row);
            $this->assertSame($maxSize, $scrollback->count());
        }

        $this->assertLessThan(
            self::GROWTH_CEILING_BYTES,
            $this->settledUsage() - $settledFull,
            'saturated ring must reuse slots; live heap must not climb with push volume',
        );

        // Content identity: oldest survives at offset 0 until displaced, and
        // every slot is still one shared empty-cell row (singleton census).
        $distinct = new SplObjectStorage();
        foreach ($scrollback->all() as $scrolledRow) {
            foreach ($scrolledRow as $cell) {
                $distinct->attach($cell);
            }
        }
        $this->assertSame(1, $distinct->count(), 'ring slots must not clone the shared empty cell');
    }

    public function testTerminalScrollCycleKeepsScrollbackRingBounded(): void
    {
        $scrollbackSize = 300;
        $terminal = Terminal::new(80, 24, $scrollbackSize);
        $settledWarm = null;

        // 1200 feed/scroll cycles of one line each, on a terminal whose
        // scrollback holds 300 rows: 4x oversupply, so the ring is deep in
        // overwrite territory for the measured phase.
        for ($cycle = 0; $cycle < 1200; $cycle++) {
            $terminal->feed("cycle line {$cycle}\r\n");
            if ($cycle === 400) {
                $settledWarm = $this->settledUsage();
                $this->assertSame($scrollbackSize, $terminal->screen()->scrollback()?->count());
            }
        }

        $this->assertSame($scrollbackSize, $terminal->screen()->scrollback()?->count(), 'ring stayed pinned at maxSize');
        $this->assertLessThan(
            self::GROWTH_CEILING_BYTES,
            $this->settledUsage() - (int) $settledWarm,
            'scroll churn must not grow the heap beyond a ring of maxSize rows',
        );
    }

    // ─── Heap boundedness: resize/feed/snapshot churn ───

    public function testBufferResizeRoundTripCycleDoesNotGrowHeap(): void
    {
        $buffer = new Buffer(320, 120);
        $buffer->put(10, 10, new Cell(grapheme: 'A'));

        // Warm the allocator first: identical-shape allocations land on
        // recycled chunks, so the cold-start cost is excluded from the
        // measurement and what remains is only *retained* memory.
        for ($i = 0; $i < 40; $i++) {
            $buffer = $buffer->withSize(321, 121)->withSize(320, 120);
        }
        $settledWarm = $this->settledUsage();
        $peakWarm = $this->capturePeakBaseline();

        for ($i = 0; $i < 150; $i++) {
            $buffer = $buffer->withSize(321, 121)->withSize(320, 120);
        }

        $this->assertSame(320, $buffer->cols);
        $this->assertSame(120, $buffer->rows);
        $this->assertSame('A', $buffer->cell(10, 10)->grapheme, 'resize round-trip must preserve content');
        $this->assertNoGrowth($settledWarm, $peakWarm);
    }

    public function testTerminalResizeFeedCycleDoesNotGrowHeap(): void
    {
        // The hostile-environment shape named in the brief: resize to
        // 320x120, feed a deterministic SGR/CSI/UTF-8 stream, snapshot,
        // repeat 100x+ — with alt-screen enter/leave folded in because it
        // allocates a whole fresh Buffer per cycle (DEC 1049), which is the
        // single largest per-cycle allocation in the lib.
        $stream = "\x1b[1;31mred \x1b[0m日本 \x1b[2J\x1b[10;20Hx\x1b]0;t\x07\x1b[?1049h\x1b[?1049l";
        $terminal = Terminal::new(80, 24);

        for ($i = 0; $i < 5; $i++) {
            $terminal->resize(320, 120);
            $terminal->feed($stream);
            $terminal->screen();
            $terminal->resize(80, 24);
            $terminal->feed($stream);
            $terminal->screen();
        }
        $settledWarm = $this->settledUsage();
        $peakWarm = $this->capturePeakBaseline();

        for ($i = 0; $i < 100; $i++) {
            $terminal->resize(320, 120);
            $terminal->feed($stream);
            $screen = $terminal->screen();
            $terminal->resize(80, 24);
            $terminal->feed($stream);
            $screen = $terminal->screen();
            unset($screen);
        }

        $this->assertSame(80, $terminal->screen()->cols);
        $this->assertNoGrowth($settledWarm, $peakWarm);
    }

    public function testWideCharacterReflowDuringResizeDoesNotAccumulateCells(): void
    {
        // CJK + emoji + combining marks, resized down and up so wide cells
        // are repeatedly split/dropped/re-created. Every cycle homes the
        // cursor first, so writes land in the same region each time: the
        // census is then an exact invariant, not a saturation curve.
        $utf8 = "日本語テキスト \u{1F600} e\u{0301} \u{1F1EF}\u{1F1F5} üö";
        $stream = "\x1b[H" . $utf8;
        $terminal = Terminal::new(320, 120);
        $settledSteady = null;
        $censusAt320 = null;

        for ($cycle = 0; $cycle < 100; $cycle++) {
            $terminal->feed($stream);
            $terminal->resize(160, 60);   // drop half the grid, reflow wide cells
            $terminal->feed($stream);
            $terminal->resize(320, 120);  // widen back, empty slots return
            $terminal->feed($stream);

            $cells = $this->flattenCells($terminal->screen());
            $this->assertCount(320 * 120, $cells, 'grid stayed exactly cols*rows');
            $census = $this->distinctLiveCells($cells);
            if ($censusAt320 === null) {
                $censusAt320 = $census;
            } else {
                $this->assertSame($censusAt320, $census, "cycle {$cycle}: wide-cell churn must not grow the live census");
            }

            if ($cycle === 50) {
                $settledSteady = $this->settledUsage();
            }
        }

        $this->assertLessThan(
            self::GROWTH_CEILING_BYTES,
            $this->settledUsage() - (int) $settledSteady,
            'wide-character reflow churn must not grow the settled heap',
        );
    }

    public function testScreenSnapshotChurnDropsPreviousSnapshotsCleanly(): void
    {
        // 500 back-to-back screen() snapshots, each dropped by reassignment
        // without a reset in between: Screen/Buffer are value-copied per
        // snapshot, so a leaked self-reference would grow linearly here.
        $buffer = new Buffer(320, 120);
        $buffer->put(0, 0, new Cell(grapheme: 'x'));
        $screen = Screen::fromBuffer($buffer);
        for ($i = 0; $i < 25; $i++) {
            $screen = Screen::fromBuffer($buffer);
        }
        $settledWarm = $this->settledUsage();
        $peakWarm = $this->capturePeakBaseline();

        for ($i = 0; $i < 500; $i++) {
            $screen = Screen::fromBuffer($buffer);
        }
        $this->assertSame('x', $screen->cell(0, 0)->grapheme);
        $this->assertSame(120, iterator_count($screen->lines()));
        $this->assertNoGrowth($settledWarm, $peakWarm);
    }

    public function testScreenDiffCycleDoesNotAccumulateChanges(): void
    {
        $buffer = new Buffer(120, 60);
        $settledWarm = null;
        $peakWarm = 0;

        for ($cycle = 0; $cycle < 60; $cycle++) {
            $before = Screen::fromBuffer($buffer);
            $buffer->put($cycle % 60, $cycle % 120, new Cell(grapheme: 'q'));
            $after = Screen::fromBuffer($buffer);
            $changes = $before->diff($after);
            $this->assertLessThanOrEqual(1, count($changes), 'one write diffs to at most one cell change');
            unset($before, $after, $changes);
            if ($cycle === 30) {
                $settledWarm = $this->settledUsage();
                $peakWarm = $this->capturePeakBaseline();
            }
        }

        $this->assertNoGrowth((int) $settledWarm, $peakWarm);
    }

    public function testParserFeedResetCycleDoesNotGrowHeap(): void
    {
        // Parser exposes feed()/flush()/reset() but no resize — resize lives
        // on Buffer and is exercised through the terminal tests
        // above, so the parser half of the cycle is feed()+reset(). The
        // handler discards dispatches on purpose: a DebugHandler $log grows
        // with input volume (legitimately) and would measure the fixture,
        // not the parser's internal buffers (params, stringBuffer,
        // utf8Buffer), which is what reset() must reclaim.
        $parser = new Parser($handler = new NullHandler(), maxStringBuffer: 65536);
        $stream = "\x1b[38;2;12;34;56;48;49;50m \x1b]8;;https://example.test/a\x07"
            . "\x1b[1;2;3;4H 日本 e\u{0301} \x1b[?25l\x1b[?25h";

        for ($i = 0; $i < 200; $i++) {
            $parser->feed($stream);
            $parser->reset();
        }
        $settledWarm = $this->settledUsage();
        $peakWarm = $this->capturePeakBaseline();

        for ($i = 0; $i < 2000; $i++) {
            $parser->feed($stream);
            $parser->reset();
        }

        // Liveness guard: the churn must have actually dispatched — an idle
        // parser (state-machine regression) would keep the heap flat too.
        $this->assertGreaterThan(2000, $handler->dispatches, 'parser must keep dispatching across reset()');
        $this->assertSame(State::Ground, $parser->currentState(), 'reset() must return the parser to ground');
        // The parser holds no grid, so both ceilings are comfortably clear by
        // its 64 KiB-capped internal buffers; this asserts flatness on both.
        $this->assertNoGrowth($settledWarm, $peakWarm);
    }

    public function testUnterminatedSequencesDoNotGrowParserAcrossResets(): void
    {
        // Hostile input on purpose: truncated OSC/DCS (no terminator),
        // partial UTF-8, a CSI at the 32-param cap. flush() + reset() must
        // reclaim the in-flight string buffer every cycle — this is the
        // exact pattern where a missing clear() would smear a growing
        // stringBuffer across thousands of cycles.
        $hostile = "\x1b]0;unterminated title"
            . "\x1bP0;1qDCS-payload-no-st"
            . "\xC3"                                   // lead byte of a 2-byte rune, cut off
            . "\x1b[1;2;3;4;5;6;7;8;9;10;11;12;13;14;15;16;17;18;19;20"
            . ';21;22;23;24;25;26;27;28;29;30;31;32;33;34;35;36;37;38;39;40;41;42m';

        $parser = new Parser($handler = new NullHandler(), maxStringBuffer: 65536);
        $settledWarm = null;
        $peakWarm = 0;

        for ($i = 0; $i < 5000; $i++) {
            $parser->feed($hostile);
            $parser->flush();
            $parser->reset();
            if ($i === 500) {
                $settledWarm = $this->settledUsage();
                $peakWarm = $this->capturePeakBaseline();
            }
        }

        $this->assertGreaterThan(5000, $handler->dispatches, 'hostile input must still drive dispatches');
        $this->assertSame(State::Ground, $parser->currentState());
        // 5000 cycles of hostile truncated sequences must not grow either the
        // settled footprint or the peak working set (the 64 KiB string-buffer
        // cap bounds the worst in-flight transient well under the peak ceiling).
        $this->assertNoGrowth((int) $settledWarm, $peakWarm);
    }

    public function testRendererTerminalGridAndSnapshotChurnDoesNotGrowHeap(): void
    {
        // The second pipeline ({@see RendererTerminal}, vcr renderer path)
        // owns the shared Buffer + a Snapshot per frame. 300 feed/snapshot
        // cycles at 160x50 — with snapshots dropped each cycle.
        $terminal = RendererTerminal::new(160, 50);
        $stream = "\x1b[1;1Hhello 日本 \x1b[2J\x1b[10;20Hx";

        for ($i = 0; $i < 20; $i++) {
            $terminal->feed($stream);
            $this->assertSame(160, $terminal->snapshot()->grid->cols);
        }
        $settledWarm = $this->settledUsage();
        $peakWarm = $this->capturePeakBaseline();

        for ($i = 0; $i < 300; $i++) {
            $terminal->feed($stream);
            $snap = $terminal->snapshot();
            unset($snap);
        }

        $this->assertSame(160, $terminal->grid()->cols);
        $this->assertSame(50, $terminal->grid()->rows);
        $this->assertNoGrowth($settledWarm, $peakWarm);
    }

    // ─── Helpers ──────────────────────────────────────────────────────────

    /**
     * Settled live-heap size: run cycle collection and give the allocator's
     * remote caches back, so the number reflects *retained* memory rather
     * than recycling-pending bookkeeping. Immune to other processes on a
     * shared runner — this is the zend EMALLOC live bytes of *this* process.
     */
    private function settledUsage(): int
    {
        gc_collect_cycles();
        if (function_exists('gc_mem_caches')) {
            gc_mem_caches();
        }

        return memory_get_usage();
    }

    /**
     * @return list<Cell>
     */
    private function flattenCells(Screen $screen): array
    {
        $out = [];
        for ($r = 0; $r < $screen->rows; $r++) {
            for ($c = 0; $c < $screen->cols; $c++) {
                $out[] = $screen->cell($r, $c);
            }
        }

        return $out;
    }

    /**
     * Count distinct live objects among the given cells — the allocation
     * census the brief asks for, expressed as a number rather than bytes.
     *
     * @param list<Cell|RendererCell> $cells
     */
    private function distinctLiveCells(array $cells): int
    {
        $ids = [];
        foreach ($cells as $cell) {
            $ids[spl_object_id($cell)] = true;
        }

        return count($ids);
    }

    /**
     * Reset the process-monotone peak high-water mark and return the current
     * usage as this test's peak baseline. Without the reset, an earlier test
     * in the same PHPUnit process can leave the high-water mark above
     * anything this test allocates, making the peak assertion read 0 and pass
     * vacuously; resetting scopes it to the test's own transients.
     */
    private function capturePeakBaseline(): int
    {
        memory_reset_peak_usage();

        return memory_get_peak_usage();
    }

    private function assertNoGrowth(int $settledWarm, int $peakWarm): void
    {
        $settledNow = $this->settledUsage();
        $this->assertLessThan(
            self::GROWTH_CEILING_BYTES,
            $settledNow - $settledWarm,
            "settled heap grew " . ($settledNow - $settledWarm) . ' bytes across churn',
        );
        $this->assertLessThan(
            self::PEAK_CEILING_BYTES,
            memory_get_peak_usage() - $peakWarm,
            'peak working set climbed during churn — allocation outran release beyond one transient grid',
        );
    }
}
