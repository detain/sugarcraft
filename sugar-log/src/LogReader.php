<?php

declare(strict_types=1);

namespace SugarCraft\Log;

use SugarCraft\Log\Formatter\TextFormatter;

/**
 * Read side of a log file: `LogReader::new($path, LogFormat::Json)->tail(50)`.
 *
 * {@see tail()} seeks to the end and reads backwards in fixed chunks until it
 * has the lines it needs, so the cost follows the lines asked for, not the
 * file size — tailing a multi-gigabyte log reads a few kilobytes.
 *
 * {@see follow()} reads on from a {@see LogCursor}, so a follower takes
 * every line written since its last read, not just the newest few.
 *
 * Lines are read in {@see LineMode::Trimmed} by default: every carriage
 * return at the end of a line, before its newline, is dropped, and blank or
 * whitespace-only lines are not records. The raw-line mode, `withLineMode(LineMode::Raw)`, keeps the
 * carriage return on every line and counts whitespace-only lines toward $n
 * and $limit; everything else (the torn final line, the chunked backwards
 * read, the cursor) is the same in both modes.
 *
 * The byte-window mode, `tailWindow($n, ByteWindow::new())`, is an opt-in
 * read beside {@see tail()}: it reads a window at the end of the file,
 * grown until it starts on a whole line, drops a final line still missing
 * its newline, and says whether the window was cut
 * ({@see WindowTail}). tail() and follow() never use it.
 *
 * A line is read whole by default, so with no cap nothing bounds a read:
 * one line longer than the window is read in full, up to the whole file.
 * {@see withMaxLineBytes()} closes that [sugar-log-033] — every line comes
 * back cut to its first bytes, the backwards read never holds more than the
 * cap of one unfinished line, and the window stops growing one first window
 * plus the cap from the end.
 *
 * Immutable: every with*() returns a new reader through mutate(). Rotation
 * (SL-ROT-1) is understood: tail() reads back through the kept generations
 * (`path.1`, `path.2`, …) when the current file holds fewer lines than
 * asked, and follow() notices a rename-to-`.1` — a cursor whose inode now
 * lives in a generation is served the rest of that generation and the whole
 * current file in one non-fresh chunk. A file truncated in place is still a
 * fresh restart; the fingerprint catches it. The byte-window mode is
 * single-file until {@see withGenerations()} gives tailWindow() the same
 * walk under a cap [sugar-log-024].
 *
 * Original SugarCraft read side: charmbracelet/log has no reader.
 */
final readonly class LogReader
{
    /** Bytes read per backwards step; one line longer than this still parses (the steps join). */
    public const CHUNK_BYTES = 8192;

    /** Bytes of the file's head, and of the bytes before a cursor, that a {@see LogCursor} fingerprints. */
    public const FINGERPRINT_BYTES = 256;

    /**
     * The $stat*Filter fields are the [sugar-log-025] test seams: each is an
     * `array -> array` filter over the real call's answer at one read site,
     * so the stat regimes these readers must survive — FAT-family volumes
     * that report no inode, legacy Windows stat and some network
     * filesystems that report no mode type bits — are pinned on Linux. They
     * stay private and null for every public path through the class; tests
     * install them through the class-scoped mutate() (the
     * {@see PanicFormatter} constructor-seam pattern). A false lstat
     * (nothing at the path) never reaches a filter: absence is the real
     * answer, not a platform gap.
     */
    private function __construct(
        public string $path,
        public LogFormat $format,
        public PartsOrder $partsOrder,
        public LineMode $lineMode = LineMode::Trimmed,
        public ?int $maxLineBytes = null,
        public int $generations = 0,
        private ?\Closure $lstatFilter = null,
        private ?\Closure $statFilter = null,
        private ?\Closure $fstatFilter = null,
    ) {
    }

    /**
     * A reader over $path that parses lines as $format. $partsOrder is the
     * writer's text layout ({@see TextFormatter::withPartsOrder()}); it only
     * steers where a text line's level is looked for, and defaults to
     * PartsOrder::new(), the layout a TextFormatter writes unless told otherwise.
     */
    public static function new(string $path, LogFormat $format = LogFormat::Text, ?PartsOrder $partsOrder = null): self
    {
        return new self($path, $format, $partsOrder ?? PartsOrder::new());
    }

    /**
     * A reader over $path that parses lines as JSON — the named-preset form
     * of `LogReader::new($path, LogFormat::Json)` (in-repo precedent:
     * {@see PartsOrder::syslog()}). No parts order is taken: it steers only
     * where a text line's level is looked for, and a JSON line needs no
     * looking.
     */
    public static function json(string $path): self
    {
        return self::new($path, LogFormat::Json);
    }

    /**
     * A reader over $path that parses lines as `key=value` pairs — the
     * named-preset form of `LogReader::new($path, LogFormat::Logfmt)`. Like
     * {@see json()}, it takes no parts order: logfmt lines are self-describing.
     */
    public static function logfmt(string $path): self
    {
        return self::new($path, LogFormat::Logfmt);
    }

    public function withPath(string $path): self
    {
        return $this->mutate(['path' => $path]);
    }

    public function withFormat(LogFormat $format): self
    {
        return $this->mutate(['format' => $format]);
    }

    /** The PartsOrder the text lines were written with; JSON and logfmt ignore it. */
    public function withPartsOrder(PartsOrder $partsOrder): self
    {
        return $this->mutate(['partsOrder' => $partsOrder]);
    }

    /**
     * How each line's bytes are treated before it is parsed:
     * {@see LineMode::Trimmed} (the default) or the raw-line mode,
     * {@see LineMode::Raw}, which keeps the carriage return before the
     * newline and counts whitespace-only lines as records.
     */
    public function withLineMode(LineMode $lineMode): self
    {
        return $this->mutate(['lineMode' => $lineMode]);
    }

    /**
     * Read no line as longer than $bytes: a longer line is answered as its
     * first $bytes, and the read never holds more than the cap of one
     * unfinished line [sugar-log-033]. Unset — the default — a line of any
     * length is read whole, which is what makes the read unbounded: one 2 GB
     * line an attacker appended to a log a TUI points at forces a 2 GB
     * string here.
     *
     * The cap bounds what a line costs, not what a read answers.
     * {@see tail()} and {@see follow()} still walk to where a capped line
     * begins, so the records they promise are the records they answer;
     * {@see tailWindow()} reads whole lines only, so a line whose start the
     * window cannot reach within the cap is dropped like any other
     * incomplete line, and {@see WindowTail::cut()} says bytes were left out.
     *
     * @throws \InvalidArgumentException When $bytes is zero or less.
     */
    public function withMaxLineBytes(int $bytes): self
    {
        if ($bytes < 1) {
            throw new \InvalidArgumentException(
                Lang::t('viewer.not_positive', ['name' => 'maxLineBytes', 'value' => (string) $bytes]),
            );
        }

        return $this->mutate(['maxLineBytes' => $bytes]);
    }

    /**
     * Walk back through at most $max rotated generations (`path.1`,
     * `path.2`, …) when {@see tailWindow()} comes back short of its count
     * [sugar-log-024]: the current file first, the remainder of the count
     * filled from each generation in turn, oldest first — the fill rule
     * {@see tail()} has always applied and the loop candy-code's audit log
     * reader hand-rolls today — and `.1` never opened when the current
     * file's tail already fills the count. Default 0 leaves tailWindow()
     * single-file, its behavior before this knob. {@see tail()} and
     * {@see follow()} are untouched by it: their SL-ROT-1 walk is bounded by
     * the keep ceiling, not by this number.
     *
     * @throws \InvalidArgumentException When $max is negative.
     */
    public function withGenerations(int $max): self
    {
        if ($max < 0) {
            throw new \InvalidArgumentException(
                Lang::t('reader.negative_count', ['count' => (string) $max]),
            );
        }

        return $this->mutate(['generations' => $max]);
    }

    /**
     * The last $n records of the file, oldest first. With a $filter, the last
     * $n records the filter keeps: the scan goes on back through the file
     * until it has them, so matches far from the end are found too, at the
     * cost of reading back to them.
     *
     * Blank lines are not records and do not count toward $n; in the
     * raw-line mode ({@see withLineMode()}) a whitespace-only line is a
     * record and counts, and only an empty line is skipped. A final line
     * without its newline (a write in flight) is returned like any other —
     * the same answer `tail(1)` gives, and a fresh {@see follow()} with no
     * cursor returns these same records. A file that does not exist yet has
     * no records: a log nobody has written to is an answer, not an error.
     *
     * With {@see withMaxLineBytes()} set, a line longer than the cap comes
     * back as its first bytes; the scan still goes to where that line
     * begins, so $n records come back whether or not one of them is huge.
     *
     * @return list<LogRecord>
     *
     * @throws \InvalidArgumentException When $n is negative.
     * @throws \RuntimeException         When the path exists but is not a readable regular file.
     */
    public function tail(int $n, ?LogFilter $filter = null): array
    {
        if ($n < 0) {
            throw new \InvalidArgumentException(Lang::t('reader.negative_count', ['count' => (string) $n]));
        }
        if ($n === 0) {
            return [];
        }
        $handle = $this->open();
        if ($handle === null) {
            return [];
        }

        try {
            $records = $this->backwards($handle, (int) (\fstat($handle)['size'] ?? 0), $n, $filter);

            // Rotated generations hold the lines the current file lost by
            // being renamed away (SL-ROT-1): walk `.1`, `.2`, … from newest
            // to oldest and prepend until the tail is full or a generation
            // is missing (the keep ceiling).
            for ($i = 1; count($records) < $n; ++$i) {
                $generation = Rotator::generationPath($this->path, $i);
                \clearstatcache(true, $generation);

                if (!\is_file($generation)) {
                    break;
                }

                $older = $this->backwardsFrom($generation, $n - count($records), $filter);

                if ($older === null) {
                    break;
                }

                $records = [...$older, ...$records];
            }

            return $records;
        } finally {
            \fclose($handle);
        }
    }

    /**
     * The byte-window mode: the last $n complete lines inside a backward
     * window at the end of the file, oldest first, read as
     * {@see ByteWindow} describes. {@see tail()} and {@see follow()} are
     * untouched by it; this is a separate read.
     *
     * The window starts at the last {@see ByteWindow::$firstBytes} bytes
     * and grows by {@see ByteWindow::$growth} until it meets its
     * {@see ByteWindow::$boundary} (offset 0 or just after a newline), so
     * its first line is whole. With no {@see withMaxLineBytes()} cap the
     * growth has none either: a line longer than the window is read in
     * full, up to the whole file. A cap stops the growth one first window
     * beyond the cap — the farthest back a line that long can begin — so a
     * longer one leaves its tail at the window's start; that fragment is
     * not a whole line and is dropped. Only lines ending in a newline are
     * read: a
     * final line still missing its newline is dropped, where {@see tail()}
     * returns it. The line mode ({@see withLineMode()}) decides which lines
     * are records, as in {@see tail()}. Lines past the window are never
     * read, so fewer than $n may come back; {@see WindowTail::cut()} then
     * says whether the file holds older bytes the window left out, or the
     * whole file was read and a caller after more lines has to look in
     * another file. A missing file answers no records and an uncut window.
     *
     * The path is checked with lstat, as candy-code's audit log reader and
     * {@see LogTailWindow} check it: whenever the mode type bits are known
     * a symlink at the path is refused, even one to a regular file, so the
     * read never follows a link out of the directory that holds the log;
     * where they read zero the open is attempted, so a symlink can be
     * followed (the post-fopen fstat check is the backstop). {@see tail()}
     * and {@see follow()} still follow links.
     *
     * With {@see LineMode::Raw} and the default {@see ByteWindow::new()},
     * the lines are the ones candy-code's audit log reader takes from one
     * file before it parses them. The answers for a refused path differ:
     * that reader sizes the file through any link before its lstat check,
     * so it answers unreadable only when that size is not zero: a symlink to
     * a non-empty file, a directory, a non-empty file it cannot open. A
     * fifo, a dangling symlink, a symlink to an empty file and an empty file
     * it cannot open are no rows, not unreadable, there. This throws a
     * \RuntimeException for all of them, so a caller standing in for that
     * reader cannot answer unreadable on every throw. A missing file is no
     * records, not unreadable, in both.
     *
     * With {@see withGenerations()} set, a read that comes back short of $n
     * fills its remainder from the rotated generations — `path.1`, then
     * `path.2`, … — oldest first, the way {@see tail()} walks them, stopping
     * at the cap or at the first generation that is missing or unreadable.
     * The window is per file, so a generation cut by its own window leaves
     * lines behind there just as the current file does, and $start keeps
     * describing the current file alone.
     *
     * @throws \InvalidArgumentException When $n is negative.
     * @throws \RuntimeException         When something other than a readable regular file is at the path, a symlink included whenever the mode type bits are known.
     */
    public function tailWindow(int $n, ByteWindow $window): WindowTail
    {
        if ($n < 0) {
            throw new \InvalidArgumentException(Lang::t('reader.negative_count', ['count' => (string) $n]));
        }
        $handle = $this->openNoFollow();
        if ($handle === null) {
            return new WindowTail([], 0);
        }
        $tail = $this->windowFrom($handle, $n, $window);

        // [sugar-log-024] Short of $n, the lines the current file's window
        // cannot hold may live in the rotated generations. Same oldest-first
        // fill as tail(): `.1` supplies the remainder — and is never opened
        // when the tail already fills $n — `.2` supplies what `.1` could
        // not, and the walk stops at the cap, at the first missing
        // generation (the keep ceiling), or at one that cannot be read, the
        // way tail() stops at a generation backwardsFrom() cannot open. A
        // window cut at the current file leaves older lines behind there
        // too, and filling from `.1` anyway is what the audit log reader's
        // hand-rolled loop has always done with the same two files; $start
        // keeps describing the current file alone.
        for ($i = 1; $i <= $this->generations && \count($tail->records) < $n; ++$i) {
            $older = $this->generationWindow(Rotator::generationPath($this->path, $i), $n - \count($tail->records), $window);

            if ($older === null) {
                break;
            }

            $tail = new WindowTail([...$older->records, ...$tail->records], $tail->start);
        }

        return $tail;
    }

    /**
     * The windowed read of one open file: tailWindow()'s single-file body,
     * shared by the current file and every generation the walk opens. Takes
     * ownership of $handle and closes it.
     *
     * @param resource $handle
     */
    private function windowFrom(mixed $handle, int $n, ByteWindow $window): WindowTail
    {
        try {
            $size = (int) (\fstat($handle)['size'] ?? 0);
            $start = $this->windowStart($handle, $size, $window);
            if ($n === 0) {
                return new WindowTail([], $start);
            }
            // A capped window may have stopped inside a line longer than the
            // cap. The mode answers whole lines, so the bytes of it the
            // window holds go, the same way the torn final line below does.
            $fragment = $start > 0 && $this->maxLineBytes !== null
                && !self::atBoundary($handle, $start, $window->boundary);
            \fseek($handle, $start);
            $lines = \explode("\n", self::readExactly($handle, $size - $start));
            if ($fragment) {
                \array_shift($lines);
            }
        } finally {
            \fclose($handle);
        }

        // The piece after the last newline is '' (a clean end) or a line
        // still being written: either way it is not a complete line.
        \array_pop($lines);
        /** @var list<LogRecord> $newestFirst */
        $newestFirst = [];
        for ($i = \count($lines) - 1; $i >= 0 && \count($newestFirst) < $n; --$i) {
            $this->keep($lines[$i], $newestFirst, null);
        }

        return new WindowTail(\array_reverse($newestFirst), $start);
    }

    /**
     * The windowed read of one rotated generation, or null when nothing a
     * window can be read over is at $path. The shape check is the current
     * file's no-follow one, so a symlinked generation ends the walk instead
     * of being followed; unlike the current file, nothing here throws — an
     * unreadable generation is the walk's stop signal, not a failed read.
     */
    private function generationWindow(string $path, int $n, ByteWindow $window): ?WindowTail
    {
        \clearstatcache(true, $path);
        $stat = @\lstat($path);
        if ($stat === false) {
            return null;
        }
        $type = (int) $stat['mode'] & 0o170000;
        $handle = ($type === 0 || $type === 0o100000) ? @\fopen($path, 'rb') : false;
        if ($handle === false) {
            return null;
        }
        if (((int) (\fstat($handle)['mode'] ?? 0) & 0o170000) !== 0o100000) {
            \fclose($handle);

            return null;
        }

        return $this->windowFrom($handle, $n, $window);
    }

    /**
     * Follow the file from $from: the records written since that cursor, or,
     * with no cursor or when the file was truncated or replaced since it was
     * taken, the last $n records as {@see tail()} finds them ($fresh then
     * says to replace rather than extend). Either way only records $filter
     * keeps come back, and the returned cursor resumes the next read. A file
     * truncated in place and regrown past the cursor before this read is
     * caught by the cursor's fingerprint ({@see LogCursor}).
     *
     * The torn-line rule is tail()'s: a final line still missing its
     * newline is a record, and the fresh read returns it exactly as tail()
     * does. The cursor sits just past the last newline, so a resumed read
     * takes only whole lines: a line that was in flight at the fresh read
     * is served again, whole, by the read after its newline lands — never
     * twice whole, never torn in two. $limit caps the records a resumed
     * read returns, keeping the newest, so a reader that fell far behind
     * does not hold them all; null takes every one.
     * In the raw-line mode ({@see withLineMode()}) a whitespace-only line
     * is a record and counts toward $n and $limit, and every line keeps the
     * carriage return before its newline.
     *
     * On a platform whose stat reports no inode, zero reads as unknown,
     * never as equal [sugar-log-025]: cursor validity then rests on the
     * fingerprint and size continuity alone, and a zero-inode cursor is
     * never matched to a rotated generation.
     *
     * @throws \InvalidArgumentException When $n or $limit is negative.
     * @throws \RuntimeException         When the path exists but is not a readable regular file.
     */
    public function follow(?LogCursor $from, int $n, ?LogFilter $filter = null, ?int $limit = null): LogChunk
    {
        foreach ([$n, $limit ?? 0] as $count) {
            if ($count < 0) {
                throw new \InvalidArgumentException(Lang::t('reader.negative_count', ['count' => (string) $count]));
            }
        }
        $handle = $this->open();
        if ($handle === null) {
            return new LogChunk([], null, true);
        }

        try {
            $stat = $this->fstat($handle);
            $inode = (int) ($stat['ino'] ?? 0);
            $size = (int) ($stat['size'] ?? 0);
            $end = self::lineEnd($handle, $size);
            $cursor = new LogCursor($end, $inode, self::fingerprint($handle, $end));

            // A cursor holds only while the bytes before it are still the
            // ones it was taken past: same file, not shorter, and the same
            // head and line ending there. A file truncated in place and
            // regrown past the offset keeps its inode and length, so only
            // the fingerprint catches it. Anything else starts over from
            // the tail. Zero is unknown, not equal [sugar-log-025]: where
            // the file's inode reads 0 the equality test would pass for
            // every file, so it counts only when $inode is known and the
            // fingerprint plus size continuity carry the verdict alone.
            if ($from !== null && ($inode === 0 || $from->inode === $inode)
                && $from->offset <= $end
                && $from->fingerprint === self::fingerprint($handle, $from->offset)) {
                return new LogChunk($this->forwards($handle, $from->offset, $end, $filter, $limit), $cursor, false);
            }

            // The inode under the cursor may now live in a rotated
            // generation: the file was renamed to `.1` (SL-ROT-1), not
            // replaced. Serve the rest of that generation plus the current
            // file as one continuous, non-fresh chunk.
            if ($from !== null) {
                $generation = $this->generationHolding($from->inode);

                if ($generation !== null) {
                    $records = [...$this->forwardsFromGeneration($generation, $from->offset, $filter),
                        ...$this->forwards($handle, 0, $end, $filter, null),
                    ];

                    if ($limit !== null) {
                        $records = \array_slice($records, -$limit);
                    }

                    return new LogChunk($records, $cursor, false);
                }
            }

            // One torn-line rule with tail(): read back from the file's
            // end, so a final line still missing its newline comes back as
            // tail() returns it. The cursor above sits at the last newline,
            // so the resume serves that line whole once it lands.
            return new LogChunk($n === 0 ? [] : $this->backwards($handle, $size, $n, $filter), $cursor, true);
        } finally {
            \fclose($handle);
        }
    }

    /**
     * @return resource|null null when nothing exists at the path
     *
     * @throws \RuntimeException When the path exists but is not a readable regular file.
     */
    private function open(): mixed
    {
        \clearstatcache(true, $this->path);
        if (!\file_exists($this->path)) {
            return null;
        }
        $handle = \is_file($this->path) ? @\fopen($this->path, 'rb') : false;
        if ($handle === false) {
            throw new \RuntimeException(Lang::t('reader.unreadable', ['path' => $this->path]));
        }

        return $handle;
    }

    /**
     * Tail a rotated generation by path, or null when it cannot be opened.
     */
    private function backwardsFrom(string $path, int $n, ?LogFilter $filter): ?array
    {
        $handle = @\fopen($path, 'rb');

        if (!\is_resource($handle)) {
            return null;
        }

        try {
            return $this->backwards($handle, (int) (\fstat($handle)['size'] ?? 0), $n, $filter);
        } finally {
            \fclose($handle);
        }
    }

    /**
     * The generation path whose inode matches $inode, or null when none of
     * `.1`, `.2`, … exists with it (the scan stops at the first missing one,
     * which is where the Logger's keep ceiling lives). A $inode of 0 — the
     * unknown an inode-less platform leaves in a cursor — matches no
     * generation and returns null at once [sugar-log-025].
     */
    private function generationHolding(int $inode): ?string
    {
        if ($inode === 0) {
            return null;
        }

        for ($i = 1;; ++$i) {
            $generation = Rotator::generationPath($this->path, $i);
            \clearstatcache(true, $generation);

            if (!\is_file($generation)) {
                return null;
            }

            if ((int) ($this->stat($generation)['ino'] ?? 0) === $inode) {
                return $generation;
            }
        }
    }

    /**
     * Everything from $offset to the last whole line of a generation.
     */
    private function forwardsFromGeneration(string $path, int $offset, ?LogFilter $filter): array
    {
        $handle = @\fopen($path, 'rb');

        if (!\is_resource($handle)) {
            return [];
        }

        try {
            $end = self::lineEnd($handle, (int) (\fstat($handle)['size'] ?? 0));

            return $offset <= $end ? $this->forwards($handle, $offset, $end, $filter, null) : [];
        } finally {
            \fclose($handle);
        }
    }

    /**
     * As {@see open()}, but the shape is checked with lstat, never stat, so
     * whenever the mode type bits are known a symlink at the path is refused
     * rather than followed and a fifo is never opened; where they read zero
     * the open is attempted, so a fifo can block and a symlink can be
     * followed (the post-fopen fstat check is the backstop). The handle is
     * checked again, so a directory swapped in between
     * the check and the open is caught; a symlink to a regular file swapped
     * in inside that window is not, since fopen() has no O_NOFOLLOW (the
     * residual race {@see LogTailWindow} accepts too). All-zero mode type
     * bits read as unknown, not as "not a regular file": the open is then
     * attempted and judged by the post-fopen check alone [sugar-log-025].
     *
     * @return resource|null null when nothing exists at the path
     *
     * @throws \RuntimeException When something other than a readable regular file is at the path.
     */
    private function openNoFollow(): mixed
    {
        \clearstatcache(true, $this->path);
        $stat = $this->lstat($this->path);
        if ($stat === false) {
            return null;
        }
        $type = (int) $stat['mode'] & 0o170000;
        $handle = ($type === 0 || $type === 0o100000) ? @\fopen($this->path, 'rb') : false;
        if ($handle !== false && ((int) (\fstat($handle)['mode'] ?? 0) & 0o170000) !== 0o100000) {
            \fclose($handle);
            $handle = false;
        }
        if ($handle === false) {
            throw new \RuntimeException(Lang::t('reader.unreadable', ['path' => $this->path]));
        }

        return $handle;
    }

    /**
     * The last $n kept records of the bytes before $position, oldest first.
     *
     * @param resource $handle
     * @return list<LogRecord>
     */
    private function backwards(mixed $handle, int $position, int $n, ?LogFilter $filter): array
    {
        // The unfinished line, as the chunks read so far, newest first.
        // Only each new chunk is searched for newlines, and the pieces are
        // joined once the line is complete, so a line many chunks long
        // costs its length, not its length squared.
        /** @var list<string> $carry */
        $carry = [];
        $carryBytes = 0;
        /** @var list<LogRecord> $newestFirst */
        $newestFirst = [];

        while ($position > 0 && \count($newestFirst) < $n) {
            $step = \min(self::CHUNK_BYTES, $position);
            $position -= $step;
            \fseek($handle, $position);
            $pieces = \explode("\n", self::readExactly($handle, $step));
            if (\count($pieces) === 1) {
                $carry[] = $pieces[0];
                $carryBytes = $this->clipCarry($carry, $carryBytes + \strlen($pieces[0]));
                continue;
            }

            $continued = \array_pop($pieces);
            $carry[] = $continued;
            $carryBytes = $this->clipCarry($carry, $carryBytes + \strlen($continued));
            $this->keep(\implode('', \array_reverse($carry)), $newestFirst, $filter);
            // The first piece may continue into bytes not read yet, so it
            // waits for the next step (or for the start of the file).
            $waiting = \array_shift($pieces);
            $carry = [$waiting];
            $carryBytes = $this->clipCarry($carry, \strlen($waiting));
            for ($i = \count($pieces) - 1; $i >= 0 && \count($newestFirst) < $n; --$i) {
                $this->keep($pieces[$i], $newestFirst, $filter);
            }
        }

        if ($position === 0 && \count($newestFirst) < $n) {
            $this->keep(\implode('', \array_reverse($carry)), $newestFirst, $filter);
        }

        return \array_slice(\array_reverse($newestFirst), -$n);
    }

    /**
     * Trim the unfinished line in $carry back to at most
     * {@see $maxLineBytes} bytes and answer what it holds, so a line many
     * chunks long costs the cap and not its length [sugar-log-033]. $carry
     * is newest-read first, and reading backwards means every new piece lies
     * before the ones in hand, so the entries at its front are the end of
     * the line: they are what goes. The scan still walks to where the line
     * starts, which is what keeps the record count the read promises.
     *
     * @param list<string> $carry
     */
    private function clipCarry(array &$carry, int $bytes): int
    {
        $cap = $this->maxLineBytes;
        while ($cap !== null && $bytes > $cap && $carry !== []) {
            $excess = $bytes - $cap;
            if (\strlen($carry[0]) <= $excess) {
                $bytes -= \strlen($carry[0]);
                \array_shift($carry);

                continue;
            }
            $carry[0] = \substr($carry[0], 0, \strlen($carry[0]) - $excess);
            $bytes -= $excess;
        }

        return $bytes;
    }

    /**
     * Add $piece — the bytes that follow what $carry holds — to the
     * unfinished line and answer the bytes it now holds. Read forwards, the
     * line's first bytes are the ones already in hand, so the cap is the
     * point where the accumulation stops [sugar-log-033].
     *
     * @param list<string> $carry
     */
    private function pushCarry(array &$carry, int $bytes, string $piece): int
    {
        $cap = $this->maxLineBytes;
        if ($cap !== null) {
            if ($bytes >= $cap) {
                return $bytes;
            }
            if ($bytes + \strlen($piece) > $cap) {
                $piece = \substr($piece, 0, $cap - $bytes);
            }
        }
        $carry[] = $piece;

        return $bytes + \strlen($piece);
    }

    /**
     * The kept records of the bytes from $position to $end, oldest first,
     * at most the newest $limit of them.
     *
     * @param resource $handle
     * @return list<LogRecord>
     */
    private function forwards(mixed $handle, int $position, int $end, ?LogFilter $filter, ?int $limit): array
    {
        if ($limit === 0) {
            return [];
        }
        \fseek($handle, $position);
        /** @var list<string> $carry */
        $carry = [];
        $carryBytes = 0;
        /** @var list<LogRecord> $records */
        $records = [];

        while ($position < $end) {
            $bytes = self::readExactly($handle, \min(self::CHUNK_BYTES, $end - $position));
            if ($bytes === '') {
                break; // truncated under us: keep what was read
            }
            $position += \strlen($bytes);
            $pieces = \explode("\n", $bytes);
            if (\count($pieces) === 1) {
                $carryBytes = $this->pushCarry($carry, $carryBytes, $pieces[0]);
                continue;
            }

            $carryBytes = $this->pushCarry($carry, $carryBytes, \array_shift($pieces));
            $this->keep(\implode('', $carry), $records, $filter);
            $carry = [];
            $carryBytes = $this->pushCarry($carry, 0, \array_pop($pieces));
            foreach ($pieces as $piece) {
                $this->keep($piece, $records, $filter);
            }
            if ($limit !== null && \count($records) > 2 * $limit) {
                $records = \array_slice($records, -$limit);
            }
        }
        // $end sits just past a newline, so a carry left over is a line the
        // file lost under the read: it is not taken.

        return $limit === null ? $records : \array_slice($records, -$limit);
    }

    /**
     * The offset just past the last newline before $size: where the complete
     * lines end. 0 when there is none.
     *
     * @param resource $handle
     */
    private static function lineEnd(mixed $handle, int $size): int
    {
        $position = $size;
        while ($position > 0) {
            $step = \min(self::CHUNK_BYTES, $position);
            $position -= $step;
            \fseek($handle, $position);
            $at = \strrpos(self::readExactly($handle, $step), "\n");
            if ($at !== false) {
                return $position + $at + 1;
            }
        }

        return 0;
    }

    /**
     * Where a {@see ByteWindow} over a file of $size bytes begins: the first
     * window, grown until it meets the window's boundary, the file start,
     * or — with a {@see $maxLineBytes} cap — one first window plus the cap
     * from the end, which is as far back as a line no longer than the cap
     * can begin [sugar-log-033].
     *
     * @param resource $handle
     */
    private function windowStart(mixed $handle, int $size, ByteWindow $window): int
    {
        $span = \min($size, $window->firstBytes);
        $start = $size - $span;
        $ceiling = $this->maxLineBytes === null
            ? $size
            : \min($size, $window->firstBytes + $this->maxLineBytes);
        while ($start > 0 && !self::atBoundary($handle, $start, $window->boundary)) {
            if ($span >= $ceiling) {
                break;
            }
            // Past $size / $growth the next span is the whole file; checking
            // first keeps the product from overflowing for a huge factor.
            $span = \min($span > \intdiv($size, $window->growth) ? $size : $span * $window->growth, $ceiling);
            $start = $size - $span;
        }

        return $start;
    }

    /**
     * Whether a window beginning at $start (past offset 0) meets $boundary.
     *
     * @param resource $handle
     */
    private static function atBoundary(mixed $handle, int $start, WindowBoundary $boundary): bool
    {
        return match ($boundary) {
            WindowBoundary::LineStart => \fseek($handle, $start - 1) === 0 && self::readExactly($handle, 1) === "\n",
        };
    }

    /**
     * A digest of the file's first bytes and of the bytes just before
     * $offset, {@see FINGERPRINT_BYTES} of each (fewer when $offset is
     * nearer the start): what a cursor at $offset was taken past.
     *
     * @param resource $handle
     */
    private static function fingerprint(mixed $handle, int $offset): string
    {
        $span = \min(self::FINGERPRINT_BYTES, $offset);
        if ($span === 0) {
            return '';
        }
        \fseek($handle, 0);
        $head = self::readExactly($handle, $span);
        \fseek($handle, $offset - $span);

        return \hash('xxh128', $head . "\0" . self::readExactly($handle, $span));
    }

    /**
     * Parses $piece onto $into when it is a line and $filter keeps it.
     * What counts as a line follows {@see $lineMode}, and no line is longer
     * than {@see $maxLineBytes}: the cap is applied here, the one place all
     * three read paths join, so tail(), follow() and tailWindow() answer the
     * same bytes for the same line [sugar-log-033].
     *
     * @param list<LogRecord> $into
     */
    private function keep(string $piece, array &$into, ?LogFilter $filter): void
    {
        if ($this->maxLineBytes !== null && \strlen($piece) > $this->maxLineBytes) {
            $piece = \substr($piece, 0, $this->maxLineBytes);
        }
        if ($this->lineMode === LineMode::Raw) {
            if ($piece === '') {
                return;
            }
            $line = $piece;
        } else {
            $line = \rtrim($piece, "\r");
            if (\trim($line) === '') {
                return;
            }
        }
        $record = $this->parse($line);
        if ($filter === null || $filter->matches($record)) {
            $into[] = $record;
        }
    }

    /**
     * @param resource $handle
     */
    private static function readExactly(mixed $handle, int $length): string
    {
        // [SL-034] The loop lives once, in the shared helper, so every
        // buffered reader in the library answers short reads the same way.
        return \SugarCraft\Log\Support\ExactRead::read($handle, $length);
    }

    /**
     * @return array<string, mixed>|false
     */
    private function lstat(string $path): array|false
    {
        $stat = @\lstat($path);

        return $stat === false || $this->lstatFilter === null ? $stat : ($this->lstatFilter)($stat);
    }

    /**
     * @return array<string, mixed>
     */
    private function stat(string $path): array
    {
        $stat = \stat($path) ?? [];

        return $this->statFilter === null ? $stat : ($this->statFilter)($stat);
    }

    /**
     * @param resource $handle
     *
     * @return array<string, mixed>
     */
    private function fstat(mixed $handle): array
    {
        $stat = \fstat($handle) ?? [];

        return $this->fstatFilter === null ? $stat : ($this->fstatFilter)($stat);
    }

    private function parse(string $line): LogRecord
    {
        return match ($this->format) {
            LogFormat::Json => self::parseJson($line),
            LogFormat::Logfmt => self::parseLogfmt($line),
            LogFormat::Text => $this->parseText($line),
        };
    }

    private static function parseJson(string $line): LogRecord
    {
        try {
            $decoded = \json_decode($line, true, 512, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return new LogRecord($line, null, $line);
        }
        if (!\is_array($decoded) || \array_is_list($decoded)) {
            return new LogRecord($line, null, $line);
        }

        return self::fromMembers($line, $decoded);
    }

    private static function parseLogfmt(string $line): LogRecord
    {
        $pairs = self::logfmtPairs($line);
        if ($pairs === null) {
            return new LogRecord($line, null, $line);
        }

        return self::fromMembers($line, $pairs);
    }

    /**
     * Splits the envelope members the formatters write from the context.
     *
     * @param array<array-key, mixed> $members
     */
    private static function fromMembers(string $line, array $members): LogRecord
    {
        $level = \is_string($members['level'] ?? null) ? Level::fromLabel($members['level']) : null;
        $message = $members['msg'] ?? null;
        $fields = [];
        foreach ($members as $key => $value) {
            if (!\in_array((string) $key, ['level', 'msg', 'time', 'prefix', 'caller'], true)) {
                $fields[(string) $key] = $value;
            }
        }

        return new LogRecord(
            $line,
            $level,
            \is_string($message) ? $message : '',
            self::stringOrNull($members['time'] ?? null),
            self::stringOrNull($members['prefix'] ?? null),
            self::stringOrNull($members['caller'] ?? null),
            $fields,
        );
    }

    private static function stringOrNull(mixed $value): ?string
    {
        return \is_string($value) ? $value : null;
    }

    /**
     * Inverse of LogfmtFormatter::escape(): bare values end at whitespace;
     * quoted values take `\\`, `\"`, `\n`, `\r` and `\t` escapes.
     *
     * @return array<string, string>|null null when the line is not logfmt
     */
    private static function logfmtPairs(string $line): ?array
    {
        $pairs = [];
        $length = \strlen($line);
        $i = 0;
        while ($i < $length) {
            while ($i < $length && \ctype_space($line[$i])) {
                ++$i;
            }
            if ($i >= $length) {
                break;
            }

            $keyStart = $i;
            while ($i < $length && $line[$i] !== '=' && !\ctype_space($line[$i])) {
                ++$i;
            }
            if ($i >= $length || $line[$i] !== '=' || $i === $keyStart) {
                return null;
            }
            $key = \substr($line, $keyStart, $i - $keyStart);
            ++$i; // past '='

            if ($i < $length && $line[$i] === '"') {
                ++$i;
                $value = '';
                $closed = false;
                while ($i < $length) {
                    $char = $line[$i];
                    if ($char === '\\' && $i + 1 < $length) {
                        $value .= match ($line[$i + 1]) {
                            'n' => "\n",
                            'r' => "\r",
                            't' => "\t",
                            default => $line[$i + 1],
                        };
                        $i += 2;
                        continue;
                    }
                    if ($char === '"') {
                        $closed = true;
                        ++$i;
                        break;
                    }
                    $value .= $char;
                    ++$i;
                }
                if (!$closed) {
                    return null;
                }
            } else {
                $valueStart = $i;
                while ($i < $length && !\ctype_space($line[$i])) {
                    ++$i;
                }
                $value = \substr($line, $valueStart, $i - $valueStart);
            }

            $pairs[$key] = $value;
        }

        return $pairs === [] ? null : $pairs;
    }

    /**
     * Text lines keep their bytes as the message; only the level is lifted.
     *
     * The text formatter writes the level as its short label (`WRN`), so only
     * those count: a message word such as `ERROR`, `info` or `Warn` never
     * passes for the level. Styling is stripped before the search, since a
     * colored file (`CLICOLOR_FORCE`) wraps the label in SGR sequences, while
     * the record keeps the line exactly as written.
     *
     * Where the label sits follows the writer's PartsOrder ({@see
     * withPartsOrder()}): no level part means no level, a level written
     * before the message is the first label on the line, and one written
     * after it is the last, so a label-shaped word in the message is passed
     * over. What stays ambiguous is a context value containing a spaced label
     * word on a line whose level follows the message.
     */
    private function parseText(string $line): LogRecord
    {
        if (!$this->partsOrder->has(PartsOrder::PART_LEVEL)) {
            return new LogRecord($line, null, $line);
        }

        $labels = [];
        foreach (Level::cases() as $case) {
            $labels[$case->shortLabel()] = $case;
        }
        $level = null;
        $tokens = \preg_split('/\s+/', \trim(self::stripAnsi($line))) ?: [];
        foreach (self::levelFollowsMessage($this->partsOrder) ? \array_reverse($tokens) : $tokens as $token) {
            if (isset($labels[$token])) {
                $level = $labels[$token];
                break;
            }
        }

        return new LogRecord($line, $level, $line);
    }

    private static function levelFollowsMessage(PartsOrder $order): bool
    {
        $message = \array_search(PartsOrder::PART_MESSAGE, $order->parts, true);

        return $message !== false && $message < \array_search(PartsOrder::PART_LEVEL, $order->parts, true);
    }

    /** Drops CSI (SGR and friends), OSC and two-byte ESC sequences: the escapes styling writes. */
    private static function stripAnsi(string $line): string
    {
        return \preg_replace('/\x1b\[[0-?]*[ -\/]*[@-~]|\x1b\][^\x07\x1b]*(?:\x07|\x1b\\\\)?|\x1b[@-Z\\\\-_]/', '', $line) ?? $line;
    }

    /**
     * @param array<string, mixed> $changes
     */
    private function mutate(array $changes): self
    {
        return new self(...\array_merge(\get_object_vars($this), $changes));
    }
}
