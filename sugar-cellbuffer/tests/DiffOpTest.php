<?php

declare(strict_types=1);

namespace SugarCraft\CellBuffer\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\CellBuffer\Cell;
use SugarCraft\CellBuffer\Diff\EraseRunOp;
use SugarCraft\CellBuffer\Diff\MoveCursorOp;
use SugarCraft\CellBuffer\Diff\RepeatRunOp;
use SugarCraft\CellBuffer\Diff\SetCellOp;
use SugarCraft\CellBuffer\Diff\SetHyperlinkOp;
use SugarCraft\CellBuffer\Diff\SetStyleOp;
use SugarCraft\CellBuffer\Hyperlink;
use SugarCraft\CellBuffer\Style;

final class DiffOpTest extends TestCase
{
    public function testMoveCursorOpConstruction(): void
    {
        $op = new MoveCursorOp(5, 3);

        $this->assertSame(5, $op->col);
        $this->assertSame(3, $op->row);
    }

    public function testMoveCursorOpInfo(): void
    {
        $op = new MoveCursorOp(5, 3);

        $info = $op->info();
        $this->assertSame(5, $info['col']);
        $this->assertSame(3, $info['row']);
    }

    public function testSetCellOpConstruction(): void
    {
        $cell = Cell::new('X', Style::bold());
        $op = new SetCellOp([$cell]);

        $this->assertCount(1, $op->cells);
        $this->assertSame('X', $op->cells[0]->rune());
    }

    public function testSetCellOpCount(): void
    {
        $op = new SetCellOp([
            Cell::new('A'),
            Cell::new('B'),
            Cell::new('C'),
        ]);

        $this->assertSame(3, $op->count());
    }

    public function testEraseRunOpConstruction(): void
    {
        $op = new EraseRunOp(10);

        $this->assertSame(10, $op->count);
    }

    public function testRepeatRunOpConstruction(): void
    {
        $op = new RepeatRunOp('X', 5, 1);

        $this->assertSame('X', $op->rune);
        $this->assertSame(5, $op->count);
        $this->assertSame(1, $op->width);
    }

    public function testRepeatRunOpDefaultWidth(): void
    {
        $op = new RepeatRunOp('Y', 3);

        $this->assertSame(1, $op->width);
    }

    public function testSetStyleOpConstruction(): void
    {
        $style = Style::bold();
        $op = new SetStyleOp($style);

        $this->assertSame($style, $op->style);
    }

    public function testSetStyleOpWithNullStyle(): void
    {
        $op = new SetStyleOp(null);

        $this->assertNull($op->style);
    }

    public function testSetHyperlinkOpConstruction(): void
    {
        $link = Hyperlink::new('https://example.com', 'id123');
        $op = new SetHyperlinkOp($link);

        $this->assertSame($link, $op->hyperlink);
        $this->assertSame('https://example.com', $op->hyperlink->url());
        $this->assertSame('id123', $op->hyperlink->id());
    }

    public function testSetHyperlinkOpClose(): void
    {
        $op = new SetHyperlinkOp(null);

        $this->assertNull($op->hyperlink);
    }

    // ── MM02 / sugar-cellbuffer-020: ctor guards enforce docblocked shapes ──

    public function testRepeatRunOpZeroCountRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('RepeatRunOp count must be >= 1: 0');

        new RepeatRunOp('X', 0);
    }

    public function testRepeatRunOpNegativeCountRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('RepeatRunOp count must be >= 1: -3');

        new RepeatRunOp('X', -3);
    }

    public function testRepeatRunOpCountOneAcceptedEdge(): void
    {
        $op = new RepeatRunOp('X', 1);

        $this->assertSame(1, $op->count);
    }

    public function testRepeatRunOpZeroWidthStillAccepted(): void
    {
        // width=0 is documented as "treated as 1" downstream, not illegal:
        // the guard covers count only, so the edge must keep constructing.
        $op = new RepeatRunOp('X', 2, 0);

        $this->assertSame(0, $op->width);
    }

    public function testEraseRunOpZeroCountRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('EraseRunOp count must be >= 1: 0');

        new EraseRunOp(0);
    }

    public function testEraseRunOpNegativeCountRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('EraseRunOp count must be >= 1: -7');

        new EraseRunOp(-7);
    }

    public function testEraseRunOpCountOneAcceptedEdge(): void
    {
        $op = new EraseRunOp(1);

        $this->assertSame(1, $op->count);
    }

    public function testSetCellOpEmptyListRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('SetCellOp cells must be a non-empty list of Cell instances');

        new SetCellOp([]);
    }

    public function testSetCellOpNonListKeysRefused(): void
    {
        // A gapped or string-keyed array violates the @param list<Cell>.
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('SetCellOp cells must be a list (sequential integer keys from 0)');

        new SetCellOp([1 => Cell::new('A')]);
    }

    public function testSetCellOpNonCellElementRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('SetCellOp cells must contain only Cell instances, got string at index 1');

        /** @psalm-suppress InvalidArgument — deliberately the wrong element type */
        new SetCellOp([Cell::new('A'), 'not a cell']);
    }

    public function testSetCellOpSingleCellAcceptedEdge(): void
    {
        $op = new SetCellOp([Cell::new('A')]);

        $this->assertSame(1, $op->count());
    }

    // ── HH07 / sugar-cellbuffer-009: accessor-vs-property equality pins ──
    //
    // The accessors are the canonical read surface; the published readonly
    // props stay byte-frozen for hand-built op streams. These pins hold the
    // two surfaces equal so the deprecation can never become a divergence.

    public function testMoveCursorOpAccessorPropertyEquality(): void
    {
        $op = new MoveCursorOp(5, 3);

        $this->assertSame($op->col, $op->col());
        $this->assertSame($op->row, $op->row());
    }

    public function testSetCellOpAccessorPropertyEquality(): void
    {
        $op = new SetCellOp([Cell::new('A'), Cell::new('B')]);

        $this->assertSame($op->cells, $op->cells());
        // The derived-count leg of the collision resolution: count() equals
        // the size of the stored list, and cells() returns that same list.
        $this->assertSame(count($op->cells), $op->count());
    }

    public function testSetStyleOpAccessorPropertyEquality(): void
    {
        $op = new SetStyleOp(Style::bold());

        $this->assertSame($op->style, $op->style());

        $reset = new SetStyleOp(null);
        $this->assertSame($reset->style, $reset->style());
        $this->assertNull($reset->style());
    }

    public function testSetHyperlinkOpAccessorPropertyEquality(): void
    {
        $op = new SetHyperlinkOp(Hyperlink::new('https://example.com', 'id123'));

        $this->assertSame($op->hyperlink, $op->hyperlink());

        $close = new SetHyperlinkOp(null);
        $this->assertSame($close->hyperlink, $close->hyperlink());
        $this->assertNull($close->hyperlink());
    }

    public function testRepeatRunOpAccessorPropertyEquality(): void
    {
        $op = new RepeatRunOp('X', 5, 2);

        $this->assertSame($op->rune, $op->rune());
        $this->assertSame($op->count, $op->count());
        $this->assertSame($op->width, $op->width());

        // The documented width=0 edge rides the accessor unchanged.
        $zero = new RepeatRunOp('Y', 2, 0);
        $this->assertSame($zero->width, $zero->width());
        $this->assertSame(0, $zero->width());
    }

    public function testEraseRunOpAccessorPropertyEquality(): void
    {
        $op = new EraseRunOp(7);

        $this->assertSame($op->count, $op->count());
    }
}
