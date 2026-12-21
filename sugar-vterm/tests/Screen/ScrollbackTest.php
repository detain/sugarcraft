<?php

declare(strict_types=1);

namespace SugarCraft\Vterm\Tests\Screen;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Vterm\Cell;
use SugarCraft\Vterm\Screen\Scrollback;
use SugarCraft\Vterm\Terminal\Terminal;

final class ScrollbackTest extends TestCase
{
    /**
     * Write 1100 lines into a 24-row screen and verify that lines
     * from the initial screen fill are accessible in scrollback.
     *
     * A 24-row screen fills at row 23. Each subsequent newline triggers
     * a scroll and pushes the top row to scrollback.
     *
     * After 1100 lines:
     * - 23 lines fill the screen (no scroll yet)
     * - 1077 subsequent newlines each trigger one scroll
     * - scrollback is 1000 lines; first 77 entries are overwritten
     * - the 1000 retained entries are lines 77-1076, accessible at
     *   scrollback positions 0-999
     */
    public function testScrollbackStoresScrolledLinesAfter1100Lines(): void
    {
        $term = Terminal::create(cols: 80, rows: 24);

        // Write 1100 lines of text. Use \r\n to ensure each line starts at col 0.
        for ($line = 0; $line < 1100; $line++) {
            $text = sprintf('line%04d', $line);
            $term->feed($text);
            $term->feed("\r\n");
        }

        $sb = $term->screen()->scrollback();
        $this->assertNotNull($sb);

        // Count should be at max since we pushed 1077 rows into a 1000-line buffer
        $this->assertSame(1000, $sb->count());

        // After wrapping, the first retained entries start at line 77.
        // Verify a few entries in the middle (e.g., lines 500-505).
        for ($i = 0; $i < 6; $i++) {
            $lineNum = 500 + $i;
            $expectedText = sprintf('line%04d', $lineNum);
            $offset = $lineNum - 77; // offset 0 = line 77, offset 423 = line 500
            $row = $sb->at($offset);
            $this->assertNotNull($row, "scrollback at offset $offset should not be null (line $lineNum)");
            $actual = $this->rowToString($row);
            $this->assertSame(
                str_pad($expectedText, 80, ' '),
                $actual,
                "scrollback at offset $offset: expected '$expectedText', got '$actual' (line $lineNum)",
            );
        }

        // Also verify the oldest retained entry (line 77) is at offset 0
        $row = $sb->at(0);
        $this->assertNotNull($row);
        $actual = $this->rowToString($row);
        $expectedText = sprintf('line%04d', 77);
        $this->assertSame(
            str_pad($expectedText, 80, ' '),
            $actual,
            "scrollback at offset 0: expected '$expectedText', got '$actual'",
        );
    }

    public function testScrollbackEmptyByDefault(): void
    {
        $term = Terminal::create();
        $sb = $term->screen()->scrollback();
        $this->assertNotNull($sb);
        $this->assertSame(0, $sb->count());
    }

    public function testScrollbackPushAndRetrieve(): void
    {
        $sb = new Scrollback(5);

        $row0 = $this->makeRow('AAA');
        $row1 = $this->makeRow('BBB');
        $row2 = $this->makeRow('CCC');

        $sb->push($row0);
        $this->assertSame(1, $sb->count());

        $sb->push($row1);
        $this->assertSame(2, $sb->count());

        $sb->push($row2);
        $this->assertSame(3, $sb->count());

        $this->assertSame('AAA', $this->rowToString($sb->at(0)));
        $this->assertSame('BBB', $this->rowToString($sb->at(1)));
        $this->assertSame('CCC', $this->rowToString($sb->at(2)));
    }

    public function testScrollbackRingBufferOverwrite(): void
    {
        $sb = new Scrollback(3);

        $sb->push($this->makeRow('AAA'));
        $sb->push($this->makeRow('BBB'));
        $sb->push($this->makeRow('CCC'));

        // Buffer is now full: [AAA, BBB, CCC], head=0, tail=0, count=3
        $this->assertSame(3, $sb->count());

        // Push a new row — oldest (AAA) is overwritten
        $sb->push($this->makeRow('DDD'));

        // count stays at maxSize (can't exceed 3), head=1, tail=1
        $this->assertSame(3, $sb->count());

        // AAA is gone; BBB is now at index 0 (oldest), then CCC, then DDD
        $this->assertSame('BBB', $this->rowToString($sb->at(0)));
        $this->assertSame('CCC', $this->rowToString($sb->at(1)));
        $this->assertSame('DDD', $this->rowToString($sb->at(2)));
        $this->assertNull($sb->at(3));
    }

    public function testScrollbackAllReturnsOldestToNewest(): void
    {
        $sb = new Scrollback(100);
        for ($i = 0; $i < 5; $i++) {
            $sb->push($this->makeRow(sprintf('L%02d', $i)));
        }

        $all = iterator_to_array($sb->all());
        $this->assertCount(5, $all);
        $this->assertSame('L00', $this->rowToString($all[0]));
        $this->assertSame('L04', $this->rowToString($all[4]));
    }

    public function testScrollbackAllAfterWrap(): void
    {
        $sb = new Scrollback(3);
        for ($i = 0; $i < 5; $i++) {
            $sb->push($this->makeRow(sprintf('L%02d', $i)));
        }

        // Only last 3 entries retained: L02, L03, L04
        $all = iterator_to_array($sb->all());
        $this->assertCount(3, $all);
        $this->assertSame('L02', $this->rowToString($all[0]));
        $this->assertSame('L03', $this->rowToString($all[1]));
        $this->assertSame('L04', $this->rowToString($all[2]));
    }

    public function testScrollbackMaxSize(): void
    {
        $sb = new Scrollback(500);
        $this->assertSame(500, $sb->maxSize());
        $this->assertSame(0, $sb->count());
    }

    public function testTerminalWithScrollbackSize(): void
    {
        $term = Terminal::create(cols: 80, rows: 24);
        $term = $term->withScrollbackSize(500);

        // Verify scrollback was replaced with new size
        $sb = $term->screen()->scrollback();
        $this->assertNotNull($sb);
        $this->assertSame(500, $sb->maxSize());
    }

    /**
     * Truth pin for the {@see Terminal::withScrollbackSize()} docblock: the
     * swap installs a FRESH ring of the requested capacity, but the rows
     * already scrolled out are carried over into it (a grow keeps
     * everything). The original terminal keeps its own ring untouched.
     */
    public function testWithScrollbackSizeCarriesRecentHistory(): void
    {
        $term = Terminal::create(cols: 10, rows: 4);
        for ($n = 1; $n <= 6; $n++) {
            $term->feed(sprintf('L%02d', $n) . "\r\n");
        }
        // Rows L01-L03 scrolled off the 4-row screen into the default ring.
        $this->assertSame(3, $term->screen()->scrollback()?->count() ?? -1);

        $grown = $term->withScrollbackSize(500);

        $this->assertSame(500, $grown->screen()->scrollback()?->maxSize() ?? -1);
        $ring = $grown->screen()->scrollback();
        $this->assertSame(3, $ring->count(), 'the swapped ring carries the scrolled-off rows');
        $this->assertSame(str_pad('L01', 10), $this->rowToString($ring->at(0)), 'carry-over preserves oldest→newest order');
        $this->assertSame(str_pad('L03', 10), $this->rowToString($ring->at(2)));
        $this->assertNull($ring->at(3));
        $this->assertSame(3, $term->screen()->scrollback()->count(), 'the original terminal keeps its ring');
    }

    /**
     * The named acceptance pin: fill a 2000-row ring, shrink to 500 ⇒ the
     * 500 most-recent rows survive, and they are exactly the tail of the
     * old ring (the OLDEST rows are what the shrink drops).
     */
    public function testWithScrollbackSizeShrinkKeepsMostRecentRows(): void
    {
        $term = Terminal::new(cols: 10, rows: 4, scrollbackSize: 2000);
        for ($n = 1; $n <= 2100; $n++) {
            $term->feed(sprintf('L%04d', $n) . "\r\n");
        }
        $old = $term->screen()->scrollback();
        $this->assertSame(2000, $old->count(), 'ring is full before the shrink');

        $shrunk = $term->withScrollbackSize(500);
        $ring = $shrunk->screen()->scrollback();

        $this->assertSame(500, $ring->maxSize());
        $this->assertSame(500, $ring->count(), 'shrink keeps the most recent min(old, new) rows');
        // Surviving window = old ring's last 500 entries, order intact.
        for ($i = 0; $i < 500; $i++) {
            $this->assertSame(
                $this->rowToString($old->at(1500 + $i)),
                $this->rowToString($ring->at($i)),
                "survived row $i must equal old-ring row " . (1500 + $i),
            );
        }
        $this->assertSame(2000, $term->screen()->scrollback()->count(), 'the original terminal keeps its full ring');
    }

    /**
     * Shrink edge: capacity 1 collapses the carry-over to the single
     * newest row — the same "keep only the newest" law a full ring of
     * capacity 1 enforces at push time.
     */
    public function testWithScrollbackSizeShrinkToOneKeepsNewestRow(): void
    {
        $term = Terminal::create(cols: 10, rows: 4);
        for ($n = 1; $n <= 6; $n++) {
            $term->feed(sprintf('L%02d', $n) . "\r\n");
        }

        $shrunk = $term->withScrollbackSize(1);
        $ring = $shrunk->screen()->scrollback();

        $this->assertSame(1, $ring->count());
        $this->assertSame(str_pad('L03', 10), $this->rowToString($ring->at(0)), 'only the newest scrolled-off row survives');
    }

    public function testTerminalWithScrollbackSizeThrowsOnZero(): void
    {
        $term = Terminal::create();
        $this->expectException(\InvalidArgumentException::class);
        $term->withScrollbackSize(0);
    }

    /**
     * Bounds guard (ledger #113): capacity is the ring's modulo base at
     * push()/all()/at() — `maxSize >= 1` must hold from construction, not
     * fail latently on first scroll. Throw (not clamp) mirrors the sibling
     * contract `Terminal::withScrollbackSize()` (`scrollbackSize must be >= 1`).
     */
    public function testConstructorRejectsZeroCapacity(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('maxSize must be >= 1');
        new Scrollback(0);
    }

    /**
     * A negative capacity used to leak `array_fill()`'s builtin ValueError
     * ("Argument #2 ($count) must be greater than or equal to 0") — wrong
     * class, wrong vocabulary. The guard replaces it with the semantic
     * InvalidArgumentException every other sugar-vterm bound throws.
     */
    #[DataProvider('invalidCapacities')]
    public function testConstructorRejectsNegativeCapacity(int $size): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Scrollback($size);
    }

    /** @return array<string, array{int}> */
    public static function invalidCapacities(): array
    {
        return [
            'minus one' => [-1],
            'minus five' => [-5],
        ];
    }

    /** Terminal::new() forwards its 3rd arg unguarded — the ctor guard must catch it. */
    public function testTerminalNewRejectsZeroScrollbackSize(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Terminal::new(80, 24, 0);
    }

    /** The direct constructor is the same unguarded entry point. */
    public function testTerminalConstructorRejectsZeroScrollbackSize(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Terminal(8, 3, 0);
    }

    /**
     * Boundary acceptance + ring-overwrite exactness at the smallest legal
     * capacity: modulo-by-1 makes every index 0, so pushes must collapse to
     * "keep only the newest row" rather than crash or grow unbounded.
     */
    public function testCapacityOneKeepsOnlyNewestRow(): void
    {
        $sb = new Scrollback(1);
        $this->assertSame(1, $sb->maxSize());

        $sb->push($this->makeRow('AAA'));
        $sb->push($this->makeRow('BBB'));
        $sb->push($this->makeRow('CCC'));

        $this->assertSame(1, $sb->count());
        $this->assertSame('CCC', $this->rowToString($sb->at(0)));
        $this->assertNull($sb->at(1));

        $all = iterator_to_array($sb->all());
        $this->assertCount(1, $all);
        $this->assertSame('CCC', $this->rowToString($all[0]));
    }

    public function testScrollbackSurvivesMultipleScreenSnapshots(): void
    {
        $term = Terminal::create(cols: 80, rows: 24);

        // Feed 100 lines
        for ($i = 0; $i < 100; $i++) {
            $term->feed("line$i\r\n");
        }

        // First screen snapshot
        $screen1 = $term->screen();
        $sb1 = $screen1->scrollback();
        $this->assertNotNull($sb1);
        $count1 = $sb1->count();

        // Feed 100 more lines
        for ($i = 100; $i < 200; $i++) {
            $term->feed("line$i\r\n");
        }

        // Second screen snapshot
        $screen2 = $term->screen();
        $sb2 = $screen2->scrollback();
        $this->assertNotNull($sb2);
        $count2 = $sb2->count();

        // Scrollback grew as more content was added
        $this->assertGreaterThanOrEqual($count1, $count2);
    }

    // ─── helpers ─────────────────────────────────────────────────────────────

    /** Build a 3-cell row with the given grapheme repeated in each cell. */
    /**
     * Build a one-line row of cells: `@param string $text` padded/truncated
     * to the fixture width. Typed for the push() contract (vterm-27).
     *
     * @return array<int, Cell>
     */
    private function makeRow(string $text): array
    {
        return [
            new Cell(grapheme: $text[0] ?? ' '),
            new Cell(grapheme: $text[1] ?? ' '),
            new Cell(grapheme: $text[2] ?? ' '),
        ];
    }

    /**
     * Convert a row (array<int, Cell>) to a string of graphemes.
     *
     * @param array<int, Cell>|null $row  (at() is nullable — a missing row renders as a sentinel below)
     */
    private function rowToString(?array $row): string
    {
        if ($row === null) {
            return '<missing>';
        }

        $s = '';
        foreach ($row as $cell) {
            $s .= $cell->grapheme;
        }
        return $s;
    }

    /**
     * vterm-27: `all()` is a lazy one-shot Generator.  These pins lock the
     * documented contract: the scan follows the live ring (a row pushed
     * mid-iteration is yielded — an eager array copy could not), a fresh
     * call re-scans from oldest to newest, and a consumed generator is
     * not rewindable.
     */
    public function testAllIsALazyLiveScanNotASnapshot(): void
    {
        $sb = new Scrollback(100);
        for ($i = 0; $i < 10; $i++) {
            $sb->push($this->makeRow(sprintf('L%02d', $i)));
        }

        $seen = 0;
        foreach ($sb->all() as $row) {
            $seen++;
            if ($seen === 1) {
                $sb->push($this->makeRow('L010'));
            }
        }

        $this->assertSame(11, $sb->count(), 'the mid-iteration push landed in the ring');
        $this->assertSame(11, $seen, 'a lazy scan sees the row an eager array copy could not');
        $this->assertSame(11, iterator_count($sb->all()), 'a fresh call re-scans the full ring');
    }

    public function testAllGeneratorIsOneShotPerCall(): void
    {
        $sb = new Scrollback(10);
        $sb->push($this->makeRow('AAA'));

        $iter = $sb->all();
        $this->assertSame('AAA', $this->rowToString($iter->current()));
        $iter->next();
        $this->assertFalse($iter->valid());

        $this->expectException(\Exception::class);
        $iter->rewind();
    }

    /**
     * sugar-vterm-029: construction cost must track use, not the
     * configured cap. A ring created at the MAX_SCROLLBACK ceiling holds
     * ZERO slot entries until rows are pushed (structural allocation pin;
     * the previous eager array_fill pre-allocated all million slots).
     */
    public function testConstructionAtMaxCeilingAllocatesNoSlotStorage(): void
    {
        $sb = new Scrollback(Terminal::MAX_SCROLLBACK);

        $slots = (new \ReflectionProperty(Scrollback::class, 'rows'))->getValue($sb);
        $this->assertSame([], $slots, 'a fresh ring holds no slots regardless of cap');
        $this->assertSame(Terminal::MAX_SCROLLBACK, $sb->maxSize(), 'the cap itself is unchanged');

        $sb->push($this->makeRow('AAA'));
        $sb->push($this->makeRow('BBB'));

        $slots = (new \ReflectionProperty(Scrollback::class, 'rows'))->getValue($sb);
        $this->assertCount(2, $slots, 'storage grows with occupancy only');
        $this->assertCount(2, iterator_to_array($sb->all()));
    }

    /**
     * sugar-vterm-029: clear() discards only the occupied span — the slot
     * array comes back empty (O(occupied), never a capacity-sized refill)
     * and the ring rewinds pristine so later pushes append from zero.
     */
    public function testClearDropsOnlyTheOccupiedSpan(): void
    {
        $sb = new Scrollback(500);
        for ($i = 0; $i < 3; $i++) {
            $sb->push($this->makeRow("ROW$i"));
        }
        $this->assertCount(3, (new \ReflectionProperty(Scrollback::class, 'rows'))->getValue($sb));

        $sb->clear();

        $this->assertSame([], (new \ReflectionProperty(Scrollback::class, 'rows'))->getValue($sb));
        $this->assertSame(0, $sb->count());
        $this->assertSame(500, $sb->maxSize(), 'the ring keeps its capacity across clear()');

        $sb->push($this->makeRow('NEW'));
        $this->assertSame('NEW', $this->rowToString($sb->at(0)), 'post-clear pushes append from the start');
    }
}
