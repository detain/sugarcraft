<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Workflows;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Agents\Agent;
use SugarCraft\Code\Agents\AgentStatus;
use SugarCraft\Code\Support\ForkedChild;
use SugarCraft\Code\Tests\Workflows\Support\DrivesPlansTrait;
use SugarCraft\Code\Workflows\ItemJournal;
use SugarCraft\Code\Workflows\WorkflowStatus;

/**
 * A resume goes on inside a `uses:` stage: what the included workflow had
 * finished is not run again.
 */
final class IncludedResumeTest extends TestCase
{
    use DrivesPlansTrait;

    private const THREE = "  - {name: one, agent: coder, prompt: 'one'}\n  - {name: two, agent: coder, prompt: 'two after {{one.output}}'}\n  - {name: three, agent: coder, prompt: 'three after {{two.output}}'}\n";

    private const OUTER = "  - {name: before, agent: coder, prompt: 'before'}\n  - {name: all, uses: inner}\n  - {name: after, agent: coder, prompt: 'after {{all.output}}'}\n";

    /** @param string $stages the `stages:` of the saved workflow $name, and what may follow them */
    private function included(string $stages, string $name = 'inner'): void
    {
        file_put_contents("{$this->root}/workflows/{$name}.yaml", "name: {$name}\nstages:\n{$stages}");
    }

    /** @param string ...$rows `<id>\t<what it waits for>` */
    private function board(string ...$rows): void
    {
        file_put_contents($this->root . '/board.tsv', "id\tprereqs\tlocks\tstatus\n" . implode('', array_map(static fn (string $row): string => "{$row}\t-\tpending\n", $rows)));
    }

    /** @return list<string> what was asked since the last call */
    private function asked(): array
    {
        $prompts = $this->prompts();
        @unlink($this->root . '/prompts');

        return $prompts;
    }

    private function recordFile(string $runId): string
    {
        $files = glob("{$this->root}/workflows/.*/{$runId}.json") ?: [];
        self::assertCount(1, $files);

        return $files[0];
    }

    /** @return array<string, mixed> */
    private function recordOf(string $runId): array
    {
        return ItemJournal::fold($this->recordFile($runId), (array) json_decode((string) file_get_contents($this->recordFile($runId)), true));
    }

    /** @return iterable<string, array{string, array<string, string>, string, list<string>}> the plan, the included workflows, where it is killed, and what the resume asks */
    public static function killed(): iterable
    {
        $inner = ['inner' => self::THREE];
        $rest = ['three after ok', "after one: completed\ntwo: completed\nthree: completed"];
        yield 'in its first stage' => [self::OUTER, $inner, 'run one', ['one', 'two after ok', ...$rest]];
        yield 'in a later one' => [self::OUTER, $inner, 'run two after ok', ['two after ok', ...$rest]];
        yield 'in the stage after it' => [self::OUTER, $inner, "run {$rest[1]}", [$rest[1]]];
        yield 'two levels down' => [
            self::OUTER,
            ['inner' => "  - {name: first, agent: coder, prompt: first}\n  - {name: deep, uses: deep}\n  - {name: last, agent: coder, prompt: 'last {{deep.output}}'}\n", 'deep' => self::THREE . "result: '{{three.output}}'\n"],
            'run three after ok',
            ['three after ok', 'last ok', "after first: completed\ndeep: completed\nlast: completed"],
        ];
        yield 'inside a map in it' => [
            self::OUTER,
            ['inner' => "  - {name: list, agent: coder, prompt: list}\n  - {name: each, type: map, from: {context: names, chunk: 1}, steps: [{name: work, prompt: 'work {{item}}'}, {name: check, prompt: 'check {{item}}'}]}\n"],
            'run check b',
            ['check b', 'work c', 'check c', "after list: completed\neach: completed"],
        ];
        yield 'inside a parallel stage two levels down' => [
            self::OUTER,
            ['inner' => "  - {name: deep, uses: deep}\n", 'deep' => "  - {name: first, agent: coder, prompt: first}\n  - {name: both, type: parallel, agents: [{type: coder, name: l, prompt: left}, {type: coder, name: r, prompt: right}]}\nconfig: {maxConcurrent: 1}\n"],
            'run right',
            ['right', 'after deep: completed'],
        ];
        yield 'after an optional stage of it had failed' => [
            self::OUTER,
            ['inner' => "  - {name: maybe, agent: coder, prompt: maybe, optional: true}\n  - {name: two, agent: coder, prompt: 'two after [{{maybe.output}}]'}\n"],
            'run two after []',
            ['two after []', "after maybe: failed (optional)\ntwo: completed"],
        ];
        yield 'in the second round of a loop in it' => [
            self::OUTER,
            ['inner' => "  - {name: find, agent: coder, prompt: 'find {{round}} without {{seen}}', outputSchema: {type: object}, loop: {max: 5, accumulate: {pointer: /f}, until: {dry: 1}}}\n  - {name: two, agent: coder, prompt: 'two {{find.output}}'}\nresult: done\n"],
            'run find 2 without ["a"]',
            ['find 2 without ["a"]', 'two {"items":["a"],"keys":["a"],"rounds":2}', 'after done'],
        ];
        yield 'in the second round of a queue in it' => [
            self::OUTER,
            ['inner' => "  - {name: rows, type: map, from: {queue: board.tsv}, loop: {max: 9, until: {stage: rows, pointer: /items, empty: true}}, steps: [{name: work, prompt: 'work {{item.id}} in {{round}}'}]}\nresult: done\n"],
            'run work B in 2',
            ['work B in 2', 'work C in 3', 'after done'],
        ];
    }

    /**
     * @dataProvider killed
     * @param array<string, string> $included
     * @param list<string> $asked
     */
    public function testAKilledRunGoesOnInsideTheIncludedWorkflow(string $plan, array $included, string $point, array $asked): void
    {
        $this->answers = ['maybe' => AgentStatus::Failed, 'find' => '{"f":["a"]}'];
        $this->board("A\t-", "B\tA", "C\tB");
        foreach ($included as $name => $stages) {
            $this->included($stages, $name);
        }
        $context = str_contains(implode('', $included), 'context: names') ? ['names' => ['a', 'b', 'c']] : [];
        $plan = $this->plan(str_replace('uses: inner}', $context === [] ? 'uses: inner}' : "uses: inner, with: {names: '{{names}}'}}", $plan));
        $runId = $this->killedAt($plan, $point, context: $context);
        $this->asked();

        // Killed at the same place once more, so that what the first resume carried has to be kept too.
        $this->resumeKilledAt($runId, $point);
        self::assertSame([substr($point, 4)], $this->asked());
        $resumed = $this->resumePlan($runId);

        self::assertSame(WorkflowStatus::Completed, $resumed->status, (string) $resumed->firstFailure()?->error);
        self::assertSame($asked, $this->asked());
        self::assertSame(10 * \count($asked), $resumed->totalTokens, 'what an earlier call paid for is not counted again');
        self::assertArrayNotHasKey('included', $this->recordOf($runId));
    }

    private function resumeKilledAt(string $runId, string $point): void
    {
        $pid = $this->forkTracked();
        if ($pid === 0) {
            $this->observer = static function (string $reached) use ($point): void {
                $reached !== $point ?: posix_kill((int) getmypid(), \SIGKILL);
            };
            $this->resumePlan($runId);
            ForkedChild::exitNow(0);
        }
        pcntl_waitpid($pid, $status);
        $this->forgetForkedChild($pid);
        self::assertTrue(pcntl_wifsignaled($status));
    }

    /** A saved workflow's run counts all of its calls, so nothing may be in it twice. */
    public function testASavedRunGoesOnInsideTooAndCountsEachAgentOnce(): void
    {
        $this->included(self::THREE);
        $this->included(self::OUTER, 'outer');
        $pid = $this->forkTracked();
        if ($pid === 0) {
            $this->observer = static function (string $reached): void {
                $reached !== 'run three after ok' ?: posix_kill((int) getmypid(), \SIGKILL);
            };
            $this->engine()->run('outer');
            ForkedChild::exitNow(0);
        }
        pcntl_waitpid($pid, $status);
        $this->forgetForkedChild($pid);
        $this->asked();

        $resumed = $this->engine()->resume('outer');

        self::assertSame(WorkflowStatus::Completed, $resumed->status);
        self::assertSame(['three after ok', "after one: completed\ntwo: completed\nthree: completed"], $this->asked());
        self::assertSame(50, $resumed->totalTokens);
    }

    /** @return iterable<string, array{string, string, list<string>}> the included workflow as it is when the run goes on, and what is asked */
    public static function afterAFailure(): iterable
    {
        $after = "after one: completed\ntwo: completed\nthree: completed";
        yield 'as it was' => [self::THREE, 'inner', ['two after ok', 'three after ok', $after]];
        yield 'the failed stage mended' => [str_replace('two after', 'two mended after', self::THREE), 'inner', ['two mended after ok', 'three after ok', $after]];
        yield 'a finished stage edited' => [str_replace("'one'", "'one more'", self::THREE), 'inner', ['one more', 'two after ok', 'three after ok', $after]];
        yield 'another workflow in its place' => [self::THREE, 'other', ['one', 'two after ok', 'three after ok', $after]];
    }

    /**
     * @dataProvider afterAFailure
     * @param list<string> $asked
     */
    public function testAFailedIncludedWorkflowGoesOnAtTheStageThatFailed(string $inner, string $name, array $asked): void
    {
        $this->included(self::THREE);
        $this->answers = ['two' => AgentStatus::Failed];
        $failed = $this->runPlan($this->plan(self::OUTER));
        self::assertSame(WorkflowStatus::Failed, $failed->status);
        self::assertSame(['before', 'one', 'two after ok'], $this->asked());

        $this->answers = [];
        $this->included($inner, $name);
        $resumed = $this->resumePlan($failed->workflowId, $this->plan(str_replace('uses: inner', "uses: {$name}", self::OUTER)));

        self::assertSame(WorkflowStatus::Completed, $resumed->status, (string) $resumed->firstFailure()?->error);
        self::assertSame($asked, $this->asked());
    }

    public function testAFailureTwoLevelsDownGoesOnThere(): void
    {
        $this->included("  - {name: first, agent: coder, prompt: first}\n  - {name: deep, uses: deep}\n");
        $this->included(self::THREE, 'deep');
        $this->answers = ['two' => AgentStatus::Failed];
        $failed = $this->runPlan($this->plan("  - {name: all, uses: inner}\n"));
        self::assertSame(['first', 'one', 'two after ok'], $this->asked());

        $this->answers = ['three' => AgentStatus::Failed];
        self::assertSame(WorkflowStatus::Failed, $this->resumePlan($failed->workflowId)->status);
        self::assertSame(['two after ok', 'three after ok'], $this->asked());

        $this->answers = [];
        self::assertSame(WorkflowStatus::Completed, $this->resumePlan($failed->workflowId)->status);
        self::assertSame(['three after ok'], $this->asked());
    }

    /** An `always` stage closes each call that ends early, and has its place in the one that does not. */
    public function testAnAlwaysStageInsideRunsAtTheEndOfEachCall(): void
    {
        $this->included(self::THREE . "  - {name: close, always: true, agent: coder, prompt: 'close {{run.status}}'}\n");
        $this->answers = ['two' => AgentStatus::Failed];
        $failed = $this->runPlan($this->plan(self::OUTER));
        self::assertSame(['before', 'one', 'two after ok', 'close failed'], $this->asked());

        $this->answers = [];
        $resumed = $this->resumePlan($failed->workflowId);

        self::assertSame(WorkflowStatus::Completed, $resumed->status);
        self::assertSame(['two after ok', 'three after ok', 'close completed'], \array_slice($this->asked(), 0, 3));
    }

    /** What the stage hands over is what the finished stages were asked about. */
    public function testAStageAskedAboutAValueThatChangedRunsAgain(): void
    {
        $this->included("  - {name: one, agent: coder, prompt: 'one'}\n  - {name: two, agent: coder, prompt: 'two on {{topic}}'}\n  - {name: three, agent: coder, prompt: three}\n");
        $runId = $this->killedAt($this->plan("  - {name: all, uses: inner, with: {topic: 'cats'}}\n"), 'run three');
        $this->asked();

        self::assertSame(WorkflowStatus::Completed, $this->resumePlan($runId, $this->plan("  - {name: all, uses: inner, with: {topic: 'dogs'}}\n"))->status);
        self::assertSame(['two on dogs', 'three'], $this->asked());
    }

    /** An older version wrote nothing of what happens inside, and its runs go on as they did. */
    public function testARecordOfAnOlderVersionStartsTheStageOver(): void
    {
        $this->included(self::THREE);
        $runId = $this->killedAt($this->plan(self::OUTER), 'run three after ok');
        $this->asked();
        $file = $this->recordFile($runId);
        $record = $this->recordOf($runId);
        self::assertArrayHasKey('included', $record);
        unset($record['included']);
        file_put_contents($file, json_encode($record));

        self::assertSame(WorkflowStatus::Completed, $this->resumePlan($runId)->status);
        self::assertSame(['one', 'two after ok', 'three after ok'], \array_slice($this->asked(), 0, 3));
    }

    /**
     * Two stages include the same workflow, so their queue maps claim under one
     * name. The rows the first took are not the second's when a resume does not
     * come by the first any more.
     */
    public function testAQueueMapReachedAgainAfterAResumeTakesTheRowsReadyThen(): void
    {
        $this->included("  - {name: look, agent: coder, prompt: look}\n  - {name: rows, type: map, from: {queue: board.tsv, take: 1}, steps: [{name: work, prompt: 'work {{item.id}}'}]}\n");
        $this->included("  - {name: first, uses: inner}\n  - {name: second, uses: inner}\n", 'mid');
        $this->board("A\t-", "B\t-");
        $runId = $this->killedAt($this->plan("  - {name: all, uses: mid}\n"), 'run look', 2);
        self::assertSame(['look', 'work A', 'look'], $this->asked());

        self::assertSame(WorkflowStatus::Completed, $this->resumePlan($runId)->status);
        self::assertSame(['look', 'work B'], $this->asked());
    }

    /** What a resume would do is told before it is done. */
    public function testThePreviewSaysHowMuchOfTheIncludedWorkflowIsDone(): void
    {
        $this->included(self::THREE);
        $runId = $this->killedAt($this->plan(self::OUTER), 'run three after ok');

        self::assertSame('1 of 3 stages carried; `all` resumes with 2 of 3 stages of "inner" finished; first live stage: `all`', $this->engine()->resumePreview($runId)?->line());
    }

    /** A file that a finished stage left for a later one is still there. */
    public function testACaptureOfAFinishedStageInsideIsStillRead(): void
    {
        $this->included("  - {name: one, agent: coder, prompt: 'one', capture: true}\n  - {name: two, type: command, command: ['cat', '{{one.capture}}']}\n  - {name: three, agent: coder, prompt: 'three {{two.output}}'}\n");
        $this->answers = ['one' => 'what one said'];
        $runId = $this->killedAt($this->plan(self::OUTER), 'run three what one said');
        $this->asked();
        $this->included("  - {name: one, agent: coder, prompt: 'one', capture: true}\n  - {name: two, type: command, command: ['head', '-c', '8', '{{one.capture}}']}\n  - {name: three, agent: coder, prompt: 'three {{two.output}}'}\n");

        self::assertSame(WorkflowStatus::Completed, $this->resumePlan($runId)->status);
        self::assertSame('three what one', $this->asked()[0]);
    }

    /** Each item inside costs a line, not the whole record. */
    public function testTheItemsOfAMapInsideDoNotRewriteTheRecord(): void
    {
        $this->included("  - {name: first, agent: coder, prompt: first}\n  - {name: each, type: map, from: {context: names, chunk: 1}, steps: [{name: work, prompt: 'work {{item}}'}]}\n");
        $bases = [];
        $settled = [];
        $this->observer = function (string $reached) use (&$bases, &$settled): void {
            if (str_starts_with($reached, 'run work')) {
                [$file] = glob("{$this->root}/workflows/.*/plan-*.json") ?: [''];
                $record = (array) json_decode((string) file_get_contents($file), true);
                $bases[(string) ($record['itemJournal'] ?? '')] = true;
                $settled[] = \count(array_filter(ItemJournal::fold($file, $record)['included']['record']['mapProgress']['items'] ?? [], static fn (array $item): bool => $item['status'] === 'completed'));
            }
        };

        $result = $this->runPlan($this->plan("  - {name: all, uses: inner, with: {names: '{{names}}'}}\n"), ['names' => range(1, 60)]);

        self::assertSame(WorkflowStatus::Completed, $result->status, (string) $result->firstFailure()?->error);
        self::assertSame(range(0, 59), $settled, 'every finished item is on the disk when the next one starts');
        self::assertLessThanOrEqual(4, \count($bases));
    }

    /** What a preset adds to a stage is no change of the stage. */
    public function testAStageWithAPresetIsCarriedToo(): void
    {
        $this->roster = [new Agent(name: 'reviewer', description: 'reads', prompt: 'You read.', model: 'sonnet', provider: 'x', tools: [], skillNames: [], hooks: [], isActive: false)];
        $stages = "  - {name: one, preset: reviewer, prompt: 'one'}\n  - {name: two, agent: coder, prompt: 'two'}\n";
        $this->included($stages);
        foreach ([$stages, "  - {name: all, uses: inner}\n"] as $plan) {
            $runId = $this->killedAt($this->plan($plan), 'run two');
            $this->asked();
            self::assertSame(WorkflowStatus::Completed, $this->resumePlan($runId)->status);
            self::assertSame(['two'], $this->asked());
        }
    }
}
