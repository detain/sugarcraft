<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Workflows;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use React\EventLoop\Loop;
use SugarCraft\Async\CancellationSource;
use SugarCraft\Code\Agents\AgentStatus;
use SugarCraft\Code\Host\Commands\WorkflowCommand;
use SugarCraft\Code\Tests\Workflows\Support\DrivesPlansTrait;
use SugarCraft\Code\Workflows\WorkflowEngine;
use SugarCraft\Code\Workflows\WorkflowResult;

/**
 * A soft cancel ("Reject & stop", "Stop after this step") lets what is under
 * way come to its end and starts nothing after it but the closing stages; a
 * resume goes on from there.
 */
final class SoftCancelTest extends TestCase
{
    use DrivesPlansTrait;

    private const SAY = "  - {name: say, always: true, prompt: say}\n";

    private const REVIEW = "{name: polish, type: review-fix, max: 5, reviewers: [{name: r, prompt: 'review {{round}}'}], fixer: {name: f, prompt: 'fix {{round}}'}}";

    private const FINDING = '{"verdict": "changes", "findings": [{"severity": "critical", "title": "t", "file": "a", "line": 1, "detail": "d"}]}';

    private const CLEAN = '{"verdict": "clean", "findings": []}';

    private ?CancellationSource $cancel = null;

    /** @var array<string, int> how often each prompt was given in this process */
    private array $given = [];

    /** @param array<string, string> $files other workflows by name */
    private function runSaved(string $stages, array $files = [], ?WorkflowEngine $engine = null): WorkflowResult
    {
        foreach (['saved' => $stages, ...$files] as $name => $yaml) {
            file_put_contents("{$this->root}/workflows/{$name}.yaml", "name: {$name}\nstages:\n{$yaml}");
        }
        $this->cancel ??= CancellationSource::new();

        return ($engine ?? $this->engine())->run('saved', ['one' => [1], 'two' => [1, 2], 'three' => [1, 2, 3]], $this->cancel);
    }

    private function stopAt(string $prompt): void
    {
        $this->cancel = CancellationSource::new();
        $this->observer = function (string $reached) use ($prompt): void {
            if ($reached === "run {$prompt}") {
                $this->cancel?->cancelSoft();
            }
        };
    }

    /** @return iterable<string, array{0: string, 1: string, 2: list<string>, 3: list<string>, 4?: array<string, string>}> stages, the prompt it is stopped in, the prompts until the end, those of a resume, other workflows */
    public static function plansStopped(): iterable
    {
        yield 'a stage' => ["  - {name: a, prompt: a}\n  - {name: b, prompt: b}\n" . self::SAY, 'a', ['a', 'say'], ['b', 'say']];
        yield 'the items of a map' => ["  - {name: a, type: map, from: {context: three}, steps: [{name: x, prompt: 'x{{item}}'}, {name: y, prompt: 'y{{item}}'}]}\n" . self::SAY, 'x2', ['x1', 'y1', 'x2', 'y2', 'say'], ['x3', 'y3', 'say']];
        yield 'items that need not all succeed' => ["  - {name: a, type: map, from: {context: two}, minSuccess: 1, steps: [{name: x, prompt: 'x{{item}}'}]}\n", 'x1', ['x1'], ['x2']];
        yield 'parallel agents' => ["  - {name: a, type: parallel, agents: [{name: l, prompt: l}, {name: r, prompt: r}, {name: s, prompt: s}]}\n", 'l', ['l'], ['r', 's']];
        yield 'parallel agents that need not all succeed' => ["  - {name: a, type: parallel, minSuccess: 1, agents: [{name: l, prompt: l}, {name: r, prompt: r}]}\n  - {name: b, prompt: b}\n", 'l', ['l'], ['r', 'b']];
        yield 'parallel agents in a step of an item' => ["  - {name: a, type: map, from: {context: one}, steps: [{name: x, type: parallel, minSuccess: 1, agents: [{name: l, prompt: l}, {name: r, prompt: r}]}, {name: y, prompt: y}]}\n", 'l', ['l'], ['r', 'y']];
        yield 'the rounds of a loop that gathers' => ["  - {name: a, prompt: 'a {{round}}', outputSchema: {type: object, properties: {f: {type: array}}}, loop: {max: 3, until: {dry: 1}, accumulate: {pointer: /f}}}\n", 'a 1', ['a 1'], ['a 2', 'a 3']];
        yield 'the rounds of a loop' => ["  - {name: a, prompt: 'a {{round}}', loop: {max: 3, until: {stage: a, contains: never}}}\n", 'a 2', ['a 1', 'a 2'], ['a 1', 'a 2', 'a 3']];
        yield 'the rounds of a review' => ['  - ' . self::REVIEW . "\n", 'review 1', ['review 1', 'fix 1'], ['review 2']];
        yield 'the rounds of a review in an item' => ['  - {name: a, type: map, from: {context: one}, steps: [' . self::REVIEW . ", {name: y, prompt: y}]}\n", 'review 1', ['review 1', 'fix 1'], ['review 2', 'y']];
        yield 'the steps of a pipeline' => ["  - {name: a, type: pipeline, stages: [{name: p, prompt: p}, {name: q, prompt: q}]}\n", 'p', ['p'], ['p', 'q']];
        yield 'an included workflow' => ["  - {name: a, uses: inner}\n  - {name: b, prompt: b}\n" . self::SAY, 'i', ['i', 'close', 'say'], ['j', 'close', 'b', 'say'], ['inner' => "  - {name: i, prompt: i}\n  - {name: j, prompt: j}\n  - {name: close, always: true, prompt: close}\n"]];
        yield 'the items of an included map' => ["  - {name: a, uses: inner, with: {two: [1, 2]}}\n  - {name: b, prompt: b}\n", 'x1', ['x1'], ['x2', 'b'], ['inner' => "  - {name: i, type: map, from: {context: two}, steps: [{name: x, prompt: 'x{{item}}'}]}\n"]];
    }

    /**
     * @param list<string> $until
     * @param list<string> $after
     * @param array<string, string> $files
     */
    #[DataProvider('plansStopped')]
    public function testWhatIsUnderWayEndsAndNothingElseStartsUntilAResume(string $stages, string $at, array $until, array $after, array $files = []): void
    {
        $gathered = 0;
        $this->answers = [
            'a ' => static function () use (&$gathered): string {
                return ++$gathered < 3 ? "{\"f\": [{$gathered}]}" : '{"f": []}';
            },
            'review 1' => self::FINDING,
            'review 2' => self::CLEAN,
        ];
        $this->stopAt($at);

        $result = $this->runSaved($stages, $files);

        self::assertSame($until, $this->prompts());
        self::assertSame(['cancelled', true], [$result->status->value, $result->stopped]);
        self::assertStringContainsString("You stopped it: what was under way came to its end, and nothing started after that, other than stages with `always: true`. Continue it with `/workflow resume {$result->workflowId}`.", WorkflowCommand::describeWorkflowResult('saved', $result));

        $this->observer = null;
        $resumed = $this->engine()->resume($result->workflowId);

        self::assertSame('completed', $resumed->status->value, (string) $resumed->firstFailure()?->error);
        self::assertSame([...$until, ...$after], $this->prompts());
    }

    /** Those in work end, all their steps; the next one waits for the resume. */
    public function testTheItemsInWorkEndWhenSeveralAre(): void
    {
        $this->cancel = CancellationSource::new();
        // The second item, in a process of its own, answers once the run was stopped.
        $pair = stream_socket_pair(\STREAM_PF_UNIX, \STREAM_SOCK_STREAM, 0);
        self::assertIsArray($pair);
        [$told, $tell] = $pair;
        $this->answers['x2'] = static function () use ($told): string {
            $read = [$told];
            $none = null;

            return stream_select($read, $none, $none, 20) === 1 ? 'after the stop' : 'too early';
        };
        $this->observer = function (string $reached) use ($tell): void {
            if ($reached === 'item-recorded' && $this->cancel?->isSoftCancelled() === false) {
                $this->cancel->cancelSoft();
                fwrite($tell, '.');
            }
        };

        $result = $this->runSaved("  - {name: a, type: map, from: {context: three, chunk: 2}, steps: [{name: x, prompt: 'x{{item}}'}, {name: y, prompt: 'y{{item}}'}]}\nconfig: {maxConcurrent: 2}\n", engine: $this->engine(true));

        self::assertEqualsCanonicalizing(['x1', 'y1', 'x2', 'y2'], $this->prompts());
        $items = json_decode((string) self::outputOf($result, 'a'), true)['items'];
        self::assertSame(['completed', 'completed', 'cancelled'], array_column($items, 'status'));
        self::assertSame('after the stop', $items[1]['steps']['x']['output']);
        Loop::run();
    }

    /** Nothing is left to stop: the closing stages belong to every run. */
    public function testAStopInTheLastStageLetsTheRunComplete(): void
    {
        foreach (['b' => ['a', 'b', 'say', 'say'], 'say' => ['a', 'b', 'say', 'say']] as $at => $prompts) {
            $this->stopAt($at);
            $result = $this->runSaved("  - {name: a, prompt: a}\n  - {name: b, prompt: b}\n  - {name: say, always: true, prompt: say, loop: {max: 2, until: {stage: say, contains: never}}}\n");

            self::assertSame(['completed', false], [$result->status->value, $result->stopped], $at);
            self::assertSame($prompts, $this->prompts(), $at);
            unlink($this->root . '/prompts');
        }
    }

    /** An agent that was refused and failed over it: not gone on without, not tried again. */
    public function testAStageThatFailsUnderAStopIsToBeDoneAgain(): void
    {
        $this->stopAt('a');
        $this->answers['a'] = AgentStatus::Failed;

        $result = $this->runSaved("  - {name: a, optional: true, retries: 2, prompt: a}\n  - {name: b, prompt: b}\n");

        self::assertSame(['a'], $this->prompts());
        self::assertSame(['cancelled', true], [$result->status->value, $result->stopped]);
        self::assertStringContainsString('it broke', (string) $result->firstFailure()?->error);
        self::assertSame([], $result->tolerated());

        [$this->observer, $this->answers] = [null, []];
        self::assertSame('completed', $this->engine()->resume($result->workflowId)->status->value);
        self::assertSame(['a', 'a', 'b'], $this->prompts());
    }

    /** Esc Esc or Stop after it is the second one. */
    public function testACancelAfterItEndsTheClosingStages(): void
    {
        $this->cancel = CancellationSource::new();
        $this->observer = function (string $reached): void {
            match ($reached) {
                'run a' => $this->cancel?->cancelSoft(),
                'run say' => $this->cancel?->cancel(),
                default => null,
            };
        };

        $result = $this->runSaved("  - {name: a, prompt: a}\n  - {name: b, prompt: b}\n" . self::SAY . "  - {name: log, always: true, prompt: log}\n");

        self::assertSame(['a', 'say'], $this->prompts());
        self::assertStringContainsString('Closing stages not run: log.', implode("\n", $result->announcements));
    }

    /** The run of a plan keeps its record in any case. */
    public function testAPlanGoesOnFromItsOwnRecord(): void
    {
        $this->stopAt('a');
        $yaml = $this->plan("  - {name: a, prompt: a}\n  - {name: b, prompt: b}\n");

        $result = $this->engine()->runPlan($this->plans()->fromYamlString($yaml, 'plan'), $yaml, [], $this->cancel);

        self::assertSame(['cancelled', true], [$result->status->value, $result->stopped]);
        self::assertSame('cancelled', $this->engine()->status($result->workflowId)->value);
        $this->observer = null;
        self::assertSame('completed', $this->resumePlan($result->workflowId)->status->value);
        self::assertSame(['a', 'b'], $this->prompts());
    }
}
