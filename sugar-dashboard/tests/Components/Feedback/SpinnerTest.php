<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Tests\Components\Feedback;

use SugarCraft\Dashboard\Components\Feedback\Spinner;
use SugarCraft\Dashboard\Foundation\Item;
use SugarCraft\Dashboard\Foundation\Sizer;
use SugarCraft\Core\Util\Color;
use SugarCraft\Core\Util\Ansi;
use SugarCraft\Charts\Plot\Foundation\ColorMode;
use PHPUnit\Framework\TestCase;

final class SpinnerTest extends TestCase
{
    // ═══════════════════════════════════════════════════════════════
    // Interface conformance
    // ═══════════════════════════════════════════════════════════════

    public function testSpinnerImplementsSizer(): void
    {
        $spinner = Spinner::new();
        $this->assertInstanceOf(Sizer::class, $spinner);
    }

    public function testSpinnerImplementsItem(): void
    {
        $spinner = Spinner::new();
        $this->assertInstanceOf(Item::class, $spinner);
    }

    // ═══════════════════════════════════════════════════════════════
    // Basic rendering
    // ═══════════════════════════════════════════════════════════════

    public function testRenderReturnsNonEmpty(): void
    {
        $spinner = Spinner::new();
        $rendered = $spinner->render();

        $this->assertNotSame('', $rendered);
    }

    public function testRenderReturnsSingleChar(): void
    {
        $spinner = Spinner::new()->withMessage('');
        $rendered = $spinner->render();

        // Should be a single character (possibly with ANSI codes)
        $stripped = preg_replace('/\x1b\[[0-9;]*m/', '', $rendered);
        $this->assertSame(1, mb_strlen($stripped, 'UTF-8'));
    }

    public function testDefaultFramesAreLineSpinner(): void
    {
        $spinner = Spinner::new();

        // Default frames are the line spinner, pinned through the public
        // frame seam (frameAt/frameCount) rather than the private list.
        $this->assertSame(4, $spinner->frameCount());
        $this->assertSame('|', $spinner->frameAt(0));
        $this->assertSame('/', $spinner->frameAt(1));
        $this->assertSame('-', $spinner->frameAt(2));
        $this->assertSame('\\', $spinner->frameAt(3));
    }

    // ═══════════════════════════════════════════════════════════════
    // Frame access
    // ═══════════════════════════════════════════════════════════════

    public function testGetFrameCount(): void
    {
        $spinner = Spinner::new();
        $this->assertSame(4, $spinner->frameCount());
    }

    public function testGetFrameCountWithCustomFrames(): void
    {
        $spinner = Spinner::new()->withFrames(['*', '+', 'x']);
        $this->assertSame(3, $spinner->frameCount());
    }

    public function testGetFrameAtValidIndex(): void
    {
        $spinner = Spinner::new()->withFrames(['a', 'b', 'c']);

        $this->assertSame('a', $spinner->frameAt(0));
        $this->assertSame('b', $spinner->frameAt(1));
        $this->assertSame('c', $spinner->frameAt(2));
    }

    public function testGetFrameAtWrapsPositiveIndex(): void
    {
        $spinner = Spinner::new()->withFrames(['a', 'b', 'c']);

        // Index 3 wraps to 0
        $this->assertSame('a', $spinner->frameAt(3));
        // Index 4 wraps to 1
        $this->assertSame('b', $spinner->frameAt(4));
    }

    public function testGetFrameAtNegativeIndex(): void
    {
        $spinner = Spinner::new()->withFrames(['a', 'b', 'c']);

        // Negative index wraps from end
        $this->assertSame('c', $spinner->frameAt(-1));
        $this->assertSame('b', $spinner->frameAt(-2));
    }

    public function testGetFrameAtEmptyFrames(): void
    {
        $spinner = new Spinner([], 80, null, '');
        $this->assertSame('', $spinner->frameAt(0));
    }

    // ═══════════════════════════════════════════════════════════════
    // Color handling
    // ═══════════════════════════════════════════════════════════════

    public function testRenderWithColorAddsAnsiCodes(): void
    {
        $spinner = Spinner::new()
            ->withColor(Color::ansi(9)); // Red
        $rendered = $spinner->render();

        // Should contain ANSI color codes
        $this->assertMatchesRegularExpression('/\x1b\[/', $rendered);
    }

    public function testRenderWithoutColorHasNoAnsi(): void
    {
        $spinner = Spinner::new()->withColor(null);
        $rendered = $spinner->render();

        // Should NOT contain ANSI codes
        $this->assertDoesNotMatchRegularExpression('/\x1b\[/', $rendered);
    }

    public function testColorResetAtEnd(): void
    {
        $spinner = Spinner::new()
            ->withColor(Color::ansi(9)); // Red
        $rendered = $spinner->render();

        // Should end with reset code
        $this->assertStringEndsWith("\x1b[0m", $rendered);
    }

    // ═══════════════════════════════════════════════════════════════
    // Message handling
    // ═══════════════════════════════════════════════════════════════

    public function testWithMessageChangesInnerSize(): void
    {
        $spinnerNoMsg = Spinner::new()->withMessage('');
        $spinnerWithMsg = Spinner::new()->withMessage('Loading');

        [$w1, $h1] = $spinnerNoMsg->innerSize();
        [$w2, $h2] = $spinnerWithMsg->innerSize();

        // Width should be larger with message
        $this->assertGreaterThan($w1, $w2);
        $this->assertSame(1, $h1);
        $this->assertSame(1, $h2);
    }

    public function testEmptyMessageGivesZeroWidth(): void
    {
        $spinner = new Spinner(['|'], 80, null, '');
        [$w, $h] = $spinner->innerSize();

        $this->assertGreaterThan(0, $w);
    }

    // ═══════════════════════════════════════════════════════════════
    // Interval handling
    // ═══════════════════════════════════════════════════════════════

    public function testWithIntervalAcceptsPositiveValues(): void
    {
        // interval 100 advances one frame per 100 ms: the frame flips
        // exactly at the 100 ms boundary, not at the 80 ms default.
        $this->assertSame('a', $this->intervalViaWither(100, 99.0));
        $this->assertSame('b', $this->intervalViaWither(100, 100.0));
        $this->assertSame('b', $this->intervalViaWither(100, 179.0));
    }

    public function testWithIntervalClampsNegativeToOne(): void
    {
        // -50 floors to 1 ms: the frame advances every millisecond. A
        // stored 0 or negative would divide by zero, and 80 would not
        // move between these two one-millisecond-apart clocks.
        $this->assertSame('a', $this->intervalViaWither(-50, 100.0));
        $this->assertSame('b', $this->intervalViaWither(-50, 101.0));
    }

    public function testWithIntervalClampsZeroToOne(): void
    {
        $this->assertSame('a', $this->intervalViaWither(0, 100.0));
        $this->assertSame('b', $this->intervalViaWither(0, 101.0));
    }

    public function testConstructorClampsZeroIntervalToOne(): void
    {
        // 78: the ctor used to store the raw value, so the
        // interface-documented path new Spinner(['|'], 0) crashed the
        // first render with a DivisionByZeroError instead of flooring
        // at 1 ms like the wither does.
        $spinner = new Spinner(['|'], 0);
        $this->assertSame('|', $spinner->currentFrame()); // single frame, no crash
        $this->assertSame('a', $this->intervalViaCtor(0, 100.0));  // tick 100 -> 100 % 4 = 0
        $this->assertSame('b', $this->intervalViaCtor(0, 101.0));  // advances every ms

        (new Spinner(['-', '\\'], -10))->render(); // must not throw
    }

    // ═══════════════════════════════════════════════════════════════
    // Withers / fluent API
    // ═══════════════════════════════════════════════════════════════

    public function testWithFramesReturnsNewInstance(): void
    {
        $original = Spinner::new();
        $updated = $original->withFrames(['*', '+']);

        $this->assertNotSame($original, $updated);
        // The new frames ride the public frame seam; the original is untouched.
        $this->assertSame(2, $updated->frameCount());
        $this->assertSame('*', $updated->frameAt(0));
        $this->assertSame('+', $updated->frameAt(1));
        $this->assertSame(4, $original->frameCount());
        $this->assertSame('|', $original->frameAt(0));
        $this->assertSame('\\', $original->frameAt(3));
    }

    public function testWithColorReturnsNewInstance(): void
    {
        $original = new Spinner(['a', 'b'], 80, null, '');
        $red = Color::ansi(9);
        $updated = $original->withColor($red);

        $this->assertNotSame($original, $updated);
        // The color reaches the painted bytes; the original stays bare.
        $this->assertSame('a', $original->render(0));
        $this->assertSame(
            $red->toFg(ColorMode::profile()) . 'a' . Ansi::reset(),
            $updated->render(0)
        );
    }

    public function testWithMessageReturnsNewInstance(): void
    {
        $original = new Spinner(['a', 'b'], 80, null, '');
        $updated = $original->withMessage('Working');

        $this->assertNotSame($original, $updated);
        // The message reaches the painted bytes and the measured width.
        $this->assertSame('a', $original->render(0));
        $this->assertSame('a Working', $updated->render(0));
        $this->assertSame(1, $original->innerSize()[0]);
        $this->assertSame(9, $updated->innerSize()[0]); // frame + space + 'Working'
    }

    public function testSetSizeReturnsNewInstance(): void
    {
        $original = Spinner::new();
        $resized = $original->setSize(10, 1);

        $this->assertNotSame($original, $resized);
    }

    // ═══════════════════════════════════════════════════════════════
    // Inner size calculation
    // ═══════════════════════════════════════════════════════════════

    public function testGetInnerSizeReturnsCorrectDimensions(): void
    {
        $spinner = Spinner::new()->withMessage('Test');
        [$w, $h] = $spinner->innerSize();

        // Width = frame(1) + space(1) + message(4) = 6
        $this->assertSame(6, $w);
        $this->assertSame(1, $h);
    }

    public function testGetInnerSizeWithoutMessage(): void
    {
        $spinner = new Spinner(['|'], 80, Color::ansi(9), '');
        [$w, $h] = $spinner->innerSize();

        $this->assertSame(1, $w);
        $this->assertSame(1, $h);
    }

    // ═══════════════════════════════════════════════════════════════
    // Custom frames
    // ═══════════════════════════════════════════════════════════════

    public function testCustomFramesAreUsedInRender(): void
    {
        $spinner = Spinner::new()->withFrames(['★', '☆']);
        $frame = $spinner->frameAt(0);

        // Should use custom frame
        $this->assertSame('★', $frame);
    }

    public function testDotSpinnerFrames(): void
    {
        $spinner = Spinner::new()->withFrames(['⠋', '⠙', '⠹', '⠸', '⠼', '⠴', '⠦', '⠧']);

        $this->assertSame(8, $spinner->frameCount());
        $this->assertSame('⠋', $spinner->frameAt(0));
        $this->assertSame('⠙', $spinner->frameAt(1));
    }

    public function testSingleFrameSpinner(): void
    {
        $spinner = Spinner::new()->withFrames(['●']);

        $rendered = $spinner->render();
        $this->assertStringContainsString('●', $rendered);
    }

    // ═══════════════════════════════════════════════════════════════
    // Edge cases
    // ═══════════════════════════════════════════════════════════════

    public function testRenderWithEmptyFrames(): void
    {
        $spinner = new Spinner([], 80, null, '');
        $rendered = $spinner->render();

        // Should return empty string
        $this->assertSame('', $rendered);
    }

    public function testMultipleColorInstancesIndependent(): void
    {
        $spinner1 = Spinner::new()->withColor(Color::ansi(1)); // Red
        $spinner2 = Spinner::new()->withColor(Color::ansi(2)); // Green

        $rendered1 = $spinner1->render();
        $rendered2 = $spinner2->render();

        // Both should render without error
        $this->assertNotSame('', $rendered1);
        $this->assertNotSame('', $rendered2);
    }


    // ═══════════════════════════════════════════════════════════════
    // D12 determinism: frame arg, injected clock, allocation carry
    // ═══════════════════════════════════════════════════════════════

    public function testRenderAtGivenFrameIsByteStable(): void
    {
        // 141: the frame arg is the byte-stable seam — no wall clock
        // on this path, so goldens and unit tests pin exact bytes.
        $spinner = new Spinner(['|', '/', '-', '\\'], 80, null, '');

        $this->assertSame('|', $spinner->render(0));
        $this->assertSame('/', $spinner->render(1));
        $this->assertSame('-', $spinner->render(2));
        $this->assertSame('\\', $spinner->render(3));
        $this->assertSame('|', $spinner->render(4));   // wraps forward
        $this->assertSame('\\', $spinner->render(-1)); // wraps backward
        $this->assertSame($spinner->render(2), $spinner->render(2));
    }

    public function testRenderAtGivenFrameCarriesMessage(): void
    {
        $spinner = new Spinner(['a', 'b'], 80, null, 'Working');

        $this->assertSame('b Working', $spinner->render(1));
    }

    public function testRenderAtGivenFrameWithColorIsStable(): void
    {
        $spinner = Spinner::new()->withColor(Color::ansi(9))->withMessage('');

        $this->assertSame($spinner->render(0), $spinner->render(0));
        $this->assertStringContainsString('|', $spinner->render(0));
    }

    public function testRenderConsumesInjectedClock(): void
    {
        $spinner = new Spinner(
            ['a', 'b', 'c', 'd'],
            100,
            null,
            '',
            static fn (): float => 250.0, // ms → tick 2 → frame 'c'
        );

        $this->assertSame('c', $spinner->render());
        $this->assertSame('c', $spinner->currentFrame());
        $this->assertSame($spinner->render(), $spinner->render());
    }

    public function testWithersCarrySetSizeAllocation(): void
    {
        $sized = (new Spinner(['|'], 80, null, ''))->setSize(42, 7);

        $carriers = [
            'withFrames' => $sized->withFrames(['x']),
            'withInterval' => $sized->withInterval(100),
            'withColor' => $sized->withColor(null),
            'withMessage' => $sized->withMessage('hi'),
        ];
        foreach ($carriers as $wither => $next) {
            $this->assertSame(
                42,
                $this->invokePrivate('width', $next),
                "wither {$wither} dropped the setSize allocation"
            );
            $this->assertSame(
                7,
                $this->invokePrivate('height', $next),
                "wither {$wither} dropped the setSize allocation"
            );
        }
    }

    public function testWithersCarryInjectedClock(): void
    {
        $spinner = new Spinner(['a', 'b'], 100, null, '', static fn (): float => 1000.0);
        $this->assertSame('a', $spinner->render()); // tick 10 % 2 = 0

        $moved = $spinner->withMessage('x')->withFrames(['a', 'b', 'c']);
        $this->assertSame('b x', $moved->render()); // tick 10 % 3 = 1: clock survived both withers
    }

    // ═══════════════════════════════════════════════════════════════
    // Helper methods
    // ═══════════════════════════════════════════════════════════════

    /**
     * currentFrame() of a four-frame spinner whose interval was set
     * through the wither, driven by a fixed millisecond clock — the
     * public seam that makes the interval observable as frame-advance
     * rate (S56/D21: replaces reading the private $interval).
     */
    private function intervalViaWither(int $interval, float $ms): string
    {
        return (new Spinner(['a', 'b', 'c', 'd'], 80, null, '', static fn (): float => $ms))
            ->withInterval($interval)
            ->currentFrame();
    }

    /**
     * Same observation through the constructor path.
     */
    private function intervalViaCtor(int $interval, float $ms): string
    {
        return (new Spinner(['a', 'b', 'c', 'd'], $interval, null, '', static fn (): float => $ms))
            ->currentFrame();
    }

    /**
     * Read the private setSize allocation (width/height). S56/D21: the
     * allocation is never read back by Spinner::render()/innerSize(), so
     * no public seam can observe a wither that drops it — this probe
     * stays reflection-backed and is named in the dated present-suite
     * allowlist (tests/Components/Feedback/ReflectionProbeAllowlistTest).
     */
    private function invokePrivate(string $getter, Spinner $spinner): mixed
    {
        $reflection = new \ReflectionClass($spinner);
        // Convert getter name like 'getFrames' to property name 'frames'
        $propName = str_starts_with($getter, 'get')
            ? lcfirst(substr($getter, 3))
            : $getter;
        $prop = $reflection->getProperty($propName);
        $prop->setAccessible(true);
        return $prop->getValue($spinner);
    }
}