<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Tests\Authorization;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Plugins\Authorization\AccessPolicy;
use SugarCraft\Plugins\Authorization\ApproveLevel;
use SugarCraft\Plugins\Authorization\InvalidShapeException;
use SugarCraft\Plugins\Authorization\ModeCeiling;

final class AccessPolicyTest extends TestCase
{
    private const VALID = [
        'tools' => ['Read(/srv/work/**)', 'mcp__tickets__get_*'],
        'deny' => ['Bash'],
        'modeCeiling' => 'accept-edits',
        'commands' => ['help', 'reviewkit:review', 'deploy/staging', 'kit:deploy/staging'],
        'approve' => 'own',
    ];

    public function testRoundTripsExactly(): void
    {
        $policy = AccessPolicy::fromArray(self::VALID);

        self::assertSame(self::VALID, $policy->toArray());
        self::assertSame(ModeCeiling::AcceptEdits, $policy->modeCeiling);
        self::assertSame(ApproveLevel::Own, $policy->approve);
    }

    public function testEmptyListsAreKeptAsEmpty(): void
    {
        $data = ['tools' => [], 'deny' => [], 'modeCeiling' => 'plan', 'commands' => [], 'approve' => 'none'];

        self::assertSame($data, AccessPolicy::fromArray($data)->toArray());
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function badShapes(): iterable
    {
        foreach (\array_keys(self::VALID) as $key) {
            $missing = self::VALID;
            unset($missing[$key]);
            yield "missing {$key}" => [$missing, $key];
            yield "null {$key}" => [[$key => null] + self::VALID, $key];
        }
        yield 'unknown key' => [self::VALID + ['extra' => true], 'extra'];
        yield 'key in the wrong case' => [self::VALID + ['Tools' => []], 'Tools'];
        yield 'tools is a string' => [['tools' => 'Read'] + self::VALID, 'tools'];
        yield 'tools is an object' => [['tools' => ['a' => 'Read']] + self::VALID, 'tools'];
        yield 'empty tool' => [['tools' => ['Read', '']] + self::VALID, 'tools[1]'];
        yield 'number as tool' => [['tools' => [7]] + self::VALID, 'tools[0]'];
        yield 'unterminated pattern' => [['tools' => ['Read(/srv']] + self::VALID, 'tools[0]'];
        yield 'pattern that never opened' => [['deny' => ['Read)']] + self::VALID, 'deny[0]'];
        yield 'pattern without a name' => [['deny' => ['(rm *)']] + self::VALID, 'deny[0]'];
        yield 'space before the parenthesis' => [['deny' => ['Bash (rm *)']] + self::VALID, 'deny[0]'];
        yield 'two tools in one entry' => [['deny' => ['Bash,Read']] + self::VALID, 'deny[0]'];
        yield 'invisible character' => [['deny' => ["Ba\u{200B}sh"]] + self::VALID, 'deny[0]'];
        yield 'pattern beyond the matcher' => [['deny' => ['Bash(' . \str_repeat('x', 2000) . ')']] + self::VALID, 'deny[0]'];
        yield 'command with slash' => [['commands' => ['/new']] + self::VALID, 'commands[0]'];
        foreach (['..', '../new', 'deploy/../new', 'deploy//new', 'deploy/', ':new', 'kit:', 'kit::new', 'kit:/new', 'Deploy/new', 'deploy/*', '*'] as $name) {
            yield "command {$name}" => [['commands' => [$name]] + self::VALID, 'commands[0]'];
        }
        yield 'command in upper case' => [['commands' => ['help', 'New']] + self::VALID, 'commands[1]'];
        yield 'command with a newline' => [['commands' => ["new\n"]] + self::VALID, 'commands[0]'];
        yield 'bypass as ceiling' => [['modeCeiling' => 'bypass-permissions'] + self::VALID, 'modeCeiling'];
        yield 'dont-ask as ceiling' => [['modeCeiling' => 'dont-ask'] + self::VALID, 'modeCeiling'];
        yield 'unknown approve' => [['approve' => 'all'] + self::VALID, 'approve'];
        yield 'approve as bool' => [['approve' => true] + self::VALID, 'approve'];
    }

    /** @param array<string, mixed> $data */
    #[DataProvider('badShapes')]
    public function testRefusesAnythingElseAndNamesTheKey(array $data, string $path): void
    {
        try {
            AccessPolicy::fromArray($data);
            self::fail('accepted a bad shape');
        } catch (InvalidShapeException $e) {
            self::assertSame($path, $e->path);
        }
    }

    public function testTheMessageDoesNotRepeatTheValue(): void
    {
        try {
            AccessPolicy::fromArray(['tools' => ['Read(/srv/private-place']] + self::VALID);
            self::fail('accepted a bad pattern');
        } catch (InvalidShapeException $e) {
            self::assertStringNotContainsString('private-place', $e->getMessage());
        }
    }

    public function testEqualsIgnoresOrderButNothingElse(): void
    {
        $policy = AccessPolicy::fromArray(self::VALID);

        self::assertTrue($policy->equals(AccessPolicy::fromArray(['tools' => \array_reverse(self::VALID['tools'])] + self::VALID)));
        self::assertFalse($policy->equals(AccessPolicy::fromArray(['tools' => ['Read(/srv/work/**)']] + self::VALID)));
        self::assertFalse($policy->equals(AccessPolicy::fromArray(['deny' => []] + self::VALID)));
        self::assertFalse($policy->equals(AccessPolicy::fromArray(['modeCeiling' => 'plan'] + self::VALID)));
        self::assertFalse($policy->equals(AccessPolicy::fromArray(['commands' => []] + self::VALID)));
        self::assertFalse($policy->equals(AccessPolicy::fromArray(['approve' => 'any'] + self::VALID)));
    }

    public function testCeilingsAreOrderedFromStrictToPermissive(): void
    {
        self::assertSame(
            ['plan', 'default', 'accept-edits', 'auto'],
            \array_map(static fn (ModeCeiling $m): string => $m->value, ModeCeiling::cases()),
        );
        self::assertSame(ModeCeiling::Default, ModeCeiling::Auto->stricter(ModeCeiling::Default));
        self::assertSame(ModeCeiling::Default, ModeCeiling::Default->stricter(ModeCeiling::Auto));
        self::assertSame(ModeCeiling::Auto, ModeCeiling::Auto->looser(ModeCeiling::Default));
        self::assertSame(ModeCeiling::Auto, ModeCeiling::Default->looser(ModeCeiling::Auto));
        self::assertSame(ApproveLevel::Any, ApproveLevel::None->higher(ApproveLevel::Any));
        self::assertSame(ApproveLevel::Own, ApproveLevel::Own->higher(ApproveLevel::None));
    }
}
