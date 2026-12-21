<?php

declare(strict_types=1);

namespace SugarCraft\Panels;

use SugarCraft\CellBuffer\Buffer;
use SugarCraft\CellBuffer\Cell;
use SugarCraft\CellBuffer\Diff\DiffEncoder;
use SugarCraft\CellBuffer\Hyperlink;
use SugarCraft\Core\Util\Ansi;
use SugarCraft\Core\Util\Width;
use SugarCraft\Constraints\Constraint\Constraint;
use SugarCraft\Constraints\Direction;
use SugarCraft\Constraints\GreedySolver;
use SugarCraft\Constraints\Region as ConstraintsRegion;
use SugarCraft\Style\Align;
use SugarCraft\Style\Border;
use SugarCraft\Style\Style;
use SugarCraft\Style\VAlign;

/**
 * Box-drawing layout renderer.
 *
 * Builds a tree of {@see Node}s (leaf/horizontal/vertical/noborder) and
 * renders it as ANSI box-drawing characters within a fixed viewport. Borders
 * and styles ride in as sugar-style primitives; content is placed by visible
 * columns (escapes zero-width, wide graphemes two).
 *
 * Design antecedent: treilik/bubbleboxer — SugarPanels is a native PHP
 * project that grew its own flex/solver/diff machinery beyond the original.
 * Biggest divergence (recorded 2026-11): upstream places separator rules
 * between panels and shares edges; we frame every node individually, because
 * border presets, titles and margins are per-node properties a shared edge
 * cannot express (see README *Border Characters*).
 *
 * @see https://github.com/treilik/bubbleboxer
 */
final class SugarPanels
{
    /**
     * Per-cell zero-width budget, in bytes: combining-mark accumulation on an
     * already-placed base cell, and the pre-base carry buffer, are each clipped
     * to this size (fail-soft — marks past the budget are dropped). Legitimate
     * grapheme clusters sit far below it; the cap exists so hostile content
     * cannot grow a single grid cell (and therefore the rendered frame) without
     * bound.
     */
    private const MAX_CARRY = 100;

    /**
     * Byte budget for escape sequences awaiting their grapheme inside
     * {@see visualCells()} (and the line's trailing escape run). Whole
     * sequences past the budget are dropped (fail-soft) so an escape flood
     * cannot grow one cell's payload without bound; sized to keep legitimate
     * OSC-8 hyperlink sequences intact.
     */
    private const MAX_PENDING_ESCAPES = 8192;

    /**
     * String Terminator (ECMA-48 8.5.78, `ESC \`): the pair that closes an
     * OSC / DCS / SOS / PM / APC string run.
     *
     * {@see escapeAt()} emits it to close a run its input left open — the
     * string-sequence counterpart of the SGR reset floor described in
     * {@see placeLine()}.
     */
    private const STRING_TERMINATOR = "\x1b\\";

    /**
     * Absolute cursor home (CUP to row 1, column 1) prefixed to every frame with
     * at least one column. A zero-width render is the degenerate case: its rows
     * are empty strings joined by bare newlines, with no protocol at all (pinned
     * in EdgeCaseTest and FrameProtocolTest).
     *
     * A frame is only replayable if the terminal knows where it starts. Diff
     * ops address cells absolutely but carry no positioning before their first
     * change — a delta then painted wherever the previous frame happened to
     * leave the cursor, which is how one 'A' plus one 'B' came to read 'AB'.
     * Homing each frame makes full repaints and deltas land on the same origin
     * regardless of cursor history.
     */
    private const HOME = "\x1b[H";

    /**
     * Fixed home anchor {@see DiffEncoder::encode()} opens every encoded stream
     * with (sugar-cellbuffer guarantees it as the documented prologue). A
     * panels delta homes once with {@see self::HOME}; the encoder prologue is a
     * second anchor over the same origin, so the diff path peels it (see
     * {@see render()}) and the wire carries one home token per frame.
     */
    private const ENCODER_HOME = "\x1b[1;1H";

    /**
     * Erase-in-display, prefixed to a full frame only when the viewport
     * RESIZED. Cells outside the new viewport are never visited by the new
     * frame, so without an erase the old frame's glyphs sit on screen as
     * ghosts (a shrink leaves stale columns and rows behind).
     */
    private const ERASE = "\x1b[2J";

    /**
     * Largest viewport side this renderer will paint, in cells.
     *
     * A viewport size is HOST input — a winsize ioctl, a tmux resize, a value
     * parsed off a terminal report — not the host's intent. Every cell is a
     * PHP array slot retained for the whole render, so an unbounded size meant
     * one bogus event could allocate more memory than the host had. Real
     * terminals are nowhere near 4096 cells wide, so the ceiling never bites
     * legitimately; it exists to make the failure loud instead of fatal.
     *
     * Documented in README.md ("Input ranges"); pinned against the prose in
     * ReadmeSnippetsTest so the two cannot drift apart.
     */
    public const MAX_VIEWPORT_DIMENSION = 4096;

    /**
     * Largest total area this renderer will paint, in cells.
     *
     * The per-side ceiling alone is not enough: 4096x4096 is 16.7 million
     * cells. The area budget is what actually bounds the allocation.
     */
    public const MAX_VIEWPORT_CELLS = 1_000_000;

    /**
     * Per-Style SGR-prefix cache, keyed by the Style OBJECT via a WeakMap.
     *
     * A WeakMap ties each entry's lifetime to its Style: when a style is GC'd,
     * its entry is evicted automatically. This replaces the previous
     * spl_object_id keying, which had a latent correctness bug — PHP reuses an
     * object id immediately after the object dies, so a later, DIFFERENT style
     * allocated into that same id slot would alias the dead style's stale prefix
     * and render with the wrong color/attributes. The old int-keyed array also
     * never evicted, growing unbounded on a long-lived instance. Keying by the
     * object identity fixes both without changing a single rendered byte.
     *
     * @var \WeakMap<Style, string>
     */
    private \WeakMap $sgrPrefixCache;

    /** @var Buffer|null Lazily-built previous frame buffer for diff-based emission */
    private ?Buffer $previousFrame = null;

    /** @var list<list<string>>|null Previous frame's cell grid, kept so the diff buffer can be built lazily on frame 2 */
    private ?array $previousCells = null;

    /** @var list<Cell>|null The previous buffer's cells, patched in place by a dirty-leaf frame */
    private ?array $previousCellList = null;

    /** @var list<array<string, mixed>>|null Previous frame's display list (layout ops in paint order) */
    private ?array $previousOps = null;

    /** @var array<int, array{under: list<string>, drawn: bool}> Previous frame's divider records by op index */
    private array $previousDividers = [];

    /**
     * Whether the previous display list may be repainted leaf by leaf (see
     * dirtySafe()); null until a same-structure frame first asks. A fresh
     * instance per frame, or a layout that changes every frame (a Splitter
     * drag), never reaches the dirty path, so it never pays for the check.
     */
    private ?bool $previousSafe = null;

    /** Leaves painted by the last render() (see paintedLeaves()) */
    private int $paintedLeaves = 0;

    /** @var int|null Previous render width for resize detection */
    private ?int $prevWidth = null;

    /** @var int|null Previous render height for resize detection */
    private ?int $prevHeight = null;

    /**
     * sugar-constraints's constraint solver in sugar-panels parity mode. The flex
     * distribution (fixed siblings take their natural size, flex children share
     * the leftover by weight) is exactly what sugar-constraints's GreedySolver models;
     * {@see GreedySolver::compat()} flips its three divergent axes (round-split,
     * remainder-to-last, non-truncating overflow) so it reproduces
     * {@see distributeFlex()} byte-for-byte. Immutable + stateless → shared.
     */
    private readonly GreedySolver $flexSolver;
    /**
     * The cached default solver {@see distribute()} derives its min-share instance
     * from. The reserve frame ($spacing, $borderPad) is per-call input, so the
     * configured solver cannot itself be one shared instance — but
     * {@see GreedySolver::new()} is a pure default factory, so the base is cached
     * once and withMinShare() is derived off it per call. Same law as
     * $flexSolver: immutable + stateless → shared.
     */
    private readonly GreedySolver $distributeBase;

    /**
     * Create a new SugarPanels instance — the canonical door (mirrors the house
     * `::new()` convention; Node's kinds instead mirror upstream constructor
     * names). It is sugar over the identical
     * public constructor below; both are documented at {@see self::__construct()}.
     */
    public static function new(): self
    {
        return new self();
    }

    /**
     * Create a new SugarPanels instance.
     *
     * The canonical door is {@see self::new()}; this public constructor is the
     * SAME object reached directly. Both stay open on purpose: a SugarPanels is
     * a STATEFUL per-session renderer (it remembers the previous frame so the
     * next can diff against it), so a host that treats "one render session" as a
     * unit constructs exactly one — and `new` is the honest spelling of that,
     * not a footgun. `::new()` mirrors the factory house convention (Node and the
     * rest of the fleet); it is sugar over the identical call, not a second
     * lifecycle. No hidden state escapes either door: they share one constructor
     * body.
     */
    public function __construct()
    {
        $this->sgrPrefixCache = new \WeakMap();
        $this->flexSolver = GreedySolver::compat();
        $this->distributeBase = GreedySolver::new();
    }

    // -------------------------------------------------------------------------
    // Node factory helpers — sugar over the Node::leaf()/horizontal()/vertical()
    // statics, which remain the canonical constructors: the node tree is never
    // renderer-dependent, and both spellings build identical nodes.
    // -------------------------------------------------------------------------

    /** A leaf of text, or of pre-built cells (see {@see Node::leaf()}). */
    public function leaf(string|Buffer $content = ''): Node
    {
        return Node::leaf($content);
    }

    public function horizontal(Node ...$children): Node
    {
        return Node::horizontal(...$children);
    }

    public function vertical(Node ...$children): Node
    {
        return Node::vertical(...$children);
    }

    public function noBorder(Node $child): Node
    {
        return Node::noBorder($child);
    }

    // -------------------------------------------------------------------------
    // Rendering
    // -------------------------------------------------------------------------

    /**
     * Render a layout node tree into a string within the given viewport.
     *
     * On the first render (or after a resize), emits the full buffer.
     * On subsequent renders with the same dimensions, emits only the
     * delta via Buffer::diff() + DiffEncoder for reduced SSH bandwidth.
     *
     * FRAME PROTOCOL — every frame with at least one column is self-positioning:
     * it opens with
     * an absolute cursor home (ESC [ H), so a full frame and a delta both paint
     * from row 1 column 1 of the viewport no matter where the previous frame
     * left the cursor. Diff ops address cells absolutely, and the encoder's own
     * home prologue is peeled on the diff path (see {@see self::ENCODER_HOME})
     * so a frame carries exactly one home token. Without the home a delta would
     * land wherever the last frame happened to stop. A full frame that follows a
     * RESIZE additionally opens with erase-in-display (ESC [ 2J): cells that the
     * new viewport cannot reach are never visited by the new frame, and would
     * otherwise keep the old frame's glyphs on screen. The erase is emitted only
     * on a resize — never for a first frame, a zero-area frame or a delta — so a
     * host is never surprised by a wipe it did not cause.
     *
     * Because a delta only carries changed cells, the sequence is opaque to text
     * extraction: capture a full frame (first render, after {@see
     * resetPreviousFrame()}, or after any resize) when a screen reader, clipboard
     * or log needs readable text rather than a cell patch. One instance therefore
     * owns one output region: its frames are deltas against what it last painted
     * there, so interleaving two renderers into one stream — or writing other
     * output between frames — merges the renderings on screen.
     *
     * A zero-area frame (either dimension 0) always paints in full and is never
     * retained as diff state: it has no cell grid a buffer could represent, so
     * recording it would make the next same-size render crash. A host that
     * collapses a pane to zero lines and back therefore gets a full repaint,
     * which is exactly what the terminal needs after being off-screen.
     *
     * @param Node $root   Layout node tree
     * @param int  $width  Viewport width in cells (0 allowed → empty rows; negative rejected)
     * @param int  $height Viewport height in lines (0 allowed → ''; negative rejected)
     * @return string      Rendered layout with box-drawing characters
     *
     * @throws \InvalidArgumentException If a viewport dimension is negative,
     *                                  or exceeds MAX_VIEWPORT_DIMENSION per
     *                                  side / MAX_VIEWPORT_CELLS in total.
     */
    public function render(Node $root, int $width, int $height): string
    {
        // Fail loud at the API boundary: without this, a negative
        // dimension leaks array_fill()'s raw ValueError from library internals.
        if ($width < 0 || $height < 0) {
            throw new \InvalidArgumentException(
                "Viewport dimensions must not be negative, got {$width}x{$height}"
            );
        }

        // The upper bound matters for the same reason. A viewport is host
        // input — a winsize read, a tmux report, a resize event — and the
        // whole grid is allocated from it: an unbounded size let one bogus
        // number ask for more memory than the host had (4000x3000 was ~225
        // MiB of cells before a single glyph was painted), and PHP_INT_MAX
        // dimensions used to leak array_fill()'s ValueError instead.
        if ($width > self::MAX_VIEWPORT_DIMENSION
            || $height > self::MAX_VIEWPORT_DIMENSION
            || $width * $height > self::MAX_VIEWPORT_CELLS
        ) {
            throw new \InvalidArgumentException(
                "Viewport {$width}x{$height} exceeds the supported maximum ("
                . self::MAX_VIEWPORT_DIMENSION . " per side, "
                . self::MAX_VIEWPORT_CELLS . ' cells in total)'
            );
        }

        // Layout first, paint second. The layout walk only decides geometry and
        // appends paint ops in the order the cells must be written; nothing it
        // does depends on what is painted, so a same-size frame can compare
        // its display list with the previous one and repaint only the leaves
        // whose paint inputs changed (the full grid, string and buffer used
        // to be rebuilt for every frame).
        $ops = [];
        $this->renderNode($root, 0, 0, $width, $height, $ops);
        $this->paintedLeaves = 0;

        // 2D cell grid: each cell holds one logical character (any byte length).
        // Storing as char-cells avoids byte/multibyte boundary corruption that
        // happens when slicing strings containing UTF-8 box-drawing glyphs.
        $blank = \array_fill(0, $height, \array_fill(0, $width, ' '));

        // A zero-area frame has no cell grid to diff against: sugar-cellbuffer
        // refuses a zero-dimension buffer, so storing this shape as retained
        // state made the NEXT same-size render crash in the cellbuffer's fromGrid guard.
        // Zero area therefore never enters the diff state — it paints empty and
        // leaves the renderer as if it had not been called.
        if ($width === 0 || $height === 0) {
            $this->resetPreviousFrame();

            // Nothing is painted, so nothing needs positioning: a zero-area
            // frame costs no protocol bytes either.
            return self::flatten($blank);
        }

        // 'Had state' and 'the state does not fit this viewport' are different
        // events: only a RESIZE needs the erase. A renderer that was merely
        // reset (or that just painted a zero-area frame) has nothing on screen
        // to clear, and the host's own startup paint must not wipe the terminal.
        $hadState = $this->previousCells !== null;
        $resized = $hadState && ($this->prevWidth !== $width || $this->prevHeight !== $height);

        // First frame (or after a resize): emit the full output and remember the
        // cell GRID. Building the diff buffer here is pure waste for callers that
        // use a fresh SugarPanels per render and never reach the diff path, so it
        // is deferred to the first subsequent same-dimension render below. The
        // grid — not the flattened string — is the retained state: re-splitting
        // the flat string cannot recover cell boundaries once multi-byte glyphs
        // and escape-prefixed cells have been concatenated.
        if (!$hadState || $resized) {
            $cells = $blank;
            $dividers = $this->paintAll($ops, $cells);
            $this->retain($cells, $ops, $dividers, $width, $height);
            $this->previousFrame = null;
            $this->previousCellList = null;

            // A resize retires cells that the new frame cannot reach: their old
            // glyphs would otherwise sit on screen permanently.
            return ($resized ? self::ERASE : '') . self::HOME . self::flatten($cells);
        }

        // Subsequent frames with same dimensions. The early return above makes
        // previousCells non-null on every path that reaches here (it is set
        // together with $hadState and cleared only with it), but a
        // null-narrowing static analysis cannot follow — the assert states the
        // invariant the runtime already guarantees.
        \assert($this->previousCells !== null);

        // Skipping unchanged cells is only honest while the grid and the screen
        // agree, and they do: a string run the input left unterminated reaches
        // the wire CLOSED with ST (see escapeAt), so no byte of this frame was
        // eaten by the emulator's string state. Before that recovery a
        // truncated introducer in one leaf swallowed the rest of its physical
        // row — the border, a neighboring pane — while this cache counted those
        // cells painted, and a same-size delta re-emits only genuinely changed
        // cells, so the ghosts sat there until a resize or a manual
        // resetPreviousFrame() (sugar-panels-009).

        // Materialize the previous buffer lazily (exactly ONCE — cached in
        // $previousFrame): fresh-instance callers never build one.
        if ($this->previousFrame === null || $this->previousCellList === null) {
            $this->previousCellList = $this->cellList($this->previousCells, $width, $height);
            $this->previousFrame = $this->bufferFromGrid($this->previousCells, $width, $height);
        }
        $prev = $this->previousFrame;

        if ($this->previousOps !== null && $this->sameStructure($this->previousOps, $ops)
            && ($this->previousSafe ??= $this->dirtySafe($this->previousOps, $width, $height))) {
            // Same geometry, same frames, same dividers: start from the cells
            // on screen and repaint only the leaves whose inputs changed. The
            // buffer is rebuilt through the same grid->Buffer seam as every
            // other frame; the retained list is patched at exactly the changed
            // cells, which is all the NEXT frame needs from it.
            $cells = $this->previousCells;
            $dividers = $this->previousDividers;
            $changed = $this->paintDirty($this->previousOps, $ops, $cells, $dividers);
            $list = $this->previousCellList;
            foreach ($changed as [$cx, $cy]) {
                $list[$cy * $width + $cx] = $this->cellFor($cells[$cy][$cx]);
            }
            $current = $changed === [] ? $prev : $this->bufferFromGrid($cells, $width, $height);
        } else {
            $cells = $blank;
            $dividers = $this->paintAll($ops, $cells);
            $list = $this->cellList($cells, $width, $height);
            $current = $this->bufferFromGrid($cells, $width, $height);
        }

        $diffOps = $current->diff($prev);
        $this->retain($cells, $ops, $dividers, $width, $height);
        $this->previousFrame = $current;
        $this->previousCellList = $list;

        $delta = DiffEncoder::encodeAll($diffOps);

        // The encoder opens every stream with its own home anchor; this frame
        // already homes with HOME (above). Peel the redundant prologue so a
        // delta carries exactly one positioning token — the diff path exists to
        // save bytes, and double-homing taxes every frame.
        if (\str_starts_with($delta, self::ENCODER_HOME)) {
            $delta = \substr($delta, \strlen(self::ENCODER_HOME));
        }

        return self::HOME . $delta;
    }

    /**
     * How many leaves the last {@see render()} painted.
     *
     * A full frame (first render, after a resize or a reset) paints every
     * leaf, and so does a same-size frame whose layout changed. A same-size
     * frame with the same layout repaints only the leaves whose paint inputs
     * (text, cells, style, frame, scroll offset, focus) changed, so a host can
     * watch this to confirm an idle pane costs nothing per frame.
     */
    public function paintedLeaves(): int
    {
        return $this->paintedLeaves;
    }

    /** @param array<int, array<int, string>> $cells */
    private static function flatten(array $cells): string
    {
        $out = [];
        foreach ($cells as $row) {
            $out[] = \implode('', $row);
        }

        return \implode("\n", $out);
    }

    /**
     * @param array<int, array<int, string>>                      $cells
     * @param list<array<string, mixed>>                          $ops
     * @param array<int, array{under: list<string>, drawn: bool}> $dividers
     */
    private function retain(array $cells, array $ops, array $dividers, int $width, int $height): void
    {
        $structureChanged = $this->previousOps === null || !$this->sameStructure($this->previousOps, $ops);
        // The display list is retained by value: a node is replaced by the
        // fingerprint of what it paints, so the previous frame's nodes (and the
        // styles and buffers they hold) are not kept alive between renders.
        foreach ($ops as $i => $op) {
            if (isset($op['node'])) {
                $ops[$i]['fp'] = $op['t'] === 'leaf' ? $this->leafFingerprint($op['node']) : $this->frameFingerprint($op['node']);
                unset($ops[$i]['node']);
            }
        }
        $this->previousCells = $cells;
        $this->previousOps = $ops;
        $this->previousDividers = $dividers;
        $this->prevWidth = $width;
        $this->prevHeight = $height;
        if ($structureChanged) {
            $this->previousSafe = null;
        }
    }

    /**
     * Paint a whole display list into a blank grid.
     *
     * @param list<array<string, mixed>>     $ops
     * @param array<int, array<int, string>> $cells
     * @return array<int, array{under: list<string>, drawn: bool}> divider records by op index
     */
    private function paintAll(array $ops, array &$cells): array
    {
        $dividers = [];
        foreach ($ops as $i => $op) {
            switch ($op['t']) {
                case 'leaf':
                    $this->paintLeaf($op['node'], $op['x'], $op['y'], $op['w'], $op['h'], $cells, $op['nf']);
                    $this->paintedLeaves++;
                    break;
                case 'frame':
                    $this->drawBorder($op['node'], $op['x'], $op['y'], $op['w'], $op['h'], $cells);
                    break;
                default:
                    $dividers[$i] = $this->paintDivider($op, $cells);
            }
        }

        return $dividers;
    }

    /**
     * Repaint only what changed between two structurally identical display
     * lists, starting from the previous frame's cells.
     *
     * A dirty leaf's region is blanked and repainted (it was blank before the
     * leaf painted it: {@see dirtySafe()} guarantees no earlier op writes into
     * a leaf region). Its cells become "fresh". Then every divider whose span
     * touches a fresh cell is re-decided in display-list order from what its
     * span would hold in a full repaint: the current value of a fresh cell,
     * the recorded pre-divider value of any other. A divider that changes
     * cells marks them fresh too, so an outer divider crossing an inner one is
     * re-decided from the inner one's new result. The outcome is the grid a
     * full repaint would produce, cell for cell.
     *
     * @param list<array<string, mixed>>                          $prevOps
     * @param list<array<string, mixed>>                          $ops
     * @param array<int, array<int, string>>                      $cells
     * @param array<int, array{under: list<string>, drawn: bool}> $dividers
     * @return list<array{int, int}> cells whose content differs from the previous frame
     */
    private function paintDirty(array $prevOps, array $ops, array &$cells, array &$dividers): array
    {
        $width = \count($cells[0] ?? []);
        $fresh = [];
        $orig  = [];

        foreach ($ops as $i => $op) {
            if ($op['t'] !== 'leaf' || $this->fingerprintsEqual($prevOps[$i]['fp'], $this->leafFingerprint($op['node']))) {
                continue;
            }
            $span = $this->opCells($op, $cells);
            foreach ($span as [$cx, $cy]) {
                $k = $cy * $width + $cx;
                $orig[$k] ??= $cells[$cy][$cx];
                $cells[$cy][$cx] = ' ';
            }
            $this->paintLeaf($op['node'], $op['x'], $op['y'], $op['w'], $op['h'], $cells, $op['nf']);
            $this->paintedLeaves++;
            foreach ($span as [$cx, $cy]) {
                $fresh[$cy * $width + $cx] = true;
            }
        }

        if ($fresh === []) {
            return [];
        }

        foreach ($ops as $i => $op) {
            if ($op['t'] !== 'v' && $op['t'] !== 'h') {
                continue;
            }
            $span = $this->opCells($op, $cells);
            $touched = false;
            foreach ($span as [$cx, $cy]) {
                if (isset($fresh[$cy * $width + $cx])) {
                    $touched = true;
                    break;
                }
            }
            if (!$touched) {
                continue;
            }

            $recorded = $dividers[$i]['under'];
            $under = [];
            foreach ($span as $n => [$cx, $cy]) {
                $under[] = isset($fresh[$cy * $width + $cx]) ? $cells[$cy][$cx] : $recorded[$n];
            }
            $drawn = $this->spanIsFree($under);
            $glyph = $this->dividerGlyph($op);
            foreach ($span as $n => [$cx, $cy]) {
                $value = $drawn ? $glyph : $under[$n];
                if ($cells[$cy][$cx] !== $value) {
                    $k = $cy * $width + $cx;
                    $orig[$k] ??= $cells[$cy][$cx];
                    $cells[$cy][$cx] = $value;
                    $fresh[$k] = true;
                }
            }
            $dividers[$i] = ['under' => $under, 'drawn' => $drawn];
        }

        $changed = [];
        foreach ($orig as $k => $before) {
            $cx = $k % $width;
            $cy = \intdiv($k, $width);
            if ($cells[$cy][$cx] !== $before) {
                $changed[] = [$cx, $cy];
            }
        }

        return $changed;
    }

    /**
     * Can this display list be repainted leaf by leaf?
     *
     * The dirty path relies on three facts every ordinary layout has: a leaf's
     * region is blank until the leaf paints it (no earlier op writes there),
     * nothing painted after a leaf overwrites it except the dividers of its
     * ancestors (which {@see paintDirty()} re-decides), and nothing painted
     * after a divider overwrites the divider's span. Flex overflow can break
     * them (a child pushed past its parent's box lands on a sibling); such a
     * frame simply repaints in full.
     *
     * @param list<array<string, mixed>> $ops
     */
    private function dirtySafe(array $ops, int $width, int $height): bool
    {
        // One pass over the grid instead of a test per op pair: a pairwise
        // check made a layout of n leaves cost O(n^2) per structure change.
        // $leafAt maps a cell to the leaf covering it, $frameAt to the last
        // frame whose border crosses it (cells keyed y * width + x).
        $leafAt  = [];
        $frameAt = [];
        foreach ($ops as $i => $op) {
            if ($op['t'] !== 'leaf' && $op['t'] !== 'frame') {
                continue;
            }
            [$x0, $y0, $x1, $y1] = $this->clipRect($op, $width, $height);
            if ($x0 >= $x1 || $y0 >= $y1) {
                continue;
            }
            if ($op['t'] === 'leaf') {
                // Two leaves sharing a cell: the later one paints over the
                // earlier, so neither region is blank before its own paint.
                for ($cy = $y0; $cy < $y1; $cy++) {
                    for ($k = $cy * $width + $x0, $end = $cy * $width + $x1; $k < $end; $k++) {
                        if (isset($leafAt[$k])) {
                            return false;
                        }
                        $leafAt[$k] = $i;
                    }
                }
                continue;
            }
            // A frame writes only its perimeter (and nothing below 2x2).
            if ($op['w'] < 2 || $op['h'] < 2) {
                continue;
            }
            $top    = $op['y'];
            $bottom = $op['y'] + $op['h'] - 1;
            $left   = $op['x'];
            $right  = $op['x'] + $op['w'] - 1;
            foreach ([$top, $bottom] as $cy) {
                if ($cy >= $y0 && $cy < $y1) {
                    for ($cx = $x0; $cx < $x1; $cx++) {
                        $frameAt[$cy * $width + $cx] = $i;
                    }
                }
            }
            foreach ([$left, $right] as $cx) {
                if ($cx >= $x0 && $cx < $x1) {
                    for ($cy = \max($y0, $top + 1), $end = \min($y1, $bottom); $cy < $end; $cy++) {
                        $frameAt[$cy * $width + $cx] = $i;
                    }
                }
            }
        }

        // A frame border crossing a leaf writes into it, whichever comes first.
        foreach ($frameAt as $k => $_) {
            if (isset($leafAt[$k])) {
                return false;
            }
        }

        // A divider must not overwrite a leaf painted after it (that leaf's
        // region would not be blank), and no leaf or frame painted after a
        // divider may overwrite the divider's span.
        foreach ($ops as $i => $op) {
            if ($op['t'] === 'leaf' || $op['t'] === 'frame') {
                continue;
            }
            [$x0, $y0, $x1, $y1] = $this->clipRect($op, $width, $height);
            for ($cy = $y0; $cy < $y1; $cy++) {
                for ($k = $cy * $width + $x0, $end = $cy * $width + $x1; $k < $end; $k++) {
                    if (($leafAt[$k] ?? -1) > $i || ($frameAt[$k] ?? -1) > $i) {
                        return false;
                    }
                }
            }
        }

        return true;
    }

    /**
     * Same op kinds at the same places with the same frames and rules; leaves
     * may differ only in what they paint. $a is a retained list (nodes
     * replaced by fingerprints, see {@see retain()}); $b is a fresh one.
     *
     * @param list<array<string, mixed>> $a
     * @param list<array<string, mixed>> $b
     */
    private function sameStructure(array $a, array $b): bool
    {
        if (\count($a) !== \count($b)) {
            return false;
        }
        foreach ($a as $i => $op) {
            $other = $b[$i];
            if ($op['t'] !== $other['t'] || $op['x'] !== $other['x'] || $op['y'] !== $other['y']
                || $op['w'] !== $other['w'] || $op['h'] !== $other['h']) {
                return false;
            }
            $same = match ($op['t']) {
                'leaf'  => $op['nf'] === $other['nf'],
                'frame' => $this->fingerprintsEqual($op['fp'], $this->frameFingerprint($other['node'])),
                default => $op['glyph'] === $other['glyph'],
            };
            if (!$same) {
                return false;
            }
        }

        return true;
    }

    /**
     * Everything a leaf's paint depends on, by value. The cells buffer is held
     * weakly: once the previous frame's buffer is gone no live buffer can be
     * the same one, so the leaf simply repaints.
     *
     * @return array<string, mixed>
     */
    private function leafFingerprint(Node $node): array
    {
        return [
            'content' => $node->content,
            'cells'   => $node->cells === null ? null : \WeakReference::create($node->cells),
            'padding' => $node->padding,
            'border'  => $node->border,
            'alignH'  => $node->alignH,
            'alignV'  => $node->alignV,
            'scroll'  => $node->scrollOffset,
            'style'   => $this->sgrPrefix($node->style),
        ] + $this->frameFingerprint($node);
    }

    /**
     * Everything a frame's paint depends on, by value.
     *
     * @return array<string, mixed>
     */
    private function frameFingerprint(Node $node): array
    {
        $b = $this->frameBorder($node);

        return [
            'title'  => $node->title,
            'glyphs' => $b->topLeft . "\0" . $b->top . "\0" . $b->topRight . "\0" . $b->left . "\0"
                . $b->right . "\0" . $b->bottomLeft . "\0" . $b->bottom . "\0" . $b->bottomRight,
            'pen'    => $node->focused ? $this->sgrPrefix($node->focusStyle) : '',
        ];
    }

    /**
     * @param array<string, mixed> $a
     * @param array<string, mixed> $b
     */
    private function fingerprintsEqual(array $a, array $b): bool
    {
        foreach ($a as $key => $value) {
            $other = $b[$key];
            if ($value instanceof \WeakReference || $other instanceof \WeakReference) {
                $live = $value instanceof \WeakReference ? $value->get() : null;
                $now  = $other instanceof \WeakReference ? $other->get() : null;
                if ($live === null || $live !== $now) {
                    return false;
                }
                continue;
            }
            if ($value !== $other) {
                return false;
            }
        }

        return true;
    }

    /**
     * Render a node at the given viewport region.
     *
     * @param Node                            $node      Node to render
     * @param int                             $x         Left offset
     * @param int                             $y         Top offset
     * @param int                             $w         Available width
     * @param int                             $h         Available height
     * @param list<array<string, mixed>>      $ops       Display list the region's paint ops append to
     * @param bool                            $noFrames  true inside a noBorder() subtree: no frame or divider paints
     */
    private function renderNode(Node $node, int $x, int $y, int $w, int $h, array &$ops, bool $noFrames = false): void
    {
        if ($w <= 0 || $h <= 0) {
            return;
        }

        // Apply margin as outer inset (shifts the region inward)
        [$mt, $mr, $mb, $ml] = $node->margin;
        $x += $ml;
        $y += $mt;
        $w -= $ml + $mr;
        $h -= $mt + $mb;
        if ($w <= 0 || $h <= 0) {
            return;
        }

        switch ($node->kind) {
            case Node::LEAF:
                $this->renderLeaf($node, $x, $y, $w, $h, $ops, $noFrames);
                break;
            case Node::HORIZONTAL:
                $this->renderHorizontal($node, $x, $y, $w, $h, $ops, $noFrames);
                break;
            case Node::VERTICAL:
                $this->renderVertical($node, $x, $y, $w, $h, $ops, $noFrames);
                break;
            case Node::NOBORDER:
                $this->renderNoBorder($node, $x, $y, $w, $h, $ops);
                break;
        }
    }

    /**
     * Apply a node's own max* to the region it was handed.
     *
     * maxWidth/maxHeight cap the node's TOTAL footprint — frame and padding
     * included — which is the same frame of reference the parent layouts use when
     * they reserve space for a child. The leaf used to clamp its CONTENT box
     * instead, so one setter meant two things: a capped leaf still painted a
     * full-size frame around narrower text, and a vertical stack ignored the
     * width cap entirely.
     *
     * An exact width/height claim (Node::withWidth()/withHeight()) is
     * authoritative over max* on its axis and likewise only ever shrinks the
     * region — so a span too tight to honor the claim clips the painted frame
     * instead of throwing.
     *
     * @return array{0: int, 1: int} The capped [width, height].
     */
    private function capRegion(Node $node, int $w, int $h): array
    {
        if ($node->width > 0) {
            // The claim is authoritative on this axis: it replaces the
            // max* cap, not a tighter second cap stacked under it.
            $w = \min($w, $node->width);
        } elseif ($node->maxWidth > 0 && $node->maxWidth < $w) {
            $w = $node->maxWidth;
        }
        if ($node->height > 0) {
            $h = \min($h, $node->height);
        } elseif ($node->maxHeight > 0 && $node->maxHeight < $h) {
            $h = $node->maxHeight;
        }

        return [$w, $h];
    }

    /**
     * Record a leaf's paint op over its capped region.
     *
     * Layout and paint are separate passes: the layout walk only decides
     * geometry and appends ops, and {@see paintLeaf()} later fills the cells.
     * Keeping the two apart is what lets a same-size frame repaint only the
     * leaves whose paint inputs changed (see {@see paintDirty()}).
     *
     * @param list<array<string, mixed>> $ops
     */
    private function renderLeaf(Node $node, int $x, int $y, int $w, int $h, array &$ops, bool $noFrames = false): void
    {
        // max* caps the node's WHOLE footprint — frame and padding included.
        // That is the same frame of reference the parents use (they hand a leaf
        // a region already capped by max*), and it replaces the older content-box
        // clamp below, which let a capped leaf still paint a full-size frame
        // around narrower text: one setter, two meanings.
        [$w, $h] = $this->capRegion($node, $w, $h);

        $ops[] = ['t' => 'leaf', 'node' => $node, 'x' => $x, 'y' => $y, 'w' => $w, 'h' => $h, 'nf' => $noFrames];
    }

    /**
     * Paint one leaf op into the grid: frame first, then text or cells.
     *
     * @param array<int, array<int, string>> $cells Mutable cell grid (modified in place)
     */
    private function paintLeaf(Node $node, int $x, int $y, int $w, int $h, array &$cells, bool $noFrames): void
    {
        $b = ($node->border && !$noFrames) ? 1 : 0;
        $p = $node->padding;

        $cx = $x + $b;          // content left
        $cy = $y + $b;          // content top
        $cw = $w - $b * 2;      // content width
        $ch = $h - $b * 2;      // content height

        // Draw the frame BEFORE the content-region guards: a bordered
        // box whose region is exactly its border (h=2 or w=2) still has a valid
        // frame to show — returning early here used to blank the whole box.
        // drawBorder itself no-ops below 2x2, so this stays safe at 1-wide/tall.
        // A frameless subtree (inside a noBorder() wrapper) draws none at all.
        if ($b === 1) {
            $this->drawBorder($node, $x, $y, $w, $h, $cells);
        }

        if ($cw <= 0 || $ch <= 0) {
            return;
        }

        // Clamp padding when it would consume the entire content axis. Without
        // this, a tiny viewport with non-zero padding zeroes out the content
        // area and the leaf disappears entirely.
        $padH = ($p * 2 >= $cw) ? \max(0, \intdiv($cw - 1, 2)) : $p;
        $padV = ($p * 2 >= $ch) ? \max(0, \intdiv($ch - 1, 2)) : $p;

        $pcx = $cx + $padH;
        $pcy = $cy + $padV;
        $pcw = $cw - $padH * 2;
        $pch = $ch - $padV * 2;

        if ($pcw <= 0 || $pch <= 0) {
            return;
        }

        if ($node->cells !== null) {
            $this->placeCells($node->cells, $pcx, $pcy, $pcw, $pch, $node->scrollOffset, $cells);

            return;
        }

        $this->renderContent($node->content, $pcx, $pcy, $pcw, $pch, $cells, $node->style, $node->alignH, $node->alignV, $node->scrollOffset);
    }

    /**
     * Render a horizontal (left-to-right) panel layout.
     *
     * Separators between children are drawn whenever spacing === 0 — with or
     * without flex children. In a flex layout the separator lands on the
     * dynamically resolved child boundary, where it overwrites the LAST COLUMN
     * of the previous child: a borderless child loses its final cell there, and
     * a bordered one is skipped entirely because its own right edge already is
     * the divider (painting over it used to shave the corner glyphs off the
     * neighboring frame). Use spacing >= 1 to reserve a visual gap.
     *
     * @param Node                           $node      Node to render
     * @param int                            $x         Left offset
     * @param int                            $y         Top offset
     * @param int                            $w         Available width
     * @param int                            $h         Available height
     * @param list<array<string, mixed>>     $ops       Display list (appended in paint order)
     * @param bool                           $noFrames  true inside a noBorder() subtree: no frame or divider paints
     */
    private function renderHorizontal(Node $node, int $x, int $y, int $w, int $h, array &$ops, bool $noFrames = false): void
    {
        $children = $node->children;
        $n = \count($children);

        [$w, $h] = $this->capRegion($node, $w, $h);

        $b  = ($node->border && !$noFrames) ? 1 : 0;
        $sp = $node->spacing;

        $availableW = $w - $b * 2;
        $availableH = $h - $b * 2;

        // Draw outer border first: before the collapse guards, so a panel whose
        // children area shrinks to zero — and a panel with NO children — still
        // shows its frame. An empty bordered container used to return before the
        // border was reached, so the documented 'still shows its frame' promise
        // only held for children that collapse, never for an empty list.
        if ($b === 1) {
            $ops[] = ['t' => 'frame', 'node' => $node, 'x' => $x, 'y' => $y, 'w' => $w, 'h' => $h];
        }

        if ($n === 0) {
            return;
        }

        if ($availableW <= 0 || $availableH <= 0) {
            return;
        }

        // Flex children grow to fill the leftover after fixed siblings; without
        // any flex child, fall back to distributing width by minWidth weights.
        // An exact width claim wins on this axis in either regime: the claimant
        // enters as a fixed child at Length(claim + margin) — its flex weight
        // (flex regime) or min* weight (legacy fallback) is not consulted —
        // and the unclaimed siblings share what is left.
        $byWeight = !$this->hasFlex($children);
        if (!$byWeight || $this->hasExactWidth($children)) {
            // Single-pass: build bases and flexes arrays together
            $bases = [];
            $flexes = [];
            foreach ($children as $c) {
                $bases[] = $c->totalWidth();
                $flexes[] = $c->width > 0
                    ? 0
                    : ($byWeight ? ($c->minWidth > 0 ? $c->minWidth : 1) : $c->flex);
            }
            $offsets = $this->distributeFlex($availableW, $bases, $flexes, $sp, $b);
        } else {
            $weights = \array_map(fn (Node $c) => $c->minWidth > 0 ? $c->minWidth : 1, $children);
            $offsets = $this->distribute($availableW, $weights, $sp, $b);
        }

        // Render each child. distribute() already bakes the border pad into
        // offsets[0], so don't add $b again here or the children get pushed
        // one cell deeper than the available space and the trailing child
        // ends up with zero size.
        for ($i = 0; $i < $n; $i++) {
            $child = $children[$i];
            $ox = $x + $offsets[$i];
            $ow = $i === $n - 1
                ? $w - $b - $offsets[$i]
                : $offsets[$i + 1] - $offsets[$i] - $sp;
            if ($child->width > 0) {
                // The exact claim pins the box: a slot wider than the claim
                // never re-inflates it. The claim rides the child's TOTAL
                // footprint (claim + margin), the same allowance the max* cap
                // below uses (PB-PANELS-34), and replaces it on this axis.
                $ow = \min($ow, $child->width + $child->marginWidth());
            } elseif ($child->maxWidth > 0) {
                // The cap rides the child's TOTAL claim (maxWidth + margin):
                // renderNode() insets the child's margin from this region
                // before the child's own cap applies, so capping at bare
                // maxWidth charged the margin twice and squeezed margined
                // children below what totalWidth() measures (PB-PANELS-34 in
                // reviews/findings/sugar-panels.md).
                $ow = \min($ow, $child->maxWidth + $child->marginWidth());
            }

            $this->renderNode($child, $ox, $y + $b, $ow, $availableH, $ops, $noFrames);

            // Vertical separator between children, in the previous child's last
            // column when there is no gap to put it in. Skipped for a frameless
            // subtree; inside a painted column the divider itself declines to
            // overwrite whatever is already on screen — see drawVLine().
            if ($i < $n - 1 && $sp === 0 && !$noFrames) {
                $ops[] = ['t' => 'v', 'glyph' => "\x1b[0m" . ($node->borderStyle ?? Border::rounded())->left, 'x' => $x + $offsets[$i + 1] - 1, 'y' => $y + $b, 'w' => 1, 'h' => $availableH];
            }
        }
    }

    /**
     * Render a vertical (top-to-bottom) panel layout.
     *
     * @see renderHorizontal() for the separator law: at spacing 0 the divider
     * overwrites the previous child's LAST ROW, and a neighbor that paints its
     * own bottom edge there is left alone so its frame survives intact.
     *
     * @param Node                           $node      Node to render
     * @param int                            $x         Left offset
     * @param int                            $y         Top offset
     * @param int                            $w         Available width
     * @param int                            $h         Available height
     * @param list<array<string, mixed>>     $ops       Display list (appended in paint order)
     * @param bool                           $noFrames  true inside a noBorder() subtree: no frame or divider paints
     */
    private function renderVertical(Node $node, int $x, int $y, int $w, int $h, array &$ops, bool $noFrames = false): void
    {
        $children = $node->children;
        $n = \count($children);

        [$w, $h] = $this->capRegion($node, $w, $h);

        $b  = ($node->border && !$noFrames) ? 1 : 0;
        $sp = $node->spacing;

        $availableW = $w - $b * 2;
        $availableH = $h - $b * 2;

        // Draw outer border first: before the collapse guards, so a panel whose
        // children area shrinks to zero — and a panel with NO children — still
        // shows its frame (see renderHorizontal()).
        if ($b === 1) {
            $ops[] = ['t' => 'frame', 'node' => $node, 'x' => $x, 'y' => $y, 'w' => $w, 'h' => $h];
        }

        if ($n === 0) {
            return;
        }

        if ($availableW <= 0 || $availableH <= 0) {
            return;
        }

        // Flex children grow to fill the leftover after fixed siblings; without
        // any flex child, fall back to distributing height by minHeight weights
        // (the historical 1/3-style split). An exact height claim wins on this
        // axis in either regime, mirroring renderHorizontal(): the claimant is
        // fixed at Length(claim + margin) and the siblings share the rest.
        $byWeight = !$this->hasFlex($children);
        if (!$byWeight || $this->hasExactHeight($children)) {
            // Single-pass: build bases and flexes arrays together
            $bases = [];
            $flexes = [];
            foreach ($children as $c) {
                $bases[] = $c->totalHeight();
                $flexes[] = $c->height > 0
                    ? 0
                    : ($byWeight ? ($c->minHeight > 0 ? $c->minHeight : 1) : $c->flex);
            }
            $offsets = $this->distributeFlex($availableH, $bases, $flexes, $sp, $b);
        } else {
            $weights = \array_map(fn (Node $c) => $c->minHeight > 0 ? $c->minHeight : 1, $children);
            $offsets = $this->distribute($availableH, $weights, $sp, $b);
        }

        for ($i = 0; $i < $n; $i++) {
            $child = $children[$i];
            $oy = $y + $offsets[$i];
            $oh = $i === $n - 1
                ? $h - $b - $offsets[$i]
                : $offsets[$i + 1] - $offsets[$i] - $sp;
            if ($child->height > 0) {
                // Exact row claim pins the stacked box and replaces max* on
                // this axis (see the horizontal site).
                $oh = \min($oh, $child->height + $child->marginHeight());
            } elseif ($child->maxHeight > 0) {
                // Margin allowance per PB-PANELS-34; see the horizontal site
                // for why the cap rides the child's TOTAL claim.
                $oh = \min($oh, $child->maxHeight + $child->marginHeight());
            }
            // A stacked child is capped on its COLUMNS too. Only the horizontal
            // layout used to honor maxWidth, so the same setter silently meant
            // 'row height' in a vertical stack and 'box width' anywhere else.
            $ow = $availableW;
            if ($child->width > 0) {
                // The width claim pins a stacked box's columns too — the same
                // door maxWidth already threads here, with the same authority.
                $ow = \min($ow, $child->width + $child->marginWidth());
            } elseif ($child->maxWidth > 0) {
                $ow = \min($ow, $child->maxWidth + $child->marginWidth());
            }

            $this->renderNode($child, $x + $b, $oy, $ow, $oh, $ops, $noFrames);

            // Horizontal separator between stacked children, in the previous
            // child's last row — see drawVLine() for why the divider declines to
            // paint over cells that already carry a glyph.
            //
            // It spans the container's FULL inner width ($availableW), not the
            // previous child's (possibly maxWidth-capped) width: the vertical
            // divider between columns already spans the full inner height, so a
            // horizontal seam that stopped at a narrow child read as an
            // unfinished rule (sugar-panels-020). The all-or-nothing
            // spanIsFree() check behind paintDivider()/paintDirty() still
            // declines the whole seam wherever the wider span would run over
            // an occupied cell.
            if ($i < $n - 1 && $sp === 0 && !$noFrames) {
                $ops[] = ['t' => 'h', 'glyph' => "\x1b[0m" . ($node->borderStyle ?? Border::rounded())->top, 'x' => $x + $b, 'y' => $y + $offsets[$i + 1] - 1, 'w' => $availableW, 'h' => 1];
            }
        }
    }

    /**
     * Render the noBorder() wrapper: its subtree is laid out flat.
     *
     * The wrapper used to hand the region straight to its child unchanged, so
     * wrapping a bordered panel in noBorder() produced a byte-identical frame —
     * the documented "children rendered flat without vertical separators"
     * promise did nothing. The child is now rendered with $noFrames, which
     * suppresses every frame and every spacing-0 divider in the subtree.
     */
    private function renderNoBorder(Node $node, int $x, int $y, int $w, int $h, array &$ops): void
    {
        if ($node->children === []) {
            return;
        }
        $this->renderNode($node->children[0], $x, $y, $w, $h, $ops, true);
    }

    // -------------------------------------------------------------------------
    // Content rendering
    // -------------------------------------------------------------------------

    /**
     * Render text content within a content region with word-wrap.
     *
     * @param Style|null  $style   Optional SGR style prefix (fg/bg/attrs from sugar-style)
     * @param Align|null $alignH  Horizontal text alignment
     * @param VAlign|null $alignV Vertical text alignment
     * @param int         $scroll  Wrapped rows skipped from the top; clamped to the last full page
     */
    private function renderContent(string $text, int $x, int $y, int $w, int $h, array &$cells, ?Style $style = null, ?Align $alignH = null, ?VAlign $alignV = null, int $scroll = 0): void
    {
        if ($w <= 0 || $h <= 0) {
            return;
        }

        $wrapped = $this->wordWrap($text, $w);
        // The offset clamps to the last full page: scrolling past the end shows
        // the final rows rather than an empty box a host would have to undo.
        $first = \min($scroll, \max(0, \count($wrapped) - $h));
        $linesToRender = \array_slice($wrapped, $first, $h);
        $numLines = \count($linesToRender);

        // Compute vertical alignment top pad
        $topPad = 0;
        if ($alignV === VAlign::Middle) {
            $topPad = \intdiv($h - $numLines, 2);
        } elseif ($alignV === VAlign::Bottom) {
            $topPad = $h - $numLines;
        }
        $topPad = \max(0, $topPad);

        // Pre-compute the SGR prefix from the style: render a single-space probe and
        // keep ONLY its leading escape runs (the opening SGR), dropping the probed
        // space and the closing reset the probe exists to carry.
        // Cache per Style OBJECT via the WeakMap (see $sgrPrefixCache) so repeated leaves and
        // frames that reuse the same immutable Style skip the probe render, while a freed
        // style's entry is evicted automatically and never aliases a later style.
        $sgrPrefix = $this->sgrPrefix($style);

        foreach ($linesToRender as $lineIdx => $line) {
            $lineY = $y + $topPad + $lineIdx;
            if ($lineY >= \count($cells)) {
                break;
            }

            // Apply horizontal alignment: compute left pad and reduce effective width
            $leftPad = 0;
            $lw = $this->strWidth($line);
            if ($alignH === Align::Center) {
                $leftPad = \intdiv($w - $lw, 2);
            } elseif ($alignH === Align::Right) {
                $leftPad = $w - $lw;
            }
            $leftPad = \max(0, $leftPad);

            // Prepend SGR prefix to styled lines.
            // The pad bound passed to placeLine is the REMAINING width after the
            // alignment shift: padding to the full $w from the shifted origin
            // would write leftPad cells past the region's right edge and erase
            // the already-drawn border.
            $lineToPlace = $sgrPrefix !== '' ? $sgrPrefix . $line : $line;
            $this->placeLine($lineToPlace, $x + $leftPad, $lineY, $w - $leftPad, $cells);
        }
    }

    /**
     * The opening SGR run of a style, cached per Style object (see
     * {@see $sgrPrefixCache}); '' for no style.
     */
    private function sgrPrefix(?Style $style): string
    {
        if ($style === null) {
            return '';
        }
        $cached = $this->sgrPrefixCache[$style] ?? null;
        if ($cached !== null) {
            return $cached;
        }

        return $this->sgrPrefixCache[$style] = $this->openingSgr($style->render(' '));
    }

    /**
     * Place a leaf's pre-built cells into the content box.
     *
     * Each source cell lands at its own column: its pen and hyperlink become
     * the escape bytes riding the glyph (closed again on the same cell, so a
     * cell is self-contained and never bleeds into its neighbor), and a wide
     * cell keeps its blanked continuation slot exactly as text placement does.
     * A wide cell that would straddle the box edge is dropped and its columns
     * padded, never split. Rows past the box are clipped; $scroll skips source
     * rows from the top, clamped to the last full page.
     *
     * @param array<int, array<int, string>> $cells Mutable cell grid (modified in place)
     */
    private function placeCells(Buffer $source, int $x, int $y, int $w, int $h, int $scroll, array &$cells): void
    {
        $rows  = $source->height();
        $cols  = $source->width();
        $first = \min($scroll, \max(0, $rows - $h));
        $last  = \min($rows, $first + $h);

        for ($row = $first; $row < $last; $row++) {
            $ty  = $y + $row - $first;
            $col = 0;
            while ($col < $cols && $col < $w) {
                $cell  = $source->cellAt($col, $row);
                $width = $cell->width();
                if ($width === 0) {
                    // An orphaned continuation (its lead sat left of column 0
                    // or was dropped) shows nothing; keep the slot blank.
                    $this->setChar($x + $col, $ty, ' ', $cells);
                    $col++;
                    continue;
                }
                if ($col + $width > $w) {
                    break;
                }
                $this->setChar($x + $col, $ty, $this->cellPayload($cell), $cells);
                for ($k = 1; $k < $width; $k++) {
                    $this->setChar($x + $col + $k, $ty, '', $cells);
                }
                $col += $width;
            }
            for (; $col < $w; $col++) {
                $this->setChar($x + $col, $ty, ' ', $cells);
            }
        }
    }

    /**
     * One source cell as the grid string the painter stores: pen, link, glyph,
     * then the closers. The glyph passes the same paint boundary text does
     * (with ESC and LF dropped too: inside one cell neither is a separator or a
     * sequence the cell owns), so a hostile rune cannot smuggle control bytes.
     */
    private function cellPayload(Cell $cell): string
    {
        $rune = \str_replace(["\x1b", "\n"], '', Sanitize::painted($cell->rune()));
        if ($rune === '' || $this->strWidth($rune) <= 0) {
            $rune = ' ';
        }
        $style = $cell->style();
        $link  = $cell->link();
        $pen   = $style !== null ? $style->toAnsi() : '';

        return $pen
            . ($link !== null ? $link->toAnsi() : '')
            . $rune
            . ($link !== null ? Hyperlink::CLOSE : '')
            . ($pen !== '' ? "\x1b[0m" : '');
    }

    /**
     * The leading escape runs of a styled render — that is, the opening SGR a
     * style emits before its first visible byte.
     *
     * Used to apply a leaf's Style without paying for the probe character the
     * style was rendered with: Style::render() emits `SGR-open + body + reset`,
     * and only the opening run may be prepended to a content line. Consuming
     * escapes from offset 0 with the same scanner the renderer uses for content
     * (see {@see escapeAt}) keeps the derivation in step with the escape
     * vocabulary of the paint path; the first non-escape byte ends the run.
     */
    private function openingSgr(string $styled): string
    {
        $prefix = '';
        $offset = 0;
        $length = \strlen($styled);

        while ($offset < $length && $styled[$offset] === "\x1b") {
            $escape = $this->escapeAt($styled, $offset);
            if ($escape === null) {
                break;
            }
            $prefix .= $escape;
            $offset += \strlen($escape);
        }

        return $prefix;
    }

    /**
     * Place one (already-wrapped) line into the cell grid, ANSI-aware.
     *
     * The line is split into visible cells — each carrying its leading escape
     * sequences with the visible grapheme they style (escapes are zero-width, so
     * they ride in the same grid cell and never consume a column). Placement and
     * truncation are measured by VISIBLE columns (sugar-core {@see Width}), so a
     * styled span keeps its true width and its escapes survive in order; a wide
     * (CJK/emoji) grapheme occupies its two columns with a blanked continuation
     * cell.
     *
     * Reset safety: a color/attribute left open — whether the source span was
     * unbalanced or a reverse-video span got clipped by the width — is terminated
     * with an SGR reset on the last placed cell, so style never bleeds past the
     * content region into the border or the next row. A string run
     * (OSC/DCS/SOS/PM/APC) whose terminator never arrived gets the same floor
     * from {@see escapeAt()}: it is emitted closed with ST, so the emulator is
     * never left eating the remainder of the physical row.
     *
     * Hostile input: zero-width payload per base cell, the pre-base carry, and
     * the base cell's own payload are byte-capped (see MAX_CARRY); sequences
     * past the budget are dropped fail-soft. Content is otherwise treated as
     * TRUSTED — see the README trust boundary.
     */
    private function placeLine(string $line, int $x, int $y, int $w, array &$cells): void
    {
        ['cells' => $segments, 'trailing' => $trailing] = $this->visualCells($line);

        $col       = 0;
        $lastCol   = -1;
        $carry     = '';      // zero-width graphemes awaiting a base cell
        $marks     = 0;       // zero-width bytes attached to the current base cell
        $styleOpen = false;
        $truncated = false;

        foreach ($segments as $seg) {
            $gw = $this->strWidth($seg);

            // Zero-width grapheme (combining mark / lone joiner): keep it attached
            // to the previous cell, else carry it onto the next visible one. Both
            // paths fail SOFT at the per-cell byte budget: marks past MAX_CARRY are
            // dropped so hostile content can never grow one grid cell without
            // bound. (UAX#29 fuses a mark run into its base's cluster, so the
            // attack arrives as one oversized zero-width segment — hence the
            // segment itself is codepoint-clipped, not merely the counter.)
            if ($gw <= 0) {
                if ($lastCol >= 0) {
                    if ($marks < self::MAX_CARRY) {
                        $keep = $this->clipCodepoints($seg, self::MAX_CARRY - $marks);
                        $this->appendCell($x + $lastCol, $y, $keep, $cells);
                        $marks += \strlen($keep);
                    }
                } else {
                    if (\strlen($carry) < self::MAX_CARRY) {
                        $carry .= $this->clipCodepoints($seg, self::MAX_CARRY - \strlen($carry));
                    }
                }
                $styleOpen = $this->sgrLeavesStyleOpen($seg, $styleOpen);
                continue;
            }

            if ($col + $gw > $w) {
                $truncated = true;
                break;
            }

            // Base-cell payload is also bounded: carry (≤ MAX_CARRY) + a real
            // grapheme cluster (legitimate clusters sit far below the slack).
            $this->setChar($x + $col, $y, $this->clipCodepoints($carry . $seg, self::MAX_CARRY + 64), $cells);
            $carry     = '';
            $marks     = 0;
            $styleOpen = $this->sgrLeavesStyleOpen($seg, $styleOpen);
            $lastCol   = $col;

            // A wide grapheme spans a continuation cell — blank it so the row
            // keeps exactly its visible width and no stale glyph shows through.
            for ($k = 1; $k < $gw; $k++) {
                $this->setChar($x + $col + $k, $y, '', $cells);
            }
            $col += $gw;
        }

        // The line's own trailing escapes (e.g. an SGR reset) ride on the last
        // cell when the whole line fit; if we truncated mid-line they belonged to
        // clipped cells and are dropped (reset safety below still closes the span).
        if (!$truncated && $trailing !== '' && $lastCol >= 0) {
            $this->appendCell($x + $lastCol, $y, $trailing, $cells);
            $styleOpen = $this->sgrLeavesStyleOpen($trailing, $styleOpen);
        }

        if ($styleOpen && $lastCol >= 0) {
            $this->appendCell($x + $lastCol, $y, "\x1b[0m", $cells);
        }

        // Pad the remainder of the region with spaces (overwriting prior content).
        for (; $col < $w; $col++) {
            $this->setChar($x + $col, $y, ' ', $cells);
        }
    }

    /**
     * Split a line into per-cell segments for ANSI-aware placement.
     *
     * Each returned cell is "(zero or more leading escape sequences) + one
     * visible grapheme". Escape sequences trailing the final grapheme (an SGR
     * reset, say) are returned separately so the caller can re-attach them and
     * avoid color bleed.
     *
     * @return array{cells: list<string>, trailing: string}
     */
    private function visualCells(string $line): array
    {
        $cells   = [];
        $pending = '';
        $len     = \strlen($line);
        $i       = 0;

        while ($i < $len) {
            $seq = $this->escapeAt($line, $i);
            if ($seq !== null) {
                // Cap pending-escape accumulation (fail-soft): whole sequences
                // past the budget are dropped until the next grapheme lands,
                // so an escape flood — or one absurdly long sequence — cannot
                // grow a cell's payload without bound. The budget is sized so
                // legitimate OSC-8 hyperlinks pass untouched. Dropped sequences
                // only ever lose styling: width is never affected, and a lost
                // reset leaves the tracker over-open (redundant trailing reset,
                // harmless) rather than under-open (bleed).
                if (\strlen($seq) <= self::MAX_PENDING_ESCAPES
                    && \strlen($pending) + \strlen($seq) <= self::MAX_PENDING_ESCAPES
                ) {
                    $pending .= $seq;
                }
                $i += \strlen($seq);
                continue;
            }
            $g = $this->nextGrapheme($line, $i);
            if ($g === '') {
                $i++; // defensive: never spin on a zero-length read
                continue;
            }
            $cells[] = $pending . $g;
            $pending = '';
            $i += \strlen($g);
        }

        return ['cells' => $cells, 'trailing' => $pending];
    }

    /**
     * If an ANSI escape sequence begins at byte $i, return it; else null.
     *
     * The grammar is a lib-local port of sugar-core's Ansi::strip trio
     * (stripEscape / stripCsi / stripString) so the painter charges exactly the
     * bytes the width oracle removes. Five string-sequence introducers are
     * recognized: OSC (ESC ]) — closed by BEL or ST — plus the DCS (ESC P),
     * SOS (ESC X), PM (ESC ^) and APC (ESC _) family, which run to ST only.
     * A CSI (ESC [ …) closes on a final byte 0x40-0x7e; an ESC mid-run cancels
     * and rescans as a fresh introducer, and CAN/SUB (0x18/0x1a) cancel
     * inclusive (ECMA-48 §5.4). For any other ESC the two-byte form is consumed
     * ONLY when the follower is an ECMA-48 Fe final (0x40-0x5f) — the band the
     * strip oracle implements; any other follower (including Fs finals such as
     * ESC c) leaves a lone ESC so its bytes are read on their own merits and a
     * multi-byte grapheme is never split.
     *
     * A string run that reaches end-of-input without BEL/ST swallows its
     * remainder — the same discard the strip oracle and a real terminal perform,
     * keeping grid, oracle and screen in agreement (pinned, see below) — and is
     * returned CLOSED with {@see self::STRING_TERMINATOR}. That arm is the one
     * place this scanner emits a byte the input did not carry: every other arm
     * returns a substring of $s. It is also the arm that runs to end of input,
     * so the callers' `$i += strlen($seq)` advance simply steps past the end
     * and the scan stops; never charge a returned run's length against an offset
     * into $s.
     */
    private function escapeAt(string $s, int $i): ?string
    {
        if (($s[$i] ?? '') !== "\x1b") {
            return null;
        }
        $next = $s[$i + 1] ?? '';
        $len  = \strlen($s);

        if ($next === '[') {
            $j = $i + 2;
            while ($j < $len) {
                $c = \ord($s[$j]);
                if ($c === 0x1b) {
                    break; // ESC cancels; $j sits ON it so the run excludes it and it rescans fresh
                }
                $j++;
                if ($c >= 0x40 && $c <= 0x7e) {
                    break;
                } // final byte closes the CSI
                if ($c === 0x18 || $c === 0x1a) {
                    break;
                } // CAN/SUB cancel inclusive (ECMA-48 §5.4)
            }
            return \substr($s, $i, $j - $i);
        }
        // String oscillates: OSC (ESC ]) plus the DCS / SOS / PM / APC family,
        // which run to a String Terminator rather than a final byte. Treating
        // them as two-byte escapes painted the payload as text and then ate the
        // real content behind it, so the whole string is consumed as one run.
        if ($next === ']' || $next === 'P' || $next === 'X' || $next === '^' || $next === '_') {
            $j = $i + 2;
            while ($j < $len) {
                $c = \ord($s[$j]);
                if ($c === 0x07 && $next === ']') {
                    return \substr($s, $i, $j + 1 - $i); // BEL closes an OSC (xterm)
                }
                if ($c === 0x1b) {
                    if (($s[$j + 1] ?? '') === '\\') {
                        return \substr($s, $i, $j + 2 - $i); // ST closes the run
                    }
                    return \substr($s, $i, $j - $i); // stray ESC cancels; the ESC rescans fresh
                }
                $j++;
            }
            // Unterminated: the run is swallowed to end of input — the polarity
            // the strip oracle AND a live terminal both implement. The "paint
            // the remainder as text" alternative is broken by construction: the
            // ESC introducer rides in cell 0, so Ansi::strip/Width::string read
            // the whole frame as one open string (0 columns) while the grid
            // claims a cell per payload byte — the exact grid-vs-oracle desync
            // this function exists to avoid. Pinned in AnsiPlacementTest.
            //
            // The swallow is kept; only the emulator's STATE is repaired. These
            // bytes are emitted as the last payload of a cell, and a terminal
            // still in string state eats everything the frame sends after them —
            // the box's own border, the pane to the right — while the grid
            // believes those cells were painted (sugar-panels-009). Closing the
            // run where the input forgot to costs the payload nothing, and ST is
            // itself invisible to the strip oracle (ESC + Fe final), so grid,
            // oracle and screen still agree on every column.
            return \substr($s, $i, $j - $i) . self::STRING_TERMINATOR;
        }

        return ($next !== '' && \ord($next) >= 0x40 && \ord($next) <= 0x5f)
            ? \substr($s, $i, 2) // Fe final: a real two-byte escape
            : "\x1b";             // anything else: a lone ESC
    }

    /** Read one extended grapheme cluster starting at byte $i (intl, with a UTF-8 fallback). */
    private function nextGrapheme(string $s, int $i): string
    {
        static $hasGrapheme = null;
        if ($hasGrapheme === null) {
            $hasGrapheme = \function_exists('grapheme_extract');
        }
        if ($hasGrapheme) {
            $next    = 0;
            $cluster = \grapheme_extract($s, 1, \GRAPHEME_EXTR_COUNT, $i, $next);
            if (\is_string($cluster) && $cluster !== '') {
                return $cluster;
            }
        }
        $b     = \ord($s[$i]);
        $bytes = match (true) {
            ($b & 0x80) === 0    => 1,
            ($b & 0xe0) === 0xc0 => 2,
            ($b & 0xf0) === 0xe0 => 3,
            ($b & 0xf8) === 0xf0 => 4,
            default              => 1,
        };
        return \substr($s, $i, $bytes);
    }

    /**
     * Track SGR open/closed state across the escape sequences in $s, returning
     * whether a style is left open afterwards. ESC[0m / ESC[m close; any other
     * attribute opens. The parameters of extended-color selectors
     * (38/48 ; 5 ; n and 38/48 ; 2 ; r ; g ; b, plus their colon sub-parameter
     * forms 38:5:n / 38:2:cs:r:g:b) are skipped so a color index of
     * 0 isn't mistaken for a reset.
     */
    private function sgrLeavesStyleOpen(string $s, bool $open): bool
    {
        if (\strpos($s, "\x1b[") === false) {
            return $open;
        }
        if (\preg_match_all('/\x1b\[([0-9;:]*)m/', $s, $matches) === 0) {
            return $open;
        }
        foreach ($matches[1] as $params) {
            if ($params === '') {
                $open = false; // ESC[m == reset
                continue;
            }
            // Colon sub-parameter form (ITU T.416 / kitty-style: 38:2:cs:r:g:b)
            // carries one MORE parameter than the semicolon form: the color
            // space sits between the type and the components. Normalize the
            // separators, then skip 5 (truecolor: cs r g b + the extra) or 3
            // (indexed: cs n + the extra) so the walk lands past the color
            // instead of reading a component (or the CS) as a plain SGR code —
            // which is how 38:2:1:255:0:0m used to score as a reset.
            $codes = \explode(';', \str_replace(':', ';', $params));
            for ($k = 0, $n = \count($codes); $k < $n; $k++) {
                $code = (int) $codes[$k];
                if (($code === 38 || $code === 48) && isset($codes[$k + 1])) {
                    $semicolonForm = \strpos($params, ':') === false;
                    $k += $semicolonForm
                        ? (((int) $codes[$k + 1]) === 2 ? 4 : 2)
                        : (((int) $codes[$k + 1]) === 2 ? 5 : 3);
                    $open = true; // a color is being set
                    continue;
                }
                $open = $code !== 0;
            }
        }

        return $open;
    }

    /**
     * Word-wrap text to fit a given column width.
     *
     * @return list<string>
     */
    private function wordWrap(string $text, int $width): array
    {
        if ($width <= 0) {
            return [''];
        }

        $result = [];
        foreach (\explode("\n", $text) as $paragraphLine) {
            // A non-empty line that already fits needs no wrapping — preserve it
            // verbatim. The wrap path below re-joins on the ORIGINAL whitespace
            // runs, so both paths keep interior spacing identical (the join used
            // to collapse runs to single spaces exactly at the fit/overflow
            // boundary — sugar-panels-051); this fast path stays because
            // verbatim is the exact answer for a line that needs no wrapping.
            if ($paragraphLine !== '' && $this->strWidth($paragraphLine) <= $width) {
                $result[] = $paragraphLine;
                continue;
            }
            // One preg_split call for the split (an earlier form ran it twice).
            // PREG_SPLIT_DELIM_CAPTURE re-emits only CAPTURING groups, so the run
            // is grouped: it lands at the odd offsets and a re-wrapped line
            // rejoins with the SAME interior spacing a fitting line keeps
            // verbatim — column alignment in a table, padded key bindings in
            // a hint (sugar-panels-051).
            $split = \preg_split('/(\s+)/', $paragraphLine, -1, \PREG_SPLIT_DELIM_CAPTURE);
            $tokens = $split !== false ? $split : [];
            $current = '';
            $sep = '';

            foreach ($tokens as $i => $token) {
                if (($i & 1) === 1) {
                    $sep = $token; // the run joining this word to the next one
                    continue;
                }
                if ($token === '') {
                    // Empty edge piece: a leading-whitespace line splits to ''
                    // first (its run stays pending in $sep) and a trailing run
                    // ends on ''. Neither is a word to place.
                    continue;
                }
                $word = $token;
                $test = $current === '' ? $word : $current . $sep . $word;
                if ($this->strWidth($test) <= $width) {
                    $current = $test;
                } else {
                    if ($current !== '') {
                        $result[] = $current;
                    }
                    if ($this->strWidth($word) > $width) {
                        // Split oversized word
                        $result = \array_merge($result, $this->splitWord($word, $width));
                    } else {
                        $current = $word;
                    }
                }
            }

            if ($current !== '') {
                $result[] = $current;
            }
        }

        return \count($result) > 0 ? $result : [''];
    }

    /**
     * Break an oversized word into width-sized chunks, ANSI-aware: escape
     * sequences ride with their grapheme and never count toward the width, and
     * each chunk is measured by visible columns (so wide graphemes and styled
     * runs split on real cell boundaries rather than byte offsets).
     *
     * A single grapheme wider than $width (e.g. a 2-column CJK char in a
     * 1-column region) is emitted as its own oversized chunk — a grapheme is
     * atomic and cannot be split — and {@see placeLine} then clips it to the
     * region. {@see wordWrap} is the sole caller and only reaches here with
     * $width >= 1 and a word whose visible width exceeds $width.
     *
     * @return list<string>
     */
    private function splitWord(string $word, int $width): array
    {
        // Sole caller wordWrap() only reaches here with $width >= 1 and a word of
        // visible width > $width, so the tokenization always yields ≥1 segment.
        ['cells' => $segments, 'trailing' => $trailing] = $this->visualCells($word);

        $chunks = [];
        $buf    = '';
        $col    = 0;
        foreach ($segments as $seg) {
            $gw = $this->strWidth($seg);
            if ($buf !== '' && $gw > 0 && $col + $gw > $width) {
                $chunks[] = $buf;
                $buf      = '';
                $col      = 0;
            }
            $buf .= $seg;
            $col += $gw;
        }
        if ($trailing !== '') {
            $buf .= $trailing;
        }
        if ($buf !== '') {
            $chunks[] = $buf;
        }

        return \count($chunks) > 0 ? $chunks : [''];
    }

    // -------------------------------------------------------------------------
    // Border drawing
    // -------------------------------------------------------------------------

    /**
     * The border set a node's frame paints with: the focus set while the node
     * is focused ({@see Border::thick()} unless one was supplied via
     * `withFocusBorderStyle()`), otherwise its own style ({@see
     * Border::rounded()} unless one was supplied via `withBorderStyle()`).
     */
    private function frameBorder(Node $node): Border
    {
        return $node->focused
            ? ($node->focusBorderStyle ?? Border::thick())
            : ($node->borderStyle ?? Border::rounded());
    }

    /**
     * Draw a border using the characters from the given Border object.
     * Uses Border::rounded() as default when $border is null.
     */
    private function drawBorder(Node $node, int $x, int $y, int $w, int $h, array &$cells): void
    {
        if ($w < 2 || $h < 2) {
            return;
        }

        $border = $this->frameBorder($node);
        $title  = $node->title;

        // The focus frame is the node's own frame repainted with the focus
        // border set and pen. Each glyph closes its own pen so the frame cells
        // stay self-contained in the grid (the diff compares cell strings).
        $pen = $node->focused ? $this->sgrPrefix($node->focusStyle) : '';
        $g = static fn (string $glyph): string => $pen === '' ? $glyph : $pen . $glyph . "\x1b[0m";

        // Corners
        $this->setChar($x, $y, $g($border->topLeft), $cells);
        $this->setChar($x + $w - 1, $y, $g($border->topRight), $cells);
        $this->setChar($x, $y + $h - 1, $g($border->bottomLeft), $cells);
        $this->setChar($x + $w - 1, $y + $h - 1, $g($border->bottomRight), $cells);

        // Top/bottom edges
        for ($i = 1; $i < $w - 1; $i++) {
            $this->setChar($x + $i, $y, $g($border->top), $cells);
            $this->setChar($x + $i, $y + $h - 1, $g($border->bottom), $cells);
        }

        // Left/right edges
        for ($j = 1; $j < $h - 1; $j++) {
            $this->setChar($x, $y + $j, $g($border->left), $cells);
            $this->setChar($x + $w - 1, $y + $j, $g($border->right), $cells);
        }

        // Title: overlay on top border row, clipped to available interior width.
        // Only render when there is room for corners + at least 1 title cell ($w >= 4).
        // Uses setChar per grapheme (visualCells/strWidth) to handle wide glyphs, and
        // folds zero-width graphemes exactly like placeLine does (see below) so every
        // painted title cell carries a visible base — the write-unit invariant
        // bufferFromGrid() charges width against.
        if ($title !== '' && $w >= 4) {
            $maxTitleLen = $w - 2; // interior width (cols between corners)
            ['cells' => $segments, 'trailing' => $trailing] = $this->visualCells($title);
            $col       = 0;
            $lastCell  = -1;   // absolute column of the last base cell written, -1 before any
            $carry     = '';   // zero-width graphemes awaiting a base cell
            $marks     = 0;    // zero-width bytes already attached to the current base cell
            $styleOpen = false;
            foreach ($segments as $seg) {
                $gw = $this->strWidth($seg);

                // Zero-width grapheme (orphan combining mark / lone joiner): fold it
                // onto the previous title cell, else carry it onto the next visible
                // base. Writing it on its own would REPLACE a base cell with a glyph
                // that paints no column (or open a zero-width-only cell), so the
                // grid would claim a column the terminal never shows — the same
                // desync placeLine's carry model exists to prevent. Fail SOFT at the
                // per-cell byte budget, matching the content path's MAX_CARRY rule.
                if ($gw <= 0) {
                    if ($lastCell >= 0) {
                        if ($marks < self::MAX_CARRY) {
                            $keep = $this->clipCodepoints($seg, self::MAX_CARRY - $marks);
                            $this->appendCell($lastCell, $y, $keep, $cells);
                            $marks += \strlen($keep);
                        }
                    } else {
                        if (\strlen($carry) < self::MAX_CARRY) {
                            $carry .= $this->clipCodepoints($seg, self::MAX_CARRY - \strlen($carry));
                        }
                    }
                    $styleOpen = $this->sgrLeavesStyleOpen($seg, $styleOpen);
                    continue;
                }

                if ($col + $gw > $maxTitleLen) {
                    break;
                }
                // A title cell is a payload like any other cell: the pending carry is
                // folded in ahead of the base, and a single cluster can still ride with
                // thousands of combining marks. The border row is not exempt from the
                // content path's per-cell byte budget, so clipping keeps one hostile
                // title from inflating a cell without bound.
                $this->setChar($x + 1 + $col, $y, $this->clipCodepoints($carry . $seg, self::MAX_CARRY + 64), $cells);
                $carry     = '';
                $marks     = 0;
                $styleOpen = $this->sgrLeavesStyleOpen($seg, $styleOpen);
                $lastCell  = $x + 1 + $col;
                // Blank continuation cells for wide graphemes
                for ($k = 1; $k < $gw; $k++) {
                    $this->setChar($x + 1 + $col + $k, $y, '', $cells);
                }
                $col += $gw;
            }
            // A truncated title loses its own closing run (it sits in $trailing,
            // past the break), and a title that never closes its SGR would
            // recolor the rest of the border row and every cell after it. The
            // content path closes its spans the same way.
            if ($lastCell >= 0) {
                $openAfterTrailing = $trailing !== '' ? $this->sgrLeavesStyleOpen($trailing, $styleOpen) : $styleOpen;
                if ($openAfterTrailing) {
                    $this->appendCell($lastCell, $y, "\x1b[0m", $cells);
                }
            }
        }
    }

    /**
     * Paint the divider a spacing-0 layout puts between two children: a
     * vertical rule ('v' op) in a horizontal layout, a horizontal rule ('h')
     * in a vertical one.
     *
     * The divider is drawn INTO the last column (row) of the previous child,
     * which is the cell the renderer used to park an auto-reset when that
     * child's line left a style open. Overwriting it silently un-does the
     * safety net, so the divider itself carries the closing sequence: whatever
     * the neighbor was doing, the boundary ends the span.
     *
     * A span with any visible glyph in it stands down as a whole. The earlier
     * rule asked the neighboring NODE whether it was bordered, which only
     * covered the direct child: in a borderless container of bordered panels the
     * divider still ran over the grandchildren's ╮/╯ corners, and a stacked
     * layout's ╰───╯ became a bare dash run. Asking the grid instead of the tree
     * is both cheaper and correct at every depth.
     *
     * The verdict is all-or-nothing because the divider always lands on the
     * previous child's last row or column. Cell-by-cell it cut a rule straight
     * through the padded tail of a neighbor's text line — half a line of ─
     * after the word 'DASHBOARD' — which reads as a rendering defect, not as a
     * separator.
     *
     * Returns what the span held before the divider (in span order) and
     * whether it drew: {@see paintDirty()} re-decides a divider from exactly
     * that record when a repainted leaf changes the cells under it.
     *
     * @param array<string, mixed>           $op
     * @param array<int, array<int, string>> $cells
     * @return array{under: list<string>, drawn: bool}
     */
    private function paintDivider(array $op, array &$cells): array
    {
        $span  = $this->opCells($op, $cells);
        $under = [];
        foreach ($span as [$cx, $cy]) {
            $under[] = $cells[$cy][$cx];
        }
        $drawn = $this->spanIsFree($under);
        if ($drawn) {
            $glyph = $this->dividerGlyph($op);
            foreach ($span as [$cx, $cy]) {
                $cells[$cy][$cx] = $glyph;
            }
        }

        return ['under' => $under, 'drawn' => $drawn];
    }

    /**
     * Is a whole divider span still free?
     *
     * "Free" means no visible glyph: a cell holding only escape bytes (a styling
     * run parked on a space) is empty as far as the screen is concerned, so the
     * divider takes it and brings its reset along.
     *
     * @param list<string> $span
     */
    private function spanIsFree(array $span): bool
    {
        foreach ($span as $cell) {
            if (\trim(Ansi::strip($cell)) !== '') {
                return false;
            }
        }

        return true;
    }

    /**
     * The cell a divider op paints: its glyph carrying the closing reset (the
     * layout walk resolves it from the container's border set).
     *
     * @param array<string, mixed> $op
     */
    private function dividerGlyph(array $op): string
    {
        return $op['glyph'];
    }

    /**
     * The in-grid cells an op's rectangle covers, row-major. Cells off the
     * grid are never painted (setChar drops them), so they take no part in a
     * divider verdict or a dirty repaint either.
     *
     * @param array<string, mixed>           $op
     * @param array<int, array<int, string>> $cells
     * @return list<array{int, int}>
     */
    private function opCells(array $op, array $cells): array
    {
        [$x0, $y0, $x1, $y1] = $this->clipRect($op, \count($cells[0] ?? []), \count($cells));
        $out = [];
        for ($cy = $y0; $cy < $y1; $cy++) {
            for ($cx = $x0; $cx < $x1; $cx++) {
                $out[] = [$cx, $cy];
            }
        }

        return $out;
    }

    /**
     * An op's rectangle clipped to the grid, as [x0, y0, x1, y1) (empty when
     * x0 >= x1 or y0 >= y1).
     *
     * @param array<string, mixed> $op
     * @return array{int, int, int, int}
     */
    private function clipRect(array $op, int $gridW, int $gridH): array
    {
        return [
            \max(0, $op['x']),
            \max(0, $op['y']),
            \min($gridW, $op['x'] + \max(0, $op['w'])),
            \min($gridH, $op['y'] + \max(0, $op['h'])),
        ];
    }

    // -------------------------------------------------------------------------
    // Cell-level operations
    // -------------------------------------------------------------------------

    /**
     * Set a single character at cell ($x, $y) in the grid. The grid is a 2D
     * array where each slot holds one logical character regardless of UTF-8
     * byte length, so writes are O(1) and never split a multibyte glyph.
     */
    private function setChar(int $x, int $y, string $char, array &$cells): void
    {
        if ($y < 0 || $y >= \count($cells)) {
            return;
        }
        if ($x < 0 || $x >= \count($cells[$y])) {
            return;
        }
        $cells[$y][$x] = $char;
    }

    /**
     * Append to the cell at ($x, $y) — the carry/escape/reset legs that grow an
     * already-placed cell rather than replace it. Bounds-checked exactly like
     * {@see setChar}: an out-of-region append is dropped, never materialized as
     * a stray row or column (a raw `$cells[..] .=` on a missing index would
     * create one). That is what lets every caller assume all retained cells sit
     * in-region.
     */
    private function appendCell(int $x, int $y, string $extra, array &$cells): void
    {
        if ($y < 0 || $y >= \count($cells)) {
            return;
        }
        if ($x < 0 || $x >= \count($cells[$y])) {
            return;
        }
        $cells[$y][$x] .= $extra;
    }

    /**
     * Truncate a string to at most $maxBytes at CODEPOINT boundaries.
     *
     * Used by the hostile-input caps: codepoint-level truncation can orphan a
     * combining mark when an adversarial payload is cut mid-cluster — legitimate
     * grapheme clusters sit far below the caps and never reach the cut. Always
     * yields valid UTF-8, so no broken byte ever reaches the terminal.
     */
    private function clipCodepoints(string $s, int $maxBytes): string
    {
        if ($maxBytes <= 0) {
            return '';
        }
        if (\strlen($s) <= $maxBytes) {
            return $s;
        }
        $out = '';
        foreach (\mb_str_split($s, 1, 'UTF-8') as $cp) {
            if (\strlen($out) + \strlen($cp) > $maxBytes) {
                break;
            }
            $out .= $cp;
        }

        return $out;
    }

    // -------------------------------------------------------------------------
    // Width distribution
    // -------------------------------------------------------------------------

    /**
     * Distribute available space across children by weight (the non-flex
     * fallback: children weighted by minWidth/minHeight, defaulting to 1).
     *
     * Delegates the size computation to sugar-constraints's
     * {@see GreedySolver::withMinShare()}, completing the solver deduplication
     * begun in {@see distributeFlex()}.
     * Each child maps to a {@see Constraint::fill()} weighted by its
     * minWidth/minHeight; the min-share floor reproduces distribute()'s bespoke
     * "reserve at least 1 column per not-yet-placed child" sequential clamp that
     * keeps the trailing child from collapsing to 0 in a tight viewport — the
     * fourth quirk the three compat() flags cannot express. The floor's
     * reservation frame is seeded with `$borderPad` ({@see GreedySolver}'s
     * `reserveLead`) and bumped by one `$spacing` per placed child (`reserveGap`),
     * re-creating the old `$used` counter exactly. The equivalence is swept over a
     * grid of viewport sizes and child counts, byte-for-byte, in the suite.
     *
     * @param list<int> $weights
     * @return list<int> Starting offsets for each child
     */
    private function distribute(int $available, array $weights, int $spacing, int $borderPad): array
    {
        $n = \count($weights);
        $contentSpan = $available - $spacing * \max(0, $n - 1);

        // All-zero weights: fall back to equal split (legacy parity, pinned).
        // This is the ONLY consumer of the weight total — the guard is derived
        // from $weights directly (rather than a caller-passed sum that read like
        // general normalization) so its narrow purpose is obvious and a future
        // reader cannot mistake it for dead code: Constraint::fill(0) would map
        // every child to a zero-weight fill and break the byte-for-byte sweep.
        // The min-share floor applies the identical guard internally; doing it
        // here keeps the mapped Fill weights faithful to the pre-migration
        // arithmetic. In practice weights are minWidth/minHeight-derived (>= 1).
        if (\array_sum($weights) === 0) {
            $weights = \array_fill(0, $n, 1);
        }

        // minWidth/minHeight weight → Fill(weight); the floor's round(weight/total
        // * span) proportional split matches distribute()'s per-child share.
        $constraints = [];
        foreach ($weights as $weight) {
            $constraints[] = Constraint::fill($weight);
        }

        // Clamp the solved span to >= 0: when spacing/border exceed the available
        // size the raw content span is negative, and Region rejects a negative
        // width. In that regime the old distribute() clamped every non-last share
        // to 0 (round(weight/total * negativeSpan) <= 0), yielding offsets of
        // borderPad + i*spacing — a span of 0 reproduces exactly those all-zero
        // shares, so the clamp is byte-identical (matches distributeFlex()).
        $regions = $this->distributeBase
            ->withMinShare(1, $spacing, $borderPad)
            ->solve(
                new ConstraintsRegion(0, 0, \max(0, $contentSpan), 1),
                Direction::Horizontal,
                $constraints,
            );

        // Rebuild the starting-offset array the caller expects: offsets[0] is the
        // border pad; each subsequent offset adds the previous child's solved
        // width plus one inter-child gap. regions[i]->width for i < n-1 equals the
        // old distribute()'s share_i; the final child's size is derived by the
        // caller as the remainder, so its solved width is unused.
        $offsets = [$borderPad];
        for ($i = 0; $i < $n - 1; $i++) {
            $offsets[] = $offsets[$i] + $regions[$i]->width + $spacing;
        }

        return $offsets;
    }

    /** @param list<Node> $children */
    private function hasFlex(array $children): bool
    {
        foreach ($children as $c) {
            if ($c->flex > 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether any child carries an exact width claim (see Node::withWidth()).
     * Claims route the layout through distributeFlex() even without flex
     * children, so a claimant is fixed at Length(claim + margin) instead of
     * being re-split by the legacy min* weight fallback.
     *
     * @param list<Node> $children
     */
    private function hasExactWidth(array $children): bool
    {
        foreach ($children as $c) {
            if ($c->width > 0) {
                return true;
            }
        }

        return false;
    }

    /** Vertical counterpart of hasExactWidth() (see Node::withHeight()). */
    private function hasExactHeight(array $children): bool
    {
        foreach ($children as $c) {
            if ($c->height > 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Distribute space when at least one child is flexible. Fixed (non-flex)
     * children take their natural size ($bases, i.e. totalWidth/totalHeight);
     * the leftover is shared among flex children in proportion to their weight,
     * with the last flex child absorbing the rounding remainder so the children
     * sum to exactly the available content span. Returns the same starting-offset
     * shape as {@see distribute()} (the caller derives the final child's size
     * as the remainder, which equals its computed size because the sizes sum
     * exactly).
     *
     * Delegates the actual size computation to sugar-constraints's
     * {@see GreedySolver::compat()}: a
     * fixed child maps to a Length reserving its natural size, a flex child to a
     * Fill weighted by its flex weight. compat() mode makes sugar-constraints's greedy
     * solver reproduce this hand-rolled distribution byte-for-byte — the three
     * axes it flips (round-split, remainder-to-the-last Fill, and NON-truncating
     * overflow so fixed children keep their full base and the layout runs off-grid
     * rather than being shrunk) are precisely sugar-panels's flex semantics. A
     * swept layout grid confirms 0 offset divergences.
     *
     * @param list<int> $bases   natural size per child (ignored for flex children)
     * @param list<int> $flexes  flex weight per child (0 = fixed)
     * @return list<int>
     */
    private function distributeFlex(int $available, array $bases, array $flexes, int $spacing, int $borderPad): array
    {
        $n       = \count($flexes);
        $gaps    = $spacing * \max(0, $n - 1);
        $content = \max(0, $available - $gaps);

        // Fixed → Length(base) (clamped ≥ 0: Length rejects negatives, matching the
        // old max(0, $bases[$i])); flex → Fill(weight). The gaps are excluded from
        // the solved span and re-inserted below, exactly as the old arithmetic did.
        $constraints = [];
        foreach ($flexes as $i => $f) {
            $constraints[] = $f > 0
                ? Constraint::fill($f)
                : Constraint::length(\max(0, $bases[$i]));
        }

        $regions = $this->flexSolver->solve(
            new ConstraintsRegion(0, 0, $content, 1),
            Direction::Horizontal,
            $constraints,
        );

        // Rebuild the starting-offset array the caller expects: offsets[0] is the
        // border pad; each subsequent offset adds the previous child's solved width
        // plus one inter-child gap. The final child's size is derived by the caller
        // as the remainder (w - b - offsets[last]), so its solved width is unused.
        $offsets = [$borderPad];
        for ($i = 0; $i < $n - 1; $i++) {
            $offsets[] = $offsets[$i] + $regions[$i]->width + $spacing;
        }

        return $offsets;
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    /** Visible width — delegates to sugar-core's grapheme/width-aware util. */
    private function strWidth(string $s): int
    {
        return Width::string($s);
    }

    /**
     * Build a Buffer from a rendered cell grid.
     *
     * Each grid slot holds exactly one logical cell: the visible grapheme plus
     * any escape sequences / zero-width carry riding on it. The producer path is
     * placeLine (content) and drawBorder's title loop (border); both fold every
     * zero-width grapheme onto its base cell, so a non-continuation slot always
     * carries at least one visible column. The slot's display width is
     * therefore its VISIBLE width: a wide glyph's slot is 2; its continuation
     * slot is the empty string, width 0 — the pairing Buffer::diff()
     * requires. Every other glyph's slot is 1. All cells carry a null style:
     * style changes still diff correctly because the raw escape bytes ride
     * inside the rune and break cell equality.
     *
     * Re-splitting the flattened output string instead (the previous approach)
     * mis-mapped every wide glyph and every escape-prefixed cell to width 1 at
     * shifted columns, so deltas misplaced or silently dropped styled/wide
     * content.
     *
     * @param list<list<string>> $cells  Grid from render(): one string per cell
     * @param int                $width  Buffer width in cells
     * @param int                $height Buffer height in rows
     */
    private function bufferFromGrid(array $cells, int $width, int $height): Buffer
    {
        return Buffer::fromGrid($width, $height, $this->cellList($cells, $width, $height));
    }

    /**
     * The grid as the row-major Cell list {@see bufferFromGrid()} wraps.
     *
     * @param list<list<string>> $cells
     * @return list<Cell>
     */
    private function cellList(array $cells, int $width, int $height): array
    {
        /** @var list<Cell> $grid */
        $grid = [];
        for ($row = 0; $row < $height; $row++) {
            $line = $cells[$row] ?? [];
            for ($col = 0; $col < $width; $col++) {
                $grid[$row * $width + $col] = $this->cellFor($line[$col] ?? ' ');
            }
        }

        return $grid;
    }

    /**
     * One grid slot as a Cell. '' is a wide-glyph continuation (zero visible
     * columns); every other slot shows at least one column.
     */
    private function cellFor(string $char): Cell
    {
        $cellWidth = $char === '' ? 0 : \max(1, $this->strWidth($char));

        return Cell::new($char, null, null, $cellWidth);
    }

    /**
     * Reset the previous-frame buffer, forcing the next render to emit
     * a full frame (used on window resize or cursor-position-lost events).
     *
     * The next frame carries the cursor home but NO erase: this renderer may own
     * a region rather than the whole screen, and wiping on a manual reset is a
     * surprise the caller did not ask for. Call it when the terminal state is
     * suspect, or to capture a full frame for text extraction (a delta only
     * carries changed cells and is unreadable as text). Calling it before EVERY
     * render is also the region-host recipe: a reset full frame positions
     * relatively once its leading home token is stripped, so a host can prepend
     * its own region-origin move and write the rest verbatim — delta frames
     * address cells absolutely and are full-screen-only (see README
     * *Frame protocol*).
     *
     * The per-Style SGR-prefix cache is deliberately NOT dropped: a cached
     * opening run belongs to a Style object, not to a frame, so it stays valid
     * across a reset — rebuilding it only bought a re-derivation pass.
     */
    public function resetPreviousFrame(): void
    {
        $this->previousFrame = null;
        $this->previousCells = null;
        $this->previousCellList = null;
        $this->previousOps = null;
        $this->previousDividers = [];
        $this->previousSafe = null;
        $this->prevWidth = null;
        $this->prevHeight = null;
    }
}
