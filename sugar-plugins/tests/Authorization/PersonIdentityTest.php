<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Tests\Authorization;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Plugins\Authorization\AuthorizerRequest;
use SugarCraft\Plugins\Authorization\EmailAddress;
use SugarCraft\Plugins\Authorization\InvalidShapeException;
use SugarCraft\Plugins\Authorization\PersonIdentity;

final class PersonIdentityTest extends TestCase
{
    /** @return iterable<string, array{string, ?string}> */
    public static function addresses(): iterable
    {
        yield 'plain' => ['jane@example.com', 'jane@example.com'];
        yield 'upper case' => ['Jane@Example.COM', 'jane@example.com'];
        yield 'apostrophe and plus are legal' => ["jane.o'neil+x@example.com", "jane.o'neil+x@example.com"];
        yield 'Kelvin sign is not a k' => ["\u{212A}ate@example.com", null];
        yield 'accented letter' => ['jané@example.com', null];
        yield 'cyrillic a in the domain' => ["jane@ex\u{0430}mple.com", null];
        yield 'zero-width space' => ["jane\u{200B}@example.com", null];
        yield 'space around' => [' jane@example.com', null];
        yield 'trailing line break' => ["jane@example.com\n", null];
        yield 'two addresses' => ['jane@example.com,joe@example.com', null];
        yield 'two at signs' => ['jane@example.net@example.com', null];
        yield 'quoted part' => ['"jane@example.net"@example.com', null];
        yield 'display form' => ['Jane <jane@example.com>', null];
        yield 'no domain' => ['jane@', null];
        yield 'host without a dot' => ['jane@localhost', null];
        yield 'not an address' => ['jane', null];
        yield 'empty' => ['', null];
        yield 'too long' => [\str_repeat('a', 250) . '@example.com', null];
    }

    #[DataProvider('addresses')]
    public function testAnAddressIsOnePlainSpellingOrNone(string $given, ?string $kept): void
    {
        self::assertSame($kept, EmailAddress::normalize($given));
        self::assertSame($kept, (new PersonIdentity('msteams', 't', 'u', $given))->email);
    }

    public function testAGuestIsRecognizedByFlagOrByUpn(): void
    {
        $guest = static fn (?string $upn, bool $flag): bool => (new PersonIdentity('msteams', 't', 'u', null, $upn, '', $flag))->guest;

        self::assertFalse($guest('jane@example.com', false));
        self::assertTrue($guest('jane@example.com', true));
        self::assertTrue($guest('jane_example.net#EXT#@example.com', false));
        self::assertTrue($guest('jane_example.net#ext#@example.com', false));
        self::assertTrue($guest("jane_example.net#EXT#@example.com\n", false), 'an unusable UPN still marks a guest');
    }

    public function testAGuidIsTheSamePersonInCapitals(): void
    {
        $guid = 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeee01';
        $person = new PersonIdentity('msteams', \strtoupper($guid), \strtoupper($guid), 'jane@example.com');

        self::assertSame([$guid, $guid], [$person->tenantId, $person->userId]);
        self::assertSame('U-1', (new PersonIdentity('other', 'T', 'U-1', null))->userId, 'any other id is compared letter by letter');
    }

    public function testKeysOfDifferentPeopleDiffer(): void
    {
        $key = static fn (string $p, string $t, string $u): string => (new PersonIdentity($p, $t, $u, null))->key();

        self::assertNotSame($key('msteams', 't1', 'u'), $key('msteams', 't', '1u'));
        self::assertNotSame($key('msteams', 't', 'u'), $key('discord', 't', 'u'));
        self::assertNotSame($key('msteams', 't', 'U'), $key('msteams', 't', 'u'));
    }

    #[DataProvider('badIds')]
    public function testIdsMustBeUsable(string $platform, string $tenant, string $user): void
    {
        $this->expectException(InvalidShapeException::class);
        new PersonIdentity($platform, $tenant, $user, 'jane@example.com');
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function badIds(): iterable
    {
        yield 'no platform' => ['', 't', 'u'];
        yield 'no tenant' => ['msteams', '', 'u'];
        yield 'no user' => ['msteams', 't', ''];
        yield 'NUL in the tenant' => ['msteams', "t\0u", 'x'];
    }

    public function testTheRequestCarriesEveryFieldAndReadsBack(): void
    {
        $person = new PersonIdentity('msteams', 't-1', 'u-1', 'Jane@Example.com', 'jane@example.com', "Jane\n\"; DROP", false);
        $json = (new AuthorizerRequest($person, '42'))->toJson();

        self::assertSame([
            'version' => 1, 'platform' => 'msteams', 'tenantId' => 't-1', 'userId' => 'u-1',
            'email' => 'jane@example.com', 'upn' => 'jane@example.com', 'name' => 'Jane "; DROP',
            'guest' => false, 'pinnedAccount' => '42',
        ], \json_decode($json, true));
        self::assertSame($json, AuthorizerRequest::fromJson($json)->toJson());

        $bare = (new AuthorizerRequest(new PersonIdentity('msteams', 't', 'u', null), null))->toJson();
        self::assertSame($bare, AuthorizerRequest::fromJson($bare)->toJson());
    }

    #[DataProvider('badRequests')]
    public function testABrokenRequestIsRefused(string $json): void
    {
        $this->expectException(InvalidShapeException::class);
        AuthorizerRequest::fromJson($json);
    }

    /** @return iterable<string, array{string}> */
    public static function badRequests(): iterable
    {
        $good = \json_decode((new AuthorizerRequest(new PersonIdentity('msteams', 't', 'u', 'jane@example.com'), null))->toJson(), true);
        yield 'empty' => [''];
        yield 'not json' => ['jane@example.com'];
        yield 'list' => ['[]'];
        yield 'other version' => [(string) \json_encode(['version' => 2] + $good)];
        yield 'extra key' => [(string) \json_encode($good + ['admin' => true])];
        yield 'email is a list' => [(string) \json_encode(['email' => ['a@example.com']] + $good)];
        yield 'guest is a string' => [(string) \json_encode(['guest' => 'no'] + $good)];
        unset($good['guest']);
        yield 'guest is missing' => [(string) \json_encode($good)];
    }
}
