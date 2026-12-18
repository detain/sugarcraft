<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Workflows;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Tests\Workflows\Support\ReviewFixHarness;
use SugarCraft\Code\Workflows\Tasks;
use SugarCraft\Code\Workflows\WorkflowBuilder;
use SugarCraft\Code\Workflows\WorkflowStatus;

/**
 * `type: review-fix` as a map step: one loop per item, each converging at
 * its own pace, a loop that ends unclean dropping only its item.
 */
final class WorkflowReviewFixMapTest extends TestCase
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

    public function testItemsConvergeAtTheirOwnRoundAndLaterStepsReadTheVerdict(): void
    {
        // Item a is clean at once; item b needs two fixes.
        $this->h->rules = [
            'review a' => static fn (): string => ReviewFixHarness::verdict([]),
            'review b' => ReviewFixHarness::sequence(ReviewFixHarness::verdict([['major', 'b1']]), ReviewFixHarness::verdict([['major', 'b2']]), ReviewFixHarness::verdict([])),
            'impl' => static fn (): string => '{"landed":true}',
        ];

        $result = $this->runPlan(self::plan());

        self::assertSame(WorkflowStatus::Completed, $result->status, (string) $result->firstFailure()?->error);
        self::assertSame(['impl a', 'review a r1', 'report a clean=true rounds=1'], $this->forItem('a'));
        self::assertSame(['impl b', 'review b r1', 'fix b', 'review b r2', 'fix b', 'review b r3', 'report b clean=true rounds=3'], $this->forItem('b'));
        $items = json_decode((string) $result->stageResults[0]->output, true)['items'];
        self::assertSame(['completed', 'completed'], array_column($items, 'status'));
        self::assertSame('clean', $items[1]['steps']['review']['data']['verdict'], 'the step row carries the loop\'s document as its data');
        self::assertSame(3, $items[1]['steps']['review']['data']['rounds']);
    }

    public function testAnUncleanItemIsACasualtyUnderMinSuccess(): void
    {
        $this->h->rules = [
            'review a' => static fn (): string => ReviewFixHarness::verdict([]),
            'review b' => static fn (): string => ReviewFixHarness::verdict([['critical', 'b1']]),
            'impl' => static fn (): string => '{"landed":true}',
        ];

        $result = $this->runPlan(self::plan(minSuccess: "    minSuccess: 1\n", max: 2));

        self::assertSame(WorkflowStatus::Completed, $result->status, (string) $result->firstFailure()?->error);
        $items = json_decode((string) $result->stageResults[0]->output, true)['items'];
        self::assertSame(['completed', 'failed'], array_column($items, 'status'));
        self::assertStringContainsString("review-fix 'review' ended exhausted after 2 rounds", $items[1]['error']);
        self::assertSame('exhausted', json_decode((string) $items[1]['steps']['review']['output'], true)['verdict']);
        self::assertSame('["drive_2"]', $result->context['drive.failed'], 'an unkeyed item is listed by its position');
        self::assertNotContains('report b clean=false rounds=2', $this->h->prompts, 'a failed loop drops its item before the later steps');
    }

    public function testAStepWhenSkipsTheLoop(): void
    {
        $this->h->rules = [
            'impl a' => static fn (): string => '{"landed":false}',
            'impl b' => static fn (): string => '{"landed":true}',
            'review' => static fn (): string => ReviewFixHarness::verdict([]),
        ];

        $result = $this->runPlan(self::plan(report: false));

        self::assertSame(WorkflowStatus::Completed, $result->status, (string) $result->firstFailure()?->error);
        self::assertSame(['impl a'], $this->forItem('a'), 'impl did not land, so the review loop is skipped');
        self::assertSame(['impl b', 'review b r1'], $this->forItem('b'));
    }

    public function testTheBuilderSpellsTheSameStep(): void
    {
        $this->h->rules = [
            'review' => ReviewFixHarness::sequence(ReviewFixHarness::verdict([['major', 'x']]), ReviewFixHarness::verdict([])),
        ];
        $this->h->registry->register((new WorkflowBuilder())->name('built')->map(
            'drive',
            ['context' => 'xs'],
            [WorkflowBuilder::mapReviewFix(
                'review',
                [Tasks::agent('r')->name('r')->prompt('review {{item}} r{{round}}')->tools(['Read'])],
                Tasks::agent('f')->name('fix')->prompt('fix {{item}}'),
                max: 3,
            )],
        )->build());

        $result = $this->h->engine()->run('built', ['xs' => ['a']]);

        self::assertSame(WorkflowStatus::Completed, $result->status, (string) $result->firstFailure()?->error);
        self::assertSame(['review a r1', 'fix a', 'review a r2'], $this->h->prompts);
    }

    private function runPlan(string $yaml): \SugarCraft\Code\Workflows\WorkflowResult
    {
        $workflow = $this->h->registry->fromYamlString($yaml);
        $this->h->registry->register($workflow);

        return $this->h->engine()->run($workflow->name, ['xs' => ['a', 'b']]);
    }

    /** @return list<string> the prompts dispatched for one item, in order */
    private function forItem(string $item): array
    {
        return array_values(array_filter($this->h->prompts, static fn (string $p): bool => preg_match('/^\w+ ' . $item . '\b/', $p) === 1));
    }

    private static function plan(string $minSuccess = '', int $max = 5, bool $report = true): string
    {
        return "name: rfmap\nstages:\n"
            . "  - name: drive\n    type: map\n    from: {context: xs}\n{$minSuccess}    steps:\n"
            . "      - {name: impl, prompt: 'impl {{item}}', outputSchema: {type: object}}\n"
            . "      - name: review\n        type: review-fix\n        max: {$max}\n"
            . "        when: {step: impl, pointer: /landed, equals: 'true'}\n"
            . "        reviewers:\n          - {name: r, prompt: 'review {{item}} r{{round}}', tools: [Read]}\n"
            . "        fixer: {name: fix, prompt: 'fix {{item}}'}\n"
            . ($report ? "      - {name: report, prompt: 'report {{item}} clean={{review.clean}} rounds={{review.rounds}}'}\n" : '');
    }
}
