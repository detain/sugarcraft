<?php

declare(strict_types=1);

namespace CandyCode\Bundles\MsTeams\Tests\Access;

use CandyCode\Bundles\MsTeams\Access\MemberException;
use CandyCode\Bundles\MsTeams\Access\MemberLookup;
use CandyCode\Bundles\MsTeams\Access\Sender;
use CandyCode\Bundles\MsTeams\MsTeams\Rest;
use CandyCode\Bundles\MsTeams\MsTeams\TokenBroker;
use CandyCode\Bundles\MsTeams\Support\Log;
use CandyCode\Bundles\MsTeams\Tests\Fixture\FakeTeamsApi;
use CandyCode\Bundles\MsTeams\Tests\Fixture\Members;
use CandyCode\Bundles\MsTeams\Tests\Support\Settle;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use React\EventLoop\Loop;
use React\EventLoop\LoopInterface;
use React\Promise\PromiseInterface;
use SugarCraft\Plugins\Authorization\PersonIdentity;

final class MemberLookupTest extends TestCase
{
    private LoopInterface $loop;

    private FakeTeamsApi $api;

    private MemberLookup $lookup;

    private float $now = 1000.0;

    /** As the account's credentials spell it. */
    private string $tenant = Members::TENANT;

    protected function setUp(): void
    {
        $this->loop = Loop::get();
        $this->api = new FakeTeamsApi($this->loop);
        $this->api->listen();
        $this->lookup = $this->lookup(300);
    }

    protected function tearDown(): void
    {
        $this->api->stop();
    }

    private function lookup(int $cacheSeconds, float $deadline = MemberLookup::DEADLINE_SECONDS): MemberLookup
    {
        $tokens = new TokenBroker(
            ['appId' => 'app-1', 'appPassword' => 'p', 'tenantId' => Members::TENANT],
            Log::silent(),
            'http://127.0.0.1:' . $this->api->port,
        );

        return new MemberLookup(new Rest($tokens, Log::silent(), true, $this->loop), $this->tenant, $cacheSeconds, $this->loop, fn (): float => $this->now, $deadline);
    }

    /** @param array<string, mixed> $changes */
    private function sender(string $objectId = Members::ALICE, array $changes = []): Sender
    {
        $sender = Sender::of(Members::activity($objectId, 'http://127.0.0.1:' . $this->api->port, $changes));
        self::assertNotNull($sender);

        return $sender;
    }

    /** @param PromiseInterface<PersonIdentity> $promise */
    private function outcome(PromiseInterface $promise): PersonIdentity|\Throwable
    {
        $outcome = null;
        $keep = static function (PersonIdentity|\Throwable $settled) use (&$outcome): void {
            $outcome = $settled;
        };
        $promise->then($keep, $keep);
        // A closure, so that the analyzer does not take the null above for the answer.
        self::assertTrue(Settle::await($this->loop, 5000, static function () use (&$outcome): bool {
            return $outcome !== null;
        }));

        return $outcome;
    }

    private function memberCalls(): int
    {
        return \count(\array_filter($this->api->calls, static fn (array $call): bool => \str_contains($call['path'], '/members/')));
    }

    public function testTheBotsOwnTokenAsksTheTeamAboutTheSender(): void
    {
        $this->api->setMember(Members::teamsId(Members::ALICE), Members::answer());
        $person = $this->outcome($this->lookup->identify($this->sender(changes: [
            'conversation' => ['id' => '19:room@thread.tacv2;messageid=170', 'conversationType' => 'channel'],
        ])));

        self::assertInstanceOf(PersonIdentity::class, $person);
        self::assertSame('alice@example.com', $person->email);
        $call = $this->api->lastCallFor('/members/');
        self::assertSame(
            ['GET', '/v3/conversations/19%3Aroom%40thread.tacv2/members/29%3A101handle', 'Bearer bot-tok-1'],
            [$call['method'] ?? '', $call['path'] ?? '', $call['auth'] ?? ''],
        );
    }

    /** @return iterable<string, array{int}> */
    public static function failures(): iterable
    {
        foreach ([401, 403, 404, 429, 500, 502, 503] as $status) {
            yield (string) $status => [$status];
        }
    }

    #[DataProvider('failures')]
    public function testAnErrorIsWorthAnotherTryAndIdentifiesNobody(int $status): void
    {
        $this->api->setMember(Members::teamsId(Members::ALICE), ['error' => ['code' => 'Nope']], $status);
        $outcome = $this->outcome($this->lookup->identify($this->sender()));

        self::assertInstanceOf(MemberException::class, $outcome);
        self::assertTrue($outcome->unavailable);
        self::assertSame(\in_array($status, [403, 404], true), $outcome->isUnconfirmed);
        self::assertStringContainsString("HTTP {$status}", $outcome->getMessage());
        self::assertNull($this->lookup->lastKnown(Members::ALICE));

        $this->api->setMember(Members::teamsId(Members::ALICE), Members::answer());
        self::assertInstanceOf(PersonIdentity::class, $this->outcome($this->lookup->identify($this->sender())), 'a failure is not kept');
    }

    public function testABotThatMayNotSignInSaysNothingAboutThePerson(): void
    {
        $this->api->failNextWith = 403;
        $outcome = $this->outcome($this->lookup->identify($this->sender()));

        self::assertInstanceOf(MemberException::class, $outcome);
        self::assertSame(0, $this->memberCalls(), 'it was the token that was refused');
        self::assertFalse($outcome->isUnconfirmed);
    }

    public function testAnAnswerThatWillNotDoIsRefusedAndEndsWhatWasKnown(): void
    {
        $this->api->setMember(Members::teamsId(Members::ALICE), Members::answer());
        $this->outcome($this->lookup->identify($this->sender()));
        $this->now += 61.0;
        $this->api->setMember(Members::teamsId(Members::ALICE), Members::answer(changes: ['email' => null]));
        $outcome = $this->outcome($this->lookup->identify($this->sender()));

        self::assertInstanceOf(MemberException::class, $outcome);
        self::assertFalse($outcome->unavailable);
        self::assertNull($this->lookup->lastKnown(Members::ALICE));
    }

    public function testAServiceUrlTheBotMayNotCallIsAFailedLookup(): void
    {
        $outcome = $this->outcome($this->lookup->identify($this->sender(changes: ['serviceUrl' => 'https://attacker.example'])));

        self::assertInstanceOf(MemberException::class, $outcome);
        self::assertSame([], $this->api->calls);
    }

    public function testTheTenantIsTheSameHoweverTheAccountSpellsIt(): void
    {
        $this->api->setMember(Members::teamsId(Members::ALICE), Members::answer());
        $this->tenant = \strtoupper(Members::TENANT);
        $person = $this->outcome($this->lookup(300)->identify($this->sender()));

        self::assertInstanceOf(PersonIdentity::class, $person);
        self::assertSame(Members::TENANT, $person->tenantId);
    }

    public function testAnAnswerIsReusedForAMinuteAtMost(): void
    {
        $this->api->setMember(Members::teamsId(Members::ALICE), Members::answer());
        $this->outcome($this->lookup->identify($this->sender()));
        $this->now += 59.0;
        $this->outcome($this->lookup->identify($this->sender()));
        self::assertSame(1, $this->memberCalls());

        $this->now += 1.0;
        $this->outcome($this->lookup->identify($this->sender()));
        self::assertSame(2, $this->memberCalls());
    }

    public function testAnAnswerIsNotReusedForLongerThanDecisionsAreKept(): void
    {
        $this->lookup = $this->lookup(5);
        $this->api->setMember(Members::teamsId(Members::ALICE), Members::answer());
        $this->outcome($this->lookup->identify($this->sender()));
        $this->now += 5.0;
        $this->outcome($this->lookup->identify($this->sender()));

        self::assertSame(2, $this->memberCalls());
    }

    public function testMessagesThatComeTogetherShareOneLookup(): void
    {
        $this->api->setMember(Members::teamsId(Members::ALICE), Members::answer());
        $this->api->holdMembers = true;
        $first = $this->lookup->identify($this->sender());
        $second = $this->lookup->identify($this->sender());
        self::assertTrue(Settle::await($this->loop, 5000, fn (): bool => $this->api->heldMembers() > 0));
        $this->api->answerMembers();

        self::assertInstanceOf(PersonIdentity::class, $this->outcome($first));
        self::assertSame($this->outcome($first), $this->outcome($second));
        self::assertSame(1, $this->memberCalls());
    }

    /** @param array<string, mixed> $changes to the activity that names Alice */
    #[DataProvider('otherSenders')]
    public function testAnAnswerCountsOnlyForTheTeamsUserItWasAskedAbout(array $changes, bool $isRunning): void
    {
        $this->api->setMember(Members::teamsId(Members::ALICE), Members::answer());
        $this->api->holdMembers = $isRunning;
        $first = $this->lookup->identify($this->sender());
        if (!$isRunning) {
            $this->outcome($first);
        }
        $other = $this->lookup->identify($this->sender(changes: $changes));
        if ($isRunning) {
            self::assertTrue(Settle::await($this->loop, 5000, fn (): bool => $this->api->heldMembers() > 0));
            $this->api->holdMembers = false;
            $this->api->answerMembers();
        }

        self::assertInstanceOf(PersonIdentity::class, $this->outcome($first));
        self::assertInstanceOf(MemberException::class, $this->outcome($other));
    }

    /** @return iterable<string, array{array<string, mixed>, bool}> */
    public static function otherSenders(): iterable
    {
        foreach (['kept' => false, 'running' => true] as $name => $isRunning) {
            yield "another user, {$name}" => [['from' => ['id' => 'web-visitor-7', 'aadObjectId' => Members::ALICE]], $isRunning];
            yield "another service, {$name}" => [['serviceUrl' => 'https://elsewhere.example'], $isRunning];
        }
    }

    public function testALookupThatNeverEndsHasFailed(): void
    {
        $this->lookup = $this->lookup(300, 0.05);
        $this->api->holdMembers = true;
        $outcome = $this->outcome($this->lookup->identify($this->sender()));

        self::assertInstanceOf(MemberException::class, $outcome);
        self::assertTrue($outcome->unavailable);
    }

    public function testThePersonStaysKnownAfterTheAnswerRanOut(): void
    {
        $this->api->setMember(Members::teamsId(Members::ALICE), Members::answer());
        $this->outcome($this->lookup->identify($this->sender()));
        $this->now += 10_000.0;

        self::assertSame('alice@example.com', $this->lookup->lastKnown(\strtoupper(Members::ALICE))?->email);
        self::assertNull($this->lookup->lastKnown(Members::BOB));
    }
}
