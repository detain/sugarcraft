<?php

declare(strict_types=1);

namespace SugarCraft\Input\Driver;

use Evenement\EventEmitterTrait;
use React\Stream\ReadableStreamInterface;
use SugarCraft\Input\EscapeDecoder;
use SugarCraft\Input\EscapeDecoderOptions;
use SugarCraft\Input\Event;

/**
 * ReactPHP-compatible input driver that wraps a ReadableStreamInterface.
 *
 * Feeds raw bytes from a ReactPHP stream through EscapeDecoder and emits
 * decoded Events as 'data' events. This driver is suitable for use in
 * async ReactPHP event loops where blocking stream_select() is not appropriate.
 *
 * @example
 *   $loop = React\EventLoop\Loop::get();
 *   $stdin = new React\Stream\ReadableResourceStream(STDIN, $loop);
 *   $driver = new ReactInputDriver($stdin);
 *
 *   $driver->on('data', function (Event $event) {
 *       // handle key, mouse, focus, or paste event
 *   });
 *
 * @see ReadableStreamInterface
 * @see EscapeDecoder
 */
final class ReactInputDriver implements ReadableStreamInterface
{
    use EventEmitterTrait;

    /**
     * Upper bound on the number of bytes handed to a single decode() call.
     *
     * The synchronous StreamInputDriver caps every read at 8192 bytes
     * (fread($stream, 8192)), so its decoder never sees more than 8192 bytes
     * at once. This driver, by contrast, is handed the **entire** received chunk
     * in one ReactPHP 'data' event, so an unbounded paste bomb or a stuck
     * terminal could force one giant decode() that materialises an event list
     * as large as the input before any of it is emitted — a CPU/memory-DoS
     * vector. Slicing incoming chunks restores the same 8192-byte bound.
     */
    private const MAX_CHUNK_SIZE = 8192;

    private EscapeDecoder $decoder;

    private bool $closed = false;

    /** Buffered events pending emission. */
    private array $eventBuffer = [];

    /** Cursor into {@see $eventBuffer} — see flushBuffer() for why not array_shift. */
    private int $bufferOffset = 0;

    /** Whether the stream is paused. */
    private bool $paused = false;

    public function __construct(
        private readonly ReadableStreamInterface $stream,
        ?EscapeDecoderOptions $options = null,
    ) {
        $this->decoder = new EscapeDecoder($options);
        $stream->on('data', fn(string $chunk) => $this->handleChunk($chunk));
        $stream->on('end', fn() => $this->handleEnd());
        $stream->on('error', fn(\Throwable $e) => $this->handleError($e));
        $stream->on('close', fn() => $this->close());
    }

    /**
     * The decoder instance behind this driver — the seam for reset() after a
     * forged unterminated paste and for the drop/drain counters.
     */
    public function escapeDecoder(): EscapeDecoder
    {
        return $this->decoder;
    }

    /**
     * Checks whether this stream is in a readable state.
     *
     * Per the React ReadableStreamInterface contract, readability means "not
     * closed already" — pause() only defers event emission (the buffer flushes
     * on resume), it does not make the stream unreadable. Including $paused
     * here would have been a contract deviation.
     */
    public function isReadable(): bool
    {
        return !$this->closed;
    }

    /**
     * Pauses receiving data events.
     *
     * The call forwards to the underlying stream, but it defers **emission**, not
     * decoding: events already decoded from an in-flight chunk are retained
     * in the internal event buffer (see `emitEvent()`) and flush on resume() — a listener
     * that pauses mid-chunk holds those events over to the resume flush
     * instead of stranding them at stream end.
     */
    public function pause(): void
    {
        $this->paused = true;
        $this->stream->pause();
    }

    /**
     * Resumes receiving data events.
     *
     * A listener that paused mid-chunk left already-decoded events retained in
     * the event buffer (see `emitEvent()`); resume flushes them before new input
     * is consumed, so a mid-chunk pause holds its events over to this flush
     * instead of stranding them at stream end.
     */
    public function resume(): void
    {
        $this->paused = false;
        $this->stream->resume();
        $this->flushBuffer();
    }

    /**
     * Pipes the underlying byte stream into the given writable destination.
     *
     * This driver decodes terminal bytes into Event objects, which no React
     * writable destination can accept (write() takes strings) — so piping the
     * driver itself would be a type hazard. The destination instead receives
     * the **raw** bytes from the wrapped stream (log/echo use-cases); consumers
     * who want decoded events subscribe via on('data').
     */
    public function pipe(\React\Stream\WritableStreamInterface $dest, array $options = []): \React\Stream\WritableStreamInterface
    {
        return $this->stream->pipe($dest, $options);
    }

    /**
     * Closes the stream and emits a 'close' event.
     */
    public function close(): void
    {
        if ($this->closed) {
            return;
        }
        $this->closed = true;
        $this->paused = false;
        $this->stream->close();
        $this->emit('close');
        $this->removeAllListeners();
    }

    /**
     * Handle an incoming data chunk from the underlying stream.
     *
     * The chunk is sliced into pieces of at most MAX_CHUNK_SIZE bytes before
     * decoding so a single hostile 'data' event can never force one unbounded
     * decode() (see {@see self::sliceChunk()} /
     * {@see self::MAX_CHUNK_SIZE}). Feeding the pieces to the
     * **same** decoder instance in order yields exactly the same events as one
     * whole-chunk decode, because EscapeDecoder stitches an incomplete trailing
     * sequence across decode() calls via its internal $remainder.
     */
    private function handleChunk(string $chunk): void
    {
        if ($this->closed) {
            return;
        }

        try {
            foreach (self::sliceChunk($chunk) as $piece) {
                foreach ($this->decoder->decode($piece) as $event) {
                    $this->emitEvent($event);
                }
            }
        } catch (\Throwable $e) {
            $this->emit('error', [$e]);
            $this->close();
        }
    }

    /**
     * Split a raw input chunk into pieces of at most MAX_CHUNK_SIZE bytes.
     *
     * EscapeDecoder buffers an incomplete trailing sequence — a CSI, SS3, Kitty
     * or bracketed-paste sequence, or a partial UTF-8 codepoint — in its
     * internal $remainder and completes it on the next decode() call, so
     * feeding these pieces to one decoder instance in order reproduces a
     * whole-chunk decode byte-for-byte, with a single exception: a lone
     * trailing ESC is emitted eagerly as an Escape key rather than buffered.
     * The carry law protects the straddling case: a chunk boundary may never
     * fall right after a lone ESC that begins (rather than ends) the buffer —
     * such an ESC is carried into the next piece, keeping the escape sequence
     * that straddles a MAX_CHUNK_SIZE boundary intact for the decoder.
     *
     * @return list<string> Non-empty pieces whose concatenation equals $chunk.
     * @internal Public only so the DoS chunk bound is directly testable.
     */
    public static function sliceChunk(string $chunk): array
    {
        $len = strlen($chunk);
        if ($len <= self::MAX_CHUNK_SIZE) {
            return $len === 0 ? [] : [$chunk];
        }

        $pieces = [];
        $offset = 0;
        while ($offset < $len) {
            $take = min(self::MAX_CHUNK_SIZE, $len - $offset);
            // A full-size piece whose last byte is a lone ESC (its predecessor
            // is not itself an ESC) and that has bytes following it would split
            // an escape sequence right after its introducer. Carry the ESC into
            // the next piece so the decoder can pair it with its final bytes.
            if (
                $take === self::MAX_CHUNK_SIZE
                && $offset + $take < $len
                && $chunk[$offset + $take - 1] === "\x1b"
                && $chunk[$offset + $take - 2] !== "\x1b"
            ) {
                $take--;
            }
            $pieces[] = substr($chunk, $offset, $take);
            $offset += $take;
        }

        return $pieces;
    }

    /**
     * Emit a single event, buffering if paused.
     */
    private function emitEvent(Event $event): void
    {
        if ($this->closed) {
            return;
        }

        if ($this->paused) {
            $this->eventBuffer[] = $event;
            return;
        }

        $this->emit('data', [$event]);
    }

    /**
     * Emit buffered events in arrival order, stopping the moment the stream
     * is closed or a listener re-pauses mid-flush (the rest stays buffered
     * for the next resume(); a stream that ends drains them regardless of
     * pause state — see `handleEnd()`).
     *
     * Consumption advances a cursor instead of shifting one event off the
     * front (`array_shift`), so a listener
     * that re-pauses mid-drain can never have already-delivered events
     * reindexed and re-emitted.
     */
    private function flushBuffer(): void
    {
        while (!$this->closed && !$this->paused && $this->bufferOffset < count($this->eventBuffer)) {
            $event = $this->eventBuffer[$this->bufferOffset++];
            $this->emit('data', [$event]);
        }

        if ($this->bufferOffset >= count($this->eventBuffer)) {
            $this->eventBuffer = [];
            $this->bufferOffset = 0;
        }
    }

    /**
     * Handle the 'end' event from the underlying stream.
     *
     * pause() defers **emission**, not existence: events already decoded from an
     * in-flight chunk are retained in the buffer, and a stream that has ended can
     * never be resumed — so the retained events drain here **regardless** of
     * $paused, before 'end'. (They used to strand: this leg called
     * flushBuffer(), whose pause gate silently held them back.)
     *
     * The decoder's held remainder is flushed on the same law: after 'end' no
     * byte will ever arrive, so the application's input-idle timer can no
     * longer call flushDeferredEscape() — stream end is that deferred
     * keystroke's only remaining chance to resolve (a lone ESC becomes
     * Escape, a held `ESC P` becomes Alt+P). A genuinely unterminated tail
     * (e.g. `ESC [ 3 1` with no final byte) is **discarded, never invented
     * into literal keys**: the decoder's own cap law (bufferRemainder /
     * discardUntilSequenceEnd) established that escape-tail bytes are
     * parameter traffic, not keystrokes, and surfacing leftovers as synthetic
     * keys was the bug class that law closed. The discard is COUNTED, not
     * silent: discardStrandedTail() records it in the session-stable counter
     * before reset() runs, because droppedStrandedTailCount() survives the
     * reset that ends every other counter's epoch. reset() after the flush
     * ends
     * the decoder epoch (it also clears a paste left open by a missing 201~,
     * whose body must never become keys either); the counters it zeroes are
     * documented as since-last-reset, so the stream-end epoch boundary is
     * their defined meaning. Both legs run exactly once: the closed guard at
     * the top swallows a second 'end', and flushDeferredEscape()/reset() are
     * no-ops on an already-drained decoder, so a clean stream emits nothing
     * extra.
     */
    private function handleEnd(): void
    {
        if ($this->closed) {
            return;
        }

        // Drain the retained events first, in arrival order, bypassing the
        // pause gate (the docblock on `flushBuffer()` documents that difference).
        while ($this->bufferOffset < count($this->eventBuffer)) {
            $event = $this->eventBuffer[$this->bufferOffset++];
            $this->emit('data', [$event]);
        }
        $this->eventBuffer = [];
        $this->bufferOffset = 0;

        // Then the decoder remainder, in byte order after everything above,
        // bypassing the pause gate for the same reason (no resume can follow
        // an ended stream). A listener that closes mid-flush stops the rest.
        foreach ($this->decoder->flushDeferredEscape() as $event) {
            if ($this->closed) {
                break;
            }
            $this->emit('data', [$event]);
        }
        $this->decoder->discardStrandedTail();
        $this->decoder->reset();

        $this->emit('end');
        $this->close();
    }

    /**
     * Handle an error from the underlying stream.
     */
    private function handleError(\Throwable $e): void
    {
        if ($this->closed) {
            return;
        }
        $this->emit('error', [$e]);
        $this->close();
    }
}
