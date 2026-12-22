<?php

declare(strict_types=1);

/**
 * CandyKv — a personal key/value store with multi-database support.
 *
 * A native PHP project inspired by charmbracelet/skate (Go), providing:
 * - Set / get / delete operations on named keys
 * - Multiple independent databases (named with @dbname suffix or explicit db arg)
 * - Binary data storage (base64-encoded internally)
 * - Glob pattern matching on keys (list / delete)
 * - Ordered listing (forward / reverse) with keys-only / values-only / all modes
 * - SQLite-backed persistent storage
 *
 * @see https://github.com/charmbracelet/skate
 */
namespace SugarCraft\Kv;

use SugarCraft\Core\Util\Sanitize;
use SugarCraft\Core\Util\SecretStore;
use SugarCraft\Fuzzy\Matcher\SmithWatermanMatcher;
use SugarCraft\Kv\Support\InputPath;
use SugarCraft\Kv\Support\SizeCap;
use SugarCraft\Kv\Support\Ttl;
use SugarCraft\Kv\Support\ValueCipher;

/**
 * Main entry point for the candy-kv key/value store.
 *
 * Provides a store-wide API that routes operations to the appropriate
 * database. Each distinct database maps to its own SQLite file in the
 * data directory (default: $XDG_CONFIG_HOME/skate or ~/.config/skate —
 * the 'skate' name continues the pre-rename sugar-skate installs only:
 * upstream Go skate keeps BadgerDB data elsewhere, so arriving from it
 * means a manual export/import, not a shared directory; the files
 * themselves live 0600).
 *
 * @example
 * ```php
 * $kv = new Store();
 * $kv->set('key', 'value');
 * echo $kv->get('key');
 * foreach ($kv->list() as $entry) { ... }
 * ```
 */
final class Store
{
    // Factories: Store/Database deliberately have no `::new()` convenience
    // constructor (unlike the value-object libs) — both are constructor-arg
    // service classes where the constructor IS the only sensible entry point;
    // this is the shape upstream's own service construction takes (main.go
    // handing a prepared store handle around), NOT a claim that skate exposes
    // an importable New() — it does not. @rename-keep

    /** Default data directory relative to home. */
    public const DEFAULT_SUBDIR = '.config/skate';

    /**
     * Database names reserved against the layout of the data directory.
     * A config database may live under one of these names beside
     * the value databases; `Database::listDatabases()` hides them, so these
     * writes refuse them too — the same API can neither create a database
     * no listing will ever show nor tear down one it never could see.
     * Reads (`get`, `entry`) still reach a planted file: hiding a name is
     * not the same as destroying someone else's config.
     *
     * @var list<string>
     */
    private const RESERVED_DATABASES = ['settings'];

    /** @var array<string, Database> Cached open database connections. */
    private array $databases = [];

    /** Base directory where database files live. */
    private string $dataDir;

    /** Default database name. */
    private string $defaultDb;

    /** At-rest encryption mode: 'off' or 'auto'. */
    private string $encryption;

    /** SecretStore entry name the value key is looked up under. */
    private string $cipherKeyEntry;

    /** @var \Closure(string): ?string resolves the secret for an entry name. */
    private \Closure $secretResolver;

    /** Lazily-built envelope codec; null while encryption is off. */
    private ?ValueCipher $cipher = null;

    /**
     * Create a new Store handle.
     *
     * Construction touches nothing on disk: no directory is created and no
     * database file is opened until the first WRITE. Reads against a store
     * that has never been written see empty results, so `list`, `get` or a
     * typo'd `key@dbname` can never litter the config directory with empty
     * .db files.
     *
     * @param string|null $dataDir  Override the data directory path.
     *                              Defaults to $XDG_CONFIG_HOME/skate or ~/.config/skate.
     * @param string      $defaultDb Default database name (used when no @db suffix is given).
     * @param string      $encryption 'off' (the default: values are stored as handed) or
     *                              'auto' (values are sealed at rest through
     *                              {@see ValueCipher} whenever the secret resolves;
     *                              when it does not, sealing degrades to plaintext
     *                              with ONE loud stderr announce — availability is
     *                              fail-soft, content integrity is fail-loud).
     * @param string|null $cipherKeyEntry SecretStore entry override (default 'values').
     * @param (callable(string): ?string)|null $secretResolver Test seam for secret
     *                              lookup; production leaves it null.
     */
    public function __construct(
        ?string $dataDir = null,
        string $defaultDb = 'default',
        string $encryption = 'off',
        ?string $cipherKeyEntry = null,
        ?callable $secretResolver = null,
    ) {
        if (!\in_array($encryption, ['off', 'auto'], true)) {
            throw new \InvalidArgumentException(sprintf(
                "Unknown encryption mode '%s'; expected 'off' or 'auto'.",
                $encryption,
            ));
        }

        $this->dataDir = $dataDir ?? self::resolveDataDir();
        $this->defaultDb = $defaultDb;
        $this->encryption = $encryption;
        $this->cipherKeyEntry = $cipherKeyEntry ?? ValueCipher::DEFAULT_ENTRY;
        $this->secretResolver = $secretResolver !== null
            ? \Closure::fromCallable($secretResolver)
            : static fn(string $entry): ?string => SecretStore::lookup(ValueCipher::SERVICE, $entry);
    }

    // -------------------------------------------------------------------------
    // Core operations
    // -------------------------------------------------------------------------

    /**
     * Set a value.
     *
     * @param string $key    Entry key. May include @dbname to target a specific
     *                       database — E.g. "token@passwords" sets "token" in
     *                       the "passwords" database. A literal @ inside the
     *                       entry key is spelled "\@" (see parseKey rules);
     *                       an unescaped second @ is refused. Empty keys are
     *                       refused.
     * @param string $value  The value to store. Pass raw bytes with
     *                       $binary = true (they are base64-encoded for
     *                       storage) — the CLI auto-detects NUL and invalid
     *                       UTF-8 payloads and arms the flag itself.
     * @param bool   $binary Whether to treat $value as raw binary data.
     * @param int|null $ttlSeconds If > 0, entry expires after this many seconds.
     */
    public function set(string $key, string $value, bool $binary = false, ?int $ttlSeconds = null): Entry
    {
        // Guard first: a non-positive TTL is a silent
        // inversion (the writer would drop it → forever entry, the exact
        // opposite of what an expiry spells), and an oversized one overflows
        // the epoch arithmetic into poison/zombie rows. A forever entry is
        // made by passing NO ttl, never by a clever value.
        if ($ttlSeconds !== null && !Ttl::inRange($ttlSeconds)) {
            throw new \InvalidArgumentException(\sprintf(
                'TTL must be between 1 and %d seconds, got %d; omit the TTL for a forever entry.',
                Ttl::MAX_SECONDS,
                $ttlSeconds,
            ));
        }
        [$dbName, $entryKey] = $this->parseKey($key);
        if ($entryKey === '') {
            throw new \InvalidArgumentException('Entry key must not be empty.');
        }
        // The key-side encoding law. json_encode refuses a
        // malformed key at export with a message naming nothing but
        // json_last_error_msg(), so one invalid-UTF-8 key made the whole
        // database permanently unexportable in JSON and left no pointer to
        // the poison. Refuse at the write door and name the offender.
        if (!\mb_check_encoding($key, 'UTF-8')) {
            throw new \InvalidArgumentException(\sprintf('Entry key "%s" is not valid UTF-8.', $key));
        }
        $stored = $binary ? \base64_encode($value) : $value;
        return $this->database($dbName, create: true)->set($entryKey, $stored, $binary, $ttlSeconds);
    }

    /**
     * Set a value that automatically expires after $ttlSeconds.
     *
     * @param string $key         Entry key (supports @dbname suffix).
     * @param mixed  $value       Scalar value (stringified); null, arrays,
     *                            non-stringable objects and resources are
     *                            refused rather than silently mangled (null
     *                            once slipped through and stored as "").
     * @param int    $ttlSeconds  Seconds until the entry expires. Must be
     *                            between 1 and {@see Ttl::MAX_SECONDS};
     *                            out-of-range values raise, symmetric with
     *                            set() — the zero no-op is retired
     *                            (candy-kv-STEP-59): a forever entry is
     *                            made with set(), never with a zero TTL.
     * @throws \InvalidArgumentException for TTLs outside the range and for
     *                                     values with no scalar string form.
     */
    public function setWithTtl(string $key, mixed $value, int $ttlSeconds): void
    {
        // candy-kv-STEP-59: the silent store-nothing return is retired — a
        // zero TTL was the same silent-drop class set()'s guard
        // refuses. One message family, both library doors.
        if (!Ttl::inRange($ttlSeconds)) {
            throw new \InvalidArgumentException(\sprintf(
                'setWithTtl TTL must be between 1 and %d seconds, got %d; use set() without a TTL for a forever entry.',
                Ttl::MAX_SECONDS,
                $ttlSeconds,
            ));
        }
        if ($value === null || \is_array($value) || \is_resource($value) || (\is_object($value) && !\method_exists($value, '__toString'))) {
            throw new \InvalidArgumentException(
                \sprintf('setWithTtl expects a scalar value, got %s for key "%s".', \get_debug_type($value), $key)
            );
        }
        $this->set($key, (string) $value, false, $ttlSeconds);
    }

    /**
     * Get a value by key.
     *
     * Pure lookup: a miss returns $fallback and nothing is written to any
     * stream. Typo suggestions are a CLI concern — the library never emits
     * to STDERR (a consumer embedding the store in a pipeline would get
     * attacker-controlled key material echoed into its output); ask
     * {@see self::suggestionFor()} for the closest existing key instead.
     * A binary-flagged row holding invalid base64 raises rather than
     * returning the corrupt text (see Entry::rawValue).
     *
     * @param string $key      Key name. Supports @dbname suffix for cross-database access.
     * @param string $fallback Value to return if the key does not exist.
     * @return string The value, or $fallback if not found.
     */
    public function get(string $key, string $fallback = ''): string
    {
        [$dbName, $entryKey] = $this->parseKey($key);
        $db = $this->readDatabase($dbName);
        $entry = $db?->get($entryKey);

        if ($entry !== null) {
            return $entry->rawValue();
        }

        return $fallback;
    }

    /**
     * Suggest the closest existing key to $key, or null when nothing is
     * near enough to help. Backs the CLI's "did you mean" line.
     *
     * Distance is Levenshtein over UTF-8 codepoints; a candidate must lie
     * within half the query's codepoint length, floored at one edit. That
     * half-the-query rule is OUR tolerance, chosen for codepoint key names —
     * upstream's recorded rule ran distance over database names with a
     * length-difference shape, so do not read parity into it (long queries
     * get proportionally more slack, short ones still clear one typo).
     * Every non-expired key of
     * the target database is considered, but a candidate whose codepoint
     * length differs by more than the tolerance is dismissed by that gap
     * — a lower bound on the distance — instead of a full comparison.
     */
    public function suggestionFor(string $key): ?string
    {
        [$dbName, $entryKey] = $this->parseKey($key);

        return $this->suggestSimilar($entryKey, $dbName);
    }

    /**
     * Get the full Entry object for a key (includes metadata).
     *
     * Returns null if the key does not exist, has expired, or the named
     * database has never been written.
     */
    public function entry(string $key): ?Entry
    {
        [$dbName, $entryKey] = $this->parseKey($key);
        return $this->readDatabase($dbName)?->get($entryKey);
    }

    /**
     * Render a stored value safely for a one-line terminal (TTY) listing.
     *
     * Stored values are attacker-controlled: a raw `list` would let a
     * poisoned value smuggle terminal escape sequences (cursor moves, colour
     * resets, even window-title rewrites) straight onto the operator's screen.
     * This collapses a value to a single, control-free preview line:
     *
     *  - A non-UTF-8 (binary) payload becomes a `<binary N bytes>` placeholder
     *    (N = raw byte length) instead of dumping raw bytes at the terminal.
     *  - {@see Sanitize::untrusted()} is the scrubber: it deletes C0 controls,
     *    DEL, whole ESC-introduced sequences, and — crucially — the UTF-8
     *    encodings of the C1 controls (`\xC2\x80`–`\xC2\x9F`), so a poisoned
     *    value cannot reach the terminal with U+009B (the 8-bit CSI
     *    introducer), which many terminals decode and EXECUTE even though it
     *    is well-formed UTF-8. An earlier version of this method hand-rolled
     *    a C0-only scrub and justified skipping that class by claiming
     *    `untrusted()` also passed encoded C1 through — that premise was
     *    factually wrong against the vendored sanitizer; a bare
     *    `\xC2\x9B` pair from a synced store survived and landed verbatim on
     *    the `list` output line.
     *  - TAB, LF, CR fold to spaces (a deliberate single-line preview;
     *    `untrusted()` alone preserves them), and a final byte-class sweep
     *    re-asserts the guarantee so no residual 0x00-0x1f, 0x7f or C1 pair —
     *    e.g. printable residue of a malformed ESC sequence — survives.
     *
     * @param string $value Raw stored value (already base64-decoded for binary).
     */
    public static function sanitizeForTty(string $value): string
    {
        // Not valid UTF-8 → treat as opaque binary; never echo raw bytes.
        if (\preg_match('//u', $value) !== 1) {
            return '<binary ' . \strlen($value) . ' bytes>';
        }

        $safe = Sanitize::untrusted($value);
        $safe = \str_replace(["\r\n", "\n", "\r", "\t"], ' ', $safe);

        return \preg_replace('/[\x00-\x1f\x7f]|\xC2[\x80-\x9F]/', '', $safe) ?? $safe;
    }

    /**
     * Filter entries using fuzzy search on keys.
     *
     * Uses Smith-Waterman local alignment to score and rank entries
     * by similarity to the query string. Returns entries with score > 0,
     * sorted by score descending.
     *
     * @param string      $query  Fuzzy search query
     * @param string|null $dbName Database to search. Default = the store's default database.
     * @return list<Entry> Filtered, ranked entries
     */
    public function fuzzyFilter(string $query, ?string $dbName = null): array
    {
        if ($query === '') {
            return [];
        }

        $db = $this->readDatabase($dbName ?? $this->defaultDb);
        if ($db === null) {
            return [];
        }
        $matcher = new SmithWatermanMatcher();

        // Collect all keys and map to entries
        $keysToEntries = [];
        $keys = [];
        foreach ($db->list() as $entry) {
            if ($entry instanceof Entry) {
                $keys[] = $entry->key;
                $keysToEntries[$entry->key] = $entry;
            }
        }

        $results = $matcher->matchAll($query, $keys);

        return array_map(
            static fn($result) => $keysToEntries[$result->haystack],
            $results
        );
    }

    /**
     * Suggest a similar key using Levenshtein distance.
     *
     * @return string|null The closest matching key, or null if none are close.
     */
    private function suggestSimilar(string $key, string $dbName): ?string
    {
        $db = $this->readDatabase($dbName);
        if ($db === null) {
            return null;
        }
        $allKeys = $db->allKeys();
        if ($allKeys === []) {
            return null;
        }

        return self::bestSimilar($key, $allKeys);
    }

    /**
     * The nearest live database name to a typo'd one, or null
     * when nothing is close enough. Same codepoint law as the key hint —
     * the two doors must not drift into different edit metrics.
     */
    public function suggestDatabase(string $dbName): ?string
    {
        $candidates = \array_values(\array_filter(
            $this->listDatabases(),
            static fn(string $n): bool => $n !== $dbName,
        ));

        return $candidates === [] ? null : self::bestSimilar($dbName, $candidates);
    }

    /**
     * The shared did-you-mean core: nearest candidate within the tolerance,
     * tie-broken by first-seen order.
     *
     * @param list<string> $candidates
     */
    private static function bestSimilar(string $needle, array $candidates): ?string
    {
        // Codepoint distance, not byte distance: PHP's levenshtein() counts
        // bytes, so a single two-byte character (ä, one CJK glyph) registers
        // as 2-3 "edits" and multibyte typos never clear the tolerance.
        // The allowance is floored at one edit: a plain half-the-length rule
        // gave 1-2 codepoint queries a zero threshold, silencing did-you-mean
        // exactly where a hint helps most (typo 'a' for live key 'at').
        $keyLength = \mb_strlen($needle, 'UTF-8');
        $threshold = max(1, intdiv($keyLength, 2));

        $best = null;
        $bestDist = \PHP_INT_MAX;

        foreach ($candidates as $candidate) {
            // One Levenshtein edit changes length by at most one, so the
            // codepoint-length gap is a lower bound on the distance: a
            // candidate past the tolerance is skipped without paying the
            // DP. The bound is pure selection — it only drops keys that
            // could never have won — and it is the whole difference
            // between a hint and a timeout when a short query faces
            // megabyte-scale neighbours.
            if (\abs($keyLength - \mb_strlen($candidate, 'UTF-8')) > $threshold) {
                continue;
            }
            $dist = self::codepointLevenshtein($needle, $candidate);
            if ($dist < $bestDist && $dist <= $threshold) {
                $bestDist = $dist;
                $best = $candidate;
            }
        }

        return $best;
    }

    /**
     * Levenshtein distance over UTF-8 codepoints (mb_str_split units).
     */
    private static function codepointLevenshtein(string $a, string $b): int
    {
        $s = \mb_str_split($a, 1, 'UTF-8');
        $t = \mb_str_split($b, 1, 'UTF-8');
        $m = \count($s);
        $n = \count($t);

        if ($m === 0) {
            return $n;
        }
        if ($n === 0) {
            return $m;
        }

        $prev = \range(0, $n);
        for ($i = 1; $i <= $m; $i++) {
            $cur = [$i];
            for ($j = 1; $j <= $n; $j++) {
                $cost = $s[$i - 1] === $t[$j - 1] ? 0 : 1;
                $cur[$j] = \min($prev[$j] + 1, $cur[$j - 1] + 1, $prev[$j - 1] + $cost);
            }
            $prev = $cur;
        }

        return $prev[$n];
    }

    /**
     * Delete one or more keys.
     *
     * Pattern-vs-exact is decided by the escape-aware {@see self::hasRawGlob()}
     * law — the same one `get` obeys — not by a bare "contains a glob byte"
     * scan. A `*`/`?` spelled `\*`/`\?` is exact-key intent, so
     * `delete('ra\*wt')` removes the literal backslash-named row and never the
     * wildcard row `ra*wt`. An unescaped `*`/`?` still routes to the pattern
     * engine, so `delete('user-*')` deletes the whole family. Returns the
     * number of live entries deleted.
     *
     * @param string $key Key or glob pattern (e.g. "user-*"; `\*`/`\?` for a
     *                    literal asterisk / question mark).
     */
    public function delete(string $key): int
    {
        [$dbName, $entryKey] = $this->parseKey($key);
        $this->assertWritableDatabase($dbName);

        $db = $this->database($dbName);
        if ($db === null) {
            return 0;
        }

        // Route pattern-vs-exact with the escape-aware law the
        // get side already obeys (hasRawGlob), never the naive "contains a
        // glob byte" test. A `*`/`?` spelled `\*`/`\?` is exact-key intent, so
        // `delete('ra\*wt')` must target the literal backslash-named row. The
        // old isPattern() call here saw the `*` inside `ra\*wt`, routed to
        // deleteMany, and globToLike collapsed the escape to a literal `*` —
        // destroying the DIFFERENT row `ra*wt` while the row the operator
        // named survived. That is a data-integrity inversion, not a style slip.
        if (self::hasRawGlob($entryKey)) {
            return $db->deleteMany($entryKey);
        }

        // Exact arm. Delete is destructive, so the operator-named literal wins:
        // remove the row spelled exactly as typed. Only when no such row exists
        // do we fall back to the pattern engine's unescape (`ra\*wt` → `ra*wt`),
        // mirroring the spelling `get` also answers, so a key `get` can read,
        // `delete` can remove. The order is the inverse of get's decoded-first
        // lookup ON PURPOSE: a read may forgive toward the decoded row (no
        // loss), a delete must first honour the exact bytes pointed at.
        if ($db->delete($entryKey)) {
            return 1;
        }
        $decoded = self::unescapeGlobKey($entryKey);

        return $decoded !== $entryKey && $db->delete($decoded) ? 1 : 0;
    }

    /**
     * List entries in a database.
     *
     * @param string|null  $pattern   Glob pattern (* and ?). Null = all.
     * @param string       $dbName    Database name. Default = the store's default database.
     * @param bool         $reverse   Reverse sort order.
     * @param 'all'|'keys'|'values' $mode  What to yield per result.
     * @param string       $delimiter Accepted for signature compatibility only —
     *                                no library path applies it (mode='all' yields
     *                                `Entry` objects; row joining is the caller's
     *                                concern, as `bin/candy-kv` does). Slated for
     *                                v2 removal. See README API table.
     * @return \Generator<Entry|string>
     */
    public function list(
        ?string $pattern = null,
        ?string $dbName = null,
        bool $reverse = false,
        string $mode = 'all',
        string $delimiter = "\t",
    ): \Generator {
        $db = $this->readDatabase($dbName ?? $this->defaultDb);
        if ($db === null) {
            return;
        }
        yield from $db->list($pattern, $reverse, $mode, $delimiter);
    }

    /**
     * Store binary data from a file path.
     */
    public function setFile(string $key, string $filePath): Entry
    {
        // Public library door — a wrapper URL here would deserialize
        // archive metadata before the read is even attempted.
        InputPath::refuseStreamWrapper($filePath);

        // The same ceiling every other byte door enforces —
        // a stored value is bounded by the gate `set` STDIN already obeys,
        // so stat-gate here before any read can grow the process.
        SizeCap::refuseOversized(
            \is_file($filePath) ? \filesize($filePath) : null,
            SizeCap::DEFAULT_MAX_BYTES,
            "Store file \"{$filePath}\"",
        );

        // @-suppressed: the false return is handled with a proper exception;
        // the C-level warning would otherwise trip failOnWarning suites.
        $bytes = @\file_get_contents($filePath);
        if ($bytes === false) {
            throw new \RuntimeException(Lang::t('store.cannot_read', ['path' => $filePath]));
        }
        return $this->set($key, $bytes, true);
    }

    /**
     * Write binary data from a key to a file path.
     *
     * Named saveTo(): the operation writes store data OUT to disk, so the
     * direction verb names it; the store-side mutator setFile() keeps its
     * name because it is the file form of this class's canonical set() verb.
     */
    public function saveTo(string $key, string $filePath): bool
    {
        $entry = $this->entry($key);
        if ($entry === null) {
            return false;
        }
        $bytes = $entry->rawValue();
        // Secret material is handed out atomically: 'wb'
        // truncated any previous target BEFORE writability was proven,
        // so a write that died mid-flight left half a secret posing as
        // the new value and destroyed the old one. The payload goes to
        // a sibling temp file first and rename() flips it into place —
        // every failure path below leaves the original bytes untouched,
        // so the bool return honestly means "nothing happened".
        //
        // 'xb' also refuses to pre-follow a symlink at the temp path;
        // rename() replaces the destination link itself rather than
        // writing through it, which the old fopen('wb') silently did
        // The temp lives in the target's own directory —
        // rename() is not atomic across filesystems.
        $tempPath = $filePath . '.tmp';
        $handle = @\fopen($tempPath, 'xb');
        if ($handle === false) {
            return false;
        }
        try {
            // Tighten to 0600 BEFORE any byte lands. (The finding
            // suggested fchmod on the open handle; that function lives
            // in ext-posix, which neither this runtime nor the fleet
            // convention guarantees. The window it closed is empty
            // here by construction: 'xb' just created this file and no
            // payload has been written, so the path-based chmod meets
            // an empty file. Failure is fatal — a secret whose mode we
            // cannot guarantee is not written at all (see the
            // Database::secureFilePermissions precedent).)
            if (!@\chmod($tempPath, 0o600)) {
                throw new \RuntimeException(
                    \sprintf('Cannot set 0600 permissions on key-value store file: %s', $filePath)
                );
            }
            $written = @\fwrite($handle, $bytes);
            if ($written === false || $written !== \strlen($bytes)) {
                return false; // partial write: the temp is residue, not a value
            }
            if (!@\fflush($handle)) {
                return false;
            }
            $stat = \fstat($handle);
            if ($stat === false || ($stat['size'] ?? -1) !== \strlen($bytes)) {
                return false; // the bytes on disk are not the whole value
            }
            // Flip into place while the handle is still ours. rename()
            // replaces an existing destination (and a destination
            // symlink itself) atomically on POSIX.
            return @\rename($tempPath, $filePath);
        } finally {
            @\fclose($handle);
            // Any path that did not rename leaves no residue behind.
            if (\is_file($tempPath)) {
                @\unlink($tempPath);
            }
        }
    }

    // -------------------------------------------------------------------------
    // Database management
    // -------------------------------------------------------------------------

    /**
     * Get the list of all database names.
     *
     * @return list<string>
     */
    public function listDatabases(): array
    {
        return Database::listDatabases($this->dataDir);
    }

    /**
     * Remove every already-expired entry from the default database and
     * return how many rows were dropped.
     *
     * Expired entries are invisible to get/list/count but continue to
     * occupy their rows (and disk) until pruned — this is the maintenance
     * verb the CLI `prune` command calls.
     */
    public function pruneExpired(): int
    {
        $this->assertWritableDatabase($this->defaultDb);
        return $this->database($this->defaultDb)?->pruneExpired() ?? 0;
    }

    /**
     * Remove every already-expired entry from one NAMED database:
     * pruneExpired() only saw the default db, so expired rows in the other
     * files of the same store were unreachable — prune is a vault-wide
     * hygiene job, not a default-database accident.
     *
     * A missing database answers 0 without creating it: the read door
     * (database($name) with no create) yields a null handle, and no row
     * was promised to live in a file that does not exist. Callers that
     * must distinguish typo-from-empty ask listDatabases() themselves.
     */
    public function pruneDatabase(string $dbName): int
    {
        $this->assertWritableDatabase($dbName);
        return $this->database($dbName)?->pruneExpired() ?? 0;
    }

    /**
     * True for the catalogued reserved names (S19). Public so a verb can
     * order its doors honestly: a reserved database EXISTS even though
     * listDatabases() hides it, and the write refusal is the informative
     * answer — not 'does not exist'.
     */
    public function isReservedDatabase(string $dbName): bool
    {
        return \in_array($dbName, self::RESERVED_DATABASES, true);
    }

    /**
     * Delete an entire database (all its entries).
     *
     * Returns false if the database did not exist OR if any of its files
     * (main or WAL sidecars) could not be removed — a surviving -wal file
     * still holds recoverable rows, so a partial teardown is not a delete.
     */
    public function deleteDatabase(string $dbName): bool
    {
        $this->assertWritableDatabase($dbName);
        $path = $this->dbPath($dbName);
        if (!\file_exists($path)) {
            return false;
        }
        // Close the cached connection explicitly: relying on unset + GC to
        // release the handle before unlink() raced WAL sidecar recreation.
        if (isset($this->databases[$dbName])) {
            $this->databases[$dbName]->close();
            unset($this->databases[$dbName]);
        }
        $removedAll = $this->removeDatabaseFiles($path);
        // A second live connection can re-mint -wal/-shm after
        // a single sweep saw them gone, and sidecars carrying
        // recoverable rows make a "successful" delete a lie. Sweep once
        // more after the first pass and report the state at the LAST
        // look: any survivor — unlinked file, planted directory, or
        // dangling link — means the database is not gone. (A holder
        // keeping bytes alive through an already-unlinked inode is a
        // race no unlink loop can close; genuinely sealing it needs
        // flock discipline around open and teardown.)
        return $this->removeDatabaseFiles($path) && $removedAll;
    }

    /**
     * One pass over the main file and WAL sidecars: unlink what is
     * there, then look again. True only when all three paths are empty.
     */
    private function removeDatabaseFiles(string $path): bool
    {
        $gone = true;
        foreach ([$path, $path . '-wal', $path . '-shm'] as $file) {
            @\unlink($file);
            \clearstatcache(true, $file);
            if (\file_exists($file) || \is_link($file)) {
                $gone = false;
            }
        }
        return $gone;
    }

    // -------------------------------------------------------------------------
    // Configuration
    // -------------------------------------------------------------------------

    /** Get the data directory path. */
    public function dataDir(): string
    {
        return $this->dataDir;
    }

    /** Get the default database name. */
    public function defaultDatabase(): string
    {
        return $this->defaultDb;
    }

    /** Which at-rest encryption mode this handle was created with. */
    public function encryptionMode(): string
    {
        return $this->encryption;
    }

    /**
     * Bytes-on-disk census for one database: sealed envelopes vs plaintext
     * rows, expired rows included (it counts what is STORED, not what is
     * live). A database that has never been written censuses as zeros.
     *
     * @return array{sealed: int, plaintext: int}
     */
    public function encryptionCensus(string $dbName): array
    {
        $db = $this->readDatabase($dbName);

        return $db?->encryptionCensus() ?? ['sealed' => 0, 'plaintext' => 0];
    }

    /**
     * Opt-in migration: seal every plaintext row in one database in place,
     * through the codec (never around it). Idempotent — already-sealed rows
     * are counted skipped, never re-wrapped. Requires 'auto' mode and a
     * resolvable secret; a missing secret aborts loudly rather than leaving
     * a half-sealed database (see Database::sealPlaintextRows()).
     *
     * @return array{sealed: int, skipped: int}
     */
    public function encryptDatabase(string $dbName): array
    {
        $db = $this->database($dbName, create: true);

        return $db->sealPlaintextRows();
    }

    /**
     * Build the envelope codec once per handle. SecretStore memoizes the
     * secret itself, so re-invoking the provider closure stays cheap.
     */
    private function cipher(): ?ValueCipher
    {
        if ($this->encryption === 'off') {
            return null;
        }

        return $this->cipher ??= new ValueCipher(
            fn(): ?string => ($this->secretResolver)($this->cipherKeyEntry),
        );
    }

    /**
     * Execute a callback inside an atomic transaction on a named database.
     *
     * All Store operations targeting `$dbName` (e.g. `set('k@mydb', ...)`)
     * performed inside the callback share the same cached connection, so
     * they participate in the transaction. On exception the transaction is
     * rolled back and the exception propagates.
     *
     * HAZARD — cross-database writes are NOT transacted: an
     * operation routed to a different database (`set('k@other', ...)` inside
     * a `$dbName = 'mine'` transaction) opens a SECOND connection that lives
     * outside this transaction. Those writes commit on their own schedule
     * and a rollback here will not undo them — partial state across vaults
     * is the result. Keep every write inside the callback on `$dbName`; the
     * importers discovered this and refuse multi-db documents outright, but
     * the public API can only warn you, not intercept every route.
     *
     * @param callable(): mixed $fn
     * @return mixed The callback's return value.
     */
    public function transaction(string $dbName, callable $fn): mixed
    {
        // A transaction may write: the target database is created on demand.
        return $this->database($dbName, create: true)->transaction($fn);
    }

    // -------------------------------------------------------------------------
    // Internal
    // -------------------------------------------------------------------------

    /**
     * Get an open Database handle, or null when a read targets a database
     * that has never been written.
     *
     * @param bool $create When true (write paths) the file — and the data
     *                     directory — are created on first touch. When false
     *                     the door is write-CAPABLE but never creates: a
     *                     missing file yields null and NOTHING is created,
     *                     not even the directory. Pure-read verbs come
     *                     through {@see self::readDatabase()} instead, which
     *                     tries the read-only door first.
     */
    private function database(string $name, bool $create = false): ?Database
    {
        if ($create) {
            $this->assertWritableDatabase($name);
        }
        if (isset($this->databases[$name])) {
            if (!$create || !$this->databases[$name]->isReadOnly()) {
                return $this->databases[$name];
            }
            // A cached read-only handle cannot serve a write: close it and
            // re-open through the read-write door below. The migration the
            // read door refused is paid here, once.
            $this->databases[$name]->close();
            unset($this->databases[$name]);
        }
        $path = $this->dbPath($name);
        if (!$create && !\is_file($path)) {
            return null;
        }

        if ($create) {
            if (!\is_dir($this->dataDir)) {
                // Fail loud: a silently-skipped mkdir would defer the real
                // error to an opaque SQLite open failure on a path that
                // does not exist.
                if (!@\mkdir($this->dataDir, 0o700, true) && !\is_dir($this->dataDir)) {
                    throw new \RuntimeException(
                        \sprintf('Cannot create the key-value data directory: %s', $this->dataDir)
                    );
                }
            }
            // The 0700 law is RE-ASSERTED on every write-path open, not
            // only when we mint the directory: mkdir is
            // umask-filtered, and a directory planted by other software
            // at 0755 would otherwise keep the database FILE NAMES
            // (passwords.db) enumerable for the store's whole lifetime.
            // Skip the syscall when the mode is already exactly right.
            \clearstatcache(true, $this->dataDir);
            $dirPerms = @\fileperms($this->dataDir);
            if (($dirPerms === false || ($dirPerms & 0o7777) !== 0o700) && !@\chmod($this->dataDir, 0o700)) {
                throw new \RuntimeException(
                    \sprintf('Cannot set 0700 permissions on the key-value data directory: %s', $this->dataDir)
                );
            }
        }

        return $this->databases[$name] = new Database($path, $name, $create, $this->cipher());
    }

    /**
     * The pure-read door (candy-kv-STEP-56, owner ruling C2).
     *
     * get/entry/list/fuzzy/census — and through them the CLI's read verbs
     * get/list/export — come here: the handle opens SQLITE3_OPEN_READONLY,
     * so a read never writes the vault. No chmod of the file, no migration
     * dispatch, no schema or index build. That is what lets a backup user,
     * an audit tool or a read-only home run read verbs at all; today's
     * open path mutates metadata and migrates before it reads.
     *
     * Auto-correct, per the ruling — this is not a flag and nothing new
     * for a normal operator to learn: when the file's shape TRULY requires
     * migrating, the door falls back to the write-capable open, which
     * pays the migration and tightens the file exactly as before. Only a
     * legacy file that cannot be migrated refuses, and it refuses with a
     * sentence naming the migration, not SQLite's raw error. A handle
     * cached by either door answers both callers: the write door upgrades
     * a cached read-only handle rather than lying to it.
     */
    private function readDatabase(string $name): ?Database
    {
        if (isset($this->databases[$name])) {
            return $this->databases[$name];
        }
        $path = $this->dbPath($name);
        if (!\is_file($path)) {
            return null;
        }
        try {
            return $this->databases[$name] = new Database($path, $name, false, $this->cipher(), readOnly: true);
        } catch (MigrationRequiredException) {
            try {
                return $this->databases[$name] = new Database($path, $name, false, $this->cipher());
            } catch (\Throwable $whyNot) {
                // Throwable, not RuntimeException: a migration the mount
                // forbids detonates as SQLite3Exception (which extends
                // Exception), and any door failure here means the same
                // thing — the migration cannot be paid.
                throw new \RuntimeException(
                    \sprintf(
                        "Database '%s' predates the current schema and must be migrated before it can be read; this process cannot migrate it in place (%s).",
                        $name,
                        $whyNot->getMessage(),
                    ),
                    0,
                    $whyNot
                );
            }
        } catch (\RuntimeException $e) {
            // The read door could not even read the file (a WAL database on
            // a mount that forbids its sidecars). Fall back to the
            // write-capable door so the operator sees the sentence that
            // open has always produced, not a read-door artifact.
            return $this->database($name);
        }
    }

    /**
     * Path to a database file.
     *
     * The name is validated here — the single choke point every database
     * access funnels through — so a crafted name ("..", "foo/bar",
     * "example.com") can never traverse outside the data directory.
     */
    private function dbPath(string $name): string
    {
        if ($name === '' || \preg_match('/^[A-Za-z0-9_-]+$/', $name) !== 1) {
            throw new \InvalidArgumentException(
                "Invalid database name '{$name}': only letters, digits, '-' and '_' are allowed."
            );
        }
        return $this->dataDir . '/' . $name . '.db';
    }

    /**
     * Refuse every write path aimed at a reserved database name.
     *
     * The throw names the reservation so a caller moving a `settings`
     * write from skate learns the law at the first attempt instead of
     * discovering it in a backup that never saw the file.
     */
    private function assertWritableDatabase(string $dbName): void
    {
        if (\in_array($dbName, self::RESERVED_DATABASES, true)) {
            throw new \InvalidArgumentException(\sprintf(
                "Database '%s' is reserved in the candy-kv data directory: reads work, writes are refused.",
                $dbName,
            ));
        }
    }

    /**
     * Parse "key@dbname" into [dbName, entryKey].
     * If no @ suffix, returns [defaultDb, key].
     *
     * An entry key may contain a literal @ when spelled "\@": the database
     * separator is the rightmost UNESCAPED @. After the split, the entry
     * part's "\@" sequences decode to "@", and any remaining unescaped @
     * ("a@b@c") is ambiguous and refused. Database names cannot contain
     * escape sequences (they are validated to [A-Za-z0-9_-]+ by dbPath).
     *
     * @return array{0: string, 1: string}
     */
    private function parseKey(string $key): array
    {
        return self::splitKey($key, $this->defaultDb);
    }

    /**
     * The key-spelling law as a pure function: split an import/export key
     * into [database, entry key] using the same rightmost-unescaped-'@'
     * rule Store::set() routes by. Importers derive their per-database
     * transaction roster through HERE, so a key spelled `a\@b` (a literal
     * at-sign) can never be misread as naming a second database — the
     * naive strrpos() version of this walk used to route `{"k@x":5,...}`
     * imports through a roster that silently missed `x`.
     *
     * @return array{0: string, 1: string} [database name, decoded entry key]
     * @throws \InvalidArgumentException when the entry part keeps an
     *                                   unescaped '@' (ambiguous "a@b@c").
     */
    public static function splitKey(string $key, string $defaultDb): array
    {
        // Rightmost unescaped '@' is the separator.
        $at = false;
        for ($i = \strlen($key) - 1; $i > 0; $i--) {
            if ($key[$i] === '@' && $key[$i - 1] !== '\\') {
                $at = $i;
                break;
            }
        }
        if ($at === false) {
            $decoded = \str_replace('\\@', '@', $key);
            self::refuseUnroundTrippableKey($decoded);
            return [$defaultDb, $decoded];
        }

        $dbName = \substr($key, $at + 1);
        $entryKey = \substr($key, 0, $at);

        // Only ONE unescaped @ is meaningful; a leftover in the entry key
        // ("a@b@c") is ambiguous and always a caller bug. An escaped \@ is
        // not that leftover: re-apply the separator predicate itself (same
        // positions >= 1 scan, same single-character backslash lookback)
        // so "a\@b@db" routes to db + key "a@b" exactly as the README law
        // spells it. A leading @ stays literal here too, mirroring the
        // no-separator path.
        for ($i = \strlen($entryKey) - 1; $i > 0; $i--) {
            if ($entryKey[$i] === '@' && $entryKey[$i - 1] !== '\\') {
                throw new \InvalidArgumentException(
                    "Entry key '{$entryKey}' cannot contain @ (reserved as the database separator; spell a literal one '\\@')."
                );
            }
        }

        // "default@foo" means db=foo, key=default
        $decoded = \str_replace('\\@', '@', $entryKey);
        self::refuseUnroundTrippableKey($decoded);
        return [$dbName, $decoded];
    }

    /**
     * G3 minimum law: a decoded entry key still carrying a backslash
     * — terminating the key, or glued to an '@' produced by a doubled
     * backslash — cannot round-trip through the qualified "key@db" spelling,
     * because the grammar has no self-escape for the backslash itself. The
     * old silent rewrite: key "bs\" in db "x" exported as "bs\@x", the scan
     * read the separator as escaped, and the value reimported renamed into
     * the DEFAULT database at exit 0. Rather than guess, every routing door
     * (set/get/delete/import) refuses these spellings loudly; closing the
     * grammar with a real "\\" escape is the declined alternative (smaller
     * blast radius wins — the README states the law).
     *
     * @throws \InvalidArgumentException usage-class, exit 2 at the CLI.
     */
    private static function refuseUnroundTrippableKey(string $entryKey): void
    {
        if ($entryKey === '') {
            return;
        }
        if (\str_ends_with($entryKey, '\\') || \str_contains($entryKey, '\\@')) {
            throw new \InvalidArgumentException(
                "Entry key '{$entryKey}' cannot round-trip: the key-grammar has no backslash escape, so keys may not end with a backslash or carry a doubled-backslash @ spelling."
            );
        }
    }

    /**
     * True when $key carries a `*` or `?` byte that is NOT spelled
     * with the pattern engine's escape. Same single-backslash lookback the
     * '@' split applies — the grammar has no `\\` self-escape, so
     * "escaped" always means "one backslash immediately before it".
     */
    public static function hasRawGlob(string $key): bool
    {
        for ($i = 0, $len = \strlen($key); $i < $len; $i++) {
            if (($key[$i] === '*' || $key[$i] === '?') && ($i === 0 || $key[$i - 1] !== '\\')) {
                return true;
            }
        }

        return false;
    }

    /**
     * The pattern engine's unescape as a pure key mapping — drop the
     * backslash that spells a literal `*`/`?` (`\*` → `*`, `\?` → `?`).
     * Every other backslash stays exactly as typed: the grammar has no
     * self-escape, so `\<x>` for other x is literal text, mirroring
     * Database::globToLike's "a backslash before anything else stays
     * literal" law. This is what makes a `get` arg spelled `ra\*wt` name
     * the key `ra*wt` instead of dying at the pattern gate.
     */
    public static function unescapeGlobKey(string $key): string
    {
        return \preg_replace('/\\\\([*?])/', '$1', $key) ?? $key;
    }

    /**
     * Resolve the data directory: $XDG_CONFIG_HOME/skate, then
     * $HOME/.config/skate, then the passwd entry's home directory.
     *
     * XDG_CONFIG_HOME and HOME must be ABSOLUTE paths (the XDG base
     * directory specification says so): a relative value would silently
     * relocate secrets under the current working directory, which changes
     * every time the caller changes directory.
     *
     * There is deliberately NO fallback to the library install tree:
     * a HOME-less process must fail loudly, not write secrets into a
     * world-writable-shared vendor directory.
     *
     * @throws \RuntimeException when no home directory can be determined
     *                           or a configured home is relative.
     */
    public static function resolveDataDir(): string
    {
        $xdg = \getenv('XDG_CONFIG_HOME');
        if ($xdg !== false && $xdg !== '') {
            self::assertAbsolutePath($xdg, 'XDG_CONFIG_HOME');

            return \rtrim($xdg, '/') . '/skate';
        }

        $home = \getenv('HOME');
        if ($home === false || $home === '') {
            $home = self::homeFromPasswd();
        }
        if ($home === null || $home === '') {
            throw new \RuntimeException(
                'Cannot determine the data directory: set XDG_CONFIG_HOME or HOME.'
            );
        }
        if (\is_string($home)) {
            self::assertAbsolutePath($home, 'HOME');
        }

        return \rtrim($home, '/') . '/' . self::DEFAULT_SUBDIR;
    }

    /**
     * Refuse a relative "home" with a message naming the offending variable.
     */
    private static function assertAbsolutePath(string $path, string $variable): void
    {
        if ($path[0] !== '/') {
            throw new \RuntimeException(
                \sprintf('%s must be an absolute path, got "%s" (a relative home would move the store with the working directory).', $variable, $path)
            );
        }
    }

    /**
     * Read the effective user's home from the passwd database.
     */
    private static function homeFromPasswd(): ?string
    {
        if (!\function_exists('posix_getpwuid') || !\function_exists('posix_geteuid')) {
            return null;
        }
        $entry = @\posix_getpwuid(\posix_geteuid());

        return (\is_array($entry) && isset($entry['dir']) && $entry['dir'] !== '' && $entry['dir'] !== '/')
            ? $entry['dir']
            : null;
    }
}
