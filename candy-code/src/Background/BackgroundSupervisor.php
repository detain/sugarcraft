<?php

declare(strict_types=1);

namespace SugarCraft\Code\Background;

use SugarCraft\Code\Agents\Agent;
use SugarCraft\Code\Agents\Live\AgentInbox;
use SugarCraft\Code\Agents\Live\WorkflowRunProjection;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Support\Daemonize;
use SugarCraft\Code\Support\OpcacheFlags;
use SugarCraft\Code\Support\PrivateDir;
use SugarCraft\Code\Support\ProcessContainment;
use SugarCraft\Code\Support\ProcessTree;
use SugarCraft\Code\Support\SafeDelete;
use SugarCraft\Code\Support\ToolIpcFiles;
use SugarCraft\Code\Support\TempDir;
use SugarCraft\Code\Support\UnixSocketPath;
use SugarCraft\Code\Tui\StallDetector;
use SugarCraft\Code\Tui\StallWarning;
use React\Promise\Deferred;
use React\Promise\PromiseInterface;
use SugarCraft\Core\Util\Proc\BoundedShutdown;

/**
 * Manages all background sessions as a supervisor process.
 *
 * The supervisor monitors session health via heartbeats, marks stalled
 * sessions, and routes messages between the TUI and each session. Health
 * monitoring reuses the same heartbeat contract as Phase 1's ProcessExecutor:
 * each session reports a heartbeat on a fixed interval, and the supervisor
 * marks it stalled if heartbeats stop arriving.
 *
 * Mirrors charmbracelet/crush background session supervisor design.
 *
 * ## IPC trust model (audit M5)
 *
 * Every background session's socket, buffer, secret token and sidecar log live
 * inside ONE per-process directory under `sys_get_temp_dir()` created 0700, and
 * every file inside it is created 0600. That alone takes a foreign uid out of
 * reach on Linux — a unix-socket `connect()` and an append to the buffer both
 * need directory traversal — but the directory is not the only line:
 *
 *  - The first handshake used to be trusted by arrival order (`HELLO:<id>:<pid>`
 *    parsed whoever spoke first) and the session id is a timestamp plus four
 *    random bytes, not a credential. A co-tenant on a shared `/tmp` could race
 *    the real daemon, register under a spoofed pid, and later receive the
 *    RESUME traffic — or drive `STOP` against a pid the supervisor never
 *    spawned (local DoS once that pid was recycled).
 *  - So the handshake now carries a per-spawn secret: `spawnSession()` mints 32
 *    hex bytes with `random_bytes()`, writes them 0600 to a token file, and
 *    hands the DAEMON ONLY THE PATH in its argv config — the token bytes never
 *    travel in argv, which every local user can read through `/proc`. The
 *    connection is accepted only when the fourth handshake field matches the
 *    minted token under `hash_equals()`, and the recorded pid is kept together
 *    with that process's `/proc` start time so `isProcessRunning()` refuses a
 *    recycled pid wearing the dead daemon's number.
 *  - Fail-safe in both directions: a missing or unreadable token file is a
 *    refusal, never a trust; the runner's command loop authenticates every
 *    connection the same way before honouring `STOP`.
 *  - A7 put a major version on the wire: the greeting is now
 *    `HELLO:v2:<id>:<pid>:<token>`, the unversioned four-field line still
 *    parses as legacy major 1, and a greeter offering any other major is
 *    refused LOUDLY (a named error, logged and surfaced) rather than joining
 *    the silent malformed pile — misreading a future protocol as garbage is
 *    the fallback this section exists to refuse.
 */
final class BackgroundSupervisor implements SessionNotificationInterface, SessionStopNotificationInterface
{
    /**
     * Heartbeat timeout in seconds — matching Phase 1's ProcessExecutor.
     */
    public const HEARTBEAT_TIMEOUT_SECS = 15;

    /**
     * How long {@see spawnSession()} waits, total, for an AUTHENTICATED
     * handshake from the daemon it just launched. Connections that fail the
     * token check are refused inside this window and the accept loop keeps
     * going, so a hostile local connect cannot consume the budget by itself.
     */
    private const SPAWN_AUTH_TIMEOUT_SECS = 5.0;

    /**
     * Connections held open at once while one spawn's handshake is pending. A flood
     * past this is simply left in the listen backlog until the spawn's deadline.
     */
    private const SPAWN_MAX_CLIENTS = 16;

    /**
     * How long {@see stopSession()} waits for the daemon to exit after an
     * acknowledged `STOP` or a SIGTERM. The daemon's own worker teardown may
     * spend up to {@see BackgroundSessionRunner::TERMINATE_GRACE_SECONDS} plus
     * its 2 s kill grace before it exits, so the budget is that plus a margin.
     * In practice the worker dies on its first SIGTERM and this returns in
     * well under a second.
     */
    public const STOP_EXIT_WAIT_SECONDS = BackgroundSessionRunner::TERMINATE_GRACE_SECONDS + 3.0;

    /**
     * The shape {@see generateSessionId()} mints. Public so `/bg stop <id>`
     * can tell an id from prose without a second spelling of the format.
     */
    public const SESSION_ID_PATTERN = '/^sess_\d{14}_[0-9a-f]{8}$/';

    /**
     * Name stem of the per-process private IPC directory under the system
     * temp dir: `candy_code_bg_<uid>_<16 hex>`. Public so the startup sweep
     * ({@see sweepStaleIpcDirs()}, reached through
     * {@see ToolIpcFiles::sweepOnce()}) and this class's own mkdir share one
     * spelling.
     */
    public const IPC_DIR_PREFIX = 'candy_code_bg_';

    /** The exact shape {@see ensurePrivateIpcDir()} creates; nothing else is swept. */
    private const IPC_DIR_PATTERN = '/^candy_code_bg_(\d+)_[0-9a-f]{16}$/';

    /**
     * Name suffix of the per-uid session INDEX directory,
     * `candy_code_bg_<uid>_index` beside the IPC directories (roadmap 4.3-3).
     *
     * One record per spawned session, `<sessionId>.json`, 0600 inside a 0700
     * directory: where its daemon's IPC files are, the daemon's pid and
     * `/proc` start time, the task, the agent, and the supervisor process that
     * currently owns it. It is what lets {@see reconnect()} find a daemon that
     * a PREVIOUS process spawned: the IPC directory itself is per-process and
     * random, so without a stable place to look a restarted TUI adopted
     * nothing. Deliberately not an IPC_DIR_PATTERN shape, so the startup sweep
     * never reaps it; {@see reconnect()} prunes its dead records instead.
     */
    public const INDEX_DIR_SUFFIX = '_index';

    /**
     * The status a host records as "last reported" for a session
     * {@see reconnect()} re-adopted from the index and has not yet told the
     * user about. No {@see BackgroundSessionStatus} spells it, so the first
     * poll after a restart always sees a change and reports the session's
     * real status — including the result of one that finished while no TUI
     * was running.
     */
    public const ADOPTED_STATUS = 'adopted';

    /**
     * The tag a background `Task` session carries, `agent:<roster name>`
     * (roadmap 4.3-2) — how {@see ownedActiveSummaries()} tells a delegated
     * agent from a plain `/bg` task.
     */
    public const AGENT_TAG_PREFIX = 'agent:';

    /** The session buffer's suffix; the relay channel derives from it (ISS-004). */
    public const IPC_FILE_BUFFER_SUFFIX = '.buffer';

    /** A record names its session's three IPC files by these exact suffixes. */
    private const IPC_FILE_SUFFIXES = ['socketPath' => '.sock', 'bufferPath' => self::IPC_FILE_BUFFER_SUFFIX, 'tokenPath' => '.token'];

    /**
     * How long EVERY entry of a private IPC directory (and the directory
     * itself) must have gone untouched before the startup sweep removes it
     * (audit BG-2).
     *
     * Age is the liveness signal because it is the one a stranger process can
     * read without talking to the daemon: a running daemon stamps its buffer
     * every {@see BackgroundSessionRunner::HEARTBEAT_INTERVAL_SECS} seconds,
     * and a spawn in progress has just created the directory. A day is
     * thousands of heartbeats of margin — enough that even a wedged daemon
     * whose TUI still shows it as stalled is left alone for a full day,
     * while the leak stays bounded.
     */
    public const STALE_IPC_DIR_SECONDS = 86_400;

    /** S_IFMT, the directory type, and the two entry kinds a session leaves behind. */
    private const STAT_TYPE_MASK = 0o170000;

    private const STAT_DIRECTORY = 0o040000;

    private const STAT_REGULAR_FILE = 0o100000;

    private const STAT_SOCKET = 0o140000;

    /** Connect/read budget for the `AUTH` + `STOP` exchange. */
    private const STOP_IPC_TIMEOUT_SECONDS = 1.0;

    /** Why a session this process asked to stop settled Stopped. */
    private const STOPPED_HERE = 'stopped on request in this candy-code process (`/bg stop`, the stop key of the'
        . ' run\'s view, or a connected client\'s `bg.stop`)';

    /** How long the final tree kill gets before the stop is reported failed. */
    private const STOP_KILL_WAIT_SECONDS = 2.0;

    /**
     * How long a settled session whose result was handed over stays in
     * memory, in seconds: never shorter than the longest agent-list linger
     * (AgentLinger::MAX_SECONDS), so no agents view loses a session it still
     * lists, while `/tasks`, `bg.list` and `bg.output` can still read it.
     */
    public const SETTLED_RETENTION_SECONDS = 3600;

    /**
     * The most settled, handed-over sessions kept in memory at once; the
     * oldest go first past it, even inside {@see SETTLED_RETENTION_SECONDS},
     * so a long run of short jobs cannot grow the table without bound.
     */
    public const SETTLED_KEPT_MAX = 64;

    /** @var array<string, BackgroundSession> Sessions indexed by session ID */
    private array $sessions = [];

    /**
     * Settled sessions an agents view still lists, by the ledger listing
     * them ({@see holdListed()}): the prune never drops one of these, so a
     * row inside its linger cannot vanish early because many other jobs
     * ended. Weak, so a ledger that is gone holds nothing.
     *
     * @var \WeakMap<object, list<string>>|null
     */
    private ?\WeakMap $listedHolds = null;

    /**
     * When each settled session's result was handed over ({@see
     * markAnnounced()}), on the {@see tick()} clock. Its presence is what
     * marks the session announced: only handed-over sessions are ever pruned,
     * and a result still waiting, such as one held for `bg.inject`, keeps its
     * session for as long as it waits. A hand-over made before the first tick
     * records 0 and {@see pruneSettled()} ages it from the first time it sees
     * it, so it can never be counted against a clock the supervisor has not
     * run on.
     *
     * @var array<string, int>
     */
    private array $announcedAt = [];

    /**
     * The clock of the latest {@see tick()}, so a hand-over stamp lands on
     * the supervisor's own timeline and retention counts from the hand-over
     * rather than from the first tick that happened to see the session end.
     */
    private ?int $clockAt = null;

    /** @var SessionNotificationInterface|null Optional listener for session events */
    private ?SessionNotificationInterface $listener = null;

    /** @var bool Whether IPC reconnect has been performed for this supervisor cycle */
    private bool $reconnected = false;

    /**
     * IPC state per session: socket path, buffer file path, secret-token file
     * path, child PID, and the daemon's `/proc` start time — the pid identity
     * fingerprint that lets a recycled pid be refused (audit M5).
     *
     * `tokenPath`/`startTime` are optional only for entries a test injects in
     * the pre-M5 three-key shape; {@see spawnSession()} always writes all five.
     * `inboxKeyId` names the message key the daemon was started with
     * ({@see inboxKey()}), '' when nobody noted one.
     *
     * @var array<string, array{socketPath: string, bufferPath: string, pid: int, tokenPath?: string, startTime?: int|null, answerPath?: ?string, inboxKeyId?: string, dir?: string}>
     */
    private array $sessionIpc = [];

    /**
     * Per-process private directory every session's IPC files live in.
     * Created 0700 on first use by {@see ensurePrivateIpcDir()}.
     */
    private string $ipcDir = '';

    /** Tracks per-session token output rates to detect stalls. */
    private StallDetector $stallDetector;

    /**
     * The directory the private IPC directories AND the session index are
     * created under — the system temp dir in production. A test passes a
     * scratch directory so its records never meet another process's.
     */
    private string $tempRoot;

    /**
     * Last observed buffer-file mtime per session — the daemon's liveness
     * signal. See {@see self::tick()}.
     *
     * @var array<string, int>
     */
    private array $bufferMtimes = [];

    /**
     * Sessions adopted already settled from a record that kept their result
     * ({@see SettledRecord}) and not yet listed by {@see poll()}. Being
     * inactive, nothing else would arm the host's poll for them or list them.
     *
     * @var array<string, true>
     */
    private array $adoptedSettled = [];

    /**
     * Sessions spawned since the last {@see poll()}. One can be over before it:
     * the poll that learns of the daemon then settles it in the same tick, so
     * neither the sessions before that tick nor those after it have it.
     *
     * @var array<string, true>
     */
    private array $spawnedSincePoll = [];

    /**
     * The process this supervisor was built in, as an index-record owner
     * stamp (roadmap 4.3-2). A session is recorded as owned by THIS process
     * even when the spawn happens in a process forked from it: a background
     * `Task` spawns from inside the forked turn child, and the session must
     * belong to the host that will announce its result, not to a child that
     * exits when the turn does.
     *
     * @var array{pid: int, startTime: ?int}
     */
    private array $homeStamp;

    /**
     * Unix second of the last scan for handed-off records
     * ({@see adoptHandedOff()}); the scan is repeated only once the index
     * directory has changed at or after it.
     */
    private int $handoffScannedAt = 0;

    /**
     * The sorted record paths the last {@see adoptHandedOff()} claim pass
     * walked; null forces the next pass. Directory mtimes are whole seconds,
     * so in the second the directory last changed every poll must look
     * again — this is what keeps that look to a listing when the listing is
     * the one already claimed over.
     *
     * @var list<string>|null
     */
    private ?array $handoffScannedPaths = null;

    /**
     * The permission mode daemons spawned WITHOUT an explicit one run in
     * (ISS-004), as its kebab value; null leaves them on the daemon's own
     * documented background (`bypass-permissions`) resolution. A `serve`
     * workspace host sets this to
     * its admitted session mode once per server (the {@see
     * \SugarCraft\Code\Protocol\ServerContext} construction), which is how
     * the host-side `/bg` and `/fork` inherit the operator's choice — the
     * `bg.spawn` RPC names the mode on every spawn and does not consult this.
     * A local TUI's supervisor never learns one: the launch configured no
     * server mode, and the daemon's documented bypass-permissions default
     * (PERMISSIONS.md) stays exactly where its rejection notice says it is.
     */
    private ?string $spawnPermissionMode = null;

    /**
     * Spawns whose daemon has been launched but has not authenticated yet, keyed by
     * session id. {@see advanceSpawns()} owns them: the accept and the handshake are
     * driven from the event loop, never waited on inside the TUI thread.
     *
     * @var array<string, array<string, mixed>>
     */
    private array $pendingSpawns = [];

    /** Seconds an {@see expectTag()} holds for a spawn that never comes. */
    private const EXPECTED_TAG_SECONDS = 10.0;

    /** @var array<string, array{float, \WeakReference<object>}> tag => when it was announced, and what goes on to launch it ({@see expectTag()}) */
    private array $expectedTags = [];

    /**
     * Launchers this supervisor is reaping without waiting on them: a failed
     * spawn's launcher being terminated, or a settled spawn's launcher still
     * alive for a moment. {@see advanceLauncherReaps()} polls each one from
     * {@see advanceSpawns()} and escalates on its own bounded budget, so a
     * reap never parks the loop that drives it.
     *
     * @var list<array{proc: mixed, stage: string, deadline: float, ownerPid: int}>
     */
    private array $launcherReaps = [];

    /**
     * Stops in flight, keyed by session id. {@see advanceStops()} drives each one
     * through its rungs without sleeping.
     *
     * @var array<string, array<string, mixed>>
     */
    private array $pendingStops = [];

    /**
     * The sessions this process has asked to stop, keyed by session id, each
     * with the pid that asked. A stop that gave up ({@see failStop()}) can
     * still land later, and the daemon's bare `stopped` record cannot say who
     * sent it: this is how a settle found by {@see tick()} or by a second stop
     * still names this process, not another one.
     *
     * @var array<string, int|false>
     */
    private array $stopsAskedHere = [];

    /** @var array<string, array{stamp: list<int>, record: array<string, mixed>}> the index as last read, by session id */
    private array $indexKnown = [];

    private int $indexReads = 0;

    /**
     * Id of the rewake chain that keeps the TUI's stop rungs advancing, or null when
     * none runs. {@see advanceRewakeChain()} owns it.
     */
    private ?int $rewakeChain = null;

    /** Last chain id {@see advanceRewakeChain()} handed out. */
    private int $rewakeChainSeq = 0;

    /**
     * Whether an entry of {@see $pendingSpawns}, {@see $pendingStops} or
     * {@see $launcherReaps} was made by this process. A forked turn child inherits
     * all three, and must not advance or settle them: its handshake, signal and
     * file cleanup would act on its parent's daemon.
     *
     * @param array<string, mixed> $entry
     */
    private static function ownedHere(array $entry): bool
    {
        return ($entry['ownerPid'] ?? null) === getmypid();
    }

    /**
     * True when this process has a spawn, a stop or a retired launcher in flight. A
     * retired launcher counts: {@see advanceLauncherReaps()} runs only from the loop,
     * so the background poll must stay armed until it is collected, or a failed
     * spawn's launcher ignoring SIGTERM would never be SIGKILLed while the TUI is idle.
     */
    private function hasOwnedPending(): bool
    {
        foreach ($this->pendingSpawns as $pending) {
            if (self::ownedHere($pending)) {
                return true;
            }
        }

        return $this->hasOwnedStop() || $this->hasOwnedReap();
    }

    /**
     * True when a stop this process started has not settled. The host keeps its
     * tick re-queuing while this holds, so each rung is advanced without waiting on
     * the two-second poll.
     */
    public function hasStopInFlight(): bool
    {
        return $this->hasOwnedStop();
    }

    /**
     * Decide whether a rewake tick keeps the process's one rewake chain alive. The
     * chain advances every in-flight stop, so a second stop or a spawn tick arriving
     * while it runs is a duplicate and ends there instead of starting a parallel
     * chain. Returns the chain id a re-queued tick must carry, or null when the tick
     * ends the chain or is a duplicate.
     *
     * @param int|null $tickChain the chain the tick carries; null for a tick a stop or spawn queued
     */
    public function advanceRewakeChain(?int $tickChain): ?int
    {
        if (!$this->hasStopInFlight()) {
            $this->rewakeChain = null;

            return null;
        }
        if ($this->rewakeChain === null) {
            $this->rewakeChain = ++$this->rewakeChainSeq;

            return $this->rewakeChain;
        }

        return $tickChain === $this->rewakeChain ? $tickChain : null;
    }

    /** True when this process has a stop in flight. */
    private function hasOwnedStop(): bool
    {
        foreach ($this->pendingStops as $stop) {
            if (self::ownedHere($stop)) {
                return true;
            }
        }

        return false;
    }

    /** Where the session index lives: {@see $tempRoot}, unless a test run pinned another place. */
    private readonly string $indexRoot;

    private static ?string $indexRootForTesting = null;

    /**
     * Keep the session index of every supervisor that names no temp root in
     * $dir (null: the real one). The index is one directory per user, so a
     * test's sessions landed beside the developer's own and stayed there.
     */
    public static function pinIndexRootForTesting(?string $dir): void
    {
        self::$indexRootForTesting = $dir;
    }

    /** True when this process is still reaping a retired launcher. */
    private function hasOwnedReap(): bool
    {
        foreach ($this->launcherReaps as $reap) {
            if (self::ownedHere($reap)) {
                return true;
            }
        }

        return false;
    }

    public function __construct(
        ?SessionNotificationInterface $listener = null,
        ?StallDetector $stallDetector = null,
        ?string $tempRoot = null,
        private readonly ?int $socketPathLimit = null,
    ) {
        $this->listener = $listener;
        $this->stallDetector = $stallDetector ?? new StallDetector();
        $this->tempRoot = rtrim($tempRoot ?? TempDir::path(), '/') ?: '/';
        $this->indexRoot = $tempRoot === null ? self::$indexRootForTesting ?? $this->tempRoot : $this->tempRoot;
        $this->homeStamp = self::ownerStamp();
    }

    /**
     * Start daemons that name no mode of their own in $mode (ISS-004).
     *
     * Typed on the enum on purpose: by the time a mode can reach a spawn
     * config it has passed every admission door the launcher has
     * ({@see \SugarCraft\Code\Server\ServerConfig::admitsPermissionMode()} on
     * a serve), so this seam cannot smuggle a bypass-class mode past a
     * server that refuses one. Null restores the daemon's own default.
     */
    public function setSpawnPermissionMode(?\SugarCraft\Code\Permissions\PermissionMode $mode): void
    {
        $this->spawnPermissionMode = $mode?->value;
    }

    /** The mode daemons with no explicit one run in, or null for the daemon default. */
    public function spawnPermissionMode(): ?string
    {
        return $this->spawnPermissionMode;
    }

    // =========================================================================
    // Session Management
    // =========================================================================

    /**
     * Add a new background session to the supervisor.
     */
    public function addSession(BackgroundSession $session): void
    {
        $this->sessions[$session->id] = $session;
    }

    /**
     * Remove a session from the supervisor by ID.
     */
    public function removeSession(string $sessionId): void
    {
        unset($this->sessions[$sessionId], $this->announcedAt[$sessionId]);
    }

    /**
     * Get a session by ID, or null if not found.
     */
    public function session(string $sessionId): ?BackgroundSession
    {
        return $this->sessions[$sessionId] ?? null;
    }

    /**
     * BC forwarder for the pre-rename accessor name.
     *
     * @deprecated The `get`-prefixed form breaks the house bare-accessor
     *     convention; kept only as a BC forwarder. Use
     *     {@see self::session()} instead. REMOVED-IN: 2.0.0.
     */
    public function getSession(string $sessionId): ?BackgroundSession { return $this->session($sessionId); }

    /** @return array<string, BackgroundSession> every session known here, the ended ones too */
    public function sessions(): array
    {
        return $this->sessions;
    }

    /**
     * Return all active (non-terminal) sessions.
     *
     * @return array<string, BackgroundSession>
     */
    public function activeSessions(): array
    {
        $active = [];
        foreach ($this->sessions as $id => $session) {
            if ($session->isActive()) {
                $active[$id] = $session;
            }
        }
        return $active;
    }

    /**
     * The sessions still doing work: {@see activeSessions()} less the ones
     * that reached a final status the poll has not folded away yet — a
     * session past its deadline above all, which {@see BackgroundSession::isActive()}
     * still counts. Every surface that tells a user or the model what is
     * RUNNING, or what there is to stop, reads this one.
     *
     * @return array<string, BackgroundSession>
     */
    public function liveSessions(): array
    {
        return array_filter($this->activeSessions(), static fn (BackgroundSession $session): bool => !$session->isSettled());
    }

    /**
     * BC forwarder for the pre-rename accessor name.
     *
     * @deprecated The `get`-prefixed form breaks the house bare-accessor
     *     convention; kept only as a BC forwarder. Use
     *     {@see self::activeSessions()} instead. REMOVED-IN: 2.0.0.
     */
    public function getActiveSessions(): array { return $this->activeSessions(); }

    /**
     * How many sessions the conversation $parentSessionId started are still
     * working — the figure a settled session's announcement closes with
     * ({@see BackgroundSession::announcement()}). Null counts every working
     * session, for a result no conversation asked for.
     */
    public function runningCountFor(?string $parentSessionId): int
    {
        $count = 0;
        foreach ($this->activeSessions() as $session) {
            if (!$session->isSettled() && ($parentSessionId === null || $session->parentSessionId() === $parentSessionId)) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * The runs conversation $parentSessionId started that stand otherwise than
     * in $told, the status it was last told of each. A run it was never told
     * of counts, unless its result has been handed over already.
     *
     * @param array<string, string> $told
     * @return list<string>
     */
    public function movedSince(string $parentSessionId, array $told): array
    {
        $moved = [];
        foreach ($this->sessions as $id => $session) {
            if ($session->parentSessionId() === $parentSessionId
                && ($told[$id] ?? null) !== $session->status->value
                && (isset($told[$id]) || !$this->wasAnnounced($id))
            ) {
                $moved[] = $id;
            }
        }

        return $moved;
    }

    /** Whether the result of session $id was handed to its agent, or needs no hand-over ({@see markAnnounced()}). */
    public function wasAnnounced(string $id): bool
    {
        return isset($this->announcedAt[$id]);
    }

    /**
     * The key that signs a message from the user to an agent of session
     * $sessionId's daemon, or null when there is none to sign with: the daemon
     * was started by another launch, or is not known here. A message can then
     * only be sent as the parent agent's.
     */
    public function inboxKey(string $sessionId): ?string
    {
        $has = $this->sessionIpc[$sessionId]['inboxKeyId'] ?? '';
        if ($has === '') {
            return null;
        }
        $key = AgentInbox::daemonKey(self::inboxSubject($sessionId, $this->sessions[$sessionId]->tags ?? []));

        return hash_equals($has, AgentInbox::keyId($key)) ? $key : null;
    }

    /**
     * What a session's message key is derived for: its id, but for a workflow
     * run the run's, so the daemon that resumes a run can verify what the user
     * sent to the steps of the one before it.
     *
     * @param list<mixed> $tags
     */
    private static function inboxSubject(string $sessionId, array $tags): string
    {
        foreach ($tags as $tag) {
            if (is_string($tag) && str_starts_with($tag, WorkflowRunProjection::RUN_TAG_PREFIX)) {
                return $tag;
            }
        }

        return $sessionId;
    }

    /**
     * The permission-relay channel of a session (ISS-004): the `.ask` file a
     * relayed daemon writes its questions to and the answer file the server
     * writes the human's answers back to. The answer path is the SPAWN-MINTED
     * nonce name (F1) when this process minted one or adopted a record that
     * names one; the pre-mint derived `.answer` shape is the fallback, which
     * is what a daemon born before the mint still polls. Null for a session
     * this process does not hold IPC for, or one whose paths are not a
     * session buffer's — a TUI `/bg` daemon never asked for a channel and
     * has none.
     *
     * @return array{askPath: string, answerPath: string}|null
     */
    public function permissionAskChannel(string $sessionId): ?array
    {
        $bufferPath = $this->sessionIpc[$sessionId]['bufferPath'] ?? null;
        $channel = is_string($bufferPath) ? BackgroundPermissionRelay::pathsFor($bufferPath) : null;
        if ($channel !== null) {
            $minted = $this->sessionIpc[$sessionId]['answerPath'] ?? null;
            if (is_string($minted) && $minted !== '' && BackgroundPermissionRelay::isMintedAnswerPath($bufferPath, $minted)) {
                $channel['answerPath'] = $minted;
            }
        }

        return $channel;
    }

    /**
     * The questions a session's daemon has relayed and not settled, oldest
     * first, deduped by ask id with the newest line winning. Malformed lines
     * are unread and untrusted — a torn write can only ever cost the one
     * question it names, which the daemon's own timeout falls through to the
     * legacy refusal. A `{"askId":…,"settled":…}` line (F4) closes the
     * question it names rather than opening one, and a later ask line for the
     * same id — the identical replay with a fresh token — opens it again.
     *
     * @return list<array<string, mixed>>
     */
    public function permissionAsks(string $sessionId): array
    {
        [$asks] = $this->askRows($sessionId);

        return $asks;
    }

    /**
     * The ask ids a session's daemon has settled on its own (F4: timed-out
     * questions), in file order. A settle line is the daemon's notice that
     * nobody answered inside its window; readers drop the question from the
     * open set, `permission.pending` stops listing it, and the host emits
     * its settled event.
     *
     * @return list<string>
     */
    public function permissionSettledAskIds(string $sessionId): array
    {
        [, $settled] = $this->askRows($sessionId);

        return $settled;
    }

    /**
     * Open ask rows decorated for a FOREGROUND human: each gains `run` (the
     * session's name, falling back to its id) and `item` (which question of
     * this run it is — 1-based in ask-file order, stable across re-issues).
     * The labels are minted here, in the one in-process read the TUI relay
     * uses: the daemon's ask file and the serve wire keep their exact shape,
     * because a label is display data, never authority — the same law
     * {@see \SugarCraft\Code\Permissions\AskOrigin} pins for sub-agent asks.
     *
     * @return list<array<string, mixed>>
     */
    public function permissionAsksForRelay(string $sessionId): array
    {
        return $this->permissionRelaySnapshot($sessionId)[0];
    }

    /**
     * {@see permissionAsksForRelay()} and {@see permissionSettledAskIds()}
     * from ONE read of the ask file — the TUI relay asks for both every
     * background tick, per run, and two reads of the same file per tick was
     * pure waste (and could straddle a write).
     *
     * @return array{0: list<array<string, mixed>>, 1: list<string>}
     */
    public function permissionRelaySnapshot(string $sessionId): array
    {
        [$asks, $settled, $ordinal] = $this->askRows($sessionId);
        if ($asks !== []) {
            $run = $this->session($sessionId)->name ?? $sessionId;
            foreach ($asks as &$row) {
                $row['run'] = $run;
                $row['item'] = $ordinal[$row['askId']] ?? 1;
            }
            unset($row);
        }

        return [$asks, $settled];
    }

    /**
     * Open ask rows, settled ids, and first-seen ordinals from one pass of
     * the ask file.
     *
     * @return array{0: list<array<string, mixed>>, 1: list<string>, 2: array<string, int>}
     */
    private function askRows(string $sessionId): array
    {
        $channel = $this->permissionAskChannel($sessionId);
        if ($channel === null) {
            return [[], [], []];
        }
        $text = @file_get_contents($channel['askPath']);
        if (!is_string($text) || $text === '') {
            return [[], [], []];
        }

        $asks = [];
        $settled = [];
        $ordinal = [];
        foreach (explode("\n", $text) as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $row = json_decode($line, true);
            if (
                !is_array($row)
                || !isset($row['askId'])
                || !is_string($row['askId'])
                || preg_match('/\A[0-9a-f]{16}\z/', $row['askId']) !== 1
            ) {
                continue;
            }
            if (isset($row['settled'])) {
                if (!is_string($row['settled']) || $row['settled'] === '') {
                    continue;
                }
                unset($asks[$row['askId']]);
                $settled[] = $row['askId'];
                continue;
            }
            if (!isset($row['tool']) || !is_string($row['tool']) || $row['tool'] === '') {
                continue;
            }
            // Which question of the run this line is, counted once per ask id
            // in file order: a re-issue keeps the number it was first given,
            // because it is the same question wearing a fresh token.
            if (!isset($ordinal[$row['askId']])) {
                $ordinal[$row['askId']] = \count($ordinal) + 1;
            }
            $asks[$row['askId']] = $row;
            // A re-issue after a settle clears the closure: the newest line
            // for the id is the truth, whichever polarity it speaks.
            $settled = array_values(array_filter($settled, static fn (string $id): bool => $id !== $row['askId']));
        }

        return [array_values($asks), $settled, $ordinal];
    }

    /**
     * The human answers recorded for a session (ISS-004, F3): every valid
     * row of the session's answer file, oldest first, deduped by
     * `<askId>:<askToken>` with the newest line winning. This is the record
     * a RESTARTED server consults before re-announcing anything — a question
     * answered while an earlier server lived was answered for good, and the
     * file is where that fact survived.
     *
     * @return list<array<string, mixed>>
     */
    public function permissionAnswers(string $sessionId): array
    {
        $channel = $this->permissionAskChannel($sessionId);
        if ($channel === null) {
            return [];
        }
        $text = @file_get_contents($channel['answerPath']);
        if (!is_string($text) || $text === '') {
            return [];
        }

        $replies = [];
        foreach (explode("\n", $text) as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $row = json_decode($line, true);
            if (
                !is_array($row)
                || !isset($row['askId'])
                || !is_string($row['askId'])
                || preg_match('/\A[0-9a-f]{16}\z/', $row['askId']) !== 1
            ) {
                continue;
            }
            $reply = $row['reply'] ?? null;
            if (!is_string($reply) || !in_array($reply, [BackgroundPermissionRelay::REPLY_ONCE, BackgroundPermissionRelay::REPLY_ALWAYS, BackgroundPermissionRelay::REPLY_REJECT], true)) {
                continue;
            }
            $token = $row['askToken'] ?? '';
            if (!is_string($token)) {
                continue;
            }
            $replies[$row['askId'] . ':' . $token] = $row;
        }

        return array_values($replies);
    }

    /**
     * Append one human answer for a relayed question (ISS-004). The daemon
     * polls this file inside its `server.askTimeoutSeconds` window; whoever
     * answers first is whoever's line the daemon finds, and the same answer
     * read twice changes nothing — the file is the record.
     *
     * The row ECHOES the asking's token (F2) when the open ask line carries
     * one, which is the daemon's proof that this answer saw THIS asking and
     * not an earlier identical one whose reply rides the same file. An ask
     * line predating the token law has no token to echo and its answer row
     * stays tokenless — exactly the pairing both sides of a mixed-version
     * channel match on. The append is not refused when no open row names the
     * ask id: this method answers, it does not adjudicate which questions
     * are still live (that law lives in {@see BackgroundPermissionRelay}).
     *
     * $expectedToken binds the answer to ONE asking: the token of the row the
     * human was shown ('' for a pre-token row). Given, the answer is written
     * only while the open row for the id still carries exactly that token —
     * a question re-issued since (fresh token) or no longer open at all is
     * refused, never answered with a reply its human gave to another asking,
     * and no tokenless row is left behind to close the id for good.
     *
     * $scope and $pattern say what an `always` covers, where it was not the
     * whole offer ({@see \SugarCraft\Code\Backend\PendingAsk::reply()}).
     *
     * Returns false when the session has no channel to answer into, or the
     * expected asking is no longer the open one.
     */
    public function answerPermissionAsk(string $sessionId, string $askId, string $reply, string $note = '', ?string $expectedToken = null, bool $byUser = false, string $scope = '', string $pattern = ''): bool
    {
        $channel = $this->permissionAskChannel($sessionId);
        if ($channel === null || !is_dir(dirname($channel['answerPath']))) {
            return false;
        }
        $askToken = null;
        foreach ($this->permissionAsks($sessionId) as $row) {
            if (($row['askId'] ?? null) === $askId) {
                $askToken = is_string($row['askToken'] ?? null) ? $row['askToken'] : '';
                break;
            }
        }
        if ($expectedToken !== null && $askToken !== $expectedToken) {
            return false;
        }
        $askToken ??= '';
        $line = json_encode([
            'askId' => $askId,
            'reply' => $reply,
            ...($askToken === '' ? [] : ['askToken' => $askToken]),
            // Same note ceiling an answer to an open session's question gets
            // ({@see \SugarCraft\Code\Backend\ChildChannel::clipNote()}), so
            // one answer cannot outgrow the record it rides in.
            'note' => \SugarCraft\Code\Backend\ChildChannel::clipNote($note),
            ...($byUser ? ['byUser' => true] : []),
            ...($scope === '' ? [] : ['scope' => $scope]),
            ...($pattern === '' ? [] : ['pattern' => $pattern]),
            'answeredAt' => date(DATE_ATOM),
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($line === false) {
            return false;
        }

        return @file_put_contents($channel['answerPath'], $line . "\n", FILE_APPEND) !== false;
    }

    /**
     * Return true when there is at least one active session.
     */
    public function hasActiveSessions(): bool
    {
        // Roadmap 4.3-2: a session a forked turn child spawned on this
        // process's behalf joins here — this is what the host's background
        // poll is armed by, so it is where such a session must first appear.
        $this->adoptHandedOff();
        if ($this->hasOwnedPending() || $this->adoptedSettled !== []) {
            return true;
        }

        foreach ($this->sessions as $session) {
            // A timed-out session is still "active" to the supervisor, but
            // nothing will ever change it again: counting it here would hold
            // the host's background poll open for good. The agents views list
            // it only for the agent-list linger (AgentLinger), whose own tick
            // moves their clock once this poll stops.
            if ($session->isActive() && !$session->isSettled()) {
                return true;
            }
        }
        return false;
    }

    // =========================================================================
    // Child Process Spawning
    // =========================================================================

    /**
     * Spawn a new background session as a child process with IPC.
     *
     * Uses proc_open() to launch a subprocess that connects back to the
     * supervisor over a Unix socket. The subprocess daemonizes and then hands
     * control to {@see BackgroundSessionRunner}, which forks a worker running
     * the real agent turn for $task and appends its answer to the session
     * buffer file while the daemon keeps servicing HEARTBEAT/RESUME/STOP.
     *
     * $forkedSessionId names the stored session a `/fork` copied: the runner
     * loads its transcript as the turn's history and writes the reply back
     * into it. Only the id reaches the daemon — see
     * {@see buildSessionDaemonCode()} for why never the transcript itself.
     *
     * $delegation makes the session a background `Task` (roadmap 4.3-2):
     * instead of one bare completion the daemon runs the named roster agent
     * through {@see \SugarCraft\Code\Tools\BuiltIn\TaskTool}, so the
     * preset's grants, model, effort and step cap apply and the run is
     * resumable. Its keys are `agent` (required), and optionally
     * `description`, `model`, `resume`, `permissionMode`, `scope` and
     * `affinity` (the session-affinity seed of a run moved here from the
     * foreground) — names, modes and ids, never secrets, because they ride
     * the daemon's argv.
     *
     * $permissionMode is the SPAWN's session mode (ISS-004): a top-level key
     * of the daemon config, applied by {@see BackgroundSessionRunner::backend()}
     * to the bare `/bg` turn and the gate the delegation narrows against —
     * NOT the delegation block's `permissionMode`, which keeps its bypass-
     * inheritance semantics (the delegating session's own mode). Null falls
     * back to {@see setSpawnPermissionMode()} (what a serve wires), and that
     * to the daemon's own documented background (`bypass-permissions`)
     * resolution. A non-null value
     * that names no real mode is refused HERE, before any file is created:
     * the daemon would otherwise carry a poison pill its fail-closed gate
     * resolution turns into a task failure at the first heartbeat.
     *
     * $permissionAskTimeout is the relay window (ISS-004): seconds a
     * serve-spawned daemon waits for a human answer to a permission question
     * it relayed through the server (0 = forever, the
     * `server.askTimeoutSeconds` semantics). Null — every host-side `/bg` and
     * `/fork` — names no relay: the daemon refuses at its console approver
     * exactly as before.
     *
     * @param array<string, string>|null $delegation
     * @return BackgroundSession The newly spawned session
     * @throws \RuntimeException If the private IPC directory or files cannot be
     *         created, or the child fails to authenticate within the handshake
     *         window
     * @throws \InvalidArgumentException when $permissionMode names no real mode
     */
    public function spawnSession(
        string $name,
        Agent $agent,
        string $task,
        string $workingDirectory,
        ?int $timeoutSeconds = null,
        ?array $tags = null,
        ?string $forkedSessionId = null,
        ?array $delegation = null,
        ?string $permissionMode = null,
        ?float $permissionAskTimeout = null,
    ): BackgroundSession {
        /** @var array{session: BackgroundSession}|array{error: \Throwable}|null $result */
        $result = null;
        $this->spawnSessionAsync(
            name: $name,
            agent: $agent,
            task: $task,
            workingDirectory: $workingDirectory,
            timeoutSeconds: $timeoutSeconds,
            tags: $tags,
            forkedSessionId: $forkedSessionId,
            delegation: $delegation,
            permissionMode: $permissionMode,
            permissionAskTimeout: $permissionAskTimeout,
        )->then(
            static function (BackgroundSession $session) use (&$result): void {
                $result = ['session' => $session];
            },
            static function (\Throwable $e) use (&$result): void {
                $result = ['error' => $e];
            },
        );
        // Synchronous callers (a forked turn child, tests) wait here by pumping the
        // same state machine the TUI drives from tick(). The serve answers its
        // bg.spawn through spawnSessionAsync() and never reaches this wait. The
        // deadline is enforced inside advanceSpawns(), so this always returns.
        while ($result === null) {
            $this->advanceSpawns();
            // @phpstan-ignore identical.alwaysTrue (false positive: the promise callbacks above write $result by reference while advanceSpawns() pumps; PHPStan cannot see a by-ref closure write)
            if ($result === null) {
                usleep(5_000);
            }
        }
        if (isset($result['error'])) {
            throw $result['error'];
        }

        return $result['session'];
    }

    /**
     * {@see spawnSession()} without the wait. The daemon is launched and its handshake is
     * left to {@see advanceSpawns()}, which the event loop drives through {@see tick()}.
     * The promise resolves with the session once the daemon authenticates, and rejects
     * after SPAWN_AUTH_TIMEOUT_SECS with the message the synchronous spawn throws. Argument
     * errors and a launch that cannot start still throw here, before any promise exists.
     *
     * @return PromiseInterface<BackgroundSession>
     * @throws \InvalidArgumentException when $permissionMode names no real mode
     */
    public function spawnSessionAsync(
        string $name,
        Agent $agent,
        string $task,
        string $workingDirectory,
        ?int $timeoutSeconds = null,
        ?array $tags = null,
        ?string $forkedSessionId = null,
        ?array $delegation = null,
        ?string $permissionMode = null,
        ?float $permissionAskTimeout = null,
    ): PromiseInterface {
        // From here on the spawn itself tells, or its failure.
        $this->expectedTags = array_diff_key($this->expectedTags, array_flip($tags ?? []));
        $permissionMode ??= $this->spawnPermissionMode;
        if ($delegation !== null && $delegation !== []) {
            // Work the session hands on starts in the mode the session has now.
            // The settings file, the environment and `--permission-mode` only
            // say what it began in, and it may have been switched since.
            $permissionMode ??= ($delegation['permissionMode'] ?? '') === '' ? null : $delegation['permissionMode'];
        }
        if ($permissionMode !== null && \SugarCraft\Code\Permissions\PermissionMode::tryFrom($permissionMode) === null) {
            throw new \InvalidArgumentException("not a permission mode: {$permissionMode}");
        }
        $sessionId = $this->generateSessionId();
        // All four files live inside a 0700 per-process directory rather than
        // loose in a world-writable /tmp (audit M5): directory permissions are
        // what make the socket unconnectable and the buffer un-appendable by a
        // foreign uid, and the token below is what makes the session
        // un-hijackable even by a same-uid process that somehow reads them.
        $dir = $this->ensurePrivateIpcDir();
        $socketPath = UnixSocketPath::prepare(UnixSocketPath::for($dir . '/' . $sessionId . '.sock', $this->socketPathLimit));
        $bufferPath = $dir . '/' . $sessionId . '.buffer';
        $tokenPath = $dir . '/' . $sessionId . '.token';
        // Daemon stdout/stderr go to a sidecar log rather than the session
        // buffer: the buffer is the curated transcript reconnect() restores
        // as session output, and a stray provider warning printed on stderr
        // must not end up quoted back to the user as model output.
        $logPath = $bufferPath . '.log';

        // Per-spawn shared secret. The DAEMON learns only the token PATH (in
        // its argv config): `php -r` argv is world-readable through /proc for
        // the launcher's whole life, so the bytes themselves must never ride
        // argv. Created 0600 via the house umask-narrowed write so the secret
        // is owner-only from its first byte.
        $token = bin2hex(random_bytes(16));
        // F1 (rv5, ISS-004 residual): a relay-armed spawn's ANSWER PATH IS
        // MINTED HERE, by the server, under a 128-bit nonce the daemon can
        // only learn from this spawn's config — never derive. The server
        // pre-creates it empty through the same narrowed 0600 write as the
        // token, so the daemon never creates, names, or redirects the file
        // its answers land in: content appearing at any other path — the
        // old fixed `<session>.answer` included — is a file the relay never
        // opens, and an answer row is only honoured by the asking whose
        // token it echoes (see BackgroundPermissionRelay). A non-relayed
        // spawn (null window: every host-side `/bg` and `/fork`) mints
        // nothing and its IPC directory holds no answer file at all.
        $answerPath = $permissionAskTimeout === null
            ? null
            : BackgroundPermissionRelay::mintAnswerPath($bufferPath);
        if ($permissionAskTimeout !== null && $answerPath === null) {
            throw new \RuntimeException("Failed to mint a permission answer path for {$sessionId}");
        }
        if (!ToolIpcFiles::write($tokenPath, $token)
            || !ToolIpcFiles::write($bufferPath, '')
            || !ToolIpcFiles::write($logPath, '')
            || ($answerPath !== null && !ToolIpcFiles::write($answerPath, ''))
        ) {
            throw new \RuntimeException("Failed to create private IPC files under {$dir}");
        }

        // Build the argv for the session subprocess, which will daemonize,
        // connect to the socket and run the task.
        //
        // AN ARGV, NOT A SHELL STRING, and the change is what makes the comment
        // below the handshake TRUE. This was
        // `sprintf('%s -r %s', escapeshellarg(PHP_BINARY), escapeshellarg($code))`,
        // and a string hands `proc_open()` to `/bin/sh -c`. `/bin/sh` on this
        // host is dash, which does NOT apply the `-c` exec optimisation —
        // MEASURED, with this exact descriptor spec, the direct child's `comm`
        // is `(sh)` and the `php -r` launcher is a GRANDCHILD. So
        // `proc_get_status($proc)['pid']` reported the SHELL, not the launcher
        // the comment named, and `proc_terminate()` on the error path below
        // killed dash and left the launcher running. Nothing here was ever a
        // shell fragment — it is a program and two arguments — so the shell
        // bought nothing and cost the process tree.
        $cmd = [
            PHP_BINARY,
            ...OpcacheFlags::forChild(),
            '-r',
            $this->buildSessionDaemonCode(
                $socketPath,
                $bufferPath,
                $tokenPath,
                $sessionId,
                $task,
                $workingDirectory,
                $agent->provider,
                // ISS-087: the daemon stamps CANDY_CODE_MODEL from this value;
                // an inheriting agent dictates nothing and the session's own
                // model stays in charge (BackgroundSessionRunner skips export
                // on the empty answer).
                $agent->exportedModel(),
                $timeoutSeconds,
                $forkedSessionId,
                $delegation,
                $permissionMode,
                $permissionAskTimeout,
                permissionAnswerPath: $answerPath,
                readsInboxKey: true,
                parentSessionId: BackgroundSession::parentIn($tags ?? []),
            ),
        ];

        // The daemon's message key goes over a descriptor of its own: argv, the
        // environment and a file can all be read by a command an agent runs,
        // and so can a pipe ({@see ProcessContainment::secretDescriptor()}).
        // Not over stdin, which stays /dev/null: a tool that searches a piped
        // stdin instead of the directory would then search nothing.
        $inboxKey = AgentInbox::daemonKey(self::inboxSubject($sessionId, $tags ?? []));
        $proc = proc_open(
            $cmd,
            [
                0 => ['file', \DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null', 'r'],
                1 => ['file', $logPath, 'a'],
                2 => ['file', $logPath, 'a'],
                3 => ProcessContainment::secretDescriptor(),
            ],
            $pipes
        );
        if (is_resource($proc) && isset($pipes[3])) {
            // A launcher that died already broke the connection; its handshake then
            // never comes, which is what reports it.
            @fwrite($pipes[3], bin2hex($inboxKey) . "\n");
            fclose($pipes[3]);
        }

        if (!is_resource($proc)) {
            $this->discardIpcFiles($socketPath, $bufferPath, $tokenPath, $logPath, ...($answerPath === null ? [] : [$answerPath]));
            throw new \RuntimeException(Lang::t('background.task.spawn.failed'));
        }

        // Create the Unix socket server AFTER the fork, deliberately (audit
        // M5 follow-up, measured): a listener bound BEFORE proc_open is
        // inherited by the launcher and survives every fclose on this side —
        // MEASURED, `ss -x` showed the daemon, its worker, and even the
        // `sh`/`sleep` grandchildren holding the LISTEN fd open. The zombie
        // listener keeps completing connect() handshakes into an accept queue
        // nobody ever drains, so bytes written to it vanish without ever
        // reaching serveClient — an orphan half-channel the daemon's re-bind
        // cannot clear until it unlinks the path. Binding after the spawn means
        // no child ever sees the fd; the daemon's initial connect then retries
        // ({@see BackgroundSessionRunner::CONNECT_WAIT_SECONDS}) against the
        // small window where the child outruns the bind.
        $serverSocket = stream_socket_server(
            'unix://' . $socketPath,
            $errno,
            $errstr
        );
        if (!$serverSocket) {
            $this->retireLauncher($proc, signal: true);
            $this->discardIpcFiles($socketPath, $bufferPath, $tokenPath, $logPath, ...($answerPath === null ? [] : [$answerPath]));
            throw new \RuntimeException("Failed to create IPC socket: {$errstr}");
        }

        // The launch is recorded and returned at once. The accept and the handshake are
        // advanced by {@see advanceSpawns()} from the event loop (tick), never slept on
        // here: a TUI thread that asked for a background session must not sit in
        // stream_socket_accept() while the daemon starts. The deadline is the budget the
        // blocking loop used to spend.
        $deferred = new Deferred();
        $this->pendingSpawns[$sessionId] = [
            'name' => $name,
            'agent' => $agent,
            'task' => $task,
            'workingDirectory' => $workingDirectory,
            'timeoutSeconds' => $timeoutSeconds,
            'tags' => $tags,
            'proc' => $proc,
            'server' => $serverSocket,
            'token' => $token,
            'socketPath' => $socketPath,
            'bufferPath' => $bufferPath,
            'tokenPath' => $tokenPath,
            'logPath' => $logPath,
            'answerPath' => $answerPath,
            // Until the daemon says it has the key, nobody can sign for it.
            'inboxKeyId' => '',
            'clients' => [],
            'deadline' => microtime(true) + self::SPAWN_AUTH_TIMEOUT_SECS,
            'unknownMajor' => null,
            'deferred' => $deferred,
            // Teardown runs only in the process that launched the spawn: a forked
            // turn child inherits this array and must not fail its parent's launch.
            'ownerPid' => getmypid(),
        ];

        return $deferred->promise();
    }

    /**
     * Advance every spawn still waiting on its daemon's handshake. Never blocks: queued
     * connections are accepted, readable bytes are read, and a spawn is finished, or
     * failed once its deadline has passed. Driven by {@see tick()}, and by the
     * synchronous {@see spawnSession()} while it waits.
     *
     * @param float|null $now microtime injection for tests; defaults to now
     */
    public function advanceSpawns(?float $now = null): void
    {
        $now ??= microtime(true);
        foreach (array_keys($this->pendingSpawns) as $sessionId) {
            if (!isset($this->pendingSpawns[$sessionId]) || !self::ownedHere($this->pendingSpawns[$sessionId])) {
                continue;
            }
            $childPid = $this->pumpSpawn($sessionId);
            if ($childPid !== null) {
                $this->finishSpawn($sessionId, $childPid);
            } elseif ($now >= $this->pendingSpawns[$sessionId]['deadline']) {
                $this->failSpawn($sessionId);
            }
        }
        $this->advanceLauncherReaps();
    }

    /** The ID of a session with the tag $tag that this process has launched and that has not answered yet, or null. */
    public function startingWithTag(string $tag): ?string
    {
        foreach ($this->pendingSpawns as $sessionId => $pending) {
            if (self::ownedHere($pending) && in_array($tag, $pending['tags'] ?? [], true)) {
                return (string) $sessionId;
            }
        }

        return null;
    }

    /**
     * Say that a session with the tag $tag is about to be launched: the effect
     * that launches it runs after the command that asked for it has answered,
     * and a second one may be asked for in between. It holds only as long as
     * $launch does, which that effect keeps: one that is dropped unrun
     * launches nothing.
     */
    public function expectTag(string $tag, object $launch): void
    {
        $this->expectedTags[$tag] = [hrtime(true) / 1e9, \WeakReference::create($launch)];
    }

    /** Whether {@see expectTag()} announced $tag and its session has not been launched yet. */
    public function expectsTag(string $tag): bool
    {
        [$since, $launch] = $this->expectedTags[$tag] ?? [0.0, null];

        return $launch?->get() !== null && hrtime(true) / 1e9 - $since < self::EXPECTED_TAG_SECONDS;
    }

    /**
     * Fail every spawn still waiting on its daemon's handshake, so nothing is left
     * pending when this supervisor goes away. Each one is rejected, its launcher is
     * retired and its IPC files are removed; the daemon, which never registers, exits
     * on its own when its connect to the removed socket fails.
     *
     * Only spawns and stops this process launched are touched (see `ownerPid`). Runs from
     * {@see __destruct()}, so a TUI that quits inside the launch window does not
     * strand the spawn's files or leave a promise that never settles.
     */
    public function teardown(): void
    {
        foreach (array_keys($this->pendingSpawns) as $sessionId) {
            if (isset($this->pendingSpawns[$sessionId]) && self::ownedHere($this->pendingSpawns[$sessionId])) {
                $this->failSpawn($sessionId, 'the background session was abandoned before its daemon authenticated');
            }
        }

        // A stop this process owns is driven to its outcome here, rung by rung, as
        // stopSession() drives it. Quitting mid-stop must not leave the daemon running
        // while rung 2 or 3 was still due. A retired launcher is collected in the same
        // pass, so a launcher that ignores SIGTERM is SIGKILLed before the TUI exits.
        // Every rung and every reap has a deadline, so this returns.
        while ($this->hasOwnedStop() || $this->hasOwnedReap()) {
            $this->advanceStops();
            $this->advanceLauncherReaps();
            if ($this->hasOwnedStop() || $this->hasOwnedReap()) {
                usleep(20_000);
            }
        }
    }

    public function __destruct()
    {
        $this->teardown();
    }

    /**
     * Stop waiting on a launcher and make sure it is gone, without blocking. A launcher
     * that must be terminated gets SIGTERM here and SIGKILL from {@see advanceLauncherReaps()}
     * if it outlives its grace. A launcher that has already exited is closed at once.
     * A launcher that is only being collected (a successful spawn) is never signalled.
     */
    private function retireLauncher(mixed $proc, bool $signal): void
    {
        if (!is_resource($proc)) {
            return;
        }
        if (proc_get_status($proc)['running'] !== true) {
            proc_close($proc);

            return;
        }
        if ($signal) {
            @proc_terminate($proc, 15);
        }
        $this->launcherReaps[] = [
            'proc' => $proc,
            'stage' => $signal ? 'term' : 'wait',
            'deadline' => microtime(true) + BoundedShutdown::TERMINATE_GRACE_SECONDS,
            'ownerPid' => getmypid(),
        ];
    }

    /**
     * Poll every retired launcher once. An exited one is closed; one that outlives its
     * grace is sent SIGKILL (terminated launchers only) and then dropped when its kill
     * grace runs out. A dropped handle is left to PHP's resource destructor, which
     * abandons a live child without waiting (see {@see BoundedShutdown::reapIfExited()}).
     */
    private function advanceLauncherReaps(): void
    {
        $now = microtime(true);
        foreach ($this->launcherReaps as $index => $reap) {
            if (!self::ownedHere($reap)) {
                continue;
            }
            if (proc_get_status($reap['proc'])['running'] !== true) {
                proc_close($reap['proc']);
                unset($this->launcherReaps[$index]);
                continue;
            }
            if ($now < $reap['deadline']) {
                continue;
            }
            if ($reap['stage'] === 'term') {
                @proc_terminate($reap['proc'], 9);
                $this->launcherReaps[$index]['stage'] = 'kill';
                $this->launcherReaps[$index]['deadline'] = $now + BoundedShutdown::KILL_GRACE_SECONDS;
                continue;
            }
            unset($this->launcherReaps[$index]);
        }
    }

    /**
     * Accept and read whatever is ready for one pending spawn, without waiting.
     *
     * Each handshake is authenticated exactly as the blocking loop did: a major this
     * code cannot speak is recorded and listening goes on, a token mismatch is logged
     * and dropped, and only the token holder's line authenticates. Returns the daemon
     * pid on success, or null while nothing has authenticated yet.
     */
    private function pumpSpawn(string $sessionId): ?int
    {
        $server = $this->pendingSpawns[$sessionId]['server'];
        $clients = $this->pendingSpawns[$sessionId]['clients'];

        $read = [$server];
        $write = [];
        $except = [];
        while (count($clients) < self::SPAWN_MAX_CLIENTS && @stream_select($read, $write, $except, 0, 0) === 1) {
            $accepted = @stream_socket_accept($server, 0);
            if ($accepted === false) {
                break;
            }
            stream_set_blocking($accepted, false);
            $clients[] = ['sock' => $accepted, 'buf' => ''];
            $read = [$server];
            $write = [];
            $except = [];
        }

        $pending = $this->pendingSpawns[$sessionId];
        $childPid = null;
        $open = [];
        foreach ($clients as $index => $client) {
            $chunk = @fread($client['sock'], 4096);
            if (is_string($chunk) && $chunk !== '') {
                $client['buf'] .= $chunk;
            }
            $newline = strpos($client['buf'], "\n");
            if ($newline === false && !feof($client['sock']) && strlen($client['buf']) <= 4096) {
                $open[] = $client;
                continue;
            }
            fclose($client['sock']);
            $line = $newline === false ? $client['buf'] : substr($client['buf'], 0, $newline + 1);
            if (strlen($line) > 4096) {
                $line = '';
            }

            try {
                $parsed = self::parseHandshake($line);
            } catch (HandshakeMajorUnknown $skew) {
                // A7: protocol skew is recorded under its own shape, and listening goes on.
                $this->pendingSpawns[$sessionId]['unknownMajor'] = $skew->major;
                @file_put_contents($pending['logPath'], self::spawnHandshakeRefusalRecord($skew->major), FILE_APPEND);
                continue;
            }

            if ($parsed === null
                || $parsed['sessionId'] !== $sessionId
                || !hash_equals($pending['token'], $parsed['token'])
            ) {
                // Refused and logged with a fixed string, never the attacker's bytes.
                @file_put_contents($pending['logPath'], "[session:auth:refused] spawn-handshake\n", FILE_APPEND);
                continue;
            }

            $childPid = $parsed['pid'];
            $key = AgentInbox::keyId(AgentInbox::daemonKey(self::inboxSubject($sessionId, $pending['tags'] ?? [])));
            if (str_starts_with(substr($client['buf'], (int) $newline + 1), BackgroundSessionRunner::KEY_PREFIX . $key . "\n")) {
                $this->pendingSpawns[$sessionId]['inboxKeyId'] = $key;
            }
            foreach (array_slice($clients, $index + 1) as $unread) {
                fclose($unread['sock']);
            }
            foreach ($open as $held) {
                fclose($held['sock']);
            }
            $open = [];
            break;
        }

        $this->pendingSpawns[$sessionId]['clients'] = $open;

        return $childPid;
    }

    /**
     * Settle a spawn whose daemon authenticated: the session becomes Running, is
     * recorded for re-adoption, and the promise resolves with it.
     */
    private function finishSpawn(string $sessionId, int $childPid): void
    {
        $pending = $this->pendingSpawns[$sessionId];
        unset($this->pendingSpawns[$sessionId]);
        $this->spawnedSincePoll[$sessionId] = true;
        fclose($pending['server']);

        $agent = $pending['agent'];
        $socketPath = $pending['socketPath'];
        $bufferPath = $pending['bufferPath'];
        $tokenPath = $pending['tokenPath'];
        $answerPath = $pending['answerPath'];

        // Create and register the session
        $session = new BackgroundSession(
            id: $sessionId,
            name: $pending['name'],
            agent: $agent,
            task: $pending['task'],
            workingDirectory: $pending['workingDirectory'],
            timeoutSeconds: $pending['timeoutSeconds'],
            tags: $pending['tags'],
        );

        // The authenticated handshake carries the DAEMON's pid.
        //
        // WHAT THIS COMMENT SAID: that the pid `proc_get_status()` reports
        // belongs to the `php -r` launcher, which exits during the daemon's
        // double fork. WHAT WAS TRUE: while the command above was a shell
        // STRING, it reported the `sh` wrapper instead — MEASURED, `comm` was
        // `(sh)` — because dash does not exec through `-c`. WHY IT STILL EARNS
        // ITS PLACE: the reasoning was right and the spawn is now an argv, so
        // the sentence describes the tree it always claimed to. The launcher IS
        // the direct child, it DOES exit during the double fork, and tracking it
        // would still make isProcessRunning() false immediately and have
        // reconnect() report every freshly spawned session as already Completed.
        // Hence the handshake pid — which since audit M5 is ALSO the whole
        // reason a handshake parse failure can no longer fall back to the
        // launcher pid: an unauthenticated number off the wire is exactly the
        // spoof the token check exists to refuse, so a connection that fails it
        // is dropped, not believed with less confidence.
        //
        // The pid then gets a fingerprint: the daemon's `/proc` start time,
        // read while the handshake's freshness guarantees it is that process.
        // {@see isProcessRunning()} compares it before ever answering "alive",
        // which is what makes a recycled pid read as DEAD rather than as the
        // session's own daemon.
        $startTime = self::procStartTime($childPid);

        // REAP THE LAUNCHER, EXPLICITLY — and never signal it.
        //
        // THE DOUBLE FORK IS INTENTIONAL AND IS NOT BEING REMOVED. A background
        // session must outlive the TUI that started it: that is the whole
        // feature. {@see buildSessionDaemonCode()} forks, `posix_setsid()`s and
        // forks again precisely so the daemon has no controlling terminal and is
        // reparented to init, and {@see reconnect()} exists to find those daemons
        // again in a LATER process. Signalling through this handle would
        // therefore be wrong twice over: it cannot reach the daemon (a
        // great-grandchild in another session), and if it landed early enough it
        // would kill the launcher mid-fork.
        //
        // What it CAN do is not leave the launcher unwaited. The happy path used
        // to call nothing at all here and relied, silently, on `$proc` leaving
        // scope: MEASURED on this host, the `proc_open()` resource destructor
        // reaps an already-exited child instantly (state `Z` -> `GONE`) and a
        // held handle shows the launcher sitting in `Z` until it does. That
        // worked, and it worked for a reason no reader of this method could see.
        // Said out loud: close it if it has already exited, and otherwise collect it
        // from the loop WITHOUT signalling, within a bounded budget. Waiting here
        // would park the TUI on a launcher that is still in its double fork.
        $this->retireLauncher($pending['proc'], signal: false);

        $session = $session->withStatus(BackgroundSessionStatus::Running);

        $this->sessions[$sessionId] = $session;
        $this->sessionIpc[$sessionId] = [
            'socketPath' => $socketPath,
            'bufferPath' => $bufferPath,
            'tokenPath' => $tokenPath,
            'pid' => $childPid,
            'startTime' => $startTime,
            // F1: the minted answer path, remembered so both the read
            // (permissionAsks) and the write (answerPermissionAsk) of this
            // process use it, and so writeIndexRecord can hand it to the
            // next server to adopt the same daemon.
            'answerPath' => $answerPath,
            'inboxKeyId' => $pending['inboxKeyId'],
        ];

        // Recorded so a LATER process can re-adopt this daemon (roadmap
        // 4.3-3). Best effort: a session whose record could not be written
        // still runs and still reports to this process — it only cannot be
        // found again after a restart.
        $this->writeIndexRecord($sessionId, $session, $agent);

        $pending['deferred']->resolve($session);
    }

    /**
     * Give up on a spawn whose daemon never authenticated before its deadline. The
     * launcher is terminated and collected by {@see advanceLauncherReaps()} on its own
     * bounded budget, because it is the one process in this path that is misbehaving
     * by definition. Nothing here waits on it.
     */
    private function failSpawn(string $sessionId, ?string $reason = null): void
    {
        $pending = $this->pendingSpawns[$sessionId];
        unset($this->pendingSpawns[$sessionId]);
        foreach ($pending['clients'] as $client) {
            fclose($client['sock']);
        }
        $this->retireLauncher($pending['proc'], signal: true);
        fclose($pending['server']);
        $this->discardIpcFiles(
            $pending['socketPath'],
            $pending['bufferPath'],
            $pending['tokenPath'],
            $pending['logPath'],
            ...($pending['answerPath'] === null ? [] : [$pending['answerPath']]),
        );
        $pending['deferred']->reject(new \RuntimeException(
            $reason ?? self::spawnAuthFailureMessage($pending['unknownMajor']),
        ));
    }

    /**
     * Build the bootstrap code that the child process runs.
     *
     * It does exactly three things — daemonize, load the autoloader, hand off
     * to {@see BackgroundSessionRunner::main()} — because code embedded in a
     * `php -r` string cannot be unit-tested, static-analysed or read
     * comfortably. The agent loop itself therefore lives in a real class.
     *
     * The config carries the token PATH, never the token: this string is argv
     * and argv is world-readable. And the generated umask is 0o077, not the
     * pre-M5 0 — the daemon re-binds the socket path as its own server and
     * keeps appending to the buffer, and every file it creates from here on
     * should be owner-only for its whole life, not merely inside a 0700
     * directory that a wider mode would keep leaning on.
     *
     * For the same argv reason a `/fork` passes the forked session's ID and
     * never its transcript: the runner reads the rows from the 0600 session
     * store itself ({@see BackgroundSessionRunner::executeTask()}). The key is
     * left out entirely for a plain `/bg`, and so is `delegation` for anything
     * but a background `Task` ({@see spawnSession()}).
     *
     * @param array<string, string>|null $delegation
     * @param bool $readsInboxKey whether the spawn hands the daemon its message
     *        key on descriptor 3; code run without that pipe
     *        must not wait on whatever the descriptor is
     */
    public function buildSessionDaemonCode(
        string $socketPath,
        string $bufferPath,
        string $tokenPath,
        string $sessionId,
        string $task,
        string $workingDirectory,
        string $provider,
        string $model,
        ?int $timeoutSeconds,
        ?string $forkedSessionId = null,
        ?array $delegation = null,
        ?string $permissionMode = null,
        ?float $permissionAskTimeout = null,
        ?string $permissionAnswerPath = null,
        bool $readsInboxKey = false,
        ?string $parentSessionId = null,
    ): string {
        $config = [
            'sessionId' => $sessionId,
            'socketPath' => $socketPath,
            'bufferPath' => $bufferPath,
            'tokenPath' => $tokenPath,
            'task' => $task,
            'workingDirectory' => $workingDirectory,
            'provider' => $provider,
            'model' => $model,
            // A run in the daemon still belongs to this session.
            'sessions' => \SugarCraft\Code\Agents\ScratchSessions::current(),
        ];
        $launch = InheritedLaunch::pack();
        if ($launch !== []) {
            $config['launch'] = $launch;
        }
        if (\SugarCraft\Code\Agents\Live\UnkeptRuns::isUnkept($parentSessionId)) {
            // Beside `launch`: a server is not launched incognito, one of its sessions is.
            $config['unkept'] = $parentSessionId;
        }
        // Absent is no bound: a background session carries no default
        // timeout, so the daemon arms a deadline only when one was set.
        if ($timeoutSeconds !== null && $timeoutSeconds > 0) {
            $config['timeoutSeconds'] = $timeoutSeconds;
        }
        if ($forkedSessionId !== null && $forkedSessionId !== '') {
            $config['forkedSessionId'] = $forkedSessionId;
        }
        if ($delegation !== null && $delegation !== []) {
            $config['delegation'] = $delegation;
        }
        if ($permissionMode !== null) {
            // Top-level, NOT inside the delegation block: this is the SPAWN's
            // own session mode (ISS-004). The daemon applies it in
            // BackgroundSessionRunner::backend(); the delegation block's own
            // permissionMode keeps its bypass-inheritance semantics.
            $config['permissionMode'] = $permissionMode;
        }
        if ($permissionAskTimeout !== null) {
            // ISS-004: a serve-spawned daemon relays its permission questions
            // to the server's clients (BackgroundPermissionRelay) and waits
            // this many seconds for an answer — the server's own
            // `server.askTimeoutSeconds`, 0 meaning forever. Absent (null) is
            // the TUI `/bg`: no relay, the console approver's no-tty refusal,
            // byte-identical to before this key existed.
            $config['permissionAskTimeout'] = $permissionAskTimeout;
        }
        if ($permissionAskTimeout !== null && $permissionAnswerPath !== null && $permissionAnswerPath !== '') {
            // F1: the PATH of the server-minted answer file — like the token
            // PATH and unlike the token, this is a location, not a secret
            // value; the bytes that make it unguessable to a foreign process
            // are inert in argv because a reader who cannot write the 0700
            // directory can learn nothing actionable from the name, and the
            // daemon's own readership is the point. A config without this
            // key keeps the pre-F1 derived channel shape, which is how a
            // daemon born before the mint still reaches its answers.
            $config['permissionAnswerPath'] = $permissionAnswerPath;
        }

        // The umask/fork/setsid/fork sequence is {@see Daemonize::code()}:
        // one sequence shared with `candy-code serve --detach` (O-4a).
        // The key is read before that, by the one process that reads it. PHP
        // opens a copy of a descriptor it is handed, so the original is closed
        // by number: no command the daemon starts later has it. Without FFI it
        // stays open, read empty and with nobody at the other end.
        return ($readsInboxKey ? '
$inboxKeyEnd = @fopen("php://fd/3", "rb");
$inboxKey = $inboxKeyEnd === false ? "" : trim((string) fgets($inboxKeyEnd, 128));
if ($inboxKeyEnd !== false) {
    fclose($inboxKeyEnd);
    try { \FFI::cdef("int close(int fd);")->close(3); } catch (\Throwable) {}
}
' : '') . Daemonize::code() . sprintf(
            '
$autoload = %s;
if ($autoload === null || !is_file($autoload)) {
    file_put_contents(%s, "[session:bootstrap:error] composer autoload not found\n", FILE_APPEND);
    exit(1);
}
require $autoload;

exit(\SugarCraft\Code\Background\BackgroundSessionRunner::main(json_decode(%s, true), %s));
',
            var_export(self::autoloadPath(), true),
            var_export($bufferPath, true),
            var_export((string) json_encode($config), true),
            $readsInboxKey ? '$inboxKey' : 'null',
        );
    }

    /**
     * Locate the composer autoloader the daemon must require.
     *
     * Asks the live ClassLoader first so the daemon loads the very same
     * autoloader this process is running under, whether candy-code is the
     * root package or installed under someone else's vendor/.
     */
    public static function autoloadPath(): ?string
    {
        foreach (spl_autoload_functions() ?: [] as $callable) {
            if (is_array($callable) && $callable[0] instanceof \Composer\Autoload\ClassLoader) {
                $file = (new \ReflectionClass($callable[0]))->getFileName();
                if (is_string($file)) {
                    $candidate = dirname($file, 2) . '/autoload.php';
                    if (is_file($candidate)) {
                        return $candidate;
                    }
                }
            }
        }

        foreach ([__DIR__ . '/../../vendor/autoload.php', __DIR__ . '/../../../../autoload.php'] as $candidate) {
            if (is_file($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * Parse a daemon greeting into its credential fields, or null when the
     * line is a malformed shape.
     *
     * Parse-don't-validate at the trust boundary: the caller receives either a
     * fully-shaped credential triple it can verify against the minted token, or
     * nothing. The pre-M5 three-field form (`HELLO:<sessionId>:<pid>`) parses to
     * null HERE, and is therefore unauthenticated — arrival of an un-trusted
     * credential is a refusal, never a lesser trust.
     *
     * A7 put a major on the wire: the current greeting is
     * `HELLO:v2:<sessionId>:<pid>:<token>` and only
     * {@see BackgroundSessionRunner::HANDSHAKE_MAJOR} is accepted. The
     * unversioned four-field line keeps parsing — it is the real v1-era wire,
     * recorded as version 1 — while a claimed major this code cannot speak
     * THROWS instead of answering null: protocol skew is a different fact from
     * garbage, and folding it into the silent malformed pile is exactly the
     * fallback the audit M5 rationale in {@see BackgroundSessionRunner} refuses.
     *
     * @return array{sessionId: string, pid: int, token: string, version: int}|null
     *
     * @throws HandshakeMajorUnknown when the line names an unknown major
     */
    public static function parseHandshake(string $handshake): ?array
    {
        $handshake = trim($handshake);
        if (!str_starts_with($handshake, BackgroundSessionRunner::HANDSHAKE_PREFIX)) {
            return null;
        }

        $payload = explode(':', substr($handshake, strlen(BackgroundSessionRunner::HANDSHAKE_PREFIX)));

        // The major is shape-bound to 'v' plus at most four digits, so a
        // session id that merely starts with 'v' (or an out-of-budget claim
        // like v99999) keeps its legacy path instead of becoming noise.
        if (1 === preg_match('/^v(\d{1,4})$/', $payload[0], $claimed)) {
            $major = 'v' . $claimed[1];
            if ($major !== BackgroundSessionRunner::HANDSHAKE_MAJOR) {
                throw new HandshakeMajorUnknown($major);
            }
            $version = (int) $claimed[1];
            array_shift($payload);
        } else {
            $version = 1;
        }

        // Arity stays strict per form: neither sessionId (date + hex) nor the
        // pid nor a hex token can contain a colon, so a fifth part is hostile
        // shape, not data to be lenient about.
        if (3 !== count($payload)) {
            return null;
        }

        [$sessionId, $pid, $token] = $payload;
        if ($sessionId === ''
            || !ctype_digit($pid)
            || (int) $pid <= 0
            || $token === ''
            || !ctype_xdigit($token)
        ) {
            return null;
        }

        return ['sessionId' => $sessionId, 'pid' => (int) $pid, 'token' => $token, 'version' => $version];
    }

    /**
     * The sidecar log line recorded when a greeter offers a major this
     * supervisor cannot speak (A7).
     *
     * WHY a builder instead of an inline literal: the accept loop already
     * writes a fixed string on ordinary refusals (never attacker bytes), and
     * this keeps that law intact while still naming the skew — $major carries
     * only the parse-validated 'v' plus digits from {@see parseHandshake()}.
     * Tests pin the record's exact bytes here without racing a live spawn.
     */
    public static function spawnHandshakeRefusalRecord(string $major): string
    {
        return "[session:auth:refused] spawn-handshake unknown-major {$major}\n";
    }

    /**
     * The message {@see spawnSession()} throws when no peer authenticated in
     * time. A7 widens it when one of them named a major this code cannot
     * speak: silence about protocol skew is how a version mismatch comes to
     * look like an unexplainable broken app.
     *
     * WHY a builder: the null branch is byte-identical to the pre-A7 message,
     * and tests pin both branches without racing a live spawn.
     */
    public static function spawnAuthFailureMessage(?string $unknownMajor): string
    {
        $base = 'Session process failed to authenticate on the IPC channel within timeout';
        if ($unknownMajor === null) {
            return $base;
        }

        return $base
            . ' — a peer offered handshake major ' . $unknownMajor
            . '; this supervisor speaks ' . BackgroundSessionRunner::HANDSHAKE_MAJOR;
    }

    /**
     * The kernel start time (clock ticks since boot, `/proc/<pid>/stat` field
     * 22) of $pid, or null when procfs cannot answer.
     *
     * Together with the pid this is a process IDENTITY: a number the pid
     * allocator recycles does not come back with its predecessor's start time,
     * which is the spoof {@see isProcessRunning()} refuses. The reading lives
     * in {@see Daemonize::startTime()} (O-4a), shared with the server's
     * discovery file; this name stays because every caller here and its tests
     * spell it.
     */
    public static function procStartTime(int $pid): ?int
    {
        return Daemonize::startTime($pid);
    }

    /**
     * Create — once per supervisor process — the private 0700 directory every
     * session's IPC files live in, and refuse to continue if it is anything
     * other than what was asked for.
     *
     * The mode is produced by narrowing the umask around `mkdir` (the house
     * pattern: the directory is 0700 for its whole life, never 0777-then-
     * chmod'ed) and then VERIFIED off `lstat`, because this method's promise is
     * exactly the thing audit M5 was about — trusting a mode that was merely
     * requested. `lstat` rather than `stat`: a pre-planted symlink at the
     * random path must read as what it is and be refused, not followed.
     *
     * @throws \RuntimeException When the directory cannot be created or is not private.
     */
    private function ensurePrivateIpcDir(): string
    {
        if ($this->ipcDir !== '') {
            // Re-checked rather than trusted: the directory is removed when
            // its last session settles ({@see releaseIpcFiles()}), and another
            // process's startup sweep may have reclaimed one that sat silent
            // past {@see STALE_IPC_DIR_SECONDS}. A vanished directory gets a
            // fresh one instead of failing the next spawn.
            clearstatcache(true, $this->ipcDir);
            if (is_dir($this->ipcDir) && !is_link($this->ipcDir)) {
                return $this->ipcDir;
            }
            $this->ipcDir = '';
        }

        $uid = function_exists('posix_getuid') ? posix_getuid() : null;
        $dir = $this->tempRoot . '/' . self::IPC_DIR_PREFIX . ($uid ?? (int) getmypid()) . '_' . bin2hex(random_bytes(8));

        // Created under a narrowed umask and verified off lstat by the one
        // rule the server's state directory shares (O-4a).
        try {
            PrivateDir::ensure($dir, 'private IPC', $uid);
        } catch (\RuntimeException $e) {
            throw new \RuntimeException("Private IPC directory {$dir} is not owner-private (0700) — refusing to spawn: " . $e->getMessage(), 0, $e);
        }

        $this->ipcDir = $dir;
        // ROOTFIX creator-side stamp: sweepStaleIpcDirs() only empties a stale
        // directory that carries our sentinel, so the reaper never unlinks
        // entries inside a foreign directory wearing the name shape.
        SafeDelete::stampSentinel($dir);

        return $dir;
    }

    /**
     * Drop ONE session's IPC files after a failed spawn.
     *
     * Deliberately does NOT remove the directory: it is per-process, shared by
     * every session this supervisor spawns, and a failed spawn has no
     * authority over its siblings — an rmdir here would race live sessions and
     * force re-creation for later ones.
     *
     * @param string ...$paths socketPath, bufferPath, tokenPath, logPath
     */
    private function discardIpcFiles(string ...$paths): void
    {
        foreach ($paths as $path) {
            @unlink($path);
        }
    }

    /**
     * Remove a SETTLED session's IPC files, and the private directory once no
     * session is left in it (audit BG-2).
     *
     * Called only after the daemon is gone and its buffer has been absorbed
     * into the session, so nothing still reads or writes these paths: the
     * daemon unlinks its own socket on an orderly exit, but the buffer, its
     * `.log` sidecar and the token used to stay in `/tmp` forever — one
     * directory per TUI process that ever ran `/bg`.
     *
     * Only paths inside THIS supervisor's own private directory are touched.
     * A path anywhere else was not created by {@see spawnSession()} and is not
     * this method's to delete. The `rmdir` is the "last one out" test: it
     * fails, harmlessly, while any sibling session still has files there.
     */
    private function releaseIpcFiles(string $id, bool $keepRecord = false): void
    {
        $ipc = $this->sessionIpc[$id] ?? null;
        if ($ipc === null) {
            return;
        }

        // The session is settled and absorbed, so its index record goes too,
        // unless it now holds the result still to be announced (roadmap 4.3-3).
        if (!$keepRecord) {
            $this->dropIndexRecord($id);
        }

        // A session re-adopted from the index lives in the directory of the
        // process that SPAWNED it, which {@see reconnect()} verified is a
        // private directory of this uid before recording it here.
        $dir = $ipc['dir'] ?? $this->ipcDir;
        if ($dir === '') {
            return;
        }

        $ownPath = static fn (string $path): bool => $path !== '' && dirname($path) === $dir;
        if ($ownPath($ipc['socketPath']) || UnixSocketPath::isFor($ipc['socketPath'], $dir . '/' . $id . self::IPC_FILE_SUFFIXES['socketPath'])) {
            @unlink($ipc['socketPath']);
        }
        // The relay channel rides the same graveyard: a settled session's
        // questions and minted answer file are the last bytes its directory
        // holds, and leaving them would block the rmdir below forever. The
        // channel resolves to the minted name when one was minted (F1) and
        // to the derived pair for a pre-mint adoption; either way $ownPath
        // keeps this to files this directory actually owns.
        $channel = $this->permissionAskChannel($id) ?? ['askPath' => '', 'answerPath' => ''];
        foreach ([$ipc['bufferPath'], $ipc['bufferPath'] . '.log', $ipc['tokenPath'] ?? '', $channel['askPath'], $channel['answerPath']] as $path) {
            if ($ownPath($path)) {
                // discard() also drops a `.partial` left by an interrupted write().
                ToolIpcFiles::discard($path);
            }
        }

        $this->releaseSentinelIfOwn($dir);
        if (@rmdir($dir) && $dir === $this->ipcDir) {
            $this->ipcDir = '';
        }
    }

    /**
     * ROOTFIX: drop our own creator marker when THIS process is the last
     * out — the sentinel exists to license the startup reaper over foreign
     * hands; leaving it behind would block the rmdir above forever and leak
     * an empty directory per process. Only a plain file at the marker name
     * is unlinked: a link there is not ours.
     */
    private function releaseSentinelIfOwn(string $dir): void
    {
        $sentinel = $dir . '/' . SafeDelete::SENTINEL;
        if (is_file($sentinel) && !is_link($sentinel)) {
            @unlink($sentinel);
        }
    }

    /**
     * Startup reaper for private IPC directories whose owning processes are
     * all gone, returning how many directories were removed.
     *
     * A background daemon is DESIGNED to outlive the TUI that spawned it, so
     * when that TUI exits first nobody is left to run {@see releaseIpcFiles()}
     * for it. This sweep is the reaper of last resort, run once per process
     * through {@see ToolIpcFiles::sweepOnce()}.
     *
     * Conservative in the same ways as {@see ToolIpcFiles::sweep()}: only a
     * real directory (by `lstat`, so a symlink is never followed) whose name
     * is exactly the shape {@see ensurePrivateIpcDir()} mints, owned by this
     * effective uid and named for it; only when the directory and EVERY entry
     * in it are older than $olderThanSeconds (see
     * {@see STALE_IPC_DIR_SECONDS} for why age is the liveness test); and only
     * when every entry is a regular file or a socket — anything else in there
     * is not ours, and the directory is left whole.
     *
     * @param string|null $dir The temp directory to scan; production passes
     *        nothing. Tests pass a throwaway directory, as with ToolIpcFiles.
     */
    public static function sweepStaleIpcDirs(?string $dir = null, ?int $olderThanSeconds = null): int
    {
        $dir ??= TempDir::path();
        // ROOTFIX: the base gate matches ToolIpcFiles::sweep().
        if (!SafeDelete::baseIsSane($dir)) {
            return 0;
        }
        $cutoff = $olderThanSeconds ?? self::STALE_IPC_DIR_SECONDS;
        $uid = function_exists('posix_geteuid') ? posix_geteuid() : null;
        $now = time();

        $removed = 0;
        foreach (glob($dir . '/' . self::IPC_DIR_PREFIX . '*', GLOB_NOSORT) ?: [] as $path) {
            if (preg_match(self::IPC_DIR_PATTERN, basename($path), $name) !== 1) {
                continue;
            }
            if ($uid !== null && (int) $name[1] !== $uid) {
                continue;
            }

            clearstatcache(true, $path);
            $stat = @lstat($path);
            if ($stat === false
                || ($stat['mode'] & self::STAT_TYPE_MASK) !== self::STAT_DIRECTORY
                || ($uid !== null && $stat['uid'] !== $uid)
            ) {
                continue;
            }

            // ROOTFIX: the name shape, uid, and age can all be forged by a
            // directory that was never ours; only the creator stamp written
            // by ensurePrivateIpcDir() authorises emptying it. Pre-sentinel
            // directories from older binaries are reported as a disclosed
            // leak rather than pruned on suspicion.
            if (!SafeDelete::carriesSentinel($path)) {
                continue;
            }

            $newest = (int) $stat['mtime'];
            $entries = [];
            $ours = true;
            foreach (@scandir($path) ?: [] as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }
                $entryStat = @lstat($path . '/' . $entry);
                $type = $entryStat === false ? null : ($entryStat['mode'] & self::STAT_TYPE_MASK);
                if ($type !== self::STAT_REGULAR_FILE && $type !== self::STAT_SOCKET) {
                    $ours = false;
                    break;
                }
                $newest = max($newest, (int) $entryStat['mtime']);
                $entries[] = $path . '/' . $entry;
            }

            // A future mtime reads as age <= 0 and is left alone, as in
            // ToolIpcFiles::sweep().
            if (!$ours || $now - $newest < $cutoff) {
                continue;
            }

            foreach ($entries as $entry) {
                @unlink($entry);
            }
            if (@rmdir($path)) {
                $removed++;
            }
        }

        return $removed;
    }

    /**
     * Generate a unique session ID, in the shape {@see isSessionId()} knows.
     */
    private function generateSessionId(): string
    {
        return sprintf(
            'sess_%s_%s',
            date('YmdHis'),
            bin2hex(random_bytes(4))
        );
    }

    /**
     * Is $id the shape {@see generateSessionId()} makes? A background
     * session's sub-agents keep their transcripts under this id, which no
     * conversation session ever has, so the launch sweep can tell a lane's
     * record from a deleted conversation's.
     */
    public static function isSessionId(string $id): bool
    {
        return preg_match('/^sess_\d{14}_[0-9a-f]{8}$/', $id) === 1;
    }

    /**
     * The background session ids this uid's session index holds a record
     * for: the ones still running, and settled ones whose result is not yet
     * delivered. Empty without ext-posix, or when the index is missing or is
     * not provably this uid's private directory ({@see indexDir()}).
     *
     * @return array<string, true>
     */
    public static function indexedSessionIds(?string $tempRoot = null): array
    {
        if (!function_exists('posix_getuid')) {
            return [];
        }
        $uid = posix_getuid();
        $dir = (rtrim($tempRoot ?? self::$indexRootForTesting ?? TempDir::path(), '/') ?: '/') . '/' . self::IPC_DIR_PREFIX . $uid . self::INDEX_DIR_SUFFIX;
        if (!PrivateDir::isPrivate($dir, $uid)) {
            return [];
        }

        $ids = [];
        foreach (scandir($dir) ?: [] as $entry) {
            $id = substr($entry, 0, -5);
            if (str_ends_with($entry, '.json') && self::isSessionId($id)) {
                $ids[$id] = true;
            }
        }

        return $ids;
    }

    // =========================================================================
    // Health Monitoring (Heartbeat Ticker)
    // =========================================================================

    /**
     * Tick the supervisor — call this periodically to check session health.
     *
     * A spawned session whose daemon has exited is settled first (see
     * {@see self::reapFinishedDaemon()}); the rest are checked for stalled
     * heartbeat. A session that was previously not stalled but now exceeds the
     * heartbeat timeout is marked Stalled and the listener is notified.
     * Sessions that resume heartbeating after being stalled are also notified.
     *
     * @param int|null $now Unix timestamp for testing injection; defaults to time()
     */
    public function tick(?int $now = null): void
    {
        $now = $now ?? time();
        $this->clockAt = $now;
        $this->advanceSpawns();
        $this->advanceStops();
        $this->adoptHandedOff();

        foreach ($this->sessions as $id => $session) {
            // Settled is final: a timed-out session stays "active" for the
            // dashboard, but re-reaping it would read a buffer already
            // released and re-label it Failed.
            if (!$session->isActive() || $session->isSettled()) {
                continue;
            }
            // A stop in flight owns this session's settlement: it reads the buffer once
            // the daemon is gone, and a tick settling it first would release the files
            // that stop still needs to report what the daemon did.
            if (isset($this->pendingStops[$id])) {
                continue;
            }

            if ($this->reapFinishedDaemon($id, $session)) {
                continue;
            }

            $this->absorbDaemonHeartbeat($id, $session);

            $wasStalled = $session->status === BackgroundSessionStatus::Stalled;
            $isStalled = $session->isStalled(self::HEARTBEAT_TIMEOUT_SECS);

            if ($isStalled && !$wasStalled) {
                // Transition running → stalled
                $newSession = $session->withStatus(BackgroundSessionStatus::Stalled);
                $this->sessions[$id] = $newSession;
                $this->onSessionStalled($newSession);
            } elseif (!$isStalled && $wasStalled) {
                // Transition stalled → running (resumed)
                $newSession = $session->withStatus(BackgroundSessionStatus::Running);
                $this->sessions[$id] = $newSession;
                $this->onSessionResumed($newSession);
            }
        }

        $this->pruneSettled($now);
    }

    /**
     * Drop the settled sessions whose result was handed over once they are
     * {@see SETTLED_RETENTION_SECONDS} past that hand-over, and the oldest of
     * them beyond {@see SETTLED_KEPT_MAX}, with what this supervisor still
     * held for them. Aging from the hand-over, not from the first tick that
     * saw the session end, is what keeps a late announcement from arriving
     * already expired. Without the prune every finished session stayed in
     * memory, and a timed-out one counted as active, for the life of the
     * process. A session an agents view still lists inside its linger
     * ({@see holdListed()}) is neither aged out nor counted against the cap:
     * it keeps its row until the linger lets it go.
     */
    private function pruneSettled(int $now): void
    {
        $held = [];
        foreach ($this->listedHolds ?? [] as $ids) {
            foreach ($ids as $id) {
                $held[$id] = true;
            }
        }
        $kept = [];
        foreach ($this->sessions as $id => $session) {
            if (!$session->isSettled()) {
                unset($this->announcedAt[$id]);
                continue;
            }
            if (isset($this->announcedAt[$id]) && !isset($this->pendingStops[$id]) && !isset($this->pendingSpawns[$id])) {
                $stamp = $this->announcedAt[$id];
                if ($stamp <= 0) {
                    $stamp = $this->announcedAt[$id] = $now;
                }
                if (!isset($held[$id])) {
                    $kept[$id] = $stamp;
                }
            }
        }

        // Newest first, so the ones past the cap are the oldest.
        arsort($kept);
        $rank = 0;
        foreach ($kept as $id => $announcedAt) {
            if (++$rank > self::SETTLED_KEPT_MAX || $now - $announcedAt >= self::SETTLED_RETENTION_SECONDS) {
                $id = (string) $id;
                unset($this->sessions[$id], $this->announcedAt[$id], $this->sessionIpc[$id], $this->bufferMtimes[$id]);
                $this->stallDetector->forget($id);
            }
        }
    }

    /**
     * One poll for a caller that reports sessions by diffing their status:
     * {@see tick()}, then every session the caller must look at, by id.
     *
     * That is each session active now, each one in $knownIds, and each one
     * that was active just BEFORE the tick. The last set is why this exists.
     * A session can join this table between two polls without the caller
     * seeing it: {@see hasActiveSessions()} adopts a session a forked turn
     * child handed off, and a host calls it to decide whether to poll at all.
     * When that session's daemon has already exited, the tick settles it, so
     * it is no longer active, and the caller never saw it running, so its id
     * is not known either. Listing it from the snapshot taken before the tick
     * lets the caller report it settled, and announce its result, exactly
     * once like any other. A handed-off session adopted already settled
     * ({@see SettledRecord}) is listed by the first poll after it joins, and
     * one spawned here by the first poll after its daemon answered.
     *
     * @param list<string>     $knownIds the ids the caller has already reported
     * @param int|null         $now      Unix timestamp seam, passed to {@see tick()}
     * @return array<string, BackgroundSession>
     */
    public function poll(array $knownIds = [], ?int $now = null): array
    {
        $this->adoptHandedOff();
        $before = [...array_keys($this->activeSessions()), ...array_keys($this->adoptedSettled)];
        $this->adoptedSettled = [];
        $this->tick($now);

        $before = [...$before, ...array_keys($this->spawnedSincePoll)];
        $this->spawnedSincePoll = [];

        $sessions = $this->activeSessions();
        foreach ([...$before, ...array_values($knownIds)] as $id) {
            if (!isset($sessions[$id]) && isset($this->sessions[$id])) {
                $sessions[$id] = $this->sessions[$id];
            }
        }

        return $sessions;
    }

    /**
     * Settle a spawned session whose daemon has exited, and report its answer.
     *
     * The daemon exits the instant its task settles (see
     * {@see BackgroundSessionRunner::supervise()}), so a dead pid IS the
     * completion signal — and it is the only one, since the spawn connection
     * is long gone by then. Without reaping here a session that finished
     * SUCCESSFULLY merely stops touching its buffer file, which
     * {@see self::absorbDaemonHeartbeat()} cannot tell apart from a wedged
     * daemon: the user was told a finished session had "stalled", never saw
     * the answer the worker wrote into the buffer, and the session stayed
     * active forever, holding the TUI's background poll open for the rest of
     * the process.
     *
     * @return bool true when the session was settled and needs no stall check
     */
    private function reapFinishedDaemon(string $id, BackgroundSession $session, ?string $stopReason = null): bool
    {
        $ipc = $this->sessionIpc[$id] ?? null;
        // pid 0 means BOTH the handshake and proc_get_status() failed, so this
        // daemon's liveness is unknown — fall through to the stall check
        // rather than declaring a session finished that we cannot observe.
        if ($ipc === null || $ipc['pid'] <= 0 || $this->isProcessRunning($ipc['pid'], $ipc['startTime'] ?? null)) {
            return false;
        }

        $buffer = self::readBuffer($ipc);
        $output = self::restoreOutput($buffer);
        if ($output !== '') {
            $session = $session->withOutput($output);
        }

        // What the turn cost, as the daemon's worker reported it (W4-i
        // handoff): without it the `/bg` stats line never carried tokens or
        // cost, because nothing ever set them.
        $usage = self::lastUsage($buffer);
        if ($usage !== null) {
            $session = $session->withUsage($usage['tokens'], $usage['cost'], $usage['unpriced']);
        }

        // What the daemon counted, and what a daemon that was killed left in
        // the mailbox, where nobody reads it any more.
        $unread = self::lastUnread($buffer) + AgentInbox::unreadIn($id);
        if ($unread > 0) {
            $session = $session->withUnreadMessages($unread);
        }

        // A `stopped` outcome is its own terminal state (audit BG-1): the user
        // asked for it, so reporting it as Failed would be wrong, and it must
        // be decided HERE, from the buffer, so a stop that this process did
        // not observe completing (a wait that ran out, a stop issued before a
        // TUI restart) still settles as what it was. A `timeout` is its own
        // state for the same reason: the daemon stopped a turn that was still
        // working, which is not the turn failing.
        $outcome = self::lastTaskOutcome($buffer);
        $stopped = $outcome === 'stopped';
        $timedOut = $outcome === 'timeout';
        $failed = !$stopped && !$timedOut && self::bufferReportsFailure($buffer);
        $session = $session->withStatus(match (true) {
            $stopped => BackgroundSessionStatus::Stopped,
            $timedOut => BackgroundSessionStatus::TimedOut,
            $failed => BackgroundSessionStatus::Failed,
            default => BackgroundSessionStatus::Completed,
        });
        if ($timedOut) {
            $session = $session->withError(sprintf('ran past its %d s limit and was stopped', (int) $session->timeoutSeconds));
        } elseif ($failed) {
            // The reason the worker gave, so the announcement can say WHY
            // rather than only that it failed.
            $session = $session->withError(self::failureReason($buffer) ?? 'the background task did not complete');
        } elseif ($stopped && $session->error === null) {
            // Who stopped it: without this line a stop read as a run that
            // ended for no reason, and the agent could not tell its user's
            // stop from a host going down.
            $session = $session->withError($stopReason ?? (($this->stopsAskedHere[$id] ?? null) === getmypid()
                ? self::STOPPED_HERE
                : self::stopReason($buffer)));
        }
        if (($stopped || $timedOut) && rtrim($session->output) === '') {
            // Cut off mid-step, so there is no answer: what the run's own
            // transcript says it was doing stands in for one.
            $session = $session->withLaneTail(LaneTail::of($session));
        }

        $this->sessions[$id] = $session;
        unset($this->bufferMtimes[$id], $this->stopsAskedHere[$id]);

        // The buffer is absorbed and the daemon is gone: nothing will read
        // or write these files again (audit BG-2). The result stays in the
        // index record until it is announced ({@see markAnnounced()}), so a
        // host that dies first leaves it for the next launch to deliver. A
        // run the user stopped is never announced, so it keeps nothing.
        $this->releaseIpcFiles($id, !$stopped && $this->keepSettledRecord($id, $session));

        if ($stopped) {
            $this->onSessionStopped($session);
        } elseif ($failed || $timedOut) {
            $this->onSessionFailed($session);
        } else {
            $this->onSessionCompleted($session);
        }

        return true;
    }

    /**
     * Pull the model's answer out of a session buffer file.
     *
     * `[session:` lines are the daemon's own bookkeeping — heartbeats, task
     * lifecycle, bootstrap errors — and must never be quoted back to the user
     * as model output.
     */
    private static function restoreOutput(string $buffer): string
    {
        $restored = '';
        foreach (explode("\n", trim($buffer)) as $line) {
            if ($line === '' || str_starts_with($line, '[session:')) {
                continue;
            }
            $restored .= $line . "\n";
        }

        return $restored;
    }

    /**
     * Decide a settled session's outcome from the last `[session:task:...]`
     * record its daemon wrote.
     *
     * Anything other than a completion record — failed, timeout, a lone
     * `start` from a daemon that died mid-turn, or no record at all — counts
     * as a failure. (A `stopped` record is settled as Stopped before this is
     * asked; see {@see self::reapFinishedDaemon()}.) Reporting those as Completed would be the same
     * class of lie as the old "Backgrounded as <id>" for work that never ran.
     */
    private static function bufferReportsFailure(string $buffer): bool
    {
        return !in_array(self::lastTaskOutcome($buffer), ['complete', 'completed'], true);
    }

    /**
     * The word inside the LAST `[session:task:<word>]` record in $buffer, or
     * null when the daemon wrote none. Trailing detail after the `]` (such as
     * `via=SIGTERM`) is ignored.
     */
    private static function lastTaskOutcome(string $buffer): ?string
    {
        $outcome = null;
        foreach (explode("\n", $buffer) as $line) {
            if (!str_starts_with($line, '[session:task:')) {
                continue;
            }
            $rest = substr($line, strlen('[session:task:'));
            $end = strpos($rest, ']');
            $outcome = $end === false ? $rest : substr($rest, 0, $end);
        }

        return $outcome;
    }

    /**
     * Who stopped a session that this process did not stop, read from the
     * detail on the daemon's last `[session:task:stopped]` record.
     */
    private static function stopReason(string $buffer): string
    {
        $via = null;
        foreach (explode("\n", $buffer) as $line) {
            if (str_starts_with($line, '[session:task:stopped]')) {
                $via = preg_match('/\bvia=(\S+)/', $line, $m) === 1 ? $m[1] : '';
            }
        }

        return match ($via) {
            'SIGTERM' => 'stopped by SIGTERM: a host shutdown, a kill from outside candy-code, or another candy-code'
                . ' process whose stop escalated to a signal',
            'supervisor-kill' => 'stopped by another candy-code process, which killed it when it did not answer the stop',
            default => 'stopped on request from another candy-code process (its `/bg stop`, the stop key of the'
                . ' run\'s view, or a connected client\'s `bg.stop`)',
        };
    }

    /**
     * The reason in the last failure record that carries one, or null.
     *
     * The worker writes `[session:task:failed] <reason>` and the daemon then
     * closes with a bare `[session:task:failed]` of its own once it reaps the
     * worker, so the LAST record is usually the one without a reason; a
     * daemon that never got as far as a worker leaves one of the
     * `[session:<stage>:error] <reason>` records instead.
     */
    private static function failureReason(string $buffer): ?string
    {
        $reason = null;
        foreach (explode("\n", $buffer) as $line) {
            if (preg_match('/^\[session:(?:task:failed|[a-z]+:error)\]\s*(\S.*)$/', $line, $m) === 1) {
                $reason = trim($m[1]);
            }
        }

        return $reason;
    }

    /**
     * The figures in the last `[session:usage]` record
     * ({@see BackgroundSessionRunner::USAGE_RECORD}), or null when the daemon
     * wrote none — a failed turn, or a backend that reports no usage. The
     * `unpriced` leg is false for a record that never carried the flag, so a
     * pre-S1 daemon's buffer keeps settling exactly as it did.
     *
     * @return array{tokens: int, cost: float, unpriced: bool}|null
     */
    private static function lastUsage(string $buffer): ?array
    {
        $usage = null;
        foreach (explode("\n", $buffer) as $line) {
            if (!str_starts_with($line, BackgroundSessionRunner::USAGE_RECORD)) {
                continue;
            }
            if (preg_match('/\btokens=(\d+)\b.*\bcost=(\d+(?:\.\d+)?)\b/', $line, $m) === 1) {
                $usage = ['tokens' => (int) $m[1], 'cost' => (float) $m[2], 'unpriced' => \str_contains($line, ' unpriced=1')];
            }
        }

        return $usage;
    }

    /** The figure in the last {@see BackgroundSessionRunner::UNREAD_RECORD}, 0 when the daemon wrote none. */
    private static function lastUnread(string $buffer): int
    {
        $unread = 0;
        foreach (explode("\n", $buffer) as $line) {
            if (str_starts_with($line, BackgroundSessionRunner::UNREAD_RECORD) && preg_match('/\bmessages=(\d{1,9})\b/', $line, $m) === 1) {
                $unread = (int) $m[1];
            }
        }

        return $unread;
    }

    /**
     * Record a heartbeat for a spawned session whose daemon is still writing.
     *
     * {@see BackgroundSessionRunner} stamps a heartbeat record into the
     * session buffer every few seconds, so an advancing buffer mtime is proof
     * the daemon is alive. Without this every genuinely running spawned
     * session went Stalled after HEARTBEAT_TIMEOUT_SECS, because nothing ever
     * called recordHeartbeat() after construction. Reading an mtime keeps
     * tick() non-blocking — a wedged daemon stops touching the file and is
     * still correctly reported as stalled.
     */
    private function absorbDaemonHeartbeat(string $id, BackgroundSession $session): void
    {
        $bufferPath = $this->sessionIpc[$id]['bufferPath'] ?? null;
        if ($bufferPath === null) {
            return;
        }

        clearstatcache(true, $bufferPath);
        $mtime = @filemtime($bufferPath);
        if ($mtime === false) {
            return;
        }

        if (($this->bufferMtimes[$id] ?? 0) !== $mtime) {
            $this->bufferMtimes[$id] = $mtime;
            $session->recordHeartbeat();
        }
    }

    // =========================================================================
    // Stopping a Session (audit BG-1)
    // =========================================================================

    /**
     * Stop a running background session — `/bg stop <id>`.
     *
     * The daemon has always understood `STOP`, but nothing sent it: a `/bg`
     * task ran to its timeout (an hour by default then; none now, in whatever permission mode
     * the daemon resolved) and, being setsid'd and double-forked, outlived the
     * TUI that started it. This is the sender.
     *
     * The ladder, every rung bounded:
     *
     *  1. IPC. Connect to the daemon's socket, `AUTH <token>` (the 0600 token
     *     file this supervisor minted), `STOP`, read `OK:stopping`, then wait
     *     for the pid to go. The daemon's own {@see BackgroundSessionRunner::stopWorker()}
     *     tears the worker down and writes `[session:task:stopped]`.
     *  2. SIGTERM, when the socket is unusable or the acknowledged daemon did
     *     not exit in time. The runner traps it and runs the same teardown as
     *     STOP, so the worker is not orphaned.
     *  3. A tree kill ({@see ProcessContainment::killTree()}) of the daemon and
     *     everything below it, for a daemon that ignored rung 2 — a daemon
     *     SIGKILLed alone would leave the worker reparented to init, still
     *     spending tokens.
     *
     * NO SIGNAL IS SENT TO A PID WHOSE IDENTITY CANNOT BE PROVEN. Rungs 2 and 3
     * each re-check the `/proc` start time captured at the authenticated
     * handshake immediately before signalling. A mismatch is a recycled pid —
     * the daemon is gone and the number belongs to a stranger — and a missing
     * fingerprint means the identity is unknowable; neither is signalled.
     *
     * Settling goes through {@see self::reapFinishedDaemon()} so a later
     * `tick()` sees an inactive session and never re-labels it. When the stop
     * was forced so hard the daemon could not write its own record, the
     * supervisor appends `[session:task:stopped]` itself so the buffer and the
     * status agree. A task that completed in the race before the stop landed
     * settles Completed and reports AlreadyFinished — the honest answer.
     */
    public function stopSession(string $sessionId): BackgroundStopOutcome
    {
        /** @var BackgroundStopOutcome|null $result */
        $result = null;
        $this->stopSessionAsync($sessionId)->then(static function (BackgroundStopOutcome $outcome) use (&$result): void {
            $result = $outcome;
        });
        // Synchronous callers pump the same state machine the TUI drives from tick().
        // Every stage has a deadline, so this always returns.
        while ($result === null) {
            $this->advanceStops();
            // @phpstan-ignore identical.alwaysTrue (false positive: the promise callbacks above write $result by reference while advanceStops() pumps; PHPStan cannot see a by-ref closure write)
            if ($result === null) {
                usleep(20_000);
            }
        }

        return $result;
    }

    /**
     * The rungs of {@see stopSession()}, run as a loop-driven state machine. The
     * promise resolves with the outcome once {@see advanceStops()} (driven by
     * {@see tick()}) settles it; nothing here sleeps or waits on a socket. Answers
     * that need no rung resolve at once.
     *
     * @return PromiseInterface<BackgroundStopOutcome>
     */
    public function stopSessionAsync(string $sessionId): PromiseInterface
    {
        if (isset($this->pendingStops[$sessionId]) && self::ownedHere($this->pendingStops[$sessionId])) {
            return $this->pendingStops[$sessionId]['deferred']->promise();
        }

        $session = $this->sessions[$sessionId] ?? null;
        if ($session === null) {
            return \React\Promise\resolve(BackgroundStopOutcome::UnknownSession);
        }
        if (!$session->isActive() || $session->isSettled()) {
            return \React\Promise\resolve(BackgroundStopOutcome::AlreadyFinished);
        }

        $ipc = $this->sessionIpc[$sessionId] ?? null;
        if ($ipc === null || $ipc['pid'] <= 0) {
            // Nothing this supervisor spawned or can address — an injected
            // session, or a spawn whose daemon pid was never learned.
            return \React\Promise\resolve(BackgroundStopOutcome::CouldNotStop);
        }

        if ($this->daemonGone($ipc)) {
            // Already exited (or the pid now names someone else): settle it
            // from its buffer like tick() would, and say so. This request did
            // not stop it; an earlier one from this process may have, and the
            // reap names this process when one did.
            $this->reapFinishedDaemon($sessionId, $session);

            return \React\Promise\resolve(BackgroundStopOutcome::AlreadyFinished);
        }

        $deferred = new Deferred();
        $this->stopsAskedHere[$sessionId] = getmypid();
        $this->pendingStops[$sessionId] = [
            'session' => $session,
            'ipc' => $ipc,
            'via' => BackgroundStopOutcome::StoppedViaIpc,
            'stage' => 'ipc',
            'deadline' => microtime(true) + self::STOP_IPC_TIMEOUT_SECONDS * 2,
            'client' => null,
            'payload' => '',
            'buf' => '',
            'deferred' => $deferred,
            'ownerPid' => getmypid(),
        ];

        return $deferred->promise();
    }

    /** Drive every stop this process has in flight as far as it can go without waiting. */
    public function advanceStops(?float $now = null): void
    {
        $now ??= microtime(true);
        foreach (array_keys($this->pendingStops) as $sessionId) {
            if (isset($this->pendingStops[$sessionId]) && self::ownedHere($this->pendingStops[$sessionId])) {
                $this->pumpStop($sessionId, $now);
            }
        }
    }

    /**
     * Run one stop until it has to wait on the daemon. Stages only move forward:
     * ipc → send → ack (rung 1), exit, then signal → term → kill (rungs 2 and 3).
     *
     * NO SIGNAL IS SENT TO A PID WHOSE IDENTITY CANNOT BE PROVEN. The signal stages
     * re-check the `/proc` start time captured at the handshake immediately before
     * every signal; a mismatch or a missing fingerprint ends the stop as CouldNotStop.
     */
    private function pumpStop(string $sessionId, float $now): void
    {
        while (isset($this->pendingStops[$sessionId])) {
            $stop = $this->pendingStops[$sessionId];
            $ipc = $stop['ipc'];

            switch ($stop['stage']) {
                case 'ipc':
                    // Rung 1, opened without blocking. A daemon with no token or no socket
                    // goes straight to the signal rungs: it refuses unauthenticated
                    // connections, so there is nothing to say over the socket.
                    $token = self::readToken($ipc);
                    $client = $token === '' || !file_exists($ipc['socketPath'])
                        ? false
                        : @stream_socket_client('unix://' . $ipc['socketPath'], $errno, $errstr, 0, STREAM_CLIENT_CONNECT | STREAM_CLIENT_ASYNC_CONNECT);
                    if ($client === false) {
                        $this->setStopStage($sessionId, 'signal', $now, BackgroundStopOutcome::StoppedViaSignal);
                        continue 2;
                    }
                    stream_set_blocking($client, false);
                    $this->pendingStops[$sessionId]['client'] = $client;
                    $this->pendingStops[$sessionId]['payload'] = BackgroundSessionRunner::AUTH_PREFIX . $token . "\nSTOP\n";
                    $this->setStopStage($sessionId, 'send', $stop['deadline']);
                    continue 2;

                case 'send':
                    if ($now >= $stop['deadline']) {
                        $this->closeStopClient($sessionId);
                        $this->setStopStage($sessionId, 'signal', $now, BackgroundStopOutcome::StoppedViaSignal);
                        continue 2;
                    }
                    $read = [];
                    /** @var list<resource> $write stream_select() narrows it to the ready set, so it may come back empty */
                    $write = [$stop['client']];
                    $except = [];
                    if (@stream_select($read, $write, $except, 0, 0) !== 1 || $write === []) {
                        return;
                    }
                    $written = @fwrite($stop['client'], $stop['payload']);
                    if ($written !== strlen($stop['payload'])) {
                        $this->closeStopClient($sessionId);
                        $this->setStopStage($sessionId, 'signal', $now, BackgroundStopOutcome::StoppedViaSignal);
                        continue 2;
                    }
                    $this->setStopStage($sessionId, 'ack', $stop['deadline']);
                    continue 2;

                case 'ack':
                    $chunk = @fread($stop['client'], 256);
                    $buf = $stop['buf'] . (is_string($chunk) ? $chunk : '');
                    $this->pendingStops[$sessionId]['buf'] = $buf;
                    $acknowledged = in_array('OK:stopping', array_map('trim', explode("\n", $buf)), true);
                    if (!$acknowledged && !feof($stop['client']) && $now < $stop['deadline']) {
                        return;
                    }
                    $this->closeStopClient($sessionId);
                    if ($acknowledged) {
                        $this->setStopStage($sessionId, 'exit', $now + self::STOP_EXIT_WAIT_SECONDS);
                    } else {
                        $this->setStopStage($sessionId, 'signal', $now, BackgroundStopOutcome::StoppedViaSignal);
                    }
                    continue 2;

                case 'exit':
                    if ($this->daemonGone($ipc)) {
                        $this->finishStop($sessionId);
                        continue 2;
                    }
                    if ($now < $stop['deadline']) {
                        return;
                    }
                    $this->setStopStage($sessionId, 'signal', $now, BackgroundStopOutcome::StoppedViaSignal);
                    continue 2;

                case 'signal':
                    if (!function_exists('posix_kill')) {
                        $this->failStop($sessionId);

                        return;
                    }
                    if ($this->daemonGone($ipc)) {
                        $this->finishStop($sessionId);
                        continue 2;
                    }
                    if (!$this->daemonIdentityProven($ipc)) {
                        $this->failStop($sessionId);

                        return;
                    }
                    @posix_kill($ipc['pid'], 15);
                    $this->setStopStage($sessionId, 'term', $now + self::STOP_EXIT_WAIT_SECONDS);
                    continue 2;

                case 'term':
                    if ($this->daemonGone($ipc)) {
                        $this->finishStop($sessionId);
                        continue 2;
                    }
                    if ($now < $stop['deadline']) {
                        return;
                    }
                    if (!$this->daemonIdentityProven($ipc)) {
                        $this->failStop($sessionId);

                        return;
                    }
                    // Rung 3: a daemon that ignored SIGTERM takes its worker down with it.
                    ProcessContainment::killTree($ipc['pid']);
                    $this->setStopStage($sessionId, 'kill', $now + self::STOP_KILL_WAIT_SECONDS);
                    continue 2;

                case 'kill':
                    if ($this->daemonGone($ipc)) {
                        $this->finishStop($sessionId);
                        continue 2;
                    }
                    if ($now >= $stop['deadline']) {
                        $this->failStop($sessionId);
                    }

                    return;

                default:
                    return;
            }
        }
    }

    /**
     * Settle a stop whose daemon is gone: record a forced stop in the buffer, reap
     * the session, and resolve with the outcome of the rung that got it there.
     */
    private function finishStop(string $sessionId): void
    {
        $this->closeStopClient($sessionId);
        $stop = $this->pendingStops[$sessionId];
        unset($this->pendingStops[$sessionId]);

        $ipc = $stop['ipc'];
        $session = $stop['session'];
        $outcome = self::lastTaskOutcome(self::readBuffer($ipc));
        if ($outcome !== 'stopped' && !in_array($outcome, ['complete', 'completed'], true)) {
            // Killed before it could write its own record (rung 3). One whole
            // line, single append — the same line protocol the daemon uses.
            @file_put_contents($ipc['bufferPath'], "[session:task:stopped] via=supervisor-kill\n", FILE_APPEND);
        }

        $this->reapFinishedDaemon($sessionId, $session, self::STOPPED_HERE);

        $stop['deferred']->resolve(
            ($this->sessions[$sessionId] ?? $session)->status === BackgroundSessionStatus::Stopped
                ? $stop['via']
                : BackgroundStopOutcome::AlreadyFinished,
        );
    }

    /** Every rung failed: the daemon could not be stopped, and nothing was signalled unproven. */
    private function failStop(string $sessionId): void
    {
        $this->closeStopClient($sessionId);
        $stop = $this->pendingStops[$sessionId];
        unset($this->pendingStops[$sessionId]);
        $stop['deferred']->resolve(BackgroundStopOutcome::CouldNotStop);
    }

    private function setStopStage(string $sessionId, string $stage, float $deadline, ?BackgroundStopOutcome $via = null): void
    {
        $this->pendingStops[$sessionId]['stage'] = $stage;
        $this->pendingStops[$sessionId]['deadline'] = $deadline;
        if ($via !== null) {
            $this->pendingStops[$sessionId]['via'] = $via;
        }
    }

    private function closeStopClient(string $sessionId): void
    {
        $client = $this->pendingStops[$sessionId]['client'] ?? null;
        if (is_resource($client)) {
            fclose($client);
        }
        $this->pendingStops[$sessionId]['client'] = null;
    }

    /**
     * True only when a start-time fingerprint was captured at spawn AND the
     * live `/proc` entry still carries it. Stricter than
     * {@see isProcessRunning()}, which falls back to signal 0 when procfs is
     * silent: "probably alive" is fine for deciding not to reap, never for
     * deciding to send a signal.
     *
     * @param array{socketPath: string, bufferPath: string, pid: int, tokenPath?: string, startTime?: int|null} $ipc
     */
    private function daemonIdentityProven(array $ipc): bool
    {
        $expected = $ipc['startTime'] ?? null;

        return $expected !== null && self::procStartTime($ipc['pid']) === $expected;
    }

    /**
     * The daemon has exited (a zombie counts — see {@see isProcessRunning()}),
     * or its pid has been recycled.
     *
     * @param array{socketPath: string, bufferPath: string, pid: int, tokenPath?: string, startTime?: int|null} $ipc
     */
    private function daemonGone(array $ipc): bool
    {
        return !$this->isProcessRunning($ipc['pid'], $ipc['startTime'] ?? null);
    }

    /**
     * The session buffer's whole content, '' when it cannot be read.
     *
     * @param array{socketPath: string, bufferPath: string, pid: int, tokenPath?: string, startTime?: int|null} $ipc
     */
    private static function readBuffer(array $ipc): string
    {
        return (string) @file_get_contents($ipc['bufferPath']);
    }

    /**
     * The per-spawn secret, or '' when it is unavailable — which every caller
     * treats as "cannot authenticate", never as "authenticate with nothing".
     *
     * @param array{socketPath: string, bufferPath: string, pid: int, tokenPath?: string, startTime?: int|null} $ipc
     */
    private static function readToken(array $ipc): string
    {
        return isset($ipc['tokenPath'])
            ? trim((string) @file_get_contents($ipc['tokenPath']))
            : '';
    }

    // =========================================================================
    // IPC Reconnect (TUI Reopen)
    // =========================================================================

    /**
     * Reconnect to background sessions when a TUI (re)opens: the ones this
     * supervisor already holds, and — given the project they were spawned for
     * — the ones a PREVIOUS process spawned (roadmap 4.3-3).
     *
     * THE SECOND HALF IS WHAT MAKES THIS USEFUL. A `/bg` daemon is built to
     * outlive the TUI that started it, but everything this method used to read
     * — `$this->sessions` and the IPC table — dies with that TUI, and the IPC
     * directory is a fresh random name per process, so a restarted TUI
     * adopted nothing even when something called this. {@see spawnSession()}
     * now leaves a record in the per-uid index ({@see INDEX_DIR_SUFFIX}), and
     * a record whose owning process is gone is ADOPTED here: registered as a
     * running session with its daemon's IPC files, and the record re-stamped
     * with this process as its owner so a second TUI cannot adopt it too.
     *
     * An adopted session is not settled here, even when its daemon has
     * already exited: {@see tick()} reaps it like any other, so its outcome,
     * output and usage come from the buffer by the one path that reads them,
     * and the host's background poll — armed because the session is active —
     * reports it.
     *
     * Only records spawned for $workingDirectory are adopted, because a
     * result is announced into the conversation that adopts it: a session
     * started for one project must not report into another. A caller with no
     * project (null) adopts nothing from the index. Records whose daemon is
     * gone and whose IPC directory is gone, or that are older than
     * {@see STALE_IPC_DIR_SECONDS} with a dead daemon, are pruned on the way.
     *
     * For a session this supervisor already holds: a daemon that has exited is
     * settled from its buffer through {@see reapFinishedDaemon()} (its real
     * outcome, not an assumed "Completed"), and a live one has its partial
     * output restored and is sent an authenticated `RESUME`.
     *
     * @param string|null $workingDirectory the project whose orphaned sessions
     *        to adopt; null adopts none
     * @return array<string, BackgroundSession> Sessions reconnected or adopted
     */
    public function reconnect(?string $workingDirectory = null): array
    {
        if ($this->reconnected) {
            return [];
        }

        $reconnected = [];

        foreach ($this->sessions as $id => $session) {
            if (!$session->isActive() || $session->isSettled()) {
                continue;
            }

            $ipc = $this->sessionIpc[$id] ?? null;
            if ($ipc === null) {
                // Session without IPC data — just mark as reconnected
                $reconnected[$id] = $session;
                continue;
            }

            if ($ipc['pid'] > 0 && !$this->isProcessRunning($ipc['pid'], $ipc['startTime'] ?? null)) {
                // The daemon has exited: settle it from its buffer exactly as
                // tick() would, which also releases its files (audit BG-2).
                $this->reapFinishedDaemon($id, $session);
                $reconnected[$id] = $this->sessions[$id];
                continue;
            }

            // Restore partial output from buffer file
            if (file_exists($ipc['bufferPath']) && $session->output === '') {
                $restoredOutput = self::restoreOutput(self::readBuffer($ipc));
                if ($restoredOutput !== '') {
                    $this->sessions[$id] = $session->withOutput($restoredOutput);
                }
            }

            if (file_exists($ipc['socketPath'])) {
                // Child is still running — authenticate, then send RESUME
                // over IPC. The daemon's command loop refuses every
                // connection that does not open with the token line
                // ({@see BackgroundSessionRunner::serveClient()}), so an
                // unauthenticated reconnect simply gets nothing back —
                // the same shape as a dead socket, and the right shape for
                // a stranger. The token lives in a 0600 file only this
                // (owner-verified) process can read.
                $this->sendResume($ipc);
            }

            // A live daemon whose socket path vanished stays active: its
            // files are still in use (audit BG-2), and tick() settles it when
            // it exits.
            $reconnected[$id] = $this->sessions[$id];
        }

        foreach ($this->adoptFromIndex($workingDirectory) as $id => $session) {
            $reconnected[$id] = $session;
        }

        $this->reconnected = true;
        return $reconnected;
    }

    /**
     * The authenticated `RESUME` exchange with a live daemon. Bounded: a 1 s
     * connect and a 1 s read timeout, and the replies are only drained.
     *
     * @param array{socketPath: string, bufferPath: string, pid: int, tokenPath?: string, startTime?: int|null} $ipc
     */
    private function sendResume(array $ipc): void
    {
        $token = self::readToken($ipc);

        $supervisor = @stream_socket_client('unix://' . $ipc['socketPath'], $errno, $errstr, 1);
        if ($supervisor === false) {
            return;
        }

        stream_set_timeout($supervisor, 1);
        if ($token !== '') {
            fwrite($supervisor, BackgroundSessionRunner::AUTH_PREFIX . $token . "\n");
        }
        fwrite($supervisor, "RESUME\n");
        fflush($supervisor);

        while (!feof($supervisor)) {
            if (@fgets($supervisor) === false) {
                break;
            }
        }

        fclose($supervisor);
    }

    // =========================================================================
    // Session index (roadmap 4.3-3)
    // =========================================================================

    /**
     * The per-uid index directory, created 0700 when $create, or null when it
     * does not exist or is not provably this uid's own private directory.
     *
     * Verified off `lstat` every time, like {@see ensurePrivateIpcDir()}: the
     * name is predictable (that is its point), so a directory another uid
     * planted there — or a symlink — must read as "no index", never be
     * trusted. Without ext-posix there is no uid to name it by, and no index.
     */
    private function indexDir(bool $create): ?string
    {
        if (!function_exists('posix_getuid')) {
            return null;
        }

        $uid = posix_getuid();
        $dir = $this->indexRoot . '/' . self::IPC_DIR_PREFIX . $uid . self::INDEX_DIR_SUFFIX;

        if ($create) {
            try {
                return PrivateDir::ensure($dir, 'session index', $uid);
            } catch (\RuntimeException) {
                return null;
            }
        }

        return PrivateDir::isPrivate($dir, $uid) ? $dir : null;
    }

    /**
     * Leave the record a later process needs to adopt this session's daemon.
     *
     * The record carries paths and the token's PATH, never the token, and is
     * written 0600 into the 0700 index directory: it is exactly as private as
     * the IPC files it points at. One retry covers the one race there is — a
     * sibling process removing the then-empty index directory between the
     * mkdir and the write ({@see dropIndexRecord()}).
     */
    private function writeIndexRecord(string $id, BackgroundSession $session, Agent $agent): void
    {
        $ipc = $this->sessionIpc[$id] ?? null;
        if ($ipc === null) {
            return;
        }

        $record = json_encode([
            'id' => $id,
            'name' => $session->name,
            'task' => $session->task,
            'workingDirectory' => self::normalisedDirectory($session->workingDirectory) ?? $session->workingDirectory,
            'timeoutSeconds' => $session->timeoutSeconds,
            'tags' => $session->tags,
            'createdAt' => $session->createdAt->getTimestamp(),
            'agent' => $agent->toArray(),
            // By its long name, also when that is not the socket's own: an earlier
            // candy-code deletes a record that has another here. `socket` is where it is.
            'socketPath' => \dirname($ipc['bufferPath']) . '/' . $id . self::IPC_FILE_SUFFIXES['socketPath'],
            'socket' => $ipc['socketPath'],
            'bufferPath' => $ipc['bufferPath'],
            'tokenPath' => $ipc['tokenPath'] ?? '',
            // F1: absent ('') means no relay was armed at spawn, which is
            // also exactly how a record written before the mint looked. A
            // later server re-adopts the minted path from here and vets it
            // through recordIpc() before ever reading or answering off it.
            'answerPath' => $ipc['answerPath'] ?? '',
            // Which message key the daemon has, never the key: it tells the
            // host that adopts a session its turn child spawned that it can
            // sign for it, and a later launch that it cannot.
            'inboxKeyId' => $ipc['inboxKeyId'] ?? '',
            'pid' => $ipc['pid'],
            'startTime' => $ipc['startTime'] ?? null,
            // The HOST owns it, not whichever process ran the spawn: see
            // $homeStamp. `handoff` marks a record spawned from a forked
            // child, which the host adopts as soon as it next looks
            // ({@see adoptHandedOff()}) rather than only after a restart.
            'owner' => $this->homeStamp,
            'handoff' => (int) getmypid() !== $this->homeStamp['pid'],
        ], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($record === false) {
            return;
        }

        for ($attempt = 0; $attempt < 2; $attempt++) {
            $dir = $this->indexDir(true);
            if ($dir === null || ToolIpcFiles::write($dir . '/' . $id . '.json', $record)) {
                return;
            }
        }
    }

    /**
     * Write settled $session's result into its index record
     * ({@see SettledRecord}), so the record outlives the reap until the
     * result is announced. False when there is no record to keep it in.
     */
    private function keepSettledRecord(string $id, BackgroundSession $session): bool
    {
        $dir = $this->indexDir(false);
        if ($dir === null || preg_match(self::SESSION_ID_PATTERN, $id) !== 1) {
            return false;
        }
        $path = $dir . '/' . $id . '.json';
        $record = json_decode((string) @file_get_contents($path), true);
        if (!is_array($record) || ($record['id'] ?? null) !== $id) {
            return false;
        }
        $record[SettledRecord::KEY] = SettledRecord::of($session);
        $encoded = json_encode($record, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);

        return $encoded !== false && ToolIpcFiles::write($path, $encoded);
    }

    /**
     * Name the settled sessions $holder (an agents-view ledger) still lists,
     * replacing what it named before; {@see pruneSettled()} keeps every one
     * of them. An empty list releases the holder's sessions.
     *
     * @param list<string> $sessionIds
     */
    public function holdListed(object $holder, array $sessionIds): void
    {
        $this->listedHolds ??= new \WeakMap();
        if ($sessionIds === []) {
            unset($this->listedHolds[$holder]);

            return;
        }
        $this->listedHolds[$holder] = array_values($sessionIds);
    }

    /**
     * The results of $sessionIds have been handed to the agent: drop the
     * index records that kept them ({@see SettledRecord}), so no later launch
     * announces them again. A host calls this right after the hand-off: the
     * running turn's inbox took the result, a turn carrying it started, or
     * it was settled with nothing to announce. The hand-off is stamped on the
     * tick clock, because retention counts from it, not from whenever a tick
     * first noticed the session had ended.
     */
    public function markAnnounced(string ...$sessionIds): void
    {
        foreach ($sessionIds as $id) {
            if (($this->sessions[$id] ?? null)?->isSettled() === true) {
                $this->dropIndexRecord($id);
                $this->announcedAt[$id] = $this->clockAt ?? 0;
            }
        }
    }

    /**
     * Remove a settled session's record, and the index directory once it is
     * empty — the BG-2 rule that a finished `/bg` leaves nothing in the temp
     * dir. The `rmdir` fails harmlessly while any other record remains.
     */
    private function dropIndexRecord(string $id): void
    {
        $dir = $this->indexDir(false);
        if ($dir === null || preg_match(self::SESSION_ID_PATTERN, $id) !== 1) {
            return;
        }

        ToolIpcFiles::discard($dir . '/' . $id . '.json');
        @rmdir($dir);
    }

    /**
     * Adopt every orphaned index record spawned for $workingDirectory; see
     * {@see reconnect()}.
     *
     * @return array<string, BackgroundSession>
     */
    private function adoptFromIndex(?string $workingDirectory): array
    {
        $want = self::normalisedDirectory($workingDirectory);
        $dir = $want === null ? null : $this->indexDir(false);
        if ($dir === null) {
            return [];
        }

        $adopted = [];
        foreach (glob($dir . '/sess_*.json', GLOB_NOSORT) ?: [] as $path) {
            $id = basename($path, '.json');
            if (preg_match(self::SESSION_ID_PATTERN, $id) !== 1 || isset($this->sessions[$id])) {
                continue;
            }

            $session = $this->claimIndexRecord($path, $id, $want);
            if ($session !== null) {
                $adopted[$id] = $session;
            }
        }
        if ($adopted === []) {
            // Pruning may have emptied it.
            @rmdir($dir);
        }

        return $adopted;
    }

    /**
     * Adopt every session a process forked from this one spawned on its
     * behalf (roadmap 4.3-2), and return them.
     *
     * A background `Task` runs inside the turn's forked child, so the
     * {@see spawnSession()} that starts its daemon registers the session in
     * the CHILD's copy of a supervisor — which this process never sees. Its
     * index record, though, names this process as the owner and carries the
     * `handoff` mark ({@see $homeStamp}), and that is what is read here: the
     * session joins this supervisor's table as running, so the host's
     * background poll reaps it and announces its result like any `/bg`.
     *
     * Called from {@see hasActiveSessions()} and {@see tick()}, i.e. on every
     * host poll; the directory is listed again only when it changed at or
     * after the second of the previous scan, so an idle host pays one `stat`.
     * A whole-second mtime cannot say whether a change in that second came
     * before or after the scan, so through that second every poll lists the
     * directory — but records are written by rename under fresh ids, so a
     * listing identical to the one last claimed over holds nothing new, and
     * the claims (an open, a lock and a decode per record) are skipped.
     * A claim that lost its lock to another process forces the next pass.
     *
     * @return array<string, BackgroundSession>
     */
    public function adoptHandedOff(): array
    {
        $dir = $this->indexDir(false);
        if ($dir === null) {
            return [];
        }
        clearstatcache(true, $dir);
        $changed = @filemtime($dir);
        if ($changed === false || $changed < $this->handoffScannedAt) {
            return [];
        }
        $this->handoffScannedAt = time();

        $paths = glob($dir . '/sess_*.json') ?: [];
        if ($paths === $this->handoffScannedPaths) {
            return [];
        }
        $this->handoffScannedPaths = $paths;

        $adopted = [];
        foreach ($paths as $path) {
            $id = basename($path, '.json');
            if (preg_match(self::SESSION_ID_PATTERN, $id) !== 1 || isset($this->sessions[$id])) {
                continue;
            }

            $contended = false;
            $session = $this->claimIndexRecord($path, $id, null, handoff: true, contended: $contended);
            if ($session !== null) {
                $adopted[$id] = $session;
            } elseif ($contended) {
                $this->handoffScannedAt = 0;
                $this->handoffScannedPaths = null;
            }
        }

        return $adopted;
    }

    /**
     * The running background sessions this process owns, as the index
     * records them — its own `/bg` sessions and the background `Task` runs
     * handed to it — newest last (roadmap 4.3-2: the "Active subagents" row a
     * turn's dispatch carries). Read from the index rather than this
     * instance's table, so any supervisor of the process gives the same
     * answer. A settled session's record, kept only until its result is
     * announced ({@see SettledRecord}), is not listed.
     *
     * One process serves many conversations: given $sessionId, a run that
     * another one started is left out, and one that names none is kept.
     *
     * @return list<array{id: string, name: string, agent: string, task: string, createdAt: int, background: bool}>
     */
    public function ownedActiveSummaries(?string $sessionId = null): array
    {
        $dir = $this->indexDir(false);
        if ($dir === null) {
            return [];
        }

        $owned = [];
        foreach (glob($dir . '/sess_*.json', GLOB_NOSORT) ?: [] as $path) {
            $id = basename($path, '.json');
            if (preg_match(self::SESSION_ID_PATTERN, $id) !== 1) {
                continue;
            }
            $record = json_decode((string) @file_get_contents($path), true);
            if (!is_array($record) || ($record['id'] ?? null) !== $id || !self::isThisProcess($record['owner'] ?? null)
                || isset($record[SettledRecord::KEY])
            ) {
                continue;
            }
            $tags = is_array($record['tags'] ?? null) ? $record['tags'] : [];
            $agent = $parent = '';
            foreach ($tags as $tag) {
                if (is_string($tag) && str_starts_with($tag, self::AGENT_TAG_PREFIX)) {
                    $agent = substr($tag, strlen(self::AGENT_TAG_PREFIX));
                } elseif (is_string($tag) && str_starts_with($tag, BackgroundSession::PARENT_TAG_PREFIX)) {
                    $parent = substr($tag, strlen(BackgroundSession::PARENT_TAG_PREFIX));
                }
            }
            if ($sessionId !== null && $parent !== '' && $parent !== $sessionId) {
                continue;
            }
            $owned[] = [
                'id' => $id,
                'name' => is_string($record['name'] ?? null) ? $record['name'] : $id,
                'agent' => $agent,
                'task' => is_string($record['task'] ?? null) ? $record['task'] : '',
                'createdAt' => is_int($record['createdAt'] ?? null) ? $record['createdAt'] : 0,
                'background' => $agent !== '',
            ];
        }
        usort($owned, static fn (array $a, array $b): int => [$a['createdAt'], $a['id']] <=> [$b['createdAt'], $b['id']]);

        return $owned;
    }

    /**
     * Every session record in this user's index, whichever process spawned
     * or owns it, decoded as written ({@see writeIndexRecord()}, plus the
     * {@see SettledRecord} block once it settled). Read-only: nothing is
     * adopted, pruned or locked.
     *
     * WHY. A tool runs in a forked turn child, whose copy of a supervisor
     * knows only the sessions that turn spawned; the index is the one table
     * every process of the user shares, so a run started in an earlier turn
     * is still found here.
     *
     * A client that watches a run asks every few seconds, and the index keeps
     * a record for each session until its result was announced: one that did
     * not change since it was read is not read again. A record written within
     * the last second may be written once more with the same stamps, so that
     * one is.
     *
     * Null when there is no index to read (no ext-posix, or the directory was
     * never made or is not private): the caller then has only its own table.
     *
     * @return ?list<array<string, mixed>>
     */
    public function indexRecords(): ?array
    {
        $dir = $this->indexDir(false);
        if ($dir === null) {
            return null;
        }

        $records = [];
        $known = $this->indexKnown;
        $this->indexKnown = [];
        clearstatcache();
        foreach (glob($dir . '/sess_*.json', GLOB_NOSORT) ?: [] as $path) {
            $id = basename($path, '.json');
            if (preg_match(self::SESSION_ID_PATTERN, $id) !== 1 || is_link($path)) {
                continue;
            }
            $stat = @stat($path);
            $stamp = $stat === false ? null : [$stat['ino'], $stat['size'], $stat['mtime'], $stat['ctime']];
            if ($stamp !== null && ($known[$id]['stamp'] ?? null) === $stamp) {
                $record = $known[$id]['record'];
            } else {
                $this->indexReads++;
                $record = json_decode((string) @file_get_contents($path), true);
            }
            if (!is_array($record) || ($record['id'] ?? null) !== $id) {
                continue;
            }
            if ($stamp !== null && $stat['mtime'] < time() - 1) {
                $this->indexKnown[$id] = ['stamp' => $stamp, 'record' => $record];
            }
            $records[] = $record;
        }

        return $records;
    }

    /** Index records {@see indexRecords()} opened so far. */
    public function indexReads(): int
    {
        return $this->indexReads;
    }

    /**
     * Whether $owner (an index record's owner stamp) is the running process:
     * the same pid and, when both are known, the same `/proc` start time.
     */
    private static function isThisProcess(mixed $owner): bool
    {
        if (!is_array($owner) || ($owner['pid'] ?? null) !== (int) getmypid()) {
            return false;
        }
        $startTime = $owner['startTime'] ?? null;
        $observed = self::procStartTime((int) getmypid());

        return !is_int($startTime) || $observed === null || $observed === $startTime;
    }

    /**
     * Read one record under an exclusive, non-blocking lock and adopt it when
     * its owner is gone and it belongs to $want; prune it when it is garbage.
     *
     * The lock is what keeps two TUIs started together from both adopting the
     * same daemon (and both announcing its result): the loser of the race
     * either fails the lock or, re-reading under it, finds the winner's
     * process stamped as the owner — alive, so not adoptable. The rewrite is
     * in place, under the lock, rather than the write-and-rename
     * {@see writeIndexRecord()} uses: a rename would hand the next reader a
     * different inode from the one this lock is held on.
     *
     * With $handoff the rule is the other one {@see adoptHandedOff()} needs:
     * only a record marked `handoff` whose owner is THIS process is taken —
     * the session a forked turn child spawned for it — whatever project it
     * names, and the mark is cleared so it is taken once.
     *
     * $contended is set when the lock was held elsewhere: the record went
     * unread, so the caller cannot treat it as examined.
     */
    private function claimIndexRecord(string $path, string $id, ?string $want, bool $handoff = false, bool &$contended = false): ?BackgroundSession
    {
        $uid = posix_getuid();
        clearstatcache(true, $path);
        $stat = @lstat($path);
        if ($stat === false
            || ($stat['mode'] & self::STAT_TYPE_MASK) !== self::STAT_REGULAR_FILE
            || $stat['uid'] !== $uid
        ) {
            return null;
        }

        $handle = @fopen($path, 'r+');
        if ($handle === false) {
            return null;
        }

        try {
            if (!flock($handle, LOCK_EX | LOCK_NB)) {
                $contended = true;

                return null;
            }

            $record = json_decode((string) stream_get_contents($handle), true);
            // A settled record's daemon and IPC files are gone by design: what
            // there is to adopt is the result it holds.
            $settled = is_array($record) && ($record['id'] ?? null) === $id && is_array($record[SettledRecord::KEY] ?? null);
            $ipc = is_array($record) && !$settled ? $this->recordIpc($record, $id, $uid) : null;
            if ($ipc === null && !$settled) {
                // Unreadable, or its IPC directory is gone: nothing left to
                // adopt. It is in this uid's own private directory, so it is
                // this uid's to delete.
                @unlink($path);

                return null;
            }

            $recordDirectory = self::normalisedDirectory(is_string($record['workingDirectory'] ?? null) ? $record['workingDirectory'] : null);
            if ($handoff) {
                if (($record['handoff'] ?? false) !== true || !self::isThisProcess($record['owner'] ?? null)) {
                    return null;
                }
                $want = $recordDirectory ?? '.';
            } elseif (self::ownerAlive($record['owner'] ?? null)) {
                return null;
            } elseif ($recordDirectory !== $want) {
                // Another project's session, left for that project's next
                // launch — unless it is long dead, when nothing will claim it.
                if (($ipc === null || !$this->isProcessRunning($ipc['pid'], $ipc['startTime']))
                    && time() - (int) ($record['createdAt'] ?? 0) > self::STALE_IPC_DIR_SECONDS
                ) {
                    @unlink($path);
                }

                return null;
            }

            $record['owner'] = self::ownerStamp();
            $record['handoff'] = false;
            $encoded = json_encode($record, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
            if ($encoded === false || !ftruncate($handle, 0) || !rewind($handle) || fwrite($handle, $encoded) !== strlen($encoded)) {
                return null;
            }
            fflush($handle);
        } finally {
            @flock($handle, LOCK_UN);
            fclose($handle);
        }

        $session = (new BackgroundSession(
            id: $id,
            name: is_string($record['name'] ?? null) ? $record['name'] : $id,
            agent: self::recordAgent($record['agent'] ?? null),
            task: is_string($record['task'] ?? null) ? $record['task'] : '',
            workingDirectory: $want,
            timeoutSeconds: is_int($record['timeoutSeconds'] ?? null) && $record['timeoutSeconds'] > 0 ? $record['timeoutSeconds'] : null,
            tags: is_array($record['tags'] ?? null) ? array_values(array_filter($record['tags'], 'is_string')) : null,
            createdAt: (new \DateTimeImmutable())->setTimestamp(is_int($record['createdAt'] ?? null) ? $record['createdAt'] : time()),
        ));
        $session = $ipc === null
            ? (SettledRecord::restore($session, $record[SettledRecord::KEY]) ?? $session->withStatus(BackgroundSessionStatus::Failed))
            : $session->withStatus(BackgroundSessionStatus::Running);

        $this->sessions[$id] = $session;
        if ($ipc !== null) {
            $this->sessionIpc[$id] = $ipc;
        } elseif ($handoff) {
            $this->adoptedSettled[$id] = true;
        }

        return $session;
    }

    /**
     * The IPC table entry a record describes, or null when it does not
     * describe one this supervisor may act on.
     *
     * The record sits in a private directory, but it still decides which
     * files {@see releaseIpcFiles()} deletes and which pid
     * {@see stopSession()} signals, so it is checked as a claim rather than
     * trusted as a fact: all three paths must be `<id>.sock|.buffer|.token`
     * inside ONE directory that has the IPC-directory shape for this uid, sits
     * in the same temp root, and is still a private directory of this uid.
     *
     * @param array<mixed> $record
     * @return array{socketPath: string, bufferPath: string, tokenPath: string, answerPath?: string, inboxKeyId: string, pid: int, startTime: int|null, dir: string}|null
     */
    private function recordIpc(array $record, string $id, int $uid): ?array
    {
        if (($record['id'] ?? null) !== $id || !is_int($record['pid'] ?? null) || $record['pid'] <= 0) {
            return null;
        }
        $startTime = $record['startTime'] ?? null;
        if ($startTime !== null && !is_int($startTime)) {
            return null;
        }

        $ipc = [];
        $dir = null;
        foreach (self::IPC_FILE_SUFFIXES as $key => $suffix) {
            $path = $record[$key] ?? null;
            if (!is_string($path) || basename($path) !== $id . $suffix) {
                return null;
            }
            $dir ??= dirname($path);
            if (dirname($path) !== $dir) {
                return null;
            }
            $ipc[$key] = $path;
        }

        if ($dir === null
            || dirname($dir) !== $this->tempRoot
            || preg_match(self::IPC_DIR_PATTERN, basename($dir), $name) !== 1
            || (int) $name[1] !== $uid
            || !PrivateDir::isPrivate($dir, $uid)
        ) {
            return null;
        }

        // A record of an earlier candy-code has no `socket`: its daemon listens
        // under the long name, or, when PHP cut that, nowhere.
        $socket = $record['socket'] ?? $ipc['socketPath'];
        if (!is_string($socket) || !UnixSocketPath::isFor($socket, $ipc['socketPath'])) {
            return null;
        }
        // Where another user could have put a socket the token is not sent; the
        // daemon can still be stopped by a signal, and its answer read.
        $ipc['socketPath'] = UnixSocketPath::isTrusted($socket) ? $socket : $ipc['socketPath'];

        // F1: the minted answer path rides the record so a restarted server
        // reads and answers at the path the spawn established. A record with
        // no answerPath adopted a pre-mint daemon — the derived legacy shape
        // is its channel. A record with a MALFORMED one is not a legacy
        // record; it is a claim to answer somewhere the mint never named,
        // and the whole record is refused exactly as a misnamed socket or
        // token path has always been refused.
        $answerPath = $record['answerPath'] ?? '';
        if (is_string($answerPath) && $answerPath !== '') {
            if (!BackgroundPermissionRelay::isMintedAnswerPath($ipc['bufferPath'], $answerPath)) {
                return null;
            }
            $ipc['answerPath'] = $answerPath;
        } elseif (!is_string($answerPath)) {
            return null;
        }

        $inboxKeyId = $record['inboxKeyId'] ?? '';

        return $ipc + ['inboxKeyId' => is_string($inboxKeyId) ? $inboxKeyId : '', 'pid' => $record['pid'], 'startTime' => $startTime, 'dir' => $dir];
    }

    /** This process as a record owner: its pid and `/proc` start time. */
    private static function ownerStamp(): array
    {
        $pid = (int) getmypid();

        return ['pid' => $pid, 'startTime' => self::procStartTime($pid)];
    }

    /**
     * Whether a record's owner is still running — the same identity test as
     * a daemon's ({@see isProcessRunning()}), so a recycled pid does not keep
     * a dead TUI's sessions from ever being adopted. A missing or malformed
     * owner is a dead one.
     */
    private static function ownerAlive(mixed $owner): bool
    {
        if (!is_array($owner) || !is_int($owner['pid'] ?? null) || $owner['pid'] <= 0) {
            return false;
        }
        $startTime = $owner['startTime'] ?? null;
        $observed = self::procStartTime($owner['pid']);
        if (is_int($startTime) && $observed !== null) {
            return $observed === $startTime;
        }

        return function_exists('posix_kill') ? posix_kill($owner['pid'], 0) : ($observed !== null || Daemonize::windowsProcessAlive($owner['pid']));
    }

    /** The agent a record names, or a stand-in when it cannot be rebuilt. */
    private static function recordAgent(mixed $data): Agent
    {
        if (is_array($data)) {
            try {
                return Agent::fromArray($data);
            } catch (\Throwable) {
                // Fall through to the stand-in: the agent only labels an
                // adopted session; its daemon is already running.
            }
        }

        return new Agent(
            name: 'default',
            description: 'Background session agent',
            prompt: '',
            model: 'unknown',
            provider: 'unknown',
            tools: [],
            skillNames: [],
            hooks: [],
            isActive: true,
        );
    }

    /** $dir resolved (symlinks and `.` included), or null for none. */
    private static function normalisedDirectory(?string $dir): ?string
    {
        if ($dir === null || $dir === '') {
            return null;
        }
        $real = realpath($dir);

        return $real !== false ? $real : rtrim($dir, '/');
    }

    /**
     * Check if the recorded daemon is still the process its pid named at spawn.
     *
     * A bare `posix_kill($pid, 0)` answers "does SOMETHING hold this number",
     * and the kernel recycles numbers — audit M5's forged-status path. When a
     * start-time fingerprint was captured at the authenticated handshake, the
     * identity must match before liveness counts at all.
     *
     * If procfs cannot answer, this falls through to signal 0 rather than
     * declaring death: a false "running" only delays reaping (the stall ticker
     * still bounds it), while a false "dead" would settle a live session as
     * Completed and stop its user from ever seeing the answer. On Linux with
     * /proc mounted — the only shape this suite's platform tripwire says CI
     * runs — the fingerprint path is the one that executes.
     */
    private function isProcessRunning(int $pid, ?int $startTime = null): bool
    {
        if ($pid <= 0) {
            return false;
        }

        // A zombie has finished all the work it will ever do; only its parent's
        // wait() is outstanding. Counting it as running would leave a stopped
        // daemon unsettled for as long as its parent is slow to reap
        // (audit BG-1 — {@see stopSession()} and the reaper must agree).
        $stat = ProcessTree::stat($pid);
        if ($stat !== null && ($stat['state'] === 'Z' || $stat['state'] === 'X')) {
            return false;
        }

        if ($startTime !== null) {
            $observed = self::procStartTime($pid);
            if ($observed !== null) {
                return $observed === $startTime;
            }
        }

        // A build without ext-posix has no signal-0 probe; procfs is then the
        // only witness, and the stat read above already answered it. Windows
        // has neither, and reading every pid as dead settled live sessions as
        // Completed there, so the kernel is asked through Kernel32 instead.
        if (!\function_exists('posix_kill')) {
            return $stat !== null || Daemonize::windowsProcessAlive($pid);
        }

        // Send signal 0 — checks if process exists without sending any signal
        return posix_kill($pid, 0);
    }

    /**
     * Reset the reconnect flag — useful when supervisor restarts fresh.
     */
    public function resetReconnected(): void
    {
        $this->reconnected = false;
    }

    // =========================================================================
    // Stall Detection
    // =========================================================================

    /**
     * Return all agents currently flagged as stalled via their token throughput.
     *
     * @return array<string, StallWarning>
     */
    public function stallWarnings(): array
    {
        return $this->stallDetector->stallWarnings();
    }

    /**
     * BC forwarder for the pre-rename accessor name.
     *
     * @deprecated The `get`-prefixed form breaks the house bare-accessor
     *     convention; kept only as a BC forwarder. Use
     *     {@see self::stallWarnings()} instead. REMOVED-IN: 2.0.0.
     */
    public function getStallWarnings(): array { return $this->stallWarnings(); }

    // =========================================================================
    // SessionNotificationInterface Implementation
    // =========================================================================

    public function onSessionCompleted(BackgroundSession $session): void
    {
        if ($this->listener !== null) {
            $this->listener->onSessionCompleted($session);
        }
    }

    public function onSessionFailed(BackgroundSession $session): void
    {
        if ($this->listener !== null) {
            $this->listener->onSessionFailed($session);
        }
    }

    /**
     * Forward a stop to a listener that can tell it from a failure, and to
     * `onSessionFailed()` otherwise (see {@see SessionStopNotificationInterface}).
     */
    public function onSessionStopped(BackgroundSession $session): void
    {
        if ($this->listener instanceof SessionStopNotificationInterface) {
            $this->listener->onSessionStopped($session);
        } elseif ($this->listener !== null) {
            $this->listener->onSessionFailed($session);
        }
    }

    public function onSessionStalled(BackgroundSession $session): void
    {
        if ($this->listener !== null) {
            $this->listener->onSessionStalled($session);
        }
    }

    public function onSessionResumed(BackgroundSession $session): void
    {
        if ($this->listener !== null) {
            $this->listener->onSessionResumed($session);
        }
    }

    public function onSessionStreaming(BackgroundSession $session, string $chunk): void
    {
        // Track tokens for stall detection. The provider increments
        // $session->tokensUsed before calling this callback, so we read
        // it from the stored session reference (same object instance).
        $currentSession = $this->sessions[$session->id] ?? $session;
        $this->stallDetector->track($session->id, $currentSession->tokensUsed);

        // Look up the current session from our map to get the latest state.
        // This is necessary because the caller's reference may be stale
        // (immutable session pattern: each update creates a new object).
        $newSession = $currentSession->withOutput($currentSession->output . $chunk);
        $this->sessions[$session->id] = $newSession;

        if ($this->listener !== null) {
            $this->listener->onSessionStreaming($newSession, $chunk);
        }
    }

    // =========================================================================
    // Mutation (Immutable + Fluent Pattern)
    // =========================================================================

    /**
     * Create a new supervisor with a different listener.
     */
    public function withListener(?SessionNotificationInterface $listener): self
    {
        $clone = clone $this;
        $clone->listener = $listener;
        return $clone;
    }
}
