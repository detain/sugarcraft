<?php

declare(strict_types=1);

namespace SugarCraft\Mouse\Tests\Zones;

use SugarCraft\Mouse\Zones\Manager;
use PHPUnit\Framework\TestCase;

final class ManagerMotionTrackingTest extends TestCase
{
    /**
     * Byte pins on purpose (not Ansi:: calls): if sugar-core ever swaps
     * its mouseAllMotion* pairing, these go red and this lib decides —
     * a silently drifted wire contract is what the mode review caught.
     */
    public function testMotionTrackingAnsiTrueReturnsEnableSequence(): void
    {
        $m = Manager::newUnprefixed();

        $seq = $m->motionTrackingAnsi(true);

        $this->assertSame("\x1b[?1003h\x1b[?1006h", $seq);
    }

    public function testMotionTrackingAnsiFalseReturnsDisableSequence(): void
    {
        $m = Manager::newUnprefixed();

        $seq = $m->motionTrackingAnsi(false);

        $this->assertSame("\x1b[?1006l\x1b[?1003l", $seq);
    }

    /**
     * The deprecated setter-shaped alias must stay byte-identical to the
     * honest name until it retires — a consumer mid-migration cannot see
     * two different wires for one manager.
     */
    public function testDeprecatedSetMotionTrackingAliasDelegatesByteIdentical(): void
    {
        $m = Manager::newUnprefixed();

        $this->assertSame($m->motionTrackingAnsi(true), $m->setMotionTracking(true));
        $this->assertSame($m->motionTrackingAnsi(false), $m->setMotionTracking(false));
    }

    /**
     * Byte pins for the click pair, for the same reason as above and with
     * more force: `?1000h` alone is a silent-dead mouse on this dependency
     * set (sugar-core's InputReader decodes SGR only), so the PAIRING is the
     * contract. Drop the 1006 companion and this goes red.
     */
    public function testClickTrackingAnsiTrueReturnsPairedEnableSequence(): void
    {
        $m = Manager::new();

        $this->assertSame("\x1b[?1000h\x1b[?1006h", $m->clickTrackingAnsi(true));
    }

    /** The disable pair is LIFO: 1006 goes off before the 1000 that hosts it. */
    public function testClickTrackingAnsiFalseReturnsLifoDisableSequence(): void
    {
        $m = Manager::new();

        $this->assertSame("\x1b[?1006l\x1b[?1000l", $m->clickTrackingAnsi(false));
    }

    /**
     * The click builder carries the click mode and the shared SGR companion
     * and nothing else: it must not drift into the 1002/1003 motion modes,
     * and it must not ship mode 1000 bare in either direction.
     */
    public function testClickTrackingAnsiCarriesOnlyModes1000And1006(): void
    {
        $m = Manager::new();

        foreach ([true, false] as $on) {
            $seq = $m->clickTrackingAnsi($on);

            $this->assertStringContainsString('?1000' . ($on ? 'h' : 'l'), $seq);
            $this->assertStringContainsString('?1006' . ($on ? 'h' : 'l'), $seq);
            $this->assertStringNotContainsString('?1002', $seq);
            $this->assertStringNotContainsString('?1003', $seq);
        }
    }
}
