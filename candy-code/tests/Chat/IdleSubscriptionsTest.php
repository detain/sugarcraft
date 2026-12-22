<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Chat;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Agents\Live\AgentLinger;
use SugarCraft\Code\Agents\Live\AgentLiveRegistry;
use SugarCraft\Code\Background\Schedule;
use SugarCraft\Code\Background\ScheduleRegistry;
use SugarCraft\Code\Chat;
use SugarCraft\Code\Diagnostics\NoticeSink;
use SugarCraft\Code\Events\SubAgentActivity;
use SugarCraft\Code\Host\WorkspaceContext;
use SugarCraft\Code\App\AnimationTickMsg;
use SugarCraft\Code\Tui\AgentStrip;

/**
 * Two of `Chat::subscriptions()`' between-turn ticks (the O-2g carried
 * handoffs): the live agents strip's linger clock advances while the chat is
 * idle (P-B3), and the runtime-notice poll reads THIS session's notice inbox
 * — the workspace's — rather than whichever sink the process routes to
 * (W2-e).
 */
final class IdleSubscriptionsTest extends TestCase
{
    private float $now = 1000.0;

    public function testAFinishedRunKeepsTheStripClockTickingUntilItAgesOut(): void
    {
        $live = AgentLiveRegistry::new(fn (): float => $this->now);
        $chat = new Chat(workspace: WorkspaceContext::new()->withService(AgentLiveRegistry::class, $live));
        self::assertNull($chat->subscriptions(), 'nothing delegated, nothing armed');

        $live->apply(new SubAgentActivity(SubAgentActivity::OP_STARTED, 'r1', 'explore', 'a task', 1, '', parentCallId: 'call_1'));
        self::assertTrue($chat->subscriptions()?->has('code.animation') === true, 'a run still going animates, so its clock ticks');

        $live->apply(new SubAgentActivity(SubAgentActivity::OP_FINISHED, 'r1', 'explore', '', 2, 'done', parentCallId: 'call_1'));
        $armed = $chat->subscriptions();
        self::assertNotNull($armed, 'a finished run lingering on the strip arms the idle clock');
        self::assertTrue($armed->has('code.agent-linger'));
        self::assertFalse($armed->has('code.animation'), 'nothing runs, so nothing steps');

        $this->now += AgentLinger::DEFAULT_SECONDS + 1;
        [$ticked] = $chat->update(new AnimationTickMsg());

        self::assertSame($this->now, $live->now(), 'the tick advanced the strip\'s clock');
        self::assertSame([], AgentStrip::items($live), 'and the run aged off the strip');
        self::assertNull($ticked->subscriptions(), 'so the next reconcile drops the tick');
    }

    public function testMidTurnTheToolEventTickCarriesTheStripClockInstead(): void
    {
        $live = AgentLiveRegistry::new(fn (): float => $this->now);
        $live->apply(new SubAgentActivity(SubAgentActivity::OP_FINISHED, 'r2', 'review', '', 2, 'done', parentCallId: 'call_2'));
        $subscriptions = (new Chat(
            inFlight: true,
            workspace: WorkspaceContext::new()->withService(AgentLiveRegistry::class, $live),
        ))->subscriptions();

        self::assertNotNull($subscriptions);
        self::assertTrue($subscriptions->has('code.tool-event-poll'));
        self::assertFalse($subscriptions->has('code.agent-linger'), 'one clock at a time');
    }

    public function testTheNoticePollReadsTheWorkspacesOwnInbox(): void
    {
        $inbox = NoticeSink::new();
        $inbox->arm(crossFork: false);
        $chat = new Chat(drainsRuntimeNotices: true, workspace: WorkspaceContext::new(notices: $inbox));
        self::assertNull($chat->subscriptions(), 'an empty session inbox arms nothing');

        self::assertTrue($inbox->record('the parser dropped a duplicate parameter'));
        $armed = $chat->subscriptions();

        self::assertNotNull($armed, 'a notice pending in THIS session\'s inbox arms the poll');
        self::assertTrue($armed->has('code.runtime-notice-poll'));
    }

    public function testAParkedTabComputesNoneOfTheForegroundOnlyPolls(): void
    {
        // P1-8: the shell drops these ids for a parked tab anyway, so the
        // probes behind them (the supervisor's index directory) never run.
        $schedules = ScheduleRegistry::inMemory();
        $schedules->add(new Schedule(name: 'loop-1', everySeconds: 60, prompt: 'p', nextDue: time() + 60, persisted: false));
        $chat = new Chat(inFlight: true, scheduleRegistry: $schedules);

        self::assertTrue($chat->subscriptions()?->has('code.background-poll') ?? false, 'the foreground polls');

        $parked = $chat->subscriptions(parked: true);
        self::assertNotNull($parked);
        self::assertFalse($parked->has('code.background-poll'));
        self::assertFalse($parked->has('code.schedule-watch'));
        self::assertFalse($parked->has('code.status-line'));
        self::assertTrue($parked->has('code.tool-event-poll'), 'the tab\'s own turn keeps its pump');
    }
}
