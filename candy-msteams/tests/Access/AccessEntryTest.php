<?php

declare(strict_types=1);

namespace CandyCode\Bundles\MsTeams\Tests\Access;

use CandyCode\Bundles\MsTeams\Lang;
use CandyCode\Bundles\MsTeams\MsTeams\Cards;
use CandyCode\Bundles\MsTeams\MsTeams\Commands;
use CandyCode\Bundles\MsTeams\Tests\Fixture\AccessFace;
use CandyCode\Bundles\MsTeams\Tests\Fixture\Members;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Every way into a bot with access control on, for somebody allowed, somebody refused, and somebody nobody can say anything about. */
final class AccessEntryTest extends TestCase
{
    use AccessFace;

    protected function tearDown(): void
    {
        $this->shutDown();
    }

    /**
     * What a person can send that makes the bot do something. A way in that is missing here
     * is found by {@see testNothingGoesInForSomebodyRefused()} only if it is a new activity
     * type or command; add it here too.
     *
     * @return iterable<string, array{string, string, list<string>}> way in, text, what is done for Alice
     */
    public static function waysIn(): iterable
    {
        yield 'a direct message' => ['dm', 'hello', ['create', 'send s1 queue hello for acc-01']];
        yield 'a mention in a room' => ['room', 'hello', ['create', 'send s1 queue hello for acc-01']];
        yield 'a shell line' => ['dm', '!touch x', ['create', 'send s1 queue !touch x for acc-01']];
        yield 'a skill' => ['room', '$tidy', ['create', 'send s1 queue $tidy for acc-01']];
        yield 'a command of the host' => ['dm', '/deploy now', ['create', 'send s1 queue /deploy now for acc-01']];
        yield '/new' => ['room', '/new', ['create']];
        yield '/queue' => ['dm', '/queue later', ['create', 'send s1 queue later for acc-01']];
        yield 'a card, clicked' => ['invoke', '', ['respond s9 ask-1 once for acc-01']];
        yield 'a card, clicked in a room' => ['room invoke', '', ['respond s9 ask-1 once for acc-01']];
        yield 'a card, whose answer comes as a message' => ['value', '', ['respond s9 ask-1 once for acc-01']];
        yield 'an approval in words' => ['bound', '/approve ask-1 once', ['respond s9 ask-1 once for acc-01']];
        yield '/stop' => ['bound', '/stop', ['cancel s9 for acc-01']];
        yield '/model' => ['bound', '/model x', ['exec s9 model for acc-01']];
    }

    /** @return array<string, mixed> */
    private function by(string $who, string $way, string $text): array
    {
        $isRoom = \str_starts_with($way, 'room');
        if (!\in_array($way, ['dm', 'room'], true)) {
            $conversation = $isRoom ? self::ROOM : 'a:dm-' . \substr($who, -2);
            $key = $isRoom ? 'msteams:default:' . self::ROOM : 'msteams:default:dm:' . $who;
            $this->map->bind($key, 's9');
            $this->map->rememberConversation('s9', $key, ['conversationId' => $conversation, 'serviceUrl' => $this->serviceUrl()]);
            $this->host->push('s9', 'permission.requested', ['askId' => 'ask-1', 'tool' => 'Bash', 'arguments' => ['command' => 'touch x'], 'options' => ['once', 'reject'], 'reason' => 'r', 'principalId' => $who]);
            $this->rest();
        }
        $changes = [];
        if (\str_contains($way, 'invoke') || $way === 'value') {
            $card = \array_values(\array_filter($this->api->calls, static fn (array $call): bool => \str_contains($call['body'], 'AdaptiveCard')))[0]['body'];
            self::assertSame(1, \preg_match('/"nonce":"([0-9a-f]+)"/', $card, $nonce));
            $changes = ['value' => [Cards::DATA_KEY => 'ask-1', 'verdict' => 'once', 'nonce' => $nonce[1]]] + ($way === 'value' ? [] : ['type' => 'invoke', 'name' => 'adaptiveCard/action']);
        }

        return $isRoom ? $this->room($who, $text, changes: $changes) : $this->dm($who, $text, $changes);
    }

    /** @param list<string> $done */
    #[DataProvider('waysIn')]
    public function testSomebodyAllowedComesInUnderTheirOwnName(string $way, string $text, array $done): void
    {
        $this->boot();
        $this->take($this->by(Members::ALICE, $way, $text));

        self::assertSame($done, $this->done());
        self::assertSame(1, $this->memberLookups());
        self::assertSame(['Read', 'Bash'], \array_values($this->host->policies)[0]->tools);
    }

    #[DataProvider('waysIn')]
    public function testSomebodyRefusedIsToldSoAndNothingIsDone(string $way, string $text): void
    {
        $this->boot();
        $message = $this->by(Members::CAROL, $way, $text);
        $before = \count($this->said());
        $this->take($message);

        self::assertSame([], $this->done());
        self::assertSame([], $this->host->policies);
        self::assertSame([Lang::t('channels.msteams.access.refused')], \array_slice($this->said(), $before));
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function waysInWithoutAnAnswer(): iterable
    {
        foreach (self::waysIn() as $name => [$way, $text]) {
            yield "{$name}, the directory is down" => [$way, $text, 'directory'];
            yield "{$name}, Teams is down" => [$way, $text, 'teams'];
        }
    }

    #[DataProvider('waysInWithoutAnAnswer')]
    public function testSomebodyNobodyCanSayAnythingAboutHasToTryAgain(string $way, string $text, string $down): void
    {
        $this->boot();
        $who = $down === 'teams' ? Members::ALICE : Members::DAVE;
        if ($down === 'teams') {
            $this->api->setMember(Members::teamsId($who), ['error' => 'x'], 429, '0');
        }
        $message = $this->by($who, $way, $text);
        $before = \count($this->said());
        $this->take($message);

        self::assertSame([], $this->done());
        self::assertSame([Lang::t('channels.msteams.access.unavailable')], \array_slice($this->said(), $before));
        self::assertSame($down === 'teams' ? 0 : 1, $this->directory->lookups, 'the directory is only asked about somebody Teams knows');
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function kinds(): iterable
    {
        foreach (['message', 'invoke', 'conversationUpdate', 'typing', 'messageReaction', 'messageUpdate', 'messageDelete', 'installationUpdate', 'event', 'endOfConversation', 'command', 'nonsense', ''] as $type) {
            yield "type '{$type}'" => [['type' => $type, 'value' => [Cards::DATA_KEY => 'ask-1', 'verdict' => 'once', 'nonce' => 'x'], 'action' => 'add', 'membersAdded' => [['id' => '28:' . self::APP_ID]]]];
        }
        foreach ([...Commands::ROSTER, ...Commands::TEAMS_EXTRA] as $name) {
            yield "/{$name}" => [['text' => "/{$name} ask-1 once"]];
        }
    }

    /**
     * Whatever kind of activity or command comes from somebody refused.
     *
     * @param array<string, mixed> $changes
     */
    #[DataProvider('kinds')]
    public function testNothingGoesInForSomebodyRefused(array $changes): void
    {
        $this->boot();
        foreach (['msteams:default:dm:' . Members::CAROL, 'msteams:default:' . self::ROOM] as $i => $key) {
            $this->map->bind($key, "s{$i}");
        }
        $this->take($this->dm(Members::CAROL, 'hello', $changes), $this->room(Members::CAROL, 'hello', changes: $changes));

        self::assertSame([], $this->host->calls);
        $about = [Lang::t('channels.msteams.access.refused'), Lang::t('channels.msteams.welcome.connected') . "\n" . Lang::t('channels.msteams.welcome.group_mention'), Lang::t('channels.msteams.welcome.connected')];
        self::assertSame([], \array_values(\array_diff($this->said(), $about)));
    }

    /** @param array<string, mixed> $changes */
    #[DataProvider('notFromTeams')]
    public function testWhatTeamsDidNotSendIsNotEvenLookedAt(array $changes, string $logged): void
    {
        $this->boot();
        $this->take($this->dm(Members::ALICE, 'hello'));
        $before = [$this->done(), $this->said(), $this->memberLookups()];
        $this->take(
            $this->dm(Members::ALICE, '!touch forged', $changes),
            $this->dm(Members::ALICE, '', ['type' => 'conversationUpdate', 'membersAdded' => [['id' => '28:' . self::APP_ID]]] + $changes),
        );

        self::assertSame($before, [$this->done(), $this->said(), $this->memberLookups()]);
        self::assertSame(2, \substr_count($this->logged, $logged));
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function notFromTeams(): iterable
    {
        yield 'a web chat of the same bot' => [['channelId' => 'directline'], 'msteams_channel_refused'];
        yield 'no channel' => [['channelId' => null], 'msteams_channel_refused'];
        yield 'a conversation without a type' => [
            ['conversation' => ['id' => self::ROOM, 'isGroup' => true, 'tenantId' => Members::TENANT]],
            'msteams_conversation_type_missing',
        ];
    }

    public function testWithoutAnObjectIdNobodyIsLookedUp(): void
    {
        $this->boot();
        $this->take($this->dm(Members::ALICE, 'hello', ['from' => ['id' => Members::teamsId(Members::ALICE), 'name' => 'Alice']]));

        self::assertSame([], $this->host->calls);
        self::assertSame(0, $this->memberLookups());
        self::assertSame([Lang::t('channels.msteams.access.refused')], $this->said());
    }

    public function testABotIsNobody(): void
    {
        $this->boot(['allowBots' => 'true']);
        $this->take($this->dm(Members::ALICE, 'hello', ['from' => ['id' => '28:other', 'aadObjectId' => Members::ALICE, 'role' => 'bot']]));

        self::assertSame([], $this->host->calls);
        self::assertSame([], $this->said());
        self::assertSame(0, $this->memberLookups());
    }

    public function testAMessageWithNothingInItIsNotWorthALookup(): void
    {
        $this->boot();
        $this->take($this->dm(Members::ALICE, ' '), $this->room(Members::CAROL, ''));

        self::assertSame(0, $this->memberLookups());
        self::assertSame([], $this->said());
    }

    public function testARoomTheBotDoesNotServeStaysClosedForEverybody(): void
    {
        $this->boot(['groups' => []]);
        $this->take($this->room(Members::ALICE, 'hello', changes: ['type' => 'invoke', 'value' => [Cards::DATA_KEY => 'a', 'verdict' => 'once']]), $this->room(Members::ALICE, 'hello'));

        self::assertSame([], $this->host->calls);
        self::assertSame(0, $this->memberLookups());
    }

    // ── order ───────────────────────────────────────────────────────────

    public function testMessagesOfAConversationKeepTheirOrderWhileSomebodyIsLookedUp(): void
    {
        $this->boot();
        $this->map->bind('msteams:default:' . self::ROOM, 's1');
        $this->api->holdMembers = true;
        $this->take(
            $this->room(Members::BOB, 'first'),
            $this->room(Members::ALICE, 'second'),
            $this->room(Members::CAROL, 'third'),
            $this->room(Members::BOB, 'fourth'),
            $this->dm(Members::ALICE, 'elsewhere'),
        );
        self::assertSame([], $this->done());

        $this->api->answerMembers(Members::teamsId(Members::ALICE));
        $this->rest();
        self::assertSame(['create', 'send s1 queue elsewhere for acc-01'], $this->done(), 'another conversation does not wait');

        $this->api->answerMembers();
        $this->rest();
        self::assertSame(['send s1 queue first for acc-02', 'send s1 queue second for acc-01', 'send s1 queue fourth for acc-02'], \array_slice($this->done(), 2));
    }

    /** Teams can be asked and does not say who it is, which another try in a few minutes hardly changes. */
    #[DataProvider('unconfirmed')]
    public function testSomebodyTeamsDoesNotConfirmIsToldSo(int $status): void
    {
        $this->boot();
        $this->api->setMember(Members::teamsId(Members::ALICE), ['error' => ['code' => 'Nope']], $status);
        $this->take($this->room(Members::ALICE, 'hello'));

        self::assertSame([], $this->done());
        self::assertSame([Lang::t('channels.msteams.access.unconfirmed')], $this->said());
        self::assertMatchesRegularExpression('/msteams_access_unavailable.*HTTP ' . $status . '/', $this->logged);
        self::assertStringContainsString('msteams_rest_error', $this->logged);
    }

    /** @return iterable<string, array{int}> */
    public static function unconfirmed(): iterable
    {
        yield 'not a member' => [404];
        yield 'not to be told' => [403];
    }

    public function testAtMostTwentyMessagesOfAConversationWait(): void
    {
        $this->boot();
        $this->map->bind('msteams:default:' . self::ROOM, 's1');
        $this->api->holdMembers = true;
        $this->take(...\array_map(fn (int $i): array => $this->room(Members::BOB, "m{$i}"), \range(1, 22)));
        self::assertSame([Lang::t('channels.msteams.access.unavailable')], $this->said());

        $this->api->answerMembers();
        $this->rest();
        self::assertSame(\array_map(static fn (int $i): string => "send s1 queue m{$i} for acc-02", \range(1, 20)), $this->done());

        $this->take($this->room(Members::BOB, 'again'));
        self::assertSame('send s1 queue again for acc-02', \array_slice($this->done(), -1)[0]);
    }

    /** Whom a message mentions is worked out before the wait: the next message says something else about it. */
    public function testAMessageForSomebodyElseStaysThatWhileOthersWait(): void
    {
        $this->boot(['groups' => [self::ROOM => ['requireMention' => false]]]);
        $this->map->bind('msteams:default:' . self::ROOM, 's1');
        $this->api->holdMembers = true;
        $forSomebodyElse = $this->room(Members::BOB, 'for you', false, ['entities' => [['type' => 'mention', 'mentioned' => ['user' => ['id' => '29:other']]]]]);
        $this->take($this->room(Members::BOB, 'for the bot'), $forSomebodyElse, $this->room(Members::BOB, 'plain', false));
        $this->api->answerMembers();
        $this->rest();

        self::assertSame(['send s1 queue for the bot for acc-02', 'send s1 queue plain for acc-02'], $this->done());
    }

    // ── being told no ───────────────────────────────────────────────────

    public function testSomebodyTurnedAwayHearsItOnceAnHourInAConversation(): void
    {
        $this->boot();
        $this->take($this->room(Members::CAROL, 'one'), $this->room(Members::CAROL, 'two'));
        $this->directory->grants[Members::CAROL] = null;
        $this->now += 3599;
        $this->take($this->room(Members::CAROL, 'three'));
        self::assertCount(1, $this->said());

        $this->take($this->dm(Members::CAROL, 'here too'));
        self::assertCount(2, $this->said());
        $this->now += 1;
        $this->take($this->room(Members::CAROL, 'four'));
        self::assertCount(3, $this->said());
    }

    public function testSomebodyLetInMeanwhileHearsItAnew(): void
    {
        $this->boot();
        $this->take($this->dm(Members::CAROL, 'one'));
        $this->directory->grants[Members::CAROL] = ['role:reader'];
        $this->now += 100;
        $this->take($this->dm(Members::CAROL, 'two'));
        unset($this->directory->grants[Members::CAROL]);
        $this->now += 100;
        $this->take($this->dm(Members::CAROL, 'three'));

        self::assertSame(\array_fill(0, 2, Lang::t('channels.msteams.access.refused')), $this->said());
        self::assertSame(['create', 'send s1 queue two for acc-03'], $this->done());
    }

    public function testABotToldToBeSilentSaysNothing(): void
    {
        $this->boot(authorization: ['onRefused' => 'silent']);
        $this->take($this->dm(Members::CAROL, 'one'), $this->dm(Members::DAVE, 'two'));

        self::assertSame([], $this->said());
        self::assertSame([], $this->host->calls);
    }

    public function testTheLogNamesTheReasonAndNoAddress(): void
    {
        $this->boot();
        $this->take($this->dm(Members::CAROL, 'one'), $this->dm(Members::DAVE, 'two'));

        self::assertStringContainsString('msteams_access_refused', $this->logged);
        self::assertStringContainsString('msteams_access_unavailable', $this->logged);
        self::assertStringContainsString(Members::CAROL, $this->logged);
        self::assertStringNotContainsString('@example.com', $this->logged);
    }

    // ── what stays as it was ────────────────────────────────────────────

    public function testTheSessionNameAndKeyAreThoseWithoutAccessControl(): void
    {
        $this->boot();
        $this->take($this->dm(\strtoupper(Members::ALICE), 'one'));

        self::assertSame('s1', $this->map->sessionIdFor('msteams:default:dm:' . \strtoupper(Members::ALICE)));
        self::assertSame(['agent:main:msteams:dm:' . \strtoupper(Members::ALICE)], $this->host->names);
    }

    public function testAReplyAddressIsRememberedOnlyForSomebodyLetIn(): void
    {
        $this->boot();
        $this->take($this->dm(Members::CAROL, 'one'), $this->dm(Members::ALICE, 'two'));

        self::assertNull($this->map->teamsConversation('default', 'a:dm-03'));
        self::assertNotNull($this->map->teamsConversation('default', 'a:dm-01'));
        self::assertStringNotContainsString('example.com', (string) \json_encode($this->map->teamsConversation('default', 'a:dm-01')));
    }

    public function testNothingComesInOnceTheBotStops(): void
    {
        $this->boot();
        $this->api->holdMembers = true;
        $this->take($this->dm(Members::ALICE, 'one'));
        $this->door->close();
        $this->api->answerMembers();
        $this->api->holdMembers = false;
        $this->take($this->dm(Members::ALICE, 'two'));

        self::assertSame([], $this->host->calls);
        self::assertSame([], $this->said());
    }
}
