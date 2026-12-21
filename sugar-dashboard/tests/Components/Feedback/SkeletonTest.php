<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Tests\Components\Feedback;

use SugarCraft\Dashboard\Components\Card\Card;
use SugarCraft\Dashboard\Components\Feedback\Skeleton;
use SugarCraft\Dashboard\Foundation\Item;
use SugarCraft\Dashboard\Foundation\Sizer;
use SugarCraft\Core\Util\Color;
use PHPUnit\Framework\TestCase;

final class SkeletonTest extends TestCase
{
    // ═══════════════════════════════════════════════════════════════
    // Interface conformance
    // ═══════════════════════════════════════════════════════════════

    public function testSkeletonImplementsSizer(): void
    {
        $skeleton = Skeleton::new();
        $this->assertInstanceOf(Sizer::class, $skeleton);
    }

    public function testSkeletonImplementsItem(): void
    {
        $skeleton = Skeleton::new();
        $this->assertInstanceOf(Item::class, $skeleton);
    }

    // ═══════════════════════════════════════════════════════════════
    // Basic rendering
    // ═══════════════════════════════════════════════════════════════

    public function testRenderReturnsNonEmpty(): void
    {
        $skeleton = Skeleton::new();
        $rendered = $skeleton->render();

        $this->assertNotSame('', $rendered);
    }

    public function testRenderHasCorrectNumberOfLines(): void
    {
        $skeleton = Skeleton::new(5);
        $rendered = $skeleton->render();
        $lines = explode("\n", $rendered);

        $this->assertCount(5, $lines);
    }

    // ═══════════════════════════════════════════════════════════════
    // Preset types
    // ═══════════════════════════════════════════════════════════════

    public function testTextPreset(): void
    {
        $skeleton = Skeleton::text(3);
        $rendered = $skeleton->render();
        $lines = explode("\n", $rendered);

        $this->assertCount(3, $lines);
    }

    public function testAvatarPreset(): void
    {
        $skeleton = Skeleton::avatar();
        $rendered = $skeleton->render();
        $lines = explode("\n", $rendered);

        $this->assertCount(1, $lines);
    }

    public function testCardPreset(): void
    {
        $skeleton = Skeleton::card();
        $rendered = $skeleton->render();
        $lines = explode("\n", $rendered);

        $this->assertCount(4, $lines);
    }

    // ═══════════════════════════════════════════════════════════════
    // Fill character
    // ═══════════════════════════════════════════════════════════════

    public function testCustomFillChar(): void
    {
        $skeleton = Skeleton::new(1)->withFillChar('▓');
        $rendered = $skeleton->render();

        $this->assertStringContainsString('▓', $rendered);
    }

    public function testEmptyChar(): void
    {
        $skeleton = Skeleton::new(1)->withEmptyChar('·');
        $rendered = $skeleton->render();

        $this->assertStringContainsString('·', $rendered);
    }

    // ═══════════════════════════════════════════════════════════════
    // Line widths
    // ═══════════════════════════════════════════════════════════════

    public function testWithLineWidths(): void
    {
        $skeleton = Skeleton::new(3)->withLineWidths([10, 20, 30]);
        $rendered = $skeleton->render();
        $lines = explode("\n", $rendered);

        // First line should be narrower
        $this->assertLessThan(
            mb_strlen($lines[1], 'UTF-8'),
            mb_strlen($lines[0], 'UTF-8')
        );
    }

    // ═══════════════════════════════════════════════════════════════
    // Color handling
    // ═══════════════════════════════════════════════════════════════

    public function testBackgroundColorAddsAnsiCodes(): void
    {
        $skeleton = Skeleton::new()
            ->withBackgroundColor(Color::ansi(9));
        $rendered = $skeleton->render();

        $this->assertMatchesRegularExpression('/\x1b\[/', $rendered);
    }

    public function testForegroundColorAddsAnsiCodes(): void
    {
        $skeleton = Skeleton::new()
            ->withForegroundColor(Color::ansi(9));
        $rendered = $skeleton->render();

        $this->assertMatchesRegularExpression('/\x1b\[/', $rendered);
    }

    public function testColorResetAtEnd(): void
    {
        $skeleton = Skeleton::new()
            ->withBackgroundColor(Color::ansi(9));
        $rendered = $skeleton->render();

        $this->assertStringEndsWith("\x1b[0m", $rendered);
    }

    // ═══════════════════════════════════════════════════════════════
    // Size handling
    // ═══════════════════════════════════════════════════════════════

    public function testSetSizeReturnsNewInstance(): void
    {
        $original = Skeleton::new();
        $resized = $original->setSize(80, 5);

        $this->assertNotSame($original, $resized);
    }

    public function testWidthAllocationAffectsOutput(): void
    {
        $narrow = Skeleton::new(1)->setSize(20, 1);
        $wide = Skeleton::new(1)->setSize(80, 1);

        $narrowRendered = $narrow->render();
        $wideRendered = $wide->render();

        $this->assertLessThan(
            mb_strlen($wideRendered, 'UTF-8'),
            mb_strlen($narrowRendered, 'UTF-8')
        );
    }

    // ═══════════════════════════════════════════════════════════════
    // Withers / fluent API
    // ═══════════════════════════════════════════════════════════════

    public function testWithLinesReturnsNewInstance(): void
    {
        $original = Skeleton::new(1);
        $updated = $original->withLines(5);

        $this->assertNotSame($original, $updated);
        $updatedRendered = $updated->render();
        $this->assertCount(5, explode("\n", $updatedRendered));
    }

    public function testWithLineWidthsReturnsNewInstance(): void
    {
        $original = Skeleton::new(3);
        $updated = $original->withLineWidths([10, 20, 30]);

        $this->assertNotSame($original, $updated);
    }

    public function testWithBackgroundColorReturnsNewInstance(): void
    {
        $original = Skeleton::new();
        $updated = $original->withBackgroundColor(Color::ansi(9));

        $this->assertNotSame($original, $updated);
    }

    public function testWithFillCharReturnsNewInstance(): void
    {
        $original = Skeleton::new();
        $updated = $original->withFillChar('█');

        $this->assertNotSame($original, $updated);
    }

    public function testOriginalUnchangedAfterWithLines(): void
    {
        $original = Skeleton::new(3);
        $original->withLines(10);
        $rendered = $original->render();

        $this->assertCount(3, explode("\n", $rendered));
    }

    // ═══════════════════════════════════════════════════════════════
    // Inner size calculation
    // ═══════════════════════════════════════════════════════════════

    public function testGetInnerSizeReturnsCorrectDimensions(): void
    {
        $skeleton = Skeleton::new(3);
        [$w, $h] = $skeleton->innerSize();

        $this->assertGreaterThan(0, $w);
        $this->assertSame(3, $h);
    }

    public function testGetInnerSizeWithWidthAllocation(): void
    {
        $skeleton = Skeleton::new(2)->setSize(100, 2);
        [$w, ] = $skeleton->innerSize();

        $this->assertSame(100, $w);
    }

    public function testGetInnerSizeWithCustomLineWidths(): void
    {
        $skeleton = Skeleton::new(2)->withLineWidths([30, 60]);
        [$w, $h] = $skeleton->innerSize();

        $this->assertSame(80, $w); // max of allocated or custom
        $this->assertSame(2, $h);
    }

    // ═══════════════════════════════════════════════════════════════
    // Edge cases
    // ═══════════════════════════════════════════════════════════════

    public function testZeroLines(): void
    {
        $skeleton = Skeleton::new(0);
        $rendered = $skeleton->render();

        $this->assertSame('', $rendered);
    }

    public function testNegativeLines(): void
    {
        $skeleton = Skeleton::new(-5);
        $rendered = $skeleton->render();

        // Should handle gracefully
        $this->assertNotNull($rendered);
    }

    public function testSingleLine(): void
    {
        $skeleton = Skeleton::new(1);
        $rendered = $skeleton->render();
        $lines = explode("\n", $rendered);

        $this->assertCount(1, $lines);
    }

    public function testManyLines(): void
    {
        $skeleton = Skeleton::new(100);
        $rendered = $skeleton->render();
        $lines = explode("\n", $rendered);

        $this->assertCount(100, $lines);
    }

    // ═══════════════════════════════════════════════════════════════
    // Proportional scaling under setSize (sugar-dashboard-127)
    // ═══════════════════════════════════════════════════════════════

    /**
     * Cell width of every rendered line, ANSI colour codes stripped.
     *
     * @return list<int>
     */
    private static function lineCellWidths(Skeleton $skeleton): array
    {
        $plain = (string) preg_replace('/\x1b\[[0-9;]*m/', '', $skeleton->render());

        return array_map(
            static fn (string $line): int => mb_strlen($line, 'UTF-8'),
            explode("\n", $plain)
        );
    }

    public function testTextProfileScalesProportionallyWithAllocation(): void
    {
        $wide = self::lineCellWidths(Skeleton::text(3)->setSize(80, 10));
        $narrow = self::lineCellWidths(Skeleton::text(3)->setSize(40, 10));

        // The 90/80/60 profile reads as percentages of the allocation.
        $this->assertSame([72, 64, 48], $wide);
        $this->assertSame([36, 32, 24], $narrow);

        // Acceptance: text() shape differs under setSize — the 127 bug
        // flattened every bar to [width, width, width].
        $this->assertNotSame($wide, $narrow);
    }

    public function testCardProfileScalesProportionallyWithAllocation(): void
    {
        $wide = self::lineCellWidths(Skeleton::card()->setSize(100, 8));
        $narrow = self::lineCellWidths(Skeleton::card()->setSize(50, 8));

        $this->assertSame([100, 80, 60, 90], $wide);
        $this->assertSame([50, 40, 30, 45], $narrow);

        // Acceptance: card() shape differs under setSize.
        $this->assertNotSame($wide, $narrow);
    }

    public function testSetSizeKeepsLineProfilesDistinct(): void
    {
        $widths = self::lineCellWidths(Skeleton::card()->setSize(80, 8));

        $this->assertNotSame(array_fill(0, count($widths), 80), $widths);
    }

    public function testLineWidthsAreAppliedAsPercentages(): void
    {
        $skeleton = Skeleton::new(2)->withLineWidths([50, 25])->setSize(60, 2);

        $this->assertSame([30, 15], self::lineCellWidths($skeleton));
    }

    public function testLineWidthPercentagesClampToAllocation(): void
    {
        $skeleton = Skeleton::new(1)->withLineWidths([150])->setSize(60, 1);

        $this->assertSame([60], self::lineCellWidths($skeleton));
    }

    public function testDefaultLastLineShrinksProportionallyUnderSetSize(): void
    {
        // With no lineWidths the last line keeps its 60% fallback at any width.
        $widths = self::lineCellWidths(Skeleton::new(2)->setSize(50, 2));

        $this->assertSame([50, 30], $widths);
    }

    // ═══════════════════════════════════════════════════════════════
    // Height allocation
    // ═══════════════════════════════════════════════════════════════

    public function testHeightCapsRenderedLines(): void
    {
        $skeleton = Skeleton::new(10)->setSize(40, 3);
        $plain = (string) preg_replace('/\x1b\[[0-9;]*m/', '', $skeleton->render());

        $this->assertCount(3, explode("\n", $plain));
        $this->assertSame([40, 3], $skeleton->innerSize());
    }

    public function testHeightLargerThanLinesDoesNotPad(): void
    {
        $skeleton = Skeleton::new(2)->setSize(40, 10);

        $this->assertCount(2, explode("\n", $skeleton->render()));
        $this->assertSame([40, 2], $skeleton->innerSize());
    }

    public function testZeroHeightAllocationIsUnconstrained(): void
    {
        // 0 is this package's "unconstrained" allocation sentinel — every
        // container sizes children with setSize($w, 0) (Card.php:192 and
        // friends). A 0 allocation must render every line, not collapse the
        // placeholder to nothing.
        $skeleton = Skeleton::new(3)->setSize(60, 0);
        $rendered = $skeleton->render();

        $this->assertNotSame('', $rendered);
        $this->assertCount(3, explode("\n", $rendered));
    }

    public function testZeroHeightAllocationDoesNotUnderMeasureInnerSize(): void
    {
        // Containers that size children from innerSize() must not be told a
        // zero-height allocation left the skeleton zero rows tall.
        $skeleton = Skeleton::new(3)->setSize(60, 0);

        $this->assertSame([60, 3], $skeleton->innerSize());
    }

    public function testCardComposedSkeletonPaintsBarsAtZeroHeight(): void
    {
        // The live witness: Card hands its content setSize($itemWidth, 0), so
        // the cap-on-zero blanked the whole skeleton body inside the card.
        $rendered = Card::titled(Skeleton::new(3), 'Skeleton')->setSize(40, 10)->render();
        $plain = (string) preg_replace('/\x1b\[[0-9;]*m/', '', $rendered);

        $barRows = array_values(array_filter(
            explode("\n", $plain),
            static fn (string $line): bool => str_contains($line, '█')
        ));
        $this->assertCount(3, $barRows);
    }

    // ═══════════════════════════════════════════════════════════════
    // Withers carry the allocation
    // ═══════════════════════════════════════════════════════════════

    public function testWithersCarryAllocation(): void
    {
        $sized = Skeleton::card()->setSize(50, 8);

        $this->assertSame([50, 4], $sized->withFillChar('▓')->innerSize());
        $this->assertSame([50, 4], $sized->withLineWidths([100, 80, 60, 90])->innerSize());
        $this->assertSame([50, 4], $sized->withBackgroundColor(Color::ansi(9))->innerSize());
        $this->assertSame([50, 4], $sized->withForegroundColor(Color::ansi(9))->innerSize());
        $this->assertSame([50, 4], $sized->withEmptyChar('·')->innerSize());
    }

    public function testWithLinesCarriesAllocationIntoRender(): void
    {
        $restyled = Skeleton::card()->setSize(50, 8)->withLines(2);

        $this->assertSame([50, 2], $restyled->innerSize());
        $this->assertSame([50, 40], self::lineCellWidths($restyled));
    }
}
