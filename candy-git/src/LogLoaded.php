<?php

declare(strict_types=1);

namespace SugarCraft\Git;

use SugarCraft\Core\Msg;

/**
 * Async refresh arrival (P4-6a): the parsed log rows from the loop-side
 * logPromise, byte-identical to the synchronous log() output (empty rows
 * when the repository still has no commits).
 */
final class LogLoaded implements Msg
{
    public function __construct(
        public readonly array $rows,
        public readonly int $generation,
    ) {}
}
