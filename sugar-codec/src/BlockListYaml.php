<?php

declare(strict_types=1);

namespace SugarCraft\Codec;

use SugarCraft\Core\Util\Sanitize;

/**
 * The block-list YAML dialect: a flat LIST of `- key: value` entry blocks,
 * each with indented `key: value` continuations and nested `- item` string
 * lists (used for option/identity-file collections), plus `#` line comments.
 *
 * Extracted verbatim from `candy-ssh-launcher/src/Config.php`
 * (parseYaml/yamlScalar family, lines 289-563) for NL-codec. That copy keeps
 * its own field validation, aliases and `Lang` localisation; this codec
 * throws English diagnostics with the SAME line numbers and sanitized
 * content the app showed, and the fold step can re-localise by message.
 * Anything more sophisticated (anchors, multi-doc, nested mappings) belongs
 * in a real YAML lib; this subset exists so config readers do not each
 * hand-roll one. Scalar resolution follows YAML 1.2 CORE (-013): only the
 * true/false family means bool, yes/no are strings, and digit runs stay
 * strings for the caller to validate.
 */
final class BlockListYaml
{
    /**
     * -016 companion: the absolute ceiling on items appended to one nested
     * list. The cap is checked BEFORE appending, so a runaway file fails
     * loudly at the known limit instead of building an unbounded argv.
     */
    public const MAX_LIST_ITEMS = 1000;

    /**
     * Parse the block-list dialect into a list of entry rows.
     *
     * @return list<array<string, mixed>>
     * @throws \RuntimeException on a continuation before any entry, a block
     *         mapping under a list field, an unparseable line, an
     *         unterminated quote, an inline flow scalar, or an over-cap list.
     */
    public static function parse(string $raw): array
    {
        $rows = [];
        $current = null;
        // Tracks the most recent value-less key whose nested `- item`
        // lines should append into a list. Reset whenever we hit
        // anything else (a new entry header, a non-empty key:value, etc.).
        $listKey = null;
        /** Field whose list mode the current line just ended (F-19 witness). */
        $pendingList = null;
        /** Indent (in spaces) at which the active list key was opened. */
        $listKeyIndent = 0;
        // -026: the reader counts physical lines so every diagnostic can
        // point at a real number instead of pasting the offending content
        // into a slot the message calls "line".
        foreach (\explode("\n", $raw) as $lineNo => $rawLine) {
            // -066: normalize tab indentation to spaces in the LEADING
            // indent only — a tab inside a quoted scalar is data, and a
            // reader must not let one value mean two things.
            $line = self::stripComment(self::expandLeadingTabs($rawLine));
            // Trim trailing whitespace from the whole line
            $line = \rtrim($line);

            // Skip empty/whitespace-only lines
            if ($line === '') {
                continue;
            }

            // Skip YAML document markers (--- and ...)
            if ($line === '---' || $line === '...') {
                continue;
            }

            // Skip bare comment lines (just # with possible leading whitespace)
            if (\str_starts_with($line, '#')) {
                continue;
            }

            $indent = \strlen($line) - \strlen(\ltrim($line, ' '));

            // Nested string list under the active $listKey:
            // `    - ServerAliveInterval=30`
            if ($listKey !== null && $current !== null
                && \preg_match('/^\s{2,}-\s+(\S.*?)\s*$/', $line, $m)) {
                // -016: append in place. The per-item read-copy/write-back
                // memcpy'd the whole bucket on every line — quadratic work
                // on the hot parse path for one long options: block.
                if (!\is_array($current[$listKey] ?? null)) {
                    /** @var list<mixed> $current[$listKey] */
                    $current[$listKey] = [];
                }
                $bucket = &$current[$listKey];
                // Cap first, append second: the refusal must be deterministic
                // (a 1001st item names the field and the limit, never a
                // silently huge argv).
                if (\count($bucket) >= self::MAX_LIST_ITEMS) {
                    throw new \RuntimeException(\sprintf(
                        'block-list yaml: field [%s] carries more than the %d list items the loader allows',
                        (string) $listKey,
                        self::MAX_LIST_ITEMS,
                    ));
                }
                $bucket[] = self::yamlScalar($m[1]);
                unset($bucket);
                continue;
            }
            // Any other line ends list-collection mode — but remember the
            // field that was open: an indented `Key: value` continuation
            // arriving deeper than the list field is a block mapping this
            // reader refuses by name (F-19), not a silent flatten.
            $pendingList = $listKey;
            $listKey = null;
            if (\preg_match('/^-\s+(\w+):\s*(.*)$/', $line, $m)) {
                if ($current !== null) {
                    $rows[] = $current;
                }
                $current = [];
                if ($m[2] === '') {
                    $current[$m[1]] = [];
                    $listKey = $m[1];
                    $listKeyIndent = $indent;
                } else {
                    $current[$m[1]] = self::yamlScalar($m[2]);
                }
                continue;
            }
            if (\preg_match('/^\s+(\w+):\s*(.*)$/', $line, $m)) {
                if ($current === null) {
                    throw new \RuntimeException('block-list yaml: continuation before any \'- name:\' block');
                }
                if ($pendingList !== null && $indent > $listKeyIndent) {
                    // A `Key: value` indented under a list field (options:,
                    // identityFiles:) is a block mapping; this flat reader
                    // would otherwise drop it silently and leave the list
                    // empty. Refuse naming the field, the line number, and
                    // the sanitized content (-011/-026).
                    throw new \RuntimeException(\sprintf(
                        'block-list yaml: block mapping under `%s:` on line %d: %s — this field must be a list of `- value` items',
                        (string) $pendingList,
                        $lineNo + 1,
                        self::diagnostic($rawLine),
                    ));
                }
                if ($m[2] === '') {
                    $current[$m[1]] = [];
                    $listKey = $m[1];
                    $listKeyIndent = $indent;
                } else {
                    $current[$m[1]] = self::yamlScalar($m[2]);
                }
                continue;
            }
            // Genuinely unparseable line — this is a config error. The
            // message carries the physical line number and the sanitized
            // content (-011/-026), never raw bytes into a number slot.
            throw new \RuntimeException(\sprintf(
                'block-list yaml: unparseable line %d: %s',
                $lineNo + 1,
                self::diagnostic($rawLine),
            ));
        }
        if ($current !== null) {
            $rows[] = $current;
        }

        return $rows;
    }

    /**
     * Make one physical config line safe to embed in a single-line
     * exception message (-026). The fuzz corpus produced payloads with
     * NUL, C1, and invalid UTF-8; the throw site must sanitize so every
     * caller inherits the guarantee.
     *
     * Sanitize::untrusted() drops escape sequences, C0 (except TAB),
     * DEL and C1, but it deliberately preserves CR — fine for a frame,
     * wrong for a one-line message, so CR becomes a space here rather
     * than being deleted (deletion splices the surrounding text into a
     * fake word; the config line never contains a real LF because the
     * reader already split on it). Finally invalid UTF-8 byte sequences
     * are stripped so a consumer validating the message as UTF-8 is
     * never handed a broken string (sugar-core requires ext-mbstring).
     */
    private static function diagnostic(string $rawLine): string
    {
        $safe = Sanitize::untrusted(\trim($rawLine));
        $safe = \str_replace("\r", ' ', $safe);

        return \mb_convert_encoding($safe, 'UTF-8', 'UTF-8');
    }

    /**
     * Strip a trailing '#' comment from a config line — quote-aware (F-18).
     *
     * Absorbed from `candy-ssh-launcher/src/Support/CommentStrip.php`, the
     * single shared home its two readers converged on. A '#' opens a comment
     * only at line start or after whitespace and outside quotes, so
     * `description: "fix #1"` keeps the hash and
     * `Command="echo # hi"` stays intact. NOT a full YAML scanner.
     */
    private static function stripComment(string $line): string
    {
        $quote = null;
        $length = \strlen($line);
        for ($i = 0; $i < $length; $i++) {
            $ch = $line[$i];
            if ($quote === '"') {
                if ($ch === '\\') {
                    $i++; // a backslash consumes the next byte, even a quote
                    continue;
                }
                if ($ch === '"') {
                    $quote = null;
                }
                continue;
            }
            if ($quote === "'") {
                if ($ch === "'") {
                    if ($i + 1 < $length && $line[$i + 1] === "'") {
                        $i++; // doubled '' — an escaped quote, stays inside
                    } else {
                        $quote = null;
                    }
                }
                continue;
            }
            if ($ch === '#' && ($i === 0 || $line[$i - 1] === ' ' || $line[$i - 1] === "\t")) {
                return \rtrim(\substr($line, 0, $i));
            }
            if ($ch === '"' || $ch === "'") {
                $quote = $ch;
            }
        }

        return \rtrim($line);
    }

    /**
     * Expand tab characters that sit in a line's LEADING indentation to
     * four spaces each, iteratively, leaving every byte from the first
     * non-(space|tab) character onward untouched (-066).
     */
    private static function expandLeadingTabs(string $line): string
    {
        return (string) \preg_replace_callback(
            '/^(?:[ ]*\t)+/',
            static fn (array $m): string => \str_replace("\t", '    ', $m[0]),
            $line,
            1
        );
    }

    /**
     * Inner slice of a quoted scalar, found with the same escape rules as
     * the comment scanner ({@see self::stripComment()}): inside double
     * quotes a backslash consumes the next character, inside single quotes
     * a doubled '' stays inside. Throws when the opening quote never
     * closes — an unterminated quote names a broken config, not a hostname
     * with a quote byte glued to it (-068).
     *
     * @throws \RuntimeException when the opening quote never closes
     */
    private static function quotedInner(string $v, string $quote): string
    {
        $length = \strlen($v);
        for ($i = 1; $i < $length; $i++) {
            $ch = $v[$i];
            if ($quote === '"' && $ch === '\\') {
                $i++; // consume the escaped pair
                continue;
            }
            if ($ch !== $quote) {
                continue;
            }
            if ($quote === "'" && $i + 1 < $length && $v[$i + 1] === "'") {
                $i++; // doubled '' — an escaped quote, stays inside
                continue;
            }

            return \substr($v, 1, $i - 1);
        }

        throw new \RuntimeException(\sprintf(
            'block-list yaml: unterminated quote in value: %s',
            self::diagnostic($v),
        ));
    }

    /**
     * Resolve the double-quote escape pairs the scanner recognized: `\"`
     * becomes `"` and `\\` becomes `\`; a backslash before anything else
     * rides verbatim (this subset invents no other escapes, -069).
     */
    private static function unescapeDouble(string $inner): string
    {
        $out = '';
        $length = \strlen($inner);
        for ($i = 0; $i < $length; $i++) {
            if ($inner[$i] === '\\' && $i + 1 < $length
                && ($inner[$i + 1] === '"' || $inner[$i + 1] === '\\')) {
                $out .= $inner[++$i];
                continue;
            }
            $out .= $inner[$i];
        }

        return $out;
    }

    private static function yamlScalar(string $v): mixed
    {
        $v = \trim($v);
        if ($v === '' || \strtolower($v) === 'null' || $v === '~') {
            return null;
        }
        // -068/-069: a leading quote opens a quoted scalar that MUST close
        // under the subset's escape rules (\\-pairs in double quotes, doubled
        // '' in single); an unclosed quote is a config error, never a value,
        // so `host: "unclosed` cannot dispatch a quote-prefixed hostname.
        // Closing scalars are unescaped — `a\"b` means `a"b`, the same bytes
        // real YAML (and OpenSSH argv) would yield.
        if (($v[0] ?? '') === '"' || ($v[0] ?? '') === "'") {
            $quote = $v[0];
            $inner = self::quotedInner($v, $quote);

            return $quote === '"' ? self::unescapeDouble($inner) : \str_replace("''", "'", $inner);
        }
        // YAML inline flow collections (`[a, b]`, `{k: v}`) are valid YAML
        // this flat parser cannot represent — silently carrying them as the
        // literal string would put "[a, b]" into an argv token. Refuse with
        // the fix spelled out instead. Quoted forms ("[a,b]") are ordinary
        // scalars and keep passing through above.
        if (\str_starts_with($v, '[') || \str_starts_with($v, '{')) {
            throw new \RuntimeException(\sprintf(
                'block-list yaml: inline flow collection not supported: %s (use a nested list)',
                $v,
            ));
        }
        // -013: YAML 1.2 CORE scalar resolution — the 1.1 habits this
        // reader used to carry invented types the schema never declared.
        // Booleans are the true/false family in any casing; yes/no (and
        // on/off) are plain strings, so `name: yes` loads as the literal
        // name "yes" instead of a bool. Bare digit runs stay STRINGS too:
        // numeric consumers validate their digit strings themselves —
        // every other field is text.
        if ($v === 'true' || $v === 'True' || $v === 'TRUE') {
            return true;
        }
        if ($v === 'false' || $v === 'False' || $v === 'FALSE') {
            return false;
        }

        return $v;
    }
}
