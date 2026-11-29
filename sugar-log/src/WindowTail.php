<?php

declare(strict_types=1);

namespace SugarCraft\Log;

/**
 * What one byte-window read ({@see LogReader::tailWindow()}) found.
 *
 * $records are the last complete lines inside the window, oldest first.
 * $start is the offset the window began at, after any growth: 0 when it
 * reached the file start (or the file is missing or empty).
 *
 * Read-only value: it has no with*() setters, so it needs no mutate().
 *
 * Original SugarCraft read side: charmbracelet/log has no reader.
 */
final readonly class WindowTail
{
    /**
     * @param list<LogRecord> $records Oldest first.
     */
    public function __construct(
        public array $records,
        public int $start,
    ) {
    }

    /**
     * Whether the window was cut: the file holds bytes before $start that
     * this read did not take. When it was not cut and fewer records came
     * back than asked for, the whole file was read and any older lines can
     * only be in another file (a rotated generation, say).
     */
    public function cut(): bool
    {
        return $this->start > 0;
    }
}
