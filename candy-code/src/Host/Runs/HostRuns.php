<?php

declare(strict_types=1);

namespace SugarCraft\Code\Host\Runs;

use SugarCraft\Code\Agents\Live\AgentInbox;
use SugarCraft\Code\Agents\Live\AgentLiveRegistry;
use SugarCraft\Code\Agents\Live\AgentLiveState;
use SugarCraft\Code\Agents\Live\AgentMessage;
use SugarCraft\Code\Agents\Live\AgentRunCards;
use SugarCraft\Code\Agents\Live\BackgroundRunProjection;
use SugarCraft\Code\Agents\Live\UnkeptRuns;
use SugarCraft\Code\Agents\Live\SubAgentTranscriptLog;
use SugarCraft\Code\Agents\Live\WorkflowRunProjection;
use SugarCraft\Code\Events\SubAgentActivity;
use SugarCraft\Code\Host\SessionHost;
use SugarCraft\Code\Host\WorkspaceContext;
use SugarCraft\Code\Workflows\ResumableRuns;
use SugarCraft\Code\Workflows\StepLabel;
use SugarCraft\Code\Workflows\WorkflowEngine;
use SugarCraft\Code\Workflows\WorkflowProgressJournal;
use SugarCraft\Code\Workflows\WorkflowRunCatalog;
use SugarCraft\Code\Workflows\WorkflowRunId;
use SugarCraft\Code\Workflows\WorkflowStep;
use SugarCraft\Code\Workflows\WorkflowStepFeed;

/**
 * The runs of a server's sessions that its turns do not report: background
 * agents, `/bg` and `/fork` sessions, workflow runs, and the steps of a
 * workflow. The terminal shows the same ones from the same projections, and
 * {@see RunMessenger} decides for both what takes a message.
 *
 * OWN SESSION ONLY. Everything here is asked for by session, and a run is
 * answered only to the session that started it. A run that does not say which
 * session that was belongs to none.
 *
 * STEPS ARE FOLLOWED ONCE ASKED FOR. {@see steps()} opens a run's journal and
 * keeps it open: each {@see poll()} then reports the steps that changed since,
 * through the closure the host gave. Only a poll moves what counts as reported:
 * what one client reads in between is still news to the others. A run is
 * followed until its end was reported; of those that are over, the
 * {@see MAX_FOLLOWED} asked for last stay, since a run can be resumed.
 *
 * DELIBERATELY MUTABLE, like the registry it feeds: the live record of one host.
 */
final class HostRuns
{
    /** What a row is: its `kind`. */
    public const KIND_AGENT = 'agent';
    public const KIND_WORKFLOW = 'workflow';
    public const KIND_SESSION = 'session';
    public const KINDS = [self::KIND_AGENT, self::KIND_WORKFLOW, self::KIND_SESSION];

    /** Runs followed at the same time, but for those that still run: each of them has an end to report. */
    public const MAX_FOLLOWED = 8;

    /** Steps in one page, and in one progress event. */
    public const STEPS_PER_PAGE = 200;

    /** Lost messages kept for conversations that are not open. */
    private const MAX_UNTOLD = 50;

    /** Characters of a step's or a stage's error a client gets. */
    private const MAX_ERROR = 2_000;

    /** What the journal calls a stage that works. */
    private const STAGE_STARTED = 'started';

    /** A run nobody drives any more that never said how it ended. */
    private const INTERRUPTED = 'interrupted';

    /** @var array<string, array{feed: WorkflowStepFeed, session: string, revision: int, run: array<string, mixed>}> by run id, with what was reported last; the one asked for last at the end */
    private array $followed = [];

    private int $rowsBuilt = 0;

    /** @var list<LostMessage> found while the conversation they were sent from was not open */
    private array $untold = [];

    /**
     * @param \Closure(string, array<string, mixed>): bool $emit
     * @param \Closure(string): ?SessionHost $host
     */
    private function __construct(
        private readonly WorkspaceContext $workspace,
        private readonly AgentLiveRegistry $registry,
        private readonly \Closure $emit,
        private readonly \Closure $host,
    ) {
    }

    /**
     * @param \Closure(string, array<string, mixed>): bool $emit given a session and what changed of one of its
     *        workflow runs; answers false when that session is not open any more
     * @param \Closure(string): ?SessionHost $host the open session of that id
     */
    public static function new(WorkspaceContext $workspace, \Closure $emit, \Closure $host): self
    {
        $registry = $workspace->service(AgentLiveRegistry::class);

        return new self($workspace, $registry instanceof AgentLiveRegistry ? $registry : AgentLiveRegistry::new(), $emit, $host);
    }

    /**
     * One background poll: fold what the runs wrote, and report the steps that
     * changed. A run that wrote nothing costs a look at its journal's size and,
     * while it works, at its lease; one that did, the rows of the steps it wrote about.
     */
    public function poll(): void
    {
        $this->sync();
        $this->tellOfLostMessages();
        foreach ($this->followed as $runId => $followed) {
            $runId = (string) $runId;
            $feed = $followed['feed'];
            $feed->poll();
            $moved = $feed->revision() !== $followed['revision'];
            if (!$moved && ($feed->ended() !== '' || self::status($runId, $feed) === $followed['run']['status'])) {
                continue;
            }
            $run = $this->runRow($runId, $feed);
            $changed = $this->stepRows($feed->takeChanged());
            $this->followed[$runId]['revision'] = $feed->revision();
            if ($changed === [] && $run === $followed['run']) {
                continue;
            }
            $this->followed[$runId]['run'] = $run;
            foreach ($changed === [] ? [[]] : array_chunk($changed, self::STEPS_PER_PAGE) as $chunk) {
                if (!($this->emit)($followed['session'], ['runId' => $runId, 'run' => $run, 'steps' => $chunk])) {
                    unset($this->followed[$runId]);
                    break;
                }
            }
        }
    }

    /**
     * Session $sessionId's background agents, `/bg` and `/fork` sessions and
     * workflow runs, by id, each shaped like the beat of a delegated run with
     * {@see describe()}'s fields added.
     *
     * @return array<string, array<string, mixed>>
     */
    public function rows(string $sessionId): array
    {
        if ($sessionId === '') {
            return [];
        }
        $this->sync();
        $rows = [];
        foreach ($this->registry->forSession($sessionId) as $state) {
            $rows[$state->id] = $this->describe($sessionId, $this->row($state));
        }

        return $rows;
    }

    /**
     * $row, a run of session $sessionId, with what a client asks before it
     * offers anything: what kind of run it is, whether a message to it would be
     * read and as whose, and if not, why ({@see RunAddress}'s reasons), and
     * which control verbs it takes now.
     *
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    public function describe(string $sessionId, array $row): array
    {
        $address = $this->address($sessionId, $row);

        return [
            ...$row,
            'kind' => match (true) {
                ($row['workflowRunId'] ?? null) !== null => self::KIND_WORKFLOW,
                BackgroundRunProjection::of($this->registry)->isOwnAgent((string) ($row['id'] ?? '')) => self::KIND_SESSION,
                default => self::KIND_AGENT,
            },
            'acceptsMessages' => $address->accepts(),
            'refusal' => $address->refusal,
            'messagesAs' => $address->sender(),
            'controls' => $this->controls($sessionId, $row, $address),
        ];
    }

    /**
     * The control verbs $row takes as it stands; `resume` continues a finished one.
     *
     * @param array<string, mixed> $row
     *
     * @return list<string>
     */
    private function controls(string $sessionId, array $row, RunAddress $address): array
    {
        if ($address->resumeId !== null) {
            return ['resume'];
        }
        if (($row['op'] ?? null) === SubAgentActivity::OP_FINISHED) {
            return [];
        }
        $background = $this->isBackground($sessionId, (string) ($row['id'] ?? ''));

        return [
            // A background run is stopped as a session, whatever reads its mailbox.
            ...($background || $address->takesControls ? ['cancel'] : []),
            ...($address->takesControls ? ['pause', 'resume'] : []),
            // A nested run's call belongs to the run that made it.
            ...(!$background && $address->takesControls && ($row['parentAgentId'] ?? '') === '' ? [AgentInbox::BACKGROUND_VERB] : []),
        ];
    }

    /** Whose word a message to a step of run $runId counts as. */
    public function stepSender(string $runId): string
    {
        $directory = $this->recordDirectory();

        return $directory === null ? AgentMessage::FROM_PARENT : $this->messenger()->stepSender($directory, $runId);
    }

    /**
     * Where a message to $row goes, a run of session $sessionId.
     *
     * @param array<string, mixed> $row
     */
    public function address(string $sessionId, array $row): RunAddress
    {
        $id = (string) ($row['id'] ?? '');
        $state = $this->registry->get($id);
        if ($state === null || $state->parentSessionId !== $sessionId) {
            // A run its own turn reported.
            $beat = SubAgentActivity::fromArray(['name' => $id, 'task' => '', 'seq' => 1, 'tail' => '', ...array_filter($row, static fn (mixed $value): bool => $value !== null)]);
            if ($beat === null) {
                return RunAddress::refused(RunAddress::FINISHED);
            }
            $state = AgentLiveState::fromActivity($beat, 0.0);
        }

        return $this->messenger()->addressOf($this->registry, $state, $sessionId, function () use ($sessionId, $id): bool {
            // A run of a turn is over with it at the latest: whoever killed the run did not settle its card.
            return ($this->host)($sessionId)?->isBusy() !== true
                || (AgentRunCards::card($sessionId, $id)['status'] ?? AgentRunCards::STATUS_RUNNING) !== AgentRunCards::STATUS_RUNNING;
        });
    }

    /** Say in each conversation which of the messages sent from it nobody read. */
    private function tellOfLostMessages(): void
    {
        $untold = [];
        foreach ([...$this->untold, ...SentMessages::of($this->registry)->settle()] as $lost) {
            $host = ($this->host)($lost->sessionId);
            if ($host === null) {
                $untold[] = $lost;
            } else {
                $host->appendNotice($lost->notice());
            }
        }
        $this->untold = \array_slice($untold, -self::MAX_UNTOLD);
    }

    /** Whether run $id of session $sessionId is a background session, which is stopped as one. */
    public function isBackground(string $sessionId, string $id): bool
    {
        $state = $this->registry->get($id);

        return $state !== null && $state->parentSessionId === $sessionId && $state->isBackground();
    }

    /**
     * The steps of workflow run $runId, up to date and followed from now on;
     * null when session $sessionId started no such run.
     */
    public function steps(string $sessionId, string $runId): ?WorkflowStepFeed
    {
        $directory = $this->recordDirectory();
        if ($directory === null || !$this->owns($sessionId, $runId)) {
            return null;
        }
        $followed = $this->followed[$runId] ?? null;
        if ($followed !== null && $followed['session'] === $sessionId) {
            // What this reads is reported by the next poll all the same.
            $followed['feed']->drain();
            unset($this->followed[$runId]);
            $this->followed[$runId] = $followed;

            return $followed['feed'];
        }
        $feed = WorkflowStepFeed::forRun($directory, $runId)->drain();
        // What is reported from here on is what changes after this answer.
        $feed->takeChanged();
        $this->followed[$runId] = [
            'feed' => $feed,
            'session' => $sessionId,
            'revision' => $feed->revision(),
            'run' => $this->runRow($runId, $feed),
        ];
        $this->forgetOne($runId);

        return $feed;
    }

    /** Make room for run $newest: the one that is over, and was asked for longest ago, is followed no more. */
    private function forgetOne(string $newest): void
    {
        if (\count($this->followed) <= self::MAX_FOLLOWED) {
            return;
        }
        foreach ($this->followed as $runId => $followed) {
            if ((string) $runId !== $newest && $followed['run']['status'] !== WorkflowStep::RUNNING) {
                unset($this->followed[$runId]);

                return;
            }
        }
    }

    /** How the workflow runs of session $sessionId stand. */
    public function workflows(string $sessionId): SessionWorkflows
    {
        return new SessionWorkflows($this, $sessionId, $this->workspace->backgroundSupervisor, $this->workspace->workflowEngine);
    }

    /** Whether session $sessionId started workflow run $runId. */
    public function owns(string $sessionId, string $runId): bool
    {
        $directory = $this->recordDirectory();

        return $directory !== null && $sessionId !== '' && WorkflowRunId::isRun($runId) && $this->ownsRun($sessionId, $directory, $runId);
    }

    /** Where a message to $step of session $sessionId's run $runId goes, whose steps are $feed's. */
    public function stepAddress(string $sessionId, string $runId, WorkflowStepFeed $feed, WorkflowStep $step): RunAddress
    {
        return $this->recordDirectory() === null
            ? RunAddress::refused(RunAddress::NO_MAILBOX)
            : self::addressOfStep($this->messenger(), $this->registry, $sessionId, $feed, $step);
    }

    /**
     * Where a message to $step goes, a step of the run $feed follows, sent
     * from session $sessionId; one nobody reads is reported through $registry.
     */
    public static function addressOfStep(RunMessenger $messenger, AgentLiveRegistry $registry, string $sessionId, WorkflowStepFeed $feed, WorkflowStep $step): RunAddress
    {
        $runId = self::runIdOf($feed);
        $end = static fn (): RunEnd => match (self::status($runId, $feed->drain())) {
            // A step that has done its work reads nothing more, however long the run goes on.
            WorkflowStep::RUNNING => $feed->step($step->id)?->status === WorkflowStep::COMPLETED ? RunEnd::Over : RunEnd::Going,
            WorkflowStep::COMPLETED => RunEnd::Over,
            // Also while another process has it: the step then reads what waits for it.
            default => $feed->ended() === '' || ResumableRuns::isUnfinished(\dirname($feed->path()), $runId) ? RunEnd::Resumable : RunEnd::Over,
        };

        return $messenger->addressOfStep(
            \dirname($feed->path()),
            $runId,
            $step,
            static fn (AgentInbox $inbox, string $mailbox): \Closure => SentMessages::of($registry)
                ->follow($inbox, $mailbox, $step->id, $step->name, $sessionId, self::transcriptOf($step), $end),
        );
    }

    /** The run whose journal $feed reads. */
    public static function runIdOf(WorkflowStepFeed $feed): string
    {
        return basename($feed->path(), WorkflowProgressJournal::SUFFIX);
    }

    /** The transcript of $step when it keeps one, checked to be one before anyone opens it. */
    public static function transcriptOf(WorkflowStep $step): ?string
    {
        return $step->transcript !== null && SubAgentTranscriptLog::isLogPath($step->transcript) ? $step->transcript : null;
    }

    /**
     * Run $runId as a client sees it.
     *
     * @return array{runId: string, name: string, status: string, stages: list<array{name: string, status: string, round: int, error: ?string, optional?: true}>, optionalFailed?: int}
     */
    public function runRow(string $runId, WorkflowStepFeed $feed): array
    {
        $states = $feed->stageStates();
        $status = self::status($runId, $feed);

        return [
            'runId' => $runId,
            'name' => TranscriptPage::scrub($feed->name()),
            'status' => $status,
            'stages' => array_map(static fn (string $stage): array => [
                'name' => TranscriptPage::scrub($stage),
                'status' => match ($states[$stage]['status'] ?? null) {
                    null => 'pending',
                    // Its run ended before it could say how it did.
                    self::STAGE_STARTED => $status === WorkflowStep::RUNNING ? self::STAGE_STARTED : self::INTERRUPTED,
                    default => $states[$stage]['status'],
                },
                'round' => max(1, $states[$stage]['round'] ?? 1),
                'error' => self::error($states[$stage]['error'] ?? null),
            ] + (($states[$stage]['optional'] ?? false) ? ['optional' => true] : []), $feed->stages()),
        ] + ($feed->progress()->optionalFailed > 0 ? ['optionalFailed' => $feed->progress()->optionalFailed] : []);
    }

    /** How run $runId ended, or whether anybody still drives it. */
    private static function status(string $runId, WorkflowStepFeed $feed): string
    {
        return match (true) {
            $feed->ended() !== '' => $feed->ended(),
            WorkflowEngine::isDriven(\dirname($feed->path()), $runId, $feed->name()) => WorkflowStep::RUNNING,
            // A process that was told to stop may leave its word in the run's record only.
            default => WorkflowEngine::leftAs(\dirname($feed->path()), $runId, $feed->name())->value ?? self::INTERRUPTED,
        };
    }

    /** Step rows made so far, for a client or to report a change. */
    public function rowsBuilt(): int
    {
        return $this->rowsBuilt;
    }

    /**
     * $steps as a client sees them.
     *
     * @param list<WorkflowStep> $steps
     * @return list<array<string, mixed>>
     */
    public function stepRows(array $steps): array
    {
        $this->rowsBuilt += \count($steps);
        $rows = [];
        foreach ($steps as $step) {
            $refusal = RunMessenger::stepRefusal($step);
            $rows[] = [
                'stepId' => $step->id,
                'kind' => $step->kind,
                'stage' => TranscriptPage::scrub($step->label->stage),
                'topStage' => TranscriptPage::scrub($step->topStage),
                'topRound' => $step->topRound,
                'item' => TranscriptPage::scrub($step->label->item),
                'step' => TranscriptPage::scrub($step->label->step),
                'role' => TranscriptPage::scrub($step->label->role),
                'label' => TranscriptPage::scrub(self::label($step->label)),
                'round' => $step->label->round,
                'attempt' => $step->attempt,
                'agent' => TranscriptPage::scrub($step->name),
                'model' => TranscriptPage::scrub($step->model),
                'status' => $step->status,
                'tokens' => $step->tokens,
                'cost' => $step->costUsd,
                'startedAt' => self::millis($step->startedAt),
                'endedAt' => self::millis($step->settledAt),
                'error' => self::error($step->error),
                'hasTranscript' => self::transcriptOf($step) !== null,
                'acceptsMessages' => $refusal === null,
                'refusal' => $refusal,
            ] + ($step->optional ? ['optional' => true] : []);
        }

        return $rows;
    }

    private function sync(): void
    {
        $supervisor = $this->workspace->backgroundSupervisor;
        // A run names the session that started it, so no session is guessed for one that does not.
        $unkept = $this->workspace->agentManager?->unkeptRuns();
        BackgroundRunProjection::of($this->registry)->sync($this->registry, $supervisor, [], null, unkept: $unkept);
        WorkflowRunProjection::of($this->registry)->sync($this->registry, $supervisor);
        $unkept?->lookAtLanes($supervisor);
        $unkept?->drop(UnkeptRuns::VIEW_SECONDS);
    }

    /** Whether $sessionId started run $runId, by the run's own files or by the row of the process running it. */
    private function ownsRun(string $sessionId, string $directory, string $runId): bool
    {
        if (WorkflowRunCatalog::in($directory)->run($runId)->session === $sessionId) {
            return true;
        }
        foreach ($this->registry->forSession($sessionId) as $state) {
            if ($state->workflowRunId === $runId) {
                return true;
            }
        }

        return false;
    }

    private function messenger(): RunMessenger
    {
        return RunMessenger::new($this->workspace->backgroundSupervisor, $this->workspace);
    }

    private function recordDirectory(): ?string
    {
        $engine = $this->workspace->workflowEngine;

        return $engine instanceof WorkflowEngine ? $engine->runRecordDirectory() : null;
    }

    /** @return array<string, mixed> in the shape of {@see SubAgentActivity::toArray()} */
    private function row(AgentLiveState $state): array
    {
        $running = array_map(static fn (\SugarCraft\Code\Agents\Live\ActivityItem $item): array => [
            'id' => $item->callId,
            'label' => trim($item->tool . ' ' . $item->summary),
            'state' => SubAgentActivity::CALL_RUNNING,
        ], array_values($state->running));
        $lines = BackgroundRunProjection::of($this->registry)->recentLines($state->id);

        return [
            'v' => SubAgentActivity::VERSION,
            'op' => match ($state->status) {
                AgentLiveState::STATUS_QUEUED => SubAgentActivity::OP_QUEUED,
                AgentLiveState::STATUS_FINISHED => SubAgentActivity::OP_FINISHED,
                default => SubAgentActivity::OP_PROGRESS,
            },
            'id' => $state->id,
            'name' => $state->name,
            'task' => $state->description,
            'description' => $state->description,
            'seq' => $state->seq,
            'tail' => TranscriptPage::scrub($lines === [] ? '' : $lines[array_key_last($lines)]),
            'lines' => \count($lines),
            'tokens' => $state->tokensUsed,
            'cost' => $state->costUsd,
            'calls' => TranscriptPage::scrub($running),
            'parentCallId' => $state->parentCallId,
            'parentAgentId' => $state->parentAgentId,
            'stats' => array_filter([
                'step' => $state->step,
                'maxSteps' => $state->maxSteps,
                'tools' => $state->toolCount,
                'startedAt' => $state->startedAt,
            ], static fn (int|float|null $value): bool => $value !== null),
            'outcome' => $state->outcome,
            'error' => self::error($state->error),
            'resumeId' => $state->resumeId,
            'transcriptLog' => $state->transcriptLog === '' ? null : $state->transcriptLog,
            'parentSessionId' => $state->parentSessionId,
            'childSessionId' => $state->childSessionId,
            'workflowRunId' => $state->workflowRunId,
        ];
    }

    /** Where a step stands in its plan, on one line: the including stages, the stage, the item, the nested step, the part it plays. */
    public static function label(StepLabel $label): string
    {
        return implode(' · ', array_filter(
            [...array_column($label->within, 'stage'), $label->stage, $label->item, $label->step, $label->role],
            static fn (?string $part): bool => $part !== null && $part !== '',
        ));
    }

    private static function millis(?float $seconds): ?int
    {
        return $seconds === null ? null : (int) round($seconds * 1000);
    }

    private static function error(?string $error): ?string
    {
        return $error === null || $error === '' ? null : mb_strimwidth(TranscriptPage::scrub($error), 0, self::MAX_ERROR, '…', 'UTF-8');
    }
}
