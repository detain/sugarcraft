<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Data;

/**
 * Anything a panel can read a current value from.
 *
 * Sources are pull-based by contract: the dashboard tick decides WHEN to read,
 * and a source only answers when asked. Nothing in this family arms timers or
 * spawns loops — that would duplicate the module refresh cadence that already
 * owns scheduling.
 */
interface DataSource
{
    /**
     * The value as of now. Implementations decide what "now" means: a frozen
     * constant, a cached probe, or a fold over other sources.
     */
    public function fetch(): mixed;
}
