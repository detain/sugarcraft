<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Workflows;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Agents\AgentResult;
use SugarCraft\Code\Agents\AgentStatus;
use SugarCraft\Code\Agents\AgentWorkerPool;
use SugarCraft\Code\Agents\ExecutorInterface;
use SugarCraft\Code\Agents\SubAgent;
use SugarCraft\Code\Permissions\PermissionGate;
use SugarCraft\Code\Permissions\PermissionMode;
use SugarCraft\Code\Providers\CompleteRequest;
use SugarCraft\Code\Workflows\WorkflowEngine;
use SugarCraft\Code\Workflows\WorkflowRegistry;
use SugarCraft\Code\Workflows\WorkflowStatus;

/**
 * A `type: command` stage or map step runs its argv list directly — no shell,
 * no model. These pins hold the whole contract: JSON stdout becomes the stage's
 * typed row (pointer-addressable downstream), plain text rides under `output`,
 * a non-zero exit fails the stage with the exit code, a `when:` guard that
 * false never spawns the child at all, and the launch permission gate is
 * consulted before every spawn (anything but Allow — deny or ask alike — fails
 * the stage, because a run has nobody at the prompter mid-flight).
 */
final class WorkflowCommandStageTest extends TestCase
{
    private string $tempDir;

    /** @var list<string> every prompt the fake executor was handed */
    private array $prompts = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->tempDir = sys_get_temp_dir() . '/candy_code_wf_command_' . uniqid('', true);
        mkdir($this->tempDir . '/workflows', 0755, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->tempDir);

        parent::tearDown();
    }

    /**
     * @internal the capturing fake's body; public only so the anonymous class
     * can reach it. Named apart from the resource-lock fake: a byte-divergent
     * twin under the same name is what the helper-drift guard accuses.
     */
    public function capturePrompt(SubAgent $subAgent): AgentResult
    {
        $this->prompts[] = $subAgent->task;

        return new AgentResult(
            agentId: $subAgent->id,
            status: AgentStatus::Completed,
            output: 'OUT[' . $subAgent->task . ']',
            tokensUsed: 10,
            costUsd: 0.5,
            startedAt: new \DateTimeImmutable(),
            completedAt: new \DateTimeImmutable(),
        );
    }

    public function testJsonStdoutBecomesTheTypedRowAddressableByPointer(): void
    {
        $registry = new WorkflowRegistry($this->tempDir . '/workflows');
        $registry->register($registry->fromYamlString(
            "name: cmdjson\n"
            . "description: one deterministic leg then one read of its row\n"
            . "stages:\n"
            . "  - name: drive\n"
            . "    type: command\n"
            . "    command: [/bin/echo, '{\"ok\":\"yes\"}']\n"
            . "  - name: report\n"
            . "    agent: coder\n"
            . "    prompt: 'Drive: {{drive.ok}}'\n",
            'cmdjson',
        ));

        $run = $this->commandEngine($registry)->run('cmdjson');

        self::assertSame(WorkflowStatus::Completed, $run->status, 'the JSON row settles the stage');
        self::assertSame(['Drive: yes'], $this->prompts, 'the pointer reads the echoed document');
    }

    public function testPlainTextStdoutRidesTheOutputKey(): void
    {
        $registry = new WorkflowRegistry($this->tempDir . '/workflows');
        $registry->register($registry->fromYamlString(
            "name: cmdtext\n"
            . "description: text stdout keeps the row honest under one key\n"
            . "stages:\n"
            . "  - name: raw\n"
            . "    type: command\n"
            . "    command: [/bin/echo, hello]\n"
            . "  - name: report\n"
            . "    agent: coder\n"
            . "    prompt: 'Out: {{raw.output}}'\n",
            'cmdtext',
        ));

        $run = $this->commandEngine($registry)->run('cmdtext');

        self::assertSame(WorkflowStatus::Completed, $run->status);
        self::assertSame(['Out: hello'], $this->prompts, 'the text row lives under output');
    }

    public function testANonZeroExitFailsTheStageAndTheRun(): void
    {
        $registry = new WorkflowRegistry($this->tempDir . '/workflows');
        $registry->register($registry->fromYamlString(
            "name: cmdfail\n"
            . "description: a command that fails is a stage that fails\n"
            . "stages:\n"
            . "  - name: broken\n"
            . "    type: command\n"
            . "    command: [/bin/false]\n",
            'cmdfail',
        ));

        $run = $this->commandEngine($registry)->run('cmdfail');

        self::assertSame(WorkflowStatus::Failed, $run->status);
        self::assertStringContainsString(
            'exited with code',
            (string) $run->stageResults[0]->error,
            'the refusal names the exit, not a vague failure',
        );
        self::assertSame([], $this->prompts, 'a failed command still never books a model');
    }

    /**
     * The child's stderr is a pipe the runner READS: opened the other way
     * round, every read failed with a bad descriptor that select kept
     * reporting ready, and the stage spun at full CPU forever. The workflow
     * timeout bounds this test, so a regression fails here instead of hanging.
     */
    public function testStderrIsReadBackIntoTheFailureAndNeverSpinsTheRunner(): void
    {
        $registry = new WorkflowRegistry($this->tempDir . '/workflows');
        $registry->register($registry->fromYamlString(
            "name: cmdstderr\n"
            . "description: stderr reaches the failure sentence\n"
            . "config: {timeout: 20}\n"
            . "stages:\n"
            . "  - name: noisy\n"
            . "    type: command\n"
            . "    command: [/bin/sh, -c, 'echo out-line; echo boom-on-stderr >&2; exit 3']\n",
            'cmdstderr',
        ));

        $run = $this->commandEngine($registry)->run('cmdstderr');

        self::assertSame(WorkflowStatus::Failed, $run->status);
        $error = (string) $run->stageResults[0]->error;
        self::assertStringContainsString('exited with code 3', $error);
        self::assertStringContainsString('boom-on-stderr', $error, 'the stderr tail was read, not lost to a broken pipe');
        self::assertStringNotContainsString('wall-clock', $error, 'the reader finished on EOF, not on the deadline');
    }

    public function testTheChildReadsEndOfFileOnStdin(): void
    {
        $registry = new WorkflowRegistry($this->tempDir . '/workflows');
        $registry->register($registry->fromYamlString(
            "name: cmdstdin\n"
            . "description: a stdin reader sees EOF, not the host terminal\n"
            . "config: {timeout: 20}\n"
            . "stages:\n"
            . "  - name: reader\n"
            . "    type: command\n"
            . "    command: [/bin/sh, -c, 'if [ -c /dev/stdin ] || [ -p /dev/stdin ] || [ -f /dev/stdin ]; then wc -c; fi; readlink /proc/self/fd/0 2>/dev/null || true']\n",
            'cmdstdin',
        ));

        $run = $this->commandEngine($registry)->run('cmdstdin');

        self::assertSame(WorkflowStatus::Completed, $run->status, (string) $run->firstFailure()?->error);
        self::assertStringContainsString('/dev/null', (string) $run->stageResults[0]->output, 'stdin is the null device, whatever the runner was started with');
    }

    public function testACommandMapStepRunsPerItemAndNeverDispatchesAModel(): void
    {
        $registry = new WorkflowRegistry($this->tempDir . '/workflows');
        $registry->register($registry->fromYamlString(
            "name: mapcmd\n"
            . "description: plan rows can be swept without a single booking\n"
            . "stages:\n"
            . "  - name: sweep\n"
            . "    type: map\n"
            . "    from: {context: rows, key: id, chunk: 2}\n"
            . "    steps:\n"
            . "      - name: probe\n"
            . "        type: command\n"
            . "        command: [/bin/echo, 'hi {{item.id}}']\n",
            'mapcmd',
        ));

        $run = $this->commandEngine($registry)->run('mapcmd', [
            'rows' => [['id' => 'a'], ['id' => 'b']],
        ]);

        self::assertSame(WorkflowStatus::Completed, $run->status);
        self::assertSame([], $this->prompts, 'a map of command steps books nothing');

        $document = json_decode((string) $run->stageResults[0]->output, true);
        self::assertIsArray($document);
        $rows = [];
        foreach ($document['items'] as $row) {
            $rows[$row['key']] = $row;
        }
        foreach (['a', 'b'] as $id) {
            self::assertSame('completed', $rows[$id]['status'], 'item ' . $id . ' settled');
            self::assertStringContainsString(
                'hi ' . $id,
                (string) $rows[$id]['steps']['probe']['output'],
                'the argv interpolated the item, per item',
            );
        }
    }

    public function testAFalseWhenGuardSkipsTheCommandBeforeAnySpawn(): void
    {
        $registry = new WorkflowRegistry($this->tempDir . '/workflows');
        $registry->register($registry->fromYamlString(
            "name: cmdwhen\n"
            . "description: a guard that reads false never reaches the child\n"
            . "stages:\n"
            . "  - name: drive\n"
            . "    type: command\n"
            . "    command: [/bin/echo, '{\"ok\":\"yes\"}']\n"
            . "  - name: veto\n"
            . "    type: command\n"
            . "    command: [/bin/false]\n"
            . "    when: {stage: drive, pointer: /ok, equals: 'no'}\n",
            'cmdwhen',
        ));

        $run = $this->commandEngine($registry)->run('cmdwhen');

        // /bin/false would have failed the run; the when-door turned it off
        // before proc_open was ever reached — which is the whole point of
        // gating commands with the same clause agents use.
        self::assertSame(WorkflowStatus::Completed, $run->status, 'the skipped leg never ran');
    }

    public function testThePermissionGateRefusesTheCommandAndNothingSpawns(): void
    {
        $registry = new WorkflowRegistry($this->tempDir . '/workflows');
        $registry->register($registry->fromYamlString(
            "name: cmdgate\n"
            . "description: an unroutable binary proves whether the refusal or the spawn ran\n"
            . "stages:\n"
            . "  - name: guarded\n"
            . "    type: command\n"
            . "    command: [unreal-wfcmd-binary-x, run]\n",
            'cmdgate',
        ));

        // Ungated, the child is attempted and the failure names the spawn.
        $ungated = $this->commandEngine($registry)->run('cmdgate');
        self::assertSame(WorkflowStatus::Failed, $ungated->status);
        self::assertStringContainsString(
            'could not start',
            (string) $ungated->stageResults[0]->error,
            'without a gate the command is genuinely attempted',
        );

        // With the launch's gate, Default mode will not Allow a non-read-only
        // command (it would ask, and a run has no prompter): the refusal names
        // the gate and the binary is never touched at all.
        $gated = $this->commandEngine(
            $registry,
            new PermissionGate(PermissionMode::Default),
        )->run('cmdgate');
        self::assertSame(WorkflowStatus::Failed, $gated->status);
        self::assertStringContainsString(
            'permission gate',
            (string) $gated->stageResults[0]->error,
            'the gate answers before the spawn — the binary stays unattempted',
        );
        self::assertStringNotContainsString(
            'could not start',
            (string) $gated->stageResults[0]->error,
            'the refusal replaced the spawn error, it did not follow it',
        );
    }

    public function testTheGateAllowsWhatTheSessionPolicyAllows(): void
    {
        $registry = new WorkflowRegistry($this->tempDir . '/workflows');
        $registry->register($registry->fromYamlString(
            "name: cmdpass\n"
            . "description: under bypass the same machinery must not block the run\n"
            . "stages:\n"
            . "  - name: shouted\n"
            . "    type: command\n"
            . "    command: [/bin/echo, ok]\n",
            'cmdpass',
        ));

        $run = $this->commandEngine(
            $registry,
            new PermissionGate(PermissionMode::BypassPermissions),
        )->run('cmdpass');

        self::assertSame(WorkflowStatus::Completed, $run->status, 'Allow reaches proc_open');
    }

    private function commandEngine(
        WorkflowRegistry $registry,
        ?PermissionGate $permissionGate = null,
    ): WorkflowEngine {
        $test = $this;
        $executor = new class ($test) implements ExecutorInterface {
            public function __construct(private readonly WorkflowCommandStageTest $owner)
            {
            }

            public function execute(SubAgent $subAgent, CompleteRequest $request): AgentResult
            {
                return $this->owner->capturePrompt($subAgent);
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

        return new WorkflowEngine(
            $registry,
            new AgentWorkerPool(1, $executor),
            permissionGate: $permissionGate,
        );
    }

    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = scandir($dir) ?: [];
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . '/' . $item;
            if (is_dir($path) && !is_link($path)) {
                $this->removeDirectory($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }
}
