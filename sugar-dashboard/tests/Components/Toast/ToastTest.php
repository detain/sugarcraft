<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Tests\Components\Toast;

use SugarCraft\Dashboard\Components\Toast\Toast;
use SugarCraft\Dashboard\Foundation\Item;
use SugarCraft\Dashboard\Foundation\Sizer;
use SugarCraft\Core\Util\Color;
use SugarCraft\Charts\Plot\Foundation\Theme;
use SugarCraft\Core\Util\Ansi;
use PHPUnit\Framework\TestCase;

final class ToastTest extends TestCase
{
    // ═══════════════════════════════════════════════════════════════
    // Interface conformance
    // ═══════════════════════════════════════════════════════════════

    public function testToastImplementsSizer(): void
    {
        $toast = Toast::new('Test message');
        $this->assertInstanceOf(Sizer::class, $toast);
    }

    public function testToastImplementsItem(): void
    {
        $toast = Toast::new('Test message');
        $this->assertInstanceOf(Item::class, $toast);
    }

    // ═══════════════════════════════════════════════════════════════
    // Basic rendering
    // ═══════════════════════════════════════════════════════════════

    public function testRenderReturnsNonEmpty(): void
    {
        $toast = Toast::new('Test message');
        $rendered = $toast->render();

        $this->assertNotSame('', $rendered);
    }

    public function testRenderContainsMessage(): void
    {
        $toast = Toast::new('Hello World');
        $rendered = $toast->render();

        $this->assertStringContainsString('Hello World', $rendered);
    }

    public function testRenderHasBorderChars(): void
    {
        $toast = Toast::new('Test');
        $rendered = $toast->render();

        // Should have box-drawing border
        $this->assertStringContainsString('╭', $rendered);
        $this->assertStringContainsString('╮', $rendered);
        $this->assertStringContainsString('╰', $rendered);
        $this->assertStringContainsString('╯', $rendered);
    }

    public function testRenderHasVerticalBorders(): void
    {
        $toast = Toast::new('Test');
        $rendered = $toast->render();

        $this->assertStringContainsString('│', $rendered);
    }

    // ═══════════════════════════════════════════════════════════════
    // Preset styles
    // ═══════════════════════════════════════════════════════════════

    public function testInfoFactory(): void
    {
        $toast = Toast::info('Information');
        $rendered = $toast->render();

        $this->assertStringContainsString('Information', $rendered);
        $this->assertStringContainsString('ℹ', $rendered);
    }

    public function testSuccessFactory(): void
    {
        $toast = Toast::success('Success!');
        $rendered = $toast->render();

        $this->assertStringContainsString('Success!', $rendered);
        // Icon is now supplied by the sugar-toast engine (U+2714 heavy check).
        $this->assertStringContainsString('✔', $rendered);
    }

    public function testWarningFactory(): void
    {
        $toast = Toast::warning('Warning');
        $rendered = $toast->render();

        $this->assertStringContainsString('Warning', $rendered);
        $this->assertStringContainsString('⚠', $rendered);
    }

    public function testErrorFactory(): void
    {
        $toast = Toast::error('Error occurred');
        $rendered = $toast->render();

        $this->assertStringContainsString('Error occurred', $rendered);
        $this->assertStringContainsString('✖', $rendered);
    }

    // ═══════════════════════════════════════════════════════════════
    // Title
    // ═══════════════════════════════════════════════════════════════

    public function testWithTitle(): void
    {
        $toast = Toast::new('Message')->withTitle('Title');
        $rendered = $toast->render();

        $this->assertStringContainsString('Title', $rendered);
        $this->assertStringContainsString('Message', $rendered);
    }

    public function testNullTitleRendersWithoutTitleLine(): void
    {
        $toast = Toast::new('Message');
        $rendered = $toast->render();

        // Should only have one content line with message
        $lines = explode("\n", $rendered);
        $contentLines = array_filter($lines, fn($l) => str_contains($l, '│'));
        $this->assertLessThanOrEqual(3, count($contentLines)); // top, content, bottom
    }

    // ═══════════════════════════════════════════════════════════════
    // Icon
    // ═══════════════════════════════════════════════════════════════

    public function testIconInMessage(): void
    {
        $toast = Toast::new('Message')->withIcon('★');
        $rendered = $toast->render();

        $this->assertStringContainsString('★', $rendered);
    }

    public function testDefaultToastRendersInfoIcon(): void
    {
        $toast = Toast::new('Message');
        $rendered = $toast->render();

        // Rendering now flows through the sugar-toast engine, which always
        // draws a severity icon; the neutral default maps to the Info type,
        // never the warning/error/success severities.
        $this->assertStringContainsString('ℹ', $rendered);
        $this->assertStringNotContainsString('✔', $rendered);
        $this->assertStringNotContainsString('⚠', $rendered);
        $this->assertStringNotContainsString('✖', $rendered);
    }

    // ═══════════════════════════════════════════════════════════════
    // Color handling
    // ═══════════════════════════════════════════════════════════════

    public function testBackgroundColorAddsAnsiCodes(): void
    {
        $toast = Toast::new('Test')
            ->withBackgroundColor(Color::ansi(9));
        $rendered = $toast->render();

        // Background color uses a 24-bit truecolor bg SGR (48;2;r;g;b).
        $this->assertStringContainsString('48;2;', $rendered);
    }

    public function testForegroundColorAddsAnsiCodes(): void
    {
        $toast = Toast::new('Test')
            ->withForegroundColor(Color::ansi(7));
        $rendered = $toast->render();

        // Foreground color uses a 24-bit truecolor fg SGR (38;2;r;g;b).
        $this->assertStringContainsString('38;2;', $rendered);
    }

    public function testBorderColorAddsAnsiCodes(): void
    {
        $toast = Toast::new('Test')
            ->withBorderColor(Color::ansi(9));
        $rendered = $toast->render();

        $this->assertMatchesRegularExpression('/\x1b\[/', $rendered);
    }

    // ═══════════════════════════════════════════════════════════════
    // D-152 (finding 172): one composite per allocation, shared legs
    // ═══════════════════════════════════════════════════════════════

    public function testBuiltLinesAreMemoisedPerWidth(): void
    {
        $toast = Toast::info('memo probe')->setSize(40, 0);
        // Prime the real pipeline first so widths agree.
        self::assertNotSame('', $toast->render());

        $memo = new \ReflectionProperty(Toast::class, 'lineMemo');
        $memoWidth = new \ReflectionProperty(Toast::class, 'memoWidth');
        $memo->setValue($toast, ['SENTINEL-LINE']);
        $memoWidth->setValue($toast, 40);

        // render() and innerSize() must consume the cache at the same width
        // instead of re-driving the engine (the old 2-3 composites per frame):
        self::assertSame('SENTINEL-LINE', $toast->render());
        self::assertSame(40, $toast->innerSize()[0]);

        // A different allocation misses the memo and rebuilds for real.
        $wider = $toast->setSize(60, 0);
        self::assertStringNotContainsString('SENTINEL-LINE', $wider->render());
    }

    public function testRenderAndInnerSizeAgreeByteForByteInAnyOrder(): void
    {
        $toast = Toast::warning('agreement check')->setSize(30, 0);
        self::assertSame($toast->render(), $toast->render());
        $sizeFirst = Toast::warning('agreement check')->setSize(30, 0);
        $sizeFirst->innerSize();
        self::assertSame($toast->render(), $sizeFirst->render());
        self::assertSame(count(explode("\n", $toast->render())), $sizeFirst->innerSize()[1]);
    }

    public function testColorResetAtEnd(): void
    {
        $toast = Toast::new('Test')
            ->withBackgroundColor(Color::ansi(9))
            ->withForegroundColor(Color::ansi(7));
        $rendered = $toast->render();

        $this->assertStringEndsWith("\x1b[0m", $rendered);
    }

    // ═══════════════════════════════════════════════════════════════
    // Max width
    // ═══════════════════════════════════════════════════════════════

    public function testMaxWidthConstraint(): void
    {
        $toast = Toast::new('Short message')->withMaxWidth(20);
        $rendered = $toast->render();

        $lines = explode("\n", $rendered);
        foreach ($lines as $line) {
            // Strip the per-cell SGR escapes so the assertion measures the
            // visible cell width of the box, not the styled byte length.
            $visible = preg_replace('/\x1b\[[0-9;]*m/', '', $line);
            $this->assertLessThanOrEqual(20, mb_strlen($visible, 'UTF-8'));
        }
    }

    public function testLongMessageRespectsMaxWidth(): void
    {
        $toast = Toast::new(str_repeat('word ', 30))->withMaxWidth(30);
        $rendered = $toast->render();

        // Should wrap
        $lines = explode("\n", $rendered);
        $this->assertGreaterThan(2, count($lines));
    }

    // ═══════════════════════════════════════════════════════════════
    // Size handling
    // ═══════════════════════════════════════════════════════════════

    public function testSetSizeReturnsNewInstance(): void
    {
        $original = Toast::new('Test');
        $resized = $original->setSize(40, 5);

        $this->assertNotSame($original, $resized);
    }

    public function testSetSizeAffectsOutput(): void
    {
        $toast = Toast::new('Test message')->setSize(50, 5);
        $rendered = $toast->render();

        $this->assertNotSame('', $rendered);
    }

    // ═══════════════════════════════════════════════════════════════
    // Text wrapping
    // ═══════════════════════════════════════════════════════════════

    public function testLongMessageWraps(): void
    {
        $toast = Toast::new('This is a very long message that should wrap to multiple lines within the toast container.');
        $rendered = $toast->render();

        $lines = explode("\n", $rendered);
        // Should have more than 3 lines (top, one content, bottom)
        $this->assertGreaterThan(3, count($lines));
    }

    public function testShortMessageSingleLine(): void
    {
        $toast = Toast::new('Hi');
        $rendered = $toast->render();

        $lines = explode("\n", $rendered);
        // Just top border, content, bottom border
        $this->assertLessThanOrEqual(3, count($lines));
    }

    // ═══════════════════════════════════════════════════════════════
    // Withers / fluent API
    // ═══════════════════════════════════════════════════════════════

    public function testWithMessageReturnsNewInstance(): void
    {
        $original = Toast::new('Original');
        $updated = $original->withMessage('Updated');

        $this->assertNotSame($original, $updated);
        $this->assertStringContainsString('Updated', $updated->render());
    }

    public function testWithTitleReturnsNewInstance(): void
    {
        $original = Toast::new('Message');
        $updated = $original->withTitle('New Title');

        $this->assertNotSame($original, $updated);
    }

    public function testWithBackgroundColorReturnsNewInstance(): void
    {
        $original = Toast::new('Test');
        $updated = $original->withBackgroundColor(Color::ansi(9));

        $this->assertNotSame($original, $updated);
    }

    public function testWithForegroundColorReturnsNewInstance(): void
    {
        $original = Toast::new('Test');
        $updated = $original->withForegroundColor(Color::ansi(7));

        $this->assertNotSame($original, $updated);
    }

    public function testWithBorderColorReturnsNewInstance(): void
    {
        $original = Toast::new('Test');
        $updated = $original->withBorderColor(Color::ansi(9));

        $this->assertNotSame($original, $updated);
    }

    public function testWithIconReturnsNewInstance(): void
    {
        $original = Toast::new('Test');
        $updated = $original->withIcon('★');

        $this->assertNotSame($original, $updated);
    }

    public function testWithMaxWidthReturnsNewInstance(): void
    {
        $original = Toast::new('Test');
        $updated = $original->withMaxWidth(40);

        $this->assertNotSame($original, $updated);
    }

    public function testOriginalUnchangedAfterWithMessage(): void
    {
        $original = Toast::new('Original');
        $original->withMessage('Changed');
        $rendered = $original->render();

        $this->assertStringContainsString('Original', $rendered);
        $this->assertStringNotContainsString('Changed', $rendered);
    }

    // ═══════════════════════════════════════════════════════════════
    // Inner size calculation
    // ═══════════════════════════════════════════════════════════════

    public function testGetInnerSizeReturnsCorrectDimensions(): void
    {
        $toast = Toast::new('Test message');
        [$w, $h] = $toast->innerSize();

        $this->assertGreaterThan(0, $w);
        $this->assertGreaterThan(0, $h);
    }

    public function testGetInnerSizeWithTitleIncreasesHeight(): void
    {
        $toastNoTitle = Toast::new('Message');
        $toastWithTitle = Toast::new('Message')->withTitle('Title');

        [, $h1] = $toastNoTitle->innerSize();
        [, $h2] = $toastWithTitle->innerSize();

        $this->assertGreaterThan($h1, $h2);
    }

    public function testGetInnerSizeWithLongMessage(): void
    {
        $toast = Toast::new(str_repeat('word ', 20));
        [, $h] = $toast->innerSize();

        // Long message should increase height due to wrapping
        $this->assertGreaterThan(3, $h);
    }

    // ═══════════════════════════════════════════════════════════════
    // Edge cases
    // ═══════════════════════════════════════════════════════════════

    public function testEmptyMessage(): void
    {
        $toast = Toast::new('');
        $rendered = $toast->render();

        $this->assertNotSame('', $rendered);
    }

    public function testUnicodeMessage(): void
    {
        $toast = Toast::new('日本語メッセージ');
        $rendered = $toast->render();

        $this->assertStringContainsString('日本語メッセージ', $rendered);
    }

    public function testSpecialCharsMessage(): void
    {
        $toast = Toast::new('Test <tag> & "quotes"');
        $rendered = $toast->render();

        $this->assertStringContainsString('Test <tag> & "quotes"', $rendered);
    }

    public function testMessageWithNewlines(): void
    {
        $toast = Toast::new("Line 1\nLine 2");
        $rendered = $toast->render();

        // Should handle multi-line input gracefully
        $this->assertNotSame('', $rendered);
    }

    // ═══════════════════════════════════════════════════════════════
    // Theme seam (finding 136): the presets are overridable, not frozen hex
    // ═══════════════════════════════════════════════════════════════

    /**
     * @return iterable<string, array{0: callable(?Theme): Toast, 1: string, 2: string, 3: string}>
     */
    public static function provideThemedPresets(): iterable
    {
        // [factory, built-in box-fill SGR, built-in border SGR, Theme::dark() border SGR]
        yield 'new'     => [static fn (?Theme $t): Toast => Toast::new('note', $t),     '48;2;31;41;55', '38;2;55;65;81',   '38;2;122;162;247'];
        yield 'info'    => [static fn (?Theme $t): Toast => Toast::info('note', $t),    '48;2;30;58;95', '38;2;59;130;246', '38;2;122;162;247'];
        yield 'success' => [static fn (?Theme $t): Toast => Toast::success('note', $t), '48;2;5;46;22',  '38;2;34;197;94',  '38;2;158;206;106'];
        yield 'warning' => [static fn (?Theme $t): Toast => Toast::warning('note', $t), '48;2;69;26;3',  '38;2;245;158;11', '38;2;224;175;104'];
        yield 'error'   => [static fn (?Theme $t): Toast => Toast::error('note', $t),   '48;2;69;10;10', '38;2;239;68;68',  '38;2;247;118;142'];
    }

    /**
     * Every preset answers to a theme, and the severity keeps its own edge
     * colour: the theme's warning slot themes a warning, not one flat accent.
     *
     * @dataProvider provideThemedPresets
     *
     * @param callable(?Theme): Toast $make
     */
    public function testEveryPresetIsThemeOverridable(
        callable $make,
        string $builtInFill,
        string $builtInBorder,
        string $themedBorder,
    ): void {
        $theme = Theme::dark();

        $plain = $make(null)->render();
        $this->assertStringContainsString($builtInFill, $plain, 'an un-themed preset keeps its built-in palette');
        $this->assertStringContainsString($builtInBorder, $plain);

        $themed = $make($theme)->render();
        // Theme::dark(): background #1A1B26, foreground #C0CAF5.
        $this->assertStringContainsString('48;2;26;27;38', $themed, 'theme background is the box fill');
        $this->assertStringContainsString('38;2;192;202;245', $themed, 'theme foreground is the text colour');
        $this->assertStringContainsString($themedBorder, $themed, 'border follows the theme slot for the severity');
        $this->assertStringNotContainsString($builtInFill, $themed, 'the built-in fill is gone, not layered under the theme');
        $this->assertStringNotContainsString($builtInBorder, $themed);
        $this->assertStringContainsString('note', $themed, 'theming changes colours, never content');
    }

    /**
     * The two seam routes are one seam: passing the theme to the factory and
     * applying it afterwards must not be two code paths that can drift.
     */
    public function testThemeArgumentAndWithThemeAgreeByteForByte(): void
    {
        $theme = Theme::dracula();

        $pairs = [
            'new'     => [Toast::new('body', $theme), Toast::new('body')->withTheme($theme)],
            'info'    => [Toast::info('body', $theme), Toast::info('body')->withTheme($theme)],
            'success' => [Toast::success('body', $theme), Toast::success('body')->withTheme($theme)],
            'warning' => [Toast::warning('body', $theme), Toast::warning('body')->withTheme($theme)],
            'error'   => [Toast::error('body', $theme), Toast::error('body')->withTheme($theme)],
        ];

        foreach ($pairs as $preset => [$viaArgument, $viaWither]) {
            $this->assertSame(
                $viaWither->setSize(40, 0)->render(),
                $viaArgument->setSize(40, 0)->render(),
                "preset {$preset}: the factory argument and withTheme() are the same seam",
            );
        }
    }

    public function testWithThemeCarriesContentAndOnlyRestylesColours(): void
    {
        $toast = Toast::error('body text')
            ->withTitle('Head')
            ->withIcon('★')
            ->withMaxWidth(30);

        $themed = $toast->withTheme(Theme::dark())->setSize(30, 0);
        $plain = $toast->setSize(30, 0);

        $this->assertNotSame($toast, $themed);
        $this->assertSame(
            $plain->innerSize(),
            $themed->innerSize(),
            'theming is a colour change, not a layout change',
        );

        $rendered = $themed->render();
        $this->assertStringContainsString('Head', $rendered);
        $this->assertStringContainsString('body text', $rendered);
        $this->assertStringContainsString('★', $rendered);
        $this->assertStringContainsString('✖', $rendered, 'the engine severity icon is untouched by the theme');
        // Theme::dark(): error #F7768E is the border of an error toast.
        $this->assertStringContainsString('38;2;247;118;142', $rendered);
        $this->assertStringNotContainsString('38;2;239;68;68', $rendered, 'the built-in error red is replaced');
    }

    public function testWithThemeIsIdempotentAndLeavesTheReceiverAlone(): void
    {
        $theme = Theme::oneDark();
        $toast = Toast::info('stable');
        $once = $toast->withTheme($theme);

        $this->assertSame($once->render(), $once->withTheme($theme)->render());
        $this->assertStringContainsString('38;2;59;130;246', $toast->render(), 'the un-themed receiver is unchanged');
    }

    // ═══════════════════════════════════════════════════════════════
    // Icon constructor slot (finding 251): honoured, therefore not vestigial
    // ═══════════════════════════════════════════════════════════════

    /**
     * The `icon` constructor slot is the storage behind withIcon(), and it
     * reaches the wire: the engine paints its OWN severity icon from the type,
     * so this is a second, caller-owned glyph. Pinned against the constructor
     * directly, because "vestigial" is only true if the slot never lands in
     * the render.
     */
    public function testIconConstructorSlotIsHonouredByTheRenderer(): void
    {
        $withIcon = new Toast(message: 'Body text', icon: '◆');
        $withoutIcon = new Toast(message: 'Body text');

        $this->assertStringContainsString('◆', $withIcon->render());
        $this->assertStringNotContainsString('◆', $withoutIcon->render(), 'the glyph is the caller\'s, never a built-in');
        $this->assertStringContainsString('ℹ', $withIcon->render(), 'the engine severity icon still draws alongside it');
    }

    public function testIconSurvivesEveryOtherWither(): void
    {
        $toast = Toast::new('Body')->withIcon('◆');

        $carried = $toast
            ->withTitle('Head')
            ->withMessage('Other body')
            ->withMaxWidth(42)
            ->withBackgroundColor(Color::ansi(4))
            ->withForegroundColor(Color::ansi(7))
            ->withBorderColor(Color::ansi(6))
            ->withTheme(Theme::dark());

        $this->assertStringContainsString('◆', $carried->render(), 'no wither may drop the caller\'s icon');
    }
}
