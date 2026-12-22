<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Agents\Live;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Agents\Live\AgentTranscriptTail;
use SugarCraft\Code\Agents\Live\RunTranscript;
use SugarCraft\Code\Agents\Live\SubAgentTranscriptLog;
use SugarCraft\Code\Agents\Live\TranscriptRows;
use SugarCraft\Code\Message;

/** A run's log projected one item at a time gives the rows all of it at once gives, and keeps them. */
final class TranscriptRowsTest extends TestCase
{
    public function testHoweverTheItemsAreBatchedTheRowsAreTheSame(): void
    {
        $items = self::items();
        $whole = AgentTranscriptTail::messages($items);

        foreach ([1, 2, 3, 5, 7] as $size) {
            $rows = TranscriptRows::none();
            foreach (array_chunk($items, $size) as $batch) {
                $rows = $rows->with($batch);
            }
            $this->assertSame(self::shape($whole), self::shape($rows->rows()), "batches of {$size}");
        }
        $this->assertSame('I look first at the store', $whole[1]->reasoning, 'a thought that goes on after its prose stays one thought');
        $this->assertSame('One moment, please.', $whole[1]->content);
    }

    public function testARowThatDidNotChangeIsTheSameObject(): void
    {
        $rows = TranscriptRows::none()->with(\array_slice(self::items(), 0, 7));
        $before = $rows->rows();
        $this->assertNotNull($before[2]->pendingToolCallId, 'the call is still running');

        $after = $rows->with(\array_slice(self::items(), 7))->rows();

        $this->assertSame($before[0], $after[0]);
        $this->assertSame($before[1], $after[1]);
        $this->assertNotSame($before[2], $after[2], 'its result took the place of the running call');
        $this->assertNotSame([], $after[2]->toolResults);
        $this->assertNotNull($before[2]->pendingToolCallId, 'and the value it came from stands as it was');
    }

    public function testAThoughtNobodyTookYetIsTheLastRowAndStaysOneWhileNothingFollows(): void
    {
        $rows = TranscriptRows::none()->with([['t' => 'user', 'text' => 'go'], ['t' => 'thinking', 'text' => 'hm']]);

        $this->assertSame('hm', $rows->rows()[1]->reasoning);
        $this->assertSame($rows->rows()[1], $rows->rows()[1]);
        $answered = $rows->with([['t' => 'assistant', 'text' => 'Yes.']])->rows();
        $this->assertCount(2, $answered);
        $this->assertSame(['Yes.', 'hm'], [$answered[1]->content, $answered[1]->reasoning]);
    }

    public function testPastTheLimitTheOldestRowsGoAndTheFirstRowSaysWhereTheyAre(): void
    {
        $rows = TranscriptRows::none()->limitedTo(8, '~/logs/run.jsonl');
        for ($i = 1; $i <= 8; $i++) {
            $rows = $rows->with([['t' => 'user', 'text' => "row {$i}"]]);
        }
        $this->assertCount(8, $rows->rows());
        $this->assertSame(0, $rows->dropped());

        $rows = $rows->with([['t' => 'tool_call', 'callId' => 'c', 'tool' => 'Read', 'args' => []]]);
        $kept = $rows->rows();
        $this->assertSame(3, $rows->dropped(), 'a quarter goes at once, so not every new row moves all others');
        $this->assertStringContainsString('3', $kept[0]->content);
        $this->assertStringContainsString('~/logs/run.jsonl', $kept[0]->content);
        $this->assertSame('row 4', $kept[1]->content);

        $done = $rows->with([['t' => 'tool_result', 'callId' => 'c', 'tool' => 'Read', 'ok' => true, 'content' => 'text']])->rows();
        $this->assertCount(\count($kept), $done, 'the result still finds its call');
        $this->assertSame($kept[0], $done[0]);
    }

    public function testAMessageTheRunReadIsKnownByItsId(): void
    {
        $rows = TranscriptRows::none()->limitedTo(4, 'x')->with([['t' => 'inbox', 'text' => 'look at auth', 'msgId' => 'm1']]);
        for ($i = 0; $i < 9; $i++) {
            $rows = $rows->with([['t' => 'user', 'text' => "row {$i}"]]);
        }

        $this->assertTrue($rows->delivered('m1'), 'also once its row is gone');
        $this->assertFalse($rows->delivered('m2'));
    }

    public function testATranscriptThatStoodStillIsTheSameInstance(): void
    {
        $log = SubAgentTranscriptLog::forRun('rows-' . bin2hex(random_bytes(4)), 'run');
        try {
            $log->user('go');
            $open = RunTranscript::open($log->path());
            $this->assertSame($open, $open->refresh());
            $log->assistant('Done.');
            $next = $open->refresh();
            $this->assertSame(['go', 'Done.'], array_map(static fn (Message $row): string => $row->content, $next->rows()));
            $this->assertSame($open->rows()[0], $next->rows()[0]);
        } finally {
            @unlink($log->path());
            @rmdir(\dirname($log->path()));
        }
    }

    /** @return list<array<string, mixed>> */
    private static function items(): array
    {
        return [
            ['t' => 'user', 'text' => 'read the store', 'ts' => 10.5],
            ['t' => 'thinking', 'text' => 'I look first', 'ts' => 11],
            ['t' => 'assistant', 'text' => 'One mo', 'ts' => 12],
            ['t' => 'thinking', 'text' => ' at the store', 'cont' => true, 'ts' => 13],
            ['t' => 'assistant', 'text' => 'ment, ', 'cont' => true, 'ts' => 13],
            ['t' => 'assistant', 'text' => 'please.', 'cont' => true, 'ts' => 14],
            ['t' => 'tool_call', 'callId' => 'c1', 'tool' => 'Read', 'args' => ['path' => 'a.php'], 'ts' => 15],
            ['t' => 'thinking', 'text' => 'while it runs', 'ts' => 15],
            ['t' => 'tool_call', 'callId' => 'c2', 'tool' => 'Read', 'args' => ['path' => 'b.php'], 'ts' => 15],
            ['t' => 'tool_result', 'callId' => 'c1', 'tool' => 'Read', 'ok' => true, 'content' => '<?php', 'ts' => 16],
            ['t' => 'inbox', 'text' => 'look at auth too', 'msgId' => 'm1', 'ts' => 17],
            ['t' => 'tool_result', 'callId' => 'c2', 'tool' => 'Read', 'ok' => false, 'content' => 'no such file', 'ts' => 17],
            ['t' => 'tool_result', 'callId' => 'c9', 'tool' => 'Grep', 'ok' => true, 'content' => 'x', 'truncated' => true, 'ts' => 18],
            ['t' => 'thinking', 'text' => 'last', 'ts' => 19],
            ['t' => 'status', 'status' => 'finished', 'outcome' => 'failed', 'error' => 'time', 'ts' => 20],
        ];
    }

    /**
     * @param list<Message> $rows
     *
     * @return list<array<int, mixed>>
     */
    private static function shape(array $rows): array
    {
        return array_map(static fn (Message $row): array => [
            $row->role->name, $row->content, $row->reasoning, $row->pendingToolCallId, $row->uiOnly,
            array_map(static fn ($result): array => [$result->id, $result->name, $result->result, $result->error], $row->toolResults),
        ], $rows);
    }
}
