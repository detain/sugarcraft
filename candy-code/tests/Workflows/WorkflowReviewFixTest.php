<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Workflows;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Agents\AgentResult;
use SugarCraft\Code\Agents\AgentStatus;
use SugarCraft\Code\Tests\Workflows\Support\ReviewFixHarness;
use SugarCraft\Code\Workflows\WorkflowResult;
use SugarCraft\Code\Workflows\WorkflowStatus;

/**
 * `type: review-fix` as a top-level stage: reviewers in parallel, the judge,
 * the engine's own verdict, the fixer only on an unclean round, and every way
 * the loop ends.
 */
final class WorkflowReviewFixTest extends TestCase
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

    public function testACleanFirstRoundNeverRunsTheFixer(): void
    {
        $this->h->rules = ['review' => static fn (): string => ReviewFixHarness::verdict([['minor', 'm1']])];

        $result = $this->runPlan(self::plan());

        self::assertSame(WorkflowStatus::Completed, $result->status, (string) $result->firstFailure()?->error);
        self::assertSame(['review a r1', 'review b r1'], $this->h->prompts, 'both reviewers ran and no fixer did');
        $doc = self::document($result);
        self::assertSame('clean', $doc['verdict']);
        self::assertTrue($doc['clean']);
        self::assertSame(1, $doc['rounds']);
        self::assertSame([], $doc['findings']);
        self::assertSame(['m1'], array_column($doc['deferred'], 'id'), 'non-blocking findings are deferred, once however many reviewers raised them');
    }

    public function testCleanAtRoundThreeReviewsEveryFixAndCarriesHistoryAndLastFix(): void
    {
        $this->h->rules = [
            'review a' => ReviewFixHarness::sequence(ReviewFixHarness::verdict([['major', 'x']]), ReviewFixHarness::verdict([['critical', 'y']]), ReviewFixHarness::verdict([])),
            'review b' => static fn (): string => ReviewFixHarness::verdict([]),
            'fix' => ReviewFixHarness::sequence('fixed-1', 'fixed-2'),
        ];

        $result = $this->runPlan(self::plan(reviewerA: 'review a r{{round}} last={{lastFix}} hist={{history}}'));

        self::assertSame(WorkflowStatus::Completed, $result->status, (string) $result->firstFailure()?->error);
        $fixes = array_values(array_filter($this->h->prompts, static fn (string $p): bool => str_starts_with($p, 'fix')));
        self::assertCount(2, $fixes, 'two unclean rounds, two fixes, and the third review is clean');
        self::assertStringStartsWith('review a r1 last= hist=[]', $this->h->prompts[0]);
        $third = array_values(array_filter($this->h->prompts, static fn (string $p): bool => str_starts_with($p, 'review a r3')))[0];
        self::assertStringContainsString('last=fixed-2', $third);
        self::assertStringContainsString('"round":1,"counts":{"critical":0,"major":1,"minor":0,"nit":0},"findingIds":["x"],"fixStatus":"completed"', $third);
        self::assertStringContainsString('"findingIds":["y"]', $third);
        $doc = self::document($result);
        self::assertSame(['clean', 3], [$doc['verdict'], $doc['rounds']]);
        self::assertCount(3, $doc['history']);
        self::assertSame('completed', $doc['history'][0]['fix']['status']);
        self::assertArrayNotHasKey('fix', $doc['history'][2], 'a clean round runs no fix');
        self::assertArrayNotHasKey('round', $result->context, 'the loop tokens never leak into the run context');
        self::assertArrayNotHasKey('lastFix', $result->context);
    }

    public function testTheFixerGetsOnlyTheBlockingFindings(): void
    {
        $this->h->rules = [
            'review a' => ReviewFixHarness::sequence(ReviewFixHarness::verdict([['major', 'x'], ['nit', 'n']]), ReviewFixHarness::verdict([])),
            'review b' => static fn (): string => ReviewFixHarness::verdict([]),
        ];

        $this->runPlan(self::plan());

        $fix = array_values(array_filter($this->h->prompts, static fn (string $p): bool => str_starts_with($p, 'fix')))[0];
        $findings = json_decode(substr($fix, strlen('fix ')), true);
        self::assertSame(['x'], array_column($findings, 'id'));
        self::assertSame('a', $findings[0]['reviewer'], 'each finding names the reviewer that raised it');
    }

    public function testMaxCountsReviewsAndAnExhaustedLoopFailsTheStage(): void
    {
        $this->h->rules = ['review' => static fn (): string => ReviewFixHarness::verdict([['major', 'x']])];

        $result = $this->runPlan(self::plan(extra: "    max: 2\n"));

        self::assertSame(WorkflowStatus::Failed, $result->status);
        self::assertStringContainsString("review-fix 'loop' ended exhausted after 2 rounds with 1 blocking finding left", (string) $result->firstFailure()?->error);
        self::assertCount(1, array_filter($this->h->prompts, static fn (string $p): bool => str_starts_with($p, 'fix')), 'max 2 is two reviews and one fix');
        $doc = json_decode((string) $result->stageResults[0]->output, true);
        self::assertSame(['exhausted', false, 2], [$doc['verdict'], $doc['clean'], $doc['rounds']]);
        self::assertSame(['x'], array_column($doc['findings'], 'id'));
    }

    public function testOnExhaustedCompleteRecordsTheVerdictAndMovesOn(): void
    {
        $this->h->rules = ['review' => static fn (): string => ReviewFixHarness::verdict([['major', 'x']])];

        $result = $this->runPlan(self::plan(extra: "    max: 1\n    onExhausted: complete\n", after: "  - name: after\n    prompt: 'after clean={{loop.clean}} verdict={{loop.verdict}}'\n"));

        self::assertSame(WorkflowStatus::Completed, $result->status, (string) $result->firstFailure()?->error);
        self::assertSame('after clean=false verdict=exhausted', end($this->h->prompts), 'the loop\'s document is pointer-addressable downstream');
    }

    public function testTheSameBlockingFindingsRecurringStallTheLoop(): void
    {
        $this->h->rules = ['review' => static fn (): string => ReviewFixHarness::verdict([['major', 'x']])];

        $result = $this->runPlan(self::plan(extra: "    stall: 2\n"));

        self::assertSame(WorkflowStatus::Failed, $result->status);
        self::assertStringContainsString('ended stalled after 2 rounds', (string) $result->firstFailure()?->error);
        self::assertCount(1, array_filter($this->h->prompts, static fn (string $p): bool => str_starts_with($p, 'fix')));
    }

    public function testAJudgeRulesTheRound(): void
    {
        $this->h->rules = [
            'review' => static fn (): string => ReviewFixHarness::verdict([['major', 'x']]),
            'judge' => static fn (): string => ReviewFixHarness::verdict([['minor', 'x']], 'not blocking'),
        ];

        $result = $this->runPlan(self::plan(extra: "    judge: {name: adj, prompt: 'judge {{reviews}}', tools: []}\n"));

        self::assertSame(WorkflowStatus::Completed, $result->status, (string) $result->firstFailure()?->error);
        self::assertSame([], array_values(array_filter($this->h->prompts, static fn (string $p): bool => str_starts_with($p, 'fix'))), 'the judge downgraded the finding, so the round is clean');
        $judge = array_values(array_filter($this->h->prompts, static fn (string $p): bool => str_starts_with($p, 'judge')))[0];
        $reviews = json_decode(substr($judge, strlen('judge ')), true);
        self::assertSame(['a', 'b'], array_keys($reviews), '{{reviews}} maps reviewer name to verdict');
        self::assertSame('major', $reviews['a']['findings'][0]['severity']);
    }

    public function testTheEngineIgnoresAReviewersSelfClaimedApproval(): void
    {
        $approving = (string) json_encode(['approve' => true, 'findings' => [['severity' => 'critical', 'title' => 't', 'detail' => 'd']], 'summary' => 'LGTM']);
        $this->h->rules = ['review' => static fn (): string => $approving];

        $result = $this->runPlan(self::plan(extra: "    max: 1\n"));

        self::assertSame(WorkflowStatus::Failed, $result->status, 'a critical finding is not clean whatever the reviewer claims');
    }

    public function testAMalformedVerdictOrAFailedReviewerFailsTheLoop(): void
    {
        $this->h->rules = ['review a' => static fn (): string => 'looks fine to me', 'review b' => static fn (): string => ReviewFixHarness::verdict([])];
        $result = $this->runPlan(self::plan());
        self::assertSame(WorkflowStatus::Failed, $result->status);
        self::assertStringContainsString("reviewer 'a' answered no review verdict", (string) $result->firstFailure()?->error);

        $this->h->prompts = [];
        $this->h->rules = ['review a' => static fn (string $p): AgentResult => new AgentResult(agentId: 'x', status: AgentStatus::Failed, error: new \RuntimeException('provider down'))];
        $result = $this->runPlan(self::plan('second'));
        self::assertSame(WorkflowStatus::Failed, $result->status);
        self::assertStringContainsString("reviewer 'a' failed: provider down", (string) $result->firstFailure()?->error);
        self::assertSame([], array_values(array_filter($this->h->prompts, static fn (string $p): bool => str_starts_with($p, 'fix'))));
    }

    public function testAPerLoopTokenBudgetEndsTheLoop(): void
    {
        $this->h->tokensPerAgent = 40;
        $this->h->rules = ['review' => static fn (): string => ReviewFixHarness::verdict([['major', 'x']])];

        $result = $this->runPlan(self::plan(extra: "    budget: {tokens: 150}\n"));

        self::assertSame(WorkflowStatus::Failed, $result->status);
        self::assertStringContainsString('ended budget-item after 2 rounds', (string) $result->firstFailure()?->error, 'round 1 spends 120 (two reviews and a fix), round 2\'s reviews cross 150');
    }

    public function testTheRunsAgentCeilingStopsTheLoop(): void
    {
        $this->h->rules = ['review' => static fn (): string => ReviewFixHarness::verdict([['major', 'x']])];

        $result = $this->runPlan(self::plan(config: "config: {maxAgents: 4}\n"));

        self::assertSame(WorkflowStatus::Failed, $result->status);
        self::assertStringContainsString('agent ceiling reached (4)', (string) $result->firstFailure()?->error);
        self::assertCount(3, $this->h->prompts, 'two reviews and a fix; the next round\'s wave of two would cross the ceiling, so none of it starts');
    }

    public function testTheRunsTokenCeilingPausesTheRun(): void
    {
        $this->h->tokensPerAgent = 50;
        $this->h->rules = ['review' => static fn (): string => ReviewFixHarness::verdict([['major', 'x']])];

        $result = $this->runPlan(self::plan(config: "config: {maxTokens: 120}\n"));

        self::assertSame(WorkflowStatus::Paused, $result->status, 'a budget stop pauses, as for any dispatch');
    }

    public function testAnAnnouncementPerSettledRound(): void
    {
        $this->h->rules = [
            'review a' => ReviewFixHarness::sequence(ReviewFixHarness::verdict([['major', 'x']]), ReviewFixHarness::verdict([])),
            'review b' => static fn (): string => ReviewFixHarness::verdict([]),
        ];

        $this->runPlan(self::plan());

        $rounds = array_values(array_filter($this->announced, static fn (array $a): bool => ($a[1]['kind'] ?? null) === 'review-round'));
        self::assertSame(
            ['loop review round 1: 0 critical, 1 major, 0 minor, 0 nit → fixing', 'loop review round 2: 0 critical, 0 major, 0 minor, 0 nit → clean'],
            array_column($rounds, 0),
        );
        self::assertSame('loop', $rounds[0][1]['stage']);
    }

    /** @var list<array{0: string, 1: array<string, mixed>}> every announcement with its meta */
    private array $announced = [];

    private function runPlan(string $yaml): WorkflowResult
    {
        $workflow = $this->h->registry->fromYamlString($yaml);
        $this->h->registry->register($workflow);
        $engine = $this->h->engine();
        $engine->setAnnouncementSink(function (string $line, array $meta): void {
            $this->announced[] = [$line, $meta];
        });

        return $engine->run($workflow->name);
    }

    private static function plan(string $name = 'rf', string $reviewerA = 'review a r{{round}}', string $extra = '', string $after = '', string $config = ''): string
    {
        return "name: {$name}\n{$config}stages:\n"
            . "  - name: loop\n"
            . "    type: review-fix\n"
            . "    reviewers:\n"
            . "      - {name: a, prompt: '{$reviewerA}', tools: [Read]}\n"
            . "      - {name: b, prompt: 'review b r{{round}}', tools: [Read]}\n"
            . "    fixer: {name: fix, prompt: 'fix {{findings}}'}\n"
            . $extra
            . $after;
    }

    /** @return array<string, mixed> */
    private static function document(WorkflowResult $result): array
    {
        return json_decode((string) $result->stageResults[0]->output, true, 512, JSON_THROW_ON_ERROR);
    }
}
