<?php

declare(strict_types=1);

namespace SugarCraft\Log;

/**
 * The on-disk shape a {@see LogReader} parses, one per writing formatter.
 *
 * String-backed so a config value parses with `LogFormat::from('json')`.
 * Original SugarCraft read side: charmbracelet/log has no reader.
 */
enum LogFormat: string
{
    /** One JSON object per line, as {@see Formatter\JsonFormatter} writes. */
    case Json = 'json';

    /** `key=value` pairs per line, as {@see Formatter\LogfmtFormatter} writes. */
    case Logfmt = 'logfmt';

    /**
     * Human-readable lines, as {@see Formatter\TextFormatter} writes (or any
     * plain-text log). Only the level is recovered; the rest stays the line.
     */
    case Text = 'text';

    /**
     * The format a file's extension vouches for, or null when it vouches
     * for none.
     *
     * Inference is held to the extensions that name the shape itself:
     * `.json` → {@see self::Json}, `.logfmt` → {@see self::Logfmt}. A `.log`
     * or `.txt` file is no evidence at all — every formatter's users write
     * into them, JSON included (the library's own tests tail JSON from
     * `app.log`) — and guessing Text for JSON bytes would hand a reader a
     * format that silently degrades every record to a null level. A rotated
     * generation (`app.json.1`) is not its own extension either: pathinfo
     * reports `1`, so the honest answer is null. Only the path is consulted;
     * no bytes of $path are read, and the extension match is
     * case-insensitive. Callers that want a default anyway coalesce:
     * `LogFormat::inferFromPath($p) ?? LogFormat::Text`.
     */
    public static function inferFromPath(string $path): ?self
    {
        return match (\strtolower(\pathinfo($path, \PATHINFO_EXTENSION))) {
            'json' => self::Json,
            'logfmt' => self::Logfmt,
            default => null,
        };
    }
}
