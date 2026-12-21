<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Components\Feedback;

use SugarCraft\Style\Style;
use SugarCraft\Core\Util\Ansi;
use SugarCraft\Core\Util\Color;
use SugarCraft\Charts\Plot\Foundation\ColorMode;

/**
 * A loading spinner component that displays cycling animation frames.
 *
 * Renders one frame at a time: pass a frame index to render() for a
 * byte-stable frame, or inject a millisecond clock to drive the live
 * path; with no clock the frame advances on wall time.
 * Supports custom frames, colors, and an optional accompanying message.
 *
 * Mirrors the spinner concept from bubble-tea/lipgloss but adapted
 * to PHP with wither-style immutable setters.
 */
final class Spinner implements \SugarCraft\Charts\Plot\Foundation\SizedItem
{
    private ?int $width = null;
    private ?int $height = null;

    /**
     * Default spinner frames (classic line spinner).
     */
    private const DEFAULT_FRAMES = ['|', '/', '-', '\\'];

    /**
     * @param list<string>  $frames   Frame characters to cycle through
     * @param int           $interval Spin interval in ms (floored at 1)
     * @param Color|null    $color    Foreground color, null for none
     * @param string        $message  Text rendered beside the spinner
     * @param \Closure|null $clock    Millisecond clock seam, null = wall time
     */
    public function __construct(
        private readonly array $frames = self::DEFAULT_FRAMES,
        int $interval = 80,
        private readonly ?Color $color = null,
        private readonly string $message = '',
        ?\Closure $clock = null,
    ) {
        // 78: the interface-documented 1ms floor lived only in the
        // withInterval wither, so `new Spinner(['|'], 0)` — reachable
        // without any wither — crashed the FIRST render with a
        // DivisionByZeroError. The contract belongs at the boundary.
        $this->interval = max(1, $interval);
        // 141 (D12): render() read microtime(true) directly, so the
        // live path was byte-untestable by construction. The clock is
        // now an injected seam; the default is the same wall time.
        $this->clock = $clock ?? self::wallClock();
    }

    /**
     * Spin interval in milliseconds (floored at 1 by the constructor).
     */
    private readonly int $interval;

    /**
     * Clock returning the current time in milliseconds.
     */
    private readonly \Closure $clock;

    /**
     * Create a new spinner with default styling.
     */
    public static function new(): self
    {
        return new self(
            frames: self::DEFAULT_FRAMES,
            interval: 80,
            color: Color::hex('#874BFD'),
            message: '',
        );
    }

    /**
     * Set the allocated dimensions for this spinner.
     */
    public function setSize(int $width, int $height): \SugarCraft\Charts\Plot\Foundation\Sizer
    {
        $clone = clone $this;
        $clone->width = $width;
        $clone->height = $height;
        return $clone;
    }

    /**
     * Render the spinner at the given frame index, or — when no frame
     * is passed — at the frame the injected clock selects (141: the
     * frame arg is the byte-stable seam goldens and unit tests use).
     */
    public function render(?int $frame = null): string
    {
        $output = $frame !== null ? $this->frameAt($frame) : $this->currentFrame();

        if ($this->message !== '') {
            $output .= ' ' . $this->message;
        }

        if ($this->color !== null) {
            return $this->color->toFg(ColorMode::profile()) . $output . Ansi::reset();
        }

        return $output;
    }

    /**
     * Get the current frame character, selected from the injected clock.
     */
    public function currentFrame(): string
    {
        if ($this->frames === []) {
            return '';
        }

        return $this->frames[$this->tick() % count($this->frames)];
    }

    /**
     * Get the frame at a specific index (for testing/ deterministic output).
     */
    public function frameAt(int $index): string
    {
        if ($this->frames === []) {
            return '';
        }

        $index = $index % count($this->frames);
        if ($index < 0) {
            $index += count($this->frames);
        }

        return $this->frames[$index];
    }

    /**
     * Calculate the natural dimensions of this spinner.
     *
     * @return array{0:int,1:int} [width, height]
     */
    public function innerSize(): array
    {
        $messageWidth = mb_strlen($this->message, 'UTF-8');
        $frameWidth = $this->frames !== [] ? 1 : 0;
        $totalWidth = $frameWidth + ($messageWidth > 0 ? $messageWidth + 1 : 0);

        return [$totalWidth, 1];
    }

    /**
     * Get the number of frames in the spinner.
     */
    public function frameCount(): int
    {
        return count($this->frames);
    }

    // ─── Withers ──────────────────────────────────────────────────

    /**
     * Set custom spinner frames.
     *
     * @param list<string> $frames Array of frame characters
     */
    public function withFrames(array $frames): self
    {
        $next = new self(
            frames: $frames,
            interval: $this->interval,
            color: $this->color,
            message: $this->message,
            clock: $this->clock,
        );
        // D12: carry the setSize allocation — the Canvas.php:365-368
        // (finding 079) law the old `new self(...)` withers dropped.
        $next->width = $this->width;
        $next->height = $this->height;
        return $next;
    }

    /**
     * Set the spin interval in milliseconds.
     *
     * Lower values = faster spinning.
     */
    public function withInterval(int $interval): self
    {
        $next = new self(
            frames: $this->frames,
            interval: max(1, $interval),
            color: $this->color,
            message: $this->message,
            clock: $this->clock,
        );
        $next->width = $this->width;
        $next->height = $this->height;
        return $next;
    }

    /**
     * Set the spinner color.
     */
    public function withColor(?Color $color): self
    {
        $next = new self(
            frames: $this->frames,
            interval: $this->interval,
            color: $color,
            message: $this->message,
            clock: $this->clock,
        );
        $next->width = $this->width;
        $next->height = $this->height;
        return $next;
    }

    /**
     * Set the message displayed alongside the spinner.
     */
    public function withMessage(string $message): self
    {
        $next = new self(
            frames: $this->frames,
            interval: $this->interval,
            color: $this->color,
            message: $message,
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
