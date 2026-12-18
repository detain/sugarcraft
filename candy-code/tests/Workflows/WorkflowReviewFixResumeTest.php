<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Workflows;

use PHPUnit\Framework\TestCase;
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
