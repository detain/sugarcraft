<?php

declare(strict_types=1);

namespace SugarCraft\Code\Host\Runs;

use SugarCraft\Code\Agents\Live\AgentInbox;
use SugarCraft\Code\Agents\Live\AgentLiveRegistry;
use SugarCraft\Code\Agents\Live\AgentLiveState;
use SugarCraft\Code\Agents\Live\AgentMessage;
use SugarCraft\Code\Agents\Live\BackgroundRunProjection;
use SugarCraft\Code\Background\BackgroundSupervisor;
use SugarCraft\Code\Background\WorkflowDaemonRuns;
use SugarCraft\Code\Host\WorkspaceContext;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Workflows\ResumableRuns;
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
     * @param (\Closure(): bool)|null $over whether the run is over, asked when $registry does not hold it
     */
    public function addressOf(AgentLiveRegistry $registry, AgentLiveState $state, ?string $sessionId, ?\Closure $over = null): RunAddress
    {
        $refusal = self::refusal($registry, $state, $sessionId);
        if ($refusal !== null) {
            return RunAddress::refused($refusal);
        }
        if ($state->isFinished()) {
            return RunAddress::followUp((string) $state->resumeId);
        }
        $projection = BackgroundRunProjection::of($registry);
        $live = \WeakReference::create($registry);
        $end = static fn (): RunEnd => ($live->get()?->get($state->id)?->isFinished() ?? ($over === null || $over())) ? RunEnd::Over : RunEnd::Going;
        $follow = static fn (AgentInbox $inbox, string $mailbox): \Closure => SentMessages::of($registry)
            ->follow($inbox, $mailbox, $state->id, $state->name, (string) $sessionId, $state->transcriptLog, $end);
        if (!$state->isBackground()) {
            $inbox = $this->workspace?->agentInbox((string) $sessionId, $this->root) ?? AgentInbox::forSession((string) $sessionId, null, $this->root);

            return $inbox === null ? RunAddress::refused(RunAddress::NO_MAILBOX) : RunAddress::mailbox($inbox, $state->id, true, true, $follow($inbox, $state->id));
        }

        $runId = $projection->runIdOf($state->id);

        // A session that is its own agent reads messages, and nothing in it waits for a pause.
        return $this->box($state->id, $this->supervisor?->inboxKey($state->id), $runId, !$projection->isOwnAgent($state->id), $follow);
    }

    /**
     * What a message to $state would come to, for whoever says so before it is
     * written. From memory alone: no mailbox and no transcript is looked at.
     */
    public function outlook(AgentLiveRegistry $registry, AgentLiveState $state, ?string $sessionId): RunOutlook
    {
        $refusal = self::refusal($registry, $state, $sessionId);

        return match (true) {
            $refusal !== null => RunOutlook::refused((string) RunAddress::refused($refusal)->reason()),
            $state->isFinished() => RunOutlook::continues(),
            default => RunOutlook::read(!$state->isBackground() || $this->supervisor?->inboxKey($state->id) !== null),
        };
    }

    /**
     * Why $state takes no message, or null when it does.
     *
     * @return RunAddress::WORKFLOW|RunAddress::FINISHED|RunAddress::FORK_OVER|RunAddress::SESSION_OVER|RunAddress::NO_MAILBOX|RunAddress::STARTING|null
     */
    private static function refusal(AgentLiveRegistry $registry, AgentLiveState $state, ?string $sessionId): ?string
    {
        if ($state->isWorkflow()) {
            return $state->isFinished() ? RunAddress::FINISHED : RunAddress::WORKFLOW;
        }
        $projection = BackgroundRunProjection::of($registry);
        if ($state->isFinished()) {
            return match (true) {
                $state->resumeId !== null && $state->resumeId !== '' => null,
                $projection->isFork($state->id) => RunAddress::FORK_OVER,
                $projection->isOwnAgent($state->id) => RunAddress::SESSION_OVER,
                default => RunAddress::FINISHED,
            };
        }

        return match (true) {
            !$state->isBackground() => $sessionId === null ? RunAddress::NO_MAILBOX : null,
            $projection->runIdOf($state->id) === '' => RunAddress::STARTING,
            default => null,
        };
    }

    /**
     * Where a message to $step of workflow run $runId goes, whose record is kept in $recordDirectory.
     *
     * @param (\Closure(AgentInbox, string): (\Closure(AgentMessage): void))|null $follow what follows a message to that mailbox ({@see SentMessages::follow()})
     */
    public function addressOfStep(string $recordDirectory, string $runId, WorkflowStep $step, ?\Closure $follow = null): RunAddress
    {
        $refusal = self::stepRefusal($step);
        if ($refusal !== null) {
            return RunAddress::refused($refusal);
        }

        return $this->box($runId, $this->stepKey($recordDirectory, $runId), $step->id, false, $follow);
    }

    /** Whose word a message to a step of run $runId counts as: the user's only where the process driving the run can verify that. */
    public function stepSender(string $recordDirectory, string $runId): string
    {
        return $this->stepKey($recordDirectory, $runId) === null ? AgentMessage::FROM_PARENT : AgentMessage::FROM_USER;
    }

    /**
     * What a message to $step would come to, for whoever says so before it is
     * written. It looks at who drives the run, which is a file read, so it is
     * not for a frame.
     */
    public function outlookOfStep(string $recordDirectory, string $runId, WorkflowStep $step): RunOutlook
    {
        $refusal = self::stepRefusal($step);

        return match (true) {
            // Resumed, the run does the step's work over and reads what waits
            // for it, but only a message of this launch is known to be the user's then.
            // A run that was refused before it started leaves no record to resume.
            $refusal === RunAddress::FINISHED && \in_array($step->status, [WorkflowStep::INTERRUPTED, 'stopped'], true)
                && ResumableRuns::isUnfinished($recordDirectory, $runId) => RunOutlook::refused(Lang::t('host.runs.step_stopped')),
            $refusal !== null => RunOutlook::refused((string) RunAddress::refused($refusal)->reason()),
            default => RunOutlook::read($this->stepKey($recordDirectory, $runId) !== null),
        };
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

    /** @param (\Closure(AgentInbox, string): (\Closure(AgentMessage): void))|null $follow */
    private function box(string $scope, ?string $key, string $agentId, bool $takesControls, ?\Closure $follow): RunAddress
    {
        $inbox = AgentInbox::forSession($scope, $key, $this->root);

        return $inbox === null
            ? RunAddress::refused(RunAddress::NO_MAILBOX)
            : RunAddress::mailbox($inbox, $agentId, $key !== null, $takesControls, $follow === null ? null : $follow($inbox, $agentId));
    }

    /** The key the process driving run $runId verifies the user with, or null when it is not one of this launch's. */
    private function stepKey(string $recordDirectory, string $runId): ?string
    {
        $daemon = $this->supervisor === null ? null : (new WorkflowDaemonRuns($this->supervisor))->liveFor($runId);
        if ($daemon !== null) {
            return $this->supervisor?->inboxKey($daemon->sessionId);
        }
        // The holder of the run's lease says which key it has: ours, when it is this
        // process or one forked from it. A run nobody holds, or whose holder does not
        // say, may be another launch's.
        $key = AgentInbox::launchKey();

        return WorkflowRunLease::holderKeyId($recordDirectory, $runId) === AgentInbox::keyId($key) ? $key : null;
    }
}
