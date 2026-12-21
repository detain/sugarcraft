<?php

declare(strict_types=1);

namespace SugarCraft\CellBuffer\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\CellBuffer\Buffer;
use SugarCraft\CellBuffer\BufferBuilder;
use SugarCraft\CellBuffer\Cell;
use SugarCraft\CellBuffer\Hyperlink;
use SugarCraft\CellBuffer\Position;
use SugarCraft\CellBuffer\Region;
use SugarCraft\CellBuffer\Style;
use SugarCraft\Core\Util\Width;

/**
 * HH06 / sugar-cellbuffer-012 — the place-at-coordinates primitive.
 *
 * Every byte pin here is a DIFFERENTIAL against the hand-rolled equivalent:
 * the same run painted cluster-by-cluster through setCellAt(). That is the
 * whole point of the door — a migrating consumer must not have to re-derive
 * what the run paints, so writeString is pinned to BE the chain, not a new
 * opinion about graphemes, widths or the edge degrade.
 */
final class WriteStringTest extends TestCase
{
    /**
     * The hand-rolled expectation: walk clusters with the package's own
     * splitter and paint each one through the primitive's per-cell door.
     */
    private static function handRolled(BufferBuilder $builder, int $col, int $row, string $text, ?Style $style, ?Hyperlink $link): BufferBuilder
    {
        foreach (Buffer::clusters($text) as $cluster) {
            if ($col >= $builder->width()) {
                break;
            }
            if ($cluster[0] < "\x20" || $cluster[0] === "\x7f") {
                continue;
            }
            $width = Width::of($cluster);
            if ($width === 0) {
                continue;
            }
            $builder->setCellAt($col, $row, Cell::new($cluster, $style, $link, $width));
            $col += $width;
        }

        return $builder;
    }

    private static function row(int $width, int $index): Region
    {
        return Region::new(Position::new(0, $index), $width, 1);
    }

    public function testAsciiRunIsByteEqualtoTheHandRolledChain(): void
    {
        $viaString = Buffer::builder(10, 2)->writeString(2, 1, 'abc')->toBuffer();
        $handRolled = self::handRolled(Buffer::builder(10, 2), 2, 1, 'abc', null, null)->toBuffer();

        self::assertSame($handRolled->toAnsi(), $viaString->toAnsi());
        self::assertSame("          \n  abc     ", $viaString->text(), 'the run lands at the requested coordinates and nothing else moves');
    }

    public function testWideGlyphRunIsByteEqualtoTheHandRolledChain(): void
    {
        $text = '中x文';
        $viaString = Buffer::builder(10, 1)->writeString(1, 0, $text)->toBuffer();
        $handRolled = self::handRolled(Buffer::builder(10, 1), 1, 0, $text, null, null)->toBuffer();

        self::assertSame($handRolled->toAnsi(), $viaString->toAnsi());
        self::assertSame('中', $viaString->cellAt(1, 0)->rune());
        self::assertSame(2, $viaString->cellAt(1, 0)->width());
        self::assertSame('', $viaString->cellAt(2, 0)->rune(), 'the wide lead carries its own continuation');
        self::assertSame(0, $viaString->cellAt(2, 0)->width());
        self::assertSame('x', $viaString->cellAt(3, 0)->rune());
        self::assertSame('文', $viaString->cellAt(4, 0)->rune());
        self::assertSame('', $viaString->cellAt(5, 0)->rune(), 'the run ends on its own continuation');
        self::assertSame(' ', $viaString->cellAt(6, 0)->rune(), 'the column after the run is still the buffer default');
    }

    public function testStraddlingRunDegradesToTheHandRolledBlank(): void
    {
        // A wide lead at the last column would paint past the frame, so the
        // pair law substitutes a blank — the outcome the hand-rolled chain
        // gives, not a half-open span.
        $viaString = Buffer::builder(4, 1)->writeString(0, 0, 'abc中')->toBuffer();
        $handRolled = self::handRolled(Buffer::builder(4, 1), 0, 0, 'abc中', null, null)->toBuffer();

        self::assertSame($handRolled->toAnsi(), $viaString->toAnsi());
        self::assertSame('abc', $viaString->cellAt(0, 0)->rune() . $viaString->cellAt(1, 0)->rune() . $viaString->cellAt(2, 0)->rune());
        self::assertSame(' ', $viaString->cellAt(3, 0)->rune(), 'the straddle degrades to a blank, never a lead without a partner');
        self::assertSame(1, $viaString->cellAt(3, 0)->width());
        self::assertSame('abc ', $viaString->text(), 'the painted columns never exceed the frame');
    }

    public function testRunLongerThanTheFrameClipsAndNeverWraps(): void
    {
        $buffer = Buffer::builder(3, 2)->writeString(0, 0, 'abcdef')->toBuffer();

        self::assertSame('abc', $buffer->text(self::row(3, 0)));
        self::assertSame('   ', $buffer->text(self::row(3, 1)), 'a clipped run never paints the next row');
    }

    public function testZeroWidthClusterIsDroppedAndConsumesNoColumn(): void
    {
        // The drift every consumer fork patched by hand (docs-fix-1023 E2 in
        // sugar-datepicker): a zero-measuring cluster that still advanced the
        // cursor shifted the rest of the run right.
        $buffer = Buffer::builder(6, 1)->writeString(0, 0, "A\u{200B}B")->toBuffer();

        self::assertSame('AB    ', $buffer->text());
        self::assertSame('B', $buffer->cellAt(1, 0)->rune());
        for ($col = 0; $col < 6; $col++) {
            self::assertNotSame(0, $buffer->cellAt($col, 0)->width(), "no stray continuation may survive a dropped cluster at column {$col}");
        }
    }

    public function testControlBytesNeverBecomeCells(): void
    {
        // Cell runes go to the wire verbatim, so the text door refuses to
        // mint one from a C0/DEL byte — the law fromStyledText() already
        // applies to a stream, now shared by a placed run.
        $buffer = Buffer::builder(6, 1)->writeString(0, 0, "A\x00\x1b\x7fB")->toBuffer();

        self::assertSame('AB    ', $buffer->text());
        $ansi = $buffer->toAnsi();
        self::assertStringNotContainsString("\x00", $ansi);
        self::assertStringNotContainsString("\x1b[", substr($ansi, 0, -1), 'no ESC-introduced frame may reach the wire through a rune');
        self::assertStringNotContainsString("\x7f", $ansi);
    }

    public function testStyleAndLinkRideEveryPlacedCell(): void
    {
        $style = new Style(fg: 0x112233);
        $link = Hyperlink::new('https://example.test');
        $buffer = Buffer::builder(6, 1)->writeString(1, 0, 'a中', $style, $link)->toBuffer();

        self::assertSame('a', $buffer->cellAt(1, 0)->rune());
        self::assertSame($style, $buffer->cellAt(1, 0)->style());
        self::assertSame($link, $buffer->cellAt(1, 0)->link());
        self::assertSame('中', $buffer->cellAt(2, 0)->rune(), 'the wide lead sits one column further right');
        self::assertSame($style, $buffer->cellAt(2, 0)->style());
        self::assertSame($link, $buffer->cellAt(2, 0)->link());
        self::assertSame(0, $buffer->cellAt(3, 0)->width(), 'the continuation stays a plain partner');
    }

    public function testOverwritingAWideSpanSweepsTheStrandedLead(): void
    {
        // The consumer forks wrote their lead and its partner by hand and
        // left the previous span's tail standing; the pair law voids the
        // stranded lead, and that is what migrating buys.
        $buffer = Buffer::builder(5, 1)
            ->writeString(0, 0, '中中')
            ->writeString(0, 0, 'abc')
            ->toBuffer();

        self::assertSame('abc  ', $buffer->text());
        for ($col = 3; $col < 5; $col++) {
            self::assertSame(1, $buffer->cellAt($col, 0)->width(), "column {$col} is repainted, not left a ghost of the voided span");
        }
    }

    public function testSeededRunsAreByteIdenticalToTheChain(): void
    {
        mt_srand(0xC0FFEE);
        $alphabets = ['plain ascii', '中文字', 'a中b文c', 'éx', "A\x00B", '日', 'abcedfg', ''];

        for ($iter = 0; $iter < 80; $iter++) {
            $w = 1 + mt_rand(0, 9);
            $h = 1 + mt_rand(0, 3);
            $text = $alphabets[mt_rand(0, count($alphabets) - 1)];
            $col = mt_rand(0, $w - 1);
            $row = mt_rand(0, $h - 1);

            $viaString = Buffer::builder($w, $h)->writeString($col, $row, $text)->toBuffer();
            $handRolled = self::handRolled(Buffer::builder($w, $h), $col, $row, $text, null, null)->toBuffer();

            self::assertSame(
                $handRolled->toAnsi(),
                $viaString->toAnsi(),
                "iter {$iter}: writeString('{$text}') at ({$col},{$row}) on {$w}x{$h} must be the chain (seed 0xC0FFEE)",
            );
        }
    }

    public function testBufferDoorMatchesTheBuilderDoor(): void
    {
        $seed = Buffer::builder(8, 2)->writeString(0, 1, 'seed')->toBuffer();
        $viaBuffer = $seed->withStringAt(2, 0, '中ab');
        $viaBuilder = $seed->toBuilder()->writeString(2, 0, '中ab')->toBuffer();

        self::assertSame($viaBuilder->toAnsi(), $viaBuffer->toAnsi());
        self::assertSame('seed', $viaBuffer->text(self::row(4, 1)), 'the wither leaves the rest of the frame alone');
        self::assertNotSame($seed, $viaBuffer, 'Buffer stays immutable: the door returns a new grid');
        self::assertSame('        ' . "\n" . 'seed    ', $seed->text(), 'the receiver is unchanged');
    }

    public function testBufferDoorDiffIsJustTheRun(): void
    {
        $before = Buffer::new(8, 2);
        $after = $before->withStringAt(1, 1, 'hi');

        self::assertNotSame([], $after->diff($before), 'the painted cells must show up as a diff against the blank frame');
        self::assertSame(' hi     ', $after->text(self::row(8, 1)));
    }

    public function testBuilderReadDoorsServeADecorationMerge(): void
    {
        // cells()/cellAt() exist so a consumer that must inspect what the run
        // painted (sugar-charts' zero-width decoration merge, HH06) can read
        // the live scratch instead of keeping a parallel grid.
        $builder = Buffer::builder(4, 1)->writeString(0, 0, 'ab');

        $snapshot = array_map(static fn (Cell $cell): string => $cell->rune(), $builder->cells());
        self::assertSame(['a', 'b', ' ', ' '], $snapshot);
        self::assertSame('a', $builder->cellAt(0, 0)->rune(), 'the read door sees the live scratch');

        $builder->setCellAt(2, 0, $builder->cellAt(2, 0)->withRune('c'));

        self::assertSame('abc ', $builder->toBuffer()->text(), 'a further paint reaches the buffer frozen after it');
        self::assertSame(['a', 'b', ' ', ' '], $snapshot, 'a grid already handed out never changes under later painting');
    }

    public function testBuilderCellAtOutsideTheGridIsFatal(): void
    {
        $this->expectException(\OutOfRangeException::class);
        Buffer::builder(4, 1)->cellAt(4, 0);
    }

    public function testOriginOutsideTheGridIsFatal(): void
    {
        $this->expectException(\OutOfRangeException::class);
        Buffer::builder(4, 1)->writeString(4, 0, 'a');
    }

    public function testEmptyRunPaintsNothing(): void
    {
        $buffer = Buffer::builder(4, 1)->writeString(1, 0, '')->toBuffer();

        self::assertSame('    ', $buffer->text());
    }

    public function testRunMatchesTheStreamDoorForAPlainLine(): void
    {
        // One law, two doors: fromStyledText() lays a printable stream with
        // the same cluster walk, so a plain line placed as a run reads the
        // same cells.
        $text = 'a中b';
        $viaStream = Buffer::fromStyledText($text, 6, 1);
        $viaRun = Buffer::builder(6, 1)->writeString(0, 0, $text)->toBuffer();

        self::assertSame($viaStream->text(), $viaRun->text());
    }
}
