<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Tests\Components\Modal;

use PHPUnit\Framework\Attributes\DataProvider;
use SugarCraft\Dashboard\Components\Modal\Notification;
use SugarCraft\Dashboard\Foundation\Item;
use SugarCraft\Dashboard\Foundation\Sizer;
use SugarCraft\Core\Util\Color;
use SugarCraft\Core\Util\Ansi;
use SugarCraft\Core\Util\Width;
use PHPUnit\Framework\TestCase;

final class NotificationTest extends TestCase
{
    // ═══════════════════════════════════════════════════════════════
    // Interface conformance
    // ═══════════════════════════════════════════════════════════════

    public function testNotificationImplementsSizer(): void
    {
        $notification = Notification::new('Message');
        $this->assertInstanceOf(Sizer::class, $notification);
    }

    public function testNotificationImplementsItem(): void
    {
        $notification = Notification::new('Message');
        $this->assertInstanceOf(Item::class, $notification);
    }

    // ═══════════════════════════════════════════════════════════════
    // Basic rendering
    // ═══════════════════════════════════════════════════════════════

    public function testRenderReturnsNonEmpty(): void
    {
        $notification = Notification::new('Message');
        $rendered = $notification->render();

        $this->assertNotSame('', $rendered);
    }

    public function testRenderContainsMessage(): void
    {
        $notification = Notification::new('Hello World');
        $rendered = $notification->render();

        $this->assertStringContainsString('Hello World', $rendered);
    }

    // ═══════════════════════════════════════════════════════════════
    // Box-drawing characters
    // ═══════════════════════════════════════════════════════════════

    public function testRenderContainsBoxCharacters(): void
    {
        $notification = Notification::new('Test');
        $rendered = $notification->render();

        $this->assertStringContainsString('╔', $rendered);
        $this->assertStringContainsString('╗', $rendered);
        $this->assertStringContainsString('║', $rendered);
        $this->assertStringContainsString('╚', $rendered);
        $this->assertStringContainsString('╝', $rendered);
        $this->assertStringContainsString('═', $rendered);
    }

    // ═══════════════════════════════════════════════════════════════
    // Preset styles
    // ═══════════════════════════════════════════════════════════════

    public function testSuccessFactory(): void
    {
        $notification = Notification::success('Operation completed');
        $rendered = $notification->render();

        $this->assertStringContainsString('Operation completed', $rendered);
        $this->assertStringContainsString('Success', $rendered);
        $this->assertStringContainsString('✓', $rendered);
    }

    public function testWarningFactory(): void
    {
        $notification = Notification::warning('Be careful');
        $rendered = $notification->render();

        $this->assertStringContainsString('Be careful', $rendered);
        $this->assertStringContainsString('Warning', $rendered);
        $this->assertStringContainsString('⚠', $rendered);
    }

    public function testErrorFactory(): void
    {
        $notification = Notification::error('Something went wrong');
        $rendered = $notification->render();

        $this->assertStringContainsString('Something went wrong', $rendered);
        $this->assertStringContainsString('Error', $rendered);
        $this->assertStringContainsString('✕', $rendered);
    }

    public function testInfoFactory(): void
    {
        $notification = Notification::info('Here is some info');
        $rendered = $notification->render();

        $this->assertStringContainsString('Here is some info', $rendered);
        $this->assertStringContainsString('Info', $rendered);
        $this->assertStringContainsString('ℹ', $rendered);
    }

    // ═══════════════════════════════════════════════════════════════
    // Color handling
    // ═══════════════════════════════════════════════════════════════

    public function testColorAddsAnsiCodes(): void
    {
        $notification = Notification::new('Test')
            ->withBorderColor(Color::ansi(9));
        $rendered = $notification->render();

        $this->assertMatchesRegularExpression('/\x1b\[/', $rendered);
    }

    public function testBackgroundColorAddsAnsiCodes(): void
    {
        $notification = Notification::new('Test')
            ->withBackgroundColor(Color::ansi(8));
        $rendered = $notification->render();

        $this->assertMatchesRegularExpression('/\x1b\[/', $rendered);
    }

    public function testTitleColorAddsAnsiCodes(): void
    {
        $notification = Notification::new('Test')
            ->withTitle('Title')
            ->withTitleColor(Color::ansi(12));
        $rendered = $notification->render();

        $this->assertMatchesRegularExpression('/\x1b\[/', $rendered);
    }

    public function testMessageColorAddsAnsiCodes(): void
    {
        $notification = Notification::new('Test')
            ->withMessageColor(Color::ansi(7));
        $rendered = $notification->render();

        $this->assertMatchesRegularExpression('/\x1b\[/', $rendered);
    }

    public function testColorResetAtEnd(): void
    {
        $notification = Notification::new('Test')
            ->withBorderColor(Color::ansi(9))
            ->withBackgroundColor(Color::ansi(8));
        $rendered = $notification->render();

        $this->assertStringEndsWith("\x1b[0m", $rendered);
    }

    // ═══════════════════════════════════════════════════════════════
    // Size handling
    // ═══════════════════════════════════════════════════════════════

    public function testSetSizeReturnsNewInstance(): void
    {
        $original = Notification::new('Message');
        $resized = $original->setSize(50, 10);

        $this->assertNotSame($original, $resized);
    }

    public function testWidthAllocation(): void
    {
        $notification = Notification::new('Message')->setSize(60, 10);
        [$w, ] = $notification->innerSize();

        $this->assertGreaterThanOrEqual(60, $w);
    }

    // ═══════════════════════════════════════════════════════════════
    // Withers / fluent API
    // ═══════════════════════════════════════════════════════════════

    public function testWithMessageReturnsNewInstance(): void
    {
        $original = Notification::new('Original');
        $updated = $original->withMessage('Updated');

        $this->assertNotSame($original, $updated);
        $this->assertStringContainsString('Updated', $updated->render());
    }

    public function testWithTitleReturnsNewInstance(): void
    {
        $original = Notification::new('Message');
        $updated = $original->withTitle('New Title');

        $this->assertNotSame($original, $updated);
        $this->assertStringContainsString('New Title', $updated->render());
    }

    public function testWithBorderColorReturnsNewInstance(): void
    {
        $original = Notification::new('Message');
        $updated = $original->withBorderColor(Color::ansi(9));

        $this->assertNotSame($original, $updated);
    }

    public function testWithBackgroundColorReturnsNewInstance(): void
    {
        $original = Notification::new('Message');
        $updated = $original->withBackgroundColor(Color::ansi(8));

        $this->assertNotSame($original, $updated);
    }

    public function testWithTitleColorReturnsNewInstance(): void
    {
        $original = Notification::new('Message');
        $updated = $original->withTitleColor(Color::ansi(12));

        $this->assertNotSame($original, $updated);
    }

    public function testWithMessageColorReturnsNewInstance(): void
    {
        $original = Notification::new('Message');
        $updated = $original->withMessageColor(Color::ansi(7));

        $this->assertNotSame($original, $updated);
    }

    public function testWithIconReturnsNewInstance(): void
    {
        $original = Notification::new('Message');
        $updated = $original->withIcon('★');

        $this->assertNotSame($original, $updated);
        $this->assertStringContainsString('★', $updated->render());
    }

    public function testOriginalUnchangedAfterWithMessage(): void
    {
        $original = Notification::new('Original');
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
        $notification = Notification::new('Message');
        [$w, $h] = $notification->innerSize();

        $this->assertGreaterThan(0, $w);
        $this->assertGreaterThan(0, $h);
    }

    public function testGetInnerSizeWithTitleHasExtraLine(): void
    {
        $notificationNoTitle = Notification::new('Message');
        $notificationWithTitle = Notification::new('Message')->withTitle('Title');

        [, $hNoTitle] = $notificationNoTitle->innerSize();
        [, $hWithTitle] = $notificationWithTitle->innerSize();

        $this->assertGreaterThan($hNoTitle, $hWithTitle);
    }

    public function testGetInnerSizeWithIconShowsTitleLine(): void
    {
        $notificationNoIcon = Notification::new('Message')->withTitle('Title');
        $notificationWithIcon = Notification::new('Message')->withTitle('Title')->withIcon('★');

        [, $hNoIcon] = $notificationNoIcon->innerSize();
        [, $hWithIcon] = $notificationWithIcon->innerSize();

        // Both should be same height since icon is part of title line
        $this->assertSame($hNoIcon, $hWithIcon);
    }

    // ═══════════════════════════════════════════════════════════════
    // Word wrapping
    // ═══════════════════════════════════════════════════════════════

    public function testLongMessageGetsWrapped(): void
    {
        $notification = Notification::new(str_repeat('word ', 50));
        $rendered = $notification->render();

        // Should wrap to multiple lines
        $lines = explode("\n", $rendered);
        $this->assertGreaterThan(1, count($lines));
    }

    public function testEmptyTitleRendersWithoutTitleLine(): void
    {
        $notification = Notification::new('Content');
        $rendered = $notification->render();

        // Should only have top, content, and bottom borders - no separate title line
        $contentLineCount = 0;
        foreach (explode("\n", $rendered) as $line) {
            if (str_contains($line, 'Content')) {
                $contentLineCount++;
            }
        }
        $this->assertLessThanOrEqual(1, $contentLineCount);
    }

    public function testEmptyMessageRenders(): void
    {
        $notification = Notification::new('');
        $rendered = $notification->render();

        $this->assertNotSame('', $rendered);
    }

    // ═══════════════════════════════════════════════════════════════
    // Edge cases
    // ═══════════════════════════════════════════════════════════════

    public function testUnicodeTitle(): void
    {
        $notification = Notification::new('Message')->withTitle('タイトル');
        $rendered = $notification->render();

        $this->assertStringContainsString('タイトル', $rendered);
    }

    public function testUnicodeMessage(): void
    {
        $notification = Notification::new('こんにちは');
        $rendered = $notification->render();

        $this->assertStringContainsString('こんにちは', $rendered);
    }

    public function testSpecialCharsInMessage(): void
    {
        $notification = Notification::new('Test & <Tag> "Quote"');
        $rendered = $notification->render();

        $this->assertStringContainsString('Test & <Tag> "Quote"', $rendered);
    }

    public function testIconTruncatesToTwoChars(): void
    {
        $notification = Notification::new('Message')->withIcon('★★★');
        $rendered = $notification->render();

        // Should only show first 2 chars of icon
        $this->assertStringNotContainsString('★★★', $rendered);
    }
    // ═══════════════════════════════════════════════════════════════
    // Frame geometry + allocation (findings sugar-dashboard-122,
    // sugar-dashboard-249) — the Popover finding-072 fix family.
    // ═══════════════════════════════════════════════════════════════

    /**
     * Cell width of every painted row of a rendered notification.
     *
     * Width::string() scores a row after stripping ANSI — the frame invariant
     * is in terminal cells, not bytes.
     *
     * @return list<int>
     */
    private function rowWidths(Notification $notification): array
    {
        $widths = [];
        foreach (explode("\n", $notification->render()) as $row) {
            $widths[] = Width::string($row);
        }

        return $widths;
    }

    /**
     * @return list<string>
     */
    private function paintedRows(Notification $notification): array
    {
        return explode("\n", rtrim($notification->render(), "\n"));
    }

    public function testEveryRowIsExactlyTheAllocatedWidth(): void
    {
        $notification = Notification::new('hello world')
            ->withTitle('Status')
            ->setSize(30, 8);

        foreach ($this->rowWidths($notification) as $index => $width) {
            $this->assertSame(30, $width, 'row ' . $index . ' drifted from the allocation');
        }
    }

    public function testOverlongTitleIsTruncatedToTheFrame(): void
    {
        $notification = Notification::new('Short')
            ->withTitle(str_repeat('X', 60))
            ->setSize(30, 8);

        $titleRow = $this->paintedRows($notification)[1];
        $plain = Ansi::strip($titleRow);

        $this->assertSame(30, Width::string($titleRow));
        $this->assertStringStartsWith('║ ', $plain);
        $this->assertStringEndsWith(' ║', $plain);
        $this->assertStringNotContainsString(str_repeat('X', 30), $plain, 'the title burst the interior column');
    }

    public function testTitleAtTheInteriorBoundaryKeepsBoxIntact(): void
    {
        // The interior text column is useWidth - 4 = 26 cells at 30 wide, so
        // 25 / 26 / 27 straddle the clip.
        foreach ([25, 26, 27] as $titleLength) {
            $notification = Notification::new('body')
                ->withTitle(str_repeat('x', $titleLength))
                ->setSize(30, 8);

            foreach ($this->rowWidths($notification) as $index => $width) {
                $this->assertSame(30, $width, 'title length ' . $titleLength . ', row ' . $index);
            }
        }
    }

    public function testOverlongWordIsClippedNotOverflowed(): void
    {
        $notification = Notification::new(str_repeat('y', 80))->setSize(30, 8);

        foreach ($this->rowWidths($notification) as $index => $width) {
            $this->assertSame(30, $width, 'row ' . $index . ' overflowed the frame');
        }
    }

    public function testIconPlusTitleStaysInsideTheFrame(): void
    {
        $notification = Notification::new('body')
            ->withTitle('Deploy')
            ->withIcon('★')
            ->setSize(20, 6);

        foreach ($this->rowWidths($notification) as $index => $width) {
            $this->assertSame(20, $width, 'row ' . $index . ' overflowed the frame');
        }
    }

    // ─── Height allocation ────────────────────────────────────────

    public function testHeightAllocationPadsShortContent(): void
    {
        $notification = Notification::new('Tiny')->setSize(30, 12);

        $rows = $this->paintedRows($notification);

        $this->assertCount(12, $rows);
        $this->assertStringStartsWith('╔', Ansi::strip($rows[0]));
        $this->assertStringStartsWith('╚', Ansi::strip($rows[11]));
        // A pad row is a painted interior row, not a bare blank line: the
        // walls stay continuous down the box.
        $this->assertStringStartsWith('║', Ansi::strip($rows[5]));
        $this->assertStringEndsWith('║', Ansi::strip($rows[5]));
    }

    public function testHeightAllocationDropsTheOverflowTail(): void
    {
        $notification = Notification::new(str_repeat('word ', 60))->setSize(30, 5);

        $rows = $this->paintedRows($notification);

        $this->assertCount(5, $rows);
        // Both frame rows survive: overflow eats interior rows from the tail.
        $this->assertStringStartsWith('╔', Ansi::strip($rows[0]));
        $this->assertStringStartsWith('╚', Ansi::strip($rows[4]));
    }

    public function testNoHeightAllocationKeepsTheNaturalBox(): void
    {
        $notification = Notification::new('Message');

        [, $natural] = $notification->innerSize();

        $this->assertCount($natural, $this->paintedRows($notification));
    }

    public function testInnerSizeReportsTheAllocatedHeight(): void
    {
        $notification = Notification::new('Tiny')->setSize(30, 12);

        [$w, $h] = $notification->innerSize();

        $this->assertSame(30, $w);
        $this->assertSame(12, $h);
    }

    public function testHeightBelowTheFrameIsClampedUp(): void
    {
        // Frame + one interior row + frame is the shortest box that exists.
        $notification = Notification::new('Message')->setSize(30, 1);

        $this->assertCount(3, $this->paintedRows($notification));
        $this->assertSame(3, $notification->innerSize()[1]);
    }

    // ─── Withers carry the allocation ─────────────────────────────

    /**
     * @return array<string, array{0: string, 1: Closure(Notification): Notification}>
     */
    public static function witherProvider(): array
    {
        return [
            'withMessage' => ['withMessage', fn (Notification $n): Notification => $n->withMessage('other')],
            'withTitle' => ['withTitle', fn (Notification $n): Notification => $n->withTitle('Other')],
            'withBorderColor' => ['withBorderColor', fn (Notification $n): Notification => $n->withBorderColor(Color::ansi(9))],
            'withBackgroundColor' => ['withBackgroundColor', fn (Notification $n): Notification => $n->withBackgroundColor(Color::ansi(8))],
            'withTitleColor' => ['withTitleColor', fn (Notification $n): Notification => $n->withTitleColor(Color::ansi(12))],
            'withMessageColor' => ['withMessageColor', fn (Notification $n): Notification => $n->withMessageColor(Color::ansi(7))],
            'withIcon' => ['withIcon', fn (Notification $n): Notification => $n->withIcon('★')],
        ];
    }

    /**
     * @param callable(Notification): Notification $wither
     */
    #[DataProvider('witherProvider')]
    public function testSetSizeSurvivesEveryWither(string $name, callable $wither): void
    {
        $sized = Notification::new('Message')->setSize(40, 9);
        $next = $wither($sized);

        $this->assertSame([40, 9], $next->innerSize(), $name . ' dropped the allocation');
        $this->assertCount(9, $this->paintedRows($next), $name . ' lost the height allocation');
        foreach ($this->rowWidths($next) as $index => $width) {
            $this->assertSame(40, $width, $name . ' fell back to the content-driven width at row ' . $index);
        }
    }

    // ─── Icon clipping is by grapheme clusters ────────────────────

    public function testZwjEmojiIconStaysIntact(): void
    {
        // U+1F468 ZWJ U+1F469 ZWJ U+1F467 ZWJ U+1F466: 7 codepoints, ONE
        // cluster. The codepoint clamp cut it after the first joiner and
        // painted a dangling half-cluster.
        $family = "\u{1F468}\u{200D}\u{1F469}\u{200D}\u{1F467}\u{200D}\u{1F466}";

        $rendered = Notification::new('Message')->withIcon($family)->render();
        // Row 0 is the top border; the icon rides the title row.
        $titleRow = Ansi::strip($this->paintedRows(Notification::new('Message')->withIcon($family))[1]);

        $this->assertStringContainsString($family, $rendered);
        $this->assertStringContainsString(' ' . $family . ' ', $titleRow);
    }

    public function testTwoClusterIconIsKeptWhole(): void
    {
        $family = "\u{1F468}\u{200D}\u{1F469}\u{200D}\u{1F467}\u{200D}\u{1F466}";
        $two = $family . $family;

        $rendered = Notification::new('Message')->withIcon($two)->render();

        // The cap counts clusters, not codepoints: 14 codepoints of two
        // joined families survive whole.
        $this->assertStringContainsString($two, $rendered);
    }

    public function testFlagAndSkinToneIconsStayIntact(): void
    {
        // Regional-indicator pair (one flag glyph) and emoji + tone modifier:
        // both are single clusters spread over two codepoints.
        foreach (["\u{1F1F5}\u{1F1F9}", "\u{1F44D}\u{1F3FD}"] as $icon) {
            $rendered = Notification::new('Message')->withIcon($icon)->render();

            $this->assertStringContainsString($icon, $rendered);
        }
    }

    public function testIconStillClipsToTwoClusters(): void
    {
        $rendered = Notification::new('Message')->withIcon('★★★')->render();

        $this->assertStringNotContainsString('★★★', $rendered);
        $this->assertStringContainsString('★★', $rendered);
    }
}
