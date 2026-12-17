<?php

declare(strict_types=1);

namespace SugarCraft\Vterm\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\AnsiParser\Parser\Parser;
use SugarCraft\Vterm\Buffer\Buffer;
use SugarCraft\Vterm\Cell;
use SugarCraft\Vterm\Handler\ScreenHandler;
use SugarCraft\Vterm\Terminal\Terminal;

/**
 * Degenerate one-row scroll regions must not destroy content
 * (sugar-vterm-002 [high] + sugar-vterm-032 [medium]).
 *
 * Two shapes, one law: a scroll region needs at least two rows to move
 * anything. xterm's scrollTToBottom/scrollTToTop bail when top >= bottom.
 *
 *  (a) SHRINK-CLAMP: `DECSTBM 20;23` on a 24-row screen parks the region
 *      at [19,22]; a resize to 10 rows used to clamp BOTH ends to row 9,
 *      minting a [9,9] region. The cursor stranded there and every further
 *      LF cleared row 9 in place — the fed lines were destroyed, not fed
 *      into scrollback. A resize now resets a region that cannot survive
 *      the shrink to full screen (sub-regions that still fit keep their
 *      clamp).
 *  (b) ONE-ROW SCREEN: with rows=1 the default region IS [0,0]. IND, the
 *      wrap-through lineFeedNext and RI treated the margin as scrollable,
 *      so `Terminal::new(cols:10, rows:1)` fed "one\r\ntwo\r\n" ended
 *      blank — the final LF evicted "two" off the only row. A one-row
 *      region is non-scrollable: the cursor stays on the sole row and the
 *      last written line is what shows.
 */
final class ScrollRegionDegenerateTest extends TestCase
{
    private function feed(string $bytes, int $cols = 4, int $rows = 6): ScreenHandler
    {
        $h = new ScreenHandler(new Buffer($cols, $rows));
        (new Parser($h))->feed($bytes);
        return $h;
    }

    /** @param array<int, Cell>|null $row */
    private function rowText(?array $row): string
    {
        return $row === null
            ? '<missing>'
            : rtrim(implode('', array_map(static fn (Cell $c): string => $c->grapheme, $row)));
    }

    /** @return list<string> the whole ring, oldest first, as plain text */
    private function ringTexts(ScreenHandler $h): array
    {
        $out = [];
        for ($i = 0; $i < $h->scrollback->count(); $i++) {
            $out[] = $this->rowText($h->scrollback->at($i));
        }
        return $out;
    }

    // ─── (a) resize shrink must not mint a degenerate [9,9] region ──────────

    public function testShrinkResetsRegionThatCannotSurviveToFullScreen(): void
    {
        $h = $this->feed("\x1b[20;23r", cols: 10, rows: 24);
        $this->assertSame(19, $h->scrollRegionTop);
        $this->assertSame(22, $h->scrollRegionBottom);

        $h->resizeBuffers(10, 10);

        // The old clamp produced [9,9] — a stranded cursor and in-place
        // clearing of row 9. Full screen is the spec'd reset.
        $this->assertSame(0, $h->scrollRegionTop, 'degenerate clamp must reset to full screen');
        $this->assertSame(9, $h->scrollRegionBottom);
    }

    public function testFedLinesSurviveInScrollbackAfterDegenerateShrink(): void
    {
        $h = $this->feed("\x1b[20;23r", cols: 10, rows: 24);
        $h->resizeBuffers(10, 10);

        $p = new Parser($h);
        for ($i = 1; $i <= 12; $i++) {
            $p->feed("line{$i}\r\n");
        }

        // 12 lines on a 10-row full-screen region: the two oldest rows
        // scroll off the top edge and belong to history. On the parent this
        // ring was EMPTY — the [9,9] region scrolled nothing off-screen and
        // every line past row 9 destroyed row 9's content in place.
        $this->assertSame(['line1', 'line2'], array_slice($this->ringTexts($h), 0, 2), 'fed lines survive in scrollback');
        $this->assertSame('line12', $this->rowText($h->buffer->row(8)), 'last fed line is the newest screen row');
        $this->assertSame('', $this->rowText($h->buffer->row(9)), 'the trailing LF leaves the bottom row blank');
    }

    public function testShrinkKeepsClampForSubRegionThatStillFits(): void
    {
        // Anti-overreach: a strict sub-region that still fits the new
        // geometry keeps its plain clamp — only the degenerate outcome
        // resets. Region rows 6..21 (1-based) on 24 rows shrinks to 10:
        // bottom clamps to 9, top 5 survives, [5,9] is scrollable.
        $h = $this->feed("\x1b[6;21r", cols: 10, rows: 24);
        $h->resizeBuffers(10, 10);
        $this->assertSame(5, $h->scrollRegionTop, 'a sub-region that still fits keeps its clamp');
        $this->assertSame(9, $h->scrollRegionBottom);
    }

    public function testParkedRegionShrinkResetsToFullScreenAcrossAltSwap(): void
    {
        // The saved (DEC 1049-parked) region follows the same law: main
        // screen parks [19,22], resize while in alt, and leaving alt must
        // restore full screen — not the [9,9] degenerate clamp.
        $h = $this->feed("\x1b[20;23r", cols: 10, rows: 24);
        $h->enterAltScreen();
        $h->resizeBuffers(10, 10);
        $h->leaveAltScreen();

        $this->assertSame(0, $h->scrollRegionTop, 'parked degenerate clamp restores as full screen');
        $this->assertSame(9, $h->scrollRegionBottom);
    }

    // ─── (b) one-row region is non-scrollable at the three entry points ─────

    public function testOneRowTerminalShowsLastWrittenRow(): void
    {
        $t = Terminal::new(cols: 10, rows: 1);
        $t->feed("one\r\ntwo\r\n");

        $s = '';
        for ($c = 0; $c < $t->cols(); $c++) {
            $s .= $t->cellAt(0, $c)->grapheme;
        }
        // Parent ended blank: the final LF scrolled "two" off the only row.
        $this->assertSame('two       ', $s, 'the last written row survives on a one-row screen');
    }

    public function testOneRowIndexDoesNotScroll(): void
    {
        $h = $this->feed("abcd\r\n", cols: 4, rows: 1);

        $this->assertSame('abcd', $this->rowText($h->buffer->row(0)), 'IND at the margin of a one-row region leaves content in place');
        $this->assertSame(0, $h->scrollback->count(), 'a non-scrollable region evicts nothing into history');
        $this->assertSame(0, $h->cursor->row);
    }

    public function testOneRowLineFeedNextDoesNotScroll(): void
    {
        // lineFeedNext is reached by DECAWM wrap-through: 'abcd' fills the
        // only row and defers; 'e' consumes the phantom via lineFeedNext.
        $h = $this->feed('abcdef', cols: 4, rows: 1);

        // No scroll means no clear: 'e','f' land on columns 0-1 and the
        // untouched 'cd' survives at columns 2-3 (the parent's scrollUp
        // cleared the row first, leaving 'ef' and burying 'abcd').
        $this->assertSame('efcd', $this->rowText($h->buffer->row(0)), 'wrap-through overwrites in place instead of scrolling the row out');
        $this->assertSame(0, $h->scrollback->count(), 'the wrap-through scroll must not feed the ring');
    }

    public function testOneRowReverseIndexDoesNotScroll(): void
    {
        $h = $this->feed("abcd\x1bM", cols: 4, rows: 1);

        $this->assertSame('abcd', $this->rowText($h->buffer->row(0)), 'RI at the top of a one-row region leaves content in place');
        $this->assertSame(0, $h->scrollback->count(), 'a non-scrollable region evicts nothing into history');
        $this->assertSame(0, $h->cursor->row, 'RI cannot move above the region top');
    }

    public function testOneRowRegionLawKeepsMultiRowScrollingIntact(): void
    {
        // Positive control: the non-scrollable rule is height-gated, not a
        // blanket freeze — a two-row region still scrolls at its bottom.
        $h = $this->feed("ab\r\ncd\r\nef\r\n", cols: 2, rows: 2);
        $this->assertSame(['ab'], array_slice($this->ringTexts($h), 0, 1), 'a scrollable full-screen region still feeds history');
    }
}
