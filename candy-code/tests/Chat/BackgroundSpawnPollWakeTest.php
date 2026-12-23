<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Chat;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use React\EventLoop\Loop;
use SugarCraft\Code\App\BackgroundSessionSpawnedMsg;
use SugarCraft\Code\App\BackgroundTickMsg;
use SugarCraft\Code\Backend\EngineBackend;
use SugarCraft\Code\Background\BackgroundSupervisor;
use SugarCraft\Code\Chat;
use SugarCraft\Code\Cli\LaunchContext;
use SugarCraft\Code\Message;
use SugarCraft\Code\Providers\CompleteResponse;
use SugarCraft\Code\Tests\Sessions\StoppableDaemonFixtureTrait;
use SugarCraft\Code\Tests\Support\ScriptedProvider;
use SugarCraft\Code\Tests\Support\SupervisorPump;
use SugarCraft\Code\Tools\BuiltIn\WorkflowTool;
use SugarCraft\Code\Workflows\WorkflowRegistry;
use SugarCraft\Core\AsyncCmd;
use SugarCraft\Core\BatchMsg;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\PasteMsg;
use SugarCraft\Core\Program;
use SugarCraft\Core\ProgramOptions;

/**
 * `/bg <task>` from an idle TUI must arm the background poll without another key.
 *
 * The spawn is registered with the supervisor only when its Cmd runs, and the
 * Msg carrying its promise does not reconcile subscriptions, so the poll is
 * armed only by a tick queued after that Cmd. The Program runs a batch's members
 * in order, so the batch here is driven the way the Program drives it.
 */
final class BackgroundSpawnPollWakeTest extends TestCase
{
    use StoppableDaemonFixtureTrait;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['proc_open', 'pcntl_fork', 'pcntl_signal', 'posix_kill', 'posix_setsid', 'stream_socket_server'] as $fn) {
            if (!function_exists($fn)) {
                $this->markTestSkipped("{$fn}() unavailable");
            }
        }

        $this->setUpDaemonFixture();
    }

    protected function tearDown(): void
    {
        $this->tearDownDaemonFixture();

        parent::tearDown();
    }

    public function testIdleBgSpawnArmsThePollWithoutAnotherKey(): void
    {
        putenv('CANDY_CODE_BACKEND_CMD=cat >/dev/null; printf REBUILT');
        $supervisor = new BackgroundSupervisor();

        [$next, $cmd] = $this->submit($supervisor, '/bg rebuild the docs');

        $this->assertInstanceOf(\Closure::class, $cmd);
        $this->assertFalse($this->pollArmed($next), 'nothing is in flight before the spawn runs');

        $batch = $cmd();
        $this->assertInstanceOf(BatchMsg::class, $batch, 'the launch and the poll wake are one batch');
        $this->assertCount(2, $batch->cmds);

        // Member one registers the spawn. Its Msg is dispatched without a reconcile.
        $launched = ($batch->cmds[0])();
        $this->assertInstanceOf(AsyncCmd::class, $launched);

        // Member two is the wake: it runs after the spawn is registered.
        $wake = ($batch->cmds[1])();
        $this->assertInstanceOf(BackgroundTickMsg::class, $wake);

        [$woken] = $next->update($wake);
        $this->assertTrue($this->pollArmed($woken), 'the poll is armed by the wake, with no further key');

        // Settle the real spawn so its daemon is reaped with the rest of the fixture.
        $spawned = null;
        $launched->promise->then(static function ($msg) use (&$spawned): void {
            $spawned = $msg;
        });
        SupervisorPump::until($supervisor, static fn (): bool => $spawned !== null);
        $this->assertInstanceOf(BackgroundSessionSpawnedMsg::class, $spawned);
        $this->assertNull($spawned->error);
        $this->registerDaemon($supervisor, (string) $spawned->sessionId);
    }

    /** @return iterable<string, array{bool, string}> */
    public static function shortRuns(): iterable
    {
        yield 'it answered' => [false, 'REBUILT'];
        yield 'it was refused, its --config file is gone' => [true, 'cannot be read, so its permission rules are not known and nothing was run'];
    }

    /** The poll that first hears from the daemon is also the one that finds it gone. */
    #[DataProvider('shortRuns')]
    public function testARunThatIsOverBeforeTheFirstPollIsReportedOnce(bool $refused, string $says): void
    {
        putenv('CANDY_CODE_BACKEND_CMD=cat >/dev/null; printf REBUILT');
        $config = $this->fixtureHome . '/launch.json';
        if ($refused) {
            LaunchContext::useConfigPath($config);
        }
        try {
            $supervisor = new BackgroundSupervisor(tempRoot: $this->fixtureHome);
            [$chat, $cmd] = $this->submit($supervisor, '/bg rebuild the docs');
            $batch = $cmd === null ? null : $cmd();
            $this->assertInstanceOf(BatchMsg::class, $batch);
            $launched = ($batch->cmds[0])();
            $this->assertInstanceOf(AsyncCmd::class, $launched);
        } finally {
            LaunchContext::useConfigPath(null);
        }

        // Nothing asks the supervisor meanwhile.
        $deadline = hrtime(true) + 30 * 1_000_000_000;
        while (!$this->isOver() && hrtime(true) < $deadline) {
            SupervisorPump::pace();
        }
        $this->assertTrue($this->isOver(), 'the daemon ended');

        for ($i = 0; $i < 3; $i++) {
            [$chat] = $chat->update(new BackgroundTickMsg());
        }

        $told = array_values(array_filter($chat->history, static fn (Message $row): bool => str_contains($row->content, $says)));
        $this->assertCount(1, $told, implode("\n", array_map(static fn (Message $row): string => $row->content, $chat->history)));
    }

    /** @return iterable<string, array{string, bool, string}> */
    public static function quickRuns(): iterable
    {
        yield '/bg' => ['/bg rebuild the docs', false, 'REBUILT'];
        yield '/bg, refused' => ['/bg rebuild the docs', true, 'nothing was run'];
        yield '/workflow run' => ['/workflow run quick', false, 'needs the engine backend'];
    }

    /**
     * The same in the program itself, where the poll that hears from the daemon
     * settles the launch, whose message then arrives in the middle of it.
     */
    #[DataProvider('quickRuns')]
    public function testAQuickRunIsReportedAndAnsweredOnceInARealProgram(string $line, bool $refused, string $says): void
    {
        putenv('CANDY_CODE_BACKEND_CMD=cat >/dev/null; printf REBUILT');
        $workflows = $this->fixtureHome . '/.candy-code/workflows';
        mkdir($workflows, 0o700, true);
        file_put_contents($workflows . '/quick.yaml', "name: quick\nstages:\n  - name: a\n    prompt: go\n");
        $asked = $this->fixtureHome . '/asked';
        $backend = EngineBackend::new(new ScriptedProvider([static function () use ($asked): CompleteResponse {
            file_put_contents($asked, "asked\n", FILE_APPEND);

            return new CompleteResponse(content: 'I SAW IT');
        }]), 'm')->withoutHooks()->withTools([]);
        $supervisor = new BackgroundSupervisor(tempRoot: $this->fixtureHome);
        $chat = new Chat(
            backend: $backend,
            workflowEngine: WorkflowTool::backgroundEngine($backend, $this->fixtureHome, new WorkflowRegistry($workflows)),
            backgroundSupervisor: $supervisor,
            currentSessionId: 'conv-1',
            projectRoot: $this->fixtureHome,
        );

        $loop = Loop::get();
        $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $this->assertIsArray($sockets);
        $output = fopen('php://memory', 'w+');
        $this->assertIsResource($output);
        $program = new Program($chat, new ProgramOptions(useAltScreen: false, catchInterrupts: false, hideCursor: false, input: $sockets[0], output: $output, loop: $loop));
        $loop->futureTick(static function () use ($program, $line): void {
            $program->send(new PasteMsg($line . ' '));
            $program->send(new KeyMsg(KeyType::Enter, ''));
        });
        // The poll is every two seconds: hold it until the daemon is gone.
        $started = false;
        $hold = $loop->addPeriodicTimer(0.001, function () use (&$started): void {
            if (!$started && (glob($this->fixtureHome . '/' . BackgroundSupervisor::IPC_DIR_PREFIX . '*/*.token') ?: []) !== []) {
                $started = true;
                $deadline = hrtime(true) + 30 * 1_000_000_000;
                while (!$this->isOver() && hrtime(true) < $deadline) {
                    SupervisorPump::pace();
                }
            }
        });
        $answers = static fn (Chat $chat): int => \count(array_filter($chat->history, static fn (Message $row): bool => str_contains($row->content, 'I SAW IT')));
        $now = static function () use ($program): Chat {
            $model = (new \ReflectionProperty(Program::class, 'model'))->getValue($program);
            \assert($model instanceof Chat);

            return $model;
        };
        // A few polls more, for one that would tell it again.
        $since = null;
        $watch = $loop->addPeriodicTimer(0.05, static function () use ($program, $answers, $now, &$since): void {
            $since ??= $answers($now()) > 0 && !$now()->inFlight ? hrtime(true) : null;
            if ($since !== null && hrtime(true) - $since > 4_500_000_000) {
                $program->kill();
            }
        });
        $late = $loop->addTimer(60.0, static fn () => $program->kill());
        if ($refused) {
            LaunchContext::useConfigPath($this->fixtureHome . '/launch.json');
        }
        try {
            $final = $program->run();
        } finally {
            LaunchContext::useConfigPath(null);
            foreach ([$hold, $watch, $late] as $timer) {
                $loop->cancelTimer($timer);
            }
            fclose($sockets[0]);
            fclose($sockets[1]);
            fclose($output);
            $supervisor->teardown();
        }

        $this->assertInstanceOf(Chat::class, $final);
        $rows = implode("\n---\n", array_map(static fn (Message $row): string => $row->content, $final->history));
        $this->assertTrue($started, 'fixture');
        $this->assertCount(1, array_filter($final->history, static fn (Message $row): bool => str_contains($row->content, $says)), $rows);
        $this->assertSame(1, preg_match_all('/is now (?:completed|failed)/', $rows), $rows);
        $this->assertSame(1, $answers($final), $rows);
        $this->assertSame("asked\n", (string) @file_get_contents($asked), 'and it was paid for once');
    }

    /** Whether the one daemon of this test has said how its task ended, and is gone. */
    private function isOver(): bool
    {
        $tokens = glob($this->fixtureHome . '/' . BackgroundSupervisor::IPC_DIR_PREFIX . '*/*.token') ?: [];
        $buffer = $tokens === [] ? '' : substr($tokens[0], 0, -\strlen('.token')) . '.buffer';
        $said = $buffer === '' ? '' : @file_get_contents($buffer) . @file_get_contents($buffer . '.log');
        if (preg_match('/\[session:task:(?:complete|failed)\]/', $said) !== 1) {
            return false;
        }
        foreach (glob('/proc/[0-9]*/cmdline') ?: [] as $file) {
            if (str_contains((string) @file_get_contents($file), $buffer)) {
                return false;
            }
        }

        return true;
    }

    /** Whether the chat's subscriptions include the background poll tick. */
    private function pollArmed(Chat $chat): bool
    {
        $subscriptions = $chat->subscriptions();

        return $subscriptions !== null && $subscriptions->has('code.background-poll');
    }

    /** Hand the spawned daemon's files and process to the fixture, so teardown reaps them. */
    private function registerDaemon(BackgroundSupervisor $supervisor, string $sessionId): void
    {
        $ipc = $this->ipcOf($supervisor, $sessionId);
        $this->fixtureDaemons[] = ['pid' => $ipc['pid'], 'startTime' => $ipc['startTime'] ?? null];
        foreach (['socketPath', 'bufferPath', 'tokenPath'] as $key) {
            if (isset($ipc[$key])) {
                $this->fixtureFiles[] = $ipc[$key];
            }
        }
        $this->fixtureFiles[] = $ipc['bufferPath'] . '.log';
    }

    /** @return array{0: Chat, 1: ?\Closure} */
    private function submit(BackgroundSupervisor $supervisor, string $line): array
    {
        $chat = new Chat(inputBuf: $line, backgroundSupervisor: $supervisor);
        if ($chat->slashMenuMatches() !== []) {
            [$chat] = $chat->update(new KeyMsg(KeyType::Enter, ''));
        }

        return $chat->update(new KeyMsg(KeyType::Enter, ''));
    }
}
