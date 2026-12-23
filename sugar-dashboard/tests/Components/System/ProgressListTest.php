<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Tests\Components\System;

use SugarCraft\Dashboard\Components\System\ProgressList;
use SugarCraft\Dashboard\Foundation\Item;
use SugarCraft\Dashboard\Foundation\Sizer;
use SugarCraft\Dashboard\Layout\HAlign;
use SugarCraft\Core\Util\Color;
use SugarCraft\Dashboard\Tests\Support\MemoProbe;
use PHPUnit\Framework\TestCase;

final class ProgressListTest extends TestCase
{
    // ═══════════════════════════════════════════════════════════════
    // Interface conformance
    // ═══════════════════════════════════════════════════════════════

    public function testProgressListImplementsSizer(): void
    {
        $list = ProgressList::new([]);
        $this->assertInstanceOf(Sizer::class, $list);
    }

    public function testProgressListImplementsItem(): void
    {
        $list = ProgressList::new([]);
        $this->assertInstanceOf(Item::class, $list);
    }

    // ═══════════════════════════════════════════════════════════════
    // Basic rendering
    // ═══════════════════════════════════════════════════════════════

    public function testRenderReturnsEmptyForEmptyList(): void
    {
        $list = ProgressList::new([]);
        $rendered = $list->render();

        $this->assertSame('', $rendered);
    }

    public function testRenderReturnsNonEmpty(): void
    {
        $list = ProgressList::new([
            ['label' => 'Task 1', 'progress' => 0.5],
        ]);
        $rendered = $list->render();

        $this->assertNotSame('', $rendered);
    }

    public function testRenderContainsLabel(): void
    {
        $list = ProgressList::new([
            ['label' => 'Downloading files...', 'progress' => 0.75],
        ]);
        $rendered = $list->render();

        $this->assertStringContainsString('Downloading files', $rendered);
    }

    public function testRenderContainsProgressBar(): void
    {
        $list = ProgressList::new([
            ['label' => 'Task', 'progress' => 0.5],
        ]);
        $rendered = $list->render();

        // Should contain progress bar brackets
        $this->assertStringContainsString('[', $rendered);
        $this->assertStringContainsString(']', $rendered);
    }

    // ═══════════════════════════════════════════════════════════════
    // Progress values
    // ═══════════════════════════════════════════════════════════════

    public function testRenderWithFullProgress(): void
    {
        $list = ProgressList::new([
            ['label' => 'Complete', 'progress' => 1.0],
        ]);
        $rendered = $list->render();

        $this->assertStringContainsString('Complete', $rendered);
        $this->assertStringContainsString('100%', $rendered);
    }

    public function testRenderWithZeroProgress(): void
    {
        $list = ProgressList::new([
            ['label' => 'Not started', 'progress' => 0.0],
        ]);
        $rendered = $list->render();

        $this->assertStringContainsString('Not started', $rendered);
        $this->assertStringContainsString('0%', $rendered);
    }

    public function testProgressClampedToOne(): void
    {
        $list = ProgressList::new([
            ['label' => 'Task', 'progress' => 1.5], // Over 1.0
        ]);
        $rendered = $list->render();

        $this->assertStringContainsString('100%', $rendered);
    }

    public function testProgressClampedToZero(): void
    {
        $list = ProgressList::new([
            ['label' => 'Task', 'progress' => -0.5], // Under 0.0
        ]);
        $rendered = $list->render();

        $this->assertStringContainsString('0%', $rendered);
    }

    // ═══════════════════════════════════════════════════════════════
    // Multiple items
    // ═══════════════════════════════════════════════════════════════

    public function testRenderMultipleItems(): void
    {
        $list = ProgressList::new([
            ['label' => 'Task 1', 'progress' => 0.3],
            ['label' => 'Task 2', 'progress' => 0.6],
            ['label' => 'Task 3', 'progress' => 0.9],
        ]);
        $rendered = $list->render();

        $this->assertStringContainsString('Task 1', $rendered);
        $this->assertStringContainsString('Task 2', $rendered);
        $this->assertStringContainsString('Task 3', $rendered);
    }

    public function testRenderMultipleItemsSeparatedByNewline(): void
    {
        $list = ProgressList::new([
            ['label' => 'Task 1', 'progress' => 0.3],
            ['label' => 'Task 2', 'progress' => 0.6],
        ]);
        $rendered = $list->render();

        $this->assertStringContainsString("\n", $rendered);
    }

    // ═══════════════════════════════════════════════════════════════
    // Inner size
    // ═══════════════════════════════════════════════════════════════

    public function testGetInnerSizeReturnsCorrectDimensions(): void
    {
        $list = ProgressList::new([
            ['label' => 'Task', 'progress' => 0.5],
        ]);
        [$w, $h] = $list->innerSize();

        $this->assertGreaterThan(0, $w);
        $this->assertSame(1, $h);
    }

    public function testGetInnerSizeWithMultipleItems(): void
    {
        $list = ProgressList::new([
            ['label' => 'Task 1', 'progress' => 0.3],
            ['label' => 'Task 2', 'progress' => 0.6],
            ['label' => 'Task 3', 'progress' => 0.9],
        ]);
        [$w, $h] = $list->innerSize();

        $this->assertGreaterThan(0, $w);
        $this->assertSame(3, $h);
    }

    public function testGetInnerSizeRespectsHeightOverride(): void
    {
        $list = ProgressList::new([
            ['label' => 'Task 1', 'progress' => 0.3],
            ['label' => 'Task 2', 'progress' => 0.6],
        ])->setSize(50, 1);

        [$w, $h] = $list->innerSize();

        $this->assertSame(1, $h);
    }

    // ═══════════════════════════════════════════════════════════════
    // Withers / fluent API
    // ═══════════════════════════════════════════════════════════════

    public function testWithItemsReturnsNewInstance(): void
    {
        $original = ProgressList::new([['label' => 'Task', 'progress' => 0.5]]);
        $updated = $original->withItems([
            ['label' => 'New Task', 'progress' => 0.8],
        ]);

        $this->assertNotSame($original, $updated);
    }

    public function testWithShowProgressBarsReturnsNewInstance(): void
    {
        $original = ProgressList::new([['label' => 'Task', 'progress' => 0.5]]);
        $updated = $original->withShowProgressBars(false);

        $this->assertNotSame($original, $updated);
    }

    public function testWithShowPercentagesReturnsNewInstance(): void
    {
        $original = ProgressList::new([['label' => 'Task', 'progress' => 0.5]]);
        $updated = $original->withShowPercentages(false);

        $this->assertNotSame($original, $updated);
    }

    public function testWithProgressBarWidthReturnsNewInstance(): void
    {
        $original = ProgressList::new([['label' => 'Task', 'progress' => 0.5]]);
        $updated = $original->withProgressBarWidth(30);

        $this->assertNotSame($original, $updated);
    }

    public function testWithProgressBarWidthClampsToMinimumOne(): void
    {
        // withProgressBarWidth(0) floors to 1: the painted bar is a single
        // cell and measures identically to an explicit width of 1, while a
        // width of 5 paints five cells (S56/D21 — public render()/innerSize()
        // seam, not the private counter).
        $items = [['label' => 'Task', 'progress' => 0.5]];
        $clamped = ProgressList::new($items)->withProgressBarWidth(0);
        $one = ProgressList::new($items)->withProgressBarWidth(1);
        $five = ProgressList::new($items)->withProgressBarWidth(5);

        $this->assertSame($one->innerSize(), $clamped->innerSize());
        $this->assertGreaterThan($clamped->innerSize()[0], $five->innerSize()[0]);

        $strip = static fn (string $s): string => preg_replace('/\x1b\[[0-9;]*m/', '', $s);
        $this->assertStringContainsString('[█]', $strip($clamped->render()));   // one filled cell
        $this->assertStringNotContainsString('[███', $strip($clamped->render())); // never wider than 1
    }

    public function testWithLabelAlignReturnsNewInstance(): void
    {
        $original = ProgressList::new([['label' => 'Task', 'progress' => 0.5]]);
        $updated = $original->withLabelAlign(HAlign::Center);

        $this->assertNotSame($original, $updated);
    }

    public function testSetSizeReturnsNewInstance(): void
    {
        $original = ProgressList::new([['label' => 'Task', 'progress' => 0.5]]);
        $resized = $original->setSize(80, 5);

        $this->assertNotSame($original, $resized);
    }

    // ═══════════════════════════════════════════════════════════════
    // Present memoization sweep (finding sugar-dashboard-265)
    // ═══════════════════════════════════════════════════════════════

    public function testAutoWidthDoesNotReMeasureEveryLabelPerItem(): void
    {
        $items = [
            ['label' => 'Alpha', 'progress' => 0.5],
            ['label' => 'Beta', 'progress' => 0.5],
            ['label' => 'Gamma', 'progress' => 0.5],
        ];
        // A cold render measures the three labels, the one percentage string
        // all three items share, and the three finished lines: seven reads.
        $renderOnly = MemoProbe::delta(ProgressList::class, 'measurements', function () use ($items): void {
            ProgressList::new($items)->render();
        });
        $this->assertSame(7, $renderOnly, '3 labels + 1 shared percentage + 3 finished lines');

        // The layout idiom is to ask the size before painting it. Before the
        // sweep that cost a second full pass over every label and percentage
        // through calculateMaxWidth(); now it must cost nothing extra.
        $sizeThenRender = MemoProbe::delta(ProgressList::class, 'measurements', function () use ($items): void {
            $list = ProgressList::new($items);
            $list->innerSize();
            $list->render();
        });

        $this->assertSame($renderOnly, $sizeThenRender, 'measuring the list before painting it is free');
    }

    public function testRepeatedRenderIsByteStableAndMeasureFree(): void
    {
        $list = ProgressList::new([['label' => 'Alpha', 'progress' => 0.25]])->setSize(40, 1);
        $first = $list->render();

        $measures = MemoProbe::delta(ProgressList::class, 'measurements', function () use ($list): void {
            $list->render();
        });

        $this->assertSame($first, $list->render());
        $this->assertSame(0, $measures, 'a repaint of an unchanged roster measures nothing new');
    }

    public function testOverflowPathMeasuresTheTruncatedLabelOnce(): void
    {
        // 20 bar cells + ' 50%' + the two separators leave 10 cells for a
        // 39-cell label: the truncate leg, not the "no room at all" leg a
        // narrower allocation falls through.
        $list = ProgressList::new([['label' => 'A label far too wide for the allocation', 'progress' => 0.5]])
            ->setSize(36, 1);

        // Count the COLD paint: the assert below would otherwise warm the memo
        // first and the probe would measure nothing but its own hit.
        $measures = MemoProbe::delta(ProgressList::class, 'measurements', function () use ($list): void {
            $list->render();
        });

        // original label, shared percentage, truncated label, finished line —
        // four distinct strings, none of them measured twice.
        $this->assertSame(4, $measures, 'the overflow leg never re-measures the string it just replaced');

        $this->assertStringContainsString('…', $list->render(), 'the overflow path really is taken');

        $repaint = MemoProbe::delta(ProgressList::class, 'measurements', function () use ($list): void {
            $list->render();
        });
        $this->assertSame(0, $repaint, 'the repaint of a memoized roster measures nothing new');
    }

    // ═══════════════════════════════════════════════════════════════
    // Helper methods
    // ═══════════════════════════════════════════════════════════════

    // (S56/D21: the private-state invokePrivate helper is gone — the
    // progressBarWidth floor is now pinned through render()/innerSize().)
}
