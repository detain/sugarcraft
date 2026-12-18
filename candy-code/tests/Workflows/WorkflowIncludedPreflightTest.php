<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Workflows;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Agents\AgentWorkerPool;
use SugarCraft\Code\Agents\EngineExecutor;
use SugarCraft\Code\Backend\EngineBackend;
use SugarCraft\Code\Providers\CompleteResponse;
use SugarCraft\Code\Tests\Support\ScriptedProvider;
use SugarCraft\Code\Tools\Tool;
use SugarCraft\Code\Tools\ToolResult;
use SugarCraft\Code\Workflows\WorkflowEngine;
use SugarCraft\Code\Workflows\WorkflowRegistry;
use SugarCraft\Code\Workflows\WorkflowStatus;

/**
 * Pre-flight looks INSIDE a `uses:` stage's child body before the run starts.
 *
 * A tool the session cannot resolve, or an unloadable child (a malformed
 * bound such as `timeout: soon`, or a name no tier holds), used to surface
 * only when the PARENT reached that stage — after every earlier stage had
 * already billed real work. These tests pin the opposite: the parent runs
 * zero provider calls once such a defect sits inside an included workflow,
 * and the refusal names the child and says nothing was dispatched. A clean
 * child still runs end-to-end (the no-regression arm). The two chain doors —
 * a cycle and a run past the depth cap — are deliberately left to dispatch,
 * each with the full walked path in its message; the pre-flight descent
 * merely stops at them, and one test per door pins that its stage still
 * refuses exactly as before with the earlier stage legitimately run.
 */
final class WorkflowIncludedPreflightTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/w1-incl-' . uniqid((string) getmypid(), true);
        mkdir($this->dir, 0700);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            unlink($file);
        }
        @rmdir($this->dir);
    }

    public function testAToolRefusedInsideAUsedWorkflowIsRefusedBeforeTheFirstStageRuns(): void
    {
        $registry = new WorkflowRegistry($this->dir . '/');
        $registry->register((new WorkflowRegistry())->fromYamlString(<<<'YAML'
            name: badkid
            stages:
              - {name: kidwork, prompt: k, tools: [Ghost]}
            YAML));
        [$engine, $provider] = $this->engine($registry, ['never']);

        $result = $engine->runWorkflow((new WorkflowRegistry())->fromYamlString(<<<'YAML'
            name: pf
            stages:
              - {name: first, prompt: survey, tools: [Read]}
              - {name: wrap, uses: badkid}
            YAML), []);

        self::assertSame(WorkflowStatus::Failed, $result->status);
        self::assertSame('wrap', $result->firstFailure()?->stageName);
        $error = (string) $result->firstFailure()?->error;
        self::assertStringContainsString("Included workflow 'badkid'", $error);
        self::assertStringContainsString('Ghost', $error);
        self::assertStringContainsString('Nothing was dispatched.', $error);
        self::assertSame([], $provider->requests, 'the parent stage before the uses ran nothing');
    }

    public function testAChildThatCyclesBackIntoTheParentIsRefusedAtItsStage(): void
    {
        $registry = new WorkflowRegistry($this->dir . '/');
        // Register the ancestor too: the uses-stage LOADS the name before the
        // chain door can name it a cycle, so an unregistered ancestor would
        // refuse as a load failure instead.
        $cycle = (new WorkflowRegistry())->fromYamlString(<<<'YAML'
            name: cyc_out
            stages:
              - {name: first, prompt: survey, tools: [Read]}
              - {name: body, uses: cyc_in}
            YAML);
        $registry->register($cycle);
        $registry->register((new WorkflowRegistry())->fromYamlString(<<<'YAML'
            name: cyc_in
            stages:
              - {name: back, uses: cyc_out}
            YAML));
        [$engine, $provider] = $this->engine($registry, ['one']);

        $result = $engine->runWorkflow($cycle, []);

        self::assertSame(WorkflowStatus::Failed, $result->status);
        self::assertSame('body', $result->firstFailure()?->stageName);
        $error = (string) $result->firstFailure()?->error;
        self::assertStringContainsString('is already in this', $error);
        self::assertStringContainsString('cyc_out -> cyc_in -> cyc_out', $error);
        // The walk ends at the ancestor; the door itself is the dispatch's,
        // so the stage before the uses has legitimately run by the refusal.
        self::assertCount(1, $provider->requests);
    }

    public function testAChainPastTheDepthCapIsRefusedAtItsStage(): void
    {
        $registry = new WorkflowRegistry($this->dir . '/');
        foreach ([['cc', 'dd'], ['bb', 'cc']] as [$name, $uses]) {
            $registry->register((new WorkflowRegistry())->fromYamlString(
                "name: {$name}\nstages:\n  - {name: body, uses: {$uses}}\n"
            ));
        }
        $registry->register((new WorkflowRegistry())->fromYamlString(<<<'YAML'
            name: dd
            stages:
              - {name: deep, prompt: d, tools: [Read]}
            YAML));
        [$engine, $provider] = $this->engine($registry, ['one']);

        $result = $engine->runWorkflow((new WorkflowRegistry())->fromYamlString(<<<'YAML'
            name: aa
            stages:
              - {name: first, prompt: survey, tools: [Read]}
              - {name: body, uses: bb}
            YAML), []);

        self::assertSame(WorkflowStatus::Failed, $result->status);
        self::assertSame('body', $result->firstFailure()?->stageName);
        $error = (string) $result->firstFailure()?->error;
        self::assertStringContainsString('Include chain too deep', $error);
        self::assertStringContainsString('aa -> bb -> cc -> dd', $error);
        // Same split as the cycle: the descent stops at the cap, the door
        // stays the dispatch's, and the earlier stage has run by then.
        self::assertCount(1, $provider->requests);
    }

    public function testAUsedWorkflowNameNoTierHoldsIsRefusedBeforeTheFirstStageRuns(): void
    {
        [$engine, $provider] = $this->engine(new WorkflowRegistry($this->dir . '/'), ['never']);

        $result = $engine->runWorkflow((new WorkflowRegistry())->fromYamlString(<<<'YAML'
            name: pf
            stages:
              - {name: first, prompt: survey, tools: [Read]}
              - {name: wrap, uses: nosuchkid}
            YAML), []);

        self::assertSame(WorkflowStatus::Failed, $result->status);
        self::assertSame('wrap', $result->firstFailure()?->stageName);
        $error = (string) $result->firstFailure()?->error;
        self::assertStringContainsString("included workflow 'nosuchkid' cannot be loaded", $error);
        self::assertStringContainsString('Nothing was dispatched.', $error);
        self::assertSame([], $provider->requests);
    }

    public function testAMalformedBoundInsideAUsedChildIsRefusedBeforeTheFirstStageRuns(): void
    {
        // The bound typo lands in the CHILD's file, so only the include walk
        // can meet it: the parent itself parses clean.
        file_put_contents(
            $this->dir . '/w1bad.yaml',
            "name: w1bad\nstages:\n  - {name: kid, prompt: k, tools: [Read], timeout: soon}\n"
        );
        [$engine, $provider] = $this->engine(new WorkflowRegistry($this->dir . '/'), ['never']);

        $result = $engine->runWorkflow((new WorkflowRegistry())->fromYamlString(<<<'YAML'
            name: pf
            stages:
              - {name: first, prompt: survey, tools: [Read]}
              - {name: wrap, uses: w1bad}
            YAML), []);

        self::assertSame(WorkflowStatus::Failed, $result->status);
        self::assertSame('wrap', $result->firstFailure()?->stageName);
        $error = (string) $result->firstFailure()?->error;
        self::assertStringContainsString("included workflow 'w1bad' cannot be loaded", $error);
        self::assertStringContainsString('timeout', $error);
        self::assertStringContainsString('Nothing was dispatched.', $error);
        self::assertSame([], $provider->requests, 'a child bound typo must not let the parent bill earlier stages');
    }

    public function testACleanUsedWorkflowStillRunsEndToEnd(): void
    {
        $registry = new WorkflowRegistry($this->dir . '/');
        $registry->register((new WorkflowRegistry())->fromYamlString(<<<'YAML'
            name: goodkid
            stages:
              - {name: kidwork, prompt: k, tools: [Read]}
            YAML));
        [$engine, $provider] = $this->engine($registry, ['one', 'two']);

        $result = $engine->runWorkflow((new WorkflowRegistry())->fromYamlString(<<<'YAML'
            name: pf
            stages:
              - {name: first, prompt: survey, tools: [Read]}
              - {name: wrap, uses: goodkid}
            YAML), []);

        self::assertTrue($result->isSuccess());
        self::assertCount(2, $provider->requests);
        self::assertSame(WorkflowStatus::Completed, $result->stageResults[1]->status);
        self::assertSame('kidwork: completed', $result->stageResults[1]->output);
    }

    /** @return array{0: WorkflowEngine, 1: ScriptedProvider} */
    private function engine(WorkflowRegistry $registry, array $answers): array
    {
        $provider = new ScriptedProvider(array_map(
            static fn (string $answer): CompleteResponse => new CompleteResponse(content: $answer),
            $answers,
        ));
        $engine = new WorkflowEngine(
            $registry,
            new AgentWorkerPool(1, new EngineExecutor(EngineBackend::new($provider, 'm'))),
            toolRegistry: [self::probe('Read')],
        );

        return [$engine, $provider];
    }

    private static function probe(string $name): Tool
    {
        return new class ($name) implements Tool {
            public function __construct(private readonly string $toolName)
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
                return ['type' => 'object', 'properties' => new \stdClass()];
            }

            public function execute(array $args): ToolResult
            {
                return new ToolResult((string) ($args['id'] ?? ''), 'ok');
            }
        };
    }
}
