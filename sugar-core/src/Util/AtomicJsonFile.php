<?php

declare(strict_types=1);

namespace SugarCraft\Core\Util;

use SugarCraft\Core\Lang;

/**
 * Atomic lock+tmp+rename JSON store; consolidates the durable-state save
 * pattern hand-rolled across candy-minesweeper, sugar-quickpick, sugar-metrics,
 * candy-git and 5+ other libs (each with subtly different locking /
 * cleanup / decode-guard behaviour).
 *
 * The persist contract has two halves. Readers: we write to a sibling temp
 * file in the SAME directory (rename is only atomic within one filesystem)
 * and rename it over the target — the rename swaps the directory entry in a
 * single syscall, so a reader sees either the old or the new file, never a
 * torn one. Writers: an exclusive flock on a stable sidecar,
 * `<dirname>/.<basename>.lock`, serialises the whole write+rename critical
 * section, so two processes cannot interleave temp-publishes and lose one
 * update to a stale rename. The sidecar is created on demand and never
 * deleted — unlinking a lock races a writer blocked on the old inode.
 *
 * Optional base-dir confinement guards callers that build the path from
 * untrusted components: the resolved target must stay inside $baseDir, and a
 * symlink at the final component pointing outside is rejected.
 *
 * {@see withPermissions()} is the second, independent axis: who may READ the
 * published state. Without it the file lands on whatever the process umask
 * happens to allow, so a caller storing tokens has to re-roll the
 * umask/chmod dance per library (phlix's TokenStore, candy-code's Session) or,
 * more often, forget it.
 */
final class AtomicJsonFile
{
    /**
     * Ceiling of plain permission bits. Setuid/setgid/sticky are out of this
     * class's vocabulary: a durable JSON file has no business carrying them.
     */
    private const MODE_CEILING = 0777;

    /**
     * sc-38: how long withWriteLock() polls for the exclusive sidecar lock
     * before it gives up with the named timeout error. Contentious-but-
     * healthy writers finish in milliseconds; anything still holding after
     * five seconds is wedged, and the caller deserves an answer.
     */
    private const LOCK_TIMEOUT_SECONDS = 5.0;

    /** Poll granularity while the lock is contended, in microseconds. */
    private const LOCK_POLL_MICROS = 20_000;

    private function __construct(
        private readonly string $path,
        private readonly ?int $fileMode = null,
    ) {
    }

    /**
     * Canonical factory. When $baseDir is non-null the target is confined to
     * it (see class docblock); a path escaping $baseDir throws immediately so
     * a caller cannot be tricked into reading/writing outside the sandbox.
     * Confinement is resolved once here — the store then holds the collapsed,
     * proven-safe path.
     *
     * @throws \RuntimeException When $baseDir is set and $path escapes it.
     */
    public static function new(string $path, ?string $baseDir = null): self
    {
        if ($baseDir !== null) {
            $path = self::confine($path, $baseDir);
        }

        return new self($path);
    }

    /**
     * Derive a store that publishes with $mode permission bits, leaving this one
     * alone.
     *
     * The mode lands on the temp inode BEFORE the payload is written and
     * therefore before the rename that publishes it (see {@see write()}), which
     * is the security-critical ordering: rename carries the temp's mode onto the
     * target, so the published path never exists with looser bits than $mode and
     * a replace of an already-loose file tightens it in the same syscall.
     *
     * Unset — the default every existing consumer keeps — means "the umask
     * decides", exactly as before this method existed.
     *
     * Mirrors the 0600 secret-store discipline phlix hand-rolls in
     * `phlix-console-client/src/Config/TokenStore.php::persist()`.
     *
     * @throws \InvalidArgumentException When $mode is not plain permission bits.
     */
    public function withPermissions(int $mode): self
    {
        if ($mode < 0 || $mode > self::MODE_CEILING) {
            throw new \InvalidArgumentException(
                Lang::t('atomic_json.mode_invalid', [
                    'mode' => \sprintf('%o', $mode),
                    'path' => $this->path,
                ]),
            );
        }

        return new self($this->path, $mode);
    }

    /**
     * The permission bits this store publishes with, or null when the umask
     * decides.
     */
    public function permissions(): ?int
    {
        return $this->fileMode;
    }

    /**
     * Absolute (or caller-supplied) path this store persists to.
     */
    public function path(): string
    {
        return $this->path;
    }

    /**
     * Whether the target file currently exists on disk.
     */
    public function exists(): bool
    {
        return is_file($this->path);
    }

    /**
     * Read + decode the stored state.
     *
     * A missing file is the empty state — returns `[]` rather than throwing,
     * so first-run callers need no existence dance. A present-but-corrupt file
     * (malformed JSON, or a non-array top level) throws loudly: silently
     * treating garbage as `[]` would mask real corruption and drop live data
     * on the next write.
     *
     * @return array<mixed>
     *
     * @throws \RuntimeException On read failure or a non-array top level.
     * @throws \JsonException    On malformed JSON.
     */
    public function read(): array
    {
        if (!is_file($this->path)) {
            return [];
        }

        $raw = @file_get_contents($this->path);
        if ($raw === false) {
            throw new \RuntimeException(Lang::t('atomic_json.read_failed', ['path' => $this->path]));
        }

        return Json::decodeArray($raw);
    }

    /**
     * Atomically persist $data.
     *
     * Serialises writers with an exclusive flock on the stable
     * `.<basename>.lock` sidecar beside the target ({@see lockPath()}), writes
     * the payload to a uniquely-named temp file in the target's own directory,
     * flushes (and fsyncs where the runtime offers it) BEFORE publishing, then
     * renames the temp over the target so a concurrent reader sees either the
     * old or the new file, never a torn one. The publish rename is followed by
     * a fail-soft fsync of the DIRECTORY ({@see syncDirectory()}) — the rename
     * itself is a directory entry, and without it power loss can resurrect the
     * old file even after a "successful" write.
     * The parent dir is created 0700 (not 0755): durable state may hold
     * tokens/history and should not be world-readable. On any failure the temp
     * file is removed before the exception propagates; the lock sidecar stays
     * in place by design — deleting a lock is the race this shape avoids.
     *
     * When {@see withPermissions()} set a mode, the temp inode is chmod'ed to it
     * immediately after creation — before a single payload byte is written — so
     * neither the temp nor the published target ever carries looser bits than
     * asked. Nothing is chmod'ed after the rename: the published file IS the
     * temp, mode and all.
     *
     * JSON is encoded pretty-printed with unescaped slashes so the on-disk
     * state stays human-diffable (these files are read in PRs / by operators).
     *
     * @param array<mixed> $data
     *
     * @throws \RuntimeException On any filesystem failure.
     * @throws \JsonException    When $data cannot be JSON-encoded.
     */
    public function write(array $data): void
    {
        $this->ensureDirectory(\dirname($this->path));

        $payload = $this->encode($data);

        $this->withWriteLock(function () use ($payload): void {
            $this->publish($payload);
        });
    }

    /**
     * Read-modify-write under ONE exclusive lock: the closure's decision is
     * made on state read while the lock is held, so a concurrent writer's
     * update cannot be lost between a caller's read and its write (the
     * hand-rolled `read(); ...; write()` pair locks only the write half).
     *
     * `$change` receives the current decoded state (`[]` when the file is
     * missing) and returns the next state, or null to write nothing — the
     * file is then left untouched and mutate() returns null. A non-null
     * result is published exactly as {@see write()} would (temp + fsync +
     * rename, permissions, directory sync) and returned.
     *
     * `$normalise`, when given, replaces the strict decode: it receives the
     * raw `json_decode()` value (null for a missing, empty or malformed file)
     * and answers the array `$change` sees. That lets a caller that must
     * tolerate hand-edited garbage (a card store) coerce it, where the default
     * is {@see read()}'s loud throw on a corrupt file — silently treating
     * garbage as `[]` would drop live data on the next write.
     *
     * @param \Closure(array<mixed>): (array<mixed>|null) $change
     * @param \Closure(mixed): array<mixed>|null          $normalise
     *
     * @return array<mixed>|null The published state, or null when $change declined.
     *
     * @throws \RuntimeException On any filesystem failure or a corrupt file with no $normalise.
     * @throws \JsonException    On malformed JSON with no $normalise, or an unencodable result.
     */
    public function mutate(\Closure $change, ?\Closure $normalise = null): ?array
    {
        $this->ensureDirectory(\dirname($this->path));

        $next = null;
        $this->withWriteLock(function () use ($change, $normalise, &$next): void {
            $current = $this->readUnderLock($normalise);
            $decided = $change($current);
            if ($decided === null) {
                return;
            }
            $this->publish($this->encode($decided));
            $next = $decided;
        });

        return $next;
    }

    /**
     * @param \Closure(mixed): array<mixed>|null $normalise
     *
     * @return array<mixed>
     */
    private function readUnderLock(?\Closure $normalise): array
    {
        if ($normalise === null) {
            return $this->read();
        }

        $raw = is_file($this->path) ? @file_get_contents($this->path) : false;
        $decoded = $raw === false || $raw === '' ? null : json_decode($raw, true);

        return $normalise($decoded);
    }

    /**
     * @param array<mixed> $data
     *
     * @throws \JsonException
     */
    private function encode(array $data): string
    {
        return json_encode(
            $data,
            JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES,
        );
    }

    /**
     * Run $critical holding the exclusive sidecar lock; released on every
     * exit path. The lock rides a STABLE inode (see {@see lockPath()}): the
     * temp file carries a fresh random name per write, so an flock() on it
     * would be a lock nobody else ever takes. 'cb' creates the sidecar once;
     * it holds no payload, so it is 0600 regardless of the published file's
     * mode (chmod is best-effort: an existing sidecar's bits are not ours to
     * police, and failing here would fail a write over a metadata nicety).
     *
     * sc-38: acquisition is BOUNDED. A bare flock(LOCK_EX) waits forever —
     * a wedged co-operator (a crashed holder is fine, the kernel releases,
     * but a live process stuck INSIDE its critical section is not) froze
     * the whole program with it. LOCK_EX|LOCK_NB polled to a deadline turns
     * that freeze into the named timeout error below. A flock failure that
     * is NOT contention (would-block false: EBADF/EINTR-class real errors)
     * is reported immediately with the OS reason instead — a wedged peer
     * and a broken fd are different diagnoses for the reader.
     */
    private function withWriteLock(\Closure $critical): void
    {
        $lockPath = $this->lockPath();
        $lockHandle = @fopen($lockPath, 'cb');
        if ($lockHandle === false) {
            throw new \RuntimeException(Lang::t('atomic_json.lock_open_failed', ['path' => $lockPath]));
        }
        @chmod($lockPath, 0600);

        try {
            $acquired = false;
            $deadline = \microtime(true) + self::LOCK_TIMEOUT_SECONDS;
            do {
                $wouldBlock = false;
                if (@flock($lockHandle, \LOCK_EX | \LOCK_NB, $wouldBlock)) {
                    $acquired = true;
                    break;
                }
                if (!$wouldBlock) {
                    // Not contention: a real flock error (EBADF/EINTR class).
                    // Report the OS reason immediately — do not mask a broken
                    // fd behind a timeout message the reader cannot act on.
                    $error = \error_get_last();
                    throw new \RuntimeException(Lang::t('atomic_json.lock_failed', [
                        'path'   => $lockPath,
                        'reason' => $error['message'] ?? 'unknown flock error',
                    ]));
                }
                \usleep(self::LOCK_POLL_MICROS);
            } while (\microtime(true) < $deadline);

            if (!$acquired) {
                throw new \RuntimeException(Lang::t('atomic_json.lock_timeout', [
                    'path'    => $lockPath,
                    'seconds' => self::LOCK_TIMEOUT_SECONDS,
                ]));
            }
            $critical();
        } finally {
            // Released only after the publish: a writer that grabbed the lock
            // second must rename on top of the first one's settled file.
            $this->releaseWriteLock($lockHandle);
        }
    }

    /**
     * Temp + flush + fsync + rename + directory sync of $payload. The caller
     * holds the write lock. The temp is removed on any failure.
     */
    private function publish(string $payload): void
    {
        $dir = \dirname($this->path);
        $tmp = $dir . \DIRECTORY_SEPARATOR . '.' . basename($this->path) . '.tmp.' . bin2hex(random_bytes(8));

        $handle = null;

        try {
            $handle = @fopen($tmp, 'wb');
            if ($handle === false) {
                throw new \RuntimeException(Lang::t('atomic_json.temp_open_failed', ['path' => $tmp]));
            }

            $this->applyPermissions($tmp);

            if (fwrite($handle, $payload) === false) {
                throw new \RuntimeException(Lang::t('atomic_json.temp_write_failed', ['path' => $tmp]));
            }

            if (!fflush($handle)) {
                throw new \RuntimeException(Lang::t('atomic_json.temp_flush_failed', ['path' => $tmp]));
            }

            // Durability before publish: fflush() alone leaves payload bytes
            // in the page cache while the rename can already be committed —
            // power loss then shows up as a truncated JSON under an "atomic"
            // name. fsync() exists since PHP 8.1; where it is absent or
            // refused (some networked filesystems) the write still succeeds:
            // durability is best-effort, the published bytes' correctness is
            // what the rename contract guarantees.
            if (\function_exists('fsync')) {
                @fsync($handle);
            }

            fclose($handle);
            $handle = null;

            // @-silenced like every other syscall here: the RuntimeException
            // below is the single loud failure. A bare rename() ALSO prints a
            // raw PHP warning, double-reporting on stderr — and under this
            // lib's failOnWarning="true" it would redden any test that
            // exercises the publish-failure path. The structural pin in
            // AtomicJsonFileTest matches the call by substring, so the '@'
            // prefix keeps it green.
            if (!@rename($tmp, $this->path) && !PublishRename::retry($tmp, $this->path)) {
                throw new \RuntimeException(Lang::t('atomic_json.rename_failed', ['path' => $this->path]));
            }

            // The rename is a mutation of the DIRECTORY, not of either file:
            // fsyncing only the payload temp (above) leaves the published
            // entry itself unflushed, so a crash can resurrect the old file
            // through a rename that reported success. Fail-soft by the same
            // law as the payload fsync — platforms that refuse to open() a
            // directory (Windows) or fsync one (some FUSE/network mounts)
            // keep their writes; they just keep them less durable.
            $this->syncDirectory($dir);
        } catch (\Throwable $e) {
            if (\is_resource($handle)) {
                fclose($handle);
            }
            if (is_file($tmp)) {
                @unlink($tmp);
            }
            throw $e;
        }
    }

    /**
     * The writer-mutual-exclusion inode for this store: a hidden dot-file
     * beside the target, created on demand, never deleted (unlinking a lock
     * races waiters blocked on the old inode into a new one).
     */
    private function lockPath(): string
    {
        return \dirname($this->path) . \DIRECTORY_SEPARATOR . '.' . basename($this->path) . '.lock';
    }

    /**
     * fsync the directory holding the published file, so the rename's
     * directory entry itself reaches stable storage. Best-effort on every
     * axis: an unopenable dir (non-POSIX) and a refused fsync (networked /
     * FUSE mounts) both pass silently — the write contract is atomicity,
     * and this call only upgrades durability where the platform supports it.
     */
    private function syncDirectory(string $dir): void
    {
        $handle = @fopen($dir, 'rb');
        if ($handle === false) {
            return;
        }
        if (\function_exists('fsync')) {
            @fsync($handle);
        }
        fclose($handle);
    }

    /**
     * @param resource|null $lockHandle A handle already closed by an
     *        earlier release (the \ClosedResource stub on PHP 8.4+, a
     *        dead resource before it) fails the same is_resource arm,
     *        which is why the guard below is defensive.
     */
    private function releaseWriteLock($lockHandle): void
    {
        if (\is_resource($lockHandle)) {
            flock($lockHandle, \LOCK_UN);
            fclose($lockHandle);
        }
    }

    /**
     * Create the parent directory when missing; never touch one that exists.
     *
     * The default mode is 0700 — durable state may hold tokens or history and
     * should not be world-readable. A caller who asked for a wider FILE mode
     * gets a directory that can actually be traversed by the same audience
     * ({@see directoryMode()}), re-asserted with chmod because mkdir's mode is
     * filtered by the process umask. That re-assertion runs only on a directory
     * THIS call created: re-permissioning a directory someone else made is not
     * this class's business, and a caller wanting a pre-existing shared dir
     * group-readable sets it up themselves.
     */
    private function ensureDirectory(string $dir): void
    {
        if (is_dir($dir)) {
            return;
        }

        // Race-safe: mkdir may fail because a concurrent writer just made it.
        $created = @mkdir($dir, $this->directoryMode(), true);
        if (!$created && !is_dir($dir)) {
            throw new \RuntimeException(Lang::t('atomic_json.dir_create_failed', ['dir' => $dir]));
        }

        if (!$created || $this->fileMode === null) {
            return;
        }

        $mode = $this->directoryMode();
        if (!@chmod($dir, $mode)) {
            throw new \RuntimeException(Lang::t('atomic_json.dir_mode_failed', [
                'mode' => \sprintf('%04o', $mode),
                'dir'  => $dir,
            ]));
        }
    }

    /**
     * Settle the requested permission bits on the temp inode.
     *
     * Runs before the payload is written and long before the publish rename, so
     * the secret bytes never sit in an inode the caller did not authorize. This
     * is a no-op when no mode was requested, which keeps every pre-existing
     * consumer's on-disk bits umask-derived, byte for byte.
     *
     * @throws \RuntimeException When the mode cannot be applied — a caller who
     *                           asked for 0600 and did not get it must learn
     *                           now, not after the file ships world-open.
     */
    private function applyPermissions(string $tmp): void
    {
        if ($this->fileMode === null) {
            return;
        }

        if (!@chmod($tmp, $this->fileMode)) {
            throw new \RuntimeException(Lang::t('atomic_json.temp_mode_failed', [
                'mode' => \sprintf('%04o', $this->fileMode),
                'tmp'  => $tmp,
            ]));
        }
    }

    /**
     * Directory bits matching the current file mode: every read class also gets
     * its execute bit, because a directory nobody can traverse is no directory
     * at all (0600 → 0700, 0640 → 0750, 0644 → 0755).
     */
    private function directoryMode(): int
    {
        if ($this->fileMode === null) {
            return 0700;
        }

        $mode = $this->fileMode;
        if (($mode & 0400) !== 0) {
            $mode |= 0100;
        }
        if (($mode & 0040) !== 0) {
            $mode |= 0010;
        }
        if (($mode & 0004) !== 0) {
            $mode |= 0001;
        }

        return $mode;
    }

    /**
     * Ensure $path resolves inside $baseDir.
     *
     * The target file itself may not exist yet, so we cannot realpath() it
     * directly. Instead we realpath the PARENT dir (which must exist — the
     * escape vector is a `..` or symlinked parent) and confirm it stays under
     * the resolved base. Parent-realpath ALONE is insufficient: an attacker
     * can pre-plant a symlink AT the final component pointing outside the
     * base, so we additionally reject a symlinked final component whose target
     * escapes. (Lesson carried from the Sanitize path-confinement hardening.)
     *
     * @throws \RuntimeException When $baseDir cannot be resolved or $path escapes it.
     */
    private static function confine(string $path, string $baseDir): string
    {
        $realBase = realpath($baseDir);
        if ($realBase === false) {
            throw new \RuntimeException(Lang::t('atomic_json.base_missing', ['dir' => $baseDir]));
        }
        $realBase = rtrim($realBase, \DIRECTORY_SEPARATOR);

        $parent = \dirname($path);
        $realParent = realpath($parent);
        if ($realParent === false) {
            // Parent must already exist to be confined; a not-yet-created
            // parent cannot be proven inside the base.
            throw new \RuntimeException(Lang::t('atomic_json.parent_missing', ['dir' => $parent]));
        }

        $prefix = $realBase . \DIRECTORY_SEPARATOR;
        if ($realParent !== $realBase && !str_starts_with($realParent . \DIRECTORY_SEPARATOR, $prefix)) {
            throw new \RuntimeException(Lang::t('atomic_json.path_escapes_base', ['path' => $path]));
        }

        // Re-anchor to the resolved parent so downstream ops act on the real,
        // symlink-collapsed directory rather than the caller's `..`-laden path.
        $resolved = $realParent . \DIRECTORY_SEPARATOR . basename($path);

        // A pre-planted symlink at the final component can still point out of
        // the base even though its parent is confined — reject that.
        if (is_link($resolved)) {
            $linkReal = realpath($resolved);
            if ($linkReal === false) {
                throw new \RuntimeException(Lang::t('atomic_json.symlink_dangling', ['path' => $resolved]));
            }
            if ($linkReal !== $realBase && !str_starts_with($linkReal . \DIRECTORY_SEPARATOR, $prefix)) {
                throw new \RuntimeException(Lang::t('atomic_json.symlink_escapes_base', ['path' => $resolved]));
            }
        }

        return $resolved;
    }
}
