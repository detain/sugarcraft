<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Backend;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Backend\CallForecast;
use SugarCraft\Code\Backend\EngineBackend;
use SugarCraft\Code\Hooks\HookEvent;
use SugarCraft\Code\Hooks\HookManager;
use SugarCraft\Code\Hooks\HookRegistry;
use SugarCraft\Code\Hooks\ScriptHook;
use SugarCraft\Code\Permissions\PermissionAction;
use SugarCraft\Code\Permissions\PermissionDecision;
use SugarCraft\Code\Permissions\PermissionGate;
use SugarCraft\Code\Permissions\PermissionMode;
use SugarCraft\Code\Permissions\PermissionRule;
use SugarCraft\Code\Permissions\SafetyClassifier;
use SugarCraft\Code\Tests\Server\Support\ProtocolFixture;
use SugarCraft\Code\Tests\Support\HomeSandboxTrait;
use SugarCraft\Code\Tests\Support\ScriptedProvider;
use SugarCraft\Code\ToolCall;
use SugarCraft\Code\Tools\BuiltIn\Bash;
use SugarCraft\Code\Tools\BuiltIn\Write;

final class CallForecastTest extends TestCase
{
    use HomeSandboxTrait;

    public function testAToolTheSessionDoesNotHaveIsRefused(): void
    {
        self::assertSame(PermissionDecision::Deny, $this->of($this->allowing(), new HookManager(new HookRegistry()), ['Read'])->decision);
        self::assertSame(PermissionDecision::Allow, $this->of($this->allowing(), new HookManager(new HookRegistry()), ['Bash'])->decision);
    }

    /** Whatever its name: a command that does a tool's work asks for it by that. */
    #[TestWith(['Workflow'])]
    #[TestWith(['Task'])]
    #[TestWith(['Memory'])]
    #[TestWith(['Recall'])]
    #[TestWith(['ShellStop'])]
    public function testEveryToolALaunchBuildsIsMissed(string $name): void
    {
        self::assertSame(PermissionDecision::Deny, $this->foretold($name, ['Read']));
        self::assertSame(PermissionDecision::Allow, $this->foretold($name, ['Read', $name]));
        self::assertSame(PermissionDecision::Allow, $this->foretold($name, null));
    }

    /** One without a key or a server says so itself; one the settings took away is refused. */
    #[TestWith(['WebSearch', '{"disabledTools":["Web*"]}'])]
    #[TestWith(['GenerateImage', '{"allowedTools":["Read"]}'])]
    #[TestWith(['mcp__srv__review', '{"disabledTools":["mcp__srv__*"]}'])]
    public function testTheSettingsOfTheLaunchAreAskedAboutTheRest(string $name, string $config): void
    {
        self::assertSame(PermissionDecision::Allow, $this->foretold($name, ['Read']));

        $home = sys_get_temp_dir() . '/cfh' . bin2hex(random_bytes(4));
        $this->useHomeSandbox($home);
        try {
            mkdir($home . '/.candy-code', 0o700);
            file_put_contents($home . '/.candy-code/config.json', $config);

            $answers = [$this->foretold($name, ['Read']), $this->foretold($name, null)];
        } finally {
            $this->restoreHomeSandbox();
            ProtocolFixture::removeTree($home);
        }
        self::assertSame([PermissionDecision::Deny, PermissionDecision::Deny], $answers);
    }

    public function testNoGateIsNoYes(): void
    {
        self::assertSame(PermissionDecision::Ask, $this->of(null, null)->decision);
    }

    /** What the reviewer alone could tell is for a person, and nobody was asked. */
    public function testAnAutoGateKeepsItsCount(): void
    {
        $gate = new PermissionGate(PermissionMode::Auto, [], new SafetyClassifier());
        $before = $gate->autoBreaker();

        self::assertSame(PermissionDecision::Deny, $this->of($gate, null, command: 'terraform destroy')->decision);
        self::assertSame($before, $gate->autoBreaker());
    }

    /** A project's hook is a program: it may not run for a question, and may not be left out either. */
    public function testACallAProjectHookWouldSeeIsUnseen(): void
    {
        $marker = sys_get_temp_dir() . '/cft' . bin2hex(random_bytes(4));
        $hooks = new HookManager(new HookRegistry());
        $hooks->register(new ScriptHook('project', HookEvent::PreToolUse, 'Bash', 'touch ' . $marker, ''));

        $forecast = $this->of($this->allowing(), $hooks);

        self::assertTrue($forecast->unseen);
        self::assertSame(PermissionDecision::Deny, $forecast->decision);
        self::assertFileDoesNotExist($marker);
    }

    /** The guards of a chain an engine never made are asked all the same. */
    public function testTheBuiltInGuardsAreAsked(): void
    {
        $gate = new PermissionGate(PermissionMode::Default, [new PermissionRule('*', PermissionAction::Allow)]);
        $engine = EngineBackend::new(new ScriptedProvider([]), 'm')->withPermissionGate($gate)->withTools([new Bash(), new Write()]);

        self::assertSame(PermissionDecision::Allow, $engine->foresee(new ToolCall('Bash', ['command' => 'touch a']), sys_get_temp_dir())->decision);
        self::assertNotSame(PermissionDecision::Allow, $engine->foresee(new ToolCall('Write', ['file_path' => '.env', 'content' => 'x']), sys_get_temp_dir())->decision);
    }

    /** @param list<string>|null $tools */
    private function foretold(string $name, ?array $tools): PermissionDecision
    {
        return CallForecast::of(new ToolCall($name, []), sys_get_temp_dir(), $tools, $this->allowing(), null)->decision;
    }

    private function allowing(): PermissionGate
    {
        return new PermissionGate(PermissionMode::BypassPermissions);
    }

    /** @param list<string>|null $tools */
    private function of(?PermissionGate $gate, ?HookManager $hooks, ?array $tools = null, string $command = 'touch a'): CallForecast
    {
        return CallForecast::of(new ToolCall('Bash', ['command' => $command]), sys_get_temp_dir(), $tools, $gate, $hooks);
    }
}
