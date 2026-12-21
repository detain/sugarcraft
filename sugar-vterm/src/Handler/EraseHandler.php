<?php

declare(strict_types=1);

namespace SugarCraft\Vterm\Handler;

use SugarCraft\Vterm\Buffer\Buffer;
use SugarCraft\Vterm\Cell;
use SugarCraft\Vterm\Cursor\Cursor;
use SugarCraft\Vterm\Sgr\Sgr;

/**
 * Erase / delete / insert handlers — EL, ED, ECH, DCH, ICH.
 *
 * All operations mutate the {@see Buffer} in place (or queue into
 * $pending when non-null). The cursor never moves: erasing leaves it
 * where it was. Erased cells are replaced with a blank cell. When the
 * pen has an explicit background colour, the blank carries that
 * background and default foreground/attributes (BCE — Background Color
 * Erase, VT500 §BCE; always on for DEC models, no ?12 gate — that DEC
 * private mode is the reverse-cursor blink in xterm). The new-row blanks
 * of the line/region scrolls (IL/DL/SU/SD via ScrollHandler) intentionally
 * stay default cells — documented divergence, no known emitter depends on
 * bce-filled scroll rows, kept out of this class so every blank it writes
 * is uniform.
 *
 * When $pending is provided (synchronized-output DEC 2026 mode), all
 * cell writes are appended to the array instead of applied to the
 * buffer, letting ScreenHandler flush them atomically on mode exit.
 */
final class EraseHandler
{
    /**
     * @param list<int> $params
     * @param Sgr|null $sgr Current SGR pen; used to carry forward the
     *   background color when filling erased cells (BCE).
     * @param list<array{row: int, col: int, cell: Cell}>|null $pending
     *   When non-null, mutations are appended here instead of written to buffer.
     */
    public function apply(int $final, array $params, Buffer $buffer, Cursor $cursor, ?Sgr $sgr = null, ?array &$pending = null): void
    {
        $first = $params[0] ?? -1;

        match (chr($final)) {
            'K' => $this->eraseInLine($buffer, $cursor, $first === -1 ? 0 : $first, $sgr, $pending),
            'J' => $this->eraseInDisplay($buffer, $cursor, $first === -1 ? 0 : $first, $sgr, $pending),
            'X' => $this->eraseChars($buffer, $cursor, $first === -1 ? 1 : max(1, $first), $sgr, $pending),
            'P' => $this->deleteChars($buffer, $cursor, $first === -1 ? 1 : max(1, $first), $sgr, $pending),
            '@' => $this->insertChars($buffer, $cursor, $first === -1 ? 1 : max(1, $first), $sgr, $pending),
            default => null,
        };
    }

    /**
     * @param list<array{row: int, col: int, cell: Cell}>|null $pending
     *   Synchronized-output queue; see {@see self::apply()}.
     */
    private function eraseInLine(Buffer $buf, Cursor $cur, int $mode, ?Sgr $sgr, ?array &$pending): void
    {
        if ($cur->row < 0 || $cur->row >= $buf->rows) {
            return;
        }
        match ($mode) {
            0 => $this->fillRow($buf, $cur->row, $cur->col, $buf->cols - 1, $sgr, $pending),
            1 => $this->fillRow($buf, $cur->row, 0, $cur->col, $sgr, $pending),
            2 => $this->fillRow($buf, $cur->row, 0, $buf->cols - 1, $sgr, $pending),
            default => null,
        };
    }

    /**
     * @param list<array{row: int, col: int, cell: Cell}>|null $pending
     *   Synchronized-output queue; see {@see self::apply()}.
     */
    private function eraseInDisplay(Buffer $buf, Cursor $cur, int $mode, ?Sgr $sgr, ?array &$pending): void
    {
        switch ($mode) {
            case 0:
                $this->fillRow($buf, $cur->row, $cur->col, $buf->cols - 1, $sgr, $pending);
                $this->fillBlock($buf, $cur->row + 1, $buf->rows - 1, $sgr, $pending);
                return;
            case 1:
                $this->fillBlock($buf, 0, $cur->row - 1, $sgr, $pending);
                $this->fillRow($buf, $cur->row, 0, $cur->col, $sgr, $pending);
                return;
            case 2:
                $this->fillBlock($buf, 0, $buf->rows - 1, $sgr, $pending);
                return;
            case 3:
                // ED 3 = erase scrollback — no grid effect; the caller
                // (ScreenHandler) drains the Scrollback ring via clear().
                return;
        }
    }

    /**
     * @param list<array{row: int, col: int, cell: Cell}>|null $pending
     *   Synchronized-output queue; see {@see self::apply()}.
     */
    private function eraseChars(Buffer $buf, Cursor $cur, int $count, ?Sgr $sgr, ?array &$pending): void
    {
        $end = min($buf->cols - 1, $cur->col + $count - 1);
        $this->fillRow($buf, $cur->row, $cur->col, $end, $sgr, $pending);
    }

    /**
     * @param list<array{row: int, col: int, cell: Cell}>|null $pending
     *   Synchronized-output queue; see {@see self::apply()}.
     */
    private function deleteChars(Buffer $buf, Cursor $cur, int $count, ?Sgr $sgr, ?array &$pending): void
    {
        if ($cur->row < 0 || $cur->row >= $buf->rows) {
            return;
        }
        // vterm-13 pair-atomic DCH: a cursor sitting on a wide glyph's
        // continuation deletes the WHOLE pair — the start pulls to the base
        // and the shift absorbs the extra column (VT510 "double-width
        // characters are treated as one unit"). A left shift keeps every
        // surviving pair contiguous, so no orphan repair is needed behind it.
        $start = $cur->col;
        $take = 0;
        if ($start > 0 && $buf->cell($cur->row, $start)->continuation) {
            $start--;
            $take = 1;
        }
        $shift = min($count + $take, $buf->cols - $start);
        for ($c = $start; $c + $shift < $buf->cols; $c++) {
            $this->putOrQueue($buf, $cur->row, $c, $buf->cell($cur->row, $c + $shift), $pending);
        }
        $blank = $this->blankCell($sgr);
        if ($pending === null) {
            // The vacated right edge is one uniform run: one fillRect, one
            // dirty-box extension (VT-PERF-003). The left shift above stays
            // per-cell — it moves live cells, so the pair-atomic widening
            // must read them.
            $buf->fillRect($cur->row, $cur->row, $buf->cols - $shift, $buf->cols - 1, $blank);
            return;
        }
        for ($c = $buf->cols - $shift; $c < $buf->cols; $c++) {
            $this->putOrQueue($buf, $cur->row, $c, $blank, $pending);
        }
    }

    /**
     * @param list<array{row: int, col: int, cell: Cell}>|null $pending
     *   Synchronized-output queue; see {@see self::apply()}.
     */
    private function insertChars(Buffer $buf, Cursor $cur, int $count, ?Sgr $sgr, ?array &$pending): void
    {
        if ($cur->row < 0 || $cur->row >= $buf->rows) {
            return;
        }
        // vterm-13 pair-atomic ICH: a cursor on a continuation inserts before
        // the WHOLE pair, and a pair cut by the right edge leaves no orphaned
        // base behind (Buffer::withSize boundary rule, applied to the shift).
        $start = $cur->col;
        if ($start > 0 && $buf->cell($cur->row, $start)->continuation) {
            $start--;
        }
        $shift = min($count, $buf->cols - $start);
        $clipTail = $shift > 0
            && $start + $shift <= $buf->cols - 1
            && $buf->cell($cur->row, $buf->cols - $shift)->continuation
            && !$buf->cell($cur->row, $buf->cols - $shift - 1)->continuation;
        for ($c = $buf->cols - 1; $c >= $start + $shift; $c--) {
            $this->putOrQueue($buf, $cur->row, $c, $buf->cell($cur->row, $c - $shift), $pending);
        }
        if ($clipTail) {
            $this->putOrQueue($buf, $cur->row, $buf->cols - 1, $this->blankCell($sgr), $pending);
        }
        $blank = $this->blankCell($sgr);
        if ($pending === null) {
            // The inserted gap is one uniform run: one fillRect
            // (VT-PERF-003); the right shift above stays per-cell (it moves
            // live cells).
            $buf->fillRect($cur->row, $cur->row, $start, $start + $shift - 1, $blank);
            return;
        }
        for ($c = $start; $c < $start + $shift; $c++) {
            $this->putOrQueue($buf, $cur->row, $c, $blank, $pending);
        }
    }

    /**
     * The BCE blank: a space carrying ONLY the pen's background colour,
     * foreground/attributes default; no background set → plain empty cell.
     * Shared by ED/EL/ECH (fillRow), the DCH/ICH shift gaps, and the
     * wide-partner orphan erase in {@see ScreenHandler::eraseWidePartners()},
     * matching xterm's application of the erase colour to those operations
     * too.
     */
    public function blankCell(?Sgr $sgr): Cell
    {
        return $sgr?->background !== null
            ? new Cell(grapheme: ' ', sgr: Sgr::empty()->withBackground($sgr->background))
            : Cell::empty();
    }

    /**
     * Fill a row range with blank cells using proper BCE (Background Color
     * Erase) semantics: an erased cell inherits ONLY the pen's background
     * colour; foreground and every attribute reset to default. Copying the
     * whole pen — bold/underline/fg included into the blanks — is the
     * classic mis-render the VT500 §BCE / xterm `bce` option warns about
     * ("erase colour is the background colour attribute").
     *
     * @param list<array{row: int, col: int, cell: Cell}>|null $pending
     *   When non-null, mutations are queued instead of applied.
     */
    private function fillRow(Buffer $buf, int $row, int $start, int $end, ?Sgr $sgr, ?array &$pending): void
    {
        if ($start > $end) {
            return;
        }
        // vterm-13: erase spans widen to whole wide glyphs — a span starting
        // on a pair's tail takes its base, one ending on a base takes its
        // tail (Buffer::widenPairSpan is the shared rule for both engines).
        [$start, $end] = $buf->widenPairSpan($row, $start, $end);
        $blank = $this->blankCell($sgr);
        if ($pending === null) {
            // Bulk arm: the widened span is one uniform fill, so it lands as
            // ONE Buffer::fillRect with one dirty-box extension (VT-PERF-003).
            // Per-cell stays only where the operation moves live cells (the
            // pair-atomic DCH/ICH shifts) or where synchronized output queues
            // the erase — the queue is an ordered list of cell mutations.
            $buf->fillRect($row, $row, $start, $end, $blank);
            return;
        }
        for ($c = $start; $c <= $end; $c++) {
            $this->putOrQueue($buf, $row, $c, $blank, $pending);
        }
    }

    /**
     * Fill whole rows [$rowStart..$rowEnd] across the full width — the
     * end-of-screen/end-of-display spans of ED(0/1/2). Direct writes take
     * the whole rectangle in ONE {@see Buffer::fillRect()}; the
     * synchronized-output queue keeps the per-cell entry shape (and the
     * row-major order the flush contract relies on). A full-width span
     * never widens (widenPairSpan cannot pull left from column 0 or push
     * right past the last column), so no fillRow call is dropped here.
     *
     * @param list<array{row: int, col: int, cell: Cell}>|null $pending
     *   Synchronized-output queue; see {@see self::apply()}.
     */
    private function fillBlock(Buffer $buf, int $rowStart, int $rowEnd, ?Sgr $sgr, ?array &$pending): void
    {
        if ($rowStart > $rowEnd) {
            return;
        }
        $blank = $this->blankCell($sgr);
        if ($pending === null) {
            $buf->fillRect($rowStart, $rowEnd, 0, $buf->cols - 1, $blank);
            return;
        }
        for ($r = $rowStart; $r <= $rowEnd; $r++) {
            for ($c = 0; $c < $buf->cols; $c++) {
                $this->putOrQueue($buf, $r, $c, $blank, $pending);
            }
        }
    }

    /**
     * Write to the buffer directly, or queue into $pending when
     * synchronized-output (DEC 2026) mode defers mutations.
     *
     * @param list<array{row: int, col: int, cell: Cell}>|null $pending
     */
    private function putOrQueue(Buffer $buf, int $row, int $col, Cell $cell, ?array &$pending): void
    {
        if ($pending !== null) {
            $pending[] = ['row' => $row, 'col' => $col, 'cell' => $cell];
            return;
        }
        $buf->put($row, $col, $cell);
    }
}
