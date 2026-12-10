<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Support;

/**
 * Shared SQLite session ledger for the channel bundles (SM-UNIFY, the
 * Batch-H ruling of 2026-12-11).
 *
 * P4-10C lifted the channels/pairing machinery into this namespace but
 * left the two bridge sidecars bundle-side: candy-discord carried a
 * schema-1 `seen_inbound` (`state TEXT NOT NULL DEFAULT 'pending'`) while
 * candy-msteams carried a schema-2 one (`confirmed_at INTEGER`). Same
 * table, same PK, two columns — the divergence was pure accident of
 * shipping order, and it is exactly the split-brain shape the boundary
 * law forbids for MACHINERY (bundles keep platform data-models and thin
 * doors; the lib owns the shared storage).
 *
 * This store is the UNION of both shapes: four tables (bindings,
 * last_conversation, teams_conversations, seen_inbound carrying BOTH
 * claim columns), opened 0600 with the B-52/D4 private-window discipline
 * the bundles were born with. Migration is additive and keyed on COLUMN
 * PRESENCE, never on the stamp — a file already stamped v2 by the old
 * msteams ladder may still lack discord's `state`, and vice versa; the
 * stamp only ever moves forward and only when it reads behind the union.
 * Existing rows survive untouched: `ALTER TABLE … ADD COLUMN` with a
 * constant default is SQLite's one legal additive shape, and each family
 * only ever reads the column it wrote (`state` for discord's claim
 * machine, `confirmed_at` for msteams'), so the other family's default
 * is inert on every live row.
 *
 * Claim/confirm/teams semantics deliberately STAY bundle-side: `pdo()`
 * hands the open connection to the delegating SessionMap so each family
 * keeps its exact SQL surface (discord's grace-on-(stale|pending-old)
 * re-claim and boot orphan sweep; msteams' INSERT/UPDATE
 * confirmed_at-IS-NULL window and its unconditional confirm). This class
 * is storage, not a Bridge\SessionStore implementation — the bundles
 * remain the interface-bearing classes.
 *
 * MUTABLE ON PURPOSE: one open SQLite connection per state file, owned by
 * the daemon process that constructed it.
 */
final class SqliteSessionStore
{
    /**
     * The union schema's version. Old files read 1 (discord-era) or 2
     * (msteams-era); both migrate up to this number on open, so a stamp
     * of 2 now means "union settled" rather than "msteams shape". A FUTURE
     * version is refused loudly with the repair named — sidecar rows are
     * caches of bindings and reply-refs, never history worth an automatic
     * rewind (the CredentialStore door doctrine, carried from the bundles).
     */
    public const SCHEMA_VERSION = 2;

    private \PDO $db;

    /**
     * @param null|callable(\PDO): void $duringPrivateWindow
     *        runs over the open connection INSIDE the umask window, after
     *        the schema has settled — the discord delegator's boot orphan
     *        sweep rides this so its write can never leak sidecars past
     *        the 0600 law (the bundles ran it at exactly this point).
     */
    public function __construct(
        public readonly string $path,
        ?callable $duringPrivateWindow = null,
    ) {
        $dir = \dirname($path);
        if (!\is_dir($dir) && !@mkdir($dir, 0o700, true) && !\is_dir($dir)) {
            throw new \RuntimeException("state directory not creatable: {$dir}");
        }
        // WAL sidecars (db-wal, db-shm) are created at the first write in
        // the SHAPE OF THE PROCESS UMASK, and until checkpointed away they
        // carry the very bindings and reply-address rows the main db is
        // kept private for (cc-review-1111 register B-52, the D4 0600
        // law). Open the connection and settle the schema inside a
        // private window so the sidecars are born owner-only; the
        // caller's mask comes back whatever the schema step does.
        $priorUmask = \umask(0o077);
        try {
            $db = new \PDO('sqlite:' . $path);
            $db->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
            $db->setAttribute(\PDO::ATTR_DEFAULT_FETCH_MODE, \PDO::FETCH_ASSOC);
            $db->exec('PRAGMA journal_mode = WAL');
            $db->exec('PRAGMA busy_timeout = 5000');
            $db->exec('PRAGMA synchronous = NORMAL');
            // Version gate before any shape is touched: the door refuses a
            // schema this build does not know; every known LEGACY version
            // (0 pre-ladder, 1 discord-era, 2 msteams-era-partial) falls
            // through to the column-presence migration below.
            $version = (int) $db->query('PRAGMA user_version')->fetchColumn();
            if ($version > self::SCHEMA_VERSION) {
                throw new \RuntimeException(
                    "session store {$path} carries schema version {$version}; this build understands " . self::SCHEMA_VERSION
                    . ' — refusing to open it; delete the file to repair: bindings and reply-refs are caches, never history',
                );
            }
            $db->exec(<<<'SQL'
                CREATE TABLE IF NOT EXISTS bindings (
                    key        TEXT PRIMARY KEY,
                    session_id TEXT NOT NULL,
                    last_seq   INTEGER NOT NULL DEFAULT 0,
                    peer_id    TEXT,
                    created_at INTEGER NOT NULL,
                    updated_at INTEGER NOT NULL
                )
                SQL);
            $db->exec('CREATE INDEX IF NOT EXISTS bindings_session ON bindings (session_id)');
            $db->exec(<<<'SQL'
                CREATE TABLE IF NOT EXISTS last_conversation (
                    session_id TEXT PRIMARY KEY,
                    key        TEXT NOT NULL,
                    ref_json   TEXT NOT NULL,
                    updated_at INTEGER NOT NULL
                )
                SQL);
            $db->exec(<<<'SQL'
                CREATE TABLE IF NOT EXISTS teams_conversations (
                    account         TEXT NOT NULL,
                    conversation_id TEXT NOT NULL,
                    ref_json        TEXT NOT NULL,
                    updated_at      INTEGER NOT NULL,
                    PRIMARY KEY (account, conversation_id)
                )
                SQL);
            $db->exec(<<<'SQL'
                CREATE TABLE IF NOT EXISTS seen_inbound (
                    platform  TEXT NOT NULL,
                    inbound_id TEXT NOT NULL,
                    seen_at   INTEGER NOT NULL,
                    state     TEXT NOT NULL DEFAULT 'pending',
                    confirmed_at INTEGER,
                    PRIMARY KEY (platform, inbound_id)
                )
                SQL);
            // Additive union migration (SM-UNIFY): presence, not the stamp,
            // decides — the idiom both bundles already used, now widened to
            // both columns. discord-era files lack confirmed_at; the old
            // msteams ladder stamped 2 while shipping WITHOUT state, so an
            // already-v2 file may still need the state ALTER. Each ADD
            // COLUMN carries a constant default (or NULL), the only shape
            // SQLite lets an additive column take onto existing rows, and
            // each family reads only the column it wrote — live rows
            // survive untouched either way.
            $seenCols = \array_column($db->query('PRAGMA table_info(seen_inbound)')->fetchAll(), 'name');
            if (!\in_array('state', $seenCols, true)) {
                $db->exec("ALTER TABLE seen_inbound ADD COLUMN state TEXT NOT NULL DEFAULT 'pending'");
            }
            if (!\in_array('confirmed_at', $seenCols, true)) {
                $db->exec('ALTER TABLE seen_inbound ADD COLUMN confirmed_at INTEGER');
            }
            // Bundle-side schema work (discord's boot orphan sweep) runs
            // here, still inside the private window, after every column
            // it touches exists and before the stamp moves.
            if ($duringPrivateWindow !== null) {
                $duringPrivateWindow($db);
            }
            if ($version < self::SCHEMA_VERSION) {
                // The stamp moves LAST: a file that came up from a legacy
                // version has, at this moment, every union column; a file
                // already stamped at the union is left exactly alone.
                $db->exec('PRAGMA user_version = ' . self::SCHEMA_VERSION);
            }
        } finally {
            \umask($priorUmask);
        }
        // Re-assert on every piece that EXISTS: prior-era files (the db,
        // or sidecars a crash left behind) were born before this window
        // and only a chmod tightens them. A missing sidecar is a no-op —
        // nothing wrote, so nothing leaked; a chmod that fails against an
        // existing file means the state is not ours to make private, and
        // that is said loudly rather than @-swallowed.
        foreach ([$path, $path . '-wal', $path . '-shm'] as $piece) {
            if (!\file_exists($piece)) {
                continue;
            }
            if (!@\chmod($piece, 0o600)) {
                throw new \RuntimeException("state file could not be made private: {$piece}");
            }
        }
        $this->db = $db;
    }

    /**
     * The open connection, for the family-divergent claim machines and the
     * Teams conversation table that stay bundle-side. Exposure is
     * deliberate: the lib owns the SHAPE, the bundles own the QUERIES.
     */
    public function pdo(): \PDO
    {
        return $this->db;
    }

    /**
     * Bind (or re-bind) a key to a session. When the re-bind SWITCHES
     * sessions the cursor resets to 0: `last_seq` records what this
     * binding has seen of the session it watches, and a fresh session
     * starts its own seq space — carrying the old session's high
     * cursor across would make the router's durable gate swallow the
     * new session's first events (cc-review-1111 M-7 deafness). A
     * same-session re-bind keeps the cursor: it never moves backwards.
     */
    public function bind(string $key, string $sessionId, ?string $peerId = null): void
    {
        $now = \time();
        $stmt = $this->db->prepare(
            'INSERT INTO bindings (key, session_id, last_seq, peer_id, created_at, updated_at)
             VALUES (:key, :session, 0, :peer, :now, :now)
             ON CONFLICT(key) DO UPDATE SET session_id = excluded.session_id,
                 last_seq = CASE WHEN bindings.session_id = excluded.session_id
                                 THEN bindings.last_seq ELSE 0 END,
                 updated_at = excluded.updated_at',
        );
        $stmt->execute(['key' => $key, 'session' => $sessionId, 'peer' => $peerId, 'now' => $now]);
    }

    public function sessionIdFor(string $key): ?string
    {
        $stmt = $this->db->prepare('SELECT session_id FROM bindings WHERE key = :key');
        $stmt->execute(['key' => $key]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        return $row === false ? null : (string) $row['session_id'];
    }

    /** @return list<array{key: string, sessionId: string, lastSeq: int}> */
    public function allBindings(): array
    {
        $rows = $this->db->query('SELECT key, session_id, last_seq FROM bindings ORDER BY key')->fetchAll(\PDO::FETCH_ASSOC);

        return \array_map(
            static fn (array $r): array => ['key' => (string) $r['key'], 'sessionId' => (string) $r['session_id'], 'lastSeq' => (int) $r['last_seq']],
            $rows,
        );
    }

    public function cursor(string $key): int
    {
        $stmt = $this->db->prepare('SELECT last_seq FROM bindings WHERE key = :key');
        $stmt->execute(['key' => $key]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        return $row === false ? 0 : (int) $row['last_seq'];
    }

    /**
     * Greatest-wins cursor move: replayed and live events both pass through,
     * and an out-of-order (redelivery) must never walk a cursor backwards.
     */
    public function noteSeq(string $key, int $seq): void
    {
        $stmt = $this->db->prepare(
            'UPDATE bindings SET last_seq = :seq, updated_at = :now WHERE key = :key AND last_seq < :seq_below',
        );
        $stmt->execute([
            'seq' => $seq,
            'seq_below' => $seq,
            'key' => $key,
            'now' => \time(),
        ]);
    }

    /**
     * Move every binding that shares this session. One session can back
     * several keys (the `main` DM scope collapses them); a cursor that
     * walked per-key would double-answer the collapse.
     */
    public function noteSeqForSession(string $sessionId, int $seq): void
    {
        $stmt = $this->db->prepare(
            'UPDATE bindings SET last_seq = :seq, updated_at = :now WHERE session_id = :session AND last_seq < :seq_below',
        );
        $stmt->execute([
            'seq' => $seq,
            'seq_below' => $seq,
            'session' => $sessionId,
            'now' => \time(),
        ]);
    }

    public function cursorForSession(string $sessionId): int
    {
        $stmt = $this->db->prepare('SELECT MAX(last_seq) FROM bindings WHERE session_id = :session');
        $stmt->execute(['session' => $sessionId]);

        return (int) ($stmt->fetchColumn() ?: 0);
    }

    /** The most recent conversation a session answered to (outbound address). */
    public function rememberConversation(string $sessionId, string $key, array $ref): void
    {
        $stmt = $this->db->prepare(
            'INSERT INTO last_conversation (session_id, key, ref_json, updated_at)
             VALUES (:session, :key, :ref, :now)
             ON CONFLICT(session_id) DO UPDATE SET key = excluded.key, ref_json = excluded.ref_json, updated_at = excluded.updated_at',
        );
        $stmt->execute(['session' => $sessionId, 'key' => $key, 'ref' => (string) \json_encode($ref, \JSON_THROW_ON_ERROR), 'now' => \time()]);
    }

    /**
     * The raw stored reply-address row ({key, ref_json}) or null — the
     * decode POLICY is the bundle's (bad JSON has meant different things
     * per side historically), so the store hands back the row, never a
     * verdict.
     *
     * @return null|array{key: string, ref_json: string}
     */
    public function conversationRow(string $sessionId): ?array
    {
        $stmt = $this->db->prepare('SELECT key, ref_json FROM last_conversation WHERE session_id = :session');
        $stmt->execute(['session' => $sessionId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }

        return ['key' => (string) $row['key'], 'ref_json' => (string) $row['ref_json']];
    }

    /** Trim the dedupe ledger to $keep days so the sidecar stays bounded. */
    public function pruneSeen(int $days = 7): void
    {
        $stmt = $this->db->prepare('DELETE FROM seen_inbound WHERE seen_at < :cutoff');
        $stmt->execute(['cutoff' => \time() - $days * 86_400]);
    }

    /**
     * Release bindings and reply-refs untouched past $days. Every live
     * conversation touches `updated_at` (cursor advance,
     * rememberConversation), so idle rows are conversations that will
     * never speak again — their seats leak forever without this. The
     * horizon itself is each bundle's constant (sweepStaleBindings /
     * pruneBindings keep the public names and defaults).
     */
    public function pruneIdleBindings(int $days): void
    {
        $cutoff = \time() - $days * 86_400;
        $this->db->prepare('DELETE FROM bindings WHERE updated_at < :cutoff')->execute(['cutoff' => $cutoff]);
        $this->db->prepare('DELETE FROM last_conversation WHERE updated_at < :cutoff')->execute(['cutoff' => $cutoff]);
    }

    /** @return list<string> */
    public function bindingsOfSession(string $sessionId): array
    {
        $stmt = $this->db->prepare('SELECT key FROM bindings WHERE session_id = :session');
        $stmt->execute(['session' => $sessionId]);

        return \array_map(static fn (array $r): string => (string) $r['key'], $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    public function forget(string $key): void
    {
        $stmt = $this->db->prepare('DELETE FROM bindings WHERE key = :key');
        $stmt->execute(['key' => $key]);
    }
}
