<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Tools;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Backend\EngineBackend;
use SugarCraft\Code\Context\TurnContextBlock;
use SugarCraft\Code\Messages\Message as TypedMessage;
use SugarCraft\Code\Permissions\PermissionGate;
use SugarCraft\Code\Permissions\PermissionMode;
use SugarCraft\Code\Providers\CompleteRequest;
use SugarCraft\Code\Providers\CompleteResponse;
use SugarCraft\Code\Runtime;
use SugarCraft\Code\Tests\Support\ScriptedProvider;
use SugarCraft\Code\Tools\BuiltIn\TaskTool;
use SugarCraft\Code\Tools\BuiltIn\WorkflowTool;
use SugarCraft\Code\Tools\Catalog\ToolCatalog;
use SugarCraft\Code\Tools\Catalog\ToolPermissionClass;
use SugarCraft\Code\Tools\DelegatesToEngine;
use SugarCraft\Code\Tools\ExemptFromParallelDeadline;
use SugarCraft\Code\Tools\ParallelSafe;
use SugarCraft\Code\Tools\Tool;
use SugarCraft\Code\Tools\ToolCall;
use SugarCraft\Code\Tools\ToolResult;

/**
 * Roadmap 4.10-2: the model runs a YAML plan of its own through
 * {@see \SugarCraft\Code\Workflows\WorkflowEngine}. Every run here is real —
 * the tool's own per-call engine and pool, its stage agents on the bound
 * engine's tool loop — and inline, so the scripted provider's requests are
 * visible in this process.
 */
final class WorkflowToolTest extends TestCase
{
    private const TWO_STAGES = <<<'YAML'
        name: survey-then-fix
        stages:
          - name: survey
            agent: explorer
            prompt: List the callers of {{symbol}}.
            tools: [Read]
          - name: fix
            prompt: "Update every caller: {{survey.output}}"
            tools: [Read, Edit]
        YAML;

    /** @var list<string> */
    private array $roots = [];

    protected function tearDown(): void
    {
        foreach ($this->roots as $root) {
            @rmdir($root);
        }
    }

    public function testThePlansStagesRunInOrderOnTheBoundEngineAndEachOutputIsReported(): void
    {
        $read = self::probe('Read');
        $provider = new ScriptedProvider([
            new CompleteResponse(content: '', toolCalls: [new ToolCall('c1', 'Read', ['path' => 'src/A.php'])]),
            new CompleteResponse(content: 'A.php and B.php call it'),
            new CompleteResponse(content: 'both callers updated'),
        ]);

        $result = $this->tool($provider, [$read, self::probe('Edit')])->execute([
            // The engine injects `id` for a TakesToolCallId tool; a direct
            // execute() call stands in for the args it would hand over.
            'id' => 'call_wf',
            'plan' => self::TWO_STAGES,
            'context' => ['symbol' => 'Foo::bar'],
        ]);

        $this->assertFalse($result->isError(), $result->content());
        $this->assertSame('call_wf', $result->toolCallId());
        $this->assertSame([['path' => 'src/A.php']], $read->calls, 'the stage agent ran its own tool loop');
        $this->assertStringStartsWith("Workflow 'survey-then-fix' completed: 2 of 2 stages succeeded", $result->content());
        $stages = self::document($result->content())['stages'];
        $this->assertSame(['survey', 'fix'], array_column($stages, 'name'));
        $this->assertSame(['completed', 'completed'], array_column($stages, 'status'));
        $this->assertSame(['A.php and B.php call it', 'both callers updated'], array_column($stages, 'output'));
        $this->assertSame([1, 1], array_column($stages, 'attempts'));

        $this->assertSame('List the callers of Foo::bar.', self::lastUserTurn($provider->requests[0]), 'context interpolated');
        $this->assertSame('Update every caller: A.php and B.php call it', self::lastUserTurn($provider->requests[2]), 'stage output chained');
        $this->assertSame(['Read', 'Edit'], self::toolNames($provider->requests[2]), 'the stage got exactly its declared tools');
    }

    public function testTheToolTakesItsCallIdAndEveryNarrationBeatCarriesIt(): void
    {
        // Without the interface the Runtime never injects `id`, so the beats
        // went out parentless and no live line hung under the Workflow row.
        $this->assertInstanceOf(\SugarCraft\Code\Tools\TakesToolCallId::class, new WorkflowTool($this->root()));

        $provider = new ScriptedProvider([new CompleteResponse(content: 'all clear')]);
        $beats = [];
        $tool = (new WorkflowTool($this->root()))->withEngine(
            EngineBackend::new($provider, 'm'),
            null,
            static function (\SugarCraft\Code\Events\SubAgentActivity $beat) use (&$beats): void {
                $beats[] = $beat;
            },
        );

        $result = $tool->execute(['id' => 'call_bind', 'plan' => "stages:\n  - name: only\n    prompt: do it\n"]);
        $this->assertFalse($result->isError(), $result->content());

        $this->assertNotSame([], $beats, 'the run narrates beats');
        foreach ($beats as $beat) {
            $this->assertSame('call_bind', $beat->parentCallId, 'every beat carries the call that started it');
        }
    }

    /**
     * The same binding through the real dispatcher: the model calls Workflow,
     * the Runtime injects the call's id, and every beat the run narrates hangs
     * under that call — no `id` passed by hand.
     */
    public function testTheRuntimeHandsTheCallIdToTheRunAndEveryBeatCarriesIt(): void
    {
        $provider = new ScriptedProvider([
            new CompleteResponse(content: '', toolCalls: [new ToolCall('call_from_runtime', WorkflowTool::NAME, [
                'plan' => "stages:\n  - name: only\n    prompt: do it\n",
                'background' => false,
            ])]),
            new CompleteResponse(content: 'all clear'),
            new CompleteResponse(content: 'the run is done'),
        ]);
        $beats = [];
        $engine = EngineBackend::new($provider, 'm')
            ->withTools([new WorkflowTool($this->root())])
            ->withPermissionGate(new PermissionGate(PermissionMode::BypassPermissions));

        $reply = $engine->complete(
            [\SugarCraft\Code\Message::user('run the plan')],
            null,
            static function (object $event) use (&$beats): void {
                if ($event instanceof \SugarCraft\Code\Events\SubAgentActivity) {
                    $beats[] = $event;
                }
            },
        );

        $this->assertSame('the run is done', $reply->content);
        $this->assertNotSame([], $beats, 'the run narrated through the turn');
        foreach ($beats as $beat) {
            $this->assertSame('call_from_runtime', $beat->parentCallId, 'every beat carries the call the Runtime dispatched');
        }
    }

    public function testASavedWorkflowNameRunsTheFileTheRegistryHolds(): void
    {
        // Re-typing a multi-KB plan on every launch billed the whole body
        // again; naming the saved file must run the bytes from disk instead.
        $root = $this->root();
        $dir = $root . '/workflows';
        mkdir($dir, 0o700);
        file_put_contents($dir . '/drive.yaml', "name: drive\nstages:\n  - name: only\n    prompt: go\n");

        $provider = new ScriptedProvider([new CompleteResponse(content: 'done')]);
        $tool = (new WorkflowTool($root))
            ->withWorkflowsPath($dir)
            ->withEngine(EngineBackend::new($provider, 'm'));

        $result = $tool->execute(['id' => 'call_saved', 'workflow' => 'drive']);
        $this->assertFalse($result->isError(), $result->content());
        $this->assertStringStartsWith("Workflow 'drive' completed", $result->content());
        $this->assertSame('go', self::lastUserTurn($provider->requests[0]), 'the file on disk ran, not a placeholder');
    }

    public function testTheContextFileFillsPlaceholdersAndInlineKeysWin(): void
    {
        $root = $this->root();
        $dir = $root . '/workflows';
        mkdir($dir, 0o700);
        file_put_contents($dir . '/greet.yaml', "name: greet\nstages:\n  - name: only\n    prompt: hello {{who}} {{extra}}\n");
        file_put_contents($root . '/ctx.json', json_encode(['who' => 'file', 'extra' => 'from file']));

        $provider = new ScriptedProvider([new CompleteResponse(content: 'done')]);
        $tool = (new WorkflowTool($root))
            ->withWorkflowsPath($dir)
            ->withEngine(EngineBackend::new($provider, 'm'));

        $result = $tool->execute([
            'workflow' => 'greet',
            'contextFile' => 'ctx.json',
            'context' => ['who' => 'inline'],
        ]);
        $this->assertFalse($result->isError(), $result->content());
        $this->assertSame('hello inline from file', self::lastUserTurn($provider->requests[0]), 'a key passed inline outranks the file copy');
    }

    public function testTheSavedNameFormsRefuseCleanlyWhenWrong(): void
    {
        $root = $this->root();
        $tool = (new WorkflowTool($root))->withEngine(EngineBackend::new(new ScriptedProvider([]), 'm'));

        $both = $tool->execute(['plan' => self::TWO_STAGES, 'workflow' => 'drive']);
        $this->assertTrue($both->isError());
        $this->assertStringContainsString('are alternatives', $both->content());

        $ghost = $tool->execute(['workflow' => 'ghost']);
        $this->assertTrue($ghost->isError());
        $this->assertStringContainsString('no saved workflow "ghost"', $ghost->content());

        $escape = $tool->execute(['workflow' => '../outside.yaml']);
        $this->assertTrue($escape->isError());
        $this->assertStringContainsString('not a readable file inside the session root', $escape->content());

        file_put_contents($root . '/list.json', json_encode(['a', 'b']));
        $badContext = $tool->execute(['plan' => "stages:\n  - name: only\n    prompt: go\n", 'contextFile' => 'list.json']);
        $this->assertTrue($badContext->isError());
        $this->assertStringContainsString('must hold a JSON or YAML object', $badContext->content(), 'a context file that is not a map refuses');
    }

    public function testADryRunBySavedNameReportsWithoutDispatching(): void
    {
        $root = $this->root();
        $dir = $root . '/workflows';
        mkdir($dir, 0o700);
        file_put_contents($dir . '/drive.yaml', "name: drive\nstages:\n  - name: only\n    prompt: go\n");

        $provider = new ScriptedProvider([]);
        $tool = (new WorkflowTool($root))
            ->withWorkflowsPath($dir)
            ->withEngine(EngineBackend::new($provider, 'm'));

        $result = $tool->execute(['workflow' => 'drive', 'dryRun' => true]);
        $this->assertFalse($result->isError(), $result->content());
        $this->assertStringStartsWith("Dry run of workflow 'drive'", $result->content());
        $this->assertSame([], $provider->requests, 'a dry run dispatches nobody');
    }

    public function testAStageAgentNeverGetsTaskOrWorkflowEvenWhenItDeclaresNoTools(): void
    {
        $provider = new ScriptedProvider([new CompleteResponse(content: 'done')]);
        $tools = [self::probe('Read'), new TaskTool(), new WorkflowTool()];

        $result = $this->tool($provider, $tools)->execute(['plan' => "stages:\n  - name: only\n    prompt: do it\n"]);

        $this->assertFalse($result->isError(), $result->content());
        $this->assertSame(['Read'], self::toolNames($provider->requests[0]), 'a plan cannot recurse or fan out further');
        $this->assertStringStartsWith("Workflow 'plan' completed", $result->content(), 'name defaults to "plan"');
    }

    public function testAnArgumentScopedStageGrantHoldsEveryCallTheStageAgentMakes(): void
    {
        $bash = self::probe('Bash');
        $provider = new ScriptedProvider([
            new CompleteResponse(content: '', toolCalls: [
                new ToolCall('c1', 'Bash', ['command' => 'git status']),
                new ToolCall('c2', 'Bash', ['command' => 'git log && rm x']),
            ]),
            new CompleteResponse(content: 'reviewed'),
        ]);

        $this->tool($provider, [$bash])->execute(['plan' => "stages:\n  - name: review\n    prompt: review\n    tools: [\"Bash(git *)\"]\n"]);

        $this->assertSame([['command' => 'git status']], $bash->calls);
        $turns = self::toolTurns($provider->requests[1]);
        $this->assertStringContainsString('outside the tool grant agent "coder" declares [Bash(git *)]', $turns[1]);
    }

    public function testAFailedStageStopsTheRunAndTheResultIsAnErrorNamingWhatDidNotRun(): void
    {
        $provider = new ScriptedProvider([new \RuntimeException('upstream 503')]);

        $result = $this->tool($provider, [self::probe('Read'), self::probe('Edit')])->execute(['plan' => self::TWO_STAGES]);

        $this->assertTrue($result->isError());
        $this->assertStringStartsWith("Workflow 'survey-then-fix' failed: 0 of 2 stages succeeded", $result->content());
        $this->assertStringContainsString("Stage 'survey' failed: upstream 503", $result->content());
        $this->assertSame('upstream 503', self::document($result->content())['stages'][0]['error']);
        $this->assertStringContainsString('1 later stage did not run.', $result->content());
        $this->assertCount(1, $provider->requests, 'the second stage was never dispatched');
    }

    public function testAPlanThatIsNotValidYamlIsRefusedWithTheParsersReasonAndNothingRuns(): void
    {
        $provider = new ScriptedProvider([]);

        $result = $this->tool($provider, [])->execute(['plan' => "stages: [\n  - name: x"]);

        $this->assertTrue($result->isError());
        $this->assertStringContainsString('Error: the plan was not run. Workflow file (Workflow tool plan) is not valid YAML:', $result->content());
        $this->assertSame([], $provider->requests);
    }

    public function testAPlanTheLoaderRefusesIsReportedAsTheLoaderSaysIt(): void
    {
        $result = $this->tool(new ScriptedProvider([]), [])->execute([
            'plan' => "stages:\n  - name: a\n    prompt: x\n  - name: a\n    prompt: y\n",
        ]);

        $this->assertTrue($result->isError());
        $this->assertStringContainsString('has two stages with the same name', $result->content());
    }

    public function testAStagelessPlanIsRefusedByTheRunPathLintWithNothingDispatched(): void
    {
        $provider = new ScriptedProvider([]);

        $result = $this->tool($provider, [])->execute(['plan' => 'stages: []']);

        $this->assertTrue($result->isError());
        $this->assertStringContainsString('the plan was not run: lint found 1 error', $result->content());
        $this->assertStringContainsString('The plan has no stages', $result->content());
        $this->assertSame([], $provider->requests);
    }

    public function testADeclaredToolTheSessionDoesNotHaveFailsTheStageBeforeItRuns(): void
    {
        $provider = new ScriptedProvider([]);

        $result = $this->tool($provider, [self::probe('Read')])->execute(['plan' => "stages:\n  - name: a\n    prompt: x\n    tools: [Write]\n"]);

        $this->assertTrue($result->isError());
        $this->assertStringContainsString('the plan was not run: lint found 1 error', $result->content(), 'P0-4: the lint refuses before the engine is built');
        $this->assertStringContainsString('declares tool "Write", which the session\'s tool registry does not contain', $result->content());
        $this->assertSame([], $provider->requests);
    }

    public function testADeclarationTheSessionsModeDeniesFailsTheRunBeforeAnyStage(): void
    {
        $provider = new ScriptedProvider([]);
        $engine = EngineBackend::new($provider, 'm')
            ->withTools([self::probe('Read'), self::probe('Bash')])
            ->withPermissionGate(new PermissionGate(PermissionMode::DontAsk));

        $result = (new WorkflowTool($this->root()))->withEngine($engine)->execute([
            'plan' => "stages:\n  - name: look\n    prompt: x\n    tools: [Read]\n  - name: run\n    prompt: y\n    tools: [Bash]\n",
        ]);

        $this->assertTrue($result->isError());
        $this->assertStringContainsString('declares tool "Bash", which this session\'s permission mode (dont-ask) denies', $result->content());
        $this->assertSame([], $provider->requests, 'a refusal in stage 2 costs no stage 1 work');
    }

    public function testBadArgumentsAreRefusedWithoutRunningAnything(): void
    {
        $tool = $this->tool(new ScriptedProvider([]), []);

        $this->assertStringContainsString('needs a non-empty "plan"', $tool->execute([])->content());
        // A blank plan is a malformed one now that naming a saved workflow is
        // the other way to supply it: the refusal says which input failed.
        $this->assertStringContainsString('must be a non-empty YAML string', $tool->execute(['plan' => '  '])->content());
        $this->assertStringContainsString('"context" must be an object', $tool->execute(['plan' => 'stages: []', 'context' => ['a', 'b']])->content());
        $this->assertStringContainsString('"context.k" must be a JSON value', $tool->execute(['plan' => 'stages: []', 'context' => ['k' => NAN]])->content());
        $this->assertStringContainsString('"context.k" must be a JSON value', $tool->execute(['plan' => 'stages: []', 'context' => ['k' => ['deep' => [INF]]]])->content());
        $reserved = $tool->execute(['plan' => 'stages: []', 'context' => ['@results' => 'x']]);
        $this->assertTrue($reserved->isError());
        $this->assertStringContainsString('@results', $reserved->content());
    }

    /**
     * B3: `context` carries any JSON value. A list drives a
     * `from: {context: files}` fan-out through the tool unchanged, and an
     * array in a plain `{{key}}` reaches the prompt as compact JSON.
     */
    public function testAListContextDrivesADataFanOutEndToEnd(): void
    {
        $provider = new ScriptedProvider([
            new CompleteResponse(content: 'read A'),
            new CompleteResponse(content: 'read B'),
            new CompleteResponse(content: 'read C'),
            new CompleteResponse(content: 'summed'),
        ]);
        $plan = "stages:\n"
            . "  - name: each\n    parallel: true\n    from: {context: files}\n    prompt: \"Read {{item}} (#{{index}})\"\n    tools: [Edit]\n"
            . "  - name: sum\n    prompt: \"Sum {{files}} with {{opts}}\"\n    tools: [Edit]\n";

        $result = $this->tool($provider, [self::probe('Edit')])->execute([
            'plan' => $plan,
            'context' => ['files' => ['src/A.php', 'src/B.php', 'src/C.php'], 'opts' => ['deep' => true]],
        ]);

        $this->assertFalse($result->isError(), $result->content());
        $this->assertCount(4, $provider->requests);
        $this->assertSame(
            ['Read src/A.php (#0)', 'Read src/B.php (#1)', 'Read src/C.php (#2)'],
            array_map(self::lastUserTurn(...), array_slice($provider->requests, 0, 3)),
            'one agent per list item, in order',
        );
        $this->assertSame('Sum ["src/A.php","src/B.php","src/C.php"] with {"deep":true}', self::lastUserTurn($provider->requests[3]));
        $stages = self::document($result->content())['stages'];
        $this->assertSame(['completed', 'completed'], array_column($stages, 'status'));
    }

    public function testTheContextSchemaAdmitsAnyJsonValue(): void
    {
        $context = (new WorkflowTool())->inputSchema()['properties']['context'];

        $this->assertSame('object', $context['type']);
        $this->assertSame('{}', json_encode($context['additionalProperties']), 'an empty schema: any JSON value');
    }

    public function testAnUnboundToolRefusesRatherThanFabricating(): void
    {
        $result = (new WorkflowTool())->execute(['plan' => "stages:\n  - name: a\n    prompt: x\n"]);

        $this->assertTrue($result->isError());
        $this->assertStringContainsString('none is bound to this call', $result->content());
    }

    public function testEveryStageAgentBeatsTheTurnsHeartbeat(): void
    {
        $provider = new ScriptedProvider([
            new CompleteResponse(content: '', toolCalls: [new ToolCall('c1', 'Read', [])]),
            new CompleteResponse(content: 'ok'),
        ]);
        $beats = 0;
        $tool = (new WorkflowTool($this->root()))->withEngine(
            EngineBackend::new($provider, 'm')->withTools([self::probe('Read')]),
            static function () use (&$beats): void {
                $beats++;
            },
        );

        $tool->execute(['plan' => "stages:\n  - name: a\n    prompt: x\n"]);

        $this->assertGreaterThan(0, $beats);
    }

    public function testALongStageOutputKeepsItsEndsAndElidesItsMiddle(): void
    {
        $long = str_repeat('é', WorkflowTool::STAGE_OUTPUT_MAX_BYTES) . 'THE-END';
        $provider = new ScriptedProvider([new CompleteResponse(content: 'START-' . $long)]);

        $content = $this->tool($provider, [])->execute(['plan' => "stages:\n  - name: a\n    prompt: x\n"])->content();
        $output = self::document($content)['stages'][0]['output'];

        $this->assertStringStartsWith('START-', $output);
        $this->assertStringEndsWith('THE-END', $output);
        // P0-4: every tool-run stage is captured, so the marker names the file.
        $this->assertMatchesRegularExpression('/\[… \d+ bytes elided; the full output is in \S+\/0-a\.txt …\]/', $output);
        $this->assertTrue(mb_check_encoding($output, 'UTF-8'), 'the cut never splits a character');
        $this->assertLessThan(WorkflowTool::STAGE_CAPTURED_INLINE_MAX_BYTES + 200, strlen($output));
    }

    /**
     * WorkflowEngine::runWorkflow() installs no R28 interrupt handlers: the
     * tool runs it inside the forked turn child, where the handler's plain
     * exit() would run shutdown over the TUI's copied object graph, and a
     * plan has no pause file to write anyway.
     */
    public function testThePlanRunsWithoutTouchingTheProcesssSignalHandlers(): void
    {
        if (!function_exists('pcntl_signal_get_handler')) {
            $this->markTestSkipped('needs ext-pcntl');
        }

        $before = pcntl_signal_get_handler(\SIGTERM);
        $during = null;
        $provider = new ScriptedProvider([
            static function () use (&$during): CompleteResponse {
                $during = pcntl_signal_get_handler(\SIGTERM);

                return new CompleteResponse(content: 'ok');
            },
        ]);

        $this->tool($provider, [])->execute(['plan' => "stages:\n  - name: a\n    prompt: x\n"]);

        $this->assertNotNull($during, 'the stage ran');
        $this->assertSame($before, $during);
    }

    public function testTheToolIsCatalogDiscoveredWriteCapableAndBindsPerCall(): void
    {
        $this->assertSame(ToolPermissionClass::Write, ToolCatalog::permissionOf(WorkflowTool::NAME));
        $this->assertContains(WorkflowTool::NAME, Runtime::WRITE_CAPABLE_TOOL_NAMES);
        $this->assertContains(WorkflowTool::class, array_map(static fn ($e): string => $e->class, ToolCatalog::built()));

        $unbound = new WorkflowTool();
        $this->assertInstanceOf(DelegatesToEngine::class, $unbound);
        $this->assertInstanceOf(ExemptFromParallelDeadline::class, $unbound);
        $this->assertNotInstanceOf(ParallelSafe::class, $unbound);

        $bound = $unbound->withEngine(EngineBackend::new(new ScriptedProvider([]), 'm'));
        $this->assertNotSame($unbound, $bound);
        $this->assertStringContainsString('none is bound', $unbound->execute(['plan' => 'stages: []'])->content(), 'binding returns a copy');
    }

    /**
     * @param list<Tool> $tools
     */
    private function tool(ScriptedProvider $provider, array $tools): WorkflowTool
    {
        return (new WorkflowTool($this->root()))->withEngine(EngineBackend::new($provider, 'm')->withTools($tools));
    }

    private function root(): string
    {
        $dir = sys_get_temp_dir() . '/crush-workflow-tool-' . bin2hex(random_bytes(6));
        mkdir($dir, 0o700);
        $this->roots[] = $dir;

        return $dir;
    }

    /**
     * The fenced JSON document the report ends with (P0-4).
     *
     * @return array<string, mixed>
     */
    public static function document(string $content): array
    {
        self::assertMatchesRegularExpression('/\n```json\n(.*)\n```\z/s', $content);
        preg_match('/\n```json\n(.*)\n```\z/s', $content, $m);

        return json_decode($m[1], true, 512, JSON_THROW_ON_ERROR);
    }

    private static function lastUserTurn(CompleteRequest $request): string
    {
        // The `<turn-context>` row (step 1.A-1) is a user-role row of its own.
        $users = array_values(array_filter(
            $request->messages,
            static fn (TypedMessage $m): bool => $m->role() === 'user' && !TurnContextBlock::isTurnContext($m),
        ));

        return $users === [] ? '' : $users[count($users) - 1]->content();
    }

    /**
     * @return list<string>
     */
    private static function toolNames(CompleteRequest $request): array
    {
        return array_map(static fn (Tool $t): string => $t->name(), $request->tools ?? []);
    }

    /**
     * @return list<string>
     */
    private static function toolTurns(CompleteRequest $request): array
    {
        return array_values(array_map(
            static fn (TypedMessage $message): string => $message->content(),
            array_filter($request->messages, static fn (TypedMessage $message): bool => $message->role() === 'tool'),
        ));
    }

    /**
     * @return Tool&object{calls: list<array<string, mixed>>}
     */
    private static function probe(string $name): Tool
    {
        return new class ($name) implements Tool {
            /** @var list<array<string, mixed>> */
            public array $calls = [];

            public function __construct(private string $name)
            {
            }

            public function name(): string
            {
                return $this->name;
            }

            public function description(): string
            {
                return 'records its calls';
            }

            public function inputSchema(): array
            {
                return ['type' => 'object', 'properties' => []];
            }

            public function execute(array $args): ToolResult
            {
                $id = (string) ($args['id'] ?? '');
                unset($args['id']);
                $this->calls[] = $args;

                return new ToolResult(toolCallId: $id, content: $this->name . ' ok');
            }
        };
    }
}
