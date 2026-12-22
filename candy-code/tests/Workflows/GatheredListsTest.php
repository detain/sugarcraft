<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Workflows;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Agents\AgentStatus;
use SugarCraft\Code\Tests\Workflows\Support\DrivesPlansTrait;
use SugarCraft\Code\Workflows\AnswerShapes;
use SugarCraft\Code\Workflows\PointerSpread;
use SugarCraft\Code\Workflows\TaskBuilder;
use SugarCraft\Code\Workflows\WorkflowBuilder;
use SugarCraft\Code\Workflows\WorkflowLoadException;

/**
 * One list out of many answers: `*` in `from.pointer` and
 * `loop.accumulate.pointer`, and `from.batch`, several entries for one agent.
 */
final class GatheredListsTest extends TestCase
{
    use DrivesPlansTrait;

    private const SCHEMA = 'outputSchema: {type: object, properties: {findings: {type: array, items: {type: object, properties: {id: {type: string}}}}}}';
    private const SCAN = "  - {name: scan, type: map, from: {context: files}, minSuccess: 1, steps: [{name: look, prompt: 'look {{item}}', " . self::SCHEMA . "}, {name: note, prompt: 'note {{prevResult}}'}]}\n";
    private const FIX = "  - {name: fix, type: parallel, from: {stage: scan, pointer: /items/*/steps/look/data/findings, key: /id}, prompt: 'fix {{item.id}}'}\n";

    /** @param list<string> $ids */
    private static function found(array $ids): string
    {
        return (string) json_encode(['findings' => array_map(static fn (string $id): array => ['id' => $id], $ids)]);
    }

    public function testTheFindingsOfAllItemsBecomeTheItemsOfTheNextStage(): void
    {
        $this->answers = ['look a' => self::found(['1', '2']), 'look b' => self::found(['2', '3', '4'])];

        $result = $this->runPlan($this->plan(self::SCAN . self::FIX), ['files' => ['a', 'b']]);

        self::assertSame('completed', $result->status->value, (string) $result->firstFailure()?->error);
        self::assertSame(['fix 1', 'fix 2', 'fix 3', 'fix 4'], array_values(preg_grep('/^fix/', $this->prompts()) ?: []));
    }

    /** A failed item has no answer to gather, which is no fault of the pointer. */
    public function testAFailedItemAddsNothing(): void
    {
        $this->answers = ['look a' => AgentStatus::Failed, 'look b' => self::found(['3'])];

        $result = $this->runPlan($this->plan(self::SCAN . self::FIX), ['files' => ['a', 'b']]);

        self::assertSame(['scan' => 'completed', 'fix' => 'completed'], self::statuses($result));
        self::assertSame(['fix 3'], array_values(preg_grep('/^fix/', $this->prompts()) ?: []));
        self::assertStringNotContainsString('entries have nothing at', implode("\n", $result->announcements));
    }

    public function testNoItemsAndNoFindingsAreEmptyLists(): void
    {
        foreach ([[], ['a']] as $files) {
            $this->answers = ['look' => self::found([])];
            $result = $this->runPlan($this->plan(self::SCAN . self::FIX), ['files' => $files]);
            self::assertSame('completed', self::statuses($result)['fix'], json_encode($files) . $result->firstFailure()?->error);
        }
        self::assertSame([], preg_grep('/^fix/', $this->prompts()));
    }

    public function testAPointerThatReachesNothingFailsTheStage(): void
    {
        $this->answers = ['look' => self::found(['1'])];

        $result = $this->runPlan($this->plan(self::SCAN . str_replace('data/findings', 'data/finding', self::FIX)), ['files' => ['a', 'b']]);

        self::assertSame('failed', $result->status->value);
        self::assertStringContainsString('nothing in any of the 2 entries it looked in', (string) $result->firstFailure()?->error);
    }

    /** A parallel stage has no answer of its own, so a pointer into it reads the list of its agents' answers. */
    public function testTheAnswersOfAParallelStageAreOneList(): void
    {
        $this->answers = ['one' => self::found(['1', '2']), 'two' => self::found(['2', '3'])];
        $review = '  - {name: scan, type: parallel, agents: [{name: r1, prompt: one, ' . self::SCHEMA . '}, {name: r2, prompt: two, ' . self::SCHEMA . "}]}\n";
        $fix = str_replace('/items/*/steps/look/data/findings', '/*/findings', self::FIX);

        $result = $this->runPlan($this->plan($review . $fix));

        self::assertSame('completed', $result->status->value, (string) $result->firstFailure()?->error);
        self::assertSame(['fix 1', 'fix 2', 'fix 3'], array_values(preg_grep('/^fix/', $this->prompts()) ?: []));
    }

    /** The answers are there again for a run that was killed after they were given. */
    public function testAKilledRunGathersTheAnswersItHad(): void
    {
        $this->answers = ['one' => self::found(['1', '2']), 'two' => self::found(['3'])];
        $review = '  - {name: scan, type: parallel, agents: [{name: r1, prompt: one, ' . self::SCHEMA . '}, {name: r2, prompt: two, ' . self::SCHEMA . "}]}\n";
        $yaml = $this->plan($review . str_replace('/items/*/steps/look/data/findings', '/*/findings', self::FIX));

        $run = $this->killedAt($yaml, 'run fix 2');
        $result = $this->resumePlan($run, $yaml);

        self::assertSame('completed', $result->status->value, (string) $result->firstFailure()?->error);
        self::assertSame(['one' => 1, 'two' => 1, 'fix 1' => 1, 'fix 2' => 2, 'fix 3' => 1], array_count_values($this->prompts()));
    }

    public function testBatchesHandSeveralEntriesToOneAgent(): void
    {
        $yaml = $this->plan("  - {name: fix, type: parallel, from: {context: rows, key: /id, batch: 3}, prompt: 'fix {{item}} at {{index}}'}\n");
        $rows = array_map(static fn (int $n): array => ['id' => (string) $n], [1, 2, 2, 3, 4, 5, 6, 7]);

        $result = $this->runPlan($yaml, ['rows' => $rows]);

        self::assertSame('completed', $result->status->value, (string) $result->firstFailure()?->error);
        self::assertSame([
            'fix [{"id":"1"},{"id":"2"},{"id":"3"}] at 0',
            'fix [{"id":"4"},{"id":"5"},{"id":"6"}] at 1',
            'fix [{"id":"7"}] at 2',
        ], $this->prompts());
    }

    /** `max:` counts entries, and what it drops is named as without batches. */
    public function testMaxCountsEntries(): void
    {
        $yaml = $this->plan("  - {name: fix, type: map, from: {context: rows, max: 3, batch: 2}, steps: [{name: do, prompt: 'fix {{item}}'}]}\n");

        $result = $this->runPlan($yaml, ['rows' => ['a', 'b', 'c', 'd']]);

        self::assertSame(['fix ["a","b"]', 'fix ["c"]'], $this->prompts());
        $document = json_decode((string) self::outputOf($result, 'fix'), true);
        self::assertSame([4, ['d']], [$document['matched'], $document['dropped']]);
    }

    public function testFilesComeInBatches(): void
    {
        foreach (['a', 'b', 'c'] as $name) {
            touch("{$this->root}/{$name}.txt");
        }

        $result = $this->runPlan($this->plan("  - {name: read, type: parallel, from: {glob: '*.txt', batch: 2}, prompt: 'read {{item}}'}\n"));

        self::assertSame('completed', $result->status->value, (string) $result->firstFailure()?->error);
        self::assertSame(['read ["a.txt","b.txt"]', 'read ["c.txt"]'], $this->prompts());
    }

    /** @return iterable<string, array{0: string}> */
    public static function fanOuts(): iterable
    {
        yield 'parallel' => ["type: parallel, from: {context: rows, batch: 2}, prompt: 'fix {{item}}'"];
        yield 'map' => ["type: map, from: {context: rows, batch: 2}, steps: [{name: do, prompt: 'fix {{item}}'}]"];
    }

    #[DataProvider('fanOuts')]
    public function testAKilledRunKeepsItsBatches(string $stage): void
    {
        $yaml = $this->plan("  - {name: fix, {$stage}}\n");
        $rows = ['rows' => ['a', 'b', 'c', 'd', 'e']];

        $run = $this->killedAt($yaml, 'run fix ["c","d"]', 1, $rows);
        $result = $this->resumePlan($run, $yaml);

        self::assertSame('completed', $result->status->value, (string) $result->firstFailure()?->error);
        self::assertSame(['fix ["a","b"]' => 1, 'fix ["c","d"]' => 2, 'fix ["e"]' => 1], array_count_values($this->prompts()));
    }

    /** Finished entries are not done again, and none is lost, when the plan takes them otherwise. */
    #[DataProvider('fanOuts')]
    public function testAResumeWithAnotherBatchTakesTheListAnew(string $stage): void
    {
        $yaml = $this->plan("  - {name: fix, {$stage}}\n");
        $run = $this->killedAt($yaml, 'run fix ["c","d"]', 1, ['rows' => ['a', 'b', 'c', 'd', 'e']]);
        unlink($this->root . '/prompts');

        $result = $this->resumePlan($run, str_replace('batch: 2', 'batch: 4', $yaml));

        self::assertSame('completed', $result->status->value, (string) $result->firstFailure()?->error);
        self::assertSame(['fix ["a","b","c","d"]', 'fix ["e"]'], $this->prompts());
    }

    /** Each round adds what its items' answers hold, whichever step gave it. */
    public function testALoopedMapGathersTheAnswersOfItsItems(): void
    {
        $round = 0;
        $this->answers = [
            'look a' => static function () use (&$round): string {
                return self::found(++$round === 1 ? ['1', '2'] : ['1']);
            },
            'look b' => self::found(['2', '3']),
        ];
        $yaml = $this->plan(
            str_replace(['minSuccess: 1', "'look {{item}}'"], ['loop: {max: 5, until: {dry: 1}, accumulate: {pointer: /findings, key: /id}}', "'look {{item}} seen {{seen}}'"], self::SCAN)
            . str_replace('/items/*/steps/look/data/findings', '/items', self::FIX),
        );
        self::assertSame([], $this->lint($yaml, ['files' => ['a', 'b']]));

        $result = $this->runPlan($yaml, ['files' => ['a', 'b']]);

        self::assertSame('completed', $result->status->value, (string) $result->firstFailure()?->error);
        self::assertSame(['fix 1', 'fix 2', 'fix 3'], array_values(preg_grep('/^fix/', $this->prompts()) ?: []));
        self::assertSame(['1', '2', '3'], json_decode((string) self::outputOf($result, 'scan'), true)['keys']);
        self::assertSame(2, $round);
    }

    /** An item without the list is not passed over in silence. */
    public function testAnItemWithoutTheListIsAnnounced(): void
    {
        $this->answers = ['look a' => self::found(['1']), 'look b' => '{}'];
        $scan = str_replace('minSuccess: 1', 'loop: {max: 1, until: {dry: 1}, accumulate: {pointer: /findings, key: /id}}', self::SCAN);

        $result = $this->runPlan($this->plan($scan), ['files' => ['a', 'b']]);

        self::assertSame(['1'], json_decode((string) self::outputOf($result, 'scan'), true)['keys']);
        self::assertContains("Stage 'scan': 1 of 2 entries have nothing at \"/findings\" and add no item", $result->announcements);
    }

    /** What worked before: a pointer into the map's own document. */
    public function testALoopedMapCanStillGatherItsItems(): void
    {
        $result = $this->runPlan($this->plan("  - {name: scan, type: map, from: {context: files}, loop: {max: 2, until: {dry: 1}, accumulate: {pointer: /items, key: /key}}, steps: [{name: look, prompt: look}]}\n"), ['files' => ['a']]);

        self::assertStringContainsString('no string, number or bool key at "/key"', (string) $result->firstFailure()?->error);
    }

    public function testALoopedMapWithoutSuchAListFails(): void
    {
        $result = $this->runPlan($this->plan("  - {name: scan, type: map, from: {context: files}, loop: {max: 2, until: {dry: 1}, accumulate: {pointer: /findings}}, steps: [{name: look, prompt: look}]}\n"), ['files' => ['a', 'b']]);

        self::assertStringContainsString('none of the 2 completed items of stage \'scan\' has an array at "/findings"', (string) $result->firstFailure()?->error);
    }

    /** @return iterable<string, array{0: mixed, 1: string, 2: array{0: bool, 1: mixed, 2: int}}> */
    public static function walks(): iterable
    {
        yield 'lists are joined' => [[['a' => [1, 2]], ['a' => [3]]], '/*/a', [true, [1, 2, 3], 0]];
        yield 'leaves are listed' => [[['a' => 1], ['a' => 2]], '/*/a', [true, [1, 2], 0]];
        yield 'only one level is joined' => [[['a' => [[1], [2]]]], '/*/a', [true, [[1], [2]], 0]];
        yield 'a member of an object each' => [['x' => ['a' => [1]], 'y' => ['a' => [2]]], '/*/a', [true, [1, 2], 0]];
        yield 'two stars' => [[['a' => [['b' => [1]], ['b' => [2]]]]], '/*/a/*/b', [true, [1, 2], 0]];
        yield 'one without' => [[['a' => [1]], []], '/*/a', [true, [1], 1]];
        yield 'all without' => [[[], []], '/*/a', [false, [], 2]];
        yield 'a failed one without' => [[['status' => 'failed']], '/*/a', [true, [], 0]];
        yield 'a skipped step' => [[['steps' => ['s' => ['status' => 'skipped']]]], '/*/steps/s/data', [true, [], 0]];
        yield 'nothing to walk' => [[], '/*/a', [true, [], 0]];
        yield 'nothing where the star is' => [['x' => 1], '/y/*/a', [false, [], 0]];
        yield 'a member called star' => [['*' => ['a' => 5]], '/*/a', [true, 5, 0]];
        yield 'no star' => [['x' => [1]], '/x', [true, [1], 0]];
    }

    /** @param array{0: bool, 1: mixed, 2: int} $expected */
    #[DataProvider('walks')]
    public function testTheWalk(mixed $document, string $pointer, array $expected): void
    {
        $hit = PointerSpread::resolve($document, $pointer);

        self::assertSame($expected, [$hit['found'], $hit['value'], $hit['missing']]);
    }

    /** What the lint takes a map's document for is what a map leaves. */
    public function testTheShapeOfAMapIsTheDocumentItLeaves(): void
    {
        $this->answers = ['look a' => self::found(['1']), 'look b' => AgentStatus::Failed];
        $yaml = $this->plan(self::SCAN);
        $document = json_decode((string) self::outputOf($this->runPlan($yaml, ['files' => ['a', 'b']]), 'scan'), true);

        $shape = AnswerShapes::of($this->plans()->fromYamlString($yaml, 'plan')->stages[0])[0]['properties'];

        self::assertSame([], array_diff_key($document, $shape));
        foreach ($document['items'] as $item) {
            self::assertSame([], array_diff_key($item, $shape['items']['items']['properties']));
            foreach ($item['steps'] as $name => $step) {
                self::assertSame([], array_diff_key($step, $shape['items']['items']['properties']['steps']['properties'][$name]['properties']));
            }
        }
    }

    /** @return iterable<string, array{0: string, 1: string}> */
    public static function refusals(): iterable
    {
        yield 'none' => ['{context: rows, batch: 0}', '"batch" must be at least 1, got 0'];
        yield 'words' => ['{context: rows, batch: some}', '"batch" must be a whole number, got string'];
        yield 'a board' => ['{queue: board.tsv, batch: 2}', 'from "batch" does not apply to a "queue" source'];
        yield 'another name' => ['{context: rows, batchSize: 2}', '(did you mean "batch"?)'];
    }

    #[DataProvider('refusals')]
    public function testWhatBatchRefuses(string $from, string $says): void
    {
        $this->expectException(WorkflowLoadException::class);
        $this->expectExceptionMessage($says);

        $this->plans()->fromYamlString($this->plan("  - {name: fix, type: map, from: {$from}, steps: [{name: do, prompt: 'fix {{item}}'}]}\n"), 'plan');
    }

    public function testTheBuilderTakesABatch(): void
    {
        $stages = (new WorkflowBuilder('b'))->parallel('fix', [(new TaskBuilder('coder'))->prompt('fix {{item}}')], from: ['context' => 'rows', 'batch' => 4])->build()->stages;

        self::assertSame(4, $stages[0]['from']['batch']);
        $this->expectExceptionMessage('from "batch" must be a whole number of at least 1');
        (new WorkflowBuilder('b'))->parallel('fix', [(new TaskBuilder('coder'))->prompt('fix')], from: ['context' => 'rows', 'batch' => 0]);
    }
}
