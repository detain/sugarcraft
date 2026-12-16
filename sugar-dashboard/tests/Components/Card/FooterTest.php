<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Tests\Components\Card;

use SugarCraft\Dashboard\Components\Card\Footer;
use SugarCraft\Dashboard\Foundation\Item;
use SugarCraft\Dashboard\Foundation\Sizer;
use SugarCraft\Dashboard\Layout\HAlign;
use SugarCraft\Core\Util\Color;
use PHPUnit\Framework\TestCase;

final class FooterTest extends TestCase
{
    // ═══════════════════════════════════════════════════════════════
    // Interface conformance
    // ═══════════════════════════════════════════════════════════════

    public function testFooterImplementsSizer(): void
    {
        $footer = Footer::new();
        $this->assertInstanceOf(Sizer::class, $footer);
    }

    public function testFooterImplementsItem(): void
    {
        $footer = Footer::new();
        $this->assertInstanceOf(Item::class, $footer);
    }

    // ═══════════════════════════════════════════════════════════════
    // Basic rendering
    // ═══════════════════════════════════════════════════════════════

    public function testRenderReturnsNonEmpty(): void
    {
        $footer = Footer::new();
        $rendered = $footer->render();

        $this->assertNotSame('', $rendered);
    }

    public function testRenderContainsContent(): void
    {
        $footer = Footer::new('Hello World');
        $rendered = $footer->render();

        $this->assertStringContainsString('Hello World', $rendered);
    }

    public function testRenderHasBorderChars(): void
    {
        $footer = Footer::new('Test');
        $rendered = $footer->render();

        // Default has top border
        $this->assertStringContainsString('─', $rendered);
    }

    // ═══════════════════════════════════════════════════════════════
    // Copyright factory
    // ═══════════════════════════════════════════════════════════════

    public function testCopyrightFactory(): void
    {
        $footer = Footer::copyright('Acme Inc');
        $rendered = $footer->render();

        $this->assertStringContainsString('©', $rendered);
        $this->assertStringContainsString('Acme Inc', $rendered);
    }

    public function testCopyrightWithoutHolder(): void
    {
        $footer = Footer::copyright();
        $rendered = $footer->render();

        $this->assertStringContainsString('©', $rendered);
        $this->assertStringContainsString('All rights reserved', $rendered);
    }

    // ═══════════════════════════════════════════════════════════════
    // Alignment handling
    // ═══════════════════════════════════════════════════════════════

    public function testWithAlignLeft(): void
    {
        $footer = Footer::new('Test')->withAlign(HAlign::Left);
        $rendered = $footer->render();

        $this->assertStringContainsString('Test', $rendered);
    }

    public function testWithAlignCenter(): void
    {
        $footer = Footer::new('Test')->withAlign(HAlign::Center);
        $rendered = $footer->render();

        $this->assertStringContainsString('Test', $rendered);
    }

    public function testWithAlignRight(): void
    {
        $footer = Footer::new('Test')->withAlign(HAlign::Right);
        $rendered = $footer->render();

        $this->assertStringContainsString('Test', $rendered);
    }

    // ═══════════════════════════════════════════════════════════════
    // Color handling
    // ═══════════════════════════════════════════════════════════════

    public function testBorderColorAddsAnsiCodes(): void
    {
        $footer = Footer::new()
            ->withBorderColor(Color::ansi(9));
        $rendered = $footer->render();

        $this->assertMatchesRegularExpression('/\x1b\[/', $rendered);
    }

    public function testTextColorAddsAnsiCodes(): void
    {
        $footer = Footer::new('Test')
            ->withTextColor(Color::ansi(12));
        $rendered = $footer->render();

        $this->assertMatchesRegularExpression('/\x1b\[/', $rendered);
    }

    public function testBgColorAddsAnsiCodes(): void
    {
        $footer = Footer::new()
            ->withBgColor(Color::ansi(9));
        $rendered = $footer->render();

        $this->assertMatchesRegularExpression('/\x1b\[/', $rendered);
    }

    // ═══════════════════════════════════════════════════════════════
    // Border position handling
    // ═══════════════════════════════════════════════════════════════

    public function testBorderPositionTop(): void
    {
        $footer = Footer::new('Test')->withBorderPosition('top');
        $rendered = $footer->render();

        // Should have border at top
        $lines = explode("\n", $rendered);
        $this->assertStringContainsString('─', $lines[0]);
    }

    public function testBorderPositionBottom(): void
    {
        $footer = Footer::new('Test')->withBorderPosition('bottom');
        $rendered = $footer->render();

        // Should have border at bottom
        $lines = explode("\n", $rendered);
        $this->assertStringContainsString('─', array_pop($lines));
    }

    public function testBorderPositionBoth(): void
    {
        $footer = Footer::new('Test')->withBorderPosition('both');
        $rendered = $footer->render();

        // Should have border at top and bottom
        $lines = explode("\n", $rendered);
        $this->assertStringContainsString('─', $lines[0]);
        $this->assertStringContainsString('─', array_pop($lines));
    }

    public function testBorderPositionNone(): void
    {
        $footer = Footer::new('Test')->withBorderPosition('none');
        $rendered = $footer->render();

        // Should not have border
        $this->assertStringNotContainsString('─', $rendered);
    }

    // ═══════════════════════════════════════════════════════════════
    // Size handling
    // ═══════════════════════════════════════════════════════════════

    public function testSetSizeReturnsNewInstance(): void
    {
        $original = Footer::new();
        $resized = $original->setSize(80, 24);

        $this->assertNotSame($original, $resized);
    }

    public function testSetSizeAffectsOutput(): void
    {
        $footer = Footer::new('Test content')->setSize(80, 24);
        $rendered = $footer->render();

        $this->assertNotSame('', $rendered);
    }

    // ═══════════════════════════════════════════════════════════════
    // Withers / fluent API
    // ═══════════════════════════════════════════════════════════════

    public function testWithContentReturnsNewInstance(): void
    {
        $original = Footer::new('Original');
        $updated = $original->withContent('Updated');

        $this->assertNotSame($original, $updated);
        $this->assertStringContainsString('Updated', $updated->render());
    }

    public function testOriginalUnchangedAfterWithContent(): void
    {
        $original = Footer::new('Original');
        $original->withContent('Changed');
        $rendered = $original->render();

        $this->assertStringContainsString('Original', $rendered);
        $this->assertStringNotContainsString('Changed', $rendered);
    }

    // ═══════════════════════════════════════════════════════════════
    // Inner size calculation
    // ═══════════════════════════════════════════════════════════════

    public function testGetInnerSizeReturnsCorrectDimensions(): void
    {
        $footer = Footer::new();
        [$w, $h] = $footer->innerSize();

        $this->assertGreaterThan(0, $w);
        $this->assertGreaterThanOrEqual(1, $h);
    }

    public function testGetInnerSizeWithBorderBoth(): void
    {
        $footer = Footer::new()->withBorderPosition('both');
        [, $h] = $footer->innerSize();

        // Should have top border line + content line + bottom border line = 3
        $this->assertSame(3, $h);
    }

    // ═══════════════════════════════════════════════════════════════
    // Edge cases
    // ═══════════════════════════════════════════════════════════════

    public function testEmptyContent(): void
    {
        $footer = Footer::new('');
        $rendered = $footer->render();

        $this->assertNotSame('', $rendered);
    }

    public function testLongContentTruncates(): void
    {
        $footer = Footer::new('This is a very long footer content that should be truncated.');
        $footer = $footer->setSize(30, 3);
        $rendered = $footer->render();

        // Content should be truncated
        $lines = explode("\n", $rendered);
        $this->assertLessThanOrEqual(30, \SugarCraft\Core\Util\Width::string($lines[1]));
    }

    public function testUnicodeContent(): void
    {
        $footer = Footer::new('© 2026 日本語');
        $rendered = $footer->render();

        $this->assertStringContainsString('日本語', $rendered);
    }

    // ═══════════════════════════════════════════════════════════════
    // D-147 enum convergence: accept-both with a loud unknown
    // ═══════════════════════════════════════════════════════════════

    public function testEnumAlignRendersByteIdenticalToLegacyString(): void
    {
        $viaEnum = Footer::new('D-147')->withAlign(\SugarCraft\Dashboard\Layout\HAlign::Center)->setSize(40, 2)->render();

        $notices = [];
        set_error_handler(static function (int $errno, string $message) use (&$notices): bool {
            if ($errno !== E_USER_DEPRECATED) {
                return false;
            }
            $notices[] = $message;

            return true;
        });
        try {
            $viaString = Footer::new('D-147')->withAlign('center')->setSize(40, 2)->render();
        } finally {
            restore_error_handler();
        }

        self::assertSame($viaString, $viaEnum);
        self::assertSame(
            ['Passing the string "center" as footer alignment is deprecated; pass SugarCraft\Dashboard\Layout\HAlign::Center instead.'],
            $notices,
        );
    }

    public function testUnknownAlignThrowsAtTheBoundary(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown footer alignment "sideways"');

        Footer::new('x')->withAlign('sideways');
    }

    public function testEnumAlignArmsPlaceContentExactly(): void
    {
        // Default allocation is 80 columns; line 0 is the top border, line 1
        // the (uncolored) content line. Position-exact so no arm can be
        // silently swapped — the legacy tests only assert containment.
        $line = static fn (\SugarCraft\Dashboard\Layout\HAlign $align): string => explode(
            "\n",
            Footer::new('AB')->withAlign($align)->render(),
        )[1];

        self::assertSame('AB' . str_repeat(' ', 78), $line(\SugarCraft\Dashboard\Layout\HAlign::Left));
        self::assertSame(str_repeat(' ', 78) . 'AB', $line(\SugarCraft\Dashboard\Layout\HAlign::Right));
        self::assertSame(str_repeat(' ', 39) . 'AB' . str_repeat(' ', 39), $line(\SugarCraft\Dashboard\Layout\HAlign::Center));
    }
}