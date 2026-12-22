<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Workflows;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Agents\AgentStatus;
use SugarCraft\Code\Host\Commands\WorkflowCommand;
use SugarCraft\Code\Tests\Workflows\Support\DrivesPlansTrait;
use SugarCraft\Code\Workflows\StepLabel;
use SugarCraft\Code\Workflows\WorkflowFeedAttachment;
use SugarCraft\Code\Workflows\WorkflowProgressJournal;
use SugarCraft\Code\Workflows\WorkflowResult;
use SugarCraft\Code\Workflows\WorkflowStep;
use SugarCraft\Code\Workflows\WorkflowStepFeed;

/**
 * Whoever watches a run sees while it goes on that a failed stage was one it
 * can do without: the journal says so, and with it every view that reads one.
 */
final class OptionalFailureIsSeenLiveTest extends TestCase
{
    use DrivesPlansTrait;

    private string $journal = '';

    /** Read while the last stage works. */
    private ?WorkflowStepFeed $seen = null;

    public function testAFailedOptionalStageIsMarkedWhileTheRunGoesOn(): void
    {
        $result = $this->watched("  - {name: lint, prompt: lint, optional: true}\n  - {name: last, prompt: last}\n");

        self::assertSame(['failed', true], $this->stage('lint'));
        self::assertSame(['started', false], $this->stage('last'));
        self::assertSame('last 2/2 · 1 optional failed · 10 tokens', $this->seen?->progress()->summary());
        self::assertSame(['lint' => true], $this->steps());
        self::assertSame('completed, 1 optional stage failed', $result->verdict());

        $over = WorkflowStepFeed::at($this->journal)->drain();
        self::assertSame(1, $over->progress()->optionalFailed);
        self::assertSame('last 2/2 · 1 optional failed · 10 tokens', $over->progress()->summary());
        self::assertSame('completed, 1 optional stage failed', WorkflowCommand::endOf($over));
        self::assertSame('completed', WorkflowCommand::endOf($over, counted: false));
    }

    /** The step that failed is marked, and neither the stage of the same name nor the one that includes it. */
    public function testAnOptionalStageOfAnIncludedWorkflowIsMarkedAsItsOwn(): void
    {
        file_put_contents($this->root . '/workflows/inner.yaml', "name: inner\nstages:\n  - {name: first, prompt: fine}\n  - {name: lint, prompt: lint, optional: true}\n");

        $this->watched("  - {name: first, prompt: fine}\n  - {name: use, uses: inner}\n  - {name: last, prompt: last}\n  - {name: lint, prompt: fine}\n");

        self::assertSame(['completed', false], $this->stage('use'));
        self::assertFalse($this->stage('lint')[1], 'the run\'s own stage of that name did not run yet');
        self::assertSame(['use/lint' => true], $this->steps());
        self::assertSame(1, WorkflowStepFeed::at($this->journal)->drain()->progress()->optionalFailed);
    }

    /** All that failed under an optional `uses:` stage is something the run did without. */
    public function testAnOptionalStageMarksTheFailuresInsideTheWorkflowItIncludes(): void
    {
        file_put_contents($this->root . '/workflows/inner.yaml', "name: inner\nstages:\n  - {name: first, prompt: fine}\n  - {name: second, prompt: lint}\n");

        $this->watched("  - {name: use, uses: inner, optional: true}\n  - {name: last, prompt: last}\n");

        self::assertSame(['failed', true], $this->stage('use'));
        self::assertSame(['use/second' => true], $this->steps());
        self::assertSame([1, 1], [$this->seen?->progress()->optionalFailed, WorkflowStepFeed::at($this->journal)->drain()->progress()->optionalFailed]);
    }

    /** A failure that ends the run is no optional one, and a journal without the mark reads as it did. */
    public function testOtherFailuresAreNotMarked(): void
    {
        $this->answers = ['bad' => AgentStatus::Failed];
        $this->follow("  - {name: bad, prompt: bad}\n");
        $feed = WorkflowStepFeed::at($this->journal)->drain();

        self::assertSame(['failed', false], [$feed->stageStates()['bad']['status'], $feed->stageStates()['bad']['optional']]);
        self::assertFalse($feed->steps()[0]->optional);
        self::assertSame(0, $feed->progress()->optionalFailed);
        self::assertStringNotContainsString('optional', (string) file_get_contents($this->journal));
    }

    /** A step already read is read again, for a client that asks only for what changed; one that did its work stays as it is. */
    public function testTheMarkIsAChangeOfTheStep(): void
    {
        $path = $this->root . '/plan-12345678-1' . WorkflowProgressJournal::SUFFIX;
        $journal = WorkflowProgressJournal::at($path);
        $journal->runStarted('plan-12345678-1', 'plan', ['lint']);
        $journal->stage('lint', 'started', 1);
        $journal->agentStarted('a', 'lint', label: new StepLabel('lint'));
        $journal->agentSettled('a', 'lint', 'failed', 1, 0.0, 'it broke', label: new StepLabel('lint'));
        $journal->agentStarted('b', 'lint', label: new StepLabel('lint', 'x'));
        $journal->agentSettled('b', 'lint', 'completed', 1, 0.0, label: new StepLabel('lint', 'x'));
        $feed = WorkflowStepFeed::at($path)->drain();
        self::assertSame([false, false], array_map(static fn (WorkflowStep $step): bool => $step->optional, $feed->takeChanged()));

        $journal->stage('lint', 'failed', 1, 'it broke', optional: true);

        self::assertTrue($feed->poll());
        self::assertSame(['a' => true], array_column($feed->takeChanged(), 'optional', 'agentId'));
        self::assertSame(['a' => true, 'b' => false], array_column($feed->steps(), 'optional', 'agentId'));
    }

    /** Run the plan of $stages, whose stage `last` is the moment to look. */
    private function watched(string $stages): WorkflowResult
    {
        $this->answers = ['lint' => AgentStatus::Failed, 'last' => function (): string {
            $this->seen = WorkflowStepFeed::at($this->journal)->drain();

            return 'ok';
        }];

        return $this->follow($stages);
    }

    private function follow(string $stages): WorkflowResult
    {
        $engine = $this->engine();

        return WorkflowFeedAttachment::around(
            $engine,
            fn (): WorkflowResult => $this->runPlan($this->plan($stages), engine: $engine),
            function (string $runId, $workflow, string $journal): void {
                $this->journal = $journal;
            },
        );
    }

    /** @return array{0: ?string, 1: bool} how stage $name stood when it was seen, and whether it was marked */
    private function stage(string $name): array
    {
        $state = $this->seen?->stageStates()[$name] ?? null;

        return [$state['status'] ?? null, $state['optional'] ?? false];
    }

    /** @return array<string, bool> each step that failed, as the engine wrote it, and whether it was marked */
    private function steps(): array
    {
        $steps = [];
        foreach ($this->seen?->steps() ?? [] as $step) {
            $steps[implode('/', [...array_column($step->label->within, 'stage'), $step->label->stage])] = $step->optional;
        }

        return $steps;
    }
}
