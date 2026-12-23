<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Tests\Authorization;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Plugins\Authorization\ModeCeiling;
use SugarCraft\Plugins\Authorization\Place;
use SugarCraft\Plugins\Authorization\Profile;
use SugarCraft\Plugins\Authorization\ProfileMap;

final class ProfileMapTest extends TestCase
{
    private const PROFILES = [
        'reader' => ['tools' => ['Read(/srv/work/**)', 'mcp__tickets__get_*']],
        'operator' => [
            'tools' => ['mcp__tickets__*', 'mcp__tickets__get_*'],
            'deny' => ['mcp__tickets__delete_*'],
            'commands' => ['new', 'model'],
            'approve' => 'own',
        ],
        'maintainer' => [
            'tools' => ['Bash'],
            'deny' => ['Read(/etc/**)'],
            'commands' => ['permissions', 'new'],
            'modeCeiling' => 'auto',
            'approve' => 'any',
        ],
        'shell' => ['tools' => ['Bash'], 'dmOnly' => true],
        'viewer' => ['modeCeiling' => 'plan'],
    ];

    private const ASSIGN = [
        ['grant' => 'role:staff', 'profile' => 'reader'],
        ['grant' => 'role:support', 'profile' => 'operator'],
        ['grant' => 'perm:deploy', 'profile' => 'maintainer'],
        ['grant' => 'perm:shell', 'profile' => 'shell'],
        ['grant' => 'role:auditor', 'profile' => 'viewer'],
    ];

    private function map(?string $default = null, ModeCeiling $rooms = ModeCeiling::Default): ProfileMap
    {
        $profiles = [];
        foreach (self::PROFILES as $name => $raw) {
            $profiles[$name] = Profile::fromArray($raw, $name);
        }

        return new ProfileMap($profiles, self::ASSIGN, $default, $rooms);
    }

    public function testOneProfileWithItsDefaults(): void
    {
        self::assertSame([
            'tools' => ['Read(/srv/work/**)', 'mcp__tickets__get_*'],
            'deny' => [],
            'modeCeiling' => 'default',
            'commands' => ['help', 'whoami', 'status', 'stop'],
            'approve' => 'none',
        ], $this->map()->policy(['role:staff'], Place::Dm)?->toArray());
    }

    public function testSeveralProfilesAddUp(): void
    {
        $grants = ['perm:deploy', 'role:support', 'role:staff', 'role:unknown'];

        self::assertSame(['reader', 'operator', 'maintainer'], $this->map()->matching($grants, Place::Dm));
        self::assertSame([
            'tools' => ['Read(/srv/work/**)', 'mcp__tickets__get_*', 'mcp__tickets__*', 'Bash'],
            'deny' => ['mcp__tickets__delete_*', 'Read(/etc/**)'],
            'modeCeiling' => 'auto',
            'commands' => ['help', 'whoami', 'status', 'stop', 'new', 'model', 'permissions'],
            'approve' => 'any',
        ], $this->map()->policy($grants, Place::Dm)?->toArray());
    }

    public function testARoomHoldsTheModeDownButNeverRaisesIt(): void
    {
        self::assertSame(ModeCeiling::Default, $this->map()->policy(['perm:deploy'], Place::Room)?->modeCeiling);
        self::assertSame(ModeCeiling::Auto, $this->map(null, ModeCeiling::Auto)->policy(['perm:deploy'], Place::Room)?->modeCeiling);
        self::assertSame(ModeCeiling::Plan, $this->map(null, ModeCeiling::Auto)->policy(['role:auditor'], Place::Room)?->modeCeiling);
    }

    public function testADmOnlyProfileGivesNothingInARoom(): void
    {
        $map = $this->map();

        self::assertSame(['Bash'], $map->policy(['perm:shell'], Place::Dm)?->tools);
        self::assertNull($map->policy(['perm:shell'], Place::Room));
        self::assertSame(['reader'], $map->matching(['perm:shell', 'role:staff'], Place::Room));
        self::assertNotContains('Bash', $map->policy(['perm:shell', 'role:staff'], Place::Room)?->tools ?? ['Bash']);
    }

    /** @param list<string> $grants */
    #[DataProvider('unassigned')]
    public function testWithoutAnAssignedGrantOnlyADefaultProfileHelps(array $grants): void
    {
        self::assertNull($this->map()->policy($grants, Place::Dm));
        self::assertSame(['reader'], $this->map('reader')->matching($grants, Place::Dm));
        self::assertSame([], $this->map('shell')->matching($grants, Place::Room));
    }

    /** @return iterable<string, array{list<string>}> */
    public static function unassigned(): iterable
    {
        yield 'no grants' => [[]];
        yield 'unknown grant' => [['role:guest']];
        yield 'other case' => [['Role:Staff']];
        yield 'only a prefix' => [['role:']];
        yield 'longer than the rule' => [['role:staff-emeritus']];
    }

    public function testTheDefaultProfileIsNotAFallbackForADmOnlyOne(): void
    {
        self::assertNull($this->map('reader')->policy(['perm:shell'], Place::Room));
    }

    public function testAProfileThatDoesNotExistIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new ProfileMap([], [['grant' => 'role:staff', 'profile' => 'reader']], null, ModeCeiling::Default);
    }
}
