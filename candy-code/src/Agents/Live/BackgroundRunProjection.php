<?php

declare(strict_types=1);

namespace SugarCraft\Code\Agents\Live;

use SugarCraft\Code\Backend\MailboxTurnInbox;
use SugarCraft\Code\Background\BackgroundSession;
use SugarCraft\Code\Background\BackgroundSessionStatus;
use SugarCraft\Code\Background\BackgroundSupervisor;
use SugarCraft\Code\Events\SubAgentActivity;
use SugarCraft\Code\Host\Runs\SentMessages;
use SugarCraft\Code\Tui\DisplayPath;

/**
 * Background sessions, folded into the live-agent registry as runs of
 * their own (a workflow's is {@see WorkflowRunProjection}'s), so the strip, the window chips, the session pane's agent rows,
 * the tab badge, the Agent View and the live-agent column show them while
 * they work.
 *
 * WHY A PROJECTION. A background run works in a daemon process that sends
 * the parent nothing until it ends: no activity frames, and no output in its
 * session buffer before its result. What it does write, as it works, is its
 * transcript log ({@see SubAgentTranscriptLog}) under
 * `~/.candy-code/subagents/<session id>/<run id>.jsonl`. This class reads
 * that log on the host's background poll and turns what it finds into the
 * same {@see SubAgentActivity} frames a foreground run sends, under the
 * background session's id — the id `/bg stop` and the run's result message
 * already use.
 *
 * WHEN IT READS. Only from {@see sync()}, which the App calls on each
 * background poll tick (about every two seconds), never while a frame is
 * painted: everything a frame reads from here is held in memory. Each log is
 * read from where the last poll stopped, and at most
 * {@see MAX_BYTES_PER_POLL} of it per poll, so a long log is caught up over
 * several polls instead of stalling one. {@see reads()} counts every file
 * operation, which is how the suite pins that a paint does none.
 *
 * WHOSE RUN. The session a background session says started it
 * ({@see BackgroundSession::parentSessionId()}) is the run's parent, the one
 * the strip and the tab badge scope it to. For one that does not say, it is
 * the first of the given scopes holding the run's card
 * ({@see AgentRunCards}), and the fallback until a card is found. A run
 * whose parent is not open here is shown with one that is ({@see RunHome}).
 * The card also names the log: a resumed run goes on in the log of the run it
 * continues, and the logs in its own directory are then its sub-agents'.
 *
 * A run is finished when its background session settles, which is when its
 * result is announced: the outcome its log recorded, or else the one the
 * session's status gives.
 *
 * `/bg` AND `/fork` run no roster agent: the session is its own agent, named
 * {@see NAME_BG} or {@see NAME_FORK} here. Its log and mailbox go by
 * {@see AgentRunCards::MAIN}, and it has no card. The other logs in its
 * directory are its own sub-agents'.
 *
 * DELIBERATELY MUTABLE, like the registry it feeds: one per registry
 * ({@see of()}), so every clone of the App and every tab reads the same
 * offsets.
 */
final class BackgroundRunProjection
{
    /** Bytes of one run's log read in one poll, at most. */
    public const MAX_BYTES_PER_POLL = AgentTranscriptTail::MAX_BYTES_PER_READ;

    /** The run names of a `/bg` session and of a `/fork` one. */
    public const NAME_BG = 'bg';
    public const NAME_FORK = 'fork';

    /** Lines of recent activity kept per run for its tile. */
    public const RECENT_LINES = 8;

    /** @var \WeakMap<AgentLiveRegistry, self>|null */
    private static ?\WeakMap $byRegistry = null;

    /**
     * Run id (the background session id) → what has been read of it.
     *
     * @var array<string, array{name: string, description: string, task: string, startedAt: float, paths: DisplayPath,
     *                          tail: ?AgentTranscriptTail, runId: string, scope: ?string, home: ?string, carded: bool, fromCard: bool,
     *                          seq: int, tools: int, calls: array<string, float>,
     *                          outcome: string, error: ?string, lines: list<string>}>
     */
    private array $runs = [];

    /** @var array<string, bool> the `/bg` and `/fork` sessions seen, finished ones too → whether it is a fork */
    private array $ownAgents = [];

    /** File operations made so far (globs, stats and reads). */
    private int $reads = 0;

    private function __construct()
    {
    }

    /** The projection feeding $registry, made on first ask and gone with it. */
    public static function of(AgentLiveRegistry $registry): self
    {
        self::$byRegistry ??= new \WeakMap();

        return self::$byRegistry[$registry] ??= new self();
    }

    /**
     * Read what every background session wrote since the last poll and
     * fold it into $registry; finish the runs whose session settled.
     *
     * @param list<string> $scopes   the sessions a card may lie under for a run that does not name its parent
     * @param string|null  $fallback the parent session for a run with no card found yet
     *
     * @return bool whether anything was folded
     */
    public function sync(
        AgentLiveRegistry $registry,
        ?BackgroundSupervisor $supervisor,
        array $scopes,
        ?string $fallback,
        ?string $logRoot = null,
        ?string $cardRoot = null,
        ?UnkeptRuns $unkept = null,
    ): bool {
        if ($supervisor === null || ($this->runs === [] && $supervisor->activeSessions() === [])) {
            return false;
        }
        $logRoot ??= SubAgentTranscriptLog::defaultRoot();
        $cardRoot ??= AgentInbox::defaultRoot();
        $registry->advance();

        $folded = false;
        foreach ($supervisor->activeSessions() as $id => $session) {
            if ($session->isSettled() || isset($this->runs[$id]) || WorkflowRunProjection::workflowRunId($session) !== null) {
                continue;
            }
            $agent = self::agentOf($session);
            if ($agent === null) {
                $this->ownAgents[$id] = $session->forkedSessionId() !== null;
                $agent = $this->ownAgents[$id] ? self::NAME_FORK : self::NAME_BG;
            }
            $this->runs[$id] = [
                'name' => $agent,
                'description' => self::descriptionOf($session->name, $agent),
                'task' => $session->task,
                'startedAt' => (float) $session->createdAt->getTimestamp(),
                'paths' => DisplayPath::new($session->workingDirectory),
                'tail' => null,
                'runId' => '',
                'scope' => $session->parentSessionId(),
                'home' => null,
                'carded' => false,
                'fromCard' => false,
                'seq' => 0,
                'tools' => 0,
                'calls' => [],
                'outcome' => '',
                'error' => null,
                'lines' => [],
            ];
        }

        foreach (array_keys($this->runs) as $id) {
            $session = $supervisor->session($id);
            $settled = $session === null || !$session->isActive() || $session->isSettled();
            $registry->noteStalled($id, $session?->status === BackgroundSessionStatus::Stalled);
            $startedBy = $session?->parentSessionId();
            $tail = $this->runs[$id]['tail']?->path();
            $items = $this->read($id, $logRoot, $cardRoot, $startedBy === null ? $scopes : [$startedBy]);
            $log = $this->runs[$id]['tail']?->path();
            if ($log !== null && $log !== $tail) {
                $unkept?->laneWrites((string) $id, $log);
            }
            $run = $this->runs[$id];
            $parent = $this->runs[$id]['home'] = RunHome::of($run['scope'], $run['home'], $scopes, $fallback);
            $first = $run['seq'] === 0;
            if ($first || $items !== [] || $run['carded'] || $parent !== $run['home']) {
                $this->runs[$id]['carded'] = false;
                // A frame holds at most MAX_ITEMS items, so a long catch-up
                // goes in several; a first sighting or a newly found card
                // with nothing new still needs its one frame.
                foreach ($items === [] ? [[]] : array_chunk($items, SubAgentActivity::MAX_ITEMS) as $chunk) {
                    $registry->apply($this->frame($id, $first ? SubAgentActivity::OP_STARTED : SubAgentActivity::OP_PROGRESS, $chunk, $parent));
                    $first = false;
                }
                $folded = true;
            }
            if ($settled) {
                $this->noteUnread($id, $supervisor, $cardRoot);
                $end = $this->finish($id, $session, $parent, $cardRoot);
                $registry->apply($end);
                $this->settleCard($id, $end, $cardRoot);
                unset($this->runs[$id]);
                $folded = true;
            }
        }

        return $folded;
    }

    /**
     * The id the daemon of background session $id gave its run, which its
     * mailbox and log are named by; '' while it has not shown up.
     */
    public function runIdOf(string $id): string
    {
        return $this->runs[$id]['runId'] ?? '';
    }

    /** Whether run $id is a `/bg` or `/fork` session rather than a delegated agent. */
    public function isOwnAgent(string $id): bool
    {
        return isset($this->ownAgents[$id]);
    }

    /** Whether run $id is a `/fork` session. */
    public function isFork(string $id): bool
    {
        return $this->ownAgents[$id] ?? false;
    }

    /** Whether $runId is a background run this projection is following. */
    public function follows(string $runId): bool
    {
        return isset($this->runs[$runId]);
    }

    /**
     * Whether $registry holds a run only a further {@see sync()} can end: one
     * followed here or by {@see WorkflowRunProjection}, or a message to one. A session can settle
     * between two polls (a stop does), and a poll that then went away would
     * leave its run going, and the animation clock with it, for good.
     */
    public static function followsAny(AgentLiveRegistry $registry): bool
    {
        return self::of($registry)->runs !== [] || WorkflowRunProjection::of($registry)->followsAny()
            // What the user sent a run is told to be lost on that poll too.
            || SentMessages::of($registry)->waiting();
    }

    /**
     * The newest activity of run $runId, oldest first, one line each — the
     * tool calls it made and the last of its reply — for its tile. In memory.
     *
     * @return list<string>
     */
    public function recentLines(string $runId): array
    {
        return $this->runs[$runId]['lines'] ?? [];
    }

    /** File operations this projection has made: the work counter the suite reads. */
    public function reads(): int
    {
        return $this->reads;
    }

    /**
     * The roster agent a background session runs, from its `agent:<name>`
     * tag; null for a session that is not a background `Task` (`/bg`, `/fork`).
     */
    public static function agentOf(BackgroundSession $session): ?string
    {
        foreach ($session->tags as $tag) {
            if (str_starts_with($tag, BackgroundSupervisor::AGENT_TAG_PREFIX)) {
                $name = substr($tag, \strlen(BackgroundSupervisor::AGENT_TAG_PREFIX));

                return $name === '' ? null : $name;
            }
        }

        return null;
    }

    /** "Port it (@coder)" → "Port it": the session name minus the agent suffix TaskTool adds. */
    private static function descriptionOf(string $name, string $agent): string
    {
        $suffix = ' (@' . $agent . ')';

        return str_ends_with($name, $suffix) ? substr($name, 0, -\strlen($suffix)) : $name;
    }

    /**
     * One poll's new log entries for run $id as activity items, after finding
     * its log and its card when they are not known yet.
     *
     * @param list<string> $scopes
     *
     * @return list<ActivityItem>
     */
    private function read(string $id, ?string $logRoot, ?string $cardRoot, array $scopes): array
    {
        $run = &$this->runs[$id];
        if ($logRoot === null) {
            return [];
        }
        if (!$run['fromCard'] && $cardRoot !== null && !$this->isOwnAgent($id)) {
            $card = $this->cardOf($id, $scopes, $cardRoot);
            if ($card !== null) {
                $run['fromCard'] = $run['carded'] = true;
                $run['scope'] = $card['scope'];
                $run['runId'] = $card['runId'];
                if ($card['log'] !== $run['tail']?->path() && SubAgentTranscriptLog::isLogPath($card['log'], $logRoot)) {
                    $run['tail'] = AgentTranscriptTail::of($card['log'], $card['logFrom']);
                }
            }
        }
        if ($run['tail'] === null) {
            $this->reads++;
            $logs = glob(rtrim($logRoot, '/') . '/' . $id . '/' . ($this->isOwnAgent($id) ? AgentRunCards::MAIN : '*') . '.jsonl') ?: [];
            sort($logs);
            if ($logs === [] || !SubAgentTranscriptLog::isLogPath($logs[0], $logRoot)) {
                return [];
            }
            $run['tail'] = AgentTranscriptTail::of($logs[0]);
            if (!$run['fromCard']) {
                $run['runId'] = basename($logs[0], '.jsonl');
            }
        }
        $this->reads++;
        [$entries, $next] = $run['tail']->next(self::MAX_BYTES_PER_POLL);
        $run['tail'] = $next;

        $items = [];
        foreach ($entries as $entry) {
            $ts = \is_float($entry['ts'] ?? null) || \is_int($entry['ts'] ?? null) ? (float) $entry['ts'] : null;
            $callId = \is_string($entry['callId'] ?? null) ? $entry['callId'] : '';
            $tool = \is_string($entry['tool'] ?? null) ? $entry['tool'] : '';
            $text = \is_string($entry['text'] ?? null) ? $entry['text'] : '';
            switch ($entry['t'] ?? null) {
                case SubAgentTranscriptLog::T_TOOL_CALL:
                    if ($tool === '') {
                        break;
                    }
                    $summary = ToolSummary::of($tool, \is_array($entry['args'] ?? null) ? $entry['args'] : [], $run['paths']);
                    $items[] = ActivityItem::toolStarted($callId, $tool, $summary);
                    $run['tools']++;
                    $run['calls'][$callId] = $ts ?? 0.0;
                    if (\count($run['calls']) > AgentLiveState::MAX_RUNNING_CALLS) {
                        array_shift($run['calls']);
                    }
                    self::push($run['lines'], trim($tool . ' ' . $summary));
                    break;
                case SubAgentTranscriptLog::T_TOOL_RESULT:
                    if ($tool === '') {
                        break;
                    }
                    $began = $run['calls'][$callId] ?? null;
                    unset($run['calls'][$callId]);
                    $ms = $began !== null && $began > 0.0 && $ts !== null ? (int) round(($ts - $began) * 1000) : 0;
                    $items[] = ActivityItem::toolFinished($callId, $tool, ($entry['ok'] ?? true) === true, $ms);
                    break;
                case SubAgentTranscriptLog::T_THINKING:
                    $items[] = ActivityItem::thinking();
                    break;
                case SubAgentTranscriptLog::T_ASSISTANT:
                    if (trim($text) === '') {
                        break;
                    }
                    $items[] = ActivityItem::text($text);
                    $lines = preg_split('/\R/u', trim($text)) ?: [];
                    self::push($run['lines'], (string) end($lines));
                    break;
                case SubAgentTranscriptLog::T_STATUS:
                    $outcome = \is_string($entry['outcome'] ?? null) ? $entry['outcome'] : '';
                    if (!\in_array($outcome, SubAgentActivity::OUTCOMES, true)) {
                        // A note on a message or a pause, not the end.
                        break;
                    }
                    $run['outcome'] = $outcome;
                    $run['error'] = \is_string($entry['error'] ?? null) && $entry['error'] !== '' ? $entry['error'] : null;
                    break;
                default:
                    break;
            }
        }
        unset($run);

        return $items;
    }

    /**
     * The card of the agent background session $id runs, with the first of
     * $scopes that has it.
     *
     * @param list<string> $scopes
     *
     * @return array{scope: string, runId: string, log: string, logFrom: int}|null
     */
    private function cardOf(string $id, array $scopes, string $cardRoot): ?array
    {
        foreach (array_filter($scopes, static fn (string $scope): bool => $scope !== '') as $scope) {
            $this->reads++;
            foreach (AgentRunCards::childrenOf($scope, AgentRunCards::MAIN, $cardRoot) as $card) {
                if ($card['background'] === $id) {
                    return ['scope' => $scope, 'runId' => $card['runId'], 'log' => $card['log'], 'logFrom' => $card['logFrom']];
                }
            }
        }

        return null;
    }

    /**
     * @param list<string> $lines
     */
    private static function push(array &$lines, string $line): void
    {
        $line = trim($line);
        if ($line === '') {
            return;
        }
        $lines[] = $line;
        if (\count($lines) > self::RECENT_LINES) {
            $lines = \array_slice($lines, -self::RECENT_LINES);
        }
    }

    /**
     * @param list<ActivityItem> $items
     */
    private function frame(string $id, string $op, array $items, ?string $parent, string $outcome = '', ?string $error = null, int $tokens = 0, float $cost = 0.0, ?string $resumeId = null): SubAgentActivity
    {
        $run = $this->runs[$id];
        $seq = $run['seq'] + 1;
        $this->runs[$id]['seq'] = $seq;
        $log = $run['tail']?->path();

        return new SubAgentActivity(
            $op,
            $id,
            $run['name'],
            $run['task'],
            $seq,
            // The tail is the wire's v1 field; the registry folds the items.
            '',
            $tokens,
            $cost,
            description: $run['description'],
            items: $items,
            stats: ['tools' => $run['tools'], 'startedAt' => $run['startedAt']],
            outcome: $outcome,
            error: $error,
            resumeId: $resumeId,
            transcriptLog: $log,
            parentSessionId: $parent,
        );
    }

    /**
     * Write how run $id ended onto its card when the run itself could not:
     * a daemon killed at its time limit, or one that crashed, records no
     * status in its log and so never settles its card, which then read
     * "running" (and to the `Subagents` tool, "lost") for good. A run whose
     * log recorded its status settled its own card; a card already settled is
     * left as it is.
     */
    private function settleCard(string $id, SubAgentActivity $end, ?string $cardRoot): void
    {
        $run = $this->runs[$id];
        if ($run['outcome'] !== '' || $run['scope'] === null || $this->isOwnAgent($id) || $run['runId'] === '' || $cardRoot === null) {
            return;
        }

        $this->reads++;
        AgentRunCards::updateRun($run['scope'], $run['runId'], static function (array $card) use ($end): array {
            if ($card['status'] !== AgentRunCards::STATUS_RUNNING) {
                return $card;
            }

            return [
                'status' => $end->outcome,
                'error' => $end->error ?? '',
                'finishedAt' => (int) floor(microtime(true) * 1000),
            ] + $card;
        }, $cardRoot);
    }

    /**
     * Say in the log of run $id which messages nobody read: its daemon does it
     * too, but one that was killed did not, and one may have come after.
     */
    private function noteUnread(string $id, BackgroundSupervisor $supervisor, ?string $mailboxRoot): void
    {
        $run = $this->runs[$id];
        $inbox = $run['tail'] === null || $run['runId'] === '' ? null : AgentInbox::forSession($id, $supervisor->inboxKey($id), $mailboxRoot);
        if ($inbox === null) {
            return;
        }
        $this->reads++;
        MailboxTurnInbox::undelivered($inbox, $run['runId'], SubAgentTranscriptLog::written($run['tail']->path()), read: false);
    }

    /** The frame that ends run $id, its session having settled (or gone), with the id that continues it. */
    private function finish(string $id, ?BackgroundSession $session, ?string $parent, ?string $cardRoot): SubAgentActivity
    {
        $run = $this->runs[$id];
        $outcome = $run['outcome'] !== '' ? $run['outcome'] : match ($session?->status) {
            BackgroundSessionStatus::Completed => SubAgentActivity::OUTCOME_COMPLETE,
            BackgroundSessionStatus::Failed, BackgroundSessionStatus::TimedOut => SubAgentActivity::OUTCOME_FAILED,
            default => SubAgentActivity::OUTCOME_CANCELLED,
        };
        $error = $run['error'] ?? ($outcome === SubAgentActivity::OUTCOME_COMPLETE ? null : $session?->error);
        $resumeId = null;
        if ($run['fromCard'] && $run['scope'] !== null) {
            $this->reads++;
            $resumeId = AgentRunCards::card($run['scope'], $run['runId'], $cardRoot)['resumeId'] ?? null;
        }

        return $this->frame($id, SubAgentActivity::OP_FINISHED, [], $parent, $outcome, $error, $session === null ? 0 : $session->tokensUsed, $session === null ? 0.0 : $session->costUsd, $resumeId === '' ? null : $resumeId);
    }
}
