<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Tests\Layout\Boxer;

use PHPUnit\Framework\TestCase;
use SugarCraft\Core\Util\Width;
use SugarCraft\Dashboard\Foundation\Item;
use SugarCraft\Dashboard\Layout\Boxer\Boxer;
use SugarCraft\Dashboard\Layout\Boxer\Node;

/**
 * Pins for the Boxer perf findings sugar-dashboard-090 and
 * sugar-dashboard-222.
 *
 * 090: renderVertical() re-padded lines the leaf pass had already padded
 * and merged each child's lines into the accumulator with array_merge(),
 * which copied the whole accumulator once per child — O(k^2 * H) for k
 * children of H lines; renderHorizontal() concatenated a zero-width pad
 * onto every already-wide cell.
 * 222: indexTree() spliced a fresh array per recursion with += (O(n *
 * depth)), updateSizeRecursive() rebuilt every branch even when all its
 * children came back identical, and node() walked the tree by linear DFS
 * although setSize() had just indexed it.
 *
 * The cure is shape-neutral — the same bytes come out — so the pins are
 * output-identity against a reference copy of the old legs, plus the
 * min-of-N allocation probe (the sugar-cellbuffer BufferFastPathTest
 * idiom) holding the allocation claim in the direction the finding made
 * it: direction only, an allocator is not owed a ratio.
 */
final class BoxerPerfTest extends TestCase
{
    private const CHILDREN = 24;
    private const CELL_W = 40;
    private const CELL_H = 8;

    private static function strItem(string $s): Item
    {
        return new class ($s) implements Item {
            public function __construct(private readonly string $s)
            {
            }

            public function render(): string
            {
                return $this->s;
            }
        };
    }

    /**
     * A sized vertical branch of CHILDREN leaves, each CELL_W x CELL_H.
     *
     * @return array{Node, array<string, Item>}
     */
    private static function verticalFixture(): array
    {
        $leaves = [];
        $modelMap = [];
        for ($i = 0; $i < self::CHILDREN; $i++) {
            $leaves[] = Node::leaf((string) $i);
            $modelMap[(string) $i] = self::strItem('x' . $i);
        }

        $root = Node::vertical(...$leaves)
            ->updateSizeRecursive(self::CELL_W, self::CELL_H * self::CHILDREN);

        return [$root, $modelMap];
    }

    /**
     * The pre-cure renderVertical leg, kept verbatim as the reference for
     * the identity and allocation probes: unconditional re-pad of every
     * line and the array_merge accumulator.
     *
     * @param array<string, Item> $modelMap
     * @return list<string>
     */
    private static function referenceRenderVertical(Node $node, array $modelMap): array
    {
        $boxes = [];
        foreach ($node->children() as $child) {
            $lines = (array) $child->renderTree($modelMap, $child->width(), $child->height());
            $targetWidth = $child->width();
            foreach ($lines as $idx => $line) {
                $lines[$idx] = $line . str_repeat(' ', $targetWidth - Width::string($line));
            }
            $boxes = array_merge($boxes, $lines);
            $pad = $child->height() - count($lines);
            for ($p = 0; $p < $pad; $p++) {
                $boxes[] = str_repeat(' ', $targetWidth);
            }
        }

        return $boxes;
    }

    /**
     * The pre-cure renderHorizontal join: every cell re-padded
     * unconditionally, including the cells that arrive at width.
     *
     * @param array<string, Item> $modelMap
     * @return list<string>
     */
    private static function referenceRenderHorizontal(Node $node, array $modelMap): array
    {
        $children = $node->children();
        $targetHeight = $children[0]->height();

        $childLines = [];
        foreach ($children as $child) {
            $lines = (array) $child->renderTree($modelMap, $child->width(), $child->height());
            while (count($lines) < $targetHeight) {
                $lines[] = str_repeat(' ', $child->width());
            }
            $childLines[] = $lines;
        }

        $result = [];
        for ($y = 0; $y < $targetHeight; $y++) {
            $fullLine = [];
            foreach ($children as $x => $child) {
                $line = $childLines[$x][$y];
                $fullLine[] = $line . str_repeat(' ', $child->width() - Width::string($line));
            }
            $result[] = implode('', $fullLine);
        }

        return $result;
    }

    /**
     * Min-of-N peak allocation across the callable: the floor is the
     * shape, the ceiling is whatever else the runner was holding.
     */
    private function probeMin(callable $work): int
    {
        $work();
        $min = PHP_INT_MAX;
        for ($i = 0; $i < 40; $i++) {
            $mark = memory_get_usage();
            memory_reset_peak_usage();
            $work();
            $min = min($min, memory_get_peak_usage() - $mark);
        }

        return $min;
    }

    // ─── 090: padded-line fast legs ──────────────────────────────────

    public function testTheVerticalFastLegIsByteIdenticalToTheReferencePad(): void
    {
        [$root, $modelMap] = self::verticalFixture();

        $prod = (array) $root->renderTree($modelMap, self::CELL_W, self::CELL_H * self::CHILDREN);
        $reference = self::referenceRenderVertical($root, $modelMap);

        self::assertSame($reference, $prod);
        self::assertCount(self::CELL_H * self::CHILDREN, $prod);
        foreach ($prod as $line) {
            self::assertSame(self::CELL_W, Width::string($line), 'every row still lands at the target width');
        }
    }

    public function testTheAppendAccumulatorAllocatesLessThanTheArrayMergeAccumulator(): void
    {
        [$root, $modelMap] = self::verticalFixture();
        $totalHeight = self::CELL_H * self::CHILDREN;

        $prod = $this->probeMin(fn () => $root->renderTree($modelMap, self::CELL_W, $totalHeight));
        $reference = $this->probeMin(fn () => self::referenceRenderVertical($root, $modelMap));

        self::assertLessThan(
            $reference,
            $prod,
            sprintf(
                'the padded fast leg must not keep the re-pad/merge overhead (prod %d bytes vs array_merge reference %d)',
                $prod,
                $reference,
            ),
        );
    }

    public function testTheHorizontalFastLegIsByteIdenticalToTheReferenceJoin(): void
    {
        $modelMap = ['0' => self::strItem('ab'), '1' => self::strItem('cd'), '2' => self::strItem('ef')];
        $root = Node::horizontal(Node::leaf('0'), Node::leaf('1'), Node::leaf('2'))
            ->updateSizeRecursive(30, 5);

        $prod = (array) $root->renderTree($modelMap, 30, 5);
        $reference = self::referenceRenderHorizontal($root, $modelMap);

        self::assertSame($reference, $prod);
        self::assertCount(5, $prod);
        foreach ($prod as $line) {
            self::assertSame(30, Width::string($line));
        }
    }

    // ─── 222: layout-invariant rebuild ───────────────────────────────

    public function testLayoutInvariantRebuildSkipsUnchangedBranches(): void
    {
        $root = Node::vertical(
            Node::horizontal(Node::leaf('0'), Node::leaf('1')),
            Node::leaf('2'),
        );

        $first = $root->updateSizeRecursive(24, 24);
        $second = $first->updateSizeRecursive(24, 25);

        $childrenFirst = $first->children();
        $childrenSecond = $second->children();

        // 24 splits 12 + 12; 25 splits 13 + 12. The '2' leaf row keeps its
        // exact size, so it must ride the old instance; the horizontal
        // branch changed height and is rebuilt, and its own leaves moved
        // from 12 to 13 rows, so they are rebuilt too.
        self::assertSame($childrenFirst[1], $childrenSecond[1], 'an unchanged branch must not be rebuilt');
        self::assertNotSame($childrenFirst[0], $childrenSecond[0], 'the resized branch is rebuilt');
        self::assertNotSame($childrenFirst[0]->children()[0], $childrenSecond[0]->children()[0]);

        // The whole walk is identity when nothing in the tree changes size.
        self::assertSame($second, $second->updateSizeRecursive(24, 25), 'an invariant rebuild returns the same root');
        self::assertSame($first, $first->updateSizeRecursive(24, 24));
    }

    // ─── 222: node() map lookup ──────────────────────────────────────

    public function testNodeAnswersFromTheIndexCarriedByASizedBoxer(): void
    {
        $boxer = Boxer::tree(
            Node::vertical(Node::leaf('0'), Node::leaf('1')),
            ['0' => self::strItem('a'), '1' => self::strItem('b')],
        );

        $indexProperty = new \ReflectionProperty(Boxer::class, 'nodeIndex');
        self::assertNull(
            $indexProperty->getValue($boxer),
            'a factory boxer carries no index and node() falls back to the DFS',
        );
        self::assertNotNull($boxer->node('0'), 'the DFS fallback still answers on the factory path');

        $sized = $boxer->setSize(10, 4);
        $index = $indexProperty->getValue($sized);
        self::assertIsArray($index);
        self::assertSame(['0', '1'], array_map('strval', array_keys($index)));

        $rootChildren = $sized->root()->children();
        self::assertSame($rootChildren[0], $sized->node('0'), 'node() answers with the indexed instance');
        self::assertSame($rootChildren[1], $sized->node('1'));
        self::assertSame(10, $sized->node('1')->width());

        // The empty address is not an indexed key; node('') keeps answering
        // with the root through the DFS fallback, as it always did.
        self::assertSame($sized->root(), $sized->node(''));

        // A second resize re-indexes: the map must track the fresh tree.
        $again = $sized->setSize(8, 2);
        self::assertSame(8, $again->node('0')->width());
        self::assertSame($again->root()->children()[0], $again->node('0'));
    }

    public function testDegenerateSizeCarriesAnIndexOfTheCollapsedTree(): void
    {
        $sized = Boxer::tree(Node::vertical(Node::leaf('0'), Node::leaf('1')))->setSize(10, 4);
        $collapsed = $sized->setSize(0, 5);

        self::assertSame(0, $collapsed->node('0')?->width());
        self::assertSame(0, $collapsed->node('1')?->width());
    }

    public function testTheIndexKeepsFirstWriteWinsForDuplicateAddresses(): void
    {
        // The += splice the old indexTree used gave a duplicate address to
        // the shallower/earlier node; the guarded accumulator must agree.
        $boxer = Boxer::tree(
            Node::horizontal(Node::leaf('0'), Node::leaf('0')),
            ['0' => self::strItem('dup')],
        )->setSize(10, 2);

        self::assertSame(
            $boxer->root()->children()[0],
            $boxer->node('0'),
            'the first spliced node keeps the duplicate address',
        );
    }
}
