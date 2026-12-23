<?php

declare(strict_types=1);

namespace SugarCraft\Code\Host\Commands;

use React\Promise\PromiseInterface;
use SugarCraft\Code\App\BackgroundSessionSpawnedMsg;
use SugarCraft\Code\App\BackgroundSessionStoppedMsg;
use SugarCraft\Code\Agents\Live\WorkflowRunProjection;
use SugarCraft\Code\Backend\EngineBackend;
use SugarCraft\Code\Background\BackgroundSession;
use SugarCraft\Code\Background\BackgroundStopOutcome;
use SugarCraft\Code\Background\BackgroundSupervisor;
use SugarCraft\Code\Background\WorkflowDaemonRuns;
use SugarCraft\Code\Cli\Bootstrap;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Tools\BuiltIn\WorkflowTool;
use SugarCraft\Code\Tools\ToolLimits;
use SugarCraft\Code\Workflows\WorkflowBackgroundLaunch;
use SugarCraft\Code\Workflows\WorkflowEngine;
use SugarCraft\Code\Workflows\WorkflowLoadException;
use SugarCraft\Code\Workflows\WorkflowNotRunningException;
use SugarCraft\Code\Workflows\WorkflowRegistry;
use SugarCraft\Code\Workflows\WorkflowResumeRequest;
use SugarCraft\Code\Workflows\WorkflowRunId;

/**
 * `/workflow run|pause|resume` for runs the session daemon executes.
 *
 * `run` claims a plan run of the saved YAML workflow, exactly as the `Workflow`
 * tool does for a plan of the model's, and hands it to the daemon: the turn is
 * free at once and the run outlives this process.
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
        $stop = $context->backgroundSupervisor === null ? null : self::stopOf($context->backgroundSupervisor, $runId);

        return $stop === null ? null : CommandResult::reply($inputText, $stop['says'])
            ->withEffect(CommandEffect::async($stop['thunk'], BackgroundCommand::stopRow(...), armsBackgroundPoll: true));
    }

    /**
     * What stops the daemon that drives run $runId, whichever launch started
     * it, and what the user is told meanwhile; null when no daemon does.
     *
     * @return array{thunk: \Closure(): PromiseInterface<BackgroundSessionStoppedMsg>, says: string}|null
     */
    public static function stopOf(BackgroundSupervisor $supervisor, string $runId): ?array
    {
        $runs = new WorkflowDaemonRuns($supervisor);
        $run = $runId === '' ? null : $runs->liveFor($runId);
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

        return ['thunk' => $thunk, 'says' => Lang::t('host.workflow.pause_background', ['id' => $runId, 'session' => $run->sessionId])];
    }

    /**
     * The daemon resume of plan run $runId, a refusal when the daemon already
     * runs it, or null for the in-process resume (no daemon here, not a plan
     * run, no stored plan). A string is why a plan the daemon could take goes
     * on in this process, for the user.
     */
    public static function resume(CommandContext $context, string $inputText, string $runId, WorkflowRegistry $registry): CommandResult|string|null
    {
        $supervisor = $context->backgroundSupervisor;
        $backend = $context->runBackend;
        if ($supervisor === null || !$backend instanceof EngineBackend || !WorkflowRunId::isValid($runId)) {
            return null;
        }
        $planEngine = WorkflowTool::backgroundEngine($backend, $context->root ?? '', $registry);
        // The one whose runs are meant.
        $runs = $context->workflowEngine instanceof WorkflowEngine ? $context->workflowEngine : $planEngine;
        $recordDirectory = $runs->runRecordDirectory();
        if (str_contains($runId, '/') || !is_file(rtrim($recordDirectory, '/') . '/' . $runId . '.plan')) {
            return null;
        }

        if (self::isLimited($context)) {
            return Lang::t('host.workflow.here_limited');
        }

        $launch = new WorkflowBackgroundLaunch($supervisor, $context->root ?? '');
        $refusal = $launch->acceptResume($recordDirectory, $runId);
        if ($refusal !== null) {
            return CommandResult::errorReply($inputText, Lang::t('host.workflow.error', ['error' => $refusal]));
        }

        try {
            // A saved workflow goes on with its file as it is now, which the
            // daemon has to be handed: it knows the stored plan only.
            try {
                ['plan' => $plan, 'workflow' => $workflow, 'saved' => $saved, 'edited' => $edited] = $runs->planToResume($runId);
            } catch (WorkflowNotRunningException | WorkflowLoadException $e) {
                return CommandResult::errorReply($inputText, Lang::t('host.workflow.error', ['error' => $e->getMessage()]));
            }
            $why = $planEngine->askFreeReason($workflow, $supervisor->spawnPermissionMode());
            if ($why !== null) {
                return $why;
            }
            $token = $saved === null ? null : WorkflowResumeRequest::write($recordDirectory, $runId, $plan, null, $saved);
        } catch (\Throwable) {
            // The resume in this process meets the same trouble and words it.
            return null;
        }

        // Asked for again before the effect below has run, it is on its way.
        $held = new \stdClass();
        $supervisor->expectTag(WorkflowRunProjection::RUN_TAG_PREFIX . $runId, $held);

        // The daemon resumes the record this engine keeps, so it is handed the
        // directory that record lives under.
        return CommandResult::reply($inputText, Lang::t('host.workflow.resume_background', ['id' => $runId]) . ($edited ? ' ' . Lang::t('host.workflow.resume_edited', ['name' => (string) $saved]) : ''))
            ->withEffect(self::spawn($supervisor, $inputText, $launch->arguments($runId, $workflow->name, self::inConversation($backend, $context), \dirname($recordDirectory), $recordDirectory, resumeToken: $token), $held));
    }

    /**
     * Saved workflow $name claimed as a plan run and handed to the daemon, or
     * null when it has to run in this process: no daemon here, or the
     * `workflow.background` setting off. A string is why else it has to, for
     * the user: a PHP workflow (there is no text to store, and resuming would
     * have nothing to read), or a plan that could ask a permission question.
     *
     * @param array<string, mixed> $runContext
     * @param string $warnings the lint warnings to show under the answer, '' for none
     */
    public static function run(CommandContext $context, string $inputText, string $name, array $runContext, WorkflowRegistry $registry, string $warnings = ''): CommandResult|string|null
    {
        $supervisor = $context->backgroundSupervisor;
        $backend = $context->runBackend;
        if ($supervisor === null || !$backend instanceof EngineBackend || !self::wantsBackground()) {
            return null;
        }
        if (self::isLimited($context)) {
            return Lang::t('host.workflow.here_limited');
        }
        try {
            if ($registry->loadsPhp($name)) {
                return Lang::t('host.workflow.here_php');
            }
            $found = $registry->yamlDefinition($name);
            if ($found === null) {
                return null;
            }
            $workflow = $registry->fromYamlString($found['text'], $found['path']);
            $engine = WorkflowTool::backgroundEngine($backend, $context->root ?? '', $registry);
            $why = $engine->askFreeReason($workflow, $supervisor->spawnPermissionMode());
            if ($why !== null) {
                return $why;
            }
            $engine->setSession($context->sessionId);
            $runId = $engine->claimPlanRun($found['text'], $runContext, $name, byUser: true);
        } catch (\Throwable) {
            // The run in this process meets the same trouble and words it.
            return null;
        }
        $recordDirectory = $engine->runRecordDirectory();
        $arguments = (new WorkflowBackgroundLaunch($supervisor, $context->root ?? ''))
            ->arguments($runId, $workflow->name, self::inConversation($backend, $context), $registry->workflowsPath(), $recordDirectory);
        $answer = Lang::t('host.workflow.run_background', ['name' => $name, 'id' => $runId]);

        return CommandResult::reply($inputText, $warnings === '' ? $answer : $answer . "\n\n" . rtrim($warnings))
            ->withEffect(self::spawn($supervisor, $inputText, $arguments));
    }

    /**
     * $backend as the engine of the conversation the command was typed in. A
     * command's own has none, and a run that names no conversation is in no
     * list of runs and answers to none.
     */
    private static function inConversation(EngineBackend $backend, CommandContext $context): EngineBackend
    {
        return $backend->sessionId() === null ? $backend->withSessionId($context->sessionId) : $backend;
    }

    /** Whether a chat channel limits the session's tools, which the daemon would not be held to. */
    private static function isLimited(CommandContext $context): bool
    {
        return $context->permissionGate?->channelScope() !== null;
    }

    /** The `workflow.background` setting; on when it is unset, as for the `Workflow` tool. */
    private static function wantsBackground(): bool
    {
        try {
            return ToolLimits::fromConfig(Bootstrap::readUserConfig())->bool(ToolLimits::WORKFLOW_BACKGROUND_DEFAULT_KEY) ?? true;
        } catch (\Throwable) {
            return true;
        }
    }

    /** @param array<string, mixed> $arguments {@see WorkflowBackgroundLaunch::arguments()} */
    private static function spawn(BackgroundSupervisor $supervisor, string $inputText, array $arguments, ?object $held = null): CommandEffect
    {
        $name = (string) $arguments['name'];
        $thunk = static function () use ($supervisor, $arguments, $name, $inputText, $held): PromiseInterface {
            // It was only kept, so that what waits for this ends with it ({@see BackgroundSupervisor::expectTag()}).
            unset($held);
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

        return CommandEffect::async($thunk, BackgroundCommand::spawnRow(...), armsBackgroundPoll: true);
    }
}
