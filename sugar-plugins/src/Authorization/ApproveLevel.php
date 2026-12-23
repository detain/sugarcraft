<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Authorization;

/** Whose approval requests a person may answer, lowest first. */
enum ApproveLevel : string
{
    case None = 'none';
    /** Requests raised by their own turns. */
    case Own = 'own';
    case Any = 'any';

    /** 0 for the lowest. */
    public function rank(): int
    {
        return (int) \array_search($this, self::cases(), true);
    }

    public function higher(self $other): self
    {
        return $this->rank() >= $other->rank() ? $this : $other;
    }
}
