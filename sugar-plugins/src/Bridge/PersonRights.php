<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Bridge;

use React\Promise\PromiseInterface;
use SugarCraft\Plugins\Authorization\AccessPolicy;
use SugarCraft\Plugins\Authorization\ApproveLevel;
use SugarCraft\Plugins\Authorization\ModeCeiling;
use SugarCraft\Plugins\Authorization\Place;
use SugarCraft\Plugins\Authorization\Principal;

/** What the host was last told about one person in one session. */
final class PersonRights
{
    /**
     * @param PromiseInterface<string>               $id      the host's authorization id
     * @param \Closure(): PromiseInterface<mixed> $recheck {@see Speaker::$recheck}
     */
    public function __construct(
        public readonly Principal $principal,
        public readonly AccessPolicy $policy,
        public readonly Place $place,
        public readonly PromiseInterface $id,
        public readonly \Closure $recheck,
    ) {
    }

    public function areOf(Principal $principal, AccessPolicy $policy): bool
    {
        return $this->principal->toArray() === $principal->toArray() && $this->policy->equals($policy);
    }

    /** The host has no call to forget a person, so they stay, and may do nothing. */
    public static function none(): AccessPolicy
    {
        return new AccessPolicy([], [], ModeCeiling::Plan, [], ApproveLevel::None);
    }

    public function isNothing(): bool
    {
        return $this->policy->equals(self::none());
    }
}
