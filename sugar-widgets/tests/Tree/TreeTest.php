<?php

declare(strict_types=1);

namespace SugarCraft\Widgets\Tests\Tree;

use PHPUnit\Framework\TestCase;
use SugarCraft\Widgets\Tree\Node;
use SugarCraft\Widgets\Tree\Tree;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Style\Style;

final class TreeTest extends TestCase
{
    private function sample(): Tree
    {
        return Tree::new(
            Node::branch('src',
                Node::leaf('Tree.php', 'src/Tree.php'),
                Node::leaf('Node.php', 'src/Node.php'),
            ),
            Node::branch('tests',
                Node::leaf('TreeTest.php', 'tests/TreeTest.php'),
            ),
            Node::leaf('README.md', 'README.md'),
        );
    }

    private function focused(Tree $t): Tree
    {
        $t = $t->focus();
        return $t;
    }

    public function testNodeFactories(): void
    {
        $leaf = Node::leaf('readme', 'r');
        $this->assertTrue($leaf->isLeaf());
        $this->assertSame('r', $leaf->value);

        $branch = Node::branch('src', Node::leaf('a'));
        $this->assertFalse($branch->isLeaf());
        $this->assertSame('src', $branch->label);
        $this->assertCount(1, $branch->children);
    }

    public function testVisibleRowsReflectsExpandState(): void
    {
        $t = $this->sample();
        // Defaults: every branch starts expanded
        // Rows: src, src/Tree.php, src/Node.php, tests, tests/TreeTest.php, README.md = 6
        $this->assertSame(6, $t->visibleCount());

        // Collapse 'src' at cursor=0
        $t = $t->collapseAtCursor();
        // Now: src (collapsed), tests, tests/TreeTest.php, README.md = 4
        $this->assertSame(4, $t->visibleCount());
    }

    public function testCursorNavigationStaysInBounds(): void
    {
        $t = $this->focused($this->sample());
        $this->assertSame(0, $t->cursor);
        $t = $t->cursorDown(20);
        $this->assertSame($t->visibleCount() - 1, $t->cursor);
        $t = $t->cursorUp(100);
        $this->assertSame(0, $t->cursor);
    }

    public function testToggleAtCursorOnLeafIsNoOp(): void
    {
        $t = $this->focused($this->sample())->cursorDown(); // src/Tree.php
        $before = $t->visibleCount();
        $t = $t->toggleAtCursor();
        $this->assertSame($before, $t->visibleCount());
    }

    public function testToggleAtCursorOnBranchFlipsExpansion(): void
    {
        $t = $this->focused($this->sample());
        $this->assertSame(6, $t->visibleCount());
        $t = $t->toggleAtCursor(); // collapse src
        $this->assertSame(4, $t->visibleCount());
        $t = $t->toggleAtCursor(); // re-expand src
        $this->assertSame(6, $t->visibleCount());
    }

    public function testKeyboardDownArrowMovesCursor(): void
    {
        $t = $this->focused($this->sample());
        [$t, ] = $t->update(new KeyMsg(KeyType::Down));
        assert($t instanceof Tree);
        $this->assertSame(1, $t->cursor);
    }

    public function testKeyboardEnterToggles(): void
    {
        $t = $this->focused($this->sample());
        [$t, ] = $t->update(new KeyMsg(KeyType::Enter));
        assert($t instanceof Tree);
        $this->assertSame(4, $t->visibleCount(), 'Enter on src should collapse it');
    }

    public function testKeyboardLeftCollapsesRightExpands(): void
    {
        $t = $this->focused($this->sample());
        [$t, ] = $t->update(new KeyMsg(KeyType::Left));
        assert($t instanceof Tree);
        $this->assertSame(4, $t->visibleCount());
        [$t, ] = $t->update(new KeyMsg(KeyType::Right));
        assert($t instanceof Tree);
        $this->assertSame(6, $t->visibleCount());
    }

    public function testGoToTopAndBottomViaCharKeys(): void
    {
        $t = $this->focused($this->sample())->cursorDown(2);
        [$tg, ] = $t->update(new KeyMsg(KeyType::Char, 'G'));
        assert($tg instanceof Tree);
        $this->assertSame($tg->visibleCount() - 1, $tg->cursor);
        [$tg, ] = $tg->update(new KeyMsg(KeyType::Char, 'g'));
        assert($tg instanceof Tree);
        $this->assertSame(0, $tg->cursor);
    }

    public function testSelectedValueAndNode(): void
    {
        $t = $this->focused($this->sample())->cursorDown(); // src/Tree.php
        $this->assertSame('Tree.php', $t->selectedNode()?->label);
        $this->assertSame('src/Tree.php', $t->selectedValue());
    }

    public function testViewMarksCursorAndRendersExpansionGlyph(): void
    {
        $t = $this->focused($this->sample());
        $view = $t->view();
        $lines = explode("\n", $view);
        $this->assertStringStartsWith('> ', $lines[0],  'cursor row gets cursorPrefix');
        $this->assertStringContainsString('▼ src', $lines[0], 'expanded branch shows ▼ glyph');
        $this->assertStringContainsString('README.md', $view);
    }

    public function testViewCollapsedShowsArrowGlyph(): void
    {
        $t = $this->focused($this->sample())->collapseAtCursor();
        $lines = explode("\n", $t->view());
        $this->assertStringContainsString('▶ src', $lines[0], 'collapsed branch shows ▶ glyph');
    }

    public function testViewportScrollWindowsLargeTrees(): void
    {
        $kids = [];
        for ($i = 0; $i < 30; $i++) {
            $kids[] = Node::leaf("item-$i");
        }
        $t = Tree::new(Node::branch('group', ...$kids))->withSize(40, 5);
        $t = $this->focused($t);
        $view = $t->view();
        $this->assertSame(5, substr_count($view, "\n") + 1);
    }

    public function testUnfocusedTreeIgnoresKeyboard(): void
    {
        $t = $this->sample(); // not focused
        [$t2, ] = $t->update(new KeyMsg(KeyType::Down));
        $this->assertSame($t, $t2, 'unfocused tree should not respond to keys');
    }

    public function testEmptyTreeRendersEmpty(): void
    {
        $t = Tree::new();
        $this->assertSame('', $t->view());
        $this->assertSame(0, $t->visibleCount());
        $this->assertNull($t->selectedNode());
    }

    public function testLabelWithNewlineStaysOneLine(): void
    {
        // A node whose label contains a newline must not produce multiple
        // output lines — the newline must be replaced with a space.
        $t = Tree::new(
            Node::leaf("a\nb"),
        );
        $this->assertSame(1, $t->visibleCount(), 'Single leaf node must be one visible row');
        $view = $t->view();
        // The output must be a single line (no embedded newlines).
        $this->assertSame(0, substr_count($view, "\n"), 'Newline in label should not produce extra rows');
        // The label text itself should appear with newline replaced by space.
        $this->assertStringContainsString('a b', $view);
        $this->assertStringNotContainsString("a\nb", $view);
    }

    public function testFromListFactory(): void
    {
        $roots = [
            Node::branch('a', Node::leaf('a1')),
            Node::leaf('b'),
        ];
        $t = Tree::fromList($roots);
        $this->assertSame(3, $t->visibleCount());
    }

    public function testFocusAndBlur(): void
    {
        $t = $this->sample();
        $this->assertFalse($t->isFocused());

        $t = $t->focus(); // pure value verb (W-10 parity: focus never carried a command)
        $this->assertTrue($t->isFocused());

        $t = $t->blur();
        $this->assertFalse($t->isFocused());
    }

    public function testSetRoots(): void
    {
        $t = $this->sample()->setRoots(Node::leaf('new'));
        $this->assertSame(1, $t->visibleCount());
        $this->assertSame('new', $t->selectedNode()?->label);
    }

    public function testVisibleRowsReturnsFullStructure(): void
    {
        $t = $this->sample();
        $rows = $t->visibleRows();
        $this->assertCount(6, $rows);
        $this->assertSame('src', $rows[0]['label']);
        $this->assertSame(0, $rows[0]['depth']);
        $this->assertFalse($rows[0]['leaf']);
        $this->assertTrue($rows[0]['expanded']);
        $this->assertSame('Tree.php', $rows[1]['label']);
        $this->assertSame(1, $rows[1]['depth']);
    }

    public function testExpandAndCollapseAtCursor(): void
    {
        $t = $this->focused($this->sample());
        $this->assertSame(6, $t->visibleCount());

        $t = $t->expandAtCursor();
        $this->assertSame(6, $t->visibleCount(), 'already expanded should be no-op');

        $t = $t->collapseAtCursor();
        $this->assertSame(4, $t->visibleCount());

        $t = $t->collapseAtCursor();
        $this->assertSame(4, $t->visibleCount(), 'already collapsed should be no-op');
    }

    public function testInitReturnsNull(): void
    {
        $t = $this->sample();
        $this->assertNull($t->init());
    }

    public function testSubscriptionsReturnsNull(): void
    {
        $t = $this->sample();
        $this->assertNull($t->subscriptions());
    }

    public function testWithSize(): void
    {
        $t = $this->sample()->withSize(40, 5);
        $this->assertSame(40, $t->width);
        $this->assertSame(5, $t->height);
    }

    public function testNegativeDimensionsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Tree::new(Node::leaf('a'))->withSize(-1, 10);
    }

    public function testBlurredCursorRowIsDimAndFocusedIsUntouched(): void
    {
        $tree = Tree::new(Node::leaf('one'), Node::leaf('two'));
        $lines = explode("\n", $tree->view());
        $this->assertStringContainsString("\x1b[2m", $lines[0], 'blurred cursor row carries the dim marker (W-15)');
        $this->assertStringNotContainsString("\x1b[2m", $lines[1]);
        $moved = $tree->cursorDown();
        $mlines = explode("\n", $moved->view());
        $this->assertStringNotContainsString("\x1b[2m", $mlines[0]);
        $this->assertStringContainsString("\x1b[2m", $mlines[1], 'the marker follows the cursor');
        $focused = $tree->focus();
        $this->assertStringNotContainsString("\x1b[2m", $focused->view(), 'focused bytes carry the prefix, never the dim');
    }

    public function testDeepIndentAtNarrowWidthTruncatesButKeepsTheLabel(): void
    {
        $node = Node::leaf('deep-label');
        for ($d = 1; $d <= 20; $d++) {
            $node = Node::branch('lvl' . $d, $node);
        }
        $lines = explode("\n", Tree::new($node)->withSize(40, 0)->view());
        $this->assertCount(21, $lines);
        $plain = \SugarCraft\Core\Util\Ansi::strip($lines[20]);
        // The annotation's contract: a depth-20 row in a width-40 frame
        // renders the label TRUNCATED BUT PRESENT (pre-W-16 the gutter ate
        // it whole); the gutter shows the `…` continuation marker.
        $this->assertStringContainsString('deep', $plain, 'label survives the deep-indent budget');
        $this->assertStringContainsString('…', $plain, 'the overflowing gutter collapses to a continuation marker');
        $this->assertLessThanOrEqual(40, \SugarCraft\Core\Util\Width::string($lines[20]));
    }

    public function testShallowIndentIsUncapped(): void
    {
        $tree = Tree::new(Node::branch('a', Node::leaf('b')));
        // Well under the cap: the narrow-frame bytes equal the auto-width
        // bytes exactly (regression pin for the W-16 cap being a no-op shallow).
        $this->assertSame($tree->view(), $tree->withSize(40, 0)->view());
    }

    // ─── W-41 leg 2: window-relative paging pins ────────────────────

    private function paged(int $height = 3): Tree
    {
        $leaves = [];
        for ($i = 0; $i < 10; $i++) {
            $leaves[] = Node::leaf('r' . $i);
        }
        return Tree::new(...$leaves)->withSize(20, $height)->focus();
    }

    public function testPageDownStridesTheVisibleWindow(): void
    {
        $t = $this->paged();
        foreach ([3, 6, 9] as $expected) {
            [$t, ] = $t->update(new \SugarCraft\Core\Msg\KeyMsg(\SugarCraft\Core\KeyType::PageDown));
            $this->assertSame($expected, $t->cursor);
        }
        [$t, ] = $t->update(new \SugarCraft\Core\Msg\KeyMsg(\SugarCraft\Core\KeyType::PageDown));
        $this->assertSame(9, $t->cursor, 'clamped at the last row');
    }

    public function testPageUpStridesBackAndFloorsAtZero(): void
    {
        $t = $this->paged();
        [$t, ] = $t->update(new \SugarCraft\Core\Msg\KeyMsg(\SugarCraft\Core\KeyType::PageDown));
        [$t, ] = $t->update(new \SugarCraft\Core\Msg\KeyMsg(\SugarCraft\Core\KeyType::PageDown));
        foreach ([3, 0] as $expected) {
            [$t, ] = $t->update(new \SugarCraft\Core\Msg\KeyMsg(\SugarCraft\Core\KeyType::PageUp));
            $this->assertSame($expected, $t->cursor);
        }
        [$t, ] = $t->update(new \SugarCraft\Core\Msg\KeyMsg(\SugarCraft\Core\KeyType::PageUp));
        $this->assertSame(0, $t->cursor, 'floored, never negative');
    }

    public function testHomeAndEndJumpLikeGAndShiftG(): void
    {
        $t = $this->paged();
        [$t, ] = $t->update(new \SugarCraft\Core\Msg\KeyMsg(\SugarCraft\Core\KeyType::End));
        $this->assertSame(9, $t->cursor);
        [$t, ] = $t->update(new \SugarCraft\Core\Msg\KeyMsg(\SugarCraft\Core\KeyType::Home));
        $this->assertSame(0, $t->cursor);
    }

    public function testUnboundedTreePagesTheWholeListInOneStride(): void
    {
        // height 0 = unbounded (W-35 law): one PageDown lands the cursor
        // on the last row — the stride IS the whole visible list.
        $t = $this->paged(0);
        [$t, ] = $t->update(new \SugarCraft\Core\Msg\KeyMsg(\SugarCraft\Core\KeyType::PageDown));
        $this->assertSame(9, $t->cursor);
    }

    public function testPagingKeysAreInertWhileBlurred(): void
    {
        $t = $this->paged()->blur();
        [$same, $cmd] = $t->update(new \SugarCraft\Core\Msg\KeyMsg(\SugarCraft\Core\KeyType::PageDown));
        $this->assertSame($t, $same);
        $this->assertSame(0, $same->cursor, 'update() gates on focus first');
        $this->assertNull($cmd);
    }

    // ─── SW-W13: withUnfocusedSelection pins ───────────────────────

    public function testWithUnfocusedSelectionNullCoercesToDefaultDim(): void
    {
        // Coercion edge: the setter's `?? Style::new()->dim()` fallback
        // makes null RESTORE the default — copy() alone would read a null
        // argument as "keep the current style".
        $tree = Tree::new(Node::leaf('one'))->withSize(20, 0);
        $custom = $tree->withUnfocusedSelection(Style::new()->bold()->italic());
        $this->assertSame("\x1b[1;3m\x1b[0m", $custom->unfocusedSelection->render(''));

        $restored = $custom->withUnfocusedSelection(null);
        $this->assertSame(
            "\x1b[2m\x1b[0m",
            $restored->unfocusedSelection->render(''),
            'null restores the default dim, never keeps the overridden style'
        );
        $this->assertSame(
            "\x1b[1;3m\x1b[0m",
            $custom->unfocusedSelection->render(''),
            'with* returns a new instance; the receiver is untouched'
        );
    }

    public function testUnfocusedSelectionRendersCursorRowByteExact(): void
    {
        // Render path: while blurred, only the cursor row is wrapped in the
        // unfocused style, and the wrap happens AFTER truncation so the
        // zero-width style bytes never eat the cell budget.
        $style = Style::new()->bold()->italic();
        $tree = Tree::new(Node::leaf('one'), Node::leaf('two'))
            ->withSize(20, 0)
            ->withUnfocusedSelection($style)
            ->blur();
        $this->assertSame("\x1b[1;3m    one\x1b[0m\n    two", $tree->view());
        $this->assertSame(
            "    one\n\x1b[1;3m    two\x1b[0m",
            $tree->cursorDown()->view(),
            'the muted wrap follows the cursor'
        );
        $this->assertSame(
            ">   one\n    two",
            $tree->focus()->view(),
            'focused rows carry the loud prefix, never the unfocused style'
        );

        $truncated = Tree::new(Node::leaf('abcdefghij'))
            ->withSize(9, 0)
            ->withUnfocusedSelection($style)
            ->blur();
        $this->assertSame(
            "\x1b[1;3m    abcde\x1b[0m",
            $truncated->view(),
            'the style wraps the truncated line, not the other way round'
        );
    }
}
