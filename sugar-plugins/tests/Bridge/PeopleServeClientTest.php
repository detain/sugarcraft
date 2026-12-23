<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Tests\Bridge;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use React\Promise\Deferred;
use React\Promise\PromiseInterface;
use SugarCraft\Plugins\Authorization\Place;
use SugarCraft\Plugins\Bridge\AccessRefused;
use SugarCraft\Plugins\Bridge\ServeClient;
use SugarCraft\Plugins\Host\AuthorizesSessions;
use SugarCraft\Plugins\Tests\Bridge\Support\AccessBench;
use SugarCraft\Plugins\Tests\Bridge\Support\FakeRefusedCall;
use SugarCraft\Plugins\Tests\Support\Scratch;

/** The one way from the chats of a bot with access control to the host. */
final class PeopleServeClientTest extends TestCase
{
    private string $dir;

    private AccessBench $bench;

    protected function setUp(): void
    {
        $this->dir = Scratch::dir('people');
        $this->bench = new AccessBench($this->dir);
    }

    protected function tearDown(): void
    {
        Scratch::remove($this->dir);
    }

    private static function outcome(PromiseInterface $promise): mixed
    {
        $outcome = 'pending';
        $keep = static function (mixed $settled) use (&$outcome): void {
            $outcome = $settled;
        };
        $promise->then($keep, $keep);

        return $outcome;
    }

    /** What only reads, and so may be asked for nobody. Everything else has to be refused. */
    private const READS = ['onEvent', 'onFollowResult', 'follow'];

    /** @return iterable<string, array{string, list<mixed>}> */
    public static function everythingThatActs(): iterable
    {
        foreach ((new \ReflectionClass(ServeClient::class))->getMethods() as $method) {
            if (!\in_array($method->getName(), [...self::READS, 'call'], true)) {
                $args = \array_fill(0, $method->getNumberOfRequiredParameters(), 'x');
                yield $method->getName() => [$method->getName(), $args];
            }
        }
        yield 'a command' => ['call', ['command.exec', ['sessionId' => 's1', 'name' => 'model']]];
        yield 'a method nobody knows' => ['call', ['session.wipe', ['sessionId' => 's1']]];
    }

    /** @param list<mixed> $args */
    #[DataProvider('everythingThatActs')]
    public function testNothingIsDoneForNobody(string $method, array $args): void
    {
        self::assertInstanceOf(AccessRefused::class, self::outcome($this->bench->people->{$method}(...$args)));
        self::assertSame([], $this->bench->host->calls);
    }

    public function testReadingNeedsNobody(): void
    {
        self::assertSame(['status' => 'idle'], self::outcome($this->bench->people->call('session.get', ['sessionId' => 's1'])));
        self::assertSame(['items' => []], self::outcome($this->bench->people->call('permission.pending')));
    }

    public function testEveryCallIsMadeForThePersonOnceTheHostKnowsWhatTheyMayDo(): void
    {
        $alice = $this->bench->people->actingFor($this->bench->speaker('alice'));
        $alice->send('s1', 'hello');
        $alice->call('command.exec', ['sessionId' => 's1', 'name' => 'model']);
        $alice->respondPermission('s1', 'ask', 'once');
        $alice->cancel('s1');

        self::assertSame([
            'authorize s1 alice Read,Bash',
            'send s1 queue hello for alice',
            'exec s1 model for alice',
            'respond s1 ask once for alice',
            'cancel s1 for alice',
        ], $this->bench->host->calls);
    }

    public function testEachPersonActsUnderTheirOwnPolicyInEachSession(): void
    {
        $this->bench->people->actingFor($this->bench->speaker('alice'))->send('s1', 'a');
        $this->bench->people->actingFor($this->bench->speaker('bob'))->send('s1', 'b');
        $this->bench->people->actingFor($this->bench->speaker('bob'))->send('s2', 'c');

        self::assertSame([
            'authorize s1 alice Read,Bash', 'send s1 queue a for alice',
            'authorize s1 bob Read', 'send s1 queue b for bob',
            'authorize s2 bob Read', 'send s2 queue c for bob',
        ], $this->bench->host->calls);
    }

    public function testANewSessionIsGuardedBeforeAnybodyHearsOfIt(): void
    {
        $created = self::outcome($this->bench->people->actingFor($this->bench->speaker('bob'))->createSession('agent:x'));

        self::assertSame(['id' => 's1'], $created);
        self::assertSame(['create', 'authorize s1 bob Read'], $this->bench->host->calls);
    }

    public function testAPersonTheHostForgotIsAuthorizedAgainOnce(): void
    {
        $bob = $this->bench->people->actingFor($this->bench->speaker('bob'));
        $bob->send('s1', 'one');
        $this->bench->host->calls = [];
        $this->bench->host->forgets = 1;
        $bob->send('s1', 'two');

        self::assertSame(['unknown send s1 queue two', 'authorize s1 bob Read', 'send s1 queue two for bob'], $this->bench->host->calls);
    }

    public function testAHostThatForgetsTwiceIsNotAskedAThirdTime(): void
    {
        $this->bench->host->forgets = 5;
        $outcome = self::outcome($this->bench->people->actingFor($this->bench->speaker('bob'))->send('s1', 'one'));

        self::assertInstanceOf(FakeRefusedCall::class, $outcome);
        self::assertSame(3, $this->bench->host->forgets);
    }

    public function testAnotherRefusalOfTheHostIsPassedOnAsItIs(): void
    {
        $this->bench->host->refuses = new FakeRefusedCall(AuthorizesSessions::DENIED, 'You may not.');
        $outcome = self::outcome($this->bench->people->actingFor($this->bench->speaker('bob'))->send('s1', 'one'));

        self::assertSame($this->bench->host->refuses, $outcome);
        self::assertCount(2, $this->bench->host->calls);
    }

    public function testCallsOfOneSessionKeepTheirOrderWhileSomebodyIsBeingAuthorized(): void
    {
        $alice = $this->bench->people->actingFor($this->bench->speaker('alice'));
        $alice->send('s1', 'first');
        $this->bench->host->hold = true;
        $this->bench->people->actingFor($this->bench->speaker('bob'))->send('s1', 'second');
        $alice->send('s1', 'third');
        $alice->send('s2', 'elsewhere');
        self::assertNotContains('send s1 queue third for alice', $this->bench->host->calls);
        $this->bench->host->release();

        $sends = \array_values(\array_filter($this->bench->host->calls, static fn (string $call): bool => \str_starts_with($call, 'send s1')));
        self::assertSame(['send s1 queue first for alice', 'send s1 queue second for bob', 'send s1 queue third for alice'], $sends);
    }

    public function testWhatAPersonMayDoIsAskedAgainWhenTheAnswerRanOut(): void
    {
        $bob = $this->bench->people->actingFor($this->bench->speaker('bob'));
        $this->bench->now += AccessBench::CACHE_SECONDS;
        $this->bench->directory['bob'] = [];

        self::assertInstanceOf(AccessRefused::class, self::outcome($bob->send('s1', 'late')));
        self::assertSame([], $this->bench->host->calls);
    }

    /** @return iterable<string, array{null|list<string>, string}> */
    public static function changes(): iterable
    {
        yield 'removed' => [[], 'nothing'];
        yield 'the directory is down' => [null, 'nothing'];
        yield 'another profile' => [['role:reader'], 'Read'];
    }

    /** @param null|list<string> $grants */
    #[DataProvider('changes')]
    public function testARunningTurnIsHeldToWhatThePersonMayDoNow(?array $grants, string $tools): void
    {
        $this->bench->people->actingFor($this->bench->speaker('alice'))->send('s1', 'work');
        $this->bench->host->push('s1', 'session.status', ['status' => 'busy']);
        $this->bench->host->calls = [];
        $this->bench->directory['alice'] = $grants;

        $this->bench->loop->tick();
        self::assertSame([], $this->bench->host->calls, 'the last answer still counts');
        $this->bench->now += AccessBench::CACHE_SECONDS;
        $this->bench->loop->tick();

        self::assertSame(["authorize s1 alice {$tools}"], $this->bench->host->calls);
        self::assertTrue($this->bench->people->endedByAccess('s1'));
        self::assertFalse($this->bench->people->endedByAccess('s1'), 'told once');
    }

    public function testNobodyIsLookedUpWhileNothingRuns(): void
    {
        $alice = $this->bench->speaker('alice');
        self::assertSame([], $this->bench->loop->periodic());

        $this->bench->people->actingFor($alice)->send('s1', 'work');
        self::assertCount(1, $this->bench->loop->periodic());
        self::assertLessThanOrEqual(AccessBench::CACHE_SECONDS, $this->bench->loop->periodic()[0]->getInterval());
        $this->bench->host->push('s1', 'session.status', ['status' => 'idle']);
        self::assertSame([], $this->bench->loop->periodic());

        $this->bench->host->push('s1', 'turn.started');
        self::assertCount(1, $this->bench->loop->periodic(), 'also a turn nobody here asked for');
        $this->bench->host->push('s1', 'session.status', ['status' => 'idle']);
        self::assertSame([], $this->bench->loop->periodic());
    }

    public function testARemovedPersonLosesEverySessionAndNobodyElseDoes(): void
    {
        foreach (['s1', 's2'] as $session) {
            $this->bench->people->actingFor($this->bench->speaker('alice'))->send($session, 'a');
            $this->bench->people->actingFor($this->bench->speaker('bob'))->send($session, 'b');
        }
        $this->bench->host->calls = [];
        $this->bench->people->withdraw(AccessBench::person('alice'));
        $this->bench->people->withdraw(AccessBench::person('alice'));

        self::assertSame(['authorize s1 alice nothing', 'authorize s2 alice nothing'], $this->bench->host->calls);
    }

    /** The answer of the directory may still be good when Teams does not say any more who somebody is. */
    public function testAMessageFromBeforeARemovalIsNotSentAfterIt(): void
    {
        $before = $this->bench->people->actingFor($this->bench->speaker('alice'));
        $this->bench->people->withdraw(AccessBench::person('alice'));

        self::assertInstanceOf(AccessRefused::class, self::outcome($before->send('s1', 'late')));
        self::assertSame([], $this->bench->host->calls);
        $this->bench->people->actingFor($this->bench->speaker('alice'))->send('s1', 'let in again');
        self::assertContains('send s1 queue let in again for alice', $this->bench->host->calls);
    }

    public function testARemovalInOnePlaceLeavesTheOther(): void
    {
        $dm = $this->bench->people->actingFor($this->bench->speaker('alice', Place::Dm));
        $room = $this->bench->people->actingFor($this->bench->speaker('alice', Place::Room));
        $this->bench->people->withdraw(AccessBench::person('alice'), Place::Room);

        self::assertInstanceOf(AccessRefused::class, self::outcome($room->send('s1', 'x')));
        self::assertIsArray(self::outcome($dm->send('s2', 'x')));
    }

    public function testARemovalWhileSomebodyIsBeingAuthorizedWins(): void
    {
        $alice = $this->bench->people->actingFor($this->bench->speaker('alice'));
        $this->bench->host->hold = true;
        $answer = $alice->send('s1', 'work');
        $this->bench->people->withdraw(AccessBench::person('alice'));
        $this->bench->host->release();

        self::assertInstanceOf(AccessRefused::class, self::outcome($answer));
        self::assertSame(['authorize s1 alice Read,Bash', 'authorize s1 alice nothing'], $this->bench->host->calls);
    }

    /** An older message must not bring back what a former address was allowed. */
    public function testAnOlderMessageIsJudgedByWhoItsSenderIsNow(): void
    {
        $old = $this->bench->speaker('alice');
        $person = new \SugarCraft\Plugins\Authorization\PersonIdentity('msteams', 't', 'alice', 'other@example.com');
        $decision = self::outcome($this->bench->gate->authorize($person, Place::Room));
        $this->bench->people->admit($person, Place::Room, $decision, $old->recheck);
        $lookups = \count($this->bench->lookups);
        $this->bench->people->actingFor($old)->send('s1', 'x');

        self::assertCount($lookups, $this->bench->lookups);
        self::assertNotNull($this->bench->gate->current($person, Place::Room));
    }

    public function testTheEndOfTheBotEndsWhatRunsAndLetsNothingStart(): void
    {
        $alice = $this->bench->people->actingFor($this->bench->speaker('alice'));
        $alice->send('s1', 'work');
        $this->bench->host->push('s1', 'session.status', ['status' => 'busy']);
        $this->bench->host->calls = [];
        $this->bench->people->close();
        $outcome = self::outcome($alice->send('s1', 'more'));
        $this->bench->people->close();

        self::assertInstanceOf(AccessRefused::class, $outcome);
        self::assertSame(['authorize s1 alice nothing'], $this->bench->host->calls);
        self::assertSame([], $this->bench->loop->periodic());
        self::assertFalse($this->bench->people->endedByAccess('s1'), 'nobody is told while the bot stops');
    }

    /** A session whose events don't arrive runs all the same. */
    #[DataProvider('admissions')]
    public function testWorkIsWatchedWithoutAnEventThatItStarted(string $admitted, string $status, bool $watched): void
    {
        $this->bench->host->admitted = $admitted;
        $this->bench->host->status = $status;
        $this->bench->people->actingFor($this->bench->speaker('alice'))->send('s1', 'work');
        self::assertCount($watched ? 1 : 0, $this->bench->loop->periodic());

        $this->bench->host->calls = [];
        $this->bench->directory['alice'] = [];
        $this->bench->now += AccessBench::CACHE_SECONDS;
        $this->bench->loop->tick();
        self::assertSame($watched ? ['authorize s1 alice nothing'] : [], $this->bench->host->calls);

        $this->bench->host->push('s1', 'session.status', ['status' => 'idle']);
        self::assertSame([], $this->bench->loop->periodic());
    }

    /** @return iterable<string, array{string, string, bool}> */
    public static function admissions(): iterable
    {
        yield 'a turn' => ['started', 'idle', true];
        yield 'behind another one' => ['queued', 'busy', true];
        yield 'into another one' => ['steered', 'busy', true];
        yield 'a command that was done at once' => ['handled', 'idle', false];
        yield 'a command that goes on' => ['handled', 'busy', true];
    }

    public function testWhatTheHostRefusedLeavesNothingToWatch(): void
    {
        $this->bench->host->refuses = new FakeRefusedCall(AuthorizesSessions::DENIED);
        $alice = $this->bench->people->actingFor($this->bench->speaker('alice'));
        self::assertInstanceOf(FakeRefusedCall::class, self::outcome($alice->send('s1', 'work')));
        self::assertSame([], $this->bench->loop->periodic());

        $this->bench->host->push('s1', 'turn.started');
        self::assertInstanceOf(FakeRefusedCall::class, self::outcome($alice->send('s1', 'more')));
        self::assertCount(1, $this->bench->loop->periodic(), 'the turn that ran before goes on');
    }

    public function testAnAnswerThatEndedBeforeItsAdmissionWasReportedIsNotWatched(): void
    {
        $this->bench->host->during = fn () => $this->bench->host->push('s1', 'session.status', ['status' => 'idle']);
        $this->bench->people->actingFor($this->bench->speaker('alice'))->send('s1', 'work');

        self::assertSame([], $this->bench->loop->periodic());
    }

    public function testAFullRoomIsNotLookedUpAllAtOnce(): void
    {
        for ($i = 0; $i < 9; $i++) {
            $this->bench->directory["p{$i}"] = ['role:reader'];
            $this->bench->people->actingFor($this->bench->speaker("p{$i}"))->send('s1', 'x');
        }
        $this->bench->host->push('s1', 'turn.started');
        $this->bench->now += AccessBench::CACHE_SECONDS;
        $this->bench->lookups = [];
        $slow = $this->bench->slow = new Deferred();
        $this->bench->loop->tick();
        $this->bench->loop->tick();
        self::assertSame(['p8', 'p7', 'p6', 'p5'], $this->bench->lookups, 'the last to write first');

        $this->bench->slow = null;
        $slow->resolve(null);
        self::assertCount(9, \array_unique($this->bench->lookups));
    }
}
