<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Tests\Authorization;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use React\EventLoop\LoopInterface;
use React\EventLoop\StreamSelectLoop;
use React\EventLoop\TimerInterface;
use React\Promise\Deferred;
use React\Promise\PromiseInterface;
use SugarCraft\Plugins\Authorization\AccessDecision;
use SugarCraft\Plugins\Authorization\AccessOutcome;
use SugarCraft\Plugins\Authorization\AccessReason;
use SugarCraft\Plugins\Authorization\AccountPins;
use SugarCraft\Plugins\Authorization\AuthorizationConfig;
use SugarCraft\Plugins\Authorization\AuthorizationGate;
use SugarCraft\Plugins\Authorization\AuthorizerAnswer;
use SugarCraft\Plugins\Authorization\AuthorizerException;
use SugarCraft\Plugins\Authorization\AuthorizerFailure;
use SugarCraft\Plugins\Authorization\AuthorizerInterface;
use SugarCraft\Plugins\Authorization\PersonAccess;
use SugarCraft\Plugins\Authorization\PersonIdentity;
use SugarCraft\Plugins\Authorization\Place;
use SugarCraft\Plugins\Tests\Support\Scratch;

/** Every lookup is answered by hand and the clock is a number, so nothing here waits. */
final class AuthorizationGateTest extends TestCase
{
    private string $dir;
    private float $now = 1000.0;
    private AccountPins $pins;

    /** @var list<array{person: PersonIdentity, pinned: ?string, answer: Deferred<AuthorizerAnswer>}> */
    private array $lookups = [];

    protected function setUp(): void
    {
        $this->dir = Scratch::dir('gate');
        $this->pins = AccountPins::open($this->dir . '/pins/account-pins.db');
    }

    protected function tearDown(): void
    {
        Scratch::remove($this->dir);
    }

    /** @param array<string, mixed> $change */
    private function gate(array $change = [], ?AuthorizerInterface $authorizer = null, ?LoopInterface $loop = null): AuthorizationGate
    {
        $config = AuthorizationConfig::fromArray($change + [
            'enabled' => true,
            'authorizer' => ['type' => 'static', 'people' => []],
            'cacheSeconds' => 300,
            'profiles' => [
                'reader' => ['tools' => ['Read'], 'modeCeiling' => 'auto'],
                'shell' => ['tools' => ['Bash'], 'dmOnly' => true],
            ],
            'assign' => [['grant' => 'role:staff', 'profile' => 'reader'], ['grant' => 'perm:shell', 'profile' => 'shell']],
        ]);
        $authorizer ??= new class (function (PersonIdentity $person, ?string $pinned): PromiseInterface {
            $answer = new Deferred();
            $this->lookups[] = ['person' => $person, 'pinned' => $pinned, 'answer' => $answer];

            return $answer->promise();
        }) implements AuthorizerInterface {
            public function __construct(private readonly \Closure $ask)
            {
            }

            public function authorize(PersonIdentity $person, ?string $pinnedAccount): PromiseInterface
            {
                return ($this->ask)($person, $pinnedAccount);
            }

            public function close(): void
            {
            }
        };

        return new AuthorizationGate($config, $authorizer, $this->pins, $loop ?? new StreamSelectLoop(), fn (): float => $this->now);
    }

    private static function person(string $userId = 'u-1', ?string $email = 'jane@example.com', bool $guest = false): PersonIdentity
    {
        return new PersonIdentity('msteams', 't', $userId, $email, null, 'Jane', $guest);
    }

    /** @param list<string> $grants */
    private static function yes(string $account = '42', array $grants = ['role:staff']): AuthorizerAnswer
    {
        return AuthorizerAnswer::allow($account, 'Jane', $grants);
    }

    /** @return \Closure(): ?AccessDecision the decision once there is one */
    private static function decisionOf(PromiseInterface $promise): \Closure
    {
        $decision = null;
        $promise->then(static function (AccessDecision $d) use (&$decision): void {
            $decision = $d;
        });

        return static function () use (&$decision): ?AccessDecision {
            return $decision;
        };
    }

    /** Asks, answers the one lookup that starts, and returns the decision. */
    private function decide(AuthorizationGate $gate, AuthorizerAnswer|\Throwable $answer, ?PersonIdentity $person = null, Place $place = Place::Dm): AccessDecision
    {
        $before = \count($this->lookups);
        $decision = self::decisionOf($gate->authorize($person ?? self::person(), $place));
        self::assertCount($before + 1, $this->lookups, 'expected one lookup');
        $this->answer($answer);

        return $decision() ?? self::fail('no decision');
    }

    private function answer(AuthorizerAnswer|\Throwable $answer): void
    {
        $deferred = $this->lookups[\array_key_last($this->lookups)]['answer'];
        $answer instanceof \Throwable ? $deferred->reject($answer) : $deferred->resolve($answer);
    }

    public function testAnAllowedPersonGetsAPrincipalAndAPolicyForThePlace(): void
    {
        $gate = $this->gate();
        $dm = $this->decide($gate, self::yes('42', ['role:staff', 'perm:shell']));
        $room = self::decisionOf($gate->authorize(self::person(), Place::Room))();

        self::assertTrue($dm->isAllowed());
        self::assertSame(AccessReason::Granted, $dm->reason);
        self::assertSame(['platform' => 'msteams', 'id' => 'u-1', 'account' => '42', 'label' => 'Jane'], $dm->principal?->toArray());
        self::assertSame(['Read', 'Bash'], $dm->policy?->tools);
        self::assertSame('auto', $dm->policy->modeCeiling->value);
        self::assertSame(['reader', 'shell'], $dm->profiles);
        self::assertSame(['Read'], $room?->policy?->tools);
        self::assertSame('default', $room->policy->modeCeiling->value);
        self::assertSame(['reader'], $room->profiles);
    }

    public function testAnswersAreReusedAndRunOutOnTime(): void
    {
        $gate = $this->gate();
        $this->decide($gate, self::yes());

        $this->now += 299.9;
        self::assertTrue(self::decisionOf($gate->authorize(self::person(), Place::Dm))()?->isAllowed());
        self::assertCount(1, $this->lookups);

        $this->now += 0.1;
        self::assertFalse($this->decide($gate, AuthorizerAnswer::refuse())->isAllowed());
    }

    public function testTheTimeOfTheLookupCountsAgainstTheCache(): void
    {
        $gate = $this->gate(['cacheSeconds' => 10]);
        $gate->authorize(self::person(), Place::Dm);
        $this->now += 4;
        $this->answer(self::yes());

        $this->now += 5.9;
        self::assertNotNull($gate->current(self::person(), Place::Dm));
        $this->now += 0.1;
        self::assertNull($gate->current(self::person(), Place::Dm));
    }

    public function testANoIsReusedForAMinute(): void
    {
        $gate = $this->gate();
        $refused = $this->decide($gate, AuthorizerAnswer::refuse());
        self::assertSame(AccessOutcome::Refused, $refused->outcome);
        self::assertSame(AccessReason::NotInDirectory, $refused->reason);
        self::assertNull($refused->policy);

        $this->now += 59;
        self::assertSame(AccessOutcome::Refused, self::decisionOf($gate->authorize(self::person(), Place::Dm))()?->outcome);
        self::assertCount(1, $this->lookups);
        $this->now += 1;
        self::assertTrue($this->decide($gate, self::yes())->isAllowed());
    }

    #[DataProvider('errors')]
    public function testAnErrorRefusesAndIsNotReused(\Throwable $error, ?AuthorizerFailure $failure): void
    {
        $gate = $this->gate();
        $decision = $this->decide($gate, $error);

        self::assertSame(AccessOutcome::Unavailable, $decision->outcome);
        self::assertSame($failure, $decision->failure);
        self::assertFalse($decision->isAllowed());
        self::assertNull($gate->current(self::person(), Place::Dm));
        self::assertTrue($this->decide($gate, self::yes())->isAllowed(), 'the next message asks again');
    }

    /** @return iterable<string, array{\Throwable, ?AuthorizerFailure}> */
    public static function errors(): iterable
    {
        yield 'timeout' => [new AuthorizerException(AuthorizerFailure::TimedOut), AuthorizerFailure::TimedOut];
        yield 'anything else' => [new \Error('broken'), null];
    }

    public function testAnAuthorizerThatThrowsOrAnswersNonsenseRefuses(): void
    {
        $gate = $this->gate([], new class () implements AuthorizerInterface {
            public function authorize(PersonIdentity $person, ?string $pinnedAccount): PromiseInterface
            {
                throw new \RuntimeException('broken');
            }

            public function close(): void
            {
            }
        });
        self::assertSame(AccessOutcome::Unavailable, self::decisionOf($gate->authorize(self::person(), Place::Dm))()?->outcome);

        $gate = $this->gate([], new class () implements AuthorizerInterface {
            public function authorize(PersonIdentity $person, ?string $pinnedAccount): PromiseInterface
            {
                return \React\Promise\resolve(true);
            }

            public function close(): void
            {
            }
        });
        self::assertSame(AccessOutcome::Unavailable, self::decisionOf($gate->authorize(self::person(), Place::Dm))()?->outcome);
    }

    public function testMessagesDuringALookupShareIt(): void
    {
        $gate = $this->gate();
        $first = self::decisionOf($gate->authorize(self::person(), Place::Dm));
        $second = self::decisionOf($gate->authorize(self::person(), Place::Room));
        $other = self::decisionOf($gate->authorize(self::person('u-2', 'joe@example.com'), Place::Dm));

        self::assertCount(2, $this->lookups, 'one per person');
        self::assertNull($first());
        $this->lookups[0]['answer']->resolve(self::yes());
        self::assertTrue($first()?->isAllowed());
        self::assertTrue($second()?->isAllowed());
        self::assertNull($other());
    }

    public function testAnotherAddressIsAskedAboutAfterTheRunningLookup(): void
    {
        $gate = $this->gate();
        $old = self::decisionOf($gate->authorize(self::person(), Place::Dm));
        $new = self::decisionOf($gate->authorize(self::person('u-1', 'jane.new@example.com'), Place::Dm));
        self::assertCount(1, $this->lookups);

        $this->lookups[0]['answer']->resolve(self::yes());
        self::assertSame(AuthorizerFailure::Outdated, $old()?->failure);
        self::assertNull($new());
        self::assertSame('jane.new@example.com', $this->lookups[1]['person']->email);
        $this->lookups[1]['answer']->resolve(AuthorizerAnswer::refuse());
        self::assertFalse($new()?->isAllowed());
    }

    /** @param array<string, mixed> $identity */
    #[DataProvider('identities')]
    public function testTheIdentityRulesRefuseWithoutALookup(PersonIdentity $person, array $identity, ?AccessReason $reason): void
    {
        $gate = $this->gate(['identity' => $identity]);
        $decision = self::decisionOf($gate->authorize($person, Place::Dm))();

        self::assertSame($reason, $decision?->reason);
        self::assertCount($reason === null ? 1 : 0, $this->lookups);
    }

    /** @return iterable<string, array{PersonIdentity, array<string, mixed>, ?AccessReason}> */
    public static function identities(): iterable
    {
        $upnGuest = new PersonIdentity('msteams', 't', 'u-1', 'jane@example.com', 'jane_example.net#EXT#@example.com');

        yield 'member' => [self::person(), [], null];
        yield 'guest' => [self::person(guest: true), [], AccessReason::Guest];
        yield 'guest by UPN' => [$upnGuest, [], AccessReason::Guest];
        yield 'guest where guests may' => [self::person(guest: true), ['allowGuests' => true], null];
        yield 'no address' => [self::person(email: null), [], AccessReason::NoEmail];
        yield 'look-alike letters' => [self::person(email: "j\u{0430}ne@example.com"), [], AccessReason::NoEmail];
        yield 'listed domain' => [self::person(email: 'JANE@EXAMPLE.COM'), ['emailDomains' => ['example.com']], null];
        yield 'other domain' => [self::person(email: 'jane@example.net'), ['emailDomains' => ['example.com']], AccessReason::EmailDomain];
        yield 'subdomain' => [self::person(email: 'jane@mail.example.com'), ['emailDomains' => ['example.com']], AccessReason::EmailDomain];
        yield 'domain as an ending' => [self::person(email: 'jane@badexample.com'), ['emailDomains' => ['example.com']], AccessReason::EmailDomain];
    }

    public function testAUserWhoTurnsUpWithAnotherAccountIsRefused(): void
    {
        $gate = $this->gate();
        $this->decide($gate, self::yes('42'));
        self::assertNull($this->lookups[0]['pinned']);

        $this->now += 300;
        $decision = $this->decide($gate, self::yes('43'));
        self::assertSame('42', $this->lookups[1]['pinned'], 'the authorizer is told the earlier account');
        self::assertSame(AccessOutcome::Refused, $decision->outcome);
        self::assertSame(AccessReason::OtherAccount, $decision->reason);
    }

    public function testAnAccountThatTurnsUpWithAnotherUserIsRefused(): void
    {
        $gate = $this->gate();
        $this->decide($gate, self::yes('42'));
        $decision = $this->decide($gate, self::yes('42'), self::person('u-2'));

        self::assertSame(AccessReason::OtherAccount, $decision->reason);
        self::assertNull($this->pins->accountOf('msteams', 't', 'u-2'));
    }

    public function testARemovedPinCountsWithTheNextMessage(): void
    {
        $gate = $this->gate();
        $this->decide($gate, self::yes('42'));
        $this->now += 300;
        self::assertSame(AccessReason::OtherAccount, $this->decide($gate, self::yes('43'))->reason);

        $this->pins->forget('msteams', 't', 'u-1');
        self::assertTrue($this->decide($gate, self::yes('43'))->isAllowed());
    }

    public function testPinsThatCannotBeReadRefuse(): void
    {
        $gate = $this->gate();
        $db = new \PDO('sqlite:' . $this->dir . '/pins/account-pins.db');
        $db->exec('DROP TABLE account_pins');

        self::assertSame(AccessOutcome::Unavailable, self::decisionOf($gate->authorize(self::person(), Place::Dm))()?->outcome);
    }

    public function testSomebodyWithoutAProfileIsRefused(): void
    {
        $gate = $this->gate();
        self::assertSame(AccessReason::NoProfile, $this->decide($gate, self::yes('42', ['role:other']))->reason);

        $this->now += 60;
        $dmOnly = $this->decide($gate, self::yes('42', ['perm:shell']), null, Place::Room);
        self::assertSame(AccessReason::NoProfile, $dmOnly->reason);
        self::assertNull($gate->current(self::person(), Place::Room));
        self::assertNotNull($gate->current(self::person(), Place::Dm));
    }

    public function testCurrentNeverStartsALookup(): void
    {
        $gate = $this->gate();
        self::assertNull($gate->current(self::person(), Place::Dm));
        self::assertCount(0, $this->lookups);

        $this->decide($gate, self::yes());
        self::assertTrue($gate->current(self::person(), Place::Dm)?->isAllowed());
        self::assertNull($gate->current(new PersonIdentity('msteams', 'other', 'u-1', 'jane@example.com'), Place::Dm));
        self::assertNull($gate->current(self::person('U-1'), Place::Dm));
        self::assertCount(1, $this->lookups);
    }

    public function testAListenerHearsWhatARecheckChanges(): void
    {
        $gate = $this->gate();
        $heard = [];
        $stop = $gate->onChange(static function (PersonIdentity $person, PersonAccess $access) use (&$heard): void {
            $heard[] = [$person->userId, $access->dm->outcome->value, $access->dm->policy?->tools];
        });
        $recheck = function (AuthorizerAnswer|\Throwable $answer) use ($gate): void {
            $this->now += 300;
            $this->decide($gate, $answer);
        };

        $this->decide($gate, self::yes());
        $recheck(self::yes());
        self::assertSame([], $heard, 'the first answer and the same answer change nothing');

        $recheck(self::yes('42', ['role:staff', 'perm:shell']));
        $recheck(AuthorizerAnswer::refuse());
        $recheck(AuthorizerAnswer::refuse());
        $recheck(self::yes());
        $recheck(new AuthorizerException(AuthorizerFailure::TimedOut));
        self::assertSame([
            ['u-1', 'allowed', ['Read', 'Bash']],
            ['u-1', 'refused', null],
            ['u-1', 'unavailable', null],
        ], $heard);

        $recheck(self::yes());
        $stop();
        $recheck(AuthorizerAnswer::refuse());
        self::assertCount(3, $heard);
    }

    public function testAPersonWhoBecomesAGuestLosesTheOldAnswerAtOnce(): void
    {
        $gate = $this->gate();
        $heard = 0;
        $gate->onChange(static function () use (&$heard): void {
            $heard++;
        });
        $this->decide($gate, self::yes());
        $gate->authorize(self::person(guest: true), Place::Dm);

        self::assertNull($gate->current(self::person(), Place::Dm));
        self::assertSame(1, $heard);
    }

    public function testAnAnswerCountsOnlyForThePersonItWasAskedAbout(): void
    {
        $gate = $this->gate(['identity' => ['allowGuests' => true, 'emailDomains' => ['example.com']]]);
        $this->decide($gate, self::yes());

        self::assertNotNull($gate->current(self::person(), Place::Dm));
        self::assertNull($gate->current(self::person(guest: true), Place::Dm));
        self::assertNull($gate->current(self::person(email: 'jane.new@example.com'), Place::Dm));
        self::assertNull($gate->current(self::person(email: null), Place::Dm));
        self::assertNotNull($gate->current(self::person(), Place::Dm), 'looking changes nothing');
    }

    public function testAGuestDoesNotGetTheAnswerOfAMember(): void
    {
        $gate = $this->gate(['identity' => ['allowGuests' => true]]);
        $this->decide($gate, self::yes());
        $decision = $this->decide($gate, AuthorizerAnswer::refuse(), self::person(guest: true));

        self::assertTrue($this->lookups[1]['person']->guest);
        self::assertFalse($decision->isAllowed());
    }

    public function testANewAddressEndsTheOldAnswerBeforeItsOwnLookupIsDone(): void
    {
        $gate = $this->gate();
        $this->decide($gate, self::yes());
        $gate->authorize(self::person(email: 'jane.new@example.com'), Place::Dm);

        self::assertNull($gate->current(self::person(), Place::Dm));
    }

    public function testALookupThatEndsAfterANewerRefusalIsNotKept(): void
    {
        $gate = $this->gate();
        $first = self::decisionOf($gate->authorize(self::person(), Place::Dm));
        self::assertSame(AccessReason::Guest, self::decisionOf($gate->authorize(self::person(guest: true), Place::Dm))()?->reason);
        $third = self::decisionOf($gate->authorize(self::person(), Place::Dm));

        $this->lookups[0]['answer']->resolve(self::yes());
        self::assertSame(AccessOutcome::Unavailable, $first()?->outcome);
        self::assertSame(AuthorizerFailure::Outdated, $first()->failure);
        self::assertNull($gate->current(self::person(), Place::Dm));
        self::assertNull($third(), 'a message after the refusal needs a lookup of its own');

        $this->lookups[1]['answer']->resolve(self::yes());
        self::assertTrue($third()?->isAllowed());
        self::assertNotNull($gate->current(self::person(), Place::Dm));
    }

    public function testALookupForAnOlderAddressIsNotKept(): void
    {
        $gate = $this->gate();
        $gate->authorize(self::person(), Place::Dm);
        $gate->authorize(self::person(email: 'jane.new@example.com'), Place::Dm);
        $this->lookups[0]['answer']->resolve(self::yes());

        self::assertNull($gate->current(self::person(), Place::Dm));
    }

    public function testAPersonRefusedDuringALookupDoesNotTakeTheAccount(): void
    {
        $gate = $this->gate();
        $gate->authorize(self::person(), Place::Dm);
        $gate->authorize(self::person(guest: true), Place::Dm);
        $this->lookups[0]['answer']->resolve(self::yes('42'));

        self::assertNull($this->pins->accountOf('msteams', 't', 'u-1'));
        self::assertTrue($this->decide($gate, self::yes('42'), self::person('u-2'))->isAllowed(), 'the owner of the account');
    }

    public function testTheAccountOfAnOlderAddressIsNotPinned(): void
    {
        $gate = $this->gate();
        $gate->authorize(self::person(), Place::Dm);
        $new = self::decisionOf($gate->authorize(self::person(email: 'jane.new@example.com'), Place::Dm));
        $this->lookups[0]['answer']->resolve(self::yes('42'));
        self::assertNull($this->pins->accountOf('msteams', 't', 'u-1'));

        self::assertNull($this->lookups[1]['pinned']);
        $this->lookups[1]['answer']->resolve(self::yes('43'));
        self::assertTrue($new()?->isAllowed());
        self::assertSame('43', $this->pins->accountOf('msteams', 't', 'u-1'));
    }

    public function testAnAddressSeenWithoutALookupAlsoEndsTheRunningOne(): void
    {
        foreach ([self::person(email: 'jane.new@example.com'), self::person(guest: true)] as $i => $seen) {
            $gate = $this->gate(['identity' => ['allowGuests' => true]]);
            $old = self::decisionOf($gate->authorize(self::person(), Place::Dm));
            self::assertNull($gate->current($seen, Place::Room));
            $this->lookups[2 * $i]['answer']->resolve(self::yes('42'));

            self::assertSame(AuthorizerFailure::Outdated, $old()?->failure);
            self::assertNull($this->pins->accountOf('msteams', 't', 'u-1'));
            self::assertTrue($this->decide($gate, self::yes('43'), $seen)->isAllowed());
            self::assertSame('43', $this->pins->accountOf('msteams', 't', 'u-1'));
            $this->pins->forget('msteams', 't', 'u-1');
        }
    }

    public function testAPersonSeenWithoutAnAddressLeavesTheLookupAlone(): void
    {
        $gate = $this->gate();
        $decision = self::decisionOf($gate->authorize(self::person(), Place::Dm));
        self::assertNull($gate->current(self::person(email: null), Place::Dm));
        self::assertNull($gate->current(self::person(), Place::Dm));
        self::assertNull($gate->current(self::person('u-2', 'jo@example.com'), Place::Dm));
        $this->lookups[0]['answer']->resolve(self::yes('42'));

        self::assertTrue($decision()?->isAllowed());
        self::assertSame('42', $this->pins->accountOf('msteams', 't', 'u-1'));
    }

    public function testAnOutdatedAnswerChangesNothingForTheListeners(): void
    {
        $gate = $this->gate();
        $heard = [];
        $gate->onChange(static function (PersonIdentity $person, PersonAccess $access) use (&$heard): void {
            $heard[] = $access->dm->outcome;
        });
        $this->decide($gate, self::yes());
        $this->now += 300;
        $gate->authorize(self::person(), Place::Dm);
        $gate->authorize(self::person(email: 'jane.new@example.com'), Place::Dm);
        $this->lookups[1]['answer']->resolve(AuthorizerAnswer::refuse());
        self::assertSame([], $heard, 'the lookup for the new address decides');

        $this->lookups[2]['answer']->resolve(AuthorizerAnswer::refuse());
        self::assertSame([AccessOutcome::Refused], $heard);
    }

    public function testClosingEndsEveryLookupAndLetsNobodyInAnyMore(): void
    {
        $timers = 0;
        $loop = $this->createStub(LoopInterface::class);
        $loop->method('addTimer')->willReturnCallback(function () use (&$timers): TimerInterface {
            $timers++;

            return $this->createStub(TimerInterface::class);
        });
        $loop->method('cancelTimer')->willReturnCallback(static function () use (&$timers): void {
            $timers--;
        });
        $gate = $this->gate([], null, $loop);
        $heard = 0;
        $gate->onChange(static function () use (&$heard): void {
            $heard++;
        });
        $this->decide($gate, self::yes('41'), self::person('u-0'));
        $asked = self::decisionOf($gate->authorize(self::person(), Place::Dm));
        $waiting = self::decisionOf($gate->authorize(self::person(email: 'jane.new@example.com'), Place::Dm));
        self::assertSame(1, $timers);

        $gate->close();
        $gate->close();
        foreach ([$asked(), $waiting(), self::decisionOf($gate->authorize(self::person('u-0'), Place::Dm))()] as $decision) {
            self::assertSame(AccessOutcome::Unavailable, $decision?->outcome);
            self::assertSame(AuthorizerFailure::Stopped, $decision->failure);
        }
        self::assertNull($gate->current(self::person('u-0'), Place::Dm));
        self::assertCount(2, $this->lookups, 'nobody is asked about any more');
        self::assertSame([0, 0], [$timers, $heard]);
    }

    public function testAnAnswerThatComesWithOrAfterTheCloseIsNotPinned(): void
    {
        // An authorizer that answers what it still can when it is closed.
        $authorizer = new class () implements AuthorizerInterface {
            /** @var Deferred<AuthorizerAnswer> */
            public Deferred $answer;

            public function authorize(PersonIdentity $person, ?string $pinnedAccount): PromiseInterface
            {
                $this->answer = new Deferred(fn () => $this->close());

                return $this->answer->promise();
            }

            public function close(): void
            {
                $this->answer->resolve(AuthorizerAnswer::allow('42', 'Jane', ['role:staff']));
            }
        };
        $gate = $this->gate([], $authorizer);
        $decision = self::decisionOf($gate->authorize(self::person(), Place::Dm));
        $gate->close();

        self::assertSame(AccessOutcome::Unavailable, $decision()?->outcome);
        self::assertNull($this->pins->accountOf('msteams', 't', 'u-1'));
    }

    public function testAnAuthorizerThatNeverAnswersIsGivenUp(): void
    {
        $timers = [];
        $loop = $this->createStub(LoopInterface::class);
        $loop->method('addTimer')->willReturnCallback(function (float $seconds, callable $do) use (&$timers): TimerInterface {
            $timers[] = [$seconds, $do];

            return $this->createStub(TimerInterface::class);
        });
        $gate = $this->gate([
            'authorizer' => ['type' => 'http', 'url' => 'https://directory.example.com/', 'timeoutSeconds' => 7],
        ], null, $loop);
        $decision = self::decisionOf($gate->authorize(self::person(), Place::Dm));

        self::assertCount(1, $timers);
        self::assertGreaterThan(7.0, $timers[0][0], 'the authorizer ends its own lookup first');
        $timers[0][1]();
        self::assertSame(AccessOutcome::Unavailable, $decision()?->outcome);
        self::assertSame(AuthorizerFailure::TimedOut, $decision()->failure);

        $this->lookups[0]['answer']->resolve(self::yes());
        self::assertNull($gate->current(self::person(), Place::Dm), 'an answer that is too late does not count');
        self::assertNull($this->pins->accountOf('msteams', 't', 'u-1'));
        $gate->authorize(self::person(), Place::Dm);
        self::assertCount(2, $this->lookups, 'the next message asks again');
    }

    public function testSomebodyWhoGetsInNowhereIsNotTiedToAnAccount(): void
    {
        $gate = $this->gate();
        $this->decide($gate, self::yes('42', ['role:other']));
        self::assertNull($this->pins->accountOf('msteams', 't', 'u-1'));

        self::assertTrue($this->decide($gate, self::yes('42'), self::person('u-2'))->isAllowed());
        $this->now += 60;
        self::assertSame(AccessReason::OtherAccount, $this->decide($gate, self::yes('42', ['role:other']))->reason);
    }

    public function testAFaultyListenerDoesNotKeepTheDecisionBack(): void
    {
        $gate = $this->gate();
        $gate->onChange(static fn () => throw new \RuntimeException('broken'));
        $this->decide($gate, self::yes());
        $this->now += 300;

        self::assertSame(AccessOutcome::Refused, $this->decide($gate, AuthorizerAnswer::refuse())->outcome);
    }

    public function testBuildsTheConfiguredAuthorizer(): void
    {
        $gate = AuthorizationGate::fromConfig(AuthorizationConfig::fromArray([
            'enabled' => true,
            'authorizer' => ['type' => 'static', 'people' => [['email' => 'jane@example.com', 'account' => '42', 'grants' => []]]],
            'profiles' => ['reader' => []],
            'defaultProfile' => 'reader',
        ]), $this->pins, new StreamSelectLoop());

        self::assertTrue(self::decisionOf($gate->authorize(self::person(), Place::Room))()?->isAllowed());
        self::assertFalse(self::decisionOf($gate->authorize(self::person('u-2', 'joe@example.com'), Place::Room))()?->isAllowed());
    }

    public function testThereIsNoGateWhileAccessControlIsOff(): void
    {
        $this->expectException(\LogicException::class);
        AuthorizationGate::fromConfig(AuthorizationConfig::fromArray(null), $this->pins, new StreamSelectLoop());
    }
}
