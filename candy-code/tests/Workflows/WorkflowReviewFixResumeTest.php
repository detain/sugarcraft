<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Workflows;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Agents\AgentResult;
use SugarCraft\Code\Agents\AgentStatus;
use SugarCraft\Code\Tests\Workflows\Support\ReviewFixHarness;
use SugarCraft\Code\Workflows\WorkflowStatus;

/**
 * A review-fix loop's settled rounds ride the run record: a kill during round
 * 3 resumes at round 3 with `{{history}}`, `{{lastFix}}` and the fixer's typed
 * row intact, instead of re-reviewing and re-fixing from round 1.
 */
final class WorkflowReviewFixResumeTest extends TestCase
{
    private ReviewFixHarness $h;

    protected function setUp(): void
    {
        $this->h = new ReviewFixHarness();
    }

    protected function tearDown(): void
    {
        $this->h->cleanUp();
    }

    public function testAKillAfterRoundTwoResumesAtRoundThreeWithItsHistory(): void
    {
        $this->register('rf-resume');
        $record = $this->recordAtRoundThree('rf-resume');
        self::assertSame(2, $record['loopRound']['reviewFix']['rounds'] ?? null, 'two rounds settled before the kill');
        self::assertSame('loop', $record['loopRound']['stage']);

        $this->writeRecord('rf-resume', $record);
        $this->h->prompts = [];
        $this->h->onDispatch = null;
        $this->h->rules['review'] = static fn (): string => ReviewFixHarness::verdict([]);
        $result = $this->h->engine()->resume('rf-resume');

        self::assertSame(WorkflowStatus::Completed, $result->status, (string) $result->firstFailure()?->error);
        self::assertCount(1, $this->h->prompts, 'rounds 1 and 2 are not re-run');
        self::assertStringStartsWith('review r3 sha=s2 last={"sha":"s2"} ids=', $this->h->prompts[0], 'round 3 still reads the last fix and its typed row');
        self::assertStringContainsString('"findingIds":["x"]', $this->h->prompts[0]);
        self::assertStringContainsString('"findingIds":["y"]', $this->h->prompts[0]);
        $doc = json_decode((string) $result->stageResults[0]->output, true);
        self::assertSame(['clean', 3], [$doc['verdict'], $doc['rounds']]);
        self::assertSame([1, 2, 3], array_column($doc['history'], 'round'));
        self::assertArrayNotHasKey('loopRound', $result->context);
    }

    public function testAChangedDeclarationRestartsTheLoopAtRoundOne(): void
    {
        $this->register('rf-edit');
        $record = $this->recordAtRoundThree('rf-edit');
        $this->writeRecord('rf-edit', $record);

        $this->register('rf-edit', max: 9);
        $this->h->prompts = [];
        $this->h->onDispatch = null;
        $this->h->rules['review'] = static fn (): string => ReviewFixHarness::verdict([]);
        $result = $this->h->engine()->resume('rf-edit');

        self::assertSame(WorkflowStatus::Completed, $result->status, (string) $result->firstFailure()?->error);
        self::assertStringStartsWith('review r1 ', $this->h->prompts[0], 'a raised max asks for a different loop, so the recorded rounds do not carry');
    }

    /** @return iterable<string, array{bool, bool}> whether the loop is a map step, whether a budget stops it */
    public static function stops(): iterable
    {
        yield 'top level, budget pause' => [false, true];
        yield 'top level, reviewer failed' => [false, false];
        yield 'map step, budget pause' => [true, true];
        yield 'map step, reviewer failed' => [true, false];
    }

    /** @dataProvider stops */
    public function testALoopStoppedAfterTwoRoundsResumesAtTheThird(bool $inMap, bool $byBudget): void
    {
        $loop = "type: review-fix\nmax: 5\nreviewers: [{name: r, prompt: 'review r{{round}} last={{lastFix}}'}]\nfixer: {name: fix, prompt: 'fix it'}\n";
        $plan = "name: rf\nstages:\n" . ($inMap
            ? "  - name: each\n    type: map\n    from: {context: rows}\n    steps:\n      - name: loop\n" . preg_replace('/^/m', '        ', rtrim($loop)) . "\n"
            : "  - name: loop\n" . preg_replace('/^/m', '    ', rtrim($loop)) . "\n");
        $workflow = $this->h->registry->fromYamlString($plan);
        $broken = true;
        $this->h->rules = [
            'review r3' => static function () use (&$broken): string|AgentResult {
                return $broken
                    ? new AgentResult(agentId: 'x', status: AgentStatus::Failed, error: new \RuntimeException('provider error'))
                    : ReviewFixHarness::verdict([]);
            },
            'review' => ReviewFixHarness::sequence(ReviewFixHarness::verdict([['major', 'x']]), ReviewFixHarness::verdict([['major', 'y']])),
            'fix' => ReviewFixHarness::sequence('one', 'two'),
        ];

        // Two rounds are four agents of one token each.
        $stopped = $this->h->engine()->runPlan($workflow, $plan, ['rows' => ['only']], budgetTokens: $byBudget ? 4 : null);
        self::assertSame($byBudget ? WorkflowStatus::Paused : WorkflowStatus::Failed, $stopped->status);

        $broken = false;
        $this->h->prompts = [];
        self::assertSame(
            $inMap ? '0 of 1 stage carried; `each` resumes with 0 of 1 item settled and 1 part done; first live stage: `each`'
                : '0 of 1 stage carried; `loop` resumes after round 2; first live stage: `loop`',
            $this->h->engine()->resumePreview($stopped->workflowId)?->line(),
        );
        $resumed = $this->h->engine()->resumePlan($stopped->workflowId);

        self::assertSame(WorkflowStatus::Completed, $resumed->status, (string) $resumed->firstFailure()?->error);
        self::assertSame(['review r3 last=two'], $this->h->prompts);
        self::assertStringNotContainsString('fixRecord', (string) $resumed->stageResults[0]->output, 'the recorded state is the ledger\'s, not the row\'s');
    }

    /** A loop that reached a verdict is over; a resume of the failed stage is a new loop. */
    public function testAnExhaustedLoopStartsOver(): void
    {
        $plan = "name: rf\nstages:\n  - name: loop\n    type: review-fix\n    max: 2\n    reviewers: [{name: r, prompt: 'review r{{round}}'}]\n    fixer: {name: fix, prompt: 'fix it'}\n";
        $this->h->rules = ['review' => static fn (): string => ReviewFixHarness::verdict([['major', 'x']])];
        $failed = $this->h->engine()->runPlan($this->h->registry->fromYamlString($plan), $plan);
        self::assertSame(WorkflowStatus::Failed, $failed->status);

        $this->h->prompts = [];
        $this->h->engine()->resumePlan($failed->workflowId);

        self::assertSame(['review r1', 'fix it', 'review r2'], $this->h->prompts);
    }

    private function register(string $name, int $max = 5): void
    {
        $this->h->registry->register($this->h->registry->fromYamlString(
            "name: {$name}\nschemas:\n  impl: {type: object, properties: {sha: {type: string}}, required: [sha]}\nstages:\n"
            . "  - name: loop\n    type: review-fix\n    max: {$max}\n"
            . "    reviewers:\n      - {name: r, prompt: 'review r{{round}} sha={{fix.sha}} last={{lastFix}} ids={{history}}', tools: [Read]}\n"
            . "    fixer: {name: fix, prompt: 'fix {{findings}}', outputSchema: {\$ref: impl}}\n",
        ));
    }

    /**
     * The record the live run wrote as round 3's review dispatched, with its
     * writer's pid dropped so it reads as an orphan, as after a kill.
     *
     * @return array<string, mixed>
     */
    private function recordAtRoundThree(string $name): array
    {
        $this->h->rules = [
            'review' => ReviewFixHarness::sequence(ReviewFixHarness::verdict([['major', 'x']]), ReviewFixHarness::verdict([['major', 'y']]), ReviewFixHarness::verdict([])),
            'fix' => ReviewFixHarness::sequence('{"sha":"s1"}', '{"sha":"s2"}'),
        ];
        $captured = null;
        $this->h->onDispatch = function (string $prompt) use (&$captured, $name): void {
            if (str_starts_with($prompt, 'review r3') && $captured === null) {
                $captured = (string) file_get_contents($this->recordPath($name));
            }
        };
        $this->h->engine()->run($name);
        self::assertIsString($captured, 'round 3 dispatched with a record on disk');
        $record = json_decode($captured, true, 512, JSON_THROW_ON_ERROR);
        unset($record['pid'], $record['pidStartedAt']);

        return $record;
    }

    /** @param array<string, mixed> $record */
    private function writeRecord(string $name, array $record): void
    {
        @mkdir(dirname($this->recordPath($name)), 0755, true);
        file_put_contents($this->recordPath($name), json_encode($record, JSON_PRETTY_PRINT) . "\n");
    }

    private function recordPath(string $name): string
    {
        return $this->h->dir . '/workflows/.running/' . $name . '.json';
    }
}
