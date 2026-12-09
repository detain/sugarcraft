<?php

declare(strict_types=1);

namespace SugarCraft\Clipboard;

use InvalidArgumentException;

/**
 * OSC 52 sequence construction and parsing — the wire law of this library.
 *
 * The emitted bytes are byte-identical to sugar-core's Ansi::setClipboard
 * and Ansi::readClipboard ('OSC' '52;' selection ';' base64-or-'?' BEL),
 * which is the migration contract: rewiring a consumer onto this class must
 * move zero observed bytes. The parse side absorbs candy-git-server's
 * Osc52::parse rules (selection validation, '?' read marker, first-semicolon
 * split) and its buildReadResponse shape (unframed '52;sel;base64' payload
 * the caller frames itself).
 *
 * Two independent ceilings, because they guard different resources:
 *  - MAX_CHARS counts decoded text characters — the candy-code Chat
 *    OSC52_MAX_CHARS law (65,536), guarding the synchronous escape stream
 *    and the terminal's own paste-handling limits;
 *  - MAX_BYTES bounds the payload itself — the sugar-core Ansi
 *    MAX_CLIPBOARD_BYTES law (1 MiB), so a huge write can never balloon the
 *    base64 into the hundreds of megabytes the escape channel would buffer.
 * A ceiling is a POLICY, not an error: clip() reports the fact with the
 * clipped flag and the caller (Clipboard::write's Outcome) announces it.
 */
final class Osc52
{
    /** The OSC introducer: ESC ] . */
    public const OSC = "\x1b]";

    /** Character ceiling for the clipboard payload (candy-code Chat law). */
    public const MAX_CHARS = 65_536;

    /** Byte ceiling for the clipboard payload (sugar-core Ansi law). */
    public const MAX_BYTES = 1_048_576;

    /** The family number every clipboard sequence carries. */
    private const FAMILY = '52';

    /** Read requests ask for the buffer by putting '?' where the payload goes (xterm grammar). */
    private const READ_MARKER = '?';

    private function __construct()
    {
    }

    /**
     * Bytes that set $text onto $selection.
     *
     * Selection validation comes FIRST (a forged selection must never reach
     * the framing), then the ceilings via clip(), then framing. The payload
     * is base64, so the text bytes themselves never appear raw and cannot
     * smuggle control characters — that is why no OSC-payload scrubbing
     * (Ansi::stripOscControlBytes) is applied here.
     */
    public static function set(
        string $text,
        string $selection = Selection::CLIPBOARD,
        Terminator $terminator = Terminator::Bel,
        int $maxChars = self::MAX_CHARS,
        int $maxBytes = self::MAX_BYTES
    ): string {
        $selection = Selection::normalize($selection);
        [$clipped] = self::clip($text, $maxChars, $maxBytes);

        return self::OSC . self::FAMILY . ';' . $selection . ';' . base64_encode($clipped) . $terminator->bytes();
    }

    /**
     * Bytes that ask the terminal to report $selection back (an OSC 52 query).
     */
    public static function query(string $selection = Selection::CLIPBOARD, Terminator $terminator = Terminator::Bel): string
    {
        return self::OSC . self::FAMILY . ';' . Selection::normalize($selection) . ';' . self::READ_MARKER . $terminator->bytes();
    }

    /**
     * Apply the character ceiling, then the byte ceiling, keeping valid UTF-8.
     *
     * Character clipping is UTF-8 aware (mb_*); byte clipping cuts raw bytes
     * and then walks back over any truncated multi-byte tail (a UTF-8
     * sequence is at most 4 bytes, so at most 3 trailing bytes can dangle).
     * Text that was already over either ceiling comes back flagged; the
     * original is never mutated in place.
     *
     * @return array{0: string, 1: bool} the clipped text and whether anything was removed
     *
     * @throws InvalidArgumentException on negative ceilings
     */
    public static function clip(string $text, int $maxChars = self::MAX_CHARS, int $maxBytes = self::MAX_BYTES): array
    {
        if ($maxChars < 0 || $maxBytes < 0) {
            throw new InvalidArgumentException('clipboard ceilings must not be negative');
        }

        $clipped = false;

        if (mb_strlen($text, 'UTF-8') > $maxChars) {
            $text = mb_substr($text, 0, $maxChars, 'UTF-8');
            $clipped = true;
        }

        if (strlen($text) > $maxBytes) {
            $text = self::trimPartialUtf8Tail(substr($text, 0, $maxBytes));
            $clipped = true;
        }

        return [$text, $clipped];
    }

    /**
     * Read one OSC 52 frame (or its bare payload) into typed parts.
     *
     * Accepts the complete escape sequence — leading OSC and trailing BEL/ST
     * are stripped when present — and the payload form a server bridge hands
     * over after its parser consumed the introducer. Invalid selection,
     * missing data field, or a wrong family is null: never a throw, because
     * the input came from an attacker-controlled wire.
     *
     * @return ?array{kind: string, selection: string, data: ?string}
     */
    public static function parse(string $frame): ?array
    {
        if (str_starts_with($frame, self::OSC)) {
            $frame = substr($frame, strlen(self::OSC));
        }
        foreach ([Terminator::Bel->bytes(), Terminator::St->bytes()] as $terminator) {
            if (str_ends_with($frame, $terminator)) {
                $frame = substr($frame, 0, -strlen($terminator));

                break;
            }
        }

        if (!str_starts_with($frame, self::FAMILY . ';')) {
            return null;
        }
        $payload = substr($frame, strlen(self::FAMILY) + 1);

        $split = strpos($payload, ';');
        if ($split === false) {
            return null;
        }
        $selection = substr($payload, 0, $split);
        $data = substr($payload, $split + 1);

        if (!Selection::isValid($selection)) {
            return null;
        }

        if ($data === self::READ_MARKER) {
            return ['kind' => 'read', 'selection' => $selection, 'data' => null];
        }

        return ['kind' => 'write', 'selection' => $selection, 'data' => $data];
    }

    /**
     * Decode a payload strictly; null when it is not base64 at all.
     *
     * Empty payload decodes to '' (an empty clipboard is a legal state);
     * base64_decode's strict mode returns false on foreign bytes.
     */
    public static function decode(string $data): ?string
    {
        $decoded = base64_decode($data, true);

        return $decoded === false ? null : $decoded;
    }

    /**
     * A read response body for a server-side bridge: the payload WITHOUT the
     * escape frame, so a caller that owns framing prepends its own
     * (candy-git-server parity — Osc52::buildReadResponse).
     *
     * A terminal answers a query with a set-shaped sequence, so this is the
     * same bytes as set() minus the OSC introducer and terminator.
     */
    public static function buildReadResponse(string $selection, string $plainText): string
    {
        return self::FAMILY . ';' . Selection::normalize($selection) . ';' . base64_encode($plainText);
    }

    /**
     * Walk back over a truncated UTF-8 tail. The validator makes the bound
     * structural instead of arithmetic: chop at most 3 bytes while preg tells
     * us the string is broken — a complete prefix is always accepted before
     * the budget runs out, and input that was never valid UTF-8 is returned
     * unchanged (base64 will carry it honestly either way).
     */
    private static function trimPartialUtf8Tail(string $bytes): string
    {
        for ($i = 0; $i < 3 && preg_match('//u', $bytes) !== 1; $i++) {
            $bytes = substr($bytes, 0, -1);
        }

        return $bytes;
    }
}
