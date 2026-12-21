<?php

declare(strict_types=1);

namespace SugarCraft\Widgets\Menu;

use SugarCraft\Core\Cmd;
use SugarCraft\Core\Concerns\Mutable;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Model;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\KeyReleaseMsg;
use SugarCraft\Core\Subscriptions;
use SugarCraft\Core\Util\Width;
use SugarCraft\Style\Style;

/**
 * A keyboard-driven menu over a tree of {@see MenuItem}s, with cascades
 * (submenus) and an optional dropdown layout under a menu bar.
 *
 * `Menu::new($tree)` starts on the first root item with no cascade open. The
 * cursor is an immutable {@see MenuCursor} path held by the instance, never
 * a static, so two menus, or two versions of one menu, never share it. Keys:
 *
 *  - Up and Down move within the active level and wrap at both ends;
 *  - Right opens the cascade of a branch item and does nothing on a leaf;
 *  - Enter opens the cascade of a branch item, and on a leaf returns a Cmd
 *    that sends a {@see MenuSelectedMsg} with the leaf's id and index path;
 *  - Left and Escape close the active cascade back to its parent item, and
 *    do nothing (no Cmd) on the root level.
 *
 * Every other key, a key release, and a Ctrl or Alt chord is ignored. Only a
 * leaf selection returns a Cmd. Like Confirm there is no focus gate: the host
 * routes keys to the menu while it is shown. The key map is the same in both
 * layouts.
 *
 * {@see view()} draws the open levels left to right. In the default layout
 * each level is a column, the cascade of an item starting on that item's row
 * beside it; the item under the cursor on every open level is marked `> `
 * and a branch carries a trailing `▸`. {@see withDropdown()} draws the root
 * level as a one-line bar instead, the item under the cursor in brackets,
 * and the open cascade as a dropdown starting on the line below, under its
 * bar item, with deeper cascades to its right. The view is a pure function
 * of the tree, the cursor and the layout flag, with trailing spaces trimmed;
 * with the opt-in modes below it also depends on the options, the closed
 * state ({@see isClosed()} drops the bar brackets and every cursor mark) and
 * the hover preview ({@see preview()} draws one more level), so a host that
 * caches a frame keys it on all of them, on the disabled style, and on
 * the width budget below.
 *
 * Immutable: every `with*()` and {@see update()} returns a new instance
 * through `mutate()` from sugar-core `Concerns\Mutable`; a key that changes
 * nothing returns the same instance.
 *
 * Opt-in modes. Everything above is the default, and stays exactly so until
 * a {@see MenuOptions} with a mode on is passed to {@see new()} or
 * {@see withOptions()}. The modes are separator skip, disabled skip,
 * leading-separator skip, bar walk, closed state ({@see openAt()},
 * {@see closeAll()}, {@see isClosed()}), vim keys, toggle rows, hover preview
 * ({@see hover()}, {@see preview()}) and root title; {@see MenuOptions}
 * spells out each one, and {@see MenuOptions::menuBar()} turns them all on.
 * Beside them, {@see step()} is the consumed-key result: the same key map
 * as {@see update()}, returning a {@see MenuStep} that says whether the key
 * was consumed, so a host can tell a key that did nothing from a key the
 * menu does not handle.
 *
 * Row kinds hold in every mode: a {@see MenuItemKind::Separator} row is
 * drawn as a rule and a {@see MenuItemKind::Toggle} row with a check
 * column, and neither a separator nor a disabled row is ever opened or
 * chosen. A tree built only with {@see MenuItem::new()} has neither. A
 * disabled row is muted in the frame (W-15): its cell — cursor mark and
 * label, bar entry and cascade row alike — is drawn in the
 * {@see withDisabledStyle()} style, dim by default, so the row that
 * silently refuses Enter never reads like a live one.
 *
 * Mirrors charmbracelet/bubbles' `list` family in role only — a cursor-driven
 * selectable list that is a `Model` — and not in shape: upstream `list.Model`
 * is a flat filterable list, and the package ships no menu component at any
 * tag checked (v0.21.1, v1.0.1, v2.2.2 and the current tip), so the cascade
 * stays a SugarCraft original.
 */
final class Menu implements Model
{
    use Mutable;

    private const MARK = '> ';
    private const NO_MARK = '  ';
    private const BRANCH = ' ▸';
    private const CHECKED = '✓ ';
    private const UNCHECKED = '  ';
    private const RULE = '─';

    /** Vim key => the named key it acts as, under the vim-key mode. */
    private const VIM = [
        'k' => KeyType::Up,
        'j' => KeyType::Down,
        'l' => KeyType::Right,
        'h' => KeyType::Left,
        'o' => KeyType::Enter,
        'q' => KeyType::Escape,
    ];

    /**
     * @param list<MenuItem> $items
     */
    private function __construct(
        public readonly array $items,
        public readonly MenuCursor $cursor,
        public readonly bool $dropdown,
        public readonly MenuOptions $options,
        public readonly bool $closed,
        public readonly bool $previewing,
        ?Style $disabledStyle = null,
        public readonly int $width = 0,
    ) {
        $this->disabledStyle = $disabledStyle ?? Style::new()->dim();
    }

    /**
     * Style drawn on a disabled row (W-15) — dim by default, so the
     * state that gates input is visible in the frame.
     */
    public readonly Style $disabledStyle;

    /**
     * @param array<MenuItem> $tree    the root level; non-MenuItem entries throw a \TypeError
     * @param ?MenuOptions    $options the opt-in modes; null is {@see MenuOptions::new()}, every mode off
     */
    public static function new(array $tree, ?MenuOptions $options = null): self
    {
        $items = MenuItem::listOf($tree);
        $options ??= MenuOptions::new();
        return new self($items, self::landOn(MenuCursor::new(), $items, $options), false, $options, false, false);
    }

    public function init(): ?\Closure
    {
        return null;
    }

    public function subscriptions(): ?Subscriptions
    {
        return null;
    }

    /**
     * @return array{0: Menu, 1: ?\Closure}
     */
    public function update(Msg $msg): array
    {
        $step = $this->step($msg);
        return [$step->menu, $step->cmd];
    }

    /**
     * The consumed-key result: {@see update()} with the answer it cannot
     * give, whether the menu consumed the key. The key map, the next menu
     * and the Cmd are the same as {@see update()}'s.
     */
    public function step(Msg $msg): MenuStep
    {
        $key = $this->keyOf($msg);
        if ($key === null || $this->items === [] || $this->isClosed()) {
            return MenuStep::new($this, null, false, false);
        }
        [$next, $cmd] = match ($key) {
            KeyType::Up => [$this->move(-1), null],
            KeyType::Down => [$this->move(1), null],
            KeyType::Right => [$this->right(), null],
            KeyType::Enter => $this->activate(),
            KeyType::Left => [$this->left(), null],
            default => [$this->escape(), null],
        };
        return MenuStep::new($next, $cmd, true, $next !== $this);
    }

    public function view(): string
    {
        if ($this->items === []) {
            return '';
        }
        $closed = $this->isClosed();
        $path = $this->cursor->path;
        $levels = $closed ? [$this->items] : $this->levels();
        if (!$closed && $this->previewing) {
            $levels[] = $this->current()?->children ?? [];
        }
        /** @var array<int, string> $rows */
        $rows = [];

        if ($this->dropdown) {
            $bar = '';
            $x = 0;
            foreach ($this->items as $i => $item) {
                $onBar = !$closed && $i === $path[0];
                $entry = $onBar ? '[' . $item->label . ']' : ' ' . $item->label . ' ';
                if (!$item->enabled) {
                    $entry = $this->disabledStyle->render($entry);
                }
                if ($onBar) {
                    $x = Width::string($bar);
                }
                $bar .= $entry;
            }
            $rows[0] = $bar;
            $y = 1;
            $first = 1;
        } else {
            $x = 0;
            $y = 0;
            $first = 0;
        }

        // W-35/061: 0 is unbounded (every default frame byte-identical);
        // over a positive budget the cells left after the dropdown bar offset
        // and the inter-column gaps are shared equally between the drawn
        // levels, so each column is truncated to its per-column share and a
        // narrow cascade signals its overflow instead of overrunning the
        // host's frame. A cascade too narrow to give every column a cell
        // still draws one `…` per column — the signal survives the degenerate
        // case even though the frame then exceeds the budget.
        $columns = count($levels) - $first;
        $share = 0;
        if ($this->width > 0 && $columns > 0) {
            $share = max(1, intdiv(max(0, $this->width - $x) - ($columns - 1), $columns));
        }

        for ($depth = $first, $n = count($levels); $depth < $n; $depth++) {
            $marked = $closed ? -1 : ($path[$depth] ?? -1);
            $cells = $this->cells($levels[$depth], $marked, $share);
            $width = 0;
            foreach ($cells as $row => $cell) {
                $line = $rows[$y + $row] ?? '';
                $rows[$y + $row] = Width::padRight($line, $x) . $cell;
                $width = max($width, Width::string($cell));
            }
            $x += $width + 1;
            $y += $path[$depth] ?? 0;
        }

        $out = [];
        for ($r = 0, $last = max(array_keys($rows)); $r <= $last; $r++) {
            $out[] = rtrim($rows[$r] ?? '', ' ');
        }
        return implode("\n", $out);
    }

    public function __toString(): string
    {
        return $this->view();
    }

    /** @return list<MenuItem> the root level */
    public function items(): array
    {
        return $this->items;
    }

    public function cursor(): MenuCursor
    {
        return $this->cursor;
    }

    /** The opt-in modes; every mode is off unless set through {@see new()} or {@see withOptions()}. */
    public function options(): MenuOptions
    {
        return $this->options;
    }

    /** True when {@see view()} draws the root level as a bar with dropdowns. */
    public function isDropdown(): bool
    {
        return $this->dropdown;
    }

    /** 0 on the root level, 1 inside the first cascade, and so on. */
    public function depth(): int
    {
        return $this->cursor->depth();
    }

    /** True while a cascade is open (never while the menu is closed). */
    public function isOpen(): bool
    {
        return !$this->isClosed() && $this->cursor->depth() > 0;
    }

    /**
     * True when the menu is closed: the closed-state mode is on and either a
     * key or {@see closeAll()} closed it, or the tree is empty. Always false
     * with the mode off.
     */
    public function isClosed(): bool
    {
        return $this->options->closable && ($this->closed || $this->items === []);
    }

    /**
     * The hover preview: the cursor path of the branch whose cascade is
     * shown without being entered, or null when nothing is previewed. Only
     * {@see hover()} under the hover-preview mode starts one.
     *
     * @return ?non-empty-list<int>
     */
    public function preview(): ?array
    {
        return $this->previewing ? $this->cursor->path : null;
    }

    /** @return list<MenuItem> the active level, the one Up and Down move in */
    public function level(): array
    {
        $levels = $this->levels();
        return $levels[count($levels) - 1];
    }

    /** The item under the cursor, or null for an empty menu. */
    public function current(): ?MenuItem
    {
        return $this->level()[$this->cursor->index()] ?? null;
    }

    /**
     * A new tree, with the cursor back on the first root item and every
     * cascade closed, since the old path may not exist in the new tree.
     * Any hover preview ends.
     *
     * @param array<MenuItem> $tree non-MenuItem entries throw a \TypeError
     */
    public function withItems(array $tree): self
    {
        $items = MenuItem::listOf($tree);
        return $this->mutate([
            'items' => $items,
            'cursor' => self::landOn(MenuCursor::new(), $items, $this->options),
            'previewing' => false,
        ]);
    }

    /** Draw the root level as a menu bar and the open cascade as a dropdown below it. */
    public function withDropdown(bool $dropdown = true): self
    {
        return $this->mutate(['dropdown' => $dropdown]);
    }

    /**
     * Budget the drawn columns to this many cells in total (061). `0` —
     * the default — is unbounded (the W-35 law): every frame renders exactly
     * as it did before the budget existed. Over a positive budget each open
     * level's cells are truncated to the level's share of the cells left
     * after the dropdown bar offset and the inter-column gaps, and a cell
     * that loses text ends with the lib's `…` scroll-mark glyph, so a
     * narrow cascade signals its overflow instead of being cut off silently
     * by the host's frame. The cursor mark and check column ride at the
     * head of every cell, so they survive the clip before the marker does;
     * the dropdown bar line itself is not budgeted. A negative width
     * throws.
     */
    public function withWidth(int $cells): self
    {
        if ($cells < 0) {
            throw new \InvalidArgumentException('menu width must be >= 0');
        }
        return $this->mutate(['width' => $cells]);
    }

    /**
     * Set the style drawn on disabled rows (W-15, the Tree blurred-cursor
     * precedent). Null restores the default dim; {@see Style::new()} mutes
     * nothing, opting out of the affordance.
     */
    public function withDisabledStyle(?Style $style): self
    {
        return $this->mutate(['disabledStyle' => $style ?? Style::new()->dim()]);
    }

    /**
     * Set the opt-in modes. The cursor stays where it is unless the new
     * modes skip its row: a row before the active level's first landing
     * row, or a separator or disabled row the skip modes no longer let it
     * rest on, re-lands it on that level's landing row, as if the level had
     * just opened. Turning the closed state off reopens a closed menu, and
     * turning the hover preview off ends a preview.
     */
    public function withOptions(MenuOptions $options): self
    {
        return $this->mutate([
            'options' => $options,
            'cursor' => self::settle($this->cursor, $this->level(), $options),
            'closed' => $options->closable && $this->closed,
            'previewing' => $options->hoverPreview && $this->previewing,
        ]);
    }

    /**
     * Open the root item at $index (0-based): the cursor moves to it, and
     * when it is a branch its cascade opens, landing on its first row (or,
     * under the skip modes, its first row the cursor may rest on). This
     * reopens a closed menu; an index outside the root level returns
     * {@see closeAll()} instead, and a root row the skip modes never let
     * the cursor rest on (a separator or a disabled row) returns the same
     * instance.
     */
    public function openAt(int $index): self
    {
        if ($index < 0 || $index >= count($this->items)) {
            return $this->closeAll();
        }
        if (!$this->rests($this->items[$index])) {
            return $this;
        }
        $cursor = MenuCursor::new()->withIndex($index);
        if ($this->opens($this->items[$index])) {
            $cursor = self::landOn($cursor->descend(), $this->items[$index]->children, $this->options);
        }
        return $this->mutate(['cursor' => $cursor, 'closed' => false, 'previewing' => false]);
    }

    /**
     * Close every cascade and end any preview, the cursor back on its root
     * item. Under the closed-state mode the menu is closed as well.
     */
    public function closeAll(): self
    {
        $root = $this->cursor->depth() === 0 ? $this->cursor : MenuCursor::new()->withIndex($this->cursor->path[0]);
        $closed = $this->options->closable;
        if ($root === $this->cursor && $closed === $this->closed && !$this->previewing) {
            return $this;
        }
        return $this->mutate(['cursor' => $root, 'closed' => $closed, 'previewing' => false]);
    }

    /**
     * The hover preview, as a pointer hovering a row would drive it: the
     * cursor moves to $path (a full index path from the root level, the
     * shape of {@see MenuCursor::path()}), and when that row is a branch its
     * cascade is previewed without being entered. Right and Enter enter the
     * preview; Up and Down end it; Left and Escape end it before any level
     * closes.
     *
     * Returns the same instance when the hover-preview mode is off, the
     * menu is closed, or the path names no row, crosses a row that is not
     * an openable branch, or ends on a separator or disabled row. It does
     * the same for a row a pointer could not reach: one whose level is
     * neither open on the cursor path nor the previewed cascade, so a hover
     * never opens the ancestor levels it would otherwise have to cross.
     *
     * @param list<int> $path
     */
    public function hover(array $path): self
    {
        if (!$this->options->hoverPreview || $this->isClosed() || $path === [] || !array_is_list($path)) {
            return $this;
        }
        $parent = array_slice($path, 0, -1);
        $open = $this->cursor->path;
        $shown = count($parent) < count($open)
            ? array_slice($open, 0, count($parent)) === $parent
            : $this->previewing && $parent === $open;
        if (!$shown) {
            return $this;
        }
        $level = $this->items;
        $cursor = null;
        $item = null;
        foreach ($path as $depth => $index) {
            if ($item !== null) {
                if (!$this->opens($item)) {
                    return $this;
                }
                $level = $item->children;
            }
            $item = $level[$index] ?? null;
            if (!$item instanceof MenuItem || !$item->isSelectable()) {
                return $this;
            }
            $cursor = $depth === 0 ? MenuCursor::new()->withIndex($index) : $cursor?->descend()->withIndex($index);
        }
        $previewing = $item !== null && $this->opens($item);
        if ($cursor === null || ($cursor->path === $this->cursor->path && $previewing === $this->previewing)) {
            return $this;
        }
        return $this->mutate(['cursor' => $cursor, 'previewing' => $previewing]);
    }

    /**
     * The named key $msg acts as, or null when the menu ignores it: key
     * releases, Ctrl and Alt chords, and non-key messages. A Char key is a
     * vim key only under the vim-key mode.
     */
    private function keyOf(Msg $msg): ?KeyType
    {
        if (!$msg instanceof KeyMsg || $msg instanceof KeyReleaseMsg || $msg->ctrl || $msg->alt) {
            return null;
        }
        if ($msg->type === KeyType::Char) {
            return $this->options->vimKeys ? (self::VIM[strtolower($msg->rune)] ?? null) : null;
        }
        return match ($msg->type) {
            KeyType::Up, KeyType::Down, KeyType::Right, KeyType::Enter, KeyType::Left, KeyType::Escape => $msg->type,
            default => null,
        };
    }

    /**
     * The item lists from the root down to the active level, following the
     * cursor path.
     *
     * @return non-empty-list<list<MenuItem>>
     */
    private function levels(): array
    {
        $levels = [$this->items];
        $level = $this->items;
        $path = $this->cursor->path;
        for ($depth = 0, $last = count($path) - 1; $depth < $last; $depth++) {
            $level = $level[$path[$depth]]->children;
            $levels[] = $level;
        }
        return $levels;
    }

    /**
     * One drawn cell per row of a level: the cursor mark, the check column
     * of a toggle, the label and the branch arrow; a separator is a rule as
     * wide as the level's widest label, and a disabled row is drawn in the
     * disabled style (W-15). A positive $share (the width budget's per-column
     * share, 061) clips every composed cell to the share with `…` counted in
     * the budget; the clip rides before the disabled style so the style
     * bytes stay zero-width for the column math.
     *
     * @param list<MenuItem> $level
     * @return array<int, string>
     */
    private function cells(array $level, int $marked, int $share): array
    {
        $cells = [];
        $width = 0;
        foreach ($level as $i => $item) {
            if ($item->isSeparator()) {
                continue;
            }
            $text = ($item->isToggle() ? ($item->checked ? self::CHECKED : self::UNCHECKED) : '')
                . $item->label
                . ($item->hasChildren() ? self::BRANCH : '');
            $cells[$i] = $text;
            $width = max($width, Width::string($text));
        }
        $out = [];
        foreach ($level as $i => $item) {
            $cell = ($i === $marked ? self::MARK : self::NO_MARK)
                . ($cells[$i] ?? str_repeat(self::RULE, max(1, $width)));
            if ($share > 0) {
                $cell = Width::clipCells($cell, $share);
            }
            // W-15: styled after composition so the column math above stays
            // exact — style bytes are zero-width, the reset ends the row.
            if (!$item->enabled && !$item->isSeparator()) {
                $cell = $this->disabledStyle->render($cell);
            }
            $out[$i] = $cell;
        }
        return $out;
    }

    /** May Up and Down rest on $item under the current modes? */
    private function rests(MenuItem $item): bool
    {
        return self::restsUnder($item, $this->options);
    }

    private static function restsUnder(MenuItem $item, MenuOptions $options): bool
    {
        return !($item->isSeparator() && $options->skipSeparators)
            && !(!$item->enabled && $options->skipDisabled);
    }

    /**
     * $cursor kept when $options still let it rest where it is, otherwise
     * moved to the row $level lands on under $options, so modes switched on
     * after construction skip a leading separator or a disabled row exactly
     * as an opening level does.
     *
     * @param list<MenuItem> $level
     */
    private static function settle(MenuCursor $cursor, array $level, MenuOptions $options): MenuCursor
    {
        $item = $level[$cursor->index()] ?? null;
        if ($item === null) {
            return $cursor;
        }
        $landing = self::landOn($cursor->withIndex(0), $level, $options);
        if ($landing->index() === $cursor->index()
            || ($cursor->index() > $landing->index() && self::restsUnder($item, $options))) {
            return $cursor;
        }
        return $landing;
    }

    /** Does Right or Enter on $item open its cascade? */
    private function opens(MenuItem $item): bool
    {
        return $item->hasChildren() && $item->isSelectable();
    }

    /**
     * $cursor with its active index on the row a freshly opened $level lands
     * on: the first row, or under the skip modes the first row they allow.
     * A level with no such row lands on its first row.
     *
     * @param list<MenuItem> $level
     */
    private static function landOn(MenuCursor $cursor, array $level, MenuOptions $options): MenuCursor
    {
        foreach ($level as $i => $item) {
            if ($item->isSeparator() && ($options->skipSeparators || $options->skipLeadingSeparator)) {
                continue;
            }
            if (!$item->enabled && $options->skipDisabled) {
                continue;
            }
            return $i === $cursor->index() ? $cursor : $cursor->withIndex($i);
        }
        return $cursor;
    }

    private function move(int $delta): self
    {
        $level = $this->level();
        $count = count($level);
        if ($count === 0) {
            return $this;
        }
        $index = $this->cursor->index();
        $next = $index;
        for ($hop = 1; $hop <= $count; $hop++) {
            $candidate = (($index + $delta * $hop) % $count + $count) % $count;
            if ($this->rests($level[$candidate])) {
                $next = $candidate;
                break;
            }
        }
        if ($next === $index) {
            return $this->previewing ? $this->mutate(['previewing' => false]) : $this;
        }
        return $this->mutate(['cursor' => $this->cursor->withIndex($next), 'previewing' => false]);
    }

    private function right(): self
    {
        $item = $this->current();
        if ($item !== null && $this->opens($item)) {
            return $this->open();
        }
        return $this->options->barWalk ? $this->walk(1) : $this;
    }

    private function left(): self
    {
        if ($this->previewing) {
            return $this->mutate(['previewing' => false]);
        }
        if ($this->cursor->depth() > 1 || !$this->options->barWalk) {
            return $this->close();
        }
        return $this->walk(-1);
    }

    private function escape(): self
    {
        if ($this->previewing) {
            return $this->mutate(['previewing' => false]);
        }
        if ($this->cursor->depth() > 1 || !$this->options->closable) {
            return $this->close();
        }
        return $this->closeAll();
    }

    private function open(): self
    {
        $item = $this->current();
        if ($item === null || !$this->opens($item)) {
            return $this;
        }
        $cursor = self::landOn($this->cursor->descend(), $item->children, $this->options);
        return $this->mutate(['cursor' => $cursor, 'previewing' => false]);
    }

    private function close(): self
    {
        if ($this->cursor->depth() === 0) {
            return $this;
        }
        return $this->mutate(['cursor' => $this->cursor->ascend()]);
    }

    /**
     * The bar walk: the next ($delta 1) or previous ($delta -1) root item
     * the cursor may rest on, wrapping. Coming from a dropdown, that item's
     * cascade opens when it is a branch; on the bar the cursor just moves.
     * When no other root item rests, the walk wraps back to the current one
     * and, from a dropdown, re-lands its cascade on its landing row, as
     * candy-code's MenuCursor::openSibling() reopens a lone menu; a cursor
     * already on that row, or on the bar, returns the same instance.
     */
    private function walk(int $delta): self
    {
        $count = count($this->items);
        $root = $this->cursor->path[0];
        $next = $root;
        for ($hop = 1; $hop <= $count; $hop++) {
            $candidate = (($root + $delta * $hop) % $count + $count) % $count;
            if ($this->rests($this->items[$candidate])) {
                $next = $candidate;
                break;
            }
        }
        $cursor = MenuCursor::new()->withIndex($next);
        if ($this->cursor->depth() > 0 && $this->opens($this->items[$next])) {
            $cursor = self::landOn($cursor->descend(), $this->items[$next]->children, $this->options);
        }
        if ($cursor->path === $this->cursor->path) {
            return $this;
        }
        return $this->mutate(['cursor' => $cursor, 'previewing' => false]);
    }

    /**
     * @return array{0: Menu, 1: ?\Closure}
     */
    private function activate(): array
    {
        $item = $this->current();
        if ($item === null) {
            return [$this, null];
        }
        if ($item->hasChildren()) {
            return [$this->open(), null];
        }
        if (!$item->isSelectable()) {
            return [$this, null];
        }
        $path = $this->cursor->path;
        $checked = null;
        $next = $this;
        if ($this->options->toggleRows && $item->isToggle()) {
            $flipped = $item->withChecked(!$item->checked);
            $checked = $flipped->checked;
            $next = $this->mutate(['items' => self::replaceAt($this->items, $path, $flipped)]);
        } elseif ($this->options->closable) {
            $next = $this->closeAll();
        }
        $root = $this->options->rootTitle ? $this->items[$path[0]]->label : null;
        return [$next, Cmd::send(new MenuSelectedMsg($item->id, $item->label, $path, $root, $checked))];
    }

    /**
     * $level with the row at $path replaced by $item, every branch on the
     * way rebuilt through {@see MenuItem::withChildren()}.
     *
     * @param list<MenuItem> $level
     * @param non-empty-list<int> $path
     * @return list<MenuItem>
     */
    private static function replaceAt(array $level, array $path, MenuItem $item): array
    {
        $index = $path[0];
        $level[$index] = count($path) === 1
            ? $item
            : $level[$index]->withChildren(self::replaceAt($level[$index]->children, array_slice($path, 1), $item));
        return $level;
    }
}
