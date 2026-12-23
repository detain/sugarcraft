<?php

declare(strict_types=1);

namespace SugarCraft\Code\Agents\Live;

use SugarCraft\Code\Agents\AgentManager;
use SugarCraft\Code\Agents\SubAgent;
use SugarCraft\Code\Events\SubAgentActivity;
use SugarCraft\Code\Lang;

/**
 * Closes the delegated runs whose end never reached the parent, when the turn
 * that started them ends, so no view lists them as working forever.
 *
 * WHY RUNS ARE ORPHANED. A foreground `Task` run reports to the parent through
 * activity frames, and its `finished` frame is its only way out of the live
 * registry. Three things lose that frame: the live pump drops a beat whose
 * turn is no longer the current one (Esc, a cancelled turn, a newer turn); a
 * superseded settled queue is dropped whole; and a queued member whose batch
 * was cancelled before its slot opened never sends the `started` frame that
 * would replace its placeholder. Without this class such a run stayed
 * "running" on the strip, the window chips and the `agents:` row until the
 * process exited.
 *
 * WHAT IT CLOSES. Only the runs the ending turn's own frames named
 * ({@see applyTurnBeats()}): each is noted under its session and its turn's
 * generation, so a follow-up run, a background run, another tab's run and a
 * run of the turn that starts on the same message are not this turn's to
 * close.
 * Each gets a synthesized `finished` frame with the cancelled outcome, on the
 * registry's clock, so it then lingers like any other ended run
 * ({@see AgentLinger}); its agent-manager mirror row is stopped with it.
 *
 * A FOLLOW-UP RUN has no turn. Its process ending is its end, so its frames
 * go through {@see followUp()}, which closes what they left open then.
 *
 * THE TRUE END STILL WINS. A real `finished` frame that arrives after its turn
 * ended ({@see lateFinishes()}) replaces the synthesized end, so a run that
 * really completed just after Esc reads as completed, not cancelled.
 *
 * DELIBERATELY MUTABLE, one per registry ({@see of()}), like
 * {@see BackgroundRunProjection}: every clone of the chat and every tab reads
 * the same notes. Only `update()` paths call it.
 */
final class OrphanedRuns
{
    /** Lang key of the error a closed run carries. */
    public const REASON = 'agents.run.closed_turn_ended';

    /** @var \WeakMap<AgentLiveRegistry, self>|null */
    private static ?\WeakMap $byRegistry = null;

    /**
     * Run id → the session and generation of the turn whose frames named it,
     * while the run has not finished.
     *
     * @var array<string, array{0: string, 1: int}>
     */
    private array $turnRuns = [];

    /**
     * Run ids this closed, whose real `finished` frame may still arrive.
     *
     * @var array<string, true>
     */
    private array $closed = [];

    private function __construct()
    {
    }

    /** The notes kept for $registry, made on first ask and gone with it. */
    public static function of(AgentLiveRegistry $registry): self
    {
        self::$byRegistry ??= new \WeakMap();

        return self::$byRegistry[$registry] ??= new self();
    }

    /**
     * Fold a turn's beats into $live, noting each run as the turn's own.
     *
     * The registry's clock is read first: on the settled-queue path no tick
     * advanced it, and a `finished` frame stamped with a clock minutes old
     * would leave the lists on the next tick instead of lingering.
     *
     * @param iterable<SubAgentActivity> $beats
     * @param int $generation the generation of the turn the beats belong to
     */
    public function applyTurnBeats(AgentLiveRegistry $live, iterable $beats, ?string $sessionId, int $generation): void
    {
        $live->advance();
        foreach ($beats as $beat) {
            $live->apply($beat);
            if ($live->get($beat->id)?->isFinished() === true) {
                unset($this->turnRuns[$beat->id]);
            } elseif ($beat->op !== SubAgentActivity::OP_FINISHED) {
                $this->turnRuns[$beat->id] = [$sessionId ?? '', $generation];
            }
        }
    }

    /**
     * Close every run the turn $generation of session $sessionId started that
     * has not finished, and stop its mirror row. Called at the edge where that
     * turn ends, after every real frame of it was folded — even when the same
     * message starts the next turn.
     *
     * @return int how many runs were closed
     */
    public function close(AgentLiveRegistry $live, ?AgentManager $manager, ?string $sessionId, int $generation): int
    {
        $live->advance();
        $closed = 0;
        foreach ($this->turnRuns as $id => [$session, $turn]) {
            if ($session !== ($sessionId ?? '') || $turn !== $generation) {
                continue;
            }
            unset($this->turnRuns[$id]);
            $state = $live->get((string) $id);
            if ($state === null || $state->isFinished()) {
                continue;
            }
            self::end($live, $manager, $state, SubAgentActivity::OUTCOME_CANCELLED, Lang::t(self::REASON));
            $this->closed[(string) $id] = true;
            $closed++;
        }

        // A closed run the registry has since forgotten can no longer be corrected.
        foreach (array_keys($this->closed) as $id) {
            if ($live->get((string) $id) === null) {
                unset($this->closed[$id]);
            }
        }

        return $closed;
    }

    /**
     * Fold the `finished` frames among $events that arrived after their turn
     * ended — everything else in them is stale and stays dropped. A run this
     * class closed takes the end it really reported in place of the
     * synthesized one; any other run finishes as the frame says. Its mirror
     * row, and the child session it is stored as, follow the same frame.
     *
     * @param iterable<mixed> $events
     */
    public function lateFinishes(AgentLiveRegistry $live, ?AgentManager $manager, iterable $events): void
    {
        foreach ($events as $event) {
            if (!$event instanceof SubAgentActivity || $event->op !== SubAgentActivity::OP_FINISHED) {
                continue;
            }
            $closed = isset($this->closed[$event->id]);
            if (!$closed && $live->get($event->id)?->isFinished() === true) {
                // Its end already landed on time: a replay, not news.
                continue;
            }
            unset($this->closed[$event->id], $this->turnRuns[$event->id]);

            $row = $manager?->subAgent($event->id);
            if ($closed && $row !== null && $manager !== null && $manager->isProjected($event->id) && $row->isStopped()) {
                // Back to running for one fold, so the mirror settles on the
                // real outcome exactly as an on-time frame would have.
                $row->status = SubAgent::STATUS_RUNNING;
                $row->error = null;
            }
            $event = $manager?->projectRemoteSubAgent($event) ?? $event;

            if ($closed) {
                $live->amendEnd($event);
            } else {
                $live->advance();
                $live->apply($event);
            }
        }
    }

    /**
     * The two ends of a follow-up run's feed: one takes its frames, the other
     * says its process is gone and why, and ends every run the frames opened
     * and did not finish. Without that a follow-up that was killed stayed
     * "running", with the animation clock, for the life of the session.
     *
     * @return array{0: \Closure(SubAgentActivity): void, 1: \Closure(string): void}
     */
    public static function followUp(AgentLiveRegistry $live, ?AgentManager $manager): array
    {
        $open = [];

        return [
            static function (SubAgentActivity $activity) use ($live, $manager, &$open): void {
                $live->apply($manager?->projectRemoteSubAgent($activity) ?? $activity);
                $open[$activity->id] = true;
            },
            static function (string $why) use ($live, $manager, &$open): void {
                $live->advance();
                foreach (array_keys($open) as $id) {
                    $state = $live->get((string) $id);
                    if ($state !== null && !$state->isFinished()) {
                        self::end($live, $manager, $state, SubAgentActivity::OUTCOME_FAILED, $why);
                    }
                }
                $open = [];
            },
        ];
    }

    /** End $state's run in $live as $outcome, and stop its mirror row. */
    private static function end(AgentLiveRegistry $live, ?AgentManager $manager, AgentLiveState $state, string $outcome, string $why): void
    {
        $live->apply(self::closingFrame($state, $outcome, $why));
        $manager?->unkeptRuns()->ended($state->parentSessionId, $state->transcriptLog);
        $row = $manager?->subAgent($state->id);
        if ($row !== null && $manager !== null && $manager->isProjected($state->id) && !$row->isComplete() && !$row->isStopped()) {
            $row->status = SubAgent::STATUS_STOPPED;
            $row->error = $why;
            $row->completedAt = new \DateTimeImmutable();
        }
    }

    /** The `finished` frame that closes $state's run, whose own never came. */
    private static function closingFrame(AgentLiveState $state, string $outcome, string $why): SubAgentActivity
    {
        return new SubAgentActivity(
            SubAgentActivity::OP_FINISHED,
            $state->id,
            $state->name,
            '',
            $state->seq + 1,
            '',
            parentCallId: $state->parentCallId,
            parentAgentId: $state->parentAgentId,
            description: $state->description,
            outcome: $outcome,
            error: $why,
            parentSessionId: $state->parentSessionId === '' ? null : $state->parentSessionId,
        );
    }
}
