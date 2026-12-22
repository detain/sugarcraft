<?php

declare(strict_types=1);

namespace SugarCraft\Kv;

use SugarCraft\Kv\Support\Ttl;
use SugarCraft\Kv\Support\ValueCipher;

/**
 * SQLite-backed store for one named database.
 *
 * Each database maps to a single SQLite file so that databases can be
 * independently backed up, deleted, or shared without touching others.
 *
 * Schema:
 *   CREATE TABLE IF NOT EXISTS entries (
 *     key         TEXT PRIMARY KEY,
 *     value       TEXT NOT NULL,
 *     binary      INTEGER NOT NULL DEFAULT 0,
 *     created     TEXT NOT NULL,
 *     modified    TEXT NOT NULL,
 *     expires_at  INTEGER   -- epoch seconds, NULL = never
 *   );
 *
 * created/modified stay human-readable ISO-8601 (DATE_ATOM) strings;
 * expiry comparison alone is numeric, because offset-bearing strings
 * compare lexicographically, NOT by instant — a '+02:00' stamp read on
 * a '-05:00' box expired early or late depending on the local clock
 * text. Legacy DBs whose expires_at column holds DATE_ATOM strings are
 * converted once on open (see migrateExpiryColumn), and any db whose
 * column still carries TEXT affinity — the ALTER-add lineage, which
 * gives one logical column two physical schemas — is rebuilt to the
 * canonical INTEGER column once as well (see rebuildForIntegerAffinity).
 * Affinity is what makes the comparison laws self-enforcing: SQLite
 * coerces digit-like writes to numeric storage, so no reader needs the
 * old CAST bridge and `expires_at` can carry a partial index.
 *
 * The database file is a secrets store: it is chmod'ed to 0600 on open,
 * tightening any pre-existing world/group-readable file in place.
 *
 * When a ValueCipher is attached the value column additionally rides the
 * KVENC2: envelope at rest (Support\ValueCipher; the retired KVENC1: frame
 * is dual-read): sealing happens at the single set() writer, and on an
 * encrypted store every row carrying the
 * envelope shape on read is opened — or refused loudly on an authentication
 * failure — before callers ever see it. A store WITHOUT a cipher never
 * interprets the shape: envelope-shaped bytes are plaintext there and read
 * back byte-identical.
 */
final class Database
{
    /**
     * Schema stamp persisted in `PRAGMA user_version`. The stamp
     * records which one-time migrations this file has paid: opens at the
     * current version skip every detection scan, so a completed migration
     * never turns into a forever-repeating O(rows) heuristic walk. Future
     * schema changes append a numbered step and raise this ceiling.
     *   1 — expiry VALUE normalisation (legacy DATE_ATOM cells → epoch)
     *   2 — expiry AFFINITY rebuild (TEXT-affinity ALTER lineage → INTEGER)
     */
    public const SCHEMA_VERSION = 2;

    private \SQLite3 $db;
    private string $name;
    private bool $closed = false;
    private bool $inTransaction = false;
    private ?ValueCipher $cipher;
    private bool $readOnly = false;

    /**
     * @param bool $create When false the file MUST already exist: opening a
     *     missing database throws instead of silently creating an empty one.
     *     Read paths pass false so a typo'd "@dbname" cannot litter the data
     *     directory; only writes create.
     * @param bool $readOnly Open the pure-read door (candy-kv-STEP-56, owner
     *     ruling C2): SQLITE3_OPEN_READONLY, no migration dispatch, and no
     *     chmod of the database file. Requires $create false. A file whose
     *     on-disk shape still requires migrating refuses with
     *     {@see MigrationRequiredException} so the caller can fall back to
     *     the read-write door instead of being half-served.
     */
    public function __construct(string $path, string $name, bool $create = true, ?ValueCipher $cipher = null, bool $readOnly = false)
    {
        if ($readOnly && $create) {
            throw new \InvalidArgumentException(
                'A read-only database open cannot also create the file: pass create: false or drop readOnly.'
            );
        }
        $this->cipher = $cipher;
        $this->readOnly = $readOnly;
        // A secrets path must be the file itself, never a pointer at
        // someone else's file: SQLite follows symlinks happily, so a
        // planted link at a database path would redirect every write —
        // and every tightening below — to its target.
        if (\is_link($path)) {
            throw new \RuntimeException(
                \sprintf('Refusing to use symlinked key-value store file: %s', $path)
            );
        }
        $flags = $readOnly
            ? \SQLITE3_OPEN_READONLY
            : \SQLITE3_OPEN_READWRITE | ($create ? \SQLITE3_OPEN_CREATE : 0);
        try {
            $this->db = new \SQLite3($path, $flags);
        } catch (\Exception $e) {
            // The SQLite3 constructor reports open failures as bare
            // Exception (SQLite3Exception only arrives once exceptions are
            // enabled for statements). A read on a missing/typo'd database
            // gets a domain sentence, not SQLite's raw wording.
            throw new \RuntimeException(
                "Cannot open the key-value database '{$name}': {$e->getMessage()}",
                0,
                $e
            );
        }
        // Diagnostics surface as SQLite3Exception at the failing call, not as
        // a false return that detonates later as a null-pointer TypeError.
        $this->db->enableExceptions(true);
        $this->db->busyTimeout(5000);
        $this->name = $name;
        if ($readOnly) {
            // The read door never touches the database file's mode: the
            // chmod sweep IS a write, and the operator's whole claim is
            // that this process may not modify the vault. initReadOnly()
            // proves the shape answers the current schema, then tightens
            // only the sidecars SQLite minted for this connection.
            $this->initReadOnly($path);
            return;
        }
        // Tighten BEFORE the first write. init() migrates legacy schemas
        // — migrateExpiryColumn UPDATEs every row that carries an expiry —
        // so a legacy 0644 database would otherwise stay world-readable
        // through the very act that was supposed to fix it.
        \clearstatcache(true, $path);
        $this->secureFilePermissions($path);
        $this->init();
        // The journal_mode = WAL switch mints -wal/-shm sidecars at the
        // process umask; a second sweep so those land 0600 as well.
        \clearstatcache(true, $path);
        $this->secureFilePermissions($path);
    }

    /**
     * Tighten the database file (and WAL sidecars, if present) to 0600.
     *
     * SQLite creates files with the process umask, which is commonly 022
     * — leaving stored tokens world-readable. A file we cannot tighten
     * is refused loudly rather than silently exposed.
     *
     * The tight test is the FULL permission word, not just the group and
     * other bits: 0o4600 reads "no 0o077 leak" yet carries setuid, and a
     * secrets file is never allowed to grow privilege bits. A
     * sidecar that is a symlink is refused outright — tightening through
     * it would chmod someone else's file.
     */
    private function secureFilePermissions(string $path): void
    {
        foreach ([$path, $path . '-wal', $path . '-shm'] as $file) {
            if (\is_link($file)) {
                throw new \RuntimeException(
                    \sprintf('Refusing to use symlinked key-value store file: %s', $file)
                );
            }
            if (!\is_file($file)) {
                continue;
            }
            \clearstatcache(true, $file);
            $perms = @\fileperms($file);
            if ($perms !== false && ($perms & 0o7777) === 0o600) {
                continue;
            }
            if (!@\chmod($file, 0o600)) {
                throw new \RuntimeException(
                    \sprintf('Cannot set 0600 permissions on key-value store file: %s', $file)
                );
            }
        }
    }

    /**
     * Validate the read door's shape claim, then carry only the
     * connection-local pragmas the read verbs need.
     *
     * Why a refusal instead of a repair: every write init() performs —
     * CREATE TABLE, the expiry migrations, the WAL switch, the partial
     * index — mutates a vault this door exists not to touch. A file that
     * still needs them cannot be served here at all: the current read SQL
     * against a pre-column database is "no such column", and a
     * TEXT-affinity expiry read through the numeric `>= :now` predicate is
     * the lexicographic lie rebuildForIntegerAffinity() exists to retire.
     * So the shape is checked from metadata only (sqlite_master, PRAGMA
     * user_version, pragma_table_info — no row walk), and anything below
     * the bar refuses with MigrationRequiredException: the caller's
     * auto-correct re-opens through the write door, which pays the
     * migration exactly as it always did.
     */
    private function initReadOnly(string $path): void
    {
        try {
            $present = (bool) $this->db->querySingle(
                "SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = 'entries'"
            );
            $version = $present ? $this->schemaVersion() : -1;
            $expiryType = $present && $version >= self::SCHEMA_VERSION
                ? $this->db->querySingle("SELECT type FROM pragma_table_info('entries') WHERE name = 'expires_at'")
                : null;
        } catch (\Throwable $e) {
            // A WAL database whose sidecars the mount forbids detonates
            // here, on the connection's first page read. The domain
            // sentence mirrors the open-failure wrapper: the operator
            // needs "cannot read", not SQLite's bare wording.
            $this->db->close();
            throw new \RuntimeException(
                "Cannot read the key-value database '{$this->name}': {$e->getMessage()}",
                0,
                $e
            );
        }
        if (!$present || $version < self::SCHEMA_VERSION || \strcasecmp((string) $expiryType, 'INTEGER') !== 0) {
            $this->db->close();
            throw new MigrationRequiredException(\sprintf(
                "Database '%s' predates the current schema: reading it requires the one-time migration this read-only door never performs.",
                $this->name
            ));
        }
        // Connection-local pragmas only — neither writes the file. The
        // pattern law must match init()'s or a glob through the read door
        // would fold case where the same verb through the write door does
        // not; the cache cap is the same per-connection ceiling.
        $this->db->exec('PRAGMA case_sensitive_like = ON');
        $this->db->exec('PRAGMA cache_size = -64000');
        // A read connection cannot checkpoint, so the -wal/-shm SQLite
        // minted for it stay behind; they carry value bytes and must not
        // sit at the process umask.
        \clearstatcache(true, $path);
        $this->tightenSidecarsQuietly($path);
    }

    /**
     * Best-effort 0600 on the WAL sidecars — never on the database file.
     *
     * The loud law stays where the write is: the write door refuses an
     * un-tightenable file (secureFilePermissions). On the read door a
     * failed chmod must not brick the read it guards — the residue it
     * could not tighten was planted by someone else, and refusing would
     * put the operator back to no read at all, the defect this door
     * exists to close. A symlinked sidecar still refuses outright:
     * that is the planted-pointer gate, not a tightening.
     */
    private function tightenSidecarsQuietly(string $path): void
    {
        foreach ([$path . '-wal', $path . '-shm'] as $sidecar) {
            if (\is_link($sidecar)) {
                throw new \RuntimeException(
                    \sprintf('Refusing to use symlinked key-value store file: %s', $sidecar)
                );
            }
            if (!\is_file($sidecar)) {
                continue;
            }
            \clearstatcache(true, $sidecar);
            $perms = @\fileperms($sidecar);
            if ($perms !== false && ($perms & 0o7777) === 0o600) {
                continue;
            }
            @\chmod($sidecar, 0o600);
        }
    }

    private function init(): void
    {
        // Does the table exist BEFORE this open? Fresh creates pay schema
        // construction only — never the legacy detection scans.
        $wasPresent = (bool) $this->db->querySingle(
            "SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = 'entries'"
        );

        $this->db->exec('
            CREATE TABLE IF NOT EXISTS entries (
                key         TEXT PRIMARY KEY,
                value       TEXT NOT NULL,
                binary      INTEGER NOT NULL DEFAULT 0,
                created     TEXT NOT NULL,
                modified    TEXT NOT NULL,
                expires_at  INTEGER
            )
        ');

        if (!$wasPresent) {
            // Born current: stamp immediately, no migration work exists.
            $this->db->exec('PRAGMA user_version = ' . self::SCHEMA_VERSION);
        } elseif ($this->schemaVersion() < self::SCHEMA_VERSION) {
            // Legacy lineage (pre-versioning databases arrive unstamped;
            // version-1 files paid the value normalisation but still carry
            // the ALTER-add TEXT affinity). Both steps are idempotent, so
            // paying them in one pass is safe at any stamp below the top.
            // Migrate legacy schema (no expires_at column) first.
            $result = $this->db->query('PRAGMA table_info(entries)');
            $columns = [];
            while ($row = $result->fetchArray(\SQLITE3_ASSOC)) {
                $columns[] = $row['name'];
            }
            if (!\in_array('expires_at', $columns, true)) {
                // The historical spelling of the ALTER-add (TEXT): matched
                // against the real legacy files, then normalised on the
                // rebuild below — future majors delete this TEXT branch
                // entirely.
                $this->db->exec('ALTER TABLE entries ADD COLUMN expires_at TEXT');
            }
            $this->migrateExpiryColumn();
            $this->rebuildForIntegerAffinity();
            // Stamp after the commits: a crash between the two costs one
            // idempotent rescan, never a skipped step.
            $this->db->exec('PRAGMA user_version = ' . self::SCHEMA_VERSION);
        }

        $this->db->exec('PRAGMA journal_mode = WAL');
        // Partial index on the expiry column: every liveness
        // predicate is now a bare comparison against numeric storage (the
        // affinity rebuild retired the CAST bridge that made every TTL
        // walk unindexable), so prune's `IS NOT NULL AND < :now` arm
        // seeks directly. The `expires_at IS NOT NULL` qualifier keeps the
        // index off the forever rows — the majority in a personal vault —
        // so it stays small. IF NOT EXISTS: opens pay the build once.
        $this->db->exec(
            'CREATE INDEX IF NOT EXISTS entries_expires ON entries (expires_at) WHERE expires_at IS NOT NULL'
        );
        // 64,000 KiB (62.5 MiB) page-cache cap per connection (negative spelling is KiB):
        // list/glob/pattern walks on large stores reread the same pages, and
        // the cap lets them land in cache instead of disk. It is a ceiling,
        // not an allocation — a small store never grows past its working set.
        $this->db->exec('PRAGMA cache_size = -64000');
        // No PRAGMA synchronous = NORMAL: the WAL companion is declined. This
        // is a secrets store with per-command write cadence — at that rate the
        // speed win is worth nothing, while the power-loss window that can
        // drop the newest commits is.
        // Pattern operations must share the case-sensitive semantics of the
        // exact ones: default LIKE folds case, so list/delete 'Abc-*' would
        // sweep keys that get('Abc-1') reads and delete('Abc-1') misses.
        $this->db->exec('PRAGMA case_sensitive_like = ON');
        // No PRAGMA foreign_keys: the schema has zero foreign keys, the
        // pragma would be dead configuration implying a relation that exists
        // nowhere.
    }

    /**
     * Current schema stamp of the open file (`PRAGMA user_version`).
     */
    private function schemaVersion(): int
    {
        return (int) $this->db->querySingle('PRAGMA user_version');
    }

    /**
     * Convert legacy offset-string expiries to epoch seconds exactly once.
     *
     * Legacy databases stored expires_at as a DATE_ATOM string; SQLite's
     * dynamic typing means the column may hold a mix. Rows whose text is
     * not already canonical integer spelling are parsed and rewritten —
     * an integer in fresh INTEGER-affinity columns, numeric text in legacy
     * TEXT-affinity columns (SQLite column affinity), which the affinity
     * rebuild immediately below then converts to numeric storage as part
     * of the same open.
     *
     * The whole pass runs inside one `BEGIN IMMEDIATE`: the snapshot is
     * taken AFTER the write lock, so no concurrent commit can
     * land between reading and rewriting a cell, and every per-row rewrite
     * additionally carries the value it was read with as a compare-
     * and-set guard (an optimistic belt: a row that changed under us is
     * skipped, never clobbered). A failure to take the lock surfaces as
     * the library's domain sentence, not a bare SQLite3Exception.
     *
     * Unparseable garbage no longer bricks the vault at open:
     * signed-digit text — the shape `Entry::parseExpiry` already accepts
     * — converts to that epoch, and genuine garbage is quarantined to the
     * epoch-0 (definitively expired) cell with a loud sanitized stderr
     * warning. Quarantine deliberately does NOT mean NULL: a NULL expiry
     * would launder a cell that today reads dead into a forever entry —
     * the same laundering the export boundary law refuses. The
     * row stays on disk, reads as expired, and clears through prune.
     */
    private function migrateExpiryColumn(): void
    {
        try {
            $this->db->exec('BEGIN IMMEDIATE');
        } catch (\Throwable $e) {
            throw new \RuntimeException(
                \sprintf("Cannot start the expiry migration for database '%s': %s", $this->name, $e->getMessage()),
                0,
                $e
            );
        }

        try {
            foreach ($this->collectLegacyExpiryRows() as [$key, $raw]) {
                $this->rewriteLegacyExpiryRow($key, (string) $raw);
            }
            $this->db->exec('COMMIT');
        } catch (\Throwable $e) {
            // The original failure is the reportable one; a ROLLBACK that
            // itself fails (connection already dead) must not mask it.
            try {
                $this->db->exec('ROLLBACK');
            } catch (\Throwable) {
            }
            throw $e;
        }
    }

    /**
     * Snapshot the cells that still carry non-epoch text expiries.
     *
     * The scan predicate is CAST-identity: a text cell already spelling
     * its own canonical integer (unsigned OR signed digits — the negative
     * shape parseExpiry reads as a true past epoch) needs no rewrite and
     * must not re-enter the loop forever. Anything else — DATE_ATOM text,
     * zero-padded digits, garbage — is collected. Runs inside the
     * migration transaction; never call it unlocked.
     *
     * @return list<array{0: string, 1: string|null}>
     */
    private function collectLegacyExpiryRows(): array
    {
        $select = $this->db->prepare(
            "SELECT key, expires_at FROM entries
             WHERE typeof(expires_at) = 'text'
               AND expires_at <> CAST(CAST(expires_at AS INTEGER) AS TEXT)"
        );
        $rows = $select->execute();
        $pending = [];
        while ($row = $rows->fetchArray(\SQLITE3_ASSOC)) {
            $pending[] = [$row['key'], $row['expires_at']];
        }
        $select->close();

        return $pending;
    }

    /**
     * Rewrite one snapshotted legacy expiry cell, CAS-guarded.
     *
     * @return bool false when the cell changed under the snapshot (the
     *     concurrent commit wins — the rewrite is skipped, not faked).
     */
    private function rewriteLegacyExpiryRow(string $key, string $raw): bool
    {
        $update = $this->db->prepare(
            'UPDATE entries SET expires_at = :epoch
             WHERE key = :key AND expires_at = :raw'
        );
        $update->bindValue(':key', $key, \SQLITE3_TEXT);
        $update->bindValue(':raw', $raw, \SQLITE3_TEXT);

        if ($raw === '') {
            // An empty-string expiry means "never"; normalise to NULL
            // (new DateTimeImmutable('') would silently mean "now").
            $update->bindValue(':epoch', null, \SQLITE3_NULL);
            $update->execute();
            $changed = $this->db->changes() > 0;
            $update->close();

            return $changed;
        }

        if (\preg_match('/^-?[0-9]+$/', $raw) === 1) {
            // Signed or zero-padded digit text: mirror parseExpiry and
            // store the epoch it already means ((int) spelling).
            $update->bindValue(':epoch', (int) $raw, \SQLITE3_INTEGER);
            $update->execute();
            $changed = $this->db->changes() > 0;
            $update->close();

            return $changed;
        }

        try {
            $instant = new \DateTimeImmutable($raw);
        } catch (\Exception) {
            // Quarantine: dead-epoch stamp + loud warning instead
            // of bricking every future open of the whole database.
            $update->bindValue(':epoch', 0, \SQLITE3_INTEGER);
            $update->execute();
            $changed = $this->db->changes() > 0;
            $update->close();
            \fwrite(
                \STDERR,
                \sprintf(
                    "%s\n",
                    Store::sanitizeForTty(\sprintf(
                        "candy-kv: key '%s' carries an unreadable expiry '%s'; quarantined it as expired — run `prune` to drop it or set a new expiry to keep it.",
                        $key,
                        $raw,
                    ))
                )
            );

            return $changed;
        }

        $update->bindValue(':epoch', $instant->getTimestamp(), \SQLITE3_INTEGER);
        $update->execute();
        $changed = $this->db->changes() > 0;
        $update->close();

        return $changed;
    }

    /**
     * Give the expiry column its canonical INTEGER affinity exactly once.
     *
     * Two physical schemas served one logical column: databases
     * created current arrived with `expires_at INTEGER`, while every
     * pre-column database got the ALTER-add's TEXT affinity forever. The
     * divergence forced a CAST bridge onto every TTL predicate — and a
     * CAST predicate can never be served by an index, so all list/count/
     * prune walks were permanent full scans. SQLite's write-time
     * affinity conversion is the enforcement no bridge can match: under
     * INTEGER affinity, digit-like writes land numeric no matter who
     * wrote them.
     *
     * The rebuild is a classic create-copy-swap inside ONE `BEGIN
     * IMMEDIATE`: a mid-flight failure rolls back to the untouched
     * original, and because the schema stamp is only raised after this
     * method commits, a crash costs one idempotent redo, never a skipped
     * step. The copy casts values that the value normalisation above has
     * already reduced to NULL or canonical epoch text — CAST is exact on
     * both shapes. No-op when the column already carries INTEGER affinity
     * (fresh lineage, or a file that already paid this step).
     */
    private function rebuildForIntegerAffinity(): void
    {
        $type = $this->db->querySingle(
            "SELECT type FROM pragma_table_info('entries') WHERE name = 'expires_at'"
        );
        if (\strcasecmp((string) $type, 'INTEGER') === 0) {
            return;
        }

        try {
            $this->db->exec('BEGIN IMMEDIATE');
        } catch (\Throwable $e) {
            throw new \RuntimeException(
                \sprintf("Cannot start the affinity rebuild for database '%s': %s", $this->name, $e->getMessage()),
                0,
                $e
            );
        }

        try {
            $this->db->exec('
                CREATE TABLE entries_migrated (
                    key         TEXT PRIMARY KEY,
                    value       TEXT NOT NULL,
                    binary      INTEGER NOT NULL DEFAULT 0,
                    created     TEXT NOT NULL,
                    modified    TEXT NOT NULL,
                    expires_at  INTEGER
                )
            ');
            $this->db->exec('
                INSERT INTO entries_migrated
                    SELECT key, value, binary, created, modified,
                           CAST(expires_at AS INTEGER)
                    FROM entries
            ');
            $this->db->exec('DROP TABLE entries');
            $this->db->exec('ALTER TABLE entries_migrated RENAME TO entries');
            $this->db->exec('COMMIT');
        } catch (\Throwable $e) {
            // The original failure is the reportable one; a ROLLBACK that
            // itself fails (connection already dead) must not mask it.
            try {
                $this->db->exec('ROLLBACK');
            } catch (\Throwable) {
            }
            throw $e;
        }
    }

    /**
     * Get a single entry by key.
     * Returns null if not found or if the entry has expired.
     */
    public function get(string $key): ?Entry
    {
        $stmt = $this->db->prepare(
            'SELECT key, value, binary, created, modified, expires_at
             FROM entries
             WHERE key = :key
               AND (expires_at IS NULL OR expires_at >= :now)'
        );
        $stmt->bindValue(':key', $key, \SQLITE3_TEXT);
        $stmt->bindValue(':now', \time(), \SQLITE3_INTEGER);
        $result = $stmt->execute();

        $row = $result->fetchArray(\SQLITE3_ASSOC);
        $stmt->close();

        return $row ? Entry::fromRow($this->openRow($row)) : null;
    }

    /**
     * Get a single entry by key, bypassing TTL / expiry filter.
     * Returns null if not found.
     */
    public function raw(string $key): ?Entry
    {
        $stmt = $this->db->prepare(
            'SELECT key, value, binary, created, modified, expires_at FROM entries WHERE key = :key'
        );
        $stmt->bindValue(':key', $key, \SQLITE3_TEXT);
        $result = $stmt->execute();

        $row = $result->fetchArray(\SQLITE3_ASSOC);
        $stmt->close();

        return $row ? Entry::fromRow($this->openRow($row)) : null;
    }

    /**
     * Set a value, creating or overwriting the entry.
     *
     * @param string $key    Entry key (unique within this database)
     * @param string $value  Stored value form: raw text when $binary is
     *                       false, already-base64 when true (Store::set
     *                       encodes; this layer stores what it is handed —
     *                       unless a cipher is attached, and then it seals
     *                       what it is handed, see self::seal()).
     * @param bool   $binary Whether the value is base64-encoded binary data
     * @param int|null $ttlSeconds If set, entry expires after this many seconds
     */
    public function set(string $key, string $value, bool $binary = false, ?int $ttlSeconds = null): Entry
    {
        $now = (new \DateTimeImmutable())->format(\DATE_ATOM);

        // Expiry is stored as an absolute epoch integer; created/modified
        // stay DATE_ATOM because they are display metadata only. The DO
        // UPDATE clause deliberately omits `created`: an overwrite refreshes
        // `modified` only, so Entry::$createdAt keeps its documented
        // "first created" meaning. The :created binding lands solely on the
        // INSERT path — reading the bind list without the SET list makes
        // this upsert look like it re-stamps creation time on every write,
        // which it does not.
        // Mirror guard: Store::set already refuses out-of-range
        // TTLs, but Database is a public door too — an embedded consumer
        // reaching it directly must hit the same horizon, not the epoch
        // arithmetic underneath.
        if ($ttlSeconds !== null && !Ttl::inRange($ttlSeconds)) {
            throw new \InvalidArgumentException(\sprintf(
                'TTL must be between 1 and %d seconds, got %d; omit the TTL for a forever entry.',
                Ttl::MAX_SECONDS,
                $ttlSeconds,
            ));
        }
        $expiresAt = null;
        if ($ttlSeconds !== null) {
            $expiresAt = \time() + $ttlSeconds;
            // Belt-and-braces on the overflow math that minted the
            // poison row: with the guard above this cannot fire — if it ever
            // does, the horizon arithmetic broke and the write stops dead.
            \assert($expiresAt <= \PHP_INT_MAX);
        }

        $stmt = $this->db->prepare(
            'INSERT INTO entries (key, value, binary, created, modified, expires_at)
             VALUES (:key, :value, :binary, :created, :modified, :expires_at)
             ON CONFLICT(key) DO UPDATE SET
               value     = excluded.value,
               binary    = excluded.binary,
               modified  = excluded.modified,
               expires_at = excluded.expires_at'
        );
        $value = $this->seal($key, $value, $binary);

        $stmt->bindValue(':key', $key, \SQLITE3_TEXT);
        $stmt->bindValue(':value', $value, \SQLITE3_TEXT);
        $stmt->bindValue(':binary', $binary ? 1 : 0, \SQLITE3_INTEGER);
        $stmt->bindValue(':created', $now, \SQLITE3_TEXT);
        $stmt->bindValue(':modified', $now, \SQLITE3_TEXT);
        $stmt->bindValue(':expires_at', $expiresAt, $expiresAt === null ? \SQLITE3_NULL : \SQLITE3_INTEGER);
        $stmt->execute();
        $stmt->close();

        // Read-back is deliberate: returning a locally built Entry would
        // duplicate the row-parsing contract and could
        // hand the caller a value no reader can ever observe. One extra
        // SELECT keeps writer and reader views provably identical.
        return $this->get($key) ?? throw new \RuntimeException(Lang::t('database.entry_unreadable'));
    }

    /**
     * Delete an entry by key.
     * Returns true if deleted, false if key was not present.
     *
     * Only LIVE rows are deletable by exact key: an expired row is invisible
     * to every reader, so silently removing it under a "Deleted 1" verdict
     * would delete data the operator never agreed exists. Expired residue is
     * {@see self::pruneExpired()}'s job.
     */
    public function delete(string $key): bool
    {
        $stmt = $this->db->prepare(
            'DELETE FROM entries
             WHERE key = :key
               AND (expires_at IS NULL OR expires_at >= :now)'
        );
        $stmt->bindValue(':key', $key, \SQLITE3_TEXT);
        $stmt->bindValue(':now', \time(), \SQLITE3_INTEGER);
        $stmt->execute();
        $changes = $this->db->changes();
        $stmt->close();

        return $changes > 0;
    }

    /**
     * List entries matching an optional glob pattern.
     *
     * @param string|null   $pattern   Glob pattern (* and ? wildcards), or null for all
     * @param bool          $reverse   Sort in reverse (descending) order
     * @param 'all'|'keys'|'values' $mode  What to return per entry
     * @param string        $delimiter Accepted for signature compatibility only —
     *                                 this body never reads it (mode 'all' yields
     *                                 `Entry`; row joining is a renderer-side
     *                                 concern). Slated for v2 removal.
     * @return \Generator<Entry|string> Yields Entry objects, or string keys/values
     */
    public function list(
        ?string $pattern = null,
        bool $reverse = false,
        string $mode = 'all',
        string $delimiter = "\t",
    ): \Generator {
        // The docblock declares 'all'|'keys'|'values'; a typo must fail loud
        // here, not reach the yield match below and silently produce Entry
        // objects for a caller that asked for keys or values.
        if (!\in_array($mode, ['all', 'keys', 'values'], true)) {
            throw new \InvalidArgumentException(\sprintf(
                'Unknown list mode "%s"; expected "all", "keys" or "values".',
                $mode,
            ));
        }

        $order = $reverse ? 'DESC' : 'ASC';

        $now = \time();
        if ($pattern !== null) {
            [$sql, $bindings] = $this->buildGlobQuery($pattern, $order, $now);
        } else {
            $sql = "SELECT key, value, binary, created, modified, expires_at
                    FROM entries
                    WHERE expires_at IS NULL OR expires_at >= :now
                    ORDER BY key {$order}";
            $bindings = [':now' => $now];
        }

        $stmt = $this->db->prepare($sql);
        foreach ($bindings as $k => $v) {
            $stmt->bindValue($k, $v, \is_int($v) ? \SQLITE3_INTEGER : \SQLITE3_TEXT);
        }
        $result = $stmt->execute();

        while ($row = $result->fetchArray(\SQLITE3_ASSOC)) {
            $entry = Entry::fromRow($this->openRow($row));
            yield match ($mode) {
                'keys'   => $entry->key,
                'values' => $entry->rawValue(),
                default  => $entry,
            };
        }
        $stmt->close();
    }

    /**
     * Count entries matching a pattern.
     *
     * @param string|null $pattern Glob pattern, or null for total count.
     */
    public function count(?string $pattern = null): int
    {
        $now = \time();

        if ($pattern === null) {
            // Total count must honour TTL exactly like get()/list()/allKeys():
            // expired rows are dead and must not inflate the total.
            $stmt = $this->db->prepare(
                'SELECT COUNT(*) FROM entries
                 WHERE expires_at IS NULL OR expires_at >= :now'
            );
            $stmt->bindValue(':now', $now, \SQLITE3_INTEGER);
            // One failure model: enableExceptions(true) makes execute() throw
            // (a false-returning API is a fiction this connection can never
            // produce). A dead false-check arm is worse than none:
            // it pretends to handle errors while swallowing the one real
            // path, SQLite3Exception with SQLite's own diagnostic.
            $r = $stmt->execute();
            $row = $r->fetchArray();
            $stmt->close();
            return (int) ($row[0] ?? 0);
        }

        $like = $this->globToLike($pattern);
        $stmt = $this->db->prepare(
            'SELECT COUNT(*) FROM entries WHERE key LIKE :pat ESCAPE \'\\\''
                . ' AND (expires_at IS NULL OR expires_at >= :now)'
        );
        $stmt->bindValue(':pat', $like, \SQLITE3_TEXT);
        $stmt->bindValue(':now', $now, \SQLITE3_INTEGER);
        $result = $stmt->execute();
        $row = $result->fetchArray(\SQLITE3_NUM);
        $stmt->close();

        return (int) ($row[0] ?? 0);
    }

    /**
     * Delete all LIVE entries matching a glob pattern.
     * Returns the number of entries deleted.
     *
     * The same liveness predicate every reader applies: expired rows under
     * the pattern are skipped (they are already invisible; counting them as
     * "deleted" inflated a number the operator could never reconcile against
     * a listing). {@see self::pruneExpired()} reclaims that residue.
     */
    public function deleteMany(string $pattern): int
    {
        $like = $this->globToLike($pattern);
        $stmt = $this->db->prepare(
            'DELETE FROM entries WHERE key LIKE :pat ESCAPE \'\\\''
                . ' AND (expires_at IS NULL OR expires_at >= :now)'
        );
        $stmt->bindValue(':pat', $like, \SQLITE3_TEXT);
        $stmt->bindValue(':now', \time(), \SQLITE3_INTEGER);
        $stmt->execute();
        $deleted = $this->db->changes();
        $stmt->close();

        return $deleted;
    }

    /**
     * Physically remove every already-expired entry.
     *
     * Same liveness predicate as every reader, negated: a row is dead when
     * expires_at is not NULL and its epoch is strictly before "now" — the
     * exact complement of the `>= :now` read filter, so a row this method
     * keeps can never be one a read would skip.
     */
    public function pruneExpired(): int
    {
        $stmt = $this->db->prepare(
            'DELETE FROM entries
             WHERE expires_at IS NOT NULL AND expires_at < :now'
        );
        $stmt->bindValue(':now', \time(), \SQLITE3_INTEGER);
        $stmt->execute();
        $deleted = $this->db->changes();
        $stmt->close();

        return $deleted;
    }

    /**
     * Convert a glob pattern (* and ?) to a SQL LIKE string.
     *
     * Spelling: `*` = any run, `?` = exactly one character (LIKE operates
     * over the stored text, so a multi-byte codepoint fills a single `_`),
     * `\*`/`\?` request a
     * literal asterisk/question-mark. A backslash before anything else is
     * itself a literal (doubled so the LIKE ESCAPE introducer cannot
     * quietly capture the next character).
     */
    private function globToLike(string $pattern): string
    {
        $like = '';
        $i = 0;
        $len = \strlen($pattern);

        while ($i < $len) {
            $c = $pattern[$i];
            if ($c === '\\' && $i + 1 < $len && ($pattern[$i + 1] === '*' || $pattern[$i + 1] === '?')) {
                // Glob escape wins over wildcard expansion: a bare '*'/'?'
                // carries no meaning in LIKE, so the escaped pair collapses
                // to the literal character the caller asked to match.
                $like .= $pattern[$i + 1];
                $i += 2;
            } elseif ($c === '*') {
                $like .= '%';
                $i++;
            } elseif ($c === '?') {
                $like .= '_';
                $i++;
            } elseif ($c === '\\') {
                // A literal backslash is the LIKE ESCAPE introducer itself:
                // left unescaped it silently turns the NEXT character into an
                // escape sequence (e.g. "a\b" matching "ab" instead of the
                // real "a\b" key — audit #13). Every other backslash spelling
                // keeps its backslash and lets the following character take
                // its own rule.
                $like .= '\\\\';
                $i++;
            } elseif ($c === '%' || $c === '_') {
                // SQL LIKE wildcards arriving un-escaped from the caller are
                // literal characters in glob vocabulary: hide them behind
                // the ESCAPE introducer so they cannot widen the match.
                $like .= '\\' . $c;
                $i++;
            } else {
                $like .= $c;
                $i++;
            }
        }

        return $like;
    }

    /**
     * Return all non-expired keys in this database.
     *
     * @return list<string>
     */
    public function allKeys(): array
    {
        $keys = [];
        $now = \time();
        $stmt = $this->db->prepare(
            'SELECT key FROM entries
             WHERE expires_at IS NULL OR expires_at >= :now
             ORDER BY key ASC'
        );
        $stmt->bindValue(':now', $now, \SQLITE3_INTEGER);
        $result = $stmt->execute();
        while ($row = $result->fetchArray(\SQLITE3_ASSOC)) {
            $keys[] = $row['key'];
        }
        $stmt->close();
        return $keys;
    }

    /**
     * Get all database names from the config directory.
     *
     * scandir (not glob): glob treats '[', '*', '?' in directory names as
     * pattern syntax, so a crafted directory entry could hide or fake a
     * database listing. Plain readdir matching is injection-proof.
     *
     * @return list<string>
     */
    public static function listDatabases(string $dataDir): array
    {
        if (!\is_dir($dataDir)) {
            return [];
        }

        $dbs = [];
        foreach ((array) \scandir($dataDir) as $entry) {
            if (!\is_string($entry) || !\str_ends_with($entry, '.db')) {
                continue;
            }
            $basename = \substr($entry, 0, -3);
            if ($basename === '' || !\is_file($dataDir . '/' . $entry)) {
                continue;
            }
            // `settings` is reserved in the data directory: a config
            // database may live under that name beside the value
            // databases, and a list-driven backup must never mistake it
            // for one. The exclusion is paired with Store's refusal to
            // write reserved names — hiding a database from enumeration
            // is only honest when the same API cannot create or change
            // what no listing will ever show.
            if ($basename !== 'settings') {
                $dbs[] = $basename;
            }
        }

        \sort($dbs);
        return $dbs;
    }

    /**
     * Execute a callback inside an atomic SQLite transaction.
     *
     * If the callback throws, the transaction is rolled back and the exception
     * propagates outward. On success the transaction is committed.
     *
     * `BEGIN` spelling is a lock decision, not a style choice:
     * IMMEDIATE claims the sole WAL writer slot before the callback reads a
     * byte, so a callback that only reads would still serialise every other
     * process's writes for its whole duration. `$write = false` opens a
     * DEFERRED read snapshot instead — WAL readers never block writers, and
     * the callback additionally sees one stable instant of the data. A
     * deferred transaction that DOES write upgrades on first write and
     * surfaces SQLITE_BUSY if another writer got there first; that is the
     * documented cost of claiming read-only and lying about it.
     *
     * @param callable(): mixed $fn
     * @param bool $write True (default) claims the write lock up front —
     *     the right choice when the callback commits changes; the upgrade
     *     path from deferred cannot promise a winner.
     * @return mixed The return value of the callback.
     * @throws \Throwable Re-throws any exception from the callback after rollback.
     */
    /**
     * Seal one stored value form for the row about to be written.
     *
     * Fail-soft by law: a store configured for encryption but momentarily
     * without a usable secret (no keyring entry, daemon down, ext-openssl
     * missing) must keep the application working — the row lands in
     * plaintext and ONE stderr announcement is emitted per process, in the
     * house quarantine shape. Refusing the write instead would hold the
     * user's actual task hostage; the announcement is the alarm.
     */
    private function seal(string $key, string $value, bool $binary): string
    {
        if ($this->cipher === null) {
            return $value;
        }
        try {
            return $this->cipher->seal($this->name, $key, $value, $binary);
        } catch (\RuntimeException $e) {
            $this->announceSealingUnavailable($e->getMessage());
            return $value;
        }
    }

    private function announceSealingUnavailable(string $reason): void
    {
        static $announced = false;
        if ($announced) {
            return;
        }
        $announced = true;
        \fwrite(STDERR, \sprintf("%s\n", Store::sanitizeForTty(
            "candy-kv: encrypting values is unavailable ({$reason}); continuing in plaintext."
        )));
    }

    /**
     * Open a row's value in place when it carries the envelope shape — but
     * only on a store that is configured encrypted.
     *
     * Detection law (pinned in tests/SupportValueCipherStoreWiringTest.php):
     * the envelope question is asked only when a cipher is present. A
     * cipherless store never interprets bytes as an envelope: a value that
     * merely LOOKS like a `KVENC1:`/`KVENC2:` + strict base64 envelope
     * (plantable through `set` or an untrusted `import`) is plaintext by law
     * and passes through
     * byte-identical. The old shape-only refusal was a self-inflicted
     * read-DoS amplifier: one poisoned row aborted every
     * `list`/`export`/`get` walk forever, and the poisonous row could not
     * be located to be deleted. On an encrypted store the frame's auth tag
     * decides — a shape that fails authentication still fails loudly
     * (openSealed → ValueCipher::open), so a tampered or transplanted
     * envelope can never silently substitute content.
     *
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private function openRow(array $row): array
    {
        if ($this->cipher === null) {
            return $row;
        }
        $value = (string) $row['value'];
        if (!ValueCipher::isEnvelope($value)) {
            return $row;
        }
        [$plain, $flag] = $this->openSealed((string) $row['key'], $value);
        if ($flag !== ((int) $row['binary'] === 1)) {
            // The envelope carries its own binary flag; a row whose column
            // disagrees was rewritten behind the codec's back — a transplant
            // or byte-flip the AAD binding alone would not catch.
            throw new \RuntimeException(sprintf(
                "candy-kv: value for key '%s' in database '%s' has a binary flag that does not match its envelope; refusing to emit content.",
                (string) $row['key'],
                $this->name,
            ));
        }
        $row['value'] = $plain;

        return $row;
    }

    /**
     * @return array{0: string, 1: bool} opened plaintext plus the binary
     *     flag the envelope was sealed under
     */
    private function openSealed(string $key, string $envelope): array
    {
        \assert($this->cipher !== null);
        $opened = $this->cipher->open($this->name, $key, $envelope);

        return [$opened[0], $opened[1]];
    }

    /**
     * Count sealed vs plaintext rows WITHOUT TTL filtering — the migration
     * census. Expired-but-still-stored rows are counted because a later
     * sealPlaintextRows() pass seals them too; the point of the census is
     * bytes on disk, not visibility.
     *
     * @return array{sealed:int,plaintext:int}
     */
    public function encryptionCensus(): array
    {
        $sealed = 0;
        $plaintext = 0;
        $result = $this->db->query('SELECT key, value, binary FROM entries');
        while ($row = $result->fetchArray(\SQLITE3_ASSOC)) {
            if (ValueCipher::isEnvelope((string) $row['value'])) {
                $sealed++;
            } else {
                $plaintext++;
            }
        }
        return ['sealed' => $sealed, 'plaintext' => $plaintext];
    }

    /**
     * One-shot loud migration: re-seal every plaintext row in this file.
     *
     * Walks the table unfiltered (expired rows included — their bytes stay
     * on disk and must be sealed too). Rows already carrying the CURRENT
     * (KVENC2) envelope are counted as skipped, so the verb is idempotent:
     * a second run seals nothing. Rows carrying the retired KVENC1 frame
     * are upgrade candidates (candy-kv-STEP-55): opened through the codec's
     * dual-read arm — the auth tag still decides, so a foreign or tampered
     * row aborts the verb loudly rather than laundering it — and re-sealed
     * under Argon2id in the same compare-and-set pass. Each rewrite is a
     * compare-and-set on the exact stored value
     * (rewriteLegacyExpiryRow's discipline), so a concurrent writer
     * that moved the row first wins: our CAS matches zero changes and the
     * row is counted as skipped, never clobbered.
     *
     * @return array{sealed:int,skipped:int}
     */
    public function sealPlaintextRows(): array
    {
        if ($this->cipher === null) {
            throw new \RuntimeException(
                'candy-kv: refusing to seal a database while encryption is off; open the store with encryption auto.'
            );
        }
        $sealed = 0;
        $skipped = 0;
        $rows = [];
        $result = $this->db->query('SELECT key, value, binary FROM entries');
        while ($row = $result->fetchArray(\SQLITE3_ASSOC)) {
            $rows[] = $row;
        }
        foreach ($rows as $row) {
            $key = (string) $row['key'];
            $raw = (string) $row['value'];
            if (ValueCipher::isEnvelope($raw)) {
                if (\strncmp($raw, ValueCipher::PREFIX2, \strlen(ValueCipher::PREFIX2)) === 0) {
                    $skipped++;
                    continue;
                }
                // Retired KVENC1 frame: re-seal through both codec arms —
                // the legacy read derives the old key, the fresh seal frames
                // the Argon2id salt. The flag rides the opened envelope, so
                // the row's column keeps matching it.
                [$plainValue, $flag] = $this->cipher->open($this->name, $key, $raw);
                $sealedValue = $this->cipher->seal($this->name, $key, $plainValue, $flag);
            } else {
                // Seal through the codec directly (no fail-soft here): the
                // migration verb is loud — a missing secret must abort, not
                // "skip" rows that are actually plaintext.
                $sealedValue = $this->cipher->seal($this->name, $key, $raw, (bool) $row['binary']);
            }
            $stmt = $this->db->prepare('UPDATE entries SET value = :sealed WHERE key = :key AND value = :raw');
            $stmt->bindValue(':sealed', $sealedValue, \SQLITE3_TEXT);
            $stmt->bindValue(':key', $key, \SQLITE3_TEXT);
            $stmt->bindValue(':raw', $raw, \SQLITE3_TEXT);
            $stmt->execute();
            if ($this->db->changes() > 0) {
                $sealed++;
            } else {
                $skipped++; // raced: another writer moved this row mid-pass
            }
            $stmt->close();
        }
        return ['sealed' => $sealed, 'skipped' => $skipped];
    }

    public function transaction(callable $fn, bool $write = true): mixed
    {
        if ($this->inTransaction) {
            throw new \RuntimeException('Nested transactions are not supported.');
        }
        $this->inTransaction = true;
        try {
            $this->db->exec($write ? 'BEGIN IMMEDIATE' : 'BEGIN DEFERRED');
            try {
                $result = $fn();
                $this->db->exec('COMMIT');
                return $result;
            } catch (\Throwable $e) {
                // Rollback failures must not mask the original error: if the
                // connection is already gone there is nothing to unwind and
                // the caller needs the first cause, not a teardown echo.
                try {
                    $this->db->exec('ROLLBACK');
                } catch (\Throwable) {
                }
                throw $e;
            }
        } finally {
            $this->inTransaction = false;
        }
    }

    /**
     * Whether this handle came through the read-only door
     * (candy-kv-STEP-56). Store uses it to refuse handing a read-only
     * connection to a write verb; the door itself is chosen by
     * {@see Store::readDatabase()}, so callers never set it by hand.
     */
    public function isReadOnly(): bool
    {
        return $this->readOnly;
    }

    /**
     * Close the database connection.
     *
     * Idempotent: safe to call multiple times. After close() the database
     * should not be used for further operations.
     */
    public function close(): void
    {
        if ($this->closed) {
            return;
        }
        $this->db->close();
        $this->closed = true;
    }

    // -------------------------------------------------------------------------
    // Private helpers
    // -------------------------------------------------------------------------

    /**
     * Build SQL + bindings for a glob pattern (excludes expired).
     *
     * Translates shell wildcards to SQL LIKE:
     *   *     → %
     *   ?     → _
     *   other glob chars are escaped
     */
    private function buildGlobQuery(string $pattern, string $order, int $now): array
    {
        $like = $this->globToLike($pattern);

        return [
            "SELECT key, value, binary, created, modified, expires_at
             FROM entries
             WHERE key LIKE :pat ESCAPE '\\'
               AND (expires_at IS NULL OR expires_at >= :now)
             ORDER BY key {$order}",
            [':pat' => $like, ':now' => $now],
        ];
    }
}
