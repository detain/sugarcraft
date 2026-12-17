<?php

declare(strict_types=1);

namespace SugarCraft\Mouse;

use SugarCraft\Core\Util\Sanitize;

/**
 * Wrap $content with sentinel zone markers so {@see Scanner} can later
 * extract bounding boxes without any external Manager wiring.
 *
 * Marker format — a sentinel tag pair around a short id:
 *
 *   U+E000 <id> U+E001 <content> U+E000 / <id> U+E001
 *
 * The U+E000 + id + U+E001 triple is the zone opening;
 * U+E000 / + id + U+E001 is the zone close.
 *
 * The sentinels are Private Use Area codepoints (U+E000/U+E001), not C0
 * controls or anything adjacent to them. They are zero width to the
 * scanner and normally render as nothing, but they are NOT
 * guaranteed invisible on every host — terminals fall back to rendering
 * unused PUA codepoints as boxes or dotted-circle placeholder glyphs, and
 * screen readers announce them as unknown-character noise. Treat a frame
 * that leaks markers as cosmetic noise, never as hidden text.
 * {@see Scan::strip()} removes them.
 *
 * Marking can be globally disabled (e.g. for non-interactive output such
 * as width-only measurement passes).  When {@see $enabled} is false,
 * {@see wrap()} returns $content byte-for-byte with no sentinels — but it
 * still validates id and content, so a measurement pass and a marked render
 * agree on what input is acceptable.
 *
 * Mirrors bubblezone's Mark function.
 */
final class Mark
{
    /**
     * Allowed id charset — ASCII letters, digits, and the punctuation used by
     * real zone ids (`cell:5:3`, `crumb-2`, `a.b_c`).  Anchored with \A…\z
     * (not $, which would also match before a trailing newline) and matched
     * byte-wise (no /u) so any byte >= 0x80 is rejected.  This inherently bars
     * the PUA sentinel bytes U+E000 (\xEE\x80\x80) / U+E001 (\xEE\x80\x81) plus
     * any CSI/OSC/APC/control byte — an id carrying those would desync
     * {@see Scan::parse()} by injecting a counterfeit zone marker.
     */
    private const ID_PATTERN = '/\A[A-Za-z0-9._:-]+\z/';

    /**
     * Upper bound on id length in bytes.  Ids are short identifiers
     * (`cell:5:3`, `crumb-2`); an oversized id only bloats every emitted
     * sentinel and the scanner's forward id-terminator search.
     */
    public const MAX_ID_BYTES = 256;

    /**
     * Upper bound on wrapped-content length in bytes.  A single zone wraps
     * one widget's rendered cells (with SGR), so 1 MiB is far above any real
     * terminal region.  The guard bounds {@see Scan::parse()}'s work when a
     * caller reflects untrusted text through {@see wrap()} (mild-DoS defense:
     * an unbounded region would give an attacker an arbitrarily large buffer
     * to scan).
     */
    public const MAX_CONTENT_BYTES = 1_048_576;

    /**
     * Raw constructor — kept public only for the existing `new Mark()`
     * call sites across the legacy monorepo. New code takes
     * {@see new()} / {@see disabled()}; see also {@see withEnabled()}.
     *
     * @internal Prefer {@see new()} (house factory idiom).
     *
     * @param bool $enabled Whether sentinels are emitted.  Defaults to true.
     *                     Set to false to suppress all sentinel output.
     */
    public function __construct(
        private readonly bool $enabled = true,
    ) {
    }

    /**
     * House factory: returns a Mark instance with marking enabled.
     *
     * Equivalent to `new Mark()`; the public constructor is kept for the
     * existing `new Mark()` call sites across the monorepo.
     */
    public static function new(): self
    {
        return new self(true);
    }

    /**
     * Factory — creates a Mark instance with marking disabled.
     */
    public static function disabled(): self
    {
        return new self(false);
    }

    /**
     * Return a new Mark with the given enabled state.
     */
    public function withEnabled(bool $enabled): self
    {
        if ($this->enabled === $enabled) {
            return $this;
        }
        return $this->mutate($enabled);
    }

    /**
     * Clone with explicit state — the single construction seam behind every
     * `with*()` setter (factories build directly; house fluent rule).
     */
    private function mutate(bool $enabled): self
    {
        return new self($enabled);
    }

    /**
     * Wrap $content with start / end sentinels for $id.
     *
     * When this instance was constructed with {@see $enabled} = false,
     * returns $content unchanged (no sentinels emitted) — after validating.
     *
     * Trust boundary.  The sentinels use private-use codepoints (U+E000 /
     * U+E001).  Ids are charset-validated so an id can never carry them, but
     * CONTENT legitimately may: nesting a marked child inside a marked parent
     * is a supported pattern.  That same freedom means content that carries
     * foreign sentinels (pasted glyphs, upstream renders, reflected model
     * output) will forge zones at parse time. Sweeping untrusted text is the
     * consumer's duty, and {@see self::stripZoneSentinels()} is the tool. Pass any
     * untrusted string through it before wrapping it (or before composing it
     * into a marked frame). This seam follows the fleet trust-boundary story,
     * documented at docs/TRUST-BOUNDARY.md in the sugarcraft monorepo — a
     * plain path, not a link, because that file sits outside this split repo.
     *
     * @throws \InvalidArgumentException When $id contains any byte outside
     *         {@see self::ID_PATTERN} — e.g. a sentinel byte, a control
     *         byte, or whitespace — which would otherwise let a caller-supplied
     *         id inject spurious zone markers into the scanned stream; or when
     *         $id / $content exceed {@see self::MAX_ID_BYTES} /
     *         {@see self::MAX_CONTENT_BYTES} (bounds the scanner's work on
     *         reflected untrusted text).
     */
    public function wrap(string $id, string $content): string
    {
        // Validate unconditionally (even when disabled): an out-of-charset id
        // is a caller bug regardless of whether sentinels are emitted, and the
        // same id feeds both the marked render and any measurement pass.
        if (preg_match(self::ID_PATTERN, $id) !== 1) {
            throw new \InvalidArgumentException(Lang::t('mark.id_invalid', [
                'pattern' => self::ID_PATTERN,
                'id'      => self::escapeForMessage($id),
            ]));
        }

        // Length guards — also unconditional so a disabled measurement pass and
        // an enabled render agree on what is acceptable.  Bounds the id-field
        // search and the total buffer Scan::parse() must walk.
        $idLen = strlen($id);
        if ($idLen > self::MAX_ID_BYTES) {
            throw new \InvalidArgumentException(Lang::t('mark.id_too_long', [
                'max' => self::MAX_ID_BYTES,
                'len' => $idLen,
            ]));
        }
        $contentLen = strlen($content);
        if ($contentLen > self::MAX_CONTENT_BYTES) {
            throw new \InvalidArgumentException(Lang::t('mark.content_too_long', [
                'max' => self::MAX_CONTENT_BYTES,
                'len' => $contentLen,
            ]));
        }

        if ($this->enabled === false) {
            return $content;
        }

        return Sentinel::OPEN
            . $id
            . Sentinel::CLOSE
            . $content
            . Sentinel::OPEN
            . '/'
            . $id
            . Sentinel::CLOSE;
    }

    /**
     * Whether $id is a zone id {@see wrap()} would accept: non-empty, within
     * {@see self::MAX_ID_BYTES}, and every byte inside {@see self::ID_PATTERN}.
     *
     * The single source of truth for both sides of the markup:
     * {@see wrap()} enforces it when encoding and {@see Scan::parse()} uses it
     * when decoding, so a U+E000 … U+E001 span that Mark could never have
     * emitted is treated as stray sentinels, not as a zone tag.
     */
    public static function isValidId(string $id): bool
    {
        return strlen($id) <= self::MAX_ID_BYTES && preg_match(self::ID_PATTERN, $id) === 1;
    }

    /**
     * Sweep the two zone-sentinel codepoints out of a string before it is
     * composed into a marked frame.
     *
     * This is the mechanical half of the consumer sweep duty documented on
     * {@see wrap()}: paste, model output, or any upstream render can carry
     * U+E000 / U+E001 bytes (or full forged tags with charset-valid ids), and
     * a bare {@see Scan::parse()} will register them as live zones. Passing
     * each foreign leaf through here removes exactly the two sentinel
     * codepoints and changes nothing else — ids, ANSI, ordinary private-use
     * glyphs outside U+E000/U+E001, and legitimate nested {@see wrap()}
     * output from a trusted component all survive byte-for-byte where they
     * should. (Delegates to sugar-core's surgical
     * {@see \SugarCraft\Core\Util\Sanitize::stripZoneSentinels()}.)
     *
     * A strip, not a trust decision: it authenticates nothing, and the name
     * says what it removes. {@see maskForeignMarkers()} is the sibling door
     * for the rest of the Private-Use arena.
     */
    public static function stripZoneSentinels(string $content): string
    {
        return Sanitize::stripZoneSentinels($content);
    }

    /**
     * @deprecated Renamed to {@see self::stripZoneSentinels()} (sugar-mouse-001,
     *             2026-12-17): Mark::untrusted was a misnomer — the method is
     *             a pure sentinel strip, not a trust boundary, and the old
     *             name invited callers to treat a `str_replace` as an
     *             authentication seam (while sitting a hair from sugar-core's
     *             ANSI-stripping `Sanitize::untrusted()`, a different sweep
     *             entirely). The alias delegates byte-for-byte; removal is a
     *             gated BC decision, not an accident.
     */
    public static function untrusted(string $content): string
    {
        return self::stripZoneSentinels($content);
    }

    /**
     * Blank every Private-Use codepoint that is NOT part of a well-formed
     * zone tag, for a scan copy of the frame — the image-marker mask the
     * README's lone-sentinel rule documents as a consumer-side duty.
     *
     * The arena is shared: U+E002+ image-overlay markers and Nerd Font /
     * powerline glyphs live in the same Private-Use block as the zone
     * sentinels, count as one visible cell each to {@see Scan::parse()}, and
     * must not reach it as tag material. Each such codepoint becomes a
     * single space — one cell for one cell, so every zone's column
     * arithmetic is unchanged. Well-formed tags pass through byte-for-byte:
     * the tag rule is the lock-step predicate {@see Scan::strip()} and
     * {@see Scan::parse()} apply — an empty id (with or without the close
     * slash) or an id {@see isValidId()} accepts — so the mask disarms
     * foreign markup, never legitimate zone traffic.
     *
     * What is not a tag follows the scanner's own accounting: a lone
     * sentinel costs its own three bytes and nothing more, so it is deleted
     * rather than substituted (a space here would charge a cell the scanner
     * does not); a charset-valid but oversized span (id beyond
     * {@see MAX_ID_BYTES}) loses its sentinels and keeps its id text, which
     * was always visible.
     *
     * This is a mask for width math on the scan copy, not a sweep for
     * composition: foreign leaves go through {@see stripZoneSentinels()}
     * before marking. candy-code's private `Renderer::maskImageMarkers()` is
     * the hand-rolled precedent this door generalises; its adoption is a
     * separate lane.
     *
     * Invalid UTF-8 refuses the `/u` walk, and the fallback fails closed:
     * both sentinel byte sequences go verbatim (`str_replace`, the same law
     * as sugar-core's {@see \SugarCraft\Core\Util\Sanitize::stripZoneSentinels()})
     * rather than handing the frame back with its forgery material intact.
     */
    public static function maskForeignMarkers(string $frame): string
    {
        $masked = preg_replace_callback(
            '/(\x{E000}(\/?[A-Za-z0-9._:-]*)\x{E001})|\x{E000}|\x{E001}|[\x{E002}-\x{F8FF}]/u',
            static function (array $m): string {
                if (($m[1] ?? '') !== '') {
                    $field = $m[2];
                    if ($field === '' || $field === '/') {
                        return $m[1]; // empty-id span: a tag, consumed whole
                    }
                    $id = $field[0] === '/' ? substr($field, 1) : $field;
                    // Valid tag: kept. Oversized: not a tag — sentinels go,
                    // id text stays visible, exactly as the scanner charges it.
                    return self::isValidId($id) ? $m[1] : $field;
                }
                return ($m[0] === Sentinel::OPEN || $m[0] === Sentinel::CLOSE) ? '' : ' ';
            },
            $frame,
        );

        return $masked ?? str_replace([Sentinel::OPEN, Sentinel::CLOSE], '', $frame);
    }

    /**
     * Quoted single-line repr of $value for exception messages. Printable
     * ASCII passes through (with quote/backslash escapes and \n \r \t); every
     * other byte becomes \xHH. var_export() and print_r() re-emit control and
     * UTF-8 bytes raw into the message, so a hostile id could smuggle terminal
     * traffic into every log or terminal that later prints the refusal. This
     * function escapes everything that is not printable ASCII instead.
     */
    public static function escapeForMessage(string $value): string
    {
        $out = "'";
        $len = strlen($value);
        for ($i = 0; $i < $len; $i++) {
            $c = $value[$i];
            $b = ord($c);
            $out .= match (true) {
                $c === "'"  => "\\'",
                $c === "\\" => '\\\\',
                $c === "\n" => '\n',
                $c === "\r" => '\r',
                $c === "\t" => '\t',
                $b >= 0x20 && $b <= 0x7e => $c,
                default    => sprintf('\\x%02X', $b),
            };
        }
        return $out . "'";
    }

    /**
     * Static convenience alias — creates a temporary instance and calls wrap().
     * Uses an enabled instance so sentinel output is always produced.
     */
    public static function zone(string $id, string $content): string
    {
        return (new self(true))->wrap($id, $content);
    }
}
