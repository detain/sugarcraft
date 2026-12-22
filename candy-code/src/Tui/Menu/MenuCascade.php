<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tui\Menu;

use SugarCraft\Code\Theme;
use SugarCraft\Code\Tui\ScreenReaderMode;
use SugarCraft\Core\Util\Width;
use SugarCraft\Mouse\Mark;
use SugarCraft\Style\Style;
use SugarCraft\Widgets\Menu\Menu;

/**
 * Turns a {@see MenuTree} and the sugar-widgets {@see Menu} that navigates
 * it (built over {@see MenuTree::items()}, so its cursor path indexes the
 * tree directly) into painted {@see MenuPanel} boxes — the whole geometry of
 * a nested cascade:
 *
 *  - the root panel hangs under the open menu's title (`titleCol`, 1-based,
 *    `top`, 0-based line) and shifts left when it would cross `cols`;
 *  - every entered submenu, and a merely HOVERED one ({@see Menu::preview()}), is
 *    placed on its parent's highlighted row, flush against the parent's
 *    right border; when that crosses the screen the child flips to the
 *    parent's left border, and when neither side fits it right-aligns to
 *    the screen;
 *  - a panel taller than the band left below its top is first shifted up,
 *    as far as `top`, then — still too tall — windowed so that the
 *    highlighted row shows, with one faint `…` row per clipped side; that
 *    row's zone ({@see MORE_PREFIX}) names the next row behind it, which is
 *    how a pointer scrolls the list;
 *  - rows render `✓`/blank check columns for toggles, `icon label` for
 *    everything, a right-aligned ` ▸` on submenu rows, and `├───┤` rules
 *    for separators;
 *  - colours ride the tokens `MenuBar::dropdownLines()` uses — `border` for
 *    the box, `shellForeground` for rows, `shellPrimary` + bold for the
 *    highlight, `shellMuted` for disabled rows;
 *  - in `marked` mode every SELECTABLE row line is wrapped in
 *    `Mark::zone($node->zone ?? 'menuitem:<dot-path>')`, the dot-path
 *    being the 1-based row indexes of the panels down to this row WITHOUT
 *    the menu index (root row 3 is `menuitem:3`; row 1 of the submenu it
 *    opened is `menuitem:3.1`), so the marked twin covers exactly the cells
 *    the painted twin shows;
 *  - width law: no panel line's VISIBLE cells — either twin — are wider
 *    than `cols`; zone sentinels and their id bytes are click metadata,
 *    excluded from the measure (see {@see MenuPanel::width()}).
 *
 * Layout is pure: it reads the menu's cursor path, its preview and its
 * closed state, and the tree, writes
 * nothing, and never reorders panels — later panels composite over earlier
 * ones by paint order (child borders over parent rows, Windows-style).
 */
final class MenuCascade
{
    /** Zone-id prefix of every clickable row that carries no explicit zone. */
    public const ZONE_PREFIX = 'menuitem:';

    /**
     * Zone-id prefix of a `…` line: the direction it stands for (`up:` or
     * `down:`), then the dot-path of the nearest hidden row. Pointing at it
     * lights that row; it never runs one, since nobody has seen it yet.
     */
    public const MORE_PREFIX = 'menumore:';

    /**
     * @param array<string, int> $starts by {@see MenuPanel::key()}, the first row each panel showed when it was last
     *                                   painted ({@see MenuPanel::$firstRowIndex}); a panel not in it begins at its top
     *
     * @return list<MenuPanel> root first, then each entered panel, then the
     *                         hovered preview — paint in this order
     */
    public static function layout(
        MenuTree $tree,
        Menu $menu,
        Theme $theme,
        int $titleCol,
        int $top,
        int $cols,
        int $rows,
        bool $marked = false,
        array $starts = [],
    ): array {
        if ($menu->isClosed() || $menu->depth() === 0) {
            return [];
        }

        $path = $menu->cursor->path;
        $root = $path[0];
        $highlighted = array_slice($path, 1);
        $dropdown = $tree->rows([$root]);

        if ($dropdown === []) {
            return [];
        }

        /** @var list<array{path: list<int>, rows: list<MenuNode>, hl: int}> $plans */
        $plans = [['path' => [], 'rows' => $dropdown, 'hl' => $highlighted[0]]];

        for ($depth = 1; $depth < count($highlighted); $depth++) {
            $above = array_slice($highlighted, 0, $depth);
            $plans[] = [
                'path' => $above,
                'rows' => $tree->rows([$root, ...$above]),
                'hl' => $highlighted[$depth],
            ];
        }

        if ($menu->preview() !== null) {
            $tail = $tree->node($path);

            if ($tail !== null && $tail->kind === MenuNodeKind::Submenu) {
                $children = $tree->rows($path);

                if ($children !== []) {
                    $plans[] = ['path' => $highlighted, 'rows' => $children, 'hl' => 0];
                }
            }
        }

        $dim = Style::new()->foreground($theme->border);
        $item = Style::new()->foreground($theme->shellForeground);
        $selected = Style::new()->foreground($theme->shellPrimary)->bold();
        $muted = Style::new()->foreground($theme->shellMuted);
        // The one colour a row may wear for its OWN meaning: the bypass
        // row's warning sign, echoed in the warning token so the row says
        // what the typed command prints once it lands.
        $warn = Style::new()->foreground($theme->shellWarning);

        /** @var list<MenuPanel> $panels */
        $panels = [];
        /** @var list<array<int, int>> $slotsByPanel */
        $slotsByPanel = [];

        foreach ($plans as $index => $plan) {
            if ($plan['rows'] === []) {
                // A path the tree stopped answering (a cursor outliving the
                // tree it was built on): drop this panel and all below it.
                break;
            }

            $inner = self::innerWidth($plan['rows'], $cols);
            $boxWidth = $inner + 4;

            if ($index === 0) {
                $row = max(0, $top);
                $col = max(1, min($titleCol, $cols - $boxWidth + 1));
            } else {
                $parent = $panels[$index - 1];
                $spawnIndex = $plan['path'][count($plan['path']) - 1];
                $parentSlot = $slotsByPanel[$index - 1][$spawnIndex] ?? 0;

                $row = max(0, min($parent->row + 1 + $parentSlot, max(0, $rows - 2)));

                // Flush against the parent's right border; flip to its left
                // border when the right side would cross the screen; when
                // even the flip does not fit, right-align to the screen.
                $col = $parent->col + $parent->width() - 1;

                if ($col + $boxWidth - 1 > $cols) {
                    $col = $parent->col - $boxWidth + 1;
                }

                if ($col < 1 || $col + $boxWidth - 1 > $cols) {
                    $col = max(1, $cols - $boxWidth + 1);
                }
            }

            // Shift the whole box up when the band below its top cannot hold
            // it — before reaching for windowing. Never above the band: the
            // menu bar stays in sight, and in reach.
            $natural = count($plan['rows']) + 2;

            if ($row + $natural > $rows) {
                $row = max(0, $top, $rows - $natural);
            }

            [$lines, $display, $slots, $windowStart, $zones] = self::paint(
                $plan['rows'],
                $plan['hl'],
                $inner,
                $plan['path'],
                $marked,
                $dim,
                $item,
                $selected,
                $muted,
                $warn,
                max(1, $rows - $row - 2),
                $starts[MenuPanel::keyOf($plan['path'])] ?? 0,
            );

            $panels[] = MenuPanel::new($col, $row, $lines, $display, $plan['path'], $windowStart, $zones);
            $slotsByPanel[] = $slots;
        }

        return $panels;
    }

    /** Widest row content, capped so the box itself can never exceed the screen. */
    private static function innerWidth(array $nodeRows, int $cols): int
    {
        $natural = 1;

        foreach ($nodeRows as $node) {
            if ($node->kind === MenuNodeKind::Separator) {
                continue;
            }

            $width = Width::string(self::rowText($node));

            if ($node->kind === MenuNodeKind::Submenu) {
                $width += 2;
            }

            $natural = max($natural, $width);
        }

        return max(1, min($natural, $cols - 4));
    }

    /** `✓`/blank check column for toggles, then icon, then label. */
    private static function rowText(MenuNode $node): string
    {
        $text = '';

        if ($node->kind === MenuNodeKind::Toggle) {
            $text .= $node->checked ? '✓ ' : '  ';
        }

        if ($node->icon !== '') {
            $text .= $node->icon . ' ';
        }

        return $text . $node->label;
    }

    /**
     * Paint one box at inner width $inner, windowed to at most $interior
     * content lines, the highlighted row among them ({@see window()}).
     *
     * @param list<MenuNode> $nodeRows
     * @param list<int>      $path dropdown indexes of the panels above
     * @return array{0: list<string>, 1: list<MenuNode>, 2: array<int, int>, 3: int, 4: list<?string>}
     *         lines (borders first/last), the displayed nodes in order, the
     *         content-slot of each displayed FULL row index (child placement
     *         and tests both read the map), the window's start index, and
     *         the click id of each line (null off selectable rows)
     */
    private static function paint(
        array $nodeRows,
        int $highlight,
        int $inner,
        array $path,
        bool $marked,
        Style $dim,
        Style $item,
        Style $selected,
        Style $muted,
        Style $warn,
        int $interior,
        int $from,
    ): array {
        $total = count($nodeRows);

        [$start, $visible, $topEllipsis, $bottomEllipsis] = self::window($highlight, $interior, $total, $from);

        $display = array_slice($nodeRows, $start, max(0, $visible));

        /** @var array<int, int> $slots */
        $slots = [];
        /** @var list<string> $content */
        $content = [];
        /** @var array<int, string> $contentZones content-line index => zone id */
        $contentZones = [];

        $more = static function (int $rowIndex, int $step) use ($nodeRows, $path, $inner, $dim, $marked, &$content, &$contentZones): void {
            $line = self::overflowLine($inner, $dim);
            $zone = self::moreZone($nodeRows, $path, $rowIndex, $step);
            if ($zone !== null) {
                $contentZones[count($content)] = $zone;
            }
            $content[] = $marked && $zone !== null ? Mark::zone($zone, $line) : $line;
        };

        if ($topEllipsis) {
            $more($start - 1, -1);
        }

        foreach (array_values($display) as $offset => $node) {
            $rowIndex = $start + $offset;
            $slots[$rowIndex] = count($content);

            if ($node->kind === MenuNodeKind::Separator) {
                $content[] = $dim->render('├' . str_repeat('─', $inner + 2) . '┤');
                continue;
            }

            $text = self::clip(self::rowText($node), $inner - ($node->kind === MenuNodeKind::Submenu ? 2 : 0));

            if ($node->kind === MenuNodeKind::Submenu) {
                $text .= ' ▸';
            }

            $text .= str_repeat(' ', max(0, $inner - Width::string($text)));

            if ($rowIndex === $highlight) {
                // The cursor paints over the warning: a lit row is lit,
                // wherever it sits in the list.
                $style = $selected;
            } else {
                $style = !$node->enabled ? $muted : ($node->warning ? $warn : $item);
            }

            $line = $dim->render('│ ') . $style->render($text) . $dim->render(' │');
            $zone = $node->selectable() ? ($node->zone ?? self::zoneId($path, $rowIndex)) : null;
            if ($zone !== null) {
                $contentZones[count($content)] = $zone;
            }
            $content[] = $marked && $zone !== null ? Mark::zone($zone, $line) : $line;
        }

        if ($bottomEllipsis) {
            $more($start + $visible, 1);
        }

        $lines = [
            $dim->render('┌' . str_repeat('─', $inner + 2) . '┐'),
            ...$content,
            $dim->render('└' . str_repeat('─', $inner + 2) . '┘'),
        ];

        $zones = [null];
        foreach (array_keys($content) as $i) {
            $zones[] = $contentZones[$i] ?? null;
        }
        $zones[] = null;

        return [$lines, array_values($display), $slots, $start, $zones];
    }

    /**
     * The rows shown of a list that may be too long: the window it had last,
     * moved only as far as the highlighted row asks. One that followed the
     * highlight more closely would pull the rows away from under the pointer
     * that lights them.
     *
     * @param int $from the first row shown last time
     * @return array{0: int, 1: int, 2: bool, 3: bool} first row, how many, and whether rows are hidden above and below
     */
    private static function window(int $highlight, int $interior, int $total, int $from): array
    {
        if ($total <= $interior) {
            return [0, $total, false, false];
        }
        if ($interior < 3) {
            // No room for a row between two `…` lines.
            return [min($highlight, $total - $interior), $interior, false, false];
        }

        $start = min($from, $highlight, $total - $interior + 1);
        while (true) {
            // A `…` in the place of the one row it stands for hides it for nothing.
            $start = $start <= 1 ? 0 : $start;
            $shown = $interior - ($start > 0 ? 1 : 0);
            $below = $start + $shown < $total;
            $shown -= $below ? 1 : 0;
            if ($highlight < $start + $shown) {
                return [$start, $shown, $start > 0, $below];
            }
            $start = max(2, $start + 1);
        }
    }

    /**
     * What a `…` line answers to: the nearest row hidden behind it that can
     * be lit, or null when there is none.
     *
     * @param list<MenuNode> $nodeRows
     * @param list<int>      $path
     */
    private static function moreZone(array $nodeRows, array $path, int $rowIndex, int $step): ?string
    {
        for ($i = $rowIndex; isset($nodeRows[$i]); $i += $step) {
            if ($nodeRows[$i]->selectable()) {
                return self::MORE_PREFIX . ($step < 0 ? 'up:' : 'down:') . self::dotPath($path, $i);
            }
        }

        return null;
    }

    private static function overflowLine(int $inner, Style $dim): string
    {
        return $dim->render(ScreenReaderMode::glyph('│ …' . str_repeat(' ', max(0, $inner - 1)) . ' │'));
    }

    /**
     * @param list<int> $path
     */
    private static function zoneId(array $path, int $rowIndex): string
    {
        return self::ZONE_PREFIX . self::dotPath($path, $rowIndex);
    }

    /** @param list<int> $path */
    private static function dotPath(array $path, int $rowIndex): string
    {
        return implode('.', array_map(static fn(int $i): string => (string) ($i + 1), [...$path, $rowIndex]));
    }

    private static function clip(string $text, int $limit): string
    {
        if ($limit <= 0) {
            return '';
        }

        if (Width::string($text) <= $limit) {
            return $text;
        }

        if ($limit === 1) {
            return '…';
        }

        $cut = '';
        $width = 0;

        foreach (mb_str_split($text) as $character) {
            $characterWidth = Width::string($character);

            if ($width + $characterWidth > $limit - 1) {
                break;
            }

            $cut .= $character;
            $width += $characterWidth;
        }

        return $cut . '…';
    }
}
