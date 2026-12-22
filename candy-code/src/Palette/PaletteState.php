<?php

declare(strict_types=1);

namespace SugarCraft\Code\Palette;

use SugarCraft\QuickPick\Selection;

/**
 * Immutable state for the Ctrl+P command palette. `mode` selects which item
 * list is being browsed ('root' → {@see PaletteAction::all()}, 'providers'
 * → provider names, 'models' → one provider's model ids, 'themes' → theme
 * names) - this class carries only the mode tag, not the items themselves, so
 * it stays a plain data tuple; the mode's actual item list is resolved on
 * demand by {@see \SugarCraft\Code\Chat::paletteMatches()}.
 *
 * STEP-88 (finding candy-code-094): the selection-cursor algebra — the
 * wrapping step and the accept-side clamp — rides the shared
 * {@see Selection} VO of sugar-quickpick, one machine with the search
 * overlays; this class keeps only the app-mode state the VO cannot carry.
 *
 * `provider` (roadmap N-P3b) names the provider a 'models' list belongs to,
 * and is null in every other mode: the model ids of one provider mean nothing
 * to another, so the list cannot be read without it.
 *
 * `choices` are rows worked out once, when a picker opened, for a list that
 * is too dear to derive on every key and frame (the providers: which of them
 * are set up is a search of PATH). Null for a list derived on demand.
 *
 * `queryCursor` (E3) is the caret's flat CODE-POINT offset inside `query` -
 * deliberately the same shape {@see \SugarCraft\Code\Chat::inputCursorOffset()}
 * publishes for the draft, so both text fields state a caret the same way and
 * {@see \SugarCraft\Code\Renderer} splices both carets through one rule.
 * It is clamped into `query` here rather than trusted, but NOT snapped to a
 * grapheme-cluster boundary: segmentation is the writer's job (Chat's palette
 * keys keep every caret on a boundary), and the renderer defends the paint
 * independently.
 *
 * S-X06 (2026-11-13): this class's with*() methods hand-carry their constructor
 * inputs (fewer than seven, so exempt from the mutate() sweep); the ruling and
 * its guard live in tests/Support/MutateDriftGuardTest.php.
 *
 * Twin machinery census (candy-code-STEP-88, candy-code-094): this was the
 * fleet's second selection/filter state machine beside sugar-quickpick
 * (consumed by Tui/HistorySearch and Tui/MessagePicker). KEPT LOCAL ON
 * PURPOSE for what sugar-quickpick does not model — the mode tag, the
 * N-P3b provider identity, the E3 queryCursor — but the selection-cursor
 * algebra (clamp-into-range, move-with-wrap, width-capped filter tail)
 * IS extracted by this step: {@see Selection} of sugar-quickpick is now
 * the single machine all three consumers drive — the overlays' arrow and
 * ctrl+G steps and painted query tails ride it directly, and the
 * delegators below route the palette's cursor through it. Pinned laws:
 * PaletteStateQueryCapTest (cap, caret clamp, shared-algebra identity),
 * PaletteScrollAnchorTest (row painting invariants), PaletteClickTest
 * (the accept-side refusal law that stays with the caller).
 */
final class PaletteState
{
    /**
     * Longest query (code points) the palette keeps. The box paints ~48
     * columns, so this is a generous ~4x; past it a paste would only feed the
     * matcher and the per-frame sanitiser work nobody can see. The renderer
     * paints a trailing ellipsis while the query sits at the cap, so the cut
     * is never silent (S-U06).
     */
    public const MAX_QUERY_LENGTH = 192;

    public function __construct(
        public readonly string $mode,
        public readonly string $query,
        public readonly int $selectedIndex,
        public readonly int $queryCursor = 0,
        public readonly ?string $provider = null,
        /** @var list<PaletteEntry>|null */
        public readonly ?array $choices = null,
    ) {}

    public static function root(): self
    {
        return new self('root', '', 0, 0);
    }

    /**
     * Replace the query text and move the caret with it. A NULL `$queryCursor`
     * parks the caret at the end - the shape every whole-replacement writer
     * wants, because appending and typing-at-the-caret are the same keystroke
     * stream once the caret starts at the end.
     */
    public function withQuery(string $query, ?int $queryCursor = null): self
    {
        if (mb_strlen($query, 'UTF-8') > self::MAX_QUERY_LENGTH) {
            $query = mb_substr($query, 0, self::MAX_QUERY_LENGTH, 'UTF-8');
        }
        return new self(
            $this->mode,
            $query,
            0,
            self::clampInto($query, $queryCursor ?? mb_strlen($query, 'UTF-8')),
            $this->provider,
            $this->choices,
        );
    }

    /** Whether the query has hit {@see MAX_QUERY_LENGTH} (further input is dropped). */
    public function queryAtCap(): bool
    {
        return mb_strlen($this->query, 'UTF-8') >= self::MAX_QUERY_LENGTH;
    }

    /** Pure caret move: same text, row selection kept. */
    public function withQueryCursor(int $queryCursor): self
    {
        return new self(
            $this->mode,
            $this->query,
            $this->selectedIndex,
            self::clampInto($this->query, $queryCursor),
            $this->provider,
            $this->choices,
        );
    }

    /** @param list<PaletteEntry> $choices the rows of this picker, kept until its mode changes */
    public function withChoices(array $choices): self
    {
        return new self($this->mode, $this->query, $this->selectedIndex, $this->queryCursor, $this->provider, $choices);
    }

    public function withSelectedIndex(int $selectedIndex): self
    {
        return new self($this->mode, $this->query, $selectedIndex, $this->queryCursor, $this->provider, $this->choices);
    }

    /**
     * Step the row selection by $delta (either sign) with wrap over a hit
     * list of $count rows; vacuous on an empty one. The algebra is sugar-
     * quickpick's {@see Selection} (STEP-88, finding candy-code-094), the
     * same machine the search overlays' arrows drive.
     */
    public function moveSelected(int $delta, int $count): self
    {
        return $this->withSelectedIndex(Selection::at($this->selectedIndex)->movedBy($delta, $count)->index);
    }

    /**
     * The selection brought into a list of $count rows — the accept/paint
     * shape for a filter that may have shrunk under a stale cursor. Clicks
     * never clamp: refusing an out-of-range row is the caller's law, which
     * tests/PaletteClickTest.php pins.
     */
    public function clampedSelectedIndex(int $count): int
    {
        return Selection::at($this->selectedIndex)->clampedInto($count)->index;
    }

    /**
     * Open a fresh list for $mode: query cleared, caret at zero. The optional
     * $selectedIndex seeds which row is highlighted on arrival - the themes
     * picker passes the index of the theme in use so it opens on that row
     * rather than always on the first (ISS-104). Every other caller wants the
     * old reset-to-first, which is why the default stays 0.
     */
    public function withMode(string $mode, int $selectedIndex = 0): self
    {
        return new self($mode, '', $selectedIndex, 0);
    }

    /**
     * The model list of `$provider` (N-P3b), query and selection reset like
     * every other mode change.
     */
    public function withModelsOf(string $provider): self
    {
        return new self('models', '', 0, 0, $provider);
    }

    /**
     * Whether this mode is a second-level picker (providers, models, themes)
     * rather than the root action list: a picker's rows are names in their
     * own order, not actions grouped by category and ranked by recent use.
     */
    public function isPicker(): bool
    {
        return \in_array($this->mode, ['providers', 'models', 'themes'], true);
    }

    private static function clampInto(string $query, int $cursor): int
    {
        return max(0, min($cursor, mb_strlen($query, 'UTF-8')));
    }
}
