<?php

declare(strict_types=1);

namespace SugarCraft\Widgets\Tree;

use SugarCraft\Widgets\Lang;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Model;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Util\Sanitize;
use SugarCraft\Core\Util\Width;
use SugarCraft\Style\Style;

/**
 * Interactive tree component — single-cursor navigation through a
 * tree of {@see Node}s with expand / collapse and a viewport-aware
 * scroll window.
 *
 * Mirrors charmbracelet/bubbles `tree.Model` — the upstream tree package
 * that landed in the v2 line (absent at v0.21.1 and v1.0.1) and answers the
 * long-open ask for a tree model, issue 233
 * (https://github.com/charmbracelet/bubbles/issues/233). Ours takes a list
 * of roots where upstream wraps one root with an embedded `viewport` and
 * `help`. The static (non-interactive) tree renderer stays at
 * `\SugarCraft\Style\Tree\Tree`; this component is the Bubble-Tea-shaped
 * Model wrapper.
 *
 * Usage
 * -----
 *
 * ```php
 * $tree = Tree::new(
 *     Node::branch('src',
 *         Node::leaf('Tree.php'),
 *         Node::leaf('Node.php'),
 *     ),
 *     Node::branch('tests',
 *         Node::leaf('TreeTest.php'),
 *     ),
 * )->withSize(40, 10);
 *
 * [$tree, ] = $tree->focus();
 * echo $tree->view();
 * ```
 *
 * Default key bindings
 * --------------------
 *
 * - `↑` / `k`  : cursor up
 * - `↓` / `j`  : cursor down
 * - `Enter`    : toggle expand on the focused node
 * - `→` / `l`  : expand the focused node (no-op if already open / leaf)
 * - `←` / `h`  : collapse the focused node (no-op if already closed / leaf)
 * - `g`        : go to top
 * - `G`        : go to bottom
 * - `Home`/`End`: jump to top / bottom (same targets as `g`/`G`)
 * - `PageUp` / `PageDown` : stride the visible window height
 *   (the whole list at height 0)
 *
 * Scroll position is silent by design, as in the canonical data-table port:
 * the viewport is an offset/height slice of the flattened visible rows with
 * NO built-in indicator. The intended pairing is the CANONICAL
 * `SugarCraft\Forms\Scrollbar\Scrollbar` (`::vertical()` fed a
 * `ScrollbarState(total: visibleCount(), position: offset, viewport:
 * height)`, rendered via `view($state, $height)`). That class lives in
 * sugar-forms, which this package does not depend on: sugar-widgets deleted
 * its own `Scrollbar` alias row on 2026-12-09 (P2-6), so a host that wants
 * the bar requires `sugarcraft/sugar-forms` directly. A first-party
 * `withScrollIndicator()` convenience is the GATED half of this row —
 * recorded, not shipped.
 *
 * Models that wrap Tree can extend this surface by intercepting Msg
 * before delegating to {@see update()}.
 */
final class Tree implements Model
{
    /** @var list<Node> root-level nodes */
    public readonly array $roots;

    public readonly int $cursor;
    public readonly int $offset;
    public readonly int $width;
    public readonly int $height;
    public readonly bool $focused;

    public readonly string $cursorPrefix;
    public readonly string $unselectedPrefix;
    public readonly string $expandedGlyph;
    public readonly string $collapsedGlyph;
    public readonly string $leafGlyph;

    /**
     * Muted style drawn on the cursor row while the tree is blurred
     * (W-15/017) — default dim. The loud affordances (the `> ` prefix)
     * stay focused-only; blur must not erase WHERE the cursor is.
     */
    public readonly Style $unfocusedSelection;

    /**
     * Memoized visibleRows() for this immutable instance — E736/3.2.
     * visibleRows() runs once per update/render cycle in five places
     * (view, selectedNode, visibleCount, setExpandedAtCursor, clamp);
     * the cache collapses that to one walk. Every state change flows
     * through copy(), which constructs a fresh instance with a null
     * cache, so the projection can never go stale.
     *
     * @var null|list<array{label:string, depth:int, leaf:bool, expanded:bool, node:Node, path:list<int>}>
     */
    private ?array $visibleRowsCache = null;

    /**
     * @param list<Node> $roots
     */
    private function __construct(
        array $roots,
        int $cursor = 0,
        int $offset = 0,
        int $width = 60,
        int $height = 10,
        bool $focused = false,
        string $cursorPrefix = '> ',
        string $unselectedPrefix = '  ',
        string $expandedGlyph = '▼ ',
        string $collapsedGlyph = '▶ ',
        string $leafGlyph = '  ',
        ?Style $unfocusedSelection = null,
    ) {
        if ($width < 0 || $height < 0) {
            throw new \InvalidArgumentException(Lang::t('tree.dim_nonneg'));
        }
        $this->unfocusedSelection = $unfocusedSelection ?? Style::new()->dim();
        $this->roots = array_values($roots);
        $this->cursor = $cursor;
        $this->offset = $offset;
        $this->width = $width;
        $this->height = $height;
        $this->focused = $focused;
        $this->cursorPrefix = self::sanitizeKnob($cursorPrefix);
        $this->unselectedPrefix = self::sanitizeKnob($unselectedPrefix);
        $this->expandedGlyph = self::sanitizeKnob($expandedGlyph);
        $this->collapsedGlyph = self::sanitizeKnob($collapsedGlyph);
        $this->leafGlyph = self::sanitizeKnob($leafGlyph);
    }

    /**
     * Prefixes/glyphs are single-line chrome drawn on every row; control
     * bytes and forged zone sentinels must not survive the ingress
     * (C3/M20 fleet policy).
     */
    private static function sanitizeKnob(string $knob): string
    {
        return Sanitize::untrustedForMarkedFrames(Sanitize::controlChars($knob));
    }

    /**
     * Immutable override of the row chrome (M15). These five knobs were
     * public readonly with no wither, so callers had to rebuild through
     * the constructor; pass null to keep the current value.
     */
    public function withStyle(
        ?string $cursorPrefix = null,
        ?string $unselectedPrefix = null,
        ?string $expandedGlyph = null,
        ?string $collapsedGlyph = null,
        ?string $leafGlyph = null,
    ): self {
        return $this->copy(
            cursorPrefix: $cursorPrefix,
            unselectedPrefix: $unselectedPrefix,
            expandedGlyph: $expandedGlyph,
            collapsedGlyph: $collapsedGlyph,
            leafGlyph: $leafGlyph,
        );
    }

    /**
     * Set the muted style drawn on the cursor row while blurred
     * (W-15/017). Null restores the default dim.
     */
    public function withUnfocusedSelection(?Style $style): self
    {
        return $this->copy(unfocusedSelection: $style ?? Style::new()->dim());
    }

    /** Construct a tree from variadic root nodes. */
    public static function new(Node ...$roots): self
    {
        return new self(array_values($roots));
    }

    /** Construct from an explicit list of roots. */
    public static function fromList(array $roots): self
    {
        return new self(array_values($roots));
    }

    public function init(): ?\Closure { return null; }

    /**
     * @return array{0:Model, 1:?\Closure}
     */
    public function update(Msg $msg): array
    {
        if (!$this->focused || !$msg instanceof KeyMsg) {
            return [$this, null];
        }

        $isUp    = $msg->type === KeyType::Up    || ($msg->type === KeyType::Char && $msg->rune === 'k');
        $isDown  = $msg->type === KeyType::Down  || ($msg->type === KeyType::Char && $msg->rune === 'j');
        $isLeft  = $msg->type === KeyType::Left  || ($msg->type === KeyType::Char && $msg->rune === 'h');
        $isRight = $msg->type === KeyType::Right || ($msg->type === KeyType::Char && $msg->rune === 'l');
        $isEnter = $msg->type === KeyType::Enter;

        if ($isUp)    return [$this->cursorUp(),   null];
        if ($isDown)  return [$this->cursorDown(), null];
        if ($isEnter) return [$this->toggleAtCursor(), null];
        if ($isRight) return [$this->expandAtCursor(),   null];
        if ($isLeft)  return [$this->collapseAtCursor(), null];

        if ($msg->type === KeyType::Char) {
            if ($msg->rune === 'g') return [$this->copy(cursor: 0)->clamp(),                          null];
            if ($msg->rune === 'G') return [$this->copy(cursor: max(0, $this->visibleCount() - 1))->clamp(), null];
        }
        // W-41/065: window-relative paging. PageUp/PageDown stride the
        // visible height (the whole list when height 0 = unbounded, where
        // clamp() lands the cursor on the last row); Home/End jump to the
        // same targets as g/G so mouse-less hosts have named keys too.
        if ($msg->type === KeyType::Home) {
            return [$this->copy(cursor: 0)->clamp(), null];
        }
        if ($msg->type === KeyType::End) {
            return [$this->copy(cursor: max(0, $this->visibleCount() - 1))->clamp(), null];
        }
        $page = $this->height > 0 ? $this->height : max(1, $this->visibleCount() - 1);
        if ($msg->type === KeyType::PageUp) {
            return [$this->copy(cursor: $this->cursor - $page)->clamp(), null];
        }
        if ($msg->type === KeyType::PageDown) {
            return [$this->copy(cursor: $this->cursor + $page)->clamp(), null];
        }

        return [$this, null];
    }

    /**
     * Render the component as a multi-line ANSI string.
     *
     * Emptiness is silent: a tree with no visible rows (no roots, or all
     * branches collapsed) returns the empty string — nothing here marks
     * "no items", so a host that must announce emptiness renders its own
     * placeholder (the parked `emptyPlaceholder` concept awaits an owner
     * ruling; W-40/063).
     */
    public function view(): string
    {
        $rows = $this->visibleRows();
        if ($rows === []) {
            return '';
        }
        $window = $this->height > 0
            ? array_slice($rows, $this->offset, $this->height)
            : $rows;
        $lines = [];
        foreach ($window as $i => $row) {
            $absoluteIndex = $this->offset + $i;
            $cursor = $absoluteIndex === $this->cursor && $this->focused
                ? $this->cursorPrefix
                : $this->unselectedPrefix;
            $glyph = $row['leaf']
                ? $this->leafGlyph
                : ($row['expanded'] ? $this->expandedGlyph : $this->collapsedGlyph);
            // W-16/018: the indent gutter is capped so at least 8 cells
            // (prefix + glyph + a readable label) always survive the width
            // budget; an overflowing gutter collapses to a `…` continuation
            // marker instead of eating the label whole.
            $depthCells = 2 * $row['depth'];
            $cap        = max(0, $this->width - 8);
            if ($this->width > 0 && $depthCells > $cap) {
                $indent = $cap > 0 ? '…' . str_repeat(' ', $cap - 1) : '';
            } else {
                $indent = str_repeat('  ', $row['depth']);
            }
            $label = Sanitize::untrustedForMarkedFrames(Sanitize::controlChars($row['label']));
            $line = $cursor . $indent . $glyph . $label;
            if ($this->width > 0) {
                $line = Width::truncate($line, $this->width);
            }
            // W-15/017: blurred cursor rows read muted (dim, never the
            // focused affordance). Applied AFTER the truncate so the cell
            // budget math stays exact — style bytes are zero-width.
            if ($absoluteIndex === $this->cursor && !$this->focused) {
                $line = $this->unfocusedSelection->render($line);
            }
            $lines[] = $line;
        }
        return implode("\n", $lines);
    }

    public function isFocused(): bool { return $this->focused; }

    /** Take focus. */
    public function focus(): self { return $this->copy(focused: true); }

    /** Release focus; companion to {@see focus()}. */
    public function blur(): self { return $this->copy(focused: false); }

    /** Replace the root list. */
    public function setRoots(Node ...$roots): self
    {
        return $this->copy(roots: array_values($roots))->clamp();
    }

    /**
     * Render window in cells; negatives throw. ZERO contract (W-35):
     * `width 0` = unbounded (labels are never truncated) and `height 0`
     * = ALL rows render — the same law as
     * the canonical table port (0 = unbounded).
     * See the README dimension table.
     */
    public function withSize(int $width, int $height): self
    {
        return $this->copy(width: $width, height: $height)->clamp();
    }

    public function cursorUp(int $n = 1): self
    {
        return $this->copy(cursor: max(0, $this->cursor - $n))->clamp();
    }

    public function cursorDown(int $n = 1): self
    {
        return $this->copy(cursor: min($this->visibleCount() - 1, $this->cursor + $n))->clamp();
    }

    /**
     * The {@see Node} the cursor is currently on, or null when the
     * tree is empty.
     */
    public function selectedNode(): ?Node
    {
        $rows = $this->visibleRows();
        return $rows[$this->cursor]['node'] ?? null;
    }

    /** Convenience wrapper returning the node's `value` payload. */
    public function selectedValue(): mixed
    {
        return $this->selectedNode()?->value;
    }

    /** Number of visible rows given the current expand/collapse state. */
    public function visibleCount(): int
    {
        return count($this->visibleRows());
    }

    /**
     * @return list<array{label:string, depth:int, leaf:bool, expanded:bool, node:Node, path:list<int>}>
     */
    public function visibleRows(): array
    {
        return $this->visibleRowsCache ??= $this->collectVisibleRows();
    }

    /**
     * Walk the expanded forest, snapshotting each node's row. The $path
     * buffer is shared and mutated in place (push/pop) instead of being
     * spread per recursion — E736/4.2: rows store $path by value, so
     * PHP's copy-on-write gives every row its own snapshot for free.
     *
     * @return list<array{label:string, depth:int, leaf:bool, expanded:bool, node:Node, path:list<int>}>
     */
    private function collectVisibleRows(): array
    {
        $rows = [];
        $path = [];
        foreach ($this->roots as $i => $root) {
            $path[] = $i;
            $this->collectVisible($root, 0, $path, $rows);
            array_pop($path);
        }
        return $rows;
    }

    /**
     * @param list<int> $path shared walking buffer (see collectVisibleRows)
     * @param list<array{label:string, depth:int, leaf:bool, expanded:bool, node:Node, path:list<int>}> $rows
     */
    private function collectVisible(Node $node, int $depth, array &$path, array &$rows): void
    {
        $rows[] = [
            'label'    => $node->label,
            'depth'    => $depth,
            'leaf'     => $node->isLeaf(),
            'expanded' => $node->expanded,
            'node'     => $node,
            'path'     => $path,
        ];
        if ($node->isLeaf() || !$node->expanded) {
            return;
        }
        foreach ($node->children as $i => $child) {
            $path[] = $i;
            $this->collectVisible($child, $depth + 1, $path, $rows);
            array_pop($path);
        }
    }

    public function expandAtCursor(): self
    {
        return $this->setExpandedAtCursor(true);
    }

    public function collapseAtCursor(): self
    {
        return $this->setExpandedAtCursor(false);
    }

    public function toggleAtCursor(): self
    {
        $node = $this->selectedNode();
        if ($node === null || $node->isLeaf()) {
            return $this;
        }
        return $this->setExpandedAtCursor(!$node->expanded);
    }

    private function setExpandedAtCursor(bool $on): self
    {
        $rows = $this->visibleRows();
        $row  = $rows[$this->cursor] ?? null;
        if ($row === null || $row['leaf']) {
            return $this;
        }
        if ($row['expanded'] === $on) {
            return $this;
        }
        $newRoots = $this->updateAt($this->roots, $row['path'], static fn(Node $n) => $n->withExpanded($on));
        return $this->copy(roots: $newRoots)->clamp();
    }

    /**
     * Return a new tree list with the node at $path replaced by $mut(node).
     * E736/4.1: formerly mutated &$tree by reference — the only in-place
     * pattern in this immutable class.
     *
     * @param list<Node> $tree
     * @param list<int>  $path indices walking from $tree root → target node
     * @param \Closure(Node):Node $mut
     * @return list<Node>
     */
    private function updateAt(array $tree, array $path, \Closure $mut): array
    {
        if ($path === []) {
            return $tree;
        }
        $head = array_shift($path);
        $node = $tree[$head] ?? null;
        if ($node === null) {
            return $tree;
        }
        if ($path === []) {
            $tree[$head] = $mut($node);
            return $tree;
        }
        $tree[$head] = $node->withChildren($this->updateAt($node->children, $path, $mut));
        return $tree;
    }

    private function clamp(): self
    {
        $count = $this->visibleCount();
        $cursor = $count === 0 ? 0 : max(0, min($this->cursor, $count - 1));
        $offset = $this->offset;
        if ($this->height > 0) {
            if ($cursor < $offset) {
                $offset = $cursor;
            }
            if ($cursor >= $offset + $this->height) {
                $offset = $cursor - $this->height + 1;
            }
        }
        $offset = max(0, $offset);
        if ($cursor === $this->cursor && $offset === $this->offset) {
            return $this;
        }
        return $this->copy(cursor: $cursor, offset: $offset);
    }

    /** @internal builder helper preserving readonly props — the single
     *  copy funnel of this class (W-32); every derived state routes here. */
    private function copy(
        ?array $roots = null,
        ?int $cursor = null,
        ?int $offset = null,
        ?int $width = null,
        ?int $height = null,
        ?bool $focused = null,
        ?string $cursorPrefix = null,
        ?string $unselectedPrefix = null,
        ?string $expandedGlyph = null,
        ?string $collapsedGlyph = null,
        ?string $leafGlyph = null,
        ?Style $unfocusedSelection = null,
    ): self {
        return new self(
            $roots   ?? $this->roots,
            $cursor  ?? $this->cursor,
            $offset  ?? $this->offset,
            $width   ?? $this->width,
            $height  ?? $this->height,
            $focused ?? $this->focused,
            $cursorPrefix ?? $this->cursorPrefix,
            $unselectedPrefix ?? $this->unselectedPrefix,
            $expandedGlyph ?? $this->expandedGlyph,
            $collapsedGlyph ?? $this->collapsedGlyph,
            $leafGlyph ?? $this->leafGlyph,
            $unfocusedSelection ?? $this->unfocusedSelection,
        );
    }

    public function subscriptions(): ?\SugarCraft\Core\Subscriptions
    {
        return null;
    }
}
