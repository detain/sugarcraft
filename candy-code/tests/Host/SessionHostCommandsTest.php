<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Host;

use PHPUnit\Framework\TestCase;
use React\EventLoop\Loop;
use React\Promise\Deferred;
use React\Promise\PromiseInterface;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Code\Backend\EchoBackend;
use SugarCraft\Code\Backend\EngineBackend;
use SugarCraft\Code\Background\BackgroundShellRegistry;
use SugarCraft\Code\App\ShellSendSettledMsg;
use SugarCraft\Code\Chat;
use SugarCraft\Code\Commands\CommandSpec;
use SugarCraft\Code\Hooks\BuiltIn\PermissionGateHook;
use SugarCraft\Code\Hooks\HookManager;
use SugarCraft\Code\Hooks\HookRegistry;
use SugarCraft\Code\Host\Commands\CommandEffect;
use SugarCraft\Code\Host\Commands\CommandEffectKind;
use SugarCraft\Code\Host\Commands\CommandResult;
use SugarCraft\Code\Host\Commands\ShellsCommand;
use SugarCraft\Code\Host\SessionHost;
use SugarCraft\Code\Host\TurnTicket;
use SugarCraft\Code\Host\WorkspaceContext;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Message;
use SugarCraft\Code\Permissions\PermissionGate;
use SugarCraft\Code\Permissions\PermissionMode;
use SugarCraft\Code\Role;
use SugarCraft\Code\Context\RowOrigin;
use SugarCraft\Code\Memory\MemoryStore;
use SugarCraft\Code\Session\EnhancedSessionStore;
use SugarCraft\Code\Providers\CompleteRequest;
use SugarCraft\Code\Providers\CompleteResponse;
use SugarCraft\Code\Tests\Support\ScriptedProvider;
use SugarCraft\Code\Workflows\WorkflowEngineInterface;
use SugarCraft\Code\Workflows\WorkflowResult;
use SugarCraft\Code\Workflows\WorkflowStatus;

/**
 * Roadmap O-2h: a headless {@see SessionHost} runs the built-in slash
 * commands through the same `Host\Commands` bodies the TUI's handlers now
 * delegate to, runs a `!cmd` as the TUI does, and answers a screen-only
 * command with `CommandResult::clientOnly()` (`-32030` over the wire).
 */
final class SessionHostCommandsTest extends TestCase
{
    private string $dir;

    private EnhancedSessionStore $store;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/crush-host-commands-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0700, true);
        $this->store = new EnhancedSessionStore($this->dir . '/session.db');
        $this->store->createSession('s', 'p', 'm');
    }

    protected function tearDown(): void
    {
        self::remove($this->dir);
    }

    private static function remove(string $path): void
    {
        if (is_link($path) || !is_dir($path)) {
            @unlink($path);

            return;
        }
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                self::remove($path . '/' . $entry);
            }
        }
        @rmdir($path);
    }

    public function testABuiltInRunsHeadlessAndItsRowsAreSaved(): void
    {
        $gate = new PermissionGate(PermissionMode::Plan);
        $host = $this->host(gate: $gate);

        $ticket = $host->submit('/permissions');

        self::assertSame(TurnTicket::HANDLED, $ticket->admitted);
        self::assertFalse($host->isBusy(), 'a report holds nothing');
        $rows = $host->history();
        self::assertCount(2, $rows);
        self::assertSame('/permissions', $rows[0]->content);
        self::assertTrue($rows[0]->uiOnly && $rows[1]->uiOnly, 'a local report is never sent to the model');
        self::assertStringContainsString('Permission mode: plan', $rows[1]->content);

        $host->release();
        $saved = array_map(static fn (array $m): string => (string) $m['content'], $this->store->loadTranscript('s') ?? []);
        self::assertSame(['/permissions', $rows[1]->content], $saved, 'the exchange is persisted');
    }

    /**
     * Parity row for the `Chat::applyCommandResult()` citation: host
     * `applyCommand()` is that method's headless twin, and one command must
     * answer with byte-identical rows on both drivers.
     */
    public function testTheTuiAndTheHostAnswerOneCommandWithTheSameRows(): void
    {
        $gate = new PermissionGate(PermissionMode::Plan);
        $hooks = new HookManager(new HookRegistry());
        $hooks->register(new PermissionGateHook($gate));
        [$chat] = (new Chat(inputBuf: '/permissions report', backend: new EchoBackend(), hooks: $hooks))
            ->withSize(100, 30)
            ->update(new KeyMsg(KeyType::Enter));

        $host = $this->host(gate: $gate);
        $host->submit('/permissions report');

        self::assertSame(
            self::rows($chat->history),
            self::rows($host->history()),
            'one command body, two drivers: the rows cannot differ',
        );
    }

    /** @return iterable<string, array{0: string, 1: ?string}> */
    public static function mistypedCommands(): iterable
    {
        yield 'a wrong name' => ['/modle', '/model'];
        yield 'with an argument' => ['/modle gpt', '/model'];
        yield 'in capitals' => ['/MODEL', '/model'];
        yield 'near a command file' => ['/changelgo', '/changelog'];
        yield 'near nothing' => ['/zzzzzz', null];
    }

    /** @dataProvider mistypedCommands */
    public function testAMistypedCommandIsRefusedOnEveryDoorAndNamesTheNearest(string $text, ?string $nearest): void
    {
        $spec = \SugarCraft\Code\Commands\CommandSpec::new('changelog', 'x', 'custom', template: 'Write it.');
        $host = $this->host(commands: ['changelog' => $spec]);

        [$name, $args] = [...explode(' ', ltrim($text, '/'), 2), ''];
        foreach ([$host->submit($text)->reason, $host->runCommand($name, $args)->error] as $answer) {
            self::assertStringContainsString('Nothing is named', (string) $answer);
            self::assertStringContainsString($nearest === null ? 'Nothing was sent' : "Did you mean {$nearest}?", (string) $answer);
        }
        self::assertSame([], $host->history(), 'no row, so no model answered');
        self::assertFalse($host->isBusy());
    }

    public function testAPathIsStillAPromptOnTheServer(): void
    {
        self::assertSame(TurnTicket::STARTED, $this->host()->submit('/etc/hosts looks wrong')->admitted);
    }

    public function testAPathAndADoubleSlashAreMessagesWhileATurnRunsOnTheServer(): void
    {
        $host = $this->host(backend: new class () implements \SugarCraft\Code\Backend {
            public function complete(array $history, ?callable $onToken = null, ?callable $onEvent = null): Message
            {
                return Message::assistant('unused');
            }

            public function completeAsync(array $history, ?callable $onToken = null, ?\SugarCraft\Async\CancellationSource $cancellation = null, ?callable $onEvent = null): \React\Promise\PromiseInterface
            {
                return (new \React\Promise\Deferred())->promise();
            }
        });
        $host->submit('first');
        self::assertTrue($host->isBusy());

        foreach (['/etc/hosts looks wrong', '/home/x/y.php:12', '//modle'] as $text) {
            self::assertNotSame(TurnTicket::REFUSED, $host->submit($text)->admitted, $text);
        }
        self::assertSame(TurnTicket::REFUSED, $host->submit('/modle')->admitted);
    }

    /** The session's grants come back with it, and `/permissions revoke` takes one back for good. */
    public function testAHostStartsFromTheSessionsGrantsAndRevokeSavesTheChange(): void
    {
        $this->store->savePermissionGrants('s', ['rule:Bash(git status *)', 'rule:Bash(ls *)']);
        $host = $this->host(gate: new PermissionGate(PermissionMode::Default));
        self::assertSame(['Bash(git status *)', 'Bash(ls *)'], $host->grants()->entries());

        $host->submit('/permissions revoke 1');

        self::assertSame(['Bash(ls *)'], $host->grants()->entries());
        self::assertSame(['rule:Bash(ls *)'], $this->store->permissionGrants('s'), 'saved with the session');
        $host->release();
    }

    public function testClearEmptiesTheTranscriptWithoutAnEcho(): void
    {
        $host = $this->host(history: [Message::user('one'), Message::assistant('two')]);

        self::assertSame(TurnTicket::HANDLED, $host->submit('/clear')->admitted);
        self::assertSame([], $host->history());
    }

    public function testAShellSendAnsweredAfterAClearLeavesNoRowHeadless(): void
    {
        $registry = BackgroundShellRegistry::forSession('headless-clear', $this->dir . '/shells');
        [$id, $gate] = $this->heldShell($registry);
        try {
            $host = $this->host(shells: $registry);
            self::assertSame(TurnTicket::HANDLED, $host->submit('/shells send ' . $id . ' typed<Enter>')->admitted);
            self::assertSame(TurnTicket::HANDLED, $host->submit('/clear')->admitted);
            self::assertSame([], $host->history());

            // The send waits on its relay; the answer settles after the clear.
            $gate->resolve(true);
            $this->runLoopFor(3.0);

            self::assertSame([], $host->history(), 'the settled answer must not land in the transcript the clear emptied');
        } finally {
            $registry->stop($id);
        }
    }

    public function testAShellSendAnsweredInTheSameTranscriptLandsHeadless(): void
    {
        $registry = BackgroundShellRegistry::forSession('headless-same', $this->dir . '/shells');
        [$id, $gate] = $this->heldShell($registry);
        try {
            $host = $this->host(shells: $registry);
            self::assertSame(TurnTicket::HANDLED, $host->submit('/shells send ' . $id . ' typed<Enter>')->admitted);

            $gate->resolve(true);
            $this->runLoopFor(3.0);

            $answers = array_values(array_filter(
                $host->history(),
                static fn (Message $m): bool => $m->role === Role::Assistant && $m->uiOnly,
            ));
            self::assertCount(1, $answers, 'with no clear in between, the settled answer lands in its own transcript');
            self::assertStringContainsString($id, $answers[0]->content);
        } finally {
            $registry->stop($id);
        }
    }

    public function testRunCommandIsTheWireDoorAndNeverSendsProse(): void
    {
        $host = $this->host();

        $result = $host->runCommand('notices');
        self::assertFalse($result->isRefused());
        self::assertSame('/notices', $result->rows[0]->content);
        self::assertSame(['rows', 'effects'], array_keys($result->toArray()));

        $unknown = $host->runCommand('definitely-not-a-command', 'hello');
        self::assertTrue($unknown->isRefused());
        self::assertSame([], $unknown->rows);
        self::assertCount(2, $host->history(), 'a name no built-in answers to is refused, not sent');
    }

    public function testAScreenOnlyCommandIsClientOnly(): void
    {
        $host = $this->host();

        $result = $host->runCommand('theme', 'dark');
        self::assertTrue($result->isClientOnly());
        self::assertSame(CommandResult::CLIENT_ONLY, $result->toArray()['error']['code']);

        // A bare `/rename` opens the TUI's inline editor: a screen, so the same.
        self::assertTrue($host->runCommand('rename')->isClientOnly());
        self::assertSame(TurnTicket::REFUSED, $host->submit('/keys')->admitted);
        self::assertSame([], $host->history());
    }

    // C-AGT-4.b: a served `/agents use <preset>` records the choice on the
    // session — the host answers the roster, the override carries the name,
    // and like every session-scoped setting it never reaches the config file.
    public function testAServedUseVerbStoresThePrimaryAgentOverride(): void
    {
        $host = $this->host(agentManager: $this->managerWithWorker());
        self::assertNull($host->primaryAgentOverride(), 'a plain session runs the launch default');

        $result = $host->runCommand('agents', 'use worker');
        self::assertFalse($result->isRefused());
        self::assertSame('worker', $host->primaryAgentOverride());

        $unknown = $host->runCommand('agents', 'use ghost');
        // A name the roster does not carry answers through
        // `CommandResult::failure` — a System notice row, no effect — and a
        // refusal never overwrites the record the earlier accept landed.
        self::assertStringContainsString('ghost', $unknown->rows[\count($unknown->rows) - 1]->content);
        self::assertSame('worker', $host->primaryAgentOverride(), 'a refused name cannot overwrite the record');

        $reset = $host->runCommand('agents', 'use default');
        self::assertFalse($reset->isRefused());
        self::assertNull($host->primaryAgentOverride(), '`default` clears the record');
    }

    // C-AGT-4.c: the choice is summary state — ServerContext::summary() reads
    // it — so a served switch must announce exactly like the SetModel arm,
    // or a wire client's session rows go stale until the next poll.
    public function testAPrimaryAgentSwitchAnnouncesTheSummary(): void
    {
        $host = $this->host(agentManager: $this->managerWithWorker());
        $announcements = 0;
        $host->onSummaryChanged(static function () use (&$announcements): void {
            ++$announcements;
        });

        self::assertSame(0, $announcements, 'arming the hook announces nothing');

        $host->runCommand('agents', 'use worker');
        self::assertSame(1, $announcements, 'an accepted switch announces the summary');

        $host->runCommand('agents', 'use worker');
        self::assertSame(2, $announcements, 'a re-pick stores and announces unconditionally, the SetModel law');

        $host->runCommand('agents', 'use ghost');
        self::assertSame(2, $announcements, 'a refused name announces nothing');

        $host->runCommand('agents', 'use default');
        self::assertSame(3, $announcements, 'clearing the record announces too');
        self::assertNull($host->primaryAgentOverride());
    }

    /**
     * MAJOR-2: on the serve path the primary-agent switch is HONOURED, not
     * merely recorded. A served `/agents use worker` must move the preset's
     * model and instructions onto the wire of every later turn (the same
     * narrowing the terminal applies at the switch — recomputed per dispatch
     * here, because the session gate rides a per-turn ceiling), and
     * `use default` must land the plain session base on the next turn.
     * ScriptedProvider records each wire request, so both halves read from
     * what the provider was asked for, not from internal state.
     */
    public function testAServedPrimaryAgentSwitchNarrowsTheWireOfLaterTurns(): void
    {
        // EngineBackend::completeAsync() forks, so the request is read from
        // a file the answering closure writes IN THE CHILD — the same idiom
        // the inline-model pin above uses.
        $log = $this->dir . '/agent-turns.log';
        $record = static fn (string $answer): \Closure => static function (CompleteRequest $request) use ($log, $answer): CompleteResponse {
            $instructions = (string) ($request->systemPrompt ?? '');
            file_put_contents(
                $log,
                $request->model . "\t" . (str_contains($instructions, 'You are a worker.') ? 'worker' : 'plain') . "\n",
                \FILE_APPEND | \LOCK_EX,
            );

            return new CompleteResponse(content: $answer);
        };
        $provider = new ScriptedProvider([$record('as worker'), $record('as default')]);
        $host = $this->host(
            backend: EngineBackend::new($provider, 'session-model'),
            agentManager: $this->managerWithWorker(),
        );

        self::assertFalse($host->runCommand('agents', 'use worker')->isRefused());
        $host->submit('do the thing');
        $this->drain($host);

        self::assertFalse($host->runCommand('agents', 'use default')->isRefused());
        $host->submit('wrap up');
        $this->drain($host);

        $lines = array_values(array_filter(explode("\n", (string) file_get_contents($log))));
        self::assertSame(
            ["claude-sonnet-4-6\tworker", "session-model\tplain"],
            $lines,
            'the switch put the preset\'s model and instructions on the next turn, and clearing it restored the plain session base on the one after',
        );
    }

    /** A definition that cannot run must never end the server that holds the session. */
    public function testAServedUseOfAPresetThatCannotRunIsRefused(): void
    {
        $manager = $this->managerWithWorker();
        $worker = $manager->get('worker');
        self::assertNotNull($worker);
        $broken = static fn (string $name): \SugarCraft\Code\Agents\Agent => new \SugarCraft\Code\Agents\Agent(...\array_merge(
            \get_object_vars($worker),
            ['name' => $name, 'tools' => ['Reed']],
        ));
        $manager->register($broken('typo'));
        $host = $this->host(backend: EngineBackend::new(new ScriptedProvider([]), 'session-model'), agentManager: $manager);

        $refused = $host->runCommand('agents', 'use typo');
        self::assertStringContainsString('typo cannot be the primary agent', $refused->rows[\count($refused->rows) - 1]->content);
        self::assertStringContainsString('Reed', $refused->rows[\count($refused->rows) - 1]->content);
        self::assertNull($host->primaryAgentOverride());

    }

    /** @return iterable<string, array{0: \Closure(\SugarCraft\Code\Agents\AgentManager): void, 1: string}> */
    public static function lostAgents(): iterable
    {
        yield 'its tools no longer resolve' => [static function (\SugarCraft\Code\Agents\AgentManager $manager): void {
            $worker = $manager->get('worker');
            self::assertNotNull($worker);
            $manager->register(new \SugarCraft\Code\Agents\Agent(...\array_merge(\get_object_vars($worker), ['tools' => ['Reed']])));
        }, 'worker cannot be the primary agent'];
        yield 'it is gone from the roster' => [static function (\SugarCraft\Code\Agents\AgentManager $manager): void {
            (new \ReflectionProperty($manager, 'agents'))->setValue($manager, []);
        }, 'No roster preset named worker'];
    }

    /** The prompt was written for the narrowed agent: it does not run with the session's full tools instead. */
    #[\PHPUnit\Framework\Attributes\DataProvider('lostAgents')]
    public function testATurnWhoseAgentIsLostIsRefusedAndTheNextRunsOnTheDefault(\Closure $lose, string $notice): void
    {
        $manager = $this->managerWithWorker();
        $host = $this->host(backend: EngineBackend::new(new ScriptedProvider([new CompleteResponse(content: 'plain answer')]), 'session-model'), agentManager: $manager);
        self::assertFalse($host->runCommand('agents', 'use worker')->isRefused());
        $lose($manager);

        // A timer reads the figures only; it does not take the choice back.
        $backend = (new \ReflectionMethod(SessionHost::class, 'backend'))->invoke($host);
        self::assertInstanceOf(EngineBackend::class, $backend);
        self::assertSame('session-model', $backend->model());
        self::assertSame('worker', $host->primaryAgentOverride());
        $context = new \ReflectionMethod(SessionHost::class, 'commandContext');
        self::assertInstanceOf(EchoBackend::class, $context->invoke($host)->runBackend, 'a workflow a command resumes has nothing to run on either');

        $ticket = $host->submit('delete the build output');
        self::assertSame(TurnTicket::REFUSED, $ticket->admitted);
        self::assertStringContainsString($notice, (string) $ticket->reason);
        self::assertFalse($host->isBusy());
        $rows = $host->history();
        self::assertStringContainsString($notice, $rows[\count($rows) - 1]->content);
        self::assertNull($host->primaryAgentOverride());

        self::assertSame(TurnTicket::STARTED, $host->submit('hello')->admitted);
        $this->drain($host);
        $rows = $host->history();
        self::assertSame('plain answer', $rows[\count($rows) - 1]->content);
    }

    /** `/workflow resume` hands the daemon this backend. */
    public function testWorkACommandStartsRunsUnderThePrimaryAgent(): void
    {
        $host = $this->host(backend: EngineBackend::new(new ScriptedProvider([]), 'session-model'), agentManager: $this->managerWithWorker());
        $host->runCommand('agents', 'use worker');
        $context = (new \ReflectionMethod(SessionHost::class, 'commandContext'))->invoke($host);

        self::assertInstanceOf(EngineBackend::class, $context->runBackend);
        self::assertSame('claude-sonnet-4-6', $context->runBackend->model());
        self::assertInstanceOf(EngineBackend::class, $context->backend);
        self::assertSame('session-model', $context->backend->model(), '/model goes on measuring and switching the session itself');
    }

    public function testAQueuedPromptWaitsWhenItsAgentIsLost(): void
    {
        $manager = $this->managerWithWorker();
        $host = $this->host(backend: EngineBackend::new(new ScriptedProvider([new CompleteResponse(content: 'first')]), 'session-model'), agentManager: $manager);
        $host->runCommand('agents', 'use worker');
        $host->submit('one');
        $host->submit('two');
        (new \ReflectionProperty($manager, 'agents'))->setValue($manager, []);
        $this->drain($host);

        self::assertCount(1, $host->queued());
        $rows = $host->history();
        self::assertStringContainsString('No roster preset named worker', $rows[\count($rows) - 1]->content);
    }

    private function managerWithWorker(): \SugarCraft\Code\Agents\AgentManager
    {
        // A real manager (the terminal's PrimaryAgentSwitchTest shape): the
        // wire-honour pin below reaches toolsForPrimary, which resolves
        // grants against the registry — a reflection-populated roster with
        // no registry cannot answer that leg.
        $manager = new \SugarCraft\Code\Agents\AgentManager(
            new ScriptedProvider([]),
            new \SugarCraft\Code\Skills\SkillRegistry(),
            toolRegistry: [],
            toolUniverse: [],
        );
        $manager->register(new \SugarCraft\Code\Agents\Agent(
            name: 'worker',
            description: 'Runs as the primary for one session',
            prompt: 'You are a worker.',
            model: 'claude-sonnet-4-6',
            provider: 'anthropic',
            tools: [],
            skillNames: [],
            hooks: [],
            isActive: true,
        ));

        return $manager;
    }

    public function testAWordNoBuiltInAnswersToIsAPrompt(): void
    {
        $host = $this->host();

        self::assertSame(TurnTicket::STARTED, $host->submit('/usr/bin is on my PATH')->admitted);
    }

    public function testACommandWaitsForTheTurnItWouldRewrite(): void
    {
        $host = $this->host(backend: new class () implements \SugarCraft\Code\Backend {
            public function complete(array $history, ?callable $onToken = null, ?callable $onEvent = null): Message
            {
                return Message::assistant('unused');
            }

            public function completeAsync(array $history, ?callable $onToken = null, ?\SugarCraft\Async\CancellationSource $cancellation = null, ?callable $onEvent = null): \React\Promise\PromiseInterface
            {
                return (new \React\Promise\Deferred())->promise();
            }
        });
        $host->submit('start a turn');

        $result = $host->runCommand('clear');
        self::assertTrue($result->isRefused());
        self::assertStringContainsString('does not run while a turn is in flight', (string) $result->error);
        self::assertNotSame([], $host->history());
    }

    public function testASideQuestionRunsMidTurnInsteadOfQueueing(): void
    {
        $host = $this->host(backend: new class () implements \SugarCraft\Code\Backend {
            public function complete(array $history, ?callable $onToken = null, ?callable $onEvent = null): Message
            {
                return Message::assistant('unused');
            }

            public function completeAsync(array $history, ?callable $onToken = null, ?\SugarCraft\Async\CancellationSource $cancellation = null, ?callable $onEvent = null): \React\Promise\PromiseInterface
            {
                return (new \React\Promise\Deferred())->promise();
            }
        });
        $host->submit('start a turn');

        // No title model here, so /btw answers with why it cannot ask — the
        // point is that it ANSWERS mid-turn, as the TUI's /btw does, rather
        // than waiting in the queue behind the turn.
        $ticket = $host->submit('/btw what did we decide?');

        self::assertSame(TurnTicket::HANDLED, $ticket->admitted);
        self::assertTrue($host->isBusy(), 'the running turn keeps the session');
        $rows = $host->history();
        self::assertStringContainsString('/btw needs a title model', $rows[\count($rows) - 1]->content);
    }

    public function testTheLedgerCommandsKeepTheSessionsLedger(): void
    {
        $host = $this->host();

        $host->submit('/pruning manual');
        $host->submit('/pruning');

        $rows = $host->history();
        self::assertStringContainsString('manual', $rows[\count($rows) - 1]->content);
    }

    /**
     * C-EXT-2.e on serve: the SAME {@see \SugarCraft\Code\Host\TurnController::wrapCommandDelegation()}
     * decision TUI and -p make — admitExpanded hands the non-empty expansion to
     * it — so the delegated prompt row IS the fenced directive, identical in
     * shape to Chat's, one prose for all three surfaces.
     */
    public function testADelegatingCommandRidesTheDirectiveThroughTheHost(): void
    {
        $host = $this->host(commands: [
            'audit' => CommandSpec::new(
                name: 'audit',
                description: 'x',
                category: 'project',
                template: 'Review src for bugs.',
                subtask: true,
            ),
        ]);

        $ticket = $host->submit('/audit');
        self::assertSame(TurnTicket::STARTED, $ticket->admitted);

        $rows = $host->history();
        self::assertStringStartsWith(
            'The command `/audit` declares `subtask: true`: this prompt is a task to delegate',
            $rows[0]->content,
        );
        self::assertStringContainsString('agent "coder"', $rows[0]->content, 'the default agent rides the directive');
    }

    /**
     * C-EXT-2.e on serve: a `model:` command pins only the turn its expansion
     * is sent as. ScriptedProvider records every wire request, so the pin and
     * its structural restoration are both read from what the server was asked
     * for, not from internal state.
     */
    public function testAHostInlineModelPinsItsTurnAndTheNextTurnRestores(): void
    {
        // EngineBackend::completeAsync() forks, so the wire request is read
        // from a file the answering closure writes IN THE CHILD — the same
        // idiom ScriptedProvider documents for reporting which process ran.
        $log = $this->dir . '/turn-models.log';
        $record = static fn (string $answer): \Closure => static function (CompleteRequest $request) use ($log, $answer): CompleteResponse {
            file_put_contents($log, $request->model . "\n", \FILE_APPEND | \LOCK_EX);

            return new CompleteResponse(content: $answer);
        };
        $provider = new ScriptedProvider([$record('reviewed'), $record('welcome')]);
        $host = $this->host(
            backend: EngineBackend::new($provider, 'session-model'),
            commands: [
                'audit' => CommandSpec::new(
                    name: 'audit',
                    description: 'x',
                    category: 'project',
                    template: 'Review src for bugs.',
                    model: 'other/one',
                ),
            ],
        );

        $host->submit('/audit');
        $this->drain($host);
        $host->submit('thanks');
        $this->drain($host);

        $models = array_values(array_filter(explode("\n", (string) file_get_contents($log))));
        self::assertSame(
            ['other/one', 'session-model'],
            $models,
            'the command turn went out on the pinned model and the next turn answered on the session model — nothing was ever restored because nothing was stored',
        );
    }

    public function testABangCommandRunsHoldsTheSessionAndLandsItsRow(): void
    {
        $host = $this->host(root: $this->project());

        $ticket = $host->submit('!echo headless-bang');

        self::assertSame(TurnTicket::HANDLED, $ticket->admitted);
        self::assertTrue($host->isBusy(), 'the command occupies the session until its row lands');
        self::assertSame(TurnTicket::QUEUED, $host->submit('after it')->admitted);

        $this->drain($host);

        $contents = array_map(static fn (Message $m): string => $m->content, $host->history());
        $result = array_values(array_filter($contents, static fn (string $c): bool => str_contains($c, 'headless-bang')
            && str_starts_with($c, '[The user ran a shell command')));
        self::assertCount(1, $result);
        self::assertStringContainsString('Exit code: 0', $result[0]);
        self::assertSame(Role::User, $host->history()[array_search($result[0], $contents, true)]->role);
    }

    public function testAStoppedBangSaysSoAndIsNotTakenForOneThatWasCutOff(): void
    {
        $host = $this->host(root: $this->project());
        $host->submit('!sleep 20');
        self::assertSame(RowOrigin::Underway, $host->history()[0]->origin);

        self::assertTrue($host->cancel());
        // Until its process is killed and reaped, which leaves nothing armed.
        Loop::run();

        $rows = $host->history();
        self::assertCount(2, $rows);
        self::assertStringContainsString('Request cancelled', $rows[1]->content);
        self::assertNull($rows[1]->origin);
    }

    public function testADeniedBangIsRefusedWithItsReason(): void
    {
        $gate = new PermissionGate(PermissionMode::Plan);
        $host = $this->host(gate: $gate, root: $this->project());

        $ticket = $host->submit('!rm -rf build');

        self::assertSame(TurnTicket::REFUSED, $ticket->admitted);
        self::assertStringContainsString('plan mode', (string) $ticket->reason);
        self::assertFalse($host->isBusy());
    }

    public function testAWorkflowRunHoldsTheSessionUntilItsReportLands(): void
    {
        $engine = new class () implements WorkflowEngineInterface {
            public function run(string $workflowPath, array $context = [], ?\SugarCraft\Async\CancellationSource $cancellation = null): WorkflowResult
            {
                \Fiber::suspend();

                return new WorkflowResult('wf-1', WorkflowStatus::Completed);
            }

            public function pause(string $workflowId): void
            {
            }

            public function resume(string $workflowId, ?\SugarCraft\Async\CancellationSource $cancellation = null): WorkflowResult
            {
                return new WorkflowResult($workflowId, WorkflowStatus::Completed);
            }

            public function status(string $workflowId): WorkflowStatus
            {
                return WorkflowStatus::Running;
            }

            public function listWorkflows(): array
            {
                return ['deploy'];
            }
        };
        $host = SessionHost::new(
            's',
            WorkspaceContext::new(sessionStore: $this->store, backend: new EchoBackend(), workflowEngine: $engine),
            customCommands: [],
        );

        self::assertSame(TurnTicket::HANDLED, $host->submit('/workflow run deploy')->admitted);
        self::assertTrue($host->isBusy(), 'a workflow run is a turn');
        self::assertSame(TurnTicket::QUEUED, $host->submit('after the run')->admitted);

        // `/workflow status` may run inside the run it controls (audit WF-4) …
        self::assertSame(TurnTicket::HANDLED, $host->submit('/workflow status wf-1')->admitted);
        self::assertTrue($host->isBusy(), '… and leaves it holding the session');
        // … every other command still waits.
        self::assertTrue($host->runCommand('clear')->isRefused());

        $this->drain($host, static fn (SessionHost $h): bool => str_contains(
            implode("\n", array_map(static fn (Message $m): string => $m->content, $h->history())),
            "Workflow 'deploy' completed",
        ));

        self::assertSame([], self::flaggedRows($host), 'the success arm of an occupying command lands its report unflagged (ISS-097)');

        $contents = array_map(static fn (Message $m): string => $m->content, $host->history());
        self::assertSame('/workflow run deploy', $contents[0]);
        self::assertStringContainsString('status: **running**', $contents[2]);
        self::assertStringContainsString("Workflow 'deploy' completed", implode("\n", $contents));
    }

    public function testBranchAndRenameRunHeadlessAgainstTheStore(): void
    {
        $host = $this->host();

        $branch = $host->runCommand('branch');
        self::assertStringStartsWith('Branch created: ', $branch->rows[1]->content);
        self::assertNotNull($branch->effect(CommandEffectKind::SwitchSession));
        self::assertSame('s', $host->sessionId(), 'a host keeps its session; the branch is the client\'s to open');

        $renamed = $host->runCommand('rename', 'Release prep');
        self::assertSame("Session renamed to 'Release prep'", $renamed->rows[1]->content);
    }

    public function testRewindRestoresTheCheckpointAndOffersItsDraftBack(): void
    {
        $host = $this->host();
        self::assertSame(TurnTicket::STARTED, $host->submit('first prompt')->admitted);
        self::assertFalse($host->isBusy(), 'the echo backend answered');

        $result = $host->runCommand('rewind');

        $restore = $result->effect(CommandEffectKind::RestoreCheckpoint);
        self::assertNotNull($restore, (string) ($result->rows[1]->content ?? ''));
        self::assertSame('first prompt', $restore->draft());
        $contents = array_map(static fn (Message $m): string => $m->content, $host->history());
        self::assertSame('/rewind', $contents[0], 'the turn is gone; the exchange that removed it stays');
        self::assertStringContainsString('Rewound 2 messages', $contents[1]);
    }

    public function testMemoryRunsHeadlessThroughTheHomeStore(): void
    {
        mkdir($this->dir . '/memory', 0700);
        $home = new MemoryStore($this->dir . '/memory');
        $host = SessionHost::new(
            's',
            WorkspaceContext::new(root: $this->project(), sessionStore: $this->store, backend: new EchoBackend(), memoryStore: $home),
            customCommands: [],
        );

        $host->runCommand('memory', 'add remember the deploy key rotation --scope user');
        $list = $host->runCommand('memory', 'list user');

        self::assertStringContainsString('remember the deploy key rotation', $list->rows[1]->content);
    }

    // ── fixtures ───────────────────────────────────────────────────────

    /**
     * ISS-097: a refusal a command's later answer lands as must be FLAGGED at
     * its producer — the renderer paints `Message::$error` rows in the error
     * colour and never sniffs the text, and `appendCommandRow()`'s new parameter
     * defaults to false, so a site that forgets it compiles, runs, and quietly
     * paints a failure as an ordinary local reply.
     *
     * The behavioural half lives in the two rows this class already drives (a
     * successful occupying report lands unflagged, above); this is the half no
     * command fixture can reach without a daemon: every `host.command.error`
     * sentence in the unit carries the flag as it is written.
     */
    public function testEveryCommandErrorRowIsFlaggedAtItsProducer(): void
    {
        // The host's own unit — class file plus every trait it composes — read
        // through the autoloader rather than by a path relative to this one. Naming
        // the package root here would enrol this class in the tree-wide walker census
        // for a reason that has nothing to do with the flag, and the reflection walk
        // survives the source being split across companion trait files (CWPD-14).
        $paths = [(new \ReflectionClass(SessionHost::class))->getFileName()];
        foreach (class_uses(SessionHost::class) as $trait) {
            $paths[] = (new \ReflectionClass($trait))->getFileName();
        }
        $lines = [];
        foreach ($paths as $path) {
            self::assertIsString($path, 'the autoloader must resolve the host class and its traits to readable files');
            foreach (explode("\n", (string) file_get_contents($path)) as $line) {
                $lines[] = $line;
            }
        }

        $sites = [];
        foreach ($lines as $line) {
            if (str_contains($line, "Lang::t('host.command.error'")) {
                $sites[] = $line;
            }
        }

        self::assertCount(4, $sites, 'both arms of the async and the occupying failure paths, all flagged');
        foreach ($sites as $line) {
            self::assertMatchesRegularExpression('/\]\), true[,)]/', $line, trim($line) . ' lands a refusal without the error flag');
        }

        $text = implode("\n", $lines);
        self::assertSame(1, substr_count($text, '->withUiOnly()->withError($error)'), 'the row builder is the flag single point');
        self::assertStringContainsString('private function appendCommandRow(string $text, bool $error = false, array $facts = []): void', $text, 'the flag stays opt-in for the success arms');
        self::assertStringContainsString('$land = function (string|Message $report, bool $error = false)', $text, 'and the occupying path forwards its verdict through the landing closure');
    }

    // ── CC5-1: an Async effect's thunk starts through AsyncOps::deferred ──

    public function testAnAsyncEffectStartsOnTheNextTickAndLandsItsRowAfterTheEcho(): void
    {
        $host = $this->host();
        $started = 0;
        $result = CommandResult::echo('/probe')->withEffect(CommandEffect::async(
            static function () use (&$started): PromiseInterface {
                $started++;

                return \React\Promise\resolve('settled');
            },
            static fn (mixed $value): Message => Message::assistant('answer: ' . $value)->withUiOnly(),
        ));

        $this->applyResult($host, $result);

        self::assertSame(0, $started, 'the thunk starts on the next loop tick, never inside the dispatch');
        self::assertSame([['user', '/probe', true]], self::rows($host->history()));

        $this->tick();

        self::assertSame(1, $started, 'the deferred tick starts the thunk exactly once');
        self::assertSame(
            [['user', '/probe', true], ['assistant', 'answer: settled', true]],
            self::rows($host->history()),
        );
        self::assertSame([], self::flaggedRows($host), 'a settled run lands an unflagged row');
    }

    public function testAPendingAsyncEffectLandsItsRowOnlyWhenItSettles(): void
    {
        $host = $this->host();
        $gate = new Deferred();
        $result = CommandResult::echo('/probe')->withEffect(CommandEffect::async(
            static fn (): PromiseInterface => $gate->promise(),
            static fn (mixed $value): Message => Message::assistant('answer: ' . $value)->withUiOnly(),
        ));

        $this->applyResult($host, $result);
        $this->tick();

        self::assertSame([['user', '/probe', true]], self::rows($host->history()), 'nothing lands while the run is pending');

        $gate->resolve('late');

        self::assertSame(
            [['user', '/probe', true], ['assistant', 'answer: late', true]],
            self::rows($host->history()),
        );
    }

    public function testAnAsyncEffectWhoseDescribeReturnsNullLandsNoRow(): void
    {
        $host = $this->host();
        $result = CommandResult::echo('/probe')->withEffect(CommandEffect::async(
            static fn (): PromiseInterface => \React\Promise\resolve('quiet'),
            static fn (mixed $value): ?Message => null,
        ));

        $this->applyResult($host, $result);
        $this->tick();

        self::assertSame([['user', '/probe', true]], self::rows($host->history()));
    }

    public function testAThrowingAsyncThunkLandsTheFlaggedCommandErrorRow(): void
    {
        $host = $this->host();
        $result = CommandResult::echo('/probe')->withEffect(CommandEffect::async(
            static function (): PromiseInterface {
                throw new \RuntimeException('thunk blew up');
            },
        ));

        $this->applyResult($host, $result);
        $this->tick();

        $flagged = self::flaggedRows($host);
        self::assertCount(1, $flagged);
        self::assertSame(Lang::t('host.command.error', ['error' => 'thunk blew up']), $flagged[0]->content);
        self::assertTrue($flagged[0]->uiOnly);
    }

    public function testARejectingAsyncThunkLandsTheFlaggedCommandErrorRow(): void
    {
        $host = $this->host();
        $result = CommandResult::echo('/probe')->withEffect(CommandEffect::async(
            static fn (): PromiseInterface => \React\Promise\reject(new \RuntimeException('run refused')),
        ));

        $this->applyResult($host, $result);
        $this->tick();

        $flagged = self::flaggedRows($host);
        self::assertCount(1, $flagged);
        self::assertSame(Lang::t('host.command.error', ['error' => 'run refused']), $flagged[0]->content);
        self::assertTrue($flagged[0]->uiOnly);
    }

    public function testAShellSendAnswerTypedBeforeAClearLandsNothingAfterIt(): void
    {
        $host = $this->host();
        $stale = new Deferred();
        $fresh = new Deferred();
        $describe = static fn (mixed $settled): ?Message => $settled instanceof ShellSendSettledMsg ? $settled->message : null;

        $this->applyResult($host, CommandResult::echo('/shells send old')->withEffect(
            CommandEffect::async(static fn (): PromiseInterface => $stale->promise(), $describe),
        ));
        $this->tick();
        $this->applyResult($host, CommandResult::new()->withEffect(CommandEffect::clearTranscript()));
        $this->applyResult($host, CommandResult::echo('/shells send new')->withEffect(
            CommandEffect::async(static fn (): PromiseInterface => $fresh->promise(), $describe),
        ));
        $this->tick();

        $stale->resolve(new ShellSendSettledMsg(Message::assistant('old answer')->withUiOnly(), 's', 0));
        $fresh->resolve(new ShellSendSettledMsg(Message::assistant('new answer')->withUiOnly(), 's', 1));

        self::assertSame(
            [['user', '/shells send new', true], ['assistant', 'new answer', true]],
            self::rows($host->history()),
            'the answer typed under the cleared transcript is dropped; one typed under the current one lands',
        );
    }

    public function testAnAsyncEffectWithNoThunkIsRefusedInsideTheDispatch(): void
    {
        $host = $this->host();
        // No public factory builds an Async effect without a run thunk, so the
        // private constructor is reached from the class's own scope.
        $bare = \Closure::bind(
            static fn (): CommandEffect => new CommandEffect(CommandEffectKind::Async, []),
            null,
            CommandEffect::class,
        )();

        $this->applyResult($host, CommandResult::echo('/probe')->withEffect($bare));

        $flagged = self::flaggedRows($host);
        self::assertCount(1, $flagged, 'the refusal lands inside the dispatch, before any loop tick');
        self::assertSame(
            Lang::t('host.command.error', ['error' => 'A ' . CommandEffectKind::Async->value . ' effect runs nothing.']),
            $flagged[0]->content,
        );
    }

    /** Apply $result to $host the way a dispatched command's result is applied. */
    private function applyResult(SessionHost $host, CommandResult $result): void
    {
        (function (CommandResult $result): void {
            $this->applyCommandResult($result);
        })->call($host, $result);
    }

    /** Run the shared loop for one tick: every futureTick queued so far runs, then it stops. */
    private function tick(): void
    {
        $loop = Loop::get();
        $loop->futureTick(static function () use ($loop): void {
            $loop->stop();
        });
        $loop->run();
    }

    /** @return list<Message> the error-flagged rows of $host's transcript */
    private static function flaggedRows(SessionHost $host): array
    {
        return array_values(array_filter(
            $host->history(),
            static fn (Message $m): bool => $m->error,
        ));
    }

    /**
     * A running interactive shell whose send queue $gate holds, so a
     * `/shells send` to it waits on the loop the way one behind a relay does.
     *
     * @return array{0: string, 1: Deferred}
     */
    private function heldShell(BackgroundShellRegistry $registry): array
    {
        $start = $registry->startInteractive('cat', 'headless send', 80, 24);
        self::assertTrue($start['ok']);
        $id = (string) $start['shell']['id'];
        $gate = new Deferred();
        ShellsCommand::sequenced($registry, $id, static fn (): PromiseInterface => $gate->promise());

        return [$id, $gate];
    }

    /** Run the shared loop for $seconds, then stop it; the timer bounds the run. */
    private function runLoopFor(float $seconds): void
    {
        $loop = Loop::get();
        $loop->addTimer($seconds, static function () use ($loop): void {
            $loop->stop();
        });
        $loop->run();
    }

    /**
     * @param list<Message> $history
     */
    private function host(
        ?PermissionGate $gate = null,
        array $history = [],
        ?string $root = null,
        ?\SugarCraft\Code\Backend $backend = null,
        array $commands = [],
        ?\SugarCraft\Code\Agents\AgentManager $agentManager = null,
        ?BackgroundShellRegistry $shells = null,
    ): SessionHost {
        $workspace = WorkspaceContext::new(
            root: $root,
            sessionStore: $this->store,
            permissionGate: $gate,
            backend: $backend ?? new EchoBackend(),
            agentManager: $agentManager,
        );
        if ($shells !== null) {
            $workspace = $workspace->withService(BackgroundShellRegistry::class, $shells);
        }

        return SessionHost::new(
            's',
            $workspace,
            history: $history,
            customCommands: $commands,
        );
    }

    /** A project root beside (never around) the session store. */
    private function project(): string
    {
        $root = $this->dir . '/project';
        if (!is_dir($root)) {
            mkdir($root, 0700);
        }

        return $root;
    }

    /**
     * Run the shared loop until $done says so — by default, until $host lets
     * go of the session — bounded.
     *
     * @param (\Closure(SessionHost): bool)|null $done
     */
    private function drain(SessionHost $host, ?\Closure $done = null): void
    {
        $done ??= static fn (SessionHost $h): bool => !$h->isBusy();
        $loop = Loop::get();
        $poll = $loop->addPeriodicTimer(0.01, static function () use ($host, $loop, $done): void {
            if ($done($host)) {
                $loop->stop();
            }
        });
        $guard = $loop->addTimer(15.0, static fn () => $loop->stop());
        $loop->run();
        $loop->cancelTimer($poll);
        $loop->cancelTimer($guard);

        self::assertTrue($done($host), 'the off-loop work settled');
    }

    /**
     * @param list<Message> $rows
     * @return list<array{0: string, 1: string, 2: bool}>
     */
    private static function rows(array $rows): array
    {
        return array_map(static fn (Message $m): array => [$m->role->value, $m->content, $m->uiOnly], $rows);
    }
}
