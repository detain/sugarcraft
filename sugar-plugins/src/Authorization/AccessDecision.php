<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Authorization;

/** The answer for one person in one kind of place. */
final class AccessDecision
{
    /** @param list<string> $profiles names of the profiles that were merged into the policy */
    private function __construct(
        public readonly AccessOutcome $outcome,
        public readonly AccessReason $reason,
        public readonly ?Principal $principal,
        public readonly ?AccessPolicy $policy,
        public readonly array $profiles,
        public readonly ?AuthorizerFailure $failure,
    ) {
    }

    /** @param list<string> $profiles */
    public static function allow(Principal $principal, AccessPolicy $policy, array $profiles): self
    {
        return new self(AccessOutcome::Allowed, AccessReason::Granted, $principal, $policy, $profiles, null);
    }

    public static function refuse(AccessReason $reason): self
    {
        return new self(AccessOutcome::Refused, $reason, null, null, [], null);
    }

    /** @param null|AuthorizerFailure $failure null when something else than the authorizer failed */
    public static function unavailable(?AuthorizerFailure $failure): self
    {
        return new self(AccessOutcome::Unavailable, AccessReason::LookupFailed, null, null, [], $failure);
    }

    /** True only with a principal and a policy at hand. */
    public function isAllowed(): bool
    {
        return $this->outcome === AccessOutcome::Allowed && $this->principal !== null && $this->policy !== null;
    }

    /** Whether a turn started under $other could go on under this decision unchanged. */
    public function sameRightsAs(self $other): bool
    {
        if (!$this->isAllowed() || !$other->isAllowed()) {
            return $this->isAllowed() === $other->isAllowed();
        }

        return $this->principal->account === $other->principal->account && $this->policy->equals($other->policy);
    }
}
