<?php

declare(strict_types=1);

namespace SugarCraft\Code\Permissions;

use SugarCraft\Async\CancellationSource;

/**
 * The turns and workflow runs whose user refused a call with "Reject & stop"
 * (`x` in the terminal). What they ask from then on is refused without being
 * shown: the user has said that they are to end.
 *
 * The other soft stop, after the step under way, still shows its questions:
 * that step is to come to its end.
 */
final class StopAtRefusal
{
    /** What an agent is told whose question was not put to the user any more. */
    public const REFUSED_UNSEEN = 'the user refused an earlier call and asked for the work to stop, so nothing more is allowed; end your turn';

    /**
     * Keyed by the token that cancels the turn, so the mark ends with it.
     *
     * @var \WeakMap<CancellationSource, true>|null
     */
    private static ?\WeakMap $refused = null;

    /**
     * The user refuses the open question of $turn, which is to end with that:
     * said before the answer is given, by whoever asks $turn to stop as well.
     */
    public static function begin(CancellationSource $turn): void
    {
        self::$refused ??= new \WeakMap();
        self::$refused[$turn] = true;
    }

    public static function holds(?CancellationSource $turn): bool
    {
        return $turn !== null && isset(self::$refused[$turn]);
    }

    /** The closing stages of a stopped run start: they are not what the user refused, and ask again. */
    public static function end(?CancellationSource $turn): void
    {
        if (self::holds($turn)) {
            unset(self::$refused[$turn]);
        }
    }
}
