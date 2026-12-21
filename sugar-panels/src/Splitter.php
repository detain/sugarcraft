<?php

declare(strict_types=1);

namespace SugarCraft\Panels;

use SugarCraft\Core\MouseAction;
use SugarCraft\Core\MouseButton;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\MouseMsg;
use SugarCraft\Core\Util\Ansi;
use SugarCraft\Core\Util\Width;
use SugarCraft\Style\Border;

/**
 * A run of panes split along one axis with draggable dividers.
 *
 * A horizontal splitter lays its panes side by side with vertical dividers
 * (dragged by column); a vertical splitter stacks them with horizontal
 * dividers (dragged by row). The splitter owns each pane's size along its
 * axis and nothing else: {@see node()} builds the layout tree SugarPanels
 * paints, so the dividers are the ordinary spacing-0 separators (or the
 * panes' own frame edges), and divider `i` sits on the last column (row) of
 * pane `i`.
 *
 * That shared seam declines to overwrite a glyph that is already there, so a
 * pane whose text reaches its own edge can leave the boundary with no rule on
 * screen at all. {@see withDivider()} opts into a rule that always paints: the
 * splitter keeps divider `i` on pane `i`'s last column, reserves that column
 * with a one-cell margin, and sets the container's seam rune to the caller's
 * glyph.
 *
 * Drag is TEA-driven: {@see update()} takes the host's mouse messages. A left
 * press on a divider grabs it, motion moves it ({@see withDividerDrag()}),
 * and the release lets go. Each move trades cells between the two panes
 * beside the divider only, and neither may shrink below
 * {@see withMinPaneSize()}.
 *
 * Positions are SCREEN cells: {@see withBounds()} says where the splitter is
 * painted, so a host routes raw mouse coordinates without translating them.
 *
 * Original sugar-panels work (no upstream counterpart in bubbleboxer).
 */
final class Splitter
{
    /**
     * @param list<Node> $panes
     * @param list<int>  $sizes cells per pane along the axis ([] until bounds are known)
     * @param list<int>  $pending sizes asked for by withSizes() before bounds
     *                            were known, fitted when withBounds() arrives
     * @param ?string    $divider glyph of the always-painted rule between the
     *                            panes, as set by withDivider()
     *                            (null = the shared spacing-0 seam)
     */
    private function __construct(
        public readonly string $axis,
        public readonly array $panes,
        public readonly array $sizes = [],
        public readonly int $x = 0,
        public readonly int $y = 0,
        public readonly int $width = 0,
        public readonly int $height = 0,
        public readonly int $minPaneSize = 1,
        public readonly ?int $dragging = null,
        private readonly array $pending = [],
        public readonly ?string $divider = null,
    ) {
    }

    /** Panes side by side; dividers are vertical and drag by column. */
    public static function horizontal(Node ...$panes): self
    {
        return new self(Node::HORIZONTAL, \array_values($panes));
    }

    /** Panes stacked top to bottom; dividers are horizontal and drag by row. */
    public static function vertical(Node ...$panes): self
    {
        return new self(Node::VERTICAL, \array_values($panes));
    }

    /**
     * Axis predicates. The public `$axis` keeps the {@see Node} kind strings
     * as its wire form (hosts read it directly), but the geometry branching
     * below is spelled through these so intent reads and the constants cannot
     * be hand-typo'd at compare sites.
     */
    public function isHorizontal(): bool
    {
        return $this->axis === Node::HORIZONTAL;
    }

    /** Vertical counterpart of {@see isHorizontal()}: panes stack. */
    public function isVertical(): bool
    {
        return $this->axis === Node::VERTICAL;
    }

    /**
     * Replace the panes. Sizes survive when the pane count is unchanged;
     * otherwise the span is shared out again equally.
     */
    public function withPanes(Node ...$panes): self
    {
        $panes = \array_values($panes);
        $same = \count($panes) === \count($this->panes);
        $sizes = $same ? $this->sizes : [];

        return $this->mutate(
            panes: $panes,
            sizes: self::fit($sizes, \count($panes), $this->span(), $this->minPaneSize),
            dragging: null,
            draggingSet: true,
            pending: $same ? $this->pending : [],
        );
    }

    /**
     * Paint a rule of $glyph on every divider, and guarantee it is visible.
     *
     * The default boundary is the layout's own spacing-0 seam, which shares the
     * previous pane's last column and declines to overwrite a glyph already
     * there — so a pane whose text reaches its edge, or a bordered neighbor,
     * leaves that boundary with no rule on screen at all. Manufacturing a 1-cell
     * `Node::leaf('│')` between the panes is the boilerplate that works around
     * it, and it costs the splitter its arithmetic: the extra child is a slot
     * the pane sizes, the divider positions and the drag all have to learn to
     * skip. This door keeps that arithmetic exactly as it is. Divider `i` stays
     * pane `i`'s last column; {@see node()} reserves that column by giving every
     * pane but the last a one-cell trailing margin, and hands the container a
     * border set whose runes are $glyph, which is the seam the renderer already
     * draws there. The rule is therefore painted, grabbable at the column
     * `dividerAt()` names, and worth one cell of the left-hand pane — never a
     * child a `withPanes()` re-fit could mistake for a pane.
     *
     * Passing null takes the rule back out: the seam returns to the container's
     * default rune set and the panes get their reserved column back.
     *
     * A vertical splitter stacks its panes, so its seam reads as a horizontal
     * line — pass '─' (or '-') there rather than a bar.
     *
     * @throws \InvalidArgumentException when $glyph is not exactly one cell
     *         wide: the seam paints one column, and a wider glyph would be
     *         clipped to it while every pane still gave up only one cell.
     */
    public function withDivider(?string $glyph = '│'): self
    {
        if ($glyph !== null) {
            $cells = Width::string(Ansi::strip(Sanitize::painted($glyph)));
            if ($cells !== 1) {
                throw new \InvalidArgumentException("A divider glyph must be exactly one cell wide, got {$cells}");
            }
        }

        return $this->mutate(divider: $glyph, dividerSet: true);
    }

    /**
     * Where the splitter is painted, in screen cells. Existing sizes are
     * rescaled proportionally to the new span (equal shares when none were
     * set), so a terminal resize keeps the split's proportions.
     */
    public function withBounds(int $x, int $y, int $width, int $height): self
    {
        $width  = \max(0, $width);
        $height = \max(0, $height);
        $span   = $this->isHorizontal() ? $width : $height;

        return $this->mutate(
            x: $x,
            y: $y,
            width: $width,
            height: $height,
            sizes: self::fit($this->sizes !== [] ? $this->sizes : $this->pending, \count($this->panes), $span, $this->minPaneSize),
            // A zero span parks the current sizes so a later resize restores
            // the proportions instead of falling back to equal shares.
            pending: $span > 0 ? [] : ($this->sizes !== [] ? $this->sizes : $this->pending),
        );
    }

    /**
     * Set the pane sizes explicitly (cells along the axis). The list is
     * fitted to the span: a short or long total is rescaled, and no pane goes
     * below the minimum while the span can hold every pane at the minimum
     * (under a tight viewport the partition degrades honestly — see
     * {@see fit()} — and {@see minHonored()} reports which regime is live).
     * Called before {@see withBounds()} (no span yet), the list is kept and
     * fitted once bounds arrive, so the call order does not matter.
     *
     * @throws \InvalidArgumentException when a size is negative: the minimum
     *         floor cannot repair it on a span too small to hold every pane,
     *         so it would put dividers on off-screen cells.
     * @throws \InvalidArgumentException when the list length does not match
     *         the pane count: a silent re-share would discard the request.
     */
    public function withSizes(int ...$sizes): self
    {
        $sizes = \array_values($sizes);
        foreach ($sizes as $i => $size) {
            if ($size < 0) {
                throw new \InvalidArgumentException("Pane sizes must not be negative, got {$size} at index {$i}");
            }
        }
        $count = \count($this->panes);
        if (\count($sizes) !== $count) {
            throw new \InvalidArgumentException("withSizes() got " . \count($sizes) . " size(s) for {$count} pane(s)");
        }
        if ($this->span() <= 0) {
            return $this->mutate(pending: $sizes);
        }

        return $this->mutate(sizes: self::fit($sizes, $count, $this->span(), $this->minPaneSize), pending: []);
    }

    /**
     * Smallest size a drag may leave a pane with (clamped to at least 1).
     * Best-effort under a tight viewport: when the span cannot hold every
     * pane at the minimum, {@see fit()} partitions honestly instead (at
     * least one cell per pane that fits), and {@see minHonored()} reports
     * whether the floor currently holds.
     */
    public function withMinPaneSize(int $cells): self
    {
        $min = \max(1, $cells);

        return $this->mutate(minPaneSize: $min, sizes: self::fit($this->sizes, \count($this->panes), $this->span(), $min));
    }

    /**
     * Whether every pane currently sits at or above {@see withMinPaneSize()}.
     * True while no sizes are fitted yet (nothing is being violated); false
     * exactly when a tight viewport or a clamped drag has pushed the
     * partition under the floor.
     */
    public function minHonored(): bool
    {
        if ($this->sizes === []) {
            return true;
        }
        foreach ($this->sizes as $size) {
            if ($size < $this->minPaneSize) {
                return false;
            }
        }

        return true;
    }

    /**
     * Move a divider so it lands on screen column (row, for a vertical
     * splitter) $position.
     *
     * The divider moved is $divider when given, else the one being dragged,
     * else the one nearest $position. Only the two panes beside it change
     * size, and the move clamps so both keep at least the minimum. Without
     * bounds (no span yet) or with a single pane there is nothing to move; a
     * pair of zero-cell panes cannot pay for a move, so the drag declines
     * deterministically (the returned splitter carries identical sizes) and
     * stays recoverable — the next live divider over can still widen them.
     */
    public function withDividerDrag(int $position, ?int $divider = null): self
    {
        $count = \count($this->sizes);
        if ($count < 2) {
            return $this;
        }
        $d = $divider ?? $this->dragging ?? $this->nearestDivider($position);
        if ($d < 0 || $d >= $count - 1) {
            return $this;
        }

        $start = $this->origin();
        for ($i = 0; $i < $d; $i++) {
            $start += $this->sizes[$i];
        }
        $pair = $this->sizes[$d] + $this->sizes[$d + 1];
        $min  = \min($this->minPaneSize, \intdiv($pair, 2));
        $lead = \max($min, \min($pair - $min, $position - $start + 1));

        $sizes = $this->sizes;
        $sizes[$d] = $lead;
        $sizes[$d + 1] = $pair - $lead;

        return $this->mutate(sizes: $sizes);
    }

    /**
     * Which divider sits at screen cell ($col, $row), or null. Divider `i` is
     * the last column (row) of pane `i`, across the splitter's full cross
     * extent.
     */
    public function dividerAt(int $col, int $row): ?int
    {
        if ($col < $this->x || $col >= $this->x + $this->width || $row < $this->y || $row >= $this->y + $this->height) {
            return null;
        }
        $along = $this->isHorizontal() ? $col : $row;
        foreach ($this->dividerPositions() as $i => $position) {
            if ($position === $along) {
                return $i;
            }
        }

        return null;
    }

    /**
     * Screen column (row) of each divider, in order.
     *
     * @return list<int>
     */
    public function dividerPositions(): array
    {
        $out = [];
        $at  = $this->origin();
        $last = \count($this->sizes) - 1;
        foreach ($this->sizes as $i => $size) {
            $at += $size;
            if ($i < $last) {
                $out[] = $at - 1;
            }
        }

        return $out;
    }

    public function isDragging(): bool
    {
        return $this->dragging !== null;
    }

    /**
     * Drive divider drag from mouse messages.
     *
     * A left press on a divider grabs it; left-button motion while grabbed
     * moves it; a release (anywhere) moves it one last time and lets go. A
     * left press off every divider drops any grab left by a lost release, and
     * button-less hover motion never moves a divider. A press off any divider
     * with nothing grabbed, and every other message, leaves the splitter
     * unchanged so the host can route the event onward. No command is ever
     * issued: the new sizes are on the returned splitter. The class carries no
     * sugar-core `Model` contract, so the command slot is annotated honestly
     * dead rather than widened to the TEA `?\Closure` shape the runtime
     * interface pins elsewhere.
     *
     * @return array{0: self, 1: null}
     */
    public function update(Msg $msg): array
    {
        if (!$msg instanceof MouseMsg) {
            return [$this, null];
        }
        $along = $this->isHorizontal() ? $msg->x : $msg->y;

        if ($msg->action === MouseAction::Press && $msg->button === MouseButton::Left) {
            $divider = $this->dividerAt($msg->x, $msg->y);

            if ($divider === null && $this->dragging === null) {
                return [$this, null];
            }

            return [$this->mutate(dragging: $divider, draggingSet: true), null];
        }

        if ($this->dragging === null) {
            return [$this, null];
        }

        if ($msg->action === MouseAction::Motion) {
            if ($msg->button !== MouseButton::Left) {
                return [$this, null];
            }

            return [$this->withDividerDrag($along), null];
        }

        if ($msg->action === MouseAction::Release) {
            return [$this->withDividerDrag($along)->mutate(dragging: null, draggingSet: true), null];
        }

        return [$this, null];
    }

    /**
     * The layout tree for the current sizes: a frameless, spacing-0 container
     * whose panes are weighted by their sizes, so SugarPanels gives each pane
     * exactly its cells when the tree is rendered at the splitter's span. A
     * pane's own flex weight is cleared and its min* along the axis becomes
     * its size, capped by the matching max* so a wider slot cannot re-inflate
     * the pane past its partition (the splitter owns that axis). Before bounds
     * are known the panes are returned unweighted.
     *
     * Node's exact-size door (withWidth()/withHeight(), sp-S04) is available
     * but deliberately not taken here (dated 2026-12-21): a splitter size is
     * a SLOT — it includes the seam column withDivider() reserves through a
     * one-cell pane margin — while an exact claim speaks of the painted box
     * and rides outside the margin. Threading claims would hand every pane
     * with a seam margin one cell more than fit() partitioned, shifting the
     * divider byte for byte; the slot arithmetic stays where the splitter
     * owns it. Pinned by tests/SplitterTest.php (the seam byte rows) and
     * tests/ExactSizeClaimTest.php (the panes carry no claim).
     *
     * With {@see withDivider()} live, every pane but the last also carries a
     * one-cell trailing margin and the container carries a border set built from
     * the rule glyph: those are what make the seam the renderer already draws on
     * a pane's last column land on a free cell and paint the caller's glyph
     * there. Margin and border set are the only additions — the pane weighting
     * and the divider arithmetic are the spacing-0 layout they have always been.
     */
    public function node(): Node
    {
        $panes = $this->panes;
        if ($this->sizes !== []) {
            foreach ($panes as $i => $pane) {
                $pane = $pane->withFlex(0);
                // min*+max*, not withWidth()/withHeight(): sizes are slots,
                // claims are boxes inside the margin — see the node() docblock
                // for the dated why (sp-S04).
                $panes[$i] = $this->isHorizontal()
                    ? $pane->withMinWidth($this->sizes[$i])->withMaxWidth($this->sizes[$i])
                    : $pane->withMinHeight($this->sizes[$i])->withMaxHeight($this->sizes[$i]);
            }
        }
        if ($this->divider !== null) {
            $panes = $this->reserveSeamColumns($panes);
        }
        $node = $this->isHorizontal() ? Node::horizontal(...$panes) : Node::vertical(...$panes);
        $node = $node->withBorder(false)->withSpacing(0);

        return $this->divider === null
            ? $node
            : $node->withBorderStyle(self::seamBorder($this->divider));
    }

    private function span(): int
    {
        return $this->isHorizontal() ? $this->width : $this->height;
    }

    private function origin(): int
    {
        return $this->isHorizontal() ? $this->x : $this->y;
    }

    /**
     * Give every pane but the last a one-cell margin on the side its divider
     * sits on, so the seam column is free and the rule paints. A pane that
     * already carries a margin there keeps it as-is: its seam cell is already
     * empty, and a second cell would be paid for nothing.
     *
     * Margin is the pane's own facet, unlike the flex weight and the axis size
     * bounds the splitter overwrites, so it is composed rather than set — the
     * caller's other three sides survive untouched.
     *
     * @param list<Node> $panes
     * @return list<Node>
     */
    private function reserveSeamColumns(array $panes): array
    {
        $last = \count($panes) - 1;
        $axis = $this->isHorizontal();
        foreach ($panes as $i => $pane) {
            if ($i === $last) {
                break;
            }
            [$top, $right, $bottom, $left] = $pane->margin;
            $trailing = $axis ? $right : $bottom;
            if ($trailing >= 1) {
                continue;
            }
            $panes[$i] = $axis
                ? $pane->withMargin($top, $right + 1, $bottom, $left)
                : $pane->withMargin($top, $right, $bottom + 1, $left);
        }

        return $panes;
    }

    /**
     * A border set all of whose runes are $glyph. Only the seam ever reads it —
     * the container itself stays frameless: the renderer takes a horizontal
     * splitter's vertical rule from `left` and a vertical splitter's horizontal
     * rule from `top`, so filling all eight edge runes covers both axes without
     * the splitter having to know which field the seam will ask for.
     */
    private static function seamBorder(string $glyph): Border
    {
        return new Border($glyph, $glyph, $glyph, $glyph, $glyph, $glyph, $glyph, $glyph);
    }

    private function nearestDivider(int $position): int
    {
        $best = 0;
        $bestDistance = \PHP_INT_MAX;
        foreach ($this->dividerPositions() as $i => $at) {
            $distance = \abs($at - $position);
            if ($distance < $bestDistance) {
                $best = $i;
                $bestDistance = $distance;
            }
        }

        return $best;
    }

    /**
     * Fit a size list to $count panes summing to $span: proportional rescale
     * of the given sizes (equal shares when there are none or they sum to 0),
     * the rounding remainder on the last pane, each pane floored at $min while
     * the span can hold every pane at $min (cells are taken from the largest
     * panes to pay for the floor).
     *
     * When the span cannot hold every pane at $min, the floor is dropped and
     * the span is partitioned honestly instead: every pane that fits gets at
     * least one cell (shares as equal as whole cells allow), and only the
     * trailing `count - span` panes sit at zero. A zero share then paints and
     * hit-tests as a genuinely absent pane rather than inflating to a
     * weight-one ghost the dividers cannot see.
     *
     * Cost: the proportional pass is O(count); the floor pass donates one
     * cell at a time from the largest pane, each donation an O(count) scan
     * bounded by the total deficit — never the per-cell triple scan the
     * naive max lookup carried.
     *
     * @param list<int> $sizes
     * @return list<int>
     */
    private static function fit(array $sizes, int $count, int $span, int $min): array
    {
        if ($count === 0 || $span <= 0) {
            return [];
        }
        // A wrong-length non-empty request cannot reach fit() through the
        // public API: withSizes() refuses it and withPanes() re-fits on a
        // count change. Empty (or zero-sum) means "no request yet" — equal
        // shares.
        if (\count($sizes) !== $count || \array_sum($sizes) <= 0) {
            $sizes = \array_fill(0, $count, 1);
        }

        if ($min * $count > $span) {
            $honest = [];
            $base   = \intdiv($span, $count);
            $extra  = $span % $count;
            for ($i = 0; $i < $count; $i++) {
                $honest[] = $base + ($i < $extra ? 1 : 0);
            }

            return $honest;
        }

        $total = \array_sum($sizes);

        $out = [];
        $used = 0;
        for ($i = 0; $i < $count - 1; $i++) {
            $share = (int) \floor($sizes[$i] * $span / $total);
            $out[] = $share;
            $used += $share;
        }
        $out[] = $span - $used;

        foreach ($out as $i => $size) {
            while ($out[$i] < $min) {
                $donor = self::largestIndex($out);
                $out[$donor]--;
                $out[$i]++;
            }
        }

        return $out;
    }

    /**
     * Index of the largest cell — first occurrence on a tie, matching the
     * `array_keys($out, max($out))[0]` lookup it replaces, in a single pass.
     *
     * @param list<int> $out
     */
    private static function largestIndex(array $out): int
    {
        $best = 0;
        $bestSize = \PHP_INT_MIN;
        foreach ($out as $i => $size) {
            if ($size > $bestSize) {
                $best = $i;
                $bestSize = $size;
            }
        }

        return $best;
    }

    /**
     * @param list<Node>|null $panes
     * @param list<int>|null  $sizes
     * @param list<int>|null  $pending
     */
    private function mutate(
        ?array $panes = null,
        ?array $sizes = null,
        ?int $x = null,
        ?int $y = null,
        ?int $width = null,
        ?int $height = null,
        ?int $minPaneSize = null,
        ?int $dragging = null,
        bool $draggingSet = false,
        ?array $pending = null,
        ?string $divider = null,
        bool $dividerSet = false,
    ): self {
        return new self(
            $this->axis,
            $panes ?? $this->panes,
            $sizes ?? $this->sizes,
            $x ?? $this->x,
            $y ?? $this->y,
            $width ?? $this->width,
            $height ?? $this->height,
            $minPaneSize ?? $this->minPaneSize,
            $draggingSet ? $dragging : $this->dragging,
            $pending ?? $this->pending,
            $dividerSet ? $divider : $this->divider,
        );
    }
}
