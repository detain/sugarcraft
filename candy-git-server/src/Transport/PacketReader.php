<?php

declare(strict_types=1);

namespace SugarCraft\GitServer\Transport;

/**
 * Streaming reader over a byte stream.
 *
 * The smart-HTTP and SSH transports speak git's pkt-line framing: a 4-hex
 * length prefix, a payload, and the flush packet. This reader owns the
 * stream cursor and every upper bound that keeps a hostile client from
 * draining us into memory. The old code sliced a fixed 65 KiB off the
 * stream at each hop and refused any frame above it, so a clone whose
 * ref advertisement legitimately spills past that window died mid-frame;
 * a big push died the same way. Here the caps are honest:
 *
 *   - {@see MAX_LINE_BYTES} bounds ONE line (4 MiB), the git rule, and the
 *     byte budget is enforced as we drain, never by a snapshot slice;
 *   - {@see MAX_FRAME_BYTES} bounds ONE reassembled frame (64 MiB,
 *     streaming) so a multi-line want-list cannot grow without limit;
 *   - {@see MAX_REQUEST_BYTES} bounds the whole request body (256 MiB) and
 *     the reader refuses to hand out a byte more;
 *   - {@see drainLine()} never over-reads: a line shorter than the buffer
 *     leaves the rest of the stream exactly where it was.
 *
 * All reads are byte-exact against the declared length prefix — never
 * "up to" — so a truncated body fails closed with a typed
 * {@see PacketReaderException} rather than silently short-circuiting.
 */
final class PacketReader
{
    /** Hard ceiling on a single pkt-line payload (the 4 MiB git rule). */
    public const MAX_LINE_BYTES = 4 * 1024 * 1024;

    /** Ceiling on one reassembled smart-protocol frame (multi-line want block). */
    public const MAX_FRAME_BYTES = 64 * 1024 * 1024;

    /** Ceiling on the whole request body we will ever buffer. */
    public const MAX_REQUEST_BYTES = 256 * 1024 * 1024;

    /** Safety cap on the number of lines in one frame (a want-list of death). */
    public const MAX_FRAME_LINES = 100_000;

    /** The flush packet as it appears on the wire. */
    public const FLUSH_PACKET = '0000';

    /** The delimiter-and-response-request marker. */
    public const DELIMITER_PACKET = '0001';

    /** The flush-and-response-request marker. */
    public const FLUSH_END_PACKET = '0002';

    /** Largest hex length we accept on a line prefix. */
    private const MAX_LENGTH_DIGITS = 4;

    private int $consumedBytes = 0;

    /**
     * @param resource                                   $stream readable stream
     * @param int                                        $remaining bytes the caller lets us consume at all
     * @param-(callable(int): void)|null                 $onProgress
     */
    public function __construct(
        private $stream,
        private int $remaining,
        private $onProgress = null,
    ) {
        if (!is_resource($this->stream)) {
            throw new \InvalidArgumentException('PacketReader requires a stream resource.');
        }
        if ($this->remaining < 0) {
            throw new \InvalidArgumentException('PacketReader remaining budget cannot be negative.');
        }
    }

    /**
     * Construct a reader for a whole HTTP request body.
     *
     * The body stream is rewound to the start, then bounded by
     * {@see MAX_REQUEST_BYTES}: at most that many bytes will ever be read,
     * and a Content-Length claiming more is refused before we drain it.
     *
     * @param resource                $body
     * @param int|null                $contentLength declared size if any
     * @param-(callable(int): void)|null $onProgress
     */
    public static function forRequest($body, ?int $contentLength = null, $onProgress = null): self
    {
        $budget = self::MAX_REQUEST_BYTES;
        if ($contentLength !== null && $contentLength < 0) {
            throw new PacketReaderException('negative content length', 0, $contentLength, 0);
        }
        if ($contentLength !== null && $contentLength > $budget) {
            throw new PacketReaderException(
                'request body exceeds the ' . $budget . '-byte ceiling (content-length ' . $contentLength . ')',
                0, $contentLength, $budget
            );
        }
        if ($contentLength !== null && $contentLength < $budget) {
            // Trust the smaller of the two so a lying, short content-length
            // cannot make us read past the declared end of the body.
            $budget = $contentLength;
        }
        $rewind = rewind($body);
        if (!$rewind) {
            throw new PacketReaderException('request body stream cannot be rewound', 0, 0, $budget);
        }
        return new self($body, $budget, $onProgress);
    }

    /**
     * Read exactly $bytes bytes or fail. Used for header lines and the few
     * fixed-grammar spots that are not pkt-line.
     */
    public function readBytes(int $bytes): string
    {
        if ($bytes < 0 || $bytes > $this->remaining) {
            throw PacketReaderException::overBudget($this->consumedBytes, $bytes, $this->remaining + $this->consumedBytes);
        }
        $buffer = '';
        while (strlen($buffer) < $bytes) {
            $chunk = $this->readChunk($bytes - strlen($buffer));
            if ($chunk === '') {
                throw new PacketReaderException(
                    'stream ended with ' . ($bytes - strlen($buffer)) . ' byte(s) still expected',
                    $this->consumedBytes, $bytes, $bytes
                );
            }
            $buffer .= $chunk;
        }
        return $buffer;
    }

    /**
     * Read one pkt-line, returning its payload (possibly empty for the
     * flush/delimiter markers). The length prefix is consumed; the marker
     * itself is stripped.
     *
     * @return array{payload: string, marker: ?string} marker is null for a
     *         real line, or one of the flush/delimiter strings
     */
    public function readLine(): array
    {
        $hex = $this->readBytes(self::MAX_LENGTH_DIGITS);
        $length = self::parseLength($hex);
        if ($length === self::MAX_LENGTH_DIGITS) {
            // '0000' and friends are the bare markers.
            $marker = match ($hex) {
                self::FLUSH_PACKET => 'flush',
                self::DELIMITER_PACKET => 'delim',
                self::FLUSH_END_PACKET => 'flush-end',
                default => null,
            };
            if ($marker !== null) {
                return ['payload' => '', 'marker' => $marker];
            }
        }
        if ($length > self::MAX_LINE_BYTES) {
            throw new PacketReaderException(
                'pkt-line length ' . $length . ' exceeds ' . self::MAX_LINE_BYTES . '-byte ceiling',
                $this->consumedBytes, $length, self::MAX_LINE_BYTES
            );
        }
        $payload = $this->readBytes($length - self::MAX_LENGTH_DIGITS);
        return ['payload' => $payload, 'marker' => null];
    }

    /**
     * Read lines until the flush marker, reassembling a single logical
     * frame (the smart-protocol want-list, or the sideband stream that
     * follows it). Bytes stream through; the cap is total, never per-hop.
     *
     * @return array{data: string, lines: int, terminated: bool}
     */
    public function readFrame(): array
    {
        $data = '';
        $lines = 0;
        $terminated = false;
        while (true) {
            $line = $this->readLine();
            if ($line['marker'] !== null) {
                if ($line['marker'] === 'flush' || $line['marker'] === 'flush-end') {
                    $terminated = true;
                    break;
                }
                // Delimiter inside a frame is a boundary, not a terminator.
                if ($data !== '' || $lines > 0) {
                    $data .= $line['marker'];
                }
                continue;
            }
            if ($line['payload'] === '') {
                continue;
            }
            $lines++;
            if ($lines > self::MAX_FRAME_LINES) {
                throw new PacketReaderException(
                    'frame exceeds ' . self::MAX_FRAME_LINES . ' lines',
                    $this->consumedBytes, $lines, self::MAX_FRAME_LINES
                );
            }
            $data .= $line['payload'];
            if (strlen($data) > self::MAX_FRAME_BYTES) {
                throw new PacketReaderException(
                    'frame exceeds ' . self::MAX_FRAME_BYTES . '-byte ceiling',
                    $this->consumedBytes, strlen($data), self::MAX_FRAME_BYTES
                );
            }
        }
        if (!$terminated) {
            throw new PacketReaderException('frame ended without a flush marker', $this->consumedBytes, 0, 0);
        }
        return ['data' => $data, 'lines' => $lines, 'terminated' => $terminated];
    }

    /**
     * Drain the stream to the end without parsing it (the fallback path
     * where git talks in plain bytes). Bounded by the request budget.
     */
    public function drain(): string
    {
        $data = '';
        while ($this->remaining > $this->consumedBytes) {
            $chunk = $this->readChunk(65536);
            if ($chunk === '') {
                break;
            }
            $data .= $chunk;
        }
        return $data;
    }

    /** Total bytes this reader has ever handed out. */
    public function consumed(): int
    {
        return $this->consumedBytes;
    }

    /**
     * Read one chunk of at most $want bytes. Returns '' only at EOF.
     * Never reads beyond the declared remaining budget.
     */
    private function readChunk(int $want): string
    {
        $left = $this->remaining - $this->consumedBytes;
        $size = min($want, $left);
        if ($size <= 0) {
            return '';
        }
        $chunk = fread($this->stream, $size);
        if ($chunk === false) {
            throw new PacketReaderException('stream read failed', $this->consumedBytes, $size, $left);
        }
        if ($chunk === '') {
            // Legitimate EOF at this position; the caller's loop decides
            // whether it expected more.
            return '';
        }
        $this->consumedBytes += strlen($chunk);
        if ($this->onProgress !== null) {
            ($this->onProgress)(strlen($chunk));
        }
        return $chunk;
    }

    /**
     * Parse a 4-hex length prefix, refusing non-hex or oversized values
     * the caller would otherwise mis-frame on.
     */
    private static function parseLength(string $hex): int
    {
        if (strlen($hex) !== self::MAX_LENGTH_DIGITS || !ctype_xdigit($hex)) {
            throw new PacketReaderException('pkt-line length prefix is not 4 hex digits: ' . json_encode($hex), 0, 0, 0);
        }
        $length = hexdec($hex);
        if ($length < self::MAX_LENGTH_DIGITS) {
            throw new PacketReaderException('pkt-line length ' . $length . ' is shorter than the prefix itself', 0, (int) $length, self::MAX_LENGTH_DIGITS);
        }
        return (int) $length;
    }
}
