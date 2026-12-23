<?php

declare(strict_types=1);

namespace CandyCode\Bundles\MsTeams\Tests\Access;

use CandyCode\Bundles\MsTeams\Lang;
use CandyCode\Bundles\MsTeams\MsTeams\Cards;
use CandyCode\Bundles\MsTeams\MsTeams\MsTeamsAccount;
use CandyCode\Bundles\MsTeams\Tests\Fixture\AccessFace;
use CandyCode\Bundles\MsTeams\Tests\Fixture\FaceHarness;
use CandyCode\Bundles\MsTeams\Tests\Fixture\Members;
use CandyCode\Bundles\MsTeams\Tests\Support\Settle;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Whose words are put in front of a message, who may write a direct message, and to whom the bot writes unasked. */
final class AccessContextTest extends TestCase
{
    use AccessFace;

    protected function tearDown(): void
    {
        $this->shutDown();
    }

    private const AMBIENT = ['ambient' => ['enabled' => true]];

    // ── the chat nobody asked the bot about ─────────────────────────────

    public function testOnlyTheWordsOfPeopleAllowedNowAreQuoted(): void
    {
        $this->boot(self::AMBIENT);
        $this->take($this->room(Members::BOB, 'let me in'));
        $this->take(
            $this->room(Members::BOB, 'words of a reader', false),
            $this->room(Members::CAROL, 'words of a stranger', false),
            $this->room(Members::DAVE, 'words of nobody knows whom', false),
        );
        $lookups = $this->memberLookups();
        $this->take($this->room(Members::ALICE, 'question'));

        $sent = \array_slice($this->host->calls, -1)[0];
        self::assertStringContainsString('words of a reader', $sent);
        self::assertStringContainsString('Bob Example', $sent, 'under the name of the directory');
        self::assertStringNotContainsString('Somebody', $sent);
        self::assertStringNotContainsString('stranger', $sent);
        self::assertStringNotContainsString('nobody knows', $sent);
        self::assertSame($lookups + 1, $this->memberLookups(), 'nobody is looked up to be quoted');
    }

    public function testWordsOfSomebodyWhoseAnswerRanOutAreNotQuoted(): void
    {
        $this->boot(self::AMBIENT);
        $this->take($this->room(Members::BOB, 'let me in'));
        $this->take($this->room(Members::BOB, 'words of a reader', false));
        $this->now += 100;
        $this->take($this->room(Members::ALICE, 'question'));

        self::assertStringNotContainsString('words of a reader', \array_slice($this->host->calls, -1)[0]);
    }

    public function testWordsLeftOutDoNotComeBackLater(): void
    {
        $this->boot(self::AMBIENT);
        $this->take($this->room(Members::CAROL, 'words of a stranger', false), $this->room(Members::ALICE, 'question'));
        $this->directory->grants[Members::CAROL] = ['role:reader'];
        $this->now += 100;
        $this->take($this->room(Members::CAROL, 'let me in'));
        $this->take($this->room(Members::ALICE, 'another'));

        self::assertStringNotContainsString('words of a stranger', \implode("\n", $this->host->calls));
    }

    public function testWhatIsWrittenWhileTheSenderIsLookedUpWaitsForTheNextMessage(): void
    {
        $this->boot(self::AMBIENT);
        $this->take($this->room(Members::BOB, 'let me in'));
        $this->api->holdMembers = true;
        $this->take($this->room(Members::BOB, 'before', false), $this->room(Members::ALICE, 'question'), $this->room(Members::BOB, 'after', false));
        $this->api->answerMembers();
        $this->rest();
        $sent = \array_slice($this->host->calls, -1)[0];
        self::assertStringContainsString('before', $sent);
        self::assertStringNotContainsString('after', $sent);

        $this->take($this->room(Members::ALICE, 'next'));
        self::assertStringContainsString('after', \array_slice($this->host->calls, -1)[0]);
    }

    public function testAThreadIsQuotedByTheSameRule(): void
    {
        $reply = static fn (string $id, ?string $who, string $text): array => ['id' => $id, 'createdDateTime' => '2026-01-01T00:00:0' . $id . 'Z', 'from' => ['user' => ['id' => $who, 'displayName' => 'Alice Example']], 'body' => ['content' => $text]];
        $this->boot(['threadContext' => ['enabled' => true], 'groups' => [self::ROOM . ';messageid=1' => []]], graph: [
            $reply('1', \strtoupper(Members::BOB), 'words of a reader'),
            $reply('2', Members::CAROL, 'words of a stranger'),
            $reply('3', null, 'words of an app'),
        ]);
        $thread = ['replyToId' => '1', 'conversation' => ['id' => self::ROOM . ';messageid=1', 'conversationType' => 'channel', 'tenantId' => Members::TENANT]];
        $this->take($this->room(Members::BOB, 'let me in', changes: $thread));
        $this->take($this->room(Members::ALICE, 'question', changes: $thread));

        $sent = \array_slice($this->host->calls, -1)[0];
        self::assertStringContainsString('question', $sent);
        self::assertStringContainsString('words of a reader', $sent);
        self::assertStringContainsString('Bob Example', $sent);
        self::assertStringNotContainsString('Alice Example', $sent);
        self::assertStringNotContainsString('stranger', $sent);
        self::assertStringNotContainsString('an app', $sent);
    }

    // ── what the bot posts by itself ────────────────────────────────────

    /** @return iterable<string, array{null|list<string>, bool}> */
    public static function later(): iterable
    {
        yield 'still allowed' => [['role:reader'], true];
        yield 'removed' => [[], false];
        yield 'nobody can say' => [null, false];
    }

    /** @param null|list<string> $grants */
    #[DataProvider('later')]
    public function testANoticeIntoADirectChatGoesToSomebodyAllowedNow(?array $grants, bool $arrives): void
    {
        $this->boot();
        $this->take($this->dm(Members::BOB, 'hello'));
        $this->now += 100;
        $this->directory->grants[Members::BOB] = $grants;
        $failed = false;
        $this->face->notifyConversation(['conversationId' => 'a:dm-02'], 'the job is done')?->then(null, static function () use (&$failed): void {
            $failed = true;
        });
        $this->rest();

        self::assertSame($arrives ? ['the job is done'] : [], $this->said());
        self::assertSame(!$arrives, $failed);
    }

    public function testAChatFromBeforeAccessControlGetsNoNotice(): void
    {
        $this->boot();
        $this->map->rememberTeamsConversation('default', 'a:dm-02', ['serviceUrl' => $this->serviceUrl(), 'conversationId' => 'a:dm-02', 'conversationType' => 'personal']);
        $this->face->notifyConversation(['conversationId' => 'a:dm-02'], 'the job is done')?->then(null, static fn () => null);
        $this->rest();

        self::assertSame([], $this->said());
    }

    // ── `directory` without a directory ─────────────────────────────────

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function directMessages(): iterable
    {
        yield 'a message' => [[]];
        yield 'a click' => [['type' => 'invoke', 'value' => [Cards::DATA_KEY => 'ask-1', 'verdict' => 'once', 'nonce' => 'x']]];
        yield 'an installation' => [['type' => 'conversationUpdate', 'membersAdded' => [['id' => '28:' . self::APP_ID]]]];
    }

    /** @param array<string, mixed> $changes */
    #[DataProvider('directMessages')]
    public function testDirectoryWithoutAccessControlLetsNobodyIn(array $changes): void
    {
        $this->boot();
        $serve = new class ('without') extends TestCase {
            use FaceHarness;

            /** @param array<string, mixed> $activity */
            public function outcome(array $activity, int $lines): array
            {
                $this->bootFixtures();
                $this->startServe();
                $this->store->writeMsteamsPairing('default', [], [Members::ALICE]);
                $this->buildFace(['dmPolicy' => MsTeamsAccount::DM_DIRECTORY, 'allowFrom' => [Members::ALICE], 'approvalRoster' => [Members::ALICE]], null, $this->bridge);
                $this->face->handleActivity(['serviceUrl' => $this->serviceUrl()] + $activity);
                // What is to be said is waited for; that nothing else happens has only time to show it.
                self::assertTrue(Settle::await($this->loop, 20_000, fn (): bool => \count($this->sentTexts()) >= $lines));
                $this->settle(100);
                $notice = $this->face->notifyConversation(['conversationId' => 'a:dm-01'], 'the job is done');
                $notice?->then(null, static fn () => null);
                $this->settle(50);
                $seen = [$this->served->createSeen, $this->served->sendSeen, $this->served->respondSeen, $this->sentTexts()];
                $this->tearDownFixtures();

                return $seen;
            }
        };

        $said = ($changes['type'] ?? '') === 'invoke' ? [Lang::t('channels.msteams.invoke.not_permitted')] : [];
        self::assertSame([0, 0, 0, $said], $serve->outcome($this->dm(Members::ALICE, 'hello', $changes), \count($said)));
    }
}
