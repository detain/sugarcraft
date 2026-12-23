<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tools\BuiltIn;

use SugarCraft\Code\Agents\AgentWorkerPool;
use SugarCraft\Code\Agents\EngineExecutor;
use SugarCraft\Code\Backend\EngineBackend;
use SugarCraft\Code\Cli\Bootstrap;
use SugarCraft\Code\Events\SubAgentActivity;
use SugarCraft\Code\Permissions\StopAtRefusal;
use SugarCraft\Code\Support\Log;
use SugarCraft\Code\Tools\Catalog\BuildsFromCatalog;
use SugarCraft\Code\Tools\Catalog\BuiltInTool;
use SugarCraft\Code\Tools\Catalog\ToolBuildContext;
use SugarCraft\Code\Tools\Catalog\ToolPermissionClass;
use SugarCraft\Code\Tools\DelegatesToEngine;
use SugarCraft\Code\Tools\ExemptFromParallelDeadline;
use SugarCraft\Code\Tools\PathJail;
use SugarCraft\Code\Tools\TakesToolCallId;
use SugarCraft\Code\Tools\Tool;
use SugarCraft\Code\Tools\ToolResult;
use SugarCraft\Code\Workflows\StageResult;
use SugarCraft\Code\Workflows\Workflow;
use SugarCraft\Code\Workflows\WorkflowAnswer;
use SugarCraft\Code\Background\BackgroundSession;
use SugarCraft\Code\Workflows\WorkflowEngine;
use SugarCraft\Code\Workflows\WorkflowLinter;
use SugarCraft\Code\Workflows\WorkflowLoadException;
use SugarCraft\Code\Workflows\WorkflowNotFoundException;
use SugarCraft\Code\Workflows\WorkflowNarration;
use SugarCraft\Code\Workflows\WorkflowNotRunningException;
use SugarCraft\Code\Workflows\WorkflowRegistry;
use SugarCraft\Code\Workflows\WorkflowResult;
use SugarCraft\Code\Workflows\WorkflowRunSidecars;
use SugarCraft\Code\Workflows\WorkflowStatus;
use SugarCraft\Code\Workflows\WorkflowTask;
use SugarCraft\Code\Workflows\WorkflowToolGuide;
use SugarCraft\Code\Workflows\WorkflowBackgroundLaunch;
use SugarCraft\Code\Workflows\WorkflowFeedAttachment;
use SugarCraft\Code\Workflows\WorkflowResumeRequest;
use SugarCraft\Code\Workflows\WorkflowRunId;
use SugarCraft\Code\Workflows\WorkflowRunRetention;
use Symfony\Component\Yaml\Yaml;

/**
 * Model-authored workflows (roadmap 4.10-2): the model writes a YAML plan in
 * the `/workflow` schema and this tool runs it through {@see WorkflowEngine},
 * returning every stage's outcome.
 *
 * ONE ENGINE AND ONE POOL PER CALL, bound to the CALLING TURN's engine. The
 * launch's `/workflow` engine binds its pool's executor late and in place
 * ({@see WorkflowEngine::bindEngineBackend()}), so borrowing it would move the
 * user's own runs onto this turn's engine. A per-call engine also keeps the
 * runs apart: two calls never share the one-run-at-a-time gate or a result
 * slot.
 *
 * THE STAGES RUN INLINE, IN THE TURN'S OWN PROCESS — UNLESS THEY CANNOT ASK.
 * The pool is given the {@see EngineExecutor} as its INJECTED executor, which
 * the pool runs synchronously, rather than as the forked one the TUI's
 * `/workflow` uses. The turn already runs off the TUI process, so there is no
 * frame to keep alive, and staying in this process is what keeps the turn's
 * permission approver working: it answers only in the process that built it,
 * so a stage agent forked below this one could only have every `Ask` refused.
 *
 * P2-1: that reason does not apply to an agent whose effective tools cannot
 * put a question ({@see \SugarCraft\Code\Agents\AskFreeGrant}: no judging
 * gate could answer `Ask` for any of them under its mode, rules and grants —
 * {@see \SugarCraft\Code\Permissions\PermissionGate::wouldAsk()} — so a
 * read-only agent, a `Bash` the session allows outright, or any agent under
 * `bypass-permissions` qualifies), so the executor clears exactly those
 * agents of a `parallel: true` stage for the pool's forking path
 * ({@see \SugarCraft\Code\Agents\ForksAskFreeAgents}) and they run
 * concurrently; any agent that might ask still runs inline, one at a time.
 * Every parallel stage's JSON row says which happened (`dispatch`). Inline
 * agents beat the turn's heartbeat themselves; while forked ones run, the
 * pool beats it from its idle poll, so a long run is never taken for a hung
 * turn. A cancelled turn's tree kill takes the forked agents with it, and
 * each one also stops at its next step once its parent is gone
 * ({@see \SugarCraft\Code\Support\ParentProcessGuard}).
 *
 * WHAT A STAGE AGENT MAY DO: this session's tool loop — same hooks,
 * permission gate, approver and root — narrowed to the tools its stage
 * declares (an undeclared stage inherits the session's), each call held to the
 * whole declaration by {@see \SugarCraft\Code\Hooks\BuiltIn\SubAgentGrantHook}
 * (so `Bash(git *)` admits only git). `Task` and `Workflow` themselves are
 * withheld from it ({@see EngineExecutor}), so a plan cannot recurse.
 *
 * RESUMABLE RUNS (P1-8): every run is a {@see WorkflowEngine::runPlan()} run
 * with the ID `plan-<sha8 of the plan>-<n>`, a crash-safe record under the
 * user workflows directory's `.running/` and the plan stored beside it; the
 * record is kept at every terminal ({@see WorkflowRunRetention} says how long).
 * `resumeFrom: <runId>` resumes it with the (possibly edited) plan: the
 * longest unchanged prefix of stages is carried at no cost, the first changed
 * stage and everything after it run live ({@see WorkflowEngine::resumePlan()}).
 * `/workflow status|resume <runId>` reach the same record.
 *
 * EVERY STAGE IS CAPTURED (P0-4): after the run, each stage's full output is
 * written to its capture file (`<runId>.stages/<n>-<stage>.txt`, the engine's
 * own path rule) and its JSON row names it, so an elided byte is never lost.
 * With a capture the inline `output` is a preview elided past
 * {@see self::STAGE_CAPTURED_INLINE_MAX_BYTES}; a schema'd stage returns its
 * decoded `data` only when no capture was written, since there the inline
 * document is the only record of it.
 * This is a REPORT-side capture: unlike an explicit `capture: true`, it does
 * not change what later stages read — `{{stage.output}}` and `when:` still see
 * the full text — because a default that silently turned `equals: PASS` into
 * a comparison against a capture envelope would break plans.
 *
 * NARRATION (P2-2): the run's announcements (`announce:` lines, truncations,
 * `minSuccess` casualties, budget stops, the agent ceiling) stream as they are
 * made onto the live line under this call's row (a {@see SubAgentActivity}
 * on the delegation emitter) and come back in the JSON as `announcements`.
 * The tool declares {@see TakesToolCallId}, so every beat carries this call's
 * own id as its parent and the live line hangs under the row that started it.
 *
 * Not {@see \SugarCraft\Code\Tools\ParallelSafe}: a run is stateful,
 * long, and asks permission questions. {@see ExemptFromParallelDeadline} is
 * declared for the reason Task declares it — the tool bounds itself, by each
 * stage's `config.timeout` and each agent's step cap.
 *
 * S-X06 (2026-11-13): this class's with*() methods hand-carried their
 * constructor inputs while there were fewer than seven; the daemon feed pushed
 * the count over the line, so they route through the shared mutator now, as
 * the ruling in tests/Support/MutateDriftGuardTest.php asks.
 */
#[BuiltInTool(name: self::NAME, permission: ToolPermissionClass::Write, position: 17, gloss: 'runs a model-authored YAML plan of staged sub-agents')]
final readonly class WorkflowTool implements Tool, BuildsFromCatalog, DelegatesToEngine, ExemptFromParallelDeadline, TakesToolCallId
{
    public const NAME = 'Workflow';

    /** Bytes of an uncaptured stage's output the report carries; the middle of a longer one is elided. */
    public const STAGE_OUTPUT_MAX_BYTES = 8192;

    /**
     * Bytes of a captured stage's output the report carries inline. The capture
     * file holds every byte, so the row is a preview: a finished stage's full
     * text would otherwise ride every later turn of the conversation.
     */
    public const STAGE_CAPTURED_INLINE_MAX_BYTES = 2048;

    /** How the answer to a background launch begins: the run, and the daemon session that works on it. */
    private const LAUNCHED = 'Workflow run %s is executing in the background as %s.';

    /** How error messages name the plan, in the loader's "Workflow file <source>" shape. */
    private const PLAN_SOURCE = '(Workflow tool plan)';

    /**
     * @param \Closure(): void|null $heartbeat the turn's liveness sink ({@see DelegatesToEngine})
     * @param \Closure(SubAgentActivity): void|null $subAgentEmitter the turn's delegation channel; narration rides it
     * @param ?string $workflowsPath the user workflows directory: `uses:` loads from it and run records live
     *        under its `.running/` — the directory `/workflow` reads, so status/resume find tool runs
     * @param \Closure(): iterable<\SugarCraft\Code\Agents\Agent>|null $agentRoster the session's agent roster,
     *        resolved only when a plan names a `preset:`; null builds the launch's own ({@see Bootstrap::agentRoster()})
     */
    public function __construct(
        private ?string $root = null,
        private ?EngineBackend $engine = null,
        private ?\Closure $heartbeat = null,
        private ?\Closure $subAgentEmitter = null,
        private ?string $workflowsPath = null,
        private ?\Closure $agentRoster = null,
        private ?\SugarCraft\Code\Background\BackgroundSupervisor $backgroundSupervisor = null,
        private string $backgroundDirectory = '',
        private bool $backgroundDefault = true,
        private ?\Closure $backgroundSpawner = null,
    ) {
    }

    use \SugarCraft\Core\Concerns\Mutable;

    public static function fromCatalog(ToolBuildContext $context): self
    {
        // The same user tier Bootstrap::workflowEngine() hands /workflow, so
        // a tool run's record is the one `/workflow status <runId>` reads. A
        // launch whose home cannot be established keeps the registry default.
        try {
            $workflowsPath = Bootstrap::trustedConfigDirPath() . '/workflows';
        } catch (\Throwable) {
            $workflowsPath = null;
        }

        return new self($context->root, workflowsPath: $workflowsPath);
    }

    public function withEngine(EngineBackend $engine, ?\Closure $heartbeat = null, ?\Closure $subAgentEmitter = null): self
    {
        return $this->mutate(['engine' => $engine, 'heartbeat' => $heartbeat, 'subAgentEmitter' => $subAgentEmitter]);
    }

    /** This tool keeping its run records (and loading `uses:`) under $workflowsPath. */
    public function withWorkflowsPath(string $workflowsPath): self
    {
        return $this->mutate(['workflowsPath' => $workflowsPath]);
    }

    /**
     * This tool resolving `preset:` against $roster's agents.
     *
     * @param \Closure(): iterable<\SugarCraft\Code\Agents\Agent> $roster
     */
    public function withAgentRoster(\Closure $roster): self
    {
        return $this->mutate(['agentRoster' => $roster]);
    }

    /**
     * The session daemon this tool may hand a run to (mirrors the Task tool's
     * feed). A tool instance without it has no background option at all,
     * which is how -p and embedders keep every workflow foreground.
     */
    public function withBackgroundSupervisor(\SugarCraft\Code\Background\BackgroundSupervisor $supervisor, string $workingDirectory = ''): self
    {
        return $this->mutate(['backgroundSupervisor' => $supervisor, 'backgroundDirectory' => $workingDirectory]);
    }

    /**
     * The same tool, starting its daemon sessions through $spawner instead of
     * the supervisor's `spawnSession()` — a test seam: the closure receives
     * spawnSession()'s named arguments and returns the session, so the
     * delegation and the claim can be asserted without forking a daemon.
     *
     * @param \Closure(array<string, mixed>): BackgroundSession $spawner
     */
    public function withBackgroundSpawner(\Closure $spawner): self
    {
        return $this->mutate(['backgroundSpawner' => $spawner]);
    }

    /**
     * Whether a `Workflow` call that names no `background` runs in the daemon.
     * The shipped default is on (the behavior every plan has so far seen);
     * `workflow.background` opts a session out, rebound each turn by
     * {@see \SugarCraft\Code\Tools\ToolLimits::applyTo()}.
     */
    public function withBackgroundDefault(bool $default): self
    {
        return $this->mutate(['backgroundDefault' => $default]);
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function description(): string
    {
        return WorkflowToolGuide::description(self::STAGE_CAPTURED_INLINE_MAX_BYTES);
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'plan' => [
                    'type' => 'string',
                    'description' => 'The workflow as YAML, `stages:` and whatever else it needs. The `' . WorkflowToolGuide::SKILL . '` skill explains the keys.',
                ],
                'workflow' => [
                    'type' => 'string',
                    'description' => 'A saved workflow instead of a `plan`: its name as `/workflow list` shows it, or a path to a '
                        . '`.yaml`/`.yml` workflow file inside the session root. Use it to run or resume an established workflow '
                        . 'without re-sending the plan text.',
                ],
                'contextFile' => [
                    'type' => 'string',
                    'description' => 'A path inside the session root to a JSON (or YAML) file holding the context object — the bulk '
                        . 'alternative to inlining `context`. Keys given inline in `context` win over the file\'s.',
                ],
                'context' => [
                    'type' => 'object',
                    'description' => 'Values for the `{{key}}` tokens of the plan (an array or object is filled in as compact JSON) '
                        . 'and the lists that `from: {context: key}` walks. Any JSON value: pass a list as a list, not as text. '
                        . 'Keys must not start with `@`.',
                    'additionalProperties' => new \stdClass(),
                ],
                'dryRun' => [
                    'type' => 'boolean',
                    'description' => 'true: check the plan and return its stage table and every finding; nothing runs. Do this first with every new plan.',
                ],
                'budget' => [
                    'type' => 'integer',
                    'minimum' => 1,
                    'description' => 'Optional, and only when the user names a limit: a token budget for this call (500000 for a user\'s "+500k"). Leave it out otherwise; a run has none by default. A dispatch at or past it does not '
                        . 'start and the run pauses, resumable with a larger budget. The tighter of it and the plan\'s `config.maxTokens` wins.',
                ],
                'resumeFrom' => [
                    'type' => 'string',
                    'description' => 'A `runId` an earlier Workflow call returned: resume that run with this (possibly edited) plan, or with '
                        . 'the one it stored when neither `plan` nor `workflow` is given. A run of a saved workflow, also one started from a '
                        . 'shell or with `/workflow run`, goes on with the workflow\'s file as it is now: give its ID alone. '
                        . 'Unchanged leading stages are carried at no cost; the first changed stage and every later one run live.',
                ],
                'restart' => [
                    'type' => 'boolean',
                    'description' => 'With `resumeFrom` and a `context` that differs from the run\'s: true accepts that the finished '
                        . 'stages which read a changed key, and every stage after them, run again with their side effects. '
                        . 'Without it such a resume is refused and names the keys.',
                ],
                'background' => [
                    'type' => 'boolean',
                    'description' => 'Run the plan in the session background: the call returns at once with the run id, and the result '
                        . 'arrives later as its own message. Default true. false forces this turn. A plan whose stages could raise a '
                        . 'permission question cannot be backgrounded and runs in the foreground with the reason named.',
                ],
            ],
            // Exactly one of `plan` / `workflow` is enforced in execute() with
            // a readable message; a schema-level `required` could not express
            // the alternative.
            'required' => [],
        ];
    }

    public function execute(array $args): ToolResult
    {
        $toolCallId = (string) ($args['id'] ?? '');

        if ($this->engine === null) {
            return new ToolResult($toolCallId, 'Error: the Workflow tool runs its stages on the session engine, and none is bound to this call.', true);
        }

        $plan = $args['plan'] ?? null;
        $saved = $args['workflow'] ?? null;
        $contextFile = $args['contextFile'] ?? null;

        if ($plan !== null && (!is_string($plan) || trim($plan) === '')) {
            return new ToolResult($toolCallId, 'Error: "plan" must be a non-empty YAML string when passed.', true);
        }
        if ($saved !== null && (!is_string($saved) || trim($saved) === '')) {
            return new ToolResult($toolCallId, 'Error: "workflow" must be a saved workflow name or a path to a workflow file.', true);
        }
        if ($contextFile !== null && (!is_string($contextFile) || trim($contextFile) === '')) {
            return new ToolResult($toolCallId, 'Error: "contextFile" must be a path to a JSON or YAML file holding an object.', true);
        }
        $resumeFrom = $args['resumeFrom'] ?? null;
        if ($resumeFrom !== null && (!is_string($resumeFrom) || trim($resumeFrom) === '')) {
            return new ToolResult($toolCallId, 'Error: "resumeFrom" must be a runId string an earlier Workflow call returned.', true);
        }
        $resumeFrom = $resumeFrom === null ? null : trim($resumeFrom);
        $restart = $args['restart'] ?? false;
        if (!is_bool($restart)) {
            return new ToolResult($toolCallId, 'Error: "restart" must be true or false.', true);
        }

        // The two plan inputs are ALTERNATIVES, and an ambiguous call is
        // refused rather than settled by precedence: a model that meant to
        // edit one copy and passed both would otherwise run bytes silently.
        if ($plan !== null && $saved !== null) {
            return new ToolResult($toolCallId, 'Error: "plan" and "workflow" are alternatives — pass the YAML in one or name a saved workflow, not both.', true);
        }
        if ($plan === null && $saved === null && $resumeFrom === null) {
            return new ToolResult($toolCallId, 'Error: the Workflow tool needs a non-empty "plan": the workflow as YAML, with a `stages:` list — or a "workflow" naming a saved one, or a "resumeFrom" naming a claimed run.', true);
        }

        $dryRun = $args['dryRun'] ?? false;
        if (!is_bool($dryRun)) {
            return new ToolResult($toolCallId, 'Error: "dryRun" must be true or false.', true);
        }

        $budget = $args['budget'] ?? null;
        if ($budget !== null && (!is_int($budget) || $budget < 1)) {
            return new ToolResult($toolCallId, 'Error: "budget" must be a whole number of tokens, at least 1.', true);
        }

        // A resume with no context reuses the one the run was started with.
        $contextGiven = array_key_exists('context', $args) && $args['context'] !== null;
        $context = $args['context'] ?? [];
        if (!is_array($context) || ($context !== [] && array_is_list($context))) {
            return new ToolResult($toolCallId, 'Error: "context" must be an object of placeholder values.', true);
        }

        $registry = $this->registry();

        // A saved workflow is read whole from where /workflow reads it, so a
        // retry or a resume costs the name, not the plan text; the source
        // label becomes the file, so a load error names what the user can
        // edit. `uses:` inside it still resolves through the registry.
        $planSource = self::PLAN_SOURCE;
        // Only a file from the workflow directories is the user's saved
        // workflow; any other path may be one the model has just written.
        $savedAs = null;
        if ($saved !== null) {
            $saved = trim($saved);
            if (str_contains($saved, '/')) {
                $foundPath = self::jailedReadPath($this->root, $saved)
                    ?? WorkflowRunSidecars::asEditablePlan($registry->workflowsPath() . '/' . WorkflowEngine::PAUSE_DIR, $saved);
                if ($foundPath === null) {
                    return new ToolResult($toolCallId, sprintf('Error: "workflow" path "%s" is not a readable file inside the session root.', $saved), true);
                }
                if (str_ends_with(strtolower($foundPath), '.php')) {
                    return new ToolResult($toolCallId, sprintf('Error: "%s" is a PHP workflow; run it with `/workflow run`.', $saved), true);
                }
                $bytes = file_get_contents($foundPath);
                if ($bytes === false) {
                    return new ToolResult($toolCallId, sprintf('Error: the workflow file "%s" could not be read.', $foundPath), true);
                }
                $plan = $bytes;
                $planSource = $foundPath;
                $savedAs = self::isSavedWorkflow($registry, $foundPath) ? basename($foundPath, '.yaml') : null;
            } else {
                // `deploy` and `deploy.yaml` name the same saved file; the
                // registry's walk wants the bare name.
                $name = preg_replace('/\.(ya?ml)$/i', '', $saved) ?? $saved;
                try {
                    $found = $registry->yamlDefinition($name);
                } catch (WorkflowNotFoundException | WorkflowLoadException $e) {
                    return new ToolResult($toolCallId, 'Error: ' . $e->getMessage(), true);
                }
                if ($found === null) {
                    // PHP workflows live in the user tier; naming one is a
                    // near-miss worth its own answer. The walk already put
                    // $name through the registry's validation, and a name
                    // that failed it threw above, so this cannot traverse.
                    if ($this->workflowsPath !== null && is_file($this->workflowsPath . '/' . $name . '.php')) {
                        return new ToolResult($toolCallId, sprintf('Error: "%s" is a PHP workflow; run it with `/workflow run`.', $saved), true);
                    }

                    return new ToolResult($toolCallId, sprintf('Error: no saved workflow "%s" — `/workflow list` names the ones this session can run.', $saved), true);
                }

                $plan = $found['text'];
                $planSource = $found['path'];
                $savedAs = $name;
            }
        }

        if ($contextFile !== null) {
            $foundPath = self::jailedReadPath($this->root, trim($contextFile));
            if ($foundPath === null) {
                return new ToolResult($toolCallId, sprintf('Error: "contextFile" path "%s" is not a readable file inside the session root.', trim($contextFile)), true);
            }
            $bytes = @file_get_contents($foundPath);
            if ($bytes === false) {
                return new ToolResult($toolCallId, sprintf('Error: the context file "%s" could not be read.', $foundPath), true);
            }
            $decoded = json_decode($bytes, true);
            if (!is_array($decoded)) {
                try {
                    $decoded = Yaml::parse($bytes);
                } catch (\Throwable) {
                    $decoded = null;
                }
            }
            if (!is_array($decoded) || ($decoded !== [] && array_is_list($decoded))) {
                return new ToolResult($toolCallId, 'Error: "contextFile" must hold a JSON or YAML object of placeholder values.', true);
            }
            // The file is the bulk base; inline keys are the delta and win.
            $contextGiven = true;
            $context = $context + $decoded;
        }

        // Arrays and objects pass through untouched: the engine renders them
        // as compact JSON in a `{{key}}` and walks a list for
        // `from: {context: key}`. Only `@` keys (the engine's own run-state
        // namespace) and a value JSON cannot carry are refused here — after
        // the merge, so a file cannot smuggle a reserved key either.
        foreach ($context as $key => $value) {
            if (str_starts_with((string) $key, '@')) {
                return new ToolResult($toolCallId, sprintf('Error: "context.%s" is not allowed: keys starting with "@" are reserved for the workflow engine.', $key), true);
            }
            if (json_encode($value, JSON_PRESERVE_ZERO_FRACTION) === false) {
                return new ToolResult($toolCallId, sprintf('Error: "context.%s" must be a JSON value (string, number, boolean, null, array or object).', $key), true);
            }
        }

        $idOnlyResume = $plan === null && $saved === null && $resumeFrom !== null;
        // A saved workflow's run that was started by its name, from a shell or
        // with `/workflow run`: it goes on with the workflow's file.
        $savedRun = $resumeFrom !== null && !WorkflowRunId::isValid($resumeFrom);
        if ($savedRun && (!$idOnlyResume || $contextGiven)) {
            return new ToolResult($toolCallId, sprintf(
                'Error: the plan was not resumed: %s does not name a run of a plan (plan-<8 hex>-<n>). A saved workflow\'s run goes on with the workflow\'s file as it is now and with the context it was started with: edit that file if it has to change, and pass "resumeFrom" alone.',
                WorkflowRunId::printable($resumeFrom),
            ), true);
        }
        $workflow = null;
        if (!$idOnlyResume) {
            try {
                $workflow = $registry->fromYamlString((string) $plan, $planSource);
            } catch (WorkflowLoadException $e) {
                return new ToolResult($toolCallId, 'Error: the plan was not run. ' . $e->getMessage() . WorkflowToolGuide::afterRefusal($e->getMessage()), true);
            }
        }

        $engine = $this->engine;
        $executor = new EngineExecutor($engine, heartbeat: $this->heartbeat, forkAskFree: true);
        $workflows = new WorkflowEngine(
            $registry,
            // probeLoop off (P4-12 CC-1 e0 continuation): this turn's loop
            // ends with the turn, so a teardown must not arm its kills on it.
            new AgentWorkerPool(executor: $executor, probeLoop: false),
            model: $engine->model(),
            provider: $engine->providerName(),
            permissionGate: $engine->permissionGate(),
            environmentRoot: $this->root,
            toolRegistry: $engine->tools(),
            // C6: the session's hook dispatcher rides the per-call engine so
            // /workflow stages announce lifecycle events exactly like the
            // turn path's tool calls do. Null when the backend has no
            // HookManager — an unarmed engine is byte-identical to a pre-C6 one.
            hookDispatcher: $engine->hookDispatcher(),
        );
        $workflows->setSession($engine->sessionId());
        // P1-6: `preset:` resolves against the session's roster — built only
        // when the plan names one, since it reads preset files from disk.
        $root = $this->root;
        $workflows->setAgentRosterSource($this->agentRoster ?? static fn (): array => Bootstrap::agentRoster(
            $root ?? (getcwd() ?: '.'),
            $engine->providerName(),
            $engine->model(),
        ));

        // P0-4: lint BEFORE the first dispatch. The engine's own pre-flights
        // catch tools and reject placement only; an unresolved `{{token}}`
        // would otherwise reach the agent verbatim and be billed for.
        // The preset-merged plan is what is linted and tabled, so the dry
        // run shows what each step really runs as (its preset's tools and
        // model), and the model probe says which names the session would
        // substitute.
        $preview = null;
        $editedNote = '';
        $storedContext = null;
        if ($savedRun) {
            try {
                $workflow = $this->savedWorkflow($registry, $workflows->savedWorkflowToResume($resumeFrom));
                [$preview, $storedContext] = $workflows->savedResumePreview($resumeFrom, $workflow);
            } catch (WorkflowNotRunningException | WorkflowNotFoundException | WorkflowLoadException $e) {
                return new ToolResult($toolCallId, 'Error: the plan was not resumed: ' . $e->getMessage(), true);
            }
        } elseif ($resumeFrom !== null) {
            try {
                // Without a plan of its own the call runs the one it was given
                // last, or a saved workflow's file as it is now. That meets the
                // same checks: the session may have changed since.
                if ($workflow === null) {
                    ['plan' => $plan, 'workflow' => $workflow, 'saved' => $savedAs, 'edited' => $edited] = $workflows->planToResume($resumeFrom);
                    $editedNote = $edited ? sprintf(' The file of the workflow "%s" was edited since the run last started; it goes on with the file as it is now.', $savedAs) : '';
                } else {
                    $workflows->storedPlan($resumeFrom);
                }
                $preview = $workflows->resumePreview($resumeFrom, $workflow, $contextGiven ? $context : null);
            } catch (WorkflowNotRunningException | WorkflowLoadException $e) {
                return new ToolResult($toolCallId, 'Error: the plan was not resumed: ' . $e->getMessage(), true);
            }
        }
        $discards = $restart ? null : $preview?->refusal();
        $presetNames = WorkflowEngine::presetsNamedBy($workflow) === [] ? null : $workflows->presetNames();
        // A resume that names no context runs on the one it stored.
        $runsOn = $resumeFrom === null || $contextGiven ? $context : ($savedRun ? $storedContext : $workflows->storedContext($resumeFrom));
        $lint = WorkflowLinter::lint(
            $workflows->lintView($workflow),
            $runsOn ?? [],
            self::toolNamesOf($engine),
            self::includeResolver($registry),
            $presetNames,
            WorkflowEngine::modelProbeFor($engine),
            $workflows->surroundings($runsOn, contextIsFinal: !$dryRun || $contextGiven || $resumeFrom !== null, carried: $preview->carried ?? 0, carriedInside: $preview->carriedInside ?? [], saved: $savedRun || $savedAs !== null, workflow: $workflow, budget: $budget),
        );

        if ($dryRun) {
            $resume = $preview === null ? '' : "\n\nResume of {$resumeFrom}: " . $preview->line() . '.' . $editedNote
                . ($discards === null ? '' : "\nA real run would be refused: {$discards}");

            return new ToolResult($toolCallId, self::dryRunReport($workflow, $lint) . $resume, $lint->hasErrors() || $discards !== null);
        }

        if ($lint->hasErrors()) {
            return new ToolResult(
                $toolCallId,
                sprintf("Error: the plan was not run: lint found %s (nothing was dispatched).\n", self::lintCounts($lint)) . $lint->renderFindings()
                    . "\n\n" . WorkflowToolGuide::nextStep(),
                true,
            );
        }
        if ($discards !== null) {
            return new ToolResult($toolCallId, "Error: the plan was not resumed: {$discards} Nothing was dispatched.", true);
        }

        // Background dispatch: the claim is stored first, the daemon executes
        // it, and the result arrives as its own announcement — the tool never
        // polls. Lawful only when nothing in the plan can raise a permission
        // question into a host that has no turn to ask; an ask-capable plan
        // runs in the foreground instead, with the reason named in the report.
        $background = $args['background'] ?? null;
        if ($background !== null && !is_bool($background)) {
            return new ToolResult($toolCallId, 'Error: "background" must be true or false.', true);
        }
        $wantBackground = ($background ?? $this->backgroundDefault) && $this->backgroundSupervisor !== null;
        $foregroundNote = '';
        if ($wantBackground && $engine->permissionGate()?->channelScope() !== null) {
            return new ToolResult($toolCallId, 'Error: ' . \SugarCraft\Code\Permissions\DetachedWork::backgroundRefusal() . '.', true);
        }
        if ($wantBackground) {
            // The daemon takes plan runs only, and this is none.
            $why = $savedRun
                ? 'this run was started from a shell or with `/workflow run --wait`, and such a run can only be resumed in the foreground'
                : $workflows->askFreeReason($workflow, $this->backgroundSupervisor->spawnPermissionMode());
            if ($why === null) {
                $recordDirectory = $workflows->runRecordDirectory();
                $launch = new WorkflowBackgroundLaunch($this->backgroundSupervisor, $this->backgroundDirectory, $this->backgroundSpawner);
                $resumeToken = null;
                if ($resumeFrom !== null) {
                    $refusal = $launch->acceptResume($recordDirectory, $resumeFrom);
                    if ($refusal !== null) {
                        return new ToolResult($toolCallId, 'Error: the plan was not resumed: ' . $refusal, true);
                    }
                    // The edit the caller sent is the edit that runs: the
                    // daemon spawned with this token takes this request
                    // before it resumes, and no other daemon ever does.
                    if (!$idOnlyResume || $contextGiven || $savedAs !== null) {
                        $resumeToken = WorkflowResumeRequest::write($recordDirectory, $resumeFrom, $idOnlyResume && $savedAs === null ? null : (string) $plan, $contextGiven ? $context : null, $savedAs);
                    }
                }
                $runId = $resumeFrom ?? $workflows->claimPlanRun((string) $plan, $context, $savedAs);
                try {
                    $session = $launch->launch(
                        $runId,
                        $workflow->name,
                        $engine,
                        $registry->workflowsPath(),
                        $recordDirectory,
                        $budget,
                        $resumeToken,
                    );
                } catch (\Throwable $e) {
                    if ($resumeFrom !== null) {
                        WorkflowResumeRequest::discard($recordDirectory, $resumeFrom);
                    }

                    return new ToolResult($toolCallId, sprintf(
                        'Error: the background daemon could not be started (%s); run %s is claimed and resumes with resumeFrom %s, or pass background: false to run it in this turn.',
                        $e->getMessage(),
                        $runId,
                        $runId,
                    ), true);
                }
                Log::raw(sprintf('workflow run %s started (resume: candy-code workflow resume %s)', $runId, $runId));
                // The daemon does not lint, so this is where they are seen.
                $warnings = rtrim(self::lintWarningHeader($lint));

                return new ToolResult(
                    $toolCallId,
                    sprintf(
                        self::LAUNCHED . ' Do not sleep or poll for it: when it settles, its summary '
                            . 'and report path arrive in this conversation as a new message, and a turn starts for it if none is running. '
                            . 'The Subagents tool lists it (with its stage progress), waits on it and cancels it; a stopped or failed run '
                            . 'resumes with resumeFrom %s (%s). Carry on with other work meanwhile.',
                        $runId,
                        $session->id,
                        $runId,
                        $savedAs !== null
                            ? sprintf('with the file of the workflow "%s" as it is then', $savedAs)
                            : sprintf('its plan is kept at %s; to change it, pass an edited copy as `workflow`', WorkflowRunSidecars::editablePlanPath($recordDirectory, $runId)),
                    ) . ($preview === null ? '' : "\n\nResume: " . $preview->line() . '.' . $editedNote)
                        . ($warnings === '' ? '' : "\n\n" . $warnings . "\n\nThe run goes on with them. If one means that work will be wasted, cancel the run with the Subagents tool now, correct the plan and call again with it and resumeFrom {$runId}."),
                );
            }
            $foregroundNote = 'Foreground note: ' . $why . '. The run executes here instead. ';
        }

        $narration = new WorkflowNarration($this->subAgentEmitter, $toolCallId, $workflow->name);
        $workflows->setAnnouncementSink($narration->sink());
        // Announced when the run is claimed, because a killed process never reaches
        // the result that carries this ID. The TUI sees it on the Workflow row's
        // live line (the narration channel, the only transcript-side surface this
        // tool has); -p sees it on stderr via Log::raw.
        $onStarted = static function (string $runId, Workflow $started, string $journal) use ($narration): void {
            $line = sprintf('workflow run %s started (resume: candy-code workflow resume %s)', $runId, $runId);
            $narration->tracks($runId, $journal);
            $narration->say($line);
            Log::raw($line);
        };
        $narration->started();

        // A daemon this session spawned for the run may not have taken the
        // lease yet; refuse here rather than race it for the run.
        $refusal = $resumeFrom === null || $savedRun || $this->backgroundSupervisor === null
            ? null
            : (new WorkflowBackgroundLaunch($this->backgroundSupervisor))->resumeRefusal($workflows->runRecordDirectory(), $resumeFrom);
        if ($refusal !== null) {
            $narration->finished(SubAgentActivity::OUTCOME_FAILED, $refusal);

            return new ToolResult($toolCallId, 'Error: the plan was not resumed: ' . $refusal, true);
        }

        try {
            // The stage agents keep their transcripts and the run its progress
            // journal in the foreground exactly as in the daemon.
            $result = WorkflowFeedAttachment::around(
                $workflows,
                static fn (): WorkflowResult => match (true) {
                    $resumeFrom === null => $workflows->runPlan($workflow, (string) $plan, $context, StopAtRefusal::turn(), $budget, $savedAs),
                    $savedRun => $workflows->resume($resumeFrom, StopAtRefusal::turn(), $budget)->withStagesCarried((int) $preview?->carried),
                    default => $workflows->resumePlan($resumeFrom, $workflow, $plan, $contextGiven ? $context : null, StopAtRefusal::turn(), $budget, $savedAs),
                },
                $onStarted,
            );
        } catch (WorkflowNotRunningException $e) {
            $narration->finished(SubAgentActivity::OUTCOME_FAILED, $e->getMessage());

            return new ToolResult($toolCallId, 'Error: the plan was not resumed: ' . $e->getMessage(), true);
        } catch (\Throwable $e) {
            $narration->finished(SubAgentActivity::OUTCOME_FAILED, $e->getMessage());

            return new ToolResult($toolCallId, 'Error: the workflow could not run. ' . $e->getMessage(), true);
        } finally {
            StopAtRefusal::resume(StopAtRefusal::turn());
        }
        $narration->finished(match ($result->status) {
            WorkflowStatus::Completed => SubAgentActivity::OUTCOME_COMPLETE,
            WorkflowStatus::Cancelled => SubAgentActivity::OUTCOME_CANCELLED,
            WorkflowStatus::Paused => SubAgentActivity::OUTCOME_EMPTY,
            default => SubAgentActivity::OUTCOME_FAILED,
        }, $result->remark());

        $captures = self::captureEveryStage($workflows->runRecordDirectory(), $workflow, $result);

        return new ToolResult(
            $toolCallId,
            $foregroundNote . self::report($workflow, $result, $lint, $executor->dispatchLog(), $captures, $savedRun ? null : $budget, $workflow->maxTokens, $preview?->line(), WorkflowAnswer::store($result->result, $workflows->runRecordDirectory(), $result->workflowId)),
            !$result->isSuccess(),
        );
    }

    /**
     * The YAML workflow $name as its file is now, the one a resume by name
     * loads. PHP workflows are left to the user, as at a start.
     *
     * @throws WorkflowNotFoundException when there is none, or it is a PHP one
     * @throws WorkflowLoadException
     */
    private function savedWorkflow(WorkflowRegistry $registry, string $name): Workflow
    {
        $found = $registry->yamlDefinition($name);
        // Beside a YAML file of the user's, a PHP one of the same name wins.
        if ($registry->loadsPhp($name)) {
            throw new WorkflowNotFoundException("\"{$name}\" is a PHP workflow; resume it with `/workflow resume`.");
        }
        if ($found === null) {
            throw new WorkflowNotFoundException("the file of the saved workflow \"{$name}\" is not there any more, or not in this project.");
        }

        return $registry->fromYamlString($found['text'], $found['path']);
    }

    /**
     * P0-4: every stage's full output in its capture file, so every byte the
     * report elides is recoverable — written by the tool after the run, at
     * the engine's own path rule ({@see WorkflowEngine::stageCapturePath()}),
     * WITHOUT touching the run's context (see the class doc). A stage that
     * declared `capture: true` already has its file (the engine's, read back
     * from the context); one with no output gets none. A failed write leaves
     * the stage's row without a `capture` key — the marker then says so.
     *
     * @return array<string, string> stage name => capture path
     */
    private static function captureEveryStage(string $recordDirectory, Workflow $workflow, WorkflowResult $result): array
    {
        $captures = [];
        $places = array_flip(array_map(static fn (mixed $stage): string => is_array($stage) ? (string) ($stage['name'] ?? '') : '', array_values($workflow->stages)));
        foreach (array_values($result->stageResults) as $index => $stage) {
            $index = $places[$stage->stageName] ?? $index;
            $declared = self::capturePathOf($result->context, $stage->stageName);
            if ($declared !== null) {
                $captures[$stage->stageName] = $declared;
                continue;
            }
            $output = (string) $stage->output;
            if (trim($output) === '') {
                continue;
            }
            $file = WorkflowEngine::stageCapturePath($recordDirectory, $result->workflowId, $index, $stage->stageName);
            try {
                \SugarCraft\Code\Support\PrivateDir::ensure(\dirname($file), 'workflow stage captures');
                $partial = $file . '.partial';
                if (@file_put_contents($partial, $output) === false) {
                    continue;
                }
                @chmod($partial, 0600);
                if (!@rename($partial, $file)) {
                    @unlink($partial);
                    continue;
                }
            } catch (\Throwable) {
                continue;
            }
            $captures[$stage->stageName] = $file;
        }

        return $captures;
    }

    /**
     * How a parallel stage's agents were dispatched (P2-1), from the
     * executor's log of the pool's per-agent decisions — null for a stage
     * none of whose agents went through that decision (a sequential stage,
     * which is always inline).
     *
     * @param array<string, array{agent: string, forked: bool, why: ?string}> $log
     */
    public static function dispatchSummary(StageResult $stage, array $log): ?string
    {
        $forked = 0;
        $inline = [];
        foreach ($stage->agents as $agent) {
            $entry = $log[$agent->agentId] ?? null;
            if ($entry === null) {
                continue;
            }
            if ($entry['forked']) {
                $forked++;
            } else {
                $inline[] = $entry;
            }
        }

        if ($forked === 0 && $inline === []) {
            return null;
        }
        if ($inline === []) {
            return sprintf('parallel: forked (%d ask-free agent%s)', $forked, $forked === 1 ? '' : 's');
        }

        $first = $inline[0];
        $reason = $first['why'] ?? 'ran inline';
        $why = sprintf(str_starts_with($reason, 'may ask') ? 'agent "%s" %s' : 'agent "%s": %s', $first['agent'], $reason);
        if (count($inline) > 1) {
            $why .= sprintf('; %d more inline', count($inline) - 1);
        }

        return $forked === 0
            ? sprintf('parallel: inline (%s)', $why)
            : sprintf('parallel: %d forked, %d inline (%s)', $forked, count($inline), $why);
    }

    /**
     * The session's tool universe for {@see WorkflowLinter::lint()}'s
     * declared-vs-known leg — the same registry the run's pre-flight checks.
     * Shared with `/workflow run` and `/workflow lint`.
     *
     * @return list<string>
     */
    public static function toolNamesOf(EngineBackend $engine): array
    {
        return array_values(array_map(static fn (Tool $tool): string => $tool->name(), $engine->tools()));
    }

    /**
     * The "N lint warning(s): …" block that rides under a run's headline, or
     * '' for a clean lint. Called only once errors have refused the run, so every
     * finding left is a warning. Shared with `/workflow run`.
     */
    public static function lintWarningHeader(WorkflowLinter $lint): string
    {
        $count = $lint->warningCount();
        if ($count === 0) {
            return '';
        }

        return sprintf("%d lint warning%s:\n%s\n\n", $count, $count === 1 ? '' : 's', $lint->renderFindings());
    }

    /**
     * `uses:` edges resolve through the registry the run itself loads from.
     * A name it cannot load is the lint error the run would otherwise meet
     * only at that stage — the loader's message names every directory it
     * searched; anything else stays "no verdict from here".
     *
     * @return callable(string): ?Workflow
     */
    private static function includeResolver(WorkflowRegistry $registry): callable
    {
        return static function (string $name) use ($registry): ?Workflow {
            try {
                return $registry->load($name);
            } catch (WorkflowLoadException|WorkflowNotFoundException $e) {
                throw $e;
            } catch (\Throwable) {
                return null;
            }
        };
    }

    /**
     * The daemon's engine for a claimed background run: the same construction
     * the tool's own execute() uses — inline executor, probe loop off, the
     * session's tools and hook dispatcher — rebuilt here because the daemon
     * boots without a host turn and must never route back through
     * execute() (which could try to re-background under a supervisor).
     */
    public static function backgroundEngine(EngineBackend $engine, string $workingDirectory = '', ?WorkflowRegistry $registry = null): WorkflowEngine
    {
        return self::backgroundEngineWith($engine, $workingDirectory, $registry)[0];
    }

    /**
     * {@see backgroundEngine()} and the executor its pool runs the stage
     * agents on, so the daemon can attach the run's progress journal and
     * transcripts to it ({@see EngineExecutor::attachObserver()}). A null
     * registry is the user tier alone.
     *
     * @return array{0: WorkflowEngine, 1: EngineExecutor}
     */
    public static function backgroundEngineWith(EngineBackend $engine, string $workingDirectory = '', ?WorkflowRegistry $registry = null): array
    {
        if ($registry === null) {
            try {
                $workflowsPath = Bootstrap::trustedConfigDirPath() . '/workflows';
            } catch (\Throwable) {
                $workflowsPath = null;
            }
            $registry = $workflowsPath === null ? new WorkflowRegistry() : new WorkflowRegistry($workflowsPath);
        }

        $root = $workingDirectory !== '' ? $workingDirectory : null;
        $executor = new EngineExecutor($engine, heartbeat: null, forkAskFree: true);
        $workflows = new WorkflowEngine(
            $registry,
            new AgentWorkerPool(executor: $executor, probeLoop: false),
            model: $engine->model(),
            provider: $engine->providerName(),
            permissionGate: $engine->permissionGate(),
            environmentRoot: $root,
            toolRegistry: $engine->tools(),
            hookDispatcher: $engine->hookDispatcher(),
        );
        $workflows->setAgentRosterSource(static fn (): array => Bootstrap::agentRoster(
            $root ?? (getcwd() ?: '.'),
            $engine->providerName(),
            $engine->model(),
        ));

        return [$workflows, $executor];
    }

    /**
     * The run and the daemon session $answer says were started, or null when it
     * is not the answer to a background launch.
     *
     * @return ?array{runId: string, sessionId: string}
     */
    public static function launched(string $answer): ?array
    {
        $pattern = '/^' . sprintf(preg_quote(self::LAUNCHED, '/'), '(?<run>plan-[0-9a-f]{8}-[1-9][0-9]*)', '(?<session>[A-Za-z0-9_-]+)') . ' /';

        return preg_match($pattern, $answer, $m) === 1 && WorkflowRunId::isValid($m['run']) ? ['runId' => $m['run'], 'sessionId' => $m['session']] : null;
    }

    /**
     * The full report a background run leaves beside its record: every
     * stage's output written to its capture file first (as a foreground
     * call does), then the same headline and JSON document the tool returns.
     */
    public static function fullReport(Workflow $workflow, WorkflowResult $result, string $recordDirectory, ?int $budget = null): string
    {
        $captures = self::captureEveryStage($recordDirectory, $workflow, $result);

        return self::report($workflow, $result, null, [], $captures, $budget, $workflow->maxTokens, null, WorkflowAnswer::store($result->result, $recordDirectory, $result->workflowId));
    }

    /**
     * The registry a plan's `uses:` loads from: the project tier
     * (`<repo>/.candy-code/workflows`) then the user's — the same two tiers
     * `/workflow run` reads ({@see Bootstrap::workflowRegistry()}). A tool
     * pointed at its own records directory ({@see withWorkflowsPath()})
     * keeps that as its user tier; with no home to anchor to, the bare
     * registry default stands in.
     */
    private function registry(): WorkflowRegistry
    {
        try {
            $trustedUser = Bootstrap::trustedConfigDirPath() . '/workflows';
        } catch (\Throwable) {
            $trustedUser = null;
        }
        $override = $this->workflowsPath === $trustedUser ? null : $this->workflowsPath;
        if ($override === null && $trustedUser === null) {
            return new WorkflowRegistry();
        }

        return Bootstrap::workflowRegistry($this->root, $override);
    }

    private static function lintCounts(WorkflowLinter $lint): string
    {
        return sprintf(
            '%d error%s, %d warning%s',
            $lint->errorCount(),
            $lint->errorCount() === 1 ? '' : 's',
            $lint->warningCount(),
            $lint->warningCount() === 1 ? '' : 's',
        );
    }

    /**
     * A model-supplied path cleared for reading: {@see PathJail::resolve()}
     * answers only with an absolute path proven inside the root (relative
     * inputs resolve against it), and the site additionally requires an
     * existing regular file. With no root bound the process working directory
     * is the jail — the same absent-root answer `preset:` resolution gives.
     */
    private static function jailedReadPath(?string $root, string $path): ?string
    {
        $resolved = PathJail::resolve($root ?? (getcwd() ?: '.'), $path);

        return $resolved !== null && is_file($resolved) ? $resolved : null;
    }

    /** Whether $path is the file the registry loads under its name. */
    private static function isSavedWorkflow(WorkflowRegistry $registry, string $path): bool
    {
        try {
            $found = $registry->yamlDefinition(basename($path, '.yaml'));
        } catch (WorkflowNotFoundException | WorkflowLoadException) {
            return false;
        }

        return $found !== null && realpath($found['path']) === realpath($path);
    }

    private static function dryRunReport(Workflow $workflow, WorkflowLinter $lint): string
    {
        $lines = [
            sprintf("Dry run of workflow '%s' (no agents dispatched): %d stage%s.", $workflow->name, count($workflow->stages), count($workflow->stages) === 1 ? '' : 's'),
            '',
            $lint->renderPlanTable(),
        ];
        if ($lint->hasFindings()) {
            $lines[] = '';
            $lines[] = $lint->renderFindings();
        }
        $lines[] = '';
        $lines[] = 'Lint: ' . $lint->verdictLine() . ($lint->hasErrors() ? ' — a real run would be refused.' : '');

        return implode("\n", $lines);
    }

    /**
     * The run as the model reads it: a one-line headline a human can read,
     * then a fenced JSON document a model can branch on next turn without
     * re-parsing prose.
     *
     * The headline keeps its `Workflow '<name>' <status>:` lead (the
     * protocol's run listing parses it) and adds the spend against the
     * effective token budget, how many stages a resume carried, and the
     * runId to resume with.
     *
     * @param array<string, array{agent: string, forked: bool, why: ?string}> $dispatchLog
     * @param array<string, string> $captures stage name => capture path
     * @param ?string $resultFile the file that holds the run's result, when it is a long one
     */
    private static function report(Workflow $workflow, WorkflowResult $result, ?WorkflowLinter $lint, array $dispatchLog = [], array $captures = [], ?int $budget = null, ?int $maxTokens = null, ?string $resumed = null, ?string $resultFile = null): string
    {
        $stageCount = count($workflow->stages);
        // The plan's own ceiling holds for the run ID, a budget for this call,
        // so each is compared, and shown, with the spend it counts.
        $runSpend = $result->tokensBefore + $result->totalTokens;
        $planCeiling = $maxTokens !== null && ($budget === null || $maxTokens - $result->tokensBefore <= $budget);
        $ceiling = $planCeiling ? $maxTokens : $budget;
        $spent = $planCeiling ? $runSpend : $result->totalTokens;
        $headline = sprintf(
            "Workflow '%s' %s: %s, %d tokens%s, $%.4f.",
            $workflow->name,
            $result->verdict(),
            $result->tally($stageCount),
            $spent,
            $ceiling === null ? '' : sprintf(' of a %d-token budget', $ceiling)
                . ($spent === $result->totalTokens ? '' : sprintf(' (%d in this call)', $result->totalTokens)),
            $result->totalCost,
        );
        if ($result->stagesCarried > 0) {
            $headline .= sprintf(' %d stage%s carried from the record at no cost.', $result->stagesCarried, $result->stagesCarried === 1 ? '' : 's');
        }
        if ($result->workflowId !== '') {
            $headline .= sprintf(' Run ID %s (resumeFrom).', $result->workflowId);
        }
        $lines = [$headline];
        if ($resumed !== null) {
            $lines[] = "Resumed: {$resumed}.";
        }
        if ($result->status === WorkflowStatus::Paused) {
            $lines[] = sprintf(
                $planCeiling && $spent >= $ceiling
                    ? 'The run is paused; raise config.maxTokens in the plan (its %2$d tokens are spent) and call again with resumeFrom: %1$s.'
                    : 'The run is paused; call again with resumeFrom: %1$s (and a larger budget when a budget stopped it).',
                $result->workflowId,
                $ceiling ?? 0,
            );
        }

        $warnings = $lint === null ? '' : self::lintWarningHeader($lint);
        if ($warnings !== '') {
            $lines[] = rtrim($warnings);
        }

        // Failures stay in prose too: the reason is what a reader scans for,
        // and inside the JSON it arrives escaped.
        foreach ($result->stageResults as $stage) {
            if ($stage->isFailure() && $stage->error !== null && $stage->error !== '') {
                $lines[] = sprintf("Stage '%s' %s: %s", $stage->stageName, $stage->status->value, $stage->error);
            } elseif ($stage->tolerated) {
                $lines[] = sprintf("Optional stage '%s' failed and the run went on without it: %s", $stage->stageName, $stage->error);
            }
        }

        $notRun = $stageCount - count($result->stageResults);
        if ($notRun > 0 && !$result->isSuccess()) {
            $lines[] = sprintf('%d later stage%s did not run.', $notRun, $notRun === 1 ? '' : 's');
        }

        $declared = [];
        foreach ($workflow->stages as $stage) {
            if (is_array($stage) && is_string($stage['name'] ?? null)) {
                $declared[$stage['name']] = $stage;
            }
        }

        $stages = [];
        foreach (array_values($result->stageResults) as $index => $stage) {
            $row = self::stageRow($stage, $declared[$stage->stageName] ?? null, $captures[$stage->stageName] ?? null);
            if ($index < $result->stagesCarried) {
                $row['carried'] = true;
            }
            $dispatch = self::dispatchSummary($stage, $dispatchLog);
            if ($dispatch !== null) {
                $row['dispatch'] = $dispatch;
            }
            $stages[] = $row;
        }

        $document = [
            'status' => $result->status->value,
            'optionalFailed' => $result->optionalFailed(),
            // P1-8: the record's ID — pass it back as `resumeFrom`.
            'runId' => $result->workflowId,
            'carried' => $result->stagesCarried,
            'budget' => $ceiling === null ? null : ['tokens' => $ceiling, 'spent' => $spent],
            'announcements' => $result->announcements,
        ];
        if ($result->result !== null) {
            $whole = strlen($result->result->text()) <= WorkflowAnswer::INLINE;
            $document['result'] = $whole ? $result->result->value : $result->result->shown(WorkflowAnswer::MESSAGE, $resultFile ?? 'the output of the stage it comes from');
            if (!$whole && $resultFile !== null) {
                $document['resultFile'] = $resultFile;
            }
        }
        $document['stages'] = $stages;

        $json = json_encode($document, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRESERVE_ZERO_FRACTION);

        return implode("\n", $lines) . "\n\n```json\n" . ($json === false ? '{}' : $json) . "\n```";
    }

    /**
     * One stage's JSON row. `data` appears when every task the stage declares
     * carries an `outputSchema` and the output decodes AND no capture exists —
     * then it replaces `output` and is NEVER clipped (a clipped JSON document
     * is a corrupt one, and inline it is the only copy). With a capture the
     * file is the record and the row carries a preview `output`. Everything
     * else is prose under head/tail elision whose marker names where the
     * elided bytes live.
     *
     * @param ?array<string, mixed> $declared the stage as the Workflow DTO holds it
     * @param ?string              $capture  the file holding the stage's full output, when one was written
     * @return array<string, mixed>
     */
    private static function stageRow(StageResult $stage, ?array $declared, ?string $capture): array
    {
        $attempts = 0;
        $tokens = 0;
        $cost = 0.0;
        foreach ($stage->agents as $agent) {
            // The most tries any one agent took — the same reading `/workflow
            // run` reports; a sum would read a 3-wide fan-out as 3 retries.
            $attempts = max($attempts, $agent->attempts);
            $tokens += $agent->tokensUsed;
            $cost += $agent->costUsd;
        }

        $row = [
            'name' => $stage->stageName,
            'status' => $stage->status->value,
            'error' => $stage->error !== null && $stage->error !== '' ? $stage->error : null,
            'attempts' => $attempts,
            'tokens' => $tokens,
            'cost' => round($cost, 6),
        ];

        if ($stage->tolerated) {
            $row['optional'] = true;
        }
        if ($stage->optionalFailed > 0) {
            $row['optionalFailed'] = $stage->optionalFailed;
        }
        if ($stage->closing) {
            $row['closing'] = true;
        }

        if ($capture !== null) {
            $row['capture'] = $capture;
        }

        $output = trim((string) $stage->output);
        if ($output === '') {
            return $row;
        }

        // A capture file is the document's record; the row previews it. Only
        // without one is the decoded `data` the sole copy, and it stays whole.
        if ($capture === null && $declared !== null && self::everyTaskIsSchemad($declared)) {
            $data = self::decodeJson($output);
            if ($data !== null) {
                $row['data'] = $data;

                return $row;
            }
        }

        $row['output'] = self::clip($output, $capture);

        return $row;
    }

    /** @param array<string, mixed> $declared */
    private static function everyTaskIsSchemad(array $declared): bool
    {
        $tasks = $declared['tasks'] ?? null;
        if (!is_array($tasks) || $tasks === []) {
            return false;
        }
        foreach ($tasks as $task) {
            if (!$task instanceof WorkflowTask || $task->outputSchema === null) {
                return false;
            }
        }

        return true;
    }

    /**
     * The decoded document, or null when the output is not JSON. A reply
     * fenced as one ```json block decodes too; a JSON scalar does not count
     * (a bare `"ok"` is prose, not a structured row).
     */
    private static function decodeJson(string $output): mixed
    {
        if (preg_match('/\A```(?:json)?\s*\n(.*)\n```\z/s', $output, $m) === 1) {
            $output = trim($m[1]);
        }

        try {
            $decoded = json_decode($output, false, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        return is_array($decoded) || is_object($decoded) ? $decoded : null;
    }

    /**
     * The capture file the engine wrote for a `capture: true` stage, read
     * back from the `[output captured to <path>]` line it put in the run
     * context — the engine's own record, not a second copy of its path rule.
     *
     * @param array<string, mixed> $context
     */
    private static function capturePathOf(array $context, string $stageName): ?string
    {
        $value = $context[$stageName . '.output'] ?? null;
        if (!is_string($value) || preg_match('/\A\[output captured to (.+)\]$/m', $value, $m) !== 1) {
            return null;
        }

        return $m[1];
    }

    /**
     * $text with its middle elided, cut on character boundaries. A captured
     * row previews {@see STAGE_CAPTURED_INLINE_MAX_BYTES} bytes because the
     * file holds every byte; an uncaptured row keeps the larger
     * {@see STAGE_OUTPUT_MAX_BYTES} budget. The marker says where the elided
     * bytes live: the capture file when the stage was captured, otherwise how
     * to get one.
     */
    private static function clip(string $text, ?string $capture = null): string
    {
        $max = $capture !== null ? self::STAGE_CAPTURED_INLINE_MAX_BYTES : self::STAGE_OUTPUT_MAX_BYTES;
        if (strlen($text) <= $max) {
            return $text;
        }

        $half = intdiv($max, 2);
        $head = mb_strcut($text, 0, $half, 'UTF-8');
        $tail = mb_strcut($text, strlen($text) - $half, null, 'UTF-8');
        $recover = $capture !== null
            ? 'the full output is in ' . $capture
            : 'its capture file could not be written; re-run with capture: true on this stage to keep the full output';

        return $head . sprintf("\n[… %d bytes elided; %s …]\n", strlen($text) - strlen($head) - strlen($tail), $recover) . $tail;
    }
}
