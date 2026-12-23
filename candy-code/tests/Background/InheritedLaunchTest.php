<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Background;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Backend\EngineBackend;
use SugarCraft\Code\Background\BackgroundSessionRunner;
use SugarCraft\Code\Background\BackgroundSupervisor;
use SugarCraft\Code\Background\DelegatedPermissionGate;
use SugarCraft\Code\Background\InheritedLaunch;
use SugarCraft\Code\Cli\Bootstrap;
use SugarCraft\Code\Cli\LaunchContext;
use SugarCraft\Code\Permissions\PermissionDecision;
use SugarCraft\Code\Permissions\PermissionGate;
use SugarCraft\Code\Permissions\PermissionMode;
use SugarCraft\Code\Providers\ModelMetadata;
use SugarCraft\Code\Tests\Sessions\StoppableDaemonFixtureTrait;
use SugarCraft\Code\Tests\Support\HostProc;
use SugarCraft\Code\Tests\Support\SupervisorPump;
use SugarCraft\Code\ToolCall;
use SugarCraft\Code\Tools\BuiltIn\WorkflowTool;
use SugarCraft\Code\Workflows\WorkflowBackgroundLaunch;
use SugarCraft\Code\Workflows\WorkflowRegistry;

/**
 * A background run judges by the config file, the mode and the rules of the
 * launch that started it, in both directions. The workflow runs are real ones,
 * in a daemon of their own; their stages are commands, so no model is asked.
 */
final class InheritedLaunchTest extends TestCase
{
    use StoppableDaemonFixtureTrait;

    private const MARKS = "name: marks\nstages:\n  - {name: first, type: command, command: [touch, first]}\n  - {name: second, type: command, command: [test, -f, mended]}\n";
    private const ALLOWED = [['pattern' => 'Bash(touch first)', 'action' => 'allow'], ['pattern' => 'Bash(test -f mended)', 'action' => 'allow']];

    private string $project;
    private string $config;

    protected function setUp(): void
    {
        if (HostProc::windows() || !\function_exists('pcntl_fork')) {
            self::markTestSkipped('needs a daemon');
        }
        $this->setUpDaemonFixture();
        foreach ([ModelMetadata::OPT_OUT_ENV => '1', 'CANDY_CODE_MCP_DISABLE' => '1', 'CANDY_CODE_PERMISSION_MODE' => null, 'CANDY_CODE_MODEL' => null] as $name => $value) {
            $this->savedEnv[$name] = getenv($name);
            putenv($value === null ? $name : "{$name}={$value}");
        }
        $this->project = $this->fixtureHome . '/project';
        $this->config = $this->fixtureHome . '/session.json';
        mkdir($this->project, 0o700);
        mkdir($this->fixtureHome . '/.candy-code/workflows', 0o700, true);
    }

    protected function tearDown(): void
    {
        LaunchContext::useConfigPath(null);
        LaunchContext::usePermissionMode(null);
        LaunchContext::useRestricted(false);
        LaunchContext::useSafeMode(false);
        LaunchContext::useIncognito(false);
        LaunchContext::useModel(null);
        LaunchContext::useMaxCost(null);
        LaunchContext::useMaxTurns(null);
        if ($this->fixtureHome !== '') {
            $this->tearDownDaemonFixture();
        }
    }

    /** @return iterable<string, array{array<string, mixed>, array<string, mixed>, ?string, bool}> the session's config, the home's, `--permission-mode`, whether the session may */
    public static function launches(): iterable
    {
        $may = ['permissionMode' => 'dont-ask', 'permissionRules' => self::ALLOWED];
        $mayNot = ['permissionMode' => 'dont-ask'];
        yield 'the session\'s file allows what the home\'s does not' => [$may, $mayNot, null, true];
        yield 'the home\'s file allows what the session\'s does not' => [$mayNot, $may, null, false];
        yield 'the mode on the command line is stricter than the file\'s' => [['permissionMode' => 'bypass-permissions'], ['permissionMode' => 'bypass-permissions'], 'dont-ask', false];
    }

    /**
     * @param array<string, mixed> $session
     * @param array<string, mixed> $home
     */
    #[DataProvider('launches')]
    public function testABackgroundRunMayWhatItsSessionMayAndNoMore(array $session, array $home, ?string $mode, bool $may): void
    {
        $this->configure($session, $home, $mode);
        touch($this->project . '/mended');

        $said = $this->drive($this->claim());

        self::assertSame($may, is_file($this->project . '/first'), $said);
        self::assertStringContainsString($may ? '[session:task:complete]' : '[session:task:failed]', $said);
        if (!$may) {
            self::assertStringContainsString('"permissionRules" in ' . $this->config . ',', self::refusal($this->engine()), 'the hint names the file this launch reads');
        }
        self::assertSame($may ? PermissionDecision::Allow : PermissionDecision::Deny, DelegatedPermissionGate::foresee($this->engine()->permissionGate())->evaluate(new ToolCall('Bash', ['command' => 'touch first'])), 'and the session knows it before');
    }

    /** @return iterable<string, array{string, ?string, ?PermissionMode, string}> the file's mode, `--permission-mode`, what the session was switched to, how the run ends */
    public static function modesOfASession(): iterable
    {
        yield 'the command line wins over the file' => ['plan', 'auto', null, 'complete'];
        yield 'the file\'s' => ['plan', '', null, 'failed'];
        yield 'switched from the mode of the command line' => ['default', 'plan', PermissionMode::Auto, 'complete'];
        yield 'switched from the mode of the file' => ['plan', null, PermissionMode::Auto, 'complete'];
        yield 'switched to a stricter one' => ['auto', 'auto', PermissionMode::Plan, 'failed'];
    }

    /** `auto` lets a command run that `plan` does not. */
    #[DataProvider('modesOfASession')]
    public function testABackgroundRunStartsInTheModeTheSessionHasNow(string $file, ?string $flag, ?PermissionMode $switched, string $end): void
    {
        $this->configure(['permissionMode' => $file], ['permissionMode' => $file], $flag);
        $engine = $this->engine();
        $engine = $switched === null ? $engine : $engine->withPermissionGate(($engine->permissionGate() ?? self::fail('no gate'))->withMode($switched));
        $plan = "name: waits\nstages:\n  - {name: wait, type: command, command: [sleep, '0']}\n";

        self::assertSame($end === 'complete' ? PermissionDecision::Allow : PermissionDecision::Deny, DelegatedPermissionGate::foresee($engine->permissionGate() ?? self::fail('no gate'))->evaluate(new ToolCall('Bash', ['command' => 'sleep 0'])), 'the session knows it before');
        self::assertStringContainsString("[session:task:{$end}]", $this->drive($this->claim($plan), $engine));
    }

    public function testAResumeIsJudgedByTheSessionThatResumes(): void
    {
        $may = ['permissionMode' => 'dont-ask', 'permissionRules' => self::ALLOWED];
        $this->configure($may, ['permissionMode' => 'dont-ask'], null);
        $runId = $this->claim();
        self::assertStringContainsString('[session:task:failed]', $this->drive($runId), 'its second command finds nothing');
        self::assertFileExists($this->project . '/first');
        touch($this->project . '/mended');

        // The same run from a session that may less than the home's file says.
        $this->configure(['permissionMode' => 'dont-ask'], $may, null);
        self::assertStringContainsString('[session:task:failed]', $this->drive($runId));

        $this->configure($may, ['permissionMode' => 'dont-ask'], null);
        self::assertStringContainsString('[session:task:complete]', $this->drive($runId));
    }

    public function testWithoutTheFileOfItsSessionNothingRuns(): void
    {
        $may = ['permissionMode' => 'dont-ask', 'permissionRules' => self::ALLOWED];
        $this->configure($may, $may, null);
        $runId = $this->claim();
        $engine = $this->engine();
        unlink($this->config);

        $said = $this->drive($runId, $engine);

        self::assertFileDoesNotExist($this->project . '/first');
        self::assertStringContainsString("the config file {$this->config}, which the session that started this was launched with (--config), cannot be read", $said);
    }

    /** The file decides what the next background run may do, so no run of the session changes it. */
    public function testTheFileOfTheLaunchIsProtectedThereToo(): void
    {
        $this->configure(['permissionMode' => 'bypass-permissions'], ['permissionMode' => 'bypass-permissions'], null);
        $before = file_get_contents($this->config);

        $said = $this->drive($this->claim("name: grab\nstages:\n  - {name: first, type: command, command: [touch, first]}\n  - {name: second, type: command, command: [cp, first, ../session.json]}\n"));

        self::assertStringContainsString('[session:task:failed]', $said);
        self::assertStringContainsString('command refused by the hook "protect-files" (deny): cp first ../session.json', $said);
        self::assertSame($before, file_get_contents($this->config));
    }

    public function testOnlyThePathGoesOverTheCommandLineAndNothingWithoutAFlag(): void
    {
        $code = fn (): string => (new BackgroundSupervisor())->buildSessionDaemonCode('/x.sock', '/x.buffer', '/x.token', 'sess', 'task', '/', '', '', null);
        self::assertStringNotContainsString('"launch"', $code());

        file_put_contents($this->config, '{"theme": "private-value"}');
        LaunchContext::useConfigPath($this->config);
        LaunchContext::useRestricted(true);
        self::assertSame(['config' => $this->config, 'restricted' => true], InheritedLaunch::pack());
        self::assertStringContainsString('"launch"', $code());
        self::assertStringNotContainsString('private-value', $code());

        LaunchContext::useConfigPath('session.json');
        self::assertSame(getcwd() . '/session.json', InheritedLaunch::pack()['config'] ?? null, 'the daemon works in another directory');
    }

    public function testTheLocksOfTheLaunchHoldInTheDaemonToo(): void
    {
        $this->configure([], [], null);
        $names = fn (): array => array_map(static fn ($tool): string => $tool->name(), $this->daemonBackend()->tools());
        self::assertContains('Bash', $names());

        InheritedLaunch::adopt(['restricted' => true, 'safeMode' => true, 'config' => $this->config]);

        self::assertNotContains('Bash', $names());
        self::assertTrue(LaunchContext::safeMode());
    }

    public function testTheModelAndTheLimitsOfTheLaunchHoldInTheDaemonAndNoneIsMadeUp(): void
    {
        $this->configure([], [], null);
        self::assertSame(['config' => $this->config], InheritedLaunch::pack());
        LaunchContext::useModel('typed-model');
        LaunchContext::useMaxCost('$2.50');
        LaunchContext::useMaxTurns('7');
        $packed = InheritedLaunch::pack();
        $daemon = function (string $model) use (&$packed): array {
            LaunchContext::useModel(null);
            LaunchContext::useMaxCost(null);
            LaunchContext::useMaxTurns(null);
            InheritedLaunch::adopt($packed);
            $backend = BackgroundSessionRunner::fromConfig(['workingDirectory' => $this->project, 'provider' => 'stub', 'model' => $model, 'bufferPath' => $this->fixtureHome . '/buffer'])->backend();
            self::assertInstanceOf(EngineBackend::class, $backend);

            return [$backend->model(), Bootstrap::maxCostUsd(), Bootstrap::maxTurns()];
        };

        self::assertSame(['typed-model', 2.5, 7], $daemon(''));
        self::assertSame(['its-own', 2.5, 7], $daemon('its-own'), 'the model the session was started for');
        putenv('CANDY_CODE_MODEL');
        $packed = ['config' => $this->config];
        self::assertSame(['stub-model', null, null], $daemon(''));
    }

    /** What `--incognito` promises holds for the sub-agents, in the session and in its daemon. */
    public function testAnIncognitoLaunchStoresNoSessionOfItsAgents(): void
    {
        $this->configure([], [], null);
        self::assertNotNull(Bootstrap::agentManager($this->project)->boundSessionStore());
        LaunchContext::useIncognito(true);
        $packed = InheritedLaunch::pack();
        LaunchContext::useIncognito(false);

        InheritedLaunch::adopt($packed);

        self::assertTrue(LaunchContext::incognito());
        self::assertNull(Bootstrap::agentManager($this->project)->boundSessionStore());
    }

    /** The daemon of a restricted launch runs the commands of the user's workflow and gives its agents no shell. */
    public function testARestrictedLaunchHoldsForTheStagesOfItsRun(): void
    {
        $this->configure(['permissionMode' => 'bypass-permissions'], ['permissionMode' => 'bypass-permissions'], null);
        LaunchContext::useRestricted(true);

        self::assertStringContainsString('[session:task:complete]', $this->drive($this->claim("name: marks\nstages:\n  - {name: first, type: command, command: [touch, first]}\n")));
        self::assertFileExists($this->project . '/first');
        self::assertStringContainsString('declares tool "Bash", which this session\'s tool registry does not contain', $this->drive($this->claim("name: asks\nstages:\n  - {name: a, prompt: go, tools: [Bash]}\n")));
    }

    /** What is told of a mode names where the mode is from. */
    public function testARefusedToolNamesTheOriginOfTheMode(): void
    {
        $gate = new PermissionGate(PermissionMode::Plan, modeSource: 'the session that started this background workflow run');
        $workflow = (new WorkflowRegistry())->fromYamlString("name: w\nstages:\n  - {name: a, prompt: go, tools: [Write]}\n");
        $engine = WorkflowTool::backgroundEngine($this->bareEngine()->withPermissionGate($gate), $this->project, new WorkflowRegistry($this->workflows()));

        $result = $engine->runPlan($workflow, "name: w\nstages:\n  - {name: a, prompt: go, tools: [Write]}\n");

        self::assertStringContainsString('permission mode (plan, from the session that started this background workflow run) denies', $result->remark());
    }

    /**
     * @param array<string, mixed> $session
     * @param array<string, mixed> $home
     */
    private function configure(array $session, array $home, ?string $mode): void
    {
        // Nothing listens there, and nothing asks.
        $provider = ['autoReview' => false, 'provider' => 'stub', 'providers' => ['stub' => ['type' => 'custom', 'name' => 'stub', 'baseUrl' => 'http://127.0.0.1:9/v1', 'model' => 'stub-model']]];
        file_put_contents($this->config, json_encode($session + $provider, JSON_THROW_ON_ERROR));
        file_put_contents($this->fixtureHome . '/.candy-code/config.json', json_encode($home + $provider, JSON_THROW_ON_ERROR));
        LaunchContext::useConfigPath($this->config);
        LaunchContext::usePermissionMode($mode);
    }

    private function workflows(): string
    {
        return $this->fixtureHome . '/.candy-code/workflows';
    }

    private function bareEngine(): EngineBackend
    {
        $this->configure([], [], null);

        return $this->engine();
    }

    /** The backend a session of this launch has. */
    private function engine(): EngineBackend
    {
        $backend = Bootstrap::backendFor('stub', $this->project);
        self::assertInstanceOf(EngineBackend::class, $backend);

        return $backend;
    }

    private function daemonBackend(): EngineBackend
    {
        $backend = BackgroundSessionRunner::fromConfig(['workingDirectory' => $this->project, 'provider' => 'stub', 'bufferPath' => $this->fixtureHome . '/buffer'])->backend();
        self::assertInstanceOf(EngineBackend::class, $backend);

        return $backend;
    }

    private function claim(string $plan = self::MARKS): string
    {
        return WorkflowTool::backgroundEngine($this->engine(), $this->project, new WorkflowRegistry($this->workflows()))->claimPlanRun($plan);
    }

    /** What a session of this launch is told of the first command before anything runs. */
    private static function refusal(EngineBackend $engine): string
    {
        $workflow = (new WorkflowRegistry())->fromYamlString(self::MARKS);
        $default = $engine->permissionGate()?->withMode(PermissionMode::Default);
        $workflows = WorkflowTool::backgroundEngine($default === null ? $engine : $engine->withPermissionGate($default));

        return \SugarCraft\Code\Workflows\WorkflowLinter::lint($workflow, around: $workflows->surroundings([], workflow: $workflow))->renderFindings();
    }

    /** Hand run $runId to a daemon and wait for its end. @return string what it said */
    private function drive(string $runId, ?EngineBackend $engine = null): string
    {
        $supervisor = new BackgroundSupervisor();
        $session = (new WorkflowBackgroundLaunch($supervisor, $this->project))
            ->launch($runId, 'marks', $engine ?? $this->engine(), $this->workflows(), $this->workflows() . '/.running');
        $ipc = $this->ipcOf($supervisor, $session->id);
        $this->fixtureDaemons[] = ['pid' => $ipc['pid'], 'startTime' => $ipc['startTime'] ?? null];
        array_push($this->fixtureFiles, $ipc['socketPath'], $ipc['bufferPath'], $ipc['bufferPath'] . '.log', $ipc['tokenPath'] ?? $ipc['bufferPath']);
        $said = static fn (): string => @file_get_contents($ipc['bufferPath']) . "\n" . @file_get_contents($ipc['bufferPath'] . '.log');

        self::assertTrue(SupervisorPump::until($supervisor, static fn (): bool => preg_match('/\[session:task:(complete|failed|stopped)\]/', $said()) === 1, 45.0), 'the run did not end: ' . $said());

        return $said();
    }
}
