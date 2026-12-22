<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Tui\Components;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Message;
use SugarCraft\Code\Tui\Components\TranscriptScan;

/** One walk per transcript answers whether it holds a row, and a changed transcript is walked again. */
final class TranscriptScanTest extends TestCase
{
    public function testItAnswersForTheTranscriptItIsGiven(): void
    {
        $asked = [];
        $scan = TranscriptScan::new(static function (Message $message) use (&$asked): bool {
            $asked[] = $message->content;

            return $message->content === 'here';
        });
        $without = [Message::user('a'), Message::user('b')];
        $with = [Message::user('a'), Message::user('here'), Message::user('c')];

        self::assertFalse($scan->holds([]));
        self::assertFalse($scan->holds($without));
        self::assertTrue($scan->holds($with));
        self::assertSame(['b', 'a', 'c', 'here'], $asked, 'newest first, and no further than the first found');

        self::assertFalse($scan->holds($without));
        self::assertTrue($scan->holds($with));
        self::assertCount(4, $asked, 'the same rows are not looked at again');

        self::assertTrue($scan->holds([...$without, Message::user('here')]), 'a row more is another transcript');
        self::assertCount(5, $asked);
    }

    public function testItKeepsAFewTranscriptsNotAll(): void
    {
        $walks = 0;
        TranscriptScan::observeWalksForTesting(static function () use (&$walks): void {
            ++$walks;
        });
        try {
            $scan = TranscriptScan::new(static fn (Message $message): bool => false);
            $transcripts = array_map(static fn (int $i): array => [Message::user("session {$i}")], range(1, 5));
            foreach ([...$transcripts, $transcripts[4]] as $history) {
                $scan->holds($history);
            }
            self::assertSame(5, $walks);
            $scan->holds($transcripts[0]);
            self::assertSame(6, $walks, 'the oldest was let go');
        } finally {
            TranscriptScan::observeWalksForTesting(null);
        }
    }
}
