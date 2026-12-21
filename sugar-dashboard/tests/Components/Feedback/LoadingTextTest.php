<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Tests\Components\Feedback;

use SugarCraft\Dashboard\Components\Feedback\LoadingText;
use SugarCraft\Dashboard\Foundation\Item;
use SugarCraft\Dashboard\Foundation\Sizer;
use SugarCraft\Core\Util\Color;
use SugarCraft\Core\Util\Ansi;
use PHPUnit\Framework\TestCase;

final class LoadingTextTest extends TestCase
{
    // ═══════════════════════════════════════════════════════════════
    // Interface conformance
    // ═══════════════════════════════════════════════════════════════

    public function testLoadingTextImplementsSizer(): void
    {
        $loading = LoadingText::new();
        $this->assertInstanceOf(Sizer::class, $loading);
    }

    public function testLoadingTextImplementsItem(): void
    {
        $loading = LoadingText::new();
        $this->assertInstanceOf(Item::class, $loading);
    }

    // ═══════════════════════════════════════════════════════════════
    // Basic rendering
    // ═══════════════════════════════════════════════════════════════

    public function testRenderReturnsNonEmpty(): void
    {
        $loading = LoadingText::new();
        $rendered = $loading->render();

        $this->assertNotSame('', $rendered);
    }

    public function testRenderContainsText(): void
    {
        $loading = LoadingText::new('Processing');
        $rendered = $loading->render();

        $this->assertStringContainsString('Processing', $rendered);
    }

    public function testDefaultTextIsLoading(): void
    {
        $loading = LoadingText::new();
        $rendered = $loading->render();

        $this->assertStringContainsString('Loading', $rendered);
    }

    // ═══════════════════════════════════════════════════════════════
    // Color handling
    // ═══════════════════════════════════════════════════════════════

    public function testRenderWithColorAddsAnsiCodes(): void
    {
        $loading = LoadingText::new()
            ->withColor(Color::ansi(9)); // Red
        $rendered = $loading->render();

        // Should contain ANSI color codes
        $this->assertMatchesRegularExpression('/\x1b\[/', $rendered);
    }

    public function testRenderWithoutColorHasNoAnsi(): void
    {
        $loading = LoadingText::new()->withColor(null);
        $rendered = $loading->render();

        // Should NOT contain ANSI codes
        $this->assertDoesNotMatchRegularExpression('/\x1b\[/', $rendered);
    }

    public function testColorResetAtEnd(): void
    {
        $loading = LoadingText::new()
            ->withColor(Color::ansi(9)); // Red
        $rendered = $loading->render();

        // Should end with reset code
        $this->assertStringEndsWith("\x1b[0m", $rendered);
    }

    // ═══════════════════════════════════════════════════════════════
    // Animation styles
    // ═══════════════════════════════════════════════════════════════

    public function testDotsStyleAnimation(): void
    {
        $loading = LoadingText::new()->withStyle(LoadingText::Dots);

        // Get frames at different indices
        $frame0 = $loading->frameAt(0); // 0 dots
        $frame1 = $loading->frameAt(1); // 1 dot
        $frame2 = $loading->frameAt(2); // 2 dots
        $frame3 = $loading->frameAt(3); // 3 dots
        $frame4 = $loading->frameAt(4); // wraps to 0 dots

        $this->assertSame('', $frame0);
        $this->assertSame('.', $frame1);
        $this->assertSame('..', $frame2);
        $this->assertSame('...', $frame3);
        $this->assertSame('', $frame4); // wraps
    }

    public function testBouncingStyleAnimation(): void
    {
        $loading = LoadingText::new()->withStyle(LoadingText::Bouncing);

        $frame0 = $loading->frameAt(0);
        $frame1 = $loading->frameAt(1);
        $frame2 = $loading->frameAt(2);
        $frame3 = $loading->frameAt(3);

        $this->assertSame(' ●', $frame0);
        $this->assertSame(' ○', $frame1);
        $this->assertSame(' ●', $frame2);
        $this->assertSame(' ○', $frame3);
    }

    public function testPulsingStyleAnimation(): void
    {
        $loading = LoadingText::new()->withStyle(LoadingText::Pulsing);

        $frame0 = $loading->frameAt(0);
        $frame1 = $loading->frameAt(1);
        $frame2 = $loading->frameAt(2);

        $this->assertSame('*', $frame0);
        $this->assertSame('', $frame1);
        $this->assertSame('*', $frame2);
    }

    public function testArrowsStyleAnimation(): void
    {
        $loading = LoadingText::new()->withStyle(LoadingText::Arrows);

        $frame0 = $loading->frameAt(0);
        $frame1 = $loading->frameAt(1);
        $frame2 = $loading->frameAt(2);
        $frame3 = $loading->frameAt(3);

        $this->assertSame(' < ', $frame0);
        $this->assertSame('   ', $frame1);
        $this->assertSame(' > ', $frame2);
        $this->assertSame('   ', $frame3);
    }

    // ═══════════════════════════════════════════════════════════════
    // Interval handling
    // ═══════════════════════════════════════════════════════════════

    public function testWithIntervalAcceptsPositiveValues(): void
    {
        $loading = LoadingText::new()->withInterval(100);
        $this->assertSame(100, $loading->interval());
    }

    public function testWithIntervalClampsNegativeToOne(): void
    {
        $loading = LoadingText::new()->withInterval(-50);
        $this->assertSame(1, $loading->interval());
    }

    public function testWithIntervalClampsZeroToOne(): void
    {
        $loading = LoadingText::new()->withInterval(0);
        $this->assertSame(1, $loading->interval());
    }

    // ═══════════════════════════════════════════════════════════════
    // Inner size
    // ═══════════════════════════════════════════════════════════════

    public function testGetInnerSizeReturnsCorrectDimensions(): void
    {
        $loading = LoadingText::new('Test');
        [$w, $h] = $loading->innerSize();

        $this->assertGreaterThan(0, $w);
        $this->assertSame(1, $h);
    }

    public function testGetInnerSizeWithLongerText(): void
    {
        $loading = LoadingText::new('Processing files...');
        [$w, $h] = $loading->innerSize();

        $this->assertGreaterThan(10, $w);
        $this->assertSame(1, $h);
    }

    // ═══════════════════════════════════════════════════════════════
    // Withers / fluent API
    // ═══════════════════════════════════════════════════════════════

    public function testWithTextReturnsNewInstance(): void
    {
        $original = LoadingText::new();
        $updated = $original->withText('Processing');

        $this->assertNotSame($original, $updated);
        $this->assertStringContainsString('Processing', $updated->render());
    }

    public function testWithStyleReturnsNewInstance(): void
    {
        $original = LoadingText::new()->withStyle(LoadingText::Dots);
        $updated = $original->withStyle(LoadingText::Bouncing);

        $this->assertNotSame($original, $updated);
        $this->assertSame(LoadingText::Bouncing, $updated->style());
    }

    public function testWithColorReturnsNewInstance(): void
    {
        $original = LoadingText::new()->withColor(null);
        $red = Color::ansi(9);
        $updated = $original->withColor($red);

        $this->assertNotSame($original, $updated);
    }

    public function testWithIntervalReturnsNewInstance(): void
    {
        $original = LoadingText::new()->withInterval(100);
        $updated = $original->withInterval(200);

        $this->assertNotSame($original, $updated);
        $this->assertSame(200, $updated->interval());
    }

    public function testSetSizeReturnsNewInstance(): void
    {
        $original = LoadingText::new();
        $resized = $original->setSize(20, 1);

        $this->assertNotSame($original, $resized);
    }

    // ═══════════════════════════════════════════════════════════════
    // Edge cases
    // ═══════════════════════════════════════════════════════════════

    public function testEmptyText(): void
    {
        $loading = LoadingText::new('');
        $rendered = $loading->render();

        // Should still render animation frames
        $this->assertNotSame('', $rendered);
    }

    public function testGetFrameAtDotsWithEmptyText(): void
    {
        $loading = (new LoadingText(''))->withStyle(LoadingText::Dots);
        $frame = $loading->frameAt(2);

        // Frame should still work with empty base text
        $this->assertSame('..', $frame);
    }

    public function testMultipleInstancesIndependent(): void
    {
        $loading1 = LoadingText::new('A')->withStyle(LoadingText::Dots);
        $loading2 = LoadingText::new('B')->withStyle(LoadingText::Bouncing);

        $rendered1 = $loading1->render();
        $rendered2 = $loading2->render();

        $this->assertStringContainsString('A', $rendered1);
        $this->assertStringContainsString('B', $rendered2);
    }

    // ═══════════════════════════════════════════════════════════════
    // D12 determinism: ctor clamp, frame arg, clock, allocation carry
    // ═══════════════════════════════════════════════════════════════

    public function testConstructorClampsZeroIntervalToOne(): void
    {
        // 128: the ctor used to store the raw value, so the documented
        // raw path new LoadingText('x', 'dots', null, 0) crashed the
        // first render with a DivisionByZeroError — the Spinner 78
        // house rule puts the 1ms floor at the boundary.
        $loading = new LoadingText('x', LoadingText::Dots, null, 0);
        $this->assertSame(1, $loading->interval());
        $loading->render(); // must not throw

        (new LoadingText('x', LoadingText::Dots, null, -10))->currentFrame(); // must not throw
    }

    public function testRenderAtGivenFrameIsByteStable(): void
    {
        // 141: the frame arg is the byte-stable seam — no wall clock
        // on this path, so goldens and unit tests pin exact bytes.
        $loading = new LoadingText('Loading', LoadingText::Dots, null, 300);

        $this->assertSame('Loading', $loading->render(0));
        $this->assertSame('Loading.', $loading->render(1));
        $this->assertSame('Loading..', $loading->render(2));
        $this->assertSame('Loading...', $loading->render(3));
        $this->assertSame('Loading', $loading->render(4)); // wraps
        $this->assertSame($loading->render(2), $loading->render(2));
    }

    public function testRenderAtGivenFrameCoversEveryStyle(): void
    {
        $this->assertSame('L ●', (new LoadingText('L', LoadingText::Bouncing, null, 300))->render(0));
        $this->assertSame('L ○', (new LoadingText('L', LoadingText::Bouncing, null, 300))->render(1));
        $this->assertSame('L*', (new LoadingText('L', LoadingText::Pulsing, null, 300))->render(0));
        $this->assertSame('L', (new LoadingText('L', LoadingText::Pulsing, null, 300))->render(1));
        $this->assertSame('L < ', (new LoadingText('L', LoadingText::Arrows, null, 300))->render(0));
        $this->assertSame('L > ', (new LoadingText('L', LoadingText::Arrows, null, 300))->render(2));
    }

    public function testRenderAtNegativeFrameWrapsLikeSpinner(): void
    {
        $loading = new LoadingText('L', LoadingText::Dots, null, 300);

        $this->assertSame('L...', $loading->render(-1));
        $this->assertSame('L', (new LoadingText('L', LoadingText::Pulsing, null, 300))->render(-1)); // tick 1 → empty frame
    }

    public function testRenderConsumesInjectedClock(): void
    {
        $loading = new LoadingText('L', LoadingText::Dots, null, 100, static fn (): float => 250.0);

        $this->assertSame('L..', $loading->render()); // tick 2 → 2 dots
        $this->assertSame('..', $loading->currentFrame()); // currentFrame is the suffix only
        $this->assertSame($loading->render(), $loading->render());
    }

    public function testWithersCarrySetSizeAllocation(): void
    {
        $sized = (new LoadingText('L'))->setSize(33, 5);

        $carriers = [
            'withText' => $sized->withText('X'),
            'withStyle' => $sized->withStyle(LoadingText::Pulsing),
            'withColor' => $sized->withColor(null),
            'withInterval' => $sized->withInterval(100),
        ];
        foreach ($carriers as $wither => $next) {
            $this->assertSame(
                33,
                $this->readAllocation($next, 'width'),
                "wither {$wither} dropped the setSize allocation"
            );
            $this->assertSame(
                5,
                $this->readAllocation($next, 'height'),
                "wither {$wither} dropped the setSize allocation"
            );
        }
    }

    public function testWithersCarryInjectedClock(): void
    {
        $loading = new LoadingText('L', LoadingText::Dots, null, 100, static fn (): float => 1000.0);
        $this->assertSame('L..', $loading->render()); // tick 10 % 4 = 2 dots

        $moved = $loading->withStyle(LoadingText::Pulsing)->withText('X');
        $this->assertSame('X*', $moved->render()); // tick 10 % 2 = 0: clock survived both withers
    }

    private function readAllocation(LoadingText $loading, string $prop): ?int
    {
        return (new \ReflectionProperty(LoadingText::class, $prop))->getValue($loading);
    }
}
