<?php

declare(strict_types=1);

namespace SugarCraft\CellBuffer\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\CellBuffer\Buffer;
use SugarCraft\CellBuffer\Cell;
use SugarCraft\CellBuffer\Diff\MoveCursorOp;
use SugarCraft\CellBuffer\Diff\RepeatRunOp;
use SugarCraft\CellBuffer\Diff\SetCellOp;
use SugarCraft\CellBuffer\Position;
use SugarCraft\CellBuffer\Region;
use SugarCraft\Core\Util\Width;

/**
 * The declared-span generalisation of the wide-pair placement law
 * (sugar-cellbuffer-001 / HH01): every rule the pair law enforced for
 * width-2 leads — edge-straddle degrade, partner masking, orphan sweeps —
 * must fire identically for run-length spans of width 3+, on BOTH the
 * build doors and the applyDiff() replay, so build == diff-replay stays
 * byte-identical and no row ever paints past the frame.
 */
final class WideSpanPlacementTest extends TestCase
{
    /**
     * A legal width-3 run-length span: three box-drawing characters, each
     * one display column (the sugar-table border-fill idiom the Cell span
     * law blesses — the rune measures exactly the declared width).
     */
    private const SPAN3 = '━━━';

    /**
     * Strip SGR and OSC frames from a toAnsi() row so the remaining bytes
     * are exactly the glyphs a terminal would paint.
     */
    private static function painted(string $row): string
    {
        return (string) preg_replace(
            '/\x1b\][^\x07\x1b]*(?:\x07|\x1b\\\\)|\x1b\[[0-9;]*m/',
            '',
            $row,
        );
    }

    /**
     * Grid invariant: every width-0 continuation must sit inside the span
     * of a lead to its left (walk back over partner columns to the first
     * non-continuation and check its coverage reaches this column).
     */
    private static function assertEveryContinuationHasALead(Buffer $buffer, string $context): void
    {
        for ($row = 0; $row < $buffer->height(); $row++) {
            for ($col = 0; $col < $buffer->width(); $col++) {
                if ($buffer->cellAt($col, $row)->width() !== 0) {
                    continue;
                }

                $leadCol = $col - 1;
                while ($leadCol >= 0 && $buffer->cellAt($leadCol, $row)->width() === 0) {
                    $leadCol--;
                }

                self::assertGreaterThanOrEqual(
                    0,
                    $leadCol,
                    "orphan continuation at ({$col}, {$row}) has no lead to its left ({$context})",
                );
                $lead = $buffer->cellAt($leadCol, $row);
                self::assertGreaterThan(
                    $col,
                    $leadCol + $lead->width(),
                    "continuation at ({$col}, {$row}) sits outside the span of the lead at ({$leadCol}, {$row}) (width {$lead->width()}) ({$context})",
                );
            }
        }
    }

    public function testSpanWritesNeverPaintPastTheFrameOnAnyColumn(): void
    {
        $span = new Cell(self::SPAN3, null, null, 3);

        for ($col = 0; $col <= 5; $col++) {
            $buffer = Buffer::new(6, 1)->withCellAt($col, 0, $span);

            foreach (explode("\n", $buffer->toAnsi()) as $row) {
                self::assertLessThanOrEqual(
                    6,
                    Width::of(self::painted($row)),
                    "span written at column {$col} overran the 6-column frame",
                );
            }

            self::assertEveryContinuationHasALead($buffer, "span at column {$col}");
        }
    }

    public function testStraddlingSpanDegradesToBlankOnTheBuildDoor(): void
    {
        // width 3 at col 4 of a 6-wide buffer straddles (cols 4,5,6 — one
        // past the frame): the pair law's degrade must fire for spans too.
        $buffer = Buffer::new(6, 1)->withCellAt(4, 0, new Cell(self::SPAN3, null, null, 3));

        self::assertSame(1, $buffer->cellAt(4, 0)->width(), 'straddling span must degrade to a blank');
        self::assertStringNotContainsString(self::SPAN3, $buffer->text(), 'the degraded span must not reach the wire');
        self::assertSame('      ', $buffer->text());
    }

    public function testSpanLeadMasksEveryCoveredColumnWithContinuations(): void
    {
        $buffer = Buffer::new(6, 1)->withCellAt(1, 0, new Cell(self::SPAN3, null, null, 3));

        self::assertSame(3, $buffer->cellAt(1, 0)->width());
        foreach ([2, 3] as $partnerCol) {
            self::assertSame(0, $buffer->cellAt($partnerCol, 0)->width(), "column {$partnerCol} must be the span's continuation");
            self::assertSame('', $buffer->cellAt($partnerCol, 0)->rune());
        }

        self::assertEveryContinuationHasALead($buffer, 'span at column 1');
    }

    public function testReplacingASpanLeadBlanksItsWholeOrphanRun(): void
    {
        $buffer = Buffer::new(6, 1)
            ->withCellAt(1, 0, new Cell(self::SPAN3, null, null, 3))
            ->withCellAt(1, 0, new Cell('x', null, null, 1));

        self::assertSame(1, $buffer->cellAt(1, 0)->width());
        foreach ([2, 3] as $partnerCol) {
            self::assertSame(1, $buffer->cellAt($partnerCol, 0)->width(), "dead span column {$partnerCol} must repaint as a blank");
        }

        self::assertEveryContinuationHasALead($buffer, 'lead replaced by a narrow cell');
    }

    public function testReplacingASpanLeadWithANarrowerSpanBlanksTheOrphanTail(): void
    {
        // STEP-01's law is declared-span general for ANY width >= 2, so the
        // orphan sweep must fire when the REPLACEMENT is itself a narrower
        // multi-column lead — the width-2 write masks only col..col+1 and
        // the dead width-3 span's third column must repaint, not ghost.
        $buffer = Buffer::new(6, 1)
            ->withCellAt(1, 0, new Cell(self::SPAN3, null, null, 3))
            ->withCellAt(1, 0, new Cell('中', null, null, 2));

        self::assertSame(2, $buffer->cellAt(1, 0)->width());
        self::assertSame(0, $buffer->cellAt(2, 0)->width(), 'the new span still covers this column');
        self::assertSame(1, $buffer->cellAt(3, 0)->width(), 'dead span column beyond the new reach must repaint as a blank');

        self::assertEveryContinuationHasALead($buffer, 'width-3 lead narrowed to width-2');
    }

    public function testBuildMatchesDiffReplayForANarrowingSpanWrite(): void
    {
        $previous = Buffer::new(6, 1);
        $built = $previous
            ->withCellAt(1, 0, new Cell(self::SPAN3, null, null, 3))
            ->withCellAt(1, 0, new Cell('中', null, null, 2));

        $replayed = $previous->applyDiff($built->diff($previous));
        self::assertSame($built->toAnsi(), $replayed->toAnsi());
        self::assertSame($built->text(), $replayed->text());
    }

    public function testOverwritingASpanPartnerSweepsTheStrandedLeadWithoutStaleColumns(): void
    {
        $buffer = Buffer::new(4, 1)
            ->withCellAt(0, 0, new Cell(self::SPAN3, null, null, 3))
            ->withCellAt(1, 0, new Cell('Y', null, null, 1));

        // Writing onto the span's first partner voids the lead; the dead
        // span's remaining partner column must repaint, never ghost.
        self::assertSame('Y', $buffer->cellAt(1, 0)->rune());
        self::assertSame(1, $buffer->cellAt(0, 0)->width(), 'stranded span lead must blank');
        self::assertSame(1, $buffer->cellAt(2, 0)->width(), 'stale continuation behind the voided lead must repaint');

        self::assertEveryContinuationHasALead($buffer, 'partner overwritten mid-span');
        self::assertSame(' Y  ', $buffer->text(), 'no stale span column may re-appear on the wire');
    }

    public function testOverwritingTheLastSpanPartnerSweepsTheLeadAndMiddleOrphan(): void
    {
        $buffer = Buffer::new(4, 1)
            ->withCellAt(0, 0, new Cell(self::SPAN3, null, null, 3))
            ->withCellAt(2, 0, new Cell('Z', null, null, 1));

        self::assertSame(1, $buffer->cellAt(0, 0)->width(), 'lead covered at its far partner must blank');
        self::assertSame(1, $buffer->cellAt(1, 0)->width(), 'middle partner of the dead span must repaint');
        self::assertSame('Z', $buffer->cellAt(2, 0)->rune());

        self::assertEveryContinuationHasALead($buffer, 'last partner overwritten');
    }

    public function testCoveringALeadUnderASpanSweepsTheDisplacedTail(): void
    {
        // 4x1: span3 @1 (covers 1,2,3) then span3 @0 (covers 0,1,2). The
        // displaced lead at col1 is voided by the coverage sweep; its tail
        // column beyond the new span (col3) must repaint, not ghost.
        $buffer = Buffer::new(4, 1)
            ->withCellAt(1, 0, new Cell(self::SPAN3, null, null, 3))
            ->withCellAt(0, 0, new Cell(self::SPAN3, null, null, 3));

        self::assertSame(3, $buffer->cellAt(0, 0)->width());
        self::assertSame(0, $buffer->cellAt(1, 0)->width());
        self::assertSame(0, $buffer->cellAt(2, 0)->width());
        self::assertSame(1, $buffer->cellAt(3, 0)->width(), 'orphaned tail of the displaced span must blank');

        self::assertEveryContinuationHasALead($buffer, 'span covering another span lead');
    }

    public function testBuildMatchesDiffReplayForASpanWrite(): void
    {
        $previous = Buffer::new(6, 1);
        $built = $previous->withCellAt(1, 0, new Cell(self::SPAN3, null, null, 3));

        $replayed = $previous->applyDiff($built->diff($previous));
        self::assertSame($built->toAnsi(), $replayed->toAnsi());
        self::assertSame(
            [$built->cellAt(2, 0)->width(), $built->cellAt(3, 0)->width()],
            [$replayed->cellAt(2, 0)->width(), $replayed->cellAt(3, 0)->width()],
            'replay must re-establish the span continuations the build masked',
        );
    }

    public function testBuildMatchesDiffReplayForAStraddlingSpanWrite(): void
    {
        $previous = Buffer::new(6, 1);
        $built = $previous->withCellAt(4, 0, new Cell(self::SPAN3, null, null, 3));

        $replayed = $previous->applyDiff($built->diff($previous));
        self::assertSame($built->toAnsi(), $replayed->toAnsi());
        self::assertSame($built->text(), $replayed->text());

        // A hand-built stream must degrade the straddle exactly like the
        // build door does (width-2-only degrade let span leads overrun).
        $handReplayed = $previous->applyDiff([
            new MoveCursorOp(4, 0),
            new SetCellOp([new Cell(self::SPAN3, null, null, 3)]),
        ]);
        self::assertSame('      ', $handReplayed->text(), 'straddling span lead must degrade on replay too');
    }

    public function testBuildMatchesDiffReplayForASpanFill(): void
    {
        $previous = Buffer::new(6, 1);
        $built = $previous->fill(
            Region::new(Position::new(0, 0), 3, 1),
            new Cell(self::SPAN3, null, null, 3),
        );

        $replayed = $previous->applyDiff($built->diff($previous));
        self::assertSame($built->toAnsi(), $replayed->toAnsi());

        // The region-terminating sweep leaves the span's final lead intact
        // with its partners — and nothing may paint past the frame.
        self::assertEveryContinuationHasALead($built, 'span fill');
        self::assertLessThanOrEqual(6, Width::of(self::painted($built->text())));
    }

    public function testRepeatRunReplayMasksEveryCoveredColumnOfASpan(): void
    {
        // The diff never emits REP for width>=2 leads, but a hand-built
        // stream may; the replay must mask span partners the same way.
        $buffer = Buffer::new(8, 1)->applyDiff([
            new MoveCursorOp(0, 0),
            new RepeatRunOp(self::SPAN3, 2, 3),
        ]);

        self::assertSame(3, $buffer->cellAt(0, 0)->width());
        self::assertSame(0, $buffer->cellAt(1, 0)->width());
        self::assertSame(0, $buffer->cellAt(2, 0)->width());
        self::assertSame(3, $buffer->cellAt(3, 0)->width());
        self::assertSame(0, $buffer->cellAt(4, 0)->width());
        self::assertSame(0, $buffer->cellAt(5, 0)->width());

        self::assertEveryContinuationHasALead($buffer, 'repeated span leads');
    }

    public function testSpanPartnersBlitByteIdenticallyThroughWithRegion(): void
    {
        $source = Buffer::new(3, 1)->withCellAt(0, 0, new Cell(self::SPAN3, null, null, 3));
        $target = Buffer::new(6, 1)->withRegion(
            Region::new(Position::new(1, 0), 3, 1),
            $source,
        );

        foreach ([1, 2, 3] as $offset => $col) {
            self::assertTrue(
                $source->cellAt($offset, 0)->equals($target->cellAt($col, 0)),
                "blitted span column {$col} must equal the source",
            );
        }

        self::assertEveryContinuationHasALead($target, 'span blit');
    }
}
