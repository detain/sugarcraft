<?php

declare(strict_types=1);

namespace SugarCraft\Async;

/**
 * Incremental Server-Sent Events (SSE) framing reader.
 *
 * Feed it whatever a non-blocking read returned; it hands back every event
 * whose dispatch blank line has arrived and retains the unterminated tail
 * for the next chunk. It frames and nothing else — connecting, deadlines,
 * chunked-transfer decoding and reply matching stay with the transport,
 * because those are per-socket policy (sugar-mcp-client's P3-7 HTTP/SSE
 * transport is this reader's intended consumer; candy-code's hand-rolled
 * {@see \SugarCraft\Code\MCP\SseLineParser} framing core is the shape it
 * mirrors — moved-shoe, not moved-code: this port accepts exactly what
 * that parser accepted).
 *
 * The framing rules: ":" lines are comments/keep-alives and ignored;
 * "data:" accumulates and joins with "\n"; "event:" sets the type (default
 * '' — this family of parsers never invented a "message" default); "id:"
 * and every other field are ignored; a field with no colon has the empty
 * value; ONE leading space is stripped from a value. A blank line
 * dispatches only if at least one "data:" arrived — a pending event with no
 * data is discarded. {@see end()} consumes the unterminated tail as a final
 * line and dispatches once more, stickily, for streams that end without
 * their blank line.
 *
 * WHY THE SEARCH NEVER RE-READS THE TAIL. Only the incoming chunk is
 * searched for a terminator (the retained partial is known terminator-free
 * apart from the one held-CR byte below), so a 64 MiB event arriving in
 * 4 KiB reads costs O(n), not the O(n^2) of re-scanning the buffer per
 * chunk — the same law as the sibling {@see JsonLines\Reader}.
 *
 * WHY A LONE TRAILING CR IS HELD. "\r\n", "\n" and "\r" all terminate a
 * line; a chunk ending mid-CRLF must not mistake its CR for a lone
 * terminator and then eat the following LF as a phantom blank line (which
 * would dispatch an event one line too early). The next chunk's first byte
 * resolves it, and once the stream has ended there IS no next chunk, so the
 * CR is a terminator on its own.
 *
 * WHY THE CAP DROPS INSTEAD OF THROWING. `feed()` returns the events it
 * completed; throwing would lose the ones dispatched in the same chunk
 * before the oversized line. An over-cap framing line is discarded whole
 * (through its terminating line break, even across later chunks — half a
 * line never parses) and counted via {@see takeOversized()}; the event it
 * belonged to then either completes on the surviving lines or not at all.
 *
 * WHY THE CAP DEFAULTS ON. These readers sit on network-fed streams, and an
 * uncapped retained tail grows with a chatty or hostile upstream's uptime —
 * the fail-safe posture of an unbounded default is inverted. No-arg
 * construction therefore caps at {@see DEFAULT_MAX_LINE_BYTES}; unbounded
 * retention is the explicit opt-in (pass null) for a caller that bounds the
 * stream its own way. BEHAVIOR CHANGE (2026-12-20, sa-S05): no-arg
 * construction used to be unbounded; over-cap framing lines now drop and
 * count in takeOversized() unless the caller opts into null.
 */
final class SseReader
{
    private const TERMINATOR = '/\r\n|\n|\r/';

    /** Generous per-line ceiling for no-arg construction (finding sugar-async-007). */
    public const DEFAULT_MAX_LINE_BYTES = 4 * 1024 * 1024;

    /** Content of the line currently accumulating (never re-searched). */
    private string $buffer = '';

    /** True when a "\r" ended the last chunk: terminator, or half of a CRLF? */
    private bool $carryCr = false;

    /** True while discarding the rest of an over-cap line. */
    private bool $skipping = false;

    private int $oversized = 0;

    private bool $ended = false;

    private string $eventType = '';

    /** @var list<string> */
    private array $dataLines = [];

    /** @param int|null $maxLineBytes longest framing line (without its terminator) kept; null = unbounded, an explicit opt-in */
    public function __construct(private readonly ?int $maxLineBytes = self::DEFAULT_MAX_LINE_BYTES)
    {
        if ($maxLineBytes !== null && $maxLineBytes < 1) {
            throw new \InvalidArgumentException('maxLineBytes must be at least 1 or null');
        }
    }

    /**
     * Append a chunk; return the events its blank lines dispatched, in
     * order. Each event is ['event' => type, 'data' => data lines joined
     * with "\n"].
     *
     * @return list<array{event:string,data:string}>
     */
    public function feed(string $chunk): array
    {
        if ($this->ended) {
            throw new \LogicException('SseReader::feed() after end(): the stream already finished');
        }

        $events = [];
        $offset = 0;
        $length = strlen($chunk);

        if ($this->carryCr) {
            $this->carryCr = false;
            if ($offset < $length && $chunk[$offset] === "\n") {
                ++$offset; // the held CR and this LF are ONE CRLF terminator
            }
            $this->finishHeldLine($events);
        }

        while ($offset < $length) {
            if (preg_match(self::TERMINATOR, $chunk, $m, PREG_OFFSET_CAPTURE, $offset) !== 1) {
                $tail = (string) substr($chunk, $offset);
                if (str_ends_with($tail, "\r")) {
                    $tail = substr($tail, 0, -1);
                    $this->carryCr = true;
                }
                if (!$this->skipping) {
                    $this->buffer .= $tail;
                    $this->enforceCap();
                }

                return $events;
            }

            [$terminator, $terminatorAt] = $m[0];
            $end = $terminatorAt + strlen($terminator);

            if ($this->skipping) {
                $this->skipping = false;
                $offset = $end;
                continue;
            }

            if ($terminator === "\r" && $end === $length) {
                // Trailing CR: the line content is complete, its terminator
                // is not — hold until the next chunk (or end()) decides.
                $this->buffer .= substr($chunk, $offset, $terminatorAt - $offset);
                $this->carryCr = true;
                $this->enforceCap();

                return $events;
            }

            $line = $this->buffer . substr($chunk, $offset, $terminatorAt - $offset);
            $this->buffer = '';
            $offset = $end;
            $this->consumeLine($line, $events);
        }

        return $events;
    }

    /**
     * Signal EOF: consume the unterminated tail as a final line, dispatch
     * any pending event, and stick. Returns the events the closing flush
     * yields; later calls return [].
     *
     * @return list<array{event:string,data:string}>
     */
    public function end(): array
    {
        if ($this->ended) {
            return [];
        }
        $this->ended = true;

        $events = [];

        if ($this->carryCr) {
            // With no next chunk to pair with, the held CR terminated the line.
            $this->carryCr = false;
            $this->finishHeldLine($events);
        }

        if ($this->buffer !== '') {
            $line = $this->buffer;
            $this->buffer = '';
            if ($this->skipping) {
                $this->skipping = false;
            } else {
                $this->consumeLine($line, $events);
            }
        }

        $this->dispatchPending($events);

        return $events;
    }

    /** The raw bytes retained for the next chunk, held trailing CR included. */
    public function partial(): string
    {
        return $this->buffer . ($this->carryCr ? "\r" : '');
    }

    /** Bytes currently retained. */
    public function pendingBytes(): int
    {
        return strlen($this->partial());
    }

    /** Whether {@see end()} has been called. */
    public function atEnd(): bool
    {
        return $this->ended;
    }

    /**
     * Over-cap lines discarded since the last call, then reset to zero.
     */
    public function takeOversized(): int
    {
        $count = $this->oversized;
        $this->oversized = 0;

        return $count;
    }

    /** Forget the retained tail, the skip and hold in progress, the pending
     *  event, the oversized count, and the end flag. */
    public function reset(): void
    {
        $this->buffer = '';
        $this->carryCr = false;
        $this->skipping = false;
        $this->oversized = 0;
        $this->ended = false;
        $this->eventType = '';
        $this->dataLines = [];
    }

    private function finishHeldLine(array &$events): void
    {
        $line = $this->buffer;
        $this->buffer = '';

        if ($this->skipping) {
            // The over-cap line's terminator was the held CR all along.
            $this->skipping = false;

            return;
        }

        $this->consumeLine($line, $events);
    }

    private function consumeLine(string $line, array &$events): void
    {
        if ($this->maxLineBytes !== null && strlen($line) > $this->maxLineBytes) {
            $this->oversized++;

            return; // over-cap lines are dropped, exactly like the JSON-lines sibling
        }

        if ($line === '') {
            $this->dispatchPending($events);

            return;
        }

        if ($line[0] === ':') {
            return; // comment / keep-alive
        }

        $colon = strpos($line, ':');
        $field = $colon === false ? $line : substr($line, 0, $colon);
        $value = $colon === false ? '' : substr($line, $colon + 1);
        if (str_starts_with($value, ' ')) {
            $value = substr($value, 1);
        }

        if ($field === 'data') {
            $this->dataLines[] = $value;
        } elseif ($field === 'event') {
            $this->eventType = $value;
        }
        // "id:" and every other field: ignored, exactly as the mirrored port.
    }

    private function dispatchPending(array &$events): void
    {
        $event = $this->eventType;
        $data = $this->dataLines;
        $this->eventType = '';
        $this->dataLines = [];

        if ($data === []) {
            return; // an event with no data is discarded, never dispatched
        }

        $events[] = ['event' => $event, 'data' => implode("\n", $data)];
    }

    private function enforceCap(): void
    {
        if ($this->maxLineBytes !== null && strlen($this->buffer) > $this->maxLineBytes) {
            $this->buffer = '';
            $this->skipping = true;
            $this->oversized++;
        }
    }
}
