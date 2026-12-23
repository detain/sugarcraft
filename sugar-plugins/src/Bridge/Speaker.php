<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Bridge;

use React\Promise\PromiseInterface;
use SugarCraft\Plugins\Authorization\AccessDecision;
use SugarCraft\Plugins\Authorization\AccessPolicy;
use SugarCraft\Plugins\Authorization\ApproveLevel;
use SugarCraft\Plugins\Authorization\PersonIdentity;
use SugarCraft\Plugins\Authorization\Place;
use SugarCraft\Plugins\Authorization\Principal;

/**
 * Somebody who was let in, for one message or click of theirs.
 *
 * Only {@see ServesPeople::admit()} makes one that counts. A face hands it to the router
 * in the actor array, under {@see KEY}. It says what the person may do as of now; what
 * counts is asked again when something is done for them.
 */
final class Speaker
{
    /** The key in the router's actor array. */
    public const KEY = 'speaker';

    public readonly Principal $principal;
    public readonly AccessPolicy $policy;

    /**
     * @param int                                    $ticket  counts up with every admission and removal
     * @param \Closure(): PromiseInterface<mixed> $recheck looks the person up again, the way they came in
     */
    public function __construct(
        public readonly PersonIdentity $person,
        public readonly Place $place,
        public readonly AccessDecision $decision,
        public readonly int $ticket,
        public readonly \Closure $recheck,
    ) {
        if ($decision->principal === null || $decision->policy === null) {
            throw new \LogicException('Only somebody who is allowed can speak.');
        }
        $this->principal = $decision->principal;
        $this->policy = $decision->policy;
    }

    /** The one in a router's actor array, or null. @param array<string, mixed> $actor */
    public static function in(array $actor): ?self
    {
        $speaker = $actor[self::KEY] ?? null;

        return $speaker instanceof self ? $speaker : null;
    }

    public function mayUse(string $command): bool
    {
        return \in_array($command, $this->policy->commands, true);
    }

    /** Whether they may answer the approval requests of everybody. */
    public function approvesAll(): bool
    {
        return $this->policy->approve === ApproveLevel::Any;
    }
}
