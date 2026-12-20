<?php

declare(strict_types=1);

namespace SugarCraft\Top\Overlay;

use SugarCraft\Widgets\Input\TextEdit;
use SugarCraft\Widgets\Menu\Menu;
use SugarCraft\Widgets\Menu\MenuItem;
use SugarCraft\Widgets\Menu\MenuOptions;
use SugarCraft\Widgets\Menu\OptionRow;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\MouseMsg;
use SugarCraft\Core\Util\Width;
use SugarCraft\Style\Style;
use SugarCraft\Top\Config\Config;
use SugarCraft\Top\Config\InvalidOptionValue;
use SugarCraft\Top\Config\Option;
use SugarCraft\Top\Config\Schema;
use SugarCraft\Top\Input\KeyName;
use SugarCraft\Top\Input\TextKeys;
use SugarCraft\Top\Lang;
use SugarCraft\Top\Theme\ThemeRegistry;
use SugarCraft\Top\View\Banner;
use SugarCraft\Top\View\Logo;
use SugarCraft\Top\View\Ink;
use SugarCraft\Top\View\Rect;
use SugarCraft\Top\View\Surface;

/**
 * btop's options menu: the banner over a one-line-per-option box —
 * category tabs on top, the option list (sugar-widgets
 * {@see OptionRow::renderRow()}) on the left, the selected option's
 * description on the right.
 *
 * The box is {@see WIDTH} cells on wide terminals and clamps to
 * `cols - 2` at narrow ones (minSize holds the line at 80, where the
 * classic btop 78 geometry — 29-cell option column, 45-cell description
 * column — stays byte-identical). The extra room goes to the option
 * column: a one-line row carries label and value side by side, so it
 * needs the air the two-row btop layout spent on a second line.
 *
 * Keys (btop optionsMenu, with #1411 / #1791b applied):
 *  - escape / q / o / backspace, or a click outside the box, close it;
 *  - up / down (k / j with vim_keys, the wheel) move over the options,
 *    skipping section headings and wrapping through the pages;
 *    page_up / page_down flip pages; tab / shift_tab cycle the tabs, and
 *    a digit picks one: 0 general, 1 cpu, 2 mem, 3 net, 4 proc, 5 gpu —
 *    the box-toggle digits (#1411); a click on a tab picks it too;
 *  - left / right (h / l with vim_keys, or a click on the `←` / `→`)
 *    flip a bool, step an int (update_ms by 100) or cycle an enumerated
 *    string (color_theme through the theme list, cpu_graph_* / cpu_sensor
 *    / selected_battery through what the collectors reported);
 *  - enter / e / E (or a second click on the selected row) edit an int or
 *    free-text option in a sugar-widgets {@see TextEdit}: enter applies,
 *    escape or a click cancels. A value btop would reject opens btop's
 *    `warning` box inside the menu instead of being applied.
 *
 * The selection is two sugar-widgets {@see Menu}s: {@see $tabs} over the
 * category tabs (tab / shift_tab are its Down / Up, a digit its openAt())
 * and {@see $rows} over the open tab's entries, headings as disabled rows
 * under the disabled-skip mode, so Up / Down skip them and wrap. This class
 * translates btop's key names onto them, keeps btop's page and click
 * arithmetic ({@see self::settle()}), and paints from their cursors; both
 * are re-based on the {@see OverlayContext} at the next key when its tabs,
 * entries or normalized row differ (a GPU answering adds the gpu tab and
 * graph_symbol_gpu). A page flip or a click keeps btop's raw wanted row
 * beside the cursor until that next key, because btop normalizes it on
 * each redraw: a resize in between re-normalizes it against the new page
 * size, exactly as btop's redraw would.
 *
 * Every change is returned in {@see OverlayResult::$set} and applied by
 * the App synchronously ({@see \SugarCraft\Top\App::applyOptions()}), so
 * the frame behind the menu — dimmed, and re-captured on each change when
 * it is frozen — previews it at once: relayout, theme reload, graph
 * symbols. Writing the file is the App's (save_config_on_exit).
 *
 * Mirrors aristocratos/btop Menu::optionsMenu (src/btop_menu.cpp:1298-1740).
 */
final class OptionsMenu implements Overlay
{
    /** Box width on terminals wide enough for it; clamped to `cols - 2` below that. */
    public const WIDTH = 92;

    /** Description column cells — the option column is the box remainder (width - 49). */
    private const DESCRIPTION_COL = 45;

    /** Options whose `←`/`→` cycle a collector-reported list (btop optionsList). */
    private const RUNTIME_LISTS = ['cpu_graph_upper', 'cpu_graph_lower', 'cpu_sensor', 'selected_battery'];

    /** The box's actual width at `$cols` terminal columns (minSize floors cols at 80). */
    private static function boxWidth(int $cols): int
    {
        return min(self::WIDTH, $cols - 2);
    }

    /**
     * The option column (cells) inside a box of `$width` — the rest is the
     * divider, gutter and description. Floored at 1: below the menu's
     * minSize the stack's size rule (#104) has already swapped in the
     * size-error box, so this is the geometry-level fail-safe that keeps
     * the divider junction from ever `str_repeat()`-ing a negative run.
     */
    private static function fieldWidth(int $width): int
    {
        return max(1, $width - self::DESCRIPTION_COL - 4);
    }

    /** The open tab: the id of the {@see $tabs} row under the cursor. */
    public readonly string $category;

    private function __construct(
        public readonly Menu $tabs,
        public readonly Menu $rows,
        public readonly ?TextEdit $edit = null,
        public readonly ?MsgBox $warning = null,
        private readonly ?int $wanted = null,
    ) {
        $this->category = $tabs->current()->id ?? 'general';
    }

    public static function new(): self
    {
        return new self(
            self::listMenu(OptionsCatalog::categories(false)),
            self::listMenu(OptionsCatalog::entries('general', false)),
        );
    }

    /**
     * A one-level {@see Menu} over `$ids` (labels = ids, never painted),
     * headings disabled and skipped; on its landing row, or on `$at`.
     *
     * @param list<string> $ids
     */
    private static function listMenu(array $ids, ?int $at = null): Menu
    {
        $menu = Menu::new(
            array_map(static fn (string $id): MenuItem => MenuItem::new($id, $id)->withEnabled(!OptionsCatalog::isHeading($id)), $ids),
            MenuOptions::new()->withSkipDisabled(),
        );

        return $at === null ? $menu : $menu->openAt($at);
    }

    /**
     * The row ids of `$menu`, in order.
     *
     * @return list<string>
     */
    private static function ids(Menu $menu): array
    {
        return array_map(static fn (MenuItem $item): string => (string) $item->id, $menu->items());
    }

    public function capturesInput(): bool
    {
        return true;
    }

    public function minSize(): array
    {
        return [80, 24];
    }

    /** The option the selection sits on under `$c` (headings skipped). */
    public function selectedOption(OverlayContext $c): string
    {
        $g = $this->geometry($c);

        return $g['entries'][$g['index']];
    }

    /**
     * btop's layout (1-based), recomputed per call: the box origin, height,
     * items per page, pages, this tab's entries and the selection normalised
     * the way btop's redraw does (page clamped, row clamped to the page,
     * then moved forward off a heading — #1791b).
     *
     * The logo's extra height over the banner ({@see self::logoDelta()})
     * ships inside the result as `delta`: every caller (buttons, click,
     * paint) reads it from here, so hit-rects and painted rows can never
     * diverge — the box moves down by `delta` and shrinks by `delta`,
     * keeping its bottom row anchored where the banner layout had it.
     *
     * @return array{x: int, y: int, w: int, field: int, height: int, ih: int, pages: int, entries: list<string>, index: int, page: int, category: string, categories: list<string>, delta: int}
     */
    public function geometry(OverlayContext $c): array
    {
        $categories = OptionsCatalog::categories($c->gpu);
        $category = in_array($this->category, $categories, true) ? $this->category : 'general';
        $max = OptionsCatalog::maxItems($c->gpu);
        $y = max(1, intdiv($c->rows, 2) - 3 - $max);
        $w = self::boxWidth($c->cols);
        $x = intdiv($c->cols, 2) - intdiv($w, 2);
        $delta = self::logoDelta($c);
        $height = min($c->rows - 7 - $delta, $max + 4);
        $entries = OptionsCatalog::entries($category, $c->gpu);
        $n = count($entries);
        $ih = max(1, min($n, $height - 4));
        $pages = max(1, (int) ceil($n / $ih));
        $index = self::settle($entries, $ih, $pages, $this->wanted ?? $this->rows->cursor()->index());

        return [
            'x' => $x, 'y' => $y, 'w' => $w, 'field' => self::fieldWidth($w),
            'height' => $height, 'ih' => $ih, 'pages' => $pages,
            'entries' => $entries, 'index' => $index, 'page' => intdiv($index, $ih),
            'category' => $category, 'categories' => $categories, 'delta' => $delta,
        ];
    }

    /**
     * btop's redraw normalization of a wanted row `$raw`: its page clamped
     * to the last, the row clamped to that page, then moved forward off a
     * heading (#1791b). A page flip or a click picks its row through here
     * before it moves the {@see $rows} cursor.
     *
     * @param list<string> $entries
     */
    private static function settle(array $entries, int $ih, int $pages, int $raw): int
    {
        $n = count($entries);
        $page = min(intdiv(max(0, $raw), $ih), $pages - 1);
        $selectMax = min($ih - 1, $n - 1 - $ih * $page);
        $index = $ih * $page + min(max(0, $raw) - $ih * $page, $selectMax);
        if ($index < $ih * $page) {
            $index = $ih * $page;
        }
        for ($i = 0; $i < $n && OptionsCatalog::isHeading($entries[$index]); $i++) {
            $index = ($index + 1) % $n;
        }

        return $index;
    }

    /**
     * Rows the resolved logo adds over the 6-row banner; 0 keeps every
     * geometry and paint term at its legacy value (the byte-identical
     * fallback). Two gates: the legacy interior floor (the box needs a
     * usable 6-row core before trading rows for a bigger logo is honest)
     * AND the true extents of the delta'd layout — geometry() clamps `y`
     * to 1 and its height min() can land on the content term, either of
     * which lets the bottom border ride past the last row while the floor
     * check still passes. The arithmetic below mirrors geometry() exactly.
     */
    private static function logoDelta(OverlayContext $c): int
    {
        if ($c->logo === null) {
            return 0;
        }
        $delta = $c->logo->art->height() - Banner::height();
        if ($delta <= 0) {
            return 0;
        }
        if ($c->rows - 7 - $delta < 6) {
            return 0;
        }
        $max = OptionsCatalog::maxItems($c->gpu);
        $y = max(1, intdiv($c->rows, 2) - 3 - $max);
        $height = min($c->rows - 7 - $delta, $max + 4);

        return Logo::blockFits($y - 1, $y + 5 + $delta + $height, $c->rows) ? $delta : 0;
    }

    /**
     * btop's Menu::mouse_mappings (0-based [x, y, w, h]): `select_cat_<n>`
     * per tab (not while editing) and the selected row's `left` / `right`
     * arrows (bool, int and list options, not while editing).
     *
     * @return array<string, array{0: int, 1: int, 2: int, 3: int}>
     */
    public function buttons(OverlayContext $c): array
    {
        if ($this->edit !== null || $this->warning !== null) {
            return [];
        }
        $g = $this->geometry($c);
        $map = [];
        $tab = $c->gpu ? 12 : 15;
        foreach ($g['categories'] as $i => $_) {
            $map['select_cat_' . $i] = [$g['x'] + 1 + $tab * $i, $g['y'] + 5 + $g['delta'], $tab, 3];
        }
        $option = $g['entries'][$g['index']];
        if (self::isTwoD($option, $c)) {
            $line = $g['y'] + 9 + $g['delta'] + ($g['index'] - $g['page'] * $g['ih']);
            $map['left'] = [$g['x'] - 1, $line - 1, 5, 1];
            $map['right'] = [$g['x'] + $g['field'] - 5, $line - 1, 5, 1];
        }

        return $map;
    }

    public function update(Msg $msg, OverlayContext $c): OverlayResult
    {
        if ($this->warning !== null) {
            // btop: while a warning shows, keys go to its msgBox only.
            $r = $this->warning->update($msg, $c);

            return OverlayResult::keep($this->mutate(warning: $r->overlay instanceof MsgBox ? $r->overlay : null, warningSet: true));
        }
        $g = $this->geometry($c);
        $self = $this->synced($g);
        $option = $g['entries'][$g['index']];

        if ($this->edit !== null) {
            return $self->editKey($msg, $c, $option);
        }

        $vim = $c->config->bool('vim_keys');
        $key = KeyName::mapped($msg, $self->buttons($c));
        if ($key === 'mouse_click' && $msg instanceof MouseMsg) {
            return $self->click($msg, $c, $g, $option);
        }
        if (in_array($key, ['enter', 'e', 'E'], true) && self::isEditable($option, $c)) {
            return OverlayResult::keep($self->editing($option, $c->config));
        }
        if (in_array($key, ['escape', 'q', 'o', 'backspace'], true)) {
            return OverlayResult::close();
        }
        if (in_array($key, ['down', 'mouse_scroll_down'], true) || ($vim && $key === 'j')) {
            return OverlayResult::keep($self->mutate(rows: $self->rows->step(new KeyMsg(KeyType::Down))->menu()));
        }
        if (in_array($key, ['up', 'mouse_scroll_up'], true) || ($vim && $key === 'k')) {
            return OverlayResult::keep($self->mutate(rows: $self->rows->step(new KeyMsg(KeyType::Up))->menu()));
        }
        if ($g['pages'] > 1 && in_array($key, ['page_down', 'page_up'], true)) {
            $page = $g['page'] + ($key === 'page_down' ? 1 : -1);
            $page = $page >= $g['pages'] ? 0 : ($page < 0 ? $g['pages'] - 1 : $page);

            return OverlayResult::keep($self->picked($g, $page * $g['ih']));
        }
        if ($key === 'tab' || $key === 'shift_tab') {
            return OverlayResult::keep($self->tabbed($self->tabs->step(new KeyMsg($key === 'tab' ? KeyType::Down : KeyType::Up))->menu(), $c));
        }
        // #1411: the digit is the box toggle's — 0 general ... 5 gpu.
        $digit = str_starts_with($key, 'select_cat_') ? substr($key, 11) : $key;
        if (strlen($digit) === 1 && ctype_digit($digit) && isset($g['categories'][(int) $digit])) {
            return OverlayResult::keep($self->tabbed($self->tabs->openAt((int) $digit), $c));
        }
        if (in_array($key, ['left', 'right'], true) || ($vim && in_array($key, ['h', 'l'], true))) {
            return $self->changed($option, $key === 'right' || $key === 'l', $c);
        }

        return OverlayResult::keep($self);
    }

    /** btop's mouse_click branch: outside closes, a row selects (twice: edits). */
    private function click(MouseMsg $msg, OverlayContext $c, array $g, string $option): OverlayResult
    {
        // btop compares the 1-based mouse cell against its 1-based origin.
        [$mx, $my, $x, $y] = [$msg->x, $msg->y, $g['x'], $g['y']];
        if ($mx < $x || $mx > $x + $g['w'] + 2 || $my < $y + 6 + $g['delta'] || $my > $y + 6 + $g['delta'] + $g['height']) {
            return OverlayResult::close();
        }
        if ($mx < $x + $g['field'] + 1 && $my > $y + 8 + $g['delta']) {
            $row = $my - $y - 9 - $g['delta'];
            $target = $g['page'] * $g['ih'] + $row;
            if ($target !== $g['index']) {
                return OverlayResult::keep($this->picked($g, $target));
            }
            if (self::isEditable($option, $c)) {
                return OverlayResult::keep($this->editing($option, $c->config));
            }
        }

        return OverlayResult::keep($this);
    }

    /**
     * The menus re-based on the context's tabs and entries, on the
     * normalized selection `$g` read (a no-op unless a GPU answered, or the
     * open tab vanished, since the last key).
     */
    private function synced(array $g): self
    {
        $tabs = $this->tabs;
        if (self::ids($tabs) !== $g['categories'] || $this->category !== $g['category']) {
            $tabs = self::listMenu($g['categories'], (int) array_search($g['category'], $g['categories'], true));
        }
        $rows = $this->rows;
        if (self::ids($rows) !== $g['entries'] || $rows->cursor()->index() !== $g['index']) {
            $rows = self::listMenu($g['entries'], $g['index']);
        }

        return $this->mutate(tabs: $tabs, rows: $rows, wanted: null, wantedSet: true);
    }

    /**
     * The row `$raw` (a page start, a clicked row) selected, normalized as
     * btop's redraw would; `$raw` itself is kept until the next key so each
     * redraw normalizes it against its own geometry.
     */
    private function picked(array $g, int $raw): self
    {
        return $this->mutate(rows: $this->rows->openAt(self::settle($g['entries'], $g['ih'], $g['pages'], $raw)), wanted: $raw, wantedSet: true);
    }

    /** A tab change: the tab's entries from their landing row — the first option past the opening heading. */
    private function tabbed(Menu $tabs, OverlayContext $c): self
    {
        return $this->mutate(tabs: $tabs, rows: self::listMenu(OptionsCatalog::entries((string) $tabs->current()?->id, $c->gpu)));
    }

    private function editing(string $option, Config $config): self
    {
        return $this->mutate(edit: TextEdit::new($config->asString($option), numeric: OptionsCatalog::isInt($option)), editSet: true);
    }

    /** btop's `editing` branch: escape / a click cancel, enter applies, the rest edits. */
    private function editKey(Msg $msg, OverlayContext $c, string $option): OverlayResult
    {
        $key = KeyName::of($msg);
        if ($key === 'escape' || $key === 'mouse_click') {
            return OverlayResult::keep($this->mutate(edit: null, editSet: true));
        }
        $edit = $this->edit ?? TextEdit::new();
        if ($key === 'enter') {
            $closed = $this->mutate(edit: null, editSet: true);
            try {
                $value = self::parsed($option, $edit->text, $c->config);
            } catch (InvalidOptionValue $e) {
                return OverlayResult::keep($closed->warned($e->getMessage()));
            }

            return new OverlayResult($closed, null, null, [$option => $value]);
        }
        $next = $msg instanceof KeyMsg ? TextKeys::apply($edit, $msg) : null;

        return OverlayResult::keep($next === null ? $this : $this->mutate(edit: $next, editSet: true));
    }

    /**
     * The edited text as the value btop would store: ints through the
     * file law (digits, range) — proc_box_width_percent clamped to 100
     * first (#1476) — strings through the option's string law.
     *
     * @throws InvalidOptionValue
     */
    private static function parsed(string $option, string $text, Config $config): int|string
    {
        if ($option === 'proc_box_width_percent' && $text !== '' && ctype_digit($text) && strlen(ltrim($text, '0')) <= 10 && (int) $text <= Option::INT_MAX) {
            $text = (string) min(100, (int) $text);
        }

        return OptionsCatalog::isInt($option)
            ? $config->withParsed($option, $text)->int($option)
            : $config->with($option, $text)->string($option);
    }

    /**
     * btop's left / right branch: step an int, flip a bool, cycle a list —
     * returning the writes (plus btop's companion writes: truecolor flips
     * lowcolor, force_tty drives tty_mode off a real console) or a warning
     * for a value btop rejects.
     */
    private function changed(string $option, bool $right, OverlayContext $c): OverlayResult
    {
        $config = $c->config;
        if (OptionsCatalog::isInt($option)) {
            $value = $config->int($option) + ($option === 'update_ms' ? 100 : 1) * ($right ? 1 : -1);
            if ($option === 'proc_box_width_percent' && $value >= 0) {
                $value = min(100, $value);
            }
            try {
                $config->with($option, $value);
            } catch (InvalidOptionValue $e) {
                return OverlayResult::keep($this->warned($e->getMessage()));
            }

            return new OverlayResult($this, null, null, [$option => $value]);
        }
        if (OptionsCatalog::isBool($option)) {
            $on = !$config->bool($option);
            $set = [$option => $on];
            if ($option === 'truecolor') {
                $set['lowcolor'] = !$config->bool('lowcolor');
            } elseif ($option === 'force_tty' && !$config->bool('tty_console')) {
                // btop: only when not on a real /dev/tty console (bin's
                // posix_ttyname check, carried as runtime tty_console).
                $set['tty_mode'] = $on;
            }

            return new OverlayResult($this, null, null, $set);
        }
        $list = self::choices($option, $c);
        if ($list === null) {
            return OverlayResult::keep($this);
        }
        $count = count($list);
        $i = self::position($option, $list, $c);
        if ($right) {
            $i = $i + 1 >= $count ? 0 : $i + 1;
        } else {
            $i = $i - 1 < 0 ? $count - 1 : $i - 1;
        }
        $value = $option === 'color_theme' ? self::registry($c)->configValue(self::registry($c)->entries()[$i]) : $list[$i];
        try {
            $config->with($option, $value);
        } catch (InvalidOptionValue $e) {
            return OverlayResult::keep($this->warned($e->getMessage()));
        }

        return new OverlayResult($this, null, null, [$option => $value]);
    }

    /** btop's warning msgBox: `min(78, ulen + 10)` wide, the text wrapped to 74. */
    private function warned(string $text): self
    {
        // finding-136 law, the Menus::warning shape: cutting at 74 lopped
        // the tail of the repair text — exactly where an invalid-value
        // notice names the range or value it rejected. Wrap to the box
        // width; the msgBox grows one row per wrapped line.
        $lines = explode("\n", Width::wrap($text, 74));

        $box = MsgBox::ok(
            min(78, mb_strlen($text) + 10),
            Lang::t('overlay.title.warning'),
            static fn (Ink $ink): array => $lines,
        );

        return $this->mutate(warning: $box, warningSet: true);
    }

    /**
     * The values `←`/`→` cycle for a list option (btop optionsList), null
     * for options edited as text.
     *
     * @return list<string>|null
     */
    public static function choices(string $option, OverlayContext $c): ?array
    {
        if ($option === 'color_theme') {
            return self::registry($c)->names();
        }
        if (in_array($option, self::RUNTIME_LISTS, true)) {
            return $c->choices[$option] ?? (str_starts_with($option, 'cpu_graph_') ? Schema::CPU_GRAPH_FIELDS : ['Auto']);
        }
        $allowed = Schema::option($option)?->allowed;

        return $allowed === null ? null : array_values($allowed);
    }

    /** btop's index of the current value in the list; the list size when absent. */
    private static function position(string $option, array $list, OverlayContext $c): int
    {
        if ($option === 'color_theme') {
            $current = $c->config->colorTheme();
            foreach (self::registry($c)->entries() as $i => $entry) {
                if ($entry->path() === $current || $entry->matches($current)) {
                    return $i;
                }
            }

            return count($list);
        }
        $i = array_search($c->config->string($option), $list, true);

        return $i === false ? count($list) : (int) $i;
    }

    private static function registry(OverlayContext $c): ThemeRegistry
    {
        return $c->themes ?? ThemeRegistry::fromDirs();
    }

    /** btop is2D || isBrowsable: the row shows `←`/`→`. */
    private static function isTwoD(string $option, OverlayContext $c): bool
    {
        return !OptionsCatalog::isHeading($option)
            && (OptionsCatalog::isInt($option) || OptionsCatalog::isBool($option) || self::choices($option, $c) !== null);
    }

    /** btop isEditable: an int, or a string that is not a list. */
    private static function isEditable(string $option, OverlayContext $c): bool
    {
        return OptionsCatalog::isInt($option)
            || (!OptionsCatalog::isBool($option) && !OptionsCatalog::isHeading($option) && self::choices($option, $c) === null);
    }

    /**
     * Paint banner, frame, category tabs, one row per visible option and the
     * description pane. Row cells come straight from OptionRow::renderRow():
     * the label region is always padded two cells wider than the label's
     * truncation cap (`$vw = $band - 2 - $lw`, filled by ljust), so label and
     * value keep a two-cell gutter; while editing the label cap drops to
     * `$band - 8` and the live TextEdit draws one cell narrower than the
     * value band it owns (`view($vw - 1)`) to leave its caret room. Nothing
     * pads $name here; the reservation lives in the widget.
     */
    public function paint(Surface $surface, OverlayContext $c): void
    {
        $ink = $c->ink;
        $g = $this->geometry($c);
        ['x' => $x, 'y' => $y, 'height' => $height] = $g;
        $border = $c->border();
        $hi = $ink->fg('hi_fg');
        $bold = MenuDraw::BOLD;

        if ($g['delta'] !== 0) {
            Logo::paint($surface, $y - 1, $c->logo->art, $c->logo->frameIndex, $ink);
        } else {
            Banner::paint($surface, $y - 1, $ink, $c->tty());
        }
        MenuDraw::box($surface, $c, $x, $y + 6 + $g['delta'], $g['w'], $height, $hi . 'tab' . $ink->fg('main_fg') . '→');
        $clip = MenuDraw::inside($x, $y + 6 + $g['delta'], $g['w'], $height);
        $frame = Rect::new($x - 1, $y + 5 + $g['delta'], $g['w'], $height);
        $divider = $x + $g['field'] + 1;
        MenuDraw::at(
            $surface,
            $y + 8 + $g['delta'],
            $x,
            $hi . '├' . $ink->fg('div_line') . str_repeat('─', $g['field']) . '┬' . str_repeat('─', max(0, $g['w'] - $g['field'] - 3)) . $hi . '┤',
            '',
            $frame,
        );
        MenuDraw::at($surface, $y + 5 + $g['delta'] + $height, $divider, $hi . '┴', '', $frame);
        for ($i = 0; $i < $height - 4; $i++) {
            MenuDraw::at($surface, $y + 9 + $g['delta'] + $i, $divider, $ink->fg('div_line') . '│', '', $clip);
        }

        // Category tabs: the open one is a selected_bg block around `[name]`,
        // inactive ones `digit + name `, then btop's Mv::r(7) (gpu build) /
        // Mv::r(10) gap.
        $col = $x + 4;
        $active = $ink->bg('selected_bg') . $ink->fg('selected_fg');
        foreach ($g['categories'] as $i => $cat) {
            $label = Lang::t('menu.options.category.' . $cat);
            $text = $cat === $g['category']
                ? $active . '[' . $label . ']' . MenuDraw::RESET
                : $hi . $i . $ink->fg('title') . $label . ' ';
            $col += MenuDraw::at($surface, $y + 7 + $g['delta'], $col, $bold . $text, '', $clip) + ($c->gpu ? 7 : 10);
        }

        if ($g['pages'] > 1) {
            [$open, $close] = $border->embedJunctions(true);
            MenuDraw::at(
                $surface,
                $y + 5 + $g['delta'] + $height,
                $x + 2,
                $hi . $open . $bold . '↑' . $ink->fg('title') . ' '
                    . Lang::t('overlay.options.page', ['page' => $g['page'] + 1, 'pages' => $g['pages']]) . ' '
                    . $hi . '↓' . MenuDraw::UNBOLD . $close,
                '',
                $frame,
            );
        }

        $styles = self::rowStyles($ink);
        $cy = $y + 9 + $g['delta'];
        $entries = $g['entries'];
        $from = $g['page'] * $g['ih'];
        for ($i = $from; $i < min(count($entries), $from + $g['ih']); $i++) {
            $entry = $entries[$i];
            if (OptionsCatalog::isHeading($entry)) {
                MenuDraw::at($surface, $cy, $x + 2, $hi . $bold . MenuDraw::cut(OptionsCatalog::heading($entry), $g['field'] - 2) . MenuDraw::UNBOLD, '', $clip);
                $cy++;
                continue;
            }
            $selected = $i === $g['index'];
            $list = self::choices($entry, $c);
            $value = $entry === 'color_theme' ? pathinfo($c->config->colorTheme(), PATHINFO_FILENAME) : $c->config->asString($entry);
            $name = OptionsCatalog::label($entry);
            if ($selected && $list !== null) {
                $name .= ' ' . (self::position($entry, $list, $c) + 1) . '/' . count($list);
            }
            $editing = $selected && $this->edit !== null;
            MenuDraw::at($surface, $cy, $x + 1, OptionRow::renderRow(
                $name,
                $editing ? $this->edit : $value,
                $selected,
                $editing,
                self::isTwoD($entry, $c),
                $g['field'],
                selBg: $styles['selBg'],
                selFg: $styles['selFg'],
                editable: self::isEditable($entry, $c),
                tty: $c->tty(),
                title: $styles['title'],
                main: $styles['main'],
            ), '', $clip);
            $cy++;
            if ($selected) {
                $this->paintDescription($surface, $c, $entry, $x + $g['field'] + 3, $y + $g['delta'], $height, $clip);
            }
        }

        $this->warning?->paint($surface, $c);
    }

    /** The selected option's description one cell past the divider: btop's bold title line, then main_fg (cut at the box bottom). */
    private function paintDescription(Surface $surface, OverlayContext $c, string $option, int $descX, int $y, int $height, Rect $clip): void
    {
        $ink = $c->ink;
        $cyy = $y + 8;
        foreach (OptionsCatalog::description($option) as $n => $line) {
            $cyy++;
            if ($cyy > $y + $height + 4) {
                break;
            }
            $sgr = $n === 0 ? $ink->fg('title') . MenuDraw::BOLD : $ink->fg('main_fg');
            MenuDraw::at($surface, $cyy, $descX, $sgr . $line, '', $clip);
        }
    }

    /**
     * The four OptionRow styles from the theme, rendered in the App's
     * colour profile (the same escapes {@see Ink} produces).
     *
     * @return array{selBg: Style, selFg: Style, title: Style, main: Style}
     */
    private static function rowStyles(Ink $ink): array
    {
        $style = static function (string $key, bool $bg) use ($ink): Style {
            $color = $ink->palette()->color($key);
            $s = Style::new()->colorProfile($ink->profile());
            if ($color === null) {
                return $s;
            }

            return $bg ? $s->background($color) : $s->foreground($color);
        };

        return [
            'selBg' => $style('selected_bg', true),
            'selFg' => $style('selected_fg', false),
            'title' => $style('title', false),
            'main' => $style('main_fg', false),
        ];
    }

    private function mutate(
        ?Menu $tabs = null,
        ?Menu $rows = null,
        ?TextEdit $edit = null,
        bool $editSet = false,
        ?MsgBox $warning = null,
        bool $warningSet = false,
        ?int $wanted = null,
        bool $wantedSet = false,
    ): self {
        return new self(
            $tabs ?? $this->tabs,
            $rows ?? $this->rows,
            $editSet ? $edit : $this->edit,
            $warningSet ? $warning : $this->warning,
            $wantedSet ? $wanted : $this->wanted,
        );
    }
}
