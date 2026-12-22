<?php

declare(strict_types=1);

namespace SugarCraft\Code\Agents\Live;

use SugarCraft\Code\Agents\AgentManager;
use SugarCraft\Code\Agents\SubAgent;
use SugarCraft\Code\Background\BackgroundSession;
use SugarCraft\Code\Background\BackgroundSupervisor;
use SugarCraft\Code\Config\Settings\UiSettings;

/**
 * The one answer to "is this agent still listed?" for every agents view: the
 * Agents pane and the full dashboard, the in-transcript agent list, the strip
 * (`agents: ⠙ reviewer …`), the window chips, the session pane's agent rows,
 * the tab badge and the live-agent tiles.
 *
 * WHY ONE OWNER. Each view used to decide on its own, and the rules
 * disagreed: the strip kept a finished run 30 seconds, the pane dropped most
 * finished runs at once but kept a timed-out background session for the life
 * of the process and a foreground run's mirror row until the next turn was
 * dispatched, and the tiles closed the moment a run ended. So the same run
 * left one view and stayed in another. Here every finished, failed, stopped
 * or timed-out agent stays listed for {@see seconds()} after it ended, then
 * leaves every view on the same frame.
 *
 * THE CLOCK. Every check goes through the registry's threshold read
 * {@see AgentLiveRegistry::passed()}, never a clock: the registry's clock
 * moves only in `update()`, so a frame stays a pure function of state, and
 * the paint memo ({@see AgentLiveRegistry::paintedIsStale()}) repaints only
 * when a row actually ages out. Between turns one `code.agent-linger` tick
 * moves that clock at {@see nextExpiry()}.
 *
 * BACKGROUND SESSIONS. A session's end is not a registry frame unless it is
 * a background `Task` run, so the session's end is stamped here, on the
 * registry's clock, the first time {@see stampSettled()} sees a session it
 * saw working reach a final status (Completed, Failed, Stopped and TimedOut
 * alike). A session that was already over when this process first saw it
 * has no stamp and is not listed. One ledger per registry ({@see of()}),
 * like {@see BackgroundRunProjection}, so every App clone and every tab
 * reads the same stamps.
 *
 * DELIBERATELY MUTABLE, like the registry it reads: only `update()` paths
 * call {@see stampSettled()}; the views only read.
 */
final class AgentLinger
{
    /** The settings key carrying the linger, seconds. */
    public const SETTING_KEY = 'agentListLingerSeconds';

    /** How long a finished agent stays listed unless the setting says otherwise. */
    public const DEFAULT_SECONDS = 10;

    /** The longest linger the setting accepts: an hour. */
    public const MAX_SECONDS = 3600;

    /** @var \WeakMap<AgentLiveRegistry, self>|null */
    private static ?\WeakMap $byRegistry = null;

    /**
     * Background session id → null while it works, or the registry clock
     * when it was first seen over. In the order each was first seen, which
     * is spawn order, so a session keeps its slot while it lingers.
     *
     * @var array<string, ?float>
     */
    private array $sessions = [];

    private function __construct()
    {
    }

    /** The ledger belonging to $registry, made on first ask and gone with it. */
    public static function of(AgentLiveRegistry $registry): self
    {
        self::$byRegistry ??= new \WeakMap();

        return self::$byRegistry[$registry] ??= new self();
    }

    /**
     * The linger for this render, seconds: the setting through {@see clamp()}.
     * Also the settings schema's reader symbol for `agentListLingerSeconds`.
     */
    public static function seconds(): int
    {
        return self::clamp(UiSettings::int(self::SETTING_KEY));
    }

    /** The linger law, pure: below zero is zero (leave at once), above {@see MAX_SECONDS} is the maximum. */
    public static function clamp(int $raw): int
    {
        return max(0, min($raw, self::MAX_SECONDS));
    }

    /**
     * Whether a registry run is listed: always while it is queued or running,
     * and for $seconds after it finished. A finished run with no end time
     * never ages out. A linger of 0 drops a run the moment it finishes,
     * without waiting for the next clock move.
     *
     * @param int|null $seconds the linger; null reads the setting
     */
    public static function runListed(AgentLiveRegistry $live, AgentLiveState $state, ?int $seconds = null): bool
    {
        if (!$state->isFinished() || $state->finishedAt === null) {
            return true;
        }
        $seconds ??= self::seconds();

        return $seconds > 0 && !$live->passed($state->finishedAt + $seconds);
    }

    /**
     * Whether a run whose own row says it is over is still listed: only when
     * the registry holds a FINISHED state for it that is inside its linger.
     * An agent-manager row (a foreground run's mirror, a workflow agent)
     * shares its id with its registry run, so this is how both halves of the
     * Agents pane age out on the same frame as the strip. A run the registry
     * never heard of leaves at once.
     */
    public static function endedRunListed(AgentLiveRegistry $live, ?AgentLiveState $state, ?int $seconds = null): bool
    {
        return $state !== null && $state->isFinished() && self::runListed($live, $state, $seconds);
    }

    /**
     * The runs of roster agent $agentName the Agents pane lists, one row each
     * in creation order: every run still going, and each ended one inside its
     * linger ({@see endedRunListed()}).
     *
     * @return list<SubAgent>
     */
    public static function runsOf(AgentManager $manager, string $agentName, ?AgentLiveRegistry $live, ?int $seconds = null): array
    {
        $runs = [];
        foreach ($manager->subAgentsOf($agentName) as $run) {
            if (self::subAgentListed($run, $live, $seconds)) {
                $runs[] = $run;
            }
        }

        return $runs;
    }

    /**
     * The runs that get a tile in the live-agent column, in creation order:
     * each one that has printed something and is still going
     * ({@see AgentManager::liveRuns()}), or ended inside its linger, so a tile
     * shows how its run ended before it closes.
     *
     * @return list<SubAgent>
     */
    public static function tileRuns(?AgentManager $manager, AgentLiveRegistry $live, ?int $seconds = null): array
    {
        $runs = [];
        foreach ($manager?->runs() ?? [] as $run) {
            if ($run->output !== '' && self::subAgentListed($run, $live, $seconds)) {
                $runs[] = $run;
            }
        }

        return $runs;
    }

    /**
     * The dismissals still worth keeping: those of runs one of $registries
     * still lists. A dismissed run that left the registry, or whose linger is
     * over, is listed nowhere anyway.
     *
     * @param array<string, true> $dismissed
     *
     * @return array<string, true>
     */
    public static function keepDismissed(array $dismissed, AgentLiveRegistry ...$registries): array
    {
        $seconds = self::seconds();
        $kept = [];
        foreach ($dismissed as $id => $_) {
            foreach ($registries as $live) {
                $state = $live->get((string) $id);
                if ($state !== null && self::runListed($live, $state, $seconds)) {
                    $kept[(string) $id] = true;
                    break;
                }
            }
        }

        return $kept;
    }

    /**
     * Seconds until the next listed row ages out (a finished registry run or
     * an ended background session inside its linger), on the registry's
     * stored clock, or null when none is waiting to. The chat arms one tick
     * for that moment ({@see \SugarCraft\Code\Chat\AnimationClock}), so an
     * ended agent costs nothing while it is listed, and an idle session pays
     * nothing at all.
     */
    public static function nextExpiry(AgentLiveRegistry $live): ?float
    {
        $seconds = self::seconds();
        if ($seconds === 0) {
            return null;
        }
        $ends = array_filter(self::of($live)->sessions, static fn (?float $endedAt): bool => $endedAt !== null);
        foreach ($live->all() as $state) {
            if ($state->isFinished() && $state->finishedAt !== null) {
                $ends[] = $state->finishedAt;
            }
        }
        $waiting = array_filter($ends, static fn (float $endedAt): bool => !$live->passed($endedAt + $seconds));

        return $waiting === [] ? null : max(0.0, min($waiting) + $seconds - $live->animatedNow());
    }

    /**
     * Note which background sessions are working and stamp, on the registry's
     * clock, the end of each one seen working before that is now over. Called
     * from the update path on every background poll; a stamp whose linger is
     * over is forgotten, so the ledger holds only working and lingering
     * sessions, and the lingering ones are held against the supervisor's
     * prune ({@see BackgroundSupervisor::holdListed()}).
     */
    public function stampSettled(AgentLiveRegistry $live, ?BackgroundSupervisor $supervisor): void
    {
        if ($supervisor === null) {
            return;
        }

        $active = $supervisor->activeSessions();
        foreach ($active as $id => $session) {
            if (!$session->isSettled() && !\array_key_exists($id, $this->sessions)) {
                $this->sessions[$id] = null;
            }
        }

        $now = null;
        $seconds = self::seconds();
        foreach ($this->sessions as $id => $endedAt) {
            if ($endedAt !== null) {
                if ($live->passed($endedAt + $seconds)) {
                    unset($this->sessions[$id]);
                }

                continue;
            }
            $session = $active[$id] ?? $supervisor->session($id);
            if ($session !== null && !$session->isSettled()) {
                continue;
            }
            // A fresh clock: the registry's stored one can be minutes old
            // after an idle gap, and a stamp that old would age out at once.
            if ($now === null) {
                $live->advance();
                $now = $live->now();
            }
            $this->sessions[$id] = $now;
        }

        // The supervisor's prune must not take a row this ledger still lists.
        $supervisor->holdListed($this, array_map('strval', array_keys(array_filter($this->sessions, static fn (?float $endedAt): bool => $endedAt !== null))));
    }

    /**
     * Whether background session $session is listed: always while it works,
     * and for the linger after its stamped end. A session over before this
     * process saw it work has no stamp, and is not listed.
     */
    public function sessionListed(AgentLiveRegistry $live, BackgroundSession $session, ?int $seconds = null): bool
    {
        if (!$session->isSettled()) {
            return true;
        }
        $endedAt = $this->sessions[$session->id] ?? null;
        if ($endedAt === null) {
            return false;
        }
        $seconds ??= self::seconds();

        return $seconds > 0 && !$live->passed($endedAt + $seconds);
    }

    /**
     * The background sessions the agents views list, in spawn order: the
     * working ones and the ended ones inside their linger — including a
     * Completed, Failed or Stopped one the supervisor no longer counts as
     * active, so it shows how it ended for the linger like any other run.
     *
     * @return list<BackgroundSession>
     */
    public function listedSessions(AgentLiveRegistry $live, BackgroundSupervisor $supervisor, ?int $seconds = null): array
    {
        $seconds ??= self::seconds();
        $active = $supervisor->activeSessions();
        $listed = [];
        foreach ($this->sessions as $id => $_) {
            $session = $active[$id] ?? $supervisor->session((string) $id);
            if ($session !== null && $this->sessionListed($live, $session, $seconds)) {
                $listed[(string) $id] = $session;
            }
        }
        // Sessions spawned since the last poll are not in the ledger yet;
        // they are the newest, so they go last.
        foreach ($active as $id => $session) {
            if (!isset($listed[$id]) && !\array_key_exists($id, $this->sessions) && !$session->isSettled()) {
                $listed[$id] = $session;
            }
        }

        return array_values($listed);
    }

    /** Whether a manager row is listed: still going, or ended inside its registry run's linger. */
    public static function subAgentListed(SubAgent $run, ?AgentLiveRegistry $live, ?int $seconds): bool
    {
        if (!$run->isComplete() && !$run->isStopped()) {
            return true;
        }

        return $live !== null && self::endedRunListed($live, $live->get($run->id), $seconds);
    }
}
