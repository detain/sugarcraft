<?php

declare(strict_types=1);

namespace CandyCode\Bundles\MsTeams\Tests\MsTeams;

use CandyCode\Bundles\MsTeams\MsTeams\GraphThread;
use PHPUnit\Framework\TestCase;

final class GraphThreadTest extends TestCase
{
    public function testTheRootMessageIdIsTakenFromTheConversationId(): void
    {
        self::assertSame('1700000000000', GraphThread::rootId('19:abc@thread.tacv2;messageid=1700000000000'));
        self::assertSame('', GraphThread::rootId('19:abc@thread.tacv2'), 'a top-level conversation names no root');
    }

    public function testTheRepliesUrlEncodesItsIdsAndAsksForFiftyReplies(): void
    {
        $url = GraphThread::repliesUrl('19:team@thread.tacv2', '19:chan@thread.tacv2', '1700000000000');

        self::assertSame(
            'https://graph.microsoft.com/v1.0/teams/19%3Ateam%40thread.tacv2/channels/19%3Achan%40thread.tacv2/messages/1700000000000/replies?$top=50',
            $url,
        );
    }

    public function testRepliesComeBackOldestFirstWithTheCurrentMessageLeftOut(): void
    {
        $collection = ['value' => [
            ['id' => '3', 'createdDateTime' => '2026-12-15T10:02:00Z', 'from' => ['user' => ['id' => 'cy-id', 'displayName' => 'Cy']], 'body' => ['content' => '<p>third</p>']],
            ['id' => 'now', 'createdDateTime' => '2026-12-15T10:03:00Z', 'from' => ['user' => ['displayName' => 'Me']], 'body' => ['content' => 'the one being answered']],
            ['id' => '1', 'createdDateTime' => '2026-12-15T10:00:00Z', 'from' => ['user' => ['displayName' => 'Ana']], 'body' => ['content' => 'first']],
        ]];

        self::assertSame(
            [['author' => 'Ana', 'authorId' => '', 'text' => 'first'], ['author' => 'Cy', 'authorId' => 'cy-id', 'text' => 'third']],
            GraphThread::replies($collection, 'now'),
        );
    }

    public function testMarkupIsStrippedAndEmptyBodiesAreSkipped(): void
    {
        $collection = ['value' => [
            ['id' => '1', 'createdDateTime' => '2026-12-15T10:00:00Z', 'from' => ['user' => ['displayName' => 'Ana']], 'body' => ['content' => '<at>Bot</at> &amp; <b>bold</b>']],
            ['id' => '2', 'createdDateTime' => '2026-12-15T10:01:00Z', 'from' => ['user' => ['displayName' => 'Ana']], 'body' => ['content' => '<p> </p>']],
        ]];

        self::assertSame([['author' => 'Ana', 'authorId' => '', 'text' => 'Bot & bold']], GraphThread::replies($collection, 'now'));
    }

    public function testOnlyTheNewestRepliesAreKeptAndEachIsClipped(): void
    {
        $items = [];
        for ($i = 1; $i <= GraphThread::MAX_REPLIES + 3; $i++) {
            $items[] = [
                'id' => (string) $i,
                'createdDateTime' => sprintf('2026-12-15T10:%02d:00Z', $i),
                'from' => ['user' => ['displayName' => 'Ana']],
                'body' => ['content' => $i === 1 ? str_repeat('x', GraphThread::MAX_CHARS + 50) : "reply {$i}"],
            ];
        }
        $kept = GraphThread::replies(['value' => $items], 'now');

        self::assertCount(GraphThread::MAX_REPLIES, $kept);
        self::assertSame('reply ' . (GraphThread::MAX_REPLIES + 3), end($kept)['text'], 'the newest reply is the last one kept');
        self::assertSame('reply 4', $kept[0]['text'], 'the oldest replies beyond the cap are dropped, not the newest');
    }

    public function testAMissingCollectionIsNoReplies(): void
    {
        self::assertSame([], GraphThread::replies([], 'now'));
    }
}
