<?php

declare(strict_types=1);

namespace SugarCraft\Git;

use SugarCraft\Core\Msg;

/**
 * Async refresh arrival (P4-6a): the parsed branch rows from the loop-side
 * branchesPromise, byte-identical to the synchronous branches() output.
 */
final class BranchesLoaded implements Msg
{
    public function __construct(
        public readonly array $rows,
        public readonly int $generation,
    ) {}
}
