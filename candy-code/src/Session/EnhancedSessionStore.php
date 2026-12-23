<?php

declare(strict_types=1);

namespace SugarCraft\Code\Session;

use PDO;
use React\Promise\PromiseInterface;
use SugarCraft\Async\CancellationSource;
use SugarCraft\Code\Diagnostics\RuntimeNoticeSink;
use SugarCraft\Code\Message;
use SugarCraft\Code\Share\JsonlTranscriptWriter;
use SugarCraft\Code\Tui\LoopBlame;
use SugarCraft\Code\Usage;
use SugarCraft\Code\Util\TokenTracker;
use SugarCraft\Code\Workspace\ShadowGarbageCollector;
use SugarCraft\Code\Workspace\WorkspaceCheckpointer;

/**
 * SQLite session persistence with enhanced metadata tracking and checkpointing.
 *
 * This class uses composition (wrapping) rather than inheritance to extend
 * SessionStore with columns for session summary, tasks, modified files,
 * agent states, and checkpoint snapshots to enable meaningful session
 * resumption, context replay, and /rewind functionality.
 *
 * Mirrors charmbracelet/crush enhanced session storage.
 */
final class EnhancedSessionStore
{
    private PDO $pdo;

    /** Wrapped session store for base session operations. */
    private SessionStore $sessionStore;

    /**
     * The SES-2 body-search side table over the same connection — created
     * once the enhanced schema is in place, latched for the process when
     * SQLite has no FTS5 (never a reason the store itself cannot open).
     */
    private SessionSearchIndex $searchIndex;

    private ReceivedSends $receivedSends;

    /**
     * C-SES-8.g: the JSONL mirror this store was told to feed after each
     * committed transcript save — null unless {@see attachJsonlMirror()} was
     * called, which only the launch wiring does, and only when the
     * `transcriptJsonl` setting is on. Null is the whole story when it is
     * off: no journal, no extra work on the save path.
     */
    private ?JsonlTranscriptWriter $jsonlMirror = null;

    public function __construct(private readonly string $dbPath, string $ftsModule = 'fts5')
    {
        /** @var \WeakMap<object, string> */
        $this->messageHashes = new \WeakMap();

        // Use umask 0077 before touching filesystem to ensure database files
        // are created with restrictive permissions (same as SessionStore).
        $previousUmask = umask(0077);
        try {
            // Create the base session store for fundamental session operations.
            // This initializes the base schema (sessions, messages, tool_calls).
            $this->sessionStore = new SessionStore($dbPath);

            // Share the same PDO connection for enhanced tables.
            // Both stores use the same SQLite database file.
            $this->pdo = $this->sessionStore->pdo();
            $this->ledgers = CheckpointLedgers::new($this->pdo);
            $this->newerFormat = NewerFormatGuard::new($this->pdo);

            $this->applyWalDiscipline();

            $this->initEnhancedSchema();
            $this->receivedSends = ReceivedSends::new($this->pdo);
            $this->receivedSends->createTable();
            $this->searchIndex = SessionSearchIndex::new($this->pdo, $ftsModule);
        } finally {
            umask($previousUmask);
        }
    }

    /**
     * D20: confirm the WAL transition SessionStore's constructor blind-executed,
     * then apply the rest of the WAL discipline on THIS connection.
     *
     * Why a read-back and not just another exec: `PRAGMA journal_mode=WAL`
     * ANSWERS with the mode it settled on — the only honest evidence the
     * transition took rather than the pragma having silently gone nowhere.
     * A filesystem that cannot host the -wal/-shm sidecars (NFS/SMB-style
     * mounts without working shared memory or POSIX locking) refuses the
     * transition inside SessionStore's own exec, which raises before this
     * method ever runs: the store-open fails LOUDLY with the SQLite error.
     * There is deliberately no silent downgrade to rollback journaling — a
     * session database whose durability story the caller cannot see is worse
     * than one that refuses to open, so the operator moves ~/.candy-code to a
     * local filesystem instead.
     *
     * In-memory databases answer `journal_mode` with 'memory': there are no
     * sidecar files to restrict and an fsync policy is moot on RAM, so the
     * non-'wal' branch below is the documented, exercised fallback — quiet by
     * design. `synchronous=NORMAL` rides the WAL answer only: it is a
     * per-connection pragma (a reopened connection falls back to SQLite's
     * FULL default), and NORMAL keeps WAL's cheap-commits speed while
     * crash-safety still comes from the log itself.
     */
    private function applyWalDiscipline(): void
    {
        $observed = (string) $this->pdo->query('PRAGMA journal_mode=WAL')->fetchColumn();

        if ($observed !== 'wal') {
            // 'memory' for the in-memory shapes this store accepts, or on any
            // future build an answer other than 'wal': synchronous and the
            // sidecar restriction both PRESUPPOSE WAL, so they are skipped
            // together rather than half-applied.
            return;
        }

        $this->pdo->exec('PRAGMA synchronous=NORMAL');
        $this->restrictWalSidecars();
    }

    /**
     * The WAL triplet IS session data: the -wal file holds committed rows
     * until the next checkpoint and the -shm file indexes it, so all three
     * carry the same privacy requirement as the main database file. SQLite
     * creates the sidecars lazily, and under the 0077 umask this constructor
     * already holds they are BORN 0600; stripping any group or world bits on
     * every open (and verifying the strip actually took) closes the window
     * where a sidecar left behind by a looser umask, or hand-edited, outlives
     * the store's promise.
     *
     * The restriction is STRIP-ONLY, never a grant: it keeps whatever access
     * the OWNER already had and removes only access beyond the owner. An
     * unconditional chmod to 0600 would hand write access back to a sidecar
     * its owner had deliberately made read-only — which is exactly how a
     * refused WAL transition could resurrect as a silent successful write.
     *
     * @throws \RuntimeException when a sidecar exists but still carries
     *                           access beyond its owner after the attempt
     *                           (chmod refused, or the re-read disagrees):
     *                           the restriction must actually apply, and a
     *                           caller needs to know when it did not.
     */
    private function restrictWalSidecars(): void
    {
        if (!\SugarCraft\Core\Util\FileMode::enforced()) {
            return; // Windows: no mode bits to strip, and fileperms() always reads 0666
        }
        foreach (['-wal', '-shm'] as $suffix) {
            $sidecar = $this->dbPath . $suffix;
            if (!is_file($sidecar)) {
                continue; // lazily created by SQLite; absence is not a failure
            }

            clearstatcache(true, $sidecar);
            $perms = @fileperms($sidecar);
            if ($perms === false) {
                throw new \RuntimeException(sprintf(
                    'Could not read the mode of the WAL sidecar %s.',
                    $sidecar,
                ));
            }

            if (($perms & 0177) === 0) {
                continue; // already owner-only: nothing to strip, nothing to touch
            }

            // $perms & 0600 preserves the owner's own bits; it can only ever
            // remove group/world access, never add anything.
            if (!@chmod($sidecar, $perms & 0600)) {
                throw new \RuntimeException(sprintf(
                    'Could not restrict the WAL sidecar %s to owner-only mode.',
                    $sidecar,
                ));
            }

            clearstatcache(true, $sidecar);
            $after = @fileperms($sidecar);
            if ($after === false || ($after & 0177) !== 0) {
                throw new \RuntimeException(sprintf(
                    'The WAL sidecar %s still carries access beyond its owner (observed %s).',
                    $sidecar,
                    $after === false ? 'unreadable' : substr(sprintf('%o', $after), -4),
                ));
            }
        }
    }

    /**
     * The database file this store is open on — the address `shares`
     * (COMPARISON §6.5) publishes into, so the TUI act and the serve reader
     * resolve the same file without either re-deriving `~/.candy-code`.
     */
    public function path(): string
    {
        return $this->dbPath;
    }

    /**
     * The shared PDO connection, for callers that must read per-connection
     * state the store itself set (the WAL discipline: journal mode and the
     * synchronous policy live on THIS handle, not on a fresh reopen).
     * Mirrors {@see SessionStore::pdo()}.
     */
    public function pdo(): PDO
    {
        return $this->pdo;
    }

    /**
     * Take the single-writer lock on $sessionId, or null when
     * another TUI holds it. See {@see SessionLock} for what the lock is and why
     * a failure to lock opens the session writable rather than read-only.
     *
     * The lock files live in a `sessions/` directory beside this database, so
     * a launch on the default store locks under `~/.candy-code/sessions/` and
     * a store built on a scratch path keeps its locks in that scratch tree. An
     * in-memory database has nowhere to put one, and is unenforced.
     */
    public function lockSession(string $sessionId): ?SessionLock
    {
        return SessionLock::acquire($this->lockDirectory(), $sessionId);
    }

    /**
     * The pid recorded by whoever holds $sessionId's lock, for the read-only
     * notice; null when unknown. Informational only.
     */
    public function sessionLockHolder(string $sessionId): ?int
    {
        return SessionLock::holderPid($this->lockDirectory(), $sessionId);
    }

    /**
     * The pid of a process that holds $sessionId's lock RIGHT NOW, or null
     * when nobody does — the probe destructive verbs gate on (sugar_issues.md
     * ISS-079), where {@see sessionLockHolder()} cannot be trusted because a
     * lock file outlives its writer between a crash and the next open.
     *
     * HOW IT ASKS without disturbing anybody: the lock is the flock, so the
     * only honest question is "can I take it?". A probe that takes it has, in
     * the meantime, proven no one else held it, and releases immediately —
     * the same unlink-then-reacquire race the lock's own retry loop tolerates
     * is bounded here by the verb continuing microseconds later. A refused
     * acquire means a live holder, and the pid it records (file-read, so it
     * can still be mid-write — the worst the answer can be wrong is the
     * number beside a refusal that was correctly issued).
     */
    public function liveLockHolder(string $sessionId): ?int
    {
        $lock = $this->lockSession($sessionId);
        if ($lock !== null) {
            $lock->release();

            return null;
        }

        return $this->sessionLockHolder($sessionId);
    }

    private function lockDirectory(): ?string
    {
        if ($this->dbPath === '' || $this->dbPath === ':memory:' || str_starts_with($this->dbPath, 'file::memory:')) {
            return null;
        }

        return \dirname($this->dbPath) . '/' . SessionLock::DIRECTORY;
    }

    // =======================================================================
    // Delegation to SessionStore (base session operations)
    // =======================================================================

    public function createSession(
        string $id,
        string $provider,
        string $model,
        ?string $systemPrompt = null,
        ?string $name = null,
        ?string $cwd = null,
        ?string $gitBranch = null,
    ): void {
        $this->sessionStore->createSession($id, $provider, $model, $systemPrompt, $name, $cwd, $gitBranch);
    }

    /** @see SessionStore::createChildSession() */
    public function createChildSession(
        string $parentId,
        SessionKind $kind,
        ?string $agent,
        ?string $parentCallId,
        string $provider,
        string $model,
        ?string $name = null,
    ): string {
        return $this->sessionStore->createChildSession($parentId, $kind, $agent, $parentCallId, $provider, $model, $name);
    }

    public function session(string $id): ?array
    {
        return $this->sessionStore->session($id);
    }

    /**
     * BC forwarder for the pre-rename accessor name.
     *
     * @deprecated The `get`-prefixed form breaks the house bare-accessor
     *     convention; kept only as a BC forwarder. Use
     *     {@see self::session()} instead. REMOVED-IN: 2.0.0.
     */
    public function getSession(string $id): ?array { return $this->session($id); }

    public function sessionByName(string $name): ?array
    {
        return $this->sessionStore->sessionByName($name);
    }

    /**
     * BC forwarder for the pre-rename accessor name.
     *
     * @deprecated The `get`-prefixed form breaks the house bare-accessor
     *     convention; kept only as a BC forwarder. Use
     *     {@see self::sessionByName()} instead. REMOVED-IN: 2.0.0.
     */
    public function getSessionByName(string $name): ?array { return $this->sessionByName($name); }

    /** @see SessionStore::renameSession() */
    public function renameSession(string $id, string $name, TitleSource $source = TitleSource::User): bool
    {
        return $this->sessionStore->renameSession($id, $name, $source);
    }

    /** @see SessionStore::renameSessionIfUnnamed() */
    public function renameSessionIfUnnamed(string $id, string $name): bool
    {
        return $this->sessionStore->renameSessionIfUnnamed($id, $name);
    }

    /** @see SessionStore::channelIdentity() */
    public function channelIdentity(string $id): ?string
    {
        return $this->sessionStore->channelIdentity($id);
    }

    /** @see SessionStore::isGuarded() */
    public function isGuarded(string $id): ?bool
    {
        return $this->sessionStore->isGuarded($id);
    }

    /** @see SessionStore::guardSession() */
    public function guardSession(string $id): bool
    {
        return $this->sessionStore->guardSession($id);
    }

    /** @see SessionStore::clearSessionName() */
    public function clearSessionName(string $id): bool
    {
        return $this->sessionStore->clearSessionName($id);
    }

    /** @see SessionStore::setPinned() */
    public function setPinned(string $id, bool $pinned): bool
    {
        return $this->sessionStore->setPinned($id, $pinned);
    }

    /** @see SessionStore::archive() */
    public function archive(string $id): bool
    {
        return $this->sessionStore->archive($id);
    }

    /** @see SessionStore::unarchive() */
    public function unarchive(string $id): bool
    {
        return $this->sessionStore->unarchive($id);
    }

    /** @see SessionStore::markSubAgentStatus() */
    public function markSubAgentStatus(string $id, string $status): bool
    {
        return $this->sessionStore->markSubAgentStatus($id, $status);
    }

    /** @see SessionStore::recordTurn() */
    public function recordTurn(string $id, string $prompt): bool
    {
        return $this->sessionStore->recordTurn($id, $prompt);
    }

    /**
     * Fork $id into a new session that carries its whole conversation:
     * transcript, checkpoints, the blobs both reference, and its meta.
     *
     * Delegating straight to {@see SessionStore::forkSession()} copied only
     * the legacy `messages`/`tool_calls` tables, which nothing writes any
     * more, so every fork started EMPTY (audit SES-2): `/fork` handed its
     * background session an id with no stored history, and `/rewind` on a
     * `/branch` said "No checkpoints available". It also made the first save
     * under the new id re-intern every message one INSERT at a time, the
     * multi-second `/branch` freeze of audit 15b-21; with the blobs copied
     * here that save finds every message already on disk.
     *
     * One transaction for the lot, so a fork is never visible half-copied.
     *
     * @see SessionStore::forkSession() for the parent link and $kind
     */
    public function forkSession(string $id, SessionKind $kind = SessionKind::Branch): string
    {
        try {
            $newId = $this->writeTransaction(function () use ($id, $kind): string {
                $this->newerFormat->refuse($id);
                $newId = $this->sessionStore->forkSession($id, $kind);
                $this->copySessionState($id, $newId);

                return $newId;
            });
        } catch (\Throwable $e) {
            $this->discardWorkspaceRefOps();
            throw $e;
        }
        // The fork's checkpoints name refs of their own (see
        // copySessionState()); they are created once the rows are committed.
        $this->flushWorkspaceRefOps();

        return $newId;
    }

    /**
     * Copy every enhanced-table row of $fromId onto $toId.
     *
     * Blobs are keyed by session (`UNIQUE(session_id, hash)`), so the fork
     * gets its own copies under new ids — sharing the parent's rows would let
     * the parent's blob GC, or deleting the parent, delete messages the fork's
     * checkpoints still name. Every copied envelope is therefore rewritten to
     * the new ids; see {@see remapEnvelope()}.
     */
    private function copySessionState(string $fromId, string $toId): void
    {
        $this->pdo->prepare('
            INSERT INTO checkpoint_blobs (session_id, hash, payload)
            SELECT ?, hash, payload FROM checkpoint_blobs WHERE session_id = ? ORDER BY id
        ')->execute([$toId, $fromId]);

        $stmt = $this->pdo->prepare('
            SELECT o.id AS old_id, n.id AS new_id
            FROM checkpoint_blobs o
            JOIN checkpoint_blobs n ON n.session_id = ? AND n.hash = o.hash
            WHERE o.session_id = ?
        ');
        $stmt->execute([$toId, $fromId]);
        /** @var array<int, int> $idMap */
        $idMap = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $idMap[(int) $row['old_id']] = (int) $row['new_id'];
        }

        $stmt = $this->pdo->prepare('
            SELECT "index", state_data, created_at, undone, context_ledger, prompt_id FROM checkpoints WHERE session_id = ? ORDER BY "index" ASC
        ');
        $stmt->execute([$fromId]);
        // The redo stack comes along (item 3.A-2): a branch taken right after
        // a rewind can still /redo, from its own copies of the rows — each
        // with the ledger it was taken with (roadmap 2.2-2).
        $insert = $this->pdo->prepare('
            INSERT INTO checkpoints (session_id, "index", state_data, created_at, undone, context_ledger, prompt_id) VALUES (?, ?, ?, ?, ?, ?, ?)
        ');
        $remapLedger = $this->ledgers->copy($fromId, $toId);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $stateData = $this->remapEnvelope((string) $row['state_data'], $idMap);
            // A workspace snapshot is pinned per session (item 3.A-1): the
            // branch gets its own ref to the same commit, so deleting or
            // rewinding either session never unpins the other's files.
            $workspace = $this->workspaceOf($stateData);
            if (WorkspaceCheckpointer::isCaptured($workspace)) {
                $ref = WorkspaceCheckpointer::refFor($toId, (int) $row['index']);
                $this->pendingRefCopies[] = [$workspace, $ref];
                $stateData = $this->withWorkspace($stateData, ['ref' => $ref] + $workspace);
            }
            // Index and created_at are kept: the branch's `/rewind` steps back
            // through the same turns, taken when they were taken.
            $insert->execute([
                $toId,
                (int) $row['index'],
                $stateData,
                $row['created_at'],
                (int) $row['undone'],
                $remapLedger($row['context_ledger'] === null ? null : (string) $row['context_ledger']),
                $row['prompt_id'],
            ]);
        }

        $stmt = $this->pdo->prepare('SELECT state_data FROM session_transcripts WHERE session_id = ?');
        $stmt->execute([$fromId]);
        $transcript = $stmt->fetchColumn();
        $stmt->closeCursor();
        if (\is_string($transcript)) {
            $this->pdo->prepare('
                INSERT INTO session_transcripts (session_id, state_data, updated_at) VALUES (?, ?, ?)
            ')->execute([$toId, $this->remapEnvelope($transcript, $idMap), gmdate('Y-m-d H:i:s')]);
        }

        // Roadmap 2.2-2: the branch starts with the pruning state its copied
        // transcript was being sent with, so its first turn sends the same
        // projected bytes the parent's next one would have.
        $stmt = $this->pdo->prepare('SELECT ledger_json FROM context_ledgers WHERE session_id = ?');
        $stmt->execute([$fromId]);
        $ledger = $stmt->fetchColumn();
        $stmt->closeCursor();
        if (\is_string($ledger)) {
            $this->pdo->prepare('INSERT INTO context_ledgers (session_id, ledger_json, updated_at) VALUES (?, ?, ?)')
                ->execute([$toId, OlderBuildGuard::marked($ledger), gmdate('Y-m-d H:i:s')]);
        }

        // last_activity is the fork's, not the parent's: it was used just now.
        $this->pdo->prepare('
            INSERT INTO session_meta (session_id, summary, tasks, modified_files, agent_states, last_activity)
            SELECT ?, summary, tasks, modified_files, agent_states, ? FROM session_meta WHERE session_id = ?
        ')->execute([$toId, gmdate('Y-m-d H:i:s'), $fromId]);
    }

    /**
     * $stateData with its envelope's blob ids translated through $idMap.
     *
     * Decoded to `stdClass`, not to arrays, so an empty JSON object in the
     * saved state re-encodes as `{}` rather than collapsing to `[]`; with the
     * same flags {@see encodeJson()} wrote it with, every byte outside the id
     * list round-trips unchanged. An inline (pre-envelope) row has no ids and
     * is copied verbatim, but for the mark every row this build inserts
     * starts with ({@see OlderBuildGuard}). An id with no row in the parent — an already
     * unreadable checkpoint — maps to 0, which stays unreadable in the fork
     * instead of borrowing a row that is not the fork's.
     *
     * @param array<int, int> $idMap parent blob id => fork blob id
     */
    private function remapEnvelope(string $stateData, array $idMap): string
    {
        $decoded = json_decode($stateData, false);
        if (
            !$decoded instanceof \stdClass
            || !self::isEnvelopeVersion($decoded->{self::CHECKPOINT_ENVELOPE_VERSION} ?? null)
            || !\is_array($decoded->{self::CHECKPOINT_ENVELOPE_MESSAGES} ?? null)
        ) {
            return OlderBuildGuard::marked($stateData);
        }

        $decoded->{self::CHECKPOINT_ENVELOPE_MESSAGES} = array_map(
            static fn (mixed $id): int => $idMap[(int) $id] ?? 0,
            $decoded->{self::CHECKPOINT_ENVELOPE_MESSAGES},
        );

        return OlderBuildGuard::marked(self::encodeJson($decoded));
    }

    /**
     * {@see SessionStore::immediateTransaction()}, plus the one piece of
     * in-memory state a rollback has to undo: {@see internMessages()} records
     * blob ids in {@see $blobIds} as it inserts them, and a rolled-back
     * insert would leave those ids cached with no row behind them — the next
     * save would then write an envelope naming blobs that do not exist.
     *
     * @template T
     * @param \Closure(): T $work
     * @return T
     */
    private function writeTransaction(\Closure $work): mixed
    {
        try {
            return $this->sessionStore->immediateTransaction($work);
        } catch (\Throwable $e) {
            $this->forgetAllInternedBlobs();
            // The rows are gone with the write, and their ids will be given
            // out again: never let one be collected as this process's own.
            $this->insertedBlobIds = [];
            $this->replacedBlobIds = [];
            // The save's index sync may have run before the rollback; its
            // memo must not outlive the rows it describes.
            $this->searchIndex->forgetSyncState();
            throw $e;
        }
    }

    public function updateSession(string $id): void
    {
        $this->sessionStore->updateSession($id);
    }

    /**
     * Store $ledger as $sessionId's context ledger (roadmap 2.2-2), replacing
     * the one before. A session the store does not have is refused by the
     * foreign key, which this reports as false rather than throwing: a
     * ledger is a cache-stability aid, never worth failing a turn over.
     */
    public function saveContextLedger(string $sessionId, \SugarCraft\Code\Context\Pruning\ContextLedger $ledger): bool
    {
        try {
            $this->newerFormat->refuse($sessionId);
            $this->pdo->prepare('
                INSERT INTO context_ledgers (session_id, ledger_json, updated_at) VALUES (?, ?, ?)
                ON CONFLICT(session_id) DO UPDATE SET ledger_json = excluded.ledger_json, updated_at = excluded.updated_at
            ')->execute([$sessionId, OlderBuildGuard::marked(self::encodeJson($ledger->toArray())), gmdate('Y-m-d H:i:s')]);
        } catch (\Throwable) {
            return false;
        }

        return true;
    }

    /**
     * $sessionId's context ledger, or null when none was ever saved. A row
     * that does not decode reads as an empty ledger
     * ({@see \SugarCraft\Code\Context\Pruning\ContextLedger::fromArray()}
     * is lenient): losing a prune costs context, never the session.
     */
    public function loadContextLedger(string $sessionId): ?\SugarCraft\Code\Context\Pruning\ContextLedger
    {
        $stmt = $this->pdo->prepare('SELECT ledger_json FROM context_ledgers WHERE session_id = ?');
        $stmt->execute([$sessionId]);
        $json = $stmt->fetchColumn();
        $stmt->closeCursor();
        if (!\is_string($json)) {
            return null;
        }

        try {
            $raw = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            $raw = null;
        }

        return \SugarCraft\Code\Context\Pruning\ContextLedger::fromArray($raw);
    }

    /**
     * Inside a write: make the ledger the checkpoint row matching $where was
     * taken with the session's current one. A row taken before checkpoints
     * carried a ledger leaves the current ledger as it is.
     *
     * @param list<int|string> $params
     */
    private function restoreCheckpointLedger(string $sessionId, string $where, array $params): void
    {
        $stmt = $this->pdo->prepare('SELECT context_ledger FROM checkpoints WHERE ' . $where . ' LIMIT 1');
        $stmt->execute($params);
        $stored = $stmt->fetchColumn();
        $stmt->closeCursor();
        $json = \is_string($stored) ? $this->ledgers->load($stored) : null;
        if ($json === null) {
            return;
        }

        $this->pdo->prepare('
            INSERT INTO context_ledgers (session_id, ledger_json, updated_at) VALUES (?, ?, ?)
            ON CONFLICT(session_id) DO UPDATE SET ledger_json = excluded.ledger_json, updated_at = excluded.updated_at
        ')->execute([$sessionId, OlderBuildGuard::marked($json), gmdate('Y-m-d H:i:s')]);
    }

    /**
     * @see SessionStore::deleteSession() for what happens to children
     *
     * @return list<string> the deleted ids, $id first
     */
    public function deleteSession(string $id, bool $withChildren = false): array
    {
        // Read before the delete: the FK cascade takes the checkpoint rows,
        // and with them the only record of which refs pin their snapshots.
        $workspaces = $this->workspaceRefsBySession();
        $deleted = $this->sessionStore->deleteSession($id, $withChildren);
        $dropped = [];
        foreach ($deleted as $deletedId) {
            array_push($dropped, ...($workspaces[$deletedId] ?? []));
        }
        array_push($this->pendingRefDrops, ...$dropped);
        $this->flushWorkspaceRefOps();
        self::collectShadows($dropped);
        // The FK cascade took these sessions' checkpoint_blobs rows with them,
        // so every id this instance had interned for them is now dangling.
        // See internMessages(): ANY blob deletion has to invalidate the cache,
        // not just the GC's own.
        foreach ($deleted as $deletedId) {
            $this->forgetInternedBlobs($deletedId);
        }
        $this->adoptOwnBlobEpoch();
        // SES-2: the FK cascade took the anchor rows, but the FTS table is
        // virtual and un-cascaded — a deleted session's text leaves here or
        // it stays searchable after the session itself is gone.
        $this->searchIndex->forgetSessions($deleted);

        return $deleted;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listSessions(int $limit = 20): array
    {
        return $this->sessionStore->listSessions($limit);
    }

    public function addMessage(string $sessionId, array $message): int
    {
        return $this->sessionStore->addMessage($sessionId, $message);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function messages(string $sessionId): array
    {
        return $this->sessionStore->messages($sessionId);
    }

    /**
     * BC forwarder for the pre-rename accessor name.
     *
     * @deprecated The `get`-prefixed form breaks the house bare-accessor
     *     convention; kept only as a BC forwarder. Use
     *     {@see self::messages()} instead. REMOVED-IN: 2.0.0.
     */
    public function getMessages(string $sessionId): array { return $this->messages($sessionId); }

    public function addToolCall(string $sessionId, int $messageId, array $toolCall): void
    {
        $this->sessionStore->addToolCall($sessionId, $messageId, $toolCall);
    }

    public function pruneSessions(int $daysOld = 30, ?string $exemptSessionId = null): int
    {
        $workspaces = $this->workspaceRefsBySession();
        $pruned = $this->sessionStore->pruneSessions($daysOld, $exemptSessionId);
        if ($pruned > 0) {
            // Same cascade as deleteSession(), for a set of ids the caller
            // never named.
            $this->forgetAllInternedBlobs();
            $this->adoptOwnBlobEpoch();
            // The same goes for the refs pinning the pruned sessions'
            // workspace snapshots: whichever sessions are gone now drop theirs.
            if ($workspaces !== []) {
                $placeholders = implode(',', array_fill(0, \count($workspaces), '?'));
                $stmt = $this->pdo->prepare("SELECT id FROM sessions WHERE id IN ({$placeholders})");
                $stmt->execute(array_map('strval', array_keys($workspaces)));
                $alive = array_flip(array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
                $dropped = [];
                foreach ($workspaces as $sessionId => $refs) {
                    if (!isset($alive[(string) $sessionId])) {
                        array_push($dropped, ...$refs);
                    }
                }
                array_push($this->pendingRefDrops, ...$dropped);
                $this->flushWorkspaceRefOps();
                self::collectShadows($dropped);
            }
            // SES-2: the pruned ids were never named, so their anchor rows
            // left by FK cascade and their FTS rows left by nothing — the
            // garbage pass reclaims the text those cascades cannot reach.
            $this->searchIndex->collectGarbage();
        }

        return $pruned;
    }

    /**
     * @return array<int, array{id: string, name: ?string, updated_at: string, messages: int}>
     */
    public function pruneReport(): array
    {
        return $this->sessionStore->pruneReport();
    }

    private function initEnhancedSchema(): void
    {
        $this->pdo->exec('
            CREATE TABLE IF NOT EXISTS session_meta (
                session_id TEXT PRIMARY KEY,
                summary TEXT DEFAULT \'\',
                tasks TEXT DEFAULT \'[]\',
                modified_files TEXT DEFAULT \'[]\',
                agent_states TEXT DEFAULT \'[]\',
                last_activity DATETIME DEFAULT CURRENT_TIMESTAMP,
                FOREIGN KEY (session_id) REFERENCES sessions(id) ON DELETE CASCADE
            )
        ');

        // Index for efficient last_activity queries (session index sorted by recency)
        $this->pdo->exec('
            CREATE INDEX IF NOT EXISTS idx_session_meta_last_activity
            ON session_meta(last_activity DESC)
        ');

        // Checkpoints table for /rewind functionality
        $this->pdo->exec('
            CREATE TABLE IF NOT EXISTS checkpoints (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                session_id TEXT NOT NULL,
                "index" INTEGER NOT NULL,
                state_data TEXT NOT NULL,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                undone INTEGER NOT NULL DEFAULT 0,
                FOREIGN KEY (session_id) REFERENCES sessions(id) ON DELETE CASCADE
            )
        ');

        // The redo stack (item 3.A-2): a rewind marks rows instead of
        // deleting them — see restoreCheckpoint(). An older database gains
        // the column the next time it is opened; every existing row is live.
        $checkpointColumns = array_column(
            $this->pdo->query('PRAGMA table_info(checkpoints)')->fetchAll(PDO::FETCH_ASSOC),
            'name',
        );
        if (!\in_array('undone', $checkpointColumns, true)) {
            $this->pdo->exec('ALTER TABLE checkpoints ADD COLUMN undone INTEGER NOT NULL DEFAULT 0');
        }
        // Roadmap 2.2-2: the session's context ledger as each checkpoint was
        // taken, so `/rewind`, `/undo` and `/redo` put back the pruning state
        // that matches the conversation they restore (DCP §13.2 B). NULL on
        // every row written before it existed: restoring one keeps the
        // current ledger, which the next turn syncs against the rows.
        if (!\in_array('context_ledger', $checkpointColumns, true)) {
            $this->pdo->exec('ALTER TABLE checkpoints ADD COLUMN context_ledger TEXT');
        }
        // The prompt a checkpoint was taken for, so a snapshot can say which
        // prompts a rewind reaches without reading any state. NULL on every
        // row written before it existed: checkpointPrompts() reads those.
        if (!\in_array('prompt_id', $checkpointColumns, true)) {
            $this->pdo->exec('ALTER TABLE checkpoints ADD COLUMN prompt_id TEXT');
        }
        // Counts a row's moves on and off the redo stack, for the trigger that
        // tells an older build's rewind by its not counting (OlderBuildGuard).
        if (!\in_array('undone_moves', $checkpointColumns, true)) {
            $this->pdo->exec('ALTER TABLE checkpoints ADD COLUMN undone_moves INTEGER NOT NULL DEFAULT 0');
        }

        $this->migrateCheckpointIndexUnique();

        // Content-addressed message bodies shared by every checkpoint of a
        // session — see saveCheckpoint() for why checkpoints stopped storing
        // the conversation inline. Created here rather than in a one-shot
        // migration because initEnhancedSchema() runs on every construction,
        // so an existing database picks the table up the next time it opens
        // and keeps reading its old inline checkpoints meanwhile.
        $this->pdo->exec('
            CREATE TABLE IF NOT EXISTS checkpoint_blobs (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                session_id TEXT NOT NULL,
                hash TEXT NOT NULL,
                payload TEXT NOT NULL,
                UNIQUE (session_id, hash),
                FOREIGN KEY (session_id) REFERENCES sessions(id) ON DELETE CASCADE
            )
        ');

        $this->ledgers->createTable();

        // The blob epoch: a counter every deletion from checkpoint_blobs
        // moves, whatever deleted it — a checkpoint GC, a session delete's
        // FK cascade, `gc --clean`, or another candy-code build entirely,
        // because the trigger lives in the file, not in this class. Another
        // connection's commit invalidates this process's interned blob ids
        // only when it deleted blobs, and the epoch is how a save tells that
        // commit apart from the many that only wrote other sessions (see
        // forgetInternedBlobsIfStale()). Created here, so an older database
        // gains it the next time it opens.
        $this->pdo->exec('
            CREATE TABLE IF NOT EXISTS store_epochs (
                name TEXT PRIMARY KEY,
                value INTEGER NOT NULL
            )
        ');
        // The row is born at the first deletion rather than seeded here: an
        // insert at open would be a write, and a store opened over a file it
        // may only read must not need one. No row reads as epoch 0.
        $this->pdo->exec("
            CREATE TRIGGER IF NOT EXISTS checkpoint_blobs_epoch AFTER DELETE ON checkpoint_blobs
            BEGIN
                INSERT INTO store_epochs (name, value) VALUES ('" . self::BLOB_EPOCH . "', 1)
                ON CONFLICT (name) DO UPDATE SET value = value + 1;
            END
        ");

        // The conversation as it stands NOW, one row per session, rewritten
        // whenever the transcript changes — what a resume loads. Checkpoints
        // cannot stand in for it: they are taken as a turn is SENT, so the
        // newest one never holds the reply that turn produced. Messages are
        // interned into checkpoint_blobs exactly as a checkpoint's are, so a
        // save only writes what is new.
        $this->pdo->exec('
            CREATE TABLE IF NOT EXISTS session_transcripts (
                session_id TEXT PRIMARY KEY,
                state_data TEXT NOT NULL,
                updated_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                FOREIGN KEY (session_id) REFERENCES sessions(id) ON DELETE CASCADE
            )
        ');

        // The session's context ledger (roadmap 2.2-2, DCP §13.2 B): what the
        // turns have pruned or summarised out of the model's view, and the
        // refs its tool results keep — the state that lets the next turn send
        // the same projected bytes the last one did. One row per session,
        // rewritten as it changes; the FK cascade deletes it with its session
        // (DCP #557: a ledger outliving its session is a leak).
        $this->pdo->exec('
            CREATE TABLE IF NOT EXISTS context_ledgers (
                session_id TEXT PRIMARY KEY,
                ledger_json TEXT NOT NULL,
                updated_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                FOREIGN KEY (session_id) REFERENCES sessions(id) ON DELETE CASCADE
            )
        ');
        OlderBuildGuard::createTriggers($this->pdo);

        // The durable per-session event log (roadmap O-2b, Appendix O §4.8 /
        // §6.4): every event a host broadcasts as durable is written here
        // first, under a `seq` that is monotonic per session and never reused,
        // so a client that reconnects asks for "everything after seq N" and
        // gets exactly what it missed — across a server restart too, since
        // the next seq is read back from MAX(seq). The primary key IS the
        // replay index (`WHERE session_id = ? AND seq > ?`), so no second
        // index is kept. The FK cascade means a deleted or pruned session
        // takes its events with it, exactly as it takes its checkpoints.
        // Created here because this runs on every construction, so an older
        // database gains the table the next time it is opened.
        $this->pdo->exec('
            CREATE TABLE IF NOT EXISTS session_events (
                session_id TEXT NOT NULL,
                seq INTEGER NOT NULL,
                ts INTEGER NOT NULL,
                type TEXT NOT NULL,
                payload TEXT NOT NULL,
                PRIMARY KEY (session_id, seq),
                FOREIGN KEY (session_id) REFERENCES sessions(id) ON DELETE CASCADE
            ) WITHOUT ROWID
        ');

        // The durable spend ledger (SES-1, plan_comparison §SES-1): one row
        // per accounted provider call, appended at the single accounting
        // choke ({@see \SugarCraft\Code\Host\SpendLedger::account()}) so the
        // TUI and serve — each through ITS OWN sink, {@see \SugarCraft\Code\Chat::usageRecordSink()}
        // and {@see \SugarCraft\Code\Host\SessionHost::usageRecordSink()}, since
        // a SessionHost is not a Chat — write it through one table and one
        // guard without either owning a second append site. Before this
        // table, per-session spend existed only in a per-process
        // TokenTracker: `--continue` restarted `/budget` at $0.00. The token
        // buckets keep Usage's null-is-unreported law (a 0 row means the
        // provider measured zero, a NULL means it said nothing), `unpriced`
        // marks the rows whose model has no rate on file so every dollar
        // rollup can disclose that it bounds from below, and `model` is
        // recorded now so the day×model rollups (OBS-3) ride this table
        // without a second writer. The FK cascade takes a deleted or pruned
        // session's ledger with it, exactly as it takes its events.
        $this->pdo->exec('
            CREATE TABLE IF NOT EXISTS usage_records (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                session_id TEXT NOT NULL,
                ts INTEGER NOT NULL,
                model TEXT,
                total_tokens INTEGER NOT NULL,
                input_tokens INTEGER,
                output_tokens INTEGER,
                cache_read_tokens INTEGER,
                cache_creation_tokens INTEGER,
                reasoning_tokens INTEGER,
                cost_usd REAL NOT NULL,
                unpriced INTEGER NOT NULL DEFAULT 0,
                delegated_tokens INTEGER,
                source TEXT,
                FOREIGN KEY (session_id) REFERENCES sessions(id) ON DELETE CASCADE
            )
        ');
        // C-SES-8.b: the settle-arm attribution `/usage sources` folds over,
        // and the delegated prompt tokens that already ride every Usage and
        // were, until here, recorded nowhere. Both NULL on rows written
        // before this migration — the fold groups them honestly under NULL
        // exactly as a null model groups under the (unrecorded) row.
        $usageColumns = array_column(
            $this->pdo->query('PRAGMA table_info(usage_records)')->fetchAll(PDO::FETCH_ASSOC),
            'name',
        );
        if (!\in_array('delegated_tokens', $usageColumns, true)) {
            $this->pdo->exec('ALTER TABLE usage_records ADD COLUMN delegated_tokens INTEGER');
        }
        if (!\in_array('source', $usageColumns, true)) {
            $this->pdo->exec('ALTER TABLE usage_records ADD COLUMN source TEXT');
        }
        // usageTotals() and the single-session folds read one session's rows
        // by id; the WINDOWED `/usage` folds (OBS-3) filter `ts >= ?` across
        // every session, so the ledger is scanned by two keys and both carry
        // an index (SES-1-P6: the pre-window comment below claimed nothing
        // ever scanned by anything else — the day-grid window quietly began
        // doing exactly that the day OBS-3 shipped).
        $this->pdo->exec('
            CREATE INDEX IF NOT EXISTS idx_usage_records_session
            ON usage_records(session_id)
        ');
        $this->pdo->exec('
            CREATE INDEX IF NOT EXISTS idx_usage_records_ts
            ON usage_records(ts)
        ');

        // The tombstone ledger (SES-1-P5) — the READ side of the door
        // appendUsageRecord() consults before its lazy recreate. The CREATE
        // rides here as well as in SessionStore::initSchema() so either
        // store alone brings a fresh file up to shape; each side's read
        // tolerates the table's absence meanwhile (an old database answers
        // "nothing was ever deleted", the truth until a delete lands).
        $this->pdo->exec('
            CREATE TABLE IF NOT EXISTS session_tombstones (
                id TEXT PRIMARY KEY,
                deleted_at INTEGER NOT NULL
            )
        ');
    }

    /**
     * Make `(session_id, "index")` unique on checkpoints, repairing any
     * duplicates an existing database already holds. Idempotent: it runs on
     * every construction and does nothing once the index exists.
     *
     * Index allocation was `SELECT MAX("index")+1` then `INSERT` with nothing
     * tying the two together, so two processes saving into one session could
     * both take the same index (audit SES-3). With duplicates,
     * `checkpoint()` returned whichever row SQLite met first and
     * `restoreCheckpoint()`'s `"index" >= ?` deleted both. The allocation is
     * now inside `BEGIN IMMEDIATE` ({@see saveCheckpoint()}); this index is
     * the schema-level guarantee behind it.
     *
     * Duplicates are renumbered, not deleted — each is a real snapshot of
     * some turn. Within a session rows are walked in `("index", id)` order and
     * each takes `max(its index, previous + 1)`, which keeps every index that
     * did not collide and shifts only colliding rows and the ones after them.
     * `/rewind` addresses checkpoints by their order (N steps back), never by
     * an absolute index, so the shift is invisible to it.
     *
     * The unique index replaces the old non-unique
     * `idx_checkpoints_session_index (session_id, "index" DESC)`: it covers
     * the same columns, SQLite scans it backwards for the DESC lookups, and
     * keeping both would maintain two identical B-trees on every insert.
     */
    private function migrateCheckpointIndexUnique(): void
    {
        $exists = $this->pdo->query("
            SELECT 1 FROM sqlite_master WHERE type = 'index' AND name = 'idx_checkpoints_session_index_unique'
        ");
        $done = $exists->fetchColumn() !== false;
        $exists->closeCursor();
        if ($done) {
            return;
        }

        $this->sessionStore->immediateTransaction(function (): void {
            $dupes = $this->pdo->query('
                SELECT DISTINCT session_id FROM (
                    SELECT session_id FROM checkpoints GROUP BY session_id, "index" HAVING COUNT(*) > 1
                )
            ')->fetchAll(PDO::FETCH_COLUMN);

            $rows = $this->pdo->prepare('
                SELECT id, "index" FROM checkpoints WHERE session_id = ? ORDER BY "index" ASC, id ASC
            ');
            $renumber = $this->pdo->prepare('UPDATE checkpoints SET "index" = ? WHERE id = ?');
            foreach ($dupes as $sessionId) {
                $rows->execute([(string) $sessionId]);
                $prev = null;
                foreach ($rows->fetchAll(PDO::FETCH_ASSOC) as $row) {
                    $index = $prev === null ? (int) $row['index'] : max((int) $row['index'], $prev + 1);
                    if ($index !== (int) $row['index']) {
                        $renumber->execute([$index, (int) $row['id']]);
                    }
                    $prev = $index;
                }
            }

            $this->pdo->exec('
                CREATE UNIQUE INDEX IF NOT EXISTS idx_checkpoints_session_index_unique
                ON checkpoints(session_id, "index")
            ');
            $this->pdo->exec('DROP INDEX IF EXISTS idx_checkpoints_session_index');
        });
    }

    /**
     * The "always" grants $sessionId was given — the
     * {@see \SugarCraft\Code\Permissions\SessionPermissionMemo} grant-map
     * keys — kept in the `sessions.metadata` JSON under `permissionGrants`,
     * so a resumed session (`--resume`, the picker, a tab) is not asked again
     * what it already answered. [] when the row, the column or the key is
     * missing or unreadable.
     *
     * @return list<string>
     */
    public function permissionGrants(string $sessionId): array
    {
        $stmt = $this->pdo->prepare('SELECT metadata FROM sessions WHERE id = ?');
        $stmt->execute([$sessionId]);
        $raw = $stmt->fetchColumn();
        $metadata = is_string($raw) ? json_decode($raw, true) : null;
        $grants = is_array($metadata) ? ($metadata['permissionGrants'] ?? null) : null;
        if (!is_array($grants)) {
            return [];
        }

        return array_values(array_filter($grants, static fn (mixed $key): bool => is_string($key) && $key !== ''));
    }

    /**
     * Replace $sessionId's remembered grants ({@see permissionGrants()}),
     * keeping the rest of its metadata. False when no such session row
     * exists, or its metadata cannot be read: what is in there may say which
     * chat's limits hold for it ({@see ChannelIdentity}). Does not touch `updated_at`: answering a question is not using
     * the session.
     *
     * @param list<string> $grants
     */
    public function savePermissionGrants(string $sessionId, array $grants): bool
    {
        // One transaction, so a rename that writes the session's
        // {@see ChannelIdentity} meanwhile does not lose it to this copy.
        return $this->sessionStore->immediateTransaction(function () use ($sessionId, $grants): bool {
            $stmt = $this->pdo->prepare('SELECT metadata FROM sessions WHERE id = ?');
            $stmt->execute([$sessionId]);
            $raw = $stmt->fetchColumn();
            if ($raw === false) {
                return false;
            }
            $metadata = ChannelIdentity::decoded(is_string($raw) ? $raw : null);
            if ($metadata === null) {
                return false;
            }
            $metadata['permissionGrants'] = array_values(array_unique(array_filter($grants, 'is_string')));

            $update = $this->pdo->prepare('UPDATE sessions SET metadata = ? WHERE id = ?');

            return $update->execute([
                json_encode($metadata, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
                $sessionId,
            ]);
        });
    }

    /**
     * Get enhanced metadata for a session.
     */
    public function sessionMeta(string $sessionId): ?SessionMeta
    {
        $stmt = $this->pdo->prepare('
            SELECT * FROM session_meta WHERE session_id = ?
        ');
        $stmt->execute([$sessionId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$row) {
            return null;
        }

        return new SessionMeta(
            sessionId: $row['session_id'],
            summary: $row['summary'],
            tasks: json_decode($row['tasks'], true) ?: [],
            modifiedFiles: json_decode($row['modified_files'], true) ?: [],
            agentStates: json_decode($row['agent_states'], true) ?: [],
            // Stored as UTC (see saveSessionMeta()); read back as UTC and
            // shown in the process's zone, so the instant survives the trip.
            lastActivity: (new \DateTimeImmutable((string) $row['last_activity'], new \DateTimeZone('UTC')))
                ->setTimezone(new \DateTimeZone(date_default_timezone_get())),
        );
    }

    /**
     * BC forwarder for the pre-rename accessor name.
     *
     * @deprecated The `get`-prefixed form breaks the house bare-accessor
     *     convention; kept only as a BC forwarder. Use
     *     {@see self::sessionMeta()} instead. REMOVED-IN: 2.0.0.
     */
    public function getSessionMeta(string $sessionId): ?SessionMeta { return $this->sessionMeta($sessionId); }

    /**
     * Save enhanced metadata for a session.
     *
     * `last_activity` is written in UTC whatever zone the caller's DateTime
     * carries. It used to be formatted in that zone, while the column's
     * DEFAULT and every other timestamp in the database is UTC, so
     * {@see listSessionsWithMeta()}'s `COALESCE(last_activity, updated_at)`
     * ordered rows from two clocks an offset apart (audit SES-5).
     */
    public function saveSessionMeta(SessionMeta $meta): void
    {
        $stmt = $this->pdo->prepare('
            INSERT OR REPLACE INTO session_meta
                (session_id, summary, tasks, modified_files, agent_states, last_activity)
            VALUES (?, ?, ?, ?, ?, ?)
        ');
        $stmt->execute([
            $meta->sessionId,
            $meta->summary,
            json_encode($meta->tasks),
            json_encode($meta->modifiedFiles),
            json_encode($meta->agentStates),
            $meta->lastActivity->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
        ]);
    }

    /**
     * @see SessionStore::runCount()
     *
     * @param list<string> $ids
     *
     * @return array<string, int>
     */
    public function runCount(array $ids): array
    {
        return $this->sessionStore->runCount($ids);
    }

    /**
     * @see SessionStore::usedDirectories()
     *
     * @return list<array{cwd: string, lastUsedAt: string, sessions: int}>
     */
    public function usedDirectories(): array
    {
        return $this->sessionStore->usedDirectories();
    }

    /**
     * @see SessionStore::listSessionsFiltered()
     *
     * The SES-2 body-search resolution point: without `bodySearch` this is
     * the LIKE path, untouched; with it, the FTS5 side table answers in bm25
     * rank order with snippets — or, when the module is latched away, the
     * query folds into the LIKE prefilter it degraded to before SES-2, so
     * an FTS5-less box keeps the old answers instead of losing search.
     *
     * @return list<SessionRow>
     */
    public function listSessionsFiltered(SessionQuery $query): array
    {
        if ($query->bodySearch === null) {
            return $this->sessionStore->listSessionsFiltered($query);
        }

        if ($this->searchIndex->needsRebuild() && !$this->rebuildSearchIndex()) {
            return $this->sessionStore->listSessionsFiltered($this->degradeSearch($query));
        }

        $ranked = $this->searchIndex->search($query->bodySearch);
        if ($ranked === null) {
            // Latched, unanswerable-as-full-text, or the sweep just failed:
            // "cannot rank" always answers as LIKE, never as nothing.
            return $this->sessionStore->listSessionsFiltered($this->degradeSearch($query));
        }
        if ($ranked === []) {
            return [];
        }

        return $this->sessionStore->listSessionsRanked($query, $ranked);
    }

    /**
     * The degrade shape (SES-2): body text searched with the name/preview/id
     * LIKE prefilter, $query's own `search` keeping precedence when both
     * were asked for.
     */
    private function degradeSearch(SessionQuery $query): SessionQuery
    {
        return $query->withBodySearch(null)->withSearch($query->search ?? $query->bodySearch);
    }

    /**
     * @see SessionStore::childrenOf()
     *
     * @return list<SessionRow>
     */
    public function childrenOf(string $id): array
    {
        return $this->sessionStore->childrenOf($id);
    }

    /**
     * @see SessionStore::childCount()
     *
     * @param list<string> $ids
     *
     * @return array<string, int>
     */
    public function childCount(array $ids): array
    {
        return $this->sessionStore->childCount($ids);
    }

    /**
     * List sessions with their enhanced metadata, ordered by last activity.
     *
     * @return array<int, array<string, mixed>>
     */
    public function listSessionsWithMeta(int $limit = 20): array
    {
        $stmt = $this->pdo->prepare('
            SELECT s.*, sm.summary, sm.tasks, sm.modified_files, sm.agent_states, sm.last_activity
            FROM sessions s
            LEFT JOIN session_meta sm ON s.id = sm.session_id
            ORDER BY COALESCE(sm.last_activity, s.updated_at) DESC
            LIMIT ?
        ');
        $stmt->execute([$limit]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return array_map(self::decodedMeta(...), $rows);
    }

    /**
     * One page of {@see listSessionsWithMeta()}'s rows and order, kept to
     * $query's filters and `limit` in SQL, so a page costs a page however
     * many sessions there are.
     *
     * $afterId is the last id of the page before: the answer continues below
     * it in the same order (rows of one second are ordered newest row first;
     * with the query's `pinnedFirst`, every pinned one before the others).
     * An id that is gone answers no rows, since there is no place to continue
     * from. Body search is ranked, not ordered by activity, so it stays with
     * {@see listSessionsFiltered()}.
     *
     * @return list<array<string, mixed>>
     */
    public function listByActivity(SessionQuery $query, ?string $afterId = null): array
    {
        [$where, $params] = SessionStore::queryConditions($query);
        $activity = 'COALESCE(sm.last_activity, s.updated_at)';
        // A bare number in ORDER BY would name a column.
        $pinned = $query->pinnedFirst ? 's.pinned' : '(0 + 0)';
        if ($afterId !== null) {
            $stmt = $this->pdo->prepare("
                SELECT {$pinned}, {$activity}, s.rowid FROM sessions s
                LEFT JOIN session_meta sm ON s.id = sm.session_id
                WHERE s.id = ?
            ");
            $stmt->execute([$afterId]);
            $at = $stmt->fetch(PDO::FETCH_NUM);
            $stmt->closeCursor();
            if ($at === false) {
                return [];
            }
            $where[] = "({$pinned}, {$activity}, s.rowid) < (?, ?, ?)";
            array_push($params, (int) $at[0], $at[1], (int) $at[2]);
        }

        $stmt = $this->pdo->prepare("
            SELECT s.*, sm.summary, sm.tasks, sm.modified_files, sm.agent_states, sm.last_activity
            FROM sessions s
            LEFT JOIN session_meta sm ON s.id = sm.session_id
            " . ($where === [] ? '' : 'WHERE ' . implode(' AND ', $where)) . "
            ORDER BY {$pinned} DESC, {$activity} DESC, s.rowid DESC
            LIMIT ?
        ");
        foreach ([...$params, $query->limit] as $i => $value) {
            // The row-value comparison needs the pin and the rowid bound as numbers.
            $stmt->bindValue($i + 1, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $stmt->closeCursor();

        return array_map(self::decodedMeta(...), $rows);
    }

    /**
     * A row joined with its `session_meta`, the JSON columns decoded.
     *
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private static function decodedMeta(array $row): array
    {
        foreach (['tasks', 'modified_files', 'agent_states'] as $column) {
            $row[$column] = $row[$column] ? json_decode($row[$column], true) : [];
        }

        return $row;
    }

    // =======================================================================
    // Checkpoint management (for /rewind functionality)
    // =======================================================================

    /**
     * The DEFAULT of the `maxCheckpoints` setting (roadmap N-P4g);
     * {@see saveCheckpoint()} prunes to {@see maxCheckpoints()}.
     */
    public const MAX_CHECKPOINTS_PER_SESSION = 100;

    /**
     * How many live checkpoints a session keeps before the oldest are pruned:
     * the `maxCheckpoints` setting, else
     * {@see MAX_CHECKPOINTS_PER_SESSION}.
     */
    public static function maxCheckpoints(): int
    {
        return \SugarCraft\Code\Config\Settings\UiSettings::int('maxCheckpoints');
    }

    /**
     * Checkpoint-state key holding the workspace snapshot taken for that turn
     * (item 3.A-1): a {@see WorkspaceCheckpointer} outcome — the pinned
     * commit and the ref pinning it, or why none was taken. Its ref follows
     * its row: pruned and deleted rows drop theirs, a row a rewind sets aside
     * keeps its own until the redo stack is discarded, and a `/branch` copy
     * gets one of its own.
     */
    public const CHECKPOINT_WORKSPACE_KEY = 'workspaceRef';

    /** Directory beside the database that holds shadow repositories. */
    public const SHADOW_DIRECTORY = 'checkpoints';

    /**
     * `checkpoints.undone` (item 3.A-2). A rewind does not delete the rows it
     * steps back over: it marks them UNDONE, which puts them on the redo
     * stack, and — the first time, when there is no stack yet — records the
     * state it left as one more row marked REDO_TIP above them all. Every
     * reader but the redo surface sees LIVE rows only, so to `/rewind`,
     * `listCheckpoints()` and a resume a marked row is gone exactly as a
     * deleted one was. The next checkpoint saved deletes them for real.
     *
     * A FILES_KEPT row is no step of that stack: it holds the files a restore
     * was about to overwrite when no stack row does ({@see keepFiles()}). Its
     * mark is below zero because a version that does not know it takes every
     * row above zero for the stack, and with a stack there saves nothing before
     * its own `/undo`.
     */
    private const CHECKPOINT_LIVE = 0;
    private const CHECKPOINT_UNDONE = 1;
    private const CHECKPOINT_REDO_TIP = 2;
    private const CHECKPOINT_FILES_KEPT = -1;

    /** In a checkpoint's state: the `[id, ref]` of the prompt it was taken for. */
    public const CHECKPOINT_PROMPT_KEY = 'promptRow';

    /**
     * What {@see checkpointPrompts()} read of the rows that carry no
     * `prompt_id`, by row id, which is never used again.
     *
     * @var array<int, array{0: string|null, 1: string}>
     */
    private array $unnamedPrompts = [];

    /** In a FILES_KEPT row: the snapshot the files were then restored to. */
    private const FILES_RESTORED_TO_KEY = 'filesRestoredTo';

    /** @var array<string, true> root + reason pairs already announced */
    private static array $announcedMissingSnapshots = [];

    /** SES-1: whether this process has yet told the user the ledger refused a row. */
    private static bool $announcedDroppedUsage = false;

    /**
     * Snapshot refs of rows the current write deleted, dropped once it
     * commits — never inside the write lock, and never for a rolled-back one.
     *
     * @var list<array<string, mixed>>
     */
    private array $pendingRefDrops = [];

    /**
     * `[snapshot, new ref]` pairs a `/branch` copy needs pinned once it commits.
     *
     * @var list<array{0: array<string, mixed>, 1: string}>
     */
    private array $pendingRefCopies = [];

    /**
     * Envelope key marking a `state_data` payload as message-referencing
     * rather than a full inline snapshot. Its presence is what distinguishes
     * the two on read; rows written before this existed have no such key and
     * are still decoded verbatim.
     *
     * Version 1 names the stored bodies and nothing else: each body is the
     * whole row. Version 2 adds {@see CHECKPOINT_ENVELOPE_FLAGS}. Both are
     * read, always; version 1 is still what a list with no flag to record is
     * written as, since the two then say the same thing.
     */
    private const CHECKPOINT_ENVELOPE_VERSION = '__cpv';

    /** Envelope key holding the ordered list of `checkpoint_blobs.id`. */
    public const CHECKPOINT_ENVELOPE_MESSAGES = '__cpm';

    /** Envelope key holding the rest of the chat state, `messages` nulled. */
    public const CHECKPOINT_ENVELOPE_STATE = '__cps';

    /** Version 2's envelope key: what {@see RowFlags} keeps beside the bodies. */
    private const CHECKPOINT_ENVELOPE_FLAGS = '__cpf';

    /**
     * Interned message bodies, `sessionId => [sha256 => checkpoint_blobs.id]`.
     *
     * Keeps the steady-state cost of {@see saveCheckpoint()} proportional to
     * the messages the turn actually ADDED rather than to the whole history:
     * every message already checkpointed is a cache hit and issues no query
     * at all. Cold on the first save of a process, which costs one batched
     * SELECT.
     *
     * Bounded to {@see MAX_CACHED_SESSIONS} sessions, least-recently-interned
     * evicted first. A single session's map grows with the messages this
     * PROCESS has checkpointed (~80 B each) and is released when the session
     * falls out of the window — nothing else releases it, because a store
     * instance is never told a session is finished.
     *
     * @var array<string, array<string, int>>
     */
    private array $blobIds = [];

    /**
     * The blob id each live {@see Message} is stored under, per session:
     * {@see $blobIds} without the hash in between. A session just opened has
     * no hashes yet but knows every row's blob from the transcript it read,
     * so its first prompt can checkpoint the history without encoding it
     * again (over a second at 31,000 rows).
     *
     * Dropped with {@see $blobIds} in every case, since both name rows of the
     * same table. An instance is a sound key for the reason
     * {@see $messageHashes} gives.
     *
     * @var array<string, \WeakMap<Message, int>>
     */
    private array $rowBlobIds = [];

    /**
     * The blob ids this process inserted, and those of them whose row its
     * transcript saves have since replaced, per session: what
     * {@see collectReplacedBodies()} may delete. A replaced id can be named
     * again, by an undo or a checkpoint, so it is checked before it goes.
     *
     * @var array<string, array<int, true>>
     */
    private array $insertedBlobIds = [];

    /** @var array<string, array<int, true>> */
    private array $replacedBlobIds = [];

    private readonly CheckpointLedgers $ledgers;

    private readonly NewerFormatGuard $newerFormat;

    /**
     * What {@see checkpointFlags()} last worked out. It follows from the rows
     * alone, so nothing that happens to the database can make it wrong.
     *
     * @var array{session: string, messages: list<mixed>, plain: bool, flags: RowFlags}|null
     */
    private ?array $lastCheckpointFlags = null;

    /**
     * Value of `PRAGMA data_version` when {@see $blobIds} was last known to
     * match the database. See {@see forgetInternedBlobsIfStale()}.
     */
    private ?string $blobDataVersion = null;

    /**
     * The blob epoch ({@see BLOB_EPOCH}) {@see $blobIds} was last checked
     * against; null before the first check. See
     * {@see forgetInternedBlobsIfStale()}.
     */
    private ?int $blobEpoch = null;

    /**
     * The `store_epochs` row every deletion from `checkpoint_blobs` moves
     * (a trigger keeps it, see initEnhancedSchema()).
     */
    public const BLOB_EPOCH = 'blobs';

    /**
     * Content hash of every message object this process has already encoded,
     * keyed by the object itself.
     *
     * ## What this buys, measured
     *
     * {@see $blobIds} took the DISK cost of a checkpoint down to the messages
     * the turn actually added — `INSERT OR IGNORE` writes only new blobs. It
     * did nothing for the CPU cost, because {@see internMessages()} still had
     * to `json_encode()` and `sha256` EVERY message in the history to work out
     * which ones those were. That is O(N) work per turn and O(N²) per session,
     * paid synchronously inside `Chat::submit()` — i.e. between the user
     * pressing Enter and the request going out.
     *
     * On a 400-turn history of 32 KB messages (an ordinary size once tool
     * results are in the transcript) that measured 14 ms of `json_encode` plus
     * 38 ms of `sha256` — 52 ms of dead time on every prompt, ~10 s over the
     * session. A hit here costs 25 µs for the same 400 messages.
     *
     * ⚠️ MEASURE THE ENCODE THE WAY THE LOOP DOES IT. A review re-measured
     * this and reported the encode half as 7.5 ms, i.e. half what is recorded
     * above. That benchmark encoded and threw the payload away;
     * {@see internMessages()} KEEPS it (`$fresh[$hash] = $payload`), so it can
     * insert the bytes for a missing blob without a second encode. Retaining
     * 400 × 32 KB is the other ~7 ms, and it is real work this path performs.
     * Re-measured three ways on the same box: encode-and-discard 7.40 ms,
     * encode-and-retain 14.38 ms, and the faithful
     * encode+`sha256`+retain loop 49.72 ms against `sha256` alone at
     * 37.89 ms — 11.8 ms of encode attributable inside the real loop. The
     * figures above stand; do not "correct" them to the discarded-payload
     * number.
     *
     * ## Why object identity is a sound key
     *
     * {@see Message} is `final` and every property is `readonly`, as is every
     * type reachable from one: `Attachment` and `Usage` are `readonly class`,
     * `ToolCall` and `ToolResult` declare every property `readonly`. So a
     * given instance's JSON encoding is fixed for its lifetime and this map
     * can never go stale:
     *
     *   - EDITING a message produces a DIFFERENT instance — `with*()`
     *     constructs a new `Message` — which misses the memo and is encoded.
     *   - REWINDING replaces the history list wholesale; the instances that
     *     fall out take their entries with them, because a `WeakMap` holds its
     *     keys weakly.
     *   - Anything that is NOT a `Message` — a plain array, or an arbitrary
     *     object an embedder checkpoints — is not memoised; it takes the
     *     encode path every time, exactly as before.
     *
     * THE GUARD MUST MATCH THE PROOF, and for one revision it did not: the
     * memo was written under `is_object()` while the argument above is about
     * `Message`. Every clause of the proof is a claim about THAT type, and
     * nothing constrains an object an embedder hands to
     * {@see saveCheckpoint()} — `EnhancedSessionStore` is a public seam, and
     * `Chat` merely happens to pass `list<Message>`. A mutable object was
     * therefore pinned to its first-seen encoding for the rest of the
     * process: checkpoint, mutate, checkpoint again, and the second
     * checkpoint restored the FIRST value, silently. That is a corruption the
     * pre-memo code could not produce. `messageFingerprint()` now tests
     * `instanceof Message`, and `CheckpointStorageTest` pins it with a
     * mutable object whose two checkpoints must differ.
     *
     * ## Why the HASH and not the payload
     *
     * Caching the encoded payload would cut the remaining encode on the cold
     * path too, at the price of holding a second full copy of the history in
     * memory. The hash is 64 bytes and is all the steady-state path needs:
     * a hash already in {@see $blobIds} never needs its payload again. The
     * rare hash that is NOT (first save of a process, or another connection
     * bumped `data_version`) re-encodes lazily, at which point it was going to
     * pay for the round trip anyway.
     *
     * @var \WeakMap<object, string>
     */
    private \WeakMap $messageHashes;

    /**
     * How many sessions {@see $blobIds} keeps maps for.
     *
     * One live conversation plus room for the sessions `/branch`, `/session`
     * and background runs move between inside one process.
     */
    private const MAX_CACHED_SESSIONS = 4;

    /**
     * Save a checkpoint snapshot for the session.
     *
     * Checkpoints are written once per turn by {@see
     * \SugarCraft\Code\Chat::submit()} and read back only by `/rewind`, so
     * the feature's contract is "every turn is individually rewindable, up to
     * MAX_CHECKPOINTS_PER_SESSION turns back". That contract is preserved
     * exactly — what changed is where the bytes go.
     *
     * This used to `json_encode($chatState)` in full, meaning turn N wrote
     * the whole N-message history again: O(N²) bytes over a session, and the
     * single largest write amplifier in the store. Messages are now stored
     * once each in `checkpoint_blobs`, addressed by the SHA-256 of their
     * encoded form, and the checkpoint row keeps only the ordered list of
     * blob ids. A turn therefore writes its new messages plus a short id
     * list, so total message BYTES over a session are O(N).
     *
     * The envelope is not: its id list is itself O(N) per checkpoint, so total
     * bytes written stay Θ(N²) with a much smaller constant — a few bytes of
     * decimal id per message instead of the message. Measured on distinct
     * 200-byte bodies that is 18× fewer bytes written at 50 turns and 46× at
     * 400, with the envelope 77% of the total by then; the factor moves with
     * both turn count and message size.
     * Removing that last quadratic term needs a checkpoint format that can
     * reference a RANGE of blobs, which is a schema change and a separate
     * piece of work.
     *
     * Content addressing rather than a delta chain against the previous
     * checkpoint, for two reasons. First, history is not strictly
     * append-only: a `tool_running` placeholder is REPLACED in place when its
     * result lands, and `/compact` rewrites history wholesale — a
     * prefix-delta would degrade to a full snapshot on exactly the turns that
     * matter most, while content addressing just reuses the messages that did
     * not change. Second, a chain makes each checkpoint depend on its
     * predecessor, and `pruneOldCheckpoints()` deletes oldest-first, so every
     * prune would have to re-materialise the new oldest checkpoint as a full
     * snapshot — reintroducing O(N²) past the retention limit and giving one
     * corrupt row a blast radius over every checkpoint above it. Here each
     * checkpoint row is independent: it names blobs, and blobs never change.
     *
     * A throttle ("checkpoint every K turns") was rejected outright: it is
     * the one change that would silently alter what `/rewind 1` means, and
     * losing up to K turns of undo is a worse trade than a slightly larger
     * schema when an O(N) representation is available for the same
     * guarantees. That rejection still stands, and it is worth being precise
     * about what it did and did not buy: content addressing made the WRITE
     * O(N)-total, but the work of DECIDING what to write — encoding and
     * hashing every message in the history — stayed O(N) per turn and so
     * O(N²) per session, and it is paid inside `update()`. {@see
     * $messageHashes} is what makes that half proportional to the turn as
     * well, again without touching what a checkpoint means.
     *
     * @param string $sessionId The session ID
     * @param array $chatState The chat state to snapshot (messages, input buffer, agent context)
     * @return int The checkpoint index that was assigned
     *
     * @throws \JsonException on a state that cannot be encoded — loudly, so a
     *         checkpoint is skipped rather than stored with a hole in it
     */
    public function saveCheckpoint(string $sessionId, array $chatState): int
    {
        // Allocation, insert and prune in one IMMEDIATE transaction: the
        // write lock is held from the MAX() read to the INSERT, so a second
        // writer cannot take the same index (audit SES-3), and the blob
        // interning inside costs one commit, not one per message (15b-21).
        try {
            $index = $this->writeTransaction(function () use ($sessionId, $chatState): int {
                $this->newerFormat->refuse($sessionId);

                return $this->insertCheckpoint($sessionId, $chatState);
            });
        } catch (\Throwable $e) {
            $this->discardWorkspaceRefOps();
            throw $e;
        }
        // Refs of checkpoints the prune just deleted go only once that delete
        // is committed, and outside the write lock.
        $this->flushWorkspaceRefOps();

        return $index;
    }

    /**
     * A {@see WorkspaceCheckpointer} for the project at $root whose shadow
     * repositories (non-git projects) live beside this database, in
     * {@see SHADOW_DIRECTORY} — the same place-follows-the-store rule the lock
     * files follow. An in-memory database keeps none, so a non-git project is
     * refused there.
     */
    public function workspaceCheckpointer(string $root): WorkspaceCheckpointer
    {
        $shadow = $this->lockDirectory() === null ? null : \dirname($this->dbPath) . '/' . self::SHADOW_DIRECTORY;

        return WorkspaceCheckpointer::new($root)->withShadowBase($shadow);
    }

    /**
     * Snapshot the files of the project at $root for checkpoint $index of
     * $sessionId and record the outcome in that checkpoint row (item 3.A-1).
     *
     * Called from the turn's Cmd, after {@see saveCheckpoint()} wrote the row
     * and before the turn starts writing files. A row that is gone by then
     * (rewound or pruned in between) keeps no snapshot, so the ref just
     * created is dropped again rather than leaked.
     *
     * @param array<string, mixed>|null $before the snapshot about to be restored
     *        over the files, when that is why they are saved
     * @return array<string, mixed> the stored outcome
     */
    public function captureWorkspace(string $sessionId, int $index, string $root, ?array $before = null): array
    {
        $workspace = LoopBlame::during(LoopBlame::WORKSPACE_SNAPSHOT, fn (): array => $this->workspaceCheckpointer($root)->capture($sessionId, $index, $before));
        // One taken for a restore is answered for by that restore's reply.
        $this->recordWorkspace($sessionId, $index, $root, $workspace, $before === null);
        // A shadow's dropped snapshots are never collected by anything else;
        // see ShadowGarbageCollector for how this stays bounded.
        self::collectShadows([$workspace]);

        return $workspace;
    }

    /**
     * {@see captureWorkspace()} with the git work in a child process, for the
     * start of a turn: the row is written here once the child has answered.
     * A turn waits for this promise before it may write a file, and its loop
     * keeps running meanwhile.
     *
     * @return PromiseInterface<array<string, mixed>> the stored outcome
     */
    public function captureWorkspaceAsync(string $sessionId, int $index, string $root, ?CancellationSource $cancellation = null): PromiseInterface
    {
        // The session's own sink, read now: by the time the child answers,
        // another session of this process may be the current one.
        $sink = RuntimeNoticeSink::current();

        return $this->workspaceCheckpointer($root)->captureAsync($sessionId, $index, $cancellation)->then(
            function (array $workspace) use ($sink, $sessionId, $index, $root, $cancellation): array {
                RuntimeNoticeSink::using($sink, function () use ($sessionId, $index, $root, $workspace, $cancellation): void {
                    $this->recordWorkspace($sessionId, $index, $root, $workspace, $cancellation?->isCancelled() !== true);
                });
                if (($workspace['kind'] ?? null) === 'shadow') {
                    ShadowGarbageCollector::collectInBackground((string) $workspace['gitDir']);
                }

                return $workspace;
            },
        );
    }

    /**
     * Store a finished capture in its checkpoint row, or say why there is none.
     *
     * @param array<string, mixed> $workspace
     * @param bool $announce whether a missing snapshot is worth a notice; not
     *        for a turn the user cancelled
     */
    private function recordWorkspace(string $sessionId, int $index, string $root, array $workspace, bool $announce = true): void
    {
        if (!$this->attachWorkspaceRef($sessionId, $index, $workspace)) {
            WorkspaceCheckpointer::dropRefs([$workspace]);
        }

        if ($announce && !WorkspaceCheckpointer::isCaptured($workspace)) {
            self::announceMissingSnapshot($root, $workspace);
        }
    }

    /**
     * Tell the user, once per directory and reason for the life of the
     * process, that the files are not being snapshotted — the W2 hand-off
     * from 3.A-1: the reason was stored in the row, but nobody learned it
     * until a `/rewind --files` came back empty-handed. Once, because a
     * refusal (the home directory, a non-git project with no shadow store)
     * repeats on every turn, and every transcript row is re-sent to the
     * model on every later turn.
     *
     * @param array<string, mixed> $workspace a refused or failed outcome
     */
    private static function announceMissingSnapshot(string $root, array $workspace): void
    {
        $reason = \is_string($workspace['reason'] ?? null) ? $workspace['reason'] : 'no reason was given';
        $key = $root . "\0" . $reason;
        if (isset(self::$announcedMissingSnapshots[$key])) {
            return;
        }
        self::$announcedMissingSnapshots[$key] = true;

        $what = ($workspace['status'] ?? null) === WorkspaceCheckpointer::STATUS_FAILED
            ? 'A file snapshot failed'
            : 'Files are not being snapshotted';
        RuntimeNoticeSink::warn(sprintf(
            '%s in %s: %s. /rewind and /undo can bring back the conversation here, not the files.',
            $what,
            $root,
            $reason,
        ));
    }

    /** Forget which missing-snapshot notices this process has shown. For tests. */
    public static function forgetAnnouncedSnapshots(): void
    {
        self::$announcedMissingSnapshots = [];
    }

    /**
     * SES-1: say once per process that the durable ledger refused a spend
     * row, with the store's own reason. Once, because a lock that is held
     * for real (a wedged sibling process) would otherwise print one transcript
     * row per provider call, and every row is re-sent to the model. The
     * fail-soft return is unchanged: this names the drop, it does not undo it.
     */
    private static function announceDroppedUsageRecord(string $sessionId, \Throwable $error): void
    {
        if (self::$announcedDroppedUsage) {
            return;
        }
        self::$announcedDroppedUsage = true;

        RuntimeNoticeSink::warn(sprintf(
            'The durable spend ledger could not record a provider call for session %s: %s. This launch keeps counting in memory; /usage reads low for whatever was dropped.',
            $sessionId,
            $error->getMessage(),
        ));
    }

    /** Forget whether the dropped-usage notice has shown. For tests. */
    public static function forgetDroppedUsageNotice(): void
    {
        self::$announcedDroppedUsage = false;
    }

    /**
     * Collect the shadow repositories behind $workspaces whose refs were just
     * dropped — at most once a day each, see {@see ShadowGarbageCollector}.
     *
     * @param list<array<string, mixed>> $workspaces
     */
    private static function collectShadows(array $workspaces): void
    {
        $gitDirs = [];
        foreach ($workspaces as $workspace) {
            if (($workspace['kind'] ?? null) === 'shadow' && \is_string($workspace['gitDir'] ?? null)) {
                $gitDirs[$workspace['gitDir']] = true;
            }
        }
        foreach (array_keys($gitDirs) as $gitDir) {
            ShadowGarbageCollector::collectIfDue($gitDir);
        }
    }

    /**
     * Store $workspace under {@see CHECKPOINT_WORKSPACE_KEY} in checkpoint
     * $index of $sessionId; false when there is no such row.
     *
     * The row is rewritten through `stdClass`, as {@see remapEnvelope()} does,
     * so every byte outside the one key round-trips unchanged.
     *
     * @param array<string, mixed> $workspace
     */
    public function attachWorkspaceRef(string $sessionId, int $index, array $workspace): bool
    {
        return $this->writeTransaction(function () use ($sessionId, $index, $workspace): bool {
            $stmt = $this->pdo->prepare('SELECT id, state_data FROM checkpoints WHERE session_id = ? AND "index" = ?');
            $stmt->execute([$sessionId, $index]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            $stmt->closeCursor();
            if (!\is_array($row)) {
                return false;
            }

            $this->pdo->prepare('UPDATE checkpoints SET state_data = ? WHERE id = ?')->execute([
                $this->withWorkspace((string) $row['state_data'], $workspace),
                (int) $row['id'],
            ]);

            return true;
        });
    }

    /**
     * @param array<string, mixed> $chatState
     *
     * @throws \JsonException
     */
    private function insertCheckpoint(string $sessionId, array $chatState): int
    {
        // A new turn ends the redo stack (item 3.A-2), as in every editor:
        // the states a rewind set aside can no longer be stepped back to once
        // the conversation has moved on from somewhere else. Their rows go,
        // and with them their refs and the message bodies only they named.
        $this->discardRedoStackRows($sessionId);

        $nextIndex = $this->insertCheckpointRow($sessionId, $chatState, self::CHECKPOINT_LIVE);

        // Enforce the checkpoint cap (`maxCheckpoints`, 100 unless
        // set): delete the oldest checkpoints past it.
        $this->pruneOldCheckpoints($sessionId, self::maxCheckpoints());

        return $nextIndex;
    }

    /**
     * Insert $chatState as the session's next checkpoint index, with
     * `undone` = $undone, and return that index.
     *
     * @param array<string, mixed> $chatState
     *
     * @throws \JsonException
     */
    private function insertCheckpointRow(string $sessionId, array $chatState, int $undone): int
    {
        // Get the next index for this session
        $stmt = $this->pdo->prepare('
            SELECT COALESCE(MAX("index"), -1) + 1 FROM checkpoints WHERE session_id = ?
        ');
        $stmt->execute([$sessionId]);
        $nextIndex = (int) $stmt->fetchColumn();
        // fetchColumn() leaves the cursor open, which holds a read transaction
        // for as long as the statement lives. SQLite will not run its
        // automatic WAL checkpoint at a COMMIT taken while a reader is open,
        // so leaving this cursor across the INSERT below meant the WAL never
        // truncated and `session.db-wal` grew without bound for the life of
        // the process — the "files reaching hundreds of MB" symptom this whole
        // item is about. One turn per line, and every line held one open.
        $stmt->closeCursor();

        // Insert the new checkpoint, with the session's context ledger as it
        // stands (roadmap 2.2-2) — copied inside the same write, so the
        // snapshot is the ledger the checkpointed conversation was sent with.
        $ledgerStmt = $this->pdo->prepare('SELECT ledger_json FROM context_ledgers WHERE session_id = ?');
        $ledgerStmt->execute([$sessionId]);
        $ledger = $ledgerStmt->fetchColumn();
        $ledgerStmt->closeCursor();
        $insertStmt = $this->pdo->prepare('
            INSERT INTO checkpoints (session_id, "index", state_data, created_at, undone, prompt_id, context_ledger)
            VALUES (?, ?, ?, ?, ?, ?, ?)
        ');
        $insertStmt->execute([
            $sessionId,
            $nextIndex,
            $this->encodeCheckpoint($sessionId, $chatState),
            // UTC like every other timestamp in the database; this was the
            // process's local time (audit SES-5).
            gmdate('Y-m-d H:i:s'),
            $undone,
            self::promptIdOf($chatState),
            \is_string($ledger) ? $this->ledgers->store($sessionId, $ledger) : null,
        ]);

        return $nextIndex;
    }

    /**
     * Serialise one chat state into a `state_data` payload.
     *
     * A state with no `messages` list has nothing to intern and is stored
     * inline exactly as before — the envelope is only worth its constant
     * overhead when there is a history to share.
     *
     * `messages` is nulled in place rather than removed from the state array
     * so the key keeps its original position; {@see decodeCheckpoint()}
     * writes the rehydrated list straight back into that slot, and callers
     * that compare a round-tripped state against the one they saved (the
     * checkpoint tests do, with `assertSame`) see identical key order.
     *
     * @param array<string, mixed> $chatState
     *
     * @throws \JsonException on a state that cannot be encoded at all
     */
    private function encodeCheckpoint(string $sessionId, array $chatState): string
    {
        $messages = $chatState['messages'] ?? null;
        if (!is_array($messages)) {
            return OlderBuildGuard::marked(self::encodeJson($chatState));
        }

        // The messages go down to internMessages() UNENCODED. Encoding them
        // here is what made every turn cost a full pass over the history; see
        // {@see $messageHashes} for the measurement and for why an
        // identity-keyed memo is sound.
        $messages = array_values($messages);
        $interned = $this->internMessages($sessionId, $messages);
        $flags = $this->checkpointFlags($sessionId, $messages);

        $chatState['messages'] = null;

        return self::encodeEnvelope($interned, $flags, $chatState);
    }

    /**
     * The {@see RowFlags} of $messages, worked out only for the rows that
     * differ from the session's last checkpoint: a turn adds a few rows to a
     * history that can hold tens of thousands.
     *
     * They are not the flags the transcript save keeps ({@see $lastSaves}):
     * a transcript holds the identities it gave its rows in a map of its
     * own, while a checkpoint has nowhere else to put the ones they carry.
     *
     * @param list<mixed> $messages
     */
    private function checkpointFlags(string $sessionId, array $messages): RowFlags
    {
        $last = $this->lastCheckpointFlags;
        $shared = $last !== null && $last['session'] === $sessionId ? self::sharedPrefix($last, $messages) : 0;
        $flags = $shared > 0 ? $last['flags'] : RowFlags::new();
        $flags->truncate($shared);
        $plain = true;
        for ($i = $shared, $count = \count($messages); $i < $count; $i++) {
            $flags->append($messages[$i]);
            $plain = $plain && ($messages[$i] instanceof Message || \is_array($messages[$i]));
        }
        $this->lastCheckpointFlags = ['session' => $sessionId, 'messages' => $messages, 'plain' => $plain, 'flags' => $flags];

        return $flags;
    }

    /**
     * The `state_data` payload naming $blobIds as the message list of $state.
     * Public for {@see CheckpointPacker}, so that one place spells it.
     *
     * @param list<int> $blobIds
     * @param array<string, mixed>|\stdClass|null $state with `messages` nulled
     *
     * @throws \JsonException
     */
    public static function encodeEnvelope(array $blobIds, RowFlags $flags, array|\stdClass|null $state): string
    {
        $encoded = $flags->encoded();

        // The first three keys in this order: OlderBuildGuard's triggers
        // look for them at the start of the payload. `messages` is for an
        // older build alone, which looks for a version 2 history there.
        return self::encodeJson([
            OlderBuildGuard::MARK_KEY          => 2,
            self::CHECKPOINT_ENVELOPE_VERSION  => $encoded === null ? 1 : 2,
            self::CHECKPOINT_ENVELOPE_MESSAGES => $blobIds,
            ...($encoded === null ? [] : ['messages' => OlderBuildGuard::notice(), self::CHECKPOINT_ENVELOPE_FLAGS => $encoded]),
            self::CHECKPOINT_ENVELOPE_STATE    => $state,
        ]);
    }

    /** Whether $version, as decoded from a payload, marks an envelope this store reads. */
    private static function isEnvelopeVersion(mixed $version): bool
    {
        return $version === 1 || $version === 2;
    }

    /**
     * This message's content hash, encoding it only if this process has not
     * already done so for this exact instance.
     *
     * Returns the payload alongside the hash ONLY when it had to be produced;
     * a memo hit returns null there, and a caller that then discovers it needs
     * the bytes after all asks {@see encodeJson()} again. Deliberate: holding
     * the payloads would double the memory cost of a history for a saving the
     * steady-state path never collects, since a hash already in
     * {@see $blobIds} is never re-inserted.
     *
     * @return array{0: string, 1: ?string} [hash, payload-if-freshly-encoded]
     *
     * @throws \JsonException
     */
    private function messageFingerprint(mixed $message): array
    {
        // `instanceof Message`, NOT `is_object()`. The memo's soundness proof
        // is a proof about {@see Message} specifically — that type and every
        // type reachable from it is deeply immutable, so an instance's
        // encoding is fixed for its lifetime. `is_object()` extended the memo
        // to objects that proof says nothing about, and a MUTABLE one was
        // then silently checkpointed at its first-seen contents forever:
        // save, mutate the object, save again, and the second checkpoint
        // restored the FIRST value. That is a corruption the pre-memo code
        // could not produce, because it re-encoded every message every time.
        $memo = $message instanceof Message ? ($this->messageHashes[$message] ?? null) : null;
        if ($memo !== null) {
            return [$memo, null];
        }

        // Without the row's flags, which the envelope keeps, so a row whose
        // flags change is still the same stored body.
        $payload = self::encodeJson(RowFlags::bodyOf($message));
        $hash = hash('sha256', $payload);
        if (self::$fingerprintObserver !== null) {
            (self::$fingerprintObserver)();
        }

        if ($message instanceof Message) {
            $this->messageHashes[$message] = $hash;
        }

        return [$hash, $payload];
    }

    /**
     * Encode one checkpoint fragment.
     *
     * WHY the flags: `json_encode()` returns `false` — not a partial string —
     * on a single invalid UTF-8 byte, and `(string) false` is `''`. A message
     * body that hit that path was stored as the empty string, hashed as the
     * empty string (so EVERY un-encodable message in the session collapsed
     * onto one shared blob), and came back from `json_decode('')` as `null`,
     * punching exactly the hole in the restored history that
     * {@see decodeCheckpoint()} promises never to return. `/rewind` then died
     * in its catch-all on `Argument #1 ($m) must be of type array, null
     * given`. Tool results reach history verbatim — `Chat::finishToolCalls()`
     * does not transcode them — so 64 raw bytes out of any binary-emitting
     * command is enough to trigger it.
     *
     * `JSON_INVALID_UTF8_SUBSTITUTE` makes that case WORK (U+FFFD in, message
     * still distinct, still restorable) and `JSON_THROW_ON_ERROR` makes any
     * other encode failure loud at the call site instead of silently empty.
     * The same pair, for the same reason, guards
     * {@see \SugarCraft\Code\Cli\NonInteractive::encodeDocument()}.
     *
     * @throws \JsonException
     */
    public static function encodeJson(mixed $value): string
    {
        $json = json_encode($value, \JSON_INVALID_UTF8_SUBSTITUTE | \JSON_THROW_ON_ERROR);

        // Unreachable with JSON_THROW_ON_ERROR set; asserted rather than cast,
        // because the silent `(string)` cast IS the bug described above.
        return $json === false
            ? throw new \JsonException('json_encode() returned false without raising')
            : $json;
    }

    /**
     * Inverse of {@see encodeCheckpoint()}.
     *
     * Returns null when the envelope references a blob that is no longer on
     * disk. That is unreconstructable state, and reporting it as a missing
     * checkpoint (which every caller already handles) is honest, where
     * silently returning a history with a hole punched in it would not be.
     *
     * $ids is set to the envelope's blob ids, in row order, when $stateData
     * is an envelope that decoded; it stays null otherwise. $flags is set to
     * those rows' {@see RowFlags} under the same rule.
     *
     * @param list<int>|null $ids
     * @param-out list<int>|null $ids
     * @param-out RowFlags|null $flags
     *
     * @return array<string, mixed>|null
     */
    private function decodeCheckpoint(string $stateData, ?array &$ids = null, ?RowFlags &$flags = null): ?array
    {
        $ids = null;
        $flags = null;
        $decoded = json_decode($stateData, true);
        if (!is_array($decoded)) {
            return null;
        }

        // Pre-envelope rows stored the whole state inline; they still read
        // back byte-for-byte as what they were written from.
        if (!\array_key_exists(self::CHECKPOINT_ENVELOPE_VERSION, $decoded)) {
            unset($decoded[OlderBuildGuard::MARK_KEY]);

            return $decoded;
        }
        if (NewerFormatGuard::isNewer($decoded[self::CHECKPOINT_ENVELOPE_VERSION])) {
            return OlderBuildGuard::shownState();
        }

        $envelopeIds = $decoded[self::CHECKPOINT_ENVELOPE_MESSAGES] ?? null;
        $state = $decoded[self::CHECKPOINT_ENVELOPE_STATE] ?? null;
        if (!is_array($envelopeIds) || !is_array($state)) {
            return null;
        }

        $envelopeIds = array_values(array_map('intval', $envelopeIds));
        $rowFlags = self::flagsOf($decoded, \count($envelopeIds));
        $payloads = $rowFlags === null ? null : $this->loadBlobs($envelopeIds);
        if ($payloads === null) {
            return null;
        }

        $state['messages'] = $rowFlags->apply($payloads);
        $ids = $envelopeIds;
        $flags = $rowFlags;

        return $state;
    }

    /**
     * The flags of the $count rows a decoded envelope names, or null when the
     * envelope is of a version, or carries flags, this store cannot read.
     *
     * @param array<array-key, mixed> $envelope
     */
    public static function flagsOf(array $envelope, int $count): ?RowFlags
    {
        $flags = $envelope[self::CHECKPOINT_ENVELOPE_FLAGS] ?? null;

        return match ($envelope[self::CHECKPOINT_ENVELOPE_VERSION] ?? null) {
            1 => RowFlags::rawRows($count),
            2 => \is_array($flags) ? RowFlags::fromEncoded($flags, $count) : null,
            default => null,
        };
    }

    /**
     * Map message bodies onto `checkpoint_blobs` ids, inserting the ones this
     * session has never checkpointed before.
     *
     * The cache is only trusted for as long as no OTHER connection has
     * written to the file — see {@see forgetInternedBlobsIfStale()} for why
     * that matters and what it costs.
     *
     * TWO caches meet here and they invalidate on different things.
     * {@see $blobIds} answers "does this hash have a row?" and is dropped
     * whenever the database moves under us. {@see $messageHashes} answers
     * "what is this object's hash?" and never needs dropping at all, because
     * the objects are immutable — a database write cannot change what a
     * `Message` in memory encodes to. Conflating them would have thrown away
     * the expensive half (the encode) to invalidate the cheap half (an int).
     *
     * @param list<mixed> $messages message bodies, in history order
     * @return list<int> blob ids, in the same order
     */
    private function internMessages(string $sessionId, array $messages): array
    {
        $this->forgetInternedBlobsIfStale();

        $known = $this->blobIds[$sessionId] ?? [];
        $rowIds = $this->rowBlobIds[$sessionId] ??= new \WeakMap();

        $ids = [];
        /** @var array<int, string> $hashes position => hash, for the rows with no known blob id */
        $hashes = [];
        /** @var array<string, mixed> $missing hash => the message it came from */
        $missing = [];
        /** @var array<string, string> $fresh hash => payload, for the ones encoded this call */
        $fresh = [];
        foreach ($messages as $i => $message) {
            $id = $message instanceof Message ? ($rowIds[$message] ?? null) : null;
            if ($id !== null) {
                $ids[$i] = $id;
                continue;
            }
            $ids[$i] = 0;
            [$hash, $payload] = $this->messageFingerprint($message);
            $hashes[$i] = $hash;
            if ($payload !== null) {
                $fresh[$hash] = $payload;
            }
            if (!isset($known[$hash])) {
                $missing[$hash] = $message;
            }
        }

        if ($missing !== []) {
            // A blob may already be on disk from an earlier process even
            // though this instance's cache is cold, so look before inserting.
            foreach ($this->lookupBlobIds($sessionId, array_keys($missing)) as $hash => $id) {
                $known[$hash] = $id;
                unset($missing[$hash]);
            }
        }

        if ($missing !== []) {
            $insert = $this->pdo->prepare('
                INSERT OR IGNORE INTO checkpoint_blobs (session_id, hash, payload)
                VALUES (?, ?, ?)
            ');
            foreach ($missing as $hash => $message) {
                // A memo hit that reaches here is a hash whose blob this
                // process has not placed on disk (cold cache, or another
                // connection invalidated it) — the one case where the payload
                // has to be regenerated. Encoding is deterministic for an
                // immutable message, so the bytes match the hash by
                // construction.
                $insert->execute([$sessionId, $hash, $fresh[$hash] ?? self::encodeJson(RowFlags::bodyOf($message))]);
            }
            // Re-read rather than trusting lastInsertId(): OR IGNORE leaves it
            // stale on a row that lost a race with another connection.
            foreach ($this->lookupBlobIds($sessionId, array_keys($missing)) as $hash => $id) {
                $known[$hash] = $id;
                $this->insertedBlobIds[$sessionId][$id] = true;
            }
        }

        // Re-inserted last so the eviction order below is
        // least-recently-interned first.
        unset($this->blobIds[$sessionId]);
        $this->blobIds[$sessionId] = $known;
        while (count($this->blobIds) > self::MAX_CACHED_SESSIONS) {
            $evicted = array_key_first($this->blobIds);
            unset($this->blobIds[$evicted], $this->rowBlobIds[$evicted]);
        }

        foreach ($hashes as $i => $hash) {
            $ids[$i] = $known[$hash] ?? 0;
            if ($ids[$i] !== 0 && $messages[$i] instanceof Message) {
                $rowIds[$messages[$i]] = $ids[$i];
            }
        }

        return $ids;
    }

    /**
     * Drop every interned id (and every {@see $lastSaves} record) when another
     * connection has deleted blobs; true when it dropped them.
     *
     * The cache maps a body hash to a `checkpoint_blobs.id`, and those ids are
     * only stable while nothing deletes blobs. `collectCheckpointBlobs()`
     * drops the ids it deleted from the map on the instance that ran the GC,
     * but two candy-code terminals resume the SAME session — `Bootstrap::seedSession()` takes
     * `listSessions(1)[0]`, the globally most recent row — so a `/rewind` in
     * one process silently invalidated the other's cache. That process then
     * wrote envelopes naming deleted ids, and `decodeCheckpoint()` (correctly)
     * reported every one of them as "Checkpoint N not found": `/rewind` dead
     * for the rest of that process's life, with `/rewind` the table's only
     * consumer.
     *
     * `PRAGMA data_version` is the same invalidation `listSessions()` already
     * uses and reads only the database header, so the check is O(1) per save.
     * It changes for other-connection writes and NOT for ours, which is
     * exactly the split needed here: the GC, `deleteSession()` and
     * `pruneSessions()` clear their own instance directly (and adopt the
     * epoch their deletes moved, {@see adoptOwnBlobEpoch()}), and everyone
     * else's writes land here. A moved version alone is not a deletion,
     * though: the blob epoch ({@see BLOB_EPOCH}), which a trigger moves on
     * every deleted blob row, is read only then, and only a moved epoch
     * drops the cache.
     *
     * Dropping rather than re-validating: a re-validation would have to
     * re-read every cached hash, which IS the cold path, so it would cost the
     * same and only complicate the invariant. The cache is kept — it is what
     * keeps the common single-process turn off a full-history hash lookup —
     * and a second live terminal pays one batched `lookupBlobIds()` per turn,
     * the same order as the envelope that turn writes anyway.
     *
     * Every caller now runs inside the save's `BEGIN IMMEDIATE`
     * ({@see writeTransaction()}), so this check and the INSERTs after it
     * happen under one write lock: another connection's GC can no longer
     * delete a blob between the check and the envelope that names it (the
     * interning race folded into audit SES-3). Should that invariant ever be
     * broken, a checkpoint that cannot be read is still refused rather than
     * silently truncated.
     */
    private function forgetInternedBlobsIfStale(?string $dataVersion = null): bool
    {
        $dataVersion ??= $this->dataVersion();
        if ($this->blobDataVersion === $dataVersion) {
            return false;
        }

        // Another connection committed. In a fleet that is nearly every
        // save — each background run and workflow session writes this same
        // file — and almost none of those commits delete a blob, so the
        // cache is dropped only when the blob epoch says one did. Dropping
        // on every foreign commit put a full-history save (140 ms on a
        // long session) behind every save the TUI made.
        $epoch = $this->readBlobEpoch();
        $this->blobDataVersion = $dataVersion;
        if ($this->blobEpoch === $epoch) {
            return false;
        }
        $this->blobEpoch = $epoch;
        $this->forgetAllInternedBlobs();

        return true;
    }

    /**
     * After this connection deleted blobs itself and already dropped exactly
     * the ids it deleted from {@see $blobIds}: take the epoch its own
     * deletes moved as the one the cache now matches, so the next foreign
     * commit is not mistaken for a deletion. Only while no other connection
     * has committed since the cache was last checked — the epoch is read
     * BEFORE `data_version`, so a foreign delete that slipped in shows as a
     * moved version and leaves the old epoch to invalidate the cache.
     */
    private function adoptOwnBlobEpoch(): void
    {
        if ($this->blobDataVersion === null) {
            return;
        }
        $epoch = $this->readBlobEpoch();
        if ($this->dataVersion() === $this->blobDataVersion) {
            $this->blobEpoch = $epoch;
        }
    }

    private function readBlobEpoch(): int
    {
        $stmt = $this->pdo->prepare('SELECT value FROM store_epochs WHERE name = ?');
        $stmt->execute([self::BLOB_EPOCH]);
        $value = $stmt->fetchColumn();
        $stmt->closeCursor();

        return $value === false ? 0 : (int) $value;
    }

    /** Forget one session's interned ids, e.g. after its blobs were deleted. */
    private function forgetInternedBlobs(string $sessionId): void
    {
        unset($this->blobIds[$sessionId], $this->rowBlobIds[$sessionId]);
        unset($this->lastSaves[$sessionId]);
    }

    /** Forget every session's interned ids and saved records. */
    private function forgetAllInternedBlobs(): void
    {
        $this->blobIds = [];
        $this->rowBlobIds = [];
        $this->lastSaves = [];
    }

    /**
     * @param list<string> $hashes
     * @return array<string, int> hash => id, for the hashes that exist
     */
    private function lookupBlobIds(string $sessionId, array $hashes): array
    {
        $found = [];
        // Chunked because SQLite caps bound parameters per statement and a
        // long session's history can exceed that on a cold first save.
        foreach (array_chunk($hashes, 400) as $chunk) {
            $placeholders = implode(',', array_fill(0, count($chunk), '?'));
            $stmt = $this->pdo->prepare("
                SELECT hash, id FROM checkpoint_blobs
                WHERE session_id = ? AND hash IN ({$placeholders})
            ");
            $stmt->execute([$sessionId, ...$chunk]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $found[(string) $row['hash']] = (int) $row['id'];
            }
        }

        return $found;
    }

    /**
     * @param list<int> $ids
     * @return list<mixed>|null decoded message bodies in the given order, or
     *         null when any id has no row
     */
    private function loadBlobs(array $ids): ?array
    {
        if ($ids === []) {
            return [];
        }

        $byId = [];
        foreach (array_chunk(array_unique($ids), 400) as $chunk) {
            $placeholders = implode(',', array_fill(0, count($chunk), '?'));
            $stmt = $this->pdo->prepare("
                SELECT id, payload FROM checkpoint_blobs WHERE id IN ({$placeholders})
            ");
            $stmt->execute($chunk);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $byId[(int) $row['id']] = json_decode((string) $row['payload'], true);
            }
        }

        $messages = [];
        foreach ($ids as $id) {
            if (!array_key_exists($id, $byId)) {
                return null;
            }
            $messages[] = $byId[$id];
        }

        return $messages;
    }

    /**
     * The transcript schema {@see saveTranscript()} writes, stored as `v` in
     * the transcript state (roadmap 1.B-1). A state without `v` is version 1:
     * rows with no identity, migrated on load by {@see loadTranscript()}.
     */
    public const TRANSCRIPT_SCHEMA_VERSION = 2;

    /**
     * One row-identity allocator per session this store has saved or loaded
     * a transcript for, primed from the persisted `nextRef` - see
     * {@see transcriptAllocator()}.
     *
     * @var array<string, \SugarCraft\Code\Support\MessageIdAllocator>
     */
    private array $transcriptAllocators = [];

    /**
     * The identity each live ROW was given by a save (or by
     * {@see assignIdentity()}), keyed by the row's {@see Message::rowKey()}
     * token, so the same in-memory row is saved under the same id every time
     * even though Chat - immutable, a new instance per change - never holds a
     * stamped copy. Keyed by the token rather than the instance (roadmap
     * O-2b) because every wither makes a new instance: a placeholder finished
     * by `withToolResults()` or a tool row stamped by `withStepId()` is the
     * same row, and keyed by instance it was given a fresh ref on its next
     * save. Store-wide rather than per session: a `/branch` fork's rows are
     * its parent's rows and keep their parent's identities. Weak, so a row
     * dropped from every history takes its entry with it (its ref stays
     * spent). Created lazily.
     *
     * @var \WeakMap<object, array{0: string, 1: int}>|null
     */
    private ?\WeakMap $givenIdentities = null;

    /**
     * The rare second copy of one row in one history - the same
     * {@see Message::rowKey()} twice, which a caller that appends a row and a
     * wither of it gets. The first occurrence keeps the token's identity; each
     * later one is a row of its own, keyed by INSTANCE here so it too is
     * stable across saves, and never shares an id with the first.
     *
     * @var \WeakMap<Message, array{0: string, 1: int}>|null
     */
    private ?\WeakMap $duplicateIdentities = null;

    /**
     * What this process's last committed {@see saveTranscript()} of each
     * session wrote: the row list it was handed, the blob id and identity
     * of every row, the bookkeeping its identity and search passes left, the
     * allocator and high-water mark, and the `data_version`,
     * `total_changes()` and envelope digest that let the next save check the
     * database has not moved since.
     *
     * The next save diffs against it and works only from the first row that
     * changed: on a 30K-row history the full per-row passes cost 100-200 ms
     * on the UI process for a one-row append. Holding the rows costs a
     * reference each, since the live history holds the same values. Bounded
     * like {@see $blobIds}, and dropped whenever that cache is, whenever
     * {@see lastSaveHolds()} cannot vouch for it, and by any rolled-back
     * transaction.
     *
     * @var array<string, array<string, mixed>>
     */
    private array $lastSaves = [];

    /**
     * Test seam, see {@see observeTranscriptSavesForTesting()}.
     *
     * @var (callable(int, bool): void)|null
     */
    private static $saveObserver = null;

    /**
     * Test seam, see {@see observeFingerprintsForTesting()}.
     *
     * @var (callable(): void)|null
     */
    private static $fingerprintObserver = null;

    /**
     * Store $messages as the session's current transcript, replacing the last
     * one, and mark the session as just used.
     *
     * Marking it used is what makes "the most recent session" mean the one
     * last WORKED in rather than the one last created: `updated_at` was only
     * ever moved by a rename, so `--continue` would otherwise reopen whichever
     * session happened to be started last.
     *
     * A save of exactly the rows this process last committed for the session,
     * under the same ref high-water mark and with the database unmoved since,
     * writes nothing and so does NOT mark the session used: re-saving an
     * unchanged history is not working in it. Any other save works only on
     * the rows from the first one that changed ({@see $lastSaves}).
     *
     * The session row is recreated if it has gone — deleted from another
     * client by {@see pruneEmptySessions()} while this one sat idle — because
     * the foreign key would otherwise refuse the write and the conversation
     * the user is still having would never be saved.
     *
     * EXCEPT for an id the user deleted (SES-1-P5, cure-W7): as in
     * {@see appendUsageRecord()}, the tombstone ledger turns that recreate
     * from a lazy mint into a resurrection of a session as
     * `candy-code/unknown`, so a tombstoned id writes nothing at all —
     * neither the row nor the transcript that needs it for the foreign key.
     * A never-minted id still gets its row, exactly as every save predating
     * this gate made it.
     *
     * EVERY SAVED ROW HAS AN IDENTITY (roadmap 1.B-1, schema
     * {@see TRANSCRIPT_SCHEMA_VERSION}). A row that already carries its
     * `id`/`ref` keeps them; one that does not is given the next ref from the
     * session's {@see \SugarCraft\Code\Support\MessageIdAllocator} - the
     * same one for the same row on every save, wither copies included, see
     * {@see $givenIdentities} - and that identity is written to
     * the state's `identities` map, by position, instead of into the row. The
     * row's own bytes are left alone on purpose: its blob is the one the
     * checkpoints of the same history already share, and stamping the id into
     * it would store every message of the session twice. {@see loadTranscript()}
     * folds the map back into the rows, so a resumed row carries its identity
     * from then on. The state also records `nextRef`, the high-water mark, so a
     * ref is never handed out twice however many rows are later dropped.
     *
     * @param list<Message|array<string, mixed>> $messages
     * @param list<string> $sends the keys of the messages this save takes in for the first time ({@see ReceivedSends})
     *
     * @throws \JsonException on a message that cannot be encoded
     */
    public function saveTranscript(string $sessionId, array $messages, array $sends = []): void
    {
        $messages = array_values($messages);

        // Taken out of the cache before anything else: the record is put
        // back only by a save that committed (or found nothing to write), so
        // a save that throws or rolls back can never leave one behind that
        // describes rows the database does not hold.
        $base = $this->lastSaves[$sessionId] ?? null;
        unset($this->lastSaves[$sessionId]);
        if ($base !== null && !$this->lastSaveHolds($sessionId, $base)) {
            $base = null;
        }

        // Nothing to write: the same rows as the transcript this process last
        // committed, under the same high-water mark. Skipping the write also
        // leaves `sessions.updated_at` where that save put it — an unchanged
        // re-save (a tab close, a debounce firing on a model that did not
        // move) is not the session being worked in, and paying a full
        // envelope rewrite on the UI process to say otherwise cost 100-200 ms
        // on a long history.
        $shared = $base !== null ? self::sharedPrefix($base, $messages) : 0;
        $unchanged = $base !== null
            && $shared === \count($messages)
            && \count($base['messages']) === $shared
            && $base['nextRef'] === $base['allocator']->nextRef();
        if ($unchanged) {
            $this->rememberSave($sessionId, $base);
            self::observeSave(0, false);
            if ($sends !== []) {
                $this->writeTransaction(function () use ($sessionId, $sends): void {
                    if ($this->sessionStore->session($sessionId) !== null) {
                        $this->receivedSends->record($sessionId, $sends);
                    }
                });
            }
        }

        // One transaction for the whole save. Without it every blob INSERT
        // internMessages() issued autocommitted — one WAL commit and fsync
        // per new message — and a first save of a long history (a resumed
        // legacy session, or the first save under a /branch id) froze the
        // TUI for seconds inside update(): 5.5 s for 800 messages (audit
        // 15b-21). It also makes the save atomic: a failure part-way leaves
        // the previous transcript and no stray blobs — the envelope row is
        // replaced inside the same transaction, so an interrupted save never
        // leaves a truncated or half-written transcript behind.
        $next = null;
        // By reference, so writeTranscript() can let go of the record and edit
        // its maps in place instead of copying four history-sized arrays.
        $wrote = $unchanged ? true : $this->writeTransaction(function () use ($sessionId, $messages, $sends, &$base, $shared, &$next): bool {
            if ($this->sessionStore->session($sessionId) === null) {
                // SES-1-P5 (cure-W7): destroyed on purpose, not yet minted.
                // The save of a deleted session writes nothing — no
                // resurrected `candy-code/unknown` row, and no transcript
                // orphaned behind the foreign key that needs one. Silence is
                // honest here: the conversation the user deleted is gone,
                // which is precisely what they asked for. The `false` answers
                // the C-SES-8.g mirror too: a deleted session's journal stays
                // exactly as deleted as its row.
                if ($this->sessionTombstoned($sessionId)) {
                    return false;
                }

                $this->sessionStore->createSession($sessionId, 'candy-code', 'unknown');
                $base = null;
            }

            // Checked again under the write lock: another connection may have
            // committed between the check above and BEGIN IMMEDIATE.
            if ($base !== null && !$this->lastSaveHolds($sessionId, $base)) {
                $base = null;
            }
            $this->newerFormat->refuse($sessionId);
            $dataVersion = $this->dataVersion();

            $next = $this->writeTranscript($sessionId, $messages, $base, $base !== null ? $shared : 0, $dataVersion);
            $this->receivedSends->record($sessionId, $sends);

            return true;
        });

        // C-SES-8.g: the journal rides OUTSIDE the transaction, after the
        // commit — a mirror that wrote inside it would put raw filesystem
        // state on the rollback path, and a half-written JSONL line is the
        // exact artifact that breaks `jq` readers forever. `$wrote === true`
        // is both conditions at once: the transaction committed, and this
        // save was not the tombstone skip. {@see mirrorTranscript()} never
        // throws, so a journal that cannot be written costs a journal entry
        // and nothing else — the save the user asked for already happened.
        // An unchanged save mirrors too: the journal settles its own no-op.
        if ($wrote === true) {
            if ($next !== null) {
                $next['changes'] = $this->totalChanges();
                $this->rememberSave($sessionId, $next);
            }
            $this->mirrorTranscript($sessionId, $messages);
        }
    }

    /**
     * Those of $keys whose messages $sessionId's transcript has taken in.
     *
     * @param list<string> $keys
     *
     * @return list<string>
     */
    public function receivedSends(string $sessionId, array $keys): array
    {
        return $this->receivedSends->among($sessionId, $keys);
    }

    /** Whether $sessionId's transcript has taken in any message lately that was sent under a key. */
    public function hasReceivedSends(string $sessionId): bool
    {
        return $this->receivedSends->any($sessionId);
    }

    /**
     * The body of {@see saveTranscript()} inside its transaction: settle every
     * row's identity, intern the rows, replace the envelope, touch the
     * session and sync the search index — doing the per-row work only for
     * the rows that differ from $base, the record of the last committed save.
     *
     * The rows before the first difference are the rows that save already
     * wrote, so everything it worked out for them still holds. Their blob ids
     * are the ids in the committed envelope (which the blob GC keeps alive).
     * Their identities came from the {@see $givenIdentities} and
     * {@see $duplicateIdentities} maps, which never reassign an entry, and
     * from the allocator, which already observed every ref they hold.
     * A row's identity depends only on the rows before it, never after. So
     * only the tail from the first difference is observed, identified,
     * interned and handed to the search index, as a delta. With no $base
     * the tail is the whole list, which is the full save.
     *
     * @param list<mixed> $messages
     * @param array<string, mixed>|null $base
     * @param int $start how many leading rows of $messages $base saved ({@see sharedPrefix()})
     * @param-out null $base
     *
     * @return array<string, mixed> the record of this save
     *
     * @throws \JsonException
     */
    private function writeTranscript(string $sessionId, array $messages, ?array &$base, int $start, string $dataVersion): array
    {
        $allocator = $this->transcriptAllocator($sessionId);
        $given = $this->givenIdentities ??= new \WeakMap();
        $duplicates = $this->duplicateIdentities ??= new \WeakMap();

        $untouched = false;
        /** @var list<int> $blobIds */
        $blobIds = [];
        $flags = RowFlags::new();
        /** @var array<int, array{0: string, 1: int}> $identities */
        $identities = [];
        /** @var array<int, int> $seenRows spl_object_id(rowKey) => first position */
        $seenRows = [];
        /** @var array<array-key, int>|null $searchPositions search id => position; null when ids repeat */
        $searchPositions = [];
        /** @var array<array-key, true> $removed search ids the old tail held */
        $removed = [];
        /** @var list<int> $dropped the blob ids of the rows this save replaces */
        $dropped = [];
        // A list that shares no leading row with the last save (a rewind, a
        // compaction, a resume swapping arrays for Messages) has nothing to
        // reuse, and unwinding the old one would only add work to a full save.
        if ($start === 0) {
            $dropped = $base['ids'] ?? [];
            $base = null;
        }
        if ($base !== null) {
            $old = $base['messages'];
            $blobIds = $base['ids'];
            $flags = $base['flags'];
            $identities = $base['identities'];
            $seenRows = $base['seen'];
            $searchPositions = $base['searchPositions'];
            $untouched = $base['untouched'] ?? false;
            // Released so the maps above are edited in place, not copied.
            $base = null;

            // Unwind what the old tail added, from its last row back.
            for ($i = \count($old) - 1; $i >= $start; $i--) {
                $row = $old[$i];
                if ($searchPositions !== null) {
                    $searchId = self::carriedIdentity($row)[0] ?? $identities[$i][0] ?? null;
                    if ($searchId !== null && ($searchPositions[$searchId] ?? null) === $i) {
                        unset($searchPositions[$searchId]);
                        $removed[$searchId] = true;
                    }
                }
                unset($identities[$i]);
                if ($row instanceof Message) {
                    $key = spl_object_id($row->rowKey());
                    if (($seenRows[$key] ?? -1) >= $start) {
                        unset($seenRows[$key]);
                    }
                }
            }
            unset($old);
            if ($start < \count($blobIds)) {
                $dropped = \array_slice($blobIds, $start);
                $blobIds = \array_slice($blobIds, 0, $start);
                $flags->truncate($start);
            }
        }

        $tail = $start === 0 ? $messages : \array_slice($messages, $start);
        // Whether every row is a Message or an array, which is what lets the
        // next save compare rows with a bare `===` ({@see sharedPrefix()});
        // the kept rows matched such rows.
        $plain = true;

        // Every ref already held - carried, or given by an earlier save -
        // is observed BEFORE any is allocated, so a fresh row early in the
        // tail cannot take a ref a later row holds. The kept rows' refs were
        // observed by the save that wrote them, on this same allocator.
        foreach ($tail as $message) {
            if ($message instanceof Message) {
                $allocator->observe($given[$message->rowKey()][1] ?? null);
                $allocator->observe($duplicates[$message][1] ?? null);
            }
            $allocator->observe(self::carriedIdentity($message)[1]);
        }

        /** @var array<array-key, string> $upserts */
        $upserts = [];
        foreach ($tail as $offset => $message) {
            $i = $start + $offset;
            [$id, $ref] = self::carriedIdentity($message);
            $flags->append($message);
            $plain = $plain && ($message instanceof Message || \is_array($message));
            if ($id === null || $ref === null) {
                if ($message instanceof Message) {
                    $key = $message->rowKey();
                    $identities[$i] = isset($seenRows[spl_object_id($key)])
                        ? ($duplicates[$message] ??= $allocator->identityFor($id, $ref))
                        : ($given[$key] ??= $allocator->identityFor($id, $ref));
                    $seenRows[spl_object_id($key)] ??= $i;
                } elseif (\is_array($message)) {
                    $identities[$i] = $allocator->identityFor($id, $ref);
                }
            }

            $searchId = $id ?? $identities[$i][0] ?? null;
            if ($searchId === null || $searchPositions === null) {
                continue;
            }
            if (isset($searchPositions[$searchId])) {
                // Two rows share one message id. The index keeps the later
                // body under it, which a delta cannot express, so this
                // session syncs in full until a full save rebuilds the map.
                $searchPositions = null;
                continue;
            }
            $searchPositions[$searchId] = $i;
            $upserts[$searchId] = $message instanceof Message
                ? $message->content
                : (string) ($message['content'] ?? '');
        }

        // The messages go down to internMessages() UNENCODED; see
        // {@see $messageHashes} for why encoding them here cost a full pass.
        foreach ($this->internMessages($sessionId, $tail) as $blobId) {
            $blobIds[] = $blobId;
        }
        foreach ($dropped as $blobId) {
            if (isset($this->insertedBlobIds[$sessionId][$blobId])) {
                $this->replacedBlobIds[$sessionId][$blobId] = true;
            }
        }

        // Byte-for-byte the envelope {@see encodeCheckpoint()} writes for the
        // same state, built from ids kept and ids interned rather than by
        // interning the whole list again.
        $envelope = self::encodeEnvelope($blobIds, $flags, [
            'v' => self::TRANSCRIPT_SCHEMA_VERSION,
            'nextRef' => $allocator->nextRef(),
            'identities' => $identities,
            'messages' => null,
        ]);
        $stmt = $this->pdo->prepare('
            INSERT OR REPLACE INTO session_transcripts (session_id, state_data, updated_at)
            VALUES (?, ?, ?)
        ');
        $stmt->execute([$sessionId, $envelope, gmdate('Y-m-d H:i:s')]);

        self::observeSave(\count($tail), true);

        $this->sessionStore->updateSession($sessionId);

        $this->syncSearchIndex($sessionId, $messages, $identities, $start, $searchPositions, $upserts, $removed, $untouched);

        return [
            'messages' => $messages,
            'ids' => $blobIds,
            'flags' => $flags,
            'identities' => $identities,
            'seen' => $seenRows,
            'searchPositions' => $searchPositions,
            'plain' => $plain,
            'allocator' => $allocator,
            'nextRef' => $allocator->nextRef(),
            'version' => $dataVersion,
            'digest' => hash('xxh128', $envelope),
            'changes' => 0,
        ];
    }

    /**
     * How many leading rows of $messages are the very rows $base saved.
     *
     * A {@see Message} matches only itself: it is deeply immutable, so the
     * same instance encodes to the same bytes (the {@see $messageHashes}
     * argument). An array row matches an identical array, which for the same
     * array passed again is a pointer comparison. Any other value is never
     * vouched for — a mutable object may have changed since it was saved.
     *
     * When every saved row was a Message or an array, a row `===` the saved
     * one is the same such row, so the walk needs no type test, and an
     * unchanged list of the same length is one `===` in C (a pointer
     * comparison when it is the same array). The walk compares in place on
     * purpose: slicing either list to compare in C would copy and then drop
     * a reference to every row, and each dropped reference to a live object
     * feeds PHP's cycle collector a root to scan.
     *
     * @param array<string, mixed> $base
     * @param list<mixed> $messages
     */
    private static function sharedPrefix(array $base, array $messages): int
    {
        $old = $base['messages'];
        $count = min(\count($old), \count($messages));
        if (!$base['plain']) {
            for ($i = 0; $i < $count; $i++) {
                $row = $messages[$i];
                if (!($row instanceof Message || \is_array($row)) || $row !== $old[$i]) {
                    return $i;
                }
            }

            return $count;
        }

        if (\count($old) === \count($messages) && $old === $messages) {
            return $count;
        }
        $i = 0;
        while ($i < $count && $messages[$i] === $old[$i]) {
            $i++;
        }

        return $i;
    }

    /**
     * Whether $base, the record of this process's last committed save of
     * $sessionId, still describes what the database holds.
     *
     * Three things can move under it. Another connection's commit (another
     * terminal, a background run) moves `PRAGMA data_version`; most such
     * commits write other sessions, so the record survives one unless it
     * deleted blobs (the blob epoch, {@see forgetInternedBlobsIfStale()}) or
     * the committed envelope of THIS session is no longer the one the save
     * wrote. A different allocator means the identity bookkeeping it was
     * built on is gone. And this connection may have written since; most
     * such writes (checkpoints, events, usage) leave the transcript alone,
     * so when `total_changes()` has moved the committed envelope is read
     * back and compared with what the save wrote — a missing row or a
     * session gone with it fails that. This store's own deletes drop the
     * record directly. Records on $base whether the file is exactly as that
     * save's commit left it (`untouched`), which the search delta leans on.
     *
     * @param array<string, mixed> $base
     */
    private function lastSaveHolds(string $sessionId, array &$base): bool
    {
        if (($this->transcriptAllocators[$sessionId] ?? null) !== $base['allocator']) {
            return false;
        }

        $version = $this->dataVersion();
        if ($version !== $base['version']) {
            // Another connection committed — to ANY session of the file. It
            // reaches this record only by deleting blobs (the epoch drops
            // every interned id and every record with them) or by writing
            // this session's own transcript (the envelope digest).
            if ($this->forgetInternedBlobsIfStale($version) || !$this->envelopeMatches($sessionId, $base['digest'])) {
                return false;
            }
            // Vouched for as of this version, so the re-check under the
            // write lock repeats none of it unless the file moves again.
            // Never `untouched` from here on: the search index's own record
            // has to check the other connection did not touch its rows.
            $base['version'] = $version;
            $base['changes'] = $this->totalChanges();
            $base['foreign'] = true;
            $base['untouched'] = false;

            return true;
        }
        // Nothing at all written on this connection since: the file is as
        // that save's commit left it, which the search delta can lean on too.
        $unwritten = $this->totalChanges() === $base['changes'];
        $base['untouched'] = $unwritten && !($base['foreign'] ?? false);
        if ($unwritten) {
            return true;
        }

        return $this->envelopeMatches($sessionId, $base['digest']);
    }

    /**
     * Whether $sessionId's stored transcript envelope is the one whose digest
     * is $digest — false for a missing row or a session gone with it.
     */
    private function envelopeMatches(string $sessionId, string $digest): bool
    {
        $stmt = $this->pdo->prepare('
            SELECT t.state_data FROM session_transcripts t
            JOIN sessions s ON s.id = t.session_id
            WHERE t.session_id = ?
        ');
        $stmt->execute([$sessionId]);
        $stateData = $stmt->fetchColumn();
        $stmt->closeCursor();

        return \is_string($stateData) && hash('xxh128', $stateData) === $digest;
    }

    /**
     * Keep $record as $sessionId's last save, most recent last, bounded like
     * {@see $blobIds}.
     *
     * @param array<string, mixed> $record
     */
    private function rememberSave(string $sessionId, array $record): void
    {
        unset($this->lastSaves[$sessionId]);
        $this->lastSaves[$sessionId] = $record;
        while (\count($this->lastSaves) > self::MAX_CACHED_SESSIONS) {
            array_shift($this->lastSaves);
        }
    }

    private function dataVersion(): string
    {
        $stmt = $this->pdo->query('PRAGMA data_version');
        $version = (string) $stmt->fetchColumn();
        $stmt->closeCursor();

        return $version;
    }

    private function totalChanges(): int
    {
        $stmt = $this->pdo->query('SELECT total_changes()');
        $changes = (int) $stmt->fetchColumn();
        $stmt->closeCursor();

        return $changes;
    }

    private static function observeSave(int $rows, bool $wrote): void
    {
        $observer = self::$saveObserver;
        if ($observer !== null) {
            $observer($rows, $wrote);
        }
    }

    /**
     * Test seam: arm (or disarm with null) an observer fired once per
     * {@see saveTranscript()} with the number of rows the save worked on and
     * whether it wrote the transcript. A save that finds nothing to write
     * reports `(0, false)`. A writing save reports right after the envelope
     * row is replaced and before the commit, so an observer that throws
     * stands in for a save interrupted mid-write. Tests only.
     *
     * @param (callable(int, bool): void)|null $observer
     */
    public static function observeTranscriptSavesForTesting(?callable $observer): void
    {
        self::$saveObserver = $observer;
    }

    /**
     * Test seam: arm (or disarm with null) an observer fired once per row
     * that had to be encoded and hashed to find its stored body — the cost
     * that must follow the rows a turn added, not the length of the history.
     * Tests only.
     *
     * @param (callable(): void)|null $observer
     */
    public static function observeFingerprintsForTesting(?callable $observer): void
    {
        self::$fingerprintObserver = $observer;
    }

    /**
     * C-SES-8.g: accept the JSONL mirror this store feeds after each
     * committed transcript save. A service-side mutator, deliberately NOT a `with*`
     * (S-X06 server-009: that name promises a new instance): {@see EnhancedSessionStore} owns a live PDO connection and the
     * identity {@see \WeakMap}s, and the object Chat, the hooks and the
     * picker all hold is exactly one per launch — a `clone` here would fork
     * a second live store whose saves the launch never sees. So it sets and
     * returns $this.
     */
    public function attachJsonlMirror(JsonlTranscriptWriter $mirror): self
    {
        $this->jsonlMirror = $mirror;

        return $this;
    }

    /**
     * Feed {@see $jsonlMirror} without ever failing the save it follows.
     *
     * The writer itself refuses to throw (C-SES-8.f: every I/O failure
     * answers `false`), but the call is fenced anyway — a mirror swapped in
     * by future code, or a PHP-level surprise on the way in, must not be
     * able to turn a committed transcript into an exception the caller
     * reads as a failed save. Same doctrine as the prune calls beside it in
     * `Bootstrap::sessionStore()`: best effort, silent, whole.
     */
    private function mirrorTranscript(string $sessionId, array $messages): void
    {
        if ($this->jsonlMirror === null) {
            return;
        }

        try {
            $this->jsonlMirror->save($sessionId, $messages);
        } catch (\Throwable) {
            // The database row committed; the journal missing one save is
            // strictly better than the save failing over the journal.
        }
    }

    /**
     * SES-2: feed the body-search side table from the identities this very
     * save settled — the incremental half of "rebuild once, diff per save".
     * It runs INSIDE the save transaction so a transcript and its index
     * cannot drift when anything else in the save rolls back.
     * {@see SessionSearchIndex::syncMessages()} never throws: an index that
     * cannot catch up is marked dirty for the next rebuild, because a search
     * index is never worth failing a save over.
     *
     * A save that kept a prefix of the last one hands over only the tail's
     * bodies and the ids the old tail held, as a delta; the index refuses it
     * when its own record of the rows cannot vouch for the table, and the
     * full set goes instead.
     *
     * @param list<mixed>                          $messages        the rows as saved
     * @param array<int, array{0: string, 1: int}> $identities      `[id, ref]` by position, for rows that carry none
     * @param int                                  $start           rows kept from the last save
     * @param array<array-key, int>|null           $searchPositions null when two rows share a message id
     * @param array<array-key, string>             $upserts         the tail's bodies by message id
     * @param array<array-key, true>               $removed         message ids the old tail held
     */
    private function syncSearchIndex(
        string $sessionId,
        array $messages,
        array $identities,
        int $start,
        ?array $searchPositions,
        array $upserts,
        array $removed,
        bool $untouched,
    ): void {
        if (!$this->searchIndex->available()) {
            return;
        }

        $synced = $searchPositions !== null
            && ($start > 0 || $removed !== [])
            && $this->searchIndex->syncMessageDelta(
                $sessionId,
                $upserts,
                array_keys(array_diff_key($removed, $upserts)),
                $untouched,
            );
        if (!$synced) {
            // The full set: $upserts is only that when every row was in the
            // tail and no message id repeated.
            $this->searchIndex->syncMessages(
                $sessionId,
                $start === 0 && $searchPositions !== null ? $upserts : self::searchBodies($messages, $identities),
            );
        }
    }

    /**
     * Message id => searchable body, for every row that has both. A row's id
     * is the one it carries (a reloaded row), else the one this save's
     * identity pass gave it; a row with neither has no stable key to index
     * under and waits for the next save that allocates one.
     *
     * @param array<array-key, mixed>              $messages
     * @param array<int, array{0: string, 1: int}> $identities
     *
     * @return array<string, string>
     */
    private static function searchBodies(array $messages, array $identities): array
    {
        $bodies = [];
        foreach ($messages as $i => $message) {
            $id = self::carriedIdentity($message)[0] ?? $identities[$i][0] ?? null;
            if ($id === null) {
                continue;
            }
            $bodies[(string) $id] = $message instanceof Message
                ? $message->content
                : (string) ($message['content'] ?? '');
        }

        return $bodies;
    }

    /**
     * Rebuild-on-first-search (SES-2, C-SES-2): sweep every stored transcript
     * so an index created after its sessions — or left suspect by a failed
     * sync or a shape change — answers from the full history, and do it only
     * when the on-disk build marker says this process may not trust what is
     * already on disk. The sweep decodes each transcript exactly as a resume
     * would ({@see loadTranscript()}, identities folded, blobs materialised).
     *
     * The sweep commits in chunks of {@see SessionSearchIndex::REBUILD_CHUNK}
     * sessions inside {@see SessionStore::immediateTransaction()}: one WAL
     * commit per session measured 128 s at 300 sessions, and one giant
     * transaction would hold the write lock for the whole rebuild — chunking
     * leaves a concurrent writer the lock at every chunk boundary instead.
     * `clearAll()` rides the first chunk's transaction and the durable vouch
     * rides the last one's, so a reader can never see an emptied table
     * advertised as built, and a mid-sweep crash rolls back to the state the
     * old marker described without claiming the new sweep ever finished.
     *
     * Returns false when the sweep could not run; the caller degrades that
     * search to LIKE, and the next one tries again — the marker was only
     * ever written by a sweep that completed.
     */
    private function rebuildSearchIndex(): bool
    {
        try {
            $ids = $this->pdo->query('SELECT session_id FROM session_transcripts ORDER BY session_id')
                ->fetchAll(PDO::FETCH_COLUMN);
            $chunks = array_chunk($ids, SessionSearchIndex::REBUILD_CHUNK);
            if ($chunks === []) {
                // A database with no transcripts still earns its vouch:
                // clear and mark, in one transaction, like any other sweep.
                $chunks = [[]];
            }
            $last = count($chunks) - 1;

            foreach ($chunks as $position => $chunk) {
                $this->sessionStore->immediateTransaction(function () use ($chunk, $position, $last): void {
                    if ($position === 0) {
                        $this->searchIndex->clearAll();
                    }
                    foreach ($chunk as $sessionId) {
                        $rows = $this->loadTranscript((string) $sessionId);
                        if ($rows === null || $rows === []) {
                            continue;
                        }
                        $this->searchIndex->syncMessages((string) $sessionId, self::searchBodies($rows, []));
                    }
                    if ($position === $last) {
                        $this->searchIndex->collectGarbage();
                        $this->searchIndex->markBuilt();
                    }
                });
            }

            return true;
        } catch (\Throwable) {
            // A chunk that rolled back took rows the sync memo remembers.
            $this->searchIndex->forgetSyncState();

            return false;
        }
    }

    /**
     * The session's transcript as raw message rows, oldest first, or null
     * when there is nothing to resume.
     *
     * A session saved before transcripts existed has none, so the newest
     * checkpoint stands in for it: that loses the final reply (a checkpoint
     * is taken as a turn is sent) but keeps every earlier exchange, which is
     * better than resuming such a session empty.
     *
     * Every row comes back with an `id` and a `ref` (roadmap 1.B-1). A
     * version-2 transcript has its `identities` map folded back in; a
     * version-1 one - and the checkpoint stand-in, which never had a version -
     * is migrated in order, refs 1, 2, 3, … and `nextRef` one past the last.
     * The migration is deterministic, so a legacy session read twice without
     * a save between reads the same identities, and the first save after a
     * resume persists them. A migrated legacy tool row gets no `stepId`: there
     * is no recorded step to rebuild a `tool_calls`/`tool` pair from, so it
     * stays the prose row it always was (see {@see Message::$stepId}).
     *
     * @return list<array<string, mixed>>|null
     */
    public function loadTranscript(string $sessionId): ?array
    {
        return $this->readTranscript($sessionId)[0];
    }

    /**
     * {@see loadTranscript()}, each row revived through $revive, and the
     * revived list kept as this process's last save of $sessionId — so the
     * first save after a session opens works only on the rows that changed
     * since, as every later save does, instead of re-hashing, re-interning
     * and re-indexing the whole history (a quarter second at 4,000 rows,
     * about a second at 16,000).
     *
     * Kept only when the stored transcript describes every revived row
     * exactly: a current-schema envelope (not a legacy one, nor the
     * checkpoint stand-in, whose migrated identities the next save must
     * persist), every row's identity read from disk rather than allocated
     * by this load, and no row a revive heals (a pending tool call). The
     * kept record stays the stored envelope's blob ids and identity map, so
     * reading the file back revives the very same rows. Anything else loads
     * the same rows and leaves the first save to write them in full.
     *
     * @param \Closure(array<string, mixed>): Message $revive
     *
     * @return list<Message>
     */
    public function loadTranscriptMessages(string $sessionId, \Closure $revive): array
    {
        // Read before the transcript, so a commit that lands after them
        // shows as a moved version and sends the next save through the
        // checks of lastSaveHolds() against what was actually read.
        $version = $this->dataVersion();
        $this->forgetInternedBlobsIfStale($version);
        $changes = $this->totalChanges();

        [$rows, $stored] = $this->readTranscript($sessionId);
        $messages = [];
        foreach ($rows ?? [] as $row) {
            $messages[] = $revive($row);
        }
        if ($stored !== null) {
            $this->adoptLoadedTranscript($sessionId, $messages, $stored, $version, $changes);
        }

        return $messages;
    }

    /**
     * Keep $messages, just revived from the stored transcript $stored
     * describes, as the record of $sessionId's last save — see
     * {@see loadTranscriptMessages()} for when that holds — and let the
     * search index adopt the session's indexed rows the same way.
     *
     * @param list<Message> $messages
     * @param array{ids: list<int>, flags: RowFlags, identities: array<int, array{0: string, 1: int}>, nextRef: int, digest: string} $stored
     */
    private function adoptLoadedTranscript(string $sessionId, array $messages, array $stored, string $version, int $changes): void
    {
        $allocator = $this->transcriptAllocators[$sessionId] ?? null;
        if ($allocator === null || \count($messages) !== \count($stored['ids'])) {
            return;
        }
        /** @var array<array-key, int>|null $searchPositions */
        $searchPositions = [];
        foreach ($messages as $i => $message) {
            if (!$message instanceof Message || $message->pendingToolCallId !== null || $message->id === null) {
                return;
            }
            if ($searchPositions !== null) {
                if (isset($searchPositions[$message->id])) {
                    $searchPositions = null;
                } else {
                    $searchPositions[$message->id] = $i;
                }
            }
        }

        // Read under the version the epoch check of loadTranscriptMessages()
        // vouched for, so these ids stand exactly as long as interned ones do.
        $rowIds = $this->rowBlobIds[$sessionId] ??= new \WeakMap();
        foreach ($messages as $i => $message) {
            $rowIds[$message] = $stored['ids'][$i];
        }

        $this->rememberSave($sessionId, [
            'messages' => $messages,
            'ids' => $stored['ids'],
            'flags' => $stored['flags'],
            'identities' => $stored['identities'],
            'seen' => [],
            'searchPositions' => $searchPositions,
            'plain' => true,
            'allocator' => $allocator,
            'nextRef' => $stored['nextRef'],
            'version' => $version,
            'digest' => $stored['digest'],
            'changes' => $changes,
            // Not this connection's commit: the search delta checks the
            // index's own record rather than leaning on an untouched file.
            'foreign' => true,
            'untouched' => false,
        ]);
        if ($this->searchIndex->available()) {
            $this->searchIndex->adoptSession($sessionId, self::searchBodies($messages, []));
        }
    }

    /**
     * {@see loadTranscript()}'s rows, and what the stored envelope says of
     * them when it describes every row exactly ({@see loadTranscriptMessages()}),
     * else null.
     *
     * @return array{0: list<array<string, mixed>>|null, 1: array{ids: list<int>, flags: RowFlags, identities: array<int, array{0: string, 1: int}>, nextRef: int, digest: string}|null}
     */
    private function readTranscript(string $sessionId): array
    {
        $stmt = $this->pdo->prepare('SELECT state_data FROM session_transcripts WHERE session_id = ?');
        $stmt->execute([$sessionId]);
        $stateData = $stmt->fetchColumn();
        $stmt->closeCursor();

        $ids = null;
        $flags = null;
        $state = \is_string($stateData) ? $this->decodeCheckpoint($stateData, $ids, $flags) : null;
        if ($state === null) {
            $ids = $flags = null;
            $newest = $this->listCheckpoints($sessionId, 1)[0]['state_data'] ?? null;
            $state = \is_array($newest) ? $newest : null;
        }

        $messages = $state['messages'] ?? null;
        if (!\is_array($messages)) {
            return [null, null];
        }

        if ($state !== OlderBuildGuard::shownState() && $this->newerFormat->holds($sessionId)) {
            // Readable itself, but a checkpoint beside it is not, so nothing
            // will be saved here: the user has to know.
            $messages = [...$messages, ...OlderBuildGuard::notice()];
            $ids = null;
        }

        $versioned = self::transcriptVersion($state) >= 2;
        $allocator = \SugarCraft\Code\Support\MessageIdAllocator::new(
            $sessionId,
            $versioned && \is_int($state['nextRef'] ?? null) ? $state['nextRef'] : 1,
        );
        $identities = $versioned && \is_array($state['identities'] ?? null) ? $state['identities'] : [];

        // The envelope describes the rows exactly only while nothing below
        // drops a row or hands one an identity the file does not hold.
        $exact = $ids !== null && $versioned && \is_int($state['nextRef'] ?? null) && \is_string($stateData);
        $rows = [];
        foreach (array_values($messages) as $i => $row) {
            if (!\is_array($row)) {
                $exact = false;
                continue;
            }
            // A stored pending row is healed when revived, so the row the
            // caller holds is not the row on disk.
            if (($row['pendingToolCallId'] ?? null) !== null) {
                $exact = false;
            }
            $identity = $identities[$i] ?? null;
            if (\is_array($identity) && \is_string($identity[0] ?? null) && \is_int($identity[1] ?? null)) {
                $row['id'] ??= $identity[0];
                $row['ref'] ??= $identity[1];
            }
            $rows[] = $row;
        }
        foreach ($rows as $row) {
            $allocator->observe(self::carriedIdentity($row)[1]);
        }
        foreach ($rows as $i => $row) {
            $carried = self::carriedIdentity($row);
            $exact = $exact && $carried[0] !== null && $carried[1] !== null;
            [$rows[$i]['id'], $rows[$i]['ref']] = $allocator->identityFor(...$carried);
        }

        // A save already pending from this process may have allocated past
        // what is on disk; the higher mark wins, so no ref is reissued.
        $cached = $this->transcriptAllocators[$sessionId] ?? null;
        if ($cached !== null) {
            $cached->observe($allocator->nextRef() - 1);
        } else {
            $this->transcriptAllocators[$sessionId] = $allocator;
        }

        $stored = null;
        if ($exact && $ids !== null && $flags !== null && \is_string($stateData) && \count($ids) === \count($rows)) {
            /** @var array<int, array{0: string, 1: int}> $kept */
            $kept = [];
            foreach ($identities as $position => $identity) {
                if (\is_int($position) && \is_array($identity) && \is_string($identity[0] ?? null) && \is_int($identity[1] ?? null)) {
                    $kept[$position] = [$identity[0], $identity[1]];
                }
            }
            $stored = [
                'ids' => $ids,
                'flags' => $flags,
                'identities' => $kept,
                'nextRef' => (int) $state['nextRef'],
                'digest' => hash('xxh128', $stateData),
            ];
        }

        return [$rows, $stored];
    }

    /**
     * $sessionId's allocator, primed on first use from the `nextRef` its
     * stored transcript records (1 when it has none, or a version-1 one - whose
     * rows the save in hand is replacing anyway). Primed once per process: the
     * single-writer session lock ({@see lockSession()}) is what keeps another
     * process from allocating under this one.
     */
    private function transcriptAllocator(string $sessionId): \SugarCraft\Code\Support\MessageIdAllocator
    {
        if (isset($this->transcriptAllocators[$sessionId])) {
            return $this->transcriptAllocators[$sessionId];
        }

        $stmt = $this->pdo->prepare('SELECT state_data FROM session_transcripts WHERE session_id = ?');
        $stmt->execute([$sessionId]);
        $stateData = $stmt->fetchColumn();
        $stmt->closeCursor();

        // Only the envelope is decoded - its blob ids are integers - never
        // the message bodies: the mark is all this needs.
        $decoded = \is_string($stateData) ? json_decode($stateData, true) : null;
        $state = \is_array($decoded) && \is_array($decoded[self::CHECKPOINT_ENVELOPE_STATE] ?? null)
            ? $decoded[self::CHECKPOINT_ENVELOPE_STATE]
            : (\is_array($decoded) ? $decoded : []);
        $nextRef = self::transcriptVersion($state) >= 2 && \is_int($state['nextRef'] ?? null) ? $state['nextRef'] : 1;

        return $this->transcriptAllocators[$sessionId] = \SugarCraft\Code\Support\MessageIdAllocator::new($sessionId, $nextRef);
    }

    /**
     * The transcript schema a stored state was written with: its `v`, or 1
     * when it has none.
     *
     * @param array<string, mixed> $state
     */
    private static function transcriptVersion(array $state): int
    {
        return \is_int($state['v'] ?? null) ? $state['v'] : 1;
    }

    /**
     * The `[id, ref]` a transcript row already carries, each null when absent
     * or malformed.
     *
     * @return array{0: ?string, 1: ?int}
     */
    private static function carriedIdentity(mixed $row): array
    {
        if ($row instanceof Message) {
            return [$row->id, $row->ref];
        }
        if (!\is_array($row)) {
            return [null, null];
        }

        return [
            \is_string($row['id'] ?? null) && $row['id'] !== '' ? $row['id'] : null,
            \is_int($row['ref'] ?? null) && $row['ref'] >= 1 ? $row['ref'] : null,
        ];
    }

    /**
     * The `[id, ref]` $message has, or null when it has none yet: the identity
     * it carries (a reloaded row), else the one a save or
     * {@see assignIdentity()} gave its row (roadmap O-2b).
     *
     * This is how a LIVE row's identity is read. Chat never holds a stamped
     * copy of a row it minted - the field stays null until the session is
     * reloaded - but the store remembers what it gave the row, by its
     * {@see Message::rowKey()}, so every wither of it answers the same. A row
     * that has been saved only as a duplicate of another row answers with its
     * own, instance-keyed identity.
     *
     * @return array{0: string, 1: int}|null
     */
    public function identityOf(Message $message): ?array
    {
        [$id, $ref] = self::carriedIdentity($message);
        if ($id !== null && $ref !== null) {
            return [$id, $ref];
        }

        return $this->duplicateIdentities[$message] ?? $this->givenIdentities[$message->rowKey()] ?? null;
    }

    /**
     * $message's identity, allocated now from $sessionId's allocator when its
     * row has none yet - so a host can name a row in an event BEFORE the
     * debounced save reaches it, and that save then writes the same identity
     * (it observes every given ref before allocating any).
     *
     * @return array{0: string, 1: int}
     */
    public function assignIdentity(string $sessionId, Message $message): array
    {
        $known = $this->identityOf($message);
        if ($known !== null) {
            return $known;
        }

        $given = $this->givenIdentities ??= new \WeakMap();
        [$id, $ref] = self::carriedIdentity($message);

        return $given[$message->rowKey()] = $this->transcriptAllocator($sessionId)->identityFor($id, $ref);
    }

    /**
     * Append one durable event to $sessionId's log and return its `seq`
     * (roadmap O-2b; the `session_events` table, Appendix O §6.4).
     *
     * The seq is `MAX(seq) + 1` read and written inside one `BEGIN IMMEDIATE`
     * transaction, so two writers on one database can never take the same
     * number and a restarted process continues where the log left off. It is
     * never reused: retention trims from the OLD end only, so MAX survives.
     *
     * The session row is recreated if it has gone, for the reason
     * {@see saveTranscript()} recreates it - the foreign key would otherwise
     * refuse the write - and, exactly as there, EXCEPT for an id the user
     * deleted (SES-1-P5, cure-W7): a tombstoned id writes nothing and answers
     * seq 0, the same "no event" sentinel {@see sessionEventBounds()} gives
     * for a log that never was. A never-minted id still gets its row.
     *
     * Retention: once the log holds more than $retain events the oldest are
     * dropped in the same transaction; a reader whose cursor fell behind
     * {@see sessionEventBounds()}'s oldest seq must resync from a snapshot.
     * $retain below 1 keeps everything.
     *
     * @param array<string, mixed> $payload JSON-encodable; invalid UTF-8 is substituted, never fatal
     * @param int|null $tsMs milliseconds since the epoch; null is now
     *
     * @throws \InvalidArgumentException on an empty type
     * @throws \JsonException on a payload JSON cannot encode at all (e.g. INF)
     */
    public function appendSessionEvent(
        string $sessionId,
        string $type,
        array $payload = [],
        ?int $tsMs = null,
        int $retain = 0,
    ): int {
        if (trim($type) === '') {
            throw new \InvalidArgumentException('A session event needs a non-empty type.');
        }

        $encoded = json_encode(
            $payload === [] ? new \stdClass() : $payload,
            JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        );
        $tsMs ??= (int) floor(microtime(true) * 1000);

        return $this->writeTransaction(function () use ($sessionId, $type, $encoded, $tsMs, $retain): int {
            if ($this->sessionStore->session($sessionId) === null) {
                // SES-1-P5 (cure-W7): destroyed on purpose, not yet minted.
                // An event for a deleted session writes nothing — no
                // resurrected `candy-code/unknown` row, and no event orphaned
                // behind the foreign key that needs one — and the refused
                // append answers 0 rather than a seq that was never earned.
                if ($this->sessionTombstoned($sessionId)) {
                    return 0;
                }

                $this->sessionStore->createSession($sessionId, 'candy-code', 'unknown');
            }

            $max = $this->pdo->prepare('SELECT COALESCE(MAX(seq), 0) FROM session_events WHERE session_id = ?');
            $max->execute([$sessionId]);
            $seq = (int) $max->fetchColumn() + 1;
            $max->closeCursor();

            $this->pdo->prepare('
                INSERT INTO session_events (session_id, seq, ts, type, payload) VALUES (?, ?, ?, ?, ?)
            ')->execute([$sessionId, $seq, $tsMs, $type, $encoded]);

            if ($retain >= 1 && $seq > $retain) {
                $this->pdo->prepare('DELETE FROM session_events WHERE session_id = ? AND seq <= ?')
                    ->execute([$sessionId, $seq - $retain]);
            }

            return $seq;
        });
    }

    /**
     * $sessionId's events with a seq above $afterSeq, oldest first, at most
     * $limit of them - one page of a replay. The rows are fetched in full
     * before they are returned, so no read cursor stays open across a later
     * INSERT (the WAL note on this store).
     *
     * $throughSeq bounds the page from above (roadmap O-3b, Appendix O §6.8):
     * a subscriber replays exactly the events up to the seq it was told when
     * it subscribed, and hears everything after it live — so an event logged
     * while the replay is paging is delivered once, live, never twice.
     *
     * @return list<array{seq: int, ts: int, type: string, payload: array<string, mixed>}>
     */
    public function sessionEvents(string $sessionId, int $afterSeq = 0, int $limit = 200, ?int $throughSeq = null): array
    {
        $stmt = $this->pdo->prepare('
            SELECT seq, ts, type, payload FROM session_events
            WHERE session_id = ? AND seq > ? AND seq <= ? ORDER BY seq ASC LIMIT ?
        ');
        $stmt->bindValue(1, $sessionId);
        $stmt->bindValue(2, $afterSeq, PDO::PARAM_INT);
        $stmt->bindValue(3, $throughSeq ?? PHP_INT_MAX, PDO::PARAM_INT);
        $stmt->bindValue(4, max(1, $limit), PDO::PARAM_INT);
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $stmt->closeCursor();

        return array_map(static function (array $row): array {
            $payload = json_decode((string) $row['payload'], true);

            return [
                'seq' => (int) $row['seq'],
                'ts' => (int) $row['ts'],
                'type' => (string) $row['type'],
                'payload' => \is_array($payload) ? $payload : [],
            ];
        }, $rows);
    }

    /**
     * `[oldest, latest]` seq in $sessionId's log: oldest is null when the log
     * is empty, latest is 0 then. A replay cursor below oldest - 1 has lost
     * events to retention and must resync from a snapshot (Appendix O §6.8).
     *
     * @return array{0: ?int, 1: int}
     */
    public function sessionEventBounds(string $sessionId): array
    {
        $stmt = $this->pdo->prepare('SELECT MIN(seq), MAX(seq) FROM session_events WHERE session_id = ?');
        $stmt->execute([$sessionId]);
        $row = $stmt->fetch(PDO::FETCH_NUM);
        $stmt->closeCursor();

        $oldest = \is_array($row) && $row[0] !== null ? (int) $row[0] : null;

        return [$oldest, $oldest === null ? 0 : (int) $row[1]];
    }

    /**
     * The newest event of one of $types in $sessionId's log, or null when it
     * holds none.
     *
     * @param non-empty-list<string> $types
     *
     * @return array{seq: int, type: string, payload: array<string, mixed>}|null
     */
    public function newestSessionEvent(string $sessionId, array $types): ?array
    {
        $stmt = $this->pdo->prepare('SELECT seq, type, payload FROM session_events WHERE session_id = ? AND type IN (' . implode(',', array_fill(0, \count($types), '?')) . ') ORDER BY seq DESC LIMIT 1');
        $stmt->execute([$sessionId, ...$types]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        if (!\is_array($row)) {
            return null;
        }
        $payload = json_decode((string) $row['payload'], true);

        return ['seq' => (int) $row['seq'], 'type' => (string) $row['type'], 'payload' => \is_array($payload) ? $payload : []];
    }

    /**
     * Append one accounted provider call to the session's durable spend
     * ledger (SES-1) and fold it into the row's cached `cost_usd` /
     * `cost_unpriced` in the SAME transaction — the cache and the records
     * may disagree only mid-write, never after one.
     *
     * THE ONE APPEND SITE, reached through the closure
     * {@see \SugarCraft\Code\Host\SpendLedger::account()} hands every
     * accounted call to. A missing session row is recreated around the write
     * for the reason {@see appendSessionEvent()} states for the same FK —
     * EXCEPT for an id the user deleted (SES-1-P5): the tombstone ledger
     * turns that recreate from a lazy mint into a resurrection of a session
     * as `candy-code/unknown`, so a tombstoned id answers false and nothing
     * is written. The polarity is the point — a never-minted id still gets
     * its row exactly as every late settle before this ledger did.
     *
     * Like {@see saveContextLedger()}, this returns false rather than
     * throwing when the store refuses: the tracker in the process already
     * carries the truth for THIS session, and losing a ledger row to a busy
     * database must never cost the user their turn. `$model` is the model
     * the call was billed against, recorded for the OBS-3 rollups; null is
     * honest for paths that cannot name one.
     *
     * THE SOURCE RIDES THE SAME SEAM (C-SES-8.b). `$source` is the settle
     * arm that billed the call — `turn`, `aux`, `compact`, `title`, `goal`,
     * `superseded` — threaded from the site that knows it, so `/usage
     * sources` can answer where the money went by WORK, not just by model.
     * Null is honest for a caller that cannot name one and for every row
     * written before the column existed. `$usage`'s `delegatedTokens` is
     * stamped alongside, the sub-agent prompt tokens the total already
     * carries but the ledger never kept.
     */
    public function appendUsageRecord(string $sessionId, Usage $usage, ?string $model = null, ?string $source = null): bool
    {
        if ($sessionId === '') {
            return false;
        }

        try {
            $appended = $this->writeTransaction(function () use ($sessionId, $usage, $model, $source): bool {
                if ($this->sessionStore->session($sessionId) === null) {
                    // SES-1-P5: destroyed on purpose, not yet minted. The
                    // late settle of a deleted session writes nothing — no
                    // ledger row, no resurrected sessions row — and answers
                    // false without an announcement: the session the money
                    // was spent in is gone, which is precisely what the user
                    // asked for.
                    if ($this->sessionTombstoned($sessionId)) {
                        return false;
                    }

                    $this->sessionStore->createSession($sessionId, 'candy-code', 'unknown');
                }

                $this->pdo->prepare('
                    INSERT INTO usage_records
                        (session_id, ts, model, total_tokens, input_tokens, output_tokens,
                         cache_read_tokens, cache_creation_tokens, reasoning_tokens, cost_usd, unpriced,
                         delegated_tokens, source)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                ')->execute([
                    $sessionId,
                    time(),
                    $model,
                    $usage->totalTokens,
                    $usage->inputTokens,
                    $usage->outputTokens,
                    $usage->cacheReadTokens,
                    $usage->cacheCreationTokens,
                    $usage->reasoningTokens,
                    $usage->costUsd,
                    $usage->unpricedModel !== null ? 1 : 0,
                    $usage->delegatedTokens,
                    $source,
                ]);

                $this->sessionStore->addSessionSpend($sessionId, $usage->costUsd, $usage->unpricedModel !== null);

                return true;
            });
        } catch (\Throwable $error) {
            // SES-1: still fail-soft — the in-process tracker carries this
            // session's truth and a busy database must never cost the user
            // their turn — but "soft" was never meant to mean SILENT. The
            // drop lands on the runtime-notice seam once per process, the
            // same channel (and the same latch shape) as the missing-snapshot
            // notice below; a row lost to SQLITE_BUSY is something the
            // session can no longer DO with its money figures, and `/usage`
            // reading low is not self-evident anywhere else.
            self::announceDroppedUsageRecord($sessionId, $error);

            return false;
        }

        return $appended === true;
    }

    /**
     * Whether $sessionId sits in the delete tombstone (SES-1-P5): an id the
     * user destroyed, which the lazy recreate must refuse, as opposed to an
     * id simply not minted yet, which it must serve. Absence of the table —
     * a database no store carrying this schema has ever opened — reads as
     * "nothing was ever deleted", the honest answer for such a file and the
     * exact behavior every append predating this ledger observed.
     */
    private function sessionTombstoned(string $sessionId): bool
    {
        try {
            $stmt = $this->pdo->prepare('SELECT 1 FROM session_tombstones WHERE id = ?');
            $stmt->execute([$sessionId]);
            $found = $stmt->fetchColumn();
            $stmt->closeCursor();
        } catch (\PDOException) {
            return false;
        }

        return $found !== false;
    }

    /**
     * What $sessionId's durable ledger holds: call count, token sum, dollar
     * sum, and whether ANY row was unpriced — or null when the session
     * recorded nothing (a fresh launch and a session that only ever saw
     * unreported calls are the same answer here, and neither needs a
     * tracker).
     *
     * @return null|array{calls: int, totalTokens: int, costUsd: float, unpriced: bool}
     */
    public function usageTotals(string $sessionId): ?array
    {
        $stmt = $this->pdo->prepare('
            SELECT COUNT(*), COALESCE(SUM(total_tokens), 0), COALESCE(SUM(cost_usd), 0.0), COALESCE(MAX(unpriced), 0)
              FROM usage_records WHERE session_id = ?
        ');
        $stmt->execute([$sessionId]);
        $row = $stmt->fetch(PDO::FETCH_NUM);
        $stmt->closeCursor();

        $calls = \is_array($row) ? (int) $row[0] : 0;
        if ($calls === 0) {
            return null;
        }

        return [
            'calls' => $calls,
            'totalTokens' => (int) $row[1],
            'costUsd' => (float) $row[2],
            'unpriced' => (int) $row[3] !== 0,
        ];
    }

    /**
     * The durable ledger folded by DAY and MODEL — the rollup OBS-3's
     * `/usage` answers from. Days come back newest-first, models
     * alphabetically inside a day; `$sessionId` narrows to one session, or to
     * several, and null spans every session the table holds. Rows written before the
     * model was threaded carry a null model and group together under it —
     * the renderer says so honestly rather than inventing a name.
     *
     * `$windowDays` (OBS-3) trims to the last N whole UTC days INCLUSIVE of
     * today: the cutoff is midnight UTC of today minus N−1 days, so `/usage
     * 7` answers "this day and the six before it" — a boundary stable to the
     * day, never a sliding now-minus-168h whose span drifts mid-page. The
     * zone is UTC because the day bucket is `date(ts, 'unixepoch')`; the
     * page labels it (the audit's m-9: an unlabeled UTC bucket reads as a
     * local one to every viewer west of Greenwich).
     *
     * The unpriced bit is MAX per group, so a group with one blind row is a
     * blind group, and the `≥` law (SES-1) says so wherever the group's
     * dollars are printed.
     *
     * @param string|list<string>|null $sessionId
     *
     * @return list<array{day: string, model: ?string, calls: int, totalTokens: int, costUsd: float, unpriced: bool}>
     */
    public function usageDayModelRollups(string|array|null $sessionId = null, ?int $windowDays = null): array
    {
        $clause = self::usageWindowClause($sessionId, $windowDays);
        $stmt = $this->pdo->prepare('
            SELECT date(ts, \'unixepoch\') AS day, model, COUNT(*), COALESCE(SUM(total_tokens), 0), COALESCE(SUM(cost_usd), 0.0), COALESCE(MAX(unpriced), 0)
              FROM usage_records' . $clause['where'] . '
             GROUP BY day, model
             ORDER BY day DESC, model
        ');
        $stmt->execute($clause['params']);

        $rows = [];
        foreach ($stmt->fetchAll(PDO::FETCH_NUM) as $row) {
            $rows[] = [
                'day' => (string) $row[0],
                'model' => $row[1] === null ? null : (string) $row[1],
                'calls' => (int) $row[2],
                'totalTokens' => (int) $row[3],
                'costUsd' => (float) $row[4],
                'unpriced' => (int) $row[5] !== 0,
            ];
        }
        $stmt->closeCursor();

        return $rows;
    }

    /**
     * The same ledger folded by MODEL alone, newest activity first — the
     * per-model totals `/usage` prints under the day grid. `$windowDays`
     * trims exactly as {@see usageDayModelRollups()} does, so the totals
     * row, the model table and the day grid answer for one window.
     *
     * @param string|list<string>|null $sessionId
     *
     * @return list<array{model: ?string, calls: int, totalTokens: int, costUsd: float, unpriced: bool}>
     */
    public function usageModelRollups(string|array|null $sessionId = null, ?int $windowDays = null): array
    {
        $clause = self::usageWindowClause($sessionId, $windowDays);
        $stmt = $this->pdo->prepare('
            SELECT model, COUNT(*), COALESCE(SUM(total_tokens), 0), COALESCE(SUM(cost_usd), 0.0), COALESCE(MAX(unpriced), 0)
              FROM usage_records' . $clause['where'] . '
             GROUP BY model
             ORDER BY MAX(ts) DESC
        ');
        $stmt->execute($clause['params']);

        $rows = [];
        foreach ($stmt->fetchAll(PDO::FETCH_NUM) as $row) {
            $rows[] = [
                'model' => $row[0] === null ? null : (string) $row[0],
                'calls' => (int) $row[1],
                'totalTokens' => (int) $row[2],
                'costUsd' => (float) $row[3],
                'unpriced' => (int) $row[4] !== 0,
            ];
        }
        $stmt->closeCursor();

        return $rows;
    }

    /**
     * The same ledger folded by SOURCE alone — the per-work attribution
     * `/usage sources` answers from (C-SES-8.b). `$windowDays` trims exactly
     * as {@see usageDayModelRollups()} does. Rows carry the delegated prompt
     * tokens the model folds never show, and a source of NULL — every row
     * written before attribution existed — groups together under it rather
     * than being invented a name.
     *
     * @param string|list<string>|null $sessionId
     *
     * @return list<array{source: ?string, calls: int, totalTokens: int, delegatedTokens: int, costUsd: float, unpriced: bool}>
     */
    public function usageSourceRollups(string|array|null $sessionId = null, ?int $windowDays = null): array
    {
        $clause = self::usageWindowClause($sessionId, $windowDays);
        $stmt = $this->pdo->prepare('
            SELECT source, COUNT(*), COALESCE(SUM(total_tokens), 0), COALESCE(SUM(delegated_tokens), 0), COALESCE(SUM(cost_usd), 0.0), COALESCE(MAX(unpriced), 0)
              FROM usage_records' . $clause['where'] . '
             GROUP BY source
             ORDER BY MAX(ts) DESC
        ');
        $stmt->execute($clause['params']);

        $rows = [];
        foreach ($stmt->fetchAll(PDO::FETCH_NUM) as $row) {
            $rows[] = [
                'source' => $row[0] === null ? null : (string) $row[0],
                'calls' => (int) $row[1],
                'totalTokens' => (int) $row[2],
                'delegatedTokens' => (int) $row[3],
                'costUsd' => (float) $row[4],
                'unpriced' => (int) $row[5] !== 0,
            ];
        }
        $stmt->closeCursor();

        return $rows;
    }

    /**
     * Both `/usage` folds answered from ONE read snapshot (OBS-3-P2).
     *
     * Run loose, the grid fold and the model fold were two autocommit reads,
     * so a settle landing between them printed one window twice: the totals
     * row already counted the call the day grid above it had never seen.
     * `BEGIN DEFERRED` snapshots the WAL connection at the fold's first
     * read and holds it to COMMIT — the pair can no longer straddle a
     * commit — without taking the write lock a `BEGIN IMMEDIATE` would (the
     * folds are reads, and `/usage` on a busy database must not queue
     * behind a writer). A transaction the caller already holds on this
     * connection is the snapshot the caller meant; ride it, never nest.
     *
     * @param string|list<string>|null $sessionId
     *
     * @return array{days: list<array{day: string, model: ?string, calls: int, totalTokens: int, costUsd: float, unpriced: bool}>, models: list<array{model: ?string, calls: int, totalTokens: int, costUsd: float, unpriced: bool}>, sources: list<array{source: ?string, calls: int, totalTokens: int, delegatedTokens: int, costUsd: float, unpriced: bool}>}
     */
    public function usageRollups(string|array|null $sessionId = null, ?int $days = null): array
    {
        $ownTransaction = false;
        try {
            $this->pdo->exec('BEGIN DEFERRED');
            $ownTransaction = true;
        } catch (\PDOException) {
            // A transaction this connection already carries is invisible to
            // PDO::inTransaction() on builds whose pdo_sqlite never asks
            // SQLite for its autocommit state (the same lie
            // SessionStore::immediateTransaction() documents) — the refusal
            // to nest is the signal, and the folds read inside the frame
            // that exists.
        }

        try {
            $rollups = [
                'days' => $this->usageDayModelRollups($sessionId, $days),
                'models' => $this->usageModelRollups($sessionId, $days),
                // C-SES-8.b: the attribution fold joins the frame rather
                // than reading loose beside it — one window, one snapshot,
                // three tables that can never disagree about a settle that
                // landed mid-page.
                'sources' => $this->usageSourceRollups($sessionId, $days),
            ];
        } catch (\Throwable $e) {
            if ($ownTransaction) {
                try {
                    $this->pdo->exec('ROLLBACK');
                } catch (\PDOException) {
                }
            }

            throw $e;
        }

        if ($ownTransaction) {
            $this->pdo->exec('COMMIT');
        }

        return $rollups;
    }

    /**
     * OBS-3: one WHERE builder for both `/usage` folds, so a window can
     * never narrow one table and not the other. Null window and null scope
     * keep the clause empty — the byte-identical SQL every pre-window row of
     * this store answered from.
     *
     * @param string|list<string>|null $sessionId
     *
     * @return array{where: string, params: list<string|int>}
     */
    private static function usageWindowClause(string|array|null $sessionId, ?int $windowDays): array
    {
        $conditions = [];
        $params = [];
        if (\is_array($sessionId)) {
            // SQLite reads `IN ()` as no row at all, which is what no session has.
            $conditions[] = 'session_id IN (' . implode(', ', array_fill(0, \count($sessionId), '?')) . ')';
            $params = $sessionId;
        } elseif ($sessionId !== null) {
            $conditions[] = 'session_id = ?';
            $params[] = $sessionId;
        }
        if ($windowDays !== null) {
            $conditions[] = 'ts >= ?';
            // Midnight UTC today, N-1 days back: whole UTC days inclusive.
            $params[] = (int) (floor(time() / 86400) * 86400) - ($windowDays - 1) * 86400;
        }

        return [
            'where' => $conditions === [] ? '' : ' WHERE ' . implode(' AND ', $conditions),
            'params' => $params,
        ];
    }

    /**
     * A {@see TokenTracker} reseeded from the session's durable ledger, or
     * null when the ledger is empty — the SES-1 resume seam. The launch
     * hands the answer to Chat's `tokenTracker:` argument, whose `?? new
     * TokenTracker()` fallback keeps a fresh session starting at zero with
     * byte-identical semantics to every launch before this table existed.
     *
     * The sums land via {@see TokenTracker::addTotalUsage()} — the unsplit
     * bucket — because every row this table holds was accounted through
     * `addTotalUsage()` on its way in: the reseeded tracker reports the same
     * figures, in the same buckets, with the same lower-bound disclosure
     * (the `unpriced` bit restores {@see TokenTracker::noteUnpricedUsage()}),
     * as the session that wrote the rows.
     */
    public function resumedTokenTracker(string $sessionId): ?TokenTracker
    {
        $totals = $this->usageTotals($sessionId);
        if ($totals === null) {
            return null;
        }

        $tracker = new TokenTracker();
        $tracker->addTotalUsage($totals['totalTokens'], $totals['costUsd']);
        if ($totals['unpriced']) {
            $tracker->noteUnpricedUsage();
        }

        return $tracker;
    }

    /**
     * The cached dollar figure on the session row (SES-1) — see
     * {@see SessionStore::sessionCost()}.
     */
    public function sessionCost(string $sessionId): ?float
    {
        return $this->sessionStore->sessionCost($sessionId);
    }

    /**
     * The most recently used session that holds a conversation — a saved
     * transcript or at least one checkpoint — or null when none does.
     *
     * What `--continue` means. "The most recent row" is the wrong answer now
     * that every launch opens a row of its own: a launch quit without typing
     * is newer than the conversation the user wants back, and continuing it
     * would open an empty chat.
     *
     * Only the user's own conversations count: a sub-agent's transcript is
     * newer than the session that delegated to it, and an archived session
     * was put away on purpose, so neither is what `--continue` means.
     *
     * @return array<string, mixed>|null
     */
    public function latestResumableSession(): ?array
    {
        return $this->latestResumableSessionScoped(null);
    }

    /**
     * The `--continue` pick for THIS checkout (sugar_issues.md ISS-026).
     *
     * `--continue` is a project-scoped verb in spirit — the conversation you
     * were having HERE — but the row's `cwd` is only written by launches
     * since audit B1, so a strict filter would strand exactly the old history
     * the flag exists to restore, and rows seeded through seedSession() carry
     * no cwd either. The ladder therefore asks this checkout first, falls
     * back to the global newest, and reports whether the answer crossed
     * projects so the caller can say so out loud. The fallback is deliberate
     * leniency, not an oversight: silently resuming nothing when there is
     * something resumable is the worse failure.
     *
     * @return array{0: array<string, mixed>, 1: bool}|null the row, and
     *         whether it came from a different working directory than $cwd;
     *         null when nothing is resumable at all
     */
    public function latestResumableSessionFromCwd(?string $cwd): ?array
    {
        $scoped = $cwd === null || $cwd === '' ? null : $this->latestResumableSessionScoped($cwd);
        if ($scoped !== null) {
            return [$scoped, false];
        }

        $global = $this->latestResumableSession();
        if ($global === null) {
            return null;
        }

        // Crossing only "counts" when the row demonstrably lives elsewhere:
        // rows with no recorded cwd (seeded rows, pre-B1 history) name no
        // other project, and announcing a crossing we cannot see would
        // blame a provenance gap on the user's own checkout.
        $rowCwd = \is_string($global['cwd'] ?? null) ? $global['cwd'] : '';

        return [$global, $cwd !== null && $cwd !== '' && $rowCwd !== '' && $rowCwd !== $cwd];
    }

    /**
     * Shared query behind {@see latestResumableSession()} and the scoped
     * first rung of {@see latestResumableSessionFromCwd()}. One SQL body on
     * purpose: a second copy of the resumable-row predicate would drift the
     * two rungs apart, and the whole ladder is only sound because both rungs
     * mean "resumable" identically.
     *
     * @return array<string, mixed>|null
     */
    private function latestResumableSessionScoped(?string $cwd): ?array
    {
        $sql = '
            SELECT s.* FROM sessions s
            WHERE s.kind <> \'subagent\' AND s.archived_at IS NULL';
        if ($cwd !== null) {
            $sql .= ' AND s.cwd = ?';
        }
        $sql .= '
              AND (EXISTS (SELECT 1 FROM session_transcripts t WHERE t.session_id = s.id)
                OR EXISTS (SELECT 1 FROM checkpoints c WHERE c.session_id = s.id))
            ORDER BY s.updated_at DESC, s.rowid DESC
            LIMIT 1
        ';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($cwd === null ? [] : [$cwd]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $stmt->closeCursor();

        return \is_array($row) ? $row : null;
    }

    /**
     * Delete sessions that never held anything: unnamed, no transcript, no
     * checkpoint, no stored message, and untouched for at least
     * $minAgeSeconds. Returns how many went.
     *
     * Every launch now opens a session of its own, so a launch that was
     * quit without typing leaves an empty row behind; without this the
     * `/sessions` picker and the tab strip fill up with them. Nothing a user
     * could want back is deleted — an empty row has no content by definition —
     * and the age floor keeps it from taking the fresh row a client in
     * another terminal opened moments ago. Rows go through
     * {@see deleteSession()} so the session-list memo and the blob cache see
     * the delete. Sub-agent rows are left to their parent's lifecycle, and a
     * pinned row is kept however empty it is.
     */
    public function pruneEmptySessions(?string $exemptSessionId = null, int $minAgeSeconds = 3600): int
    {
        // ISS-102: the transcript NOT EXISTS clause used to be what decided
        // emptiness — but saveTranscript() persists the launch notices on
        // quit, so every session this tool ever opened carried a transcript
        // row and none could ever be pruned. A transcript whose message rows
        // are ALL UI-only (persisted notices, never model context) is as empty
        // as none: the blob is judged on the PHP side, where JSON can be read.
        $stmt = $this->pdo->prepare('
            SELECT s.id FROM sessions s
            WHERE (s.name IS NULL OR s.name = \'\')
              AND s.kind <> \'subagent\'
              AND s.pinned = 0
              AND s.updated_at < ?
              AND s.id != ?
              AND NOT EXISTS (SELECT 1 FROM checkpoints c WHERE c.session_id = s.id)
              AND NOT EXISTS (SELECT 1 FROM messages m WHERE m.session_id = s.id)
        ');
        $stmt->execute([gmdate('Y-m-d H:i:s', time() - max(0, $minAgeSeconds)), $exemptSessionId ?? '']);
        $ids = array_values(array_filter(
            $stmt->fetchAll(PDO::FETCH_COLUMN),
            fn (mixed $id): bool => \is_string($id) && $this->transcriptIsUiOnlyOrAbsent($id),
        ));

        foreach ($ids as $id) {
            $this->deleteSession((string) $id);
        }

        return \count($ids);
    }

    /**
     * Whether a session's persisted transcript holds no content a resume
     * would need: no transcript row at all, or one whose interned messages
     * are every single one `uiOnly` (ISS-102, the launch-notices shape).
     *
     * Fail-closed: an envelope that does not decode, a blob row that is
     * missing or unparseable, or a message that simply does not carry the
     * `uiOnly` flag all answer "not empty". The cost of a wrong true here is
     * a deleted history; the cost of a wrong false is one more stale tab.
     */
    private function transcriptIsUiOnlyOrAbsent(string $sessionId): bool
    {
        $stmt = $this->pdo->prepare('SELECT state_data FROM session_transcripts WHERE session_id = ?');
        $stmt->execute([$sessionId]);
        $stateData = $stmt->fetchColumn();
        $stmt->closeCursor();

        if (!\is_string($stateData)) {
            return true;
        }

        $decoded = json_decode($stateData, false);
        if (!$decoded instanceof \stdClass) {
            return false;
        }

        if (($decoded->{self::CHECKPOINT_ENVELOPE_VERSION} ?? null) === 2) {
            // The `uiOnly` marks are beside the bodies, not in them. A list
            // that does not decode answers "not empty", as below.
            $rows = $this->decodeCheckpoint($stateData)['messages'] ?? null;

            if (!\is_array($rows)) {
                return false;
            }
            foreach ($rows as $row) {
                if (!\is_array($row) || ($row['uiOnly'] ?? null) !== true) {
                    return false;
                }
            }

            return true;
        }

        $envelope = ($decoded->{self::CHECKPOINT_ENVELOPE_VERSION} ?? null) === 1
            && \is_array($decoded->{self::CHECKPOINT_ENVELOPE_MESSAGES} ?? null);

        if ($envelope) {
            /** @var list<int> $blobIds */
            $blobIds = array_values(array_filter(
                $decoded->{self::CHECKPOINT_ENVELOPE_MESSAGES},
                static fn (mixed $id): bool => \is_int($id) && $id > 0,
            ));
            if ($blobIds === []) {
                // No ids at all: either a genuinely empty conversation, or
                // every row was already unreadable when it was written. An
                // empty conversation is prunable; unknown bytes are not ours
                // to judge — but the ids were dropped by the SAME filter, so
                // a corrupt list reads as empty here and in every reader.
                return count($decoded->{self::CHECKPOINT_ENVELOPE_MESSAGES}) === count($blobIds)
                    || $decoded->{self::CHECKPOINT_ENVELOPE_MESSAGES} === [];
            }

            $placeholders = implode(',', array_fill(0, count($blobIds), '?'));
            $blobs = $this->pdo->prepare("SELECT payload FROM checkpoint_blobs WHERE session_id = ? AND id IN ({$placeholders})");
            $blobs->execute(array_merge([$sessionId], $blobIds));
            $payloads = $blobs->fetchAll(PDO::FETCH_COLUMN);
            $blobs->closeCursor();

            if (count($payloads) !== count($blobIds)) {
                return false;
            }

            foreach ($payloads as $payload) {
                if (!\is_string($payload)) {
                    return false;
                }
                $message = json_decode($payload, false);
                if (!$message instanceof \stdClass || ($message->uiOnly ?? null) !== true) {
                    return false;
                }
            }

            return true;
        }

        // Pre-envelope inline shape: judge the rows exactly as the envelope
        // branch judges blobs.
        $rows = $decoded->messages ?? null;
        if (!\is_array($rows)) {
            return false;
        }
        foreach ($rows as $message) {
            if (!$message instanceof \stdClass || ($message->uiOnly ?? null) !== true) {
                return false;
            }
        }

        return true;
    }

    /**
     * Retrieve a specific checkpoint by index — a live one: a row a rewind
     * moved onto the redo stack is not returned (see {@see redoStack()}).
     *
     * @param string $sessionId The session ID
     * @param int $index The checkpoint index
     * @return array|null The checkpoint state data, or null if not found
     */
    public function checkpoint(string $sessionId, int $index): ?array
    {
        $stmt = $this->pdo->prepare('
            SELECT state_data FROM checkpoints WHERE session_id = ? AND "index" = ? AND undone = 0
        ');
        $stmt->execute([$sessionId, $index]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        // restoreCheckpoint() WRITES immediately after calling this, so the
        // read transaction a live cursor holds would straddle that write and
        // suppress the WAL auto-checkpoint — the same trap saveCheckpoint()
        // fell into. Closed explicitly rather than left to $stmt's scope.
        $stmt->closeCursor();

        if (!$row) {
            return null;
        }

        return $this->decodeCheckpoint((string) $row['state_data']);
    }

    /**
     * BC forwarder for the pre-rename accessor name.
     *
     * @deprecated The `get`-prefixed form breaks the house bare-accessor
     *     convention; kept only as a BC forwarder. Use
     *     {@see self::checkpoint()} instead. REMOVED-IN: 2.0.0.
     */
    public function getCheckpoint(string $sessionId, int $index): ?array { return $this->checkpoint($sessionId, $index); }

    /**
     * List recent live checkpoints for a session, newest first. Rows on the
     * redo stack are left out (see {@see redoStack()}).
     *
     * @param string $sessionId The session ID
     * @param int $limit Maximum number of checkpoints to return (default 100)
     * @return array<int, array{index: int, created_at: string, state_data: array}> Checkpoint summaries
     */
    public function listCheckpoints(string $sessionId, int $limit = 100): array
    {
        $stmt = $this->pdo->prepare('
            SELECT "index", created_at, state_data
            FROM checkpoints
            WHERE session_id = ? AND undone = 0
            ORDER BY "index" DESC
            LIMIT ?
        ');
        $stmt->execute([$sessionId, $limit]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return array_map(function ($row) {
            return [
                'index' => (int) $row['index'],
                'created_at' => $row['created_at'],
                'state_data' => $this->decodeCheckpoint((string) $row['state_data']),
            ];
        }, $rows);
    }

    /**
     * Which prompt each live checkpoint was taken for, newest first: the id it
     * was saved with or, for one saved before checkpoints named their prompt,
     * the draft it kept. A snapshot asks this of every session it is taken of,
     * so a named row's state is not even read, and an older one's (which may
     * hold a whole conversation) once per process: the draft never changes.
     *
     * @return list<array{index: int, createdAt: string, promptId: string|null, draft: string}>
     */
    public function checkpointPrompts(string $sessionId, int $limit = 100): array
    {
        $stmt = $this->pdo->prepare('
            SELECT id, "index", created_at, prompt_id FROM checkpoints
            WHERE session_id = ? AND undone = 0 ORDER BY "index" DESC LIMIT ?
        ');
        $stmt->execute([$sessionId, max(1, $limit)]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $prompts = [];
        foreach ($rows as $row) {
            $id = (int) $row['id'];
            [$promptId, $draft] = $row['prompt_id'] !== null ? [(string) $row['prompt_id'], ''] : $this->unnamedPrompts[$id] ??= $this->readPrompt($id);
            $prompts[] = ['index' => (int) $row['index'], 'createdAt' => (string) $row['created_at'], 'promptId' => $promptId, 'draft' => $draft];
        }

        return $prompts;
    }

    /** @return array{0: string|null, 1: string} the prompt id and the draft checkpoint row $id says itself */
    private function readPrompt(int $id): array
    {
        $stmt = $this->pdo->prepare('SELECT state_data FROM checkpoints WHERE id = ?');
        $stmt->execute([$id]);
        $state = self::ownState((string) $stmt->fetchColumn());
        $stmt->closeCursor();

        return [self::promptIdOf($state), \is_string($state['inputBuf'] ?? null) ? $state['inputBuf'] : ''];
    }

    /** @param array<string, mixed> $state */
    private static function promptIdOf(array $state): ?string
    {
        $id = $state[self::CHECKPOINT_PROMPT_KEY][0] ?? null;

        return \is_string($id) && $id !== '' ? $id : null;
    }

    /**
     * The workspace outcome of each live checkpoint, by index, newest first;
     * null where none was recorded. No message body is loaded.
     *
     * @return array<int, array<string, mixed>|null>
     */
    public function checkpointWorkspaces(string $sessionId, int $limit = 100): array
    {
        $stmt = $this->pdo->prepare('
            SELECT "index", state_data FROM checkpoints
            WHERE session_id = ? AND undone = 0 ORDER BY "index" DESC LIMIT ?
        ');
        $stmt->execute([$sessionId, max(1, $limit)]);
        $workspaces = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $workspaces[(int) $row['index']] = $this->workspaceOf((string) $row['state_data']);
        }

        return $workspaces;
    }

    /**
     * Restore checkpoint $index and return its state data.
     *
     * THE ROWS FROM $index UP ARE SET ASIDE, NOT DELETED (item 3.A-2; this
     * deleted them, so a rewind could not be undone). They are marked
     * {@see CHECKPOINT_UNDONE} and form the redo stack, its lowest row —
     * $index itself — being the state the conversation is now at. Every live
     * reader stops seeing them at once, refs and message bodies stay, and
     * {@see redoCheckpoint()} steps back up through them. The next
     * {@see saveCheckpoint()} deletes them, refs and bodies included.
     *
     * $redoTip is the state being left (the conversation as it stands, with
     * its files when $root is given). It is recorded as the stack's top row
     * — {@see CHECKPOINT_REDO_TIP} — only when there is no stack yet: with
     * one, the state being left is the stack's lowest row already, so a
     * second rewind adds rows below it rather than a second top. When the
     * files went back first, the row {@see keepFiles()} saved them in, $kept,
     * is that top: it holds the same conversation, and the files are no longer
     * there to be snapshotted.
     *
     * @param string $sessionId The session ID
     * @param int $index The checkpoint index to restore
     * @param array<string, mixed>|null $redoTip the state /redo returns to last
     * @param string|null $root the project whose files the tip snapshots, with
     *        those checkpoint $index holds that a new snapshot would leave out:
     *        to /redo they would look created since, and be deleted
     * @param int|null $kept the index of the kept files' row
     * @return array|null The restored state data, or null if not found
     */
    public function restoreCheckpoint(string $sessionId, int $index, ?array $redoTip = null, ?string $root = null, ?int $kept = null): ?array
    {
        $tipIndex = null;
        // Read and mark under one write lock, so another writer cannot add a
        // checkpoint between the read and the update.
        $state = $this->writeTransaction(function () use ($sessionId, $index, $redoTip, $kept, &$tipIndex): ?array {
            $this->newerFormat->refuse($sessionId);
            $state = $this->checkpoint($sessionId, $index);
            if ($state === null) {
                return null;
            }

            $hadStack = $this->redoStack($sessionId) !== [];
            $this->pdo->prepare('
                UPDATE checkpoints SET undone = ?, undone_moves = undone_moves + 1 WHERE session_id = ? AND "index" >= ? AND undone = ?
            ')->execute([self::CHECKPOINT_UNDONE, $sessionId, $index, self::CHECKPOINT_LIVE]);

            if ($kept !== null && !$hadStack) {
                $this->pdo->prepare('
                    UPDATE checkpoints SET undone = ?, undone_moves = undone_moves + 1 WHERE session_id = ? AND "index" = ? AND undone = ?
                ')->execute([self::CHECKPOINT_REDO_TIP, $sessionId, $kept, self::CHECKPOINT_FILES_KEPT]);
            } elseif ($redoTip !== null && !$hadStack) {
                $tipIndex = $this->insertCheckpointRow($sessionId, $redoTip, self::CHECKPOINT_REDO_TIP);
            }

            // After the tip is written, which snapshots the ledger being left.
            $this->restoreCheckpointLedger($sessionId, 'session_id = ? AND "index" = ?', [$sessionId, $index]);

            return $state;
        });

        // The tip's files, after the commit and before the caller restores
        // the target's: this is the snapshot /redo puts back at the end.
        if ($tipIndex !== null && $root !== null && $root !== '') {
            $target = $state[self::CHECKPOINT_WORKSPACE_KEY] ?? $state['state_data'][self::CHECKPOINT_WORKSPACE_KEY] ?? null;
            try {
                $this->captureWorkspace($sessionId, $tipIndex, $root, \is_array($target) && WorkspaceCheckpointer::isCaptured($target) ? $target : null);
            } catch (\Throwable) {
                // The tip simply has no files to return to; /redo says so.
            }
        }

        return $state;
    }

    /**
     * The redo stack, lowest index first: the first row is the state the
     * conversation is at, each later one a step /redo can take, the last the
     * state the first rewind left (`tip`). Empty when there is nothing to
     * redo. Each row carries its workspace outcome (null when none was
     * recorded), read without loading a message body.
     *
     * @return list<array{index: int, tip: bool, workspace: array<string, mixed>|null}>
     */
    public function redoStack(string $sessionId): array
    {
        $stmt = $this->pdo->prepare('
            SELECT "index", undone, state_data FROM checkpoints
            WHERE session_id = ? AND undone IN (1, 2) ORDER BY "index" ASC
        ');
        $stmt->execute([$sessionId]);

        return array_map(fn (array $row): array => [
            'index' => (int) $row['index'],
            'tip' => (int) $row['undone'] === self::CHECKPOINT_REDO_TIP,
            'workspace' => $this->workspaceOf((string) $row['state_data']),
        ], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * Take one step up the redo stack: the row above the lowest becomes the
     * state the conversation is at, and the rows below it are live again.
     * Reaching the tip ends the stack — the tip row is deleted (it is the
     * state after the last turn, not a checkpoint taken before one) and its
     * ref dropped once the write commits; the snapshot commit stays in the
     * object store for the caller's file restore. With $filesLeftAt, the
     * snapshot the files still are at because they could not follow, the tip
     * stays as kept files instead: nothing else holds them.
     *
     * @param array<string, mixed>|null $filesLeftAt
     * @return array{index: int, tip: bool, state: array<string, mixed>}|null
     *         null when there is no step to take
     */
    public function redoCheckpoint(string $sessionId, ?array $filesLeftAt = null): ?array
    {
        try {
            $step = $this->writeTransaction(function () use ($sessionId, $filesLeftAt): ?array {
                $this->newerFormat->refuse($sessionId);
                $stmt = $this->pdo->prepare('
                    SELECT id, "index", undone, state_data FROM checkpoints
                    WHERE session_id = ? AND undone IN (1, 2) ORDER BY "index" ASC LIMIT 2
                ');
                $stmt->execute([$sessionId]);
                $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
                if (\count($rows) < 2) {
                    return null;
                }
                $to = $rows[1];
                $state = $this->decodeCheckpoint((string) $to['state_data']);
                if ($state === null) {
                    return null;
                }
                $tip = (int) $to['undone'] === self::CHECKPOINT_REDO_TIP;

                $this->pdo->prepare('
                    UPDATE checkpoints SET undone = ?, undone_moves = undone_moves + 1 WHERE session_id = ? AND undone = ? AND "index" < ?
                ')->execute([self::CHECKPOINT_LIVE, $sessionId, self::CHECKPOINT_UNDONE, (int) $to['index']]);
                $this->restoreCheckpointLedger($sessionId, 'id = ?', [(int) $to['id']]);

                if ($tip && $filesLeftAt !== null) {
                    $this->pdo->prepare('UPDATE checkpoints SET undone = ?, undone_moves = undone_moves + 1, state_data = ? WHERE id = ?')->execute([
                        self::CHECKPOINT_FILES_KEPT,
                        $this->withStateKey((string) $to['state_data'], self::FILES_RESTORED_TO_KEY, $filesLeftAt),
                        (int) $to['id'],
                    ]);
                } elseif ($tip) {
                    $this->queueWorkspaceRefDrops('id = ?', [(int) $to['id']]);
                    $this->pdo->prepare('DELETE FROM checkpoints WHERE id = ?')->execute([(int) $to['id']]);
                    $this->collectCheckpointBlobs($sessionId);
                }

                return ['index' => (int) $to['index'], 'tip' => $tip, 'state' => $state];
            });
        } catch (\Throwable $e) {
            $this->discardWorkspaceRefOps();
            throw $e;
        }
        $this->flushWorkspaceRefOps();

        return $step;
    }

    /**
     * For a command that moves files before it moves the conversation, so that
     * one held back by the format has moved neither.
     *
     * @throws \RuntimeException when a newer build saved $sessionId
     */
    public function refuseNewerFormat(string $sessionId): void
    {
        $this->newerFormat->refuse($sessionId);
    }

    /**
     * Snapshot the files at $root before a restore overwrites them with
     * $restoreTo, for `/redo` to put back: {@see keptFiles()}. For a restore no
     * redo-stack row remembers the files before. Kept until the next
     * {@see saveCheckpoint()}, like the stack. An outcome other than `captured`
     * kept nothing, and the restore must not go ahead.
     *
     * @param array<string, mixed> $state the conversation as it stands, in a checkpoint's shape
     * @param array<string, mixed> $restoreTo the snapshot about to be restored
     * @return array<string, mixed> the capture's outcome
     */
    public function keepFiles(string $sessionId, array $state, string $root, array $restoreTo): array
    {
        $index = $this->writeTransaction(function () use ($sessionId, $restoreTo, $state): int {
            $this->newerFormat->refuse($sessionId);

            return $this->insertCheckpointRow(
                $sessionId,
                [self::FILES_RESTORED_TO_KEY => $restoreTo] + $state,
                self::CHECKPOINT_FILES_KEPT,
            );
        });
        try {
            $workspace = $this->captureWorkspace($sessionId, $index, $root, $restoreTo);
        } catch (\Throwable $e) {
            $this->dropKeptFiles($sessionId, $index);
            throw $e;
        }
        if (!WorkspaceCheckpointer::isCaptured($workspace)) {
            $this->dropKeptFiles($sessionId, $index);
        }

        return $workspace;
    }

    /**
     * The files the latest {@see keepFiles()} saved, and the snapshot they were
     * then restored to: only while the files still match that one does putting
     * these back overwrite nothing.
     *
     * @return array{index: int, workspace: array<string, mixed>, restoredTo: array<string, mixed>}|null
     */
    public function keptFiles(string $sessionId): ?array
    {
        $stmt = $this->pdo->prepare('
            SELECT "index", state_data FROM checkpoints
            WHERE session_id = ? AND undone = ? ORDER BY "index" DESC LIMIT 1
        ');
        $stmt->execute([$sessionId, self::CHECKPOINT_FILES_KEPT]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        $state = \is_array($row) ? self::ownState((string) $row['state_data']) : [];
        $workspace = $state[self::CHECKPOINT_WORKSPACE_KEY] ?? null;
        $restoredTo = $state[self::FILES_RESTORED_TO_KEY] ?? null;

        return \is_array($row) && \is_array($workspace) && \is_array($restoredTo)
            ? ['index' => (int) $row['index'], 'workspace' => $workspace, 'restoredTo' => $restoredTo]
            : null;
    }

    /** Forget what {@see keepFiles()} saved as $index, its ref included. */
    public function dropKeptFiles(string $sessionId, int $index): void
    {
        try {
            $this->writeTransaction(function () use ($sessionId, $index): void {
                $row = [$sessionId, $index, self::CHECKPOINT_FILES_KEPT];
                $this->queueWorkspaceRefDrops('session_id = ? AND "index" = ? AND undone = ?', $row);
                $this->pdo->prepare('DELETE FROM checkpoints WHERE session_id = ? AND "index" = ? AND undone = ?')->execute($row);
                // A newer build may have saved the session since, and names
                // its messages in a way that would look like none.
                if (!$this->newerFormat->holds($sessionId)) {
                    $this->collectCheckpointBlobs($sessionId);
                }
            });
        } catch (\Throwable $e) {
            $this->discardWorkspaceRefOps();
            throw $e;
        }
        $this->flushWorkspaceRefOps();
    }

    /**
     * Delete the redo stack of $sessionId outright — what the next
     * {@see saveCheckpoint()} does on its own.
     */
    public function discardRedoStack(string $sessionId): void
    {
        try {
            $this->writeTransaction(function () use ($sessionId): void {
                $this->discardRedoStackRows($sessionId);
            });
        } catch (\Throwable $e) {
            $this->discardWorkspaceRefOps();
            throw $e;
        }
        $this->flushWorkspaceRefOps();
    }

    /**
     * Inside a write: delete the redo-stack rows, queue their refs, and
     * collect the message bodies only they named.
     */
    private function discardRedoStackRows(string $sessionId): void
    {
        if ($this->setAsideCount($sessionId) === 0) {
            return;
        }
        $this->queueWorkspaceRefDrops('session_id = ? AND undone <> 0', [$sessionId]);
        $this->pdo->prepare('DELETE FROM checkpoints WHERE session_id = ? AND undone <> 0')->execute([$sessionId]);
        // A rewind explicitly discarded this state, so the messages only it
        // referenced stop being worth keeping.
        $this->collectCheckpointBlobs($sessionId);
    }

    /** The redo stack's rows and the files kept beside it. */
    private function setAsideCount(string $sessionId): int
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM checkpoints WHERE session_id = ? AND undone <> 0');
        $stmt->execute([$sessionId]);
        $count = (int) $stmt->fetchColumn();
        // An open cursor across the write that follows blocks the WAL
        // auto-checkpoint; see insertCheckpoint().
        $stmt->closeCursor();

        return $count;
    }

    /**
     * Strip EVERY checkpoint row of one session — `gc purge
     * --strip-checkpoints` (gc-cli-1106 B3). This is the
     * {@see discardRedoStackRows()} idiom widened from the redo stack
     * (`undone <> 0`) to the whole session, carrying its laws unchanged:
     * workspace refs are queued before the rows vanish, and
     * {@see collectCheckpointBlobs()} runs after, so message blobs only
     * these checkpoints named stop being billed — purge never
     * reimplements blob accounting. Returns the deleted row count.
     *
     * A session in a format this build does not know keeps all of them: which
     * message blobs its transcript names cannot be told, so the collection
     * would take the conversation the strip is meant to leave.
     */
    public function stripSessionCheckpoints(string $sessionId): int
    {
        $deleted = 0;

        try {
            $this->writeTransaction(function () use ($sessionId, &$deleted): void {
                if ($this->newerFormat->holds($sessionId)) {
                    return;
                }
                $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM checkpoints WHERE session_id = ?');
                $stmt->execute([$sessionId]);
                $deleted = (int) $stmt->fetchColumn();
                // Cursor discipline per insertCheckpoint(): a held read
                // cursor across the DELETE below stalls the WAL checkpoint.
                $stmt->closeCursor();

                if ($deleted === 0) {
                    return;
                }

                $this->queueWorkspaceRefDrops('session_id = ?', [$sessionId]);
                $this->pdo->prepare('DELETE FROM checkpoints WHERE session_id = ?')->execute([$sessionId]);
                $this->collectCheckpointBlobs($sessionId);
            });
        } catch (\Throwable $e) {
            $this->discardWorkspaceRefOps();
            throw $e;
        }

        $this->flushWorkspaceRefOps();

        return $deleted;
    }

    /**
     * Drop `checkpoint_blobs` rows no surviving checkpoint of this session
     * references any more.
     */
    private function collectCheckpointBlobs(string $sessionId): void
    {
        $this->deleteBlobsOutside($sessionId, $this->liveBlobIds($sessionId));
        $this->ledgers->collect($sessionId);
    }

    /**
     * Delete the bodies this process stored for $sessionId and has since
     * replaced in its transcript — a tool call's running row once its result
     * is in, a history a compaction rewrote — that no checkpoint names
     * either. For the end of a session here: nothing else collects them until
     * the session passes its checkpoint cap, which most never do.
     *
     * Only bodies this process wrote. What an earlier version left in the
     * database stays until `gc purge --clean-duplicate-blobs` is asked for.
     */
    public function collectReplacedBodies(string $sessionId): void
    {
        $replaced = $this->replacedBlobIds[$sessionId] ?? [];
        unset($this->replacedBlobIds[$sessionId], $this->insertedBlobIds[$sessionId]);
        if ($replaced === []) {
            return;
        }

        $this->writeTransaction(function () use ($sessionId, $replaced): void {
            // Saved by a newer build since: what it names cannot be told.
            if ($this->newerFormat->holds($sessionId)) {
                return;
            }
            $live = $this->liveBlobIds($sessionId);
            $dead = array_diff_key($replaced, $live);
            if ($dead === []) {
                return;
            }
            // Ids are ints this process read back from its own inserts.
            $this->pdo
                ->prepare('DELETE FROM checkpoint_blobs WHERE session_id = ? AND id IN (' . implode(',', array_keys($dead)) . ')')
                ->execute([$sessionId]);
            $this->keepInternedBlobs($sessionId, static fn (int $id): bool => !isset($dead[$id]));
        });
    }

    /**
     * `gc purge --clean-duplicate-blobs` for one session: store each message
     * body once and drop the ones nothing names ({@see CheckpointPacker}).
     * In one transaction, so an interrupted run leaves the session as it was.
     *
     * @return int how many bodies are gone
     */
    public function packSession(string $sessionId): int
    {
        return $this->writeTransaction(function () use ($sessionId): int {
            if ($this->newerFormat->holds($sessionId)) {
                return 0;
            }
            $count = $this->pdo->prepare('SELECT COUNT(*) FROM checkpoint_blobs WHERE session_id = ?');
            $count->execute([$sessionId]);
            $before = (int) $count->fetchColumn();
            $count->closeCursor();

            CheckpointPacker::new($this->pdo)->rewrite($sessionId);
            $this->forgetInternedBlobs($sessionId);
            $this->collectCheckpointBlobs($sessionId);

            $count->execute([$sessionId]);
            $after = (int) $count->fetchColumn();
            $count->closeCursor();

            return $before - $after;
        });
    }

    /**
     * The body ids a checkpoint or the transcript of $sessionId names.
     *
     * @return array<int, true>
     */
    private function liveBlobIds(string $sessionId): array
    {
        // The transcript row interns into the same blob table, so its ids are
        // live too — without it a /rewind would collect the messages the
        // resumable transcript still names, and the next resume would read
        // back nothing.
        $stmt = $this->pdo->prepare('
            SELECT state_data FROM checkpoints WHERE session_id = ?
            UNION ALL
            SELECT state_data FROM session_transcripts WHERE session_id = ?
        ');
        $stmt->execute([$sessionId, $sessionId]);

        $live = [];
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $stateData) {
            $decoded = json_decode((string) $stateData, true);
            $ids = is_array($decoded) ? ($decoded[self::CHECKPOINT_ENVELOPE_MESSAGES] ?? null) : null;
            if (!is_array($ids)) {
                continue;
            }
            foreach ($ids as $id) {
                $live[(int) $id] = true;
            }
        }

        return $live;
    }

    /** @param array<int, true> $live */
    private function deleteBlobsOutside(string $sessionId, array $live): void
    {
        if ($live === []) {
            $this->pdo->prepare('DELETE FROM checkpoint_blobs WHERE session_id = ?')->execute([$sessionId]);
        } else {
            // Ids are ints straight out of (int) casts, never user text.
            $keep = implode(',', array_keys($live));
            $this->pdo
                ->prepare("DELETE FROM checkpoint_blobs WHERE session_id = ? AND id NOT IN ({$keep})")
                ->execute([$sessionId]);
        }

        // Ids this instance had interned may have just been deleted, so drop
        // exactly those from the cache and keep the rest. Forgetting the
        // whole session instead would make the next save re-look-up every
        // hash in the history, and since pruneOldCheckpoints() now collects
        // on every turn past the retention limit, that cold lookup would
        // become the steady state. Other instances see the delete through
        // forgetInternedBlobsIfStale().
        $this->keepInternedBlobs($sessionId, static fn (int $id): bool => isset($live[$id]));
    }

    /**
     * After this connection deleted some of $sessionId's bodies: forget the
     * interned ids $kept answers false for, and only those.
     *
     * @param \Closure(int): bool $kept
     */
    private function keepInternedBlobs(string $sessionId, \Closure $kept): void
    {
        if (isset($this->blobIds[$sessionId])) {
            $this->blobIds[$sessionId] = array_filter($this->blobIds[$sessionId], $kept);
        }
        if (isset($this->rowBlobIds[$sessionId])) {
            $rows = new \WeakMap();
            foreach ($this->rowBlobIds[$sessionId] as $message => $id) {
                if ($kept($id)) {
                    $rows[$message] = $id;
                }
            }
            $this->rowBlobIds[$sessionId] = $rows;
        }
        $this->adoptOwnBlobEpoch();
    }

    /**
     * Prune old checkpoints to keep the count under the limit.
     */
    private function pruneOldCheckpoints(string $sessionId, int $maxCheckpoints): void
    {
        $countStmt = $this->pdo->prepare('SELECT COUNT(*) FROM checkpoints WHERE session_id = ?');
        $countStmt->execute([$sessionId]);
        $count = (int) $countStmt->fetchColumn();
        // Same open-cursor-blocks-the-WAL-checkpoint trap as saveCheckpoint().
        $countStmt->closeCursor();

        if ($count <= $maxCheckpoints) {
            return;
        }

        // Delete oldest checkpoints to bring count down to maxCheckpoints
        $deleteCount = $count - $maxCheckpoints;
        $this->queueWorkspaceRefDrops(
            'id IN (SELECT id FROM checkpoints WHERE session_id = ? ORDER BY "index" ASC LIMIT ?)',
            [$sessionId, $deleteCount],
        );
        $deleteStmt = $this->pdo->prepare('
            DELETE FROM checkpoints
            WHERE session_id = ? AND id IN (
                SELECT id FROM checkpoints WHERE session_id = ?
                ORDER BY "index" ASC
                LIMIT ?
            )
        ');
        $deleteStmt->execute([$sessionId, $sessionId, $deleteCount]);

        // The pruned checkpoints may have been the last reference to some
        // blobs. This used to be left to /rewind alone, on the theory that
        // blob storage is O(distinct messages) either way — but history is
        // not append-only: /compact replaces it wholesale and a tool
        // placeholder is replaced in place, so the bodies that fall out of
        // history are referenced only by checkpoints this prune deletes. A
        // session that never rewound kept them forever: 29 orphans out of 150
        // blobs in the audit's repro, each up to a 1 MiB tool result (audit
        // SES-4). The scan reads this session's ≤ MAX_CHECKPOINTS_PER_SESSION
        // envelopes plus its transcript, inside the save's transaction.
        $this->collectCheckpointBlobs($sessionId);
    }

    /**
     * Queue the snapshot refs of the checkpoint rows matching $where for
     * deletion once the current write commits.
     *
     * @param list<mixed> $params
     */
    private function queueWorkspaceRefDrops(string $where, array $params): void
    {
        $stmt = $this->pdo->prepare("SELECT state_data FROM checkpoints WHERE {$where}");
        $stmt->execute($params);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $stateData) {
            $workspace = $this->workspaceOf((string) $stateData);
            if (WorkspaceCheckpointer::isCaptured($workspace)) {
                $this->pendingRefDrops[] = $workspace;
            }
        }
    }

    /**
     * Every pinned snapshot this database records, by session. A substring
     * pre-filter keeps the scan to rows that can hold one; each match is
     * decoded and checked, so a false positive costs a decode, never a drop.
     *
     * @return array<string, list<array<string, mixed>>>
     */
    private function workspaceRefsBySession(): array
    {
        $stmt = $this->pdo->prepare('SELECT session_id, state_data FROM checkpoints WHERE instr(state_data, ?) > 0');
        $stmt->execute(['"' . self::CHECKPOINT_WORKSPACE_KEY . '"']);
        $bySession = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $workspace = $this->workspaceOf((string) $row['state_data']);
            if (WorkspaceCheckpointer::isCaptured($workspace)) {
                $bySession[(string) $row['session_id']][] = $workspace;
            }
        }

        return $bySession;
    }

    /**
     * The workspace outcome stored in a raw `state_data` payload, envelope or
     * inline, without loading any message blob.
     *
     * @return array<string, mixed>|null
     */
    private function workspaceOf(string $stateData): ?array
    {
        if (!str_contains($stateData, '"' . self::CHECKPOINT_WORKSPACE_KEY . '"')) {
            return null;
        }
        $workspace = self::ownState($stateData)[self::CHECKPOINT_WORKSPACE_KEY] ?? null;

        return \is_array($workspace) ? $workspace : null;
    }

    /**
     * What a raw `state_data` payload, envelope or inline, says itself: every
     * key but the message bodies it only refers to.
     *
     * @return array<string, mixed>
     */
    private static function ownState(string $stateData): array
    {
        $decoded = json_decode($stateData, true);
        $version = \is_array($decoded) ? ($decoded[self::CHECKPOINT_ENVELOPE_VERSION] ?? null) : null;
        // A newer build's envelope too: taken for none, its snapshot would
        // look like one no checkpoint names, and be dropped.
        $state = self::isEnvelopeVersion($version) || NewerFormatGuard::isNewer($version)
            ? ($decoded[self::CHECKPOINT_ENVELOPE_STATE] ?? null)
            : $decoded;

        return \is_array($state) ? $state : [];
    }

    /**
     * $stateData with {@see CHECKPOINT_WORKSPACE_KEY} set to $workspace.
     *
     * @param array<string, mixed> $workspace
     */
    private function withWorkspace(string $stateData, array $workspace): string
    {
        return $this->withStateKey($stateData, self::CHECKPOINT_WORKSPACE_KEY, $workspace);
    }

    /**
     * $stateData, envelope or inline, with $key of the state set to $value.
     *
     * @param array<string, mixed> $value
     */
    private function withStateKey(string $stateData, string $key, array $value): string
    {
        $decoded = json_decode($stateData, false);
        if (!$decoded instanceof \stdClass) {
            return $stateData;
        }
        $envelope = self::isEnvelopeVersion($decoded->{self::CHECKPOINT_ENVELOPE_VERSION} ?? null);
        $state = $envelope ? ($decoded->{self::CHECKPOINT_ENVELOPE_STATE} ?? null) : $decoded;
        if (!$state instanceof \stdClass) {
            return $stateData;
        }
        $state->{$key} = $value;

        return self::encodeJson($decoded);
    }

    /** Apply the queued ref deletions and copies, then forget them. */
    private function flushWorkspaceRefOps(): void
    {
        [$drops, $copies] = [$this->pendingRefDrops, $this->pendingRefCopies];
        $this->discardWorkspaceRefOps();
        if ($copies !== []) {
            WorkspaceCheckpointer::copyRefs($copies);
        }
        if ($drops !== []) {
            WorkspaceCheckpointer::dropRefs($drops);
        }
    }

    /** Forget the queued ref operations of a write that rolled back. */
    private function discardWorkspaceRefOps(): void
    {
        $this->pendingRefDrops = [];
        $this->pendingRefCopies = [];
    }
}
