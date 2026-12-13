<?php

declare(strict_types=1);

namespace SugarCraft\GitServer\HttpSmartProtocol;

/**
 * File-backed token budget for HTTP Basic authentication attempts
 * (finding 008).
 *
 * Every Basic-auth refusal deliberately pays a full bcrypt verify (the
 * decoy that closes the user-enumeration timing oracle), so an unbounded
 * attempt stream is an unbounded CPU bill: a trickle of garbage
 * credentials can saturate every seat with hashing and stall real clones.
 * This class answers one question before any hashing happens: may this
 * attempt be paid for at all? Two dimensions are charged together —
 * the peer (one client cannot spray across many usernames for free) and
 * the username (many clients cannot hammer one account for free). An
 * exhausted bucket refuses with a Retry-After, at zero bcrypt cost.
 *
 * WHY THE STATE LIVES ON DISK: the worker-per-request pool (owner
 * ruling 8b) serves every connection in a forked process that exits
 * when the connection ends, so an in-process table would reset per
 * request and police nothing. A tiny file per bucket under the ledger
 * directory is the shared state every worker sees; a full exclusive
 * lock spans each bucket's read-modify-write because workers are
 * concurrent writers by construction.
 *
 * PER-BUCKET FILES (P4-6b section 4, the D20 ledger half): the finding-008
 * design kept ONE shared JSON file and serialized every charge through
 * one exclusive lock. That is correct but contended — under the worker
 * pool, peers hammering wrong passwords queue behind each other on the
 * ledger even though their buckets are independent. The ledger now stores
 * one tiny file per bucket (peer/<hash>.json and user/<hash>.json — the
 * families carry the same names as the 'peer:'/'user:' key prefixes), so
 * distinct peers and distinct usernames never share a lock; only repeated
 * charges against the SAME bucket serialize, which is exactly the
 * serialization the token math needs. The owner ruling this implements
 * (D20, 2026-12-08: WAL + synchronous=NORMAL for the session stores)
 * chooses speed of publish over crash-durability for security-adjacent
 * advisory state; the SQL analog here is atomic publish WITHOUT a
 * per-write fsync — fflush hands the bucket to the page cache and the
 * OS writes it back. A power loss can lose recent bucket updates, which
 * the fail-open posture below already treats as "no signal", never as a
 * lockout.
 *
 * The annotation-era design pruned stale buckets from the listener's
 * 0.25 s sweep; under the worker architecture no such sweep outlives a
 * request, so pruning rides the write path instead: a charge or refund
 * that deletes its bucket does so when its tokens are back at capacity
 * (absence means full), and whenever a charge CREATES a brand-new bucket
 * file the family is swept. The sweep keeps buckets the refill math says
 * still matter and evicts by count: a bucket is age-full (and unlink-safe)
 * once, since it last held tokens, it would take a full refill window to
 * regain capacity — measured on the same clock the ledger uses, never on
 * the filesystem mtime, which a test clock (or a stale NFS client) can move
 * independently of the entry timestamps. The freshest entries are kept to
 * self::MAX_TRACKED per family, oldest-updated first out. State is
 * therefore bounded and self-cleaning without a daemon.
 *
 * LOCK ORDER: a charge that touches two buckets always takes the peer
 * file's lock before the username file's lock (the order of
 * self::bucketKeys), so no two workers can hold the pair in opposite
 * orders and deadlock.
 *
 * FAIL-OPEN ON IO ERRORS: this budget is a hardening layer, not an
 * authentication mechanism — losing it to a full disk or a missing
 * directory must degrade to "server refuses to police guesses", never
 * to "nobody can log in". Every filesystem step below is therefore
 * error-suppressed and treated as "no signal".
 *
 * Lockout semantics are the standard trade-off of a username-keyed
 * budget: a peer who exhausts a username bucket also locks that account
 * out for the refill window (correct credentials are refused 429 without
 * being verified — the refusal must stay free of bcrypt for the DoS fix
 * to hold). The window is bounded by config and short by default.
 *
 * Known limit (disclosed): a distributed botnet rotating both source IP
 * and username sees a fresh pair of full buckets per proxy it owns;
 * absolute CPU under that shape is bounded only by the worker capacity
 * (64 seats by default). Defeating coordinated swarms is infrastructure
 * work (upstream proxy, fail2ban), not this in-server ledger.
 */
final class AuthAttemptBudget
{
    /**
     * Upper bound on live bucket FILES per family (peers and users are
     * swept independently). Each file is a short fixed-shape pair; 4096
     * per family is generous against real traffic, cheap against churn,
     * and the eviction ceiling that keeps an attacker minting fresh
     * keys from inflating the ledger directory without limit.
     */
    public const MAX_TRACKED = 4096;

    /**
     * Name of the single-file ledger the finding-008 design shipped. A
     * server upgrading under a running worker pool may still be pointed
     * at it; the first transaction adopts its not-yet-refilled buckets
     * into the per-bucket layout and removes the file (design note in
     * migrateLegacy()).
     */
    public const LEGACY_FILE_NAME = 'auth-attempts.json';

    private readonly \Closure $clock;

    /**
     * @param string $ledgerDir    directory owning the per-bucket layout
     *                             (peer/ + user/ are created 0700 on first charge)
     * @param int    $capacity     tokens a fresh bucket carries (burst size)
     * @param int    $refillSeconds seconds for a spent bucket to regain ONE full capacity
     * @param (callable(): float)|null $clock test seam for the refill math
     * @param string $legacyStateFile optional path of the single-file ledger to adopt
     *                             and delete on the first transaction ('' = no migration)
     */
    public function __construct(
        private readonly string $ledgerDir,
        private readonly int $capacity,
        private readonly int $refillSeconds,
        ?callable $clock = null,
        private readonly string $legacyStateFile = '',
    ) {
        $this->clock = $clock === null
            ? static fn (): float => \microtime(true)
            : \Closure::fromCallable($clock);
    }

    /**
     * Charge one authentication attempt against the peer AND username
     * buckets. Returns null when the attempt may proceed (tokens were
     * consumed), or the seconds the client must wait when either bucket
     * is empty — in which case nothing was consumed and nothing hashed.
     */
    public function charge(string $peer, string $username): ?int
    {
        return $this->transact(
            self::bucketKeys($peer, $username),
            fn (array $buckets, float $now): array => $this->applyCharge($buckets, $now, $peer, $username)
        )['denied'];
    }

    /**
     * Give the token back after a verify actually succeeded: correct
     * credentials must never drain a bucket, or a long clone session
     * (which re-sends Basic auth per request) would rate-limit itself.
     * A verify that succeeded but yields no identity (deactivated
     * account) also counts as honest work paid for, and refunds.
     */
    public function refund(string $peer, string $username): void
    {
        $this->transact(
            self::bucketKeys($peer, $username),
            fn (array $buckets, float $now): array => $this->applyRefund($buckets, $now, $peer, $username)
        );
    }

    /**
     * One locked read-modify-write per bucket. The mutator receives the
     * current entry of each key (null = absent/full) and returns what
     * each bucket should hold afterwards (null = delete it); an IO
     * failure anywhere returns the fail-open shape (allowed, no state)
     * instead of throwing — see the class docblock.
     *
     * @param list<string> $keys lock order: the caller passes them in
     *                           self::bucketKeys() order, peer file first,
     *                           so two workers can never hold the pair in
     *                           opposite orders and deadlock
     * @param callable(array<string, ?array{0:float,1:float}>, float): array{0:?int,1:array<string, ?array{0:float,1:float}>} $mutate
     * @return array{denied: ?int, ok: bool}
     */
    private function transact(array $keys, callable $mutate): array
    {
        $failOpen = ['denied' => null, 'ok' => false];

        if (!\is_dir($this->ledgerDir) && !@\mkdir($this->ledgerDir, 0700, true) && !\is_dir($this->ledgerDir)) {
            return $failOpen;
        }
        $this->migrateLegacy();

        $now = ($this->clock)();
        $entries = [];
        $handles = [];
        try {
            foreach ($keys as $key) {
                $path = $this->fileFor($key);
                if (!\is_dir(\dirname($path)) && !@\mkdir(\dirname($path), 0700, true) && !\is_dir(\dirname($path))) {
                    return $failOpen;
                }
                $handle = @\fopen($path, 'c+');
                if ($handle === false) {
                    return $failOpen;
                }
                if (!@\flock($handle, \LOCK_EX)) {
                    @\fclose($handle);

                    return $failOpen;
                }
                $handles[$key] = $handle;
                $entries[$key] = $this->readBucket($handle);
            }

            [$denied, $after] = $mutate($entries, $now);
            $created = false;
            $ok = true;
            foreach ($after as $key => $entry) {
                $existed = $entries[$key] !== null;
                if ($entry === null) {
                    if ($existed && !$this->deleteBucket($handles[$key], $this->fileFor($key))) {
                        $ok = false;
                    }

                    continue;
                }
                if (!$this->writeBucket($handles[$key], $this->fileFor($key), $entry)) {
                    $ok = false;
                }
                if (!$existed) {
                    $created = true;
                }
            }

            if ($created) {
                // A brand-new key is the only event that can grow the
                // ledger, so the sweep rides it (no daemon to run one).
                $this->pruneFamily('peer', $now);
                $this->pruneFamily('user', $now);
            }

            return ['denied' => $denied, 'ok' => $ok];
        } finally {
            foreach ($handles as $handle) {
                @\flock($handle, \LOCK_UN);
                @\fclose($handle);
            }
        }
    }

    /**
     * @param array<string, ?array{0:float,1:float}> $buckets
     * @return array{0: ?int, 1: array<string, ?array{0:float,1:float}>}
     */
    private function applyCharge(array $buckets, float $now, string $peer, string $username): array
    {
        $keys = self::bucketKeys($peer, $username);

        $deniedFor = 0;
        $available = [];
        foreach ($keys as $key) {
            $tokens = $this->tokensAt($buckets[$key] ?? null, $now);
            if ($tokens < 1.0) {
                // refillSeconds spans ONE full capacity, so one token is
                // worth refillSeconds/capacity seconds of waiting.
                $wait = (int) ceil((1.0 - $tokens) * $this->refillSeconds / $this->capacity);
                $deniedFor = \max($deniedFor, \max(1, $wait));
                continue;
            }
            $available[$key] = $tokens;
        }

        // A denial consumes nothing: the refused request never ran bcrypt,
        // so billing it would punish the NEXT honest attempt for the
        // attacker's timing.
        if ($deniedFor > 0) {
            return [$deniedFor, $buckets];
        }

        $after = $buckets;
        foreach ($keys as $key) {
            $after[$key] = [(float) $available[$key] - 1.0, $now];
        }

        return [null, $after];
    }

    /**
     * @param array<string, ?array{0:float,1:float}> $buckets
     * @return array{0: ?int, 1: array<string, ?array{0:float,1:float}>}
     */
    private function applyRefund(array $buckets, float $now, string $peer, string $username): array
    {
        $after = $buckets;
        foreach (self::bucketKeys($peer, $username) as $key) {
            $tokens = $this->tokensAt($buckets[$key] ?? null, $now);
            $recovered = $tokens + 1.0;
            if ($recovered >= $this->capacity) {
                // Refunded to (or past) full — deleting is the old
                // ledger's rule: absence already means full, so a
                // full record left on disk is exactly the stale state
                // the prune family exists to keep out.
                $after[$key] = null;

                continue;
            }
            $after[$key] = [$recovered, $now];
        }

        return [null, $after];
    }

    /**
     * Tokens a bucket holds right now: an absent bucket is full, a stored
     * bucket regains refillSeconds/capacity tokens per second elapsed
     * since its last write, capped at capacity.
     *
     * @param array{0:float,1:float}|null $entry
     */
    private function tokensAt(?array $entry, float $now): float
    {
        if ($entry === null) {
            return (float) $this->capacity;
        }
        [$stored, $updated] = $entry;
        if (!\is_float($stored) || !\is_float($updated) || $updated > $now) {
            // Clock jump backwards (NTP, fork-time copy) or a hand-edited
            // file: treat as full rather than punish, the ledger is
            // advisory state, not a security boundary by itself.
            return (float) $this->capacity;
        }

        return \min((float) $this->capacity, $stored + ($now - $updated) * $this->capacity / $this->refillSeconds);
    }

    /**
     * The two dimensions charged together, in LOCK ORDER: the peer file
     * is always taken before the username file. Both are hashed into
     * fixed-width keys so a hostile Authorization header (arbitrary
     * bytes, any length) can never bloat the ledger directory.
     *
     * @return array{0: string, 1: string}
     */
    private static function bucketKeys(string $peer, string $username): array
    {
        return [
            'peer:' . \hash('sha256', \strtolower($peer)),
            'user:' . \hash('sha256', \strtolower($username)),
        ];
    }

    /**
     * The bucket file a key lives in: fixed-width hashed names in both
     * families, so a hostile Authorization header (arbitrary bytes, any
     * length) can never inflate a directory entry name, and a hostile
     * peer string can never traverse ('..' included — only the hex digest
     * reaches the filesystem).
     */
    private function fileFor(string $key): string
    {
        [$family, $digest] = \explode(':', $key, 2);

        return $this->ledgerDir . '/' . $family . '/' . $digest . '.json';
    }

    /**
     * Adopt the finding-008 single-file ledger once, then retire it. A
     * fresh install never has the file; an upgrading install keeps its
     * bans instead of gifting the attacker a clean slate. The legacy
     * layout keyed peers RAW (only usernames were hashed), so each entry
     * is re-keyed through the same bucketKeys() digest the new layout
     * uses — and a legacy key whose shape cannot be trusted (a hand-edited
     * traversal attempt, say) is dropped rather than reached through
     * fileFor(). Entries are adopted under the same per-bucket LOCK_EX the
     * live writers hold (audit-1213 G9-F1: a bare publish could land over a
     * charge made after the pre-check), and the legacy file
     * is unlinked under its own lock so a straggling old-binary worker's
     * write is harmless (worst case: a bucket refills slightly early,
     * which the fail-open math already tolerates).
     */
    private function migrateLegacy(): void
    {
        if ($this->legacyStateFile === '' || !\is_file($this->legacyStateFile)) {
            return;
        }
        $handle = @\fopen($this->legacyStateFile, 'c+');
        if ($handle === false) {
            return; // fail-open: migration is a courtesy, not a dependency
        }
        if (!@\flock($handle, \LOCK_EX)) {
            @\fclose($handle);

            return;
        }
        try {
            $raw = \stream_get_contents($handle);
            $buckets = $this->decode(\is_string($raw) ? $raw : '');
            $now = ($this->clock)();
            foreach ($buckets as $key => $entry) {
                $newKey = self::migratedKey((string) $key);
                if ($newKey === null) {
                    continue; // misshapen legacy entry: advisory state, drop it
                }
                if ($this->tokensAt($entry, $now) >= $this->capacity) {
                    continue; // absence is full — nothing to carry over
                }
                $path = $this->fileFor($newKey);
                if (\is_file($path)) {
                    continue; // a live worker already migrated this bucket
                }
                $dir = \dirname($path);
                if (!\is_dir($dir) && !@\mkdir($dir, 0700, true) && !\is_dir($dir)) {
                    continue;
                }
                // audit-1213 G9-F1: publish through the house writer under
                // the per-bucket exclusive lock — the same discipline
                // transact()/writeBucket() hold. A bare unlocked one-shot
                // write here could clobber a charge that landed after the
                // pre-check above (lost-update in the adoption window).
                $bucket = @\fopen($path, 'c+');
                if ($bucket === false) {
                    continue; // fail-open: this bucket simply stays fresh
                }
                if (@\flock($bucket, \LOCK_EX)) {
                    if ($this->readBucket($bucket) === null) {
                        $this->writeBucket($bucket, $path, $entry);
                    }
                    @\flock($bucket, \LOCK_UN);
                }
                @\fclose($bucket);
            }
            @\unlink($this->legacyStateFile);
        } finally {
            @\flock($handle, \LOCK_UN);
            @\fclose($handle);
        }
    }

    /**
     * Re-key one finding-008 ledger entry into the bucketKeys() grammar.
     * Legacy peers were stored raw-lowercase and legacy usernames were
     * already sha256 digests; anything else (unknown family, non-hex user
     * part) fails the shape check and migrates as nothing.
     */
    private static function migratedKey(string $legacyKey): ?string
    {
        $parts = \explode(':', $legacyKey, 2);
        if (\count($parts) !== 2 || $parts[1] === '') {
            return null;
        }
        [$family, $identity] = $parts;

        return match ($family) {
            'peer' => 'peer:' . \hash('sha256', $identity),
            'user' => \preg_match('/\A[0-9a-f]{64}\z/', $identity) === 1 ? 'user:' . $identity : null,
            default => null,
        };
    }

    /**
     * Delete ledger files that can no longer matter: a bucket whose entry
     * has sat untouched for a full refill window has climbed back to
     * capacity (absence is full), so deleting it changes nothing — and the
     * ceiling keeps the freshest self::MAX_TRACKED per family. The age test
     * reads the entry's own timestamp (which is what the refill math uses),
     * not the file mtime: the mtime of a just-written bucket could still be
     * ancient relative to a test clock, and an age-full file is left in
     * place by the count sweep only because its entry can no longer deny
     * anyone.
     */
    private function pruneFamily(string $family, float $now): void
    {
        $dir = $this->ledgerDir . '/' . $family;
        $entries = @\scandir($dir);
        if ($entries === false) {
            return;
        }

        $live = [];
        foreach ($entries as $name) {
            if ($name === '.' || $name === '..' || !\str_ends_with($name, '.json')) {
                continue; // sweepStaleTemps owns partial-write residue
            }
            $path = $dir . '/' . $name;
            $handle = @\fopen($path, 'c+');
            if ($handle === false) {
                continue;
            }
            $entry = $this->readBucket($handle);
            @\fclose($handle);
            if ($entry === null) {
                continue; // torn file: a later charge reads it as fresh anyway
            }
            [$stored, $updated] = $entry;
            if ($stored + ($now - $updated) * $this->capacity / $this->refillSeconds >= $this->capacity) {
                @\unlink($path); // full by refill math — deleting changes nothing
                continue;
            }
            $live[$path] = $updated;
        }

        if (\count($live) <= self::MAX_TRACKED) {
            return;
        }
        \arsort($live); // freshest first, ties by path — deterministic
        foreach (\array_slice($live, self::MAX_TRACKED) as $path => $_) {
            @\unlink($path);
        }
    }

    /**
     * @param resource $handle locked file handle
     * @return array{0:float,1:float}|null
     */
    private function readBucket($handle): ?array
    {
        if (@\rewind($handle) === false) {
            return null;
        }
        $raw = \stream_get_contents($handle);
        if (!\is_string($raw) || $raw === '') {
            return null;
        }
        $entry = \json_decode($raw, true);
        if (
            !\is_array($entry) || \count($entry) !== 2
            || !\array_key_exists(0, $entry) || !\array_key_exists(1, $entry)
            || !\is_numeric($entry[0]) || !\is_numeric($entry[1])
        ) {
            return null; // torn or hand-corrupted file: fresh start (fail-open)
        }

        return [(float) $entry[0], (float) $entry[1]];
    }

    /**
     * Publish one bucket: truncate, write, fflush to the page cache — and
     * deliberately NO fsync (the D20 synchronous=NORMAL analog; see the
     * class docblock for why crash-loss is an accepted shape here).
     *
     * @param resource $handle locked file handle, positioned anywhere
     * @param array{0:float,1:float} $entry
     */
    private function writeBucket($handle, string $path, array $entry): bool
    {
        $json = \json_encode($entry);
        if ($json === false) {
            return false;
        }
        if (@\ftruncate($handle, 0) === false || @\rewind($handle) === false) {
            return false;
        }
        if (@\fwrite($handle, $json) !== \strlen($json)) {
            return false;
        }
        @\fflush($handle);
        @\chmod($path, 0600); // the ledger records peers and hashed usernames

        return true;
    }

    /**
     * @param resource $handle locked file handle for the path
     */
    private function deleteBucket($handle, string $path): bool
    {
        @\ftruncate($handle, 0);

        return @\unlink($path) || !\file_exists($path);
    }

    /**
     * Decode the legacy single-file shape (map of key => [tokens, updated]).
     *
     * @return array<string, array{0:float,1:float}>
     */
    private function decode(string $raw): array
    {
        if ($raw === '') {
            return [];
        }
        $decoded = \json_decode($raw, true);
        if (!\is_array($decoded)) {
            return []; // torn or hand-corrupted file: fresh start (fail-open)
        }

        $buckets = [];
        foreach ($decoded as $key => $entry) {
            if (
                \is_string($key) && \is_array($entry) && \array_key_exists(0, $entry) && \array_key_exists(1, $entry)
                && \is_numeric($entry[0]) && \is_numeric($entry[1])
            ) {
                $buckets[$key] = [(float) $entry[0], (float) $entry[1]];
            }
        }

        return $buckets;
    }
}
