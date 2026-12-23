<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Components\System;

use SugarCraft\Core\Util\Ansi;
use SugarCraft\Core\Util\Color;
use SugarCraft\Charts\Plot\Foundation\ColorMode;
use SugarCraft\Dashboard\Support\DurationFormat;

/**
 * A countdown timer component.
 *
 * Displays remaining time in HH:MM:SS format.
 * The timer runs down from the specified duration.
 *
 * Mirrors timer concepts adapted to PHP with wither-style immutable setters.
 */
final class Timer implements \SugarCraft\Charts\Plot\Foundation\SizedItem
{
    private ?int $width = null;
    private ?int $sizerHeight = null;

    public function __construct(
        private readonly int $totalSeconds,
        private readonly int $elapsedSeconds = 0,
        private readonly bool $isRunning = false,
        private readonly ?Color $color = null,
        private readonly ?Color $warningColor = null,
        private readonly int $warningThreshold = 60,
    ) {}

    /**
     * Create a new timer with the specified duration.
     *
     * @param int $seconds Total duration in seconds
     */
    public static function new(int $seconds): self
    {
        return new self(
            totalSeconds: max(0, $seconds),
            elapsedSeconds: 0,
            isRunning: false,
            color: Color::hex('#874BFD'),
            warningColor: Color::hex('#FD874B'),
            warningThreshold: 60,
        );
    }

    /**
     * Create a timer from minutes.
     */
    public static function fromMinutes(int $minutes): self
    {
        return self::new($minutes * 60);
    }

    /**
     * Set the allocated dimensions for this timer.
     */
    public function setSize(int $width, int $height): \SugarCraft\Charts\Plot\Foundation\Sizer
    {
        $clone = clone $this;
        $clone->width = $width;
        $clone->sizerHeight = $height;
        return $clone;
    }

    /**
     * Render the timer display.
     */
    public function render(): string
    {
        $remaining = max(0, $this->totalSeconds - $this->elapsedSeconds);
        $timeStr = DurationFormat::hms($remaining);

        // 074: $isRunning was stored and withered but render never read
        // it — mirror Stopwatch's contract and show the running marker,
        // so withRunning(true)/(false) render DIFFERENT bytes.
        if ($this->isRunning) {
            $timeStr .= ' ▶';
        }

        // Choose color based on remaining time
        $color = $this->color;
        if ($this->warningColor !== null && $remaining <= $this->warningThreshold && $remaining > 0) {
            $color = $this->warningColor;
        }
        if ($remaining === 0) {
            $color = $this->warningColor ?? $this->color;
        }

        if ($color !== null) {
            return $color->toFg(ColorMode::profile()) . $timeStr . Ansi::reset();
        }

        return $timeStr;
    }

    /**
     * Calculate the natural dimensions of this timer.
     *
     * @return array{0:int,1:int} [width, height]
     */
    public function innerSize(): array
    {
        // Format: "59:59" or "1:59:59" = max 8 chars, plus the running marker
        $width = $this->totalSeconds >= 3600 ? 8 : 5;
        if ($this->isRunning) {
            $width += 2;
        }
        return [$width, 1];
    }

    /**
     * Get the remaining seconds.
     */
    public function remainingSeconds(): int
    {
        return max(0, $this->totalSeconds - $this->elapsedSeconds);
    }

    /**
     * Check if timer has expired.
     */
    public function isExpired(): bool
    {
        return $this->elapsedSeconds >= $this->totalSeconds;
    }

    // ─── Withers ──────────────────────────────────────────────────

    /**
     * Set the elapsed time in SECONDS (for ticking).
     *
     * The unit is in the name because finding sugar-dashboard-180 caught
     * a 1000x trap between the two widgets' unit-less `withElapsed()`
     * spellings — both bare forwarders are gone as of this pass, so each
     * setter now carries its own unit: SECONDS here, milliseconds on
     * {@see Stopwatch::withElapsedMillis()}.
     */
    public function withElapsedSeconds(int $seconds): self
    {
        $next = new self(
            totalSeconds: $this->totalSeconds,
            elapsedSeconds: max(0, $seconds),
            isRunning: $this->isRunning,
            color: $this->color,
            warningColor: $this->warningColor,
            warningThreshold: $this->warningThreshold,
        );
        $next->width = $this->width; // S81 allocation carry (finding sugar-dashboard-030)
        $next->sizerHeight = $this->sizerHeight;
        return $next;
    }

    /**
     * Set the running state.
     */
    public function withRunning(bool $isRunning): self
    {
        $next = new self(
            totalSeconds: $this->totalSeconds,
            elapsedSeconds: $this->elapsedSeconds,
            isRunning: $isRunning,
            color: $this->color,
            warningColor: $this->warningColor,
            warningThreshold: $this->warningThreshold,
        );
        $next->width = $this->width; // S81 allocation carry (finding sugar-dashboard-030)
        $next->sizerHeight = $this->sizerHeight;
        return $next;
    }

    /**
     * Set the timer color.
     */
    public function withColor(?Color $color): self
    {
        $next = new self(
            totalSeconds: $this->totalSeconds,
            elapsedSeconds: $this->elapsedSeconds,
            isRunning: $this->isRunning,
            color: $color,
            warningColor: $this->warningColor,
            warningThreshold: $this->warningThreshold,
        );
        $next->width = $this->width; // S81 allocation carry (finding sugar-dashboard-030)
        $next->sizerHeight = $this->sizerHeight;
        return $next;
    }

    /**
     * Set the warning color (used when time is running low).
     */
    public function withWarningColor(?Color $color): self
    {
        $next = new self(
            totalSeconds: $this->totalSeconds,
            elapsedSeconds: $this->elapsedSeconds,
            isRunning: $this->isRunning,
            color: $this->color,
            warningColor: $color,
            warningThreshold: $this->warningThreshold,
        );
        $next->width = $this->width; // S81 allocation carry (finding sugar-dashboard-030)
        $next->sizerHeight = $this->sizerHeight;
        return $next;
    }

    /**
     * Set the warning threshold in seconds.
     */
    public function withWarningThreshold(int $seconds): self
    {
        $next = new self(
            totalSeconds: $this->totalSeconds,
            elapsedSeconds: $this->elapsedSeconds,
            isRunning: $this->isRunning,
            color: $this->color,
            warningColor: $this->warningColor,
            warningThreshold: max(0, $seconds),
        );
        $next->width = $this->width; // S81 allocation carry (finding sugar-dashboard-030)
        $next->sizerHeight = $this->sizerHeight;
        return $next;
    }
}