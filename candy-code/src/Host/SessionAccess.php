<?php

declare(strict_types=1);

namespace SugarCraft\Code\Host;

use SugarCraft\Code\Session\EnhancedSessionStore;
use SugarCraft\Code\Session\SessionStore;
use SugarCraft\Plugins\Authorization\AccessPolicy;
use SugarCraft\Plugins\Authorization\Principal;

/**
 * Whose permissions work in one session runs under.
 *
 * A session a chat plugin has authorized somebody in is guarded from then on:
 * everything in it is done for one of the people authorized, or not at all.
 * This class knows whether it is guarded and who these people are, and
 * {@see SessionHost} asks it at every use. Work that waits keeps the
 * authorization id and nothing else, so what counts is the person's policy
 * when the work begins, and work of a person who is gone does not begin.
 *
 * In a session that was never authorized nothing here has a say.
 */
final class SessionAccess
{
    /** Whether the session is guarded, once that was found out; {@see UNREADABLE} when nobody can tell. */
    private bool|string|null $guarded = null;

    private const UNREADABLE = 'unreadable';

    private readonly SessionAuthorizations $people;

    /** @param bool $ephemeral the session has no stored row, so its flag lives here alone */
    private function __construct(
        private readonly string $sessionId,
        private readonly SessionStore|EnhancedSessionStore|null $store,
        private readonly bool $ephemeral,
    ) {
        $this->people = new SessionAuthorizations();
    }

    public static function of(string $sessionId, SessionStore|EnhancedSessionStore|null $store, bool $ephemeral): self
    {
        return new self($sessionId, $store, $ephemeral);
    }

    public function isGuarded(): bool
    {
        return $this->state() === true;
    }

    /**
     * Guard the session for good. False when that cannot be written down: the
     * session would come back unguarded, so nobody may be authorized in it.
     */
    public function guard(): bool
    {
        if ($this->isGuarded()) {
            return true;
        }
        if (!$this->ephemeral && $this->store !== null) {
            try {
                if (!$this->store->guardSession($this->sessionId)) {
                    return false;
                }
            } catch (\Throwable) {
                return false;
            }
        }
        $this->guarded = true;

        return true;
    }

    /**
     * @return array{0: SessionAuthorization, 1: ?SessionAuthorization}
     *
     * @see SessionAuthorizations::authorize()
     */
    public function authorize(Principal $principal, AccessPolicy $policy): array
    {
        if (!$this->isGuarded()) {
            throw new \LogicException('Nobody is authorized in a session that is not guarded.');
        }

        return $this->people->authorize($principal, $policy);
    }

    /** The person $authorizationId stands for, or null. */
    public function person(?string $authorizationId): ?SessionAuthorization
    {
        return $this->people->find($authorizationId);
    }

    /** Keep what was granted to a person ({@see SessionAuthorization::withGrants()}). */
    public function keep(SessionAuthorization $changed): void
    {
        $this->people->replace($changed);
    }

    /**
     * Why something may not be done for $authorizationId, or null. An id is
     * checked wherever one is given, so that a plugin that believes a session
     * guarded finds out that it is not.
     *
     * $fromChat says that a chat plugin asks. Where nobody can tell whether the
     * session is guarded, only a chat has to name a person: anybody else who
     * gets this far is the owner of this machine.
     */
    public function refusal(?string $authorizationId, bool $fromChat): ?AccessRefusal
    {
        if ($authorizationId !== null) {
            return $this->person($authorizationId) === null ? AccessRefusal::unknown() : null;
        }

        return $this->isGuarded() || ($fromChat && $this->state() === self::UNREADABLE) ? AccessRefusal::required() : null;
    }

    private function state(): bool|string
    {
        if ($this->guarded !== null) {
            return $this->guarded;
        }
        if ($this->ephemeral || $this->store === null) {
            return $this->guarded = false;
        }
        try {
            // Kept once found: only this host, which holds the session, guards it,
            // and a row deleted under an open session must not take the guard off.
            return $this->guarded = $this->store->isGuarded($this->sessionId) ?? self::UNREADABLE;
        } catch (\Throwable) {
            // The store is not answering, which says nothing about the session. Asked again next time.
            return true;
        }
    }
}
