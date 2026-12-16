<?php

declare(strict_types=1);

namespace SugarCraft\CellBuffer\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\CellBuffer\Cell;

/**
 * sugar-cellbuffer-003 — the TOTAL rune-vs-width contract at Cell
 * construction.
 *
 * The contract: width 0 requires the empty rune, and every width >= 1
 * requires Width::of(rune) === width. Each leg names itself in its
 * refusal, and the width > 2 run-length band keeps the SPAN LAW wording
 * frozen by STEP-01 (constructor message with its ", got N" tail, the
 * __unserialize wire door with the historic short message).
 *
 * The four probes from the finding are pinned verbatim: a narrow rune
 * behind a wide declaration, content behind a width-0 continuation, a
 * wide rune behind width 1, and the empty string behind width 1.
 */
final class CellWidthContractTest extends TestCase
{
    // ─── The finding's probes (constructor door) ─────────────────────────

    public function testNarrowRuneBehindWidthTwoIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Cell of width 2 cannot hold a rune only 1 display columns wide');

        new Cell('a', null, null, 2);
    }

    public function testContentBehindWidthZeroIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Cell continuation (width 0) must carry the empty rune, got a rune 1 display columns wide');

        new Cell('x', null, null, 0);
    }

    public function testWideRuneBehindWidthOneIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Cell of width 1 cannot hold a rune 2 display columns wide');

        new Cell('あ', null, null, 1);
    }

    public function testEmptyRuneBehindWidthOneIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Cell of width 1 must carry a rune: the empty string is legal only in width-0 continuations');

        new Cell('', null, null, 1);
    }

    // ─── The remaining legs name themselves too ──────────────────────────

    public function testNegativeWidthIsRefusedWithTheHistoricMessage(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Cell width must not be negative: -1');

        new Cell('a', null, null, -1);
    }

    public function testZeroMeasuringControlRuneBehindWidthTwoIsRefused(): void
    {
        // A lone C0 byte measures zero columns: it is the empty-rune leg,
        // not a narrow pairing — the refusal says so.
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Cell of width 2 must carry a rune: the empty string is legal only in width-0 continuations');

        new Cell("\x07", null, null, 2);
    }

    // ─── Legal shapes stay constructible ─────────────────────────────────

    public function testLegalShapesAreAccepted(): void
    {
        self::assertSame(0, Cell::continuation()->width());
        self::assertSame('', Cell::continuation()->rune());
        self::assertSame(1, Cell::new('a')->width());
        self::assertSame(2, Cell::new('中', null, null, 2)->width());
        self::assertSame(4, (new Cell('一二', null, null, 4))->width());

        // Control bytes riding a measuring base pass through verbatim and
        // measure to the declared width (the ESC sequence strips to 0).
        $ctrl = new Cell("\x1b[0mA", null, null, 1);
        self::assertSame("\x1b[0mA", $ctrl->rune());
        self::assertSame(1, $ctrl->width());
    }

    // ─── The wire door (__unserialize) enforces the same shape ───────────

    public function testWireDoorRefusesEveryIllegalShapeByItsOwnLeg(): void
    {
        $cases = [
            'narrow' => ['a', 2, 'Cell of width 2 cannot hold a rune only 1 display columns wide'],
            'contentful continuation' => ['x', 0, 'Cell continuation (width 0) must carry the empty rune'],
            'wide' => ['あ', 1, 'Cell of width 1 cannot hold a rune 2 display columns wide'],
            'empty' => ['', 1, 'Cell of width 1 must carry a rune'],
            'negative' => ['a', -1, 'Cell width must not be negative: -1'],
        ];

        foreach ($cases as $label => [$rune, $width, $needle]) {
            $fresh = self::fresh();
            try {
                $fresh->__unserialize(['rune' => $rune, 'style' => null, 'link' => null, 'width' => $width]);
                $this->fail("wire door must refuse the {$label} shape");
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString($needle, $e->getMessage(), "wire door {$label} refusal");
            }
        }
    }

    public function testWireDoorKeepsTheHistoricShortSpanMessage(): void
    {
        // STEP-01 pinned the __unserialize span refusal WITHOUT the
        // constructor's ", got N" tail; the total contract keeps that
        // wording byte-identical on the wire door.
        $fresh = self::fresh();
        try {
            $fresh->__unserialize(['rune' => 'x', 'style' => null, 'link' => null, 'width' => 3]);
            $this->fail('wire door must refuse a forged mismatched span');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString(
                'Cell run-length span of width 3 requires a rune exactly 3 display columns wide',
                $e->getMessage()
            );
            $this->assertStringNotContainsString(', got', $e->getMessage());
        }
    }

    public function testWireDoorAcceptsEveryLegalShapeAndEqualsTheOpenDoor(): void
    {
        foreach ([['', 0], ['a', 1], ['中', 2], ['一二', 4], ["\x1b[0mA", 1]] as [$rune, $width]) {
            $fresh = self::fresh();
            $fresh->__unserialize(['rune' => $rune, 'style' => null, 'link' => null, 'width' => $width]);

            $this->assertTrue(
                (new Cell($rune, null, null, $width))->equals($fresh),
                "rune '{$rune}' at width {$width} must survive the wire door unchanged"
            );
        }
    }

    private static function fresh(): Cell
    {
        return (new \ReflectionClass(Cell::class))->newInstanceWithoutConstructor();
    }
}
