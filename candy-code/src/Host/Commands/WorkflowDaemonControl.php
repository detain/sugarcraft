<?php

declare(strict_types=1);

namespace SugarCraft\Code\Host\Commands;

use React\Promise\PromiseInterface;
use SugarCraft\Code\App\BackgroundSessionSpawnedMsg;
use SugarCraft\Code\App\BackgroundSessionStoppedMsg;
use SugarCraft\Code\Backend\EngineBackend;
use SugarCraft\Code\Background\BackgroundSession;
use SugarCraft\Code\Background\BackgroundStopOutcome;
use SugarCraft\Code\Background\WorkflowDaemonRuns;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Tools\BuiltIn\WorkflowTool;
use SugarCraft\Code\Workflows\WorkflowBackgroundLaunch;
use SugarCraft\Code\Workflows\WorkflowEngine;
use SugarCraft\Code\Workflows\WorkflowRegistry;
use SugarCraft\Code\Workflows\WorkflowRunId;

/**
 * `/workflow pause|resume <runId>` for runs the session daemon executes.
 *
 * A background run has no fiber in this process, so the engine's own pause
 * cannot reach it: `pause` stops its daemon session instead (the daemon turns
 * the stop into a clean, resumable pause record), and `resume` of a plan run
 * hands it back to the daemon — when nothing in the plan can raise a
 * permission question, or the session bypasses them, the same rule the
 * `Workflow` tool's background path follows. Every other case answers null
 * and the command keeps its in-process behavior.
 */
final class WorkflowDaemonControl
{
    /** The pause of a live daemon run, or null when $runId is not one. */
    public static function pause(CommandContext $context, string $inputText, string $runId): ?CommandResult
    {
        $supervisor = $context->backgroundSupervisor;
        if ($supervisor === null || $runId === '') {
            return null;
        }
        $runs = new WorkflowDaemonRuns($supervisor);
        $run = $runs->liveFor($runId);
        if ($run === null) {
            return null;
        }

        $thunk = static function () use ($supervisor, $runs, $run): PromiseInterface {
            if ($supervisor->session($run->sessionId) !== null) {
                return BackgroundCommand::stopThunk($supervisor, $run->sessionId)();
            }
            try {
                $outcome = $runs->stop($run);
            } catch (\Throwable $e) {
                return \React\Promise\resolve(new BackgroundSessionStoppedMsg($run->sessionId, BackgroundStopOutcome::CouldNotStop, $run->name, $e->getMessage()));
            }

            return \React\Promise\resolve(new BackgroundSessionStoppedMsg($run->sessionId, $outcome, $run->name));
        };

        return CommandResult::reply($inputText, Lang::t('host.workflow.pause_background', ['id' => $runId, 'session' => $run->sessionId]))
            ->withEffect(CommandEffect::async($thunk, BackgroundCommand::stopRow(...), armsBackgroundPoll: true));
    }

    /**
     * The daemon resume of plan run $runId, a refusal when the daemon already
     * runs it, or null for the in-process resume (no daemon here, not a plan
     * run, no stored plan, or a plan that could ask).
     */
    public static function resume(CommandContext $context, string $inputText, string $runId, WorkflowRegistry $registry): ?CommandResult
    {
        $supervisor = $context->backgroundSupervisor;
        $backend = $context->runBackend;
        if ($supervisor === null || !$backend instanceof EngineBackend || !WorkflowRunId::isValid($runId)) {
            return null;
        }
        $recordDirectory = $context->workflowEngine instanceof WorkflowEngine
            ? $context->workflowEngine->runRecordDirectory()
            : $registry->workflowsPath() . '/' . WorkflowEngine::PAUSE_DIR;
        $planFile = rtrim($recordDirectory, '/') . '/' . $runId . '.plan';
        if (str_contains($runId, '/') || !is_file($planFile)) {
            return null;
        }

        $launch = new WorkflowBackgroundLaunch($supervisor, $context->root ?? '');
        $refusal = $launch->acceptResume($recordDirectory, $runId);
        if ($refusal !== null) {
            return CommandResult::errorReply($inputText, Lang::t('host.workflow.error', ['error' => $refusal]));
        }

        try {
            $stored = json_decode((string) file_get_contents($planFile), true, 512, JSON_THROW_ON_ERROR);
            $workflow = $registry->fromYamlString(is_array($stored) && is_string($stored['plan'] ?? null) ? $stored['plan'] : '', '(Workflow tool plan)');
        } catch (\Throwable) {
            return null;
        }
        if (WorkflowTool::backgroundEngine($backend, $context->root ?? '', $registry)->askFreeReason($workflow) !== null) {
            return null;
        }

        // The daemon resumes the record this engine keeps, so it is handed the
        // directory that record lives under.
        $arguments = $launch->arguments($runId, $workflow->name, $backend, \dirname($recordDirectory), $recordDirectory);
        $name = (string) $arguments['name'];
        $thunk = static function () use ($supervisor, $arguments, $name, $inputText): PromiseInterface {
            $command = trim($inputText);
            try {
                $spawned = $supervisor->spawnSessionAsync(...$arguments);
            } catch (\Throwable $e) {
                return \React\Promise\resolve(new BackgroundSessionSpawnedMsg($command, $name, null, $e->getMessage()));
            }

            return $spawned->then(
                static fn (BackgroundSession $session): BackgroundSessionSpawnedMsg => new BackgroundSessionSpawnedMsg($command, $name, $session->id),
                static fn (\Throwable $e): BackgroundSessionSpawnedMsg => new BackgroundSessionSpawnedMsg($command, $name, null, $e->getMessage()),
            );
        };

        return CommandResult::reply($inputText, Lang::t('host.workflow.resume_background', ['id' => $runId]))
            ->withEffect(CommandEffect::async($thunk, BackgroundCommand::spawnRow(...), armsBackgroundPoll: true));
    }
}
