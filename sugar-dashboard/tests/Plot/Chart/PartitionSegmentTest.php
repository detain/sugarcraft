<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Tests\Plot\Chart;

use PHPUnit\Framework\TestCase;
use SugarCraft\Core\Util\Color;
use SugarCraft\Dashboard\Plot\Chart\PartitionSegment;

/**
 * Behavior + mutation-surface pins for the partition-tree VO.
 *
 * Finding sugar-dashboard-279 (STEP-79, dated 2026-12-17): $children was a
 * public mutable array behind an otherwise-readonly VO family. The direct
 * write path must now be gone, and every change must funnel through
 * withChildren()/withColor() onto a NEW instance.
 */
final class PartitionSegmentTest extends TestCase
{
    public function testChildrenDefaultsToEmptyList(): void
    {
        $seg = new PartitionSegment('a', 'A', 10.0);

        self::assertSame([], $seg->children());
        self::assertSame(10.0, $seg->totalValue());
        self::assertSame(1, $seg->depth());
    }

    public function testConstructorSeedsChildren(): void
    {
        $kid = new PartitionSegment('b', 'B', 4.0);
        $seg = new PartitionSegment('a', 'A', 10.0, null, [$kid]);

        self::assertSame([$kid], $seg->children());
        self::assertSame(14.0, $seg->totalValue());
        self::assertSame(2, $seg->depth());
    }

    public function testConstructorAcceptsChildrenByName(): void
    {
        $kid = new PartitionSegment('b', 'B', 4.0);
        $seg = new PartitionSegment(id: 'a', label: 'A', value: 10.0, children: [$kid]);

        self::assertSame([$kid], $seg->children());
    }

    public function testChildrenPropertyIsPrivateReadonly(): void
    {
        $prop = new \ReflectionProperty(PartitionSegment::class, 'children');

        self::assertFalse($prop->isPublic(), 'the public mutation door must be closed');
        self::assertTrue($prop->isPrivate());
        self::assertTrue($prop->isReadOnly());
    }

    public function testDirectWriteToChildrenRefuses(): void
    {
        $seg = new PartitionSegment('a', 'A', 10.0);

        // Private visibility: the old `$seg->children = [...]` / `$seg->children[] = $kid`
        // shapes are now fatal, not silent bypasses of the withers.
        $this->expectException(\Error::class);
        @$seg->children = [new PartitionSegment('b', 'B', 1.0)];
    }

    public function testWithChildrenFunnelsTheMutationOntoANewInstance(): void
    {
        $seg = new PartitionSegment('a', 'A', 10.0);
        $kid = new PartitionSegment('b', 'B', 4.0);
        $grown = $seg->withChildren([$kid]);

        self::assertNotSame($seg, $grown);
        self::assertSame([$kid], $grown->children());
        self::assertSame([], $seg->children(), 'the source segment stays childless');
        // The other fields carry.
        self::assertSame('a', $grown->id);
        self::assertSame('A', $grown->label);
        self::assertSame(10.0, $grown->value);
        self::assertNull($grown->color);
    }

    public function testWithChildrenClearsToEmptyList(): void
    {
        // The mutate() fold coalesces with ??, so [] must read as "set to
        // empty", not "leave it" — the sentinel-free children leg is only
        // honest if the falsy-but-present value survives.
        $seg = (new PartitionSegment('a', 'A', 10.0))
            ->withChildren([new PartitionSegment('b', 'B', 4.0)]);

        self::assertSame([], $seg->withChildren([])->children());
    }

    public function testWithColorCarriesChildrenAndEveryOtherField(): void
    {
        $red = Color::hex('#FF0000');
        $kid = new PartitionSegment('b', 'B', 4.0, $red);
        $seg = new PartitionSegment('a', 'A', 10.0, null, [$kid]);
        $recolored = $seg->withColor($red);

        self::assertNotSame($seg, $recolored);
        self::assertSame($red, $recolored->color);
        self::assertSame([$kid], $recolored->children(), 'children ride the rebuild');
        self::assertSame('a', $recolored->id);
        self::assertSame('A', $recolored->label);
        self::assertSame(10.0, $recolored->value);
        self::assertNull($seg->color, 'the source segment keeps its own color');
        self::assertSame([$kid], $seg->children());
    }

    public function testWithColorNullClearsAnExplicitColor(): void
    {
        // The $colorSet sentinel arm: withColor(null) means "clear it", and
        // the rebuild must not read the passed null as "leave it".
        $red = Color::hex('#FF0000');
        $seg = new PartitionSegment('a', 'A', 10.0, $red);

        self::assertNull($seg->withColor(null)->color);
    }

    public function testWithersRouteThroughMutateNotAHandListedRebuild(): void
    {
        // S-X06 structural pin, house source-slice shape (precedent:
        // candy-code/tests/Support/MutateDriftGuardTest and
        // candy-codetime/tests/HeartbeatTest): reverting a wither to a bare
        // `new self(` list reddens this arm even while the behavioral pins
        // still pass — the rebuild belongs to the class's sole mutate().
        $src = (string) file_get_contents(__DIR__ . '/../../../src/Plot/Chart/PartitionSegment.php');

        foreach (['withChildren', 'withColor'] as $wither) {
            $start = strpos($src, "public function {$wither}(");
            self::assertNotFalse($start, "missing {$wither}()");
            $rest = substr($src, (int) $start);
            $end = strpos($rest, "\n    }");
            self::assertNotFalse($end, "unterminated {$wither}() body");
            $body = substr($rest, 0, (int) $end);

            self::assertStringContainsString('$this->mutate(', $body, "{$wither}() must call mutate()");
            self::assertStringNotContainsString('new self(', $body, "{$wither}() must not hand-list a rebuild");
            self::assertStringNotContainsString('clone $this', $body, "{$wither}() must not clone-and-write");
        }
    }

    public function testTotalValueAndDepthRecurseThroughSealedChildren(): void
    {
        $leaf = new PartitionSegment('c', 'C', 1.0);
        $mid = new PartitionSegment('b', 'B', 2.0, null, [$leaf]);
        $root = new PartitionSegment('a', 'A', 3.0, null, [$mid]);

        self::assertSame(6.0, $root->totalValue());
        self::assertSame(3, $root->depth());
    }
}
