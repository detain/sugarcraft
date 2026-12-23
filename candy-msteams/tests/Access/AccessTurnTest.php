<?php

declare(strict_types=1);

namespace CandyCode\Bundles\MsTeams\Tests\Access;

use CandyCode\Bundles\MsTeams\Lang;
use CandyCode\Bundles\MsTeams\Tests\Fixture\AccessFace;
use CandyCode\Bundles\MsTeams\Tests\Fixture\Members;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** What becomes of a running turn when its sender's access changes. */
final class AccessTurnTest extends TestCase
{
    use AccessFace;

    protected function tearDown(): void
    {
        $this->shutDown();
    }

    private function runATurnOfAlice(): void
    {
        $this->boot();
        $this->take($this->dm(Members::ALICE, 'work'));
        $this->host->push('s1', 'session.status', ['status' => 'busy'], 1);
        $this->host->calls = [];
    }

    /** As the real host does when a policy changes while its person's turn runs. */
    private function theHostEndsTheTurn(): void
    {
        $this->host->push('s1', 'turn.completed', ['stopReason' => 'cancelled'], 2);
        $this->host->push('s1', 'session.status', ['status' => 'idle'], 3);
        $this->rest();
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function changes(): iterable
    {
        yield 'removed from the directory' => ['removed', []];
        yield 'another profile' => ['other', ['Read']];
        yield 'the directory is down' => ['down', []];
        yield 'gone from Teams' => ['gone', []];
        yield 'Teams is down' => ['teams', []];
    }

    /** @param list<string> $tools */
    #[DataProvider('changes')]
    public function testTheTurnIsStoppedAndTheChatIsTold(string $change, array $tools): void
    {
        $this->runATurnOfAlice();
        $this->watch->tick();
        $this->rest();
        self::assertSame([1, 1], [$this->memberLookups(), $this->directory->lookups], 'the last answer is still good');

        match ($change) {
            'removed' => $this->directory->grants[Members::ALICE] = [],
            'other' => $this->directory->grants[Members::ALICE] = ['role:reader'],
            'down' => $this->directory->grants[Members::ALICE] = null,
            'gone' => $this->api->setMember(Members::teamsId(Members::ALICE), ['error' => 'x'], 404),
            'teams' => $this->api->setMember(Members::teamsId(Members::ALICE), ['error' => 'x'], 429, '0'),
        };
        $this->now += 100;
        $this->watch->tick();
        $this->rest();

        self::assertSame(['authorize s1 acc-01 ' . ($tools === [] ? 'nothing' : \implode(',', $tools))], $this->host->calls);
        self::assertSame($tools, $this->host->policies['s1 acc-01']->tools);
        $this->theHostEndsTheTurn();
        self::assertSame([Lang::t('channels.msteams.access.stopped')], $this->said());
    }

    public function testAnUnchangedPersonKeepsTheirTurn(): void
    {
        $this->runATurnOfAlice();
        $this->now += 100;
        $this->watch->tick();
        $this->rest();

        self::assertSame([], $this->host->calls);
        self::assertSame([2, 2], [$this->memberLookups(), $this->directory->lookups]);
        $this->theHostEndsTheTurn();
        self::assertSame([], $this->said());
    }

    public function testARemovalInADirectChatAlsoEndsTheWorkInTheRoom(): void
    {
        $this->boot();
        $this->take($this->room(Members::ALICE, 'work'));
        $this->host->push('s1', 'session.status', ['status' => 'busy'], 1);
        $this->host->calls = [];
        $this->directory->grants[Members::ALICE] = [];
        $this->now += 100;
        $this->take($this->dm(Members::ALICE, 'hello'));

        self::assertSame(['authorize s1 acc-01 nothing'], $this->host->calls);
    }

    public function testSomebodyRemovedWhileTheirMessageIsOnItsWayIsTold(): void
    {
        $this->boot();
        $this->take($this->room(Members::ALICE, 'one'));
        $this->host->hold = true;
        $this->take($this->room(Members::BOB, 'two'));
        $this->people->withdraw($this->members()->unnamed($this->senderOf(Members::BOB)));
        $this->host->release();
        $this->rest();

        self::assertNotContains('send s1 queue two for acc-02', $this->done());
        self::assertSame([Lang::t('channels.msteams.access.ended')], $this->said());
    }

    public function testSomebodyElsesRemovalDoesNotLoseAMessage(): void
    {
        $this->boot();
        $this->host->hold = true;
        $this->take($this->room(Members::BOB, 'one'), $this->room(Members::ALICE, 'two'));
        $this->people->withdraw($this->members()->unnamed($this->senderOf(Members::BOB)));
        $this->host->release();
        $this->rest();

        self::assertSame(['create', 'create', 'send s2 queue two for acc-01'], $this->done());
        self::assertSame([Lang::t('channels.msteams.access.ended')], $this->said(), 'for Bob, and nobody else');
    }

    private function members(): \CandyCode\Bundles\MsTeams\Access\MemberLookup
    {
        return (new \ReflectionProperty($this->door, 'members'))->getValue($this->door);
    }

    private function senderOf(string $who): \CandyCode\Bundles\MsTeams\Access\Sender
    {
        return \CandyCode\Bundles\MsTeams\Access\Sender::of($this->dm($who, '')) ?? self::fail('no sender');
    }
}
