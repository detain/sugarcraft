<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Tui\Menu;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Tui\Components\MenuBar;
use SugarCraft\Code\Tui\Menu\MenuCascade;
use SugarCraft\Code\Tui\Menu\MenuNode;
use SugarCraft\Code\Tui\Menu\MenuPanel;
use SugarCraft\Code\Tui\Menu\MenuTree;
use SugarCraft\Code\Tui\Menu\PanelZoneComposer;
use SugarCraft\Code\Theme;
use SugarCraft\Core\Util\Ansi;
use SugarCraft\Core\Util\Sanitize;
use SugarCraft\Core\Util\Width;
use SugarCraft\Mouse\Mark;
use SugarCraft\Style\Style;
use SugarCraft\Widgets\Menu\Menu;

/**
 * The cascade's geometry law, pinned four ways: composited goldens for the
 * root, an entered child, the right-edge flip, and a windowed tall panel;
 * the marked twin rebuilt cell-for-cell off the painted one; the width law
 * swept across every screen width; and the colour tokens lifted straight
 * from `MenuBar::dropdownLines()`.
 *
 * Regenerate goldens with `UPDATE_GOLDENS=1` after an intended change.
 */
final class MenuCascadeTest extends TestCase
{
    private const SENTINEL_OPEN = Sanitize::ZONE_SENTINEL_OPEN;
    private const SENTINEL_CLOSE = Sanitize::ZONE_SENTINEL_CLOSE;

    /**
     * Menu 1 Media: ▶ Play (explicit zone), ✓ ↻ Loop (checked), Shuffle,
     * a separator, an offline (disabled) row, Playlist ▸ (six entries).
     * Menu 2 View: Panes ▸ (Chat, Dock ▸ (Left, Right)), Theme.
     */
    private function mediaTree(): MenuTree
    {
        return MenuTree::new([
            MenuNode::submenu('sub:media', 'Media', [
                MenuNode::command('cmd:play', 'Play', '▶', zone: 'cmd:play'),
                MenuNode::toggle('toggle:loop', 'Loop', true, '↻'),
                MenuNode::toggle('toggle:shuffle', 'Shuffle'),
                MenuNode::separator(),
                MenuNode::command('cmd:offline', 'Karaoke (offline)', enabled: false),
                MenuNode::submenu('sub:playlist', 'Playlist', [
                    MenuNode::command('cmd:pl-1', 'One'),
                    MenuNode::command('cmd:pl-2', 'Two'),
                    MenuNode::command('cmd:pl-3', 'Three'),
                    MenuNode::command('cmd:pl-4', 'Four'),
                    MenuNode::command('cmd:pl-5', 'Five'),
                    MenuNode::command('cmd:pl-6', 'Six'),
                ]),
            ]),
            MenuNode::submenu('sub:view', 'View', [
                MenuNode::submenu('sub:panes', 'Panes', [
                    MenuNode::command('cmd:chat', 'Chat'),
                    MenuNode::submenu('sub:dock', 'Dock', [
                        MenuNode::command('cmd:left', 'Left'),
                        MenuNode::command('cmd:right', 'Right'),
                    ]),
                ]),
                MenuNode::command('cmd:theme', 'Theme'),
            ]),
        ]);
    }

    /** @return list<MenuNode> */
    private function sixteenLongRows(): array
    {
        $rows = [];

        for ($index = 1; $index <= 16; $index++) {
            $rows[] = MenuNode::command(
                'cmd=row-' . $index,
                'Item ' . str_pad((string) $index, 2, '0', STR_PAD_LEFT),
            );
        }

        return $rows;
    }

    public function testClosedCursorLaysOutNothing(): void
    {
        $theme = Theme::dark();
        $tree = $this->mediaTree();

        self::assertSame([], MenuCascade::layout($tree, MenuBar::openOn($tree, 0), $theme, 1, 1, 80, 24));
    }

    public function testRootPanelGoldenAtEightyByTwentyFour(): void
    {
        $tree = $this->mediaTree();
        $cursor = MenuBar::openOn($tree, 1);

        $panels = MenuCascade::layout($tree, $cursor, Theme::dark(), 1, 1, 80, 24);
        self::assertCount(1, $panels);

        $frame = $this->compose($panels, 80, 24);
        $this->assertMenuGolden('root-80x24', $frame);

        $stripped = array_map($this->unmark(...), array_map($this->plain(...), $panels[0]->lines));
        self::assertStringContainsString('├', $stripped[4], 'the separator draws ├─┤');
        self::assertStringContainsString('✓ ↻ Loop', $stripped[2], 'checked toggle carries the check column');
        self::assertStringContainsString('  Shuffle', $stripped[3], 'unchecked toggle keeps a blank column');
        self::assertMatchesRegularExpression('/Playlist +▸/', $stripped[6], 'submenu rows right-align the marker');
    }

    public function testEnteredChildGoldenAtEightyByTwentyFour(): void
    {
        $tree = $this->mediaTree();
        $cursor = $this->openPlaylist($tree);
        self::assertSame([5, 0], MenuBar::rowsOf($cursor));

        $panels = MenuCascade::layout($tree, $cursor, Theme::dark(), 1, 1, 80, 24);
        self::assertCount(2, $panels);

        // The child sits on its parent's highlighted row, flush against the
        // parent's right border.
        self::assertSame($panels[0]->col + $panels[0]->width() - 1, $panels[1]->col);
        self::assertSame($panels[0]->row + 1 + 5, $panels[1]->row);
        self::assertSame([5], $panels[1]->path);

        $this->assertMenuGolden('root-child-80x24', $this->compose($panels, 80, 24));
    }

    public function testFlipLeftGoldenAtTheRightEdge(): void
    {
        $tree = $this->mediaTree();
        $cursor = $this->openPlaylist($tree);

        // Title near the right edge: the root box shifts left to fit, and
        // the child would cross cols on the right, so it flips to the
        // parent's left border.
        $panels = MenuCascade::layout($tree, $cursor, Theme::dark(), 62, 1, 80, 24);
        self::assertCount(2, $panels);

        self::assertSame(60, $panels[0]->col, 'root shifted left to fit the screen');
        self::assertSame($panels[0]->col - $panels[1]->width() + 1, $panels[1]->col, 'child right edge on the parent left border');

        $this->assertMenuGolden('flip-left-80x24', $this->compose($panels, 80, 24));
    }

    public function testWindowedPanelGoldenAtFortyByTwelve(): void
    {
        $tree = MenuTree::new([MenuNode::submenu('sub:long', 'Long', $this->sixteenLongRows())]);
        $cursor = MenuBar::openOn($tree, 1);

        for ($step = 0; $step < 8; $step++) {
            $cursor = MenuBar::keyOn($cursor, 'down')->menu();
        }

        self::assertSame([8], MenuBar::rowsOf($cursor));

        $panels = MenuCascade::layout($tree, $cursor, Theme::dark(), 28, 1, 40, 12);
        self::assertCount(1, $panels);

        $panel = $panels[0];
        // Under the menu bar, never over it, and windowed: two faint `…`
        // rows bracket a slice of 7 that ends with the highlighted row 8.
        self::assertSame(1, $panel->row);
        self::assertSame(11, count($panel->lines));
        self::assertSame(2, $panel->firstRowIndex);
        self::assertSame('menumore:up:2', $panel->zones[1], 'a `…` line answers to the next row behind it');
        self::assertSame('menumore:down:10', $panel->zones[9]);

        $stripped = array_map($this->unmark(...), array_map($this->plain(...), $panel->lines));
        self::assertStringContainsString('…', $stripped[1], 'top ellipsis row');
        self::assertStringContainsString('…', $stripped[9], 'bottom ellipsis row');
        self::assertStringContainsString('Item 03', $stripped[2], 'first displayed row');
        self::assertStringContainsString('Item 09', $stripped[8], 'the highlighted row is the last displayed one');
        $joined = implode('|', $stripped);
        self::assertStringNotContainsString('Item 02', $joined, 'the window drops rows above the slice');
        self::assertStringNotContainsString('Item 10', $joined, 'and rows below it');

        $this->assertMenuGolden('windowed-40x12', $this->compose($panels, 40, 12));
    }

    /** Rows that moved on every hover would be pulled away from under the pointer that lights them. */
    public function testAWindowMovesOnlyAsFarAsTheHighlightAsks(): void
    {
        $tree = MenuTree::new([MenuNode::submenu('sub:long', 'Long', $this->sixteenLongRows())]);
        $first = static function (int $row, int $from) use ($tree): int {
            $menu = MenuBar::hoverOn(MenuBar::openOn($tree, 1), [$row]);
            self::assertNotNull($menu);

            return MenuCascade::layout($tree, $menu, Theme::dark(), 1, 1, 40, 12, starts: ['' => $from])[0]->firstRowIndex;
        };

        foreach (range(4, 10) as $row) {
            self::assertSame(4, $first($row, 4), "row {$row} is in sight already");
        }
        self::assertSame(5, $first(11, 4));
        self::assertSame(3, $first(3, 4));
        self::assertSame(0, $first(1, 4), 'a `…` never stands for one row alone');
        self::assertSame(8, $first(15, 4));
        self::assertSame(8, $first(15, 99), 'a window kept from a longer list is not used past the end');
    }

    public function testHoverPreviewsTheChildAtTheEnteredGeometry(): void
    {
        $tree = $this->mediaTree();
        $hovered = MenuBar::hoverOn(MenuBar::openOn($tree, 1), [5]);
        self::assertNotNull($hovered);
        self::assertSame([5], MenuBar::rowsOf($hovered), 'hover does not enter');
        self::assertNotNull($hovered->preview());

        $theme = Theme::dark();
        $preview = MenuCascade::layout($tree, $hovered, $theme, 1, 1, 80, 24);
        $entered = MenuCascade::layout($tree, $this->openPlaylist($tree), $theme, 1, 1, 80, 24);

        self::assertCount(2, $preview);
        self::assertSame($entered[1]->col, $preview[1]->col);
        self::assertSame($entered[1]->row, $preview[1]->row);

        // A preview opens at its first row; an entered child keeps its own.
        $plainPreview = $this->plain($preview[1]->lines[1]);
        $plainEntered = $this->plain($entered[1]->lines[1]);
        self::assertStringContainsString('One', $plainPreview);
        self::assertStringContainsString('One', $plainEntered);
    }

    public function testMarkedTwinCoversExactlyThePaintedCells(): void
    {
        $tree = $this->mediaTree();
        $cursor = $this->openPlaylist($tree);
        $theme = Theme::dark();

        $painted = MenuCascade::layout($tree, $cursor, $theme, 1, 1, 80, 24, false);
        $marked = MenuCascade::layout($tree, $cursor, $theme, 1, 1, 80, 24, true);

        self::assertCount(2, $marked);
        self::assertSame($this->compose($painted, 80, 24), $this->compose($marked, 80, 24), 'both twins paint the same frame');

        // The explicit zone rides the row that carries it…
        self::assertSame(
            Mark::zone('cmd:play', $painted[0]->lines[1]),
            $marked[0]->lines[1],
        );
        // …while derived zones number rows 1-based from the ROOT, and the
        // menu index never appears.
        self::assertSame(Mark::zone('menuitem:2', $painted[0]->lines[2]), $marked[0]->lines[2]);
        self::assertSame(Mark::zone('menuitem:6', $painted[0]->lines[6]), $marked[0]->lines[6]);
        self::assertSame(Mark::zone('menuitem:6.1', $painted[1]->lines[1]), $marked[1]->lines[1]);
        self::assertSame(Mark::zone('menuitem:6.6', $painted[1]->lines[6]), $marked[1]->lines[6]);

        // Separators and disabled rows are drawn, never clickable.
        self::assertStringNotContainsString(self::SENTINEL_OPEN, $marked[0]->lines[4]);
        self::assertStringNotContainsString(self::SENTINEL_OPEN, $marked[0]->lines[5]);
        // Borders never carry a zone.
        self::assertStringNotContainsString(self::SENTINEL_OPEN, $marked[0]->lines[0]);
    }

    public function testPlainPanelsCarryEachLinesClickIdAndNullOffTheRows(): void
    {
        $tree = $this->mediaTree();
        $panels = MenuCascade::layout($tree, $this->openPlaylist($tree), Theme::dark(), 1, 1, 80, 24, false);

        self::assertSame(
            [null, 'cmd:play', 'menuitem:2', 'menuitem:3', null, null, 'menuitem:6', null],
            $panels[0]->zones,
            'borders, the separator and the disabled row carry no id; the explicit zone wins',
        );
        self::assertCount(count($panels[1]->lines), $panels[1]->zones);
        self::assertSame('menuitem:6.1', $panels[1]->zones[1]);
    }

    public function testTheComposerGivesEachCellToTheLastPanelCoveringIt(): void
    {
        $line = str_repeat('x', 20);
        $parent = MenuPanel::new(1, 0, [$line, $line, $line], [], [], 0, [null, 'menuitem:1', 'menuitem:2']);
        // A child right-aligned over the MIDDLE of its parent's row 1: the
        // row shows on both sides of it.
        $child = MenuPanel::new(5, 1, ['xxxx', 'xxxx'], [], [0], 0, [null, 'menuitem:1.1']);

        $scanner = \SugarCraft\Mouse\Scanner::new();
        $scanner->scan(implode("\n", PanelZoneComposer::compose([$parent, $child], 80, 24)), 80);

        self::assertSame('menuitem:1', $scanner->hit(12, 2)?->id, 'the wider visible run keeps the row id');
        self::assertStringStartsWith(PanelZoneComposer::INERT_PREFIX, (string) $scanner->hit(2, 2)?->id, 'the narrower run absorbs');
        self::assertStringStartsWith(PanelZoneComposer::INERT_PREFIX, (string) $scanner->hit(6, 2)?->id, 'the child\'s border is the child\'s');
        self::assertSame('menuitem:1.1', $scanner->hit(6, 3)?->id, 'the child row owns its cells');
        self::assertSame('menuitem:2', $scanner->hit(15, 3)?->id, 'the next parent row answers on its wide side of the child');
        self::assertStringStartsWith(PanelZoneComposer::INERT_PREFIX, (string) $scanner->hit(3, 1)?->id, 'the top border absorbs');
        self::assertNull($scanner->hit(25, 2), 'cells no panel covers are no zone');

        // A frame too short for the child spends its last row on the `…`
        // continuation: that row answers to no row.
        $clipped = \SugarCraft\Mouse\Scanner::new();
        $clipped->scan(implode("\n", PanelZoneComposer::compose([$parent], 80, 2)), 80);
        self::assertNull($clipped->get('menuitem:1'), 'the continuation row is not the row it replaced');
        self::assertNull($clipped->get('menuitem:2'), 'and rows past the frame were never painted');
    }

    public function testTheComposerKeepsUnderZonesOnTheCellsTheBoxLeaves(): void
    {
        $panel = MenuPanel::new(8, 0, [str_repeat('x', 8), str_repeat('x', 8)], [], [], 0, [null, 'menuitem:1']);

        // Row 0 carries a pane-header run the box splits; row 1 a divider
        // seam wholly left of it; row 3 a zone NO panel covers — compose
        // answers for covered rows only, the untouched ones merge as-is.
        $under = [
            0 => Mark::zone('header:pane1', str_repeat(' ', 20)),
            1 => Mark::zone('divider:l4', str_repeat(' ', 1)) . str_repeat(' ', 19),
            3 => Mark::zone('far:zone', str_repeat(' ', 3)) . str_repeat(' ', 17),
        ];

        $composed = PanelZoneComposer::compose([$panel], 20, 24, $under);
        self::assertSame([0, 1], array_keys($composed), 'an uncovered row is not the composer to write');

        $scanner = \SugarCraft\Mouse\Scanner::new();
        $scanner->scan(implode("\n", $composed), 20);

        self::assertSame('header:pane1', $scanner->hit(3, 1)?->id, 'the wider uncovered piece of a split under-zone keeps the id');
        self::assertNull($scanner->hit(18, 1), 'the narrower piece goes unmarked: the scanner refuses a repeated id');
        self::assertStringStartsWith(PanelZoneComposer::INERT_PREFIX, (string) $scanner->hit(10, 1)?->id, 'the box owns its own cells');
        self::assertSame('divider:l4', $scanner->hit(1, 2)?->id, 'a seam clear of the box stays grabbable beside the lit row');
        self::assertSame('menuitem:1', $scanner->hit(10, 2)?->id);
        self::assertNull($scanner->hit(2, 4), 'row 3 never entered the composer');
    }

    public function testTheComposerIgnoresUnderRowsOutsideItsBandAndEmptyLines(): void
    {
        $line = str_repeat('x', 10);
        $panel = MenuPanel::new(1, 2, [$line], [], [], 0, [null]);

        $composed = PanelZoneComposer::compose([$panel], 10, 24, [
            0 => Mark::zone('header:above', str_repeat(' ', 10)),
            2 => '',
            5 => Mark::zone('header:below', str_repeat(' ', 10)),
        ]);

        self::assertSame([2], array_keys($composed));
        $scanner = \SugarCraft\Mouse\Scanner::new();
        $scanner->scan(implode("\n", $composed), 10);
        self::assertStringStartsWith(PanelZoneComposer::INERT_PREFIX, (string) $scanner->hit(5, 1)?->id, 'the covered row answers to the box alone');
    }

    public function testEveryZoneIdCarriesItsDottedDropdownPath(): void
    {
        $tree = $this->mediaTree();
        $cursor = $this->walk(MenuBar::openOn($tree, 2), 'enter', 'down', 'right');
        self::assertSame([0, 1, 0], MenuBar::rowsOf($cursor));

        $panels = MenuCascade::layout($tree, $cursor, Theme::dark(), 1, 1, 80, 24, true);
        self::assertCount(3, $panels);

        // root row 1 (Panes) = menuitem:1 → dock row 2 = menuitem:1.2 →
        // dock child row 1 (Left) = menuitem:1.2.1
        self::assertStringContainsString(self::SENTINEL_OPEN . 'menuitem:1' . self::SENTINEL_CLOSE, $panels[0]->lines[1]);
        self::assertStringContainsString(self::SENTINEL_OPEN . 'menuitem:1.2.1' . self::SENTINEL_CLOSE, $panels[2]->lines[1]);
    }

    public function testWidthLawHoldsAtEveryScreenWidthOnTheDeepestPath(): void
    {
        $tree = $this->mediaTree();
        $cursor = $this->walk(MenuBar::openOn($tree, 2), 'enter', 'down', 'right');

        foreach ([20, 28, 40, 60, 80, 120, 160, 200] as $cols) {
            foreach ([false, true] as $marked) {
                $panels = MenuCascade::layout($tree, $cursor, Theme::dark(), 1, 1, $cols, 24, $marked);
                self::assertGreaterThan(1, count($panels), 'deepest path renders at ' . $cols);

                foreach ($panels as $panel) {
                    self::assertGreaterThanOrEqual(1, $panel->col);
                    self::assertLessThanOrEqual($cols, $panel->col + $panel->width() - 1);

                    foreach ($panel->lines as $line) {
                        self::assertLessThanOrEqual(
                            $cols,
                            Width::string($this->unmark($this->plain($line))),
                            'panel line exceeds cols at width ' . $cols . ': ' . $this->plain($line),
                        );
                    }
                }
            }
        }
    }

    public function testRowsRideTheSameTokensMenuBarDropdownLinesUses(): void
    {
        $theme = Theme::dark();
        $prefix = static fn (Style $style): string => explode('x', $style->render('x'))[0];

        $border = $prefix(Style::new()->foreground($theme->border));
        $foreground = $prefix(Style::new()->foreground($theme->shellForeground));
        $primary = $prefix(Style::new()->foreground($theme->shellPrimary)->bold());
        $muted = $prefix(Style::new()->foreground($theme->shellMuted));

        $tree = $this->mediaTree();
        $panels = MenuCascade::layout($tree, MenuBar::openOn($tree, 1), $theme, 1, 1, 80, 24);
        $root = $panels[0];

        self::assertStringContainsString($border, $root->lines[0]);
        self::assertStringContainsString($primary, $root->lines[1], 'the highlighted row is shellPrimary + bold');
        self::assertStringContainsString($foreground, $root->lines[2]);
        self::assertStringContainsString($muted, $root->lines[5], 'a disabled row is shellMuted');
    }

    /** Walk the cursor from a closed bar down to an ENTERED Playlist child. */
    private function openPlaylist(MenuTree $tree): Menu
    {
        $cursor = MenuBar::openOn($tree, 1);

        // [0] Play -> [1] Loop -> [2] Shuffle -> [5] Playlist (skips the
        // separator and the disabled offline row).
        for ($step = 0; $step < 3; $step++) {
            $cursor = MenuBar::keyOn($cursor, 'down')->menu();
        }

        self::assertSame([5], MenuBar::rowsOf($cursor));

        return MenuBar::keyOn($cursor, 'enter')->menu();
    }

    /** Feed $keys to $menu in order, as the bar's keyboard does. */
    private function walk(Menu $menu, string ...$keys): Menu
    {
        foreach ($keys as $key) {
            $menu = MenuBar::keyOn($menu, $key)->menu();
        }

        return $menu;
    }

    /** @param list<MenuPanel> $panels */
    private function compose(array $panels, int $cols, int $rows): string
    {
        $grid = array_fill(0, $rows, array_fill(0, $cols, ' '));

        foreach ($panels as $panel) {
            foreach ($panel->lines as $offset => $line) {
                $y = $panel->row + $offset;

                if ($y >= $rows) {
                    continue;
                }

                $characters = mb_str_split($this->unmark($this->plain($line)));
                $x = $panel->col - 1;

                foreach ($characters as $character) {
                    if ($x >= 0 && $x < $cols) {
                        $grid[$y][$x] = $character;
                    }

                    $x += Width::string($character);
                }
            }
        }

        return implode("\n", array_map(
            static fn (array $rowLine): string => rtrim(implode('', $rowLine)),
            $grid,
        ));
    }

    private function plain(string $line): string
    {
        return Ansi::strip($line);
    }

    /** Strip Mark::zone sentinel+id wrappers, leaving the painted cells. */
    private function unmark(string $line): string
    {
        while (true) {
            $open = strpos($line, self::SENTINEL_OPEN);

            if ($open === false) {
                return $line;
            }

            $close = strpos($line, self::SENTINEL_CLOSE, $open);

            if ($close === false) {
                return $line;
            }

            $line = substr($line, 0, $open) . substr($line, $close + strlen(self::SENTINEL_CLOSE));
        }
    }

    private function assertMenuGolden(string $name, string $actual): void
    {
        $path = __DIR__ . '/golden/' . $name . '.txt';

        if (getenv('UPDATE_GOLDENS') === '1') {
            file_put_contents($path, $actual . "\n");
        }

        $this->assertFileExists($path, 'no golden at ' . $path . '; run with UPDATE_GOLDENS=1 to create it');
        $this->assertSame(file_get_contents($path), $actual . "\n", 'golden drift at ' . $name);
    }
}
