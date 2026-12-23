<?php

declare(strict_types=1);

namespace SugarCraft\Input\Driver;

use SugarCraft\Input\EscapeDecoder;
use SugarCraft\Input\EscapeDecoderOptions;
use SugarCraft\Input\InputDriver;
use SugarCraft\Input\Event;

/**
 * InputDriver backed by a PHP stream resource (e.g. STDIN).
 *
 * Reads bytes from the stream in non-blocking mode and feeds them
 * through EscapeDecoder.
 *
 * Idle vs EOF: read() returns null for BOTH "nothing to read right now"
 * and "stream ended" — the null alone does not distinguish them. Call
 * isEof() to tell the difference; a poll loop that only checks for null
 * must back off (sleep between empty reads) or it busy-spins at EOF,
 * and should stop once isEof() answers true with an empty buffer.
 *
 * Windows adds two divergences, each pinned through the StreamInputOptions
 * seams and stated in the README "Platforms" section: a console stdin
 * decodes INPUT_RECORDs only when the handle carries
 * ENABLE_VIRTUAL_TERMINAL_INPUT (without it, characterless keys — arrows,
 * function keys — arrive as char==0 records and decode to silently
 * nothing), and a pipe never reports EOF to feof() without risking a
 * blocking read, so writer-gone is INFERRED: once a real chunk has
 * arrived, {@see self::PIPE_SOFT_EOF_READS} consecutive empty reads latch
 * isEof(). A pipe that has never delivered bytes is idle, never EOF, and a
 * chunk arriving after a latch revokes it.
 *
 * @see InputDriver
 */
final class StreamInputDriver implements InputDriver
{
    private EscapeDecoder $decoder;

    /** Buffered events from the last decode that haven't been returned yet. */
    private array $eventBuffer = [];

    /**
     * Cursor into {@see $eventBuffer}: events are consumed by advancing this
     * offset instead of shifting one event off the front (`array_shift`), so
     * no drain ever reindexes bytes the loop has already handed out. The
     * buffer compacts to empty once
     * fully consumed.
     */
    private int $bufferOffset = 0;

    /** Whether the caller's stream was blocking before we took it over. */
    private bool $restoresBlocking = false;

    /** Set once readNonBlocking() observes end-of-file on the stream. */
    private bool $eof = false;

    /** Latched once eofDrainedPartial() has drained a partial stranded at EOF. */
    private bool $drainedPartial = false;

    /**
     * Windows only: the console leg's reader, set when stdin IS a console (its
     * INPUT_RECORDs drained by the provider). Null means there is no console
     * leg, so the pipe leg answers the read.
     */
    private ?\Closure $consoleReader = null;

    /** Windows only: a pipe never reports EOF to feof() without blocking. */
    private bool $pipeLike = false;

    /**
     * Consecutive empty pipe-leg reads that, once a real chunk has proven the
     * writer existed, latch the Windows soft EOF (README "Platforms"). A
     * Windows pipe whose writer is gone keeps reading empty forever — fstat
     * size 0, and feof() only answers honestly after a read that could block
     * — so the end is inferred from sustained silence. At the backoff pace
     * this class contract demands (sugar-core's WindowsPipes::POLL_MICROSECONDS,
     * 10 ms per empty poll) 100 reads are about a second: the same grace
     * WindowsPipes::EXIT_DRAIN_GRACE_SECONDS gives a drain after a child
     * exits. A writer quieter than this looks gone; a chunk that then still
     * arrives revokes the latch (see read()).
     */
    public const PIPE_SOFT_EOF_READS = 100;

    /** Windows pipe leg only: a real chunk has been seen (soft-EOF precondition). */
    private bool $pipeSawData = false;

    /** Windows pipe leg only: consecutive empty reads since the last real chunk. */
    private int $pipeEmptyReads = 0;

    /**
     * Resolved platform legs (sugar-input-022): the console provider, the pipe
     * reader, and the gate both sit behind. The defaults are sugar-core's real
     * classes; a {@see StreamInputOptions} carrier swaps them for fakes so
     * either arm is executable — and pinned — on a host that is not Windows.
     */
    private \Closure $consoleProvider;
    private \Closure $pipeReader;
    private \Closure $onWindows;

    /**
     * @param resource              $stream  A readable stream resource (STDIN, fopen('php://stdin', 'r'), etc.)
     * @param EscapeDecoderOptions|null $options Decoder protocol options; null uses all-defaults
     * @param StreamInputOptions|null $seams   Platform-leg seams (console/pipe/gate); null — the
     *                                         production shape — uses the real sugar-core classes.
     *                                         Pass it by name: it is the third parameter and the
     *                                         carrier's own fields are named-only.
     *
     * The driver needs a non-blocking stream and therefore clears the blocking
     * flag on the CALLER's resource; the previous state is remembered and put
     * back when this driver is destroyed, so the hand-over is not permanent.
     * A stream whose blocking flag cannot be cleared is refused at
     * construction (POSIX leg — the Windows leg never switches, see below):
     * reads on a blocking stream would park the whole poll loop.
     *
     * @throws \InvalidArgumentException if $stream is not a resource
     * @throws \RuntimeException if the stream cannot be made non-blocking
     */
    public function __construct(
        private readonly mixed $stream,
        ?EscapeDecoderOptions $options = null,
        ?StreamInputOptions $seams = null,
    ) {
        // Parse, don't validate: a non-resource is a usage error at the
        // boundary, not a condition read() can recover from.
        if (!is_resource($this->stream)) {
            throw new \InvalidArgumentException(sprintf(
                'StreamInputDriver needs a readable stream resource, got %s.',
                get_debug_type($this->stream),
            ));
        }

        $seams ??= new StreamInputOptions();
        $this->consoleProvider = $seams->consoleProvider ?? self::defaultConsoleProvider();
        $this->pipeReader = $seams->pipeReader ?? self::defaultPipeReader();
        $this->onWindows = $seams->onWindows ?? self::defaultWindowsProbe();

        $this->decoder = new EscapeDecoder($options);
        $meta = @stream_get_meta_data($this->stream);
        if (is_array($meta) && ($meta['blocked'] ?? false) === true) {
            $this->restoresBlocking = true;
        }
        if (($this->onWindows)()) {
            // stream_set_blocking() fails on Windows stdio pipes and the console,
            // and select() reports an empty pipe as readable. So: a console stdin is read
            // as INPUT_RECORDs (sugar-core's WindowsConsoleInput), and a pipe or
            // file with fstat-sized reads that never park. Neither needs the
            // non-blocking switch, so none is attempted and none is restored.
            //
            // The uri test below and the console-before-pipe dispatch in
            // readNonBlocking() are the leg-selection law sugar-input-042 used
            // to guard with a source-text scan; StreamInputDriverTest now pins
            // it by driving both legs with fakes.
            $this->restoresBlocking = false;
            $uri = is_array($meta) ? (string) ($meta['uri'] ?? '') : '';
            $this->consoleReader = $uri === 'php://stdin' ? ($this->consoleProvider)() : null;
            $stat = @fstat($this->stream);
            $this->pipeLike = is_array($stat) && (((int) ($stat['mode'] ?? 0)) & 0170000) === 0010000;

            return;
        }

        if (@stream_set_blocking($this->stream, false) === false) {
            // README "Platforms" promises this throw; a stream that stays
            // blocking would park the first fread and the loop with it. The
            // switch failed, so nothing was taken over and nothing may be
            // restored — the destructor must not claim the caller's flag.
            $this->restoresBlocking = false;

            throw new \RuntimeException(sprintf(
                'StreamInputDriver could not make the stream non-blocking (%s); its reads would park the poll loop.',
                is_array($meta) ? (string) ($meta['uri'] ?? 'unknown stream') : 'unknown stream',
            ));
        }
    }

    public function __destruct()
    {
        if ($this->restoresBlocking && is_resource($this->stream)) {
            @stream_set_blocking($this->stream, true);
        }
    }

    /**
     * The decoder instance behind this driver — the seam for hosts that need
     * reset() after a forged unterminated paste, flushDeferredEscape() on an
     * input-idle timer (with deferTrailingEscape), or the drop/drain counters.
     */
    public function escapeDecoder(): EscapeDecoder
    {
        return $this->decoder;
    }

    /**
     * True once the stream has reached end-of-file AND every buffered and
     * remainder event has been handed out. On a Windows pipe, "reached" is
     * the soft inference of {@see self::PIPE_SOFT_EOF_READS}, not an
     * observation. A partial sequence stranded in the decoder at EOF keeps
     * this false until eofDrainedPartial() drains it — the hatch for a
     * writer that died mid-sequence.
     */
    public function isEof(): bool
    {
        return $this->eof && !$this->hasPending();
    }

    /**
     * EOF escape hatch for a partial sequence stranded in the decoder.
     *
     * On a live stream a held partial ("\x1b[" with no final byte yet) may
     * still complete, so it stays pending and isEof() correctly answers
     * false. Once the stream has reached EOF nothing can arrive to complete
     * it: the partial is stranded, hasPending() would stay true forever, and
     * a poll loop following the class contract would spin past the end of
     * the stream. Call this after read() has answered null at EOF: it
     * discards the stranded remainder through discardStrandedTail() — one
     * counted drop that outlives the epoch — then closes the epoch with
     * reset(), whose counters do end with the stream, and latches the fact.
     * The bool answers "was a partial stranded here?" and keeps answering
     * true after the first drain, so the hatch is idempotent. Returns false
     * while the stream is live: a completable partial is left untouched.
     */
    public function eofDrainedPartial(): bool
    {
        if (!$this->eof) {
            return $this->drainedPartial;
        }

        if ($this->decoder->discardStrandedTail()) {
            $this->decoder->reset();
            $this->drainedPartial = true;
        }

        return $this->drainedPartial;
    }

    /**
     * True when more events are already decoded and waiting (driver buffer or
     * decoder remainder) — distinguishes "keep pulling" from a true idle.
     */
    public function hasPending(): bool
    {
        return $this->bufferOffset < count($this->eventBuffer) || $this->decoder->remainder() !== '';
    }

    /**
     * Read the next Event from the stream, or null when the non-blocking read
     * found no data (also returned forever after EOF once buffers are drained).
     */
    public function read(): Event|null
    {
        $event = $this->consumeBuffered();
        if ($event !== null) {
            return $event;
        }

        $chunk = $this->readNonBlocking();
        if ($chunk === '' || $chunk === false) {
            // At EOF nothing more will ever arrive: drain any remainder the
            // decoder is still holding (e.g. the "\r" that followed a
            // bracketed-paste terminator) instead of returning null forever.
            // A live stream keeps the remainder buffered awaiting more bytes.
            if ($this->consoleReader === null && $this->pipeLike) {
                // Windows pipe leg: feof() is off-limits here — it only
                // turns honest after a read that could block, and never
                // blocking is this leg's whole design. Writer-gone is
                // inferred from sustained silence, gated on a real chunk
                // having proved the writer exists: an idle writer must
                // never false-latch.
                if (!$this->eof && $this->pipeSawData && ++$this->pipeEmptyReads >= self::PIPE_SOFT_EOF_READS) {
                    $this->eof = true;
                    $this->primeBuffer($this->decoder->decode(''));
                }
            } elseif ($this->consoleReader === null && !$this->pipeLike && feof($this->stream)) {
                $this->eof = true;
                $this->primeBuffer($this->decoder->decode(''));
            }

            return $this->consumeBuffered();
        }

        if ($this->pipeLike) {
            // Soft-EOF accounting: a real chunk proves the writer is alive —
            // it resets the silence count and revokes a soft latch, so
            // isEof() never lies over a stream that still has bytes flowing.
            // (pipeLike is only ever set on the Windows leg, and there the
            // feof arm above cannot run, so this revokes the inference and
            // nothing else.)
            $this->pipeSawData = true;
            $this->pipeEmptyReads = 0;
            $this->eof = false;
        }

        $events = $this->decoder->decode($chunk);
        if ($events === []) {
            // Partial sequence — try once more with more data
            $more = $this->readNonBlocking();
            if ($more !== '' && $more !== false) {
                $events = $this->decoder->decode($more);
            }
        }
        $this->primeBuffer($events);

        return $this->consumeBuffered();
    }

    /**
     * Replace a fully-consumed buffer with freshly decoded events.
     *
     * @param list<Event> $events
     */
    private function primeBuffer(array $events): void
    {
        if ($events === []) {
            return;
        }

        $this->eventBuffer = $events;
        $this->bufferOffset = 0;
    }

    /**
     * Pop the next buffered event, compacting the buffer when drained. The
     * one consume-clear block: every caller (read's fast path included)
     * advances the cursor through here, so the compaction law is stated once.
     */
    private function consumeBuffered(): Event|null
    {
        $buffered = count($this->eventBuffer);
        if ($this->bufferOffset >= $buffered) {
            return null;
        }

        $event = $this->eventBuffer[$this->bufferOffset++];
        if ($this->bufferOffset === $buffered) {
            $this->eventBuffer = [];
            $this->bufferOffset = 0;
        }

        return $event;
    }

    /**
     * A non-blocking read of the bytes available on the stream.
     *
     * Returns '' when the stream is simply idle (nothing readable right now)
     * and false only when fread found an EOF-shaped end. A hard stream_select
     * error is neither: it throws rather than laundering into "idle", or the
     * poll loop would spin forever believing a broken fd was just quiet.
     */
    private function readNonBlocking(): string|false
    {
        // Windows: stream_select() on PHP's non-socket streams is documented
        // as unreliable there, so the Windows leg runs without any
        // non-blocking switch — the constructor returns before attempting
        // one. A console stdin is read as INPUT_RECORDs; a pipe or file is
        // read with fstat-sized reads that never park. The console leg is
        // consulted FIRST and the pipe leg only answers when there is no
        // console: that order is the law the 042 pins watch (swap the two
        // arms here and testWindowsConsoleLegOutranksThePipeLeg goes red).
        // Lifting blocking, and loudly refusing at construction a stream whose
        // blocking cannot be lifted, is the POSIX leg's law — never a silent
        // half-switch here.
        if (($this->onWindows)()) {
            if ($this->consoleReader !== null) {
                return ($this->consoleReader)();
            }

            return ($this->pipeReader)($this->stream, 8192);
        }

        $read = [$this->stream];
        $write = null;
        $except = null;
        $changed = @stream_select($read, $write, $except, 0, 0);
        if ($changed === false) {
            // select returned an ERROR (0 means "nothing readable") — surface
            // it once instead of reporting idle.
            throw new \RuntimeException(
                'StreamInputDriver: stream_select failed; the input stream cannot be polled.',
            );
        }
        if ($changed === 0) {
            return '';
        }

        return fread($this->stream, 8192);
    }

    /**
     * The real console leg: sugar-core's INPUT_RECORD reader over this
     * process's stdin, wrapped as the byte-returning closure the driver reads
     * through. `forStdin()` answers null wherever there is no console handle
     * (a piped stdin, any non-Windows host), which is what hands the read to
     * the pipe leg.
     */
    private static function defaultConsoleProvider(): \Closure
    {
        return static function (): ?\Closure {
            $console = \SugarCraft\Core\Util\Tty\WindowsConsoleInput::forStdin();

            return $console === null ? null : static fn (): string => $console->read();
        };
    }

    /**
     * The real pipe leg: sugar-core's never-blocking, fstat-sized read, so an
     * empty Windows pipe costs one stat instead of parking the poll loop.
     */
    private static function defaultPipeReader(): \Closure
    {
        return static fn (mixed $stream, int $max): string|false
            => \SugarCraft\Core\Util\Proc\WindowsPipes::readAvailable($stream, $max);
    }

    /** The real platform gate the two legs sit behind. */
    private static function defaultWindowsProbe(): \Closure
    {
        return static fn (): bool => \PHP_OS_FAMILY === 'Windows';
    }
}
