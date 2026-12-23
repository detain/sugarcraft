<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Tests\Authorization;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Plugins\Authorization\AuthorizationConfig;
use SugarCraft\Plugins\Authorization\InvalidShapeException;
use SugarCraft\Plugins\Authorization\ModeCeiling;
use SugarCraft\Plugins\Authorization\Place;

final class AuthorizationConfigTest extends TestCase
{
    /** @return array<string, mixed> */
    private static function valid(): array
    {
        return [
            'enabled' => true,
            'authorizer' => ['type' => 'command', 'argv' => ['/srv/s3cret-place/lookup', '--config=/srv/s3cret-place/db.json'], 'timeoutSeconds' => 2.5],
            'identity' => ['allowGuests' => true, 'emailDomains' => ['Example.com', 'example.org']],
            'cacheSeconds' => 120,
            'onRefused' => 'silent',
            'rooms' => ['modeCeiling' => 'accept-edits'],
            'profiles' => ['reader' => ['tools' => ['Read']], 'operator' => ['approve' => 'own']],
            'assign' => [['grant' => 'role:staff', 'profile' => 'reader']],
            'defaultProfile' => 'operator',
        ];
    }

    public function testReadsEverySetting(): void
    {
        $config = AuthorizationConfig::fromArray(self::valid());

        self::assertTrue($config->enabled);
        self::assertSame('command', $config->authorizer?->type);
        self::assertTrue($config->allowGuests);
        self::assertSame(['example.com', 'example.org'], $config->emailDomains);
        self::assertSame(120, $config->cacheSeconds);
        self::assertFalse($config->replyWhenRefused);
        self::assertSame(ModeCeiling::AcceptEdits, $config->roomCeiling);
        self::assertSame(['reader'], $config->profiles->matching(['role:staff'], Place::Room));
        self::assertSame(['operator'], $config->profiles->matching([], Place::Room));
    }

    public function testTheDefaultsAreTheStrictOnes(): void
    {
        $config = AuthorizationConfig::fromArray(\array_intersect_key(self::valid(), ['enabled' => 1, 'authorizer' => 1, 'profiles' => 1, 'assign' => 1]));

        self::assertFalse($config->allowGuests);
        self::assertSame([], $config->emailDomains);
        self::assertSame(300, $config->cacheSeconds);
        self::assertTrue($config->replyWhenRefused);
        self::assertSame(ModeCeiling::Default, $config->roomCeiling);
        self::assertSame([], $config->profiles->matching([], Place::Dm));
    }

    public function testOffWithoutASectionOrWithEnabledFalse(): void
    {
        self::assertFalse(AuthorizationConfig::fromArray(null)->enabled);
        self::assertFalse(AuthorizationConfig::fromArray(['enabled' => false])->enabled);
        self::assertFalse(AuthorizationConfig::fromArray(['enabled' => false] + self::valid())->enabled);
    }

    /** @return iterable<string, array{array<mixed>, string}> */
    public static function broken(): iterable
    {
        $valid = self::valid();
        $with = static fn (string $key, mixed $value): array => [$key => $value] + $valid;
        $without = static fn (string $key): array => \array_diff_key($valid, [$key => 1]);
        $authorizer = static fn (array $change): array => $with('authorizer', $change + $valid['authorizer']);
        $http = static fn (array $change): array => $with('authorizer', $change + ['type' => 'http', 'url' => 'https://example.com/authorize']);
        $profile = static fn (mixed $raw): array => $with('profiles', ['reader' => $raw] + $valid['profiles']);

        yield 'misspelled enabled' => [['enabeld' => true], 'enabeld'];
        yield 'nothing in it' => [[], 'enabled'];
        yield 'enabled as text' => [$with('enabled', 'false'), 'enabled'];
        yield 'unknown key' => [$valid + ['profile' => []], 'profile'];
        yield 'unknown key while off' => [['enabled' => false, 'profile' => []], 'profile'];
        yield 'bad pattern while off' => [['enabled' => false, 'profiles' => ['a' => ['deny' => ['Bash(']]]], 'profiles.a.deny[0]'];
        yield 'no authorizer' => [$without('authorizer'), 'authorizer'];
        yield 'authorizer is a string' => [$with('authorizer', '/srv/s3cret-place/lookup'), 'authorizer'];
        yield 'unknown authorizer' => [$authorizer(['type' => 'sql']), 'authorizer.type'];
        yield 'no authorizer type' => [$with('authorizer', ['argv' => ['/srv/s3cret-place']]), 'authorizer.type'];
        yield 'empty argv' => [$authorizer(['argv' => []]), 'authorizer.argv'];
        yield 'argv is a string' => [$authorizer(['argv' => '/srv/s3cret-place/lookup --x']), 'authorizer.argv'];
        yield 'argv with an empty entry' => [$authorizer(['argv' => ['/srv/s3cret-place/lookup', '']]), 'authorizer.argv[1]'];
        yield 'argv with a number' => [$authorizer(['argv' => ['/srv/s3cret-place/lookup', 5]]), 'authorizer.argv[1]'];
        yield 'program without a path' => [$authorizer(['argv' => ['s3cret-lookup']]), 'authorizer.argv[0]'];
        yield 'program with a relative path' => [$authorizer(['argv' => ['./s3cret-lookup']]), 'authorizer.argv[0]'];
        yield 'NUL in an argument' => [$authorizer(['argv' => ['/srv/lookup', "a\0s3cret"]]), 'authorizer.argv[1]'];
        yield 'zero timeout' => [$authorizer(['timeoutSeconds' => 0]), 'authorizer.timeoutSeconds'];
        yield 'timeout as text' => [$authorizer(['timeoutSeconds' => '5']), 'authorizer.timeoutSeconds'];
        yield 'endless timeout' => [$authorizer(['timeoutSeconds' => 3600]), 'authorizer.timeoutSeconds'];
        yield 'option of another kind' => [$authorizer(['url' => 'https://example.com']), 'authorizer.url'];
        yield 'plain http' => [$http(['url' => 'http://s3cret.example.com/a']), 'authorizer.url'];
        yield 'http to a look-alike of localhost' => [$http(['url' => 'http://localhost.s3cret.example.com/']), 'authorizer.url'];
        yield 'password in the url' => [$http(['url' => 'https://bot:s3cret@example.com/']), 'authorizer.url'];
        yield 'other scheme' => [$http(['url' => 'file:///srv/s3cret-place']), 'authorizer.url'];
        yield 'relative token file' => [$http(['tokenFile' => 's3cret-place/token']), 'authorizer.tokenFile'];
        yield 'static without people' => [$with('authorizer', ['type' => 'static']), 'authorizer.people'];
        yield 'static with a broken person' => [
            $with('authorizer', ['type' => 'static', 'people' => [['email' => 's3cret@example.com']]]), 'authorizer.people[0].account',
        ];
        yield 'identity key' => [$with('identity', ['allowGuest' => true]), 'identity.allowGuest'];
        yield 'guests as text' => [$with('identity', ['allowGuests' => 'no']), 'identity.allowGuests'];
        yield 'domain with an at sign' => [$with('identity', ['emailDomains' => ['example.com', '@s3cret.example.com']]), 'identity.emailDomains[1]'];
        yield 'domain with a wildcard' => [$with('identity', ['emailDomains' => ['*.s3cret.example.com']]), 'identity.emailDomains[0]'];
        yield 'domains as a string' => [$with('identity', ['emailDomains' => 's3cret.example.com']), 'identity.emailDomains'];
        yield 'zero cache' => [$with('cacheSeconds', 0), 'cacheSeconds'];
        yield 'cache for a week' => [$with('cacheSeconds', 604800), 'cacheSeconds'];
        yield 'onRefused' => [$with('onRefused', 'ignore'), 'onRefused'];
        yield 'rooms key' => [$with('rooms', ['mode' => 'plan']), 'rooms.mode'];
        yield 'bypass in rooms' => [$with('rooms', ['modeCeiling' => 'bypass-permissions']), 'rooms.modeCeiling'];
        yield 'no profiles' => [$without('profiles'), 'profiles'];
        yield 'profiles as a list' => [$with('profiles', [['tools' => []]]), 'profiles'];
        yield 'profile name' => [$with('profiles', ['s3cret place' => []] + $valid['profiles']), 'profiles.(unprintable key)'];
        yield 'profile is a string' => [$profile('Read'), 'profiles.reader'];
        yield 'profile key' => [$profile(['tool' => ['Read']]), 'profiles.reader.tool'];
        yield 'pattern' => [$profile(['tools' => ['Read', 'Read(/srv/s3cret-place']]), 'profiles.reader.tools[1]'];
        yield 'deny pattern' => [$profile(['deny' => ['Bash (rm *)']]), 'profiles.reader.deny[0]'];
        yield 'command with a slash' => [$profile(['commands' => ['/new']]), 'profiles.reader.commands[0]'];
        yield 'approve' => [$profile(['approve' => 'yes']), 'profiles.reader.approve'];
        yield 'dmOnly as text' => [$profile(['dmOnly' => 'true']), 'profiles.reader.dmOnly'];
        yield 'assign to nobody known' => [$with('assign', [['grant' => 'role:staff', 'profile' => 's3cret']]), 'assign[0].profile'];
        yield 'assign without a grant' => [$with('assign', [['profile' => 'reader']]), 'assign[0].grant'];
        yield 'empty grant' => [$with('assign', [['grant' => '', 'profile' => 'reader']]), 'assign[0].grant'];
        yield 'assign as an object' => [$with('assign', ['role:staff' => 'reader']), 'assign'];
        yield 'default profile' => [$with('defaultProfile', 's3cret'), 'defaultProfile'];
        yield 'nothing assigned' => [\array_diff_key($valid, ['assign' => 1, 'defaultProfile' => 1]), 'assign'];
    }

    /** @param array<mixed> $section */
    #[DataProvider('broken')]
    public function testAnythingUnexpectedThrowsWithItsPathAndWithoutTheValue(array $section, string $path): void
    {
        try {
            AuthorizationConfig::fromArray($section, 'channels.msteams.authorization');
            self::fail('accepted a broken configuration');
        } catch (InvalidShapeException $e) {
            self::assertSame('channels.msteams.authorization.' . $path, $e->path);
            self::assertStringNotContainsString('s3cret', $e->getMessage());
        }
    }

    public function testHttpIsAllowedOnThisMachineOnly(): void
    {
        foreach (['https://example.com/a', 'http://127.0.0.1:8080/a', 'http://localhost/a', 'http://[::1]:8080/a'] as $url) {
            $config = AuthorizationConfig::fromArray(['authorizer' => ['type' => 'http', 'url' => $url]] + self::valid());
            self::assertSame('http', $config->authorizer?->type);
        }
    }
}
