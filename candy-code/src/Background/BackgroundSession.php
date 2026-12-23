<?php

declare(strict_types=1);

namespace SugarCraft\Code\Background;

use SugarCraft\Code\Agents\Agent;
use SugarCraft\Code\Agents\AgentResult;
use SugarCraft\Code\Agents\AgentStatus;
use SugarCraft\Code\Host\SpendLedger;

/**
 * Represents a single background session running an agent in a child process.
 *
 * Background sessions continue running after the main TUI closes and report
 * their health via heartbeats. The BackgroundSupervisor monitors these
 * heartbeats and flags a session as stalled if they stop arriving.
 *
 * Mirrors charmbracelet/crush background session design.
 */
final class BackgroundSession
{
    /** Model-facing announcement text: English by G-13, never Lang::t. */
    public const OUTPUT_NONE = 'Output: (none)';

    /**
     * The output line of a run that was cut off mid-step but left a
     * transcript, which {@see $laneTail} quotes after it. Same G-13 rule.
     */
    public const OUTPUT_CUT_OFF = 'Output: (none — the run was cut off mid-step; its last activity follows)';

    /**
     * The most of a settled session's output {@see announcement()} quotes —
     * the size `tools.spillAboveChars` keeps inline for a tool result, which is
     * what a background result is to the agent that reads it.
     */
    public const ANNOUNCE_OUTPUT_MAX_CHARS = 16_000;

    /**
     * The most of the task {@see announcement()} echoes. The agent that
     * started the run already holds the whole prompt in its own call row, and
     * an announcement is a user-role row no pruning can remove, so echoing a
     * fleet lane's multi-KB brief beside a one-line answer only fills the
     * context. The first line, this long at most, is enough to tell lanes apart.
     */
    public const ANNOUNCE_TASK_MAX_CHARS = 200;

    /**
     * How every {@see announcement()} opens, and therefore how a queued
     * prompt is recognised as one ({@see isAnnouncement()}).
     */
    public const ANNOUNCEMENT_HEADER = '/\A\[Background session \S+ \(\'/';

    /** The tag prefix `/fork` marks a session's stored transcript copy with. */
    private const FORK_TAG_PREFIX = 'session:';

    /**
     * The tag prefix naming the conversation that started the session — a
     * background `Task` call's session, or the one `/bg` was typed in — so a
     * host serving many conversations knows which agent its result is for
     * ({@see parentSessionId()}).
     */
    public const PARENT_TAG_PREFIX = 'parent:';

    /**
     * The tag of a run whose agent works in a git worktree of its own
     * (`isolation: worktree`). A Task's is made in the daemon, so
     * {@see $workingDirectory} is still the project then.
     */
    public const WORKTREE_TAG = 'isolation:worktree';

    /** @var list<string> User-defined labels for organization */
    public readonly array $tags;

    /** @var int Last heartbeat Unix timestamp */
    private int $lastHeartbeat;

    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly Agent $agent,
        public readonly string $task,
        public readonly string $workingDirectory,
        public readonly ?int $timeoutSeconds = null,
        ?array $tags = null,
        public readonly \DateTimeImmutable $createdAt = new \DateTimeImmutable(),
        public readonly BackgroundSessionStatus $status = BackgroundSessionStatus::Pending,
        public readonly string $output = '',
    ) {
        $this->tags = $tags ?? [];
        $this->lastHeartbeat = time();
    }

    // =========================================================================
    // Status
    // =========================================================================

    /** @var int Tokens consumed so far */
    public int $tokensUsed = 0;

    /** @var float Estimated cost in USD */
    public float $costUsd = 0.0;

    /**
     * True when at least one billed call of the turn arrived from a model
     * with no rate on file, so {@see $costUsd} is a LOWER BOUND, not a bill
     * (the SES-1 ≥ law, {@see \SugarCraft\Code\Host\SessionSnapshot::$spendUnpriced}
     * — the same companion bit, so a priced and an unpriced run can never
     * present the same figure with the same meaning).
     */
    public bool $spendUnpriced = false;

    /** @var \DateTimeImmutable|null When the session finished */
    public ?\DateTimeImmutable $completedAt = null;

    /** @var string|null Error message if the session failed */
    public ?string $error = null;

    /**
     * What the run was doing when it was cut off, read from its transcript
     * ({@see LaneTail}), for a run that settled with no output; null when
     * there is none to tell.
     */
    public ?string $laneTail = null;

    /** Messages to the run that nobody read before it ended. */
    public int $unreadMessages = 0;

    /**
     * Update the session status.
     *
     * The first move into a settled status ({@see isSettled()}) stamps
     * {@see $completedAt}, so the runtime {@see announcement()} reports is the
     * session's own and not "until the next poll looked".
     */
    public function withStatus(BackgroundSessionStatus $status): self
    {
        $next = $this->mutate($status, $this->output);
        if ($next->completedAt === null && $next->isSettled()) {
            $next->completedAt = new \DateTimeImmutable();
        }

        return $next;
    }

    /**
     * Update the accumulated output.
     */
    public function withOutput(string $output): self
    {
        return $this->mutate($this->status, $output);
    }

    /**
     * The same session with what its turn cost: $tokens consumed, $costUsd
     * spent, and — when the daemon's record said so — whether that figure is
     * a lower bound ($spendUnpriced), all as reported by
     * {@see BackgroundSessionRunner::USAGE_RECORD}. Negative figures are
     * clamped to zero; the bound bit is taken as delivered, there being no
     * magnitude to clamp it against.
     */
    public function withUsage(int $tokens, float $costUsd, bool $spendUnpriced = false): self
    {
        $next = $this->mutate($this->status, $this->output);
        $next->tokensUsed = max(0, $tokens);
        $next->costUsd = max(0.0, $costUsd);
        $next->spendUnpriced = $spendUnpriced;

        return $next;
    }

    /**
     * The same session with $error as the reason it did not complete — the
     * `Error:` line {@see announcement()} prints. Null or '' clears it.
     */
    public function withError(?string $error): self
    {
        $next = $this->mutate($this->status, $this->output);
        $next->error = $error === '' ? null : $error;

        return $next;
    }

    /**
     * The same session carrying $tail, the end of its run's transcript
     * ({@see LaneTail}) that {@see announcement()} quotes when the run left
     * no output. Null or '' clears it.
     */
    public function withLaneTail(?string $tail): self
    {
        $next = $this->mutate($this->status, $this->output);
        $next->laneTail = $tail === '' ? null : $tail;

        return $next;
    }

    /** The same session, having ended before $messages messages to it were read. */
    public function withUnreadMessages(int $messages): self
    {
        $next = $this->mutate($this->status, $this->output);
        $next->unreadMessages = max(0, $messages);

        return $next;
    }

    /**
     * Build the successor instance for a with*() call.
     *
     * The constructor stamps $lastHeartbeat with time(), so a bare `new self`
     * forged a fresh heartbeat on every status change: the supervisor marked a
     * silent session Stalled, that very act reset its heartbeat clock, and the
     * next tick saw a "healthy" session and announced it Running again —
     * flapping stalled/running notices into the transcript forever. Carrying
     * the real heartbeat across means stalled → running only fires when a
     * heartbeat genuinely arrived.
     */
    private function mutate(BackgroundSessionStatus $status, string $output): self
    {
        $clone = new self(
            id: $this->id,
            name: $this->name,
            agent: $this->agent,
            task: $this->task,
            workingDirectory: $this->workingDirectory,
            timeoutSeconds: $this->timeoutSeconds,
            tags: $this->tags,
            createdAt: $this->createdAt,
            status: $status,
            output: $output,
        );
        $clone->lastHeartbeat = $this->lastHeartbeat;
        // The mutable figures ride across too: a status change that dropped
        // them would announce a finished session as having cost nothing, run
        // for no time and failed for no reason.
        $clone->tokensUsed = $this->tokensUsed;
        $clone->costUsd = $this->costUsd;
        $clone->spendUnpriced = $this->spendUnpriced;
        $clone->completedAt = $this->completedAt;
        $clone->error = $this->error;
        $clone->laneTail = $this->laneTail;
        $clone->unreadMessages = $this->unreadMessages;

        return $clone;
    }

    /**
     * Record a heartbeat from this session.
     */
    public function recordHeartbeat(): void
    {
        $this->lastHeartbeat = time();
    }

    /**
     * Return true when heartbeats have stopped arriving for longer than the
     * acceptable window. A stalled session is not immediately killed — background
     * sessions are allowed to run longer than foreground ones.
     *
     * Uses the same heartbeat timeout contract as the Phase 1 worker pool:
     * the session is marked stalled when the gap between the last heartbeat
     * and now exceeds BackgroundSupervisor::HEARTBEAT_TIMEOUT_SECS.
     */
    public function isStalled(int $heartbeatTimeoutSecs): bool
    {
        return (time() - $this->lastHeartbeat) > $heartbeatTimeoutSecs;
    }

    /**
     * Seconds since the last heartbeat was received.
     */
    public function secondsSinceLastHeartbeat(): int
    {
        return time() - $this->lastHeartbeat;
    }

    // =========================================================================
    // Queries
    // =========================================================================

    public function isRunning(): bool
    {
        return $this->status === BackgroundSessionStatus::Running
            || $this->status === BackgroundSessionStatus::Streaming;
    }

    public function isActive(): bool
    {
        return $this->status !== BackgroundSessionStatus::Completed
            && $this->status !== BackgroundSessionStatus::Failed
            && $this->status !== BackgroundSessionStatus::Stopped;
    }

    public function isComplete(): bool
    {
        return $this->status === BackgroundSessionStatus::Completed;
    }

    public function isFailure(): bool
    {
        return $this->error !== null
            || $this->status === BackgroundSessionStatus::Failed
            || $this->status === BackgroundSessionStatus::Stopped;
    }

    /**
     * Whether the session has reached a final status — it will not run again.
     *
     * Unlike {@see isActive()} this counts TimedOut as settled: a session past
     * its deadline is over, whatever the poll does with it next.
     */
    public function isSettled(): bool
    {
        return match ($this->status) {
            BackgroundSessionStatus::Completed,
            BackgroundSessionStatus::Failed,
            BackgroundSessionStatus::Stopped,
            BackgroundSessionStatus::TimedOut => true,
            default => false,
        };
    }

    /**
     * The `/fork` transcript copy this session continues, or null for a plain
     * `/bg` session (which starts from an empty conversation).
     */
    public function forkedSessionId(): ?string
    {
        foreach ($this->tags as $tag) {
            if (is_string($tag) && str_starts_with($tag, self::FORK_TAG_PREFIX) && strlen($tag) > strlen(self::FORK_TAG_PREFIX)) {
                return substr($tag, strlen(self::FORK_TAG_PREFIX));
            }
        }

        return null;
    }

    /**
     * The conversation that started this session ({@see PARENT_TAG_PREFIX}),
     * or null for one no conversation started — a client's `bg.spawn`, a
     * schedule, a webhook — or one spawned before the tag existed.
     */
    public function parentSessionId(): ?string
    {
        return self::parentIn($this->tags);
    }

    /**
     * {@see parentSessionId()} of a session with $tags.
     *
     * @param array<mixed> $tags
     */
    public static function parentIn(array $tags): ?string
    {
        foreach ($tags as $tag) {
            if (is_string($tag) && str_starts_with($tag, self::PARENT_TAG_PREFIX) && strlen($tag) > strlen(self::PARENT_TAG_PREFIX)) {
                return substr($tag, strlen(self::PARENT_TAG_PREFIX));
            }
        }

        return null;
    }

    /** Whether the run has a git worktree of its own ({@see WORKTREE_TAG}). */
    public function isolated(): bool
    {
        return \in_array(self::WORKTREE_TAG, $this->tags, true);
    }

    /** Whether the run works in $directory itself, not in a worktree of it or elsewhere. */
    public function worksIn(?string $directory): bool
    {
        $root = $directory === null || $this->isolated() ? false : \realpath($directory);

        return $root !== false && \realpath($this->workingDirectory) === $root;
    }

    /**
     * A question of this run as it is put: of one in a worktree without a rule
     * to save, which would name the project's own files.
     *
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    public function askShown(array $row): array
    {
        if ($this->isolated() && \is_array($row['alwaysScope'] ?? null)) {
            unset($row['alwaysScope']['saves']);
        }

        return $row;
    }

    /**
     * Seconds the session ran: created to settled, or to now while it runs.
     *
     * @param float|null $now see {@see \SugarCraft\Code\Agents\SubAgent::elapsedSeconds()}
     */
    public function runtimeSeconds(?float $now = null): int
    {
        $end = $this->completedAt?->getTimestamp() ?? (int) ($now ?? time());

        return max(0, $end - $this->createdAt->getTimestamp());
    }

    /**
     * The agent-visible report of a settled session (roadmap 4.3-1): what it
     * was asked, how it ended, what it answered, and the figures beside it.
     *
     * `Chat` sends this as a user-role turn, so the model that started the work
     * reads its result instead of the user having to paste it. Hence the shape:
     * a bracketed header naming the session and its outcome, the task's first
     * line ({@see taskEcho()}), the
     * answer verbatim (bounded by $maxOutputChars, with the clip announced so
     * a cut answer never reads as a complete one), and one stats line.
     *
     * The stats line lists only what is known: tokens and cost appear once
     * the daemon reports them, and the resume pointer only for a `/fork`
     * session, whose stored transcript is the one thing there is to resume.
     * The cost is spelled by the SES-1 ≥ law ({@see SpendLedger::boundUsd()}):
     * an unpriced run's figure prints `≥$` like every other dollar surface —
     * even at zero, where the floor IS the disclosure — while a priced zero
     * is a known nothing and stays off the line.
     *
     * A run cut off mid-step has no answer; when its transcript survived, the
     * output line says so and {@see $laneTail} follows it, so the agent sees
     * how far the run got instead of a bare `(none)`. $stillRunning, when
     * given, closes the report with how many background agents of the same
     * conversation are still working: the figure an agent keeping a set
     * number of them busy acts on next.
     */
    public function announcement(int $maxOutputChars = self::ANNOUNCE_OUTPUT_MAX_CHARS, ?int $stillRunning = null): string
    {
        $outcome = match ($this->status) {
            BackgroundSessionStatus::Completed => 'completed',
            BackgroundSessionStatus::Failed => 'failed',
            BackgroundSessionStatus::Stopped => 'was stopped',
            BackgroundSessionStatus::TimedOut => 'timed out',
            default => 'is ' . $this->status->value,
        };

        $lines = [
            sprintf("[Background session %s ('%s') %s]", $this->id, $this->name, $outcome),
            'Task: ' . self::taskEcho($this->task),
        ];
        if ($this->error !== null && $this->error !== '') {
            $lines[] = 'Error: ' . $this->error;
        }

        $output = rtrim($this->output);
        if ($output === '' && $this->laneTail !== null) {
            $lines[] = self::OUTPUT_CUT_OFF;
            $lines[] = $this->laneTail;
        } elseif ($output === '') {
            $lines[] = self::OUTPUT_NONE;
        } else {
            $length = mb_strlen($output, 'UTF-8');
            if ($length > $maxOutputChars) {
                $output = mb_substr($output, 0, max(0, $maxOutputChars), 'UTF-8')
                    . sprintf("\n[… %d more characters of output not shown]", $length - max(0, $maxOutputChars));
            }
            $lines[] = "Output:\n" . $output;
        }

        $stats = ['runtime ' . self::durationDisplay($this->runtimeSeconds())];
        if ($this->tokensUsed > 0) {
            $stats[] = $this->usageDisplay();
        }
        if ($this->costUsd > 0.0 || $this->spendUnpriced) {
            $stats[] = SpendLedger::boundUsd($this->spendUnpriced, $this->costUsd);
        }
        $fork = $this->forkedSessionId();
        if ($fork !== null) {
            $stats[] = 'resume: candy-code --resume ' . $fork;
        }
        $lines[] = 'Stats: ' . implode(' · ', $stats);
        if ($this->unreadMessages > 0) {
            $lines[] = sprintf(
                'Messages not delivered: %d. It ended before reading them, so nobody acted on them; what still holds has to be sent again.',
                $this->unreadMessages,
            );
        }
        if ($stillRunning !== null) {
            $lines[] = sprintf('Background agents still running for this conversation: %d.', max(0, $stillRunning));
        }

        return implode("\n", $lines);
    }

    /**
     * $task as {@see announcement()} echoes it: its first non-blank line, cut
     * to {@see ANNOUNCE_TASK_MAX_CHARS}, with `…` whenever anything was left out.
     */
    private static function taskEcho(string $task): string
    {
        $task = trim($task);
        $first = trim(strtok($task, "\n") ?: '');
        $echo = mb_strlen($first, 'UTF-8') > self::ANNOUNCE_TASK_MAX_CHARS
            ? rtrim(mb_substr($first, 0, self::ANNOUNCE_TASK_MAX_CHARS, 'UTF-8'))
            : $first;

        return $echo === $task ? $echo : $echo . '…';
    }

    /**
     * Whether $text is one or more {@see announcement()}s — the prompt a host
     * sends when background sessions settle — rather than something a person
     * typed.
     *
     * A host asks so that it can refuse to read `@path` / `@url` mentions out
     * of it (W4-i handoff): the announcement quotes a daemon's output
     * verbatim, and an `@src/x.php` or `@https://…` token in a model's answer
     * is not the user asking for that file or page to be attached. Erring the
     * other way is harmless — a typed prompt that happens to open with this
     * exact header only loses its own mentions.
     */
    public static function isAnnouncement(string $text): bool
    {
        return preg_match(self::ANNOUNCEMENT_HEADER, ltrim($text)) === 1;
    }

    /**
     * "45s", "2m 30s", "1h 5m" — {@see elapsedDisplay()}'s units, without its
     * trailing space on a whole minute or hour.
     */
    private static function durationDisplay(int $secs): string
    {
        if ($secs < 60) {
            return "{$secs}s";
        }
        $mins = intdiv($secs, 60);
        if ($mins < 60) {
            return trim("{$mins}m " . ($secs % 60 > 0 ? ($secs % 60) . 's' : ''));
        }

        return trim(intdiv($mins, 60) . 'h ' . ($mins % 60 > 0 ? ($mins % 60) . 'm' : ''));
    }

    /**
     * Seconds since the session was created, stopping when it settled: an
     * ended row that lingers in the agents pane, or a timed-out one in
     * `/tasks`, says how long it ran rather than counting on.
     */
    public function elapsedSeconds(?float $now = null): int
    {
        return $this->runtimeSeconds($now);
    }

    /**
     * Human-readable elapsed time string (e.g. "2m 30s").
     */
    public function elapsedDisplay(): string
    {
        return self::elapsedText($this->elapsedSeconds());
    }

    /** {@see elapsedDisplay()} for any number of seconds, so a list can count it on. */
    public static function elapsedText(int $secs): string
    {
        if ($secs < 60) {
            return "{$secs}s";
        }
        $mins = intdiv($secs, 60);
        $remainderSecs = $secs % 60;
        if ($mins < 60) {
            return "{$mins}m " . ($remainderSecs > 0 ? "{$remainderSecs}s" : '');
        }
        $hours = intdiv($mins, 60);
        $remainderMins = $mins % 60;
        return "{$hours}h " . ($remainderMins > 0 ? "{$remainderMins}m" : '');
    }

    /**
     * Token usage display string.
     */
    public function usageDisplay(): string
    {
        if ($this->tokensUsed === 0) {
            return '';
        }
        return \SugarCraft\Code\Util\TokenCount::compact($this->tokensUsed) . ' tokens';
    }

    /**
     * Build a complete AgentResult from the final session state.
     */
    public function toAgentResult(): AgentResult
    {
        $status = match ($this->status) {
            BackgroundSessionStatus::Completed => AgentStatus::Completed,
            BackgroundSessionStatus::Failed => AgentStatus::Failed,
            BackgroundSessionStatus::Stopped => AgentStatus::Stopped,
            BackgroundSessionStatus::TimedOut => AgentStatus::TimedOut,
            default => AgentStatus::Running,
        };

        return new AgentResult(
            agentId: $this->id,
            status: $status,
            output: $this->output ?: null,
            error: $this->error !== null ? new \RuntimeException($this->error) : null,
            tokensUsed: $this->tokensUsed,
            costUsd: $this->costUsd,
            startedAt: $this->createdAt,
            completedAt: $this->completedAt,
        );
    }

    /**
     * Convert to an array for serialization/persistence.
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'tags' => $this->tags,
            'agent' => [
                'name' => $this->agent->name,
                'model' => $this->agent->model,
            ],
            'task' => $this->task,
            'working_directory' => $this->workingDirectory,
            'timeout_seconds' => $this->timeoutSeconds,
            'status' => $this->status->value,
            'output' => $this->output,
            'tokens_used' => $this->tokensUsed,
            'cost_usd' => $this->costUsd,
            'error' => $this->error,
            'created_at' => $this->createdAt->format('c'),
            'completed_at' => $this->completedAt?->format('c'),
            'last_heartbeat' => $this->lastHeartbeat,
        ];
    }
}
