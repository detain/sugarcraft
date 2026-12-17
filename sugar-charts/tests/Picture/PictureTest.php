<?php

declare(strict_types=1);

namespace SugarCraft\Charts\Tests\Picture;

use SugarCraft\Charts\Picture\Picture;
use SugarCraft\Charts\Picture\Protocol;
use SugarCraft\Core\Util\Color;
use PHPUnit\Framework\TestCase;

final class PictureTest extends TestCase
{
    public function testFromGridWithSixelEmitsDcs(): void
    {
        $pixels = [[Color::rgb(255, 0, 0), Color::rgb(0, 255, 0)]];
        $out = Picture::fromGrid($pixels)->withProtocol(Protocol::Sixel)->view();
        $this->assertStringStartsWith("\x1bPq", $out);
        $this->assertStringEndsWith("\x1b\\", $out);
    }

    public function testFromPngWithKittyEmitsApc(): void
    {
        $fakePng = "\x89PNG\r\n\x1a\n" . str_repeat('A', 256);
        $out = Picture::fromPng($fakePng)->withProtocol(Protocol::Kitty)->view();
        $this->assertStringContainsString("\x1b_G", $out);
        $this->assertStringContainsString("\x1b\\", $out);
        $this->assertStringContainsString('f=100', $out);
    }

    public function testFromPngWithITerm2EmitsOsc1337(): void
    {
        $fakePng = "\x89PNG\r\n\x1a\n" . str_repeat('A', 64);
        $out = Picture::fromPng($fakePng)->withProtocol(Protocol::ITerm2)->view();
        $this->assertStringStartsWith("\x1b]1337;File=", $out);
        $this->assertStringContainsString('inline=1', $out);
        $this->assertStringEndsWith("\x07", $out);
    }

    public function testKittyWithoutPngFallsBackToText(): void
    {
        $out = Picture::fromGrid([[Color::rgb(0, 0, 0)]])
            ->withProtocol(Protocol::Kitty)
            ->view();
        $this->assertStringNotContainsString("\x1b_G", $out);
        $this->assertStringContainsString('PNG', $out);
    }

    public function testDetectITerm2(): void
    {
        $this->assertSame(
            Protocol::ITerm2,
            Picture::detect(['TERM_PROGRAM' => 'iTerm.app']),
        );
    }

    public function testDetectKitty(): void
    {
        $this->assertSame(
            Protocol::Kitty,
            Picture::detect(['TERM' => 'xterm-kitty']),
        );
    }

    public function testDetectFootSpeaksSixel(): void
    {
        $this->assertSame(
            Protocol::Sixel,
            Picture::detect(['TERM' => 'foot']),
        );
    }

    public function testDetectUnknownReturnsNull(): void
    {
        $this->assertNull(Picture::detect(['TERM' => 'dumb']));
    }

    public function testNoProtocolNoDetectionFallsBackToText(): void
    {
        // The render auto-detects from the REAL environment (composeView()
        // calls detect() with no argument), so the guard must read that same
        // environment: detect([]) is null on every host — `??=` treats [] as
        // present — and the old vacuous shape let the fixed 'image' assertion
        // run against sixel bytes on color-terminal dev boxes (sugar-charts-054).
        $protocol = Picture::detect();
        $out = Picture::fromGrid([[Color::rgb(0, 0, 0)]])
            ->withProtocol(null)
            ->view();
        if ($protocol === null) {
            $this->assertStringContainsString('image', $out);
            return;
        }
        // A graphics protocol is live here, so the text fallback is
        // unreachable. Derive the expectation from the same detection the
        // render honoured and pin consistency first: a protocol the encoder
        // cannot honour — or a future enum case with no arm — goes RED, and
        // only a self-consistent graphics environment skips.
        match ($protocol) {
            Protocol::Sixel  => $this->assertStringStartsWith("\x1bPq", $out),
            Protocol::Kitty,
            Protocol::ITerm2 => $this->assertStringContainsString('needs PNG bytes', $out),
        };
        $this->markTestSkipped(
            'Detection succeeded (' . $protocol->value . '); the text fallback is not reachable here.'
        );
    }
}
