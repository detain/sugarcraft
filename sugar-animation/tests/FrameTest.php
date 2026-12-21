<?php

declare(strict_types=1);

namespace SugarCraft\Animation\Tests;

use SugarCraft\Animation\Frame;
use PHPUnit\Framework\TestCase;

final class FrameTest extends TestCase
{
    public function testWidthZeroForEmptyCells(): void
    {
        $f = Frame::new([]);
        $this->assertSame(0, $f->width());
    }

    public function testWidthReturnsFirstRowCount(): void
    {
        $f = Frame::new([
            [[255, 0, 0], [0, 255, 0]],
            [[0, 0, 255], [128, 128, 128]],
        ]);
        $this->assertSame(2, $f->width());
    }

    public function testHeightReturnsRowCount(): void
    {
        $f = Frame::new([
            [[255, 0, 0]],
            [[0, 255, 0]],
            [[0, 0, 255]],
        ]);
        $this->assertSame(3, $f->height());
    }

    public function testCellsAreStoredReadonly(): void
    {
        $cells = [[[255, 0, 0]]];
        $f = Frame::new($cells);
        $this->assertSame(255, $f->cells[0][0][0]);
    }

    /**
     * SA-V1 -021: the geometry door. A buffer with lying dimensions — the
     * old public constructor's blind spot, where hasRgba() answered true
     * over geometry no byte consumer could honour.
     */
    public function testRgbaBytesMismatchedWithGeometryRefuse(): void
    {
        $this->expectException(\LogicException::class);
        Frame::new([[[0, 0, 0]]], 10, Frame::DISPOSAL_NONE, false, "\x00\x00\x00\xff\x00\x00\x00", 2, 1);
    }

    public function testRgbaBufferWithoutDimensionsRefuses(): void
    {
        $this->expectException(\LogicException::class);
        Frame::new([[[0, 0, 0]]], 10, Frame::DISPOSAL_NONE, false, "\x00\x00\x00\xff", 0, 0);
    }

    public function testDimensionsWithoutBufferRefuse(): void
    {
        $this->expectException(\LogicException::class);
        Frame::new([[[0, 0, 0]]], 10, Frame::DISPOSAL_NONE, false, null, 4, 4);
    }

    public function testCoherentRgbaTripleMints(): void
    {
        $f = Frame::new([[[0, 0, 0]]], 10, Frame::DISPOSAL_NONE, false, "\x00\x00\x00\xff", 1, 1);
        $this->assertTrue($f->hasRgba());
        $this->assertSame("\x00\x00\x00\xff", $f->rgbaBytes());
        $this->assertSame(1, $f->rgbaWidth);
        $this->assertSame(1, $f->rgbaHeight);
    }

    public function testBufferlessFrameMintsAtZeroGeometry(): void
    {
        $f = Frame::new([[[0, 0, 0]]]);
        $this->assertFalse($f->hasRgba());
        $this->assertSame(0, $f->rgbaWidth);
        $this->assertSame(0, $f->rgbaHeight);
    }

    /**
     * sugar-animation-044: the GCE transparency flag is informational
     * metadata — renamed to `hasTransparentColor` so it can no longer read
     * as "this frame is transparent". Paint truth stays the null cells;
     * the old `transparent` name must not come back.
     */
    public function testTransparentColorFlagIsRenamedInformationalMetadata(): void
    {
        $f = Frame::new([[[0, 0, 0]]], hasTransparentColor: true);
        $this->assertTrue($f->hasTransparentColor);
        $this->assertFalse(Frame::new([[[0, 0, 0]]])->hasTransparentColor, 'default: no GCE transparency declared');
        $this->assertFalse(property_exists(Frame::class, 'transparent'), 'the two-truths name must not return');
    }

    /**
     * sugar-animation-045: the SA-V1 -030 deprecated method pair is retired
     * now its last in-tree creditors ride the promoted props; the props stay
     * the single reach.
     */
    public function testDeprecatedRgbaMethodReachIsRetired(): void
    {
        $this->assertFalse(method_exists(Frame::class, 'rgbaWidth'), 'rgbaWidth must be property-only');
        $this->assertFalse(method_exists(Frame::class, 'rgbaHeight'), 'rgbaHeight must be property-only');
        $f = Frame::new([[[0, 0, 0]]], 10, Frame::DISPOSAL_NONE, false, "\x00\x00\x00\xff", 1, 1);
        $this->assertSame(1, $f->rgbaWidth);
        $this->assertSame(1, $f->rgbaHeight);
    }
}
