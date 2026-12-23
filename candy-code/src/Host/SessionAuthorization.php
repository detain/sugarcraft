<?php

declare(strict_types=1);

namespace SugarCraft\Code\Host;

use SugarCraft\Code\Permissions\AccessValidity;
use SugarCraft\Code\Permissions\PolicyPathGrants;
use SugarCraft\Code\Permissions\SessionPermissionMemo;
use SugarCraft\Plugins\Authorization\AccessPolicy;
use SugarCraft\Plugins\Authorization\ApproveLevel;
use SugarCraft\Plugins\Authorization\Principal;

/**
 * One person a chat plugin has authorized in a session: who they are, what
 * they may do, and the "always" answers given for calls of theirs. Those are
 * nobody else's, which is why they are here and not on the session.
 */
final class SessionAuthorization
{
    private function __construct(
        public readonly string $id,
        public readonly Principal $principal,
        public readonly AccessPolicy $policy,
        public readonly SessionPermissionMemo $grants,
        public readonly PolicyPathGrants $policyGrants,
        public readonly AccessValidity $validity,
    ) {
    }

    /** A person nothing has been granted to yet, under an id nobody can guess. */
    public static function new(Principal $principal, AccessPolicy $policy): self
    {
        return new self(bin2hex(random_bytes(16)), $principal, $policy, SessionPermissionMemo::new(), PolicyPathGrants::new(), AccessValidity::new());
    }

    /**
     * The same person as they are described now. What was granted under another
     * policy is forgotten: it answered questions of that one. What was started
     * under it is over too, once {@see SessionAuthorizations} has put this one in its place.
     */
    public function described(Principal $principal, AccessPolicy $policy): self
    {
        return $policy->equals($this->policy)
            ? new self($this->id, $principal, $this->policy, $this->grants, $this->policyGrants, $this->validity)
            : new self($this->id, $principal, $policy, SessionPermissionMemo::new(), PolicyPathGrants::new(), AccessValidity::new());
    }

    public function withGrants(SessionPermissionMemo $grants, PolicyPathGrants $policyGrants): self
    {
        return new self($this->id, $this->principal, $this->policy, $grants, $policyGrants, $this->validity);
    }

    /** Whether this person's work would be judged differently now than as $before described them. */
    public function differsFrom(self $before): bool
    {
        return $this->principal->account !== $before->principal->account || !$this->policy->equals($before->policy);
    }

    /** Whether the person may use no tool and no command and answer nothing, as somebody who was removed. */
    public function allowsNothing(): bool
    {
        return $this->policy->tools === [] && $this->policy->commands === [] && $this->policy->approve === ApproveLevel::None;
    }

    /** What the person may answer, in the words the shortcuts of a chat's text are judged by. */
    public function approval(): ChatApproval
    {
        return ChatApproval::ofLevel($this->policy->approve);
    }

    /** Whether the policy lists the command $name. */
    public function allowsCommand(string $name): bool
    {
        return \in_array(strtolower($name), $this->policy->commands, true);
    }
}
