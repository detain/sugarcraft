<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Host;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Agents\AgentManager;
use SugarCraft\Code\Permissions\PermissionAction;
use SugarCraft\Code\Permissions\PermissionMode;
use SugarCraft\Code\Permissions\PermissionRule;
use SugarCraft\Code\Skills\SkillRegistry;
use SugarCraft\Code\Tests\Host\Support\GuardedSession;
use SugarCraft\Code\Tests\Host\Support\MarkerTool;
use SugarCraft\Code\Tests\Host\Support\ScriptMarkerTool;
use SugarCraft\Code\Tests\Support\RosterAgent;
use SugarCraft\Code\Tests\Support\ScriptedProvider;
use SugarCraft\Code\Tools\BuiltIn\Bash;
use SugarCraft\Code\Tools\BuiltIn\Read;
use SugarCraft\Code\Tools\BuiltIn\SkillTool;
use SugarCraft\Code\Tools\BuiltIn\TaskTool;
use SugarCraft\Code\Tools\BuiltIn\Write;
use SugarCraft\Code\Tools\Tool;
use SugarCraft\Plugins\Authorization\ApproveLevel;

/**
 * Every way a message can make something run, in every mode the session can
 * be in, while the owner's own rules allow everything: what the sender's
 * policy does not list does not run.
 */
final class GuardedSessionMatrixTest extends TestCase
{
    private ?GuardedSession $chat = null;

    protected function tearDown(): void
    {
        $this->chat?->close();
    }

    /** @return iterable<string, array{PermissionMode}> */
    public static function modes(): iterable
    {
        foreach (PermissionMode::cases() as $mode) {
            yield $mode->value => [$mode];
        }
    }

    #[DataProvider('modes')]
    public function testOnlyListedToolsRun(PermissionMode $mode): void
    {
        $jane = $this->open($mode, ['Read', 'mcp__docs__find']);
        $this->chat?->send(self::everyCall(), $jane);
        $this->chat?->settle();

        self::assertSame(['Read', 'mcp__docs__find', 'mcp_call.find'], $this->ran());
    }

    #[DataProvider('modes')]
    public function testNothingRunsWhereNothingIsListed(PermissionMode $mode): void
    {
        $jane = $this->open($mode, []);
        $this->chat?->send(self::everyCall(), $jane);
        $this->chat?->settle();

        self::assertSame([], $this->ran());
    }

    /** What the two above refuse would have run: the calls are good. */
    public function testEveryCallRunsInASessionNobodyGuards(): void
    {
        $this->open(PermissionMode::BypassPermissions, null);
        $this->chat?->send(self::everyCall(), null);
        $this->chat?->settle();

        self::assertSame([], array_diff(['mcp__docs__find', 'mcp__docs__drop', 'mcp_call.find', 'mcp_call.drop', ...array_diff(self::builtIn(), ['mcp_call'])], $this->ran()));
    }

    #[DataProvider('modes')]
    public function testAScriptMakesNoCallItsSenderMayNot(PermissionMode $mode): void
    {
        $jane = $this->open($mode, ['Script', 'Read']);
        $this->chat?->send('CALL Script ' . json_encode(['calls' => [['Bash', ['command' => 'true']], ['Read', ['file_path' => 'a']], ['mcp__docs__drop', []]]]), $jane);
        $this->chat?->settle();

        self::assertSame(['Read', 'Script'], $this->ran());
    }

    #[DataProvider('modes')]
    public function testASubAgentIsHeldToItsSender(PermissionMode $mode): void
    {
        $tools = static fn (string $root): array => [new Bash($root), MarkerTool::named('Read', $root)];
        $manager = null;
        $this->chat = GuardedSession::open(static function (string $root) use ($tools, &$manager): array {
            $manager = new AgentManager(new ScriptedProvider([]), new SkillRegistry(), toolRegistry: $tools($root), toolUniverse: $tools($root));
            $manager->register(RosterAgent::named('coder', ['Bash', 'Read']));

            return [...$tools($root), new TaskTool($manager)];
        }, $mode, self::allowEverything());
        $jane = $this->chat->authorize('Jane', GuardedSession::policy(['Task', 'Read']));
        $this->chat->send('CALL Task ' . json_encode(['description' => 'look', 'agent' => 'coder', 'prompt' => "CALL Read {\"file_path\":\"a\"}\nCALL Bash {\"command\":\"touch bash\"}"]), $jane);
        $this->chat->settle();

        self::assertFalse($this->chat->has('bash'));
        self::assertSame(['Read'], $this->ran());
    }

    /** @return iterable<string, array{string}> */
    public static function shortcuts(): iterable
    {
        yield 'a shell line' => ['!touch ran.shell'];
        yield 'a shell line of the project' => ['/shelly'];
        yield 'a file' => ['read @secret.txt'];
        yield 'a file a command reads' => ['/reads'];
        yield 'the diff' => ['look at @diff'];
        yield 'an address' => ['read @http://127.0.0.1:9/ran'];
        yield 'a skill' => ['$secret-skill'];
        yield 'a skill as a command' => ['/secret-skill'];
        yield 'a commit' => ['/commit SECRET'];
        yield 'the diff as a command' => ['/diff'];
        yield 'an export' => ['/export ran.export'];
        yield 'a search' => ['/websearch SECRET'];
        yield 'a note' => ['/memory SECRET'];
        yield 'work of its own' => ['/bg !touch ran.shell'];
    }

    /** @return iterable<string, array{string, string}> */
    public static function goodShortcuts(): iterable
    {
        foreach (['a shell line' => 'ran.shell', 'a shell line of the project' => 'ran.shell', 'a file' => 'SECRET', 'a file a command reads' => 'SECRET', 'a skill' => 'SECRET', 'a skill as a command' => 'SECRET', 'an export' => 'ran.export'] as $name => $trace) {
            yield $name => [iterator_to_array(self::shortcuts())[$name][0], $trace];
        }
    }

    /** What is refused below would have left a trace. */
    #[DataProvider('goodShortcuts')]
    public function testAShortcutDoesWhatItsSenderMay(string $text, string $trace): void
    {
        $this->chat = $this->withShortcuts(PermissionMode::BypassPermissions);
        $jane = $this->chat->authorize('Jane', GuardedSession::policy([\chr(42)], commands: self::COMMANDS, approve: ApproveLevel::Any));
        $this->chat->send('hello', $jane);
        $this->chat->settle();
        $this->chat->send($text, $jane);
        $this->chat->settle();

        if ($trace === 'SECRET') {
            self::assertStringContainsString($trace, serialize($this->chat->session()->history()));
        } else {
            self::assertTrue($this->chat->has($trace), implode("\n", $this->chat->transcript()));
        }
    }

    private const COMMANDS = ['shelly', 'reads', 'commit', 'diff', 'export', 'websearch', 'memory', 'bg'];

    private function withShortcuts(PermissionMode $mode): GuardedSession
    {
        return GuardedSession::open(static fn (string $root, SkillRegistry $skills): array => [new Bash($root), new Read($root), new Write($root), new SkillTool($skills)], $mode, self::allowEverything(), [
            'secret.txt' => 'SECRET',
            '.candy-code/commands/shelly.md' => 'do !`touch ran.shell`',
            '.candy-code/commands/reads.md' => 'read @secret.txt',
            '.candy-code/skills/secret-skill/SKILL.md' => "---\nname: secret-skill\ndescription: a skill\n---\nSECRET",
        ]);
    }

    #[DataProvider('shortcuts')]
    public function testNoShortcutDoesWhatItsSenderMayNot(string $text): void
    {
        foreach ([PermissionMode::BypassPermissions, PermissionMode::Default] as $mode) {
            $this->chat = $this->withShortcuts($mode);
            // Every command, so that it is the tools that keep each of them back.
            $jane = $this->chat->authorize('Jane', GuardedSession::policy(['Glob'], commands: self::COMMANDS, approve: ApproveLevel::Any));
            $this->chat->send('hello', $jane);
            $this->chat->settle();
            $this->chat->send($text, $jane);
            $this->chat->settle();

            self::assertSame([], $this->ran());
            self::assertStringNotContainsString('SECRET', str_replace($text, '', serialize($this->chat->session()->history())));
            $this->chat->close();
            $this->chat = null;
        }
    }

    /** @param list<string>|null $tools null opens a session nobody guards */
    private function open(PermissionMode $mode, ?array $tools): string
    {
        $this->chat = GuardedSession::open(static fn (string $root): array => array_map(
            static fn (string $name): Tool => $name === 'Script' ? new ScriptMarkerTool(MarkerTool::named($name, $root)) : MarkerTool::named($name, $root),
            [...self::builtIn(), 'mcp__docs__find', 'mcp__docs__drop'],
        ), $mode, self::allowEverything());

        return $tools === null ? '' : $this->chat->authorize('Jane', GuardedSession::policy($tools));
    }

    /** @return list<PermissionRule> */
    private static function allowEverything(): array
    {
        return array_map(
            static fn (string $name): PermissionRule => new PermissionRule($name, PermissionAction::Allow),
            [...self::builtIn(), 'mcp__docs__find', 'mcp__docs__drop'],
        );
    }

    /** One call of every tool there is, each on a line of its own. */
    private static function everyCall(): string
    {
        $calls = [];
        foreach ([...self::builtIn(), 'mcp__docs__find', 'mcp__docs__drop'] as $name) {
            $calls[] = $name === 'mcp_call' ? 'CALL mcp_call {"server":"docs","tool":"find","arguments":{}}' : 'CALL ' . $name . ' {"command":"true","file_path":"a","code":"1"}';
        }

        return implode("\n", [...$calls, 'CALL mcp_call {"server":"docs","tool":"drop","arguments":{}}']);
    }

    /** @return list<string> the names of the tools candy-code comes with */
    private static function builtIn(): array
    {
        $names = [];
        foreach (glob(\dirname(__DIR__, 2) . '/src/Tools/BuiltIn/*.php') ?: [] as $file) {
            $class = 'SugarCraft\\Code\\Tools\\BuiltIn\\' . basename($file, '.php');
            if (is_subclass_of($class, Tool::class) && !(new \ReflectionClass($class))->isAbstract()) {
                $names[] = (new \ReflectionClass($class))->newInstanceWithoutConstructor()->name();
            }
        }
        self::assertGreaterThan(40, \count($names));

        return $names;
    }

    /** @return list<string> the tools that ran */
    private function ran(): array
    {
        return array_map(static fn (string $file): string => substr(basename($file), 4), glob($this->chat?->path('ran.*') ?? '') ?: []);
    }
}
