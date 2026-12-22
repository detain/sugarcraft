<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Workflows\Support;

use SugarCraft\Code\Agents\Agent;
use SugarCraft\Code\Agents\AgentResult;
use SugarCraft\Code\Agents\AgentStatus;
use SugarCraft\Code\Agents\AgentWorkerPool;
use SugarCraft\Code\Agents\ExecutorInterface;
use SugarCraft\Code\Agents\SubAgent;
use SugarCraft\Code\Hooks\HookManager;
use SugarCraft\Code\Permissions\PermissionGate;
use SugarCraft\Code\Providers\CompleteRequest;
use SugarCraft\Code\Support\ForkedChild;
use SugarCraft\Code\Tests\Support\ReapsForkedChildrenTrait;
use SugarCraft\Code\Workflows\PlanSurroundings;
use SugarCraft\Code\Workflows\Workflow;
use SugarCraft\Code\Workflows\WorkflowEngine;
use SugarCraft\Code\Workflows\WorkflowLinter;
use SugarCraft\Code\Workflows\WorkflowRegistry;
use SugarCraft\Code\Workflows\WorkflowResult;

/**
 * Plans run through the real engine in a scratch directory: agents answer from
 * {@see $answers}, commands run for real, and a run can be killed at any
 * dispatch or named checkpoint of the engine. What was asked is kept in a
 * file, so it also tells what a killed child had done.
 */
trait DrivesPlansTrait
{
    use ReapsForkedChildrenTrait;

    protected string $root = '';

    /** @var array<string, string|AgentStatus|\Closure(): string> start of a prompt => its answer, or how it fails */
    protected array $answers = [];

    /** @var ?\Closure(string): void told `run <prompt>` before each dispatch and every checkpoint */
    protected ?\Closure $observer = null;

    /** Where the workflows and the runs are kept, below {@see $root}. */
    protected string $workflows = 'workflows';

    /** The guards of the session, when the test is about them. */
    protected ?PermissionGate $gate = null;

    protected ?HookManager $hooks = null;

    /** @var list<Agent> what a `preset:` may name */
    protected array $roster = [];

    /** @var array<string, Agent> prompt => who was asked last in this process, with what a preset gave him */
    protected array $agents = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir() . '/candy-drives-plans-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/workflows', 0o700, true);
    }

    protected function tearDown(): void
    {
        $this->reapTrackedForkedChildren();
        $paths = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($paths as $path) {
            $path->isDir() && !$path->isLink() ? rmdir($path->getPathname()) : unlink($path->getPathname());
        }
        rmdir($this->root);
        parent::tearDown();
    }

    /** @internal for the executor of {@see engine()} */
    public function answerOf(SubAgent $agent): AgentResult
    {
        file_put_contents($this->root . '/prompts', json_encode($agent->task) . "\n", \FILE_APPEND);
        $this->agents[$agent->task] = $agent->agent;
        $this->observer?->__invoke('run ' . $agent->task);
        $answer = 'ok';
        $longest = -1;
        foreach ($this->answers as $start => $given) {
            if (str_starts_with($agent->task, (string) $start) && \strlen((string) $start) > $longest) {
                $longest = \strlen((string) $start);
                $answer = $given;
            }
        }
        $answer = $answer instanceof \Closure ? $answer() : $answer;
        $failed = $answer instanceof AgentStatus;

        return new AgentResult(
            agentId: $agent->id,
            status: $failed ? $answer : AgentStatus::Completed,
            output: $failed ? '' : $answer,
            error: $failed ? new \RuntimeException('it broke') : null,
            tokensUsed: 10,
            startedAt: new \DateTimeImmutable(),
            completedAt: new \DateTimeImmutable(),
        );
    }

    /** @param bool $forked whether each agent runs in a child of its own, so that some run at the same time */
    protected function engine(bool $forked = false): WorkflowEngine
    {
        $executor = new class (fn (SubAgent $agent): AgentResult => $this->answerOf($agent)) implements ExecutorInterface {
            /** @param \Closure(SubAgent): AgentResult $answer */
            public function __construct(private readonly \Closure $answer) {}

            public function execute(SubAgent $subAgent, CompleteRequest $request): AgentResult
            {
                return ($this->answer)($subAgent);
            }

            public function executeStream(SubAgent $subAgent, CompleteRequest $request): \Generator
            {
                yield $this->execute($subAgent, $request);
            }

            public function cancel(string $agentId): void {}

            public function cancelAll(): void {}
        };
        $engine = new WorkflowEngine($this->plans(), $forked ? new AgentWorkerPool(forkedExecutor: $executor) : new AgentWorkerPool(1, $executor), permissionGate: $this->gate, environmentRoot: $this->root, hookDispatcher: $this->hooks?->dispatcher());
        $engine->setCheckpointObserver($this->observer);
        if ($this->roster !== []) {
            $engine->setAgentRoster($this->roster);
        }

        return $engine;
    }

    protected function plans(): WorkflowRegistry
    {
        return new WorkflowRegistry($this->root . '/' . $this->workflows);
    }

    /** The plan whose `stages:` (and whatever may follow them) is $stages. */
    protected function plan(string $stages): string
    {
        return "name: plan\nstages:\n" . $stages;
    }

    /** @param array<string, mixed> $context */
    protected function runPlan(string $yaml, array $context = [], ?WorkflowEngine $engine = null): WorkflowResult
    {
        $engine ??= $this->engine();

        return $engine->runPlan($this->plans()->fromYamlString($yaml, 'plan'), $yaml, $context);
    }

    /** @param ?array<string, mixed> $context */
    protected function resumePlan(string $runId, ?string $yaml = null, ?array $context = null): WorkflowResult
    {
        return $this->engine()->resumePlan($runId, $yaml === null ? null : $this->plans()->fromYamlString($yaml, 'plan'), $yaml, $context);
    }

    /**
     * Run $yaml in a child that kills itself the $pass-th time it reaches
     * $point, a checkpoint of the engine or `run <prompt>`.
     *
     * @param array<string, mixed> $context
     * @return string the run's ID
     */
    protected function killedAt(string $yaml, string $point, int $pass = 1, array $context = []): string
    {
        $this->childKilledAt(fn (): WorkflowResult => $this->runPlan($yaml, $context), $point, $pass);

        return 'plan-' . substr(hash('sha256', $yaml), 0, 8) . '-1';
    }

    /**
     * The same for any run.
     *
     * @param \Closure(): WorkflowResult $drive
     */
    protected function childKilledAt(\Closure $drive, string $point, int $pass = 1): void
    {
        if (!\function_exists('pcntl_fork') || !\function_exists('posix_kill')) {
            self::markTestSkipped('needs ext-pcntl and ext-posix');
        }
        $pid = $this->forkTracked();
        self::assertNotSame(-1, $pid);
        if ($pid === 0) {
            try {
                $this->observer = static function (string $reached) use ($point, &$pass): void {
                    if ($reached === $point && --$pass === 0) {
                        posix_kill((int) getmypid(), \SIGKILL);
                    }
                };
                $ended = $drive()->status->value;
            } catch (\Throwable $e) {
                $ended = $e->getMessage();
            }
            file_put_contents($this->root . '/ended', "{$ended} without reaching \"{$point}\"");
            ForkedChild::exitNow(0);
        }
        pcntl_waitpid($pid, $status);
        $this->forgetForkedChild($pid);
        self::assertFileDoesNotExist($this->root . '/ended', (string) @file_get_contents($this->root . '/ended'));
    }

    /** @return list<string> every prompt an agent was given, by any process of this test */
    protected function prompts(): array
    {
        $lines = is_file($this->root . '/prompts') ? file($this->root . '/prompts', \FILE_IGNORE_NEW_LINES) : [];

        return array_map(static fn (string $line): string => (string) json_decode($line), $lines ?: []);
    }

    /** @return array<string, string> stage name => status */
    protected static function statuses(WorkflowResult $result): array
    {
        return array_map(static fn ($stage): string => $stage->status->value, array_column($result->stageResults, null, 'stageName'));
    }

    /** What the stage $name of $result said. */
    protected static function outputOf(WorkflowResult $result, string $name): ?string
    {
        return array_column($result->stageResults, null, 'stageName')[$name]?->output;
    }

    /**
     * @param array<string, mixed> $context
     * @return list<string> `<severity> [<stage>] <message>` for each finding of the lint
     */
    protected function lint(string|Workflow $plan, array $context = []): array
    {
        $workflow = \is_string($plan) ? $this->plans()->fromYamlString($plan, 'plan') : $plan;
        $lint = WorkflowLinter::lint($workflow, $context, resolver: fn (string $name): Workflow => $this->plans()->load($name), around: new PlanSurroundings($context, root: $this->root, gate: $this->gate, hooks: $this->hooks?->dispatcher(), fileOf: $this->plans()->fileOf(...)));

        return array_map(static fn (array $f): string => "{$f['severity']} [{$f['stage']}] {$f['message']}", $lint->findings);
    }
}
