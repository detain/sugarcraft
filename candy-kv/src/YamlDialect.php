<?php

declare(strict_types=1);

namespace SugarCraft\Kv;

use SugarCraft\Codec\FlatYaml;

/**
 * The flat scalar YAML dialect shared by `candy-kv` export and import.
 *
 * candy-kv YAML is a single-level `key: value` map with reserved metadata
 * prefixes:
 *
 *   skate_ttl_<key>: <seconds>     per-entry TTL
 *   skate_binary_<key>: 1          entry value is base64 of raw bytes
 *
 * When symfony/yaml is present both build() and parse() route through it
 * (declared as a `suggest` + dev dependency); without it, the fallback
 * emitter/parser implements exactly this dialect — including proper
 * double-quote escaping (backslashes, newlines, control characters) and
 * quoted-key support — so an export of `C:\temp` or a multi-line value
 * reimports intact instead of corrupting. The two engines are NOT
 * interchangeable parsers, but the file-level dialect laws — one document
 * (no extra `---`/`...`), no merge keys, no bare CR inside a line, no
 * structural-indicator plain values, no duplicate keys, null sentinels
 * (`~`/`null`/empty) decoding to null — are enforced BEFORE the engine is
 * chosen, so a hostile or mistyped file is refused identically either way.
 * What still differs: the fallback refuses an unquoted colon-containing key
 * that symfony accepts (`e:f: hey` is the key `e:f` under symfony), it keeps
 * `true`-style value tokens as literal text where symfony decodes them to a
 * bool (the importer refuses bools, so such a document imports on the
 * fallback and is refused under symfony; a decoded int stringifies on import
 * and lands identically either way; a decoded float is stored as the
 * document's RAW spelling — recovered through the fallback's literal-text
 * view and verified to re-parse to the identical value, or the import
 * refuses, so `pi: 3.10` lands as '3.10' on both routes and never as the
 * cast's '3.1'), and symfony may wrap very long plain
 * scalars across lines, which the fallback refuses loudly rather than
 * half-parses. A single process always uses one engine for both directions,
 * so its own round-trips are exact.
 * {@see \SugarCraft\Kv\Import\YamlImporter::importFromString()} is where
 * the bool refusal lands.
 *
 * The emitter/parser engine itself lives in sugar-codec's FlatYaml (it was
 * extracted byte-identically from the copies this class and candy-skate-style
 * readers grew from — the NL-codec landing); this class keeps the candy-kv
 * envelope vocabulary and the export-format-scoped reservation policy that
 * belong to the app, and delegates every engine call.
 *
 * @internal This class is the export/import wire format, not a public API.
 */
final class YamlDialect
{
    /** Prefix for per-key TTL metadata lines. */
    public const TTL_PREFIX = 'skate_ttl_';

    /** Prefix for per-key binary-flag metadata lines. */
    public const BINARY_PREFIX = 'skate_binary_';

    /** Reserved JSON envelope keys. */
    public const JSON_TTL_KEY = '_ttl';

    public const JSON_BINARY_KEY = '_binary';

    /**
     * Render a flat key => scalar map as YAML with the strict fallback
     * emitter (the published behaviour when symfony/yaml is absent; the
     * dialect contract itself, unit-testable either way).
     *
     * @param array<string, string|int> $flat
     */
    public static function buildFallback(array $flat): string
    {
        return FlatYaml::buildFallback($flat);
    }

    /**
     * Parse with the strict fallback parser (dialect contract, unit-testable
     * regardless of whether symfony/yaml is installed).
     *
     * @return array<string, mixed>
     */
    public static function parseFallback(string $yaml): array
    {
        return FlatYaml::parseFallback($yaml);
    }

    /**
     * Build YAML with the best engine available (symfony/yaml when present,
     * the strict fallback otherwise).
     *
     * @param array<string, string|int> $flat
     */
    public static function build(array $flat): string
    {
        return FlatYaml::build($flat);
    }

    /**
     * Parse YAML text into a flat array (values may be string|int|null),
     * refusing file-level dialect violations before any engine sees them.
     *
     * @return array<array-key, mixed>
     * @throws \RuntimeException on unparseable input.
     */
    public static function parse(string $yaml): array
    {
        return FlatYaml::parse($yaml);
    }

    /**
     * Decode a base64 binary-envelope value, refusing invalid input loudly
     * (storing the broken text as 'binary' would silently corrupt the entry).
     */
    public static function decodeBinary(string $b64, string $key): string
    {
        return FlatYaml::decodeBinary($b64, $key);
    }

    /**
     * Does this key need to be refused at export time because the envelope
     * would corrupt it on reimport (it collides with a reserved form)?
     *
     * The two formats reserve overlapping-but-distinct namespaces: BOTH use
     * `_ttl`/`_binary` for metadata — the JSON envelope rides them as top
     * level keys, and the YAML importer consumes legacy nested `_ttl:` /
     * `_binary:` forms on every read (YamlImporter) — while YAML
     * additionally owns the `skate_ttl_`/`skate_binary_` line prefixes.
     * Checking one format's reserves against the other used to refuse
     * legitimate entries (`skate_ttl_backup` could not be exported as JSON
     * at all), and a YAML export that writes a store key named `_binary`
     * reimports as METADATA, losing the entry (kv-021). Pass the export
     * format to scope the check; null checks every reserved family (legacy
     * callers).
     *
     * @param string|null $format 'json', 'yaml', 'yml', or null for all.
     * @return string|null the refusal reason, or null when the key is safe.
     */
    public static function reservedKeyReason(string $key, ?string $format = null): ?string
    {
        $json = $format === null || $format === 'json';
        $yaml = $format === null || $format === 'yaml' || $format === 'yml';

        if ($json && ($key === self::JSON_TTL_KEY || $key === self::JSON_BINARY_KEY)) {
            return \sprintf('the key "%s" is reserved by the JSON export envelope and cannot round-trip', $key);
        }
        if ($yaml && ($key === self::JSON_TTL_KEY || $key === self::JSON_BINARY_KEY)) {
            // kv-021: the YAML reader treats these exact names as its legacy
            // metadata envelope — writing one loses the entry at restore.
            return \sprintf('the key "%s" is reserved by the YAML legacy metadata envelope and cannot round-trip', $key);
        }
        if ($yaml && (\str_starts_with($key, self::TTL_PREFIX) || \str_starts_with($key, self::BINARY_PREFIX))) {
            return \sprintf('the key "%s" collides with the YAML metadata prefixes and cannot round-trip', $key);
        }

        return null;
    }
}
