<?php

declare(strict_types=1);

namespace SugarCraft\Metrics;

/**
 * Shared utility functions for the metrics library.
 */
final class Util
{
    /**
     * Key-preserving tag overlay (sugar-metrics-003): `$overlay` wins on
     * true key equality while every label NAME survives. array_merge()
     * cannot be used for tag sets — PHP coerces numeric-string keys to int
     * at literal-construction time and array_merge then RENUMBERS them,
     * so `["5"=>"a"] + ["200"=>"b"]` merged to `[0=>"a", 1=>"b"]`,
     * rewriting every label name while keeping the values (the finding's
     * measured repro). Used by Registry::mergeTags() and the five sync
     * instruments' static/per-call merge.
     *
     * @param array<string,string> $base
     * @param array<string,string> $overlay
     * @return array<string,string>
     */
    public static function mergeTagSets(array $base, array $overlay): array
    {
        $merged = $base;
        foreach ($overlay as $key => $value) {
            $merged[$key] = $value;
        }
        return $merged;
    }

    /**
     * Sort tags by key and build a stable, collision-free
     * `k=v|k2=v2` string. Every key and value is backslash-escaped
     * first (`\` → `\\`, `|` → `\|`, `=` → `\=`), so a separator that
     * appears inside a tag payload cannot impersonate the pair
     * delimiter: without it, `['x' => 'a|y=b']` and
     * `['x' => 'a', 'y' => 'b']` would serialize identically and
     * collapse two distinct series into one cardinality slot.
     *
     * Used for cardinality tracking (Registry) and storage keys
     * (InMemoryBackend) to ensure identical (name, tags) tuples
     * always produce the same normalized representation — and
     * distinct tuples never share one.
     *
     * sugar-metrics-039: one tagged emit canonicalizes the SAME merged
     * array twice (the backend's storage key, then the cardinality key),
     * so the fold is memoized on its last input — see
     * {@see self::$lastTagSet} for why that is safe.
     *
     * @param array<string,string> $tags
     */
    public static function tagKey(array $tags): string
    {
        if ($tags === self::$lastTagSet) {
            return self::$lastTagKey;
        }
        $key = self::foldTagKey($tags);
        self::$lastTagSet = $tags;
        self::$lastTagKey = $key;
        return $key;
    }

    /**
     * The last tag set folded, and its `k=v|k2=v2` result
     * (sugar-metrics-039). `===` on arrays is the same-order, same-key,
     * same-value identity test, so a hit means the argument is
     * indistinguishable from the set already folded and the cached string
     * is its byte-identical answer — a caller that mutated one value
     * between two calls misses and re-folds. Unlike the per-token folds the
     * backends cache, this memo depends on nothing but its argument: tagKey
     * is a pure function, so no environment change can make the entry stale,
     * and a genuinely different set can never borrow it. Alternating tag
     * sets simply miss; the entry is one short array plus one string.
     *
     * @var array<string,string>|null
     */
    private static ?array $lastTagSet = null;

    private static string $lastTagKey = '';

    /**
     * @param array<string,string> $tags
     */
    private static function foldTagKey(array $tags): string
    {
        if ($tags === []) {
            return '';
        }
        ksort($tags);
        $parts = [];
        foreach ($tags as $k => $v) {
            $parts[] = self::escapeTagToken((string) $k) . '=' . self::escapeTagToken((string) $v);
        }
        return implode('|', $parts);
    }

    /**
     * Escape the cardinality-key separators (backslash, pipe, equals, NUL)
     * inside one tag key or value. Backslash is replaced first so the
     * escapes themselves stay unambiguous. NUL is included because
     * PrometheusFileBackend uses it as its name/label storage separator —
     * an escaped tagKey that never carries a raw NUL cannot forge a split
     * if it ever rides a NUL-delimited path.
     */
    private static function escapeTagToken(string $token): string
    {
        return \str_replace(['\\', '|', '=', "\0"], ['\\\\', '\\|', '\\=', '\\0'], $token);
    }

    /**
     * The storage-key NAME segment gets the identical escape a tag token
     * gets (see {@see self::escapeTagToken()}). In-memory accumulation
     * accepts arbitrary raw names — there is no sanitize-name gate on that
     * path — so without this the name 'x|y=1' would land in exactly the
     * bucket 'x' + tags ['y' => '1'] folds into (finding 013). One escaper
     * for every segment makes the separator unforgeable from both sides,
     * and the map stays readable: a clean name escapes to itself, so the
     * storage key of every well-behaved series is unchanged.
     */
    public static function nameToken(string $name): string
    {
        return self::escapeTagToken($name);
    }

    /**
     * Canonical exposition spellings for non-finite readings.
     *
     * `sprintf('%.6f', -INF)` renders "INF" — the sign silently flips and
     * the byte is not what Prometheus/OpenMetrics parsers accept. Both
     * line-oriented backends route every value through this table first so
     * a divide-by-zero rate publishes `-Inf` rather than a wrong-signed
     * or parser-rejecting token.
     *
     * @return '+Inf'|'-Inf'|'NaN'|null null when the value is finite
     */
    public static function nonFiniteToken(float $value): ?string
    {
        if (is_nan($value)) {
            return 'NaN';
        }
        if ($value === \INF) {
            return '+Inf';
        }
        if ($value === -\INF) {
            return '-Inf';
        }
        return null;
    }

    /**
     * True when the fixed six-decimal rendering would lie: magnitudes
     * beyond the integer-precision band print noise, and non-zero values
     * below 1e-6 collapse to "0.000000" (a sub-microsecond timed() span
     * reporting a zero sum). Exponent form keeps both honest.
     */
    public static function needsExponentForm(float $value): bool
    {
        $abs = abs($value);
        return $abs >= 1e15 || ($value != 0.0 && $abs < 1e-6);
    }

    /**
     * The process decimal separator, read from `localeconv()` at most once
     * (sugar-metrics-040).
     *
     * `sprintf('%.6f', 1.5)` inherits `LC_NUMERIC`, so every fractional
     * render needs the separator to normalise it back to the exposition's
     * one true dot — but `localeconv()` rebuilds its full array on each call
     * (measured ~845 ns, ~28% of a StatsD gauge emit). Both line backends
     * fold through this one hoist instead of each carrying its own copy, so
     * the render path touches `localeconv()` once per process.
     *
     * The value is therefore a snapshot taken at the first fractional render:
     * a host that switches `LC_NUMERIC` mid-run keeps normalising with the
     * separator it had when the first sample was formatted, which is the
     * locale-independence the exposition doctrine promises the wire anyway.
     */
    public static function decimalPoint(): string
    {
        return self::$decimalPointCache ??= (string) (\localeconv()['decimal_point'] ?? '');
    }

    private static ?string $decimalPointCache = null;

    /**
     * Sweep terminal-control bytes out of a string that is about to be
     * interpolated into an exception message. TUI hosts print throwable
     * messages verbatim, and metric names/paths are operator- (or in the
     * SSH middleware, attacker-) controlled — delegating to the shared
     * sugar-core display sanitizer keeps the sweep consistent fleet-wide.
     */
    public static function displaySafe(string $text): string
    {
        return \SugarCraft\Core\Util\Sanitize::untrustedForDisplay($text);
    }
}
