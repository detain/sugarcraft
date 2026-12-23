<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Host;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Agents\Live\AgentMessage;
use SugarCraft\Code\Agents\Live\MessageMode;
use SugarCraft\Code\Agents\Live\SessionMailbox;
use SugarCraft\Code\Backend\EngineBackend;
use SugarCraft\Code\Background\ScheduleRegistry;
use SugarCraft\Code\Goal\GoalMode;
use SugarCraft\Code\Goal\GoalState;
use SugarCraft\Code\Host\ChatApproval;
use SugarCraft\Code\Host\Commands\CommandEffect;
use SugarCraft\Code\Host\Commands\CommandResult;
use SugarCraft\Code\Host\SessionEvent;
use SugarCraft\Code\Host\SessionHost;
use SugarCraft\Code\Host\SubmitOptions;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Message;
use SugarCraft\Code\Protocol\RpcError;
use SugarCraft\Code\Providers\CompleteResponse;
use SugarCraft\Code\Tests\Host\Support\GuardedSession;
use SugarCraft\Code\Tests\Support\ScriptedProvider;
use SugarCraft\Code\Tools\BuiltIn\Bash;
use SugarCraft\Plugins\Authorization\ApproveLevel;
use SugarCraft\Plugins\Host\AuthorizesSessions;

/**
 * Jane may use the shell and John may not, and they talk in one session. No
 * matter when John's words arrive, they are done with what John may do.
 */
final class TwoPeopleOneSessionTest extends TestCase
{
    private GuardedSession $chat;

    private ScheduleRegistry $schedules;

    private string $jane;

    private string $john;

    protected function setUp(): void
    {
        $judge = new ScriptedProvider([new CompleteResponse(content: '{"complete": false, "score": 10, "missing": ["more"]}')]);
        $this->schedules = ScheduleRegistry::inMemory();
        $this->chat = GuardedSession::open(static fn (string $root): array => [new Bash($root)], workspace: ['titleBackend' => EngineBackend::new($judge, 'judge')], services: [ScheduleRegistry::class => $this->schedules]);
        $this->authorize();
    }

    protected function tearDown(): void
    {
        $this->chat->close();
    }

    private function authorize(): void
    {
        $this->jane = $this->chat->authorize('Jane', GuardedSession::policy(['Bash'], commands: ['goal', 'loop', 'schedules'], approve: ApproveLevel::Any));
        $this->john = $this->chat->authorize('John', GuardedSession::policy(['Read'], commands: ['schedules']));
    }

    private static function touch(string $file): string
    {
        return 'CALL Bash {"command":"touch ' . $file . '"}';
    }

    /** Whether Jane's words were done and John's were not. */
    private function onlyJanes(): void
    {
        $this->chat->release();
        $this->chat->settle();
        self::assertTrue($this->chat->has('jane'), implode("\n", $this->chat->transcript()));
        self::assertFalse($this->chat->has('john'));
    }

    /** A turn nobody is written down for could be spoken into, stopped or answered by the wrong person. */
    public function testATurnIsTakenInOnePlaceThatSaysForWhom(): void
    {
        $takes = [];
        foreach ([\dirname(__DIR__, 2) . '/src/Host/SessionHost.php', ...glob(\dirname(__DIR__, 2) . '/src/Host/SessionHost/*.php') ?: []] as $file) {
            preg_match_all('/\$this->turn = (?!null;).*/', (string) file_get_contents($file), $found);
            array_push($takes, ...array_map(static fn (string $line): string => basename($file) . ': ' . $line, $found[0]));
        }

        self::assertSame(['SessionPeople.php: $this->turn = $turn;'], $takes);
    }

    public function testEachMessageRunsWithWhatItsSenderMayDo(): void
    {
        $this->chat->send(self::touch('jane'), $this->jane);
        $this->chat->settle();
        $this->chat->send(self::touch('john'), $this->john);

        $this->onlyJanes();
        self::assertStringContainsString('Access policy does not allow Bash', implode("\n", $this->chat->transcript()));
    }

    public function testAMessageThatWaitedForAnotherPersonsTurnIsStillItsSendersOwn(): void
    {
        $this->chat->hold();
        self::assertSame('started', $this->chat->send("WAIT\n" . self::touch('jane'), $this->jane)['admitted']);
        self::assertSame('queued', $this->chat->send(self::touch('john'), $this->john)['admitted']);
        self::assertSame('queued', $this->chat->send('!touch john', $this->john)['admitted']);

        $this->onlyJanes();
    }

    public function testAPersonWhoMayMoreIsNotHeldToWhoWasFirst(): void
    {
        $this->chat->hold();
        $this->chat->send("WAIT\n" . self::touch('john'), $this->john);
        $this->chat->send(self::touch('jane'), $this->jane);

        $this->onlyJanes();
    }

    /** @return iterable<string, array{string}> */
    public static function deliveries(): iterable
    {
        yield 'steer' => ['steer'];
        yield 'interrupt' => ['interrupt'];
        yield 'queue' => ['queue'];
    }

    #[DataProvider('deliveries')]
    public function testNobodySpeaksIntoAnotherPersonsTurn(string $delivery): void
    {
        $this->chat->hold();
        $this->chat->send("WAIT\n" . self::touch('jane'), $this->jane);
        $sent = $this->chat->send(self::touch('john'), $this->john, delivery: $delivery);

        self::assertSame('queued', $sent['admitted'] ?? null);
        self::assertSame([], $this->chat->events(SessionEvent::TURN_STEERED));
        $this->onlyJanes();
    }

    public function testAPersonStillSpeaksIntoTheirOwnTurn(): void
    {
        $this->chat->hold();
        $this->chat->send('WAIT', $this->jane);

        self::assertSame('steered', $this->chat->send('and this', $this->jane, delivery: 'steer')['admitted']);
        $this->chat->release();
        $this->chat->settle();
    }

    public function testMessagesThatWaitTogetherAreNotOnePersons(): void
    {
        $this->chat->hold();
        $this->chat->send('WAIT', $this->jane);
        $this->chat->send(self::touch('john'), $this->john);
        $this->chat->send(self::touch('jane'), $this->jane);
        $this->chat->send(self::touch('john'), $this->john);

        $this->onlyJanes();
    }

    public function testARestartForgetsWhoIsWho(): void
    {
        $this->chat->hold();
        $this->chat->send('WAIT', $this->jane);
        $this->chat->send(self::touch('jane'), $this->jane);
        $this->chat->forget();
        $this->chat->release();
        $this->chat->settle();
        self::assertFalse($this->chat->has('jane'));

        $refused = $this->chat->send(self::touch('john'), $this->jane);
        self::assertInstanceOf(RpcError::class, $refused);
        self::assertSame(AuthorizesSessions::UNKNOWN, $refused->kind);
        $this->authorize();
        $this->chat->send(self::touch('john'), $this->john);
        $this->chat->settle();
        $this->chat->send(self::touch('jane'), $this->jane);
        $this->onlyJanes();
    }

    public function testAChangedPolicyEndsThePersonsTurnAndHoldsForWhatWaits(): void
    {
        $this->chat->hold();
        $this->chat->send("WAIT\n" . self::touch('running'), $this->jane);
        $this->chat->send(self::touch('waiting'), $this->jane);
        $this->chat->send(self::touch('john'), $this->john);
        $this->chat->authorize('Jane', GuardedSession::policy(['Read']));
        $this->chat->reap();
        $this->chat->release();
        $this->chat->settle();
        $this->chat->reap();

        self::assertFalse($this->chat->has('running'));
        self::assertFalse($this->chat->has('waiting'));
        self::assertFalse($this->chat->has('john'));
        self::assertContains(Lang::t('host.access.changed', ['name' => 'Jane']), $this->chat->transcript());
    }

    public function testTheSamePolicyAgainLeavesTheTurnAlone(): void
    {
        $this->chat->hold();
        $this->chat->send("WAIT\n" . self::touch('jane'), $this->jane);
        $this->authorize();

        self::assertTrue($this->chat->session()->isBusy());
        $this->onlyJanes();
    }

    public function testAnotherAccountOfThePersonEndsWhatTheOldOneStarted(): void
    {
        $this->chat->hold();
        $this->chat->send("WAIT\n" . self::touch('running'), $this->jane);
        $this->chat->send(self::touch('waiting'), $this->jane);
        $this->chat->authorize('Jane', GuardedSession::policy(['Bash'], commands: ['goal', 'loop', 'schedules'], approve: ApproveLevel::Any), account: 'account-other');
        $this->chat->reap();
        $this->chat->release();
        $this->chat->settle();
        $this->chat->reap();

        self::assertFalse($this->chat->has('running'));
        self::assertFalse($this->chat->has('waiting'));
    }

    public function testOnlyTheirOwnTurnIsAPersonsToStop(): void
    {
        $this->chat->hold();
        $this->chat->send("WAIT\n" . self::touch('jane'), $this->jane);
        $this->chat->send('later', $this->jane);

        foreach (['hard', 'soft'] as $mode) {
            $refused = $this->chat->cancel($this->john, $mode);
            self::assertInstanceOf(RpcError::class, $refused);
            self::assertSame(AuthorizesSessions::DENIED, $refused->kind);
        }
        self::assertCount(1, $this->chat->session()->queued());
        self::assertTrue($this->chat->session()->isBusy());

        $keeper = $this->chat->authorize('Joan', GuardedSession::policy(commands: ['stop']));
        self::assertTrue($this->chat->cancel($keeper)['cancelled']);
        $this->chat->reap();
        $this->chat->release();
        $this->chat->settle();
        self::assertNotSame([], preg_grep('/later/', $this->chat->read()), 'what Jane has waiting is hers');
    }

    /**
     * Nobody would tell the others that their words wait for somebody's next
     * message now, so these go on. What the person has waiting is what they
     * stopped.
     */
    #[TestWith([false, false])]
    #[TestWith([false, true])]
    #[TestWith([true, false])]
    public function testAPersonStopsTheirOwnTurnAndWhatWaitsForTheOthersGoesOn(bool $soft, bool $clearQueue): void
    {
        $this->chat->hold();
        $this->chat->send('WAIT', $this->john);
        $this->chat->send('later', $this->john);
        $this->chat->send(self::touch('jane'), $this->jane);

        $stopped = $this->chat->session()->stopFor($this->john, null, $soft, $clearQueue);
        self::assertSame(['cancelled' => true, 'cleared' => 1], $stopped);
        $this->chat->reap();
        $this->onlyJanes();

        self::assertSame([], preg_grep('/later/', $this->chat->read()));
        self::assertContains(Lang::t('host.access.dropped', ['name' => 'John', 'count' => 1]), $this->chat->transcript());
        $left = $this->chat->events(SessionEvent::TURN_DEQUEUED);
        self::assertSame(['later' => 'removed', self::touch('jane') => 'sent'], array_column($left, 'reason', 'text'), 'those who follow the queue are told what became of each');
    }

    /** A command file with a shell line leaves the queue and is prepared first, so no turn says that it was sent. */
    #[TestWith([true])]
    #[TestWith([false])]
    public function testWhatGoesOnIsNotCalledRemovedBeforeItsTurnBegins(bool $stop): void
    {
        $chat = GuardedSession::open(static fn (string $root): array => [new Bash($root)], files: ['.candy-code/commands/slow.md' => "---\ndescription: slow\n---\nSay !`echo prepared`\n"]);
        try {
            $jane = $chat->authorize('Jane', GuardedSession::policy(['Read']));
            $john = $chat->authorize('John', GuardedSession::policy(['Bash'], commands: ['slow']));
            $chat->hold();
            $chat->send('WAIT', $jane);
            $chat->send('/slow', $john);
            if ($stop) {
                $chat->send('later', $jane);
                self::assertSame(['cancelled' => true, 'mode' => 'hard', 'cleared' => 1], $chat->cancel($jane));
            } else {
                $chat->authorize('Jane', GuardedSession::policy());
            }
            $chat->reap();
            $chat->release();
            $chat->settle();

            self::assertNotSame([], preg_grep('/Say prepared/', $chat->read()));
            self::assertEquals(['/slow' => 'sent'] + ($stop ? ['later' => 'removed'] : []), array_column($chat->events(SessionEvent::TURN_DEQUEUED), 'reason', 'text'));
        } finally {
            $chat->close();
        }
    }

    /** The model would answer them all the same, only without tools. What waits for the others goes on. */
    #[TestWith([true])]
    #[TestWith([false])]
    public function testWhatWaitsForAPersonWhoIsRemovedIsDropped(bool $theirTurn): void
    {
        $this->chat->hold();
        $this->chat->send('WAIT', $theirTurn ? $this->john : $this->jane);
        $this->chat->send('later', $this->john);
        $this->chat->send(self::touch('jane'), $this->jane);

        self::assertSame($this->john, $this->chat->authorize('John', GuardedSession::policy()));
        self::assertSame(!$theirTurn, $this->chat->session()->queued() !== [], 'only the turn of the person ends');
        $this->chat->reap();
        $this->chat->release();
        $this->chat->settle();

        self::assertTrue($this->chat->has('jane'));
        self::assertSame([], preg_grep('/later/', $this->chat->read()));
        self::assertContains(Lang::t('host.access.dropped', ['name' => 'John', 'count' => 1]), $this->chat->transcript());
        self::assertEquals(['later' => 'removed', self::touch('jane') => 'sent'], array_column($this->chat->events(SessionEvent::TURN_DEQUEUED), 'reason', 'text'));
    }

    /** Less is not nothing, and whoever never had more was let in to write. */
    public function testWhatWaitsForAPersonWhoIsNotRemovedIsAnswered(): void
    {
        $all = GuardedSession::policy(['Read', 'Bash'], commands: ['greet', 'goal'], approve: ApproveLevel::Own);
        $kept = [
            'Tool' => [$all, GuardedSession::policy(['Read'])],
            'Command' => [$all, GuardedSession::policy(commands: ['greet'])],
            'Answer' => [$all, GuardedSession::policy(approve: ApproveLevel::Own)],
            'Guest' => [GuardedSession::policy(), GuardedSession::policy([], ['Bash'])],
        ];
        $this->chat->hold();
        $this->chat->send('WAIT', $this->jane);
        foreach ($kept as $name => [$policy]) {
            $this->chat->send('from ' . $name, $this->chat->authorize($name, $policy));
        }
        foreach ($kept as $name => [, $policy]) {
            $this->chat->authorize($name, $policy);
        }
        $this->chat->release();
        $this->chat->settle();

        foreach (array_keys($kept) as $name) {
            self::assertNotSame([], preg_grep('/from ' . $name . '/', $this->chat->read()), $name);
        }
    }

    public function testAStopThatStopsNothingDropsNothing(): void
    {
        $this->chat->hold();
        $this->chat->send('WAIT', $this->john);
        $this->chat->send('later', $this->john);

        self::assertSame(['cancelled' => false, 'cleared' => 0], $this->chat->session()->stopFor($this->john, 'another turn', false, false));
        self::assertCount(1, $this->chat->session()->queued());
        self::assertSame(['cancelled' => false, 'cleared' => 1], $this->chat->session()->stopFor($this->john, 'another turn', false, true));
        $this->chat->release();
        $this->chat->settle();
    }

    public function testALoopRunsForWhoStartedIt(): void
    {
        self::assertIsArray($this->chat->exec('loop', "60 again\n" . self::touch('jane'), $this->jane));
        $this->chat->send('hello', $this->john);
        $this->chat->settle();
        self::assertSame(1, $this->chat->session()->tick(time() + 100));

        $this->onlyJanes();
    }

    public function testALoopEndsWithTheRightToHaveOne(): void
    {
        $this->chat->exec('loop', "60 again\n" . self::touch('jane'), $this->jane);
        $this->chat->authorize('Jane', GuardedSession::policy(['Bash']));

        self::assertSame(0, $this->chat->session()->tick(time() + 100));
        self::assertSame([], $this->schedules->all());
        self::assertContains(Lang::t('host.access.loop_ended', ['name' => 'loop-1']), $this->chat->transcript());
        self::assertFalse($this->chat->has('jane'));
    }

    /** What a guarded session drops is not dropped on a guess: it is looked at again when the store answers. */
    public function testNothingIsDroppedWhileTheStoreDoesNotAnswer(): void
    {
        $this->chat->exec('loop', "60 again\n" . self::touch('jane'), $this->jane);
        $access = $this->chat->session()->access();
        (new \ReflectionProperty($access, 'guarded'))->setValue($access, null);
        SessionMailbox::forSession($this->chat->id)?->take();
        SessionMailbox::send($this->chat->id, AgentMessage::new('agent:elsewhere', 'hello', MessageMode::Followup));
        $store = new \PDO('sqlite:' . $this->chat->fixture->store->path());
        $store->exec('ALTER TABLE sessions RENAME TO away');
        self::assertTrue($access->isInDoubt());
        self::assertSame(0, $this->chat->session()->tick(time() + 100));
        $store->exec('ALTER TABLE away RENAME TO sessions');

        self::assertCount(1, $this->schedules->all());
        self::assertSame(1, $this->chat->session()->tick(time() + 100));
        self::assertContains(Lang::t('host.access.mail_refused', ['from' => 'elsewhere']), $this->chat->transcript());
        $this->onlyJanes();
    }

    public function testAGoalIsPursuedForWhoSetIt(): void
    {
        $this->chat->hold();
        $this->chat->exec('goal', "WAIT\nCALL Bash {\"command\":\"echo again >> jane\"}", $this->jane);
        $this->chat->send(self::touch('john'), $this->john);
        $this->chat->release();
        $this->chat->until(fn (): bool => !$this->chat->session()->isBusy() && str_contains(implode("\n", $this->chat->transcript()), '"status":"stopped"'));

        self::assertCount(11, file($this->chat->path('jane')) ?: [], 'the first round and ten more');
        self::assertFalse($this->chat->has('john'));
    }

    public function testAGoalEndsWithTheRightToHaveOne(): void
    {
        $this->chat->hold();
        $this->chat->exec('goal', "WAIT\nCALL Bash {\"command\":\"echo again >> jane\"}", $this->jane);
        $this->chat->authorize('Jane', GuardedSession::policy(['Bash']));
        $this->chat->reap();
        $this->chat->release();
        $this->chat->send('hello', $this->jane);
        $this->chat->settle();

        self::assertFalse($this->chat->has('jane'));
        self::assertContains(Lang::t('host.access.goal_ended'), $this->chat->transcript());
        self::assertStringContainsString('"status":"stopped"', implode("\n", $this->chat->transcript()));
    }

    /** Whoever submits it inside the host, a person's text is never the owner's own. */
    public function testAPersonsTextIsJudgedWhoeverHandsItIn(): void
    {
        self::assertFalse($this->chat->session()->submit('!touch john', SubmitOptions::new()->withAuthorization($this->john))->isAdmitted());
        self::assertFalse($this->chat->session()->submit('!touch john', SubmitOptions::new()->withAuthorization($this->john)->withApproval(ChatApproval::Named))->isAdmitted());
        self::assertTrue($this->chat->session()->submit('!touch jane', SubmitOptions::new()->withAuthorization($this->jane)->withApproval(ChatApproval::Named))->isAdmitted());

        $this->onlyJanes();
    }

    /** Not even for somebody who may set one: whose goal it was, nothing says. */
    public function testGoingBackBringsNoGoalToLife(): void
    {
        $goal = GoalState::new(GoalMode::Goal, 'the tests pass')->toMessage();
        $back = CommandResult::new()->withEffect(CommandEffect::restoreCheckpoint([Message::user('hello'), $goal], '', null));
        (new \ReflectionMethod(SessionHost::class, 'applyCommandResult'))->invoke($this->chat->session(), $back, 'rewind', ChatApproval::Named, false, $this->jane);

        self::assertContains($goal->content, $this->chat->transcript());
        self::assertNull(GoalState::activeIn($this->chat->session()->history()));
    }

    public function testWhatComesInForNobodyIsNotDone(): void
    {
        self::assertFalse($this->chat->session()->submit(self::touch('nobody'))->isAdmitted());
        self::assertFalse($this->chat->session()->takesBackgroundResults());
        self::assertTrue($this->chat->session()->runCommand('status')->isRefused());
        SessionMailbox::forSession($this->chat->id)?->take();
        self::assertNull(SessionMailbox::send($this->chat->id, AgentMessage::new('agent:elsewhere', self::touch('nobody'), MessageMode::Followup)));
        self::assertSame(0, $this->chat->session()->tick(time()));
        $this->chat->settle();

        self::assertFalse($this->chat->has('nobody'));
        self::assertContains(Lang::t('host.access.background_refused'), $this->chat->transcript());
        self::assertContains(Lang::t('host.access.mail_refused', ['from' => 'elsewhere']), $this->chat->transcript());
    }
}
