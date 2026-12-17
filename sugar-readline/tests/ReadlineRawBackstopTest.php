<?php

declare(strict_types=1);

namespace SugarCraft\Readline\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Core\Util\Tty;
use SugarCraft\Readline\Readline;

/**
 * The raw-mode shutdown backstop must not restore the terminal from a forked
 * child: the child inherits the parent's shutdown queue, and a restore there
 * would switch the parent's live tty back to cooked mode.
 *
 * Pinned through the sugar-core Tty façade since the raw flip moved behind it
 * (P2-11L): the owned flip is now the live {@see Tty} instance, and the
 * backstop's job is unchanged — a foreign pid must leave both the ownership
 * depth and that instance untouched.
 */
final class ReadlineRawBackstopTest extends TestCase
{
    public function testAForeignPidLeavesTheOwnedRawModeInPlace(): void
    {
        $owned = new \ReflectionProperty(Readline::class, 'rawOwned');
        $holder = new \ReflectionProperty(Readline::class, 'rawTty');
        $stream = fopen('php://memory', 'r');
        self::assertIsResource($stream);
        // A façade over a non-device resource only records the stream — no
        // syscalls in the constructor — so the sentinel cannot leak a flip.
        $sentinel = new Tty($stream);
        $owned->setValue(null, 1);
        $holder->setValue(null, $sentinel);
        try {
            $restore = new \ReflectionMethod(Readline::class, 'restoreAtShutdown');
            $restore->invoke(null, \getmypid() + 1);
            self::assertSame(1, $owned->getValue(), 'a forked child must not restore the parent raw mode');
            self::assertSame($sentinel, $holder->getValue(), 'the owned flip must survive the foreign-pid backstop pass');
        } finally {
            $owned->setValue(null, 0);
            $holder->setValue(null, null);
            unset($stream);
        }
    }

    /**
     * sugar-readline-016: interactive() nests, and an inner prompt
     * completing must leave the OUTER frame still raw. Under the old bool
     * ownership the inner exitRawMode() blind-cooked the outer's live flip
     * (the pre-fix repro printed owned=false with the outer still running).
     * enter/exit are private and STDIN is never a TTY under the suite, so
     * the outer's ownership is seeded through reflection exactly as the
     * foreign-pid pin above does.
     */
    public function testANestedInnerExitLeavesTheOuterFlipOwned(): void
    {
        $owned = new \ReflectionProperty(Readline::class, 'rawOwned');
        $holder = new \ReflectionProperty(Readline::class, 'rawTty');
        $enter = new \ReflectionMethod(Readline::class, 'enterRawMode');
        $exit = new \ReflectionMethod(Readline::class, 'exitRawMode');
        $stream = fopen('php://memory', 'r');
        self::assertIsResource($stream);
        // A façade over a non-device resource only records the stream — no
        // syscalls in the constructor — so the sentinel cannot leak a flip.
        $sentinel = new Tty($stream);
        $owned->setValue(null, 1);
        $holder->setValue(null, $sentinel);
        try {
            $enter->invoke(null);
            self::assertSame(2, $owned->getValue(), 'the inner frame counts itself in');
            self::assertSame($sentinel, $holder->getValue(), 'the inner entry never re-snapshots the outer flip');

            $exit->invoke(null);
            self::assertSame(1, $owned->getValue(), 'the inner exit must not end the outer ownership');
            self::assertSame($sentinel, $holder->getValue(), 'the inner exit must not restore the outer snapshot');

            $holder->setValue(null, null); // detach the sentinel before the real 1→0 give-back
            $exit->invoke(null);
            self::assertSame(0, $owned->getValue(), 'stty restore runs only on the 1→0 transition');

            $exit->invoke(null);
            self::assertSame(0, $owned->getValue(), 'exit paths stay idempotent past zero');
        } finally {
            $owned->setValue(null, 0);
            $holder->setValue(null, null);
            unset($stream);
        }
    }

    /**
     * The shutdown backstop must hand the device back even when a hard
     * exit lands mid-nesting: over a depth counter a single unwind pass
     * would stop at the outer frame and strand the terminal raw.
     */
    public function testTheShutdownBackstopCollapsesAStaleNestingDepth(): void
    {
        $owned = new \ReflectionProperty(Readline::class, 'rawOwned');
        $holder = new \ReflectionProperty(Readline::class, 'rawTty');
        $owned->setValue(null, 2);
        // Detach the flip: the depth collapse is what is pinned here, not
        // a restore syscall against a non-device.
        $holder->setValue(null, null);
        try {
            $restore = new \ReflectionMethod(Readline::class, 'restoreAtShutdown');
            $restore->invoke(null, \getmypid());
            self::assertSame(0, $owned->getValue(), 'the shutdown pass must reach the 1→0 transition from any depth');
        } finally {
            $owned->setValue(null, 0);
        }
    }
}
