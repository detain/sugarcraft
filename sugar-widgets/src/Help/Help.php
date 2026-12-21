<?php

declare(strict_types=1);

namespace SugarCraft\Widgets\Help;

use SugarCraft\Widgets\Lang;
use SugarCraft\Widgets\Key\Binding;
use SugarCraft\Widgets\Key\KeyMap;
use SugarCraft\Widgets\Key\KeyView;
use SugarCraft\Core\Keys\KeyBindings;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\SgrState;
use SugarCraft\Core\Util\Parser;
use SugarCraft\Core\Util\Sanitize;
use SugarCraft\Core\Util\Width;
use SugarCraft\Style\Style;

/**
 * Renders a {@see KeyMap} as either a short, single-line summary or a
 * multi-column full-help block.
 *
 * Legacy aliases (deprecated, purged at 2.0; rostered in
 * `SugarCraft\Widgets\Tests\DeprecationRosterTest`, sugar-widgets-030):
 * `getStyles()` -> readonly `styles`, `getWidth()` -> readonly `maxWidth`,
 * `showAll()` -> `withShowAll()`, `width()` -> `withWidth()`,
 * `styles()` -> `withStyles()`, `separator()` -> `withSeparator()`,
 * `ellipsis()` -> `withEllipsis()`, `fullSeparator()` -> `withFullSeparator()`,
 * `update()` -> `updateWithBinding()`.
 *
 * Not to be confused with {@see \SugarCraft\Widgets\Key\HelpRow} — the tiny
 * key/desc label pair carried by each {@see Binding}. The two used to share the
 * name `Help`, which forced every file importing both to alias one at its `use`
 * line; sugar-widgets-026 renamed the label to `HelpRow`, so no alias is needed.
 *
 * ```php
 * $help = Help::new();
 * echo $help->shortView($keymap);   // "↑/k up • ↓/j down • q quit"
 * echo $help->fullView($keymap);    // multi-column block with aligned key columns
 * echo $help->withShowAll(true)
 *           ->withWidth(40)
 *           ->view($keymap);        // unified entry — picks short or full
 * ```
 *
 * The component is immutable — every setter returns a new instance.
 * Disabled bindings are skipped unless {@see withShowDisabled()} pins
 * them into the footer (the toggle never fires on a disabled binding).
 *
 * Parity, era-rechecked 2026-12-21 against bubbles tip
 * e209d47ae15d0c36428dbcff20cd39c95d018267: upstream grouped full help
 * (`FullHelpView([][]key.Binding)`) has lived in the package since its first
 * commit and is ported here as {@see fullHelpView()}. The one live delta is
 * upstream's auto-fit budget: `shouldAddItem` DROPS short-help entries and
 * full-help columns that overrun `SetWidth`. This port truncates the
 * rendered row at {@see withWidth()} instead and leaves column choice to the
 * host (`Key\KeyView::withColumns()`/`withColumnSize()`,
 * {@see withKeyColumn()}) — a dated ruling, not a silent subset
 * (sugar-widgets-053).
 */
final class Help
{
    /**
     * Private on purpose (W-09): a direct `new Help(...)` fails with PHP's
     * "Call to private Help::__construct()" Error; use {@see self::new()},
     * e.g. `Help::new()->withSeparator(' | ')`.
     */
    private function __construct(
        public readonly string $separator = ' • ',
        public readonly string $keyDescGap = ' ',
        public readonly string $columnGap  = '    ',
        public readonly bool   $showAll    = false,
        public readonly int    $maxWidth   = 0,
        public readonly string $ellipsis   = '…',
        public readonly string $fullSeparator = "\n",
        public readonly ?Styles $styles    = null,
        public readonly bool   $showDisabled = false,
        public readonly ?int   $keyColumn    = null,
    ) {}

    /**
     * House factory and sole constructor door; forwards every promoted default.
     */
    public static function new(
        string  $separator     = ' • ',
        string  $keyDescGap    = ' ',
        string  $columnGap     = '    ',
        bool    $showAll       = false,
        int     $maxWidth      = 0,
        string  $ellipsis      = '…',
        string  $fullSeparator = "\n",
        ?Styles $styles        = null,
        bool    $showDisabled  = false,
        ?int    $keyColumn     = null,
    ): self {
        return new self(
            separator:     $separator,
            keyDescGap:    $keyDescGap,
            columnGap:     $columnGap,
            showAll:       $showAll,
            maxWidth:      $maxWidth,
            ellipsis:      $ellipsis,
            fullSeparator: $fullSeparator,
            styles:        $styles,
            showDisabled:  $showDisabled,
            keyColumn:     $keyColumn,
        );
    }

    /**
     * Override the rendered colour / styling of every visible help
     * element. Mirrors charmbracelet/bubbles `help.Styles` struct. Default
     * null means "no styling" (every binding rendered verbatim) so
     * existing callers / snapshots are unchanged.
     */
    public function withStyles(?Styles $styles): self
    {
        return $this->copy(styles: $styles, stylesSet: true);
    }

    /**
     * Read-only accessor; the bare name `styles()` is taken by the fluent
     * setter below.
     *
     * @deprecated The `get`-prefixed form breaks the house bare-accessor
     *     convention; kept only as a BC alias for external callers of this
     *     public façade. Read the promoted readonly `styles` property.
     *     Remove at 2.0.
     */
    public function getStyles(): ?Styles { return $this->styles; }

    public function withSeparator(string $s): self
    {
        return $this->copy(separator: $s);
    }

    /**
     * Toggle the unified {@see view()} entry between short and full
     * rendering. `false` (default) → short row; `true` → full block.
     * Mirrors charmbracelet/bubbles `Help.ShowAll` field.
     */
    public function withShowAll(bool $on = true): self
    {
        return $this->copy(showAll: $on);
    }

    /**
     * BC short form of {@see withShowAll()}.
     *
     * @deprecated Use withShowAll(); remove at 2.0.
     */
    public function showAll(bool $on = true): self
    {
        return $this->withShowAll($on);
    }

    /**
     * Include DISABLED bindings in the rendered help (both views).
     * Off by default — the skip-disabled posture mirrors Bubbles'; with
     * it on, greyed-out bindings still document what exists: a host can
     * grey the row in its own `Binding` help text and let the footer
     * show the full command surface. `updateWithBinding()` never toggles
     * on a disabled binding regardless of this flag, and a binding with
     * no help text stays skipped either way.
     */
    public function withShowDisabled(bool $on = true): self
    {
        return $this->copy(showDisabled: $on);
    }

    /**
     * Cap the rendered width (cells) of BOTH views. Short: entries past
     * the budget are cut and the {@see $ellipsis} glyph is appended.
     * Full (W-17): below ~40 cells the column matrix stacks into a single
     * column, and every row is clamped to the same SGR-balanced
     * truncation, so no row overruns the cap. Pass `0` (default) to
     * disable truncation. Mirrors charmbracelet/bubbles `Help.SetWidth` / `Help.Width`.
     */
    public function withWidth(int $cells): self
    {
        if ($cells < 0) {
            throw new \InvalidArgumentException(Lang::t('help.width_nonneg'));
        }
        return $this->copy(maxWidth: $cells);
    }

    /**
     * BC short form of {@see withWidth()}.
     *
     * @deprecated Use withWidth(); remove at 2.0.
     */
    public function width(int $cells): self
    {
        return $this->withWidth($cells);
    }

    /** Gap rendered between a binding's key column and its description. */
    public function withKeyDescGap(string $gap): self
    {
        return $this->copy(keyDescGap: $gap);
    }

    /** Gap between columns in the short (grid) help view. */
    public function withColumnGap(string $gap): self
    {
        return $this->copy(columnGap: $gap);
    }

    /**
     * Read-only accessor for the configured max width; the bare name
     * `width()` is the setter above.
     *
     * @deprecated The `get`-prefixed form breaks the house bare-accessor
     *     convention; kept only as a BC alias for external callers of this
     *     public façade. Read the promoted readonly `maxWidth` property.
     *     Remove at 2.0.
     */
    public function getWidth(): int { return $this->maxWidth; }

    /** Truncation glyph appended when a rendered row exceeds {@see $maxWidth}. */
    public function withEllipsis(string $glyph): self
    {
        return $this->copy(ellipsis: $glyph);
    }

    /** Separator between rows in the full-help block (default newline). */
    public function withFullSeparator(string $s): self
    {
        return $this->copy(fullSeparator: $s);
    }

    // Bubbles short-form setters — BC aliases only. The canonical
    // vocabulary is the with*() set; each forward is thin, delegating so
    // zero logic duplicates.
    /** @deprecated Use withStyles(); remove at 2.0. */
    public function styles(?Styles $styles): self     { return $this->withStyles($styles); }
    /** @deprecated Use withSeparator(); remove at 2.0. */
    public function separator(string $s): self        { return $this->withSeparator($s); }
    /** @deprecated Use withEllipsis(); remove at 2.0. */
    public function ellipsis(string $glyph): self     { return $this->withEllipsis($glyph); }
    /** @deprecated Use withFullSeparator(); remove at 2.0. */
    public function fullSeparator(string $s): self    { return $this->withFullSeparator($s); }

    /**
     * Pad every FULL-view binding's key cell to this many cells before the
     * key/description gap is applied (CC2-CHAT: the in-app key reference
     * aligns its key column through the widget instead of post-composing the
     * row by hand). Null — the default — never pads, so every existing
     * snapshot renders byte-identical.
     */
    public function withKeyColumn(?int $cells): self
    {
        return $this->copy(keyColumn: $cells);
    }

    /**
     * Pass-through update — returns `$this` for every message unchanged.
     *
     * WHY Help is not a Model: it renders state injected per call (every
     * entry takes the {@see KeyMap}), holds nothing beyond styling, and
     * cannot know which key toggles it — the Model loop contract
     * (`update(): [model, cmd]`) has nothing for it to route. Bubbles'
     * base `Help.Update` is likewise a no-op; the toggle requires an
     * explicit binding, which {@see updateWithBinding()} accepts.
     *
     * @deprecated The bare verb shadows the Model contract — a house loop
     *     treating Help as a Model TypeErrors on the `self` return with no
     *     compile-time warning. Use {@see updateWithBinding()}; remove at 2.0.
     */
    public function update(Msg $msg): self
    {
        return $this;
    }

    /**
     * Variant of {@see update()} that takes the toggle binding directly
     * — useful for KeyMaps that expose a custom toggle binding outside
     * the canonical short/full pair. The returned instance has its
     * `showAll` flag flipped when the message matches the binding.
     */
    public function updateWithBinding(Msg $msg, Binding $toggle): self
    {
        if (!($msg instanceof KeyMsg) || $toggle->disabled) {
            return $this;
        }
        if (!$this->keyMatches($msg, $toggle)) {
            return $this;
        }
        return $this->withShowAll(!$this->showAll);
    }

    private function keyMatches(KeyMsg $msg, Binding $b): bool
    {
        return $b->matches($msg);
    }

    /**
     * Unified entry: render short or full according to {@see $showAll}.
     * Mirrors charmbracelet/bubbles `Help.View(KeyMap)`.
     *
     * A sugar-core {@see KeyBindings} registry is accepted directly and
     * rendered through {@see KeyView}, so the help is generated from the
     * same map dispatch reads — never a hand-maintained copy of it.
     */
    public function view(KeyMap|KeyBindings $map): string
    {
        return $this->showAll
            ? $this->fullView($map)
            : $this->shortView($map);
    }

    /** Render the inline (short) help row from `KeyMap::shortHelp()`. */
    public function shortView(KeyMap|KeyBindings $map): string
    {
        return $this->shortHelpView(self::keyMap($map)->shortHelp());
    }

    /**
     * Render the multi-column full help block from `KeyMap::fullHelp()`.
     * Given a {@see KeyBindings} registry, every row is generated from it:
     * one row per bound action, the key column from `KeyBindings::label()`,
     * the description from `KeyBindings::help()` (one column; wrap the
     * registry in {@see KeyView} to choose a layout). An action with no
     * chords is a disabled binding and is left out unless
     * {@see withShowDisabled()} is set.
     */
    public function fullView(KeyMap|KeyBindings $map): string
    {
        return $this->fullHelpView(self::keyMap($map)->fullHelp());
    }

    private static function keyMap(KeyMap|KeyBindings $map): KeyMap
    {
        return $map instanceof KeyBindings ? KeyView::new($map) : $map;
    }

    /**
     * Render an arbitrary list of {@see Binding}s as a short row,
     * bypassing the KeyMap. Mirrors charmbracelet/bubbles
     * `Help.ShortHelpView([]Binding)`.
     *
     * @param list<Binding> $bindings
     */
    public function shortHelpView(array $bindings): string
    {
        $parts = [];
        foreach ($bindings as $b) {
            $entry = $this->renderBinding($b, full: false);
            if ($entry !== '') {
                $parts[] = $entry;
            }
        }
        $sep = $this->styles !== null
            ? $this->styles->shortSeparator->render($this->separator)
            : $this->separator;
        $rendered = implode($sep, $parts);
        if ($this->maxWidth > 0 && Width::string($rendered) > $this->maxWidth) {
            $rendered = $this->truncate($rendered);
        }
        return $rendered;
    }

    /**
     * Render an arbitrary multi-column matrix of {@see Binding}s as a
     * full block, bypassing the KeyMap. Mirrors charmbracelet/bubbles
     * `Help.FullHelpView([][]Binding)`.
     *
     * @param list<list<Binding>> $columns
     */
    public function fullHelpView(array $columns): string
    {
        if ($columns === []) {
            return '';
        }
        // W-17: the full block used to ignore `maxWidth` entirely — padding,
        // column gaps and all rows could overrun any host budget. Below the
        // two-column practical minimum (~40 cells) the matrix stacks into a
        // single column (side-by-side cannot carry useful key/description
        // pairs there); every row additionally runs through the same
        // SGR-balanced truncate() the short path uses, so no row exceeds the
        // cap and no styled row is left open.
        if ($this->maxWidth > 0 && count($columns) > 1 && $this->maxWidth < 40) {
            /** @var list<list<Binding>> $columns */
            $columns = [array_merge(...$columns)];
        }
        /** @var list<list<string>> $colLines */
        $colLines = [];
        $maxRows = 0;
        foreach ($columns as $col) {
            $lines = [];
            foreach ($col as $b) {
                $entry = $this->renderBinding($b, full: true);
                if ($entry !== '') {
                    $lines[] = $entry;
                }
            }
            $colLines[] = $lines;
            $maxRows = max($maxRows, count($lines));
        }

        foreach ($colLines as $idx => $lines) {
            $width = 0;
            foreach ($lines as $l) {
                $width = max($width, Width::string($l));
            }
            $padded = [];
            for ($i = 0; $i < $maxRows; $i++) {
                $line = $lines[$i] ?? '';
                $w    = Width::string($line);
                $padded[] = $line . str_repeat(' ', max(0, $width - $w));
            }
            $colLines[$idx] = $padded;
        }

        $out = [];
        for ($i = 0; $i < $maxRows; $i++) {
            $row = [];
            foreach ($colLines as $col) {
                $row[] = $col[$i];
            }
            $line = rtrim(implode($this->columnGap, $row));
            if ($this->maxWidth > 0 && Width::string($line) > $this->maxWidth) {
                $line = $this->truncate($line);
            }
            $out[] = $line;
        }
        return implode($this->fullSeparator, $out);
    }

    private function renderBinding(Binding $b, bool $full = false): string
    {
        // Disabled entries are skipped by default; with `showDisabled` on
        // they render normally so a host can document what exists and is
        // merely greyed out (W-45). A binding with NO help text has
        // nothing to render either way — it stays skipped.
        if (($b->disabled && !$this->showDisabled) || ($b->help->key === '' && $b->help->desc === '')) {
            return '';
        }
        // Marked-frame world: hosts may wrap rendered help rows in
        // mouse zones. controlChars alone passes the U+E000/U+E001 zone
        // sentinels and 8-bit C1 intros, so forged labels could steal a
        // zone or open a C1 sequence (C3/M20).
        $key  = Sanitize::untrustedForMarkedFrames(Sanitize::controlChars($b->help->key));
        $desc = Sanitize::untrustedForMarkedFrames(Sanitize::controlChars($b->help->desc));
        if ($this->styles === null) {
            return $key . $this->keyDescGap . $desc;
        }
        $keyStyle  = $full ? $this->styles->fullKey  : $this->styles->shortKey;
        $descStyle = $full ? $this->styles->fullDesc : $this->styles->shortDesc;
        $keyCell = $keyStyle->render($key);
        if ($full && $this->keyColumn !== null) {
            // The pad rides AFTER the style render: SGR runs are zero-width,
            // so the spaces land on visible cells exactly (CC2-CHAT).
            $keyCell .= str_repeat(' ', max(0, $this->keyColumn - Width::string($keyCell)));
        }

        return $keyCell
             . $this->keyDescGap
             . $descStyle->render($desc);
    }

    /**
     * Truncate a rendered short row to {@see $maxWidth} cells, replacing
     * the dropped tail with {@see $ellipsis}. Width is measured via
     * `Width::truncateAnsi()` so multibyte / wide-cell content rounds
     * correctly and escape sequences ride the cut instead of being
     * sliced mid-bytes.
     *
     * The kept prefix may end inside an open SGR run (a bold key, an
     * un-closed colour). Left raw, that state bleeds into the host
     * scrollback below the help line. So the live state is folded from
     * the kept prefix and closed once before the ellipsis glyph — the
     * same balanceSgr contract the TUI renderers use (C5).
     */
    private function truncate(string $rendered): string
    {
        $eW     = Width::string($this->ellipsis);
        $target = max(0, $this->maxWidth - $eW);
        $kept   = Width::truncateAnsi($rendered, $target);

        $state = SgrState::initial();
        foreach ((new Parser())->parse($kept) as $token) {
            $state->apply($token);
        }

        $glyph = $this->styles !== null
            ? $this->styles->ellipsis->render($this->ellipsis)
            : $this->ellipsis;
        return $kept . $state->rowClose() . $glyph;
    }

    /**
     * Internal copy-with-overrides helper.
     */
    private function copy(
        ?string $separator = null,
        ?string $keyDescGap = null,
        ?string $columnGap = null,
        ?bool   $showAll = null,
        ?int    $maxWidth = null,
        ?string $ellipsis = null,
        ?string $fullSeparator = null,
        ?Styles $styles = null,
        bool    $stylesSet = false,
        ?bool   $showDisabled = null,
        ?int $keyColumn = null
    ): self {
        return new self(
            separator:     $separator     ?? $this->separator,
            keyDescGap:    $keyDescGap    ?? $this->keyDescGap,
            columnGap:     $columnGap     ?? $this->columnGap,
            showAll:       $showAll       ?? $this->showAll,
            maxWidth:      $maxWidth      ?? $this->maxWidth,
            ellipsis:      $ellipsis      ?? $this->ellipsis,
            fullSeparator: $fullSeparator ?? $this->fullSeparator,
            styles:        $stylesSet ? $styles : $this->styles,
            showDisabled:  $showDisabled ?? $this->showDisabled,
            keyColumn:     $keyColumn ?? $this->keyColumn,
        );
    }
}
