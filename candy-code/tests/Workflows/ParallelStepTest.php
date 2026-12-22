<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Workflows;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Agents\AgentStatus;
use SugarCraft\Code\Tests\Support\DrainsSharedLoopTrait;
use SugarCraft\Code\Tests\Workflows\Support\DrivesPlansTrait;
use SugarCraft\Code\Workflows\Tasks;
use SugarCraft\Code\Workflows\WorkflowBuilder;
use SugarCraft\Code\Workflows\WorkflowLoadException;
use SugarCraft\Code\Workflows\WorkflowResult;

/**
 * `type: parallel` as a step of a map: the agents of one item run at once, the
 * next step reads each of them by name, and a resume runs only the ones that
 * had not answered.
 */
final class ParallelStepTest extends TestCase
{
    use DrainsSharedLoopTrait;
    use DrivesPlansTrait {
        setUp as private makeRoot;
    }

    private const VERDICT = 'outputSchema: {type: object, properties: {approve: {type: boolean}, findings: {type: array}}}';

    /** @param string $step more keys of the parallel step */
    private function reviews(string $step = '', string $last = '{{r1.approve}} {{r2.approve}} {{plain.results}}'): string
    {
        return $this->plan("  - name: each\n    type: map\n    from: {context: rows}\n    steps:\n"
            . "      - {name: work, prompt: 'work {{item}}'}\n"
            . "      - {name: review, type: parallel, {$step}agents: [{name: r1, prompt: 'one {{item}} {{prevResult}}', " . self::VERDICT . "}, {name: r2, prompt: 'two {{item}}', " . self::VERDICT . "}, {name: plain, prompt: 'three {{item}}'}]}\n"
            . "      - {name: end, prompt: 'end {{item}} {$last}'}\n");
    }

    protected function setUp(): void
    {
        $this->makeRoot();
        $this->answers = [
            'one' => '{"approve":true,"findings":["a"]}',
            'two' => '{"approve":false,"findings":["b","c"]}',
            'three' => 'fine',
        ];
    }

    /** @return array<string, mixed> */
    private static function review(WorkflowResult $result, int $item = 0): array
    {
        return json_decode((string) self::outputOf($result, 'each'), true)['items'][$item]['steps']['review'];
    }

    public function testTheNextStepReadsEachAgentByName(): void
    {
        $result = $this->runPlan($this->reviews(), ['rows' => ['x']]);

        self::assertSame('completed', $result->status->value, (string) $result->firstFailure()?->error);
        self::assertSame(['work x', 'one x ok', 'two x', 'three x', 'end x true false fine'], $this->prompts());
        self::assertSame([
            'status' => 'completed',
            'output' => "{\"approve\":true,\"findings\":[\"a\"]}\n{\"approve\":false,\"findings\":[\"b\",\"c\"]}\nfine",
            'agents' => ['r1' => 'completed', 'r2' => 'completed', 'plain' => 'completed'],
            'data' => ['r1' => ['approve' => true, 'findings' => ['a']], 'r2' => ['approve' => false, 'findings' => ['b', 'c']]],
        ], self::review($result));
        self::assertSame(50, $result->totalTokens);
    }

    public function testAllThatReadsAnAnswerReadsThese(): void
    {
        $yaml = $this->plan("  - name: each\n    type: map\n    from: {context: rows}\n    steps:\n"
            . '      - {name: review, type: parallel, agents: [{name: r1, prompt: one, ' . self::VERDICT . '}, {name: r2, prompt: two, ' . self::VERDICT . "}]}\n"
            . "      - {name: no, prompt: no, when: {step: r2, pointer: /approve, equals: 'true'}}\n"
            . "      - {name: yes, prompt: 'yes {{review.r1/approve}} {{prevResult}}', when: {all: [{step: r1, pointer: /approve, equals: 'true'}, {step: review, pointer: /r2/approve, equals: 'false'}]}}\n"
            . "  - {name: fix, type: parallel, from: {stage: each, pointer: '/items/*/steps/review/data/*/findings'}, prompt: 'fix {{item}}'}\n");

        $this->runPlan($yaml, ['rows' => ['x']]);

        self::assertSame(['one', 'two', 'yes true ' . $this->answers['one'], $this->answers['two'], 'fix a', 'fix b', 'fix c'], explode("\n", implode("\n", $this->prompts())));
    }

    /** Both are asked before the first has answered. */
    public function testTheAgentsOfAnItemRunAtTheSameTime(): void
    {
        if (!\function_exists('pcntl_fork')) {
            self::markTestSkipped('needs ext-pcntl');
        }
        // Both agents are forks that hold both ends.
        [$ear, $mouth] = stream_socket_pair(\STREAM_PF_UNIX, \STREAM_SOCK_STREAM, 0) ?: self::fail('no socket pair');
        $this->answers['two'] = static function () use ($mouth): string {
            fwrite($mouth, 'x');

            return 'x';
        };
        $this->answers['one'] = static function () use ($ear): string {
            [$heard, $none] = [[$ear], null];

            return json_encode(['approve' => stream_select($heard, $none, $none, 10) === 1]) ?: '';
        };

        $result = $this->runPlan($this->plan("  - {name: each, type: map, from: {context: rows}, steps: [{name: review, type: parallel, agents: [{name: r1, prompt: one, " . self::VERDICT . "}, {name: r2, prompt: two}]}]}\n"), ['rows' => ['x']], $this->engine(true));

        self::assertTrue(self::review($result)['data']['r1']['approve'], 'the second had started while the first ran');
    }

    /** The width of the stage counts its agents, whichever items they belong to. */
    public function testTheItemsShareOneWidth(): void
    {
        if (!\function_exists('pcntl_fork')) {
            self::markTestSkipped('needs ext-pcntl');
        }
        [$ear, $mouth] = stream_socket_pair(\STREAM_PF_UNIX, \STREAM_SOCK_STREAM, 0) ?: self::fail('no socket pair');
        [$wait, $free] = stream_socket_pair(\STREAM_PF_UNIX, \STREAM_SOCK_STREAM, 0) ?: self::fail('no socket pair');
        // The first two hold both seats while the first listens for a third.
        $this->answers['one a'] = static function () use ($ear, $free): string {
            [$heard, $none] = [[$ear], null];
            $third = stream_select($heard, $none, $none, 1) === 1;
            fwrite($free, 'x');

            return json_encode(['approve' => !$third]) ?: '';
        };
        $this->answers['two a'] = static function () use ($wait): string {
            [$heard, $none] = [[$wait], null];

            return stream_select($heard, $none, $none, 10) === 1 ? 'x' : 'nothing heard';
        };
        $this->answers['one b'] = $this->answers['two b'] = static function () use ($mouth): string {
            fwrite($mouth, 'x');

            return '{"approve":true}';
        };

        $result = $this->runPlan($this->plan("  - {name: each, type: map, from: {context: rows}, steps: [{name: review, type: parallel, agents: [{name: r1, prompt: 'one {{item}}', " . self::VERDICT . "}, {name: r2, prompt: 'two {{item}}'}]}]}\nconfig: {maxConcurrent: 2}\n"), ['rows' => ['a', 'b']], $this->engine(true));

        self::assertSame('completed', $result->status->value, (string) json_encode(self::statuses($result)));
        self::assertTrue(self::review($result)['data']['r1']['approve'], 'no third agent ran while two did');
        self::assertCount(4, $this->prompts());
    }

    public function testOneThatFailsFailsTheItem(): void
    {
        $this->answers['two b'] = AgentStatus::Failed;
        $this->answers = array_reverse($this->answers, true);

        $result = $this->runPlan($this->reviews(), ['rows' => ['a', 'b']]);

        self::assertSame('failed', $result->status->value);
        self::assertStringContainsString("each_2 (step 'review' failed: 1 of 3 agents failed: r2 (it broke))", (string) $result->firstFailure()?->error);
        self::assertContains('end a true false fine', $this->prompts());
        self::assertSame(['r1' => 'completed', 'r2' => 'failed', 'plain' => 'completed'], self::review($result, 1)['agents']);
        $this->answers = ['two b' => $this->answers['two']] + $this->answers;

        $again = $this->resumePlan($result->workflowId, $this->reviews());

        self::assertSame('completed', $again->status->value, (string) $again->firstFailure()?->error);
        $asked = array_count_values($this->prompts());
        self::assertSame([1, 1, 2, 1, 1], [$asked['work b'], $asked['one b ok'], $asked['two b'], $asked['three b'], $asked['end b true false fine']]);
    }

    public function testEnoughMaySucceed(): void
    {
        $this->answers['two'] = AgentStatus::Failed;

        $result = $this->runPlan($this->reviews('minSuccess: 2, ', '{{r1.approve}} [{{r2.approve}}] [{{r2.results}}] {{review.failed}}'), ['rows' => ['x']]);

        self::assertSame('completed', $result->status->value, (string) $result->firstFailure()?->error);
        self::assertSame('end x true [] [] ["r2"]', $this->prompts()[4]);
        self::assertStringContainsString("the step 'review' lost agents in 1 of 1 items and went on with the others, as its minSuccess allows: each_1 (r2)", implode("\n", $result->announcements));
        self::assertStringContainsString('[1 of 3 agents failed: r2 (it broke)]', self::review($result)['output']);

        $result = $this->runPlan($this->reviews('minSuccess: 100%, '), ['rows' => ['x']]);
        self::assertStringContainsString('1 of 3 agents failed and 3 must succeed: r2 (it broke)', (string) $result->firstFailure()?->error);
    }

    public function testItCanBeOptional(): void
    {
        $this->answers['two'] = AgentStatus::Failed;

        $result = $this->runPlan($this->reviews('optional: true, ', '[{{r1.approve}}{{r2.approve}}{{plain.results}}{{review.output}}]'), ['rows' => ['x']]);

        self::assertSame('completed', $result->status->value, (string) $result->firstFailure()?->error);
        self::assertSame('end x []', $this->prompts()[4]);
    }

    /** @return iterable<string, array{0: string, 1: array<string, int>}> where the run dies, and how often each was asked in the end */
    public static function kills(): iterable
    {
        $once = ['work x' => 1, 'one x ok' => 1, 'two x' => 1, 'three x' => 1, 'end x true false fine' => 1];
        yield 'before the second agent' => ['run two x', ['two x' => 2] + $once];
        yield 'after the last agent' => ['run end x true false fine', ['end x true false fine' => 2] + $once];
    }

    /** @param array<string, int> $asked */
    #[DataProvider('kills')]
    public function testAKillCostsOnlyWhatWasRunning(string $at, array $asked): void
    {
        $run = $this->killedAt($this->reviews(), $at, 1, ['rows' => ['x']]);

        $result = $this->resumePlan($run, $this->reviews());

        self::assertSame('completed', $result->status->value, (string) $result->firstFailure()?->error);
        self::assertEquals($asked, array_count_values($this->prompts()));
        self::assertSame(['r1' => 'completed', 'r2' => 'completed', 'plain' => 'completed'], self::review($result)['agents']);
        self::assertStringNotContainsString('agentRows', (string) self::outputOf($result, 'each'));
    }

    /** Two agents that are asked the same are two, though one of them had answered. */
    public function testAnAnswerCountsForOneAgent(): void
    {
        $yaml = $this->plan("  - {name: each, type: map, from: {context: rows}, steps: [{name: vote, type: parallel, agents: [{prompt: same}, {prompt: same}]}, {name: end, prompt: 'end {{vote_1.results}} {{vote_2.results}}'}]}\n");
        $run = $this->killedAt($yaml, 'run same', 2, ['rows' => ['x']]);

        $this->resumePlan($run, $yaml);

        self::assertSame(['same' => 3, 'end ok ok' => 1], array_count_values($this->prompts()));
    }

    /** A looped map takes the list out of the answer of each agent. */
    public function testALoopGathersFromAllAgents(): void
    {
        $yaml = $this->plan("  - name: each\n    type: map\n    from: {context: rows}\n    loop: {max: 3, until: {dry: 1}, accumulate: {pointer: /findings}}\n    steps:\n"
            . '      - {name: review, type: parallel, agents: [{name: r1, prompt: one, tools: [], ' . self::VERDICT . '}, {name: r2, prompt: two, tools: [], ' . self::VERDICT . "}]}\n"
            . "  - {name: fix, type: parallel, from: {stage: each, pointer: /items}, tools: [], prompt: 'fix {{item}}'}\n");

        self::assertSame([], $this->lint($yaml, ['rows' => ['x']]));
        $result = $this->runPlan($yaml, ['rows' => ['x']]);

        self::assertSame(['one', 'two', 'one', 'two', 'fix a', 'fix b', 'fix c'], $this->prompts(), (string) $result->firstFailure()?->error);
    }

    /** The board of a queue map is told what the agents said. */
    public function testABoardReadsTheAgents(): void
    {
        file_put_contents($this->root . '/board.jsonl', '{"id":"q","status":"pending"}' . "\n");
        $yaml = $this->plan("  - {name: each, type: map, from: {queue: board.jsonl, claim: true, settle: {done: {when: {step: r1, pointer: /approve, equals: 'true'}, note: 'two says {{r2.approve}}'}}}, steps: [{name: review, type: parallel, agents: [{name: r1, prompt: one, " . self::VERDICT . '}, {name: r2, prompt: two, ' . self::VERDICT . "}]}]}\n");

        $result = $this->runPlan($yaml);

        self::assertSame('completed', $result->status->value, (string) $result->firstFailure()?->error);
        self::assertStringContainsString('two says false', (string) file_get_contents($this->root . '/board.jsonl'));
    }

    /** @return iterable<string, array{0: string, 1: string}> */
    public static function refusals(): iterable
    {
        yield 'no agents' => ['type: parallel', 'needs a non-empty list of agents'];
        yield 'agents alone' => ['agents: [{prompt: p}]', 'write `type: parallel` beside it, for agents that run at once'];
        yield 'a prompt beside them' => ['type: parallel, prompt: p, agents: [{prompt: p}]', 'unknown key "prompt"'];
        yield 'a fan-out' => ["type: parallel, from: {context: x}, prompt: p", 'an item has no fan-out of its own'];
        yield 'the same name twice' => ['type: parallel, agents: [{name: a, prompt: p}, {name: a, prompt: p}]', "has an agent named 'a', as another step or agent of this map is"];
        yield 'the name of a step' => ['type: parallel, agents: [{name: first, prompt: p}]', "has an agent named 'first'"];
        yield 'more than there are' => ['type: parallel, minSuccess: 2, agents: [{name: a, prompt: p}]', "minSuccess 2 exceeds the 1 agent step 's' declares"];
        yield 'a word for a number' => ['type: parallel, minSuccess: [2], agents: [{name: a, prompt: p}]', 'minSuccess must be a whole number of agents'];
        yield 'a guard on itself' => ["type: parallel, when: {step: a, equals: x}, agents: [{name: a, prompt: p}]", "reads step 'a', which has not run yet"];
    }

    #[DataProvider('refusals')]
    public function testWhatIsRefused(string $step, string $says): void
    {
        $this->expectException(WorkflowLoadException::class);
        $this->expectExceptionMessage($says);

        $this->plans()->fromYamlString($this->plan("  - {name: each, type: map, from: {context: rows}, steps: [{name: first, prompt: p}, {name: s, {$step}}]}\n"), 'plan');
    }

    public function testTheSpellingOfAStageIsReadToo(): void
    {
        $plan = fn (string $spelled): object => $this->plans()->fromYamlString($this->plan("  - {name: each, type: map, from: {context: rows}, steps: [{name: s, {$spelled}, agents: [{name: a, prompt: p}]}]}\n"), 'plan');

        self::assertEquals($plan('type: parallel'), $plan('parallel: true'));
        $task = Tasks::agent('coder')->name('a')->prompt('p');
        self::assertEquals($plan('type: parallel')->stages, (new WorkflowBuilder('plan'))->map('each', ['context' => 'rows'], [WorkflowBuilder::mapParallel('s', [$task])])->build()->stages);
        self::assertSame(['a'], WorkflowBuilder::parallelNames($plan('type: parallel')->stages[0]['steps'][0]));
    }

    /** @return iterable<string, array{0: string, 1: list<string>}> */
    public static function mentions(): iterable
    {
        yield 'a neighbour' => ["{name: s, type: parallel, agents: [{name: a, prompt: p, tools: []}, {name: b, prompt: '{{a.results}}', tools: []}]}", ['{{a.results}} is of an agent that runs at the same time as this one, so there is no answer yet and the token stays as it is. Move this agent to a step of its own after "s".']];
        yield 'a later step' => ["{name: s, prompt: '{{t.output}}', tools: []}, {name: t, prompt: p, tools: []}", ['{{t.output}} is of the step "t", which runs after this one, so there is no answer yet and the token stays as it is. Move this step behind it.']];
        yield 'the output of an agent' => ["{name: s, type: parallel, agents: [{name: a, prompt: p, tools: []}]}, {name: t, prompt: '{{a.output}}', tools: []}", ['{{a.output}} is of an agent, and only a stage or a step has an output, so the token stays as it is. Write {{a.results}}.']];
        yield 'a member it does not have' => ['{name: s, type: parallel, agents: [{name: a, prompt: p, tools: [], ' . self::VERDICT . "}]}, {name: t, prompt: '{{a.aprove}}', tools: []}", ['approve']];
        yield 'the step as if it were one agent' => ["{name: s, type: parallel, agents: [{name: a, prompt: p, tools: []}, {prompt: p, tools: []}]}, {name: t, prompt: '{{s.results}}', tools: []}", ['"s" is several agents. Write {{s.output}} for what they all said, or name one of them: {{a.results}}, {{s_2.results}}.']];
        yield 'nothing wrong' => ['{name: s, type: parallel, minSuccess: 1, agents: [{name: a, prompt: p, tools: [], ' . self::VERDICT . "}, {prompt: p, tools: []}]}, {name: t, prompt: '{{a.approve}} {{s.a/approve}} {{s_2.results}} {{s.output}} {{s.failed}}', tools: [], when: {step: a, pointer: /approve, equals: 'true'}}", []];
    }

    /** @param list<string> $says */
    #[DataProvider('mentions')]
    public function testWhatTheLintSays(string $steps, array $says): void
    {
        $said = $this->lint($this->plan("  - {name: each, type: map, from: {context: rows}, steps: [{$steps}]}\n"), ['rows' => ['x']]);

        self::assertCount(count($says), $said, implode("\n", $said));
        foreach ($says as $i => $words) {
            self::assertStringContainsString($words, $said[$i]);
        }
    }
}
