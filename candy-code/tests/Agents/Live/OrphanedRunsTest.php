<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Agents\Live;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Tests\Support\RosterAgent;
use SugarCraft\Code\Agents\AgentManager;
use SugarCraft\Code\Agents\Live\AgentLiveRegistry;
use SugarCraft\Code\Agents\Live\OrphanedRuns;
use SugarCraft\Code\Agents\SubAgent;
use SugarCraft\Code\Events\SubAgentActivity;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Providers\ProviderInterface;
use SugarCraft\Code\Skills\SkillRegistry;

/**
 * The turn-end close for runs whose `finished` frame never reached the
 * parent: only the ended turn's own runs, of its own session, are closed —
 * as cancelled, on the registry's clock — and a real end that turns up
 * later still replaces the synthesized one.
 */
final class OrphanedRunsTest extends TestCase
{
    private float $now = 100.0;

    public function testTheTurnEndClosesOnlyItsOwnUnfinishedRuns(): void
    {
        $live = $this->registry();
        $orphans = OrphanedRuns::of($live);
        $orphans->applyTurnBeats($live, [
            self::beat(SubAgentActivity::OP_QUEUED, SubAgentActivity::queuedId('call_q'), 1, 'call_q'),
            self::beat(SubAgentActivity::OP_STARTED, 'running', 1),
            self::beat(SubAgentActivity::OP_STARTED, 'done', 1),
            self::beat(SubAgentActivity::OP_FINISHED, 'done', 2),
        ], 'sess-a', 3);
        $orphans->applyTurnBeats($live, [self::beat(SubAgentActivity::OP_STARTED, 'other-tab', 1)], 'sess-b', 3);
        // The next turn of the same session, started on the message that ends this one.
        $orphans->applyTurnBeats($live, [self::beat(SubAgentActivity::OP_STARTED, 'next-turn', 1)], 'sess-a', 4);
        // A follow-up run reaches the registry outside any turn.
        $live->apply(self::beat(SubAgentActivity::OP_STARTED, 'follow-up', 1));

        $this->now = 130.0;
        self::assertSame(2, $orphans->close($live, null, 'sess-a', 3));

        foreach ([SubAgentActivity::queuedId('call_q'), 'running'] as $id) {
            $state = $live->get($id);
            self::assertTrue($state?->isFinished(), $id);
            self::assertSame(SubAgentActivity::OUTCOME_CANCELLED, $state->outcome);
            self::assertSame(Lang::t(OrphanedRuns::REASON), $state->error);
            self::assertSame(130.0, $state->finishedAt, 'stamped on a fresh clock, so it lingers from now');
        }
        self::assertSame(SubAgentActivity::OUTCOME_COMPLETE, $live->get('done')?->outcome, 'a finished run keeps its own end');
        self::assertFalse($live->get('other-tab')?->isFinished(), 'another session\'s turn is not this one');
        self::assertFalse($live->get('follow-up')?->isFinished(), 'a run no turn started is not closed by one ending');
        self::assertFalse($live->get('next-turn')?->isFinished(), 'the next turn\'s run is that turn\'s to close');

        self::assertSame(0, $orphans->close($live, null, 'sess-a', 3), 'closing twice closes nothing more');
        self::assertSame(1, $orphans->close($live, null, 'sess-a', 4), 'the next turn closes its own at its end');
    }

    public function testTheMirrorRowIsStoppedWithItsRunAndALocalRowIsLeftAlone(): void
    {
        $live = $this->registry();
        $manager = $this->manager();
        $orphans = OrphanedRuns::of($live);
        $orphans->applyTurnBeats($live, [$manager->projectRemoteSubAgent(self::beat(SubAgentActivity::OP_STARTED, 'mirror', 1))], null, 1);
        $local = $manager->createSubAgent('coder', 'spawned here');
        $local->status = SubAgent::STATUS_RUNNING;
        $orphans->applyTurnBeats($live, [self::beat(SubAgentActivity::OP_STARTED, $local->id, 1)], null, 1);

        $orphans->close($live, $manager, null, 1);

        $row = $manager->subAgent('mirror');
        self::assertSame(SubAgent::STATUS_STOPPED, $row?->status);
        self::assertSame(Lang::t(OrphanedRuns::REASON), $row->error);
        self::assertNotNull($row->completedAt);
        self::assertSame(SubAgent::STATUS_RUNNING, $local->status, 'a row this process runs itself is its own to settle');
    }

    public function testALateRealEndReplacesTheSynthesizedOne(): void
    {
        $live = $this->registry();
        $manager = $this->manager();
        $orphans = OrphanedRuns::of($live);
        $orphans->applyTurnBeats($live, [$manager->projectRemoteSubAgent(self::beat(SubAgentActivity::OP_STARTED, 'run', 1))], 'sess', 1);
        $this->now = 120.0;
        $orphans->close($live, $manager, 'sess', 1);

        $this->now = 125.0;
        $orphans->lateFinishes($live, $manager, [
            self::beat(SubAgentActivity::OP_PROGRESS, 'run', 2),
            self::beat(SubAgentActivity::OP_FINISHED, 'run', 3, outcome: SubAgentActivity::OUTCOME_COMPLETE, resumeId: 'r-1'),
        ]);

        $state = $live->get('run');
        self::assertSame(SubAgentActivity::OUTCOME_COMPLETE, $state?->outcome, 'it really completed');
        self::assertNull($state->error);
        self::assertSame('r-1', $state->resumeId);
        self::assertSame(120.0, $state->finishedAt, 'when it ended stays put, so its linger does not restart');
        self::assertSame(SubAgent::STATUS_COMPLETE, $manager->subAgent('run')?->status, 'the mirror row settles on the real end too');
    }

    public function testALateEndOfARunNobodyClosedFinishesIt(): void
    {
        $live = $this->registry();
        $live->apply(self::beat(SubAgentActivity::OP_STARTED, 'run', 1));
        $this->now = 140.0;

        OrphanedRuns::of($live)->lateFinishes($live, null, [self::beat(SubAgentActivity::OP_FINISHED, 'run', 2, outcome: SubAgentActivity::OUTCOME_FAILED)]);

        self::assertSame(SubAgentActivity::OUTCOME_FAILED, $live->get('run')?->outcome);
        self::assertSame(140.0, $live->get('run')?->finishedAt);
    }

    /** A follow-up that is killed sends no end; its process going away is one. */
    public function testAFollowUpRunEndsWithItsProcess(): void
    {
        $live = $this->registry();
        $manager = $this->manager();
        $live->apply(self::beat(SubAgentActivity::OP_STARTED, 'other', 1));
        [$onActivity, $onEnd] = OrphanedRuns::followUp($live, $manager);
        $onActivity(self::beat(SubAgentActivity::OP_STARTED, 'follow-up', 1));
        $onActivity(self::beat(SubAgentActivity::OP_STARTED, 'nested', 1));
        $onActivity(self::beat(SubAgentActivity::OP_FINISHED, 'nested', 2));

        $this->now = 150.0;
        $onEnd('killed by signal 9');

        $state = $live->get('follow-up');
        self::assertSame(SubAgentActivity::OUTCOME_FAILED, $state?->outcome);
        self::assertSame('killed by signal 9', $state->error);
        self::assertSame(150.0, $state->finishedAt);
        self::assertSame(SubAgent::STATUS_STOPPED, $manager->subAgent('follow-up')?->status);
        self::assertSame(SubAgentActivity::OUTCOME_COMPLETE, $live->get('nested')?->outcome, 'its own end stands');
        self::assertFalse($live->get('other')?->isFinished(), 'only what this follow-up opened');
    }

    private function registry(): AgentLiveRegistry
    {
        return AgentLiveRegistry::new(fn (): float => $this->now);
    }

    private function manager(): AgentManager
    {
        $manager = new AgentManager($this->createMock(ProviderInterface::class), new SkillRegistry());
        $manager->register(RosterAgent::named('coder'));

        return $manager;
    }

    private static function beat(string $op, string $id, int $seq, ?string $call = null, string $outcome = '', ?string $resumeId = null): SubAgentActivity
    {
        return new SubAgentActivity($op, $id, 'coder', 'a task', $seq, '', parentCallId: $call ?? 'call_' . $id, outcome: $outcome !== '' ? $outcome : ($op === SubAgentActivity::OP_FINISHED ? SubAgentActivity::OUTCOME_COMPLETE : ''), resumeId: $resumeId);
    }
}
