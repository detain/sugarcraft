<?php

declare(strict_types=1);

namespace SugarCraft\Readline\Selection;

use SugarCraft\Readline\Ansi;
use SugarCraft\Readline\Key;
use SugarCraft\Readline\HasNotice;
use SugarCraft\Readline\Lang;
use SugarCraft\Readline\RowFit;
use SugarCraft\Readline\Styles;
use SugarCraft\Style\Style;

/**
 * Shared selection machinery for the list prompts.
 *
 * Both {@see \SugarCraft\Readline\SelectionPrompt} and
 * {@see \SugarCraft\Readline\MultiSelectPrompt} present the same engine:
 * an original choice list, a case-insensitive substring filter applied as a
 * stable view over it (cursor and pagination live in FILTERED index space),
 * GNU-readline movement aliases, page/clamp maths, and the width/height
 * bounds the run-loop auto-adopts. Only the mark layer (none vs ◉ toggling),
 * the submit veto, and the painted rows differ — so the engine is written
 * once, here, and each prompt supplies its deltas.
 *
 * Identity of the two key maps is structural, not copy-pasted: the aliases
 * (ctrl_p/ctrl_n/ctrl_a/ctrl_e/ctrl_u, page up/down) resolve here, so a fix
 * lands once. Space/Enter route through {@see self::onSpace()} because the
 * bindings genuinely differ per prompt.
 *
 * Immutability: every `with*()` / handler clones; trait state is private to
 * the using class (PHP compiles trait members into it), which is what lets
 * the prompt classes read `$this->filtered` in `view()` untouched.
 *
 * The engine stays in this library on purpose: the fleet has twin selection
 * code elsewhere, but promoting a shared home to sugar-core is an
 * owner-consent call, not a coverage hole (this row's gate default).
 */
trait SelectionEngine
{
    use HasNotice;

    /**
     * Zone-id vocabulary for the choice rows (the quickpick contract, house
     * pattern P2-10): a host that paints this frame inside a mouse-aware
     * surface opens each row with a zone mark carrying
     * `self::ROW_ZONE_PREFIX . <filtered ordinal>`, and a click whose zone
     * id resolves through {@see self::itemAtRowZoneId()} names a live row.
     *
     * The engine NEVER emits the sentinel bytes inline — sugar-core Width
     * counts a lone sentinel as eight cells, so hosts wrap zones at
     * composition time (the overlay/Veil law). This library publishes the
     * id vocabulary only. Ids are valid-by-construction (letter-and-colon
     * prefix, decimal ordinal), which keeps this lib free of a sugar-mouse
     * dependency.
     */
    public const ROW_ZONE_PREFIX = 'readline:row:';

    /** @var list<string> */
    private array $choices;

    /** @var list<int>  Indices of {@see $choices} that survive {@see $filter}. */
    private array $filtered;

    private string $filter = '';
    private int $cursor    = 0;
    private int $page      = 0;
    private int $pageSize  = 10;
    private bool $submitted = false;
    private bool $aborted   = false;

    /** @var int|null Display bound in cells; null = unset (width-adoption eligible), 0 = explicit unbounded. */
    private ?int $displayWidth = null;

    /** @var int|null Terminal row budget; null = unset (height-adoption eligible), 0 = explicit unbounded. */
    private ?int $viewportRows = null;

    private string $cursorStyle = Styles::CURSOR;  // reverse
    private string $labelStyle  = Styles::LABEL;   // bold cyan

    /**
     * Terminal rows the list chrome eats (label + bars + page footer), so a
     * viewport of $rows leaves `max(1, $rows - chromeRows())` choice rows.
     * MultiSelect reserves one more for its selected-count hint.
     */
    abstract protected function chromeRows(): int;

    /**
     * What the Space binding does on this surface: submit (single-choice,
     * mirroring Enter) or toggle the marked state (multi).
     */
    abstract protected function onSpace(): static;

    /**
     * Frame row (0-based within this prompt's own painted view) where the
     * first choice row appears — the row click geometry. SelectionPrompt
     * paints label + filter bar first; MultiSelectPrompt reserves one more
     * row for its selected-count hint.
     */
    abstract protected function firstChoiceFrameRow(): int;

    /**
     * What a left-click on a choice row does on this surface: the mouse
     * form of the Space binding (submit vs toggle). The cursor has already
     * been aimed at the clicked row when this runs.
     */
    abstract protected function onRowClick(): static;

    /** Constructor wiring: seed the choice list with an all-passing filter view. */
    protected function initChoices(array $choices): void
    {
        $this->choices  = array_values($choices);
        $this->filtered = array_keys($this->choices);
    }

    // -------------------------------------------------------------------------
    // Configuration
    // -------------------------------------------------------------------------

    /**
     * The house value-object idiom (finding 027): every fluent with*
     * returns a clone carrying the given property changes. This engine is
     * a trait, so one mutate serves both list prompts. sugar-core's
     * generic Concerns\Mutable constructor-spreads promoted properties;
     * this state lives in private fields, not constructor parameters, so
     * the mutate is hand-rolled with an identical shape.
     *
     * @param array<string, mixed> $changes
     */
    private function mutate(array $changes): static
    {
        $clone = clone $this;
        foreach ($changes as $property => $value) {
            $clone->$property = $value;
        }
        return $clone;
    }

    // -------------------------------------------------------------------------
    // Style seam (finding 036): palette defaults come from Styles;
    // setters accept a composed sugar-style Style or a raw SGR code string.
    // -------------------------------------------------------------------------

    public function withCursorStyle(Style|string $style): static
    {
        return $this->mutate(['cursorStyle' => Styles::code($style)]);
    }

    public function withLabelStyle(Style|string $style): static
    {
        return $this->mutate(['labelStyle' => Styles::code($style)]);
    }

    public function withPageSize(int $size): static
    {
        $clone = $this->mutate(['pageSize' => max(1, $size)]);
        $clone->reclampPage();
        return $clone;
    }

    public function withFilter(string $needle): static
    {
        $filtered = $needle === ''
            ? array_keys($this->choices)
            : array_values(array_filter(
                array_keys($this->choices),
                fn(int $i): bool => stripos($this->choices[$i], $needle) !== false,
            ));
        return $this->mutate([
            'filter'   => $needle,
            'filtered' => $filtered,
            'cursor'   => 0,
            'page'     => 0,
        ]);
    }

    /**
     * Replace the choice list at runtime.
     *
     * The current filter is re-applied against the new list; marks and
     * prompt-specific veto state are handled by the surface. By default the
     * cursor position is preserved (clamped and paged into the new filtered
     * view); pass `$preserveCursor = false` for the withFilter-style reset
     * to the top of page one.
     *
     * @param iterable<string> $choices
     */
    public function withChoices(iterable $choices, bool $preserveCursor = true): static
    {
        return $this->onChoicesReplaced($this->applyChoices($choices, $preserveCursor));
    }

    /** @param iterable<string> $choices */
    private function applyChoices(iterable $choices, bool $preserveCursor): static
    {
        $list = array_values(is_array($choices) ? $choices : iterator_to_array($choices));

        $filtered = $this->filter === ''
            ? array_keys($list)
            : array_values(array_filter(
                array_keys($list),
                fn(int $i): bool => stripos($list[$i], $this->filter) !== false,
            ));

        $clone = $this->mutate(['choices' => $list, 'filtered' => $filtered]);
        if (!$preserveCursor) {
            $clone->cursor = 0;
            $clone->page   = 0;
            return $clone;
        }

        $clone->reclampPage();
        return $clone;
    }

    /**
     * Surface hook for withChoices(): marks are keyed by ORIGINAL choice
     * index, so a list replacement can only invalidate them — MultiSelect
     * drops the set; SelectionPrompt has none.
     */
    protected function onChoicesReplaced(self $state): static
    {
        return $state;
    }

    /**
     * Bound the rendered rows to $cells display columns (CJK/emoji aware).
     * Mirrors {@see \SugarCraft\Readline\TextPrompt::withDisplayWidth()}:
     * pass 0 to opt out (rows paint unbounded), pass null to leave the
     * bound unset — the only state {@see \SugarCraft\Readline\Readline::run()}
     * will auto-adopt a width into.
     */
    public function withDisplayWidth(?int $cells): static
    {
        return $this->mutate(['displayWidth' => $cells === null ? null : max(0, $cells)]);
    }

    /** Current display viewport width in cells; null = unset (adoption-eligible), 0 = explicit unbounded. */
    public function displayWidth(): ?int
    {
        return $this->displayWidth;
    }

    /**
     * Bound the painted height to $rows terminal rows; the chrome rows
     * (label + bars + page footer) stay, choices shrink to fit. Pass 0 or
     * null for an unbounded page; null is the adoption-eligible state that
     * {@see \SugarCraft\Readline\Readline::run()} fills from the terminal
     * row count. A terminal shorter than the chrome is gated: the page
     * still shows one choice (never an empty frame) and relies on paging.
     */
    public function withViewportRows(?int $rows): static
    {
        $clone = $this->mutate(['viewportRows' => $rows === null ? null : max(0, $rows)]);
        $clone->reclampPage();
        return $clone;
    }

    /** Current row budget; null = unset (adoption-eligible), 0 = explicit unbounded. */
    public function viewportRows(): ?int
    {
        return $this->viewportRows;
    }

    /** Effective choices-per-page after the height clamp. */
    private function effectivePageSize(): int
    {
        if ($this->viewportRows === null || $this->viewportRows <= 0) {
            return $this->pageSize;
        }
        return max(1, min($this->pageSize, $this->viewportRows - $this->chromeRows()));
    }

    // -------------------------------------------------------------------------
    // Input
    // -------------------------------------------------------------------------

    /**
     * Shared key map: movement with GNU-readline aliases, filter editing,
     * Escape/Ctrl+C abort, and the two surface-bound keys. One home means
     * both prompts answer `ctrl_p` exactly when the other does.
     */
    public function handleKey(string $key): static
    {
        if ($this->notice !== '') {
            // Transient notice law (finding 033): any pump-visible key
            // ends the previous announce before this one may replace it.
            return $this->withoutNotice()->handleKey($key);
        }
        if ($this->submitted || $this->aborted) {
            return $this;
        }

        $key = Key::normalize($key);

        return match ($key) {
            // GNU-readline movement aliases, mirroring TextPrompt's default
            // keymap on the list surface. Ctrl+B/F stay out: the single-row
            // selection has no Left/Right arms to alias.
            Key::Up, Key::CtrlP   => $this->moveCursor(-1),
            Key::Down, Key::CtrlN => $this->moveCursor(1),
            Key::PageUp         => $this->changePage(-1),
            Key::PageDown       => $this->changePage(1),
            Key::Home, Key::CtrlA => $this->moveCursorTo(0),
            Key::End, Key::CtrlE  => $this->moveCursorTo(count($this->filtered) - 1),
            Key::Enter          => $this->submit(),
            Key::Space          => $this->onSpace(),
            Key::Escape, Key::CtrlC => $this->abort(),
            // Filter editing — mirrors the [filter] bar the view renders.
            Key::Backspace => $this->withFilter(mb_substr($this->filter, 0, max(0, mb_strlen($this->filter, 'UTF-8') - 1), 'UTF-8')),
            Key::CtrlU      => $this->withFilter(''),
            default       => $this,
        };
    }

    /**
     * Type-to-filter: plain characters extend the search needle shown in the
     * [filter] bar (case-insensitive substring match via withFilter()).
     * Space routes through handleKey(), where each surface applies its own
     * binding (submit vs toggle) — that binding wins, as documented.
     */
    public function handleChar(string $char): static
    {
        if ($this->notice !== '') {
            // Transient notice law (finding 033): any pump-visible key
            // ends the previous announce before this one may replace it.
            return $this->withoutNotice()->handleChar($char);
        }
        if ($this->submitted || $this->aborted) {
            return $this;
        }
        if ($char === '' || mb_strlen($char, 'UTF-8') !== 1) {
            return $this;
        }
        $ord = \ord($char);
        if ($ord === 32) {
            // Space is a bound key (submit/toggle), never needle text — some
            // decoders surface it as the raw character.
            return $this->handleKey(Key::Space);
        }
        if ($ord < 32 || $ord === 127) {
            // Control bytes belong to handleKey(), not the needle.
            return $this;
        }
        return $this->withFilter($this->filter . $char);
    }

    // -------------------------------------------------------------------------
    // Mouse (list-prompt zone contract)
    // -------------------------------------------------------------------------

    /**
     * The zone id naming the $filteredIndex-th row of the current filter
     * view. The ordinal is a visible-row position, not an original choice
     * index; negatives are a caller that invented its own arithmetic —
     * LOUD, mirroring the quickpick contract.
     */
    public function rowZoneId(int $filteredIndex): string
    {
        if ($filteredIndex < 0) {
            throw new \InvalidArgumentException("row zone index must not be negative, got {$filteredIndex}");
        }
        return self::ROW_ZONE_PREFIX . $filteredIndex;
    }

    /**
     * The choice value named by a row zone id, or null when it names no
     * live row — a foreign prefix, unparseable ordinal, or a row the filter
     * dropped since the id was minted are ordinary mouse life (a stale
     * hover), never an error. Accepts the bare id or a sentinel-wrapped
     * opening tag, so a host may hand back either shape.
     */
    public function itemAtRowZoneId(string $zoneId): ?string
    {
        $id = $zoneId;
        if (str_starts_with($id, "\x{e000}")) {
            // The open sentinel is one codepoint but THREE UTF-8 bytes;
            // slice by its byte length, never by offset 1, or the residual
            // tail bytes poison the prefix test below.
            $body  = substr($id, strlen("\x{e000}"));
            $close = strpos($body, "\x{e001}");
            $id    = $close === false ? $body : substr($body, 0, $close);
        }
        if (!str_starts_with($id, self::ROW_ZONE_PREFIX)) {
            return null;
        }
        $tail = substr($id, strlen(self::ROW_ZONE_PREFIX));
        // A composition may glue payload straight behind the closing
        // sentinel, so the ordinal is the LEADING digit run.
        if (preg_match('/^(\d+)/', $tail, $m) !== 1) {
            return null;
        }
        $choiceIdx = $this->filtered[(int) $m[1]] ?? null;
        return $choiceIdx === null ? null : $this->choices[$choiceIdx];
    }

    /**
     * Aim the cursor at the $filteredIndex-th row of the current filter
     * view (paging it into view). The index is host-computed and absolute
     * in filtered space, so out-of-range is a contract break — LOUD.
     */
    public function clickRow(int $filteredIndex): static
    {
        $count = count($this->filtered);
        if ($filteredIndex < 0 || $filteredIndex >= $count) {
            throw new \InvalidArgumentException("row index {$filteredIndex} is outside the current {$count}-row filter result");
        }
        return $this->moveCursorTo($filteredIndex);
    }

    /**
     * Route a left-click painted at frame row $frameRow (0-based within this
     * prompt's own view) to its choice row: chrome, above-frame, and
     * below-the-last-painted-row clicks are benign no-ops; a row click aims
     * the cursor and applies the surface's {@see self::onRowClick()}.
     */
    public function handleMouseRow(int $frameRow): static
    {
        if ($this->notice !== '') {
            // Transient notice law (finding 033): any pump-visible input
            // ends the previous announce before this one may replace it.
            return $this->withoutNotice()->handleMouseRow($frameRow);
        }
        if ($this->submitted || $this->aborted) {
            return $this;
        }
        $offset = $frameRow - $this->firstChoiceFrameRow();
        if ($offset < 0) {
            return $this;
        }
        $visible = count($this->currentPageItems());
        if ($offset >= $visible) {
            return $this;
        }
        $ordinal = $this->page * $this->effectivePageSize() + $offset;
        if ($ordinal >= count($this->filtered)) {
            return $this;
        }
        return $this->moveCursorTo($ordinal)->onRowClick();
    }

    /**
     * Route a wheel step: one row up (-1) or down (+1) through the same
     * clamped movement the arrow keys take. Horizontal wheels and zero
     * deltas are no-ops; scroll never submits or aborts on its own.
     */
    public function handleMouseScroll(int $delta): static
    {
        if ($delta === 0 || $this->submitted || $this->aborted) {
            return $this;
        }
        return $this->moveCursor($delta <=> 0);
    }

    public function abort(): static
    {
        if ($this->submitted || $this->aborted) {
            return $this;
        }
        $clone = clone $this;
        $clone->aborted = true;
        return $clone;
    }

    // -------------------------------------------------------------------------
    // Queries
    // -------------------------------------------------------------------------

    public function cursor(): int       { return $this->cursor; }
    public function isSubmitted(): bool { return $this->submitted; }
    public function isAborted(): bool   { return $this->aborted; }

    /** Number of choices currently visible after filtering. */
    public function filteredCount(): int { return count($this->filtered); }

    public function totalChoices(): int { return count($this->choices); }

    public function currentPage(): int { return $this->page; }

    public function totalPages(): int
    {
        return max(1, (int) ceil(count($this->filtered) / $this->effectivePageSize()));
    }

    /** @return list<string> The slice of filtered choices on the current page. */
    public function currentPageItems(): array
    {
        $offset = $this->page * $this->effectivePageSize();
        $slice  = array_slice($this->filtered, $offset, $this->effectivePageSize());
        return array_map(fn(int $i): string => $this->choices[$i], $slice);
    }

    /**
     * The painted `[filter] …` bar (needle plus match count). Shared by both
     * views: identical bytes on both surfaces for the same filter state.
     */
    protected function renderFilterBar(): string
    {
        $segments = [[Lang::t('selection.filter_prefix') . Ansi::sanitize($this->filter), null]];
        if ($this->filter !== '') {
            $count = count($this->filtered);
            // LOCALES.md plural policy: whole sentence per class, chosen at
            // the call site; English rides zero through _other (' (0 matches)').
            $segments[] = [Lang::t($count === 1 ? 'selection.matches_one' : 'selection.matches_other', ['count' => $count]), null];
        }
        return RowFit::row($segments, $this->displayWidth);
    }

    /** Original choice index under the filtered cursor, or null when the view is empty. */
    private function currentChoiceIndex(): ?int
    {
        return $this->filtered[$this->cursor] ?? null;
    }

    // -------------------------------------------------------------------------
    // Internal
    // -------------------------------------------------------------------------

    private function moveCursor(int $delta): static
    {
        return $this->moveCursorTo($this->cursor + $delta);
    }

    private function moveCursorTo(int $position): static
    {
        $count = count($this->filtered);
        if ($count === 0) {
            return $this;
        }
        $clamped = max(0, min($count - 1, $position));
        if ($clamped === $this->cursor) {
            return $this;
        }
        $clone = clone $this;
        $clone->cursor = $clamped;
        $clone->page   = intdiv($clamped, $clone->effectivePageSize());
        return $clone;
    }

    private function changePage(int $delta): static
    {
        $target  = $this->page + $delta;
        $max     = $this->totalPages() - 1;
        $clamped = max(0, min($max, $target));
        if ($clamped === $this->page) {
            return $this;
        }
        $clone = clone $this;
        $clone->page   = $clamped;
        $clone->cursor = max(
            $clamped * $clone->effectivePageSize(),
            min(($clamped + 1) * $clone->effectivePageSize() - 1, count($clone->filtered) - 1),
        );
        return $clone;
    }

    private function reclampPage(): void
    {
        // Clamp cursor into valid range first
        $count = count($this->filtered);
        if ($count === 0) {
            $this->cursor = 0;
            $this->page = 0;
            return;
        }
        $this->cursor = max(0, min($count - 1, $this->cursor));
        // Re-derive page from cursor (consistent with moveCursorTo)
        $this->page = intdiv($this->cursor, $this->effectivePageSize());
        // Finally clamp page to valid range
        $this->page = min($this->page, max(0, $this->totalPages() - 1));
    }
}
