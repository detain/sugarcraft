<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Workflows;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Async\CancellationSource;
use SugarCraft\Code\Agents\AgentStatus;
use SugarCraft\Code\Tests\Workflows\Support\DrivesPlansTrait;
use SugarCraft\Code\Workflows\ClosingStages;
use SugarCraft\Code\Workflows\StageNames;
use SugarCraft\Code\Workflows\WorkflowBuilder;
use SugarCraft\Code\Workflows\WorkflowLoadException;
use SugarCraft\Code\Workflows\WorkflowResult;

/**
 * `optional: true`, a stage or map step whose failure the run survives, and
 * `always: true`, a stage that runs however the run ends. Neither makes a run
 * that lost something look like one that did not, and neither costs a resume
 * any finished work.
 */
final class OptionalAndAlwaysTest extends TestCase
{
    use DrivesPlansTrait;

    private const LAST_NOTE = "  - {name: note, type: command, always: true, command: [sh, -c, 'echo \"\$1 | \$2\" >> notes', sh, '{{run.status}}', '{{run.error}}']}\n";
    private const LANDED = 'outputSchema: {type: object, properties: {sha: {type: string}, list: {type: array}}}';

    /** What the closing command wrote, a line a run. */
    private function notes(): string
    {
        return (string) @file_get_contents($this->root . '/notes');
    }

    private static function why(WorkflowResult $result): string
    {
        return json_encode(array_map(static fn ($s): array => [$s->stageName, $s->status->value, $s->error], $result->stageResults)) ?: '';
    }

    public function testAnOptionalStageThatFailsLetsTheRunGoOn(): void
    {
        $this->answers = ['lint' => AgentStatus::Failed];
        $yaml = $this->plan("  - {name: lint, prompt: lint, optional: true}\n  - {name: use, prompt: 'use [{{lint.output}}] [{{lint.results}}] [{{lint.sha}}]'}\n");

        $result = $this->runPlan($yaml);

        self::assertSame('completed', $result->status->value, self::why($result));
        self::assertSame(['lint' => 'failed', 'use' => 'completed'], self::statuses($result));
        self::assertTrue($result->stageResults[0]->tolerated);
        self::assertStringContainsString('it broke', (string) $result->stageResults[0]->error);
        self::assertSame('use [] [] []', $this->prompts()[1]);
        self::assertStringContainsString("Stage 'lint' failed and is optional, so the run goes on without it", implode("\n", $result->announcements));
        self::assertSame(['lint'], array_map(static fn ($s): string => $s->stageName, $result->tolerated()));
        self::assertNull($result->firstFailure());
    }

    public function testAnOptionalStageThatWorksIsLikeAnyOther(): void
    {
        $result = $this->runPlan($this->plan("  - {name: lint, prompt: lint, optional: true}\n  - {name: use, prompt: 'use {{lint.output}}'}\n"));

        self::assertSame(['lint' => 'completed', 'use' => 'completed'], self::statuses($result));
        self::assertSame([], $result->tolerated());
        self::assertSame('use ok', $this->prompts()[1]);
        self::assertSame([], $result->announcements);
    }

    /** What the stages after it do with an answer that is not there. */
    public function testReadersOfAFailedOptionalStageFindNothing(): void
    {
        $this->answers = ['find' => AgentStatus::Failed];
        $yaml = $this->plan(
            '  - {name: find, prompt: find, optional: true, ' . self::LANDED . "}\n"
            . "  - {name: each, type: parallel, from: {stage: find, pointer: /list}, prompt: 'each {{item}}'}\n"
            . "  - {name: guarded, prompt: guarded, when: {stage: find, pointer: /sha, matches: '/./'}}\n"
            . "  - {name: size, type: command, command: [cat, '{{find.capture}}']}\n"
            . "  - {name: one, prompt: 'one {{input}}', input: {from: [find, size], as: first}}\n",
        );

        $result = $this->runPlan($yaml);

        self::assertSame(['find' => 'failed', 'each' => 'completed', 'guarded' => 'skipped', 'size' => 'completed', 'one' => 'completed'], self::statuses($result), self::why($result));
        self::assertCount(2, $this->prompts());
    }

    /** A resume carries the failure as it stands: the stages after it worked with it. */
    public function testAResumeKeepsTheFailureOfAnOptionalStage(): void
    {
        $this->answers = ['lint' => AgentStatus::Failed, 'use' => AgentStatus::Failed];
        $yaml = $this->plan("  - {name: lint, prompt: lint, optional: true}\n  - {name: use, prompt: 'use {{lint.sha}}.'}\n");
        $failed = $this->runPlan($yaml);
        self::assertSame('failed', $failed->status->value);
        $this->answers = [];

        $result = $this->resumePlan($failed->workflowId, $yaml);

        self::assertSame(['lint' => 'failed', 'use' => 'completed'], self::statuses($result));
        self::assertSame(['lint'], array_map(static fn ($s): string => $s->stageName, $result->tolerated()));
        self::assertSame(['lint' => 1, 'use .' => 2], array_count_values($this->prompts()));
    }

    /** @return iterable<string, array{0: string}> */
    public static function shapes(): iterable
    {
        yield 'command' => ["type: command, command: ['false']"];
        yield 'parallel' => ['type: parallel, agents: [{name: a, prompt: good}, {name: b, prompt: bad}]'];
        yield 'fan-out' => ["type: parallel, from: {context: rows}, prompt: 'bad {{item}}'"];
        yield 'pipeline' => ['type: pipeline, stages: [{name: a, prompt: good}, {name: b, prompt: bad}]'];
        yield 'verification' => ['type: verification, task: {prompt: good}, verifier: {prompt: bad, reject: /BAD/}'];
        yield 'map' => ['type: map, from: {context: rows}, steps: [{name: a, prompt: bad}]'];
        yield 'review and fix' => ["type: review-fix, max: 1, reviewers: [{name: r, prompt: bad}], fixer: {prompt: fix}"];
        yield 'included workflow' => ['uses: inner'];
        yield 'loop' => ['prompt: bad, loop: {max: 2, until: {stage: x, contains: never}}'];
    }

    #[DataProvider('shapes')]
    public function testEveryStageCanBeOptional(string $shape): void
    {
        file_put_contents($this->root . '/workflows/inner.yaml', "name: inner\nstages:\n  - {name: a, prompt: bad}\n");
        $this->answers = ['bad' => AgentStatus::Failed];

        $result = $this->runPlan($this->plan("  - {name: x, optional: true, {$shape}}\n  - {name: next, prompt: next}\n"), ['rows' => ['r']]);

        self::assertSame(['x' => 'failed', 'next' => 'completed'], self::statuses($result), self::why($result));
        self::assertSame('completed', $result->status->value);
    }

    /** A verifier that asks for a person has not failed at anything. */
    public function testAQuestionForAPersonStopsAnOptionalStageToo(): void
    {
        $this->answers = ['judge' => "ESCALATE: which of the two?\n"];
        $check = 'type: verification, optional: true, task: {prompt: work}, verifier: {prompt: judge, reject: /BAD/}';

        $stage = $this->runPlan($this->plan("  - {name: x, {$check}}\n  - {name: next, prompt: next}\n"));
        $step = $this->runPlan($this->plan("  - {name: x, type: map, from: {context: rows}, steps: [{name: s, {$check}}, {name: next, prompt: next}]}\n"), ['rows' => ['r']]);

        self::assertSame(['x' => 'failed'], self::statuses($stage));
        self::assertSame(['x' => 'failed'], self::statuses($step));
        self::assertSame([], $stage->tolerated());
        self::assertNotContains('next', $this->prompts());
    }

    public function testAnOptionalStepLetsItsItemGoOn(): void
    {
        $this->answers = ['note a' => AgentStatus::Failed];
        $yaml = $this->plan("  - {name: each, type: map, from: {context: rows}, steps: [{name: work, prompt: 'work {{item}}'}, {name: note, prompt: 'note {{item}}', optional: true, " . self::LANDED . "}, {name: end, prompt: 'end {{item}} [{{prevResult}}] [{{note.output}}] [{{note.sha}}]'}]}\n");

        $result = $this->runPlan($yaml, ['rows' => ['a']]);

        self::assertSame('completed', $result->status->value, self::why($result));
        self::assertSame('end a [] [] []', $this->prompts()[2]);
        $item = json_decode((string) self::outputOf($result, 'each'), true)['items'][0];
        self::assertSame('completed', $item['status']);
        self::assertSame(['failed', true], [$item['steps']['note']['status'], $item['steps']['note']['optional']]);
        self::assertStringContainsString('it broke', $item['steps']['note']['error']);
        self::assertStringContainsString("the optional step 'note' failed for 1 of 1 items, which went on without it: ", implode("\n", $result->announcements));
    }

    /** Killed after the optional step had failed: neither it nor what came before runs again. */
    public function testAKilledItemKeepsTheFailureOfAnOptionalStep(): void
    {
        $this->answers = ['note a' => AgentStatus::Failed];
        $yaml = $this->plan("  - {name: each, type: map, from: {context: rows}, steps: [{name: work, prompt: 'work {{item}}'}, {name: note, prompt: 'note {{item}}', optional: true}, {name: end, prompt: 'end {{item}} [{{note.sha}}]'}]}\n");

        $run = $this->killedAt($yaml, 'run end a []', 1, ['rows' => ['a']]);
        $result = $this->resumePlan($run, $yaml);

        self::assertSame('completed', $result->status->value, self::why($result));
        self::assertSame(['work a' => 1, 'note a' => 1, 'end a []' => 2], array_count_values($this->prompts()));
    }

    public function testAClosingStageRunsAfterAFailure(): void
    {
        $this->answers = ['build' => AgentStatus::Failed];
        $yaml = $this->plan("  - {name: first, prompt: first}\n  - {name: build, prompt: build}\n  - {name: ship, prompt: ship}\n  - {name: say, always: true, prompt: 'say {{run.status}} {{first.output}} [{{ship.output}}] [{{ship.sha}}]'}\n" . self::LAST_NOTE);

        $result = $this->runPlan($yaml);

        self::assertSame('failed', $result->status->value);
        self::assertSame(['first' => 'completed', 'build' => 'failed', 'say' => 'completed', 'note' => 'completed'], self::statuses($result), self::why($result));
        self::assertSame('build', $result->firstFailure()?->stageName);
        self::assertSame(['first', 'build', 'say failed ok [] []'], $this->prompts());
        self::assertStringStartsWith("failed | stage 'build': ", $this->notes());
        self::assertSame([false, false, true, true], array_map(static fn ($s): bool => $s->closing, $result->stageResults));
        self::assertSame(40, $result->totalTokens + 10, 'three agents of ten tokens each');
    }

    public function testInARunThatGoesWellItIsAStageLikeAnyOther(): void
    {
        $this->answers = ['lint' => AgentStatus::Failed];
        $result = $this->runPlan($this->plan("  - {name: first, prompt: first}\n" . self::LAST_NOTE . "  - {name: lint, optional: true, prompt: lint}\n  - {name: last, prompt: 'last {{note.output}}{{run.status}}'}\n" . str_replace('name: note', 'name: again', self::LAST_NOTE)));

        self::assertSame('completed', $result->status->value, self::why($result));
        self::assertSame('last running', $this->prompts()[2]);
        self::assertSame(1, preg_match("/^running \\| \ncompleted \\| optional stage 'lint': .*it broke/", $this->notes()), $this->notes());
    }

    /** The error of a closing stage does not take the place of the one that ended the run. */
    public function testAClosingStageThatFailsHidesNothing(): void
    {
        $this->answers = ['build' => AgentStatus::Failed, 'say' => AgentStatus::Failed];

        $result = $this->runPlan($this->plan("  - {name: build, prompt: build}\n  - {name: say, always: true, prompt: say}\n" . self::LAST_NOTE));

        self::assertSame(['build' => 'failed', 'say' => 'failed', 'note' => 'completed'], self::statuses($result));
        self::assertSame('build', $result->firstFailure()?->stageName);
        self::assertStringStartsWith("failed | stage 'build': ", $this->notes());
        self::assertStringNotContainsString("'say'", $this->notes());
    }

    /** @return iterable<string, array{0: bool, 1: string, 2: string}> */
    public static function outcomes(): iterable
    {
        yield 'failed, asked for a failure' => [true, 'failed', 'completed'];
        yield 'failed, asked for a success' => [true, 'completed', 'skipped'];
        yield 'completed, asked for a failure' => [false, 'failed', 'skipped'];
        yield 'completed, asked for a success' => [false, 'completed', 'completed'];
    }

    #[DataProvider('outcomes')]
    public function testAConditionCanAskHowTheRunWent(bool $fails, string $asked, string $says): void
    {
        $this->answers = $fails ? ['build' => AgentStatus::Failed] : [];

        $result = $this->runPlan($this->plan("  - {name: build, prompt: build}\n  - {name: tell, always: true, prompt: tell, when: {stage: run, pointer: /status, equals: {$asked}}}\n"));

        self::assertSame(['build' => $fails ? 'failed' : 'completed', 'tell' => $says], self::statuses($result));
        self::assertSame($fails ? 'failed' : 'completed', $result->status->value);
    }

    /** One that fails in a run that went well fails it, and the others still run. */
    public function testAClosingStageCanFailTheRun(): void
    {
        $this->answers = ['say' => AgentStatus::Failed];

        $result = $this->runPlan($this->plan("  - {name: build, prompt: build}\n  - {name: say, always: true, prompt: say}\n" . self::LAST_NOTE));

        self::assertSame('failed', $result->status->value);
        self::assertStringStartsWith("failed | stage 'say': ", $this->notes());
    }

    /** Whether the run went well is not known before its last ordinary stage. */
    public function testAClosingStageInTheMiddleIsNotToldThatTheRunCompleted(): void
    {
        $yaml = $this->plan("  - {name: a, prompt: a}\n  - {name: note, always: true, prompt: 'note {{run.status}}'}\n  - {name: b, prompt: b}\n  - {name: say, always: true, prompt: 'say {{run.status}}'}\n  - {name: end, always: true, prompt: 'end {{run.status}}'}\n");

        $this->runPlan($yaml);

        self::assertSame(['a', 'note running', 'b', 'say completed', 'end completed'], $this->prompts());
        $said = $this->lint($yaml);
        self::assertCount(1, $said);
        self::assertStringStartsWith('warning [note] ', $said[0]);
    }

    public function testAResumeRunsTheMissingStagesAndThenTheClosingOnesAgain(): void
    {
        $this->answers = ['build' => AgentStatus::Failed];
        $yaml = $this->plan("  - {name: first, prompt: first}\n  - {name: build, prompt: build}\n  - {name: ship, prompt: ship}\n  - {name: say, always: true, prompt: 'say {{run.status}} [{{ship.output}}]'}\n");
        $failed = $this->runPlan($yaml);
        $this->answers = [];

        $result = $this->resumePlan($failed->workflowId, $yaml);

        self::assertSame('completed', $result->status->value, self::why($result));
        self::assertSame(['first', 'build', 'say failed []', 'build', 'ship', 'say completed [ok]'], $this->prompts());
    }

    /** Killed while the closing stages ran: the record is that of the stage that failed. */
    public function testAKillInAClosingStageLosesNothing(): void
    {
        $this->answers = ['build b' => AgentStatus::Failed];
        $yaml = $this->plan("  - {name: first, prompt: first}\n  - {name: build, type: map, from: {context: rows}, steps: [{name: s, prompt: 'build {{item}}'}]}\n  - {name: say, always: true, type: map, from: {context: rows}, steps: [{name: t, prompt: 'say {{item}}'}]}\n");

        $run = $this->killedAt($yaml, 'run say b', 1, ['rows' => ['a', 'b']]);
        $this->answers = [];
        $result = $this->resumePlan($run, $yaml);

        self::assertSame('completed', $result->status->value, self::why($result));
        self::assertSame(['first' => 1, 'build a' => 1, 'build b' => 2, 'say a' => 2, 'say b' => 2], array_count_values($this->prompts()));
    }

    public function testAClosingStageRunsWhenTheBudgetIsSpent(): void
    {
        $yaml = "config: {maxTokens: 25}\n" . $this->plan("  - {name: a, prompt: a}\n  - {name: b, prompt: b}\n  - {name: c, prompt: c}\n  - {name: say, always: true, prompt: 'say {{run.status}}'}\n" . self::LAST_NOTE);

        $paused = $this->runPlan($yaml);

        self::assertSame('paused', $paused->status->value, self::why($paused));
        self::assertSame(['a', 'b', 'say paused'], $this->prompts());
        self::assertSame(1, preg_match("/^paused \\| stage 'c': budget exhausted/", $this->notes()), $this->notes());

        $result = $this->resumePlan($paused->workflowId, str_replace('25', '500', $yaml));

        self::assertSame('completed', $result->status->value, self::why($result));
        self::assertSame(['a', 'b', 'say paused', 'c', 'say completed'], $this->prompts());
    }

    /** What is kept is a sum too: what does not fit into it does not start. */
    public function testTheReserveIsBounded(): void
    {
        $yaml = "config: {maxTokens: 35, finalTokens: 16}\n" . $this->plan("  - {name: a, prompt: a}\n  - {name: b, prompt: b}\n  - {name: c, prompt: c}\n  - {name: say, always: true, type: map, from: {context: rows}, chunk: 1, steps: [{name: t, prompt: 'say {{item}}'}]}\n" . self::LAST_NOTE);
        $yaml = str_replace('from: {context: rows}, chunk: 1,', 'from: {context: rows, chunk: 1},', $yaml);

        $this->runPlan($yaml, ['rows' => [1, 2, 3, 4]]);

        self::assertSame(['a', 'b', 'say 1', 'say 2'], $this->prompts());
        self::assertStringStartsWith("paused | stage 'c'", $this->notes());

        unlink($this->root . '/prompts');
        $this->runPlan(str_replace('maxTokens: 35, finalTokens: 16', 'maxTokens: 20, finalTokens: 0', $yaml), ['rows' => [1, 2, 3, 4]]);
        self::assertSame(['a', 'b'], $this->prompts(), 'no agent, and the command ran');
        self::assertCount(2, explode("\n", trim($this->notes())));
    }

    /** The last stage of a run whose budget went on the one before it. */
    public function testAClosingStageInItsPlaceHasTheReserveToo(): void
    {
        $result = $this->runPlan("config: {maxTokens: 25}\n" . $this->plan("  - {name: a, prompt: a}\n  - {name: b, prompt: b}\n  - {name: say, always: true, prompt: 'say {{run.status}}'}\n"));

        self::assertSame('completed', $result->status->value, self::why($result));
        self::assertSame('say completed', $this->prompts()[2]);
    }

    public function testTheAgentCeilingLeavesRoomForAClosingStage(): void
    {
        $result = $this->runPlan("config: {maxAgents: 1}\n" . $this->plan("  - {name: a, prompt: a}\n  - {name: b, optional: true, prompt: b}\n  - {name: say, always: true, prompt: 'say {{run.status}}'}\n"));

        self::assertSame(['a' => 'completed', 'b' => 'failed', 'say' => 'completed'], self::statuses($result));
        self::assertSame('failed', $result->status->value, 'an optional stage does not lift the ceiling');
        self::assertSame(['a', 'say failed'], $this->prompts());
    }

    /** @return iterable<string, array{0: string, 1: list<string>}> */
    public static function cancels(): iterable
    {
        yield 'while a stage runs' => ['b', ['a', 'b', 'say cancelled']];
        yield 'between two stages' => ['a', ['a', 'say cancelled']];
    }

    /** @param list<string> $asked */
    #[DataProvider('cancels')]
    public function testAClosingStageRunsAfterACancel(string $at, array $asked): void
    {
        file_put_contents($this->root . '/workflows/saved.yaml', "name: saved\nstages:\n  - {name: a, prompt: a}\n  - {name: b, prompt: b}\n  - {name: c, prompt: c}\n  - {name: say, always: true, prompt: 'say {{run.status}}'}\n" . self::LAST_NOTE);
        $cancel = CancellationSource::new();
        $this->observer = static function (string $reached) use ($cancel, $at): void {
            if ($reached === "run {$at}") {
                $cancel->cancel();
            }
        };

        $result = $this->engine()->run('saved', [], $cancel);

        self::assertSame('cancelled', $result->status->value, self::why($result));
        self::assertSame($asked, $this->prompts());
        self::assertStringStartsWith('cancelled | ', $this->notes());
    }

    /** An included workflow closes itself, and then the one around it. */
    public function testAnIncludedWorkflowHasClosingStagesOfItsOwn(): void
    {
        $this->answers = ['bad' => AgentStatus::Failed];
        file_put_contents($this->root . '/workflows/inner.yaml', "name: inner\nstages:\n  - {name: a, prompt: bad}\n  - {name: say, always: true, prompt: 'inner {{run.status}} {{run.name}}'}\n");

        $result = $this->runPlan($this->plan("  - {name: use, uses: inner, optional: true}\n  - {name: end, always: true, prompt: 'outer {{run.status}}'}\n"));

        self::assertSame('completed', $result->status->value, self::why($result));
        self::assertSame(['bad', 'inner failed plan', 'outer completed'], $this->prompts());
    }

    /** What a failed stage printed can be read as a file by the stage that reports it. */
    public function testAClosingStageReadsTheFileOfTheFailedStage(): void
    {
        $result = $this->runPlan($this->plan("  - {name: build, type: command, command: [sh, -c, 'echo broken; exit 3']}\n  - {name: ship, prompt: ship}\n  - {name: log, type: command, always: true, command: [cat, '{{build.capture}}', '{{ship.capture}}']}\n"));

        self::assertSame(['build' => 'failed', 'log' => 'completed'], self::statuses($result), self::why($result));
        self::assertStringContainsString('broken', (string) self::outputOf($result, 'log'));
    }

    /** @return iterable<string, array{0: string, 1: string}> */
    public static function refusals(): iterable
    {
        yield 'a word' => ["  - {name: a, prompt: p, optional: 'yes'}\n", 'Write optional: true.'];
        yield 'a step that always runs' => ["  - {name: a, type: map, from: {context: r}, steps: [{name: s, prompt: p, always: true}]}\n", 'carries "always", which a map step cannot'];
        yield 'a board' => ["  - {name: a, type: map, always: true, from: {queue: b.tsv}, steps: [{name: s, prompt: p}]}\n", 'which a stage that reads a plan board cannot'];
        yield 'GitHub Actions' => ["  - {name: a, prompt: p, continue-on-error: true}\n", '"continue-on-error" (did you mean "optional"?)'];
        yield 'GitHub Actions, always' => ["  - {name: a, prompt: p, if: always()}\n", '"if" (write `always: true`'];
        yield 'GitHub Actions, failure' => ["  - {name: a, prompt: p, if: failure()}\n", 'let the stage look at {{run.status}}'];
        yield 'GitLab' => ["  - {name: a, prompt: p, when: always}\n", 'write `always: true`'];
        yield 'try and finally' => ["  - {name: a, prompt: p}\nfinally:\n  - {name: b, prompt: p}\n", '(write it as the last of the `stages:`, with `always: true`)'];
        yield 'an optional task of a pipeline' => ["  - {name: a, type: pipeline, stages: [{name: s, prompt: p, optional: true}]}\n", 'only a stage or a step of a map reads it'];
    }

    #[DataProvider('refusals')]
    public function testWhatIsRefusedAndWhatIsOfferedForIt(string $stages, string $says): void
    {
        $this->expectException(WorkflowLoadException::class);
        $this->expectExceptionMessage($says);

        $this->plans()->fromYamlString($this->plan($stages), 'plan');
    }

    public function testSwitchedOffIsTheSameAsNotWritten(): void
    {
        $with = $this->plans()->fromYamlString($this->plan("  - {name: a, prompt: p, optional: false, always: false}\n"), 'plan');
        $without = $this->plans()->fromYamlString($this->plan("  - {name: a, prompt: p}\n"), 'plan');

        self::assertEquals($without, $with);
    }

    public function testTheBuilderHasBoth(): void
    {
        $task = static fn (string $name) => \SugarCraft\Code\Workflows\Tasks::agent('coder')->name($name)->prompt('p');
        $workflow = (new WorkflowBuilder('b'))->stage('a', $task('a'))->optional()
            ->map('m', ['context' => 'rows'], [WorkflowBuilder::optionalStep($task('s'))])->always()
            ->finalTokens(7)->build();

        self::assertTrue($workflow->stages[0]['optional']);
        self::assertTrue($workflow->stages[1]['steps'][0]['optional']);
        self::assertSame([1], array_keys(ClosingStages::from($workflow->stages, 0)));
        self::assertSame(7, $workflow->finalTokens);
        self::assertSame(['m'], StageNames::of($workflow->stages[1]));
    }
}
