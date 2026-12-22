<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tools\Concerns;

use SugarCraft\Code\Agents\PathJailConfig;
use SugarCraft\Code\Tools\ExtraRoots;

/**
 * The one implementation of {@see \SugarCraft\Code\Tools\AcceptsExtraRoots},
 * for tools with a promoted `$extraRoots` property. It rebuilds the tool the
 * way {@see RebindsWorktreeJail} does, and for the reason given there.
 */
trait RebindsExtraRoots
{
    public function extraRoots(): ?ExtraRoots
    {
        return $this->extraRoots;
    }

    public function withJailGrants(PathJailConfig $grants, string $root): static
    {
        return new self(...array_replace(get_object_vars($this), [
            'extraRoots' => ($this->extraRoots ?? ExtraRoots::new($root))->withGrants($grants),
        ]));
    }
}
