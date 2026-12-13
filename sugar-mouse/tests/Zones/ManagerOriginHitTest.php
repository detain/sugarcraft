<?php

declare(strict_types=1);

namespace SugarCraft\Mouse\Tests\Zones;

use PHPUnit\Framework\TestCase;
use SugarCraft\Mouse\Zones\Manager;

/**
 * Pins for the origin-aware hit test (BO-L3, plan §6 sugar-mouse
 * "origin-aware hit test" leg): a container-local 1-based point resolves
 * through a screen origin into the absolute-cell registry scan() recorded.
 *
 * The guard and the -1 offsets are each separately pinned by asserting the
 * SPECIFIC absolute cell a broken translation would answer at — not merely
 * that the right cell answers. That shape is what makes neutering either
 * half go red: a dropped guard hits through the pane's top-left wall, a
 * dropped offset shift answers one cell off the real zone.
 */
final class ManagerOriginHitTest extends TestCase
{
    public function testOriginOneOneIsThePlainScreenLookup(): void
    {
        $m = Manager::newUnprefixed();
        $m->scan($m->mark('btn', 'OK'));

        self::assertSame(
            $m->zoneAt(1, 1)?->id,
            $m->zoneAtOrigin(1, 1, 1, 1)?->id,
            'a container painted at the screen origin must answer identically to zoneAt()'
        );
        self::assertSame('btn', $m->zoneAtOrigin(1, 1, 1, 1)?->id);
        self::assertSame('btn', $m->zoneAtOrigin(2, 1, 1, 1)?->id, 'the 2-wide mark spans local columns 1-2 at the origin');
        self::assertNull($m->zoneAtOrigin(3, 1, 1, 1), 'the cell right of a 2-wide mark is empty');
    }

    public function testLocalOriginMapsToTheContainerOriginCell(): void
    {
        $m = Manager::newUnprefixed();
        // The button is painted on screen at columns 5-6 of row 1.
        $m->scan(str_repeat(' ', 4) . $m->mark('btn', 'OK'));

        self::assertNull($m->zoneAt(1, 1), 'screen cell (1,1) is blank — the shifted zone lives at 5');
        self::assertSame(
            'btn',
            $m->zoneAtOrigin(1, 1, 5, 1)?->id,
            'local (1,1) of a container whose top-left is at screen (5,1) is the first button cell'
        );
        self::assertSame('btn', $m->zoneAtOrigin(2, 1, 5, 1)?->id, 'local (2,1) is the second cell');
        self::assertNull($m->zoneAtOrigin(3, 1, 5, 1), 'local (3,1) lands past the mark, like absolute col 7');
    }

    public function testLocalPointsLeftOfTheOriginNeverWrapIntoNeighbours(): void
    {
        $m = Manager::newUnprefixed();
        // A decoy zone occupies absolute column 3, rows 1; the container
        // starts at absolute column 5 — its wall is between them.
        $m->scan('xx' . $m->mark('decoy', 'AB') . '  ' . $m->mark('own', 'OK'));

        self::assertSame('decoy', $m->zoneAt(3, 1)?->id, 'the decoy exists at absolute (3,1)');
        // Without the guard, a local column of -1 at origin 5 raw-shifts to
        // absolute column 3 (5 + -1 - 1) — straight through the container
        // wall into the decoy. These pins assert null where an unchecked
        // translation would answer with a named false hit.
        self::assertNull($m->zoneAtOrigin(-1, 1, 5, 1), 'a point left of the container wall must not hit through it (guardless shift lands on the decoy)');
        self::assertNull($m->zoneAtOrigin(0, 1, 5, 1), 'zero local column lands on absolute 4 — decoy tail, guardless hit');
        self::assertNull($m->zoneAtOrigin(1, -1, 5, 1), 'negative local row is outside the container');
        self::assertNull($m->zoneAtOrigin(1, 0, 5, 1), 'zero local row is outside the container');
    }

    public function testRowAndColumnOriginsShiftTogether(): void
    {
        $m = Manager::newUnprefixed();
        // Four blank lines push the mark to absolute row 5, starting column 1.
        $m->scan("line\nline\nline\nline\n" . $m->mark('deep', 'OK'));

        self::assertSame('deep', $m->zoneAt(1, 5)?->id, 'the zone sits at absolute (1,1) of a container rooted at (1,5)');
        self::assertSame('deep', $m->zoneAtOrigin(1, 1, 1, 5)?->id);
        self::assertNull($m->zoneAtOrigin(1, 1, 1, 4), 'a container one row above ends just short of the mark');
        self::assertNull($m->zoneAtOrigin(2, 2, 1, 5), 'local (2,2) is below-right of a 2-cell-tall point — empty');
    }

    public function testUnpaintedAreaAnswersNullAtAnyOrigin(): void
    {
        $m = Manager::newUnprefixed();
        $m->scan($m->mark('btn', 'OK'));

        self::assertNull($m->zoneAtOrigin(1, 1, 9, 9), 'no zone was scanned near (9,9)');
        self::assertNull($m->zoneAtOrigin(100, 100, 100, 100), 'far off-screen stays null');

        $empty = Manager::newUnprefixed();
        self::assertNull($empty->zoneAtOrigin(1, 1, 1, 1), 'a registry with no scanned zones answers null like zoneAt()');
    }
}
