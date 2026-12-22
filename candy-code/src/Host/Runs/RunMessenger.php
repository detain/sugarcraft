<?php

declare(strict_types=1);

namespace SugarCraft\Code\Host\Runs;

use SugarCraft\Code\Agents\Live\AgentInbox;
use SugarCraft\Code\Agents\Live\AgentLiveRegistry;
use SugarCraft\Code\Agents\Live\AgentLiveState;
use SugarCraft\Code\Agents\Live\BackgroundRunProjection;
use SugarCraft\Code\Background\BackgroundSupervisor;
use SugarCraft\Code\Background\WorkflowDaemonRuns;
use SugarCraft\Code\Host\WorkspaceContext;
use SugarCraft\Code\Support\ProcessTree;
use SugarCraft\Code\Workflows\WorkflowRunLease;
use SugarCraft\Code\Workflows\WorkflowStep;

/**
 * Finds the {@see RunAddress} of a run on screen: whose mailbox it reads and
 * whose key it verifies the user with.
 *
 *  - A run of this conversation's own turns reads the conversation's mailboxes
 *    and has this launch's key, which its process inherited.
 *  - A background `Task` reads its background session's, under the id its
 *    daemon gave the run, and has the key that session was started with
 *    ({@see BackgroundSupervisor::inboxKey()}). A `/bg` or `/fork` session is
 *    its own agent, `main`, there.
 *  - A workflow's step reads the workflow run's, under its step id, and has
 *    the key of the process that drives the run: a daemon's, or this launch's
 *    for a run in the foreground.
 *
 * A key this launch cannot derive makes the message the parent agent's
 * instead of the user's; it is never refused for that.
 */
final class RunMessenger
{
    private function __construct(
        private readonly ?BackgroundSupervisor $supervisor,
        private readonly ?WorkspaceContext $workspace,
        private readonly ?string $root,
    ) {
    }

    /** @param ?string $root where the mailboxes are; null is {@see AgentInbox::defaultRoot()} */
    public static function new(?BackgroundSupervisor $supervisor, ?WorkspaceContext $workspace = null, ?string $root = null): self
    {
        return new self($supervisor, $workspace, $root);
    }

    /**
     * Where a message to $state goes, a run $registry holds.
     *
     * @param ?string $sessionId the conversation $state was delegated by
     */
    public function addressOf(AgentLiveRegistry $registry, AgentLiveState $state, ?string $sessionId): RunAddress
    {
        if ($state->workflowRunId !== null) {
            return RunAddress::refused($state->isFinished() ? RunAddress::FINISHED : RunAddress::WORKFLOW);
        }
        $projection = BackgroundRunProjection::of($registry);
        if ($state->isFinished()) {
            return match (true) {
                $state->resumeId !== null && $state->resumeId !== '' => RunAddress::followUp($state->resumeId),
                $projection->isFork($state->id) => RunAddress::refused(RunAddress::FORK_OVER),
                $projection->isOwnAgent($state->id) => RunAddress::refused(RunAddress::SESSION_OVER),
                default => RunAddress::refused(RunAddress::FINISHED),
            };
        }
        if (!$state->isBackground()) {
            $inbox = $sessionId === null
                ? null
                : ($this->workspace?->agentInbox($sessionId, $this->root) ?? AgentInbox::forSession($sessionId, null, $this->root));

            return $inbox === null ? RunAddress::refused(RunAddress::NO_MAILBOX) : RunAddress::mailbox($inbox, $state->id, true, true);
        }

        $runId = $projection->runIdOf($state->id);
        if ($runId === '') {
            return RunAddress::refused(RunAddress::STARTING);
        }

        // A session that is its own agent reads messages, and nothing in it waits for a pause.
        return $this->box($state->id, $this->supervisor?->inboxKey($state->id), $runId, !$projection->isOwnAgent($state->id));
    }

    /** Where a message to $step of workflow run $runId goes, whose record is kept in $recordDirectory. */
    public function addressOfStep(string $recordDirectory, string $runId, WorkflowStep $step): RunAddress
    {
        $refusal = self::stepRefusal($step);
        if ($refusal !== null) {
            return RunAddress::refused($refusal);
        }

        return $this->box($runId, $this->stepKey($recordDirectory, $runId), $step->id, false);
    }

    /**
     * Why $step takes no message, one of {@see RunAddress}'s reasons, or null when it does.
     *
     * @return RunAddress::COMMAND|RunAddress::FINISHED|RunAddress::NO_MAILBOX|null
     */
    public static function stepRefusal(WorkflowStep $step): ?string
    {
        return match (true) {
            $step->kind === WorkflowStep::KIND_COMMAND => RunAddress::COMMAND,
            !$step->isRunning() => RunAddress::FINISHED,
            // The mailbox goes by the transcript's name, so a step without one reads none.
            $step->transcript === null => RunAddress::NO_MAILBOX,
            default => null,
        };
    }

    private function box(string $scope, ?string $key, string $agentId, bool $takesControls): RunAddress
    {
        $inbox = AgentInbox::forSession($scope, $key, $this->root);

        return $inbox === null
            ? RunAddress::refused(RunAddress::NO_MAILBOX)
            : RunAddress::mailbox($inbox, $agentId, $key !== null, $takesControls);
    }

    /** The key the process driving run $runId verifies the user with, or null when it is not one of this launch's. */
    private function stepKey(string $recordDirectory, string $runId): ?string
    {
        $daemon = $this->supervisor === null ? null : (new WorkflowDaemonRuns($this->supervisor))->liveFor($runId);
        if ($daemon !== null) {
            return $this->supervisor?->inboxKey($daemon->sessionId);
        }
        $holder = WorkflowRunLease::liveHolder($recordDirectory, $runId, true);
        $here = (int) getmypid();
        // A turn's child drives a `Workflow` call, and it has our key. Where the
        // system tells nothing about processes, a run no daemon drives is taken for ours.
        $ours = $holder === $here || !ProcessTree::available()
            || ($holder !== null && \in_array($holder, ProcessTree::descendants($here), true));

        return $ours ? AgentInbox::launchKey() : null;
    }
}
