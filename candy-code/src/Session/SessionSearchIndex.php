<?php

declare(strict_types=1);

namespace SugarCraft\Code\Session;

use PDO;
use SugarCraft\Code\Memory\MemorySearchIndex;
use SugarCraft\Code\Support\SqliteConnect;

/**
 * The FTS5 side table behind `withBodySearch` (SES-2, plan_comparison §SES-2).
 *
 * Two tables live beside the store's own inside `sessions.db`, on the SAME
 * PDO connection so a transcript save and its index update commit together:
 *
 *  - `session_message_rows` is the join anchor: one row per indexed message
 *    (session id, message id, body hash) whose INTEGER PRIMARY KEY doubles
 *    as the FTS rowid. Its FK `ON DELETE CASCADE` mirrors `session_events`,
 *    so deleting or pruning a session takes its index rows with everything
 *    else the cascade already owns.
 *  - `session_messages_fts` is an `fts5(session_id UNINDEXED, message_id
 *    UNINDEXED, body)` table keyed to the anchor's rowid, tokenized
 *    `porter unicode61` — the same tokenizer the memory cache indexes with.
 *
 * DEGRADE-NOT-FAIL is the whole point: a SQLite built without FTS5 throws
 * `no such module: fts5` at the `CREATE VIRTUAL TABLE`, the latch closes,
 * and every operation becomes a silent no-op so callers answer from the
 * LIKE prefilter that existed before this file, byte-unchanged. The latch
 * is process-lifetime on purpose — FTS5 is a compile option of SQLite, it
 * cannot appear between two calls of one process.
 *
 * Reads INNER-JOIN the anchor, so a session removed between its cascade
 * delete and the garbage pass can never surface through a stale FTS row;
 * {@see collectGarbage()} reclaims space, it is not load-bearing.
 *
 * BUILD TRUST IS PERSISTED (C-SES-2): the one-row `session_search_meta`
 * marker records the index shape, when the sweep finished, and whether a
 * sync failed. A fresh process seeds itself from that marker instead of
 * sweeping every transcript again at its first body search — only the first
 * build per database pays for the sweep, and the per-save
 * {@see EnhancedSessionStore::syncSearchIndex()} diff keeps it current in
 * between. A lock contention that merely refused to ANSWER a search never
 * touches the marker; a failed sync records `dirty = 1` durably so the next
 * process re-sweeps.
 *
 * @see MemorySearchIndex the sibling FTS5 user — a cache on its own file,
 *      rebuilt from source notes; this one is a side table that shares the
 *      session store's connection, transaction and FK cascade.
 */
final class SessionSearchIndex
{
    /**
     * Bodies longer than this are indexed up to the cap only. A message can
     * carry a whole file a tool dumped; the first 16 KiB answers "which
     * session talked about X" as well as the rest, and keeps one runaway
     * paste from inflating the database beside the transcript that already
     * stores it. The hash covers the capped bytes, so a grow-past-the-cap
     * edit still re-indexes what is inside.
     */
    public const MAX_BODY_BYTES = 16384;

    /** Sessions one ranked search may return; the picker pages far below this. */
    public const SESSION_CAP = 200;

    /**
     * Message hits one search reads (bm25 order). `ORDER BY bm25` only
     * resolves at the top level of the FTS query — wrapped in a subquery
     * SQLite refuses it — so sessions are folded from ranked messages in
     * PHP, each session keeping its first (best) hit.
     */
    private const MESSAGE_CAP = 800;

    /** Placeholder-chunk size for IN lists — the same law as SessionStore::childCount(). */
    private const CHUNK = 400;

    /**
     * The shape this class can read. Bump it whenever the anchor/FTS pair,
     * the tokenizer or the capping law changes meaning, and every database
     * carrying a marker for the old shape rebuilds exactly once more; within
     * one shape the marker is what lets the NEXT process trust the table on
     * disk instead of sweeping every transcript again at first search (C-SES-2).
     */
    public const INDEX_VERSION = 1;

    /**
     * Sessions one rebuild transaction sweeps. One WAL commit per session is
     * what made the old open sweep measure 128 s at 300 sessions; one
     * transaction for a whole database hands the write lock to a concurrent
     * writer only at chunk boundaries, and 500 transcripts keeps each commit
     * comfortably inside the busy timeout.
     */
    public const REBUILD_CHUNK = 500;

    /**
     * Test seam — sees whether the store's rebuild hands the sweep a live
     * transaction. Set only from tests, cleared back to null there.
     *
     * @var (callable(): void)|null
     */
    private static $syncObserver = null;

    /**
     * Test seam — fired once per body {@see syncMessages()} hashes, so a test
     * can count that an unchanged re-save hashes nothing. Tests only.
     *
     * @var (callable(): void)|null
     */
    private static $hashObserver = null;

    /**
     * Test seam — when set to a message id, the next FTS row write for that
     * id throws once, after the anchor writes for the row have landed. The
     * shape of a sync that stopped part-way through a row; tests only.
     *
     * @var string|null
     */
    private static $failFtsInsertFor = null;

    /**
     * Sessions {@see $synced} keeps. The live conversation plus room for the
     * `/branch` and background sessions one process moves between; the same
     * bound the store's blob-id cache uses.
     */
    private const MAX_SYNCED_SESSIONS = 4;

    /**
     * What the last successful sync of each session left in the table: per
     * message id, its anchor rowid, its body hash, and the raw body it was
     * synced from. Holding the body is what lets the next save skip the hash
     * entirely — a Message's content string is shared, not copied, so the
     * memo costs a reference per row while the history holds the same rows.
     * The count/highest-id pair, `data_version` and the sync generation are what
     * {@see syncedRows()} checks before trusting any of it.
     *
     * @var array<string, array{version: string, generation: int, count: int, maxId: int, rows: array<string, array{id: int, hash: string, body: ?string}>}>
     */
    private array $synced = [];

    /**
     * Statements {@see statement()} has prepared, by SQL text.
     *
     * @var array<string, \PDOStatement>
     */
    private array $statements = [];

    private bool $latched;

    /**
     * Trust bookkeeping for THIS process. The on-disk marker seeds it, so a
     * second process over an index the first one built (and kept current via
     * the per-save {@see syncMessages()} diff) does zero sweep work. "Never
     * swept yet" rides {@see $built}; {@see $dirty} means a failure THIS
     * process actually observed, and markBuilt persists exactly that.
     */
    private bool $built = false;
    private bool $dirty = false;

    /** Whether the sync in progress has moved a row ({@see rememberSync()}). */
    private bool $wrote = false;

    private function __construct(
        private readonly PDO $pdo,
        private readonly string $module,
    ) {
        $this->latched = !$this->createSchema();
        if (!$this->latched) {
            $this->seedTrustFromMarker();
        }
    }

    /**
     * Open the index on the session store's connection. Never throws: a
     * database without FTS5 (or one that refused the DDL for any other
     * structural reason) comes back latched, and the caller degrades.
     *
     * @param string $module test seam — the FTS5 module name to attempt
     */
    public static function new(PDO $pdo, string $module = 'fts5'): self
    {
        return new self($pdo, $module);
    }

    /** False once the latch is set; while false every method is a no-op or null. */
    public function available(): bool
    {
        return !$this->latched;
    }

    /**
     * Test seam: arm (or disarm with null) an observer fired at the top of
     * every {@see syncMessages()} body — the pin for "the rebuild sweep runs
     * inside a transaction". Keep the callable side-effect-free: an observer
     * that throws lands in the sync's catch and marks the index dirty, so
     * tests collect values and assert them outside.
     */
    public static function observeSyncsForTesting(?callable $observer): void
    {
        self::$syncObserver = $observer;
    }

    /**
     * Test seam: arm (or disarm with null) an observer fired once per body
     * hashed by a sync — the pin for "an unchanged re-save hashes nothing".
     * Same side-effect-free rule as {@see observeSyncsForTesting()}.
     */
    public static function observeHashesForTesting(?callable $observer): void
    {
        self::$hashObserver = $observer;
    }

    /**
     * Test seam: arm (or disarm with null) a one-shot failure of the FTS
     * row write for a message, landing after that row's anchor writes.
     */
    public static function failFtsInsertForTesting(?string $messageId): void
    {
        self::$failFtsInsertFor = $messageId;
    }

    /**
     * True until this process has swept the transcripts (the first body
     * search of a process the on-disk marker does not vouch for pays for it):
     * no marker, a marker from a different {@see INDEX_VERSION}, a durably
     * recorded failed sync, or a failure seen since the last sweep.
     */
    public function needsRebuild(): bool
    {
        return !$this->latched && (!$this->built || $this->dirty);
    }

    /**
     * The store calls this after a successful {@see clearAll()}-plus-sweep,
     * inside the sweep's last transaction: the marker lands atomically with
     * the index it vouches for. A sync failure the sweep swallowed is written
     * into the marker as `dirty = 1` instead of being cleared away — this
     * process answers from what it has (retrying a broken sweep on every
     * search is the 128 s freeze all over again), and the NEXT process reads
     * the durable flag and re-sweeps.
     */
    public function markBuilt(): void
    {
        if ($this->latched) {
            return;
        }

        $this->writeMarker($this->dirty);
        $this->built = true;
        $this->dirty = false;
        // The sweep fed bodies decoded from disk, not the live history's
        // strings, so its memo would only pin those copies in memory.
        $this->synced = [];
    }

    /**
     * Upsert $bodies — message id => body text — as the session's CURRENT
     * indexed set: unchanged messages (the same body this process last
     * synced, else an equal hash) are untouched, changed
     * ones keep their rowid and replace their FTS row, vanished ones (a
     * rewind shortened the transcript) leave both tables. An empty body
     * indexes nothing, and a message id that never had a row simply gets one.
     *
     * Never throws: a failed sync records the index dirty DURABLY for the
     * next rebuild, because a search index is never worth failing a save over
     * — the same law that keeps {@see MemorySearchIndex::sync()} off the note
     * writer's error path. A sync that had already moved rows when it stopped
     * also strikes the session's search generation: the partial cannot be
     * left standing with the generation it did not finish earning.
     *
     * @param array<string, string> $bodies
     */
    public function syncMessages(string $sessionId, array $bodies): void
    {
        if ($this->latched) {
            return;
        }

        try {
            $observer = self::$syncObserver;
            if ($observer !== null) {
                $observer();
            }
            $this->syncMessagesInside($sessionId, $bodies);
        } catch (\Throwable) {
            // A sync that stopped part-way left the table somewhere between
            // the memo and the bodies; the next save reads it fresh. If the
            // attempt had already moved rows, its generation cannot move
            // with the row it did not finish writing: strike the session's
            // row so no connection's memo vouches for the half-written table.
            unset($this->synced[$sessionId]);
            if ($this->wrote) {
                $this->invalidateSyncGeneration($sessionId);
            }
            $this->recordDirty();
        }
    }

    /**
     * Apply a change set to the session's indexed rows instead of handing
     * over the whole set: $upserts (message id => body) are written exactly
     * as {@see syncMessages()} writes a body, and $deleted message ids leave
     * both tables. The store builds both from the rows a save actually
     * changed, so a one-row append costs one row here, not a walk of every
     * message id in a long history.
     *
     * A delta is only as good as the state it applies to, so it is refused
     * (false) unless this process's record of the session's rows still holds
     * by the same checks {@see syncMessages()} makes; the caller then hands
     * over the full set. Otherwise true, and like {@see syncMessages()} it
     * never throws: a delta that fails part-way marks the index dirty.
     *
     * $untouched is the caller's word that this connection has written
     * nothing at all since the session's last sync committed (the store
     * knows: `total_changes()` has not moved). Together with an unmoved
     * `data_version` the table is then exactly as that sync left it, and the
     * count/highest-id read, an index walk over every row of the session, is
     * skipped.
     *
     * @param array<array-key, string> $upserts
     * @param list<array-key>          $deleted
     */
    public function syncMessageDelta(string $sessionId, array $upserts, array $deleted, bool $untouched = false): bool
    {
        if ($this->latched) {
            return true;
        }

        $memo = $this->synced[$sessionId] ?? null;
        if ($memo === null) {
            return false;
        }

        try {
            $dataVersion = $this->dataVersion();
            $holds = $untouched
                ? $memo['version'] === $dataVersion
                : $this->memoHolds($sessionId, $memo, $dataVersion);
            if (!$holds) {
                return false;
            }

            $observer = self::$syncObserver;
            if ($observer !== null) {
                $observer();
            }

            // Detached before the edits so the row map is changed in place
            // rather than copied; a failure below leaves no memo behind.
            unset($this->synced[$sessionId]);
            $rows = $memo['rows'];
            $maxId = $memo['maxId'];
            $generation = $memo['generation'];
            unset($memo);
            $this->wrote = false;

            $dropped = [];
            $maxDropped = false;
            foreach ($upserts as $messageId => $raw) {
                $messageId = (string) $messageId;
                $current = $rows[$messageId] ?? null;
                $row = $this->syncRow($sessionId, $messageId, (string) $raw, $current);
                if ($row !== null) {
                    $rows[$messageId] = $row;
                    $maxId = max($maxId, $row['id']);
                } elseif ($current !== null) {
                    // The body went empty: an unindexed message keeps no row.
                    $dropped[] = $current['id'];
                    $maxDropped = $maxDropped || $current['id'] === $maxId;
                    unset($rows[$messageId]);
                }
            }
            foreach ($deleted as $messageId) {
                $messageId = (string) $messageId;
                $current = $rows[$messageId] ?? null;
                if ($current === null) {
                    continue;
                }
                $dropped[] = $current['id'];
                $maxDropped = $maxDropped || $current['id'] === $maxId;
                unset($rows[$messageId]);
            }
            $this->dropRows($dropped);

            if ($maxDropped) {
                $maxId = $rows === [] ? 0 : max(array_column($rows, 'id'));
            }
            $this->rememberSync($sessionId, $dataVersion, $maxId, $rows, $generation);
        } catch (\Throwable) {
            unset($this->synced[$sessionId]);

            // Same debt the full sync keeps: rows moved without earning a generation.
            if ($this->wrote) {
                $this->invalidateSyncGeneration($sessionId);
            }

            $this->recordDirty();
        }

        return true;
    }

    /**
     * Ranked body search: best-matching sessions first (bm25, lower is
     * better), each with a snippet of its best hit. Null means "this index
     * cannot answer" — latched, or a query with no indexable words — which
     * the caller reads as "fall back to LIKE"; an empty array is a real
     * answer meaning nothing matched.
     *
     * @return list<array{session_id: string, snippet: string}>|null
     */
    public function search(string $query): ?array
    {
        if ($this->latched) {
            return null;
        }
        $match = MemorySearchIndex::matchExpression($query);
        if ($match === null) {
            return null;
        }

        try {
            $stmt = $this->pdo->prepare(
                ' SELECT anchor.session_id AS session_id,'
                . ' snippet(session_messages_fts, 2, \'[\', \']\', \'…\', 12) AS snippet'
                . ' FROM session_messages_fts'
                . ' INNER JOIN session_message_rows AS anchor ON anchor.id = session_messages_fts.rowid'
                . ' WHERE session_messages_fts MATCH ?'
                . ' ORDER BY bm25(session_messages_fts) LIMIT ?'
            );
            $stmt->execute([$match, self::MESSAGE_CAP]);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $stmt->closeCursor();
        } catch (\PDOException $error) {
            if (self::isLockContention($error)) {
                return null;
            }
            $this->dirty = true;

            return null;
        } catch (\Throwable) {
            $this->dirty = true;

            return null;
        }

        // bm25 refuses a subquery context, so the fold to one row per
        // session happens here: rows arrive best-hit-first, the first row a
        // session owns is its entry, and iteration order is the rank.
        return self::foldRanked($rows, self::SESSION_CAP);
    }

    /**
     * Open the index over a session database for READING only (
     * the model-facing `Memory` recall). Null means there is nothing to ask:
     * the database file does not exist, or the connect itself failed — the
     * caller answers "no session index is available", never a throw.
     *
     * The connection is a second one beside the store's own; that is safe
     * because WAL readers never block on a writer and the opening's DDL is
     * `IF NOT EXISTS` — on a database another process is mid-build with, the
     * statements no-op or wait out the busy timeout, and {@see create()}
     * latches the index exactly as it would for the store. Trust, as always,
     * comes from the persisted marker: a database the sweep has not vouched
     * for answers {@see needsRebuild()} true, and the reader is expected to
     * say "not built yet" rather than serve a partial table as an answer.
     */
    public static function openForReadOnly(string $dbPath): ?self
    {
        if (!is_file($dbPath)) {
            return null;
        }

        try {
            $pdo = SqliteConnect::open($dbPath);
            // Same 64 MiB page cache the store's own connection runs (its
            // transcripts are what this reader loads); per-store doctrine —
            // the connect arm never arms it.
            $pdo->exec('PRAGMA cache_size=-64000');
        } catch (\Throwable) {
            return null;
        }

        return self::new($pdo);
    }

    /**
     * Ranked body search scoped to ONE project root, excluding one session
     * : the model-facing recall leg. $cwd is the launch's root in
     * the same raw form {@see EnhancedSessionStore::createSession()} stores
     * (`getcwd() ?: null`), matched with `=` against the sessions table — the
     * law the picker's own `latestResumableSessionScoped` already keeps;
     * null answers across every root. $excludeSessionId drops that session's
     * rows from the results entirely; the current session must never surface
     * its own transcript back to the model as "a past session".
     *
     * Null semantics are {@see search()}'s: latched, wordless, or locked out
     * means "cannot answer". The fold keeps each session's best hit and
     * stops at $limit — the read leg wants a handful of lines, not 200.
     *
     * @return list<array{session_id: string, snippet: string}>|null
     */
    public function searchScoped(string $query, ?string $cwd, ?string $excludeSessionId, int $limit): ?array
    {
        if ($this->latched) {
            return null;
        }
        $match = MemorySearchIndex::matchExpression($query);
        if ($match === null) {
            return null;
        }

        $sql = ' SELECT anchor.session_id AS session_id,'
            . " snippet(session_messages_fts, 2, '[', ']', '…', 12) AS snippet"
            . ' FROM session_messages_fts'
            . ' INNER JOIN session_message_rows AS anchor ON anchor.id = session_messages_fts.rowid'
            . ' INNER JOIN sessions AS owner ON owner.id = anchor.session_id'
            . ' WHERE session_messages_fts MATCH ?';
        $params = [$match];
        if ($cwd !== null) {
            $sql .= ' AND owner.cwd = ?';
            $params[] = $cwd;
        }
        if ($excludeSessionId !== null && $excludeSessionId !== '') {
            $sql .= ' AND anchor.session_id <> ?';
            $params[] = $excludeSessionId;
        }
        $sql .= ' ORDER BY bm25(session_messages_fts) LIMIT ?';
        $params[] = self::MESSAGE_CAP;

        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $stmt->closeCursor();
        } catch (\PDOException $error) {
            if (self::isLockContention($error)) {
                return null;
            }
            $this->dirty = true;

            return null;
        } catch (\Throwable) {
            $this->dirty = true;

            return null;
        }

        return self::foldRanked($rows, max(1, $limit));
    }

    /**
     * The ranked-message fold, one entry per session keeping its first (best)
     * hit, shared by {@see search()} and {@see searchScoped()}.
     *
     * @param list<array<string, mixed>> $rows
     *
     * @return list<array{session_id: string, snippet: string}>
     */
    private static function foldRanked(array $rows, int $cap): array
    {
        $ranked = [];
        foreach ($rows as $row) {
            $sessionId = (string) $row['session_id'];
            if (isset($ranked[$sessionId])) {
                continue;
            }
            $ranked[$sessionId] = ['session_id' => $sessionId, 'snippet' => (string) $row['snippet']];
            if (count($ranked) >= $cap) {
                break;
            }
        }

        return array_values($ranked);
    }

    /**
     * Drop every indexed row of $ids from BOTH tables. The FK cascade
     * already took `session_message_rows`; the FTS table is virtual and
     * un-cascaded, so this is where a deleted session's text actually goes,
     * and leaving it to the garbage pass alone would keep searchable bodies
     * of a session the user deleted.
     *
     * @param list<string> $ids
     */
    public function forgetSessions(array $ids): void
    {
        if ($this->latched || $ids === []) {
            return;
        }

        foreach ($ids as $id) {
            unset($this->synced[(string) $id]);
        }

        try {
            foreach (array_chunk($ids, self::CHUNK) as $chunk) {
                $placeholders = $this->placeholders(count($chunk));
                foreach (['session_messages_fts', 'session_message_rows', 'session_search_syncs'] as $table) {
                    $stmt = $this->pdo->prepare("DELETE FROM {$table} WHERE session_id IN ({$placeholders})");
                    $stmt->execute(array_map('strval', $chunk));
                    $stmt->closeCursor();
                }
            }
        } catch (\Throwable) {
            $this->dirty = true;
        }
    }

    /**
     * Reclaim FTS rows whose anchor row is gone (cascade deletes reach the
     * anchor but never the virtual table). Space reclamation only — reads
     * inner-join the anchor, so nothing stale is searchable before this runs.
     */
    public function collectGarbage(): void
    {
        if ($this->latched) {
            return;
        }

        try {
            $this->pdo->exec('DELETE FROM session_messages_fts WHERE rowid NOT IN (SELECT id FROM session_message_rows)');
        } catch (\Throwable) {
            // A garbage pass that failed leaves no trustworthy build state
            // to advertise: the marker is cleared here, and on the in-sweep
            // path markBuilt re-writes it as dirty=1 in the same transaction
            // — either way, the next launch sweeps again. An un-reclaimed
            // table is merely fat; one this pass could not complete is not.
            $this->dirty = true;
            $this->clearMarkerRow();
        }
    }

    /** Empty both tables (the rebuild sweep starts from here). */
    public function clearAll(): void
    {
        if ($this->latched) {
            return;
        }

        $this->synced = [];
        $this->pdo->exec('DELETE FROM session_messages_fts');
        $this->pdo->exec('DELETE FROM session_message_rows');
        $this->pdo->exec('DELETE FROM session_search_syncs');
        // An emptied table with a surviving built marker would tell the next
        // process its history is indexed when every row is gone.
        $this->clearMarkerRow();
    }

    /**
     * Take the session's indexed rows as this process's record of its last
     * sync, for a session it just opened from disk: $bodies is the opened
     * transcript's message id => body. The next save then hands over only
     * the rows it changed ({@see syncMessageDelta()}), where it would
     * otherwise read and hash every body of the history to diff the whole
     * set.
     *
     * Trusted only when the session's sync generation is on record — a sync
     * of it committed with the transcript it indexed, and a sync that failed
     * part-way struck it — and the table holds a row for exactly the message
     * ids $bodies indexes, which catches a transcript saved while this index
     * could not sync. A body that changed under an unchanged id would still
     * pass, and that is the failure the durable dirty marker records for the
     * next rebuild. Bodies are not hashed here: each row's body is unknown
     * to the record until a save hands it over, exactly as after a fallback
     * read in {@see syncedRows()}. A session this process already holds a
     * record of keeps it. Never throws: without the record the next save
     * syncs in full, as before.
     *
     * @param array<array-key, string> $bodies
     */
    public function adoptSession(string $sessionId, array $bodies): void
    {
        if ($this->latched || isset($this->synced[$sessionId])) {
            return;
        }

        try {
            // Version first: a commit after it shows as a moved version, and
            // the generation then decides whether the rows read below hold.
            $dataVersion = $this->dataVersion();
            $generation = $this->generation($sessionId);
            if ($generation === null) {
                return;
            }

            $stmt = $this->statement('SELECT message_id, id, hash FROM session_message_rows WHERE session_id = ?');
            $stmt->execute([$sessionId]);
            $rows = [];
            $maxId = 0;
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $id = (int) $row['id'];
                $rows[(string) $row['message_id']] = ['id' => $id, 'hash' => (string) $row['hash'], 'body' => null];
                $maxId = max($maxId, $id);
            }
            $stmt->closeCursor();

            $indexed = 0;
            foreach ($bodies as $messageId => $body) {
                if (self::capBody($body) === '') {
                    continue;
                }
                if (!isset($rows[(string) $messageId])) {
                    return;
                }
                $indexed++;
            }
            if ($indexed !== count($rows)) {
                return;
            }

            $this->synced[$sessionId] = [
                'version' => $dataVersion,
                'generation' => $generation,
                'count' => count($rows),
                'maxId' => $maxId,
                'rows' => $rows,
            ];
            while (count($this->synced) > self::MAX_SYNCED_SESSIONS) {
                array_shift($this->synced);
            }
        } catch (\Throwable) {
            unset($this->synced[$sessionId]);
        }
    }

    /**
     * Drop every remembered sync. The store calls this when a transaction
     * that carried a sync rolled back: the memo would otherwise describe
     * rows the database never kept, and a rolled-back in-place edit moves
     * neither the count nor the highest id the fingerprint checks.
     */
    public function forgetSyncState(): void
    {
        $this->synced = [];
    }

    /**
     * @param array<string, string> $bodies
     */
    private function syncMessagesInside(string $sessionId, array $bodies): void
    {
        $dataVersion = $this->dataVersion();
        // The memo's generation stands only when the memo vouched for the
        // rows; otherwise the table's own is read back.
        $generation = null;
        $rows = $this->syncedRows($sessionId, $dataVersion, $generation);
        $this->wrote = false;

        /** @var array<string, array{id: int, hash: string, body: ?string}> $next */
        $next = [];
        $maxId = 0;
        foreach ($bodies as $messageId => $raw) {
            $messageId = (string) $messageId;
            $row = $this->syncRow($sessionId, $messageId, (string) $raw, $rows[$messageId] ?? null);
            if ($row !== null) {
                $next[$messageId] = $row;
                $maxId = max($maxId, $row['id']);
            }
        }

        // Deletions by identity diff: a row the table holds that this save
        // neither kept nor wrote (a rewind shortened the transcript, or the
        // body went empty) leaves both tables.
        $this->dropRows(array_map(static fn(array $row): int => $row['id'], array_diff_key($rows, $next)));

        // The table now holds exactly $next for this session, so its count
        // and its highest id are the fingerprint the next sync checks.
        $this->rememberSync($sessionId, $dataVersion, $maxId, $next, $generation);
    }

    /**
     * Bring one message's anchor and FTS rows in line with $raw and answer
     * what {@see $synced} should remember for it, or null when the capped
     * body is empty and the message is not indexed. $current is the row the
     * table holds for it (null for none); an empty body leaves that row for
     * the caller to drop.
     *
     * @param array{id: int, hash: string, body: ?string}|null $current
     *
     * @return array{id: int, hash: string, body: string}|null
     */
    private function syncRow(string $sessionId, string $messageId, string $raw, ?array $current): ?array
    {
        // The steady-state skip: the body this row was last synced from is
        // still the body handed in. For a Message that never changed it is
        // the very same string (`===` compares the pointer first), so an
        // unchanged row costs no hash and no read.
        if ($current !== null && $current['body'] === $raw) {
            return ['id' => $current['id'], 'hash' => $current['hash'], 'body' => $raw];
        }

        $body = self::capBody($raw);
        if ($body === '') {
            return null;
        }
        $hash = $this->hashBody($body);
        if ($current !== null && $current['hash'] === $hash) {
            return ['id' => $current['id'], 'hash' => $hash, 'body' => $raw];
        }

        $this->wrote = true;
        if ($current === null) {
            $this->statement('INSERT INTO session_message_rows (session_id, message_id, hash) VALUES (?, ?, ?)')
                ->execute([$sessionId, $messageId, $hash]);
            $rowid = (int) $this->pdo->lastInsertId();
        } else {
            $this->statement('DELETE FROM session_messages_fts WHERE rowid = ?')->execute([$current['id']]);
            $this->statement('UPDATE session_message_rows SET hash = ? WHERE id = ?')->execute([$hash, $current['id']]);
            $rowid = $current['id'];
        }
        $this->maybeFailFtsInsertForTesting($messageId);
        $this->statement('INSERT INTO session_messages_fts (rowid, session_id, message_id, body) VALUES (?, ?, ?, ?)')
            ->execute([$rowid, $sessionId, $messageId, $body]);

        return ['id' => $rowid, 'hash' => $hash, 'body' => $raw];
    }

    /**
     * Consume the armed test failure, if this is the row it was armed for.
     */
    private function maybeFailFtsInsertForTesting(string $messageId): void
    {
        $fail = self::$failFtsInsertFor;
        if ($fail !== null && $fail === $messageId) {
            self::$failFtsInsertFor = null;
            throw new \PDOException('injected search row failure');
        }
    }

    /**
     * A sync that stopped part-way must not leave its generation behind to
     * vouch for it: the partial rows' fingerprint (count/highest-id) cannot
     * tell another connection's memo what changed, so the session's row is
     * deleted and every memo reads the table fresh. Best effort — a delete
     * the database refused leaves the dirty marker as the only signal, the
     * pre-generation shape of the same failure.
     */
    private function invalidateSyncGeneration(string $sessionId): void
    {
        try {
            $stmt = $this->pdo->prepare('DELETE FROM session_search_syncs WHERE session_id = ?');
            $stmt->execute([$sessionId]);
        } catch (\Throwable) {
            // The dirty marker stands as the durable ask for the rebuild.
        }
    }

    /**
     * Remove anchor rows (by rowid) and their FTS rows from both tables.
     *
     * @param array<array-key, int> $ids
     */
    private function dropRows(array $ids): void
    {
        foreach (array_chunk(array_values($ids), self::CHUNK) as $chunk) {
            $this->wrote = true;
            // Ids are ints read back from the table, never user text.
            $list = implode(',', $chunk);
            $this->pdo->exec("DELETE FROM session_messages_fts WHERE rowid IN ({$list})");
            $this->pdo->exec("DELETE FROM session_message_rows WHERE id IN ({$list})");
        }
    }

    /**
     * Record $rows as exactly what the table holds for $sessionId, most
     * recently synced last so the bound evicts the stalest session first.
     *
     * @param array<string, array{id: int, hash: string, body: ?string}> $rows
     */
    private function rememberSync(string $sessionId, string $dataVersion, int $maxId, array $rows, ?int $generation): void
    {
        unset($this->synced[$sessionId]);
        if ($this->wrote || $generation === null) {
            // A new generation for a sync that moved a row, in the sync's own
            // transaction, so another process's memo of this session stops
            // vouching for it. A sync that moved nothing leaves every memo
            // as true as it was, and writes nothing.
            $generation = $this->wrote ? null : $this->generation($sessionId);
            if ($generation === null) {
                $this->statement('INSERT OR REPLACE INTO session_search_syncs (session_id) VALUES (?)')->execute([$sessionId]);
                $generation = (int) $this->pdo->lastInsertId();
            }
        }
        $this->synced[$sessionId] = [
            'version' => $dataVersion,
            'generation' => $generation,
            'count' => count($rows),
            'maxId' => $maxId,
            'rows' => $rows,
        ];
        while (count($this->synced) > self::MAX_SYNCED_SESSIONS) {
            array_shift($this->synced);
        }
    }

    /**
     * One prepared statement per SQL text for the life of this index: the
     * per-row writes run for every changed row of every save, and they all
     * share one connection whose schema does not change under them.
     */
    private function statement(string $sql): \PDOStatement
    {
        return $this->statements[$sql] ??= $this->pdo->prepare($sql);
    }

    /**
     * The session's anchor rows as this sync should diff against, without
     * reading them when {@see $synced} can still vouch for the table.
     *
     * The memo is trusted only when BOTH hold. No other connection synced
     * this session in between: either `PRAGMA data_version` has not moved,
     * or it has (another session's save, in a fleet nearly always) but the
     * session's sync generation is still the one the memo recorded (another
     * process's rebuild renumbers every row and empties the generations; its
     * save of the same session rewrites hashes in place and takes a new
     * generation). And the session's `COUNT(*)`/`MAX(id)` still match,
     * which catches what our own connection did outside this class: a
     * session delete or prune takes the anchor rows by FK cascade without
     * calling here, and AUTOINCREMENT means any re-insert shows as a higher
     * id. Both reads stay on the `(session_id, message_id)` index; neither
     * touches a body.
     *
     * When either check fails the rows are read again, and a memo row whose
     * id and hash still match the table keeps its remembered body, so even
     * the fallback hashes only bodies it cannot vouch for. $generation is set
     * to the memo's generation when the memo vouched, else null.
     *
     * @return array<string, array{id: int, hash: string, body: ?string}>
     */
    private function syncedRows(string $sessionId, string $dataVersion, ?int &$generation = null): array
    {
        $generation = null;
        $memo = $this->synced[$sessionId] ?? null;
        if ($memo !== null && $this->memoHolds($sessionId, $memo, $dataVersion)) {
            $generation = $memo['generation'];

            return $memo['rows'];
        }

        $stmt = $this->pdo->prepare('SELECT message_id, id, hash FROM session_message_rows WHERE session_id = ?');
        $stmt->execute([$sessionId]);
        $rows = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $messageId = (string) $row['message_id'];
            $id = (int) $row['id'];
            $hash = (string) $row['hash'];
            $known = $memo['rows'][$messageId] ?? null;
            $rows[$messageId] = [
                'id' => $id,
                'hash' => $hash,
                'body' => $known !== null && $known['id'] === $id && $known['hash'] === $hash ? $known['body'] : null,
            ];
        }
        $stmt->closeCursor();

        return $rows;
    }

    /**
     * Whether $memo still describes the table: see {@see syncedRows()} for
     * why both the `data_version` and the count/highest-id pair are needed.
     *
     * @param array{version: string, generation: int, count: int, maxId: int, rows: array<string, array{id: int, hash: string, body: ?string}>} $memo
     */
    private function memoHolds(string $sessionId, array $memo, string $dataVersion): bool
    {
        if ($memo['version'] !== $dataVersion && $this->generation($sessionId) !== $memo['generation']) {
            return false;
        }

        $stmt = $this->statement('SELECT COUNT(*), COALESCE(MAX(id), 0) FROM session_message_rows WHERE session_id = ?');
        $stmt->execute([$sessionId]);
        $fingerprint = $stmt->fetch(PDO::FETCH_NUM);
        $stmt->closeCursor();

        return is_array($fingerprint)
            && (int) $fingerprint[0] === $memo['count']
            && (int) $fingerprint[1] === $memo['maxId'];
    }

    /** $sessionId's sync generation, or null when no sync of it is on record. */
    private function generation(string $sessionId): ?int
    {
        $stmt = $this->statement('SELECT generation FROM session_search_syncs WHERE session_id = ?');
        $stmt->execute([$sessionId]);
        $generation = $stmt->fetchColumn();
        $stmt->closeCursor();

        return $generation === false ? null : (int) $generation;
    }

    private function dataVersion(): string
    {
        $stmt = $this->pdo->query('PRAGMA data_version');
        $version = (string) $stmt->fetchColumn();
        $stmt->closeCursor();

        return $version;
    }

    private function hashBody(string $body): string
    {
        $observer = self::$hashObserver;
        if ($observer !== null) {
            $observer();
        }

        return hash('sha256', $body);
    }

    /**
     * Both CREATEs of the side table. False means the latch; true means the
     * tables exist and are empty-or-populated on disk.
     *
     * `no such module` is the honest FTS5-absent answer (the same reading
     * {@see MemorySearchIndex::open()} makes). Any other throw — a locked or
     * corrupt database — latches too: this runs on a connection whose other
     * DDL already succeeded, so anything left is structural for the process,
     * and LIKE is always available.
     */
    private function createSchema(): bool
    {
        try {
            // FTS first: if the module is absent this throws BEFORE the
            // anchor table is made, so a latched database is left exactly as
            // the LIKE-only path would have left it — no orphan tables, and
            // "byte-unchanged" is true of the schema as well as the reads.
            $this->pdo->exec(
                'CREATE VIRTUAL TABLE IF NOT EXISTS session_messages_fts USING '
                . $this->module
                . " (session_id UNINDEXED, message_id UNINDEXED, body, tokenize = 'porter unicode61')"
            );
            $this->pdo->exec('
                CREATE TABLE IF NOT EXISTS session_message_rows (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    session_id TEXT NOT NULL,
                    message_id TEXT NOT NULL,
                    hash TEXT NOT NULL,
                    UNIQUE (session_id, message_id),
                    FOREIGN KEY (session_id) REFERENCES sessions(id) ON DELETE CASCADE
                )
            ');
            // Each session's sync generation: every sync of a session takes a
            // fresh AUTOINCREMENT id here (never reused, so a rebuild that
            // empties the table cannot hand an old number back). Another
            // connection's commit — in a fleet, nearly every save — moves
            // `data_version` whichever session it wrote; an unmoved
            // generation is what tells this process that none of those
            // commits synced THIS session, so its memo still holds.
            $this->pdo->exec('
                CREATE TABLE IF NOT EXISTS session_search_syncs (
                    generation INTEGER PRIMARY KEY AUTOINCREMENT,
                    session_id TEXT NOT NULL UNIQUE,
                    FOREIGN KEY (session_id) REFERENCES sessions(id) ON DELETE CASCADE
                )
            ');
            // The build marker, last: a database that latched above
            // takes no new table at all, exactly as the LIKE-only path would
            // have left it. One row, rowid 1, rewritten by every markBuilt.
            $this->pdo->exec('
                CREATE TABLE IF NOT EXISTS session_search_meta (
                    version INTEGER NOT NULL,
                    built_at TEXT NOT NULL,
                    dirty INTEGER NOT NULL
                )
            ');

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Cut a body to {@see MAX_BODY_BYTES} without splitting a UTF-8 sequence:
     * the tokenizer and snippet both assume valid text, and a dangling
     * lead byte at the cap would corrupt the last token for a word nobody
     * will ever search.
     */
    private static function capBody(string $body): string
    {
        if (strlen($body) <= self::MAX_BODY_BYTES) {
            return $body;
        }
        $cut = substr($body, 0, self::MAX_BODY_BYTES);
        for ($trim = 0; $trim < 4 && !mb_check_encoding($cut, 'UTF-8'); $trim++) {
            $cut = substr($cut, 0, -1);
        }

        return mb_check_encoding($cut, 'UTF-8') ? $cut : '';
    }

    /**
     * Adopt the on-disk build state. Only a marker for this exact
     * {@see INDEX_VERSION} with `dirty = 0` vouches for the tables; anything
     * else — absent (pre-C-SES-2 database or one that was just emptied),
     * mismatched, or a recorded failure — leaves this process asking for the
     * one sweep, which is what it did before the marker existed.
     */
    private function seedTrustFromMarker(): void
    {
        $marker = $this->readMarker();
        if ($marker === null || $marker['version'] !== self::INDEX_VERSION || $marker['dirty'] !== 0) {
            return;
        }

        $this->built = true;
        $this->dirty = false;
    }

    /**
     * @return array{version: int, dirty: int}|null
     */
    private function readMarker(): ?array
    {
        try {
            $row = $this->pdo->query('SELECT version, dirty FROM session_search_meta WHERE rowid = 1')
                ->fetch(PDO::FETCH_ASSOC);
        } catch (\Throwable) {
            return null;
        }

        return is_array($row)
            ? ['version' => (int) $row['version'], 'dirty' => (int) $row['dirty']]
            : null;
    }

    /**
     * Write the build state in the caller's transaction — for a successful
     * sweep that is the sweep's last chunk commit, so a reader can never see
     * "vouched" beside a half-swept table. A marker write that fails merely
     * buys the next process one more sweep.
     */
    private function writeMarker(bool $dirty): void
    {
        try {
            $stmt = $this->pdo->prepare(
                'INSERT OR REPLACE INTO session_search_meta (rowid, version, built_at, dirty) VALUES (1, ?, ?, ?)'
            );
            $stmt->execute([self::INDEX_VERSION, gmdate('Y-m-d H:i:s'), $dirty ? 1 : 0]);
        } catch (\Throwable) {
            // Degrade-not-fail, same law as the index body: a marker the
            // database refused is a rebuild the next process pays for.
        }
    }

    /**
     * A failed sync is recorded durably, not just in this process: the next
     * launch reads `dirty = 1` and re-sweeps instead of answering from a
     * table this one knows is suspect. No marker row to flip means the
     * database was never (or is no longer) vouched — the absence already
     * asks for the sweep.
     */
    private function recordDirty(): void
    {
        $this->dirty = true;

        try {
            $stmt = $this->pdo->prepare('UPDATE session_search_meta SET dirty = 1 WHERE rowid = 1');
            $stmt->execute();
        } catch (\Throwable) {
            // The in-process flag stands on its own; losing only the durable
            // copy re-asks the next process the same question it must ask of
            // any database whose marker write once failed anyway.
        }
    }

    /** Drop the vouch (the sweep's markBuilt re-issues it atomically). */
    private function clearMarkerRow(): void
    {
        try {
            $this->pdo->exec('DELETE FROM session_search_meta WHERE rowid = 1');
        } catch (\Throwable) {
            // A marker this call could not delete is overwritten whole by the
            // next successful sweep's markBuilt — stale vouches never outrank
            // a rebuild actually completing.
        }
    }

    /**
     * SQLITE_BUSY (5) / SQLITE_LOCKED (6): "another writer is on it right
     * now" — a read the lock schedule refused, not a table gone wrong. The
     * caller's LIKE degrade answers this search; the index keeps its trust.
     */
    private static function isLockContention(\PDOException $error): bool
    {
        return in_array((int) ($error->errorInfo[1] ?? 0), [5, 6], true);
    }

    private function placeholders(int $count): string
    {
        $mark = \chr(63);

        return implode(',', array_fill(0, $count, $mark));
    }
}
