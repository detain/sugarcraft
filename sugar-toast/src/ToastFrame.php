<?php

declare(strict_types=1);

namespace SugarCraft\Toast;

use SugarCraft\Core\Util\Width;

/**
 * A rendered frame: the exact bytes {@see Toast::view()} painted, plus the
 * geometry that produced them.
 *
 * Two findings converge here. 001: hit-testing used to RECOMPUTE the layout
 * from the caller's arguments, so a host that painted over a 120x40 frame and
 * then asked about the default 80x24 one got rectangles describing a screen
 * nobody was looking at — silently. A frame object makes "the frame you
 * rendered" a value that can be carried, matched, and hit-tested honestly.
 * 026: hosts (candy-code's renderer, sugar-dashboard's adapter) re-parsed the
 * composed ANSI with explode/trim to find the box. That dance has a door
 * here now: {@see boxLines()} crops the box rectangle out of the composed
 * bytes cell-exact and {@see pasteInto()} splices it into a raw string
 * frame; {@see boxRows()} hands back the full padded viewport.
 *
 * Immutable value object — built by {@see Toast::frame()} only, never by
 * hand, so its bytes and rects can never disagree with a real render.
 */
final class ToastFrame
{
    /**
     * @param list<array{action:Action,alert:Alert,alertIndex:int,actionIndex:int,row:int,col:int,width:int,fold:int}> $rects
     */
    public function __construct(
        /** Column of the top-most (newest, paint-order last) box's top-left cell. */
        public readonly int $x,
        /** Row of the top-most box's top-left cell. */
        public readonly int $y,
        /** The composited frame — byte-identical to what view() returned. */
        public readonly string $rows,
        /** Hit-test rectangles of every painted action button, queue order. */
        public readonly array $rects = [],
        /**
         * Bounding rectangle of EVERY painted box (a stack spans more than
         * the newest box). null on a hand-built frame, which cannot be
         * re-placed — the geometry is only trustworthy from Toast::frame().
         *
         * @var array{x:int,y:int,width:int,height:int}|null
         */
        public readonly ?array $bounds = null,
    ) {
    }

    /**
     * The composed frame as a list of FULL PADDED VIEWPORT rows — one line
     * per viewport row, background and blank padding included, without the
     * trailing-newline artifact. It never was the box rectangle: a stack
     * shorter than the viewport pads the tail with blanks. The box
     * rectangle alone is {@see boxLines()}; this door stays as the raw
     * frame-as-lines view for existing callers.
     *
     * @return list<string>
     */
    public function boxRows(): array
    {
        $body = \str_ends_with($this->rows, "\n") ? \substr($this->rows, 0, -1) : $this->rows;
        return \explode("\n", $body);
    }

    /**
     * The box rows alone: every row of the bounding {@see $bounds}, cropped
     * cell-exact out of the composed frame, background stripped — the door
     * hosts wanted when boxRows() hands back the padded viewport. A stack
     * spanning several boxes gets their shared bounding rectangle.
     *
     * Self-containment law (sugar-toast-016): every row is paintable on its
     * own. A row that carries SGR ENDS in a reset, so a host pasting it
     * anywhere cannot leak the box's style past its last cell; a row the
     * render left unpainted comes back bare — no reset noise on plain bytes.
     *
     * @return list<string> exactly bounds['height'] rows
     *
     * @throws \LogicException on a frame not produced by Toast::frame()
     */
    public function boxLines(): array
    {
        $out = [];
        foreach ($this->cropToBounds() as $line) {
            $out[] = (\str_contains($line, "\x1b") && !\str_ends_with($line, "\x1b[0m"))
                ? $line . "\x1b[0m"
                : $line;
        }
        return $out;
    }

    /**
     * Cell-exact crop of the bounding rectangle out of the viewport rows —
     * the math placeAt() was the only door for; no reset is appended here,
     * so placeAt() keeps its exact bytes and boxLines() owns the
     * self-containment law.
     *
     * @return list<string>
     *
     * @throws \LogicException on a frame not produced by Toast::frame()
     */
    private function cropToBounds(): array
    {
        if ($this->bounds === null) {
            throw new \LogicException('the box crop needs a frame produced by Toast::frame(): its box bounds are unknown');
        }
        ['x' => $bx, 'y' => $by, 'width' => $bw, 'height' => $bh] = $this->bounds;
        $lines = $this->boxRows();
        $cropped = [];
        for ($r = $by; $r < $by + $bh; $r++) {
            $cropped[] = Width::takeAnsi(Width::dropAnsi($lines[$r] ?? '', $bx), $bw);
        }
        return $cropped;
    }

    /**
     * Absolute frame cells of every painted action button — the same
     * structure {@see actionAt()} walks.
     *
     * @return list<array{action:Action,alert:Alert,alertIndex:int,actionIndex:int,row:int,col:int,width:int,fold:int}>
     */
    public function actionRects(): array
    {
        return $this->rects;
    }

    /**
     * Which Action (if any) covers frame position ($col, $row)? Where boxes
     * share rows, the top-most (newest) one wins — walking in reverse paint
     * order, because a later box is composited OVER an earlier one and a
     * button hidden beneath it must never fire.
     */
    public function actionAt(int $col, int $row): ?Action
    {
        foreach (\array_reverse($this->rects) as $rect) {
            if (($rect['fold'] ?? 0) === 0 && $rect['row'] === $row && $col >= $rect['col'] && $col < $rect['col'] + $rect['width']) {
                return $rect['action'];
            }
        }
        return null;
    }

    /**
     * Re-anchor the painted boxes at a host-chosen cell: the inset door the
     * nine anchors cannot express (candy-code wants a top-right box inset
     * from the screen edge, and hand-pasted rows with a re-derived x).
     *
     * Returns a frame whose rows are ONLY the bounding rectangle of the
     * boxes — background stripped, cell-exact cut through the ANSI — with
     * x/y/bounds and every hit rect translated so ($col, $row) is where the
     * rectangle's top-left cell now lives. Pasting boxLines() at ($col,
     * $row) — or calling pasteInto($frame, $col, $row) — reproduces the
     * composited box; placeAt(bounds x, bounds y) reproduces it in place.
     *
     * @throws \LogicException on a frame not produced by Toast::frame()
     */
    public function placeAt(int $col, int $row): self
    {
        if ($this->bounds === null) {
            throw new \LogicException('placeAt() needs a frame produced by Toast::frame(): its box bounds are unknown');
        }
        ['x' => $bx, 'y' => $by, 'width' => $bw, 'height' => $bh] = $this->bounds;
        $cropped = $this->cropToBounds();
        $dx = $col - $bx;
        $dy = $row - $by;
        $rects = [];
        foreach ($this->rects as $rect) {
            $rect['col'] += $dx;
            $rect['row'] += $dy;
            $rects[] = $rect;
        }
        return new self(
            $this->x + $dx,
            $this->y + $dy,
            \implode("\n", $cropped) . "\n",
            $rects,
            ['x' => $col, 'y' => $row, 'width' => $bw, 'height' => $bh],
        );
    }

    /**
     * Splice the box rows into a host's raw string frame at cell ($col,
     * $row) — the last mile placeAt() stopped short of (sugar-toast-013).
     * Hosts whose surface is a multi-line string were hand-rolling explode,
     * rtrim, a per-row reset sandwich and Width doors around the final
     * paste; that loop now lives here, cell-exact.
     *
     * Each pasted row is `left + padding + \x1b[0m + box row + \x1b[0m +
     * right`: the leading reset closes whatever style the frame left open
     * before the seam, and boxLines()' self-containment law closes the box
     * itself, so neither surface's style bleeds across the paste. The frame
     * row's left half is taken to $col; a wide glyph straddling the seam
     * steps back a cell and the gap is padded, so the box never shifts past
     * $col. Box rows falling below the frame's last line are not painted —
     * the frame keeps its line count, and a trailing newline is a line
     * terminator, not a phantom row: it round-trips untouched.
     *
     * @throws \InvalidArgumentException when $col or $row is negative
     * @throws \LogicException on a frame not produced by Toast::frame()
     */
    public function pasteInto(string $frame, int $col, int $row): string
    {
        if ($col < 0 || $row < 0) {
            throw new \InvalidArgumentException('pasteInto() needs non-negative $col/$row, got ' . $col . '/' . $row);
        }
        $box = $this->boxLines();
        $endsWithNewline = \str_ends_with($frame, "\n");
        $lines = \explode("\n", $endsWithNewline ? \substr($frame, 0, -1) : $frame);
        foreach ($box as $i => $line) {
            $at = $row + $i;
            if ($at >= \count($lines)) {
                break;
            }
            $boxWidth = Width::string($line);
            $left = Width::takeAnsi($lines[$at], $col);
            $leftWidth = Width::string($left);
            if ($leftWidth > $col) {
                // takeAnsi() keeps a wide grapheme whole, so it can overshoot
                // the seam; step back a cell and pad the gap instead of
                // shifting the box right.
                $left = Width::takeAnsi($lines[$at], $col - 1);
                $leftWidth = Width::string($left);
            }
            $lines[$at] = $left
                . \str_repeat(' ', \max(0, $col - $leftWidth))
                . "\x1b[0m" . $line . "\x1b[0m"
                . Width::dropAnsi($lines[$at], $col + $boxWidth);
        }
        return \implode("\n", $lines) . ($endsWithNewline ? "\n" : '');
    }

    /**
     * The activeAlerts() index whose `[+N more]` fold row covers frame
     * position ($col, $row), or null. Fold rects ride actionRects() flagged
     * by a non-zero 'fold' (the hidden-button count) but never answer
     * {@see actionAt()} — hosts invoking the returned Action's callback must
     * not mistake the fold for a button; this is its own door.
     */
    public function foldAt(int $col, int $row): ?int
    {
        foreach (\array_reverse($this->rects) as $rect) {
            if (($rect['fold'] ?? 0) > 0 && $rect['row'] === $row && $col >= $rect['col'] && $col < $rect['col'] + $rect['width']) {
                return $rect['alertIndex'];
            }
        }
        return null;
    }
}
