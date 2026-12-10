<?php

declare(strict_types=1);

namespace SugarCraft\Widgets\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Widgets\Tabs\Tabs;
use SugarCraft\Widgets\Tree\Node;
use SugarCraft\Widgets\Tree\Tree;

/**
 * W-35: one law — 0 means auto/unbounded, negatives throw.
 */
final class DimensionLawTest extends TestCase
{
    public function testTreeHeightZeroIsUnbounded(): void
    {
        $nodes = [];
        for ($i = 1; $i <= 15; $i++) {
            $nodes[] = Node::leaf("n{$i}");
        }
        $view = Tree::new(...$nodes)->withSize(0, 0)->view();
        self::assertStringContainsString('n15', $view);
    }

    public function testTabsDefaultWidthIsZeroNoClip(): void
    {
        $labels = array_map(static fn (int $i): string => "Tab number {$i}", range(1, 12));
        $bar = Tabs::new($labels)->view();
        self::assertStringContainsString('Tab number 12', $bar);
        self::assertStringNotContainsString('…', $bar);
        self::assertSame($bar, Tabs::new($labels)->withWidth(0)->view());
    }

    public function testTabsNegativeWidthStillThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Tabs::new(['a'])->withWidth(-1);
    }
}
