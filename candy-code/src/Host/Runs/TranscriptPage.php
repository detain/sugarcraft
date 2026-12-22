<?php

declare(strict_types=1);

namespace SugarCraft\Code\Host\Runs;

use SugarCraft\Code\Agents\Live\SubAgentTranscriptLog;
use SugarCraft\Core\Util\Ansi;

/**
 * One page of a run's transcript as a client gets it: whole lines from a byte
 * offset, each item with the fields a client knows and nothing a terminal or a
 * browser would act on. The same for a delegated agent, a background session
 * and a workflow's step. Whose log $path is, and that it is one
 * ({@see SubAgentTranscriptLog::isLogPath()}), is the caller's to check.
 */
final class TranscriptPage
{
    /** The fields a transcript item may carry over the wire, by type. */
    private const ITEM_FIELDS = ['text', 'callId', 'tool', 'args', 'ok', 'content', 'truncated', 'status', 'outcome', 'error', 'from', 'mode', 'msgId', 'step'];

    private function __construct()
    {
    }

    /**
     * The items of the complete lines of the log at $path from byte $offset,
     * at most $limit bytes of it, and the offset just past the last whole
     * line read — where the next page starts. A line the writer has not
     * finished is read again next time, never parsed half-written; an offset
     * that is not a line start (a client's guess) costs only the partial line,
     * which does not decode. A window holding no newline at all is skipped
     * once it is wider than any line the writer produces.
     *
     * @return array{0: list<array<string, mixed>>, 1: int, 2: int} items, next offset, file size
     */
    public static function read(string $path, int $offset, int $limit): array
    {
        // The run may still be appending: never a size PHP's stat cache kept.
        \clearstatcache(true, $path);
        $size = @\filesize($path);
        $size = \is_int($size) ? $size : 0;
        $offset = \min($offset, $size);
        $handle = @\fopen($path, 'rb');
        if ($handle === false) {
            return [[], $offset, $size];
        }
        try {
            $chunk = \fseek($handle, $offset) === 0 ? \fread($handle, $limit) : false;
        } finally {
            \fclose($handle);
        }
        if (!\is_string($chunk) || $chunk === '') {
            return [[], $offset, $size];
        }
        $end = \strrpos($chunk, "\n");
        if ($end === false) {
            $skip = \strlen($chunk) >= $limit && $limit > SubAgentTranscriptLog::MAX_LINE_BYTES;

            return [[], $skip ? $offset + \strlen($chunk) : $offset, $size];
        }

        $items = [];
        foreach (\explode("\n", \substr($chunk, 0, $end)) as $line) {
            try {
                $item = \json_decode($line, true, 64, \JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                continue;
            }
            if (\is_array($item) && \in_array($item['t'] ?? null, SubAgentTranscriptLog::TYPES, true)) {
                $items[] = self::wireItem($item);
            }
        }

        return [$items, $offset + $end + 1, $size];
    }

    /**
     * One log item as the wire carries it: its type, time and known fields,
     * every string scrubbed of terminal escapes ({@see Ansi::strip()} — the
     * full ECMA-48 sweep, DCS/SOS/PM/APC included), control bytes and
     * Private-Use codepoints — a model and its tools wrote all of it.
     *
     * @param array<string, mixed> $item
     * @return array<string, mixed>
     */
    private static function wireItem(array $item): array
    {
        $wire = ['t' => (string) $item['t']];
        if (\is_int($item['ts'] ?? null) || \is_float($item['ts'] ?? null)) {
            $wire['ts'] = (int) $item['ts'];
        }
        foreach (self::ITEM_FIELDS as $field) {
            if (\array_key_exists($field, $item) && $item[$field] !== null) {
                $wire[$field] = self::scrub($item[$field]);
            }
        }

        return $wire;
    }

    public static function scrub(mixed $value): mixed
    {
        if (\is_string($value)) {
            $value = \mb_scrub($value, 'UTF-8');
            // The canonical ECMA-48 sweep: CSI and OSC in both the 7-bit and
            // the 8-bit form, plus DCS/SOS/PM/APC — the hand-rolled CSI+OSC
            // regex this replaces left the payload body of a String-Terminated
            // sequence behind as junk on the wire. {@see Ansi::strip()}
            $value = Ansi::strip($value);

            return \preg_replace('/[\x00-\x08\x0b-\x1f\x7f]|[\x{80}-\x{9f}]|[\x{E000}-\x{F8FF}]/u', '', $value) ?? '';
        }
        if (\is_array($value)) {
            $clean = [];
            foreach ($value as $key => $inner) {
                $clean[\is_string($key) ? (string) self::scrub($key) : $key] = self::scrub($inner);
            }

            return $clean;
        }

        return \is_scalar($value) ? $value : null;
    }
}
