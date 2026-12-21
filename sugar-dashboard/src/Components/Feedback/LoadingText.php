<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Components\Feedback;

use SugarCraft\Core\Util\Ansi;
use SugarCraft\Core\Util\Color;
use SugarCraft\Core\Util\Width;
use SugarCraft\Charts\Plot\Foundation\ColorMode;

/**
 * An animated loading text component with cycling dots.
 *
 * Features:
 * - Customizable base text with animated suffix
 * - Multiple animation styles (dots, bouncing, pulsing)
 * - Custom colors and animation speed
 * - Byte-stable rendering: pass a frame index to render(), or inject a
 *   millisecond clock; with no clock the live path advances on wall time
 *
 * Mirrors loading text concepts adapted to PHP with wither-style immutable setters.
 */
final class LoadingText implements \SugarCraft\Charts\Plot\Foundation\SizedItem
{
    private ?int $width = null;
    private ?int $height = null;

    public const Dots = 'dots';       // "Loading..."
    public const Bouncing = 'bouncing'; // "Loading ●"
    public const Pulsing = 'pulsing';   // "Loading*"
    public const Arrows = 'arrows';   // "Loading < >"

    /**
     * @param string        $text     Base text painted before the frame
     * @param string        $style    One of the style constants
     * @param Color|null    $color    Foreground color, null for none
     * @param int           $interval Animation interval in ms (floored at 1)
     * @param \Closure|null $clock    Millisecond clock seam, null = wall time
     */
    public function __construct(
        private readonly string $text = 'Loading',
        private readonly string $style = self::Dots,
        private readonly ?Color $color = null,
        int $interval = 300,
        ?\Closure $clock = null,
    ) {
        // 128 (D12): the 1ms floor lived only in the withInterval
        // wither, so `new LoadingText('x', 'dots', null, 0)` — the
        // documented raw path — crashed the first render with a
        // DivisionByZeroError. The Spinner 78 fix puts the contract
        // at the boundary, and the boundary does the same here.
        $this->interval = max(1, $interval);
        // 141 (D12): no wall-clock read inside render(); the clock is
        // an injected seam and the default is the same wall time.
        $this->clock = $clock ?? self::wallClock();
    }

    /**
     * Animation interval in milliseconds (floored at 1 by the constructor).
     */
    private readonly int $interval;

    /**
     * Clock returning the current time in milliseconds.
     */
    private readonly \Closure $clock;

    /**
     * Create a new loading text with default styling.
     */
    public static function new(string $text = 'Loading'): self
    {
        return new self(
            text: $text,
            style: self::Dots,
            color: Color::hex('#874BFD'),
            interval: 300,
        );
    }

    /**
     * Set the allocated dimensions for this loading text.
     */
    public function setSize(int $width, int $height): \SugarCraft\Charts\Plot\Foundation\Sizer
    {
        $clone = clone $this;
        $clone->width = $width;
        $clone->height = $height;
        return $clone;
    }

    /**
     * Render the loading text at the given frame index, or — when no
     * frame is passed — at the frame the injected clock selects.
     */
    public function render(?int $frame = null): string
    {
        $output = $this->text . ($frame !== null ? $this->frameAt($frame) : $this->currentFrame());

        if ($this->color !== null) {
            return $this->color->toFg(ColorMode::profile()) . $output . Ansi::reset();
        }

        return $output;
    }

    /**
     * Get the current animation frame from the injected clock.
     */
    public function currentFrame(): string
    {
        $tick = $this->tick();

        return match ($this->style) {
            self::Dots => $this->getDotsFrame($tick),
            self::Bouncing => $this->getBouncingFrame($tick),
            self::Pulsing => $this->getPulsingFrame($tick),
            self::Arrows => $this->getArrowsFrame($tick),
            default => $this->getDotsFrame($tick),
        };
    }

    /**
     * Get dots animation frame.
     */
    private function getDotsFrame(int $tick): string
    {
        $numDots = ($tick % 4);
        return str_repeat('.', $numDots);
    }

    /**
     * Get bouncing animation frame.
     */
    private function getBouncingFrame(int $tick): string
    {
        $positions = ['●', '○', '●', '○'];
        $index = $tick % count($positions);
        return ' ' . $positions[$index];
    }

    /**
     * Get pulsing animation frame.
     */
    private function getPulsingFrame(int $tick): string
    {
        $phase = $tick % 2;
        return $phase === 0 ? '*' : '';
    }

    /**
     * Get arrows animation frame.
     */
    private function getArrowsFrame(int $tick): string
    {
        $frames = [' < ', '   ', ' > ', '   '];
        return $frames[$tick % count($frames)];
    }

    /**
     * Get the frame at a specific index (for deterministic testing).
     *
     * Negative indices wrap from the end like Spinner::frameAt — the
     * raw tick reached str_repeat() and the position arrays out of
     * range, so the frame seam render() consumes must not.
     */
    public function frameAt(int $index): string
    {
        $cycle = match ($this->style) {
            self::Pulsing => 2,
            default => 4,
        };
        $tick = $index % $cycle;
        if ($tick < 0) {
            $tick += $cycle;
        }

        return match ($this->style) {
            self::Dots => $this->getDotsFrame($tick),
            self::Bouncing => $this->getBouncingFrame($tick),
            self::Pulsing => $this->getPulsingFrame($tick),
            self::Arrows => $this->getArrowsFrame($tick),
            default => $this->getDotsFrame($tick),
        };
    }

    /**
     * Calculate the natural dimensions of this loading text.
     *
     * @return array{0:int,1:int} [width, height]
     */
    public function innerSize(): array
    {
        $textWidth = Width::string($this->text);
        $frameWidth = $this->getMaxFrameWidth();
        $totalWidth = $textWidth + $frameWidth;

        return [$totalWidth, 1];
    }

    /**
     * Get the maximum width of any animation frame.
     */
    private function getMaxFrameWidth(): int
    {
        return match ($this->style) {
            self::Dots => 3,    // "..." is max
            self::Bouncing => 2, // " ●" is max
            self::Pulsing => 1,  // "*"
            self::Arrows => 3,  // " > "
            default => 3,
        };
    }

    /**
     * Get the animation style.
     */
    public function style(): string
    {
        return $this->style;
    }

    /**
     * Get the animation interval in milliseconds.
     */
    public function interval(): int
    {
        return $this->interval;
    }

    // ─── Withers ──────────────────────────────────────────────────

    /**
     * Set the loading text.
     */
    public function withText(string $text): self
    {
        $next = new self(
            text: $text,
            style: $this->style,
            color: $this->color,
            interval: $this->interval,
            clock: $this->clock,
        );
        // D12: carry the setSize allocation — the Canvas.php:365-368
        // (finding 079) law the old `new self(...)` withers dropped.
        $next->width = $this->width;
        $next->height = $this->height;
        return $next;
    }

    /**
     * Set the animation style.
     */
    public function withStyle(string $style): self
    {
        $next = new self(
            text: $this->text,
            style: $style,
            color: $this->color,
            interval: $this->interval,
            clock: $this->clock,
        );
        $next->width = $this->width;
        $next->height = $this->height;
        return $next;
    }

    /**
     * Set the text color.
     */
    public function withColor(?Color $color): self
    {
        $next = new self(
            text: $this->text,
            style: $this->style,
            color: $color,
            interval: $this->interval,
            clock: $this->clock,
        );
        $next->width = $this->width;
        $next->height = $this->height;
        return $next;
    }

    /**
     * Set the animation interval in milliseconds.
     *
     * Lower values = faster animation.
     */
    public function withInterval(int $interval): self
    {
        $next = new self(
            text: $this->text,
            style: $this->style,
            color: $this->color,
            interval: max(1, $interval),
            clock: $this->clock,
        );
        $next->width = $this->width;
        $next->height = $this->height;
        return $next;
    }

    // ─── Clock seam ───────────────────────────────────────────────

    /**
     * Default clock: wall time in milliseconds. Lives behind the
     * injection seam so no render path touches it directly (141).
     */
    private static function wallClock(): \Closure
    {
        return static fn (): float => microtime(true) * 1000;
    }

    /**
     * Frame tick: elapsed clock milliseconds divided by the interval.
     */
    private function tick(): int
    {
        return (int) (((float) ($this->clock)()) / $this->interval);
    }
}
