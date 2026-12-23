<?php

declare(strict_types=1);

namespace SugarCraft\Code\Host;

use SugarCraft\Async\CancellationSource;
use SugarCraft\Code\Backend\PendingAsk;
use SugarCraft\Code\Commands\Specs\BuiltInCommands;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Permissions\AccessScope;
use SugarCraft\Code\Session\EnhancedSessionStore;
use SugarCraft\Code\Session\SessionStore;
use SugarCraft\Code\Tools\BuiltIn\PlanExitTool;
use SugarCraft\Plugins\Authorization\AccessPolicy;
use SugarCraft\Plugins\Authorization\ApproveLevel;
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

    /**
     * For whom each turn holds the session, by its cancellation token. A token
     * that is not here belongs to nobody, and nobody's turn is anybody's own.
     *
     * @var \WeakMap<CancellationSource, string>
     */
    private \WeakMap $turns;

    /**
     * In whose turn each open question came up. One that is not here came up
     * in nobody's, and only somebody who may answer for all answers it.
     *
     * @var \WeakMap<PendingAsk, string>
     */
    private \WeakMap $questions;

    /** For whom the live goal is pursued. Not stored: after a restart nobody pursues it. */
    private ?string $goalOwner = null;

    /** @var array<string, string> for whom each `/loop` row fires, by its name; not stored, as the rows are not */
    private array $loopOwners = [];

    /** @param bool $ephemeral the session has no stored row, so its flag lives here alone */
    private function __construct(
        private readonly string $sessionId,
        private readonly SessionStore|EnhancedSessionStore|null $store,
        private readonly bool $ephemeral,
    ) {
        $this->people = new SessionAuthorizations();
        $this->turns = new \WeakMap();
        $this->questions = new \WeakMap();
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
     * Whether nobody can say now if the session is guarded, because its store
     * does not answer. {@see isGuarded()} says yes to that, which is right for
     * who asks what they may do; what would be thrown away on that answer has
     * to wait for a better one.
     */
    public function isInDoubt(): bool
    {
        return $this->state() === true && $this->guarded === null;
    }

    /**
     * Guard the session for good. True when it was not guarded before, false
     * when it was, and null when that cannot be written down: the session
     * would come back unguarded, so nobody may be authorized in it.
     */
    public function guard(): ?bool
    {
        // Not isGuarded(): that a store does not answer is no guard.
        $this->state();
        if ($this->guarded === true) {
            return false;
        }
        if (!$this->ephemeral && $this->store !== null) {
            try {
                if (!$this->store->guardSession($this->sessionId)) {
                    return null;
                }
            } catch (\Throwable) {
                return null;
            }
        }

        return $this->guarded = true;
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

    /** The session is closed: nobody is known in it any more. */
    public function end(): void
    {
        $this->people->end();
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

    /** What the work of $authorizationId is held to, or null where no person counts. */
    public function scope(?string $authorizationId): ?AccessScope
    {
        $person = $this->person($authorizationId);

        return match (true) {
            $person !== null => AccessScope::of($person->policy, $person->principal, $person->validity),
            $this->isGuarded() => AccessScope::nobody(),
            default => null,
        };
    }

    /**
     * How far the sender of a chat's text may answer the questions it raises:
     * $said by whoever sent it, and in a guarded session no more than the
     * person's policy says now. Null for text that is no chat's.
     */
    public function approval(?ChatApproval $said, ?string $authorizationId): ?ChatApproval
    {
        if (!$this->isGuarded()) {
            return $said;
        }

        return ($said ?? ChatApproval::None)->lower($this->person($authorizationId)?->approval() ?? ChatApproval::None);
    }

    /** $turn does the work of $authorizationId. */
    public function hold(CancellationSource $turn, ?string $authorizationId): void
    {
        if ($authorizationId !== null) {
            $this->turns[$turn] = $authorizationId;
        }
    }

    /** The person $turn runs for, or null when nobody can tell. */
    public function ownerOf(?CancellationSource $turn): ?SessionAuthorization
    {
        return $turn === null ? null : $this->person($this->turns[$turn] ?? null);
    }

    /** Whether $turn was started for $person, also when they are nobody any more. */
    public function runsFor(?CancellationSource $turn, SessionAuthorization $person): bool
    {
        return $turn !== null && ($this->turns[$turn] ?? null) === $person->id;
    }

    /** $ask came up in $turn. */
    public function raise(PendingAsk $ask, ?CancellationSource $turn): void
    {
        $person = $this->ownerOf($turn);
        if ($person !== null) {
            $this->questions[$ask] = $person->id;
            $ask->raisedFor($person->principal->id);
        }
    }

    /** The authorization id of the person in whose turn $ask came up. */
    public function askedFor(PendingAsk $ask): ?string
    {
        return $this->questions[$ask] ?? null;
    }

    /**
     * Why $authorizationId may not give $reply to $ask, or null. Saying no
     * takes the same right as saying yes, or anybody could end what somebody
     * else is waiting for.
     *
     * $lasting says that the answer is meant for more than this one call,
     * $saved that it is meant to outlive the conversation, which no answer
     * from a chat does.
     */
    public function answerRefusal(PendingAsk $ask, ?string $authorizationId, bool $lasting, bool $saved): ?AccessRefusal
    {
        if (!$this->isGuarded()) {
            return null;
        }
        $level = $this->person($authorizationId)?->policy->approve ?? ApproveLevel::None;
        $reason = match (true) {
            $level === ApproveLevel::None => 'host.access.answer_none',
            $saved => 'host.access.answer_saved',
            $level === ApproveLevel::Any => null,
            $this->askedFor($ask) !== $authorizationId => 'host.access.answer_own',
            // Leaving plan mode is for everybody in the conversation, as an answer for good is.
            $lasting || $ask->tool === PlanExitTool::NAME => 'host.access.answer_always',
            default => null,
        };

        return $reason === null ? null : AccessRefusal::denied(Lang::t($reason));
    }

    /**
     * Why $authorizationId may not stop $turn, or null: it is another
     * person's, and their policy does not list `/stop`.
     */
    public function stopRefusal(?CancellationSource $turn, ?string $authorizationId): ?AccessRefusal
    {
        if ($turn === null || $this->mayJoin($turn, $authorizationId)
            || $this->person($authorizationId)?->allowsCommand('stop') === true) {
            return null;
        }

        return AccessRefusal::denied(Lang::t('host.access.stop'));
    }

    /**
     * Whether text of $authorizationId may go into $turn while it runs. It
     * would be acted on with the permissions of the turn, so in a guarded
     * session these have to be the person's own.
     */
    public function mayJoin(?CancellationSource $turn, ?string $authorizationId): bool
    {
        return !$this->isGuarded() || ($authorizationId !== null && $this->ownerOf($turn)?->id === $authorizationId);
    }

    /** For whom the live goal is pursued. */
    public function goalOwner(): ?string
    {
        return $this->goalOwner;
    }

    public function pursueFor(?string $authorizationId): void
    {
        $this->goalOwner = $authorizationId;
    }

    /** Whether a goal that $command (`/goal`, `/grind`) set may be pursued on: who set it is known and may still set one. */
    public function mayPursue(string $command): bool
    {
        return $this->mayGoOn($this->goalOwner, $command);
    }

    /** For whom the `/loop` row $name fires. */
    public function loopOwner(string $name): ?string
    {
        return $this->loopOwners[$name] ?? null;
    }

    public function repeatFor(string $name, ?string $authorizationId): void
    {
        unset($this->loopOwners[$name]);
        if ($authorizationId !== null) {
            $this->loopOwners[$name] = $authorizationId;
        }
    }

    /** {@see mayPursue()} for the `/loop` row $name. */
    public function mayRepeat(string $name): bool
    {
        return $this->mayGoOn($this->loopOwner($name), 'loop');
    }

    /**
     * Why $authorizationId may not use the command that goes by $names, or
     * null. One of its names in the person's policy is enough, since each of
     * them runs the same command. Nothing else about a command is judged here,
     * and nothing about it is judged before this.
     */
    public function commandRefusal(?string $authorizationId, string ...$names): ?string
    {
        if (!$this->isGuarded()) {
            return null;
        }
        $person = $this->person($authorizationId);
        foreach ($names as $name) {
            if ($person?->allowsCommand($name) === true) {
                return null;
            }
        }

        return Lang::t('host.access.command', ['name' => $names[0] ?? '']);
    }

    private function mayGoOn(?string $authorizationId, string $command): bool
    {
        $name = ltrim($command, '/');

        return $this->commandRefusal($authorizationId, ...(BuiltInCommands::forSpelling($name)?->spellings() ?? [$name])) === null;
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
