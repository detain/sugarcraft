<?php

declare(strict_types=1);

namespace SugarCraft\CodeShot\Tests;

use SugarCraft\CodeShot\Theme;
use PHPUnit\Framework\TestCase;

final class ThemeTest extends TestCase
{
    public function testDarkThemeHasCorrectBackground(): void
    {
        $theme = Theme::dark();
        $this->assertSame('#0d1117', $theme->background);
    }

    public function testDarkThemeHasCorrectForeground(): void
    {
        $theme = Theme::dark();
        $this->assertSame('#c9d1d9', $theme->foreground);
    }

    public function testDarkThemeHasCorrectBorder(): void
    {
        $theme = Theme::dark();
        $this->assertSame('#30363d', $theme->border);
    }

    public function testDarkThemeHasCorrectShadow(): void
    {
        $theme = Theme::dark();
        $this->assertSame('rgba(0, 0, 0, 0.5)', $theme->shadow);
    }

    public function testDarkThemeHasCorrectLineNumber(): void
    {
        $theme = Theme::dark();
        $this->assertSame('#6e7681', $theme->lineNumber);
    }

    public function testDarkThemeHasCorrectWindowColors(): void
    {
        $theme = Theme::dark();
        $this->assertSame('#ff5f56', $theme->windowRed);
        $this->assertSame('#ffbd2e', $theme->windowYellow);
        $this->assertSame('#27c93f', $theme->windowGreen);
    }

    public function testDarkThemeHasDefaultFontFamily(): void
    {
        $theme = Theme::dark();
        $this->assertSame('Hack, "JetBrains Mono", Menlo, Consolas, monospace', $theme->fontFamily);
    }

    public function testDarkThemeHasDefaultFontSize(): void
    {
        $theme = Theme::dark();
        $this->assertSame(14.0, $theme->fontSize);
    }

    public function testDarkThemeHasDefaultLineHeight(): void
    {
        $theme = Theme::dark();
        $this->assertSame(1.4, $theme->lineHeight);
    }

    public function testLightThemeHasCorrectColors(): void
    {
        $theme = Theme::light();
        $this->assertSame('#f6f8fa', $theme->background);
        $this->assertSame('#24292f', $theme->foreground);
        $this->assertSame('#d0d7de', $theme->border);
        $this->assertSame('rgba(0, 0, 0, 0.15)', $theme->shadow);
        $this->assertSame('#8c959f', $theme->lineNumber);
        $this->assertSame('#ff5f56', $theme->windowRed);
        $this->assertSame('#ffbd2e', $theme->windowYellow);
        $this->assertSame('#27c93f', $theme->windowGreen);
    }

    public function testDraculaThemeUsesDraculaPalette(): void
    {
        $theme = Theme::dracula();
        $this->assertSame('#282a36', $theme->background);
        $this->assertSame('#f8f8f2', $theme->foreground);
        $this->assertSame('#44475a', $theme->border);
        $this->assertSame('#ff5555', $theme->windowRed);
        $this->assertSame('#f1fa8c', $theme->windowYellow);
        $this->assertSame('#50fa7b', $theme->windowGreen);
    }

    public function testTokyoNightThemeHasCorrectColors(): void
    {
        $theme = Theme::tokyoNight();
        $this->assertSame('#1a1b26', $theme->background);
        $this->assertSame('#a9b1d6', $theme->foreground);
        $this->assertSame('#414868', $theme->border);
        $this->assertSame('rgba(0, 0, 0, 0.5)', $theme->shadow);
        $this->assertSame('#565f89', $theme->lineNumber);
        $this->assertSame('#f7768e', $theme->windowRed);
        $this->assertSame('#e0af68', $theme->windowYellow);
        $this->assertSame('#9ece6a', $theme->windowGreen);
    }

    public function testNordThemeHasCorrectColors(): void
    {
        $theme = Theme::nord();
        $this->assertSame('#2e3440', $theme->background);
        $this->assertSame('#d8dee9', $theme->foreground);
        $this->assertSame('#4c566a', $theme->border);
        $this->assertSame('rgba(0, 0, 0, 0.4)', $theme->shadow);
        $this->assertSame('#4c566a', $theme->lineNumber);
        $this->assertSame('#bf616a', $theme->windowRed);
        $this->assertSame('#ebcb8b', $theme->windowYellow);
        $this->assertSame('#a3be8c', $theme->windowGreen);
    }

    public function testAllPresetsHaveReadonlyProperties(): void
    {
        $reflection = new \ReflectionClass(Theme::class);
        foreach (['background', 'foreground', 'border', 'shadow', 'lineNumber',
                     'windowRed', 'windowYellow', 'windowGreen',
                     'fontFamily', 'fontSize', 'lineHeight'] as $prop) {
            $property = $reflection->getProperty($prop);
            $this->assertTrue($property->isReadOnly(), "Property {$prop} should be readonly");
        }
    }

    public function testSyntaxTokenSlotsDefaultToNullOnBuiltInPresets(): void
    {
        // the built-in presets carry no syntax-token opinions, which is
        // exactly what keeps their rendered bytes identical to the pre-split
        // era — CodeHighlighter::forTheme() still applies its contrast
        // heuristic when the slots are null.
        $slots = ['keyword', 'string', 'number', 'comment', 'type'];
        foreach ([Theme::dark(), Theme::light(), Theme::dracula(), Theme::tokyoNight(), Theme::nord()] as $theme) {
            foreach ($slots as $slot) {
                $this->assertNull($theme->$slot, "Theme::{$slot} must default to null");
            }
        }
    }

    public function testSyntaxTokenSlotsAreReadonly(): void
    {
        $reflection = new \ReflectionClass(Theme::class);
        foreach (['keyword', 'string', 'number', 'comment', 'type'] as $prop) {
            $property = $reflection->getProperty($prop);
            $this->assertTrue($property->isReadOnly(), "Property {$prop} should be readonly");
            $this->assertTrue($property->getType()->allowsNull(), "Property {$prop} should be nullable");
        }
    }

    // -----------------------------------------------------------------
    // The construction door (candy-codeshot-003): a junk-valued Theme
    // is unrepresentable. Mutation pin: empty the ctor body again and
    // every arm below reddens.
    // -----------------------------------------------------------------

    /** @return array<string, string|float|null> every slot of a valid dark theme */
    private static function validArgs(): array
    {
        $t = Theme::dark();

        return [
            'background'   => $t->background,
            'foreground'   => $t->foreground,
            'border'       => $t->border,
            'shadow'       => $t->shadow,
            'lineNumber'   => $t->lineNumber,
            'windowRed'    => $t->windowRed,
            'windowYellow' => $t->windowYellow,
            'windowGreen'  => $t->windowGreen,
            'fontFamily'   => $t->fontFamily,
            'fontSize'     => $t->fontSize,
            'lineHeight'   => $t->lineHeight,
            'highlight'    => $t->highlight,
            'keyword'      => $t->keyword,
            'string'       => $t->string,
            'number'       => $t->number,
            'comment'      => $t->comment,
            'type'         => $t->type,
        ];
    }

    public static function colorSlotProvider(): iterable
    {
        foreach (['background', 'foreground', 'border', 'lineNumber',
                     'windowRed', 'windowYellow', 'windowGreen',
                     'highlight', 'keyword', 'string', 'number', 'comment', 'type'] as $slot) {
            yield $slot => [$slot];
        }
    }

    /**
     * @dataProvider colorSlotProvider
     */
    public function testNonHexColorIsRefusedInEverySlot(string $slot): void
    {
        // The register's crown payload: 'url(#evil3)' reached an SVG fill
        // attribute while PNG refused the same string — one door now
        // refuses it in every color slot, named.
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("Theme color slot {$slot} must be a #rgb, #rrggbb or #rrggbbaa hex color, got 'url(#evil3)'");

        new Theme(...array_merge(self::validArgs(), [$slot => 'url(#evil3)']));
    }

    /**
     * @dataProvider colorSlotProvider
     */
    public function testCssColorNameIsRefusedInEverySlot(string $slot): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("got 'red'");

        new Theme(...array_merge(self::validArgs(), [$slot => 'red']));
    }

    public function testHexSpellingsNormalizeToTheSixDigitForm(): void
    {
        // The loaders' own law, now the door's: #rgb expands, #rrggbbaa
        // truncates to its rgb pair, case folds — so every sink downstream
        // sees exactly what PngRenderer::allocateColor already demands.
        $theme = new Theme(...array_merge(self::validArgs(), [
            'background' => '#FFF',
            'foreground' => '#0D1117AB',
        ]));

        $this->assertSame('#ffffff', $theme->background);
        $this->assertSame('#0d1117', $theme->foreground);
    }

    public function testShadowMustBeAnRgbaShape(): void
    {
        // shadow rides into feDropShadow's flood-color verbatim; only a
        // numeric rgba() compositing value is paintable there.
        foreach (['red', 'rgb(0, 0, 0)', 'rgba(0, 0, 0)', 'rgba(0, 0, 0, 0.5) extra', 'hsla(0,0%,0%,.5)'] as $junk) {
            try {
                new Theme(...array_merge(self::validArgs(), ['shadow' => $junk]));
                $this->fail("shadow '{$junk}' must be refused");
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('Theme shadow must be an rgba(r, g, b, a) color', $e->getMessage());
            }
        }

        $ok = new Theme(...array_merge(self::validArgs(), ['shadow' => 'rgba(12, 34, 56, .25)']));
        $this->assertSame('rgba(12, 34, 56, .25)', $ok->shadow);
    }

    public function testOutOfRangeRgbaShadowComponentsAreRefused(): void
    {
        foreach (['rgba(256, 0, 0, 0.5)', 'rgba(0, 0, 300, 0.5)', 'rgba(0, 0, 0, 1.5)'] as $junk) {
            try {
                new Theme(...array_merge(self::validArgs(), ['shadow' => $junk]));
                $this->fail("shadow '{$junk}' must be refused");
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('components must be 0-255 with alpha 0-1', $e->getMessage());
            }
        }
    }

    public function testNegativeLineHeightIsRefused(): void
    {
        // The sign leg the doc-only alternative could not fix: positive
        // fontSize x negative lineHeight made the pixel-gate product
        // negative, so `> MAX_SVG_PIXELS` could never fire and the SVG
        // carried height="-13852" for a 1000-line input (measured at tip
        // before this door; the register cites the -13952 sibling run).
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Theme lineHeight must be a finite positive number, got -1');

        new Theme(...array_merge(self::validArgs(), ['lineHeight' => -1.0]));
    }

    public function testNanFontSizeIsRefused(): void
    {
        // width="NAN" in the emitted document (measured at tip before this
        // door): NaN defeats every comparison, gate included.
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/must be a finite positive number, got NAN/');

        new Theme(...array_merge(self::validArgs(), ['fontSize' => NAN]));
    }

    /**
     * @dataProvider nonPositiveTypographyProvider
     */
    public function testNonPositiveOrNonFiniteTypographyIsRefused(string $slot, float $value): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new Theme(...array_merge(self::validArgs(), [$slot => $value]));
    }

    /** @return iterable<string, array{0: string, 1: float}> */
    public static function nonPositiveTypographyProvider(): iterable
    {
        yield 'zero fontSize'      => ['fontSize', 0.0];
        yield 'negative fontSize'  => ['fontSize', -14.0];
        yield 'INF fontSize'       => ['fontSize', INF];
        yield '-INF fontSize'      => ['fontSize', -INF];
        yield 'zero lineHeight'    => ['lineHeight', 0.0];
        yield 'NaN lineHeight'     => ['lineHeight', NAN];
        yield 'INF lineHeight'     => ['lineHeight', INF];
    }

    public function testHostileFontFamilyFallsBackToTheHouseStack(): void
    {
        // Disclosed posture: fontFamily COERCES (the loaders' sanitizer
        // law — junk yields the house stack), colors and typography REFUSE.
        $theme = new Theme(...array_merge(self::validArgs(), [
            'fontFamily' => 'x" onload="evil()',
        ]));

        $this->assertSame('Hack, "JetBrains Mono", Menlo, Consolas, monospace', $theme->fontFamily);

        $kept = new Theme(...array_merge(self::validArgs(), [
            'fontFamily' => "Fira Code, 'Menlo', monospace",
        ]));
        $this->assertSame("Fira Code, 'Menlo', monospace", $kept->fontFamily);
    }

    public function testJunkValuedThemeCannotBeConstructedAtAll(): void
    {
        // The mutation pin in one arm: every register junk class at once.
        // With the empty-bodied ctor this constructed happily and the
        // renderers emitted fill="url(#evil3)" / a negative SVG height /
        // width="NAN" (all three measured at tip before this door); now no
        // Theme object exists to hand to any sink.
        try {
            new Theme(
                background: 'url(#evil3)',
                foreground: 'red',
                border: '#30363d/></svg><script>',
                shadow: 'javascript:alert(1)',
                lineNumber: '#6e7681" style="x',
                windowRed: 'oops',
                windowYellow: '#ffbd2e',
                windowGreen: '#27c93f',
                fontSize: NAN,
                lineHeight: -1.0,
            );
            $this->fail('a junk-valued Theme must not be constructible');
        } catch (\InvalidArgumentException $e) {
            // First slot checked wins; the type is the contract.
            $this->assertStringContainsString('Theme color slot background', $e->getMessage());
        }
    }
}
