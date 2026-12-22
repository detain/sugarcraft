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
    public static function due(AgentLiveRegistry $live, string $id): bool
    {
        $last = self::$last[$live] ?? null;
        if ($last === null || $last['id'] !== $id || $last['over'] !== self::isOver($live, $id)) {
            return true;
        }
        if ($last['over'] && !$last['behind']) {
            return false;
        }

        // Half a tick of slack: a clock that is a hair early must not skip one.
        return abs($live->animatedNow() - $last['at']) >= self::EVERY_SECONDS - 0.05;
    }

    /** The view of run $id was read, and $gained something. */
    public static function read(AgentLiveRegistry $live, string $id, bool $gained): void
    {
        self::$last ??= new \WeakMap();
        self::$last[$live] = ['id' => $id, 'at' => $live->animatedNow(), 'over' => self::isOver($live, $id), 'behind' => $gained];
    }

    /** Whether the files of run $id may hold more than the view shows, with nobody writing to them any more. */
    public static function behind(AgentLiveRegistry $live, string $id): bool
    {
        $last = self::$last[$live] ?? null;

        return $last === null || $last['id'] !== $id || $last['over'] !== self::isOver($live, $id) || ($last['over'] && $last['behind']);
    }

    /** A run this registry does not know is a stored one. */
    private static function isOver(AgentLiveRegistry $live, string $id): bool
    {
        return $live->get($id)?->isFinished() !== false;
    }
}
