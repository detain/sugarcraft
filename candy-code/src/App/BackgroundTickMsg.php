<?php

declare(strict_types=1);

namespace SugarCraft\Code\App;

use SugarCraft\Core\Msg;
use SugarCraft\Code\Chat;
use SugarCraft\Code\Permissions\SessionGrants;

/**
 * Internal Msg produced by the background-session poll subscription
 * (section 5 E4).
 *
 * `BackgroundSupervisor::tick()` is what promotes a silent child process to
 * `Stalled` and back, but nothing drives it: heartbeats arrive on the
 * supervisor's socket, not on the TUI's event loop, so without a periodic
 * wake-up a background session's status is only ever re-read by accident.
 * {@see Chat::subscriptions()} declares a tick subscription that emits this
 * Msg while - and only while - there is something to poll, and
 * {@see Chat::update()} turns it into the supervisor call plus a
 * status-change diff.
 *
 * The one flag is {@see $rewake}: a run that registers background work queues
 * a tick carrying it, and that tick re-queues itself while a stop waits on the
 * daemon, so each rung is answered on a short interval instead of one two-second
 * poll per rung. {@see $chain} names the rewake chain the tick belongs to, so
 * overlapping stops share one chain instead of each tick starting its own.
 *
 * With several tabs only the front one polls, but a run reports to the
 * conversation that started it. The shell says in {@see $openElsewhere} which
 * conversations the other tabs hold, so the front tab leaves their runs alone,
 * and then hands each of those tabs a tick of its own naming the runs that
 * moved ({@see $handed}). What those conversations have allowed comes along: it
 * answers the questions of their runs, which only the front tab puts.
 */
final class BackgroundTickMsg implements Msg
{
    /**
     * @param bool     $rewake true when this tick keeps itself alive while a stop is in
     *                         flight; the subscription's ticks carry false
     * @param int|null $chain  the rewake chain a re-queued tick continues; null on a
     *                         tick a stop or spawn queues
     * @param array<string, SessionGrants> $openElsewhere the conversations open in the other tabs, by session id
     * @param list<string> $handed the runs a tab behind the front one is told of; [] on every tick that polls
     */
    public function __construct(
        public readonly bool $rewake = false,
        public readonly ?int $chain = null,
        public readonly array $openElsewhere = [],
        public readonly array $handed = [],
    ) {
    }

    /** @param array<string, SessionGrants> $conversations */
    public function withOpenElsewhere(array $conversations): self
    {
        return new self($this->rewake, $this->chain, $conversations, $this->handed);
    }

    /** Whether the tab this tick reaches reports a run that conversation $parent started, null when none did. */
    public function reports(?string $parent): bool
    {
        return $parent === null || !isset($this->openElsewhere[$parent]);
    }
}
