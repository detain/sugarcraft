<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Server\Support;

use React\EventLoop\Loop;
use React\Promise\PromiseInterface;
use SugarCraft\Code\Agents\AgentManager;
use SugarCraft\Code\Agents\Live\AgentLiveRegistry;
use SugarCraft\Code\Config\Settings\SettingsWriter;
use SugarCraft\Code\Host\EventLog;
use SugarCraft\Code\Host\SessionHub;
use SugarCraft\Code\Host\TranscriptStore;
use SugarCraft\Code\Host\TurnController;
use SugarCraft\Code\Host\TurnRunner;
use SugarCraft\Code\Host\WorkspaceContext;
use SugarCraft\Code\Memory\MemoryStore;
use SugarCraft\Code\Permissions\PermissionGate;
use SugarCraft\Code\Protocol\Dispatcher;
use SugarCraft\Code\Protocol\ServerContext;
use SugarCraft\Code\Server\ServerConfig;
use SugarCraft\Code\Session\EnhancedSessionStore;
use SugarCraft\Code\Server\Auth\ViewerTokens;
use SugarCraft\Code\Background\BackgroundSupervisor;
use SugarCraft\Code\Background\ScheduleRegistry;
use SugarCraft\Code\Workflows\WorkflowEngineInterface;

/**
 * A `candy-code.v1` server without a socket: a workspace over a temporary
 * session database and a {@see ScriptedTurnBackend}, the hub over it, and the
 * {@see Dispatcher} a {@see WireClient} talks to. Built the way
 * `Cli\Serve::protocol()` builds the real one, minus the launch's config
 * reading. {@see tearDown()} stops the dispatcher's timers, releases every
 * session lock and removes the directory. {@see ProtocolFixtureGuard} removes
 * what a test left standing, and names a test that passed and did.
 */
final class ProtocolFixture
{
    /** @var array<string, array{0: int, 1: \WeakReference<self>}> directory => the process that made it, and the fixture */
    private static array $standing = [];

    public readonly string $dir;

    /** The project root the workspace serves (a directory inside {@see $dir}). */
    public readonly string $root;

    public readonly EnhancedSessionStore $store;

    public readonly ScriptedTurnBackend $backend;

    public readonly SessionHub $hub;

    public readonly ServerContext $context;

    public readonly Dispatcher $dispatcher;

    private function __construct(?ServerConfig $config, int $retain, ?BackgroundSupervisor $supervisor, ?WorkflowEngineInterface $workflows, ?MemoryStore $memoryStore, ?\Closure $log, ?AgentManager $agentManager, ?PermissionGate $permissionGate, ?\Closure $clock, ?ViewerTokens $viewerTokens = null, ?\React\EventLoop\LoopInterface $loop = null, string $database = 'session.db', ?ScheduleRegistry $schedules = null, ?\Closure $arrange = null)
    {
        $this->dir = \sys_get_temp_dir() . '/crush-protocol-' . \bin2hex(\random_bytes(6));
        $this->root = $this->dir . '/project';
        \mkdir($this->root, 0o700, true);
        self::$standing[$this->dir] = [(int) \getmypid(), \WeakReference::create($this)];
        if (!\is_dir(\dirname($this->dir . '/' . $database))) {
            \mkdir(\dirname($this->dir . '/' . $database), 0o700, true);
        }
        $this->store = new EnhancedSessionStore($this->dir . '/' . $database);
        $this->backend = new ScriptedTurnBackend();

        $transcripts = TranscriptStore::new($this->store, null, EventLog::new($this->store, $retain));
        $workspace = WorkspaceContext::new(root: $this->root, sessionStore: $this->store, backend: $this->backend, agentManager: $agentManager, workflowEngine: $workflows, backgroundSupervisor: $supervisor, memoryStore: $memoryStore, permissionGate: $permissionGate)
            ->withService(AgentLiveRegistry::class, AgentLiveRegistry::new())
            ->withService(TurnRunner::class, TurnRunner::new())
            ->withService(TurnController::class, TurnController::new())
            ->withService(TranscriptStore::class, $transcripts)
            ->withService(EventLog::class, $transcripts->events() ?? EventLog::new($this->store))
            ->withService(SettingsWriter::class, SettingsWriter::new(
                $this->dir . '/config.json',
                function (array $set, array $unset): void {
                    $path = $this->dir . '/config.json';
                    $current = \is_file($path) ? (array) \json_decode((string) \file_get_contents($path), true) : [];
                    $next = SettingsWriter::patched($current, $set, $unset);
                    \file_put_contents($path, (string) \json_encode($next === [] ? new \stdClass() : $next));
                },
            ));

        // The G4-G addendum seam: with a store present the fixture workspace
        // answers the token.* handler locator lookup exactly like Serve::protocol()
        // wires the real one; without it the handlers refuse tokens_unavailable.
        $workspace = $viewerTokens === null ? $workspace : $workspace->withService(ViewerTokens::class, $viewerTokens);

        $workspace = $schedules === null ? $workspace : $workspace->withService(ScheduleRegistry::class, $schedules);

        $workspace = $arrange === null ? $workspace : $arrange($workspace, $this->root);

        $config ??= ServerConfig::new($this->dir);
        $this->hub = SessionHub::new($workspace, $config->maxOpenSessions);
        $this->context = ServerContext::new($this->hub, $config->withRoot($this->root), 'test', $loop ?? Loop::get(), clock: $clock, log: $log);
        $this->dispatcher = Dispatcher::new($this->context);
    }

    /**
     * @param int $retain events kept per session (EventLog retention)
     * @param BackgroundSupervisor|null $supervisor the workspace's `/bg` supervisor; none by default
     * @param WorkflowEngineInterface|null $workflows the workspace's `/workflow` engine; none by default
     * @param MemoryStore|null $memoryStore the workspace's HOME memory store; none by default,
     *        which makes `memory.*` answer `memory_unavailable` (ISS-020 lanes inject one)
     * @param (\Closure(string): void)|null $log the server's log sink, exactly the one
     *        `Cli\Serve` wires the real dispatcher to; null keeps every swallowed
     *        failure silent (the shape every existing fixture runs, ISS-057)
     * @param AgentManager|null $agentManager the workspace's agent roster; none by
     *        default, which leaves `agents.list` an empty array
     * @param PermissionGate|null $permissionGate the workspace's permission gate;
     *        none by default, which leaves `permission.rules` an empty rule list
     * @param (\Closure(): float)|null $clock the server's clock, exactly the seam
     *        `ServerContext::new()` offers; null keeps wall time (a scripted clock
     *        lets meter tests move time without sleeping — CWPD-1)
     * @param ViewerTokens|null $viewerTokens the workspace's viewer-token store;
     *        none by default, which makes `token.*` answer `tokens_unavailable`
     *        (the G4-G addendum pins inject one)
     * @param \React\EventLoop\LoopInterface|null $loop the server context's loop; null is the
     *        shared one (the S-O04 pins hand in a {@see FaultableLoop})
     * @param string $database the session database, inside {@see $dir}: a workspace host whose HOME
     *        holds it as `.candy-code/session.db` shares it, as every process of one user does
     * @param ScheduleRegistry|null $schedules the workspace's schedules; none by default,
     *        which leaves `schedules.list` an empty list
     * @param (\Closure(WorkspaceContext, string): WorkspaceContext)|null $arrange the last word on
     *        the workspace, given it and its root, for what the parameters above do not cover
     */
    public static function new(?ServerConfig $config = null, int $retain = EventLog::DEFAULT_RETAIN, ?BackgroundSupervisor $supervisor = null, ?WorkflowEngineInterface $workflows = null, ?MemoryStore $memoryStore = null, ?\Closure $log = null, ?AgentManager $agentManager = null, ?PermissionGate $permissionGate = null, ?\Closure $clock = null, ?ViewerTokens $viewerTokens = null, ?\React\EventLoop\LoopInterface $loop = null, string $database = 'session.db', ?ScheduleRegistry $schedules = null, ?\Closure $arrange = null): self
    {
        return new self($config, $retain, $supervisor, $workflows, $memoryStore, $log, $agentManager, $permissionGate, $clock, $viewerTokens, $loop, $database, $schedules, $arrange);
    }

    /** A client that has said hello. */
    public function client(string $id = 'c1'): WireClient
    {
        // A deferred answer (a `bg.spawn` launch) waits on the background poll,
        // which is what advances the supervisor's loop-driven handshake.
        $client = WireClient::open($this->dispatcher, $id)->withTick(
            fn () => $this->context->background()?->poll(),
        );
        $client->hello();

        return $client;
    }

    /** A new session, opened; returns its id. */
    public function session(WireClient $client, array $params = []): string
    {
        return (string) $client->call('session.create', $params)['id'];
    }

    /**
     * Run the loop for $seconds: future ticks (subscribe catch-up, replay
     * pages) and the dispatcher's host tick get their turn.
     */
    public function run(float $seconds = 0.02): void
    {
        $timer = Loop::addTimer($seconds, static fn () => Loop::stop());
        Loop::run();
        Loop::cancelTimer($timer);
    }

    /**
     * Run the loop until $promise settles (or $timeout passes) and return its
     * value or its rejection. The default only ends a wait that would never
     * end: an answer from a forked child takes seconds on a loaded host.
     */
    public function await(PromiseInterface $promise, float $timeout = 30.0): mixed
    {
        $done = false;
        $result = null;
        $promise->then(
            static function (mixed $value) use (&$done, &$result): void {
                $done = true;
                $result = $value;
                Loop::stop();
            },
            static function (\Throwable $error) use (&$done, &$result): void {
                $done = true;
                $result = $error;
                Loop::stop();
            },
        );
        if (!$done) {
            $timer = Loop::addTimer($timeout, static fn () => Loop::stop());
            Loop::run();
            Loop::cancelTimer($timer);
        }

        return $done ? $result : new \RuntimeException('nothing answered within ' . $timeout . ' s');
    }

    public function tearDown(): void
    {
        $this->dispatcher->stop('test over');
        $this->hub->closeAll();
        // Let the stop's future ticks run, and hand the shared loop back empty.
        $this->run(0.001);
        self::removeTree($this->dir);
        unset(self::$standing[$this->dir]);
    }

    /**
     * Tear down every fixture of this process that still stands. A forked
     * child inherits the list, but the directories are its parent's.
     *
     * @return list<string> the directories that were still there
     */
    public static function tearDownStanding(): array
    {
        $left = [];
        foreach (self::$standing as $dir => [$maker, $fixture]) {
            if ($maker !== \getmypid()) {
                continue;
            }
            $left[] = $dir;
            try {
                $fixture->get()?->tearDown();
            } finally {
                self::removeTree($dir);
                unset(self::$standing[$dir]);
            }
        }

        return $left;
    }

    public static function removeTree(string $path): void
    {
        if ($path === '' || (!\file_exists($path) && !\is_link($path))) {
            return;
        }
        if (\is_dir($path) && !\is_link($path)) {
            foreach (\scandir($path) ?: [] as $entry) {
                if ($entry !== '.' && $entry !== '..') {
                    self::removeTree($path . '/' . $entry);
                }
            }
            @\rmdir($path);

            return;
        }
        @\unlink($path);
    }
}
