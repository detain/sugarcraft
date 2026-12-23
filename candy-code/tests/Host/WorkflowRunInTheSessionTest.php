<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Host;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use React\EventLoop\Loop;
use SugarCraft\Code\Agents\AgentWorkerPool;
use SugarCraft\Code\Agents\EngineExecutor;
use SugarCraft\Code\Backend\EngineBackend;
use SugarCraft\Code\Backend\PendingAsk;
use SugarCraft\Code\Chat;
use SugarCraft\Code\Host\ChatApproval;
use SugarCraft\Code\Host\SessionEvent;
use SugarCraft\Code\Host\SessionHost;
use SugarCraft\Code\Host\SubmitOptions;
use SugarCraft\Code\Host\TurnTicket;
use SugarCraft\Code\Host\WorkspaceContext;
use SugarCraft\Code\Hooks\BuiltIn\PermissionGateHook;
use SugarCraft\Code\Hooks\HookManager;
use SugarCraft\Code\Hooks\HookRegistry;
use SugarCraft\Code\Message;
use SugarCraft\Code\Permissions\PermissionGate;
use SugarCraft\Code\Permissions\PermissionMode;
use SugarCraft\Code\Permissions\PermissionReply;
use SugarCraft\Code\Permissions\StopAtRefusal;
use SugarCraft\Code\Protocol\SessionFeed;
use SugarCraft\Code\Providers\CompleteRequest;
use SugarCraft\Code\Providers\CompleteResponse;
use SugarCraft\Code\Renderer;
use SugarCraft\Code\Session\EnhancedSessionStore;
use SugarCraft\Code\Tests\Host\Support\GuardedSession;
use SugarCraft\Code\Tests\Host\Support\MarkerTool;
use SugarCraft\Code\Tests\Server\Support\ProtocolFixture;
use SugarCraft\Code\Tests\Support\ScriptedProvider;
use SugarCraft\Code\Tools\Tool;
use SugarCraft\Code\Tools\ToolCall;
use SugarCraft\Code\Tools\ToolResult;
use SugarCraft\Code\App\ToolEventPumpMsg;
use SugarCraft\Code\Workflows\WorkflowEngine;
use SugarCraft\Code\Workflows\WorkflowRegistry;
use SugarCraft\Core\AsyncCmd;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Plugins\Authorization\ApproveLevel;

/**
 * `/workflow run --wait` in a session a server holds: its stages run on the
 * session's own backend, and what their agents ask is put to the session, as
 * in the terminal.
 */
final class WorkflowRunInTheSessionTest extends TestCase
{
    private const ONE = "name: ship\nstages:\n  - {name: build, prompt: 'build it'}\n";

    private const TWO = "name: ship\nstages:\n  - name: build\n    type: parallel\n    agents:\n      - {name: left, prompt: go left}\n      - {name: right, prompt: go right}\n";

    private const NEXT = "name: ship\nstages:\n  - {name: build, prompt: 'build it'}\n  - {name: check, prompt: 'check it'}\n  - {name: log, always: true, prompt: 'log it'}\n";

    private string $dir;

    private EnhancedSessionStore $store;

    private WorkflowEngine $engine;

    protected function setUp(): void
    {
        if (!\function_exists('pcntl_fork')) {
            self::markTestSkipped('needs pcntl_fork()');
        }
        $this->dir = sys_get_temp_dir() . '/cc_wf_session_' . bin2hex(random_bytes(6));
        mkdir($this->dir . '/project', 0o700, true);
        mkdir($this->dir . '/workflows', 0o700, true);
        $this->store = new EnhancedSessionStore($this->dir . '/session.db');
        $this->engine = new WorkflowEngine(new WorkflowRegistry($this->dir . '/workflows'), new AgentWorkerPool(null, forkedExecutor: new EngineExecutor()));
    }

    protected function tearDown(): void
    {
        ProtocolFixture::removeTree($this->dir);
    }

    public function testAStageRunsOnTheBackendOfItsSession(): void
    {
        $this->save(self::ONE);
        $host = $this->host('a', new ScriptedProvider([new CompleteResponse(content: 'built by the session')]));

        self::assertSame(TurnTicket::HANDLED, $host->submit('/workflow run --wait ship')->admitted);
        self::assertTrue($host->isBusy(), 'the run is a turn of the session');
        $this->until($host, static fn (): bool => !$host->isBusy());

        self::assertStringContainsString("Workflow 'ship' completed", self::text($host->history()));
        self::assertStringNotContainsString('no session engine', self::text($host->history()));
    }

    public function testAQuestionOfAStageIsPutToTheSessionAndItsAnswerGoesBack(): void
    {
        $this->save(self::ONE);
        $host = $this->host('a', self::asking());
        $heard = [];
        $host->onEvent(static function (SessionEvent $event) use (&$heard): void {
            if (str_starts_with($event->type, 'permission.')) {
                $heard[] = [$event->type, $event->payload()['askId'] ?? null];
            }
        });
        $host->submit('/workflow run --wait ship');
        $this->until($host, static fn (): bool => $host->pendingAsks() !== []);

        $ask = $host->pendingAsks()[0];
        self::assertSame(['touch', 'coder'], [$ask->tool, $ask->askedBy()?->agentName]);
        self::assertSame([], $this->touched(), 'nothing runs before the answer');
        $host->answer($ask->askId, PermissionReply::Once, byUser: true);
        $this->until($host, static fn (): bool => !$host->isBusy());

        self::assertSame(['touched'], $this->touched());
        self::assertSame([[SessionEvent::PERMISSION_REQUESTED, $ask->askId], [SessionEvent::PERMISSION_RESOLVED, $ask->askId]], $heard);
        self::assertStringContainsString("Workflow 'ship' completed", self::text($host->history()));
    }

    /** A run is no turn whose start and end say how the session stands. */
    public function testARunSaysWhenItTakesTheSessionAndWhenItLetsGo(): void
    {
        $this->save(self::ONE);
        foreach (['answered', 'stopped'] as $way) {
            $host = $this->host($way, self::asking());
            $feed = SessionFeed::attach($host, Loop::get());
            $heard = [];
            $host->onEvent(static function (SessionEvent $event) use (&$heard): void {
                if ($event->type === SessionEvent::SESSION_STATUS) {
                    $heard[] = $event->payload()['status'];
                }
            });
            $host->submit('/workflow run --wait ship');
            self::assertSame('busy', $feed->status());
            $this->until($host, static fn (): bool => $host->pendingAsks() !== []);
            self::assertSame('waiting_permission', $feed->status());

            $way === 'stopped' ? $host->cancel() : $host->answer($host->pendingAsks()[0]->askId, PermissionReply::Once, byUser: true);
            $this->until($host, static fn (): bool => !$host->isBusy());

            self::assertSame('idle', $feed->status(), $way);
            self::assertSame(['busy', 'idle'], [$heard[0], $heard[array_key_last($heard)]], $way);
            Loop::run();
        }
    }

    public function testARefusedQuestionRunsNothingAndTheAgentIsToldWhoRefused(): void
    {
        $this->save(self::ONE);
        $said = $this->dir . '/said';
        $host = $this->host('a', self::asking(static function (CompleteRequest $request) use ($said): void {
            file_put_contents($said, serialize($request->messages));
        }));
        $host->submit('/workflow run --wait ship');
        $this->until($host, static fn (): bool => $host->pendingAsks() !== []);

        $host->answer($host->pendingAsks()[0]->askId, PermissionReply::Reject, 'not on a Friday', byUser: true);
        $this->until($host, static fn (): bool => !$host->isBusy());

        self::assertSame([], $this->touched());
        self::assertStringContainsString('the user said: not on a Friday', (string) file_get_contents($said));
    }

    /** One prompt at a time, and an "always" given to one agent holds for its siblings. */
    public function testAnAlwaysAnswersTheOtherAgentsOfTheRun(): void
    {
        $this->save(self::TWO);
        $host = $this->host('a', self::asking());
        $host->submit('/workflow run --wait ship');
        $this->until($host, static fn (): bool => $host->pendingAsks() !== []);
        self::assertCount(1, $host->pendingAsks());

        $host->answer($host->pendingAsks()[0]->askId, PermissionReply::Always, byUser: true);
        $this->until($host, static function () use ($host): bool {
            if ($host->pendingAsks() !== []) {
                self::fail('it asked again');
            }

            return !$host->isBusy();
        });

        self::assertSame(['touched', 'touched'], $this->touched());
    }

    /** @return iterable<string, array{bool, bool}> whether a person started the run, and whether it was stopped before */
    public static function takenAway(): iterable
    {
        yield 'the session is guarded' => [false, false];
        yield 'the session is guarded while closing stages are left' => [false, true];
        yield 'the person may do nothing any more' => [true, false];
        yield 'the person may do nothing any more while closing stages are left' => [true, true];
    }

    /** One cancel leaves the closing stages to run, which here would be with rights that are gone. */
    #[DataProvider('takenAway')]
    public function testClosingStagesDoNotRunOnRightsThatAreTakenAway(bool $guarded, bool $stopped): void
    {
        $this->save(self::NEXT);
        $host = $this->host('a', self::asking());
        $policy = GuardedSession::policy(['*'], commands: ['workflow'], approve: ApproveLevel::Any);
        $jane = $guarded ? $host->authorize(GuardedSession::person('Jane'), $policy) : null;
        $host->submit('/workflow run --wait ship', SubmitOptions::new()->withApproval($guarded ? ChatApproval::Named : null)->withAuthorization($jane));
        $this->until($host, static fn (): bool => $host->pendingAsks() !== []);
        if ($stopped) {
            $host->cancel();
            self::assertTrue($host->isBusy(), 'its closing stage is still to come');
        }

        $host->authorize(GuardedSession::person('Jane'), GuardedSession::policy());

        self::assertFalse($host->isBusy());
        $this->until($host, static fn (): bool => str_contains(self::text($host->history()), "Workflow 'ship' cancelled"));
        Loop::run();
        self::assertSame([], $host->pendingAsks());
        self::assertSame([], $this->touched());
    }

    public function testInAGuardedSessionTheRunIsThePersonsWhoStartedIt(): void
    {
        $this->save(self::TWO);
        $host = $this->host('a', self::asking());
        $nothing = $host->authorize(GuardedSession::person('John'), GuardedSession::policy(['Workflow'], commands: ['workflow'], approve: ApproveLevel::Any));
        self::assertSame(TurnTicket::HANDLED, $host->submit('/workflow run --wait ship', SubmitOptions::new()->withApproval(ChatApproval::Named)->withAuthorization($nothing))->admitted);
        $this->until($host, static fn (): bool => !$host->isBusy());
        self::assertSame([], $this->touched());

        $jane = $host->authorize(GuardedSession::person('Jane'), GuardedSession::policy(['*'], commands: ['workflow'], approve: ApproveLevel::Any));
        self::assertSame(TurnTicket::HANDLED, $host->submit('/workflow run --wait ship', SubmitOptions::new()->withApproval(ChatApproval::Named)->withAuthorization($jane))->admitted);
        $this->until($host, static fn (): bool => $host->pendingAsks() !== []);
        self::assertSame('user-jane', $host->pendingAsks()[0]->principalId());
        self::assertSame($jane, $host->access()->askedFor($host->pendingAsks()[0]));
        $host->answer($host->pendingAsks()[0]->askId, PermissionReply::Always, byUser: true);
        $this->until($host, static fn (): bool => !$host->isBusy() || $host->pendingAsks() !== []);

        self::assertSame(['touched', 'touched'], $this->touched());
    }

    /** Two agents whose providers number their calls alike ask two questions, not one twice. */
    public function testTheSameCallOfTwoAgentsIsTwoQuestions(): void
    {
        $this->save(self::TWO);
        $host = $this->host('a', self::asking());
        $host->submit('/workflow run --wait ship');
        $answered = [];
        foreach ([1, 2] as $_) {
            $this->until($host, static fn (): bool => $host->pendingAsks() !== []);
            $ask = $host->pendingAsks()[0];
            $answered[$ask->askId] = $ask->askedBy()?->agentName;
            $host->answer($ask->askId, PermissionReply::Once, byUser: true);
        }
        $this->until($host, static fn (): bool => !$host->isBusy());

        self::assertCount(2, $answered);
        self::assertEqualsCanonicalizing(['left', 'right'], array_values($answered));
        self::assertSame(['touched', 'touched'], $this->touched());
    }

    /** No agent of the run reads what is sent to the session meanwhile. */
    public function testAMessageSentDuringARunWaitsForItsEndAndIsNotSaidToSteerIt(): void
    {
        $this->save(self::ONE);
        $host = $this->host('a', self::asking());
        $heard = [];
        $host->onEvent(static function (SessionEvent $event) use (&$heard): void {
            $heard[] = $event->type;
        });
        $host->submit('/workflow run --wait ship');
        $this->until($host, static fn (): bool => $host->pendingAsks() !== []);

        self::assertSame(TurnTicket::QUEUED, $host->submit('and then?')->admitted);
        $host->answer($host->pendingAsks()[0]->askId, PermissionReply::Reject, byUser: true);
        $this->until($host, static function () use ($host): bool {
            foreach ($host->pendingAsks() as $ask) {
                $host->answer($ask->askId, PermissionReply::Reject, byUser: true);
            }

            return !$host->isBusy();
        });

        self::assertNotContains(SessionEvent::TURN_STEERED, $heard);
        self::assertSame(1, substr_count(self::text($host->history()), 'and then?'));
        Loop::run();
    }

    public function testStopWithdrawsTheQuestionAndFreesTheSession(): void
    {
        $this->save(self::ONE);
        $host = $this->host('a', self::asking());
        $host->submit('/workflow run --wait ship');
        $this->until($host, static fn (): bool => $host->pendingAsks() !== []);
        $askId = $host->pendingAsks()[0]->askId;
        $settled = [];
        $host->onEvent(static function (SessionEvent $event) use (&$settled): void {
            if ($event->type === SessionEvent::PERMISSION_RESOLVED) {
                $settled[] = $event->payload()['askId'];
            }
        });

        self::assertTrue($host->cancel());

        self::assertFalse($host->isBusy());
        self::assertSame([], $host->pendingAsks());
        self::assertTrue($host->resolution($askId)?->cancelled);
        self::assertSame([$askId], $settled, 'told once');
        $this->until($host, static fn (): bool => str_contains(self::text($host->history()), "Workflow 'ship' cancelled"));
        // Until its agent is killed and reaped, which leaves nothing armed.
        Loop::run();
        self::assertSame([], $this->touched());
    }

    /** What "Reject & stop" and "Stop after this step" of a client do. */
    public function testASoftCancelEndsTheRunAfterTheStepUnderWay(): void
    {
        $this->save(self::NEXT);
        foreach (['refused' => PermissionReply::Reject, 'allowed' => PermissionReply::Once] as $way => $reply) {
            $host = $this->host($way, self::asking());
            $other = $this->host("beside {$way}", self::asking());
            $host->submit('/workflow run --wait ship');
            $this->until($host, static fn (): bool => $host->pendingAsks() !== []);

            self::assertFalse($other->cancelSoft(), 'the run is not of that session');
            self::assertTrue($host->cancelSoft());
            $host->answer($host->pendingAsks()[0]->askId, $reply, byUser: true);
            $asked = [];
            $this->until($host, static function () use ($host, &$asked): bool {
                foreach ($host->pendingAsks() as $ask) {
                    $asked[] = $ask->askedBy()?->agentName;
                    $host->answer($ask->askId, PermissionReply::Reject, byUser: true);
                }

                return !$host->isBusy();
            });

            self::assertCount(1, $asked, 'only the closing stage asks after it');
            $said = self::text($host->history());
            self::assertStringContainsString("Workflow 'ship' cancelled", $said);
            self::assertStringContainsString('You stopped it', $said);
            self::assertSame(1, preg_match('/`\/workflow resume ([^`]+)`/', $said, $id));
            $record = json_decode((string) file_get_contents($this->dir . '/workflows/.running/ship.json'), true);
            self::assertSame([$id[1], ['build']], [$record['workflowId'], array_column($record['stageResults'], 'stageName')]);
            unlink($this->dir . '/workflows/.running/ship.json');
        }
        self::assertSame(['touched'], $this->touched());
    }

    /** The one that was refused is over with that, and nobody sees a question of the other one. */
    public function testAfterRejectAndStopNoAgentAsksAnythingMore(): void
    {
        $this->save(self::TWO . "  - {name: log, always: true, prompt: 'log it'}\n");
        $said = $this->dir . '/said';
        $host = $this->host('a', self::asksOnAndOn(static function (CompleteRequest $request) use ($said): void {
            file_put_contents($said, json_encode(serialize($request->messages)) . "\n", FILE_APPEND | LOCK_EX);
        }));
        $host->submit('/workflow run --wait ship');
        $this->until($host, static fn (): bool => $host->pendingAsks() !== []);

        self::assertNull($host->rejectAndStop('another'));
        self::assertNotNull($host->rejectAndStop($host->pendingAsks()[0]->askId, byUser: true));
        $asked = [];
        $this->until($host, static function () use ($host, &$asked): bool {
            foreach ($host->pendingAsks() as $ask) {
                $asked[] = $ask->askedBy()?->agentName;
                $host->answer($ask->askId, PermissionReply::Once, byUser: true);
            }

            return !$host->isBusy();
        });

        self::assertSame(['coder', 'coder', 'coder'], $asked, 'a closing stage was not what the user refused');
        self::assertCount(3, $this->touched());
        $record = json_decode((string) file_get_contents($this->dir . '/workflows/.running/ship.json'), true);
        self::assertSame([], array_column($record['stageResults'], 'stageName'), 'a resume starts the stage again');
        $history = self::text($host->history());
        self::assertStringContainsString('You stopped it', $history);
        self::assertStringContainsString(EngineExecutor::REFUSED_AND_STOPPED, $history);
        $requests = (string) file_get_contents($said);
        self::assertSame(2, substr_count($requests, "\n"), 'the closing agent goes on after an answer, the others end');
        self::assertDoesNotMatchRegularExpression('/go (left|right)/', $requests);
    }

    /** A turn has the step it is in to end, which may hold more calls. */
    public function testAfterRejectAndStopATurnAsksNothingMore(): void
    {
        $said = $this->dir . '/said';
        $host = $this->host('a', self::asksOnAndOn(static function () use ($said): void {
            file_put_contents($said, '.', FILE_APPEND);
        }));
        $host->submit('go');
        $this->until($host, static fn (): bool => $host->pendingAsks() !== []);

        $host->rejectAndStop($host->pendingAsks()[0]->askId, byUser: true);
        $this->until($host, static function () use ($host): bool {
            self::assertSame([], $host->pendingAsks());

            return !$host->isBusy();
        });

        self::assertSame([], $this->touched());
        self::assertFileDoesNotExist($said, 'the model is not asked again');
        self::assertStringContainsString(StopAtRefusal::REFUSED_UNSEEN, self::text($host->history()));
    }

    /** No turn.completed ends it, and the queue may hold the next run. */
    public function testEveryClientHearsThatTheRunIsToStopAndThatItHas(): void
    {
        $this->save(self::ONE);
        $host = $this->host('a', self::asking());
        $heard = [];
        $host->onEvent(static function (SessionEvent $event) use (&$heard): void {
            if (\in_array($event->type, [SessionEvent::TURN_STOPPING, SessionEvent::SESSION_STATUS], true)) {
                $heard[] = $event->payload()['status'] ?? $event->type;
            }
        });
        $feed = SessionFeed::attach($host, Loop::get());
        $host->submit('/workflow run --wait ship');
        $host->submit('/workflow run --wait ship');
        $this->until($host, static fn (): bool => $host->pendingAsks() !== []);

        $host->cancelSoft();
        $host->cancelSoft();
        self::assertTrue($feed->snapshot()['stopping'] ?? null);
        $host->answer($host->pendingAsks()[0]->askId, PermissionReply::Reject, byUser: true);
        $this->until($host, static fn (): bool => $host->pendingAsks() !== []);
        self::assertArrayNotHasKey('stopping', $feed->snapshot(), 'the next run was not asked');
        $host->answer($host->pendingAsks()[0]->askId, PermissionReply::Reject, byUser: true);
        $this->until($host, static fn (): bool => !$host->isBusy());

        self::assertSame(['busy', 'waiting_permission', SessionEvent::TURN_STOPPING, 'busy', 'idle', 'busy', 'waiting_permission', 'busy', 'idle'], $heard);
    }

    /** The engine is one for all sessions of a server. */
    public function testASecondSessionsRunIsRefusedAndTheFirstKeepsItsBackendAndItsQuestions(): void
    {
        $this->save(self::ONE);
        $first = $this->host('a', self::asking());
        $second = $this->host('b', new ScriptedProvider([new CompleteResponse(content: 'the other one')]));
        $first->submit('/workflow run --wait ship');
        $this->until($first, static fn (): bool => $first->pendingAsks() !== []);

        $second->submit('/workflow run --wait ship');
        $this->until($second, static fn (): bool => !$second->isBusy());
        self::assertStringContainsString('already running', self::text($second->history()));

        $first->answer($first->pendingAsks()[0]->askId, PermissionReply::Once, byUser: true);
        $this->until($first, static fn (): bool => !$first->isBusy());

        self::assertSame(['touched'], $this->touched());
        self::assertSame([], $second->pendingAsks());
        self::assertStringContainsString("Workflow 'ship' completed", self::text($first->history()));
    }

    /** An agent that waits for a person is not one that went silent. */
    public function testAnAgentThatWaitsForAnAnswerIsNotTakenForAStalledOne(): void
    {
        $this->save("name: ship\nstages:\n  - {name: build, prompt: 'build it', stallTimeout: 1}\n");
        $host = $this->host('a', self::asking());
        $host->submit('/workflow run --wait ship');
        $this->until($host, static fn (): bool => $host->pendingAsks() !== []);
        $waited = false;
        Loop::addTimer(1.5, static function () use (&$waited): void {
            $waited = true;
        });
        $this->until($host, static function () use (&$waited): bool {
            return $waited;
        });

        $host->answer($host->pendingAsks()[0]->askId, PermissionReply::Once, byUser: true);
        $this->until($host, static fn (): bool => !$host->isBusy());

        self::assertSame(['touched'], $this->touched());
        self::assertStringContainsString("Workflow 'ship' completed", self::text($host->history()));
    }

    public function testTheTerminalPutsTheQuestionInItsPrompt(): void
    {
        $this->save(self::ONE);
        [$chat, $done] = $this->askedInTheTerminal();
        $prompt = $chat->pendingPermission();
        self::assertInstanceOf(PendingAsk::class, $prompt?->pendingAsk);
        self::assertSame('touch', $prompt->pendingAsk->tool);

        $prompt->pendingAsk->reply(PermissionReply::Once, byUser: true);
        $this->loop(static fn (): bool => $done->count() > 0);
        [$chat] = $chat->update(new ToolEventPumpMsg());

        self::assertNull($chat->pendingPermission(), 'the prompt goes with its question');
        self::assertSame(['touched'], $this->touched());
    }

    public function testRejectAndStopInTheTerminalEndsTheRun(): void
    {
        $this->save(str_replace(', always: true', '', self::NEXT));
        [$chat, $done] = $this->askedInTheTerminal(self::asksOnAndOn());

        [$chat] = $chat->update(new KeyMsg(KeyType::Char, 'x'));
        self::assertStringContainsString('stopping · Esc to cancel now', Renderer::render($chat));
        $this->loop(static function () use (&$chat, $done): bool {
            [$chat] = $chat->update(new ToolEventPumpMsg());
            if ($chat->pendingPermission() !== null) {
                self::fail('nothing may ask any more');
            }

            return $done->count() > 0;
        });
        [$chat] = $chat->update($done[0]);

        self::assertStringContainsString('You stopped it', self::text($chat->history));
        self::assertFalse($chat->inFlight);
        self::assertSame([], $this->touched());
    }

    // ── fixtures ───────────────────────────────────────────────────────

    /**
     * A chat that has run ship and shows the question of its first stage.
     *
     * @return array{0: Chat, 1: \ArrayObject<int, object>} the chat, and where the message that ends the run goes
     */
    private function askedInTheTerminal(?ScriptedProvider $provider = null): array
    {
        $chat = new Chat(inputBuf: '/workflow run --wait ship', backend: $this->backend($provider ?? self::asking()), workflowEngine: $this->engine, projectRoot: $this->dir . '/project');
        [$chat, $cmd] = $chat->update(new KeyMsg(KeyType::Enter));
        self::assertInstanceOf(\Closure::class, $cmd);
        $msg = $cmd();
        self::assertInstanceOf(AsyncCmd::class, $msg);
        $done = new \ArrayObject();
        $msg->promise->then(static function (object $settled) use ($done): void {
            $done->append($settled);
        });
        $this->loop(static function () use (&$chat): bool {
            [$chat] = $chat->update(new ToolEventPumpMsg());

            return $chat->pendingPermission() !== null;
        });

        return [$chat, $done];
    }

    /** A model that calls `touch` first and ends its turn on whatever came back. */
    private static function asking(?\Closure $heard = null): ScriptedProvider
    {
        return new ScriptedProvider([
            new CompleteResponse(content: '', toolCalls: [new ToolCall('call_0', 'touch', ['path' => 'x'])]),
            static function (CompleteRequest $request) use ($heard): CompleteResponse {
                $heard === null || $heard($request);

                return new CompleteResponse(content: 'done');
            },
        ]);
    }

    /** A model that calls `touch` twice, then once more, whatever came back. */
    private static function asksOnAndOn(?\Closure $heard = null): ScriptedProvider
    {
        $goesOn = static fn (CompleteResponse $with): \Closure => static function (CompleteRequest $request) use ($heard, $with): CompleteResponse {
            $heard === null || $heard($request);

            return $with;
        };
        $call = static fn (string $path): ToolCall => new ToolCall("call_{$path}", 'touch', ['path' => $path]);

        return new ScriptedProvider([
            new CompleteResponse(content: '', toolCalls: [$call('x'), $call('y')]),
            $goesOn(new CompleteResponse(content: '', toolCalls: [$call('z')])),
            $goesOn(new CompleteResponse(content: 'done')),
        ]);
    }

    private function backend(ScriptedProvider $provider): EngineBackend
    {
        $gate = new PermissionGate(PermissionMode::Default);
        $hooks = new HookManager(new HookRegistry());
        $hooks->register(new PermissionGateHook($gate));

        return EngineBackend::new($provider, 'm')
            ->withHooks($hooks)
            ->withPermissionGate($gate)
            ->withRoot($this->dir . '/project')
            ->withTools([self::tool($this->dir . '/touched'), MarkerTool::named('Workflow', $this->dir)]);
    }

    private function host(string $session, ScriptedProvider $provider): SessionHost
    {
        $this->store->createSession($session, 'p', 'm');

        return SessionHost::new($session, WorkspaceContext::new(
            root: $this->dir . '/project',
            sessionStore: $this->store,
            backend: $this->backend($provider),
            workflowEngine: $this->engine,
        ), customCommands: []);
    }

    private function save(string $yaml): void
    {
        file_put_contents($this->dir . '/workflows/ship.yaml', $yaml);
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
                file_put_contents($this->file, "touched\n", FILE_APPEND | LOCK_EX);

                return new ToolResult('call_0', 'touched');
            }
        };
    }

    /** @return list<string> */
    private function touched(): array
    {
        return is_file($this->dir . '/touched') ? (array) file($this->dir . '/touched', FILE_IGNORE_NEW_LINES) : [];
    }

    /** @param list<Message> $history */
    private static function text(array $history): string
    {
        return implode("\n", array_map(static fn (Message $m): string => $m->content, $history));
    }

    /** @param \Closure(): bool $done */
    private function until(SessionHost $host, \Closure $done): void
    {
        $this->loop(static function () use ($host, $done): bool {
            $host->pump();

            return $done();
        });
    }

    /** @param \Closure(): bool $done */
    private function loop(\Closure $done): void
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
        self::assertTrue($met, 'it came to that');
    }
}
