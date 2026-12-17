<?php

declare(strict_types=1);

namespace SugarCraft\Mouse\Tests\Zones;

use PHPUnit\Framework\TestCase;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\MouseAction;
use SugarCraft\Core\MouseButton;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\MouseMsg;
use SugarCraft\Core\Msg\MouseWheelMsg;
use SugarCraft\Mouse\Zones\Manager;
use SugarCraft\Mouse\Zones\Zone;

/**
 * Type routing at the Manager's two hit-test helpers.
 *
 * A non-mouse Msg reaching a hit test is a caller routing bug — an
 * update() loop that forgot to filter. allInBounds() refuses it loudly:
 * its [] already means "no zone covers this cell", so a silently
 * swallowed keypress was indistinguishable from a click on empty space.
 * anyInBounds() keeps its documented null-on-non-mouse contract because
 * the Zones facade and anyInBoundsAndUpdate() route unfiltered update()
 * traffic through it (pinned by
 * ZonesTest::testAnyInBoundsReturnsNullForNonMouseMsg).
 *
 * The MouseMsg / MouseWheelMsg happy-path pins are the pre-guard
 * behavior asserted unchanged: they must stay green on both sides of the
 * cure, proving the guard did not disturb real mouse routing.
 */
final class ManagerHitTypeTest extends TestCase
{
    private function click(int $x, int $y): MouseMsg
    {
        return new MouseMsg($x, $y, MouseButton::Left, MouseAction::Press);
    }

    private function wheel(int $x, int $y): MouseWheelMsg
    {
        return new MouseWheelMsg($x, $y, MouseButton::WheelDown, MouseAction::Press);
    }

    /**
     * Nested registry: outer spans cols 1-3, inner col 2 — the full stack
     * under (2, 1) is exactly ['inner', 'outer'], innermost first.
     */
    private function nestedManager(): Manager
    {
        $m = Manager::newUnprefixed();
        $m->scan($m->mark('outer', 'A' . $m->mark('inner', 'B') . 'C'));

        return $m;
    }

    public function testAllInBoundsRaisesOnNonMouseMsgNamingTheReceivedClass(): void
    {
        $m = $this->nestedManager();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(KeyMsg::class);
        $m->allInBounds(new KeyMsg(KeyType::Char, 'a'));
    }

    public function testAllInBoundsRaisesOnNonMouseMsgEvenWithAnEmptyRegistry(): void
    {
        // The type gate runs before the empty-registry fast path: a
        // routing bug must fail loud regardless of zone state.
        $m = Manager::newUnprefixed();
        $this->expectException(\InvalidArgumentException::class);
        $m->allInBounds(new KeyMsg(KeyType::Char, 'a'));
    }

    public function testAnyInBoundsKeepsItsNullContractForNonMouseMsg(): void
    {
        // The facade pass-through: unfiltered update() traffic resolves
        // to "no hit", never an exception (see this class's docblock).
        $m = $this->nestedManager();
        $this->assertNull($m->anyInBounds(new KeyMsg(KeyType::Char, 'a')));
    }

    public function testAllInBoundsMouseStackUnchanged(): void
    {
        $m = $this->nestedManager();
        $inside = $m->allInBounds($this->click(2, 1));
        $this->assertSame(
            ['inner', 'outer'],
            array_map(static fn (Zone $z): string => $z->id, $inside),
        );
    }

    public function testAllInBoundsWheelStackUnchanged(): void
    {
        // MouseWheelMsg extends MouseMsg, so a wheel report stays a
        // normal hit-test input — the same stack a press yields there.
        $m = $this->nestedManager();
        $stack = $m->allInBounds($this->wheel(2, 1));
        $this->assertSame(
            ['inner', 'outer'],
            array_map(static fn (Zone $z): string => $z->id, $stack),
        );
    }

    public function testAnyInBoundsMouseAndWheelHitsUnchanged(): void
    {
        $m = $this->nestedManager();
        $this->assertSame('inner', $m->anyInBounds($this->click(2, 1))?->id);
        $this->assertSame('inner', $m->anyInBounds($this->wheel(2, 1))?->id);
    }
}
