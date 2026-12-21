<?php

declare(strict_types=1);

namespace SugarCraft\Log;

/**
 * The byte-window mode of {@see LogReader}: a backward read of a growing
 * window at the end of the file,
 * `LogReader::new($path)->tailWindow(200, ByteWindow::new())`.
 *
 * {@see LogReader::tail()} reads back as far as it takes to find $n lines.
 * This reads only a window at the end of the file: the last
 * {@see $firstBytes} bytes first, and, while the window does not meet its
 * {@see $boundary}, a window {@see $growth} times as long, until it does or
 * reaches the file start. A line is read whole by default, so with no cap
 * nothing bounds the read: the growth has none, a single line longer than
 * the window is read in full because no shorter window begins on a whole
 * line, and a file with no newline near its end is read whole.
 * {@see LogReader::withMaxLineBytes()} closes that [sugar-log-033]: a
 * capped reader stops the window one first window plus the cap from the
 * end. The lines
 * answered are the last $n complete lines inside the window, however many
 * fewer than $n that is.
 *
 * The defaults are those of candy-code's audit log reader: a 64 KiB first
 * window, growth by 4, and {@see WindowBoundary::LineStart}.
 *
 * Immutable: every with*() returns a new instance through mutate().
 *
 * Original SugarCraft read side: charmbracelet/log has no reader.
 */
final readonly class ByteWindow
{
    /** Default first window: the bytes read from the end before any growth. */
    public const FIRST_BYTES = 65_536;

    /** Default growth factor applied to the window while it misses its boundary. */
    public const GROWTH = 4;

    private function __construct(
        public int $firstBytes,
        public int $growth,
        public WindowBoundary $boundary,
    ) {
    }

    /** A {@see FIRST_BYTES} window growing by {@see GROWTH} to {@see WindowBoundary::LineStart}. */
    public static function new(): self
    {
        return new self(self::FIRST_BYTES, self::GROWTH, WindowBoundary::LineStart);
    }

    /**
     * The bytes read from the end of the file before any growth.
     *
     * @throws \InvalidArgumentException When $bytes is zero or less.
     */
    public function withFirstBytes(int $bytes): self
    {
        if ($bytes < 1) {
            throw new \InvalidArgumentException(
                Lang::t('viewer.not_positive', ['name' => 'firstBytes', 'value' => (string) $bytes]),
            );
        }

        return $this->mutate(['firstBytes' => $bytes]);
    }

    /**
     * The factor the window's length is multiplied by each time it misses
     * its boundary. It must be at least 2, so the walk always makes progress.
     *
     * @throws \InvalidArgumentException When $factor is less than 2.
     */
    public function withGrowth(int $factor): self
    {
        if ($factor < 2) {
            throw new \InvalidArgumentException(
                Lang::t('window.growth_too_small', ['name' => 'growth', 'value' => (string) $factor]),
            );
        }

        return $this->mutate(['growth' => $factor]);
    }

    /** The rule the window grows until it meets. */
    public function withBoundary(WindowBoundary $boundary): self
    {
        return $this->mutate(['boundary' => $boundary]);
    }

    /**
     * @param array<string, mixed> $changes
     */
    private function mutate(array $changes): self
    {
        return new self(...\array_merge(\get_object_vars($this), $changes));
    }
}
