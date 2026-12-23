<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Authorization;

/**
 * The most permissive permission mode a person's turn may run in, strictest first.
 *
 * The values are the host's own mode names. `dont-ask` and `bypass-permissions`
 * are left out on purpose: a ceiling that never asks is no ceiling.
 */
enum ModeCeiling : string
{
    case Plan = 'plan';
    case Default = 'default';
    case AcceptEdits = 'accept-edits';
    case Auto = 'auto';

    /** 0 for the strictest. */
    public function rank(): int
    {
        return (int) \array_search($this, self::cases(), true);
    }

    public function stricter(self $other): self
    {
        return $this->rank() <= $other->rank() ? $this : $other;
    }

    public function looser(self $other): self
    {
        return $this->rank() >= $other->rank() ? $this : $other;
    }
}
