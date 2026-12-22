<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Tui;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Agents\Agent;
use SugarCraft\Code\Agents\Live\AgentLiveRegistry;
use SugarCraft\Code\Agents\Live\WorkflowRunProjection;
use SugarCraft\Code\Background\BackgroundSession;
use SugarCraft\Code\Background\BackgroundSessionStatus;
use SugarCraft\Code\Background\BackgroundSupervisor;
use SugarCraft\Code\Events\SubAgentActivity;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Tui\WorkflowChip;
use SugarCraft\Code\Workflows\WorkflowProgressJournal;

/**
 * The status-bar chip of the background workflow runs: nothing when none
 * runs, the run's name and stage progress when one does, a count when more do.
 */
final class WorkflowChipTest extends TestCase
{
    private string $root;
    private float $clock = 0.0;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/cc-wfchip-' . bin2hex(random_bytes(6));
        mkdir($this->root, 0o700, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->root . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->root);
    }

    public function testNoRunIsNoChip(): void
    {
        self::assertSame('', WorkflowChip::text($this->registry()));
    }

    public function testOneRunShowsItsNameThenItsStageProgress(): void
    {
        $journal = WorkflowProgressJournal::at($this->root . '/plan-00000001-1' . WorkflowProgressJournal::SUFFIX);
        $journal->runStarted('plan-00000001-1', 'port the parser to the new grammar', ['scan', 'fix']);
        $supervisor = new BackgroundSupervisor(tempRoot: $this->root);
        $supervisor->addSession(self::session('sess_20261218120000_00000001', 'workflow: port the parser to the new grammar', $journal->path()));
        $registry = $this->registry();
        WorkflowRunProjection::of($registry)->sync($registry, $supervisor);

        self::assertSame(Lang::t('tui.workflow.chip.one', ['name' => 'port the parser to the …']), WorkflowChip::text($registry), 'a long name is clipped');

        $journal->stage('scan', 'started');
        $journal->agentStarted('scan-1', 'coder');
        WorkflowRunProjection::of($registry)->sync($registry, $supervisor);

        self::assertSame(
            Lang::t('tui.workflow.chip.stage', ['name' => 'port the parser to the …', 'progress' => 'scan 1/2 · ' . Lang::t('tui.workflow.progress.running', ['count' => '1'])]),
            WorkflowChip::text($registry),
        );
    }

    /** The chip says it while the run goes on, and the row of a daemon's run once it is over. */
    public function testAnOptionalStageThatFailedIsCounted(): void
    {
        $journal = WorkflowProgressJournal::at($this->root . '/plan-00000001-1' . WorkflowProgressJournal::SUFFIX);
        $journal->runStarted('plan-00000001-1', 'ship', ['lint', 'build']);
        $journal->stage('lint', 'started', 1);
        $journal->stage('lint', 'failed', 1, 'it broke', optional: true);
        $supervisor = new BackgroundSupervisor(tempRoot: $this->root);
        $supervisor->addSession(self::session('sess_20261218120000_00000001', 'workflow: ship', $journal->path()));
        $registry = $this->registry();
        WorkflowRunProjection::of($registry)->sync($registry, $supervisor);
        self::assertSame('wf ship: lint 1/2 · 1 optional failed', WorkflowChip::text($registry));

        $journal->stage('build', 'started', 1);
        $journal->stage('build', 'completed', 1);
        $journal->runEnded('completed', 0, 0.0, 1);
        $supervisor->addSession(self::session('sess_20261218120000_00000001', 'workflow: ship', $journal->path(), status: BackgroundSessionStatus::Completed));
        WorkflowRunProjection::of($registry)->sync($registry, $supervisor);

        $row = array_values($registry->all())[0];
        self::assertSame([SubAgentActivity::OUTCOME_COMPLETE, '1 optional stage failed'], [$row->outcome, $row->error]);
    }

    public function testSeveralRunsAreCounted(): void
    {
        $supervisor = new BackgroundSupervisor(tempRoot: $this->root);
        $supervisor->addSession(self::session('sess_20261218120000_00000002', 'workflow: a', null, 'plan-00000002-1'));
        $supervisor->addSession(self::session('sess_20261218120000_00000003', 'workflow: b', null, 'plan-00000003-1'));
        $registry = $this->registry();
        WorkflowRunProjection::of($registry)->sync($registry, $supervisor);

        self::assertSame(Lang::t('tui.workflow.chip.many', ['count' => 2]), WorkflowChip::text($registry));
    }

    private function registry(): AgentLiveRegistry
    {
        return AgentLiveRegistry::new(fn (): float => $this->clock += 1.0);
    }

    private static function session(string $id, string $name, ?string $journal, string $runId = 'plan-00000001-1', BackgroundSessionStatus $status = BackgroundSessionStatus::Running): BackgroundSession
    {
        return new BackgroundSession(
            id: $id,
            name: $name,
            agent: new Agent(name: 'workflow', description: 'd', prompt: '', model: 'm', provider: 'p', tools: [], skillNames: [], hooks: [], isActive: true),
            task: 'run it',
            workingDirectory: '/tmp',
            tags: array_values(array_filter(['workflow', 'workflow-run:' . $runId, $journal === null ? null : 'workflow-journal:' . $journal, 'parent:conv-1'])),
            status: $status,
        );
    }
}
