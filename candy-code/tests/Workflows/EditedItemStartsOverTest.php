<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Workflows;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Agents\AgentStatus;
use SugarCraft\Code\Tests\Workflows\Support\DrivesPlansTrait;
use SugarCraft\Code\Workflows\WorkflowResult;
use SugarCraft\Code\Workflows\WorkflowStatus;

/** An item the run had stopped inside, and that was changed since, starts over, and the run says so. */
final class EditedItemStartsOverTest extends TestCase
{
    use DrivesPlansTrait;

    private const STARTED_OVER = 'started over: the item was changed after the run had stopped in it; done for the old one: work';

    private const BEFORE = [['id' => 'a', 'n' => 1], ['id' => 'b', 'n' => 1], ['id' => 'c', 'n' => 1]];

    private static function map(string $from): string
    {
        return "  - {name: each, type: map, from: {{$from}}, steps: [{name: work, prompt: 'work {{item.id}} {{item.n}}'}, {name: check, prompt: 'check {{item.id}} {{item.n}}'}]}\n";
    }

    /** @return iterable<string, array{string, list<array<string, mixed>>, ?string, list<?string>, list<string>}> the source, the new list, what is announced, the notes of the rows, what is asked */
    public static function edits(): iterable
    {
        $said = static fn (string $item): string => "Stage 'each': 1 unfinished item was changed since the run stopped and starts over; the steps done before run again: {$item} (work)";
        $edited = [self::BEFORE[0], ['id' => 'b', 'n' => 2], self::BEFORE[2]];
        $rest = ['work c 1', 'check c 1'];
        yield 'known by its key' => ['context: xs, key: /id', $edited, $said('b'), [null, self::STARTED_OVER, null], ['work b 2', 'check b 2', ...$rest]];
        yield 'known by its place' => ['context: xs', $edited, $said('each_2'), [null, self::STARTED_OVER, null], ['work b 2', 'check b 2', ...$rest]];
        yield 'moved, and known by its key' => ['context: xs, key: /id', [$edited[1], $edited[0], $edited[2]], $said('b'), [self::STARTED_OVER, null, null], ['work b 2', 'check b 2', ...$rest]];
        yield 'not changed' => ['context: xs, key: /id', self::BEFORE, null, [null, null, null], ['check b 1', ...$rest]];
        yield 'moved only' => ['context: xs', [self::BEFORE[1], self::BEFORE[0], self::BEFORE[2]], null, [null, null, null], ['check b 1', ...$rest]];
        yield 'one that had done nothing' => ['context: xs, key: /id', [self::BEFORE[0], self::BEFORE[1], ['id' => 'c', 'n' => 2]], null, [null, null, null], ['check b 1', 'work c 2', 'check c 2']];
        yield 'gone from the list' => ['context: xs, key: /id', [self::BEFORE[0], self::BEFORE[2]], null, [null, null], $rest];
    }

    /**
     * @dataProvider edits
     * @param list<array<string, mixed>> $list
     * @param list<?string> $notes
     * @param list<string> $asked
     */
    public function testItIsAnnouncedAndNotedOnItsRow(string $from, array $list, ?string $said, array $notes, array $asked): void
    {
        $runId = $this->killedAt($this->plan(self::map($from)), 'run check b 1', context: ['xs' => self::BEFORE]);
        unlink($this->root . '/prompts');

        $resumed = $this->resumePlan($runId, context: ['xs' => $list]);

        self::assertSame(WorkflowStatus::Completed, $resumed->status, (string) $resumed->firstFailure()?->error);
        self::assertSame($asked, $this->prompts());
        self::assertSame($said === null ? [] : [$said], $resumed->announcements);
        self::assertSame($notes, self::notes($resumed));
    }

    /** Stopped again, it goes on where it was, and its row still says that it is not the first try. */
    public function testTheNoteIsKeptWhenTheItemIsStoppedAgain(): void
    {
        $this->answers = ['check b' => AgentStatus::Failed];
        $failed = $this->runPlan($this->plan(self::map('context: xs, key: /id')), ['xs' => self::BEFORE]);
        $new = [self::BEFORE[0], ['id' => 'b', 'n' => 2], self::BEFORE[2]];
        self::assertSame(WorkflowStatus::Failed, $this->resumePlan($failed->workflowId, context: ['xs' => $new])->status);
        unlink($this->root . '/prompts');

        $this->answers = [];
        $resumed = $this->resumePlan($failed->workflowId);

        self::assertSame(['check b 2'], $this->prompts());
        self::assertSame([], $resumed->announcements, 'nothing was changed this time');
        self::assertSame([null, self::STARTED_OVER, null], self::notes($resumed));
    }

    /** @return list<?string> */
    private static function notes(WorkflowResult $result): array
    {
        return array_map(static fn (array $row): ?string => $row['note'] ?? null, json_decode((string) self::outputOf($result, 'each'), true)['items']);
    }
}
