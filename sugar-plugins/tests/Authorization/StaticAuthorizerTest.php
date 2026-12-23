<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Tests\Authorization;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Plugins\Authorization\AuthorizerFailure;
use SugarCraft\Plugins\Authorization\AuthorizerException;
use SugarCraft\Plugins\Authorization\AuthorizerAnswer;
use SugarCraft\Plugins\Authorization\InvalidShapeException;
use SugarCraft\Plugins\Authorization\PersonIdentity;
use SugarCraft\Plugins\Authorization\StaticAuthorizer;

final class StaticAuthorizerTest extends TestCase
{
    public function testAnswersNobodyOnceItIsClosed(): void
    {
        $authorizer = StaticAuthorizer::fromList([['email' => 'jane@example.com', 'account' => '42', 'grants' => []]]);
        $authorizer->close();
        $failure = null;
        $authorizer->authorize(new PersonIdentity('msteams', 't', 'u', 'jane@example.com'), null)->catch(
            static function (AuthorizerException $e) use (&$failure): void {
                $failure = $e->failure;
            },
        );

        self::assertSame(AuthorizerFailure::Stopped, $failure);
    }

    private const PEOPLE = [
        ['email' => 'Jane@Example.com', 'account' => '1', 'label' => 'Jane', 'grants' => ['role:staff']],
        ['userId' => 'u-2', 'account' => '2', 'grants' => []],
        ['userId' => 'u-3', 'email' => 'joe@example.com', 'account' => '3', 'grants' => ['role:support']],
    ];

    /** @return iterable<string, array{string, ?string, ?string}> */
    public static function senders(): iterable
    {
        yield 'by address, whatever its case' => ['u-1', 'jane@EXAMPLE.com', '1'];
        yield 'by user id' => ['u-2', 'other@example.com', '2'];
        yield 'by both' => ['u-3', 'joe@example.com', '3'];
        yield 'only the address of two' => ['u-9', 'joe@example.com', null];
        yield 'only the user id of two' => ['u-3', 'other@example.com', null];
        yield 'two entries match' => ['u-2', 'jane@example.com', null];
        yield 'user id in another case' => ['U-2', 'other@example.com', null];
        yield 'nobody' => ['u-9', 'other@example.com', null];
        yield 'no address' => ['u-9', null, null];
    }

    #[DataProvider('senders')]
    public function testFindsExactlyOnePerson(string $userId, ?string $email, ?string $account): void
    {
        $answer = null;
        StaticAuthorizer::fromList(self::PEOPLE)
            ->authorize(new PersonIdentity('msteams', 't', $userId, $email), null)
            ->then(static function (AuthorizerAnswer $a) use (&$answer): void {
                $answer = $a;
            });

        self::assertNotNull($answer);
        self::assertSame($account !== null, $answer->allowed);
        self::assertSame((string) $account, $answer->account);
    }

    /** @return iterable<string, array{array<mixed>, string}> */
    public static function badLists(): iterable
    {
        yield 'entry is a string' => [['jane@example.com'], 'people[0]'];
        yield 'names nobody' => [[['account' => '1', 'grants' => []]], 'people[0]'];
        yield 'unusable address' => [[['email' => 'jane', 'account' => '1', 'grants' => []]], 'people[0].email'];
        yield 'account as a number' => [[['email' => 'jane@example.com', 'account' => 1, 'grants' => []]], 'people[0].account'];
        yield 'no grants' => [[['email' => 'jane@example.com', 'account' => '1']], 'people[0].grants'];
        yield 'unknown key' => [[['mail' => 'jane@example.com', 'account' => '1', 'grants' => []]], 'people[0].mail'];
        yield 'same address twice' => [[
            ['email' => 'jane@example.com', 'account' => '1', 'grants' => []],
            ['email' => 'JANE@example.com', 'account' => '2', 'grants' => []],
        ], 'people[1].email'];
        yield 'same account twice' => [[
            ['email' => 'jane@example.com', 'account' => '1', 'grants' => []],
            ['userId' => 'u-1', 'account' => '1', 'grants' => []],
        ], 'people[1].account'];
    }

    /** @param array<mixed> $people */
    #[DataProvider('badLists')]
    public function testABrokenListIsRefused(array $people, string $path): void
    {
        try {
            StaticAuthorizer::fromList($people);
            self::fail('accepted a broken list');
        } catch (InvalidShapeException $e) {
            self::assertSame($path, $e->path);
            self::assertStringNotContainsStringIgnoringCase('jane@', $e->getMessage());
        }
    }
}
