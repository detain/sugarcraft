<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Chat;

use PHPUnit\Framework\TestCase;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Code\Agents\Agent;
use SugarCraft\Code\App\AssistantMsg;
use SugarCraft\Code\Backend\BackgroundResultInbox;
use SugarCraft\Code\Backend\EchoBackend;
use SugarCraft\Code\Backend\EngineBackend;
use SugarCraft\Code\App\BackgroundSessionStoppedMsg;
use SugarCraft\Code\App\BackgroundTickMsg;
use SugarCraft\Code\Chat;
use SugarCraft\Code\Message;
use SugarCraft\Code\Role;
use SugarCraft\Code\Background\BackgroundSession;
use SugarCraft\Code\Background\BackgroundSessionStatus;
use SugarCraft\Code\Background\BackgroundStopOutcome;
use SugarCraft\Code\Background\BackgroundSupervisor;
use SugarCraft\Code\Tests\Support\ScriptedProvider;

/**
 * Roadmap 4.3-1: a settled `/bg` session's output comes back.
 *
 * Before this the daemon buffered the answer, the supervisor restored it onto
 * the session, and `Chat::pumpBackgroundSessions()` dropped it behind a
 * status-only notice — README claimed "the result comes back into the
 * transcript" and it never did. Now the settle appends an agent-visible,
 * user-role announcement (header, task, output, stats) and dispatches it as a
 * turn when the chat is idle, or queues it behind the running turn.
 *
 * Driven through the real `update()` entry with the {@see BackgroundTickMsg}
 * the live poll sends; the sessions are seeded into a real supervisor without
 * a daemon, which is the state `reapFinishedDaemon()` leaves behind.
 */
final class BackgroundResultAnnouncedTest extends TestCase
{
    /** @var list<string> Directories of the background result inboxes a test used. */
    private array $inboxes = [];

    protected function tearDown(): void
    {
        foreach ($this->inboxes as $dir) {
            foreach (glob($dir . '/{,.}*', GLOB_BRACE) ?: [] as $file) {
                if (is_file($file)) {
                    @unlink($file);
                }
            }
            @rmdir($dir);
        }
    }

    private static function agent(): Agent
    {
        return new Agent(
            name: 'bg-agent',
            description: 'Background agent',
            prompt: '',
            model: 'test-model',
            provider: 'test',
            tools: [],
            skillNames: [],
            hooks: [],
            isActive: true,
        );
    }

    /**
     * @param list<string>|null $tags
     */
    private static function session(
        string $id,
        BackgroundSessionStatus $status,
        string $output = '',
        ?array $tags = null,
        ?\DateTimeImmutable $createdAt = null,
    ): BackgroundSession {
        return (new BackgroundSession(
            id: $id,
            name: "job {$id}",
            agent: self::agent(),
            task: "do the {$id} work",
            workingDirectory: '/tmp',
            tags: $tags,
            createdAt: $createdAt ?? new \DateTimeImmutable(),
        ))->withOutput($output)->withStatus($status);
    }

    /** A chat that has already announced $id as running, the usual prior state. */
    private static function polledRunning(BackgroundSupervisor $supervisor, string $id, ?Chat $chat = null): Chat
    {
        $supervisor->addSession(self::session($id, BackgroundSessionStatus::Running));
        [$polled] = ($chat ?? new Chat(backend: new EchoBackend(), backgroundSupervisor: $supervisor))
            ->update(new BackgroundTickMsg());

        return $polled;
    }

    private static function last(Chat $chat): Message
    {
        return $chat->history[array_key_last($chat->history)];
    }

    // =====================================================================
    // The chat side
    // =====================================================================

    public function testAnIdleChatDispatchesTheSettledResultAsAUserTurn(): void
    {
        $supervisor = new BackgroundSupervisor();
        $chat = self::polledRunning($supervisor, 's1');
        $supervisor->addSession(self::session('s1', BackgroundSessionStatus::Completed, "the answer is 42\n"));

        [$next, $cmd] = $chat->update(new BackgroundTickMsg());

        $this->assertNotNull($cmd, 'the dispatched turn comes back with its Cmd, or it is never sent');
        $this->assertTrue($next->inFlight, 'an idle chat starts the turn at once');
        $this->assertSame([], $next->queuedPrompts(), 'and nothing is left waiting');
        $this->assertSame(['s1' => 'completed'], $next->backgroundStatuses());

        $row = self::last($next);
        $this->assertSame(Role::User, $row->role, 'the result is a user-role row');
        $this->assertFalse($row->uiOnly, 'that the model reads');
        $this->assertStringStartsWith("[Background session s1 ('job s1') completed]", $row->content);
        $this->assertStringContainsString("Output:\nthe answer is 42", $row->content);
        $this->assertStringContainsString('Stats: runtime ', $row->content);

        $contents = array_map(static fn (Message $m): string => $m->content, $next->history);
        $this->assertContains("Background session s1 ('job s1') is now completed.", $contents, 'the status notice still lands');
    }

    /**
     * A session that was resumed asks before its first prompt is sent, and
     * one that was left alone offers to compact first. Nobody is there to
     * answer for a result: held, it reached the agent at the next launch.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('sessionsThatAskTheirUserFirst')]
    public function testAResultIsNotHeldForAnAnswerNobodyGives(string $history, ?\DateTimeImmutable $lastActivityAt): void
    {
        $supervisor = new BackgroundSupervisor();
        [$engine] = $this->engine();
        $resumed = new Chat(
            history: [Message::user('the first thing'), Message::assistant($history)],
            backend: $engine,
            lastActivityAt: $lastActivityAt,
            backgroundSupervisor: $supervisor,
            currentSessionId: 'resumed-session',
        );
        $this->assertTrue($resumed->resumeCostGuardArmed());
        $chat = self::polledRunning($supervisor, 's1', $resumed);
        $supervisor->addSession(self::session('s1', BackgroundSessionStatus::Completed, "the answer is 42\n"));

        [$next] = $chat->update(new BackgroundTickMsg());

        $this->assertTrue($next->inFlight, 'the turn started, or the summary of the history it needs first');
        $this->assertSame([], $next->queuedPrompts());
        $this->assertStringContainsString("Output:\nthe answer is 42", implode("\n", array_map(static fn (Message $m): string => $m->content, array_filter($next->history, static fn (Message $m): bool => $m->role === Role::User && !$m->uiOnly))));
        $this->assertTrue($supervisor->wasAnnounced('s1'));
    }

    /** @return iterable<string, array{string, ?\DateTimeImmutable}> */
    public static function sessionsThatAskTheirUserFirst(): iterable
    {
        yield 'resumed, the cache cold' => ['a short answer', null];
        yield 'left alone, over its window' => [str_repeat('word ', 200_000), new \DateTimeImmutable('-3 hours')];
    }

    public function testAResultTheFullContextRefusesStaysInTheQueue(): void
    {
        $supervisor = new BackgroundSupervisor();
        [$engine] = $this->engine();
        $full = new Chat(
            history: [Message::user('the first thing'), Message::assistant(str_repeat('word ', 200_000))],
            backend: $engine,
            backgroundSupervisor: $supervisor,
            compactorConfig: \SugarCraft\Code\Context\CompactorConfig::new()->withMode(\SugarCraft\Code\Context\CompactorConfig::MODE_OFF),
        );
        $chat = self::polledRunning($supervisor, 's1', $full);
        $supervisor->addSession(self::session('s1', BackgroundSessionStatus::Completed, "the answer is 42\n"));

        [$next] = $chat->update(new BackgroundTickMsg());

        $this->assertFalse($next->inFlight);
        $this->assertStringContainsString('token context window', self::last($next)->content, 'control: the send was refused');
        $this->assertCount(1, $next->queuedPrompts());
        $this->assertFalse($supervisor->wasAnnounced('s1'), 'its record stays too, for the next launch');
    }

    /** @return iterable<string, array{string}> */
    public static function moreRoom(): iterable
    {
        yield 'a higher cap' => ['/budget 5'];
        yield 'no cap' => ['/budget off'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('moreRoom')]
    public function testAReachedSpendCapHoldsTheResultButNotTheNewsOfIt(string $command): void
    {
        $tracker = new \SugarCraft\Code\Util\TokenTracker();
        $tracker->addUsage(100, 100, 1.5);
        $supervisor = new BackgroundSupervisor();
        $chat = self::polledRunning($supervisor, 's1', new Chat(backend: new EchoBackend(), backgroundSupervisor: $supervisor, tokenTracker: $tracker, maxCostUsd: 1.0));
        $supervisor->addSession(self::session('s1', BackgroundSessionStatus::Completed, "the answer is 42\n"));

        [$held] = $chat->update(new BackgroundTickMsg());

        $rows = array_map(static fn (Message $m): string => $m->content, $held->history);
        $this->assertFalse($held->inFlight);
        $this->assertContains("Background session s1 ('job s1') is now completed.", $rows);
        $this->assertSame('The spend cap is reached, so nothing is sent: the agent gets this once /budget gives it room.', end($rows));
        $this->assertCount(1, $held->queuedPrompts());
        $this->assertFalse($supervisor->wasAnnounced('s1'), 'its record stays for the next launch');

        [$still] = $this->typed($held, '/budget 1.2');
        $this->assertFalse($still->inFlight, 'still no room');
        $this->assertCount(1, $still->queuedPrompts());

        [$sent, $cmd] = $this->typed($still, $command);
        $this->assertTrue($sent->inFlight);
        $this->assertNotNull($cmd);
        $this->assertSame([], $sent->queuedPrompts());
        $this->assertStringContainsString("Output:\nthe answer is 42", self::last($sent)->content);
        $this->assertTrue($supervisor->wasAnnounced('s1'));
    }

    /** @return array{Chat, ?\Closure} $chat after the user sent $text */
    private function typed(Chat $chat, string $text): array
    {
        foreach (mb_str_split($text) as $char) {
            [$chat] = $chat->update($char === ' ' ? new KeyMsg(KeyType::Space, ' ') : new KeyMsg(KeyType::Char, $char));
        }

        return $chat->update(new KeyMsg(KeyType::Enter));
    }

    public function testAReadOnlySessionKeepsAResultInTheQueue(): void
    {
        $supervisor = new BackgroundSupervisor();
        $chat = self::polledRunning($supervisor, 's1', new Chat(backend: new EchoBackend(), backgroundSupervisor: $supervisor, readOnlySession: true));
        $supervisor->addSession(self::session('s1', BackgroundSessionStatus::Completed, "the answer is 42\n"));

        [$next] = $chat->update(new BackgroundTickMsg());

        $this->assertFalse($next->inFlight);
        $this->assertCount(1, $next->queuedPrompts());
        $this->assertFalse($supervisor->wasAnnounced('s1'));
    }

    public function testTheResultReachesTheProviderWire(): void
    {
        $supervisor = new BackgroundSupervisor();
        $chat = self::polledRunning($supervisor, 's1');
        $supervisor->addSession(self::session('s1', BackgroundSessionStatus::Completed, 'BGDONE'));

        [$next] = $chat->update(new BackgroundTickMsg());

        $wire = implode("\n", array_map(static fn (Message $m): string => $m->content, Message::agentVisible($next->history)));
        $this->assertStringContainsString('BGDONE', $wire);
    }

    public function testABusyChatQueuesTheResultBehindTheRunningTurn(): void
    {
        $supervisor = new BackgroundSupervisor();
        [$busy] = (new Chat(inputBuf: 'the first thing', backend: new EchoBackend(), backgroundSupervisor: $supervisor))
            ->update(new KeyMsg(KeyType::Enter, ''));
        $this->assertTrue($busy->inFlight, 'fixture: a turn is running');
        $busy = self::polledRunning($supervisor, 's1', $busy);
        $supervisor->addSession(self::session('s1', BackgroundSessionStatus::Completed, 'later answer'));

        [$next, $cmd] = $busy->update(new BackgroundTickMsg());

        $this->assertNull($cmd, 'nothing new starts while a turn runs');
        $this->assertCount(1, $next->queuedPrompts());
        $this->assertStringContainsString('later answer', $next->queuedPrompts()[0]);
        $this->assertSame('Its result goes to the agent as soon as this turn finishes.', self::last($next)->content);
        $this->assertNotSame(Role::User, self::last($next)->role, 'no second user turn is wedged before the running reply');

        [$settled, $released] = $next->update(new AssistantMsg(Message::assistant('the first answer')));

        $this->assertNotNull($released, 'the settle releases the queued result as a turn');
        $this->assertTrue($settled->inFlight);
        $this->assertSame([], $settled->queuedPrompts());
        $this->assertSame(Role::User, self::last($settled)->role);
        $this->assertStringContainsString('later answer', self::last($settled)->content);
    }

    public function testSessionsSettlingInOnePollShareOneTurn(): void
    {
        $supervisor = new BackgroundSupervisor();
        $chat = self::polledRunning($supervisor, 's1');
        $chat = self::polledRunning($supervisor, 's2', $chat);
        $supervisor->addSession(self::session('s1', BackgroundSessionStatus::Completed, 'first'));
        $supervisor->addSession(self::session('s2', BackgroundSessionStatus::Failed, 'second'));

        [$next] = $chat->update(new BackgroundTickMsg());

        $userRows = array_values(array_filter($next->history, static fn (Message $m): bool => $m->role === Role::User));
        $this->assertCount(1, $userRows, 'one turn, not one per session');
        $this->assertStringContainsString("[Background session s1 ('job s1') completed]", $userRows[0]->content);
        $this->assertStringContainsString("[Background session s2 ('job s2') failed]", $userRows[0]->content);
    }

    public function testANonTerminalTransitionAnnouncesNothing(): void
    {
        $supervisor = new BackgroundSupervisor();
        $chat = self::polledRunning($supervisor, 's1');
        $supervisor->addSession(self::session('s1', BackgroundSessionStatus::Streaming));

        [$next, $cmd] = $chat->update(new BackgroundTickMsg());

        $this->assertNull($cmd);
        $this->assertFalse($next->inFlight);
        $this->assertSame([], $next->queuedPrompts());
        $this->assertSame("Background session s1 ('job s1') is now streaming.", self::last($next)->content);
    }

    public function testASettleIsAnnouncedOnceAcrossPolls(): void
    {
        $supervisor = new BackgroundSupervisor();
        [$busy] = (new Chat(inputBuf: 'go', backend: new EchoBackend(), backgroundSupervisor: $supervisor))
            ->update(new KeyMsg(KeyType::Enter, ''));
        $busy = self::polledRunning($supervisor, 's1', $busy);
        $supervisor->addSession(self::session('s1', BackgroundSessionStatus::Completed, 'once'));

        [$first] = $busy->update(new BackgroundTickMsg());
        [$second, $cmd] = $first->update(new BackgroundTickMsg());

        $this->assertSame($first, $second, 'a settled session is not re-queued every poll');
        $this->assertNull($cmd);
        $this->assertCount(1, $second->queuedPrompts());
    }

    public function testASessionTheUserStoppedStartsNoTurn(): void
    {
        $supervisor = new BackgroundSupervisor();
        $chat = self::polledRunning($supervisor, 's1');
        $supervisor->addSession(self::session('s1', BackgroundSessionStatus::Stopped, 'partial'));

        [$reported] = $chat->update(new BackgroundSessionStoppedMsg('s1', BackgroundStopOutcome::StoppedViaIpc, 'job s1'));
        [$next, $cmd] = $reported->update(new BackgroundTickMsg());

        $this->assertNull($cmd);
        $this->assertFalse($next->inFlight, 'the user asked for it to end; no surprise turn');
        $this->assertSame([], $next->queuedPrompts());
    }

    public function testTheUsersHalfTypedDraftSurvivesTheAutoDispatch(): void
    {
        $supervisor = new BackgroundSupervisor();
        $chat = self::polledRunning($supervisor, 's1');
        foreach (['w', 'i', 'p'] as $rune) {
            [$chat] = $chat->update(new KeyMsg(KeyType::Char, $rune));
        }
        $supervisor->addSession(self::session('s1', BackgroundSessionStatus::Completed, 'done'));

        [$next] = $chat->update(new BackgroundTickMsg());

        $this->assertTrue($next->inFlight);
        $this->assertSame('wip', $next->inputBuf, 'the draft in the box is the user\'s, not the announcement\'s');
    }

    // =====================================================================
    // Into the running turn: BackgroundResultInbox
    // =====================================================================

    /**
     * A result that settles mid-turn is also left in the session's inbox,
     * which the running turn drains at its next step boundary. The turn read
     * it, so the settle does not queue it as a new turn.
     */
    public function testAResultSettlingMidTurnReachesTheRunningTurnExactlyOnce(): void
    {
        [$busy, $inbox, $supervisor, $events] = $this->busyEngineChat();
        $supervisor->addSession(self::session('s1', BackgroundSessionStatus::Completed, 'mid-turn answer'));

        [$next, $cmd] = $busy->update(new BackgroundTickMsg());

        $this->assertNull($cmd, 'nothing new starts while a turn runs');
        $this->assertSame(
            'Its result goes to the running agent at its next step, or after this turn if the turn ends first.',
            self::last($next)->content,
        );
        [$entry] = $next->queuedEntries();
        $this->assertNotNull($entry->backgroundResultId, 'held on the queue as the fallback');
        $this->assertTrue($inbox->holds($entry->backgroundResultId), 'and left for the running turn');

        // The turn child drains the inbox at the top of step 2.
        $rows = $inbox->drain(2);
        $this->assertCount(1, $rows);
        $this->assertSame(BackgroundResultInbox::content($entry->text), $rows[0]->content());
        $this->assertStringContainsString('mid-turn answer', $rows[0]->content());
        $this->assertSame([], $inbox->drain(3), 'handed out once');

        $events[] = [1, new \SugarCraft\Code\Events\StepStarted(2, 50)];
        [$read] = $next->update(new \SugarCraft\Code\App\ToolEventPumpMsg());
        $this->assertSame([], $read->queuedPrompts(), 'the count drops as soon as the turn took it');
        $this->assertTrue(self::last($read)->uiOnly);
        $this->assertSame('↪ background result delivered at step 2', self::last($read)->content);

        [$settled] = $read->update(new AssistantMsg(Message::assistant('done')->withTurnTranscript([
            Message::user($rows[0]->content())->withUserVisible(false),
        ])));

        $this->assertFalse($settled->inFlight, 'the turn read it, so no second turn starts');
        $this->assertSame([], $settled->queuedPrompts());
        $this->assertSame([], array_values(array_filter(
            $settled->history,
            static fn (Message $m): bool => $m->role === Role::User && $m->userVisible && str_contains($m->content, 'mid-turn answer'),
        )), 'never queued again as a user turn');
    }

    /**
     * A result the running turn never took (it settled during the final step)
     * is withdrawn from the inbox and sent as the next turn, once: the turn
     * after that does not read it again.
     */
    public function testAResultTheTurnNeverReadGoesOutOnceAfterTheSettle(): void
    {
        [$busy, $inbox, $supervisor] = $this->busyEngineChat();
        $supervisor->addSession(self::session('s1', BackgroundSessionStatus::Completed, 'final-step answer'));
        [$next] = $busy->update(new BackgroundTickMsg());
        [$entry] = $next->queuedEntries();

        [$settled, $released] = $next->update(new AssistantMsg(Message::assistant('done')));

        $this->assertNotNull($released, 'the settle releases it as a turn');
        $this->assertTrue($settled->inFlight);
        $this->assertSame([], $settled->queuedPrompts());
        $this->assertSame(Role::User, self::last($settled)->role);
        $this->assertStringContainsString('final-step answer', self::last($settled)->content);
        $this->assertFalse($inbox->holds((string) $entry->backgroundResultId), 'withdrawn from the inbox');
        $this->assertSame([], $inbox->drain(1), 'so the next turn does not read it a second time');
    }

    /**
     * A turn that took the result but whose transcript never came back (a
     * hard cancel) left no row: the conversation never had it, so it is sent.
     */
    public function testAResultTakenByATurnWhoseTranscriptWasLostIsSentAgain(): void
    {
        [$busy, $inbox, $supervisor] = $this->busyEngineChat();
        $supervisor->addSession(self::session('s1', BackgroundSessionStatus::Completed, 'lost answer'));
        [$next] = $busy->update(new BackgroundTickMsg());
        $this->assertCount(1, $inbox->drain(2), 'fixture: the turn took it');

        [$settled, $released] = $next->update(new AssistantMsg(Message::assistant('done')));

        $this->assertNotNull($released);
        $this->assertStringContainsString('lost answer', self::last($settled)->content);
        $this->assertSame([], $settled->queuedPrompts());
    }

    /** With no turn running, an engine session's result starts a turn at once and touches no inbox. */
    public function testAnIdleEngineChatStillDispatchesTheResultAsATurn(): void
    {
        $supervisor = new BackgroundSupervisor();
        [$engine, $inbox] = $this->engine();
        $chat = self::polledRunning($supervisor, 's1', new Chat(backend: $engine, backgroundSupervisor: $supervisor));
        $supervisor->addSession(self::session('s1', BackgroundSessionStatus::Completed, 'idle answer'));

        [$next, $cmd] = $chat->update(new BackgroundTickMsg());

        $this->assertNotNull($cmd);
        $this->assertTrue($next->inFlight);
        $this->assertSame([], $next->queuedPrompts());
        $this->assertStringStartsWith("[Background session s1 ('job s1') completed]", self::last($next)->content);
        $this->assertFalse(is_dir($inbox->directory()) && glob($inbox->directory() . '/*.json') !== [], 'nothing was left for a turn');
    }

    /**
     * The live shape: the launch builds the engine with NO session and Chat
     * gives each turn its session id only at dispatch. The poll must post to
     * the inbox the TURN drains, named by that id; asking the held backend
     * answered null, so every result waited for the turn to end.
     */
    public function testAMidTurnResultReachesTheInboxTheTurnDrainsWhenOnlyChatKnowsTheSession(): void
    {
        [$busy, $turnInbox, $supervisor] = $this->busyLiveShapedChat();
        $supervisor->addSession(self::session('s1', BackgroundSessionStatus::Completed, 'live answer'));

        [$next] = $busy->update(new BackgroundTickMsg());

        $this->assertSame(
            'Its result goes to the running agent at its next step, or after this turn if the turn ends first.',
            self::last($next)->content,
            'not "as soon as this turn finishes"',
        );
        [$entry] = $next->queuedEntries();
        $this->assertNotNull($entry->backgroundResultId);
        $this->assertTrue($turnInbox->holds($entry->backgroundResultId), 'posted where the running turn reads');
        $rows = $turnInbox->drain(2);
        $this->assertCount(1, $rows);
        $this->assertStringContainsString('live answer', $rows[0]->content());
    }

    /**
     * Two runs settling on different polls before the turn's next boundary
     * reach it TOGETHER: one row carrying both, one queue entry, and the
     * turn that read it starts no further turn.
     */
    public function testRunsSettlingBeforeTheSameBoundaryAreDeliveredTogether(): void
    {
        [$busy, $turnInbox, $supervisor, $events] = $this->busyLiveShapedChat(['s1', 's2']);
        $supervisor->addSession(self::session('s1', BackgroundSessionStatus::Completed, 'FIRST-ANSWER'));
        [$one] = $busy->update(new BackgroundTickMsg());
        $supervisor->addSession(self::session('s2', BackgroundSessionStatus::Failed, 'SECOND-ANSWER'));
        [$two, $cmd] = $one->update(new BackgroundTickMsg());

        $this->assertNull($cmd, 'nothing new starts while a turn runs');
        $this->assertCount(1, $two->queuedEntries(), 'one entry holds both');
        $rows = $turnInbox->drain(2);
        $this->assertCount(1, $rows, 'one row at the boundary, not one per run');
        $this->assertStringStartsWith(BackgroundResultInbox::PREFIX, $rows[0]->content());
        $this->assertStringContainsString('FIRST-ANSWER', $rows[0]->content());
        $this->assertStringContainsString('SECOND-ANSWER', $rows[0]->content());

        $events[] = [1, new \SugarCraft\Code\Events\StepStarted(2, 50)];
        [$read] = $two->update(new \SugarCraft\Code\App\ToolEventPumpMsg());
        $this->assertSame([], $read->queuedPrompts(), 'delivered at step 2, before the turn ends');
        [$settled] = $read->update(new AssistantMsg(Message::assistant('done')->withTurnTranscript([
            Message::user($rows[0]->content())->withUserVisible(false),
        ])));
        $this->assertFalse($settled->inFlight, 'read once, so no turn re-sends it');
        $this->assertSame([], $settled->queuedPrompts());
    }

    /**
     * A result the turn already took is not withdrawn to be joined: the next
     * one is posted on its own, and each is read exactly once.
     */
    public function testAResultTheTurnAlreadyTookIsNotPostedAgainWithTheNextOne(): void
    {
        [$busy, $turnInbox, $supervisor] = $this->busyLiveShapedChat(['s1', 's2']);
        $supervisor->addSession(self::session('s1', BackgroundSessionStatus::Completed, 'FIRST-ANSWER'));
        [$one] = $busy->update(new BackgroundTickMsg());
        $first = $turnInbox->drain(2);
        $this->assertCount(1, $first, 'fixture: the turn took the first at step 2');
        $supervisor->addSession(self::session('s2', BackgroundSessionStatus::Completed, 'SECOND-ANSWER'));
        [$two] = $one->update(new BackgroundTickMsg());

        $second = $turnInbox->drain(3);
        $this->assertCount(1, $second);
        $this->assertStringNotContainsString('FIRST-ANSWER', $second[0]->content(), 'never delivered twice');
        $this->assertStringContainsString('SECOND-ANSWER', $second[0]->content());

        [$settled] = $two->update(new AssistantMsg(Message::assistant('done')->withTurnTranscript([
            Message::user($first[0]->content())->withUserVisible(false),
            Message::user($second[0]->content())->withUserVisible(false),
        ])));
        $this->assertFalse($settled->inFlight, 'both read in the turn, so no further turn');
    }

    /**
     * Results the turn never reached (they settled during its last step) go
     * out after it as ONE turn carrying them all.
     */
    public function testResultsTheTurnNeverReadGoOutAsOneTurn(): void
    {
        [$busy, $turnInbox, $supervisor] = $this->busyLiveShapedChat(['s1', 's2']);
        $supervisor->addSession(self::session('s1', BackgroundSessionStatus::Completed, 'FIRST-ANSWER'));
        [$one] = $busy->update(new BackgroundTickMsg());
        $supervisor->addSession(self::session('s2', BackgroundSessionStatus::Completed, 'SECOND-ANSWER'));
        [$two] = $one->update(new BackgroundTickMsg());

        [$settled, $released] = $two->update(new AssistantMsg(Message::assistant('done')));

        $this->assertNotNull($released);
        $this->assertTrue($settled->inFlight);
        $this->assertSame([], $settled->queuedPrompts(), 'nothing is left for a second turn');
        $this->assertStringContainsString('FIRST-ANSWER', self::last($settled)->content);
        $this->assertStringContainsString('SECOND-ANSWER', self::last($settled)->content);
        $this->assertSame([], $turnInbox->drain(1), 'and the next turn does not read them again');
    }

    /** With no inbox to post to, results queued on separate polls still go out as one turn. */
    public function testResultsQueuedWithoutAnInboxGoOutAsOneTurn(): void
    {
        $supervisor = new BackgroundSupervisor();
        [$busy] = (new Chat(inputBuf: 'go', backend: new EchoBackend(), backgroundSupervisor: $supervisor))
            ->update(new KeyMsg(KeyType::Enter, ''));
        $busy = self::polledRunning($supervisor, 's1', $busy);
        $busy = self::polledRunning($supervisor, 's2', $busy);
        $supervisor->addSession(self::session('s1', BackgroundSessionStatus::Completed, 'FIRST-ANSWER'));
        [$one] = $busy->update(new BackgroundTickMsg());
        $supervisor->addSession(self::session('s2', BackgroundSessionStatus::Completed, 'SECOND-ANSWER'));
        [$two] = $one->update(new BackgroundTickMsg());
        $this->assertCount(2, $two->queuedPrompts(), 'fixture: two polls, two entries');

        [$settled] = $two->update(new AssistantMsg(Message::assistant('first answer')));

        $this->assertTrue($settled->inFlight);
        $this->assertSame([], $settled->queuedPrompts(), 'one turn carries both');
        $this->assertStringContainsString('FIRST-ANSWER', self::last($settled)->content);
        $this->assertStringContainsString('SECOND-ANSWER', self::last($settled)->content);
    }

    /** The coalesced entry keeps every session whose index record waits for it. */
    public function testCoalescedAnnouncementsKeepEverySessionAndLeaveOtherEntriesInPlace(): void
    {
        $queue = \SugarCraft\Code\Chat\QueuedPrompt::coalesceAnnouncements([
            'typed before',
            \SugarCraft\Code\Chat\QueuedPrompt::announcement('A')->withAnnouncedSessionIds(['s1']),
            \SugarCraft\Code\Chat\QueuedPrompt::new('typed between'),
            \SugarCraft\Code\Chat\QueuedPrompt::announcement('B')->withAnnouncedSessionIds(['s2', 's1']),
            \SugarCraft\Code\Chat\QueuedPrompt::announcement('held')->withBackgroundResultId('00000000000000000001-aaaaaaaaaaaa'),
        ]);

        $this->assertCount(4, $queue);
        $this->assertSame('typed before', $queue[0]);
        $this->assertInstanceOf(\SugarCraft\Code\Chat\QueuedPrompt::class, $queue[1]);
        $this->assertSame("A\n\nB", $queue[1]->text);
        $this->assertSame(['s1', 's2'], $queue[1]->announcedSessionIds);
        $this->assertTrue($queue[1]->announcement);
        $this->assertSame('typed between', \SugarCraft\Code\Chat\QueuedPrompt::textOf($queue[2]));
        $this->assertSame('held', \SugarCraft\Code\Chat\QueuedPrompt::textOf($queue[3]), 'one still in a running turn\'s inbox is left to the settle');
    }

    /**
     * A chat shaped like the live one: a session-less engine, the session
     * id on Chat, a turn running, and $ids already seen running.
     *
     * @param list<string> $ids
     * @return array{0: Chat, 1: BackgroundResultInbox, 2: BackgroundSupervisor, 3: \ArrayObject<int, mixed>}
     */
    private function busyLiveShapedChat(array $ids = ['s1']): array
    {
        $supervisor = new BackgroundSupervisor();
        $sessionId = 'bg-live-' . bin2hex(random_bytes(4));
        $engine = EngineBackend::new(new ScriptedProvider([]), 'm')->withoutHooks();
        $turn = \SugarCraft\Code\Host\TurnRunner::backendForTurn($engine, null, 0.0, null, $sessionId, \SugarCraft\Code\Permissions\SessionPermissionMemo::fromGrants([]));
        $inbox = $turn instanceof EngineBackend ? $turn->backgroundResultInbox() : null;
        if ($inbox === null) {
            self::markTestSkipped('no owned home for the background result inbox');
        }
        $this->inboxes[] = $inbox->directory();
        $events = new \ArrayObject();
        $chat = new Chat(
            history: [Message::user('the first thing')],
            backend: $engine,
            inFlight: true,
            generation: 1,
            liveToolEvents: $events,
            backgroundSupervisor: $supervisor,
            currentSessionId: $sessionId,
            // A resumed session's first send asks for a second Enter; this one is under way.
            resumeCostGuardArmed: false,
        );
        foreach ($ids as $id) {
            $chat = self::polledRunning($supervisor, $id, $chat);
        }

        return [$chat, $inbox, $supervisor, $events];
    }

    /** @return array{0: EngineBackend, 1: BackgroundResultInbox} */
    private function engine(): array
    {
        $engine = EngineBackend::new(new ScriptedProvider([]), 'm')->withoutHooks()->withSessionId('bg-into-turn-' . bin2hex(random_bytes(4)));
        $inbox = $engine->backgroundResultInbox();
        if ($inbox === null) {
            self::markTestSkipped('no owned home for the background result inbox');
        }
        $this->inboxes[] = $inbox->directory();

        return [$engine, $inbox];
    }

    /** @return array{0: Chat, 1: BackgroundResultInbox, 2: BackgroundSupervisor, 3: \ArrayObject<int, mixed>} */
    private function busyEngineChat(): array
    {
        $supervisor = new BackgroundSupervisor();
        [$engine, $inbox] = $this->engine();
        $events = new \ArrayObject();
        $busy = new Chat(
            history: [Message::user('the first thing')],
            backend: $engine,
            inFlight: true,
            generation: 1,
            liveToolEvents: $events,
            backgroundSupervisor: $supervisor,
        );

        return [self::polledRunning($supervisor, 's1', $busy), $inbox, $supervisor, $events];
    }

    // =====================================================================
    // The session side: BackgroundSession::announcement() and its figures
    // =====================================================================

    public function testTheAnnouncementCarriesTaskOutputAndRuntime(): void
    {
        $session = self::session(
            's9',
            BackgroundSessionStatus::Completed,
            "line one\nline two\n",
            createdAt: new \DateTimeImmutable('-150 seconds'),
        );

        $text = $session->announcement();

        $this->assertSame([
            "[Background session s9 ('job s9') completed]",
            'Task: do the s9 work',
            'Output:',
            'line one',
            'line two',
        ], array_slice(explode("\n", $text), 0, 5));
        $this->assertMatchesRegularExpression('/^Stats: runtime 2m 3\ds$/m', $text);
    }

    /**
     * A fleet lane's brief runs to kilobytes and its answer to one line; the
     * agent that started it holds the brief already, so the announcement
     * echoes only its first line, clipped, and says that it did.
     */
    public function testTheAnnouncementEchoesOnlyTheTasksFirstLineClipped(): void
    {
        $brief = 'You are an EXEC implementer lane. ' . str_repeat('Read the step body. ', 40) . "\n" . str_repeat("More rules.\n", 300);
        $session = (new BackgroundSession(id: 's7', name: 'Implement STEP-7 (@coder)', agent: self::agent(), task: $brief, workingDirectory: '/tmp'))
            ->withOutput('DONE STEP-7 abc123')->withStatus(BackgroundSessionStatus::Completed);

        $lines = explode("\n", $session->announcement());

        $this->assertSame("[Background session s7 ('Implement STEP-7 (@coder)') completed]", $lines[0]);
        $this->assertStringStartsWith('Task: You are an EXEC implementer lane. Read the step body.', $lines[1]);
        $this->assertStringEndsWith('…', $lines[1]);
        $this->assertSame(BackgroundSession::ANNOUNCE_TASK_MAX_CHARS, mb_strlen(rtrim(substr($lines[1], strlen('Task: ')), '…')));
        $this->assertSame(['Output:', 'DONE STEP-7 abc123'], array_slice($lines, 2, 2));
        $this->assertLessThan(400, strlen($session->announcement()), 'a one-line answer stays a small row');

        $twoLines = (new BackgroundSession(id: 's8', name: 'n', agent: self::agent(), task: "short first line\nsecond", workingDirectory: '/tmp'))
            ->withStatus(BackgroundSessionStatus::Completed);
        $this->assertSame('Task: short first line…', explode("\n", $twoLines->announcement())[1]);
    }

    public function testTokensCostErrorAndTheForkResumePointerAppearWhenKnown(): void
    {
        $session = self::session('s9', BackgroundSessionStatus::Failed, '', tags: ['fork', 'session:sess_abc']);
        $session->tokensUsed = 12_345;
        $session->costUsd = 0.0123;
        $session->error = 'provider went away';

        $text = $session->announcement();

        $this->assertStringStartsWith("[Background session s9 ('job s9') failed]", $text);
        $this->assertStringContainsString("\nError: provider went away\n", $text);
        $this->assertStringContainsString("\nOutput: (none)\n", $text);
        $this->assertStringContainsString('12.3K tokens', $text);
        $this->assertStringContainsString('$0.0123', $text);
        $this->assertStringContainsString('resume: candy-code --resume sess_abc', $text);
        $this->assertSame('sess_abc', $session->forkedSessionId());
    }

    /**
     * C-SES-1.b (SES-1 ≥ law): the announcement's cost figure obeys the same
     * law every other dollar surface obeys — `SpendLedger::boundUsd()`, the
     * status bar, `/usage`, the web BackgroundPanel. Before this it printed a
     * bare `$` for an unpriced run (or hid the row entirely at zero), claiming
     * an exact bill from a figure that is only a lower bound.
     */
    public function testTheAnnouncementCostFigureObeysTheBoundLaw(): void
    {
        $priced = self::session('s9', BackgroundSessionStatus::Completed, 'x');
        $priced->costUsd = 0.0123;
        $this->assertStringContainsString(' · $0.0123', $priced->announcement(), 'a priced figure keeps the plain exact spelling');
        $this->assertStringNotContainsString('≥$', $priced->announcement(), 'the bound never decorates honesty');

        $bound = self::session('s9', BackgroundSessionStatus::Completed, 'x');
        $bound->costUsd = 0.0123;
        $bound->spendUnpriced = true;
        $this->assertStringContainsString(' · ≥$0.0123', $bound->announcement(), 'an unpriced figure reads as the lower bound it is');
        $this->assertStringNotContainsString(' · $0.0123', $bound->announcement(), 'one figure, one spelling: the exact form is never the bound one');

        $zeroBound = self::session('s9', BackgroundSessionStatus::Completed, 'x');
        $zeroBound->spendUnpriced = true;
        $this->assertStringContainsString(' · ≥$0.0000', $zeroBound->announcement(), 'unpriced-at-zero prints the ≥$0 floor — the blindness is the news, a hidden row would read as a known free run');

        $zeroPriced = self::session('s9', BackgroundSessionStatus::Completed, 'x');
        $this->assertStringNotContainsString('$', $zeroPriced->announcement(), 'a priced zero is a known nothing and stays hidden');
    }

    public function testAPlainBgSessionHasNoResumePointer(): void
    {
        $session = self::session('s9', BackgroundSessionStatus::Completed, 'x');

        $this->assertNull($session->forkedSessionId());
        $this->assertStringNotContainsString('resume:', $session->announcement());
    }

    public function testAnOversizedOutputIsClippedAndSaysSo(): void
    {
        $session = self::session('s9', BackgroundSessionStatus::Completed, str_repeat('é', 30));

        $text = $session->announcement(10);

        $this->assertStringContainsString("Output:\n" . str_repeat('é', 10) . "\n[… 20 more characters of output not shown]", $text);
    }

    public function testEachSettledStatusReadsAsItsOwnOutcome(): void
    {
        $words = [
            'completed' => BackgroundSessionStatus::Completed,
            'failed' => BackgroundSessionStatus::Failed,
            'was stopped' => BackgroundSessionStatus::Stopped,
            'timed out' => BackgroundSessionStatus::TimedOut,
        ];
        foreach ($words as $word => $status) {
            $session = self::session('s9', $status);
            $this->assertTrue($session->isSettled(), $status->value);
            $this->assertStringStartsWith("[Background session s9 ('job s9') {$word}]", $session->announcement());
        }

        foreach ([BackgroundSessionStatus::Pending, BackgroundSessionStatus::Running, BackgroundSessionStatus::Streaming, BackgroundSessionStatus::Stalled] as $status) {
            $this->assertFalse(self::session('s9', $status)->isSettled(), $status->value);
        }
    }

    public function testSettlingStampsCompletedAtOnceAndStatusChangesKeepTheFigures(): void
    {
        $running = self::session('s9', BackgroundSessionStatus::Running);
        $this->assertNull($running->completedAt);
        $running->tokensUsed = 7;
        $running->costUsd = 0.5;
        $running->error = 'boom';

        $done = $running->withStatus(BackgroundSessionStatus::Failed);
        $this->assertNotNull($done->completedAt);
        $this->assertSame(7, $done->tokensUsed);
        $this->assertSame(0.5, $done->costUsd);
        $this->assertSame('boom', $done->error);

        $again = $done->withOutput('late')->withStatus(BackgroundSessionStatus::Stopped);
        $this->assertSame($done->completedAt, $again->completedAt, 'the first settle is the completion time');
    }
}
