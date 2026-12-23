<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Host;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Agents\AgentManager;
use SugarCraft\Code\Hooks\BuiltIn\AuditHook;
use SugarCraft\Code\Hooks\BuiltIn\AuditLogReader;
use SugarCraft\Code\Hooks\HookContext;
use SugarCraft\Code\Hooks\HookManager;
use SugarCraft\Code\Hooks\HookRegistry;
use SugarCraft\Code\Skills\SkillRegistry;
use SugarCraft\Code\Tests\Host\Support\GuardedSession;
use SugarCraft\Code\Tests\Host\Support\MarkerTool;
use SugarCraft\Code\Tests\Support\RosterAgent;
use SugarCraft\Code\Tests\Support\ScriptedProvider;
use SugarCraft\Code\Tools\BuiltIn\Bash;
use SugarCraft\Code\Tools\BuiltIn\TaskTool;
use SugarCraft\Plugins\Authorization\Principal;

/** The record of what was called says who it was called for. */
final class GuardedSessionAuditTest extends TestCase
{
    private string $log;

    private GuardedSession $chat;

    protected function setUp(): void
    {
        $this->log = sys_get_temp_dir() . '/audit' . bin2hex(random_bytes(6)) . '.log';
        $hooks = $this->hooks();
        $this->chat = GuardedSession::open(static fn (string $root): array => [new Bash($root)], configure: static fn ($engine) => $engine->withHooks($hooks));
    }

    private function hooks(): HookManager
    {
        $hooks = new HookManager(new HookRegistry());
        $hooks->register(new AuditHook($this->log));

        return $hooks;
    }

    protected function tearDown(): void
    {
        $this->chat->close();
        if (is_file($this->log)) {
            unlink($this->log);
        }
    }

    public function testEachCallIsWrittenDownForWhomItWasMade(): void
    {
        $call = 'CALL Bash {"command":"true"}';
        $this->chat->send($call, null, 'named');
        $this->chat->settle();
        $this->chat->send($call, $this->chat->authorize('Jane', GuardedSession::policy(['Bash'])));
        $this->chat->settle();
        $this->chat->send($call, $this->chat->authorize('John', GuardedSession::policy(['Read'])));
        $this->chat->settle();

        self::assertSame(
            [[null, null, 'allow'], ['account-jane', 'user-jane', 'allow'], ['account-john', 'user-john', 'deny']],
            array_map(static fn (array $row): array => [$row['account'] ?? null, $row['principalId'] ?? null, $row['verdict']], AuditLogReader::tail(10, $this->log)['rows']),
        );
        self::assertMatchesRegularExpression('/^\[[^]]+\] \S+ Bash /', (string) file_get_contents($this->log), 'without a person the line is the one it was');
    }

    /** Its work is somebody's too, also what they may not have it do. */
    public function testTheCallsOfASubAgentAreItsSenders(): void
    {
        $this->chat->close();
        $hooks = $this->hooks();
        $this->chat = GuardedSession::open(static function (string $root) use ($hooks): array {
            $tools = [new Bash($root), MarkerTool::named('Read', $root)];
            $manager = new AgentManager(new ScriptedProvider([]), new SkillRegistry(), toolRegistry: $tools, toolUniverse: $tools);
            $manager->register(RosterAgent::named('coder', ['Bash', 'Read']));

            return [...$tools, new TaskTool($manager)];
        }, configure: static fn ($engine) => $engine->withHooks($hooks));
        $this->chat->send('CALL Task ' . json_encode(['description' => 'look', 'agent' => 'coder', 'prompt' => "CALL Read {\"file_path\":\"a\"}\nCALL Bash {\"command\":\"touch bash\"}"]), $this->chat->authorize('Jane', GuardedSession::policy(['Task', 'Read'])));
        $this->chat->settle();

        $rows = array_map(static fn (array $row): array => [$row['tool'], $row['verdict'], $row['account'] ?? null], AuditLogReader::tail(10, $this->log)['rows']);
        sort($rows);
        self::assertSame([['Bash', 'deny', 'account-jane'], ['Read', 'allow', 'account-jane'], ['Task', 'allow', 'account-jane']], $rows);
    }

    public function testNoNameBreaksOutOfItsPlace(): void
    {
        $hook = (new AuditHook($this->log))->forPerson(new Principal('example', '29:a b,c', 'jane doe, => x', 'Jane'));
        $hook->execute(new HookContext('s1', 'Bash', [], '{}', 'out', 'm', 'p', '/srv'));

        $row = AuditLogReader::tail(10, $this->log)['rows'][0] ?? [];
        self::assertSame(['s1', 'Bash', 'jane doe, => x', '29:a b,c', 'allow'], [$row['session'], $row['tool'], $row['account'] ?? null, $row['principalId'] ?? null, $row['verdict']]);
    }
}
