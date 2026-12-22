<?php

declare(strict_types=1);

namespace SugarCraft\Code\Agents;

/**
 * One width for several pools that work at the same time: the items of a map
 * each dispatch on a pool of their own, and `maxConcurrent` counts the agents
 * of the stage.
 *
 * It keeps no tally of its own, which a killed worker or a dropped pool could
 * leave too high: it asks the pools that are still alive.
 */
final class AgentSeats
{
    /** @var \WeakMap<AgentWorkerPool, true> */
    private \WeakMap $pools;

    public function __construct(private readonly int $width)
    {
        if ($width < 1) {
            throw new \InvalidArgumentException("a stage needs at least one seat, got {$width}");
        }
        $this->pools = new \WeakMap();
    }

    public function join(AgentWorkerPool $pool): void
    {
        $this->pools[$pool] = true;
    }

    /** Whether one more agent may start now. */
    public function free(): bool
    {
        $taken = 0;
        foreach ($this->pools as $pool => $joined) {
            $taken += $pool->activeCount();
        }

        return $taken < $this->width;
    }
}
