<?php

declare(strict_types=1);

namespace SugarCraft\Code\Agents\Live;

use SugarCraft\Code\Background\BackgroundSupervisor;
use SugarCraft\Code\Events\SubAgentActivity;
use SugarCraft\Code\Workflows\WorkflowRunId;

/**
 * The runs of incognito sessions. Such a session keeps nothing, but its runs
 * write their {@see SubAgentTranscriptLog} like any other: the live view
 * follows a run by it. So the log is removed when the run is over, once what
 * shows the run has read it to its end ({@see drop()}), and what is left of a
 * session's logs goes with the session. A process that is killed does neither;
 * {@see \SugarCraft\Code\Agents\AgentManager::pruneSessionArtifacts()} finds
 * those files like the ones of a session that was deleted.
 *
 * The logs of a workflow's agents are not touched: they belong to the run's
 * record, without which it could not be resumed, and go with it.
 *
 * Whose a log is says its directory, not who writes in it. An incognito
 * session can resume a run of a session that is kept: it goes on with a copy
 * ({@see \SugarCraft\Code\Tools\BuiltIn\TaskTool}), and the log of the kept
 * session is neither written nor removed.
 *
 * Mutable, one per agent manager.
 */
final class UnkeptRuns
{
    /** Seconds the log of a finished run is left to a client that reads it over the wire. */
    public const VIEW_SECONDS = 10.0;

    /** How many closed sessions are remembered, for runs of theirs that end later. */
    private const CLOSED_KEPT = 100;

    /** @var array<string, bool> by session id, true while the session is open */
    private array $sessions = [];

    /** @var array<string, float> the log, or the directory of a background run's logs => when its run was over */
    private array $over = [];

    /** @var array<string, string> background session id => the log its run goes on with, which another run began */
    private array $laneLogs = [];

    /** @var array<string, true> the background sessions whose end was seen */
    private array $lanesOver = [];

    /**
     * The incognito sessions this process knows, whoever hosts them, and their
     * background runs. A forked child has them from the fork, a daemon is told
     * ({@see inherit()}).
     *
     * @var array<string, string|null> session id => the session a background run belongs to, null for a session itself
     */
    private static array $known = [];

    /** @param (\Closure(): float)|null $clock seconds, for tests */
    public function __construct(private readonly ?\Closure $clock = null)
    {
    }

    /** This process is the daemon of background session $sessionId, which incognito session $parent started. */
    public static function inherit(mixed $parent, string $sessionId): void
    {
        if (\is_string($parent) && $parent !== '' && $sessionId !== '') {
            self::$known[$parent] ??= null;
            self::$known[$sessionId] = $parent;
        }
    }

    /** Whether $sessionId is an incognito session, or a background run of one, as far as this process knows. */
    public static function isUnkept(?string $sessionId): bool
    {
        return $sessionId !== null && \array_key_exists($sessionId, self::$known);
    }

    /** Whether $log is in the directory of such a session or run. */
    public static function isUnkeptLog(string $log): bool
    {
        $directory = \dirname($log);
        foreach (array_keys(self::$known) as $sessionId) {
            if (SubAgentTranscriptLog::directoryFor((string) $sessionId, \dirname($directory)) === $directory) {
                return true;
            }
        }

        return false;
    }

    /** $sessionId is an incognito session. */
    public function add(string $sessionId): void
    {
        $this->sessions[$sessionId] = true;
        self::$known[$sessionId] = null;
    }

    /** Whether $sessionId is one, or was one of the last that were closed. */
    public function covers(?string $sessionId): bool
    {
        return $sessionId !== null && isset($this->sessions[$sessionId]);
    }

    /** Session $sessionId is closed: what its runs left goes now. It is forgotten once enough others were closed after it. */
    public function closed(string $sessionId): void
    {
        if (!isset($this->sessions[$sessionId])) {
            return;
        }
        unset($this->sessions[$sessionId]);
        $this->sessions[$sessionId] = false;
        $closed = array_keys($this->sessions, false, true);
        if (\count($closed) > self::CLOSED_KEPT) {
            $forgotten = (string) $closed[0];
            unset($this->sessions[$forgotten], self::$known[$forgotten]);
            self::$known = array_filter(self::$known, static fn (?string $parent): bool => $parent !== $forgotten);
        }

        $directory = self::directoryOf($sessionId);
        if ($directory !== null) {
            self::remove($directory);
        }
    }

    /** The launch is over, and every session with it. */
    public function closeAll(): void
    {
        $this->drop();
        foreach (array_keys($this->sessions, true, true) as $sessionId) {
            $this->closed((string) $sessionId);
        }
    }

    /** What $beat says of a run. A run that was moved to the background goes on with its log there. */
    public function hear(SubAgentActivity $beat): void
    {
        if ($beat->op !== SubAgentActivity::OP_FINISHED) {
            $this->goesOn($beat->transcriptLog);
        } elseif ($beat->outcome !== SubAgentActivity::OUTCOME_BACKGROUNDED) {
            $this->ended($beat->parentSessionId, $beat->transcriptLog);
        }
    }

    /** The run of session $sessionId that writes $log is over, whether or not it could say so. The log of a session that is kept stays. */
    public function ended(?string $sessionId, ?string $log): void
    {
        if ($log !== null && $this->covers($sessionId) && self::isRunsLog($log) && self::isUnkeptLog($log)) {
            $this->over[$log] ??= $this->now();
        }
    }

    /** The turn whose runs $registry holds was cancelled: those that are not over will not say so any more. */
    public function turnCancelled(AgentLiveRegistry $registry): void
    {
        foreach ($registry->all() as $run) {
            if (!$run->isFinished()) {
                $this->ended($run->parentSessionId, $run->transcriptLog);
            }
        }
    }

    /** Background session $id writes $log, which may be the log of the run it continues. */
    public function laneWrites(string $id, string $log): void
    {
        if ($this->sessions !== []) {
            $this->laneLogs[$id] = $log;
            $this->goesOn($log);
        }
    }

    /** Find the background runs of these sessions that are over since the last call. Those that were over before anybody followed them count too. */
    public function lookAtLanes(?BackgroundSupervisor $supervisor): void
    {
        if ($supervisor === null || $this->sessions === []) {
            return;
        }
        $lanes = $supervisor->sessions();
        $this->lanesOver = array_intersect_key($this->lanesOver, $lanes);
        $this->laneLogs = array_intersect_key($this->laneLogs, $lanes);
        foreach ($lanes as $id => $lane) {
            $id = (string) $id;
            if (!$this->covers($lane->parentSessionId())) {
                continue;
            }
            self::$known[$id] = $lane->parentSessionId();
            if (isset($this->lanesOver[$id]) || ($lane->isActive() && !$lane->isSettled())) {
                continue;
            }
            $this->lanesOver[$id] = true;
            $this->ended($lane->parentSessionId(), $this->laneLogs[$id] ?? self::logOnCard((string) $lane->parentSessionId(), $id));
            unset($this->laneLogs[$id]);
            $directory = self::directoryOf($id);
            if ($directory !== null) {
                $this->over[$directory] ??= $this->now();
            }
        }
    }

    /** Whether a run is over whose log is still there. */
    public function waiting(): bool
    {
        return $this->over !== [];
    }

    /** Remove the logs of the runs that have been over for $seconds. */
    public function drop(float $seconds = 0.0): void
    {
        foreach ($this->over as $path => $since) {
            if ($this->now() - $since >= $seconds) {
                self::remove($path);
                unset($this->over[$path]);
            }
        }
    }

    /** The run that writes $log goes on, or another goes on with it. */
    private function goesOn(?string $log): void
    {
        if ($log !== null) {
            unset($this->over[$log], $this->over[\dirname($log)]);
        }
    }

    /** The log of background session $id by its run's card: one that was over before anybody followed it told nobody what it writes. */
    private static function logOnCard(string $parent, string $id): ?string
    {
        foreach (AgentRunCards::runs($parent) as $card) {
            if ($card['background'] === $id && $card['log'] !== '') {
                return $card['log'];
            }
        }

        return null;
    }

    private function now(): float
    {
        return $this->clock === null ? hrtime(true) / 1e9 : ($this->clock)();
    }

    private static function isRunsLog(string $log): bool
    {
        return SubAgentTranscriptLog::isLogPath($log) && !WorkflowRunId::isRun(basename(\dirname($log)));
    }

    private static function directoryOf(string $sessionId): ?string
    {
        $root = SubAgentTranscriptLog::defaultRoot();

        return $root === null || $sessionId === '' ? null : SubAgentTranscriptLog::directoryFor($sessionId, $root);
    }

    /** Remove a log and its directory when it was the last there, or a directory of logs. A link is not followed. */
    private static function remove(string $path): void
    {
        if (is_link($path) || is_link(\dirname($path))) {
            return;
        }
        if (str_ends_with($path, '.jsonl')) {
            @unlink($path);
            @rmdir(\dirname($path));

            return;
        }
        foreach (is_dir($path) ? (scandir($path) ?: []) : [] as $name) {
            if (str_ends_with($name, '.jsonl') && !is_link($path . '/' . $name)) {
                @unlink($path . '/' . $name);
            }
        }
        @rmdir($path);
    }
}
