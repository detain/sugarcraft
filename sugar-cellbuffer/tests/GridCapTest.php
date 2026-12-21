<?php

declare(strict_types=1);

namespace SugarCraft\CellBuffer\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\CellBuffer\Buffer;
use SugarCraft\CellBuffer\BufferBuilder;
use SugarCraft\CellBuffer\Cell;

/**
 * MM15 / sugar-cellbuffer-023 — bounded grid allocation.
 *
 * The four dimension-driven allocation doors (Buffer::new,
 * Buffer::fromString, Buffer::fromGrid, BufferBuilder::__construct)
 * refuse a width×height product above Buffer::MAX_GRID_CELLS by
 * name BEFORE touching memory, and cap-minus-one sizes still mint.
 * The refusal rides the same shape as the copy()/MAX_COPY_CELLS
 * precedent it pairs with.
 */
final class GridCapTest extends TestCase
{
    private const CAP = Buffer::MAX_GRID_CELLS;

    public function testConstantCarriesTheCap(): void
    {
        $this->assertSame(10_000_000, self::CAP);
    }

    public function testNewOversizedThrowsTheNamedRefusal(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(
            'Buffer::new() grid of 10000001x1 exceeds the 10000000-cell MAX_GRID_CELLS safety cap.'
        );

        Buffer::new(self::CAP + 1, 1);
    }

    public function testNewOversizedRefusesOnEitherAxisAndNearSquare(): void
    {
        // [w, h] with w*h > CAP on the second axis, on a near-square
        // product, and on a product that overflows int into float — the
        // comparison must catch all three shapes.
        foreach ([[1, self::CAP + 1], [4000, 4000], [PHP_INT_MAX, PHP_INT_MAX]] as [$w, $h]) {
            try {
                Buffer::new($w, $h);
                $this->fail("Buffer::new({$w},{$h}) must refuse above the cap");
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('MAX_GRID_CELLS', $e->getMessage());
            }
        }
    }

    public function testFromGridOversizedThrowsTheNamedRefusal(): void
    {
        // A matching-count oversized grid reaches the cap refusal, and the
        // guard lands before the list/entry walk: the door cannot mint the
        // buffer, yet the refusal must name the cap, not the grid shape.
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(
            'Buffer::fromGrid() grid of 10000001x1 exceeds the 10000000-cell MAX_GRID_CELLS safety cap.'
        );

        Buffer::fromGrid(self::CAP + 1, 1, array_fill(0, self::CAP + 1, Cell::blank()));
    }

    public function testFromGridOversizedMismatchKeepsTheCountRefusal(): void
    {
        // The O(1) count check runs first, so a small seed under oversized
        // dimensions stays named as the size mismatch it is — the same
        // ordering the builder door pins for its seed regression.
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('must contain exactly 10000001 cells');

        Buffer::fromGrid(self::CAP + 1, 1, []);
    }

    public function testFromStringOversizedThrowsTheNamedRefusal(): void
    {
        // The substantive (non-empty-input) path used to bypass the cap:
        // it returned through the private constructor, so the pad loop
        // minted one real Cell per missing slot up to width*height. The
        // refusal must land before the parse, naming this door.
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(
            'Buffer::fromString() grid of 10000001x1 exceeds the 10000000-cell MAX_GRID_CELLS safety cap.'
        );

        Buffer::fromString('x', self::CAP + 1, 1);
    }

    public function testFromStringOversizedRefusesOnEitherAxisAndOverflowProduct(): void
    {
        // A 1-byte input with PHP_INT_MAX dimensions is the MM15 pattern
        // in its purest form — dimensions-as-unbounded-multiplier. Both a
        // huge int product and one that overflows into float must ride the
        // named refusal, never a TypeError from the comparison and never
        // the pad loop.
        foreach ([[1, self::CAP + 1], [PHP_INT_MAX, 1], [PHP_INT_MAX, PHP_INT_MAX]] as [$w, $h]) {
            try {
                Buffer::fromString('x', $w, $h);
                $this->fail("Buffer::fromString('x',{$w},{$h}) must refuse above the cap");
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('MAX_GRID_CELLS', $e->getMessage());
            }
        }
    }

    public function testFromStringAtCapMinusOneAndAtTheCapMint(): void
    {
        $below = Buffer::fromString('x', self::CAP - 1, 1);
        $this->assertSame(self::CAP - 1, $below->width());
        $this->assertSame('x', $below->cellAt(0, 0)->rune());
        unset($below);

        // The cap itself is inside the bound (comparison stays `>`, the
        // same edge GridCapTest.php's new() pin holds): only a product
        // ABOVE it refuses.
        $at = Buffer::fromString('x', self::CAP, 1);
        $this->assertSame(self::CAP, $at->width());
        $this->assertSame('x', $at->cellAt(0, 0)->rune());
    }

    public function testBuilderOversizedThrowsTheNamedRefusal(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(
            'BufferBuilder::__construct() grid of 10000001x1 exceeds the 10000000-cell MAX_GRID_CELLS safety cap.'
        );

        new BufferBuilder(self::CAP + 1, 1);
    }

    public function testBuilderFacadeAndSeededDoorRefuseOversized(): void
    {
        try {
            Buffer::builder(1, self::CAP + 1);
            $this->fail('Buffer::builder() must route the cap refusal');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('BufferBuilder', $e->getMessage());
            $this->assertStringContainsString('MAX_GRID_CELLS', $e->getMessage());
        }
        try {
            BufferBuilder::fromGrid(1, self::CAP + 1, array_fill(0, self::CAP + 1, Cell::blank()));
            $this->fail('BufferBuilder::fromGrid() must route the cap refusal');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('MAX_GRID_CELLS', $e->getMessage());
        }
    }

    public function testNewAtCapMinusOneAndAtTheCapMint(): void
    {
        $below = Buffer::new(self::CAP - 1, 1);
        $this->assertSame(self::CAP - 1, $below->width());
        $this->assertSame(1, $below->height());
        $this->assertTrue($below->cellAt(0, 0)->equals(Cell::blank()));

        // The cap itself is inside the bound: only a product ABOVE it
        // refuses (mirrors the copy()/MAX_COPY_CELLS comparison).
        $at = Buffer::new(self::CAP, 1);
        $this->assertSame(self::CAP, $at->width());
    }

    public function testFromGridAtCapMinusOneMints(): void
    {
        $grid = array_fill(0, self::CAP - 1, Cell::blank());
        $buf = Buffer::fromGrid(self::CAP - 1, 1, $grid);

        $this->assertSame(self::CAP - 1, $buf->width());
        $this->assertTrue($buf->cellAt(self::CAP - 2, 0)->equals(Cell::blank()));
    }

    public function testBuilderAtCapMinusOneMintsAndFreezes(): void
    {
        $builder = new BufferBuilder(self::CAP - 1, 1);
        $builder->setCellAt(0, 0, Cell::new('X'));
        $buf = $builder->toBuffer();

        $this->assertSame(self::CAP - 1, $buf->width());
        $this->assertSame('X', $buf->cellAt(0, 0)->rune());
    }
}
