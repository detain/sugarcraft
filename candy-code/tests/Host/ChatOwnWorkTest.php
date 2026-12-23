<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Host;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Agents\Agent;
use SugarCraft\Code\Agents\Live\WorkflowRunProjection;
use SugarCraft\Code\Background\BackgroundSession;
use SugarCraft\Code\Background\BackgroundSessionStatus;
use SugarCraft\Code\Background\BackgroundShellRegistry;
use SugarCraft\Code\Background\BackgroundSupervisor;
use SugarCraft\Code\Host\ChatApproval;
use SugarCraft\Code\Host\ChatTextJudge;
use SugarCraft\Code\Host\Commands\CommandContext;
use SugarCraft\Code\Host\Commands\CommandResult;
use SugarCraft\Code\Host\WorkspaceContext;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Permissions\PermissionAction;
use SugarCraft\Code\Permissions\PermissionRule;
use SugarCraft\Code\Tests\Host\Support\ChatCommandRun;
use SugarCraft\Code\Tests\Server\Support\ProtocolFixture;
use SugarCraft\Code\Workflows\WorkflowEngine;
use SugarCraft\Code\Workflows\WorkflowProgressJournal;
use SugarCraft\Code\Workflows\WorkflowRegistry;

/** A chat's sender who is no named approver sees and stops only the work of the chat's own session. */
final class ChatOwnWorkTest extends TestCase
{
    private const OWN_JOB = 'sess_20260101000000_aaaaaaaa';

    private const FOREIGN_JOB = 'sess_20260101000000_bbbbbbbb';

    private const NO_JOB = 'sess_20260101000000_cccccccc';

    private string $dir;

    private BackgroundSupervisor $supervisor;

    protected function setUp(): void
    {
        $this->dir = (string) realpath(sys_get_temp_dir()) . '/cow' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/workflows/' . WorkflowEngine::PAUSE_DIR, 0o700, true);
        $this->supervisor = new BackgroundSupervisor();
        $this->background(self::OWN_JOB, 'my job', 's1');
        $this->background(self::FOREIGN_JOB, 'their job', 's2');
        $this->background('sess_20260101000000_dddddddd', 'nightly job', null);
        $this->background('sess_20260101000000_eeeeeeee', 'workflow: their plan', 's2', 'plan-22222222-1');
        $this->record('plan-11111111-1', 'report', 's1', 100);
        $this->record('plan-11111111-2', 'report', 's1', 200);
        $this->record('plan-22222222-1', 'secret', 's2', 300);
        $this->record('plan-22222222-2', 'report', 's2', 400);
    }

    protected function tearDown(): void
    {
        ProtocolFixture::removeTree($this->dir);
    }

    #[TestWith(['/tasks'])]
    #[TestWith(['/bg stop'])]
    public function testOnlyTheWorkOfThisSessionIsListed(string $text): void
    {
        foreach ([ChatApproval::None, ChatApproval::Open] as $approval) {
            $said = $this->said($text, $approval);
            self::assertStringContainsString(self::OWN_JOB, $said);
            foreach ([self::FOREIGN_JOB, 'their job', 'nightly job', 'their plan', 'plan-22222222-1'] as $other) {
                self::assertStringNotContainsString($other, $said);
            }
        }

        $named = $this->said($text, ChatApproval::Named);
        self::assertStringContainsString(self::OWN_JOB, $named);
        self::assertStringContainsString(self::FOREIGN_JOB, $named);
    }

    /** Whether an id exists elsewhere is not for this sender to know. */
    #[TestWith(['/bg stop %s', self::FOREIGN_JOB, self::NO_JOB])]
    #[TestWith(['/workflow view %s', 'plan-22222222-1', 'plan-33333333-1'])]
    #[TestWith(['/workflow status %s', 'plan-22222222-1', 'plan-33333333-1'])]
    #[TestWith(['/workflow pause %s', 'plan-22222222-1', 'plan-33333333-1'])]
    #[TestWith(['/workflow resume %s', 'plan-22222222-1', 'plan-33333333-1'])]
    #[TestWith(['/workflow view %s', 'secret', 'nothing'])]
    #[TestWith(['/workflow status %s', 'secret', 'nothing'])]
    public function testAnIdOfAnotherSessionIsAnsweredLikeNone(string $form, string $foreign, string $unknown): void
    {
        $answers = [];
        foreach ([$foreign, $unknown] as $id) {
            $answer = $this->answer(sprintf($form, $id), ChatApproval::Open);
            self::assertInstanceOf(CommandResult::class, $answer);
            self::assertSame([], $answer->effects, 'nothing is started for it');
            self::assertTrue($answer->rows[1]->error);
            $answers[] = str_replace($id, 'ID', ChatCommandRun::said($answer));
        }

        self::assertSame($answers[0], $answers[1]);
        self::assertTrue($this->supervisor->session(self::FOREIGN_JOB)?->isActive());
    }

    public function testWorkOfThisSessionCanBeStoppedAndLookedAt(): void
    {
        $stop = $this->answer('/bg stop ' . self::OWN_JOB, ChatApproval::Open);
        self::assertInstanceOf(CommandResult::class, $stop);
        self::assertCount(1, $stop->effects);

        self::assertStringContainsString('plan-11111111-1', $this->said('/workflow view plan-11111111-1', ChatApproval::Open));
        self::assertStringContainsString('plan-11111111-2', $this->said('/workflow view report', ChatApproval::Open), 'a name is the latest run of this session');
        self::assertStringContainsString('plan-22222222-1', $this->said('/workflow view plan-22222222-1', ChatApproval::Named));
    }

    /** A shell is read and stopped as the tool that does it, and what is typed into one is judged as it stands. */
    #[TestWith(['/tasks tail sh-00000000', 'ShellOutput'])]
    #[TestWith(['/tasks stop sh-00000000', 'ShellStop'])]
    #[TestWith(['/shells send sh-00000000 a  b', 'ShellSend(a  b)'])]
    public function testTheRuleIsAskedAboutWhatIsDone(string $text, string $rule): void
    {
        $refused = $this->answer($text, ChatApproval::Named, [new PermissionRule($rule, PermissionAction::Deny)]);

        self::assertSame(Lang::t('host.chat.reason.denied', ['tool' => explode('(', $rule)[0]]), $refused);
    }

    /** A run goes on with its workflow, so it is held to that one's name, whichever way the run is named. */
    #[TestWith([ChatApproval::Open])]
    #[TestWith([ChatApproval::Named])]
    public function testARunIsResumedAsItsWorkflow(ChatApproval $approval): void
    {
        $plan = "name: Weekly\nstages:\n  - name: one\n    type: command\n    run: 'true'\n";
        file_put_contents($this->dir . '/workflows/weekly.yaml', $plan);
        $engine = new WorkflowEngine(new WorkflowRegistry($this->dir . '/workflows'));
        $engine->setSession('s1');
        $runId = $engine->claimPlanRun($plan, [], 'weekly', byUser: true);

        $refused = $this->answer('/workflow resume ' . $runId, $approval, [new PermissionRule('Workflow(weekly)', PermissionAction::Deny)]);
        self::assertSame(Lang::t('host.chat.reason.denied', ['tool' => 'Workflow']), $refused);

        $resumed = $this->answer('/workflow resume ' . $runId, $approval);
        self::assertInstanceOf(CommandResult::class, $resumed);
        self::assertCount(1, $resumed->effects, 'without the rule it goes on');
    }

    private function said(string $text, ChatApproval $approval): string
    {
        return ChatCommandRun::said($this->answer($text, $approval));
    }

    /** @param list<PermissionRule> $rules */
    private function answer(string $text, ChatApproval $approval, array $rules = []): CommandResult|string
    {
        return ChatCommandRun::answer($text, $approval, $this->dir, fn (ChatTextJudge $judge): CommandContext => CommandContext::new(
            sessionId: 's1',
            root: $this->dir,
            workspace: WorkspaceContext::new(root: $this->dir)
                ->withService(BackgroundShellRegistry::class, BackgroundShellRegistry::forSession('serve', $this->dir . '/shells')),
            backgroundSupervisor: $this->supervisor,
            workflowEngine: new WorkflowEngine(new WorkflowRegistry($this->dir . '/workflows')),
            chat: $judge,
        ), $rules);
    }

    private function background(string $id, string $name, ?string $startedBy, ?string $runId = null): void
    {
        $this->supervisor->addSession(new BackgroundSession(
            id: $id,
            name: $name,
            agent: new Agent(name: 'bg', description: 'probe', prompt: 'go', model: 'm', provider: 'p', tools: [], skillNames: [], hooks: [], isActive: true),
            task: 'go',
            workingDirectory: $this->dir,
            status: BackgroundSessionStatus::Running,
            tags: [
                ...($startedBy === null ? [] : [BackgroundSession::PARENT_TAG_PREFIX . $startedBy]),
                ...($runId === null ? [] : [WorkflowRunProjection::RUN_TAG_PREFIX . $runId]),
            ],
        ));
    }

    /** The journal of a run $session started, last written at $at. */
    private function record(string $runId, string $workflow, string $session, int $at): void
    {
        $journal = WorkflowProgressJournal::pathFor($this->dir . '/workflows/' . WorkflowEngine::PAUSE_DIR, $runId);
        file_put_contents($journal, json_encode(['e' => WorkflowProgressJournal::E_RUN, 't' => $at, 'name' => $workflow, 'session' => $session, 'stages' => []]) . "\n");
        touch($journal, $at);
    }
}
