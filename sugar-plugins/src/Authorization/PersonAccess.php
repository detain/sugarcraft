<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Authorization;

/** What one lookup means for one person, in a direct message and in a room. */
final class PersonAccess
{
    public function __construct(
        public readonly AccessDecision $dm,
        public readonly AccessDecision $room,
    ) {
    }

    /** The same decision everywhere. */
    public static function everywhere(AccessDecision $decision): self
    {
        return new self($decision, $decision);
    }

    public function in(Place $place): AccessDecision
    {
        return $place === Place::Dm ? $this->dm : $this->room;
    }

    public function isAllowedAnywhere(): bool
    {
        return $this->dm->isAllowed() || $this->room->isAllowed();
    }

    public function sameRightsAs(self $other): bool
    {
        return $this->dm->sameRightsAs($other->dm) && $this->room->sameRightsAs($other->room);
    }
}
