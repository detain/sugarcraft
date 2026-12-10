<?php

declare(strict_types=1);

namespace SugarCraft\Git;

use SugarCraft\Core\Msg;

/**
 * Async refresh arrival (P4-6a): the parsed status rows, including the
 * branch_summary pseudo-row, exactly as the synchronous lane produces them;
 * the App splits and clamps on arrival, mirroring refresh().
 */
final class StatusLoaded implements Msg
{
    public function __construct(
        public readonly array $rows,
        public readonly int $generation,
    ) {}
}
