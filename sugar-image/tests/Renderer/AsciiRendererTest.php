<?php

declare(strict_types=1);

namespace SugarCraft\Image\Tests\Renderer;

use PHPUnit\Framework\TestCase;
use SugarCraft\Image\DecodedImageCache;
use SugarCraft\Image\Dither;
use SugarCraft\Image\ImageSource;
use SugarCraft\Image\Renderer\AsciiColorMode;
use SugarCraft\Image\Renderer\AsciiRenderer;
use SugarCraft\Image\Renderer\ConfigFingerprintProvider;

final class AsciiRendererTest extends TestCase
{
    private function fixture(): ImageSource
    {
        return ImageSource::fromFile(__DIR__ . '/../fixtures/4x2.png');
    }

    public function testProducesOneLinePerPixelRowWithNoCarriageReturn(): void
    {
        $out = (new AsciiRenderer())->render($this->fixture(), 4, 2);

        // 2 rows → exactly one newline, no stray CR (CRLF would shred a rail).
        self::assertSame(2, substr_count($out, "\n") + 1);
        self::assertStringNotContainsString("\r", $out);
    }

    public function testMonoEmitsNoSgrEscapes(): void
    {
        $out = (new AsciiRenderer(AsciiColorMode::Mono))->render($this->fixture(), 4, 2);

        self::assertStringNotContainsString("\x1b[", $out, 'mono ASCII is plain text');
    }

    public function testTrueColorEmitsTruecolorForeground(): void
    {
        $out = (new AsciiRenderer(AsciiColorMode::TrueColor))->render($this->fixture(), 4, 2);

        self::assertStringContainsString("\x1b[38;2;", $out);
        self::assertStringContainsString("\x1b[39m", $out, 'a coloured row restores the default foreground at its end (A-13: scoped, never ESC[0m)');
        self::assertStringNotContainsString("\x1b[0m", $out, 'the reset-scope guard: a clobber reset must never reappear');
    }

    public function testAnsi256EmitsIndexedForeground(): void
    {
        $out = (new AsciiRenderer(AsciiColorMode::Ansi256))->render($this->fixture(), 4, 2);

        self::assertStringContainsString("\x1b[38;5;", $out);
    }

    /**
     * The ansi16 arm rides Color::ansi16Sgr()'s base-16 foreground rules
     * (30-37 normal, 90-97 bright) — never the 38; extended spelling — and the
     * Row-end scope stays intact (39m, never a clobber).
     */
    public function testAnsi16EmitsBaseSixteenForeground(): void
    {
        $out = (new AsciiRenderer(AsciiColorMode::Ansi16))->render($this->fixture(), 4, 2);

        self::assertMatchesRegularExpression('/\x1b\[(?:3[0-7]|9[0-7])m/', $out, 'a coloured pixel must arm a base-16 foreground');
        self::assertStringNotContainsString("\x1b[38;", $out, 'ansi16 must not fall through to an extended sequence');
        self::assertStringContainsString("\x1b[39m", $out);
        self::assertStringNotContainsString("\x1b[0m", $out);
    }

    /**
     * Name() is the constant protocol identity 'ascii' for every
     * colour arm — the ramp moved to colorMode() so the PROTOCOL slot stops
     * leaking 'ansi256'/'truecolor' colour-mode names.
     */
    public function testNameIsTheConstantProtocolAndColourModeRidesColorMode(): void
    {
        self::assertSame('ascii', (new AsciiRenderer(AsciiColorMode::Mono))->name());
        self::assertSame('ascii', (new AsciiRenderer(AsciiColorMode::Ansi256))->name());
        self::assertSame('ascii', (new AsciiRenderer(AsciiColorMode::Ansi16))->name());
        self::assertSame('ascii', (new AsciiRenderer(AsciiColorMode::TrueColor))->name());

        self::assertSame(AsciiColorMode::Mono, (new AsciiRenderer(AsciiColorMode::Mono))->colorMode());
        self::assertSame(AsciiColorMode::Ansi256, (new AsciiRenderer(AsciiColorMode::Ansi256))->colorMode());
        self::assertSame(AsciiColorMode::TrueColor, (new AsciiRenderer(AsciiColorMode::TrueColor))->colorMode());
    }

    public function testWidthOnlyDerivesHeightFromAspectRatio(): void
    {
        $renderer = new AsciiRenderer();

        // 4x2 fixture → aspect 2.0; with ~2:1 cells, width=4 derives
        // round(4 / (2·2)) = 1 cell row.
        self::assertSame(
            $renderer->render($this->fixture(), 4, 1),
            $renderer->render($this->fixture(), 4),
        );
    }

    /**
     * The refusal is the shared {@see \SugarCraft\Image\Concerns\RenderValidationTrait}
     * block every rostered renderer mixes in, not an AsciiRenderer-local
     * check — one message for all eight consumers is what that trait buys.
     */
    public function testInvalidDimensionsThrow(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new AsciiRenderer())->render($this->fixture(), -1, 2);
    }

    /**
     * The ramp is an injectable knob so sugar-video's bridge can thread
     * its named tables through this canonical quantizer instead of forking it.
     * Glyphs index the GIVEN table; the default stays the frozen 15-step ramp.
     */
    public function testCustomRampSelectsGlyphsFromTheGivenTable(): void
    {
        $white = ImageSource::fromRgb("\xff\xff\xff", 1, 1);
        $black = ImageSource::fromRgb("\x00\x00\x00", 1, 1);

        // luma 255 → last char of whatever table is supplied.
        self::assertSame('b', (new AsciiRenderer(AsciiColorMode::Mono, 'ab'))->render($white, 1, 1));
        self::assertSame('z', (new AsciiRenderer(AsciiColorMode::Mono, 'xyz'))->render($white, 1, 1));
        // luma 0 → first char.
        self::assertSame('x', (new AsciiRenderer(AsciiColorMode::Mono, 'xyz'))->render($black, 1, 1));
        // default unchanged: the 15-step ramp's top and bottom.
        self::assertSame('@', (new AsciiRenderer(AsciiColorMode::Mono))->render($white, 1, 1));
        self::assertSame(' ', (new AsciiRenderer(AsciiColorMode::Mono))->render($black, 1, 1));
    }

    /**
     * An empty table cannot index a glyph — refuse at construction,
     * not mid-render on the first pixel.
     */
    public function testEmptyRampIsRefusedAtConstruction(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new AsciiRenderer(AsciiColorMode::Mono, '');
    }

    /**
     * The stock factory config ({@see \SugarCraft\Image\Mosaic::ascii()}:
     * Mono, frozen ramp, no bias, no dither, straight rows) answers the
     * EMPTY fingerprint, so the ascii poster key keeps the exact segment
     * shape it had before this renderer was a fingerprint provider —
     * legacy DiskCache entries for that path still hit.
     */
    public function testStockConfigAnswersAnEmptyFingerprint(): void
    {
        $renderer = new AsciiRenderer(AsciiColorMode::Mono);

        self::assertInstanceOf(ConfigFingerprintProvider::class, $renderer);
        self::assertSame('', $renderer->configFingerprint());
    }

    /**
     * Every byte-varying ctor knob rides a segment once it deviates: the
     * colour arm, the injected ramp, the bias, the kernel, the serpentine
     * walk — in ctor order, '|'-joined, the family shape.
     */
    public function testFingerprintCarriesEveryByteVaryingCtorSegment(): void
    {
        $renderer = new AsciiRenderer(AsciiColorMode::Ansi256, 'abc', 0.5, Dither::Stucki, true);

        self::assertMatchesRegularExpression(
            '/^color=ansi256\|ramp=[0-9a-f]{16}\|intensity=0\.5\|dither=stucki\|serpentine=1$/',
            $renderer->configFingerprint(),
        );
        self::assertSame(
            'color=ansi256|ramp=' . hash('xxh3', 'abc') . '|intensity=0.5|dither=stucki|serpentine=1',
            $renderer->configFingerprint(),
            'the ramp segment is its xxh3 digest, the Chafa binary/version shape',
        );
    }

    /**
     * Each knob discriminates on its own: a renderer that differs from the
     * stock config in ONE ctor argument must answer a non-empty fingerprint
     * no other single-knob change answers.
     */
    public function testEachByteVaryingKnobMovesTheFingerprintOnItsOwn(): void
    {
        $stock = (new AsciiRenderer(AsciiColorMode::Mono))->configFingerprint();

        $variants = [
            'color'      => new AsciiRenderer(AsciiColorMode::Ansi16),
            'ramp'       => new AsciiRenderer(AsciiColorMode::Mono, '@#*+-.:'),
            'intensity'  => new AsciiRenderer(AsciiColorMode::Mono, intensity: 0.5),
            'dither'     => new AsciiRenderer(AsciiColorMode::Mono, dither: Dither::Ordered),
            'serpentine' => new AsciiRenderer(AsciiColorMode::Mono, serpentine: true),
        ];

        $answers = [];
        foreach ($variants as $name => $renderer) {
            $fingerprint = $renderer->configFingerprint();
            self::assertNotSame($stock, $fingerprint, "{$name} must not fingerprint as the stock config");
            self::assertStringStartsWith($name . '=', $fingerprint, "{$name} answers its own named segment");
            $answers[$name] = $fingerprint;
        }

        self::assertCount(6, array_unique([$stock, ...$answers]), 'stock plus five single-knob arms are six distinct');
    }

    /**
     * The ramp is caller-supplied bytes, so it CANNOT be spliced raw into a
     * '|'-joined segment: a table containing the separator would alias a
     * different config's fingerprint (finding 005 one level down). The
     * digest leg makes that alias unconstructible.
     */
    public function testAnInjectedRampCannotSpoofTheSegmentGrammar(): void
    {
        self::assertNotSame(
            (new AsciiRenderer(AsciiColorMode::Mono, 'X|serpentine=1'))->configFingerprint(),
            (new AsciiRenderer(AsciiColorMode::Mono, 'X', serpentine: true))->configFingerprint(),
            'a ramp that spells a later segment must not collide with that segment',
        );
        self::assertStringNotContainsString(
            '|serpentine',
            (new AsciiRenderer(AsciiColorMode::Mono, 'X|serpentine=1'))->configFingerprint(),
            'no ramp byte may reach the segment grammar',
        );
    }

    public function testTheDecodeIsSharedAcrossRepaints(): void
    {
        // Rank 76 (008): the ASCII ramp resamples the source to one pixel per
        // cell on every call, so a still pane re-inflated per repaint. reset()
        // after intake so the count is this render's own, not the process's.
        $image = $this->fixture();
        self::assertGreaterThan(0, $image->width);
        DecodedImageCache::reset();

        $renderer = new AsciiRenderer();
        $first = $renderer->render($image, 4, 2);
        self::assertSame(1, DecodedImageCache::misses(), 'the first render decodes once');

        $second = $renderer->render($image, 4, 2);
        self::assertSame(1, DecodedImageCache::misses(), 'the repaint of identical bytes is a cache hit');
        self::assertSame($first, $second, 'the shared handle answers with the same ramp bytes');
    }
}
