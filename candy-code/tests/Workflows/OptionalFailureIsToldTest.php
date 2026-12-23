<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Workflows;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Agents\AgentStatus;
use SugarCraft\Code\Host\Commands\WorkflowCommand;
use SugarCraft\Code\Message;
use SugarCraft\Code\Protocol\Methods\WorkflowMethods;
use SugarCraft\Code\Tests\Workflows\Support\DrivesPlansTrait;
use SugarCraft\Code\Tools\BuiltIn\WorkflowTool;
use SugarCraft\Code\Workflows\BackgroundWorkflowRun;
use SugarCraft\Code\Workflows\WorkflowResult;
use SugarCraft\Code\Workflows\WorkflowStatus;

/**
 * A run that went on without an optional stage completed, and every report says
 * in the same breath what it lost. The word a program reads stays `completed`.
 */
final class OptionalFailureIsToldTest extends TestCase
{
    use DrivesPlansTrait;

    private const LINT_STAGE = "  - {name: lint, prompt: lint, optional: true}\n";
    private const DOCS_STAGE = "  - {name: docs, prompt: docs, optional: true}\n";
    private const WORK_STAGE = "  - {name: work, prompt: work}\n";

    /** @return iterable<string, array{0: string, 1: string, 2: int}> the stages, what is told, and the number */
    public static function runs(): iterable
    {
        yield 'nothing failed' => [self::WORK_STAGE, 'completed', 0];
        yield 'one' => [self::LINT_STAGE . self::WORK_STAGE, 'completed, 1 optional stage failed', 1];
        yield 'two' => [self::LINT_STAGE . self::DOCS_STAGE . self::WORK_STAGE, 'completed, 2 optional stages failed', 2];
        yield 'one inside an included workflow' => ["  - {name: use, uses: inner}\n", 'completed, 1 optional stage failed', 1];
        yield 'one inside two included workflows' => ["  - {name: use, uses: outer}\n" . self::DOCS_STAGE, 'completed, 2 optional stages failed', 2];
    }

    #[DataProvider('runs')]
    public function testEveryReportSaysHowManyOptionalStagesFailed(string $stages, string $told, int $failed): void
    {
        $result = $this->ran($stages);
        $workflow = $this->plans()->fromYamlString($this->plan($stages), 'plan');

        self::assertSame(WorkflowStatus::Completed, $result->status);
        self::assertSame($failed, $result->optionalFailed());
        $tool = WorkflowTool::fullReport($workflow, $result, $this->root);
        $message = BackgroundWorkflowRun::summary($workflow, $result, $this->root . '/r.md', $this->root);
        $reply = WorkflowCommand::describeWorkflowResult('plan', $result);
        self::assertStringStartsWith("Workflow 'plan' {$told}: ", $tool);
        self::assertStringStartsWith("Workflow 'plan' {$told}: ", $message);
        self::assertStringStartsWith("**Workflow 'plan' {$told}**", $reply);
        self::assertStringContainsString("Status: {$told}\n", $reply);
        foreach ($failed === 0 ? [] : [$message, $reply] as $report) {
            self::assertStringContainsString("edit that stage and resume the run: ", $report);
            self::assertStringContainsString("/workflow resume {$result->workflowId}", $report);
        }
    }

    /** What a program reads of the same reports: the word alone, and the number beside it. */
    #[DataProvider('runs')]
    public function testAProgramReadsTheWordAloneAndTheNumber(string $stages, string $told, int $failed): void
    {
        $result = $this->ran($stages);
        $workflow = $this->plans()->fromYamlString($this->plan($stages), 'plan');
        $tool = WorkflowTool::fullReport($workflow, $result, $this->root);

        self::assertSame(1, preg_match('/```json\n(.*)\n```/s', $tool, $found));
        $document = json_decode($found[1], true, 512, \JSON_THROW_ON_ERROR);
        self::assertSame(['completed', $failed], [$document['status'], $document['optionalFailed']]);
        self::assertSame(WorkflowStatus::Completed, WorkflowResult::statusOf($tool));
        self::assertSame(
            ['completed'],
            array_column(WorkflowMethods::transcriptRuns([Message::assistant(WorkflowCommand::describeWorkflowResult('plan', $result))]), 'status'),
        );
        foreach ([$tool, WorkflowCommand::describeWorkflowResult('plan', $result), WorkflowCommand::describeWorkflowResult('plan', $result, resumed: true)] as $report) {
            self::assertSame($failed, WorkflowResult::optionalFailedOf($report));
        }
        self::assertSame(0, WorkflowResult::optionalFailedOf("Workflow 'plan' completed: 1 of 1 stage succeeded.\n\nWorkflow 'x' completed, 3 optional stages failed: quoted"));
    }

    /** Killed after the included workflow had settled: its record still counts what failed in it. */
    public function testAResumedRunStillCountsThem(): void
    {
        $this->answers = ['lint' => AgentStatus::Failed];
        $this->included();

        $runId = $this->killedAt($this->plan("  - {name: use, uses: inner}\n  - {name: last, prompt: last}\n"), 'run last');
        $result = $this->resumePlan($runId);

        self::assertSame('completed, 1 optional stage failed', $result->verdict());
        self::assertSame(1, count(array_keys($this->prompts(), 'lint', true)), 'the included workflow did not run again');
    }

    /** A run that failed says so, the optional stage stands in its own row. */
    public function testAFailedRunIsNotCalledCompleted(): void
    {
        $this->answers = ['lint' => AgentStatus::Failed, 'work' => AgentStatus::Failed];
        $result = $this->runPlan($this->plan(self::LINT_STAGE . self::WORK_STAGE));

        self::assertSame('failed', $result->verdict());
        self::assertSame(1, $result->optionalFailed());
        self::assertSame(WorkflowStatus::Failed, WorkflowResult::statusOf("Workflow 'plan' " . $result->verdict() . ': 0 of 2 stages succeeded'));
    }

    private function ran(string $stages): WorkflowResult
    {
        $this->answers = ['lint' => AgentStatus::Failed, 'docs' => AgentStatus::Failed];
        $this->included();

        return $this->runPlan($this->plan($stages));
    }

    private function included(): void
    {
        file_put_contents($this->root . '/workflows/inner.yaml', "name: inner\nstages:\n" . self::LINT_STAGE . self::WORK_STAGE);
        file_put_contents($this->root . '/workflows/outer.yaml', "name: outer\nstages:\n  - {name: in, uses: inner}\n");
    }
}
