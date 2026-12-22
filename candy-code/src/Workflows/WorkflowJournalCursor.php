<?php

declare(strict_types=1);

namespace SugarCraft\Code\Workflows;

/**
 * Where a reader of a {@see WorkflowProgressJournal} has got to: hands out the
 * decoded lines written since the last {@see read()}, at most a window's worth
 * per call, across the journal's rotation.
 *
 * Each read is one `stat` and, when the file grew, one bounded read;
 * {@see reads()} counts the reads so a test can pin that an idle run costs
 * none. The cursor knows the file by its inode: a journal that was rotated
 * away part-way is finished from its `.1` generation first, so the lines
 * written after the last read and before the rename (an agent's settle among
 * them) are still delivered, and then the cursor moves to the fresh file.
 */
final class WorkflowJournalCursor
{
    private int $offset = 0;

    /** The inode of the file $offset is into; 0 before the first read. */
    private int $inode = 0;

    /** Bytes read past, across every file, so a drain can tell progress from a move to a fresh file. */
    private int $consumed = 0;

    private int $reads = 0;

    private function __construct(
        private readonly string $path,
        private bool $fromRotated,
    ) {
    }

    /** From the top of the current file: what a reader that follows a run from now on needs. */
    public static function at(string $path): self
    {
        return new self($path, false);
    }

    /**
     * From the oldest line still kept, the rotated generation included: what
     * a reader that wants the whole run needs.
     */
    public static function fromOldest(string $path): self
    {
        return new self($path, true);
    }

    public function path(): string
    {
        return $this->path;
    }

    /** File reads made so far. */
    public function reads(): int
    {
        return $this->reads;
    }

    /** Bytes read past so far. */
    public function consumed(): int
    {
        return $this->consumed;
    }

    /**
     * The whole lines the journal gained, decoded; a line that is not a JSON
     * object is dropped.
     *
     * @return list<array<string, mixed>>
     */
    public function read(int $maxBytes): array
    {
        $source = $this->source();
        if ($source === null) {
            return [];
        }
        [$file, $size] = $source;
        if ($size === $this->offset) {
            return [];
        }

        $handle = @fopen($file, 'rb');
        if ($handle === false) {
            return [];
        }
        $this->reads++;
        try {
            if (@fseek($handle, $this->offset) !== 0) {
                return [];
            }
            $chunk = (string) fread($handle, max(1, $maxBytes));
        } finally {
            fclose($handle);
        }

        $end = strrpos($chunk, "\n");
        if ($end === false) {
            // A line longer than the window, or one still being written: skip a
            // full window of it rather than stall on it forever. In a rotated
            // file nobody is writing: it is what a killed writer left.
            if (\strlen($chunk) >= $maxBytes || $file !== $this->path) {
                $this->offset += \strlen($chunk);
                $this->consumed += \strlen($chunk);
            }

            return [];
        }
        $this->offset += $end + 1;
        $this->consumed += $end + 1;

        $events = [];
        foreach (explode("\n", substr($chunk, 0, $end)) as $line) {
            $event = json_decode($line, true);
            if (is_array($event)) {
                $events[] = $event;
            }
        }

        return $events;
    }

    /**
     * The file to read on from and its size. Normally the journal itself; but
     * when the journal this cursor was part-way through was renamed to `.1`,
     * that generation's unread end first. Byte for byte a rotated generation
     * is never written again, so once it is read to its end the cursor moves
     * to the fresh file from its top.
     *
     * @return ?array{0: string, 1: int}
     */
    private function source(): ?array
    {
        $rotated = $this->path . '.1';
        if ($this->fromRotated) {
            // Starting in the rotated generation is being part-way through a
            // journal that was renamed, at its first byte.
            $this->fromRotated = false;
            clearstatcache(true, $rotated);
            $old = is_link($rotated) ? false : @stat($rotated);
            $this->inode = $old === false ? 0 : (int) $old['ino'];
        }
        clearstatcache(true, $this->path);
        $current = is_link($this->path) ? false : @stat($this->path);
        if ($this->inode !== 0 && ($current === false || (int) $current['ino'] !== $this->inode)) {
            clearstatcache(true, $rotated);
            $old = is_link($rotated) ? false : @stat($rotated);
            if ($old !== false && (int) $old['ino'] === $this->inode && (int) $old['size'] > $this->offset) {
                return [$rotated, (int) $old['size']];
            }
            if ($current === false) {
                return null;
            }
            $this->offset = 0;
        }
        if ($current === false) {
            return null;
        }
        $this->inode = (int) $current['ino'];
        if ((int) $current['size'] < $this->offset) {
            // Shrunk in place, or a file system without inode numbers.
            $this->offset = 0;
        }

        return [$this->path, (int) $current['size']];
    }
}
