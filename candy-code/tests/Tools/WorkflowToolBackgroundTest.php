<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Tools;

use SugarCraft\Code\Backend\EngineBackend;
use SugarCraft\Code\Background\BackgroundSupervisor;
use SugarCraft\Code\Providers\CompleteResponse;
use SugarCraft\Code\Tests\Support\ScriptedProvider;
use SugarCraft\Code\Tools\Tool;
use SugarCraft\Code\Tools\BuiltIn\WorkflowTool;
use PHPUnit\Framework\TestCase;

/**
 * The background dispatch decisions of the Workflow tool: what may leave the
 * turn, what must not, and how a run that cannot leave is reported. No test
 * here may reach spawnSession — every case is either refused, forced inline,
 * or held back by the ask-free gate before a daemon is ever asked for.
 */
final class WorkflowToolBackgroundTest extends TestCase
{
    /** @var list<string> */
    private array $roots = [];

    protected function tearDown(): void
    {
        foreach ($this->roots as $root) {
            self::removeDirectory($root);
        }

        parent::tearDown();
    }

    public function testTheBackgroundInputMustBeABoolean(): void
    {
        $result = $this->tool(new ScriptedProvider([]))->execute(['background' => 'yes', 'plan' => "stages:\n  - name: a\n    prompt: go\n"]);

        self::assertTrue($result->isError());
        self::assertStringContainsString('"background" must be true or false.', $result->content());
    }

    public function testAResumeWithoutItsPlanNeedsTheDaemon(): void
    {
        $result = $this->tool(new ScriptedProvider([]))->execute(['resumeFrom' => 'plan-whatever']);

        self::assertTrue($result->isError());
        self::assertStringContainsString('runs in the background only', $result->content());
    }

    public function testExplicitFalseKeepsTheRunInTheTurnEvenWithADaemonBound(): void
    {
        $provider = new ScriptedProvider([new CompleteResponse(content: 'done')]);
        $result = $this->tool($provider)->withBackgroundSupervisor($this->supervisor())
            ->execute(['background' => false, 'plan' => "stages:\n  - name: a\n    prompt: go\n"]);

        self::assertFalse($result->isError());
        self::assertStringContainsString("Workflow 'plan' completed", $result->content());
        self::assertCount(1, $provider->requests, 'the stage ran in this turn');
    }

    public function testAPlanThatCouldAskRunsInlineWithTheReasonNamed(): void
    {
        $provider = new ScriptedProvider([new CompleteResponse(content: 'done')]);
        $result = $this->tool($provider, [$this->probe('Bash')])->withBackgroundSupervisor($this->supervisor())
            ->execute(['plan' => "stages:\n  - name: build\n    prompt: go\n"]);

        self::assertFalse($result->isError(), 'the run still happens — in the foreground');
        self::assertStringStartsWith('Foreground note: stage "build" may ask', $result->content());
        self::assertStringContainsString('The run executes here instead.', $result->content());
        self::assertCount(1, $provider->requests, 'no daemon was asked to hold the ask');
    }

    public function testADryRunNeverLeavesTheTurn(): void
    {
        $result = $this->tool(new ScriptedProvider([]))->withBackgroundSupervisor($this->supervisor())
            ->execute(['dryRun' => true, 'plan' => "stages:\n  - name: a\n    prompt: go\n"]);

        self::assertStringStartsWith('Dry run of workflow', $result->content(), 'the gate stayed closed for the preview');
    }

    public function testAPlanlessResumeWithADaemonRefusesWithTheReasonInsteadOfCrashing(): void
    {
        $provider = new ScriptedProvider([]);
        $result = $this->tool($provider)->withBackgroundSupervisor($this->supervisor())
            ->execute(['resumeFrom' => 'plan-fake']);

        self::assertTrue($result->isError(), 'a default-mode planless resume never runs inline and never fatalled');
        self::assertStringContainsString('background only', $result->content());
        self::assertStringContainsString('does not bypass permission prompts', $result->content(), 'the reason is named');
        self::assertSame([], $provider->requests, 'no stage was dispatched');
    }

    public function testTheSettingCanOptEveryUnstatedCallOutOfTheDaemon(): void
    {
        // The same call the shipped default sends to the daemon (test above):
        // with `workflow.background` off it is no longer a background call,
        // and the resume-only refusal names the real reason.
        $provider = new ScriptedProvider([]);
        $result = $this->tool($provider)->withBackgroundSupervisor($this->supervisor())
            ->withBackgroundDefault(false)
            ->execute(['resumeFrom' => 'plan-fake']);

        self::assertTrue($result->isError());
        self::assertStringContainsString('runs in the background only', $result->content(), 'the opt-out took the daemon path away');
        self::assertStringNotContainsString('does not bypass permission prompts', $result->content(), 'the default-on reason never formed');
        self::assertSame([], $provider->requests, 'no stage was dispatched');
    }

    public function testTheOptOutNeverFormsAForegroundReason(): void
    {
        // A plan that could ask names its reason when the daemon was asked at
        // all (the test above). With `workflow.background` off the daemon is
        // never asked, so no reason forms and the run simply happens here.
        $provider = new ScriptedProvider([new CompleteResponse(content: 'done')]);
        $result = $this->tool($provider, [$this->probe('Bash')])->withBackgroundSupervisor($this->supervisor())
            ->withBackgroundDefault(false)
            ->execute(['plan' => "stages:\n  - name: build\n    prompt: go\n"]);

        self::assertFalse($result->isError());
        self::assertStringNotContainsString('Foreground note:', $result->content(), 'the daemon was never asked, so no reason was formed');
        self::assertStringContainsString("Workflow 'plan' completed", $result->content());
        self::assertCount(1, $provider->requests, 'the opt-out ran it here, not in the daemon');
    }

    private function supervisor(): BackgroundSupervisor
    {
        return new BackgroundSupervisor(tempRoot: $this->root());
    }

    /** Same engine shape the sibling tool tests use: scripted provider, no gate — non-read tools ask by the fork law. */
    private function tool(ScriptedProvider $provider, array $tools = []): WorkflowTool
    {
        return (new WorkflowTool($this->root()))->withEngine(EngineBackend::new($provider, 'm')->withTools($tools));
    }

    private function root(): string
    {
        $root = \sys_get_temp_dir() . '/candy_code_wf_bg_' . \uniqid('', true);
        \mkdir($root, 0o700);
        $this->roots[] = $root;

        return $root;
    }

    private static function removeDirectory(string $dir): void
    {
        if (!\is_dir($dir)) {
            return;
        }

        foreach (\scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $path = $dir . '/' . $entry;
            \is_dir($path) ? self::removeDirectory($path) : @\unlink($path);
        }

        @\rmdir($dir);
    }

    private static function probe(string $name): Tool
    {
        return new class ($name) implements Tool {
            public function __construct(private string $toolName)
            {
            }

            public function name(): string
            {
                return $this->toolName;
            }

            public function description(): string
            {
                return 'probe';
            }

            public function inputSchema(): array
            {
                return ['type' => 'object', 'properties' => []];
            }

            public function execute(array $args): \SugarCraft\Code\Tools\ToolResult
            {
                return new \SugarCraft\Code\Tools\ToolResult('', 'ok');
            }
        };
    }
}
