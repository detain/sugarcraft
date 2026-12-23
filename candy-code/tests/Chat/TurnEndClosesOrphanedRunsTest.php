<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Chat;

use PHPUnit\Framework\TestCase;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Code\Agents\AgentManager;
use SugarCraft\Code\Agents\Live\AgentLinger;
use SugarCraft\Code\Agents\Live\AgentLiveRegistry;
use SugarCraft\Code\Agents\Live\OrphanedRuns;
use SugarCraft\Code\Agents\Live\SubAgentTranscriptLog;
use SugarCraft\Code\App\App;
use SugarCraft\Code\App\AssistantMsg;
use SugarCraft\Code\App\ToolEventPumpMsg;
use SugarCraft\Code\Backend\EchoBackend;
use SugarCraft\Code\Chat;
use SugarCraft\Code\Events\SubAgentActivity;
use SugarCraft\Code\Events\ToolStarted;
use SugarCraft\Code\Message;
use SugarCraft\Code\Providers\ProviderInterface;
use SugarCraft\Code\Skills\SkillRegistry;
use SugarCraft\Code\Tui\AgentStrip;

/**
 * A cancelled turn drops its runs' `finished` beats (the generation moved),
 * and a queued member whose slot never opened sends none. The turn's end
 * closes both, so they leave the strip after the linger instead of spinning
 * there for the rest of the session — and a real end that arrives late still
 * reads as what it was.
 */
final class TurnEndClosesOrphanedRunsTest extends TestCase
{
    private const GENERATION = 5;

    private float $now = 1000.0;

    public function testACancelledTurnsRunsLeaveTheStripAfterTheLinger(): void
    {
        [$chat, $inbox] = $this->running();
        $inbox[] = [self::GENERATION, new ToolStarted('tc_1', 'Task', ['agent' => 'explore'])];
        $inbox[] = [self::GENERATION, self::frame(SubAgentActivity::OP_STARTED, 'run_a', 1, 'tc_1')];
        $inbox[] = [self::GENERATION, self::frame(SubAgentActivity::OP_QUEUED, SubAgentActivity::queuedId('tc_2'), 1, 'tc_2')];
        $chat = $this->pump($chat, 3);
        self::assertCount(2, AgentStrip::items($chat->agentLive()), 'precondition: two runs working');

        [$chat] = $chat->update(new KeyMsg(KeyType::Escape, ''));
        [$chat] = $chat->update(new KeyMsg(KeyType::Escape, ''));
        self::assertFalse($chat->inFlight, 'precondition: the turn was cancelled');

        foreach (['run_a', SubAgentActivity::queuedId('tc_2')] as $id) {
            $state = $chat->agentLive()->get($id);
            self::assertTrue($state?->isFinished(), "{$id} was closed at the turn's end");
            self::assertSame(SubAgentActivity::OUTCOME_CANCELLED, $state->outcome);
        }
        self::assertCount(2, AgentStrip::items($chat->agentLive()), 'closed, they still linger like any ended run');
        self::assertTrue($chat->subscriptions()?->has('code.agent-linger') === true, 'and keep the idle clock ticking');

        // The run's own end turns up after its turn was abandoned.
        $inbox[] = [self::GENERATION, self::frame(SubAgentActivity::OP_FINISHED, 'run_a', 2, 'tc_1', SubAgentActivity::OUTCOME_COMPLETE)];
        [$chat] = $chat->update(new ToolEventPumpMsg());
        self::assertSame(SubAgentActivity::OUTCOME_COMPLETE, $chat->agentLive()->get('run_a')?->outcome, 'the true end wins over the synthesized one');

        $this->now += AgentLinger::DEFAULT_SECONDS + 1;
        [$chat] = $chat->update(new ToolEventPumpMsg());
        self::assertSame([], AgentStrip::items($chat->agentLive()), 'past the linger both left the strip');
        self::assertNull($chat->subscriptions(), 'and nothing keeps a clock armed');
    }

    /** Stopped with Esc, a run of an incognito session leaves its log no more than one that ended. */
    public function testTheLogOfAnIncognitoRunGoesWhenItsTurnIsCancelled(): void
    {
        $manager = new AgentManager($this->createMock(ProviderInterface::class), new SkillRegistry());
        $manager->unkeptRuns()->add('incog');
        $log = SubAgentTranscriptLog::forRun('incog', 'run_a');
        $log->user('map it');
        [$chat, $inbox] = $this->running(manager: $manager);
        $inbox[] = [self::GENERATION, new SubAgentActivity(SubAgentActivity::OP_STARTED, 'run_a', 'explore', 'map it', 1, '', parentCallId: 'tc_1', transcriptLog: $log->path(), parentSessionId: 'incog')];
        $chat = $this->pump($chat, 1);
        $app = App::new($this->createMock(ProviderInterface::class), 'm')->withChat($chat);
        [$app] = $app->update(new KeyMsg(KeyType::Escape, ''));
        self::assertFileExists($log->path());
        [$app] = $app->update(new KeyMsg(KeyType::Escape, ''));

        self::assertFalse($app->chat?->inFlight, 'precondition: the turn was cancelled');
        self::assertDirectoryDoesNotExist(\dirname($log->path()));
        self::assertFalse($log->assistant('what its process says while it is stopped'));
        self::assertFileDoesNotExist($log->path());
    }

    public function testATurnThatEndsWithEveryRunReportedClosesNothing(): void
    {
        [$chat, $inbox] = $this->running();
        $inbox[] = [self::GENERATION, self::frame(SubAgentActivity::OP_STARTED, 'run_a', 1, 'tc_1')];
        $inbox[] = [self::GENERATION, self::frame(SubAgentActivity::OP_FINISHED, 'run_a', 2, 'tc_1', SubAgentActivity::OUTCOME_COMPLETE)];
        $chat = $this->pump($chat, 2);

        [$chat] = $chat->update(new KeyMsg(KeyType::Escape, ''));
        [$chat] = $chat->update(new KeyMsg(KeyType::Escape, ''));

        self::assertSame(SubAgentActivity::OUTCOME_COMPLETE, $chat->agentLive()->get('run_a')?->outcome);
        self::assertSame(0, OrphanedRuns::of($chat->agentLive())->close($chat->agentLive(), null, null, self::GENERATION), 'nothing was left to close');
    }

    public function testATurnThatSettlesIntoAQueuedPromptClosesItsOwnRunsAtOnce(): void
    {
        [$chat, $inbox] = $this->running(['and then this']);
        $inbox[] = [self::GENERATION, self::frame(SubAgentActivity::OP_QUEUED, SubAgentActivity::queuedId('tc_2'), 1, 'tc_2')];
        $chat = $this->pump($chat, 1);

        [$chat] = $chat->update(new AssistantMsg(Message::assistant('done'), generation: self::GENERATION));
        self::assertTrue($chat->inFlight, 'precondition: the queued prompt went out as the next turn on the same message');

        $state = $chat->agentLive()->get(SubAgentActivity::queuedId('tc_2'));
        self::assertTrue($state?->isFinished(), 'the ended turn\'s orphan is closed at its own end, not the next turn\'s');
        self::assertSame(SubAgentActivity::OUTCOME_CANCELLED, $state->outcome);
    }

    /**
     * A Chat mid-turn on its own inbox, whose registry runs on this test's
     * clock, with $queued waiting behind its turn.
     *
     * @param list<string> $queued
     * @return array{0: Chat, 1: \ArrayObject<int, array{0: int, 1: object}>}
     */
    private function running(array $queued = [], ?AgentManager $manager = null): array
    {
        $inbox = new \ArrayObject();
        AgentLiveRegistry::of($inbox, fn (): float => $this->now);

        return [new Chat(history: [Message::user('go')], backend: new EchoBackend(), inFlight: true, generation: self::GENERATION, liveToolEvents: $inbox, queuedPrompts: $queued, agentManager: $manager), $inbox];
    }

    private function pump(Chat $chat, int $ticks): Chat
    {
        for ($i = 0; $i < $ticks; $i++) {
            [$chat] = $chat->update(new ToolEventPumpMsg());
        }

        return $chat;
    }

    private static function frame(string $op, string $id, int $seq, string $call, string $outcome = ''): SubAgentActivity
    {
        return new SubAgentActivity($op, $id, 'explore', 'map it', $seq, '', parentCallId: $call, outcome: $outcome);
    }
}
