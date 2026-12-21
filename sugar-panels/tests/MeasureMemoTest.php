<?php

declare(strict_types=1);

namespace SugarCraft\Panels\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Panels\Node;

/**
 * sp-S11: measure memoization — footprints are pure functions of an
 * immutable node, so each is walked once per instance.
 *
 * measureWidth()/measureHeight() consult a per-instance lazy memo and the
 * leaf content walks have their own flag-independent memo. The pins below
 * use reflection both to inspect the memos and as the counting probe: a
 * sentinel written into a memo must show up in the next measure, proving
 * the inner explode/strip/Width walk and the child subtree walk did NOT
 * re-run. Immutability is what makes "never invalidated" safe: every
 * builder returns a NEW instance, so a mutated node starts cold and can
 * never read a stale footprint.
 */
final class MeasureMemoTest extends TestCase
{
    /** @return array<string, int> */
    private static function memoOf(Node $node): array
    {
        return (new \ReflectionProperty($node, 'measureMemo'))->getValue($node);
    }

    private static function naturalOf(Node $node): array
    {
        return [
            (new \ReflectionProperty($node, 'naturalW'))->getValue($node),
            (new \ReflectionProperty($node, 'naturalH'))->getValue($node),
        ];
    }

    private static function clearMemos(Node $node): void
    {
        (new \ReflectionProperty($node, 'measureMemo'))->setValue($node, []);
    }

    public function testLeafNaturalWalkRunsOncePerInstance(): void
    {
        $leaf = Node::leaf("\033[1;31mone\nlonger two\033[0m")->withBorder(false);

        self::assertSame([], self::memoOf($leaf), 'a fresh node carries a cold memo');
        self::assertSame([null, null], self::naturalOf($leaf));

        self::assertSame(10, $leaf->totalWidth());
        self::assertSame(2, $leaf->totalHeight());

        // The walks ran once; both footprints and both naturals are memoized.
        self::assertSame([10, 2], self::naturalOf($leaf));
        self::assertArrayHasKey('w0', self::memoOf($leaf));
        self::assertArrayHasKey('h0', self::memoOf($leaf));

        // Counting probe: drop the footprint memos but sentinel the naturals.
        // The recompute must read the sentinels — the explode/strip/Width
        // walk itself cannot have re-run.
        self::clearMemos($leaf);
        (new \ReflectionProperty($leaf, 'naturalW'))->setValue($leaf, 777);
        (new \ReflectionProperty($leaf, 'naturalH'))->setValue($leaf, 666);

        self::assertSame(777, $leaf->totalWidth());
        self::assertSame(666, $leaf->totalHeight());
    }

    public function testSubtreeMemoizesOncePerNodeNotPerAncestor(): void
    {
        $a = Node::leaf('aa');
        $b = Node::leaf('bbbb');
        $c = Node::leaf('ccccc');
        $row = Node::horizontal($a, $b)->withBorder(false);
        $root = Node::vertical($row, $c)->withBorder(false);

        $root->totalWidth();

        // One root walk populated every node's own footprint memo: no
        // ancestor re-walks a child that has already answered.
        foreach ([$root, $row, $a, $b, $c] as $i => $node) {
            self::assertArrayHasKey('w0', self::memoOf($node), "node $i measured during the single root walk");
        }
        self::assertSame(4, $a->totalWidth()); // 2 content + frame, from its own memo
        self::assertSame(6, $b->totalWidth());

        // Counting probe: clear only the parents, sentinel the leaves' own
        // footprints, and the root must re-derive its width from the cached
        // (sentinel) child values instead of re-walking them.
        self::clearMemos($root);
        self::clearMemos($row);
        (new \ReflectionProperty($a, 'measureMemo'))->setValue($a, ['w0' => 100]);
        (new \ReflectionProperty($b, 'measureMemo'))->setValue($b, ['w0' => 200]);

        self::assertSame(300, $root->totalWidth());
        self::assertSame(5, $c->totalWidth() - 2, 'untouched leaf still answers from its own memo');
    }

    public function testBuilderReturnsFreshColdMemoSoAnswersNeverGoStale(): void
    {
        $original = Node::leaf('short')->withBorder(false);
        self::assertSame(5, $original->totalWidth());

        $grown = $original->withContent('much longer text');

        self::assertSame([], self::memoOf($grown), 'a builder result starts cold');
        self::assertSame([null, null], self::naturalOf($grown));
        self::assertSame(16, $grown->totalWidth());
        self::assertSame(5, $original->totalWidth(), 'the original keeps its own answer');
    }

    public function testNoFramesShapeMemoizesSeparatelyAndSharesTheNaturalWalk(): void
    {
        $leaf = Node::leaf('abc');
        $wrapper = Node::noBorder($leaf);

        self::assertSame(3, $wrapper->totalWidth(), 'frameless subtree charges no border');

        $memo = self::memoOf($leaf);
        self::assertArrayHasKey('w1', $memo, 'the leaf cached its noFrames shape');
        self::assertArrayNotHasKey('w0', $memo, 'the framed shape is a distinct entry');
        self::assertSame(3, self::naturalOf($leaf)[0], 'the natural walk ran during the first shape');

        self::assertSame(5, $leaf->totalWidth());
        $memo = self::memoOf($leaf);
        self::assertSame(5, $memo['w0']);
        self::assertSame(3, $memo['w1']);
        self::assertSame(3, self::naturalOf($leaf)[0], 'the second shape reused the same natural walk');
    }

    public function testMemoNeverChangesAnAnswer(): void
    {
        $leaves = [];
        for ($i = 0; $i < 12; $i++) {
            $leaves[] = Node::leaf("\033[32mrow $i\nlonger row number $i\033[0m")
                ->withBorder($i % 2 === 0)
                ->withPadding($i % 3)
                ->withMargin(0, $i % 2, 0, 1);
        }
        $root = Node::vertical(Node::horizontal(...$leaves))->withSpacing(1);

        // Cold: one untouched instance answers directly.
        $coldW = Node::vertical(Node::horizontal(...$leaves))->withSpacing(1)->totalWidth();
        $coldH = Node::vertical(Node::horizontal(...$leaves))->withSpacing(1)->totalHeight();

        // Warm: the same instance answers repeatedly, interleaved with child
        // queries that fill the memos in a different order.
        $warmW = $root->totalWidth();
        foreach ($leaves as $leaf) {
            $leaf->totalHeight();
        }
        self::assertSame($warmW, $root->totalWidth());
        self::assertSame($warmW, $root->totalWidth());

        self::assertSame($coldW, $warmW, 'memoized answers equal cold answers');
        self::assertSame($coldH, $root->totalHeight());
    }
}
