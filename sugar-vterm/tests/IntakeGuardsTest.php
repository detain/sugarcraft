<?php

declare(strict_types=1);

namespace SugarCraft\Vterm\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Vterm\Buffer\Buffer;
use SugarCraft\Vterm\Terminal\Terminal;

/**
 * vterm-28 (finding sugar-vterm-026): facade intake guards.
 *
 * Terminal dimensions and scrollback size routinely come from external
 * input (XTWINOPS reports, window-size handshakes), so the public facade
 * must reject absurd values BEFORE allocating — the Buffer/Scrollback
 * `>= 1` low-level guards stay exactly as they were.
 */
final class IntakeGuardsTest extends TestCase
{
    /**
     * Heap ceiling one rejected oversized intake may touch, transiently or
     * permanently, in bytes. The guard throws before any grid is built, so
     * the clean intake costs kilobytes (measured ~1.6 KiB peak, ~1 KiB
     * settled, warm); the 1 MB bound the original pin used keeps its
     * meaning and sits orders of magnitude under even a small eager grid
     * (a 1000x1000 Buffer is ~20.5 MB, a MAX-intake grid is unallocatable).
     */
    private const REJECTED_INTAKE_CEILING_BYTES = 1_000_000;

    public function testOversizedConstructionThrowsInConstantMemory(): void
    {
        // sugar-vterm-019: warm the allocator and class loading before
        // sampling — the first-ever intake pays a one-off autoload/arena
        // cost (measured ~245 KiB cold, ~1.6 KiB warm) that would otherwise
        // pollute the delta. The guard throws before any grid is built, so
        // the warm-up intake itself is cheap.
        try {
            Terminal::new(100000, 100000);
        } catch (\InvalidArgumentException) {
        }

        $before = $this->settledUsage();
        // Scope the process-monotone peak mark to this intake (AllocationTest
        // idiom): without the reset an earlier test's high-water mark would
        // make the peak delta read 0 and the arm pass vacuously.
        memory_reset_peak_usage();
        $peakBaseline = memory_get_peak_usage();

        try {
            Terminal::new(100000, 100000);
            self::fail('expected InvalidArgumentException before allocation');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('MAX_COLS', $e->getMessage());
        }

        // One rejected intake must not have touched a grid's worth of heap,
        // transiently or permanently. The old pin sampled only the retained
        // heap, raw and unsettled — a small eager allocation at the guard is
        // released when the throw unwinds the constructor scope, so the
        // settled delta read ~0 (measured: eager Buffer(1000,1000) pre-alloc
        // = ~20.5 MB peak, −960 B settled after unwind) and the mutation
        // stayed green; GC churn could also swing the raw delta negative at
        // will. The peak arm closes the hole — a monotone high-water mark
        // cannot go negative, so any grid built before the guard, kept or
        // freed, reddens it — and the settled arm bounds what survives the
        // throw, both against the 1 MB ceiling the old pin used (clean
        // intake: ~1.6 KiB peak; eager 1000x1000 grid: ~20.5 MB).
        self::assertLessThan(
            self::REJECTED_INTAKE_CEILING_BYTES,
            memory_get_peak_usage() - $peakBaseline,
            'rejected oversized intake touched a grid-sized transient',
        );
        self::assertLessThan(
            self::REJECTED_INTAKE_CEILING_BYTES,
            $this->settledUsage() - $before,
            'rejected oversized intake retained a grid-sized live set',
        );
    }

    public function testSingleAxisOverflowIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Terminal::new(Terminal::MAX_COLS + 1, 2);
    }

    public function testBoundaryDimensionsAreAccepted(): void
    {
        $t = Terminal::new(Terminal::MAX_COLS, 4);
        self::assertSame(Terminal::MAX_COLS, $t->cols());
        self::assertSame(4, $t->rows());
    }

    public function testResizeHonoursTheCeilingAndBoundary(): void
    {
        $t = Terminal::new(10, 4);
        $t->resize(Terminal::MAX_ROWS, 3); // boundary passes
        self::assertSame(Terminal::MAX_ROWS, $t->cols());
        $this->expectException(\InvalidArgumentException::class);
        $t->resize(10, Terminal::MAX_ROWS + 1);
    }

    public function testScrollbackCeilingRejectsOverflowAndAcceptsBoundary(): void
    {
        $t = Terminal::new(8, 2, scrollbackSize: Terminal::MAX_SCROLLBACK);
        $prop = new \ReflectionProperty(Terminal::class, 'scrollbackSize');
        self::assertSame(Terminal::MAX_SCROLLBACK, $prop->getValue($t));
        $this->expectException(\InvalidArgumentException::class);
        Terminal::new(8, 2, scrollbackSize: Terminal::MAX_SCROLLBACK + 1);
    }

    public function testLowBarStillLivesInBufferNotFacade(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('>= 1');
        Terminal::new(0, 24);
    }

    public function testDeprecatedCreateRoutesThroughTheGuard(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Terminal::create(100000, 2);
    }

    public function testInjectedBufferBypassesTheCeilingByDesign(): void
    {
        // The bytes were paid for above the library: the ceiling guards
        // facade-created grids, not caller-supplied buffers.
        $t = Terminal::new(cols: 80, rows: 4, buffer: new Buffer(10000, 2));
        self::assertSame(10000, $t->cols());
    }

    /**
     * Settled live-heap size: cycle collection plus returning the allocator's
     * caches, so the number reflects *retained* memory rather than
     * recycling-pending bookkeeping ({@see AllocationTest::settledUsage()}).
     */
    private function settledUsage(): int
    {
        gc_collect_cycles();
        if (function_exists('gc_mem_caches')) {
            gc_mem_caches();
        }

        return memory_get_usage();
    }
}
