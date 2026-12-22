<?php

declare(strict_types=1);

namespace SugarCraft\Code\App;

use SugarCraft\Core\Subscriptions;

/**
 * The subscriptions the shell last worked out, handed back after a message
 * that only moved the animation clock.
 *
 * The runtime asks for them after every message, and working them out looks
 * at the disk (whether another process handed over a background session).
 * Ten clock ticks a second must not do that, and cannot change the answer:
 * they start nothing and end nothing.
 *
 * One use per {@see allowOnce()}: the next message that is not a clock tick
 * works them out again.
 */
final class SubscriptionMemo
{
    private static ?\WeakReference $app = null;

    private static ?Subscriptions $last = null;

    private static bool $allowed = false;

    private static int $computed = 0;

    private function __construct()
    {
    }

    /** The message just handled moved only the clock: the next ask may be answered from the memo. */
    public static function allowOnce(): void
    {
        self::$allowed = true;
    }

    /**
     * The subscriptions of $app: the last ones when {@see allowOnce()} said
     * so and they were $app's, else $compute's.
     *
     * @param \Closure(): ?Subscriptions $compute
     */
    public static function of(App $app, \Closure $compute): ?Subscriptions
    {
        $reuse = self::$allowed && self::$app?->get() === $app;
        self::$allowed = false;
        if (!$reuse) {
            ++self::$computed;
            self::$last = $compute();
            self::$app = \WeakReference::create($app);
        }

        return self::$last;
    }

    /** How often they were worked out: the counter the suite proves the saving with. */
    public static function computed(): int
    {
        return self::$computed;
    }
}
