<?php

declare(strict_types=1);

namespace SugarCraft\GitServer\Support;

/**
 * The lib's operator-log boundary: the single client-token neutralizer
 * (027) and, since GS-018, the single map for the `log_format` knob.
 *
 * Two faces write client-claimed bytes into STDERR: the SSH server logs
 * claimed usernames, commands, and repo names, and the HTTP listener
 * logs the peer, method, and path straight out of the request line.
 * Both shapes arrived over the wire, so both need the same treatment —
 * keeping it private in SSHServer left the access log interpolating raw
 * bytes, where one embedded LF forges a complete additional entry.
 * The format half exists for the same reason the token half does: the
 * knob was parsed, stored, and consulted by nothing, so one place owns
 * the vocabulary and the rendering.
 */
final class LogSafety
{
    /** Byte ceiling for one logged token: long enough for any real path
     *  segment or account name, short enough that a hostile flood cannot
     *  bloat a line past what an operator tail can absorb. */
    public const MAX_TOKEN_BYTES = 64;

    /**
     * The operator-log line shapes `log_format` may name (GS-018). The
     * roster is the boundary's own vocabulary: Config parses through
     * {@see self::normalizeFormat()} so a typo'd knob refuses at load
     * instead of logging nothing anyone expected, and the emitters render
     * through {@see self::entry()} so the map exists exactly once.
     */
    public const FORMATS = ['text', 'json'];

    /** The shipped default shape: the daemon-style human line. */
    public const DEFAULT_FORMAT = 'text';

    /**
     * Map a `log_format` value onto the boundary's vocabulary: trim and
     * case-fold, empty falls back to the default, anything outside
     * {@see self::FORMATS} throws. The refusal message is a raw-English
     * config diagnostic (same class as the parseBool lines): config
     * corruption is reported to whoever edits config.yaml. The offending
     * value is echoed through {@see self::token()} because bin serve
     * prints the exception straight to STDERR — a control byte in the
     * knob must not forge a second line on the refusal path either.
     */
    public static function normalizeFormat(string $format): string
    {
        $v = \strtolower(\trim($format));
        if ($v === '') {
            return self::DEFAULT_FORMAT;
        }
        if (!\in_array($v, self::FORMATS, true)) {
            throw new \InvalidArgumentException(
                'config: log_format must be one of ' . \implode(', ', self::FORMATS)
                . ', got ' . self::token($format)
            );
        }

        return $v;
    }

    /**
     * Render one operator-log entry in $format: `text` emits the
     * pre-shaped human line, `json` emits the same facts as one JSON
     * object per line. The fields must already be neutralized — the map
     * bounds the line SHAPE, not the content hygiene; json_encode's own
     * escaping of control bytes is the second belt, never the reason an
     * emitter may skip {@see self::token()}.
     *
     * @param array<string, scalar> $fields
     */
    public static function entry(string $format, string $text, array $fields): string
    {
        return match (self::normalizeFormat($format)) {
            'json' => (string) \json_encode(
                $fields,
                \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR
            ),
            default => $text,
        };
    }

    /**
     * Neutralize a client-claimed token for the operator log. The token
     * arrives straight from the peer: a CR/LF inside it forges additional
     * STDERR lines, and an unbounded one floods the log. Strip C0
     * controls and DEL, collapse whitespace runs, and clip. Identity on
     * any legitimate name — lookups and dispatch still run on the RAW
     * token, so sanitizing here cannot alias a real account or rewrite
     * which route was served.
     */
    public static function token(string $token): string
    {
        $clean = \preg_replace('/[\x00-\x1F\x7F]+/', ' ', $token) ?? '';
        $clean = \trim($clean);
        if (\strlen($clean) > self::MAX_TOKEN_BYTES) {
            // Byte clip, no marker: ext-mbstring is not a declared
            // dependency, and appending an ellipsis could split a
            // multi-byte sequence already inside the kept prefix.
            $clean = \substr($clean, 0, self::MAX_TOKEN_BYTES);
        }

        return $clean === '' ? '<empty>' : $clean;
    }
}
