<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Tests\Components\Modal;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use SugarCraft\Core\Util\Width;
use SugarCraft\Dashboard\Components\Modal\MultiselectModal;
use SugarCraft\Dashboard\Foundation\SizedItem;
use SugarCraft\Style\Style;

/**
 * D-70 (finding sugar-dashboard-069): MultiselectModal answers the same
 * SizedItem channel the layout hosts measure, and its selection state has
 * a visible cursor surface.
 *
 * S45 (finding sugar-dashboard-125): the cursor tracks focus, not the
 * minimum selection — toggling never moves it — and the cursor row wears
 * a host-configurable emphasis Style instead of a bare '>'.
 */
final class MultiselectModalTest extends TestCase
{
    public function testImplementsTheSizedItemContract(): void
    {
        $modal = MultiselectModal::new(['One', 'Two'], 'Pick');
        $this->assertInstanceOf(SizedItem::class, $modal);
        $natural = $modal->innerSize();
        $this->assertSame(3, $natural[1], 'title + two option rows');
        $this->assertSame(
            max(array_map(
                static fn(string $l): int => Width::string($l),
                explode("\n", $modal->render()),
            )),
            $natural[0],
            'innerSize width is the widest painted row',
        );
    }

    /**
     * sugar-dashboard-006: an empty modal (no options, no title, no width
     * allocation) reaches max() over the empty row list and PHP 8 throws
     * ValueError — the SizedItem channel a layout host measures must answer
     * the empty state, not crash it.
     */
    public function testEmptyModalMeasuresZeroWithoutThrowing(): void
    {
        $modal = MultiselectModal::new([]);
        $this->assertSame([0, 0], $modal->innerSize(), 'an unallocated empty modal measures zero by zero');
    }

    public function testSetSizeIsHonoredByInnerSize(): void
    {
        $modal = MultiselectModal::new(['One', 'Two'], 'Pick')->setSize(20, 6);
        $this->assertSame([20, 6], $modal->innerSize());
    }

    public function testFirstSelectedRowCarriesTheCursor(): void
    {
        $modal = MultiselectModal::new(['One', 'Two', 'Three'], 'Pick')
            ->withSelectedIndices([2, 0]);
        $lines = explode("\n", $modal->render());
        $this->assertSame("\e[1m> [x] One\e[0m", $lines[1], 'the first selected index decorates, bold-emphasised by default');
        $this->assertSame('  [x] Three', $lines[3], 'other checked rows keep the plain prefix');
    }

    public function testNoSelectionRendersNoCursor(): void
    {
        $modal = MultiselectModal::new(['One'], 'Pick');
        $this->assertStringNotContainsString('>', $modal->render());
    }

    public function testWindowKeepsTheCursorVisible(): void
    {
        $options = array_map(static fn(int $i): string => sprintf('Opt %02d', $i), range(1, 10));
        $modal = MultiselectModal::new($options, 'Pick')
            ->withSelectedIndices([9])
            ->setSize(20, 4);
        $lines = explode("\n", $modal->render());
        $this->assertCount(4, $lines, 'title + three windowed rows');
        $this->assertStringContainsString('> [x] Opt 10', $lines[3]);
        $this->assertStringNotContainsString('Opt 01', $lines[1] . $lines[2], 'window slid to the cursor');
        foreach ($lines as $line) {
            $this->assertLessThanOrEqual(20, Width::string($line), 'SGR bytes never inflate the cell budget');
        }
    }

    public function testRowsFitTheWidthAllocation(): void
    {
        $modal = MultiselectModal::new([str_repeat('X', 40)], 'Ti')->setSize(12, 0);
        foreach (explode("\n", $modal->render()) as $line) {
            $this->assertLessThanOrEqual(12, Width::string($line));
        }
    }

    public function testSelectionSurvivesTheToggleChain(): void
    {
        $modal = MultiselectModal::new(['A', 'B'])->toggle(1)->toggle(0);
        $lines = explode("\n", $modal->render());
        $this->assertSame('  [x] A', $lines[0], 'both toggled items stay checked');
        $this->assertSame(
            "\e[1m> [x] B\e[0m",
            $lines[1],
            'S45: the cursor parked on B (the then-min selection) when A was toggled and did not chase the min',
        );
    }

    /**
     * S45 acceptance (finding sugar-dashboard-125): the '>' marker tracks
     * focus, not the minimum selection — toggling the checked minimum item
     * must leave the cursor parked on its row.
     */
    public function testTogglingMinItemDoesNotMoveCursor(): void
    {
        $modal = MultiselectModal::new(['One', 'Two', 'Three'], 'Pick')
            ->withSelectedIndices([0, 1, 2]);
        $before = explode("\n", $modal->render());
        $after = explode("\n", $modal->toggle(0)->render());
        $this->assertSame("\e[1m> [x] One\e[0m", $before[1], 'the cursor starts on the min row');
        $this->assertSame("\e[1m> [ ] One\e[0m", $after[1], 'toggling the min item leaves the cursor parked, now unchecked');
        $this->assertSame('  [x] Two', $after[2], 'the next checked row does not steal the marker');
    }

    public function testCursorParksOnFocusNotSelection(): void
    {
        $modal = MultiselectModal::new(['A', 'B', 'C'], 'Pick')
            ->withSelectedIndices([0, 1])
            ->withCursor(2);
        $lines = explode("\n", $modal->render());
        $this->assertSame("\e[1m> [ ] C\e[0m", $lines[3], 'an explicit park decorates even an unchecked row');
        $toggled = explode("\n", $modal->toggle(0)->render());
        $this->assertSame("\e[1m> [ ] C\e[0m", $toggled[3], 'toggle keeps the parked focus');
        $this->assertSame('  [x] B', $toggled[2], 'the remaining checked row stays plain');
    }

    public function testReleasingTheParkReturnsToDerivedDefault(): void
    {
        $modal = MultiselectModal::new(['A', 'B'], 'Pick')
            ->withSelectedIndices([0])
            ->withCursor(1)
            ->withCursor(null);
        $this->assertSame(
            "\e[1m> [x] A\e[0m",
            explode("\n", $modal->render())[1],
            'un-parked, the cursor rides the first selected row again',
        );
    }

    public function testWithCursorRejectsRowPastTheEnd(): void
    {
        $modal = MultiselectModal::new(['A', 'B']);
        $this->expectException(InvalidArgumentException::class);
        $modal->withCursor(2);
    }

    public function testWithCursorRejectsNegativeRow(): void
    {
        $modal = MultiselectModal::new(['A', 'B']);
        $this->expectException(InvalidArgumentException::class);
        $modal->withCursor(-1);
    }

    /**
     * Finding sugar-dashboard-125 second clause: the cursor row is no
     * longer a bare '>' — it carries the default bold emphasis.
     */
    public function testSelectionEmphasisIsStyled(): void
    {
        $modal = MultiselectModal::new(['A', 'B'])->withSelectedIndices([1]);
        $lines = explode("\n", $modal->render());
        $this->assertSame("\e[1m> [x] B\e[0m", $lines[1], 'the cursor row wears the default bold VO');
        $this->assertSame('  [ ] A', $lines[0], 'plain rows carry no SGR');
    }

    public function testSelectionEmphasisIsHostConfigurable(): void
    {
        $plain = MultiselectModal::new(['A', 'B'])
            ->withSelectedIndices([0])
            ->withSelectionStyle(Style::new());
        $this->assertSame('> [x] A', explode("\n", $plain->render())[0], 'Style::new() restores the plain bytes');

        $underlined = MultiselectModal::new(['A', 'B'])
            ->withSelectedIndices([0])
            ->withSelectionStyle(Style::new()->underline());
        $this->assertSame("\e[4m> [x] A\e[0m", explode("\n", $underlined->render())[0], 'the host VO paints instead of the default');
    }
}
