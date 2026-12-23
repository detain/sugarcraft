<?php

declare(strict_types=1);

namespace SugarCraft\Code\Server\Workspace;

use React\EventLoop\Loop;
use React\EventLoop\LoopInterface;
use React\EventLoop\TimerInterface;
use React\Promise\Deferred;
use React\Promise\PromiseInterface;
use SugarCraft\Code\Host\ChatApproval;
use SugarCraft\Code\Host\SessionDirectory;
use SugarCraft\Code\Host\SessionEvent;
use SugarCraft\Code\Protocol\ClientSight;
use SugarCraft\Code\Protocol\DirBrowseAccess;
use SugarCraft\Code\Protocol\Dispatcher;
use SugarCraft\Code\Protocol\ErrorCode;
use SugarCraft\Code\Protocol\EventEnvelope;
use SugarCraft\Code\Protocol\EventType;
use SugarCraft\Code\Protocol\Methods\AuthorizationMethods;
use SugarCraft\Code\Protocol\Params;
use SugarCraft\Code\Protocol\RpcError;
use SugarCraft\Code\Server\ServerConfig;
use SugarCraft\Code\Server\Ws\Connection;
use SugarCraft\Code\Server\Ws\MessageHandler;
use SugarCraft\Code\Server\Ws\Outbox;
use SugarCraft\Code\Support\Directories\DirectoryBrowser;
use SugarCraft\Code\Support\Directories\DirectoryBrowserException;
use SugarCraft\McpClient\Protocol\JsonRpc;

/**
 * Multi-root `serve` (roadmap O-7, Appendix O §4.1 "Phase 7"): the
 * {@see MessageHandler} in front of the server's own {@see Dispatcher} that
 * sends the requests for OTHER project roots to a workspace-host child per
 * root ({@see WorkspaceHostClient}, {@see WorkspaceHostProcess}).
 *
 * WHAT GOES WHERE. Everything about the server's own root — the one it was
 * started on — goes to the inner dispatcher untouched. A request goes to a
 * workspace host when its params name another `root`, or name a `sessionId`
 * that belongs to one. The `root` param is taken off before either sees the
 * request: it is the gateway's.
 *
 * WHOSE A SESSION IS comes from the directory its stored row names, never from
 * which process answered for it: all of them read one database, so any of
 * them can list any session. The gateway remembers the answer per session
 * (`sessionRoots`, also fed by what a host creates and announces) and reads
 * the row for one it has not met — a session of before a restart, or one a
 * terminal started. A session of another directory is run by that directory's
 * host, started when needed; when the host cannot start, the caller is told,
 * and the session is NOT run by the server's own process instead, whose
 * settings, trust and permissions are another project's
 * ({@see \SugarCraft\Code\Protocol\ServerContext::host()} refuses it too). The
 * {@see STORED_ONLY} methods need the row and no project, so they do not
 * start a host.
 *
 * Four methods are the gateway's own, answered here:
 *
 *  - `workspace.list` → `{items: [{root, primary, running, pid}]}`;
 *  - `workspace.recent {limit?}` → the directories sessions ran in, newest
 *    first ({@see RecentDirectories}); for whom the directory picker is on;
 *  - `workspace.open {root, browse?}` → starts that root's host (or finds it
 *    running); with `browse: true` (the web UI's directory picker) only while
 *    directory browsing is on for the caller and inside the browse root;
 *  - `workspace.close {root, force?}` → stops it; refused while one of its
 *    turns runs, unless `force`.
 *
 * ONE UPSTREAM CONNECTION PER HOST. The gateway is the host's only client, so
 * it fans the host's events out: a session event to the clients that
 * subscribed to that session through it, a server-scope one to every client
 * that used the root, each with `root` added to the envelope. A second client
 * subscribing to the same session re-subscribes the gateway upstream, which
 * replays from that client's cursor; the clients already following it are
 * shielded from the replay by a per-client, per-session cursor (a durable
 * event at or below it is not sent twice). The last subscriber leaving — by
 * `session.unsubscribe` or by disconnecting — unsubscribes upstream.
 *
 * A HOST THAT DIES (crash, kill, lost socket) is forgotten; each of its
 * followed sessions' subscribers is sent `server.overflow {sessionId,
 * dropped: 0, action: "host-lost"}` — the counted queue overflow's notice
 * keeps `action: "resubscribe"` — and the next request for that root starts
 * a fresh host. A
 * host nobody follows and that runs no turn is RECYCLED after
 * {@see IDLE_RECYCLE_SECONDS} — the bound on a long-running PHP process's
 * memory growth Appendix O §9.4 asks for.
 *
 * `sessionRoots` IS BOUNDED, NOT PRUNED ON CRASH. A session id with no `root`
 * param is routed through that map first, and crash recovery depends on it:
 * after {@see lost()} the client gets `server.overflow {action:"host-lost"}`
 * and resubscribes naming just the sessionId, so the surviving row is what
 * lets the gateway start a fresh host for the right root. Dropping rows in
 * lost() would break that, so they stay; growth is capped instead at
 * {@see MAX_SESSION_ROOTS} with least-recently-used eviction (PHP arrays keep
 * insertion order; every use re-inserts the row at the young end). A row is
 * NEVER evicted while its session has a live subscriber or its root has a
 * running host, so the cap can only forget idle sessions of dead hosts, and
 * those are found again through their stored row.
 *
 * MUTABLE ON PURPOSE: the live routing state of one server.
 */
final class Gateway implements MessageHandler
{
    /** The gateway's own methods. */
    public const METHODS = ['workspace.list', 'workspace.recent', 'workspace.open', 'workspace.close'];

    /** How many workspace hosts may run at once. */
    public const MAX_HOSTS = 8;

    /** A host at rest ({@see atRest()}) is stopped after this long. */
    public const IDLE_RECYCLE_SECONDS = 900.0;

    /** How long a host may take to say whether it is at rest. */
    public const HEALTH_DEADLINE_SECONDS = 5.0;

    /** How often idle hosts are looked for. */
    public const RECYCLE_CHECK_SECONDS = 60.0;

    /**
     * A forwarded call must settle within this long (start of the host
     * included); past it the client gets a retryable `busy` and the root stops
     * counting the call in flight, so a wedged host cannot pin it unreapable.
     */
    public const FORWARD_DEADLINE_SECONDS = 300.0;

    /** Most session-to-root routing rows kept; idle least-recently-used rows go first. */
    public const MAX_SESSION_ROOTS = 4096;

    /** The methods whose answer names sessions the gateway should route. */
    private const LEARNS_SESSIONS = ['session.create', 'session.fork', 'session.list'];

    /**
     * The session methods answered from the stored row: with no host running
     * for the session's directory, the server's own process answers them
     * rather than start one to archive or delete an old conversation - which
     * must also work when the directory is gone.
     */
    private const STORED_ONLY = [
        'agents.subtree', 'agents.transcript', 'session.children', 'session.rename', 'session.fork', 'session.close', 'session.delete', 'session.export',
        'session.archive', 'session.unarchive', 'session.pin', 'session.share', 'session.shares', 'session.unsubscribe', 'session.received',
    ];

    private readonly AnsweringDirectories $answering;

    /** @var array<string, WorkspaceHostClient> root => its running host */
    private array $hosts = [];

    /** @var array<string, PromiseInterface<WorkspaceHostClient>> root => its host starting */
    private array $starting = [];

    /** @var array<string, string> sessionId => the root whose host has it */
    private array $sessionRoots = [];

    private int $maxSessionRoots = self::MAX_SESSION_ROOTS;

    private int $maxHosts = self::MAX_HOSTS;

    /** @var array<string, true> roots whose host is being asked whether it may stop to make room */
    private array $leaving = [];

    private float $forwardDeadline = self::FORWARD_DEADLINE_SECONDS;

    /** @var array<string, array<string, RelayTarget>> sessionId => target id => subscriber */
    private array $subscribers = [];

    /** @var array<string, array<string, int>> target id => sessionId => last durable seq sent */
    private array $cursors = [];

    /** @var array<string, array<string, RelayTarget>> root => target id => a target that used it */
    private array $rootClients = [];

    /**
     * @var array<string, int> sessionId => generation of the latest session.subscribe forwarded to a host.
     * Capped at maxSessionRoots rows: a row is dropped only when its session has no subscriber and no subscribe in flight.
     */
    private array $subscribeGen = [];

    /** @var array<string, int> sessionId => session.subscribe calls to its host still unanswered */
    private array $subscribePending = [];

    private int $subscribeSeq = 0;

    /** @var array<string, true> connection ids that said `server.hello` */
    private array $greeted = [];

    /** @var array<string, int> root => calls still waiting on its host */
    private array $inFlight = [];

    private ?TimerInterface $recycleTimer = null;

    private bool $stopped = false;

    /**
     * @param array<string, string> $childEnv overrides on the environment a
     *        workspace host inherits
     */
    private function __construct(
        private readonly Dispatcher $primary,
        private readonly ServerConfig $config,
        private readonly string $primaryRoot,
        private readonly string $runDir,
        private readonly string $version,
        private readonly LoopInterface $loop,
        private readonly array $childEnv,
    ) {
        $this->answering = AnsweringDirectories::new();
    }

    /**
     * A gateway over $primary, the server's own dispatcher for
     * `$config->root`. Workspace hosts keep their listener and log in
     * `<stateDir>/workspaces` unless $runDir says otherwise.
     *
     * @param array<string, string> $childEnv
     */
    public static function new(
        Dispatcher $primary,
        ServerConfig $config,
        string $version,
        ?LoopInterface $loop = null,
        ?string $runDir = null,
        array $childEnv = [],
    ): self {
        $root = $config->root ?? '';
        $canonical = $root === '' ? '' : (\realpath($root) ?: $root);

        return new self(
            $primary,
            $config,
            $canonical,
            $runDir ?? \rtrim($config->stateDir, '/') . '/workspaces',
            $version,
            $loop ?? Loop::get(),
            $childEnv,
        );
    }

    public function primary(): Dispatcher
    {
        return $this->primary;
    }

    /** The canonical root the server's own dispatcher serves (a `root` naming it routes to the dispatcher, as rootFor() null). */
    public function primaryRoot(): string
    {
        return $this->primaryRoot;
    }

    /** Start looking for idle hosts to recycle. */
    public function start(): void
    {
        if ($this->stopped) {
            return;
        }
        $this->recycleTimer ??= $this->loop->addPeriodicTimer(self::RECYCLE_CHECK_SECONDS, fn () => $this->recycleIdle());
    }

    /** Stop every workspace host and the recycling; idempotent. */
    public function stop(string $reason = 'server shutting down'): void
    {
        if ($this->recycleTimer !== null) {
            $this->loop->cancelTimer($this->recycleTimer);
            $this->recycleTimer = null;
        }
        $this->stopped = true;
        foreach ($this->hosts as $host) {
            $host->stop($reason);
        }
        $this->hosts = [];
    }

    /**
     * The roots with a running workspace host.
     *
     * @return list<string>
     */
    public function hostRoots(): array
    {
        return \array_keys($this->hosts);
    }

    public function host(string $root): ?WorkspaceHostClient
    {
        return $this->hosts[$root] ?? null;
    }

    /** The root whose host has $sessionId, when it is not the server's own. */
    public function rootOf(string $sessionId): ?string
    {
        return $this->touchSession($sessionId);
    }

    /**
     * The root a request goes to, or null for the server's own dispatcher: the seam an
     * in-process caller shares with the wire (PL-5c-A design, section 2.1). Naming the
     * $method lets one that needs only the stored row stay with the server's own.
     *
     * @throws RpcError when `root` is not a directory, or is not a string
     */
    public function rootFor(\stdClass $params, ?string $method = null): ?string
    {
        return $this->routeOf($params, $method);
    }

    /** The generation of the latest session.subscribe forwarded for $sessionId (0 when none). */
    public function subscribeGeneration(string $sessionId): int
    {
        return $this->subscribeGen[$sessionId] ?? 0;
    }

    /** Whether any relay target follows $sessionId. */
    public function hasSubscribers(string $sessionId): bool
    {
        return ($this->subscribers[$sessionId] ?? []) !== [];
    }

    /** Register $target as a client of $root: it hears that root's server-scope events. */
    public function useRoot(string $root, RelayTarget $target): void
    {
        $this->rootClients[$root][$target->id()] = $target;
    }

    /** Register $target as a subscriber of $sessionId, without a subscribe call (the caller made it). */
    public function attachSubscriber(string $sessionId, RelayTarget $target): void
    {
        $this->subscribers[$sessionId][$target->id()] = $target;
    }

    /** Set $targetId's durable cursor for $sessionId: the seq it has been sent through. */
    public function setTargetCursor(string $targetId, string $sessionId, int $seq): void
    {
        $this->cursors[$targetId][$sessionId] = $seq;
    }

    /** Move $targetId's durable cursor back, after an overflow the target did not deliver past. */
    public function rewindCursor(string $targetId, string $sessionId, int $seq): void
    {
        $this->setTargetCursor($targetId, $sessionId, $seq);
    }

    /** $target stops following $sessionId; the last subscriber leaving unsubscribes upstream. */
    public function detachSubscriber(string $sessionId, RelayTarget $target): void
    {
        $this->dropSubscriber($sessionId, $target->id());
    }

    /** $target leaves the gateway entirely: its root memberships, cursors and subscriptions (as a wire close does). */
    public function detachTarget(RelayTarget $target): void
    {
        $targetId = $target->id();
        foreach (\array_keys($this->rootClients) as $root) {
            unset($this->rootClients[$root][$targetId]);
        }
        unset($this->cursors[$targetId]);
        foreach (\array_keys($this->subscribers) as $sessionId) {
            if (isset($this->subscribers[$sessionId][$targetId])) {
                $this->dropSubscriber((string) $sessionId, $targetId);
            }
        }
    }

    /**
     * A best-effort call to $root's host whose answer nobody waits for: the compensation for
     * a late answer (PL-5c-A design, section 4.1).
     */
    public function callQuietly(string $root, string $method, \stdClass $params): void
    {
        $this->callRoot($root, $method, $params)->then(null, static function (): void {
        });
    }

    // ── MessageHandler ─────────────────────────────────────────────────

    public function onOpen(Connection $connection): void
    {
        $this->primary->onOpen($connection);
    }

    public function onMessage(Connection $connection, string $payload): void
    {
        $message = \json_decode($payload, false, JsonRpc::MAX_DEPTH);
        if (!$message instanceof \stdClass || !\is_string($message->method ?? null) || !\property_exists($message, 'id')) {
            $this->primary->onMessage($connection, $payload);

            return;
        }
        $method = $message->method;
        $params = ($message->params ?? null) instanceof \stdClass ? $message->params : new \stdClass();
        $id = \is_string($message->id) || \is_int($message->id) ? $message->id : null;

        if ($method === 'server.hello') {
            $this->greeted[$connection->id()] = true;
            $this->primary->onMessage($connection, $payload);

            return;
        }

        if (\in_array($method, self::METHODS, true)) {
            if (!isset($this->greeted[$connection->id()])) {
                $this->refuse($connection, $id, RpcError::of(ErrorCode::NotInitialized, 'send server.hello first'));

                return;
            }
            if (!$this->admit($connection, $id, $method, $params, null)) {
                return;
            }
            $this->own($connection, $id, $method, $params);

            return;
        }

        // Judged on the name as it stands: to look first would tell a viewer
        // which directories the server has.
        $named = $params->root ?? null;
        if ($named !== null && $named !== $this->primaryRoot && $connection->principal() === 'viewer'
            && !$this->admit($connection, $id, $method, $params, \is_string($named) ? $named : '')) {
            return;
        }

        $directory = $this->unknownDirectory($params);
        // Looking at it costs a child process, so whoever else may not ask, for its
        // scope or the session it names, is told so first as well.
        if ($directory !== null && !isset($this->greeted[$connection->id()])) {
            $this->primary->onMessage($connection, $payload);

            return;
        }
        if ($directory !== null && !$this->admit($connection, $id, $method, $params, ($params->root ?? null) === null ? null : $directory)) {
            return;
        }
        $answer = $directory === null ? null : $this->answering->ask($directory, $connection->id());
        if ($answer === null) {
            $this->route($connection, $id, $message, $method, $params, $payload);

            return;
        }
        $answer->then(
            function () use ($connection, $id, $message, $method, $params, $payload): void {
                if ($connection->isOpen()) {
                    $this->route($connection, $id, $message, $method, $params, $payload);
                }
            },
            function (\Throwable $e) use ($connection, $id, $method, $params, $payload, $directory): void {
                if (!$connection->isOpen()) {
                    return;
                }
                if (($params->root ?? null) === null && \in_array($method, self::STORED_ONLY, true)) {
                    // Answered from the stored row, as for a directory that is gone.
                    $this->primary->onMessage($connection, $payload);

                    return;
                }
                $this->refuse($connection, $id, self::refusalOf($e), $directory);
            },
        );
    }

    /**
     * Send one request where its `root` or its session belongs. The directory
     * that decides it answers ({@see unknownDirectory()}).
     */
    private function route(Connection $connection, string|int|null $id, \stdClass $message, string $method, \stdClass $params, string $payload): void
    {
        $root = null;
        try {
            $root = $this->routeOf($params, $method);
        } catch (RpcError $e) {
            $this->refuse($connection, $id, $e);

            return;
        }
        if ($root === null) {
            if (\property_exists($params, 'root')) {
                unset($params->root);
                $message->params = $params;
                $payload = (string) \json_encode($message, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE);
            }
            $this->primary->onMessage($connection, $payload);

            return;
        }
        if (!isset($this->greeted[$connection->id()])) {
            $this->refuse($connection, $id, RpcError::of(ErrorCode::NotInitialized, 'send server.hello first'));

            return;
        }

        if (!$this->admit($connection, $id, $method, $params, $root)) {
            return;
        }

        unset($params->root);
        $this->forward($connection, $id, $root, $method, $params);
    }

    /**
     * The scope law at the gateway's own door. The Dispatcher enforces scope,
     * the viewer-session pin and the method roster for what it answers, but a
     * request the gateway answers or relays never reaches it - and a
     * workspace host trusts its parent as the owner. So everything the gateway
     * intercepts is judged HERE, with the same rules, before it can start a
     * host or reach one. An owner-class socket (no scope list on its
     * connection) passes untouched; a viewer grant:
     *
     *  - needs the method's scope (an unknown method is refused, never relayed
     *    to a host that would answer for the owner);
     *  - never touches `workspace.*` (it lists roots and pids, and opens or
     *    stops hosts);
     *  - reaches another root only through a host that is already running -
     *    it cannot cause one to start;
     *  - when pinned to sessions, may only name a pinned session.
     *
     * @return bool true when the request may proceed (a refusal was sent otherwise)
     */
    private function admit(Connection $connection, string|int|null $id, string $method, \stdClass $params, ?string $root): bool
    {
        $granted = $connection->scopes();
        $viewer = $connection->principal() === 'viewer';
        if ($granted === null && !$viewer) {
            return true;
        }
        try {
            $spec = $this->primary->registry()->get($method)
                ?? throw RpcError::of(ErrorCode::MethodNotFound, \sprintf('method not found: %s', \substr($method, 0, 64)));
            if (!\in_array($spec->scope->value, $granted ?? [], true)) {
                throw RpcError::of(ErrorCode::Forbidden, \sprintf('this needs the %s scope', $spec->scope->value));
            }
            $sight = ClientSight::ofConnection($connection);
            $sight->assertMayCall($method);
            if (\in_array($method, self::METHODS, true)) {
                throw RpcError::of(ErrorCode::Forbidden, 'this needs the admin scope', 'owner_only');
            }
            $sight->assertCovers(\is_string($params->sessionId ?? null) ? $params->sessionId : null);
            // A workspace host answers these for its whole project and cannot
            // know that the client it answers may see one session of it only.
            if ($root !== null && \preg_match('/^(?:bg|schedules)\./', $method) === 1) {
                $sight->assertCovers(null);
            }
            if ($viewer && $root !== null && !isset($this->hosts[$root])) {
                throw RpcError::of(ErrorCode::Forbidden, 'a viewer may only reach a workspace that is already running', 'owner_only');
            }
        } catch (RpcError $e) {
            $this->refuse($connection, $id, $e);

            return false;
        }

        return true;
    }

    public function onClose(Connection $connection, int $code): void
    {
        $this->primary->onClose($connection, $code);
        $connectionId = $connection->id();
        unset($this->greeted[$connectionId], $this->cursors[$connectionId]);
        foreach ($this->rootClients as $root => $clients) {
            unset($this->rootClients[$root][$connectionId]);
        }
        foreach (\array_keys($this->subscribers) as $sessionId) {
            if (isset($this->subscribers[$sessionId][$connectionId])) {
                $this->dropSubscriber((string) $sessionId, $connectionId);
            }
        }
    }

    // ── routing ─────────────────────────────────────────────────────────

    /**
     * The directory routing this request would look at, when nothing says yet
     * that its disk answers ({@see AnsweringDirectories}); null for none.
     */
    private function unknownDirectory(\stdClass $params): ?string
    {
        $directory = $params->root ?? null;
        $sessionId = $params->sessionId ?? null;
        if ($directory === null && \is_string($sessionId)) {
            $hub = $this->primary->context()->hub();
            $directory = $hub->isOpen($sessionId) ? null
                : $this->sessionRoots[$sessionId] ?? $hub->workspace()->sessionStore?->session($sessionId)['cwd'] ?? null;
        }
        if (!\is_string($directory) || \trim($directory) === '' || \strlen($directory) > 4096
            || $directory === $this->primaryRoot || isset($this->hosts[$directory]) || isset($this->starting[$directory])) {
            return null;
        }

        return $directory;
    }

    /** What a client gets for $e, thrown while the gateway did its own work. */
    private static function refusalOf(\Throwable $e): RpcError
    {
        return match (true) {
            $e instanceof RpcError => $e,
            $e instanceof DirectoryBrowserException => DirBrowseAccess::refusal($e),
            default => RpcError::of(ErrorCode::Internal, \substr($e->getMessage(), 0, 300), 'workspace_failed'),
        };
    }

    /**
     * The root a request goes to, or null for the server's own dispatcher.
     *
     * @throws RpcError when `root` is not a directory
     */
    private function routeOf(\stdClass $params, ?string $method): ?string
    {
        if (\property_exists($params, 'root') && $params->root !== null) {
            $root = $this->canonicalRoot($params->root);

            return $root === $this->primaryRoot ? null : $root;
        }
        $sessionId = $params->sessionId ?? null;

        return \is_string($sessionId) ? $this->rootOfSession($sessionId, $method) : null;
    }

    /**
     * The other root $sessionId runs in, or null for the server's own
     * dispatcher — which also answers for a session with no row, and for one
     * whose directory is gone, with the refusal that says so.
     */
    private function rootOfSession(string $sessionId, ?string $method): ?string
    {
        $hub = $this->primary->context()->hub();
        if ($hub->isOpen($sessionId)) {
            return null;
        }
        $root = $this->touchSession($sessionId);
        if ($root !== null && !isset($this->hosts[$root]) && !isset($this->starting[$root]) && !\is_dir($root)) {
            // Learnt while the directory was there. No host can start in it
            // now; the server's own process reads the rows.
            unset($this->sessionRoots[$sessionId]);
            $root = null;
        }
        $learnt = $root !== null;
        if ($root === null) {
            $directory = SessionDirectory::of($hub->workspace()->sessionStore?->session($sessionId));
            $root = $directory->belongsTo($this->primaryRoot) ? null : $directory->path;
        }
        if ($root === null) {
            return null;
        }
        if (\in_array($method, self::STORED_ONLY, true) && !isset($this->hosts[$root]) && !isset($this->starting[$root])) {
            if ($method === 'session.delete') {
                unset($this->sessionRoots[$sessionId]);
            }

            return null;
        }
        if (!$learnt) {
            // Remembered because the host about to serve it is kept alive, and
            // unsubscribed from, through this row.
            $this->bindSession($sessionId, $root);
        }

        return $root;
    }

    /** @throws RpcError */
    private function canonicalRoot(mixed $root): string
    {
        if (!\is_string($root) || \trim($root) === '' || \strlen($root) > 4096) {
            throw RpcError::invalidParams('root must be a directory path');
        }
        $real = \realpath($root);
        if ($real === false || !\is_dir($real)) {
            throw RpcError::notFound(\sprintf('%s is not a directory', $root), 'root_not_found');
        }

        return $real;
    }

    /**
     * The real directory `workspace.open` or `workspace.close` names. One
     * picked through `fs.listDirs` (`workspace.open {root, browse: true}`) is
     * taken only while directory browsing is on, and only inside the browse
     * root: the picker's own confinement, enforced here too rather than
     * trusted to the client.
     *
     * @return PromiseInterface<string>
     *
     * @throws RpcError
     */
    private function namedRoot(Connection $connection, mixed $root, bool $browsed): PromiseInterface
    {
        if (!\is_string($root) || \trim($root) === '' || \strlen($root) > 4096) {
            throw RpcError::invalidParams('root must be a directory path');
        }
        if ($browsed) {
            return DirBrowseAccess::look($this->config, $connection, $root, 'resolve', static fn (DirectoryBrowser $browser): string => $browser->resolve($root));
        }
        if ($root === $this->primaryRoot || isset($this->hosts[$root])) {
            return \React\Promise\resolve($root);
        }

        return ($this->answering->ask($root, $connection->id()) ?? \React\Promise\resolve(null))->then(fn (): string => $this->canonicalRoot($root));
    }

    /**
     * Relay one request to $root's host — starting it first when it is not
     * running — and its answer back under the client's own id.
     */
    private function forward(Connection $connection, string|int|null $id, string $root, string $method, \stdClass $params): void
    {
        $target = $this->targetFor($connection);
        $this->rootClients[$root][$connection->id()] = $target;
        $sessionId = \is_string($params->sessionId ?? null) ? $params->sessionId : null;

        // The last subscriber is the only one whose leaving reaches upstream.
        if ($method === 'session.unsubscribe' && $sessionId !== null) {
            $others = \array_diff_key($this->subscribers[$sessionId] ?? [], [$connection->id() => true]);
            $was = isset($this->subscribers[$sessionId][$connection->id()]);
            unset($this->subscribers[$sessionId][$connection->id()], $this->cursors[$connection->id()][$sessionId]);
            if ($others !== []) {
                $this->send($connection, JsonRpc::result($id, ['unsubscribed' => $was]));

                return;
            }
            unset($this->subscribers[$sessionId]);
        }

        // Only a plugin of this process says what a chat's sender may answer,
        // and the host takes the word of this connection for it.
        unset($params->{ChatApproval::PARAM}, $params->{AuthorizationMethods::PARAM});
        if ($method === AuthorizationMethods::METHOD) {
            $this->refuse($connection, $id, RpcError::of(ErrorCode::Forbidden, 'only a chat plugin that runs in the server may authorize people', 'plugin_only'), $root);

            return;
        }

        $sight = $target->sight();
        foreach ($sight->toldToAHost($method) as $name => $value) {
            $params->{$name} = $value;
        }

        $this->callRoot($root, $method, $params)->then(
            function (mixed $result) use ($connection, $id, $root, $method, $params, $sessionId, $target, $sight): void {
                // A host answers its gateway as the owner.
                $result = $sight->answer($method, $result, $root);
                if ($method === 'session.subscribe' && $sessionId !== null) {
                    $this->subscribers[$sessionId][$connection->id()] = $target;
                    $this->cursors[$connection->id()][$sessionId] = \is_int($params->afterSeq ?? null)
                        ? $params->afterSeq
                        : (int) ($result->throughSeq ?? 0);
                }
                if ($connection->isOpen()) {
                    $this->send($connection, (string) \json_encode(
                        ['jsonrpc' => JsonRpc::VERSION, 'id' => $id, 'result' => $result],
                        \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_INVALID_UTF8_SUBSTITUTE,
                    ));
                }
            },
            function (\Throwable $e) use ($connection, $id, $root): void {
                if ($connection->isOpen()) {
                    $this->refuse($connection, $id, $this->asRefusal($root, $e), $root);
                }
            },
        );
    }

    /**
     * One forwarded call to $root's host, as a promise of its answer (PL-5c-A design,
     * section 2.1). The gateway's own bookkeeping runs here, for a wire client and an
     * in-process one alike: the in-flight count, the deadline, learn(), the session
     * cleanup of session.delete and the root tag. The caller attaches what is its own:
     * a connection writes the frame and records its subscription, the in-process door
     * records its sink. Exactly one of the answer, a refusal or the deadline settles it.
     *
     * @return PromiseInterface<\stdClass|mixed> the host's answer; rejects with an RpcError
     */
    public function callRoot(string $root, string $method, \stdClass $params): PromiseInterface
    {
        $sessionId = \is_string($params->sessionId ?? null) ? $params->sessionId : null;
        $this->inFlight[$root] = ($this->inFlight[$root] ?? 0) + 1;
        $deferred = new Deferred();
        // Exactly one of the answer, a failure or the deadline settles the call.
        $settled = false;
        /** @var \React\EventLoop\TimerInterface|null $timer */
        $timer = null;
        $tracksSubscribe = $method === 'session.subscribe' && $sessionId !== null;
        $settle = function () use (&$settled, &$timer, $root, $tracksSubscribe, $sessionId): bool {
            if ($settled) {
                return false;
            }
            $settled = true;
            if ($timer !== null) {
                $this->loop->cancelTimer($timer);
            }
            $this->inFlight[$root] = \max(0, ($this->inFlight[$root] ?? 1) - 1);
            if ($tracksSubscribe) {
                $this->endSubscribe((string) $sessionId);
            }

            return true;
        };
        $timer = $this->loop->addTimer($this->forwardDeadline, function () use ($settle, $deferred, $root, $method): void {
            if ($settle()) {
                $deferred->reject(RpcError::of(
                    ErrorCode::Busy,
                    \sprintf('the workspace host for %s did not answer %s in time; retry', $root, \substr($method, 0, 64)),
                    'host_timeout',
                ));
            }
        });
        if ($tracksSubscribe) {
            $this->beginSubscribe((string) $sessionId);
        }
        $this->hostFor($root)->then(
            function (WorkspaceHostClient $host) use ($settle, $deferred, $root, $method, $params, $sessionId): PromiseInterface {
                $host->touch();

                return $host->rpc()->callPreserving($method, $params, $this->forwardDeadline, $this->loop)->then(
                    function (mixed $result) use ($settle, $deferred, $root, $method, $sessionId): void {
                        // The bookkeeping runs even after the deadline answered: the host's state is the truth.
                        $this->learn($root, $method, $result);
                        if ($method === 'session.delete' && $sessionId !== null) {
                            // The host has dropped the session, so each follower is told it is no longer forwarded (as lost() does).
                            foreach ($this->subscribers[$sessionId] ?? [] as $target) {
                                $target->unfollowed($sessionId);
                            }
                            unset($this->sessionRoots[$sessionId], $this->subscribers[$sessionId]);
                        }
                        if ($result instanceof \stdClass && $method !== 'session.list') {
                            $result->root ??= $root;
                        }
                        if ($settle()) {
                            $deferred->resolve($result);
                        }
                    },
                );
            },
        )->then(null, function (\Throwable $e) use ($settle, $deferred, $root): void {
            if ($settle()) {
                $deferred->reject($this->asRefusal($root, $e));
            }
        })->finally(static function () use ($settle): void {
            $settle();
        });

        return $deferred->promise();
    }

    /** A session.subscribe to $sessionId is on its way to a host: it takes the newest generation, and its row is not pruned. */
    private function beginSubscribe(string $sessionId): void
    {
        unset($this->subscribeGen[$sessionId]);
        $this->subscribeGen[$sessionId] = ++$this->subscribeSeq;
        $this->subscribePending[$sessionId] = ($this->subscribePending[$sessionId] ?? 0) + 1;
        $this->pruneSubscribeGen();
    }

    /** The host has answered (or the call gave up) for one session.subscribe to $sessionId. */
    private function endSubscribe(string $sessionId): void
    {
        $left = ($this->subscribePending[$sessionId] ?? 1) - 1;
        if ($left > 0) {
            $this->subscribePending[$sessionId] = $left;

            return;
        }
        unset($this->subscribePending[$sessionId]);
    }

    /**
     * Keeps subscribeGen within maxSessionRoots, oldest row first. A row a late answer still compares
     * against is kept: its session has a subscribe in flight or a subscriber recorded.
     */
    private function pruneSubscribeGen(): void
    {
        foreach (\array_keys($this->subscribeGen) as $sessionId) {
            if (\count($this->subscribeGen) <= $this->maxSessionRoots) {
                break;
            }
            if (isset($this->subscribePending[$sessionId]) || ($this->subscribers[$sessionId] ?? []) !== []) {
                continue;
            }
            unset($this->subscribeGen[$sessionId]);
        }
    }

    /** What a failed forward reaches the caller as: an RpcError as it is, anything else as `workspace_failed`. */
    private function asRefusal(string $root, \Throwable $e): RpcError
    {
        return $e instanceof RpcError ? $e : RpcError::of(
            ErrorCode::Internal,
            \sprintf('the workspace host for %s failed: %s', $root, \substr($e->getMessage(), 0, 300)),
            'workspace_failed',
        );
    }

    /** The relay target of a wire client. */
    private function targetFor(Connection $connection): ConnectionTarget
    {
        return new ConnectionTarget($connection, $this->primary);
    }

    /** The root of $sessionId, marking the row most recently used. */
    private function touchSession(string $sessionId): ?string
    {
        $root = $this->sessionRoots[$sessionId] ?? null;
        if ($root !== null) {
            unset($this->sessionRoots[$sessionId]);
            $this->sessionRoots[$sessionId] = $root;
        }

        return $root;
    }

    /** Record $sessionId as $root's (most recently used), then enforce the cap. */
    private function bindSession(string $sessionId, string $root): void
    {
        unset($this->sessionRoots[$sessionId]);
        $this->sessionRoots[$sessionId] = $root;
        if (\count($this->sessionRoots) <= $this->maxSessionRoots) {
            return;
        }
        foreach ($this->sessionRoots as $id => $rowRoot) {
            if (\count($this->sessionRoots) <= $this->maxSessionRoots) {
                break;
            }
            if ((string) $id === $sessionId || ($this->subscribers[$id] ?? []) !== [] || isset($this->hosts[$rowRoot])) {
                continue;
            }
            unset($this->sessionRoots[$id]);
        }
    }

    /**
     * Note the sessions an answer names as $root's — those whose own row says
     * so. An answer alone proves nothing: the hosts share one database, and a
     * session the server's own process has open is that process's.
     */
    private function learn(string $root, string $method, mixed $result): void
    {
        if (!\in_array($method, self::LEARNS_SESSIONS, true) || !$result instanceof \stdClass) {
            return;
        }
        $hub = $this->primary->context()->hub();
        foreach ([$result, ...(\is_array($result->items ?? null) ? $result->items : [])] as $item) {
            if (!$item instanceof \stdClass || !\is_string($item->id ?? null) || $hub->isOpen($item->id)
                || !SessionDirectory::of(['cwd' => $item->cwd ?? null])->belongsTo($root)) {
                continue;
            }
            $this->bindSession($item->id, $root);
            $item->root = $root;
        }
    }

    // ── the gateway's own methods ──────────────────────────────────────

    private function own(Connection $connection, string|int|null $id, string $method, \stdClass $params): void
    {
        try {
            if ($method === 'workspace.list') {
                $this->send($connection, JsonRpc::result($id, ['items' => $this->workspaceList()]));

                return;
            }

            if ($method === 'workspace.recent') {
                $answer = $this->recentDirectories($connection, $params)->then(static fn (array $items): array => ['items' => $items]);
            } else {
                $browsed = $method === 'workspace.open' && ($params->browse ?? false) === true;
                $answer = $this->namedRoot($connection, $params->root ?? null, $browsed)->then(
                    fn (string $root): PromiseInterface|array => $method === 'workspace.open'
                        ? $this->openWorkspace($connection, $root)
                        : $this->closeWorkspace($root, ($params->force ?? false) === true),
                );
            }
        } catch (RpcError $e) {
            $this->refuse($connection, $id, $e);

            return;
        }
        $answer->then(
            function (array $result) use ($connection, $id): void {
                if ($connection->isOpen()) {
                    $this->send($connection, JsonRpc::result($id, $result));
                }
            },
            function (\Throwable $e) use ($connection, $id): void {
                if ($connection->isOpen()) {
                    $this->refuse($connection, $id, self::refusalOf($e));
                }
            },
        );
    }

    /** @return PromiseInterface<array<string, mixed>>|array<string, mixed> */
    private function openWorkspace(Connection $connection, string $root): PromiseInterface|array
    {
        if ($root === $this->primaryRoot) {
            return ['root' => $root, 'primary' => true, 'running' => true, 'pid' => \getmypid()];
        }
        if (!$connection->isOpen()) {
            throw RpcError::of(ErrorCode::Busy, 'the client left');
        }
        $this->useRoot($root, $this->targetFor($connection));

        return $this->hostFor($root)->then(
            static fn (WorkspaceHostClient $host): array => ['root' => $root, 'primary' => false, 'running' => true, 'pid' => $host->pid()],
        );
    }

    /**
     * @return PromiseInterface<array{closed: bool}>|array{closed: bool}
     *
     * @throws RpcError
     */
    private function closeWorkspace(string $root, bool $force): PromiseInterface|array
    {
        if ($root === $this->primaryRoot) {
            throw RpcError::of(ErrorCode::Forbidden, 'the server\'s own root closes with the server', 'primary_root');
        }
        $host = $this->hosts[$root] ?? null;
        if ($host === null) {
            return ['closed' => false];
        }
        if ($force) {
            $this->retire($root, 'closed by a client');

            return ['closed' => true];
        }

        return $host->rpc()->call('server.health')->then(function (array $health) use ($root): array {
            if ((int) ($health['turnsRunning'] ?? 0) > 0) {
                throw RpcError::of(ErrorCode::Busy, 'a turn is running in that workspace; cancel it or close with force', 'turn_running');
            }
            $this->retire($root, 'closed by a client');

            return ['closed' => true];
        });
    }

    /** @return list<array<string, mixed>> */
    private function workspaceList(): array
    {
        $items = [['root' => $this->primaryRoot, 'primary' => true, 'running' => true, 'pid' => \getmypid()]];
        foreach ($this->hosts as $root => $host) {
            $items[] = ['root' => $root, 'primary' => false, 'running' => $host->isRunning(), 'pid' => $host->pid()];
        }

        return $items;
    }

    /**
     * @return PromiseInterface<list<array<string, mixed>>>
     *
     * @throws RpcError when $connection may not browse directories
     */
    private function recentDirectories(Connection $connection, \stdClass $params): PromiseInterface
    {
        $browseRoot = DirBrowseAccess::root($this->config, $connection);
        $limit = Params::of(\get_object_vars($params))->int('limit', RecentDirectories::DEFAULT_LIMIT, 1, RecentDirectories::MAX_LIMIT);
        $used = $this->primary->context()->hub()->workspace()->sessionStore?->usedDirectories() ?? [];

        return RecentDirectories::of($used, $browseRoot, [$this->primaryRoot => true, ...\array_map(static fn (): bool => false, $this->hosts)], $limit, $connection->id());
    }

    // ── hosts ───────────────────────────────────────────────────────────

    /** @return PromiseInterface<WorkspaceHostClient> */
    private function hostFor(string $root): PromiseInterface
    {
        if (isset($this->hosts[$root])) {
            return \React\Promise\resolve($this->hosts[$root]);
        }
        if (isset($this->starting[$root])) {
            return $this->starting[$root];
        }
        if ($this->stopped) {
            return \React\Promise\reject(RpcError::of(ErrorCode::Busy, 'the server is shutting down', 'draining'));
        }
        $room = \count($this->hosts) + \count($this->starting) < $this->maxHosts ? \React\Promise\resolve(null) : $this->makeRoom();

        $promise = $room->then(function () use ($root): PromiseInterface {
            if ($this->stopped) {
                throw RpcError::of(ErrorCode::Busy, 'the server is shutting down', 'draining');
            }

            return WorkspaceHostClient::start($root, $this->config, $this->runDir, $this->version, $this->loop, $this->childEnv);
        })->then(
            function (WorkspaceHostClient $host) use ($root): WorkspaceHostClient {
                unset($this->starting[$root]);
                if ($this->stopped) {
                    $host->stop('the server is shutting down');

                    throw RpcError::of(ErrorCode::Busy, 'the server is shutting down', 'draining');
                }
                $this->hosts[$root] = $host;
                $host->rpc()->onEvent(function (array $envelope, string $payload) use ($root): void {
                    $this->relay($root, $envelope, $payload);
                });
                $host->onExit(function () use ($root, $host): void {
                    $this->lost($root, $host);
                });

                return $host;
            },
            function (\Throwable $e) use ($root): never {
                unset($this->starting[$root]);

                throw $e;
            },
        );
        // A refusal that is there at once has nothing left to start.
        $settled = false;
        $promise->then(null, static function () use (&$settled): void {
            $settled = true;
        });
        if (!$settled && !isset($this->hosts[$root])) {
            $this->starting[$root] = $promise;
        }

        return $promise;
    }

    /**
     * Stop the longest-idle host that is at rest, so that another can start.
     * Reading an old session starts its directory's host, so a full house is
     * mostly hosts somebody looked into once.
     *
     * @param array<string, true> $passed the roots already found to be working
     *
     * @return PromiseInterface<null> rejects with too_many_workspaces when every host is needed
     */
    private function makeRoom(array $passed = []): PromiseInterface
    {
        if ($passed !== [] && \count($this->hosts) + \count($this->starting) <= $this->maxHosts) {
            // One left by itself while another was asked; the host this is for counts as starting.
            return \React\Promise\resolve(null);
        }
        $longest = null;
        foreach ($this->hosts as $root => $host) {
            if (!isset($passed[$root]) && !isset($this->leaving[$root]) && !$this->isInUse($root)
                && ($longest === null || $host->idleSeconds() > $this->hosts[$longest]->idleSeconds())) {
                $longest = $root;
            }
        }
        if ($longest === null) {
            return \React\Promise\reject(RpcError::of(ErrorCode::Busy, \sprintf('%d workspaces are already open; close one first', $this->maxHosts), 'too_many_workspaces', ['limit' => $this->maxHosts]));
        }

        // Taken, so that two directories opened together do not both count on the room it leaves.
        $this->leaving[$longest] = true;

        return $this->atRest($longest)->then(function (bool $atRest) use ($longest, $passed): ?PromiseInterface {
            unset($this->leaving[$longest]);
            if (!$atRest) {
                return $this->makeRoom([...$passed, $longest => true]);
            }
            $this->retire($longest, 'made room for another workspace');

            return null;
        });
    }

    /** Whether a client follows one of $root's sessions or waits on an answer from its host. */
    private function isInUse(string $root): bool
    {
        if (($this->inFlight[$root] ?? 0) > 0) {
            return true;
        }
        foreach ($this->subscribers as $sessionId => $followers) {
            if ($followers !== [] && ($this->sessionRoots[$sessionId] ?? null) === $root) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether stopping $root's host would end nothing and be noticed by
     * nobody. One that does not say is taken to be working.
     *
     * @return PromiseInterface<bool>
     */
    private function atRest(string $root): PromiseInterface
    {
        $host = $this->hosts[$root];

        return $host->rpc()->callPreserving('server.health', new \stdClass(), self::HEALTH_DEADLINE_SECONDS, $this->loop)->then(
            // Asked again after the answer: a client may have come meanwhile.
            fn (mixed $health): bool => $health instanceof \stdClass
                && ($health->turnsRunning ?? null) === 0
                && ($health->backgroundRunning ?? null) === 0
                && ($this->hosts[$root] ?? null) === $host
                && !$this->isInUse($root),
            static fn (): bool => false,
        );
    }

    /** One event from $root's host, to the clients following it. */
    private function relay(string $root, array $envelope, string $payload): void
    {
        $sessionId = \is_string($envelope['sessionId'] ?? null) ? $envelope['sessionId'] : null;
        if ($sessionId !== null) {
            $this->bindSession($sessionId, $root);
        } elseif (\in_array($envelope['type'] ?? null, [EventType::SESSION_CREATED, EventType::SESSION_UPDATED], true)
            && \is_string($envelope['data']['id'] ?? null)) {
            // Any host can rename or archive any session of the store, so the
            // row says whose it is, not the host that announced the change.
            $directory = SessionDirectory::of($envelope['data']);
            if ($directory->belongsTo($root)) {
                $this->bindSession($envelope['data']['id'], $root);
            }
        }

        $notification = \json_decode($payload, false, JsonRpc::MAX_DEPTH);
        if (!$notification instanceof \stdClass || !($notification->params ?? null) instanceof \stdClass) {
            return;
        }
        $notification->params->root = $root;
        $text = (string) \json_encode($notification, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_INVALID_UTF8_SUBSTITUTE);
        $message = \json_decode($text, true, JsonRpc::MAX_DEPTH);
        $message = \is_array($message) ? $message : null;

        // The same event for each kind of target that may not read all of it, made when one is there to hear it.
        $seen = [];
        $targets = $sessionId === null ? ($this->rootClients[$root] ?? []) : ($this->subscribers[$sessionId] ?? []);
        $durable = ($envelope['durable'] ?? false) === true;
        $seq = $durable && \is_int($envelope['seq'] ?? null) ? $envelope['seq'] : null;
        // Live-only: sheddable under overflow, deltas of one part coalesce.
        $ephemeral = $message !== null && $seq === null && !$durable;
        $coalesceKey = $ephemeral && \in_array($envelope['type'] ?? null, [SessionEvent::ASSISTANT_DELTA, SessionEvent::REASONING_DELTA], true)
            ? $sessionId . '|' . $envelope['type'] . '|' . ($envelope['turnId'] ?? '')
            : null;
        foreach ($targets as $targetId => $target) {
            if (!$target->accepts($sessionId)) {
                continue;
            }
            if ($seq !== null && $sessionId !== null) {
                if ($seq <= ($this->cursors[$targetId][$sessionId] ?? 0)) {
                    continue;
                }
                $this->cursors[$targetId][$sessionId] = $seq;
            }
            if (!$target->isOpen()) {
                continue;
            }
            // A pinned viewer hears only its pinned sessions: a root-wide
            // (server-scope) event of a workspace is not its to see.
            $sight = $target->sight();
            if ($sessionId === null && $sight->isPinned()) {
                continue;
            }
            [$itsText, $itsMessage] = $sight->isWhole() ? [$text, $message] : $seen[$sight->key()] ??= self::seenBy($sight, $root, $text);
            $target->deliver($itsMessage, $itsText, $coalesceKey, $ephemeral, $seq, $sessionId);
        }
    }

    /**
     * The notification $text as a client of $sight may read it.
     *
     * @return array{string, array<string, mixed>|null} its encoded form, and that decoded
     */
    private static function seenBy(ClientSight $sight, string $root, string $text): array
    {
        $notification = \json_decode($text, false, JsonRpc::MAX_DEPTH);
        $params = $notification instanceof \stdClass ? ($notification->params ?? null) : null;
        if (!$params instanceof \stdClass) {
            return ['', null];
        }
        if (!$sight->readsDirectories()) {
            unset($params->root);
        }
        $params->data = (object) $sight->eventData(\is_string($params->type ?? null) ? $params->type : '', (array) ($params->data ?? []), $root);
        $seen = (string) \json_encode($notification, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_INVALID_UTF8_SUBSTITUTE);
        $message = \json_decode($seen, true, JsonRpc::MAX_DEPTH);

        return [$seen, \is_array($message) ? $message : null];
    }

    /**
     * Every gateway-emitted frame goes through the connection's {@see Outbox}
     * (the primary dispatcher's, so order is shared with its own frames and the
     * byte ceiling covers both) - never straight onto the socket.
     */
    private function send(Connection $connection, string $text): void
    {
        // Unregistered means closed: nothing queues for a gone peer.
        $this->outbox($connection)?->push($text);
    }

    /**
     * The one way a refusal made here leaves, as this client may read it: a
     * viewer is told no directory in an error either.
     *
     * @param string|null $root the directory it is about
     */
    private function refuse(Connection $connection, string|int|null $id, RpcError $refusal, ?string $root = null): void
    {
        $this->send($connection, JsonRpc::error($id, ClientSight::ofConnection($connection)->refusal($refusal, $root)->toLibrary()));
    }

    private function outbox(Connection $connection): ?Outbox
    {
        return $this->primary->outboxFor($connection);
    }

    /**
     * $root's host is gone: forget it, and tell every client following one
     * of its sessions to resubscribe — which starts a fresh host.
     *
     * The notice carries `action: host-lost`, not the queue overflow's
     * `resubscribe`: the recovery is the same and the reason is not. Nothing
     * fell behind here — `dropped` is truthfully 0 — the feed's source died,
     * and a client that cannot tell the two apart apologises for a drop this
     * tab never caused (ccweb-parity-009).
     */
    private function lost(string $root, WorkspaceHostClient $host): void
    {
        if (($this->hosts[$root] ?? null) !== $host) {
            return;
        }
        unset($this->hosts[$root]);
        foreach ($this->sessionRoots as $sessionId => $sessionRoot) {
            if ($sessionRoot !== $root || !isset($this->subscribers[$sessionId])) {
                continue;
            }
            $text = JsonRpc::encode(EventEnvelope::server(EventType::SERVER_OVERFLOW, [
                // PHP casts all-decimal session ids to int array keys; the
                // wire contract is the string the client subscribed with.
                'sessionId' => (string) $sessionId,
                'dropped' => 0,
                'action' => 'host-lost',
            ])->notification());
            // The wire text carries no root here (unchanged); an in-process target's copy names it, as a relayed event does.
            $message = \json_decode($text, true, JsonRpc::MAX_DEPTH);
            if (\is_array($message) && \is_array($message['params'] ?? null)) {
                $message['params']['root'] = $root;
            }
            foreach ($this->subscribers[$sessionId] as $target) {
                if ($target->isOpen()) {
                    $target->deliver(\is_array($message) ? $message : null, $text, null, false, null, (string) $sessionId);
                }
                $target->unfollowed((string) $sessionId);
            }
            unset($this->subscribers[$sessionId]);
        }
    }

    /** Stop $root's host on purpose; its followers hear what a crash would tell them. */
    private function retire(string $root, string $reason): void
    {
        $host = $this->hosts[$root] ?? null;
        if ($host !== null) {
            $host->stop($reason, $this->loop);
            $this->lost($root, $host);
        }
    }

    private function dropSubscriber(string $sessionId, string $connectionId): void
    {
        unset($this->subscribers[$sessionId][$connectionId]);
        if (($this->subscribers[$sessionId] ?? []) !== []) {
            return;
        }
        unset($this->subscribers[$sessionId]);
        $root = $this->sessionRoots[$sessionId] ?? null;
        $host = $root === null ? null : ($this->hosts[$root] ?? null);
        $host?->rpc()->call('session.unsubscribe', ['sessionId' => $sessionId])->then(null, static function (): void {
        });
    }

    /** Stop the hosts nobody has used for a while that are at rest. */
    private function recycleIdle(): void
    {
        foreach ($this->hosts as $root => $host) {
            if ($host->idleSeconds() < self::IDLE_RECYCLE_SECONDS || $this->isInUse($root)) {
                continue;
            }
            $this->atRest($root)->then(function (bool $atRest) use ($root, $host): void {
                if ($atRest && $host->idleSeconds() >= self::IDLE_RECYCLE_SECONDS) {
                    $this->retire($root, 'idle');
                }
            });
        }
    }
}
