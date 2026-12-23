<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Tests\Layout;

use PHPUnit\Framework\TestCase;
use SugarCraft\Dashboard\Layout\Split;
use SugarCraft\Dashboard\Layout\SplitDirection;
use SugarCraft\Dashboard\Layout\Frame;
use SugarCraft\Dashboard\Components\Card\Text;

final class SplitTest extends TestCase
{
    public function testNewCreatesHorizontalSplit(): void
    {
        $split = Split::horizontal([
            Frame::new(Text::new('Left')),
            Frame::new(Text::new('Right')),
        ]);

        $this->assertNotNull($split);
    }

    public function testVerticalCreatesVerticalSplit(): void
    {
        $split = Split::vertical([
            Frame::new(Text::new('Top')),
            Frame::new(Text::new('Bottom')),
        ]);

        $this->assertNotNull($split);
    }

    public function testRenderReturnsNonEmpty(): void
    {
        $split = Split::horizontal([
            Frame::new(Text::new('Left')),
            Frame::new(Text::new('Right')),
        ]);

        $rendered = $split->render();
        $this->assertNotSame('', $rendered);
    }

    public function testGetInnerSizeReturnsDimensions(): void
    {
        $split = Split::horizontal([
            Frame::new(Text::new('Content')),
        ]);
        $split = $split->setSize(80, 24);

        [$width, $height] = $split->innerSize();
        $this->assertGreaterThan(0, $width);
        $this->assertGreaterThan(0, $height);
    }

    public function testWithDirectionReturnsNewInstance(): void
    {
        $split = Split::horizontal([
            Frame::new(Text::new('Content')),
        ]);

        $newSplit = $split->withDirection(SplitDirection::Vertical);
        $this->assertNotSame($split, $newSplit);
    }

    public function testWithRatiosReturnsNewInstance(): void
    {
        $split = Split::horizontal([
            Frame::new(Text::new('Left')),
            Frame::new(Text::new('Right')),
        ]);

        $newSplit = $split->withRatios([0.3, 0.7]);
        $this->assertNotSame($split, $newSplit);
    }

    public function testWithShowDividersReturnsNewInstance(): void
    {
        $split = Split::horizontal([
            Frame::new(Text::new('Left')),
            Frame::new(Text::new('Right')),
        ]);

        $newSplit = $split->withShowDividers(false);
        $this->assertNotSame($split, $newSplit);
    }

    public function testEmptySplitReturnsEmpty(): void
    {
        $split = Split::horizontal([]);
        $this->assertSame('', $split->render());
    }

    // ═══════════════════════════════════════════════════════════════
    // dividerColor is consulted (finding sugar-dashboard-023)
    // ═══════════════════════════════════════════════════════════════

    public function testDividerColorPaintsTheRenderedDivider(): void
    {
        $split = Split::horizontal([new Text('a'), new Text('b')])
            ->withDividerColor(\SugarCraft\Core\Util\Color::hex('#ff0000'));
        $rendered = $split->render();

        $fg = \SugarCraft\Core\Util\Color::hex('#ff0000')->toFg(\SugarCraft\Dashboard\Foundation\ColorMode::profile());
        $this->assertStringContainsString($fg . '│' . \SugarCraft\Core\Util\Ansi::reset(), $rendered);
    }

    public function testNullDividerColorEmitsPlainDividers(): void
    {
        $split = Split::horizontal([new Text('a'), new Text('b')])
            ->withDividerColor(null);
        $rendered = $split->render();

        $this->assertStringContainsString('│', $rendered);
        $this->assertStringNotContainsString("\x1b[", $rendered);
    }

    /**
     * An intrinsic-size double: reports its own natural box no matter
     * what allocation setSize hands it (what real content widgets do).
     */
    private static function naturalPane(int $w, int $h, string $fill): \SugarCraft\Dashboard\Foundation\SizedItem
    {
        return new class ($w, $h, $fill) implements \SugarCraft\Dashboard\Foundation\SizedItem {
            public function __construct(
                private readonly int $nw,
                private readonly int $nh,
                private readonly string $fill,
            ) {}

            public function setSize(int $width, int $height): \SugarCraft\Dashboard\Foundation\Sizer
            {
                return $this;
            }

            public function innerSize(): array
            {
                return [$this->nw, $this->nh];
            }

            public function render(): string
            {
                return implode("\n", array_fill(0, $this->nh, str_repeat($this->fill, $this->nw)));
            }
        };
    }

    public function testHorizontalInnerSizeSumsWidthsPlusDivider(): void
    {
        $split = Split::horizontal([
            self::naturalPane(40, 5, 'A'),
            self::naturalPane(40, 3, 'B'),
        ]);

        $this->assertSame([81, 5], $split->innerSize());
    }

    public function testVerticalInnerSizeSumsHeightsPlusDivider(): void
    {
        $split = Split::vertical([
            self::naturalPane(60, 3, 'A'),
            self::naturalPane(40, 7, 'B'),
        ]);

        $this->assertSame([60, 11], $split->innerSize());
    }

    public function testHiddenDividersLeaveTheGutterOutOfTheBox(): void
    {
        $split = Split::horizontal([
            self::naturalPane(40, 5, 'A'),
            self::naturalPane(40, 5, 'B'),
        ])->withShowDividers(false);

        $this->assertSame([80, 5], $split->innerSize());
    }

    public function testRenderedFrameFitsTheBoxItReports(): void
    {
        // The contract a Layout parent relies on: allocate a Split its own
        // reported innerSize and nothing spills past the promised box.
        // Over-allocation legitimately stretches panes (that is what a
        // container does); UNDER-allocation is exactly the clipping bug.
        foreach ([$this->horizontalFitSplit(), $this->verticalFitSplit()] as [$split, $label]) {
            [$w, $h] = $split->innerSize();
            $split = $split->setSize($w, $h);
            $lines = explode("\n", $split->render());
            $this->assertLessThanOrEqual($h, count($lines), "$label: more rendered rows than promised");
            foreach ($lines as $line) {
                $this->assertLessThanOrEqual(
                    $w,
                    \SugarCraft\Core\Util\Width::string($line),
                    "$label: line wider than promised box"
                );
            }
        }
    }

    private function horizontalFitSplit(): array
    {
        $split = Split::horizontal([
            self::naturalPane(20, 4, 'A'),
            self::naturalPane(30, 6, 'B'),
        ]);

        return [$split, 'horizontal'];
    }

    private function verticalFitSplit(): array
    {
        $split = Split::vertical([
            self::naturalPane(20, 4, 'A'),
            self::naturalPane(30, 6, 'B'),
        ]);

        return [$split, 'vertical'];
    }

    // ═══════════════════════════════════════════════════════════════
    // S85 (F6): cell-accurate fitting, exact sum, ratio door, honest
    // natural (findings sugar-dashboard-014, -078, -079, -199, -200)
    // ═══════════════════════════════════════════════════════════════

    /** A pane that paints SGR-styled content regardless of its allocation. */
    private static function styledPane(): \SugarCraft\Charts\Plot\Foundation\SizedItem
    {
        return new class implements \SugarCraft\Charts\Plot\Foundation\SizedItem {
            public function setSize(int $width, int $height): \SugarCraft\Charts\Plot\Foundation\Sizer
            {
                return $this;
            }

            public function innerSize(): array
            {
                return [3, 1];
            }

            public function render(): string
            {
                // 3 visible cells, but 11 codepoints once the escape bytes count.
                return "\x1b[31mRED\x1b[0m";
            }
        };
    }

    /** A pane that fills its own natural box with a single repeated glyph. */
    private static function filledPane(int $w, int $h, string $fill): \SugarCraft\Charts\Plot\Foundation\SizedItem
    {
        return new class ($w, $h, $fill) implements \SugarCraft\Charts\Plot\Foundation\SizedItem {
            public function __construct(
                private readonly int $nw,
                private readonly int $nh,
                private readonly string $fl,
            ) {}

            public function setSize(int $width, int $height): \SugarCraft\Charts\Plot\Foundation\Sizer
            {
                return $this;
            }

            public function innerSize(): array
            {
                return [$this->nw, $this->nh];
            }

            public function render(): string
            {
                return implode("\n", array_fill(0, $this->nh, str_repeat($this->fl, $this->nw)));
            }
        };
    }

    public function testStyledPaneBordersLandOnAllocatedColumns(): void
    {
        // Two 3-cell styled panes + a 1-cell gutter in a 7-wide box: the
        // divider must sit at DISPLAY column 3 and the frame must be exactly
        // 7 cells wide. The old mb_strlen/mb_substr fitter counted escape
        // bytes as columns, cut "\x1b[31mRED\x1b[0m" down to "\x1b[3" and the
        // whole row collapsed to zero visible cells (finding 014).
        $split = Split::horizontal([self::styledPane(), self::styledPane()])
            ->withDividerColor(null)
            ->setSize(7, 1);

        $line = explode("\n", $split->render())[0];
        $this->assertSame(7, \SugarCraft\Core\Util\Width::string($line));
        $this->assertSame('RED│RED', \SugarCraft\Core\Util\Ansi::strip($line));
    }

    public function testWideContentIsFittedOnCellBoundariesNotCodepoints(): void
    {
        // A CJK pane (2 cells per glyph) wider than its allocation: mb_*
        // measured codepoints, so a 6-glyph 12-cell row was truncated to 5
        // codepoints = 10 cells and the divider landed two columns late. The
        // cell-aware fitter lands the frame on the promised 11 cells.
        $split = Split::horizontal([
            self::filledPane(6, 1, '日'),
            self::filledPane(2, 1, 'x'),
        ])
            ->withDividerColor(null)
            ->setSize(11, 1);

        $line = explode("\n", $split->render())[0];
        $this->assertSame(11, \SugarCraft\Core\Util\Width::string($line));
    }

    public function testThreePanesSumExactlyToTheAllocation(): void
    {
        // 10 columns, 2 gutters => 8 for three equal panes. The per-pane
        // floor() gave [2,2,2] = 6 and under-filled the box by 2; cumulative
        // rounding closes the remainder so the frame is a full 10 wide
        // (finding 078).
        $split = Split::horizontal([
            self::filledPane(1, 1, 'a'),
            self::filledPane(1, 1, 'b'),
            self::filledPane(1, 1, 'c'),
        ])
            ->withDividerColor(null)
            ->setSize(10, 1);

        $line = explode("\n", $split->render())[0];
        $this->assertSame(10, \SugarCraft\Core\Util\Width::string($line));
    }

    public function testShortRatiosThrowAtTheWithRatiosDoor(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Split::horizontal([self::filledPane(1, 1, 'a'), self::filledPane(1, 1, 'b')])
            ->withRatios([0.5]);
    }

    public function testAllZeroRatiosThrowAtTheDoor(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Split::horizontal([self::filledPane(1, 1, 'a'), self::filledPane(1, 1, 'b')])
            ->withRatios([0.0, 0.0]);
    }

    public function testNegativeRatioThrowsAtTheDoor(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Split::horizontal([self::filledPane(1, 1, 'a'), self::filledPane(1, 1, 'b')])
            ->withRatios([1.5, -0.5]);
    }

    public function testConstructorRejectsMismatchedRatioCount(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Split::vertical([self::filledPane(1, 1, 'a'), self::filledPane(1, 1, 'b')], [0.5]);
    }

    public function testValidRatiosAreAcceptedAtTheDoor(): void
    {
        $split = Split::horizontal([self::filledPane(1, 1, 'a'), self::filledPane(1, 1, 'b')])
            ->withRatios([0.3, 0.7]);
        $this->assertInstanceOf(Split::class, $split);
    }

    public function testUnsizedInnerSizeIsContentDrivenNotAFallbackBox(): void
    {
        // A bare Sizer with no intrinsic size: an unsized Split must not
        // fabricate a natural out of a phantom 80x24 (finding 200). Two such
        // panes side by side have no content width — only the gutter.
        $bare = new class implements \SugarCraft\Charts\Plot\Foundation\Sizer {
            public function setSize(int $width, int $height): \SugarCraft\Charts\Plot\Foundation\Sizer
            {
                return $this;
            }

            public function render(): string
            {
                return 'x';
            }
        };

        $split = Split::horizontal([$bare, $bare])->withDividerColor(null);
        $this->assertSame([1, 0], $split->innerSize());
    }

    public function testWideDividerGutterIsPaidForInFitting(): void
    {
        // dividerSize=2 => a 2-column gutter. renderVerticalDivider() dropped
        // its never-read $paneWidth/$row/$maxHeight params (finding 199); the
        // gutter itself is still real and the fitter lands the frame on the
        // allocation.
        $split = (new Split(
            [self::filledPane(3, 1, 'a'), self::filledPane(3, 1, 'b')],
            SplitDirection::Horizontal,
            [],
            null,
            true,
            2,
        ))
            ->withDividerColor(null)
            ->setSize(8, 1); // available 8 - 2 => [3, 3]

        $line = explode("\n", $split->render())[0];
        $this->assertSame(8, \SugarCraft\Core\Util\Width::string($line));
        $this->assertSame('aaa││bbb', \SugarCraft\Core\Util\Ansi::strip($line));
    }
}
