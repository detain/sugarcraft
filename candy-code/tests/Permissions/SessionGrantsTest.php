<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Permissions;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Agents\Agent;
use SugarCraft\Code\Background\BackgroundSession;
use SugarCraft\Code\Permissions\SessionGrants;

/** What a session allowed is asked about only for the runs it holds for. */
#[CoversClass(SessionGrants::class)]
final class SessionGrantsTest extends TestCase
{
    /** @return iterable<string, array{0: ?string, 1: ?string, 2: ?string, 3: string, 4: bool, 5?: bool}> */
    public static function runs(): iterable
    {
        yield 'its own run, here' => ['s1', __DIR__, 's1', __DIR__, true];
        yield 'the directory by another path' => ['s1', __DIR__, 's1', __DIR__ . '/../Permissions', true];
        yield 'a run in another directory' => ['s1', __DIR__, 's1', \dirname(__DIR__), false];
        yield 'a run in a worktree, whose directory is the project until it is made' => ['s1', __DIR__, 's1', __DIR__, false, true];
        yield 'the run of another session' => ['s1', __DIR__, 's2', __DIR__, false];
        yield 'a run nobody is named for' => ['s1', __DIR__, null, __DIR__, false];
        yield 'a conversation that is not stored' => [null, __DIR__, null, __DIR__, false];
        yield 'directories that are gone are not the same one' => ['s1', __DIR__ . '/gone-a', 's1', __DIR__ . '/gone-b', false];
        yield 'no directory known' => ['s1', null, 's1', (string) getcwd(), false];
    }

    #[DataProvider('runs')]
    public function testTheyHoldForTheRunsOfTheSessionInItsDirectory(?string $session, ?string $root, ?string $parent, string $directory, bool $holds, bool $isolated = false): void
    {
        $run = new BackgroundSession(
            id: 'sess_20261223010101_cafe0001',
            name: 'bg',
            agent: new Agent(name: 'bg', description: 'd', prompt: '', model: 'm', provider: 'p', tools: [], skillNames: [], hooks: [], isActive: true),
            task: 'look',
            workingDirectory: $directory,
            tags: [...($parent === null ? [] : [BackgroundSession::PARENT_TAG_PREFIX . $parent]), ...($isolated ? [BackgroundSession::WORKTREE_TAG] : [])],
        );

        self::assertSame($holds, (new SessionGrants($session, [], null, $root))->holdFor($run));
    }
}
