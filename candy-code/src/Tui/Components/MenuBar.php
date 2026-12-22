<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tui\Components;

use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Util\Width;
use SugarCraft\Code\Lang;
use SugarCraft\Style\Bar\ZoneEntry;
use SugarCraft\Style\Bar\ZonePiece;
use SugarCraft\Style\Bar\ZoneRow;
use SugarCraft\Style\Style;
use SugarCraft\Code\App\App;
use SugarCraft\Code\Theme;
use SugarCraft\Code\Tui\Menu\MenuCascade;
use SugarCraft\Code\Tui\Menu\MenuNode;
use SugarCraft\Code\Tui\Menu\MenuNodeKind;
use SugarCraft\Code\Tui\Menu\MenuPanel;
use SugarCraft\Code\Tui\Menu\MenuTree;
use SugarCraft\Code\Tui\Menu\ShellMenu;
use SugarCraft\Code\Tui\Pane;
use SugarCraft\Mouse\Mark;
use SugarCraft\Widgets\Menu\Menu;
use SugarCraft\Widgets\Menu\MenuOptions;
use SugarCraft\Widgets\Menu\MenuSelectedMsg as WidgetsMenuSelectedMsg;
use SugarCraft\Widgets\Menu\MenuStep;

/**
 * The shell's top menu bar: the command menus on the left, and on the right
 * the `Currently:` pane indicator — itself the click door into View ▸ Panes,
 * which owns the pane toggles (P-MENU.e).
 *
 * The menus come from {@see ShellMenu} — the five-title placement the plan
 * ruled (R-MENU-1) over the {@see MenuTree} the command registry feeds. The
 * bar itself owns no menu data any more; what it owns is the menu state (a
 * sugar-widgets {@see Menu} over {@see MenuTree::items()} with every
 * {@see MenuOptions::menuBar()} mode on, one static replacing the old
 * menu-index/row-index pair), the width folding of {@see compose()}, and the
 * geometry handoff to {@see MenuCascade}.
 */
final class MenuBar
{
    /**
     * Zone-id prefix every clickable menu TITLE carries (§8 E6:
     * "on click, dispatch the same Msg/Cmd the Enter key currently
     * dispatches"). The suffix is the 1-based painted-title index
     * {@see openMenu()} takes — including the `»` overflow slot as a title —
     * so a click is the mouse spelling of F10-then-arrows.
     */
    public const MENU_TITLE_ZONE_PREFIX = 'menu:';

    /**
     * Zone-id prefix every clickable dropdown ROW carries. The suffix is the
     * 1-based dotted path {@see selectItem()} takes (`3` is the bar panel's
     * third row; `3.1` is that submenu's first row) — the same dot path the
     * kit derives from the cursor's position, so a clicked row and a
     * keyboard-confirmed row are one dispatch.
     */
    public const MENU_ITEM_ZONE_PREFIX = 'menuitem:';

    /**
     * Zone-id prefix every View ▸ Panes toggle ROW carries (P-MENU.e).
     * {@see \SugarCraft\Code\Tui\Menu\ShellMenu::paneRows()} sets it as the
     * node zone, so {@see \SugarCraft\Code\Tui\Menu\MenuCascade} marks the
     * painted row with THIS id instead of its own `menuitem:` dot path —
     * the suffix is the pane's enum value, and the click routes through
     * {@see \SugarCraft\Code\Tui\Pane::tryFrom()} exactly like a docked
     * pane's header zone does — landing in the same
     * `App::dispatchChromeClick()` door. It is also the drag handle:
     * `App::dragTargetPane()` reads this prefix off the row.
     *
     * What the click MEANS is the docking phase's rule: on a dockable
     * pane's row it toggles that pane's docked visibility through
     * {@see \SugarCraft\Code\App\App::togglePaneFromChrome()} and leaves the
     * submenu open (R-MENU-3), and on Chat's row it focuses the
     * always-visible center column without toggling anything, because
     * Chat has no dock slot to lose.
     */
    public const PANE_TAB_ZONE_PREFIX = 'panetab:';

    /**
     * Id of the `»` overflow title's pseudo-menu — the node {@see compose()}
     * folds shed titles into. Prefixed `menu:` because it IS a painted
     * title; distinct from ShellMenu's `sub:more` (App's leftover-rows
     * submenu) so the two can never be confused by an id lookup.
     */
    public const MORE_MENU_ID = 'menu:more';

    /**
     * The bar's menus: one entry per PAINTED title (or, before the first
     * frame, per title the full tree would paint), each holding its
     * dropdown's row labels in order — separators and submenu titles
     * included, because every row on screen is a row of the list.
     *
     * Derived rather than declared. {@see ShellMenu} reads
     * {@see CommandRegistry} — already the ONE list the "/" popup and the
     * Ctrl+P palette both read (W2.S8a) — so a command added to the registry
     * shows up in every surface at once and a menu can no longer advertise
     * something the app cannot do. The hand-written table this replaced had
     * labels no dispatcher answered; this one cannot drift because its rows
     * ARE the tree.
     *
     * @return array<string, list<string>>
     */
    private static function menus(): array
    {
        $menus = [];
        foreach (self::tree()->menus as $root) {
            $labels = [];
            foreach ($root->children as $node) {
                $labels[] = $node->label;
            }
            $menus[$root->label] = $labels;
        }

        return $menus;
    }

    /**
     * Zone id the `Currently:` indicator carries in the marked twin: the
     * bar's ONE door into View ▸ Panes (P-MENU.e). A completed click on it
     * opens the View menu with the Panes row lit and its submenu previewed —
     * {@see openPanesMenu()}, reached from `App::dispatchChromeClick()`.
     */
    public const PANES_DOOR_ZONE = 'panesmenu';

    /**
     * Indicator folding (P-MENU.e, R-MENU-2): `Currently: <pane>` down to
     * {@see INDICATOR_TERSE_FROM} columns, the focused pane's bare label
     * from there, and GONE below it — so the five menu titles always come
     * first. The indicator only ever APPEARS at widths where all five
     * titles already fit (five titles spend 40 cells; the widest indicator
     * the bar ever paints beside them costs 40+9+1 = 50), which is what
     * makes {@see fold()}'s budget non-decreasing in $cols: widening the
     * terminal can never take a title away. MenuBarCompactStripTest pins
     * the sweep. Null $cols (a caller measuring the bar on its own) is the
     * full spelling.
     */
    private const INDICATOR_TERSE_FROM = 50;

    private const INDICATOR_FULL_FROM = 61;

    /**
     * The whole menu state: which title is open, which row each open panel
     * highlights, and whether a hover preview is showing. One sugar-widgets
     * {@see Menu} where the file used to keep `$activeMenu` and `$activeItem`
     * — a pair that could not express an open submenu at all. Its cursor path
     * is `[title, row, row, ...]`, 0-based, the {@see MenuTree} path
     * vocabulary. Null means closed: the stored menu is never closed and
     * never resting on the bar itself.
     */
    private static ?Menu $cursor = null;

    /**
     * The {@see MenuTree::shape()} the stored menu's rows were built from.
     * Navigation must speak the tree {@see tree()} answers NOW (the fold is
     * recorded per frame), so a key, hover or click first rebuilds the menu
     * over the current tree when the shape moved — see {@see live()}.
     */
    private static string $shape = '';

    /**
     * The tree the LAST composed frame painted: the full five-title tree
     * when every title fit, or one with the shed titles folded into a `»`
     * submenu when they did not. Null before the first frame and whenever no
     * fold was needed. Navigation, clicks and panels all read this, so a
     * title the bar never painted is a title no click can name.
     */
    private static ?MenuTree $effective = null;

    /** @var array<string, int> the first row each open panel showed in the last frame, by {@see MenuPanel::key()} */
    private static array $starts = [];

    /**
     * The open menu's state, or null when the menu is shut.
     */
    public static function menu(): ?Menu
    {
        return self::$cursor;
    }

    /**
     * The highlighted row of every open panel below the bar, 0-based and
     * outermost first (`[3, 1]`: the bar panel's fourth row, then the second
     * row of the submenu it opened); [] when the menu is shut.
     *
     * @return list<int>
     */
    public static function rows(): array
    {
        return self::$cursor === null ? [] : self::rowsOf(self::$cursor);
    }

    /**
     * The open menu's cursor as a {@see MenuTree} path — `[title, ...rows]`,
     * all 0-based — or [] when the menu is shut.
     *
     * @return list<int>
     */
    public static function path(): array
    {
        return self::$cursor === null ? [] : self::$cursor->cursor->path;
    }

    /**
     * Whether the deepest highlighted row's submenu is shown as a hover
     * preview, without having been entered.
     */
    public static function previewing(): bool
    {
        return self::$cursor !== null && self::$cursor->preview() !== null;
    }

    /**
     * $menu's highlighted rows below the bar ({@see rows()} for any menu).
     *
     * @return list<int>
     */
    public static function rowsOf(Menu $menu): array
    {
        return $menu->isClosed() ? [] : array_slice($menu->cursor->path, 1);
    }

    /**
     * A menu over $tree opened at the 1-based title $index, landing on that
     * dropdown's first row the cursor may rest on (row zero when none may).
     * An index off the bar, or a title with no dropdown, yields a closed
     * menu.
     *
     * The pure half of {@see openMenu()}: everything the bar does to a menu
     * is one of {@see openOn()}, {@see keyOn()} and {@see hoverOn()}, so the
     * key and hover laws can be pinned on any tree, not only the shell's.
     */
    public static function openOn(MenuTree $tree, int $index): Menu
    {
        $menu = Menu::new($tree->items(), MenuOptions::menuBar())->openAt($index - 1);

        return self::isOpen($menu) ? $menu : $menu->closeAll();
    }

    /**
     * Feed one key, by its lowercase name, to $menu. The keys are the arrows
     * and their vim spellings (k, j, l, h), Enter and o, Escape and q, in
     * either case; sugar-widgets' {@see MenuOptions::menuBar()} modes give
     * them their meaning: up and down move in the deepest panel, wrapping and
     * skipping separators and disabled rows; right enters a submenu row and,
     * from any other row, opens the next title; left ends a preview, then pops
     * a submenu, then opens the previous title; Enter and o enter a submenu or
     * choose a leaf; Escape and q peel one level, closing at the first. Any
     * other name is not consumed ({@see MenuStep::consumed()}).
     */
    public static function keyOn(Menu $menu, string $key): MenuStep
    {
        $lower = strtolower($key);
        $msg = match ($lower) {
            'up' => new KeyMsg(KeyType::Up),
            'down' => new KeyMsg(KeyType::Down),
            'right' => new KeyMsg(KeyType::Right),
            'left' => new KeyMsg(KeyType::Left),
            'enter' => new KeyMsg(KeyType::Enter),
            'escape' => new KeyMsg(KeyType::Escape),
            'k', 'j', 'l', 'h', 'o', 'q' => new KeyMsg(KeyType::Char, $lower),
            default => null,
        };

        return $msg === null ? MenuStep::new($menu, null, false, false) : $menu->step($msg);
    }

    /**
     * Point $menu at $rows (0-based dropdown rows below its open title) as a
     * mouse hover would: the row lights, and a submenu row previews its
     * submenu without entering it. Null when the menu is shut, $rows is
     * empty, or the path leaves the tree, crosses a row that opens nothing,
     * or lands on a row the cursor may not rest on (a separator, a disabled
     * row). Every level is checked, not just the last: a path through a
     * disabled submenu is refused even when its final row is enabled.
     *
     * Walked one level at a time through sugar-widgets' {@see Menu::hover()},
     * each step previewing the submenu the next one lands in, so any row of
     * the open title can be hovered — the path a click replays need not be on
     * screen yet ({@see selectItem()}).
     *
     * @param list<int> $rows
     */
    public static function hoverOn(Menu $menu, array $rows): ?Menu
    {
        if (!self::isOpen($menu) || $rows === []) {
            return null;
        }

        $path = [$menu->cursor->path[0]];
        foreach ($rows as $row) {
            $path[] = $row;
            $menu = $menu->hover($path);
            if ($menu->cursor->path !== $path) {
                return null;
            }
        }

        return $menu;
    }

    /**
     * The tree navigation reads: the last painted fold when there is one,
     * the structural placement otherwise. Positional indexes agree with the
     * screen at whatever width the fold was recorded at.
     */
    public static function tree(): MenuTree
    {
        return self::$effective ?? ShellMenu::tree();
    }

    /**
     * @param int|null $cols Width the bar has to fit in. Null renders the full
     *                       bar, which is what a caller measuring the bar on
     *                       its own wants; the shell frame passes the terminal
     *                       width because it must not emit an over-wide line.
     */
    public static function render(App $a, ?int $cols = null): string
    {
        return self::compose($a, $cols, false);
    }

    /**
     * The very same bar, with every menu title AND the pane-indicator door
     * wrapped in a sugar-mouse click zone ({@see MENU_TITLE_ZONE_PREFIX},
     * {@see PANES_DOOR_ZONE}).
     *
     * A SEPARATE render rather than a flag on the painted one, because the
     * sentinels are Private-Use cells that
     * {@see \SugarCraft\Code\Tui\Renderer}'s width clip and
     * `Layout::joinHorizontal()` would both measure as content — the same
     * reason {@see \SugarCraft\Code\Renderer::scanRoot()} gives for never
     * marking a row in place. So the shell paints {@see render()} and scans
     * THIS, whose layout arithmetic is identical because both come from
     * {@see compose()}.
     */
    public static function renderMarked(App $a, ?int $cols = null): string
    {
        return self::compose($a, $cols, true);
    }

    /**
     * @param bool $marked Whether menu titles carry zone sentinels.
     */
    private static function compose(App $a, ?int $cols, bool $marked): string
    {
        $theme = $a->theme();
        // The budget is measured on the PLAIN indicator even in the marked
        // pass: the zone sentinels are Private-Use cells Width counts as
        // content, and the whole point of the marked twin is that its
        // visible columns land where the painted ones do.
        $indicator = self::indicator($a, $theme, false, $cols);

        // The indicator is how the shell's pane state is read, so when the
        // terminal cannot hold the whole bar it is the MENU NAMES that give
        // way — dropped from the right, rarest-used first — instead of the
        // navigational tail being cut off the end. P-MENU.e made that giving
        // way monotonic: the indicator is what folds away FIRST, and the
        // five titles still fit at every width where an indicator appears at
        // all ({@see INDICATOR_TERSE_FROM}; MenuBarCompactStripTest sweeps it).
        $budget = $cols === null ? null : $cols - Width::string($indicator) - 1;

        [$roots, $folded] = self::fold(ShellMenu::tree($a)->menus, $budget);
        // Record what this frame's title row IS, so the cursor, the panels
        // and the click parser all speak the painted tree — never the full
        // one a shed title belongs to no more.
        self::$effective = $folded ? MenuTree::new($roots) : null;

        // Painting, zone wrapping and the plain-measure / marked-wrap law are
        // sugar-style's ZoneRow (rider R14), shared with the window strip. The
        // FIT stays above in fold(): its rule (shed titles become children of
        // a `»` submenu, and a door that cannot fit is painted anyway) is the
        // bar's own and is not ZoneRow's greedy collapse, so the row is built
        // from the already-folded roots and rendered unbounded.
        $entries = [];
        foreach ($roots as $menuIndex => $root) {
            $index = $menuIndex + 1;
            // The palettes carry ONE yellow (`warning`), so the bar's two
            // hand-picked yellows (#fde68a title, #e0af68 amber) collapse onto
            // it; the open menu switches to `primary` instead of merely going
            // bold, because `warning` and `primary` are distinct hues in all
            // five palettes and bold alone is not a colour cue at all.
            $color = self::activeMenu() === $index ? $theme->shellPrimary : $theme->shellWarning;
            $entries[] = ZoneEntry::of([ZonePiece::of(
                $root->label,
                self::MENU_TITLE_ZONE_PREFIX . $index,
                static fn (string $plain): string => Style::new()->foreground($color)->bold()->render($plain),
            )], $root);
        }
        $output = ZoneRow::new()
            ->withLead(ZonePiece::of(' '))
            ->withEntries($entries)
            ->withSeparator('   ')
            ->withSeparatorAfter()
            ->withMarker(static fn (string $id, string $painted): string => Mark::zone($id, $painted))
            ->render(null, $marked) . ' ';

        return $output . self::indicator($a, $theme, $marked, $cols);
    }

    /**
     * Which titles a bar of $budget cells paints.
     *
     * The old rule was a `break`: the first title that did not fit, and
     * every title after it, simply vanished — no key or click could reach
     * the commands they led to. The fold keeps the same budget arithmetic
     * (one leading cell, each name plus a three-space gap) but spends the
     * last cells on a `»` title instead of on silence: the shed roots become
     * children of `»`, so every row of every menu stays reachable at every
     * width, through a submenu of submenus. If even `»` cannot fit beside
     * the tab strip it is painted anyway at the head of what the frame will
     * clip — a door no frame may lose.
     *
     * Null budget (a standalone measuring render) folds nothing.
     *
     * @param list<MenuNode> $roots
     *
     * @return array{0: list<MenuNode>, 1: bool} the titles to paint, and
     *                                           whether a fold happened
     */
    private static function fold(array $roots, ?int $budget): array
    {
        if ($budget === null || $roots === []) {
            return [$roots, false];
        }

        $moreCost = Width::string(Lang::t('tui.menu.more')) + 3;

        $keep = count($roots);
        $spend = static fn(int $k): int => 1 + array_sum(array_map(
            static fn(MenuNode $r): int => Width::string($r->label) + 3,
            array_slice($roots, 0, $k),
        ));

        while ($keep > 0 && $spend($keep) > $budget) {
            $keep--;
        }

        if ($keep < count($roots)) {
            // Leave room for the `»` slot too — and if even `»` alone cannot
            // fit beside the tab strip, paint no titles at all (the old
            // `break` behaviour): the frame's width law outranks the door,
            // which stays fully keyboard-openable on the structural tree.
            while (1 + $moreCost > $budget) {
                if ($keep === 0) {
                    return [[], false];
                }

                $keep--;
            }

            while ($keep > 0 && $spend($keep) + $moreCost > $budget) {
                $keep--;
            }

            $dropped = array_splice($roots, $keep);
            $roots[] = MenuNode::submenu(self::MORE_MENU_ID, Lang::t('tui.menu.more'), $dropped);

            return [$roots, true];
        }

        return [$roots, false];
    }

    /**
     * The bar's right end: the `Currently:` indicator, and nothing else
     * (P-MENU.e — the pane-tab strip it used to carry moved into the
     * View ▸ Panes submenu rows, the one list
     * {@see \SugarCraft\Code\Tui\Pane::tabCycle()} feeds).
     *
     * {@see INDICATOR_TERSE_FROM} documents the three widths: the full
     * spelling, the focused pane's bare label, and gone. Null $cols — a
     * caller measuring the bar on its own — is the full spelling. In the
     * marked twin the line carries the {@see PANES_DOOR_ZONE} click zone.
     * The per-tab visual states the strip used to carry survive only in
     * part: the docked tell lives on as the Panes rows' check marks (docked
     * ✓, undocked blank), and the focused pane is NAMED by this indicator
     * rather than painted under a tab — but the old bold-underlined /
     * full-foreground / muted tints themselves were dropped. The cascade's
     * row highlight marks the menu cursor, which is not a pane state.
     */
    private static function indicator(App $a, Theme $theme, bool $marked, ?int $cols): string
    {
        if ($cols !== null && $cols < self::INDICATOR_TERSE_FROM) {
            return '';
        }

        $text = $cols !== null && $cols < self::INDICATOR_FULL_FROM
            ? $a->pane->label()
            : Lang::t('tui.menu.currently', ['pane' => $a->pane->label()]);

        $line = Style::new()->foreground($theme->shellWarning)->render($text);

        return ' ' . ($marked ? Mark::zone(self::PANES_DOOR_ZONE, $line) : $line);
    }

    /**
     * Route one key to the open menu, persisting where the cursor lands.
     *
     * The keys are {@see keyOn()}'s: arrows and vim spellings move rows,
     * left/right walk into and out of submenus and (from a leaf) along the
     * bar, Enter/o chooses, Esc/q peels one level. The old form of this
     * method returned `[menu index, ?msg]`, a pair that could not say "I
     * answered this key without moving" — the gap bug 4 fell through. The
     * {@see MenuStep} says it: {@see MenuStep::consumed()} is true for every
     * key the menu answers, moved or not, and false for a key it does not
     * bind or any key while it is shut, which the caller lets fall through.
     * A choice rides {@see chosen()}.
     *
     * @param string $key the key's lowercase name
     */
    public static function handleKey(string $key): MenuStep
    {
        $menu = self::live();
        if ($menu === null && self::$cursor === null) {
            return self::keyOn(Menu::new([], MenuOptions::menuBar()), $key);
        }

        $step = $menu === null ? self::staleKey(self::$cursor, self::tree(), $key) : self::keyOn($menu, $key);
        if ($step->cmd() !== null && $step->menu()->isClosed()) {
            // R-MENU-3 (P-MENU.e): a TOGGLE row's choice flips its check in
            // place and leaves the menu open — the list of panes is read one
            // after another, closing it on every press would mean reopening
            // it per toggle. Any other choice (a command) closes, and drops
            // the recorded fold with it.
            self::closeMenu();
        } else {
            self::keep($step->menu());
        }

        return $step;
    }

    /**
     * The bar's own selection message for the row a step chose, or null when
     * the step chose nothing. sugar-widgets' message names the row by its id
     * (`cmd:<name>` or `pane:<value>`); this one adds the owning title as
     * {@see rootTitleOf()} reads it, so a row reached through the `»` fold
     * names the shed title, never `»`.
     */
    public static function chosen(MenuStep $step): ?MenuSelectedMsg
    {
        $cmd = $step->cmd();
        $msg = $cmd === null ? null : $cmd();
        if (!$msg instanceof WidgetsMenuSelectedMsg || $msg->id === null) {
            return null;
        }

        $path = self::tree()->pathOf($msg->id);
        $node = $path === null ? null : self::tree()->node($path);

        return $node === null
            ? new MenuSelectedMsg(self::rootTitleOf($msg->id), $msg->label, $msg->id)
            : self::selectionMessage($node);
    }

    /**
     * The row's chosen-node message: the title that owns the row, its label,
     * and the kit id that names the dispatch — `cmd:<name>` or
     * `pane:<value>` — so `App::dispatchMenuSelection()` no longer has to
     * reverse-lookup a command from a display string.
     */
    public static function selectionMessage(MenuNode $node): MenuSelectedMsg
    {
        return new MenuSelectedMsg(self::rootTitleOf($node->id), $node->label, $node->id);
    }

    /**
     * The painted title that owns $id — for a row reached through the `»`
     * fold, the shed root's own label, so a message never says `»`.
     */
    private static function rootTitleOf(string $id): string
    {
        $path = self::tree()->pathOf($id);
        if ($path === null) {
            return '';
        }

        $root = self::tree()->menus[$path[0]] ?? null;
        if ($root === null) {
            return '';
        }

        if ($root->id === self::MORE_MENU_ID && isset($root->children[$path[1] ?? 0])) {
            return $root->children[$path[1] ?? 0]->label;
        }

        return $root->label;
    }

    /**
     * The row labels of the menu at $menuIndex (1-based, folded tree), or []
     * when there is no such menu. Separators and submenu titles are rows of
     * the list too — the count the help text and the drift fixture speak.
     *
     * @return list<string>
     */
    private static function itemsOf(int $menuIndex): array
    {
        $labels = [];
        foreach (self::tree()->rows([$menuIndex - 1]) as $node) {
            $labels[] = $node->label;
        }

        return $labels;
    }

    /**
     * Choose the dropdown row the dot path $path names and return the
     * message Enter on that row would have produced.
     *
     * The mouse half of {@see handleKey()}'s enter arm: $path is the click
     * zone's suffix — `2` for the bar panel's second row, `2.1` for the row
     * of the submenu that row opened — and the click is replayed as a hover
     * onto the path followed by Enter, so a clicked row and a
     * keyboard-confirmed row are indistinguishable downstream. There is no
     * click-only dispatch path that could drift from the keyboard one.
     *
     * Clicking a submenu row does not choose anything: it ENTERS the submenu
     * (the same thing Enter does on one) and returns null, menu still open.
     *
     * @param int|string $row 1-based dotted row path; a bare int reads the
     *                        same way, so the legacy `selectItem(2)` call is
     *                        "the second row", not the old zero-based index
     *
     * @return ?MenuSelectedMsg null when no menu is open, the path names no
     *                          row, or the row opened a submenu
     */
    public static function selectItem(int|string $row): ?MenuSelectedMsg
    {
        $menu = self::pointable();
        if ($menu === null) {
            return null;
        }

        $parts = array_map('intval', explode('.', (string) $row));
        foreach ($parts as $part) {
            if ($part < 1) {
                return null;
            }
        }

        $hovered = self::hoverOn($menu, array_map(static fn(int $n): int => $n - 1, $parts));
        if ($hovered === null) {
            // The path does not exist or names a row no cursor may rest on
            // (a separator, a disabled command): refuse, exactly as the
            // keyboard refuses those rows.
            return null;
        }

        $step = self::keyOn($hovered, 'enter');
        $msg = self::chosen($step);
        if ($msg !== null && $step->menu()->isClosed()) {
            self::closeMenu();

            return $msg;
        }

        // R-MENU-3: a clicked toggle flips its check in place and the
        // submenu stays open — the same law handleKey() applies to the
        // keyboard's Enter; a clicked submenu row enters it.
        self::keepPointed($step->menu());

        return $msg;
    }

    /**
     * Point the open menu at the row a mouse motion crossed (P-MENU.e
     * hover). $zoneId is a marked-paint zone id: a
     * {@see MENU_ITEM_ZONE_PREFIX} 1-based dotted dropdown path, the row a
     * `…` line stands for ({@see MenuCascade::MORE_PREFIX}), or a
     * {@see PANE_TAB_ZONE_PREFIX} pane value carried by a View ▸ Panes row
     * ({@see \SugarCraft\Code\Tui\Menu\ShellMenu::paneRows()}).
     *
     * This is the front half of {@see selectItem()} without the Enter: the
     * row lights up and, when it names a submenu, that submenu previews
     * ({@see hoverOn()}). A path that does not exist, lands on a
     * row no cursor may rest on, or arrives with no menu open leaves the
     * cursor exactly where it was.
     */
    public static function hover(string $zoneId): bool
    {
        $menu = self::pointable();
        if ($menu === null) {
            return false;
        }

        $tree = self::tree();
        if (str_starts_with($zoneId, self::PANE_TAB_ZONE_PREFIX)) {
            // A Panes row: the painted position of a given pane is the
            // (dynamic) tab cycle's business, so resolve it by node id
            // rather than reading any index out of the zone suffix.
            $absolute = $tree->pathOf('pane:' . substr($zoneId, strlen(self::PANE_TAB_ZONE_PREFIX)));
            if ($absolute === null || count($absolute) < 2) {
                return false;
            }

            $path = array_slice($absolute, 1);
        } elseif (preg_match('/\A(?:' . self::MENU_ITEM_ZONE_PREFIX . '|' . MenuCascade::MORE_PREFIX . '(?:up|down):)(\d+(?:\.\d+)*+)\z/', $zoneId, $m) === 1) {
            $parts = array_map('intval', explode('.', $m[1]));
            foreach ($parts as $part) {
                if ($part < 1) {
                    return false;
                }
            }

            $path = array_map(static fn(int $n): int => $n - 1, $parts);
        } else {
            return false;
        }

        $hovered = self::hoverOn($menu, $path);
        if ($hovered === null) {
            return false;
        }

        self::keepPointed($hovered);

        return true;
    }

    /**
     * Open the View menu with its Panes row lit and the Panes submenu
     * previewed — the click door behind {@see PANES_DOOR_ZONE} (P-MENU.e,
     * R-MENU-2). Re-pressing the door re-affirms the preview rather than
     * toggling the menu shut. Returns the now-open menu's 1-based index.
     */
    public static function openPanesMenu(): int
    {
        $absolute = self::tree()->pathOf('sub:panes');
        if ($absolute === null || $absolute === []) {
            return self::activeMenu();
        }

        [$menuIndex] = $absolute;
        // activateMenu, not openMenu: the door is never a close.
        self::activateMenu($menuIndex + 1);
        self::hover(self::MENU_ITEM_ZONE_PREFIX . implode('.', array_map(
            static fn(int $n): int => $n + 1,
            array_slice($absolute, 1),
        )));

        return self::activeMenu();
    }

    /**
     * The innermost highlighted row, zero-based within its panel. Exposed so
     * the shell can assert on (and a renderer can highlight) the row Enter
     * would select.
     */
    public static function activeItem(): int
    {
        $rows = self::rows();

        return $rows === [] ? 0 : $rows[count($rows) - 1];
    }

    /**
     * BC forwarder for the pre-rename accessor name.
     *
     * @deprecated The `get`-prefixed form breaks the house bare-accessor
     *     convention; kept only as a BC forwarder. Use
     *     {@see self::activeItem()} instead. REMOVED-IN: 2.0.0.
     */
    public static function getActiveItem(): int { return self::activeItem(); }

    /**
     * The rows of one menu by title, or [] when no such menu exists.
     *
     * @return list<string>
     */
    public static function menuItems(string $menuName): array
    {
        return self::menus()[$menuName] ?? [];
    }

    /**
     * BC forwarder for the pre-rename accessor name.
     *
     * @deprecated The `get`-prefixed form breaks the house bare-accessor
     *     convention; kept only as a BC forwarder. Use
     *     {@see self::menuItems()} instead. REMOVED-IN: 2.0.0.
     */
    public static function getMenuItems(string $menuName): array { return self::menuItems($menuName); }

    public static function closeMenu(): int
    {
        self::$cursor = null;
        self::$effective = null;
        self::$starts = [];

        return 0;
    }

    /**
     * Get the currently active menu index.
     */
    public static function activeMenu(): int
    {
        return self::$cursor === null ? 0 : self::$cursor->cursor->path[0] + 1;
    }

    /**
     * BC forwarder for the pre-rename accessor name.
     *
     * @deprecated The `get`-prefixed form breaks the house bare-accessor
     *     convention; kept only as a BC forwarder. Use
     *     {@see self::activeMenu()} instead. REMOVED-IN: 2.0.0.
     */
    public static function getActiveMenu(): int { return self::activeMenu(); }

    /**
     * Open the menu bar at $index (1-based among the PAINTED titles — the
     * `»` fold slot counts), or close it if that menu is already open — the
     * toggle behaviour every menu key in a TUI has.
     *
     * This setter is the piece that was missing. The navigation was
     * complete but both its call sites were guarded by `getActiveMenu() > 0`
     * and nothing ever assigned a non-zero value — the bar rendered, and
     * could not be opened by keyboard OR mouse.
     *
     * @return int the menu index now active, 0 when closed
     */
    public static function openMenu(int $index = 1): int
    {
        $tree = self::tree();
        if ($tree->menus === []) {
            return self::activeMenu();
        }

        if (self::$cursor !== null && self::activeMenu() === $index) {
            return self::closeMenu();
        }

        self::start($tree, $index);

        return self::activeMenu();
    }

    /**
     * The open menu's dropdown panel, or [] when nothing is open.
     *
     * Delegates the picture to {@see MenuCascade} — position-free (the root
     * panel pinned at column 1, line 0, no width cap, no window) so the
     * lines are exactly what {@see panels()} hands the splice, and the two
     * forwarders can never drift apart.
     *
     * @return list<string> one rendered line per row, borders included
     */
    public static function renderDropdown(Theme $theme): array
    {
        return self::dropdownLines($theme, false);
    }

    /**
     * The same dropdown with every ROW wrapped in a click zone
     * ({@see MENU_ITEM_ZONE_PREFIX}).
     *
     * Scan-only, for the reason {@see renderMarked()} gives: the painted
     * panel is spliced into the composed frame cell by cell, and a sentinel
     * inside the patch would be measured as a cell and shift the splice.
     *
     * @return list<string>
     */
    public static function renderDropdownMarked(Theme $theme): array
    {
        return self::dropdownLines($theme, true);
    }

    /**
     * @return list<string>
     */
    private static function dropdownLines(Theme $theme, bool $marked): array
    {
        $menu = self::$cursor;
        if ($menu === null) {
            return [];
        }

        $panels = MenuCascade::layout(
            self::tree(),
            $menu,
            $theme,
            1,
            0,
            PHP_INT_MAX,
            PHP_INT_MAX,
            $marked,
        );

        return $panels === [] ? [] : $panels[0]->lines;
    }

    /**
     * The open menu as panel-kit geometry, positioned for a frame of $cols
     * whose menu bar occupies the rows above screen line $top.
     *
     * One panel per visible level — the bar panel and every submenu opened
     * under it (a hover preview counts as a level, and paints last) — with
     * the anchor the splice needs already resolved: `col` is the box's
     * 1-based left border and lands one cell right of where the title is
     * PAINTED. When the terminal sheds the title (the same budget
     * {@see compose()} applies), the cascade pulls the box left so it ends
     * inside $cols instead of hanging past the edge, and a child panel that
     * would cross the edge flips to its parent's left. The chrome scan feeds
     * these same panels to {@see \SugarCraft\Code\Tui\Menu\PanelZoneComposer},
     * whose per-line `zones` mark the cells the overlay paints.
     *
     * $rows is the height of the frame the panel is spliced into, below
     * which a longer list is windowed (`…` rows); null means "as tall as the
     * list".
     *
     * Unlike the pre-kit bar — whose single panel carried empty `nodes` and
     * a zero `firstRowIndex` until a click-routing step filled them — every
     * panel here arrives filled by {@see MenuCascade}: the $j-th entry of
     * `nodes` is full dropdown row `firstRowIndex + $j`, and `path` names the
     * panel levels above it, so a click's zone id rebuilds as the 1-based
     * dotted path `[...path, firstRowIndex + $j]` with no bookkeeping left in
     * this class.
     *
     * @return list<MenuPanel>
     */
    public static function panels(App $a, int $cols, int $top, ?int $rows = null): array
    {
        return self::panelsFrom($a, $cols, $top, false, $rows);
    }

    /**
     * The same panels with the row zones of {@see renderDropdownMarked()}
     * wrapped into each line. The chrome scan no longer reads this twin (a
     * whole marked line cannot express a row half covered by its child; the
     * plain panels' `zones` can), but it stays the string-level view of the
     * same marks.
     *
     * @return list<MenuPanel>
     */
    public static function panelsMarked(App $a, int $cols, int $top, ?int $rows = null): array
    {
        return self::panelsFrom($a, $cols, $top, true, $rows);
    }

    /**
     * @return list<MenuPanel>
     */
    private static function panelsFrom(App $a, int $cols, int $top, bool $marked, ?int $rows): array
    {
        $menu = self::$cursor;
        if ($menu === null) {
            return [];
        }

        // The fold was recorded with a live App, so its View ▸ Panes rows
        // carry this frame's docked checks; before any fold was needed the
        // structural placement serves, rebuilt with $a for the same reason.
        $tree = self::$effective ?? ShellMenu::tree($a);

        $panels = MenuCascade::layout(
            $tree,
            $menu,
            $a->theme(),
            self::activeMenuColumn() + 1,
            $top,
            $cols,
            $rows ?? PHP_INT_MAX,
            $marked,
            self::$starts,
        );
        if ($rows !== null) {
            self::$starts = [];
            foreach ($panels as $panel) {
                self::$starts[$panel->key()] = $panel->firstRowIndex;
            }
        }

        return $panels;
    }

    /**
     * Column the open menu's title starts at, so its dropdown can be drawn
     * under it. Mirrors {@see compose()}'s own layout arithmetic (one leading
     * space, then each name plus a three-space gap) over the PAINTED titles —
     * the folded tree when there is one, `»` counting as a title — so a shed
     * menu's panel anchors at the fold's column instead of somewhere off
     * screen.
     */
    public static function activeMenuColumn(): int
    {
        $active = self::activeMenu();
        if ($active < 1) {
            return 0;
        }

        $col = 1;
        foreach (self::tree()->menus as $index => $root) {
            if ($index + 1 === $active) {
                return $col;
            }
            $col += Width::string($root->label) + 3;
        }

        return 0;
    }

    /**
     * Persist a menu index the keyboard layer navigated to.
     *
     * Non-toggling, unlike {@see openMenu()}: an index the cursor already
     * carries leaves it exactly where it is (submenus included), and a
     * different one opens that menu fresh. 0 closes. Kept for callers that
     * drive the bar by index; {@see handleKey()} no longer needs it because
     * it persists the cursor itself.
     */
    public static function activateMenu(int $index): void
    {
        if ($index < 1) {
            self::closeMenu();

            return;
        }

        if (self::$cursor !== null && self::activeMenu() === $index) {
            return;
        }

        self::start(self::tree(), $index);
    }

    /**
     * Open title $index of $tree fresh, recording the shape it was built on.
     */
    private static function start(MenuTree $tree, int $index): void
    {
        self::$shape = $tree->shape();
        self::$starts = [];
        self::keep(self::openOn($tree, $index));
    }

    /**
     * Persist $menu as the bar's state; a closed menu (Escape at the first
     * level) or one resting on the bar itself shuts the bar.
     */
    private static function keep(Menu $menu): void
    {
        self::$cursor = self::isOpen($menu) ? $menu : null;
    }

    /** Open with a dropdown showing: not closed, and not resting on the bar. */
    private static function isOpen(Menu $menu): bool
    {
        return !$menu->isClosed() && $menu->depth() > 0;
    }

    /**
     * The stored menu, rebuilt over {@see tree()} when the tree's shape moved
     * since it was built (a frame recorded a different `»` fold), keeping the
     * same title, rows and preview — the positions a key or click names are
     * the painted tree's, and the menu must navigate that tree.
     *
     * Null when the menu is shut, and also when the current tree cannot hold
     * the stored position (the fold shed the open title, or a row the cursor
     * names, or the previewed submenu): the stored menu is then left exactly
     * as it was, and {@see staleKey()} reads it positionally against the
     * current tree, as the positional cursor this state replaced did, rather
     * than resetting it to the title's first row or closing it.
     */
    private static function live(): ?Menu
    {
        $menu = self::$cursor;
        if ($menu === null) {
            return null;
        }

        $tree = self::tree();
        $shape = $tree->shape();
        if ($shape === self::$shape) {
            return $menu;
        }

        $fresh = self::hoverOn(self::openOn($tree, $menu->cursor->path[0] + 1), self::rowsOf($menu));
        if ($fresh === null || ($menu->preview() !== null && $fresh->preview() === null)) {
            return null;
        }

        if ($menu->preview() === null && $fresh->preview() !== null) {
            $fresh = self::keyOn($fresh, 'left')->menu();
        }

        self::$shape = $shape;
        self::keep($fresh);

        return self::$cursor;
    }

    /**
     * The menu a hover or click lands in: the live menu, or — when the
     * stored position is stale ({@see live()}) — its title freshly opened
     * over the current tree (closed when the fold shed that title, so the
     * hover is refused and the stored menu kept). Null when shut.
     */
    private static function pointable(): ?Menu
    {
        $menu = self::live();
        if ($menu !== null || self::$cursor === null) {
            return $menu;
        }

        return self::openOn(self::tree(), self::$cursor->cursor->path[0] + 1);
    }

    /**
     * Persist a hover or click result: it was built over the current tree,
     * so that tree's shape is now the one the stored menu speaks.
     */
    private static function keepPointed(Menu $menu): void
    {
        self::$shape = self::tree()->shape();
        self::keep($menu);
    }

    /**
     * One key for a stored menu whose position $tree cannot hold
     * ({@see live()}), read positionally against $tree the way the
     * positional cursor this state replaced read it: Up and Down move in the
     * panel at the cursor's parent path and fall through when that panel is
     * missing or shorter than the cursor's row; Right enters a submenu the
     * path still names, otherwise opens the next painted title; Left and
     * Escape end a preview or pop a level of the stored menu, Left at the
     * first level opening the previous painted title and Escape closing;
     * Enter chooses or enters only a row the path still names. A step whose
     * destination the widgets menu cannot hold falls through unchanged.
     */
    private static function staleKey(Menu $menu, MenuTree $tree, string $key): MenuStep
    {
        $path = $menu->cursor->path;
        $rows = array_slice($path, 1);
        $declined = MenuStep::new($menu, null, false, false);
        $lower = strtolower($key);

        switch ($lower) {
            case 'up':
            case 'k':
            case 'down':
            case 'j':
                $panel = $tree->rows(array_slice($path, 0, -1));
                $count = count($panel);
                $current = $path[count($path) - 1];
                if ($current >= $count) {
                    return $declined;
                }
                $direction = $lower === 'up' || $lower === 'k' ? -1 : 1;
                for ($hop = 1; $hop <= $count; $hop++) {
                    $index = ((($current + $direction * $hop) % $count) + $count) % $count;
                    if ($panel[$index]->selectable()) {
                        return self::reland($tree, $path[0], [...array_slice($rows, 0, -1), $index]) ?? $declined;
                    }
                }

                return $declined;
            case 'right':
            case 'l':
                $tail = $tree->node($path);
                if ($tail !== null && $tail->kind === MenuNodeKind::Submenu && $tail->enabled && $tail->children !== []) {
                    $first = 0;
                    foreach ($tail->children as $index => $child) {
                        if ($child->selectable()) {
                            $first = $index;
                            break;
                        }
                    }

                    return self::reland($tree, $path[0], [...$rows, $first]) ?? $declined;
                }

                return self::sibling($tree, $path[0], 1, $menu);
            case 'left':
            case 'h':
                if ($menu->preview() !== null || count($rows) > 1) {
                    return MenuStep::new(self::keyOn($menu, 'left')->menu(), null, true, true);
                }

                return self::sibling($tree, $path[0], -1, $menu);
            case 'escape':
            case 'q':
                return MenuStep::new(self::keyOn($menu, 'escape')->menu(), null, true, true);
            case 'enter':
            case 'o':
                $tail = $tree->node($path);
                if ($tail === null || !$tail->selectable()) {
                    return $declined;
                }
                if ($tail->kind === MenuNodeKind::Submenu) {
                    return self::staleKey($menu, $tree, 'right');
                }
                $landed = self::reland($tree, $path[0], $rows);

                return $landed === null ? $declined : self::keyOn($landed->menu(), 'enter');
            default:
                return $declined;
        }
    }

    /**
     * $tree's title $title (0-based) opened with the cursor on $rows and no
     * preview, recorded as the shape the stored menu speaks; null when the
     * widgets menu cannot rest there.
     *
     * @param list<int> $rows
     */
    private static function reland(MenuTree $tree, int $title, array $rows): ?MenuStep
    {
        $menu = self::hoverOn(self::openOn($tree, $title + 1), $rows);
        if ($menu === null) {
            return null;
        }
        if ($menu->preview() !== null) {
            $menu = self::keyOn($menu, 'left')->menu();
        }

        self::$shape = $tree->shape();

        return MenuStep::new($menu, null, true, true);
    }

    /**
     * The painted title next to 0-based $title ($direction 1) or before it
     * (-1), wrapping, opened fresh over $tree; $menu unchanged and the key
     * not consumed when that title has no dropdown.
     */
    private static function sibling(MenuTree $tree, int $title, int $direction, Menu $menu): MenuStep
    {
        $total = count($tree->menus);
        if ($total === 0) {
            return MenuStep::new($menu->closeAll(), null, true, true);
        }

        $index = ((($title + $direction) % $total) + $total) % $total;
        if ($tree->rows([$index]) === []) {
            return MenuStep::new($menu, null, false, false);
        }

        self::$shape = $tree->shape();

        return MenuStep::new(self::openOn($tree, $index + 1), null, true, true);
    }
}
