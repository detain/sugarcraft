<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Agents;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Agents\AgentManager;
use SugarCraft\Code\Agents\Live\AgentLinger;
use SugarCraft\Code\Agents\Live\AgentLiveRegistry;
use SugarCraft\Code\Agents\SubAgent;
use SugarCraft\Code\Events\SubAgentActivity;
use SugarCraft\Code\Skills\SkillRegistry;
use SugarCraft\Code\Tests\Support\RosterAgent;
use SugarCraft\Code\Tests\Support\ScriptedProvider;

/**
 * The PARENT half of the sub-agent visibility fix: SubAgentActivity frames
 * (however they arrived — socket here, wire in the codec test) materialise as
 * mirror rows in the parent's AgentManager so active(), liveOutput(), the
 * dashboard, and AgentsCommand render delegated runs unchanged. Pins the
 * projection's fail-closed edges too: orphan beats, unknown roster names, and
 * post-terminal stragglers must NOT invent or resurrect rows, and clearing
 * between turns removes mirrors without ever touching genuinely-spawned
 * local rows.
 */
final class AgentManagerProjectionTest extends TestCase
{
    private function manager(): AgentManager
    {
        $manager = new AgentManager(new ScriptedProvider([]), new SkillRegistry());
        // Registered INACTIVE on purpose: every "working" verdict below must
        // come from the projected mirror, never from the registration.
        $manager->register(RosterAgent::named('coder')->withActive(false));

        return $manager;
    }

    private static function beat(
        string $op,
        string $id,
        string $name,
        string $task = '',
        int $seq = 1,
        string $tail = '',
    ): SubAgentActivity {
        return new SubAgentActivity($op, $id, $name, $task, $seq, $tail);
    }

    public function testAStartedBeatMaterialisesAWorkingMirrorRow(): void
    {
        $manager = $this->manager();

        $manager->projectRemoteSubAgent(self::beat(SubAgentActivity::OP_STARTED, 'cid-1', 'coder', 'Audit sugar-core', 1, 'begins'));

        $this->assertSame(1, $manager->projectedSubAgentCount());
        $this->assertTrue($manager->isWorking('coder'), 'the dashboard dot flips on from the open beat alone');
        $this->assertSame(['coder'], array_map(static fn ($a) => $a->name, $manager->active()));
        $row = $manager->subAgent('cid-1');
        $this->assertNotNull($row);
        $this->assertSame(SubAgent::STATUS_RUNNING, $row->status);
        $this->assertSame('begins', $row->output);
        $this->assertNotNull($row->startedAt, 'elapsed time reads from the beat, not from construction');
        $this->assertNull($row->permissionGate, 'a mirror observes, it does not execute — no gate to seal');
    }

    public function testAnOrphanProgressBeatIsDropped(): void
    {
        $manager = $this->manager();

        $manager->projectRemoteSubAgent(self::beat(SubAgentActivity::OP_PROGRESS, 'ghost', 'coder', '', 4, 'stray tail'));

        $this->assertSame(0, $manager->projectedSubAgentCount(), 'no started beat, no row — out-of-order frames must not invent one');
        $this->assertFalse($manager->isWorking('coder'));
    }

    public function testAStartedBeatForAnUnknownRosterNameIsDropped(): void
    {
        $manager = $this->manager();

        $manager->projectRemoteSubAgent(self::beat(SubAgentActivity::OP_STARTED, 'cid-1', 'no-such-agent', 'task', 1, ''));

        $this->assertSame(0, $manager->projectedSubAgentCount());
        $this->assertNull($manager->subAgent('cid-1'));
    }

    public function testProgressBeatsStreamIntoTheLiveBuffers(): void
    {
        $manager = $this->manager();
        $manager->projectRemoteSubAgent(self::beat(SubAgentActivity::OP_STARTED, 'cid-1', 'coder', 'task', 1, ''));

        $manager->projectRemoteSubAgent(self::beat(SubAgentActivity::OP_PROGRESS, 'cid-1', 'coder', '', 2, 'step one done'));

        $row = $manager->subAgent('cid-1');
        $this->assertNotNull($row);
        $this->assertSame(SubAgent::STATUS_STREAMING, $row->status);
        $this->assertSame('step one done', $row->output);
        $this->assertSame(['coder' => 'step one done'], $manager->liveOutputs(), 'the strip sees a delegation in flight');
        $this->assertSame('step one done', $manager->liveOutput('coder'));
    }

    /**
     * P-B1: a v2 finished beat says how the run ended, and the mirror shows
     * it — a failed delegation used to settle COMPLETE.
     */
    public function testAFinishedBeatsOutcomeDecidesTheRowsStatus(): void
    {
        $cases = [
            SubAgentActivity::OUTCOME_FAILED => [SubAgent::STATUS_FAILED, 'step cap 50 reached'],
            SubAgentActivity::OUTCOME_CANCELLED => [SubAgent::STATUS_STOPPED, 'cancelled by the user'],
            // P-E3: the foreground leg stopped; a background session goes on.
            SubAgentActivity::OUTCOME_BACKGROUNDED => [SubAgent::STATUS_STOPPED, 'moved to the background'],
            SubAgentActivity::OUTCOME_EMPTY => [SubAgent::STATUS_COMPLETE, null],
            SubAgentActivity::OUTCOME_COMPLETE => [SubAgent::STATUS_COMPLETE, null],
            // Report G: a capped run carries its summary as a report, so it
            // settles COMPLETE — flagged, so the pane says it stopped at the cap.
            SubAgentActivity::OUTCOME_STEP_CAP => [SubAgent::STATUS_COMPLETE, null],
        ];

        foreach ($cases as $outcome => [$status, $error]) {
            $manager = $this->manager();
            $manager->projectRemoteSubAgent(self::beat(SubAgentActivity::OP_STARTED, 'cid-1', 'coder', 'task'));
            $manager->projectRemoteSubAgent(new SubAgentActivity(
                SubAgentActivity::OP_FINISHED, 'cid-1', 'coder', '', 2, 'trail',
                outcome: $outcome,
                error: \in_array($outcome, [SubAgentActivity::OUTCOME_COMPLETE, SubAgentActivity::OUTCOME_STEP_CAP], true) ? null : ($error ?? 'ignored for a completed run'),
            ));

            $row = $manager->subAgent('cid-1');
            $this->assertNotNull($row);
            $this->assertSame($status, $row->status, "outcome {$outcome}");
            $this->assertSame($error, $row->error, "outcome {$outcome}");
            $this->assertNotNull($row->completedAt);
            $this->assertSame($outcome === SubAgentActivity::OUTCOME_STEP_CAP, $row->stepCapped, "outcome {$outcome}");
        }
    }

    /**
     * A Task member waiting for a delegation slot shows as PENDING under its
     * placeholder id, and its own started beat replaces the placeholder.
     */
    public function testAQueuedPlaceholderIsReplacedByTheMembersStartedBeat(): void
    {
        $manager = $this->manager();
        $placeholder = SubAgentActivity::queuedId('tc_2');

        $manager->projectRemoteSubAgent(new SubAgentActivity(
            SubAgentActivity::OP_QUEUED, $placeholder, 'coder', 'task', 1, '', parentCallId: 'tc_2',
        ));

        $row = $manager->subAgent($placeholder);
        $this->assertNotNull($row);
        $this->assertSame(SubAgent::STATUS_PENDING, $row->status, 'waiting for a slot is not running');
        $this->assertNull($row->startedAt);

        $manager->projectRemoteSubAgent(new SubAgentActivity(
            SubAgentActivity::OP_STARTED, 'cid-2', 'coder', 'task', 1, '', parentCallId: 'tc_2',
        ));

        $this->assertNull($manager->subAgent($placeholder), 'the placeholder gives way to the real run');
        $this->assertSame(SubAgent::STATUS_RUNNING, $manager->subAgent('cid-2')?->status);
        $this->assertSame(1, $manager->projectedSubAgentCount());
    }

    public function testFinishedSettlesTheRowTerminalAndLateBeatsCannotReviveIt(): void
    {
        $manager = $this->manager();
        $manager->projectRemoteSubAgent(self::beat(SubAgentActivity::OP_STARTED, 'cid-1', 'coder', 'task', 1, ''));
        $manager->projectRemoteSubAgent(self::beat(SubAgentActivity::OP_PROGRESS, 'cid-1', 'coder', '', 2, 'working'));

        $manager->projectRemoteSubAgent(self::beat(SubAgentActivity::OP_FINISHED, 'cid-1', 'coder', '', 3, 'final report'));

        $row = $manager->subAgent('cid-1');
        $this->assertNotNull($row);
        $this->assertSame(SubAgent::STATUS_COMPLETE, $row->status);
        $this->assertNotNull($row->completedAt);
        $this->assertSame([], $manager->liveOutputs(), 'a settled row leaves the live strip');
        $this->assertSame('final report', $manager->liveOutput('coder'), 'but the report stays peekable');

        $manager->projectRemoteSubAgent(self::beat(SubAgentActivity::OP_PROGRESS, 'cid-1', 'coder', '', 9, 'too late'));

        $this->assertSame('final report', $row->output, 'post-terminal stragglers are ignored, not applied out of order');
        $this->assertSame(SubAgent::STATUS_COMPLETE, $row->status);
    }

    public function testClearingRemovesMirrorsButNeverLocalRows(): void
    {
        $manager = $this->manager();
        $manager->projectRemoteSubAgent(self::beat(SubAgentActivity::OP_STARTED, 'mirror-1', 'coder', 'task', 1, ''));
        $local = $manager->createSubAgent('coder', 'genuinely spawned');

        $manager->clearProjectedSubAgents();

        $this->assertNull($manager->subAgent('mirror-1'));
        $this->assertSame(0, $manager->projectedSubAgentCount());
        $rows = $manager->subAgentsOf('coder');
        $this->assertCount(1, $rows, 'the local spawn is the manager\'s own bookkeeping — clearing display state must not destroy it');
        $this->assertSame($local->id, $rows[0]->id);
    }

    public function testTwoConcurrentRunsOfOneNameStayTwoDistinctRows(): void
    {
        $manager = $this->manager();
        $manager->projectRemoteSubAgent(self::beat(SubAgentActivity::OP_STARTED, 'run-a', 'coder', 'first task', 1, 'A1'));
        $manager->projectRemoteSubAgent(self::beat(SubAgentActivity::OP_STARTED, 'run-b', 'coder', 'second task', 1, 'B1'));

        $this->assertCount(2, $manager->subAgentsOf('coder'), 'the id, not the name, is the projection key');

        $manager->projectRemoteSubAgent(self::beat(SubAgentActivity::OP_PROGRESS, 'run-a', 'coder', '', 2, 'A2'));

        $this->assertSame("A2\nB1", $manager->liveOutput('coder'), 'creation order, newest last, both runs rolled up');
    }

    /**
     * The Agents pane's run rows: every run still going, and an ended one
     * only while its registry run is inside the agent-list linger — a
     * finished mirror whose registry run finished lingers, a finished local
     * run the registry never heard of leaves at once.
     */
    public function testListedRunsAreLiveRunsAndEndedOnesInsideTheirLinger(): void
    {
        $now = 100.0;
        $live = AgentLiveRegistry::new(static function () use (&$now): float {
            return $now;
        });
        $manager = $this->manager();
        $finished = self::beat(SubAgentActivity::OP_FINISHED, 'done', 'coder', '', 2, 'report');
        foreach ([
            self::beat(SubAgentActivity::OP_STARTED, 'live', 'coder', 'still going', 1, ''),
            self::beat(SubAgentActivity::OP_STARTED, 'done', 'coder', 'finished', 1, ''),
            $finished,
        ] as $beat) {
            $live->apply($manager->projectRemoteSubAgent($beat));
        }
        $queued = $manager->createSubAgent('coder', 'queued locally');
        $settled = $manager->createSubAgent('coder', 'finished locally');
        $settled->status = SubAgent::STATUS_COMPLETE;

        $ids = static fn (): array => array_map(static fn (SubAgent $run): string => $run->id, AgentLinger::runsOf($manager, 'coder', $live, 10));

        $this->assertSame(['live', 'done', $queued->id], $ids(), 'an ended local run the registry never heard of is not listed');
        $this->assertSame([], AgentLinger::runsOf($manager, 'nobody', $live, 10));

        $now += 10.5;
        $live->advance();
        $this->assertSame(['live', $queued->id], $ids(), 'the finished mirror left with its linger, before any dispatch cleared it');
        $this->assertNotNull($manager->subAgent('done'), 'the row itself is still held until the dispatch bound');
    }

    /**
     * A beat's running totals land on the mirror row as it works — tokens,
     * cost and the trail's real line count — and a late, older beat can never
     * wind them backwards.
     */
    public function testBeatsCarryRunningTotalsOntoTheMirrorRowAndNeverLowerThem(): void
    {
        $manager = $this->manager();
        $manager->projectRemoteSubAgent(new SubAgentActivity(SubAgentActivity::OP_STARTED, 'cid-1', 'coder', 'task', 1, ''));
        $manager->projectRemoteSubAgent(new SubAgentActivity(SubAgentActivity::OP_PROGRESS, 'cid-1', 'coder', '', 3, "a\nb", 800, 0.02, 40));
        $manager->projectRemoteSubAgent(new SubAgentActivity(SubAgentActivity::OP_PROGRESS, 'cid-1', 'coder', '', 2, 'a', 300, 0.01, 10));

        $row = $manager->subAgent('cid-1');
        $this->assertNotNull($row);
        $this->assertSame(800, $row->tokensUsed);
        $this->assertSame(0.02, $row->costUsd);
        $this->assertSame(40, $row->outputLineCount(), 'the tail holds 1 line, the run produced 40');
        $this->assertSame(800, $manager->tokensUsed('coder'), 'the agent roll-up reads the live figure too');
    }
}
