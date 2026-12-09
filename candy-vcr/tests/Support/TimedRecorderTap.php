<?php

declare(strict_types=1);

namespace SugarCraft\Vcr\Tests\Support;

use SugarCraft\Core\Recorder as RecorderContract;

/**
 * Recorder decorator that clocks the time the pump spends inside the tap.
 *
 * The overhead bench divides this by the recorded run's own wall time. Both
 * numbers come from the same run, so host load inflates both of them.
 * Comparing a recorded run against a separate unrecorded run does not have
 * that property.
 */
final class TimedRecorderTap implements RecorderContract
{
    private int $tapNs = 0;

    private int $chunks = 0;

    public function __construct(private readonly RecorderContract $inner)
    {
    }

    /** Seconds spent inside the tap's byte-recording calls so far. */
    public function tapSeconds(): float
    {
        return $this->tapNs / 1_000_000_000;
    }

    /** Output chunks the pump handed to the tap so far. */
    public function chunks(): int
    {
        return $this->chunks;
    }

    public function recordResize(int $cols, int $rows): void
    {
        $this->inner->recordResize($cols, $rows);
    }

    public function recordInputBytes(string $bytes): void
    {
        $start = \hrtime(true);
        $this->inner->recordInputBytes($bytes);
        $this->tapNs += \hrtime(true) - $start;
    }

    public function recordOutput(string $bytes): void
    {
        $start = \hrtime(true);
        $this->inner->recordOutput($bytes);
        $this->tapNs += \hrtime(true) - $start;
        $this->chunks++;
    }

    public function recordQuit(): void
    {
        $this->inner->recordQuit();
    }

    public function close(): void
    {
        $this->inner->close();
    }
}
