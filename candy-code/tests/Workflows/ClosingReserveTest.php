<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Workflows;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Tests\Workflows\Support\DrivesPlansTrait;
use SugarCraft\Code\Workflows\ClosingStages;
use SugarCraft\Code\Workflows\PlanEndingLint;
use SugarCraft\Code\Workflows\WorkflowResult;

/**
 * The budget of a run is the user's: what its closing stages need is kept
 * inside it, and a run without a budget knows nothing of all this.
 *
 * Every agent here spends 10 tokens.
 */
final class ClosingReserveTest extends TestCase
{
    use DrivesPlansTrait;

    private const WORK = "  - {name: work, type: map, from: {context: rows}, steps: [{name: w, prompt: 'work {{item}}'}]}\n";
    private const TWO_CLOSING = "  - {name: say, always: true, type: map, from: {context: rows}, steps: [{name: s, prompt: 'say {{item}}'}]}\n  - {name: end, always: true, prompt: end}\n";

    private function budgeted(string $yaml, ?int $budget): WorkflowResult
    {
        return $this->engine()->runPlan($this->plans()->fromYamlString($yaml, 'plan'), $yaml, ['rows' => range(1, 20)], null, $budget);
    }

    /** @return iterable<string, array{0: string, 1: ?int, 2: int, 3: int}> config, the call's budget, ordinary and closing dispatches */
    public static function budgets(): iterable
    {
        yield 'a fifth when the plan says nothing' => ['', 100, 8, 2];
        yield 'the ceiling of the plan is one too' => ["config: {maxTokens: 100}\n", null, 8, 2];
        yield 'the tighter of the two' => ["config: {maxTokens: 100}\n", 50, 4, 1];
        yield 'what the plan asks for' => ["config: {finalTokens: 40}\n", 100, 6, 4];
        yield 'at most half' => ["config: {finalTokens: 900000000}\n", 100, 5, 5];
        yield 'nothing' => ["config: {finalTokens: 0}\n", 100, 10, 0];
    }

    #[DataProvider('budgets')]
    public function testTheClosingStagesSpendWhatWasKeptAndTheBudgetHolds(string $config, ?int $budget, int $ordinary, int $closing): void
    {
        $result = $this->budgeted($config . $this->plan(self::WORK . self::TWO_CLOSING), $budget);

        $asked = array_count_values(array_map(static fn (string $prompt): string => explode(' ', $prompt)[0], $this->prompts()));
        self::assertSame('paused', $result->status->value);
        self::assertSame($ordinary, $asked['work'] ?? 0);
        self::assertSame($closing, ($asked['say'] ?? 0) + ($asked['end'] ?? 0), 'both closing stages together');
        self::assertSame(10 * ($ordinary + $closing), $result->totalTokens);
        self::assertLessThanOrEqual($budget ?? 100, $result->totalTokens);
    }

    public function testAStopSaysWhatIsKept(): void
    {
        $result = $this->budgeted($this->plan(self::WORK . self::TWO_CLOSING), 100);

        self::assertStringContainsString('budget exhausted (spent 80 of 80 tokens; 20 more are kept for the closing stages)', implode("\n", $result->announcements));
    }

    /** Commands cost nothing, so nothing is kept for them. */
    public function testNothingIsKeptWithoutAnAgentThatNeedsIt(): void
    {
        $result = $this->budgeted($this->plan(self::WORK . "  - {name: log, always: true, type: command, command: [echo, done]}\n"), 100);

        self::assertCount(10, $this->prompts());
        self::assertSame('completed', self::statuses($result)['log']);
        self::assertStringNotContainsString('kept', implode("\n", $result->announcements));
    }

    /** What an ordinary stage left of the budget is there for the closing ones as well. */
    public function testAClosingStageMayUseWhatIsLeft(): void
    {
        $result = $this->budgeted($this->plan("  - {name: work, prompt: work}\n  - {name: say, always: true, type: map, from: {context: rows}, steps: [{name: s, prompt: 'say {{item}}'}]}\n"), 100);

        self::assertCount(10, $this->prompts());
        self::assertSame(100, $result->totalTokens);
    }

    public function testWithoutABudgetNothingIsKeptAndNothingSaid(): void
    {
        $result = $this->budgeted("config: {finalTokens: 10}\n" . $this->plan(self::WORK . self::TWO_CLOSING), null);

        self::assertSame('completed', $result->status->value);
        self::assertCount(41, $this->prompts());
        self::assertSame([], $result->announcements);
    }

    public function testACostCeilingKeepsAFifth(): void
    {
        $plan = fn (string $config): \SugarCraft\Code\Workflows\Workflow => $this->plans()->fromYamlString("config: {maxCost: 5{$config}}\n" . $this->plan(self::TWO_CLOSING), 'plan');

        self::assertSame(1.0, ClosingStages::costKept($plan(''), 5.0));
        self::assertSame(1.0, ClosingStages::costKept($plan(', finalTokens: 7'), 5.0));
        self::assertSame(0.0, ClosingStages::costKept($plan(', finalTokens: 0'), 5.0));
        self::assertSame(ClosingStages::TOKENS, ClosingStages::tokensKept($plan(''), 9_000_000));
    }

    /** The number is judged against the call's budget too. */
    public function testTheLintSaysWhenMoreThanHalfIsAskedFor(): void
    {
        $plan = $this->plans()->fromYamlString("config: {maxTokens: 1000, finalTokens: 400}\n" . $this->plan(self::TWO_CLOSING), 'plan');

        self::assertSame([], PlanEndingLint::findings($plan));
        self::assertSame([], PlanEndingLint::findings($plan, 5000));
        self::assertStringContainsString('more than half of the 600 tokens', PlanEndingLint::findings($plan, 600)[0]['message']);
    }
}
