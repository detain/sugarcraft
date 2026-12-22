<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tools;

use SugarCraft\Code\Agents\PathJailConfig;

/**
 * A file tool whose reach outside the workspace root can be widened by
 * {@see ExtraRoots}. The engine rebinds the running agent's `jailAllow`
 * through it for a run that has no worktree; a run that has one gets the same
 * patterns through its jail ({@see AcceptsWorktreeJail}).
 */
interface AcceptsExtraRoots
{
    /** The places outside the root this tool reaches, or null for none. */
    public function extraRoots(): ?ExtraRoots;

    /**
     * A copy holding $grants as the running agent's, in place of any this
     * tool carried — a delegated run must not inherit its parent's.
     */
    public function withJailGrants(PathJailConfig $grants, string $root): static;
}
