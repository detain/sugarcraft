<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Bridge;

use React\Promise\PromiseInterface;
use SugarCraft\Plugins\Authorization\AccessDecision;
use SugarCraft\Plugins\Authorization\PersonIdentity;
use SugarCraft\Plugins\Authorization\Place;

/**
 * A serve connection that does nothing for nobody: whatever starts, answers or stops work
 * in a session has to be done for a {@see Speaker}, through {@see actingFor()}. The same
 * call on this connection itself is refused.
 *
 * A router that finds this interface on its connection runs with access control on.
 */
interface ServesPeople extends ServeClient
{
    /**
     * Let somebody in who was found allowed just now.
     *
     * @param \Closure(): PromiseInterface<mixed> $recheck looks them up again, with the same consequences
     */
    public function admit(PersonIdentity $person, Place $place, AccessDecision $decision, \Closure $recheck): Speaker;

    /**
     * Take every right somebody has, in $place or everywhere: their running turn ends, and
     * what they left behind can do nothing any more. Speakers admitted before count no longer.
     */
    public function withdraw(PersonIdentity $person, ?Place $place = null): void;

    /** The connection on which everything is done for $who and under their permissions. */
    public function actingFor(Speaker $who): ServeClient;

    /** Whether the turn that was just cancelled ended because somebody's rights changed. Tells it once. */
    public function endedByAccess(string $sessionId): bool;
}
