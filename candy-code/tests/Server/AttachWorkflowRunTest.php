<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Server;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use React\EventLoop\Loop;
use React\Promise\PromiseInterface;
use SugarCraft\Code\Agents\AgentWorkerPool;
use SugarCraft\Code\Agents\EngineExecutor;
use SugarCraft\Code\App\ToolEventPumpMsg;
use SugarCraft\Code\Backend\EngineBackend;
use SugarCraft\Code\Backend\RemoteBackend;
use SugarCraft\Code\Chat;
use SugarCraft\Code\Cli\Attach;
use SugarCraft\Code\Hooks\BuiltIn\PermissionGateHook;
use SugarCraft\Code\Hooks\HookManager;
use SugarCraft\Code\Hooks\HookRegistry;
use SugarCraft\Code\Host\EventLog;
use SugarCraft\Code\Host\RemoteSessionHost;
use SugarCraft\Code\Host\SessionHost;
use SugarCraft\Code\Host\SessionHub;
use SugarCraft\Code\Host\TranscriptStore;
use SugarCraft\Code\Host\TurnRunner;
use SugarCraft\Code\Host\WorkspaceContext;
use SugarCraft\Code\Message;
use SugarCraft\Code\Permissions\PermissionGate;
use SugarCraft\Code\Permissions\PermissionMode;
use SugarCraft\Code\Permissions\PermissionReply;
use SugarCraft\Code\Protocol\Dispatcher;
use SugarCraft\Code\Protocol\ServerContext;
use SugarCraft\Code\Providers\CompleteRequest;
use SugarCraft\Code\Providers\CompleteResponse;
use SugarCraft\Code\Server\Auth\AuthContext;
use SugarCraft\Code\Server\Auth\TokenStore;
use SugarCraft\Code\Server\Http\StaticFiles;
use SugarCraft\Code\Server\Server;
use SugarCraft\Code\Server\ServerConfig;
use SugarCraft\Code\Session\EnhancedSessionStore;
use SugarCraft\Code\Support\ProcessContainment;
use SugarCraft\Code\Tests\Server\Support\ProtocolFixture;
use SugarCraft\Code\Tests\Server\Support\TcpRelay;
use SugarCraft\Code\Tests\Support\HomeSandboxTrait;
use SugarCraft\Code\Tests\Support\ScriptedProvider;
use SugarCraft\Code\Tools\Tool;
use SugarCraft\Code\Tools\ToolCall;
use SugarCraft\Code\Tools\ToolResult;
use SugarCraft\Code\Workflows\WorkflowEngine;
use SugarCraft\Code\Workflows\WorkflowRegistry;
use SugarCraft\Core\AsyncCmd;
use SugarCraft\Core\BatchMsg;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;

/**
 * `/workflow run --wait` typed in an attached window: the run holds the
 * window as it does a terminal of its own, its agents' questions are put
 * there, Escape stops it, and its report ends it. Over real sockets, with a
 * real run on the server.
 */
final class AttachWorkflowRunTest extends TestCase
{
    use HomeSandboxTrait;

    private const TOKEN = 'cdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcd';

    private string $dir;

    private Server $server;

    private Dispatcher $dispatcher;

    private SessionHub $hub;

    private TcpRelay $line;

    private RemoteSessionHost $host;

    private Chat $chat;

    /** @var list<object> what the window's commands answered, not yet given to it */
    private array $inbox = [];

    protected function setUp(): void
    {
        if (!\function_exists('pcntl_fork')) {
            self::markTestSkipped('needs pcntl_fork()');
        }
        $this->dir = \sys_get_temp_dir() . '/cc_attach_run_' . \bin2hex(\random_bytes(6));
        \mkdir($this->dir . '/project', 0o700, true);
        \mkdir($this->dir . '/workflows', 0o700, true);
        $this->useHomeSandbox($this->dir . '/home');
        $this->stages("  - {name: build, prompt: ask build}\n  - {name: check, prompt: ask check}\n");
    }

    protected function tearDown(): void
    {
        if (isset($this->host)) {
            $this->host->close();
        }
        if (isset($this->line)) {
            $this->line->close();
        }
        if (isset($this->server)) {
            $this->server->stop();
            $this->dispatcher->stop('test over');
            $this->hub->closeAll();
            // On a busy host an agent of a cancelled run may still be in the
            // grace before its kill, which has a timer on this loop.
            $kills = new \ReflectionProperty(ProcessContainment::class, 'pendingTreeKills');
            do {
                Loop::addTimer(0.005, static fn () => Loop::stop());
                Loop::run();
            } while ($kills->getValue() !== []);
        }
        $this->restoreHomeSandbox();
        ProtocolFixture::removeTree($this->dir);
    }

    public function testTheQuestionsOfTheRunAreAskedHereAndItsReportEndsIt(): void
    {
        $this->attach();
        $this->type('/workflow run --wait ship');
        foreach (['build', 'check'] as $stage) {
            $this->until(fn (): bool => $this->chat->pendingPermission()?->toolCall->arguments['path'] === $stage);
            self::assertTrue($this->chat->inFlight);
            self::assertTrue($this->chat->commandHoldsTurn(), 'it is a run and no turn of the model');
            $this->press(new KeyMsg(KeyType::Char, 'y'));
        }
        $this->until(fn (): bool => !$this->chat->inFlight);

        self::assertSame(['build', 'check'], $this->touched());
        $rows = $this->rows();
        self::assertStringContainsString("Workflow 'ship' completed", $rows);
        self::assertSame(1, \substr_count($rows, "Workflow 'ship' completed"), $rows);
        self::assertSame(1, \substr_count($rows, '/workflow run --wait ship'), $rows);
    }

    public function testRejectAndStopStartsOnlyTheClosingStagesWhichAskAsUsual(): void
    {
        $this->attach();
        $this->stages("  - {name: build, prompt: ask build}\n  - {name: check, prompt: ask check}\n  - {name: end, always: true, type: parallel, agents: [{name: l, prompt: ask log}, {name: t, prompt: ask tidy}]}\n");
        $this->type('/workflow run --wait ship');
        $this->until(fn (): bool => $this->chat->pendingPermission() !== null);
        $this->press(new KeyMsg(KeyType::Char, 'x'));
        $asked = [];
        $this->until(function () use (&$asked): bool {
            $path = $this->chat->pendingPermission()?->toolCall->arguments['path'];
            if (\in_array($path, ['log', 'tidy'], true) && !\in_array($path, $asked, true)) {
                $asked[] = $path;
                // `n` refuses this call alone.
                $this->press(new KeyMsg(KeyType::Char, $path === 'log' ? 'n' : 'y'));
            }

            return !$this->chat->inFlight;
        });

        \sort($asked);
        self::assertSame(['log', 'tidy'], $asked);
        self::assertSame(['tidy'], $this->touched());
        self::assertStringContainsString("Workflow 'ship' cancelled", $this->rows());
    }

    public function testACancelTakesItsQuestionAwayAndTheReportFollows(): void
    {
        $this->attach();
        $this->type('/workflow run --wait ship');
        $this->until(fn (): bool => $this->chat->pendingPermission() !== null);
        $this->press(new KeyMsg(KeyType::Char, 'c', ctrl: true));
        self::assertFalse($this->chat->inFlight);
        $this->until(fn (): bool => \str_contains($this->rows(), "Workflow 'ship' cancelled"));

        self::assertNull($this->chat->pendingPermission());
        self::assertSame([], $this->touched());
    }

    /** Nobody sits before a run that was cancelled, so its closing stages are refused what they ask, as those of a run in this process. */
    public function testAfterACancelAClosingStageDoesNotHoldTheSession(): void
    {
        $this->attach();
        $this->stages("  - {name: build, prompt: ask build}\n  - {name: end, always: true, prompt: ask log}\n");
        $this->type('/workflow run --wait ship');
        $this->until(fn (): bool => $this->chat->pendingPermission() !== null);
        $this->press(new KeyMsg(KeyType::Char, 'c', ctrl: true));
        $this->until(fn (): bool => \str_contains($this->rows(), "Workflow 'ship' cancelled"));
        self::assertNull($this->chat->pendingPermission());
        self::assertSame([], $this->touched());

        $this->type('ask next');
        $this->until(fn (): bool => $this->chat->pendingPermission()?->toolCall->arguments['path'] === 'next');
        $this->press(new KeyMsg(KeyType::Char, 'y'));
        $this->until(fn (): bool => !$this->chat->inFlight);
        self::assertSame(['next'], $this->touched());
    }

    public function testARunQueuedBehindItIsNotTakenForIt(): void
    {
        $this->attach();
        $this->stages("  - {name: build, prompt: ask build}\n");
        $this->type('/workflow run --wait ship');
        $this->until(fn (): bool => $this->chat->pendingPermission() !== null);
        $queued = null;
        $this->host->call('session.send', ['sessionId' => (string) $this->host->sessionId(), 'text' => '/workflow run --wait ship'])
            ->then(static function (array $answer) use (&$queued): void {
                $queued = $answer;
            });
        $this->until(static function () use (&$queued): bool {
            return $queued !== null;
        });
        $this->press(new KeyMsg(KeyType::Char, 'y'));
        $this->until(fn (): bool => !$this->chat->inFlight);

        self::assertStringContainsString("Workflow 'ship' completed", $this->rows());
        self::assertNull($this->chat->pendingPermission());
        self::assertSame(['build'], $this->touched());

        // Nothing of it goes on after the test.
        $ended = false;
        $this->host->onEvent(static function (array $event) use (&$ended): void {
            $ended = $ended || ($event['type'] === 'message.created' && \str_contains($event['data']['content'], "Workflow 'ship' cancelled"));
        });
        $this->host->cancel(null);
        $this->until(static function () use (&$ended): bool {
            return $ended;
        });
    }

    public function testTheRunIsStillFollowedAfterTheLineWasCut(): void
    {
        $this->attach();
        $this->type('/workflow run --wait ship');
        $this->until(fn (): bool => $this->chat->pendingPermission() !== null);
        $this->line->cut();
        $this->until(fn (): bool => $this->host->isReconnecting());
        $this->line->restore();
        $this->until(fn (): bool => !$this->host->isReconnecting());
        self::assertTrue($this->chat->inFlight);
        foreach (['build', 'check'] as $stage) {
            $this->until(fn (): bool => $this->chat->pendingPermission()?->toolCall->arguments['path'] === $stage);
            $this->press(new KeyMsg(KeyType::Char, 'y'));
        }
        $this->until(fn (): bool => !$this->chat->inFlight);

        self::assertSame(['build', 'check'], $this->touched());
    }

    /** @return iterable<string, array{0: int}> how many events the server keeps for a client that comes back */
    public static function eventsKept(): iterable
    {
        yield 'all of them' => [EventLog::DEFAULT_RETAIN];
        yield 'too few, so the client gets the transcript' => [1];
    }

    #[DataProvider('eventsKept')]
    public function testARunThatEndsWhileTheLineIsCutEndsHereWithItsReport(int $kept): void
    {
        $this->attach($kept);
        $this->type('/workflow run --wait ship');
        $this->until(fn (): bool => $this->chat->pendingPermission() !== null);
        $this->line->cut();
        /** @var SessionHost $served */
        $served = $this->hub->get((string) $this->host->sessionId());
        $this->until(static function () use ($served): bool {
            foreach ($served->pendingAsks() as $ask) {
                $served->answer($ask->askId, PermissionReply::Once, byUser: true);
            }

            return !$served->isBusy();
        });
        self::assertTrue($this->chat->inFlight);
        $this->line->restore();
        $this->until(fn (): bool => !$this->chat->inFlight);

        self::assertNull($this->chat->pendingPermission());
        self::assertSame(1, \substr_count($this->rows(), "Workflow 'ship' completed"), $this->rows());
    }

    private function attach(int $retain = EventLog::DEFAULT_RETAIN): void
    {
        $config = ServerConfig::new($this->dir)->withPort(0)->withRoot($this->dir . '/project');
        $context = ServerContext::new($this->hub = SessionHub::new($this->workspace($retain), 8), $config, 'test', Loop::get());
        $this->server = Server::new(
            $config,
            AuthContext::new(TokenStore::new($this->dir)->withOverride(self::TOKEN)),
            StaticFiles::new(null),
            $this->dispatcher = Dispatcher::new($context),
            Loop::get(),
        );
        $this->server->start();
        $this->line = new TcpRelay((int) $this->server->port());
        $this->host = $this->attached();
        $this->chat = (new Chat(history: [Message::user('hello'), Message::assistant('hi')], backend: RemoteBackend::new($this->host)))->withSize(100, 30);
        $this->until(fn (): bool => ($this->host->serverCommands()['workflow'] ?? null) === 'server');
    }

    private function stages(string $stages): void
    {
        \file_put_contents($this->dir . '/workflows/ship.yaml', "name: ship\nstages:\n{$stages}");
    }

    private function workspace(int $retain): WorkspaceContext
    {
        $store = new EnhancedSessionStore($this->dir . '/session.db');
        $events = EventLog::new($store, $retain);
        $answer = static function (CompleteRequest $request): CompleteResponse {
            $name = '';
            $results = 0;
            foreach ($request->messages as $message) {
                if ($message->role() === 'user' && \preg_match('/^ask (\w+)$/m', $message->content(), $found) === 1) {
                    [$name, $results] = [$found[1], 0];
                }
                $results += $message->role() === 'tool' ? 1 : 0;
            }

            return $results > 0
                ? new CompleteResponse(content: 'done')
                : new CompleteResponse(content: '', toolCalls: [new ToolCall("call_{$name}", 'touch', ['path' => $name])]);
        };
        $gate = new PermissionGate(PermissionMode::Default, []);
        $hooks = new HookManager(new HookRegistry());
        $hooks->register(new PermissionGateHook($gate));

        return WorkspaceContext::new(
            root: $this->dir . '/project',
            sessionStore: $store,
            backend: EngineBackend::new(new ScriptedProvider(\array_fill(0, 20, $answer)), 'm')
                ->withHooks($hooks)
                ->withPermissionGate($gate)
                ->withRoot($this->dir . '/project')
                ->withTools([self::tool($this->dir . '/touched')]),
            permissionGate: $gate,
            workflowEngine: new WorkflowEngine(new WorkflowRegistry($this->dir . '/workflows'), new AgentWorkerPool(null, forkedExecutor: new EngineExecutor())),
        )->withService(TurnRunner::class, TurnRunner::new())
            ->withService(TranscriptStore::class, TranscriptStore::new($store, null, $events))
            ->withService(EventLog::class, $events);
    }

    private static function tool(string $file): Tool
    {
        return new class ($file) implements Tool {
            public function __construct(private readonly string $file)
            {
            }

            public function name(): string
            {
                return 'touch';
            }

            public function description(): string
            {
                return 'touch a file';
            }

            public function inputSchema(): array
            {
                return ['type' => 'object', 'properties' => ['path' => ['type' => 'string']]];
            }

            public function execute(array $arguments): ToolResult
            {
                file_put_contents($this->file, $arguments['path'] . "\n", FILE_APPEND | LOCK_EX);

                return new ToolResult((string) ($arguments['id'] ?? ''), 'touched');
            }
        };
    }

    /** @return list<string> */
    private function touched(): array
    {
        return \is_file($this->dir . '/touched') ? (array) \file($this->dir . '/touched', FILE_IGNORE_NEW_LINES) : [];
    }

    private function rows(): string
    {
        return \implode("\n", \array_map(static fn (Message $m): string => $m->content, $this->chat->history));
    }

    private function type(string $line): void
    {
        foreach (\mb_str_split($line) as $rune) {
            $this->press(new KeyMsg($rune === ' ' ? KeyType::Space : KeyType::Char, $rune));
        }
        $this->press(new KeyMsg(KeyType::Enter));
    }

    private function press(object $msg): void
    {
        [$this->chat, $cmd] = $this->chat->update($msg);
        $this->start($cmd);
    }

    private function start(?\Closure $cmd): void
    {
        $msg = $cmd === null ? null : $cmd();
        if ($msg instanceof BatchMsg) {
            \array_map($this->start(...), $msg->cmds);
        } elseif ($msg instanceof AsyncCmd) {
            $msg->promise->then(function (mixed $answer): void {
                if (\is_object($answer)) {
                    $this->inbox[] = $answer;
                }
            });
        } elseif ($msg !== null) {
            $this->inbox[] = $msg;
        }
    }

    private function attached(): RemoteSessionHost
    {
        $host = null;
        Attach::connect('ws://127.0.0.1:' . $this->line->port() . '/ws', self::TOKEN)
            ->then(static fn (RemoteSessionHost $host): PromiseInterface => $host->hello()->then(static fn (): PromiseInterface => $host->open(null)))
            ->then(static function (mixed $opened) use (&$host): void {
                $host = $opened;
            }, static function (\Throwable $e) use (&$host): void {
                $host = $e;
            });
        $this->loopUntil(static function () use (&$host): bool {
            return $host !== null;
        });
        self::assertInstanceOf(RemoteSessionHost::class, $host, $host instanceof \Throwable ? $host->getMessage() : 'no answer');

        return $host;
    }

    /** @param \Closure(): bool $done */
    private function until(\Closure $done): void
    {
        self::assertTrue($this->loopUntil(function () use ($done): bool {
            while ($this->inbox !== []) {
                $this->press(\array_shift($this->inbox));
            }
            $this->press(new ToolEventPumpMsg());

            return $done();
        }), 'it came to that; ' . (isset($this->chat) ? $this->rows() : ''));
    }

    /** @param \Closure(): bool $done */
    private function loopUntil(\Closure $done): bool
    {
        $met = false;
        $poll = Loop::addPeriodicTimer(0.01, static function () use ($done, &$met): void {
            if ($done()) {
                $met = true;
                Loop::stop();
            }
        });
        $guard = Loop::addTimer(20.0, static fn () => Loop::stop());
        Loop::run();
        Loop::cancelTimer($poll);
        Loop::cancelTimer($guard);

        return $met;
    }
}
