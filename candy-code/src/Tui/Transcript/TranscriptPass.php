<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tui\Transcript;

/**
 * Which part of a transcript one walk of the renderer paints, when it is not
 * the whole of it.
 *
 * A transcript nobody has laid out at this width yet (a resumed session, a
 * pane that narrowed the chat) takes seconds to render whole on a long
 * session, and the screen shows its last few rows. So a frame takes the TAIL
 * and leaves the rest to CHUNKS between frames ({@see TranscriptFill}), each
 * of which carries the layout some rows further down from the top. A chunk
 * runs in a Fiber and gives the loop back whenever its time is up.
 *
 * Mutable by design: the walk writes back what it did, and one object serves
 * one walk.
 */
final class TranscriptPass
{
    /**
     * The first visible row the walk painted, as a position among the visible
     * rows. For a tail, 0 means the walk painted the whole transcript after
     * all, because little enough of it was missing.
     */
    public int $from = 0;

    /** The visible row the walk stopped before, likewise. */
    public int $end = 0;

    /** For a tail: the layout of what it painted, blocks counted from its first one. */
    public ?TranscriptLayout $painted = null;

    /** For a tail: the transcript's first block, which some of the frame's geometry is measured on. */
    public ?string $firstBlock = null;

    /** The layout a chunk started from, and is written to. */
    public ?TranscriptLayout $layout = null;

    /** Whether a chunk is writing its layout, which nobody else can use until it is done. */
    public bool $writing = false;

    /** When a chunk has to give the loop back; null while it may finish. */
    private ?int $deadline = null;

    private function __construct(
        /** For a tail: how many screen rows it has to fill at least. Null for a chunk. */
        public readonly ?int $rows,
        /** For a chunk: how many visible rows to go. */
        public readonly int $count = PHP_INT_MAX,
        /** For a tail: the visible row to start at, 0 for the whole transcript; null to find it. */
        public readonly ?int $at = null,
    ) {
    }

    /** The end of the transcript, at least $rows screen rows of it. */
    public static function tail(int $rows): self
    {
        return new self(max(1, $rows));
    }

    /** The transcript from visible row $from on, whatever of it is laid out by now. */
    public static function from(int $from): self
    {
        return new self(1, at: $from);
    }

    /** The next $count visible rows from where the layout stands. */
    public static function chunk(int $count): self
    {
        return new self(null, max(1, $count));
    }

    public function isTail(): bool
    {
        return $this->rows !== null;
    }

    /** Let the chunk run for $budgetNs from now, or to its end. */
    public function allow(?int $budgetNs): void
    {
        $this->deadline = $budgetNs === null ? null : hrtime(true) + $budgetNs;
    }

    /**
     * Between two rows of a chunk: give the loop back when the time is up.
     *
     * @return bool whether it did, so whatever is shared with the frames in
     *              between has to be set up again
     */
    public function breathe(): bool
    {
        if ($this->deadline === null || hrtime(true) < $this->deadline) {
            return false;
        }
        \Fiber::suspend();

        return true;
    }
}
