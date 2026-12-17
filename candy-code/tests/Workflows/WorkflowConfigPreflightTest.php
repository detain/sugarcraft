<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Workflows;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Agents\Agent;
use SugarCraft\Code\Agents\AgentResult;
use SugarCraft\Code\Agents\AgentStatus;
use SugarCraft\Code\Agents\AgentWorkerPool;
use SugarCraft\Code\Agents\EngineExecutor;
use SugarCraft\Code\Agents\ExecutorInterface;
use SugarCraft\Code\Agents\SubAgent;
use SugarCraft\Code\Backend\EngineBackend;
use SugarCraft\Code\Providers\CompleteRequest;
use SugarCraft\Code\Providers\CompleteResponse;
use SugarCraft\Code\Providers\EmbeddingsRequest;
use SugarCraft\Code\Providers\EmbeddingsResponse;
use SugarCraft\Code\Providers\ProviderInterface;
use SugarCraft\Code\Tests\Support\ScriptedProvider;
use SugarCraft\Code\Tools\Tool;
use SugarCraft\Code\Tools\ToolResult;
use SugarCraft\Code\Workflows\StageConfigRefusal;
use SugarCraft\Code\Workflows\WorkflowEngine;
use SugarCraft\Code\Workflows\WorkflowRegistry;
use SugarCraft\Code\Workflows\WorkflowResult;
use SugarCraft\Code\Workflows\WorkflowStatus;

/**
 * A configuration mistake fails every agent the same way, so it is refused
 * before the first agent starts (tools, a preset's tools included, and an
 * outputSchema the provider cannot honor), and a map stage that meets one
 * anyway stops admitting items instead of landing every item's earlier steps.
 * An item's error is carried whole.
 */
final class WorkflowConfigPreflightTest extends TestCase
{
    /** @var list<string> */
    public array $prompts = [];

    /** @var \Closure(SubAgent): AgentResult */
    public \Closure $answer;

    protected function setUp(): void
    {
        $this->answer = fn (SubAgent $a): AgentResult => $this->completed($a, 'OUT');
    }

    public function testAnUndeclaredToolInALaterMapStepIsRefusedBeforeAnyAgentStarts(): void
    {
        $provider = new ScriptedProvider([new CompleteResponse(content: 'never')]);
        $engine = new WorkflowEngine(
            new WorkflowRegistry(sys_get_temp_dir()),
            new AgentWorkerPool(1, new EngineExecutor(EngineBackend::new($provider, 'm'))),
            toolRegistry: [self::probe('Read')],
        );

        $result = $engine->runWorkflow((new WorkflowRegistry())->fromYamlString(<<<'YAML'
            name: pf
            stages:
              - {name: first, prompt: survey, tools: [Read]}
              - name: per
                type: map
                from: {context: xs}
                steps:
                  - {name: look, prompt: "look {{item}}", tools: [Read]}
                  - {name: fix, prompt: "fix {{item}}", tools: [Ghost]}
            YAML), ['xs' => ['a', 'b']]);

        self::assertSame(WorkflowStatus::Failed, $result->status);
        self::assertSame('per', $result->firstFailure()?->stageName);
        self::assertStringContainsString('Ghost', (string) $result->firstFailure()?->error);
        self::assertStringContainsString('Nothing was dispatched.', (string) $result->firstFailure()?->error);
        self::assertSame([], $provider->requests, 'stage one never ran');
    }

    public function testAPresetsToolsAreJudgedAtPreflight(): void
    {
        $provider = new ScriptedProvider([new CompleteResponse(content: 'never')]);
        $engine = new WorkflowEngine(
            new WorkflowRegistry(sys_get_temp_dir()),
            new AgentWorkerPool(1, new EngineExecutor(EngineBackend::new($provider, 'm'))),
            toolRegistry: [self::probe('Read')],
        );
        $engine->setAgentRoster([new Agent(
            name: 'fixer',
            description: 'fixes',
            prompt: 'You fix.',
            model: 'inherit',
            provider: 'x',
            tools: ['Ghost'],
            skillNames: [],
            hooks: [],
            isActive: false,
        )]);

        $result = $engine->runWorkflow((new WorkflowRegistry())->fromYamlString(<<<'YAML'
            name: pf
            stages:
              - {name: first, prompt: survey, tools: [Read]}
              - {name: second, preset: fixer, prompt: fix}
            YAML), []);

        self::assertSame(WorkflowStatus::Failed, $result->status);
        self::assertSame('second', $result->firstFailure()?->stageName);
        self::assertStringContainsString('Ghost', (string) $result->firstFailure()?->error);
        self::assertSame([], $provider->requests);
    }

    public function testAnOutputSchemaOnAProviderWithoutToolCallsIsRefusedBeforeAnyAgentStarts(): void
    {
        $provider = new ScriptedProvider([new CompleteResponse(content: 'never')]);
        $engine = new WorkflowEngine(
            new WorkflowRegistry(sys_get_temp_dir()),
            new AgentWorkerPool(1, new EngineExecutor(EngineBackend::new(self::toolless($provider), 'm'))),
        );

        $result = $engine->runWorkflow((new WorkflowRegistry())->fromYamlString(<<<'YAML'
            name: pf
            stages:
              - {name: first, prompt: survey}
              - {name: judged, prompt: judge, outputSchema: {type: object}}
            YAML), []);

        self::assertSame(WorkflowStatus::Failed, $result->status);
        self::assertSame('judged', $result->firstFailure()?->stageName);
        self::assertStringContainsString('cannot make tool calls', (string) $result->firstFailure()?->error);
        self::assertSame([], $provider->requests);
    }

    public function testAMapStageStopsAdmittingItemsOnAConfigurationRefusal(): void
    {
        $this->answer = static function (SubAgent $a): AgentResult {
            throw new StageConfigRefusal('Stage agent declares tool "Ghost", which this session cannot resolve.');
        };

        $result = $this->runMap(['a', 'b', 'c', 'd'], minSuccess: true);

        self::assertSame(WorkflowStatus::Failed, $result->status);
        $error = (string) $result->firstFailure()?->error;
        self::assertStringContainsString("Map stage 'per' stopped admitting items: step 'one': Stage agent declares tool \"Ghost\"", $error);
        self::assertStringContainsString('a configuration error fails every item the same way', $error);
        self::assertSame(['one a'], $this->prompts, 'no item after the refusal was admitted');
    }

    public function testAnItemErrorIsCarriedWholeOnOneLine(): void
    {
        $reason = str_repeat('the reason is long ', 40) . "\nand spans a second line";
        $this->answer = fn (SubAgent $a): AgentResult => new AgentResult(
            agentId: $a->id,
            status: AgentStatus::Failed,
            error: new \RuntimeException($reason),
            startedAt: new \DateTimeImmutable(),
            completedAt: new \DateTimeImmutable(),
        );

        $result = $this->runMap(['a'], minSuccess: false);

        $items = json_decode((string) $result->stageResults[0]->output, true)['items'];
        $flat = trim(str_replace("\n", ' ', $reason));
        self::assertStringContainsString($flat, $items[0]['steps']['one']['error']);
        self::assertStringContainsString($flat, $items[0]['error']);
    }

    public function dispatch(SubAgent $agent): AgentResult
    {
        $this->prompts[] = $agent->task;

        return ($this->answer)($agent);
    }

    /** @param list<string> $items */
    private function runMap(array $items, bool $minSuccess): WorkflowResult
    {
        $executor = new class ($this) implements ExecutorInterface {
            public function __construct(private readonly WorkflowConfigPreflightTest $test)
            {
            }

            public function execute(SubAgent $subAgent, CompleteRequest $request): AgentResult
            {
                return $this->test->dispatch($subAgent);
            }

            public function executeStream(SubAgent $subAgent, CompleteRequest $request): \Generator
            {
                yield $this->execute($subAgent, $request);
            }

            public function cancel(string $agentId): void
            {
            }

            public function cancelAll(): void
            {
            }
        };
        $engine = new WorkflowEngine(new WorkflowRegistry(sys_get_temp_dir()), new AgentWorkerPool(1, $executor));
        $yaml = "name: m\nconfig: {maxConcurrent: 1}\nstages:\n  - name: per\n    type: map\n    from: {context: xs}\n"
            . ($minSuccess ? "    minSuccess: 1\n" : '')
            . "    steps:\n      - {name: one, prompt: 'one {{item}}'}\n      - {name: two, prompt: 'two {{item}}'}\n";

        return $engine->runWorkflow((new WorkflowRegistry())->fromYamlString($yaml), ['xs' => $items]);
    }

    private function completed(SubAgent $agent, string $output): AgentResult
    {
        return new AgentResult(
            agentId: $agent->id,
            status: AgentStatus::Completed,
            output: $output,
            tokensUsed: 1,
            costUsd: 0.0,
            startedAt: new \DateTimeImmutable(),
            completedAt: new \DateTimeImmutable(),
        );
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

    /** A provider that cannot make tool calls, wrapping a scripted one. */
    private static function toolless(ScriptedProvider $inner): ProviderInterface
    {
        return new class ($inner) implements ProviderInterface {
            public function __construct(private readonly ScriptedProvider $inner)
            {
            }

            public function name(): string
            {
                return 'toolless';
            }

            public function supportsStreaming(): bool
            {
                return false;
            }

            public function supportsFunctionCalling(): bool
            {
                return false;
            }

            public function supportsVision(): bool
            {
                return false;
            }

            public function supportsDocuments(): bool
            {
                return false;
            }

            public function supportsJsonSchema(): bool
            {
                return false;
            }

            public function contextWindow(): int
            {
                return $this->inner->contextWindow();
            }

            public function costPer1kTokens(string $model, string $direction): ?float
            {
                return null;
            }

            public function complete(CompleteRequest $request): CompleteResponse
            {
                return $this->inner->complete($request);
            }

            public function completeStream(CompleteRequest $request): \Generator
            {
                yield from $this->inner->completeStream($request);
            }

            public function embeddings(EmbeddingsRequest $request): EmbeddingsResponse
            {
                throw new \LogicException('no embeddings');
            }
        };
    }
}
