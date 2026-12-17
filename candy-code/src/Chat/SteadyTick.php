<?php

declare(strict_types=1);

namespace SugarCraft\Code\Chat;

/**
 * One producer closure per subscription id, kept for the life of the
 * process, so a tick declared again on every reconcile keeps its cadence.
 *
 * WHY. sugar-core's `Program` reconciles subscriptions after every Msg and
 * compares each one by kind, params and the producer's object id: a
 * different producer is a different subscription, so its timer is cancelled
 * and armed again from zero. `Chat::subscriptions()` used to write each
 * producer as a fresh `static fn` on every call. While a turn runs, the
 * tool-event pump dispatches a Msg every 0.1 s, so a two-second tick armed
 * beside it was restarted before it could ever fire. The background poll is
 * such a tick: a sub-agent that started, or finished, during a long turn
 * went unnoticed until the turn ended and the Msgs stopped.
 *
 * ONLY FOR PRODUCERS THAT CAPTURE NOTHING. The first closure given for an
 * id is the one every later call gets, so a producer that read `$this` or a
 * `use` variable would keep producing from the first call's values. Such a
 * closure is refused. A producer that needs an object (a watcher, a
 * backend) takes it as its argument through {@see bound()}, which keeps one
 * producer per object instead.
 */
final class SteadyTick
{
    /** @var array<string, \Closure> */
    private static array $producers = [];

    /** @var \WeakMap<object, array<string, \Closure>>|null */
    private static ?\WeakMap $bound = null;

    private function __construct()
    {
    }

    /**
     * The producer kept for $id: $produce itself the first time, the same
     * closure on every later call.
     *
     * @throws \InvalidArgumentException when $produce is bound to an object or captures variables
     */
    public static function producer(string $id, \Closure $produce): \Closure
    {
        if (isset(self::$producers[$id])) {
            return self::$producers[$id];
        }
        self::refuseCaptures($id, $produce);

        return self::$producers[$id] = $produce;
    }

    /**
     * The producer kept for $id and $owner: one that calls $produce with
     * $owner, the same closure for as long as $owner lives. It holds $owner
     * only weakly, so a dropped backend or watcher is not kept alive by its
     * tick, and it produces nothing once $owner is gone.
     *
     * @template T of object
     * @param T                                        $owner
     * @param \Closure(T): ?\SugarCraft\Core\Msg $produce
     * @throws \InvalidArgumentException when $produce is bound to an object or captures variables
     */
    public static function bound(string $id, object $owner, \Closure $produce): \Closure
    {
        self::$bound ??= new \WeakMap();
        $kept = self::$bound[$owner] ?? [];
        if (isset($kept[$id])) {
            return $kept[$id];
        }
        self::refuseCaptures($id, $produce);
        $weak = \WeakReference::create($owner);
        $kept[$id] = static function () use ($weak, $produce): ?\SugarCraft\Core\Msg {
            $owner = $weak->get();

            return $owner === null ? null : $produce($owner);
        };
        self::$bound[$owner] = $kept;

        return $kept[$id];
    }

    /** @throws \InvalidArgumentException when $produce is bound to an object or captures variables */
    private static function refuseCaptures(string $id, \Closure $produce): void
    {
        $reflection = new \ReflectionFunction($produce);
        if ($reflection->getClosureThis() !== null || $reflection->getClosureUsedVariables() !== []) {
            throw new \InvalidArgumentException("The producer for {$id} captures state; only a static closure that captures nothing can be kept.");
        }
    }
}
