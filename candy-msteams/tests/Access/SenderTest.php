<?php

declare(strict_types=1);

namespace CandyCode\Bundles\MsTeams\Tests\Access;

use CandyCode\Bundles\MsTeams\Access\Sender;
use CandyCode\Bundles\MsTeams\Tests\Fixture\Members;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SenderTest extends TestCase
{
    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function conversations(): iterable
    {
        yield 'direct message' => [['conversation' => ['id' => 'a:1direct', 'conversationType' => 'personal']], 'a:1direct'];
        yield 'group chat' => [['conversation' => ['id' => '19:chat@thread.v2', 'conversationType' => 'groupChat']], '19:chat@thread.v2'];
        yield 'channel' => [['conversation' => ['id' => '19:room@thread.tacv2', 'conversationType' => 'channel']], '19:room@thread.tacv2'];
        yield 'thread in a channel' => [
            ['conversation' => ['id' => '19:room@thread.tacv2;messageid=170', 'conversationType' => 'channel']],
            '19:room@thread.tacv2',
        ];
        yield 'thread that names its team' => [
            [
                'conversation' => ['id' => '19:room@thread.tacv2;messageid=170', 'conversationType' => 'channel'],
                'channelData' => ['team' => ['id' => '19:team@thread.tacv2'], 'channel' => ['id' => '19:room@thread.tacv2']],
            ],
            '19:team@thread.tacv2',
        ];
    }

    /** @param array<string, mixed> $changes */
    #[DataProvider('conversations')]
    public function testThePlaceToAskFollowsTheConversation(array $changes, string $memberOf): void
    {
        $sender = Sender::of(Members::activity(Members::ALICE, 'https://smba.trafficmanager.net/amer', $changes));

        self::assertSame($memberOf, $sender?->memberOf);
        self::assertSame(Members::teamsId(Members::ALICE), $sender->teamsId);
    }

    public function testTheObjectIdIsLowered(): void
    {
        $sender = Sender::of(Members::activity(\strtoupper(Members::ALICE), 'https://smba.trafficmanager.net/amer'));

        self::assertSame(Members::ALICE, $sender?->objectId);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function nobody(): iterable
    {
        yield 'no object id, only the handle' => [['from' => ['id' => '29:1handle']]];
        yield 'the handle in place of the object id' => [['from' => ['id' => '29:1handle', 'aadObjectId' => '29:1handle']]];
        yield 'an object id with a line break behind it' => [['from' => ['id' => '29:1handle', 'aadObjectId' => Members::ALICE . "\n"]]];
        yield 'an object id that is a list' => [['from' => ['id' => '29:1handle', 'aadObjectId' => [Members::ALICE]]]];
        yield 'no handle' => [['from' => ['aadObjectId' => Members::ALICE]]];
        yield 'no sender' => [['from' => null]];
        yield 'no service url' => [['serviceUrl' => ' ']];
        yield 'no conversation' => [['conversation' => []]];
    }

    /** @param array<string, mixed> $changes */
    #[DataProvider('nobody')]
    public function testAnActivityThatSaysTooLittleHasNoSender(array $changes): void
    {
        self::assertNull(Sender::of(Members::activity(Members::ALICE, 'https://smba.trafficmanager.net/amer', $changes)));
    }
}
