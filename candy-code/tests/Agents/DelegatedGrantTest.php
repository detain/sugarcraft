<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Agents;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Agents\Agent;
use SugarCraft\Code\Agents\AgentManager;
use SugarCraft\Code\Agents\DelegatedGrant;
use SugarCraft\Code\Agents\PrimaryAgent;
use SugarCraft\Code\Backend\EngineBackend;
use SugarCraft\Code\Background\BackgroundSessionRunner;
use SugarCraft\Code\Background\BackgroundSupervisor;
use SugarCraft\Code\Skills\SkillRegistry;
use SugarCraft\Code\Tests\Support\RosterAgent;
use SugarCraft\Code\Tests\Support\ScriptedProvider;
use SugarCraft\Code\ToolCall;
use SugarCraft\Code\Tools\BuiltIn\Bash;
use SugarCraft\Code\Tools\BuiltIn\Read;
use SugarCraft\Code\Tools\BuiltIn\TaskTool;
use SugarCraft\Code\Tools\BuiltIn\Write;
use SugarCraft\Code\Tools\Tool;
use SugarCraft\Code\Workflows\WorkflowBackgroundLaunch;

/** A background run is held to the lists of the agent that delegated it, as a foreground run is. */
final class DelegatedGrantTest extends TestCase
{
    public function testTheListsOfTheDelegatingAgentReachTheDaemonWhole(): void
    {
        $lead = new Agent(...array_merge(get_object_vars(RosterAgent::named('lead', ['Read', 'Bash(git log*)'])), [
            'disallowedTools' => ['Bash(git push*)'],
            'bashPatternsOnly' => true,
        ]));
        [, $engine] = PrimaryAgent::apply(self::engine(), self::manager(), $lead);

        $workflow = (new WorkflowBackgroundLaunch(new BackgroundSupervisor(tempRoot: sys_get_temp_dir())))->arguments('plan-00000001-1', 'x', $engine, '/w', '/w/.running');
        self::assertSame(DelegatedGrant::pack($engine), $workflow['delegation']['grant'] ?? null);

        // The spawn block is read back out of argv JSON by the daemon.
        $block = (new \ReflectionMethod(TaskTool::class, 'delegationBlock'))->invoke(new TaskTool(), $engine, 'helper', '', '', '', null, null, null);
        $spawned = json_decode((string) json_encode($block), true);
        $delegation = (new \ReflectionMethod(BackgroundSessionRunner::class, 'delegationFrom'))->invoke(null, $spawned);
        $held = DelegatedGrant::hold(self::engine(), self::manager(), $delegation['grant'] ?? '');

        self::assertSame(['Bash', 'Read'], self::names($held));
        $agent = $held->agentGrant()?->agent();
        self::assertNotNull($agent);
        self::assertSame(['Read', 'Bash(git log*)'], $agent->tools);
        self::assertSame(['Bash(git push*)'], $agent->disallowedTools);
        self::assertTrue($agent->bashPatternsOnly);

        $manager = self::manager();
        $manager->register(RosterAgent::named('helper'));
        $helper = $manager->createSubAgent('helper', 'x');
        $why = static fn (string $command): ?string => $manager->grantRefusalFor(new ToolCall('Bash', ['command' => $command]), $helper, null, $helper->agent->heldTo($agent));
        self::assertNull($why('git log -1'));
        self::assertNotNull($why('npm publish'));
        self::assertNotNull($why('git push'));
    }

    public function testASessionWithoutAnAgentSendsNothing(): void
    {
        self::assertSame('', DelegatedGrant::pack(self::engine()));
        $engine = self::engine();
        self::assertSame($engine, DelegatedGrant::hold($engine, self::manager(), ''));
    }

    /** @return iterable<string, array{0: string}> */
    public static function unreadable(): iterable
    {
        yield 'not JSON' => ['{'];
        yield 'no agent' => ['{"tools":[]}'];
        yield 'a list is missing' => ['{"agent":"lead","tools":["Read"],"mcpServers":[]}'];
        yield 'a list is not one' => ['{"agent":"lead","tools":"Read","disallowedTools":[],"mcpServers":[]}'];
        yield 'an entry is not a rule' => ['{"agent":"lead","tools":[7],"disallowedTools":[],"mcpServers":[]}'];
    }

    #[DataProvider('unreadable')]
    public function testListsThatCannotBeReadRefuseTheRun(string $packed): void
    {
        $this->expectException(\RuntimeException::class);
        DelegatedGrant::hold(self::engine(), self::manager(), $packed);
    }

    private static function engine(): EngineBackend
    {
        return EngineBackend::new(new ScriptedProvider([]), 'm')->withTools(self::tools());
    }

    private static function manager(): AgentManager
    {
        return new AgentManager(new ScriptedProvider([]), new SkillRegistry(), toolRegistry: self::tools(), toolUniverse: self::tools());
    }

    /** @return list<Tool> */
    private static function tools(): array
    {
        return [new Read(), new Write(), new Bash()];
    }

    /** @return list<string> */
    private static function names(EngineBackend $engine): array
    {
        $names = array_map(static fn (Tool $tool): string => $tool->name(), $engine->tools());
        sort($names);

        return $names;
    }
}
