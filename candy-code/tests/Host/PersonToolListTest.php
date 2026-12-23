<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Host;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Backend\CacheHealthWatch;
use SugarCraft\Code\Backend\EngineBackend;
use SugarCraft\Code\Context\KeepWarmPolicy;
use SugarCraft\Code\Host\SessionHost;
use SugarCraft\Code\Host\WorkspaceContext;
use SugarCraft\Code\Permissions\AccessScope;
use SugarCraft\Code\Permissions\PermissionGate;
use SugarCraft\Code\Permissions\PermissionMode;
use SugarCraft\Code\Session\ChannelIdentity;
use SugarCraft\Code\Tests\Host\Support\GuardedSession;
use SugarCraft\Code\Tests\Host\Support\MarkerTool;
use SugarCraft\Code\Tests\Support\ScriptedProvider;
use SugarCraft\Code\Tools\BuiltIn\Bash;
use SugarCraft\Code\Tools\Tool;
use SugarCraft\Plugins\Authorization\AccessPolicy;
use SugarCraft\Plugins\Authorization\ModeCeiling;

/** The tools the model is told of: a person's own where they speak alone, everybody's where several do. */
final class PersonToolListTest extends TestCase
{
    private const ALL = ['Read', 'Edit', 'Bash', 'mcp_call', 'mcp__docs__find'];

    /** @return iterable<string, array{AccessPolicy, list<string>}> */
    public static function policies(): iterable
    {
        yield 'some tools' => [GuardedSession::policy(['Read', 'Bash(git *)']), ['Read', 'Bash']];
        yield 'none' => [GuardedSession::policy(), []];
        yield 'all but one' => [GuardedSession::policy(['*'], ['Edit']), ['Read', 'Bash', 'mcp_call', 'mcp__docs__find']];
        yield 'one server' => [GuardedSession::policy(['mcp__docs__*']), ['mcp_call', 'mcp__docs__find']];
        yield 'only reading' => [GuardedSession::policy(['Read', 'Edit'], ceiling: ModeCeiling::Plan), ['Read']];
    }

    /** @param list<string> $offered */
    #[DataProvider('policies')]
    public function testTheModelIsToldOfWhatThePersonMayUseWhereTheySpeakAlone(AccessPolicy $policy, array $offered): void
    {
        $gate = new PermissionGate(PermissionMode::BypassPermissions);

        self::assertSame($offered, $this->told($gate->withAccess(AccessScope::of($policy)->alone())));
        self::assertSame(self::ALL, $this->told($gate->withAccess(AccessScope::of($policy))), 'where others speak too, the list is the same for all');
        self::assertSame(self::ALL, $this->told($gate));
    }

    public function testInPlanModeTheListOfARoomIsThatOfPlanMode(): void
    {
        $gate = new PermissionGate(PermissionMode::Plan);

        self::assertSame($this->told($gate), $this->told($gate->withAccess(AccessScope::of(GuardedSession::policy()))));
        self::assertNotContains('Edit', $this->told($gate));
    }

    /** @return iterable<string, array{?string, bool}> */
    public static function conversations(): iterable
    {
        yield 'a direct message' => ['agent:main:msteams:dm:user1', true];
        yield 'the one all direct messages share' => ['agent:main:msteams:dm:main', false];
        yield 'a room' => ['agent:main:msteams:group:room1', false];
        yield 'a topic named like one' => ['agent:main:msteams:group:room1:topic:dm', false];
        yield 'one nobody can tell' => [ChannelIdentity::UNKNOWN, false];
        yield 'none of a chat' => ['notes', false];
        yield 'one without a name' => [null, false];
    }

    #[DataProvider('conversations')]
    public function testOnlyAConversationKnownToBeOneOfOnePersonIs(?string $name, bool $alone): void
    {
        self::assertSame($alone, ChannelIdentity::isDirectMessage($name));
        $host = SessionHost::new('s', WorkspaceContext::new(backend: $this->backend(new PermissionGate(PermissionMode::Default))), customCommands: [], ephemeral: true, ephemeralName: $name);
        $host->authorize(GuardedSession::person('Jane'), GuardedSession::policy());

        self::assertSame($alone, $host->permissionGate()?->access()?->isAlone());
    }

    /** What is asked between two turns sends the conversation again, which is only cheap with the list the turn had. */
    #[TestWith(['agent:main:msteams:dm:user1', ['Bash']])]
    #[TestWith(['agent:main:msteams:group:room1', ['Bash', 'Read']])]
    public function testARequestBetweenTurnsNamesTheToolsOfTheLastTurn(string $name, array $offered): void
    {
        $chat = GuardedSession::open(static fn (string $root): array => [new Bash($root), MarkerTool::named('Read', '/never')], workspace: ['userConfig' => [KeepWarmPolicy::SETTING => 1]]);
        CacheHealthWatch::resetWarmStateForTesting();
        try {
            self::assertTrue($chat->fixture->store->renameSession($chat->id, $name));
            $jane = $chat->authorize('Jane', GuardedSession::policy(['Bash']));
            for ($i = 0; $i < 12; $i++) {
                $chat->send('hello ' . $i, $jane);
                $chat->settle();
            }
            $turns = \count($chat->offered());
            $host = $chat->session();
            $ask = static fn (string $method, mixed ...$with): mixed => (new \ReflectionMethod($host, $method))->invoke($host, ...$with);
            self::assertTrue($ask('requestAheadOfNeed', $host->history(), $host->history()));
            $ask('keepWarmServed', 5_000, 100_000, new \DateTimeImmutable('-290 seconds'));
            $chat->until(static fn (): bool => \count($chat->offered()) === $turns + 2);

            self::assertSame([$offered], array_values(array_unique($chat->offered(), \SORT_REGULAR)));
        } finally {
            $chat->close();
            CacheHealthWatch::resetWarmStateForTesting();
        }
    }

    /** @return list<string> */
    private function told(PermissionGate $gate): array
    {
        return array_map(static fn (Tool $tool): string => $tool->name(), $this->backend($gate)->promptTools());
    }

    private function backend(PermissionGate $gate): EngineBackend
    {
        return EngineBackend::new(new ScriptedProvider([]), 'm')
            ->withTools(array_map(static fn (string $name): Tool => MarkerTool::named($name, '/never'), self::ALL))
            ->withPermissionGate($gate);
    }
}
