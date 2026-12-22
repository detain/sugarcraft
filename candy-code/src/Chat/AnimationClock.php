<?php

declare(strict_types=1);

namespace SugarCraft\Code\Chat;

use SugarCraft\Code\Agents\Live\AgentLinger;
use SugarCraft\Code\Agents\Live\AgentLiveRegistry;
use SugarCraft\Code\Agents\Live\AnimatedCells;
use SugarCraft\Code\App\AgentViewTail;
use SugarCraft\Code\App\AnimationTickMsg;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Subscriptions;

/**
 * The one clock behind everything on screen that moves by itself.
 *
 * ONE CADENCE. Spinners and elapsed figures step every {@see TICK_SECONDS}
 * in every state where work is running, and nothing ticks when none is.
 *  - During a turn the live pump's tick is the clock: it already wakes the
 *    loop every 0.1 s to look for events.
 *  - Outside a turn, while a delegated run, a background session, a workflow
 *    or a shell is running, {@see SUBSCRIPTION} is.
 *  - With only ended agents still listed, one tick at the moment the next
 *    one leaves ({@see LINGER_SUBSCRIPTION}).
 *  - With the view of a workflow run open that is over, one tick a second
 *    ({@see WATCH_SUBSCRIPTION}): a run can be resumed from anywhere, and
 *    only its files say so.
 * With the spinner held still (reduced motion, screen reader) only the whole
 * seconds move, so the tick drops to {@see STILL_TICK_SECONDS}.
 *
 * WHAT A TICK COSTS. It moves {@see AgentLiveRegistry}'s stored clock. The
 * App then asks {@see AnimatedCells::pending()} what that changed: nothing
 * keeps the frame on screen, a turned glyph or a new digit is written into
 * the frame already painted, and only a figure that outgrew its cells lays
 * the shell out again. The background-run poll keeps its own two seconds, and
 * a tick saves nothing and reads no file but the log of the run on screen
 * ({@see \SugarCraft\Code\App\AgentViewTail}). While a run is going, the
 * subscriptions are not worked out again after it either
 * ({@see \SugarCraft\Code\App\SubscriptionMemo}). When only a figure on
 * screen keeps the clock going (a `/bg` session, a shell) they are: no run
 * in the registry says when that work is over, so a tick may be what shows it.
 *
 * SUBSCRIBING A NEW VIEW. There is nothing to register, and a view must not
 * bring a timer of its own. Draw with the clock and the view moves with
 * everything else:
 *
 *     $live = $chat->agentLive();
 *     $glyph = AgentLiveRegistry::spinnerGlyph($live->spinnerFrame());
 *     $time = AnimatedCells::since($startedAt, $live->animatedNow(), $format);
 *
 * where `$startedAt` is a moment on the same clock and `$format` turns
 * seconds into one-cell characters. For an age that comes as a number of
 * seconds use {@see AnimatedCells::age()}. Three rules:
 *  - draw a figure of finished work as plain text, so it stands still;
 *  - do not keep a painted row that holds either across frames;
 *  - for "has this deadline passed" read {@see AgentLiveRegistry::passed()},
 *    and avoid {@see AgentLiveRegistry::now()} in a render: it works, but it
 *    lays the whole shell out again every second.
 * What arms the clock is the work: a run in the registry
 * ({@see AgentLiveRegistry::hasRunGoing()}), or a figure of running work on
 * screen ({@see AnimatedCells::countsWork()}).
 */
final class AnimationClock
{
    public const SUBSCRIPTION = 'code.animation';

    public const LINGER_SUBSCRIPTION = 'code.agent-linger';

    public const WATCH_SUBSCRIPTION = 'code.view-watch';

    /** Ten steps a second: smooth to the eye, and the live pump's own cadence. */
    public const TICK_SECONDS = 0.1;

    /** The cadence with the spinner held still. */
    public const STILL_TICK_SECONDS = 1.0;

    /** Added to a linger's end, so its one tick lands after it and not on it. */
    private const LINGER_MARGIN_SECONDS = 0.05;

    private function __construct()
    {
    }

    /**
     * $subscriptions with the tick a chat outside a turn needs, or unchanged
     * when nothing is running.
     */
    public static function arm(?Subscriptions $subscriptions, AgentLiveRegistry $live): ?Subscriptions
    {
        if ($live->hasRunGoing() || AnimatedCells::countsWork($live)) {
            return self::tick($subscriptions);
        }

        $left = AgentLinger::nextExpiry($live);

        return $left === null ? $subscriptions : ($subscriptions ?? new Subscriptions())->withTick(
            self::LINGER_SUBSCRIPTION,
            $left + self::LINGER_MARGIN_SECONDS,
            SteadyTick::producer(self::LINGER_SUBSCRIPTION, static fn (): Msg => new AnimationTickMsg()),
        );
    }

    /** $subscriptions with the clock going, whether or not anything runs. */
    public static function tick(?Subscriptions $subscriptions): Subscriptions
    {
        return ($subscriptions ?? new Subscriptions())->withTick(
            self::SUBSCRIPTION,
            AgentLiveRegistry::staticSpinner() ? self::STILL_TICK_SECONDS : self::TICK_SECONDS,
            SteadyTick::producer(self::SUBSCRIPTION, static fn (): Msg => new AnimationTickMsg()),
        );
    }

    /** $subscriptions with a tick a second, for a view whose run is over and may go on; as they are when the clock goes. */
    public static function watch(?Subscriptions $subscriptions): Subscriptions
    {
        return $subscriptions?->has(self::SUBSCRIPTION) === true ? $subscriptions : ($subscriptions ?? new Subscriptions())->withTick(
            self::WATCH_SUBSCRIPTION,
            AgentViewTail::WATCH_SECONDS,
            SteadyTick::producer(self::WATCH_SUBSCRIPTION, static fn (): Msg => new AnimationTickMsg()),
        );
    }
}
