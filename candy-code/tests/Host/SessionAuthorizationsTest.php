<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Host;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Host\ChatApproval;
use SugarCraft\Code\Host\SessionAuthorization;
use SugarCraft\Code\Host\SessionAuthorizations;
use SugarCraft\Code\Permissions\PolicyPathGrants;
use SugarCraft\Code\Permissions\SessionPermissionMemo;
use SugarCraft\Code\Tests\Host\Support\GuardedSession;
use SugarCraft\Plugins\Authorization\AccessPolicy;
use SugarCraft\Plugins\Authorization\ApproveLevel;
use SugarCraft\Plugins\Authorization\Principal;

final class SessionAuthorizationsTest extends TestCase
{
    public function testAPersonIsFoundByTheirIdAlone(): void
    {
        $people = new SessionAuthorizations();
        [$jane, $before] = $people->authorize(GuardedSession::person('Jane'), GuardedSession::policy());
        [$john] = $people->authorize(GuardedSession::person('John'), GuardedSession::policy());

        self::assertNull($before);
        self::assertNotSame($jane->id, $john->id);
        self::assertSame($jane, $people->find($jane->id));
        self::assertNull($people->find(null));
        self::assertNull($people->find($jane->principal->id));
    }

    public function testWhatWasGrantedLastsAsLongAsThePolicy(): void
    {
        $people = new SessionAuthorizations();
        [$jane] = $people->authorize(GuardedSession::person('Jane'), GuardedSession::policy(['Read']));
        $grants = SessionPermissionMemo::new();
        $people->replace($jane->withGrants($grants, PolicyPathGrants::new()));

        [$same] = $people->authorize(GuardedSession::person('Jane'), GuardedSession::policy(['Read']));
        self::assertSame([$jane->id, $grants], [$same->id, $same->grants]);

        [$less, $before] = $people->authorize(GuardedSession::person('Jane'), GuardedSession::policy());
        self::assertSame([$jane->id, $same], [$less->id, $before]);
        self::assertNotSame($grants, $less->grants);
    }

    public function testAnotherAccountIsAnotherPerson(): void
    {
        $people = new SessionAuthorizations();
        [$jane] = $people->authorize(GuardedSession::person('Jane'), GuardedSession::policy());
        [$other, $before] = $people->authorize(GuardedSession::person('Jane', 'somebody'), GuardedSession::policy());

        self::assertSame($jane, $before);
        self::assertNotSame($jane->id, $other->id);
        self::assertNull($people->find($jane->id));
        $people->replace($jane);
        self::assertNull($people->find($jane->id), 'who is gone does not come back with an answer that was under way');
    }

    /** @return iterable<string, array{Principal, AccessPolicy, bool}> */
    public static function descriptions(): iterable
    {
        yield 'the same' => [GuardedSession::person('Jane'), GuardedSession::policy(['Read']), false];
        yield 'another name' => [new Principal('example', 'user-jane', 'account-jane', 'J.'), GuardedSession::policy(['Read']), false];
        yield 'another account' => [GuardedSession::person('Jane', 'somebody'), GuardedSession::policy(['Read']), true];
        yield 'another policy' => [GuardedSession::person('Jane'), GuardedSession::policy(['Read', 'Edit']), true];
    }

    #[DataProvider('descriptions')]
    public function testWhetherTheirWorkIsJudgedDifferentlyNow(Principal $principal, AccessPolicy $policy, bool $differs): void
    {
        self::assertSame($differs, SessionAuthorization::new($principal, $policy)->differsFrom(SessionAuthorization::new(GuardedSession::person('Jane'), GuardedSession::policy(['Read']))));
    }

    public function testThePolicySaysWhatTheyMayTypeAndAnswer(): void
    {
        $jane = SessionAuthorization::new(GuardedSession::person('Jane'), GuardedSession::policy(commands: ['new']));

        self::assertTrue($jane->allowsCommand('NEW'));
        self::assertFalse($jane->allowsCommand('model'));
        self::assertFalse($jane->allowsCommand(''));
        self::assertSame(ChatApproval::None, $jane->approval());
        self::assertSame(ChatApproval::Named, SessionAuthorization::new(GuardedSession::person('Jane'), GuardedSession::policy(approve: ApproveLevel::Any))->approval());
    }
}
