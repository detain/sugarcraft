<?php

declare(strict_types=1);

namespace SugarCraft\Top\State;

/**
 * Outcome of reading a tree-state file.
 *
 * Mirrors the sibling {@see \SugarCraft\Top\Config\LoadResult} and btop's
 * `load_warnings`: the state is always usable — empty when the file was not —
 * and every problem with the file arrives as one startup warning naming the
 * path, never as an exception. The state is a convenience; a broken
 * convenience file must not brick startup.
 */
final class TreeStateLoadResult
{
    /** @param list<string> $warnings */
    public function __construct(
        public readonly TreeState $state,
        public readonly array $warnings,
    ) {
    }
}
