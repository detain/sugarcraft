<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Tests\Components\Modal;

use PHPUnit\Framework\TestCase;
use SugarCraft\Core\Util\Width;
use SugarCraft\Dashboard\Components\Modal\ListModal;

final class ListModalTest extends TestCase
{
    public function testListModalWithOnEdit(): void
    {
        $items = ['Item 1', 'Item 2', 'Item 3'];
        $modal = ListModal::new($items)
            ->withOnEdit(static fn(...$args): ?string => null)
            ->withEditHint('[E]dit');

        $rendered = $modal->render();
        $this->assertStringContainsString('[E]dit', $rendered);
    }

    public function testListModalWithOnDelete(): void
    {
        $items = ['Item 1', 'Item 2', 'Item 3'];
        $modal = ListModal::new($items)
            ->withOnDelete(static fn(...$args): ?string => null)
            ->withDeleteHint('[D]elete');

        $rendered = $modal->render();
        $this->assertStringContainsString('[D]elete', $rendered);
    }

    public function testListModalRendersEditDeleteHints(): void
    {
        $items = ['Apple', 'Banana', 'Cherry'];
        $modal = ListModal::new($items)
            ->withOnEdit(static fn(...$args): ?string => null)
            ->withOnDelete(static fn(...$args): ?string => null)
            ->withEditHint('[E]dit')
            ->withDeleteHint('[D]elete');

        $rendered = $modal->render();
        $this->assertStringContainsString('[E]dit [D]elete', $rendered);
        $this->assertStringContainsString('Apple', $rendered);
        $this->assertStringContainsString('Banana', $rendered);
        $this->assertStringContainsString('Cherry', $rendered);
    }

    public function testListModalWithoutCallbacks(): void
    {
        $items = ['Alpha', 'Beta'];
        $modal = ListModal::new($items);
        $rendered = $modal->render();

        $this->assertStringNotContainsString('[E]dit', $rendered);
        $this->assertStringNotContainsString('[D]elete', $rendered);
    }

    // ═══ S44 (finding sugar-dashboard-126): the host owns the keys ═══

    public function testWiredActionWithoutHostLabelPaintsNoBinding(): void
    {
        // README "Keyboard, focus, mouse and resize contract": nothing under
        // Components\ consumes keys, so it must not advertise one either.
        // The old class hardcoded '[E]dit'/'[D]elete'; a wired callback with
        // no host-supplied label now paints the items and nothing else.
        $modal = ListModal::new(['Alpha'])
            ->withOnEdit(static fn(...$args): ?string => null)
            ->withOnDelete(static fn(...$args): ?string => null);

        $this->assertSame('  Alpha', $modal->render());
    }

    public function testHintLabelWithoutWiredActionPaintsNoRow(): void
    {
        // The other half of the honesty law: a label for an action that is
        // not wired would advertise a dead key.
        $modal = ListModal::new(['Alpha'])
            ->withEditHint('[E]dit')
            ->withDeleteHint('[D]elete');

        $this->assertSame('  Alpha', $modal->render());
    }

    // ═══ S44: empty list paints the Feedback EmptyState ═══

    public function testEmptyListRendersEmptyState(): void
    {
        $rendered = ListModal::new([])->render();
        $this->assertStringContainsString('📭', $rendered);
        $this->assertStringContainsString('Nothing here yet', $rendered);

        $boxed = ListModal::new([])->setSize(40, 0)->render();
        $this->assertStringContainsString('Nothing here yet', $boxed);
        foreach (explode("\n", $boxed) as $row) {
            $this->assertLessThanOrEqual(40, Width::string($row), 'empty state stays inside the box');
        }
    }

    public function testEmptyListKeepsHeaderRows(): void
    {
        $rendered = ListModal::new([], 'Inbox')
            ->withOnEdit(static fn(...$args): ?string => null)
            ->withEditHint('[E]dit')
            ->render();
        $this->assertStringStartsWith("Inbox\n[E]dit\n", $rendered);
        $this->assertStringContainsString('Nothing here yet', $rendered);
    }

    // ═══ D-69 (finding sugar-dashboard-064): the allocation is READ ═══

    public function testUnallocatedRenderStaysNatural(): void
    {
        $modal = ListModal::new(['Item 00', 'Item 01'], 'T')
            ->withOnEdit(static fn(...$args): ?string => null)
            ->withEditHint('[E]dit')
            ->withSelectedIndex(0);
        $this->assertSame("T\n[E]dit\n> Item 00\n  Item 01", $modal->render());

        $long = ListModal::new([str_repeat('X', 40)])->render();
        $this->assertStringContainsString(str_repeat('X', 40), $long, 'no width = no truncation');
    }

    public function testSetSizeTruncatesRowsToAllocation(): void
    {
        $modal = ListModal::new([str_repeat('X', 40), 'short'])->setSize(12, 0);
        $rows = explode("\n", $modal->render());
        foreach ($rows as $row) {
            $this->assertLessThanOrEqual(12, Width::string($row), 'rows fit the allocation');
        }
        $this->assertSame(12, Width::string($rows[0]), 'the over-long row lands exactly on the budget');
        $this->assertStringEndsWith('…', $rows[0], 'the cut tail is announced, not silent (S44)');
    }

    // ═══ S44: windowed render announces hidden rows + n/m count ═══

    public function testSetSizeWindowsItemsAroundSelection(): void
    {
        $items = array_map(static fn(int $i): string => sprintf('Item %02d', $i), range(0, 9));
        $rendered = ListModal::new($items)->setSize(20, 4)->withSelectedIndex(9)->render();
        $rows = explode("\n", $rendered);
        $this->assertCount(4, $rows);
        $this->assertStringContainsString('Item 09', $rendered);
        $this->assertStringContainsString('Item 08', $rendered);
        $this->assertStringNotContainsString('Item 00', $rendered);
        $this->assertStringNotContainsString('Item 07', $rendered, 'zero-pad labels dodge substring collisions');
        $this->assertSame('▲ +8', $rows[0], 'eight hidden rows above are announced (S44)');
        $this->assertSame('2/10', $rows[3], 'n/m count row: two of ten visible');
        $this->assertStringNotContainsString('▼', $rendered, 'nothing hides below a window pinned to the end');
    }

    public function testWindowedTopShowsBottomIndicatorAndCount(): void
    {
        $items = array_map(static fn(int $i): string => sprintf('Item %02d', $i), range(0, 9));
        $rendered = ListModal::new($items)->setSize(20, 4)->render();
        $rows = explode("\n", $rendered);
        $this->assertSame('  Item 00', $rows[0]);
        $this->assertSame('  Item 01', $rows[1]);
        $this->assertSame('▼ +8', $rows[2], 'eight hidden rows below are announced');
        $this->assertSame('2/10', $rows[3]);
        $this->assertStringNotContainsString('▲', $rendered, 'a window at the head has nothing above');
    }

    public function testWindowedMiddleShowsBothIndicators(): void
    {
        $items = array_map(static fn(int $i): string => sprintf('Item %02d', $i), range(0, 9));
        $rendered = ListModal::new($items)->setSize(20, 4)->withSelectedIndex(4)->render();
        $rows = explode("\n", $rendered);
        $this->assertCount(4, $rows);
        $this->assertSame('▲ +4', $rows[0]);
        $this->assertSame('> Item 04', $rows[1]);
        $this->assertSame('▼ +5', $rows[2]);
        $this->assertSame('1/10', $rows[3]);
    }

    public function testWindowThatFitsPaintsNoChrome(): void
    {
        $rendered = ListModal::new(['Item 00', 'Item 01'])->setSize(20, 4)->render();
        $this->assertSame("  Item 00\n  Item 01", $rendered, 'an unclipped window needs no indicators');
    }

    public function testTinyBudgetKeepsOneItemRowFloor(): void
    {
        $items = array_map(static fn(int $i): string => sprintf('Item %02d', $i), range(0, 9));
        $rendered = ListModal::new($items)->setSize(20, 1)->withSelectedIndex(9)->render();
        $this->assertStringContainsString('> Item 09', $rendered, 'the one-row floor survives chrome pressure');
    }

    public function testSelectionBeyondEndRendersWithoutCursor(): void
    {
        $items = array_map(static fn(int $i): string => sprintf('Item %02d', $i), range(0, 9));
        $rendered = ListModal::new($items)->withSelectedIndex(999)->render();
        $this->assertStringNotContainsString('> ', $rendered, 'a past-end selection shows no phantom cursor');
        $this->assertCount(10, explode("\n", $rendered));
    }

    public function testCallbackWithersCarryTheWholeState(): void
    {
        $items = array_map(static fn(int $i): string => sprintf('Item %02d', $i), range(0, 9));
        $modal = ListModal::new($items)
            ->setSize(20, 4)
            ->withSelectedIndex(9)
            ->withOnEdit(static fn(...$args): ?string => null)
            ->withEditHint('[E]dit');
        $rendered = $modal->render();
        $this->assertStringContainsString('> Item 09', $rendered, 'the callback wither kept the cursor');
        $this->assertStringContainsString('▲ +9', $rendered, 'the window survived the rebuild');
        $this->assertStringNotContainsString('Item 00', $rendered, 'the window survived the rebuild');

        $both = $modal->withOnDelete(static fn(...$args): ?string => null)
            ->withDeleteHint('[D]elete')
            ->render();
        $this->assertStringContainsString('[E]dit [D]elete', $both);
        $this->assertStringContainsString('> Item 09', $both, 'both carries compose');
    }

    public function testHintWithersCarryAllocationAndCursor(): void
    {
        $items = array_map(static fn(int $i): string => sprintf('Item %02d', $i), range(0, 9));
        $modal = ListModal::new($items, 'List')
            ->withOnEdit(static fn(...$args): ?string => null)
            ->setSize(20, 4)
            ->withSelectedIndex(9)
            ->withEditHint('[E]dit');
        $rendered = $modal->render();
        $rows = explode("\n", $rendered);
        // Title + hint header, budget 2: the one-row floor with chrome is
        // the sanctioned survivor of a too-small allocation.
        $this->assertSame('List', $rows[0]);
        $this->assertSame('[E]dit', $rows[1], 'the hint wither carried the wired action');
        $this->assertStringContainsString('> Item 09', $rendered, 'the hint wither kept allocation+cursor');
        $this->assertStringNotContainsString('Item 00', $rendered);
    }

    public function testInnerSizeReportsTheWindowedBox(): void
    {
        $items = array_map(static fn(int $i): string => sprintf('Item %02d', $i), range(0, 9));
        $modal = ListModal::new($items, 'List')
            ->withOnEdit(static fn(...$args): ?string => null)
            ->withEditHint('[E]dit');
        $natural = $modal->innerSize();
        $this->assertSame(9, $natural[0], 'title 4, hints 6, rows are 2 cells plus a 7-cell label');
        $this->assertSame(12, $natural[1], 'two header rows plus all ten items');

        $boxed = $modal->setSize(20, 6)->innerSize();
        $this->assertSame([20, 6], $boxed, 'header rows survive, the item window plus chrome fills the rest');

        $tight = $modal->setSize(20, 4)->innerSize();
        $this->assertSame([20, 5], $tight, 'budget 2: the one-row floor and its chrome overflow honestly');
    }

    public function testInnerSizeMatchesRenderedRows(): void
    {
        $items = array_map(static fn(int $i): string => sprintf('Item %02d', $i), range(0, 9));
        foreach ([['h' => 0], ['h' => 3], ['h' => 4], ['h' => 6], ['h' => 12]] as $case) {
            $modal = ListModal::new($items, 'List')
                ->withSelectedIndex(4)
                ->setSize(20, $case['h']);
            $this->assertSame(
                count(explode("\n", $modal->render())),
                $modal->innerSize()[1],
                "innerSize lies at height {$case['h']}",
            );
        }
    }

    public function testInnerSizeEmptyListCountsTheEmptyState(): void
    {
        [$w, $h] = ListModal::new([])->innerSize();
        $this->assertSame(2, $h, 'icon + title rows');
        $this->assertGreaterThan(0, $w);

        $this->assertSame(
            count(explode("\n", ListModal::new([])->render())),
            $h,
            'the empty box is as tall as the bytes it paints',
        );
    }
}
