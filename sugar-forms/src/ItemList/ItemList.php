<?php

declare(strict_types=1);

namespace SugarCraft\Forms\ItemList;

use SugarCraft\Forms\Lang;
use SugarCraft\Core\Cmd;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Model;
use SugarCraft\Core\MouseButton;
use SugarCraft\Core\MouseAction;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\MouseMotionMsg;
use SugarCraft\Core\Msg\MouseMsg;
use SugarCraft\Core\Msg\MouseReleaseMsg;
use SugarCraft\Core\Msg\MouseWheelMsg;
use SugarCraft\Core\Util\Width;
use SugarCraft\Forms\HasThemeChrome;
use SugarCraft\Forms\Theme;
use SugarCraft\Forms\Util\RenderSafe;
use SugarCraft\Forms\Util\ViewportPan;

/**
 * Selectable, scrollable, filterable list of {@see Item}s.
 *
 * Modes:
 *
 * - **Normal** — `↑/k`, `↓/j`, `Home/g`, `End/G`, `PgUp/PgDn`. Press `/`
 * to enter filtering mode.
 * - **Filtering** — keystrokes append to the filter string (case-
 * insensitive substring match against {@see Item::filterValue()}).
 * `Backspace` deletes the last char; `Esc` clears the filter and
 * returns to normal mode; `Enter` exits filtering but keeps the
 * results.
 * - **Mouse** — while focused and not filtering, a left click
 * selects the row under the pointer and the wheel moves the selection one
 * row up/down; coordinates are list-relative (1-based), mirroring
 * charmbracelet/bubbles `list.go` `handleMouse`.
 * - **Load-more** — with {@see withHasMore()} on, navigation
 * that ARRIVES the cursor on the last item emits a {@see LoadMoreMsg}
 * through update()'s Cmd slot so the host can fetch the next page.
 * Resting on the last item stays quiet (edge-triggered, once per
 * arrival); upstream Bubbles `list.go` has no pagination cursor, so
 * this is a SugarCraft extension the host opts into.
 *
 * The visible window is sized by {@see $height}; entries scroll under
 * the cursor automatically. Selection (`{@see selectedItem()}`) returns
 * the highlighted item from the *filtered* view.

 * NOTE (2026-11-13): upstream names in this class were re-spelled to canonical grammar from earlier prose and are NOT verified against a pinned charmbracelet checkout; per-symbol verification is gated on a research-lane huh/bubbles reference. Treat them as indicative, not proven. */
final class ItemList implements Model
{
    use HasThemeChrome;

    private function __construct(
        /** @var list<Item> */
        public readonly array $items,
        public readonly int $cursor,
        public readonly int $offset,
        public readonly int $width,
        public readonly int $height,
        public readonly bool $focused,
        public readonly string $title,
        public readonly bool $filtering,
        public readonly string $filterText,
        public readonly bool $showDescription,
        public readonly bool $showStatusBar = true,
        public readonly bool $showHelp = true,
        public readonly bool $showFilter = true,
        public readonly bool $infiniteScrolling = false,
        public readonly string $statusMessage = '',
        public readonly float $statusMessageExpiresAt = 0.0,
        public readonly float $statusMessageLifetime = 1.0,
        public readonly string $cursorPrefix     = '> ',
        public readonly string $unselectedPrefix = '  ',
        public readonly bool $keepFilter = false,
        public readonly bool $hasMore = false,
        /**
         * Optional LINES budget: 0 (default) keeps
         * the historical item-count windowing; > 0 fills the page by
         * rendered lines instead — the truth of what the widget occupies.
         * {@see withVisibleLines()}.
         */
        public readonly int $visibleLines = 0,
        /**
         * sugar-forms-STEP-19 (sugar-forms-015): an external search/fetch is
         * in flight. While true, the empty-list branch renders the distinct
         * `list.searching` row instead of `list.no_matches` / `list.no_items`
         * — "No matches." mid-flight lies (an empty result and a pending
         * one paint the same frame). Select arms it through
         * {@see \SugarCraft\Forms\Field\Select::withPendingAsyncCancellation()}
         * and clears it when the matching generation settles; standalone
         * hosts drive it with {@see withSearching()}.
         */
        public readonly bool $searching = false,
    ) {}

    /**
     * @param list<Item> $items
     */
    public static function new(array $items = [], int $width = 60, int $height = 10): self
    {
        if ($width < 0 || $height < 0) {
            throw new \InvalidArgumentException(Lang::t('list.dim_nonneg'));
        }
        self::assertSingleLineTitles($items);
        return new self(
            items: array_values($items),
            cursor: 0,
            offset: 0,
            width: $width,
            height: $height,
            focused: false,
            title: '',
            filtering: false,
            filterText: '',
            showDescription: true,
            keepFilter: false,
            hasMore: false,
        );
    }

    /** Bubble-Tea Init — returns the bootstrap Cmd (cursor blink, first tick, etc.) or null. */
    public function init(): ?\Closure
    {
        return null;
    }

    /**
     * @return array{0:Model, 1:?\Closure}
     */
    public function update(Msg $msg): array
    {
        if ($msg instanceof MouseMsg) {
            // 5.14: mouse arrives BEFORE the keyboard guard so
            // the KeyMsg arms below stay byte-identical; unfocused stays deaf.
            return $this->loadMoreEdge($this->focused && !$this->filtering ? $this->handleMouse($msg) : $this);
        }

        if (!$msg instanceof KeyMsg || !$this->focused) {
            return [$this, null];
        }

        if ($this->filtering) {
            // Filter keystrokes RESET the cursor to the top of the results
            // (updateFilter parks it at 0) — an arrival on the last item is a
            // Navigation event, never a typing one. 5.15.
            return [$this->updateFilter($msg), null];
        }

        return $this->loadMoreEdge(match (true) {
            $msg->type === KeyType::Up
                || ($msg->type === KeyType::Char && $msg->rune === 'k')
                => $this->moveCursor($this->cursor - 1),
            $msg->type === KeyType::Down
                || ($msg->type === KeyType::Char && $msg->rune === 'j')
                => $this->moveCursor($this->cursor + 1),
            $msg->type === KeyType::Home
                || ($msg->type === KeyType::Char && $msg->rune === 'g')
                => $this->moveCursor(0),
            $msg->type === KeyType::End
                || ($msg->type === KeyType::Char && $msg->rune === 'G')
                => $this->moveCursor(PHP_INT_MAX),
            $msg->type === KeyType::PageUp
                => $this->moveCursor($this->cursor - max(1, $this->height)),
            $msg->type === KeyType::PageDown
                => $this->moveCursor($this->cursor + max(1, $this->height)),
            $msg->type === KeyType::Char && $msg->rune === '/'
                => $this->mutate(filtering: true, filterText: ''),
            default => $this,
        });
    }

    /**
     * 5.15 load-more trigger, the single epilogue every navigation
     * result passes through — keyboard steps, `g`/`G` jumps, paging, the
     * Infinite-scroll wrap and the 5.14 mouse arm all funnel here, so
     * the arrival edge can never collide with (or be duplicated across)
     * individual arms.
     *
     * Fires when the cursor MOVED and now sits on the last visible item
     * while the host flagged {@see hasMore()}: edge-triggered, once per
     * arrival — resting on the last item stays quiet, and leaving and
     * returning fires again. With hasMore=false (the default) the first
     * guard returns immediately and update() behaves exactly as it did
     * before 5.15.
     *
     * @param self $next the post-navigation list (this when nothing moved)
     *
     * @return array{0:Model, 1:?\Closure}
     */
    private function loadMoreEdge(self $next): array
    {
        if (!$next->hasMore) {
            return [$next, null];
        }
        $last = count($next->visibleItems()) - 1;
        if ($last < 0 || $next->cursor !== $last || $next->cursor === $this->cursor) {
            return [$next, null];
        }
        return [$next, Cmd::send(new LoadMoreMsg())];
    }

    /** Render the component as a multi-line ANSI string. */
    public function view(?Theme $theme = null): string
    {
        return implode("\n", $this->clip($this->renderLines($theme)));
    }

    /**
     * View() used to emit every line unclipped — a 200-cell title,
     * an indented description, the status bar or the filter echo overflowed
     * the declared width and the host terminal soft-wrapped them, desyncing
     * the height/mouse layout. Every emitted line is now truncated to
     * `$this->width` measured in VISIBLE CELLS (the cursor's reverse-video
     * segment and the prefixes ride Width::truncateAnsi's ANSI-aware pass;
     * trailing SGR resets are harvested, not counted). width == 0 declares
     * no budget: the byte-identical legacy path.
     *
     * @param list<string> $lines
     * @return list<string>
     */
    private function clip(array $lines): array
    {
        if ($this->width <= 0) {
            return $lines;
        }
        $width = $this->width;
        return array_map(
            static fn(string $line): string => Width::truncateAnsi($line, $width),
            $lines
        );
    }

    /**
     * (029): with a theme the cursor row rides the
     * theme cursor slot, plain rows the option slot, and a BLURRED list
     * dims its highlight to the option style — focus becomes visible
     * (the widget already carried $focused; nothing read it). Null theme
     * is the standalone contract: the legacy hard-coded reverse bytes.
     *
     * @return list<string>
     */
    private function renderLines(?Theme $theme = null): array
    {
        $visible = $this->visibleItems();
        $count   = count($visible);
        $lines   = [];

        if ($this->title !== '') {
            // Clean at the DISPLAY site only — the stored $this->title
            // value is left raw; sanitising strips terminal-injection
            // bytes from an attacker-influenced header.
            $lines[] = RenderSafe::clean($this->title);
        }
        if ($this->showFilter && ($this->filtering || $this->filterText !== '')) {
            $lines[] = '/' . RenderSafe::clean($this->filterText);
        }
        if ($count === 0) {
            // The empty-list rows were the last raw
            // Chrome literals in this widget (the catalogue already
            // carried its throws); en bytes unchanged.
            // sugar-forms-STEP-19 (sugar-forms-015): a pending fetch is a
            // third, distinct empty state — it must not borrow either
            // settled row.
            $lines[] = $this->searching
                ? Lang::t('list.searching')
                : ($this->filterText !== '' ? Lang::t('list.no_matches') : Lang::t('list.no_items'));
            if ($this->showStatusBar && ($status = $this->status()) !== '') {
                $lines[] = $status;
            }
            return $lines;
        }

        $top    = max(0, $this->offset);
        $window = array_slice($visible, $top, $this->windowCount($visible, $top));
        foreach ($window as $i => $item) {
            $idx = $top + $i;
            $sel = $idx === $this->cursor;
            // Clean at the DISPLAY site only — the item's own title()/
            // description() value stays raw (Select reads it back as the
            // field VALUE via selectedItem()). Sanitising strips
            // terminal-injection bytes from attacker-influenced labels
            // without corrupting the returned value, matching how
            // MultiSelect cleans at render rather than at value.
            $itemTitle = RenderSafe::clean($item->title());
            // For selected, render the cursor prefix; for others, the unselected prefix.
            if ($sel) {
                $title = $this->cursorPrefix
                    . ($this->focused || $theme === null
                        ? self::themedHighlight($itemTitle, $theme)
                        : self::themedOption($itemTitle, $theme));
            } else {
                $title = $this->unselectedPrefix . self::themedOption($itemTitle, $theme);
            }
            $lines[] = $title;
            if ($this->showDescription && $item->description() !== '') {
                // One array entry per PHYSICAL line: a
                // description with embedded newlines paints as several
                // indented rows, and the walk/budget count each of them.
                foreach (explode("\n", $item->description()) as $descLine) {
                    $lines[] = '    ' . RenderSafe::clean($descLine);
                }
            }
        }
        if ($this->showStatusBar && ($status = $this->status()) !== '') {
            $lines[] = $status;
        }
        return $lines;
    }

    public function selectedItem(): ?Item
    {
        $visible = $this->visibleItems();
        return $visible[$this->cursor] ?? null;
    }

    /** @return list<Item> */
    public function visibleItems(): array
    {
        if ($this->filterText === '') {
            return $this->items;
        }
        $needle = mb_strtolower($this->filterText, 'UTF-8');
        return array_values(array_filter(
            $this->items,
            static fn(Item $i) => str_contains(mb_strtolower($i->filterValue(), 'UTF-8'), $needle),
        ));
    }

    public function index(): int
    {
        return $this->cursor;
    }

    /**
     * @return array{0:self, 1:?\Closure}
     */
    public function focus(): array
    {
        return [$this->mutate(focused: true), null];
    }

    /** Release focus; companion to { focus()}. */
    public function blur(): self
    {
        return $this->mutate(focused: false);
    }

    /**
     * Fail-fast boundary: the row walk, the line budget
     * and the click mapping all count one rendered line per title, so a
     * title carrying a newline would multiply physical rows beneath a
     * single counted line and every later click lands on the wrong item.
     * Descriptions are the documented multi-line surface instead (their
     * newlines are accounted per line at render and hit-test); titles may
     * not. SetItem and the constructor both funnel through here.
     *
     * @param list<Item> $items
     */
    private static function assertSingleLineTitles(array $items): void
    {
        foreach ($items as $item) {
            if (str_contains($item->title(), "\n")) {
                throw new \InvalidArgumentException(Lang::t('list.title_multiline'));
            }
        }
    }

    /** @param list<Item> $items */
    public function withItems(array $items): self
    {
        self::assertSingleLineTitles($items);
        $clone = $this->mutate(items: array_values($items));
        return $clone->reclamp();
    }

    /**
     * @deprecated Use the with-spelling {@see self::withItems()} — the
     * set-name promised in-place mutation this immutable model
     * never performed (accessor-law completion, 2026-11-13;
     * ). REMOVED-IN: 2.0.0
     *
     * @param list<Item> $items
     */
    public function setItems(array $items): self { return $this->withItems($items); }

    /**
     * Replace a single item in place. Negative indices count from the
     * end (Pythonic). Out-of-range indices are silently ignored, matching
     * upstream charmbracelet/bubbles `SetItem`.
     */
    public function withItem(int $index, Item $item): self
    {
        self::assertSingleLineTitles([$item]);
        $count = count($this->items);
        if ($count === 0) {
            return $this;
        }
        if ($index < 0) {
            $index += $count;
        }
        if ($index < 0 || $index >= $count) {
            return $this;
        }
        $items = $this->items;
        $items[$index] = $item;
        return $this->mutate(items: array_values($items));
    }

    /**
     * @deprecated Use the with-spelling {@see self::withItem()}
     * (accessor completion 2026-11-13).
     * REMOVED-IN: 2.0.0
     */
    public function setItem(int $index, Item $item): self { return $this->withItem($index, $item); }

    /**
     * Insert one or more items at the given position. Negative indices
     * count from the end; an index >= count appends. Cursor / offset are
     * re-clamped against the new length.
     */
    public function insertItem(int $index, Item ...$items): self
    {
        if ($items === []) {
            return $this;
        }
        $count = count($this->items);
        if ($index < 0) {
            $index = max(0, $count + $index);
        }
        $index = min($count, max(0, $index));
        $merged = array_merge(
            array_slice($this->items, 0, $index),
            array_values($items),
            array_slice($this->items, $index),
        );
        return $this->mutate(items: array_values($merged))->reclamp();
    }

    /**
     * Remove the item at the given index. Negative indices count from
     * the end. Out-of-range indices are silently ignored. Cursor stays
     * on the same logical position where possible (clamps when removing
     * the last visible item).
     */
    public function removeItem(int $index): self
    {
        $count = count($this->items);
        if ($count === 0) {
            return $this;
        }
        if ($index < 0) {
            $index += $count;
        }
        if ($index < 0 || $index >= $count) {
            return $this;
        }
        $items = $this->items;
        array_splice($items, $index, 1);
        return $this->mutate(items: array_values($items))->reclamp();
    }

    /** @return list<Item> */
    public function items(): array
    {
        return $this->items;
    }

    /** Move cursor up `$n` rows. Mirrors charmbracelet/bubbles.`CursorUp`. */
    public function cursorUp(int $n = 1): self
    {
        return $this->moveCursor($this->cursor - max(1, $n));
    }

    /** Move cursor down `$n` rows. Mirrors charmbracelet/bubbles.`CursorDown`. */
    public function cursorDown(int $n = 1): self
    {
        return $this->moveCursor($this->cursor + max(1, $n));
    }

    /** Jump to row 0. Mirrors charmbracelet/bubbles list `GoToStart`. */
    public function goToStart(): self { return $this->moveCursor(0); }

    /** Jump to last row. Mirrors charmbracelet/bubbles list `GoToEnd`. */
    public function goToEnd(): self   { return $this->moveCursor(PHP_INT_MAX); }

    /** Page back by `$height` rows. Mirrors charmbracelet/bubbles list `PrevPage`. */
    public function prevPage(): self
    {
        return $this->moveCursor($this->cursor - max(1, $this->height));
    }

    /** Page forward by `$height` rows. Mirrors charmbracelet/bubbles list `NextPage`. */
    public function nextPage(): self
    {
        return $this->moveCursor($this->cursor + max(1, $this->height));
    }

    /**
     * Move the cursor directly to `$index` (0-based, clamped).
     * Mirrors charmbracelet/bubbles.`Select(int)`.
     */
    public function select(int $index): self
    {
        return $this->moveCursor($index);
    }

    /** Reset the selection to row 0. Mirrors charmbracelet/bubbles list `ResetSelected`. */
    public function resetSelected(): self
    {
        return $this->moveCursor(0);
    }

    /**
     * Drop the active filter text and exit filter mode. Mirrors
     * charmbracelet/bubbles `ResetFilter`. Equivalent to {@see clearFilter()}.
     */
    public function resetFilter(): self
    {
        return $this->clearFilter();
    }

    /** True when a filter is currently typed. Mirrors charmbracelet/bubbles list `IsFiltered`. */
    public function isFiltered(): bool
    {
        return $this->filterText !== '';
    }

    /** Currently typed filter text. Mirrors charmbracelet/bubbles list `FilterValue`. */
    public function filterValue(): string
    {
        return $this->filterText;
    }

    /**
     * True when the user is actively typing into the filter buffer
     * (vs viewing filtered results). Mirrors charmbracelet/bubbles list `SettingFilter`.
     */
    public function settingFilter(): bool
    {
        return $this->filtering;
    }

    /**
     * Resize the viewport. `height` is a count of ITEMS per page — with
     * showDescription on, a described item paints two lines, so a height-8
     * list can emit up to 16 lines (the honest line budget is
     * {@see withVisibleLines()}). Negative dimensions throw;
     * zero means unbounded.
     */
    public function setSize(int $width, int $height): self
    {
        if ($width < 0 || $height < 0) {
            throw new \InvalidArgumentException(Lang::t('list.dim_nonneg'));
        }
        return $this->mutate(width: $width, height: $height)->reclamp();
    }

    /**
     * Opt into a strict LINES budget for the page
     * : `height` counts ITEMS, so with showDescription on
     * a height-8 list paints up to 16 lines. `withVisibleLines(8)` renders
     * exactly 4 described items (or 8 plain ones) — the number the layout
     * budget actually occupies. 0 (default) keeps the historical
     * item-count windowing byte-for-byte; a budget of 1 pins one item per
     * page whatever it costs.
     */
    public function withVisibleLines(int $lines): self
    {
        if ($lines < 0) {
            throw new \InvalidArgumentException(Lang::t('list.dim_nonneg'));
        }
        return $this->mutate(visibleLines: $lines)->reclamp();
    }

    /**
     * How many lines {@see view()} currently paints for this list — the
     * honest budget figure callers laying out panes need (header, filter
     * row, windowed item lines, status row).
     */
    public function renderedLineCount(): int
    {
        return count($this->renderLines());
    }

    /** Screen lines one item's body costs: title plus an indented description row. */
    private function linesForItem(Item $item): int
    {
        if (!$this->showDescription) {
            return 1;
        }
        $description = $item->description();
        if ($description === '') {
            return 1;
        }
        return 2 + substr_count($description, "\n");
    }

    /**
     * How many ITEMS the window starting at $top paints: the line budget
     * fills exactly (never over), or the item count when no budget is set.
     * A budget smaller than one item's cost still paints that item
     * (minimum 1) rather than an empty page.
     *
     * @param list<Item> $visible
     */
    private function windowCount(array $visible, int $top): int
    {
        if ($this->visibleLines <= 0) {
            return $this->height;
        }
        $used = 0;
        $n    = 0;
        foreach (array_slice($visible, $top) as $item) {
            $cost = $this->linesForItem($item);
            if ($used + $cost > $this->visibleLines) {
                break;
            }
            $used += $cost;
            $n++;
        }
        return max(1, $n);
    }

    /**
     * Line-aware window-pan: keep the cursor's WHOLE body (title +
     * description rows) inside the line budget by sliding the top item
     * forward/backward; the item-count twin is {@see ViewportPan::offsetFor}.
     *
     * @param list<Item> $visible
     */
    private function panForLines(array $visible, int $cursor, int $offset): int
    {
        $cost = fn(int $i): int => $this->linesForItem($visible[$i]);
        if ($cursor < $offset) {
            // The cursor left the window through the top: it becomes the
            // first body painted (strictly the best fit whatever it costs).
            return $cursor;
        }
        while ($offset < $cursor) {
            $used = 0;
            for ($j = $offset; $j <= $cursor; $j++) {
                $used += $cost($j);
            }
            if ($used <= $this->visibleLines) {
                break;
            }
            $offset++;
        }
        return max(0, $offset);
    }

    public function withTitle(string $t): self           { return $this->mutate(title: $t); }
    public function withShowDescription(bool $on): self  { return $this->mutate(showDescription: $on); }
    public function withShowStatusBar(bool $on): self    { return $this->mutate(showStatusBar: $on); }
    /**
     * Reserved surface (M18): the stored flag is never read — no
     * ItemList render path draws a help row. Kept for shape stability;
     * implement-then-keep or remove in 2.0.0 is an owner decision
     * (recorded in the docs-fix 1104 lane report).
     */
    public function withShowHelp(bool $on): self         { return $this->mutate(showHelp: $on); }
    public function withShowFilter(bool $on): self       { return $this->mutate(showFilter: $on); }
    public function withInfiniteScrolling(bool $on): self { return $this->mutate(infiniteScrolling: $on); }
    public function withKeepFilter(bool $on): self       { return $this->mutate(keepFilter: $on); }

    /**
     * Opt into the 5.15 load-more trigger: true declares the host has
     * more pages beyond what is loaded. Each navigation that ARRIVES the
     * cursor on the last visible item then yields a {@see LoadMoreMsg}
     * through update()'s Cmd slot (see {@see loadMoreEdge()}). Default
     * false — every pre-5.15 host behaves byte-identically.
     */
    public function withHasMore(bool $on = true): self
    {
        return $this->mutate(hasMore: $on);
    }

    /**
     * sugar-forms-STEP-19 (sugar-forms-015): arm/disarm the searching row.
     * Display state only — the widget never fetches; the host (or Select's
     * async door) owns the flight's lifetime.
     */
    public function withSearching(bool $on): self
    {
        return $this->mutate(searching: $on);
    }

    /** Whether the host declared more pages beyond the loaded ones. */
    public function hasMore(): bool
    {
        return $this->hasMore;
    }

    /**
     * Glyph rendered before the highlighted (cursor) item. Default '> '
     * (two cells: arrow + space). The string is taken verbatim — pass
     * the trailing space yourself if you want one. No 2-cell assumption
     * is baked into the layout math: the prefix's cost
     * rides the width clip as a measured cell run, and rows are hit by
     * line only, so a wide or styled prefix shifts what the clip trims,
     * never where a click lands.
     */
    public function withCursorPrefix(string $glyph): self
    {
        return $this->mutate(cursorPrefix: $glyph);
    }

    /**
     * Glyph rendered before non-cursor items. Default ' ' (two
     * spaces, matching the cursor prefix's width).
     */
    public function withUnselectedPrefix(string $glyph): self
    {
        return $this->mutate(unselectedPrefix: $glyph);
    }

    /**
     * Default lifetime (in seconds) of a status message set via
     * {@see newStatusMessage()}. Default 1.0s.
     */
    public function withStatusMessageLifetime(float $seconds): self
    {
        return $this->mutate(statusMessageLifetime: max(0.0, $seconds));
    }

    /**
     * Set a transient status message rendered in the status bar.
     * Expires `statusMessageLifetime` seconds later (the model expires
     * it on its next view() / status accessor; callers driving via
     * Cmds should pair this with `Cmd::tick()` for a hard refresh).
     */
    public function newStatusMessage(string $msg): self
    {
        return $this->mutate(
            statusMessage: $msg,
            statusMessageExpiresAt: microtime(true) + max(0.0, $this->statusMessageLifetime),
        );
    }

    /**
     * Status string rendered in the status bar — composes the cursor
     * position, total count, filter state, and any active transient
     * status message (only while it hasn't expired).
     */
    public function status(): string
    {
        $parts = [];
        $count = count($this->visibleItems());
        if ($count > 0) {
            $parts[] = ($this->cursor + 1) . '/' . $count;
        }
        if ($this->filterText !== '') {
            $parts[] = '"' . RenderSafe::clean($this->filterText) . '"';
        }
        if ($this->statusMessage !== '' && microtime(true) < $this->statusMessageExpiresAt) {
            $parts[] = RenderSafe::clean($this->statusMessage);
        }
        return implode(' • ', $parts);
    }

    public function clearFilter(): self
    {
        return $this->mutate(filtering: false, filterText: '', cursor: 0, offset: 0);
    }

    public function isFiltering(): bool
    {
        return $this->filtering;
    }

    // ---- internals ---------------------------------------------------

    private function updateFilter(KeyMsg $msg): self
    {
        return match (true) {
            $msg->type === KeyType::Escape
                => $this->clearFilter(),
            $msg->type === KeyType::Enter
                => $this->keepFilter
                    ? $this->mutate(filtering: false)
                    : $this->clearFilter(),
            $msg->type === KeyType::Up
                => $this->moveCursor($this->cursor - 1),
            $msg->type === KeyType::Down
                => $this->moveCursor($this->cursor + 1),
            $msg->type === KeyType::PageUp
                => $this->moveCursor($this->cursor - max(1, $this->height)),
            $msg->type === KeyType::PageDown
                => $this->moveCursor($this->cursor + max(1, $this->height)),
            $msg->type === KeyType::Backspace
                => $this->mutate(
                    filterText: mb_substr($this->filterText, 0, -1, 'UTF-8'),
                    cursor: 0, offset: 0,
                ),
            $msg->type === KeyType::Char && !$msg->ctrl
                => $this->mutate(
                    filterText: $this->filterText . $msg->rune,
                    cursor: 0, offset: 0,
                ),
            $msg->type === KeyType::Space
                => $this->mutate(
                    filterText: $this->filterText . ' ',
                    cursor: 0, offset: 0,
                ),
            default => $this,
        };
    }

    /**
     * Mouse routing mirroring charmbracelet/bubbles `list.go` handleMouse:
     * a left press selects the row under the pointer; the wheel scrolls the
     * selection one row (the viewport follows through the same
     * {@see ViewportPan} math the keyboard uses, so offset and cursor can
     * never desync — in a single-cursor list the selection IS the scroll
     * position). Releases and motions are dropped: drag-select is
     * deliberately unimplemented (upstream Bubbles list has no drag range
     * either, and a press-pair tracker would need gesture state the
     * immutable Model contract makes awkward to carry). Coordinates are
     * list-relative with a 1-based origin — the caller subtracts the pane's
     * own row/col offset before dispatching, exactly as upstream assumes
     * the widget owns its rendered rectangle.
     */
    private function handleMouse(MouseMsg $msg): self
    {
        if ($msg instanceof MouseWheelMsg) {
            return match ($msg->button) {
                MouseButton::WheelUp   => $this->moveCursor($this->cursor - 1),
                MouseButton::WheelDown => $this->moveCursor($this->cursor + 1),
                default                => $this,
            };
        }
        if ($msg instanceof MouseReleaseMsg || $msg instanceof MouseMotionMsg) {
            return $this;
        }
        if ($msg->action !== MouseAction::Press || $msg->button !== MouseButton::Left) {
            return $this;
        }
        $index = $this->itemIndexAtLine($msg->y);
        return $index === null ? $this : $this->moveCursor($index);
    }

    /**
     * Map a 1-based screen line to the absolute (post-filter, offset-included)
     * index of the item rendered there, or null when the line is outside the
     * item body. Walks the SAME layout `view()` renders — title row, filter
     * row, then per item one title line plus a description line when shown —
     * so a click on an item's description line selects that item.
     */
    private function itemIndexAtLine(int $screenLine): ?int
    {
        $visible = $this->visibleItems();
        if ($visible === []) {
            return null;
        }
        $line = 1;
        if ($this->title !== '') {
            $line++;
        }
        if ($this->showFilter && ($this->filtering || $this->filterText !== '')) {
            $line++;
        }
        $top    = max(0, $this->offset);
        $window = array_slice($visible, $top, $this->windowCount($visible, $top));
        foreach ($window as $i => $item) {
            if ($screenLine === $line) {
                return $top + $i;
            }
            $line++;
            if ($this->showDescription && $item->description() !== '') {
                // Walk every physical description line, not just the
                // single-line default: a click on the
                // third painted row of a three-row body selects the body.
                $descLines = substr_count($item->description(), "\n") + 1;
                for ($d = 0; $d < $descLines; $d++) {
                    if ($screenLine === $line) {
                        return $top + $i;
                    }
                    $line++;
                }
            }
        }
        return null;
    }

    private function moveCursor(int $idx): self
    {
        $count = count($this->visibleItems());
        if ($count === 0) {
            return $this->mutate(cursor: 0, offset: 0);
        }
        if ($this->infiniteScrolling) {
            // Wrap cursor instead of clamping.
            $cursor = (($idx % $count) + $count) % $count;
        } else {
            $cursor = max(0, min($count - 1, $idx));
        }
        $offset = $this->visibleLines > 0
            ? $this->panForLines($this->visibleItems(), $cursor, $this->offset)
            : ViewportPan::offsetFor($cursor, $this->offset, $this->height);
        return $this->mutate(cursor: $cursor, offset: $offset);
    }

    private function reclamp(): self
    {
        return $this->moveCursor($this->cursor);
    }

    /** @param list<Item>|null $items */
    private function mutate(
        ?array $items = null,
        ?int $cursor = null,
        ?int $offset = null,
        ?int $width = null,
        ?int $height = null,
        ?bool $focused = null,
        ?string $title = null,
        ?bool $filtering = null,
        ?string $filterText = null,
        ?bool $showDescription = null,
        ?bool $showStatusBar = null,
        ?bool $showHelp = null,
        ?bool $showFilter = null,
        ?bool $infiniteScrolling = null,
        ?string $statusMessage = null,
        ?float $statusMessageExpiresAt = null,
        ?float $statusMessageLifetime = null,
        ?string $cursorPrefix = null,
        ?string $unselectedPrefix = null,
        ?bool $keepFilter = null,
        ?bool $hasMore = null,
        ?int $visibleLines = null,
        ?bool $searching = null,
    ): self {
        return new self(
            items:                  $items                  ?? $this->items,
            cursor:                 $cursor                 ?? $this->cursor,
            offset:                 $offset                 ?? $this->offset,
            width:                  $width                  ?? $this->width,
            height:                 $height                 ?? $this->height,
            focused:                $focused                ?? $this->focused,
            title:                  $title                  ?? $this->title,
            filtering:              $filtering              ?? $this->filtering,
            filterText:             $filterText             ?? $this->filterText,
            showDescription:        $showDescription        ?? $this->showDescription,
            showStatusBar:          $showStatusBar          ?? $this->showStatusBar,
            showHelp:               $showHelp               ?? $this->showHelp,
            showFilter:             $showFilter             ?? $this->showFilter,
            infiniteScrolling:      $infiniteScrolling      ?? $this->infiniteScrolling,
            statusMessage:          $statusMessage          ?? $this->statusMessage,
            statusMessageExpiresAt: $statusMessageExpiresAt ?? $this->statusMessageExpiresAt,
            statusMessageLifetime:  $statusMessageLifetime  ?? $this->statusMessageLifetime,
            cursorPrefix:           $cursorPrefix           ?? $this->cursorPrefix,
            unselectedPrefix:       $unselectedPrefix       ?? $this->unselectedPrefix,
            keepFilter:             $keepFilter             ?? $this->keepFilter,
            hasMore:                $hasMore                ?? $this->hasMore,
            visibleLines:           $visibleLines           ?? $this->visibleLines,
            searching:              $searching              ?? $this->searching,
        );
    }

    public function subscriptions(): ?\SugarCraft\Core\Subscriptions
    {
        return null;
    }
}
