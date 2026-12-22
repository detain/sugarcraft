<?php

declare(strict_types=1);

namespace SugarCraft\Code\App;

use SugarCraft\Code\Agents\Live\AgentLiveRegistry;

/**
 * When the open Agent View reads its run's files again.
 *
 * The view has no timer of its own: it reads on the clock that moves
 * everything else ({@see \SugarCraft\Code\Chat\AnimationClock}), at most once
 * per {@see EVERY_SECONDS} while the run goes, and not at all once the run is
 * over and its log read to the end. Until then {@see behind()} keeps the
 * clock going, also when no work does.
 *
 * Whoever asks says whether the run is over: a run that another candy-code or
 * a daemon drives is none this process holds, and its own files say it.
 *
 * Kept per registry rather than on the App, whose every new instance is a new
 * frame.
 */
final class AgentViewTail
{
    /** A log grows by a line per tool step, so half the clock's own cadence is enough. */
    public const EVERY_SECONDS = 0.2;

    /** @var \WeakMap<AgentLiveRegistry, array{id: string, at: float, over: bool, behind: bool}>|null */
    private static ?\WeakMap $last = null;

    private function __construct()
    {
    }

    /** The view was opened on another run, or on this one again. */
    public static function opened(AgentLiveRegistry $live): void
    {
        if (self::$last !== null) {
            unset(self::$last[$live]);
        }
    }

    /** Whether the view of run $id is to be read on this tick. */
    public static function due(AgentLiveRegistry $live, string $id, bool $over): bool
    {
        $last = self::$last[$live] ?? null;
        if ($last === null || $last['id'] !== $id || $last['over'] !== $over) {
            return true;
        }
        if ($over && !$last['behind']) {
            return false;
        }

        // Half a tick of slack: a clock that is a hair early must not skip one.
        return abs($live->animatedNow() - $last['at']) >= self::EVERY_SECONDS - 0.05;
    }

    /** The view of run $id was read, and $gained something; $over is what is known of the run since. */
    public static function read(AgentLiveRegistry $live, string $id, bool $gained, bool $over): void
    {
        self::$last ??= new \WeakMap();
        self::$last[$live] = ['id' => $id, 'at' => $live->animatedNow(), 'over' => $over, 'behind' => $gained];
    }

    /** Whether the files of run $id may hold more than the view shows, with no work of this process to keep the clock going. */
    public static function behind(AgentLiveRegistry $live, string $id, bool $over): bool
    {
        $last = self::$last[$live] ?? null;

        return $last === null || $last['id'] !== $id || $last['over'] !== $over
            || ($over ? $last['behind'] : $live->get($id)?->isFinished() !== false);
    }
}
