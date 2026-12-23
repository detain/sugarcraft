<?php

declare(strict_types=1);

namespace CandyCode\Bundles\MsTeams\Tests\Support;

use CandyCode\Bundles\MsTeams\Support\AmbientWindow;
use PHPUnit\Framework\TestCase;

final class AmbientWindowTest extends TestCase
{
    private const NOW = 1_000_000;

    public function testRecordedMessagesComeBackOldestFirst(): void
    {
        $window = new AmbientWindow();
        $window->record('c1', 'Ana', 'first', self::NOW, 'ana-id');
        $window->record('c1', 'Ben', 'second', self::NOW + 1);

        $seen = $window->snapshot('c1', self::NOW + 2);

        self::assertSame(['first', 'second'], array_column($seen, 'text'));
        self::assertSame(['Ana', 'Ben'], array_column($seen, 'author'));
        self::assertSame(['ana-id', ''], array_column($seen, 'authorId'));
    }

    public function testTheCountCapDropsTheOldestFirst(): void
    {
        $window = new AmbientWindow(maxMessages: 2);
        foreach (['a', 'b', 'c'] as $i => $text) {
            $window->record('c1', 'x', $text, self::NOW + $i);
        }

        self::assertSame(['b', 'c'], array_column($window->snapshot('c1', self::NOW + 3), 'text'));
    }

    public function testLongTextIsCutToTheCharacterCapNotTheByteCap(): void
    {
        $window = new AmbientWindow(maxChars: 4);
        $window->record('c1', 'x', 'ééééééé', self::NOW);

        self::assertSame('éééé...', $window->snapshot('c1', self::NOW)[0]['text']);
    }

    public function testBlankTextIsNotRecorded(): void
    {
        $window = new AmbientWindow();
        $window->record('c1', 'x', "   \n ", self::NOW);

        self::assertSame([], $window->snapshot('c1', self::NOW));
    }

    public function testEntriesExpireAfterTheAgeLimit(): void
    {
        $window = new AmbientWindow(maxAgeSeconds: 60);
        $window->record('c1', 'x', 'old', self::NOW);
        $window->record('c1', 'x', 'new', self::NOW + 50);

        self::assertSame(['new'], array_column($window->snapshot('c1', self::NOW + 60), 'text'));
    }

    public function testReleaseClearsOnlyTheIdsThatWereSent(): void
    {
        $window = new AmbientWindow();
        $window->record('c1', 'x', 'sent', self::NOW);
        $window->record('c1', 'x', 'kept', self::NOW + 1);
        $sent = array_column($window->snapshot('c1', self::NOW + 2), 'id');

        $window->record('c1', 'x', 'arrived mid-turn', self::NOW + 3);
        $window->release('c1', [$sent[0]]);

        self::assertSame(['kept', 'arrived mid-turn'], array_column($window->snapshot('c1', self::NOW + 4), 'text'));
    }

    public function testConversationsAreKeptApart(): void
    {
        $window = new AmbientWindow();
        $window->record('c1', 'x', 'one', self::NOW);
        $window->record('c2', 'x', 'two', self::NOW);

        self::assertSame(['one'], array_column($window->snapshot('c1', self::NOW), 'text'));
        self::assertSame(['two'], array_column($window->snapshot('c2', self::NOW), 'text'));
    }

    public function testTheConversationCapEvictsTheLeastRecentlyWrittenOne(): void
    {
        $window = new AmbientWindow(maxConversations: 2);
        $window->record('c1', 'x', 'one', self::NOW);
        $window->record('c2', 'x', 'two', self::NOW + 1);
        $window->record('c1', 'x', 'one again', self::NOW + 2);
        $window->record('c3', 'x', 'three', self::NOW + 3);

        self::assertSame([], $window->snapshot('c2', self::NOW + 4), 'c2 was the stalest and is evicted');
        self::assertCount(2, $window->snapshot('c1', self::NOW + 4));
        self::assertCount(1, $window->snapshot('c3', self::NOW + 4));
    }

    public function testNonPositiveBoundsAreRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new AmbientWindow(maxMessages: 0);
    }
}
