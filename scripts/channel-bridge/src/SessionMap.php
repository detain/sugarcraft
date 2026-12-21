<?php

declare(strict_types=1);

namespace ChannelBridge;

/**
 * The bridge's sidecar: channel↔session bindings, durable cursors, the
 * per-session last-active conversation (outbound reply address), and the
 * inbound dedupe ledger. SQLite over PDO, opened 0600 in the bridge state
 * directory.
 *
 * Key grammar (§9.1): `<platform>:<account>:<channel-or-thread-id>` —
 *   discord:<account>:<channelId>            (a channel, or its thread id)
 *   msteams:<account>:<conversationId>       (personal | groupChat | channel)
 *
 * Cursors: `last_seq` is the highest durable seq this binding has SEEN; the
 * bridge replays from it after every restart and after every serve-socket
 * gap (`session.subscribe {sessionId, afterSeq}` — replay-on-gap is a
 * protocol feature, SessionFeed::subscribe). The map is the bridge's
 * at-least-once guarantee; the serve idempotencyKey replay-cache (5 min /
 * 1000) absorbs re-sends inside it.
 *
 * MUTABLE ON PURPOSE: one open SQLite connection of the daemon.
 */
final class SessionMap
{
    /** Default TTL for stale binding/reply-address rows (tooling-022). */
    public const BINDING_KEEP_DAYS = 90;

    private \PDO $db;

    /**
     * Per-SQL memoized prepared statements (tooling-050 / PERF-005).
     *
     * @var array<string, \PDOStatement>
     */
    private array $stmts = [];

    /**
     * The last (sessionId, key, ref) triple written, with its encoded bytes.
     *
     * The bridge re-stamps the reply address on every inbound even when the
     * conversation has not moved; a repeated triple cannot encode differently,
     * so the memo hands back the same bytes and skips the json_encode
     * (tooling-050's second clause). The write itself still runs: `updated_at`
     * must advance or pruneStale ages out a live reply address.
     *
     * @var array{0: string, 1: string, 2: array<array-key, mixed>, 3: string}|null
     */
    private ?array $lastRememberedRef = null;

    public function __construct(
        public readonly string $path,
    ) {
        $dir = \dirname($path);
        if (!\is_dir($dir) && !@mkdir($dir, 0o700, true) && !\is_dir($dir)) {
            throw new \RuntimeException("state directory not creatable: {$dir}");
        }
        $db = new \PDO('sqlite:' . $path);
        $db->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $db->setAttribute(\PDO::ATTR_DEFAULT_FETCH_MODE, \PDO::FETCH_ASSOC);
        $db->exec('PRAGMA journal_mode = WAL');
        $db->exec('PRAGMA busy_timeout = 5000');
        $db->exec('PRAGMA synchronous = NORMAL');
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
            CREATE TABLE IF NOT EXISTS seen_inbound (
                platform  TEXT NOT NULL,
                inbound_id TEXT NOT NULL,
                seen_at   INTEGER NOT NULL,
                PRIMARY KEY (platform, inbound_id)
            )
            SQL);
        @chmod($path, 0o600);
        $this->db = $db;
    }

    /**
     * Prepare on first use, reuse for the life of the object.
     *
     * WHY MEMOIZED STATEMENTS ARE SAFE HERE. The bridge is a single-process
     * daemon and this class holds exactly ONE open SQLite connection for its
     * lifetime (see the class docblock), so a statement prepared on it stays
     * valid and re-executable forever, and the hot doors stop paying SQLite's
     * parse+plan once per inbound message. ERRMODE_EXCEPTION makes prepare()
     * throw rather than return false; the throw below only keeps the declared
     * type honest — and it checks `false` explicitly rather than coalescing,
     * because prepare() returns false (not null) on failure. The single-row
     * read doors below closeCursor() after their fetch: a memoized statement
     * left mid-cursor would pin the connection's WAL read snapshot between
     * calls (stale reads of another connection's commits, stalled
     * checkpoints) — the old per-call statements released that cursor at
     * destruct, and closeCursor() keeps that semantics with the reuse.
     */
    private function stmt(string $sql): \PDOStatement
    {
        if (!isset($this->stmts[$sql])) {
            $prepared = $this->db->prepare($sql);
            if ($prepared === false) {
                throw new \RuntimeException('statement prepare failed');
            }
            $this->stmts[$sql] = $prepared;
        }

        return $this->stmts[$sql];
    }

    public function bind(string $key, string $sessionId, ?string $peerId = null): void
    {
        $now = \time();
        $stmt = $this->stmt(
            'INSERT INTO bindings (key, session_id, last_seq, peer_id, created_at, updated_at)
             VALUES (:key, :session, 0, :peer, :now, :now)
             ON CONFLICT(key) DO UPDATE SET session_id = excluded.session_id, updated_at = excluded.updated_at',
        );
        $stmt->execute(['key' => $key, 'session' => $sessionId, 'peer' => $peerId, 'now' => $now]);
    }

    public function sessionIdFor(string $key): ?string
    {
        $stmt = $this->stmt('SELECT session_id FROM bindings WHERE key = :key');
        $stmt->execute(['key' => $key]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        $stmt->closeCursor();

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
        $stmt = $this->stmt('SELECT last_seq FROM bindings WHERE key = :key');
        $stmt->execute(['key' => $key]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        $stmt->closeCursor();

        return $row === false ? 0 : (int) $row['last_seq'];
    }

    /**
     * Greatest-wins cursor move: replayed and live events both pass through,
     * and an out-of-order (re)delivery must never walk a cursor backwards.
     */
    public function noteSeq(string $key, int $seq): void
    {
        $stmt = $this->stmt(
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
        $stmt = $this->stmt(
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
        $stmt = $this->stmt('SELECT MAX(last_seq) FROM bindings WHERE session_id = :session');
        $stmt->execute(['session' => $sessionId]);
        $max = $stmt->fetchColumn();
        $stmt->closeCursor();

        return (int) ($max ?: 0);
    }

    /** The most recent conversation a session answered to (outbound address). */
    public function rememberConversation(string $sessionId, string $key, array $ref): void
    {
        $memo = $this->lastRememberedRef;
        if ($memo === null || $memo[0] !== $sessionId || $memo[1] !== $key || $memo[2] !== $ref) {
            $memo = [$sessionId, $key, $ref, (string) \json_encode($ref, \JSON_THROW_ON_ERROR)];
            $this->lastRememberedRef = $memo;
        }
        $stmt = $this->stmt(
            'INSERT INTO last_conversation (session_id, key, ref_json, updated_at)
             VALUES (:session, :key, :ref, :now)
             ON CONFLICT(session_id) DO UPDATE SET key = excluded.key, ref_json = excluded.ref_json, updated_at = excluded.updated_at',
        );
        $stmt->execute(['session' => $sessionId, 'key' => $key, 'ref' => $memo[3], 'now' => \time()]);
    }

    /** @return array{key: string, ref: array<string, mixed>}|null */
    public function lastConversation(string $sessionId): ?array
    {
        $stmt = $this->stmt('SELECT key, ref_json FROM last_conversation WHERE session_id = :session');
        $stmt->execute(['session' => $sessionId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        if ($row === false) {
            return null;
        }
        $ref = \json_decode((string) $row['ref_json'], true);

        return ['key' => (string) $row['key'], 'ref' => \is_array($ref) ? $ref : []];
    }

    /**
     * First delivery wins for one platform message id (at-least-once
     * platforms + bridge restarts both re-present the same id).
     */
    public function claimInbound(string $platform, string $inboundId): bool
    {
        $now = \time();
        $stmt = $this->stmt(
            'INSERT INTO seen_inbound (platform, inbound_id, seen_at) VALUES (:p, :i, :now)
             ON CONFLICT(platform, inbound_id) DO NOTHING',
        );
        $stmt->execute(['p' => $platform, 'i' => $inboundId, 'now' => $now]);

        return $stmt->rowCount() === 1;
    }

    /** Trim the dedupe ledger to $keep days so the sidecar stays bounded. */
    public function pruneSeen(int $days = 7): void
    {
        $stmt = $this->stmt('DELETE FROM seen_inbound WHERE seen_at < :cutoff');
        $stmt->execute(['cutoff' => \time() - $days * 86_400]);
    }

    /**
     * Trim stale bindings + last-conversation rows so the sidecar stays
     * bounded on its second growth axis (tooling-022: pruneSeen covered
     * only seen_inbound — these two tables had no delete path at all). A
     * binding whose channel has not spoken for $days is dead weight: the
     * next inbound re-binds it and resumes from seq 0 like any fresh
     * conversation, and a reply address older than that is stale by the
     * same yardstick.
     *
     * @return int rows removed across both tables
     */
    public function pruneStale(int $days = self::BINDING_KEEP_DAYS): int
    {
        $cutoff = \time() - \max(1, $days) * 86_400;
        $bindings = $this->stmt('DELETE FROM bindings WHERE updated_at < :cutoff');
        $bindings->execute(['cutoff' => $cutoff]);
        $conversations = $this->stmt('DELETE FROM last_conversation WHERE updated_at < :cutoff');
        $conversations->execute(['cutoff' => $cutoff]);

        return $bindings->rowCount() + $conversations->rowCount();
    }

    /** @return list<string> */
    public function bindingsOfSession(string $sessionId): array
    {
        $stmt = $this->stmt('SELECT key FROM bindings WHERE session_id = :session');
        $stmt->execute(['session' => $sessionId]);

        return \array_map(static fn (array $r): string => (string) $r['key'], $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    public function forget(string $key): void
    {
        $stmt = $this->stmt('DELETE FROM bindings WHERE key = :key');
        $stmt->execute(['key' => $key]);
    }
}
