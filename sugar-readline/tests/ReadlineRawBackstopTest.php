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
 * flag and that instance untouched.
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
        $owned->setValue(null, true);
        $holder->setValue(null, $sentinel);
        try {
            $restore = new \ReflectionMethod(Readline::class, 'restoreAtShutdown');
            $restore->invoke(null, \getmypid() + 1);
            self::assertTrue($owned->getValue(), 'a forked child must not restore the parent raw mode');
            self::assertSame($sentinel, $holder->getValue(), 'the owned flip must survive the foreign-pid backstop pass');
        } finally {
            $owned->setValue(null, false);
            $holder->setValue(null, null);
            unset($stream);
        }
    }
}
