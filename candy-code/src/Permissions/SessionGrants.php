<?php

declare(strict_types=1);

namespace SugarCraft\Code\Permissions;

use SugarCraft\Code\Backend\PendingAsk;
use SugarCraft\Code\Background\BackgroundSession;

/**
 * What one conversation has allowed for its session, as asked about for the
 * background runs it started: the tab in front puts their questions, whichever
 * tab the conversation is open in.
 */
final readonly class SessionGrants
{
    /**
     * @param ?string             $sessionId the stored conversation, null for one that is not stored
     * @param array<string, bool> $grants
     */
    public function __construct(
        public ?string $sessionId,
        private array $grants,
        private ?PolicyPathGrants $policy,
        private ?string $root,
    ) {
    }

    /**
     * Whether what is allowed here holds for $run too: this conversation
     * started it, in this directory. In another one, such as a worktree, the
     * same words name other files.
     */
    public function holdFor(BackgroundSession $run): bool
    {
        $root = $this->root === null ? false : \realpath($this->root);

        return $this->sessionId !== null
            && $run->parentSessionId() === $this->sessionId
            && $root !== false && \realpath($run->workingDirectory) === $root;
    }

    public function answer(PendingAsk $ask): bool
    {
        return PolicyGrantDecision::autoAnswers($ask, $this->grants, $this->policy, $this->root);
    }
}
