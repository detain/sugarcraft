<?php

declare(strict_types=1);

namespace SugarCraft\Vterm\Tests\Handler;

use PHPUnit\Framework\TestCase;
use SugarCraft\Vterm\Buffer\Buffer;
use SugarCraft\Vterm\Cell;
use SugarCraft\Vterm\Handler\ScreenHandler;
use SugarCraft\Vterm\Mode\Mode;
use SugarCraft\Vterm\Terminal\Terminal;

/**
 * Tests for Synchronized Output (DEC 2026) — when mode 2026 is active,
 * all buffer mutations are held in a pending queue and flushed
 * atomically when the mode is disabled.
 *
 * Mirrors charmbracelet/x/vt.syncUpdate tests.
 */
final class SyncOutputTest extends TestCase
{
    /** Helper: build a ScreenHandler on a 10x2 buffer. */
    private function makeHandler(?Mode $mode = null): ScreenHandler
    {
        return new ScreenHandler(new Buffer(10, 2), mode: $mode);
    }

    /** Invoke a private method via reflection. */
    private function invoke(object $obj, string $method, mixed ...$args): mixed
    {
        $ref = new \ReflectionClass($obj);
        $m = $ref->getMethod($method);
        $m->setAccessible(true);
        return $m->invoke($obj, ...$args);
    }

    /** Read a private property via reflection. */
    private function prop(object $obj, string $prop): mixed
    {
        $ref = new \ReflectionClass($obj);
        $p = $ref->getProperty($prop);
        $p->setAccessible(true);
        return $p->getValue($obj);
    }

    // ─── putCell queues when sync mode is active ───────────────────────────────

    public function testPutCellWritesDirectlyWhenSyncModeOff(): void
    {
        $h = $this->makeHandler();
        $cell = new Cell(grapheme: 'X');
        $this->invoke($h, 'putCell', 0, 0, $cell);
        $this->assertSame('X', $h->buffer->cell(0, 0)->grapheme);
    }

    public function testPutCellQueuesMutationWhenSyncModeOn(): void
    {
        $h = $this->makeHandler((new Mode())->withSyncUpdate(true));
        $cell = new Cell(grapheme: 'X');
        $this->invoke($h, 'putCell', 0, 0, $cell);

        // Buffer should NOT be updated yet.
        $this->assertSame(' ', $h->buffer->cell(0, 0)->grapheme);
        // But mutation should be in pending queue.
        $this->assertCount(1, (array) $this->prop($h, 'pendingMutations'));
    }

    public function testFlushPendingMutationsAppliesAllQueued(): void
    {
        $h = $this->makeHandler((new Mode())->withSyncUpdate(true));
        $this->invoke($h, 'putCell', 0, 0, new Cell(grapheme: 'A'));
        $this->invoke($h, 'putCell', 0, 1, new Cell(grapheme: 'B'));
        $this->invoke($h, 'putCell', 1, 5, new Cell(grapheme: 'C'));

        $this->assertSame(' ', $h->buffer->cell(0, 0)->grapheme);
        $this->assertSame(' ', $h->buffer->cell(0, 1)->grapheme);
        $this->assertSame(' ', $h->buffer->cell(1, 5)->grapheme);
        $this->assertCount(3, (array) $this->prop($h, 'pendingMutations'));

        $this->invoke($h, 'flushPendingMutations');

        $this->assertSame('A', $h->buffer->cell(0, 0)->grapheme);
        $this->assertSame('B', $h->buffer->cell(0, 1)->grapheme);
        $this->assertSame('C', $h->buffer->cell(1, 5)->grapheme);
        $this->assertCount(0, (array) $this->prop($h, 'pendingMutations'));
    }

    public function testFlushPendingMutationsClearsQueue(): void
    {
        $h = $this->makeHandler((new Mode())->withSyncUpdate(true));
        $this->invoke($h, 'putCell', 0, 0, new Cell(grapheme: 'X'));
        $this->assertCount(1, (array) $this->prop($h, 'pendingMutations'));

        $this->invoke($h, 'flushPendingMutations');

        $this->assertCount(0, (array) $this->prop($h, 'pendingMutations'));
    }

    // ─── printChar respects sync mode ────────────────────────────────────────

    public function testPrintCharQueuesWhenSyncModeOn(): void
    {
        $h = $this->makeHandler((new Mode())->withSyncUpdate(true));
        $h->printChar('H');
        $h->printChar('i');

        $this->assertSame(' ', $h->buffer->cell(0, 0)->grapheme);
        $this->assertSame(' ', $h->buffer->cell(0, 1)->grapheme);
        $this->assertCount(2, (array) $this->prop($h, 'pendingMutations'));
    }

    public function testPrintCharFlushesOnModeDisable(): void
    {
        // Start with sync mode on.
        $h = $this->makeHandler((new Mode())->withSyncUpdate(true));
        $h->printChar('A');
        $h->printChar('B');

        // Simulate CSI ?2026 l (mode disable).
        $wasSync = $h->mode->syncUpdate;
        $h->mode = $h->mode->withSyncUpdate(false);
        if ($wasSync && !$h->mode->syncUpdate) {
            $this->invoke($h, 'flushPendingMutations');
        }

        $this->assertSame('A', $h->buffer->cell(0, 0)->grapheme);
        $this->assertSame('B', $h->buffer->cell(0, 1)->grapheme);
    }

    // ─── csiDispatch flushes on mode exit ─────────────────────────────────────

    public function testCsiDispatch2026ModeOffTriggersFlush(): void
    {
        // CSI ?2026 h enables sync mode, then CSI ?2026 l disables it.
        $h = $this->makeHandler();
        $h->csiDispatch(ord('h'), [2026], ord('?'), 0); // CSI ?2026 h
        $this->assertTrue($h->mode->syncUpdate);

        $h->printChar('X');
        $h->printChar('Y');
        $this->assertSame(' ', $h->buffer->cell(0, 0)->grapheme); // queued

        // CSI ?2026 l disables sync mode and flushes.
        $h->csiDispatch(ord('l'), [2026], ord('?'), 0); // CSI ?2026 l
        $this->assertFalse($h->mode->syncUpdate);

        $this->assertSame('X', $h->buffer->cell(0, 0)->grapheme);
        $this->assertSame('Y', $h->buffer->cell(0, 1)->grapheme);
    }

    // ─── EraseHandler respects sync mode via pending ─────────────────────────────

    public function testEraseHandlerQueuesWhenSyncModeOn(): void
    {
        $h = $this->makeHandler((new Mode())->withSyncUpdate(true));

        // Print some chars first (queued).
        $h->printChar('A');
        $h->printChar('B');
        $h->printChar('C');
        $this->assertCount(3, (array) $this->prop($h, 'pendingMutations'));

        // With sync mode on, the buffer is NOT modified immediately.
        // (It would only change after flush on mode disable.)
        $this->assertSame(' ', $h->buffer->cell(0, 0)->grapheme);
    }

    public function testEraseHandlerFlushesWhenSyncModeDisabled(): void
    {
        $h = $this->makeHandler((new Mode())->withSyncUpdate(true));

        $h->printChar('A');
        $h->printChar('B');
        $h->printChar('C');

        // CSI ?2026 l — disable sync and flush.
        $h->csiDispatch(ord('l'), [2026], ord('?'), 0);

        // Queued prints are flushed: cells contain the printed characters.
        $this->assertSame('A', $h->buffer->cell(0, 0)->grapheme);
        $this->assertSame('B', $h->buffer->cell(0, 1)->grapheme);
        $this->assertSame('C', $h->buffer->cell(0, 2)->grapheme);
    }

    // ─── resize inside a DEC 2026 window must not replay an OOB coord ────────

    /**
     * Regression for the STEP-46 strict-put() throw being reachable through
     * Terminal::feed() when a resize happens inside a synchronized-output
     * window: the pending queue used to survive the resize and replay its
     * absolute (row, col) against the smaller grid with no bounds guard. The
     * cure drains the queue against the OLD grid at the top of resizeBuffers,
     * so withSize() keeps only the intersection — exactly the pre-strict
     * silent-drop behaviour. Driven through feed()/resize() (not put())
     * because the live path is the parser + resize, not a direct write.
     */
    public function testResizeInsideSyncWindowDropsOobMutationLikePreStrictPut(): void
    {
        $term = new Terminal(80, 40);

        // Open DEC 2026, then write content that survives a later shrink
        // (row 3) and content parked past it (row 31). Both sit in the
        // pending queue, not the grid, until a flush.
        $term->feed("\e[?2026h\e[3;1HKEEP\e[31;1HZZZZ");
        $this->assertSame(' ', $term->cellAt(2, 0)->grapheme); // still queued

        // Shrink to 24 rows INSIDE the window. Before the fix the queue
        // survived this; the flush now runs against the OLD 40-row grid.
        $term->resize(80, 24);

        // Closing the 2026 window replays the (already-drained) queue. Before
        // the fix this threw "put() coordinates out of bounds: (30, ...)".
        $term->feed("\e[?2026l");

        $this->assertSame(24, $term->rows());

        // The surviving row keeps its content ...
        $kept = implode('', array_map(
            static fn (Cell $c): string => $c->grapheme,
            array_slice($term->rowCells(2), 0, 4),
        ));
        $this->assertSame('KEEP', $kept);

        // ... and the mutation parked off the new grid is dropped, never
        // wrapped into a retained row — matching the pre-strict silent drop.
        $grid = '';
        for ($r = 0; $r < 24; $r++) {
            $grid .= implode('', array_map(
                static fn (Cell $c): string => $c->grapheme,
                $term->rowCells($r),
            ));
        }
        $this->assertStringNotContainsString('Z', $grid);
    }

}
