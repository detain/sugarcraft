<?php

declare(strict_types=1);

namespace SugarCraft\Image;

/**
 * Persistent, disk-backed cache for rendered terminal images.
 *
 * Encoded output (the ANSI/sixel/kitty bytes a {@see Mosaic} produces) is
 * expensive to recompute: a poster must be fetched, GD-decoded, scaled, and
 * protocol-encoded. This cache stores the finished bytes on disk keyed by the
 * poster's identity — see {@see DiskCache::key()} — so a redraw across process
 * restarts is an O(1) file read.
 *
 * It pairs with the in-memory {@see AdaptiveImage} LRU: AdaptiveImage avoids
 * re-encoding within a session; DiskCache avoids re-fetching/re-encoding across
 * sessions. The cache is a generic string store, so any value can be cached
 * under any key; the protocol-aware {@see DiskCache::key()} helper is the
 * intended key for rendered images (the same image at the same cell size
 * renders differently per protocol).
 *
 * Eviction is approximately least-recently-used by file mtime, under two
 * budgets: {@see DiskCache::get()} and {@see DiskCache::getOrCompute()}
 * touch an entry on a hit (coarsely — an entry younger than a minute is
 * not re-written), and {@see put()} trims the oldest entries once the
 * directory exceeds the entry cap, or once its bytes pass 125 % of the
 * byte budget (trimming back to budget). Because mtime is
 * 1-second-resolution on most filesystems, entries written within the same
 * second order arbitrarily among themselves — the caps are always honoured,
 * but the victim within a same-second burst is not strictly the
 * least-recently-used (it is deterministic: oldest, then lowest path).
 *
 * Writes are atomic (temp file + rename), so a concurrent reader never sees a
 * half-written entry; a process that dies mid-write can leave a stray temp
 * file, which {@see put()} sweeps once stale and {@see clear()} removes. Keys
 * are hashed to derive the on-disk filename, so an arbitrary (even
 * attacker-supplied) key can never escape the cache directory.
 *
 * Mirrors no upstream — SugarCraft addition. Neither upstream persists
 * rendered output across processes; the key-fingerprint discipline is this
 * library's answer to caching bytes whose contract is byte-identity.
 */
final class DiskCache
{
    /** A write temp file older than this (seconds) is treated as orphaned. */
    private const TEMP_GRACE_SECONDS = 30;

    /**
     * Default byte budget for the whole cache directory — the lib's own
     * {@see ImageSource::MAX_BYTES} law: the store must never hold (or
     * slurp) a payload the pipeline itself refuses to fetch.
     */
    public const DEFAULT_MAX_BYTES = ImageSource::MAX_BYTES;

    /** A hit younger than this (seconds) skips its LRU touch (finding 014). */
    private const TOUCH_MIN_INTERVAL_SECONDS = 60;

    /**
     * The byte-budget sweep wakes only once usage passes this multiple of
     * $maxBytes and then trims back to the cap — trimming on every put
     * that crosses the line by one byte is churn, not eviction (finding 014).
     */
    private const EVICT_DEBOUNCE_FACTOR = 1.25;

    /**
     * Cache-format version, mixed into every {@see key()}.
     *
     * Bump this whenever the encoded bytes a renderer emits for the same
     * (url, size, protocol) change in a way that would make a previously cached
     * entry render incorrectly — e.g. a row-separator or escape-sequence fix.
     * Because the version is part of the hashed key, old entries simply stop
     * matching and are re-rendered on demand (and aged out by LRU), so a fix
     * ships without anyone having to manually clear the on-disk cache.
     *
     * v2: half/quarter-block rows are joined with "\n" (were "\r\n"); CRLF-era
     *     entries rendered as a single collapsed line and must not be reused.
     * v3: sixel encoding rewritten to be spec-correct (ST terminator, `#` colour
     *     declarations, `"` raster, `-` band joins, pixel-resolution canvas);
     *     v2-era sixel blobs were unparseable and printed as text.
     * v4: iTerm2 OSC 1337 fixed — base64 now follows `File=<args>:`, and the PNG
     *     re-encode no longer leaks to stdout; v3 iterm2 blobs were malformed.
     * v5: quarter-block renderer rewritten to real 2-colour sub-cell glyphs (was a
     *     fake shade renderer with fg==bg, i.e. solid blocks).
     * v6: cover scaling (Fill/Crop) no longer pre-downscales the image to the cell
     *     count and crops to the cell box's true display aspect — every renderer
     *     now downsamples from full resolution, so all cached bytes changed.
     * v7: Sixel alpha — transparent pixels now emit the `#0;2;P` background
     *     register with the colour palette shifted to 1..N instead of blending
     *     to black, so cached sixel blobs for alpha-bearing sources changed.
     * v8: three behaviour fixes — the poster key now carries the renderer config
     *     fingerprint for fingerprinting renderers (dither / maxColors / cell
     *     geometry, chafa options / format), the Stucki kernel conserves
     *     42/42, and the sixel nearest-colour memo answers the block centre
     *     instead of the first pixel that warmed the entry; sixel blobs
     *     cached under v7 can encode all three defects, so every prior entry
     *     is retired rather than selectively re-keyed.
     * v9: key() length-frames every hashed field (finding 005) — the bare
     *     pipe join let a url containing '|' splice into a neighbouring
     *     tuple's shape, so wrong-geometry bytes could cross-serve; framing
     *     moves the digest of EVERY tuple, so all v8-era entries retire
     *     with it (intended invalidation — a re-framed store cannot mix
     *     framed and unframed keys).
     */
    private const FORMAT_VERSION = 9;

    /**
     * @param string $dir         Directory that holds the cache entries
     *                            (created on first write if missing).
     * @param int    $maxEntries  Soft cap on stored entries; the oldest are
     *                            evicted after each write once exceeded.
     * @param int    $maxBytes    Byte budget for the stored entries; the
     *                            sweep (see EVICT_DEBOUNCE_FACTOR) trims the
     *                            oldest back under it, get() refuses to
     *                            read any single entry above it (finding
     *                            013), and put() refuses to store one
     *                            (finding 007). Defaults to the lib's
     *                            MAX_BYTES law.
     * @throws \InvalidArgumentException  if $maxEntries is below 1 or
     *                            $maxBytes is below 1
     */
    public function __construct(
        private readonly string $dir,
        private readonly int $maxEntries = 512,
        private readonly int $maxBytes = self::DEFAULT_MAX_BYTES,
    ) {
        if ($maxEntries < 1) {
            throw new \InvalidArgumentException(
                Lang::t('disk_cache.max_entries', ['max' => $maxEntries]),
            );
        }

        if ($maxBytes < 1) {
            throw new \InvalidArgumentException(
                Lang::t('disk_cache.max_bytes', ['max' => $maxBytes]),
            );
        }
    }

    /**
     * Test seam for the LRU touch clock (same override-*-style pattern as
     * {@see ImageSource::overrideHostResolver()}): lets a test age entries
     * by virtual seconds instead of wall-waiting sixty of them.
     */
    public static function overrideClock(?callable $clock): void
    {
        self::$clock = $clock;
    }

    /** @var (callable(): int)|null */
    private static $clock;

    private static function now(): int
    {
        $clock = self::$clock;

        return $clock === null ? time() : (int) $clock();
    }

    /**
     * Canonical cache key for a rendered image.
     *
     * Combines the source URL, target cell dimensions, render protocol, and the
     * {@see FORMAT_VERSION} — everything that changes the encoded bytes — into a
     * stable hash. Bumping the format version retires every prior entry so a
     * renderer fix can never serve stale, wrongly-encoded bytes.
     *
     * Every field is length-prefixed (finding 005): the protocol leg is
     * multi-part BY DESIGN (Mosaic splices scale, config fingerprint and
     * opt-mask into it with '|') and unix filenames may contain '|', so a
     * bare pipe join lets one tuple splice into another's shape — url
     * '/x|80|24' at 1x2/kitty hashed identically to url '/x' at
     * 80x24/protocol '1|2|kitty', and the cache cross-served
     * wrong-geometry bytes. A '<len>:' prefix makes each segment
     * self-delimiting: no field content can shift a boundary.
     */
    public static function key(string $url, int $width, int $height, string $protocol): string
    {
        $framed = '';
        foreach ([$url, (string) $width, (string) $height, $protocol, 'v' . self::FORMAT_VERSION] as $field) {
            $framed .= strlen($field) . ':' . $field;
        }

        return sha1($framed);
    }

    /** Whether an entry exists for the key (does not affect LRU order). */
    public function has(string $key): bool
    {
        return is_file($this->path($key));
    }

    /**
     * Return the cached value, or null on a miss.
     *
     * Two ceilings (finding 013): a single entry above $maxBytes reads as a
     * miss — the lib refuses to source payloads past its MAX_BYTES law, so
     * the store must not slurp them either — and the directory as a whole is
     * swept back under budget by put(). Such an entry is never touched, so
     * it carries the oldest mtime in the house and ages out of LRU first:
     * the miss is self-healing, not a permanent orphan. The read itself is
     * capped at maxBytes+1 (finding 073): the stat is a snapshot, and an
     * entry that grows between the stat and the read is refused on the
     * capped length, never slurped past the ceiling.
     *
     * A hit touches the entry so it counts as recently used for eviction —
     * coarsely: an entry written or touched within the last minute is NOT
     * re-touched (finding 014). A redraw loop asking for the same poster
     * every frame used to pay one write syscall per hit for an mtime change
     * that 1-second filesystem resolution cannot even observe between
     * frames; the LRU ordering the touch exists for is unaffected, because
     * per-second granularity is all the eviction sort can see anyway.
     */
    public function get(string $key): ?string
    {
        $path  = $this->path($key);
        $stamp = @stat($path); // one syscall: size ceiling AND age below
        if ($stamp === false) {
            return null;
        }

        if ($stamp['size'] > $this->maxBytes) {
            return null; // over the single-entry ceiling — treat as a miss
        }

        $fh = @fopen($path, 'rb');
        if ($fh === false) {
            return null;
        }

        // Capped read (finding 073): maxBytes+1 is the most this door can
        // return, and the extra byte is only the witness that says "the
        // entry grew past the ceiling under us" — refuse it as a miss.
        $bytes = @stream_get_contents($fh, $this->maxBytes + 1);
        @fclose($fh);
        if ($bytes === false || strlen($bytes) > $this->maxBytes) {
            return null;
        }

        if (self::now() - $stamp['mtime'] >= self::TOUCH_MIN_INTERVAL_SECONDS) {
            @touch($path);
        }

        return $bytes;
    }

    /**
     * Store a value for the key, then evict the oldest entries if over cap.
     *
     * A value larger than $maxBytes is refused as a clean no-op (finding
     * 007): get() can never serve it, so temp-writing, fsyncing and
     * renaming it would only churn the disk and leave an unservable entry
     * applying byte pressure until the sweep evicts OTHER entries in its
     * place. The refusal lands before ensureDir(), so it leaves no trace
     * at all and the caller's read stays a miss — the store self-heals.
     * (The no-op arm, not throw: Mosaic::poster() caches best-effort, and
     * a routine oversized encode must degrade to uncached rendering, not
     * break the render path.)
     *
     * The write is atomic AND durable: bytes land in an exclusive-create
     * temp file (0600, fsynced) that is renamed into place, so readers never
     * observe a partial entry and a power loss never reveals a renamed hole.
     *
     * @throws \RuntimeException  if the cache directory or entry cannot be written
     */
    public function put(string $key, string $value): void
    {
        if (strlen($value) > $this->maxBytes) {
            return; // over the single-entry ceiling — refuse, do not churn
        }

        $this->ensureDir();

        $path = $this->path($key);
        // Same-directory exclusive create — deliberately NOT tempnam(): when
        // the wanted directory is unwritable, tempnam silently falls back to
        // the SYSTEM temp, and a rename across filesystems is neither atomic
        // nor litter-free (an orphan left in /tmp is outside every sweep in
        // this class). 'xb' refuses to pre-empt or follow.
        $tmp = $this->dir . '/mc-' . bin2hex(random_bytes(12)) . '.tmp';
        $handle = @fopen($tmp, 'xb');
        if ($handle === false) {
            throw new \RuntimeException(Lang::t('disk_cache.write_failed', ['dir' => $this->dir]));
        }

        $written = false;
        try {
            // Owner-only regardless of umask: fopen's 'x' mode creates at
            // 0666 & ~umask — world-readable under a permissive umask — so
            // the explicit 0600 lands BEFORE any bytes (and the rename
            // carries it; the entry file is never wide).
            @chmod($tmp, 0o600);
            $written = @fwrite($handle, $value) === strlen($value) && @fflush($handle);
            if ($written) {
                // Durability law (finding 033): the rename must not outpace
                // the data. Without fsync-before-rename a power loss can
                // journal the rename while the payload still sits in the
                // drive cache — readers wake to a zero-padded file under a
                // name that promised content.
                $written = @fsync($handle);
            }
        } finally {
            @fclose($handle);
        }

        if (!$written || !@rename($tmp, $path)) {
            @unlink($tmp);
            throw new \RuntimeException(Lang::t('disk_cache.write_failed', ['dir' => $this->dir]));
        }

        $this->evict();
    }

    /**
     * Return the cached value for the key, computing and storing it on a miss.
     *
     * Ruling 3b keeper (2026-10-24): get* here is cache store vocabulary — the get()/put() read/write verb pair (KV family), not a state accessor.
     *
     * @param callable(): string $compute  Produces the value when absent.
     */
    public function getOrCompute(string $key, callable $compute): string
    {
        $hit = $this->get($key);
        if ($hit !== null) {
            return $hit;
        }

        $value = $compute();
        $this->put($key, $value);

        return $value;
    }

    /** Remove a single entry (no-op if absent). */
    public function delete(string $key): void
    {
        @unlink($this->path($key));
    }

    /** Remove every entry in the cache directory, including any stray temp files. */
    public function clear(): void
    {
        foreach ($this->files() as $file) {
            @unlink($file);
        }
        foreach ($this->tempFiles() as $tmp) {
            @unlink($tmp);
        }
    }

    /** Number of stored entries. */
    public function count(): int
    {
        return count($this->files());
    }

    /**
     * Evict until the directory is back inside BOTH budgets: the entry
     * count at most $maxEntries (trimmed immediately — a cap that lags a
     * burst is no cap), and the total bytes at most $maxBytes, swept only
     * once usage has passed EVICT_DEBOUNCE_FACTOR of the budget (finding
     * 014: a cap-125%-wide band means entries oscillating around the line
     * cost one sweep per overshoot instead of one per full band).
     *
     * Performance law: every surviving entry is stat-ed exactly once into
     * a (path, mtime, size) tuple and the tuples are sorted once. The
     * pre-finding comparator called filemtime() inside usort — O(n log n)
     * syscalls per put on top of the per-second re-glob — which is how a
     * cache earned the word "hot" for all the wrong reasons.
     */
    private function evict(): void
    {
        $this->sweepStaleTemp();

        $entries = $this->collectEntries();
        $excess  = count($entries) - $this->maxEntries;

        // Oldest first; equal mtimes (the same-second burst) order by path
        // so the victim list is deterministic across platforms — the count
        // cap itself keeps the pre-finding semantics untouched.
        usort($entries, static fn (array $a, array $b): int => $a['mtime'] <=> $b['mtime'] ?: strcmp($a['path'], $b['path']));

        $victims = [];
        for ($i = 0; $i < $excess; $i++) {
            $victims[] = $entries[$i]['path'];
        }

        $bytes = 0;
        foreach ($entries as $entry) {
            $bytes += $entry['size'];
        }

        if ($bytes > $this->maxBytes * self::EVICT_DEBOUNCE_FACTOR) {
            for ($i = $excess > 0 ? $excess : 0; $i < count($entries) && $bytes > $this->maxBytes; $i++) {
                $bytes -= $entries[$i]['size'];
                $victims[] = $entries[$i]['path'];
            }
        }

        foreach ($victims as $path) {
            @unlink($path);
        }
    }

    /**
     * @return list<array{path: string, mtime: int, size: int}>
     */
    private function collectEntries(): array
    {
        $out = [];
        foreach ($this->files() as $file) {
            $stamp = @stat($file);
            if ($stamp === false) {
                continue; // vanished mid-sweep: nothing to evict or count
            }
            $out[] = ['path' => $file, 'mtime' => $stamp['mtime'], 'size' => $stamp['size']];
        }

        return $out;
    }

    /**
     * Remove temp files orphaned by a process that died between the
     * exclusive create and rename(). A live write occupies its temp file for microseconds, so any
     * `mc-*` older than the grace window is certainly abandoned. The cutoff
     * rides the {@see now()} seam (finding 083) like every other freshness
     * judgement in this class, so a pinned test clock ages entries — and
     * their orphaned temps — by virtual seconds deterministically.
     */
    private function sweepStaleTemp(): void
    {
        $cutoff = self::now() - self::TEMP_GRACE_SECONDS;
        foreach ($this->tempFiles() as $tmp) {
            if ($this->mtime($tmp) < $cutoff) {
                @unlink($tmp);
            }
        }
    }

    /**
     * @return list<string>  Absolute paths of stray write temp files.
     */
    private function tempFiles(): array
    {
        $found = @glob($this->dir . '/mc-*');

        return $found === false ? [] : $found;
    }

    /**
     * @return list<string>  Absolute paths of the current cache entries.
     */
    private function files(): array
    {
        if (!is_dir($this->dir)) {
            return [];
        }

        $found = @glob($this->dir . '/*.cache');

        return $found === false ? [] : $found;
    }

    private function mtime(string $path): int
    {
        $mtime = @filemtime($path);

        return $mtime === false ? 0 : $mtime;
    }

    private function ensureDir(): void
    {
        if (is_dir($this->dir)) {
            return;
        }

        // 0o700: cached payloads are render output of (possibly private)
        // source images. The entries themselves are born owner-only too —
        // put() chmods its temp to 0600 before any bytes land and the rename
        // carries that mode, so entry privacy never leaned on the process
        // umask (the older claim that it did was false, and a reader
        // "fixing" a non-existent hole could only chmod-widen by accident).
        // The owner-only directory is defence in depth, not the sole barrier.
        if (!@mkdir($this->dir, 0o700, true) && !is_dir($this->dir)) {
            throw new \RuntimeException(Lang::t('disk_cache.mkdir_failed', ['dir' => $this->dir]));
        }
    }

    /**
     * Map a key to its on-disk path. The key is hashed, so it can never
     * contain path separators that escape the cache directory.
     */
    private function path(string $key): string
    {
        return $this->dir . '/' . sha1($key) . '.cache';
    }
}
