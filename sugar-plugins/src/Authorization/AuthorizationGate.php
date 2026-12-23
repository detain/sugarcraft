<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Authorization;

use React\EventLoop\LoopInterface;
use React\Promise\Deferred;
use React\Promise\PromiseInterface;
use SugarCraft\Async\AsyncOps;
use SugarCraft\Async\TimeoutException;

use function React\Promise\resolve;

/**
 * Decides whether a person may use the bot, and with which policy.
 *
 * It applies the identity rules, asks the authorizer, holds the answer against the
 * account pins and merges the matching profiles. {@see authorize()} never rejects:
 * whatever goes wrong comes back as a decision that lets nobody in.
 *
 * An allowed answer is reused for `cacheSeconds`, counted from the moment the
 * lookup started, so that nobody keeps access for longer than that. A "no" is
 * reused for a minute, but not one because of an account pin, which an operator may
 * remove the next moment, and a failure not at all. However many messages one person
 * sends meanwhile, one lookup runs for them at a time.
 *
 * An answer holds for the address and the guest flag it was asked with. Once a
 * message shows another one, the older answer is not used any more. One that is
 * still on its way lets nobody in, not even the message that asked, and leaves no
 * account pin: that would last for good.
 *
 * MUTABLE ON PURPOSE: it holds the answers of one running bot.
 */
final class AuthorizationGate
{
    public const REFUSAL_SECONDS = 60;

    /**
     * What a lookup may take beyond the authorizer's own limit, which normally ends it
     * first. Without this end, an authorizer that never answers would leave a person
     * waiting for as long as the bot runs.
     */
    private const EXTRA_SECONDS = 2.0;

    /** How long an outdated "yes" is remembered, to notice what the next lookup changes. */
    private const MEMORY_SECONDS = 3600;

    /** @var array<string, array{person: PersonIdentity, access: PersonAccess, until: float}> */
    private array $answers = [];

    /** @var array<string, array{person: PersonIdentity, promise: PromiseInterface<PersonAccess>, outdated: bool, wait: null|PromiseInterface<AuthorizerAnswer>}> */
    private array $running = [];

    private bool $closed = false;

    /** @var array<int, \Closure(PersonIdentity, PersonAccess): void> */
    private array $listeners = [];

    private int $nextListener = 0;

    /** @var \Closure(): float */
    private readonly \Closure $clock;

    private readonly float $deadlineSeconds;

    /**
     * @param null|\Closure(): float $clock seconds that never run backwards; null for the system's
     */
    public function __construct(
        private readonly AuthorizationConfig $config,
        private readonly AuthorizerInterface $authorizer,
        private readonly AccountPins $pins,
        private readonly LoopInterface $loop,
        ?\Closure $clock = null,
    ) {
        if (!$config->enabled || $config->authorizer === null) {
            throw new \LogicException('Access control is switched off; there is nothing to decide.');
        }
        $this->deadlineSeconds = $config->authorizer->longestSeconds + self::EXTRA_SECONDS;
        $this->clock = $clock ?? static fn (): float => \hrtime(true) / 1e9;
    }

    /**
     * The gate with the authorizer the configuration names. Throws when that cannot
     * work, and then the channel must not start.
     */
    public static function fromConfig(AuthorizationConfig $config, AccountPins $pins, LoopInterface $loop, ?\Closure $clock = null): self
    {
        if ($config->authorizer === null) {
            throw new \LogicException('Access control is switched off; there is nothing to decide.');
        }

        return new self($config, $config->authorizer->build($loop), $pins, $loop, $clock);
    }

    /** @return PromiseInterface<AccessDecision> */
    public function authorize(PersonIdentity $person, Place $place): PromiseInterface
    {
        return $this->access($person)->then(static fn (PersonAccess $access): AccessDecision => $access->in($place));
    }

    /**
     * The person's decision if they have an allowed one that has not run out, else
     * null. Also null when the person is not the one that was asked about: a guest now,
     * or somebody with another address. Never starts a lookup and never changes a
     * stored answer.
     *
     * A lookup that is still running for another address or guest flag than this one is
     * outdated from here on, as with {@see authorize()}, so that it leaves no pin. A
     * person without an address says nothing about that: the context of a chat often
     * comes without one.
     */
    public function current(PersonIdentity $person, Place $place): ?AccessDecision
    {
        if ($person->email !== null) {
            $this->noticeChange($person);
        }
        $answer = $this->answers[$person->key()] ?? null;
        if ($answer === null
            || ($this->clock)() >= $answer['until']
            || !self::isSame($answer['person'], $person)
            || $this->config->identityRefusal($person) !== null) {
            return null;
        }
        $decision = $answer['access']->in($place);

        return $decision->isAllowed() ? $decision : null;
    }

    /**
     * Calls $listener when a new lookup takes rights away from somebody who had some,
     * or changes them: another policy, another account, a refusal, or no answer. It is
     * called before the promise of that lookup settles.
     *
     * @param \Closure(PersonIdentity, PersonAccess): void $listener
     *
     * @return \Closure(): void removes the listener
     */
    public function onChange(\Closure $listener): \Closure
    {
        $id = $this->nextListener++;
        $this->listeners[$id] = $listener;

        return function () use ($id): void {
            unset($this->listeners[$id]);
        };
    }

    /**
     * For the moment the bot stops: ends every lookup, with the program or request
     * behind it, and settles it as unavailable. From then on nobody is allowed, and
     * the listeners hear nothing more. Does not wait, and may be called again.
     */
    public function close(): void
    {
        $this->closed = true;
        $this->answers = [];
        $this->listeners = [];
        foreach ($this->running as $running) {
            // Also ends a lookup of an authorizer that does not settle on its own.
            $running['wait']?->cancel();
        }
        $this->authorizer->close();
    }

    /** Marks a running lookup outdated if it asks about somebody this person no longer is. */
    private function noticeChange(PersonIdentity $person): void
    {
        $key = $person->key();
        if (isset($this->running[$key]) && !self::isSame($this->running[$key]['person'], $person)) {
            $this->running[$key]['outdated'] = true;
        }
    }

    /** @return PromiseInterface<PersonAccess> */
    private function access(PersonIdentity $person): PromiseInterface
    {
        if ($this->closed) {
            return resolve(PersonAccess::everywhere(AccessDecision::unavailable(AuthorizerFailure::Stopped)));
        }
        $key = $person->key();
        $this->noticeChange($person);
        $refusal = $this->config->identityRefusal($person);
        if ($refusal !== null) {
            // Costs nothing to work out again, and must also end an older "yes".
            return resolve($this->conclude($person, PersonAccess::everywhere(AccessDecision::refuse($refusal)), 0.0));
        }

        $answer = $this->answers[$key] ?? null;
        if ($answer !== null && !self::isSame($answer['person'], $person)) {
            // Ends it now, and keeps it only to notice what the next lookup changes.
            $this->answers[$key]['until'] = \min($answer['until'], ($this->clock)());
        } elseif ($answer !== null && ($this->clock)() < $answer['until']) {
            return resolve($answer['access']);
        }

        $running = $this->running[$key] ?? null;
        if ($running !== null) {
            return !$running['outdated']
                ? $running['promise']
                // It asks about somebody the person no longer is, or was not in between.
                : $running['promise']->then(fn (): PromiseInterface => $this->access($person));
        }

        return $this->lookup($person);
    }

    /** @return PromiseInterface<PersonAccess> */
    private function lookup(PersonIdentity $person): PromiseInterface
    {
        $key = $person->key();
        $deferred = new Deferred();
        $promise = $deferred->promise();
        $this->running[$key] = ['person' => $person, 'promise' => $promise, 'outdated' => false, 'wait' => null];
        $started = ($this->clock)();

        // Exactly one of the two runs, once, and looks first whether the answer still
        // matters: judge() writes a pin, which nothing takes back.
        $fail = function (\Throwable $e) use ($person, $key, $deferred): void {
            $outdated = $this->running[$key]['outdated'];
            unset($this->running[$key]);
            $access = PersonAccess::everywhere(AccessDecision::unavailable(match (true) {
                $this->closed => AuthorizerFailure::Stopped,
                $outdated => AuthorizerFailure::Outdated,
                $e instanceof AuthorizerException => $e->failure,
                $e instanceof TimeoutException => AuthorizerFailure::TimedOut,
                default => null,
            }));
            // The newer message decides what becomes of an older answer.
            $deferred->resolve($outdated ? $access : $this->conclude($person, $access, 0.0));
        };
        $finish = function (AuthorizerAnswer $answer) use ($person, $key, $deferred, $started, $fail): void {
            if ($this->closed || $this->running[$key]['outdated']) {
                $fail(new AuthorizerException(AuthorizerFailure::Outdated));

                return;
            }
            try {
                $access = $this->judge($person, $answer);
            } catch (\Throwable $e) {
                $fail($e);

                return;
            }
            unset($this->running[$key]);
            $seconds = match (true) {
                $access->isAllowedAnywhere() => $this->config->cacheSeconds,
                $access->dm->reason === AccessReason::OtherAccount => 0,
                default => self::REFUSAL_SECONDS,
            };
            $deferred->resolve($this->conclude($person, $access, $started + $seconds));
        };

        try {
            $asked = $this->authorizer->authorize(
                $person,
                $this->pins->accountOf($person->platform, $person->tenantId, $person->userId),
            );
        } catch (\Throwable $e) {
            $fail($e);

            return $promise;
        }
        $wait = AsyncOps::withDeadline($asked, $this->deadlineSeconds, $this->loop);
        $this->running[$key]['wait'] = $wait;
        $wait->then(
            static fn (mixed $answer) => $answer instanceof AuthorizerAnswer
                ? $finish($answer)
                : $fail(new AuthorizerException(AuthorizerFailure::Malformed)),
            $fail,
        );

        return $promise;
    }

    /** Writes a pin, so only for an answer that counts: see {@see lookup()}. */
    private function judge(PersonIdentity $person, AuthorizerAnswer $answer): PersonAccess
    {
        if (!$answer->allowed) {
            return PersonAccess::everywhere(AccessDecision::refuse(AccessReason::NotInDirectory));
        }
        $ids = [$person->platform, $person->tenantId, $person->userId, $answer->account];
        if (!$this->pins->agrees(...$ids)) {
            return PersonAccess::everywhere(AccessDecision::refuse(AccessReason::OtherAccount));
        }
        $principal = new Principal($person->platform, $person->userId, $answer->account, $answer->label);
        $access = self::accessFor($this->config->profiles, $principal, $answer->grants);

        // Only somebody who gets in is tied to the account. Another process may have
        // tied one of the two since the look above, so the answer counts again.
        return !$access->isAllowedAnywhere() || $this->pins->pin(...$ids)
            ? $access
            : PersonAccess::everywhere(AccessDecision::refuse(AccessReason::OtherAccount));
    }

    /**
     * What the profiles give somebody with these grants.
     *
     * @param list<string> $grants
     */
    public static function accessFor(ProfileMap $profiles, Principal $principal, array $grants): PersonAccess
    {
        $in = static function (Place $place) use ($profiles, $principal, $grants): AccessDecision {
            $policy = $profiles->policy($grants, $place);

            return $policy === null
                ? AccessDecision::refuse(AccessReason::NoProfile)
                : AccessDecision::allow($principal, $policy, $profiles->matching($grants, $place));
        };

        return new PersonAccess($in(Place::Dm), $in(Place::Room));
    }

    /** Stores the outcome, tells the listeners what it changed, and returns it. */
    private function conclude(PersonIdentity $person, PersonAccess $access, float $until): PersonAccess
    {
        $key = $person->key();
        $before = $this->answers[$key]['access'] ?? null;
        $now = ($this->clock)();
        if ($until > $now) {
            $this->forgetOutdated($now);
            $this->answers[$key] = ['person' => $person, 'access' => $access, 'until' => $until];
        } elseif ($access->isAllowedAnywhere()) {
            // Allowed by a lookup that took longer than the answer is good for.
            $this->answers[$key] = ['person' => $person, 'access' => $access, 'until' => $now];
        } else {
            unset($this->answers[$key]);
        }

        if ($before !== null && $before->isAllowedAnywhere() && !$access->sameRightsAs($before)) {
            foreach ($this->listeners as $listener) {
                try {
                    $listener($person, $access);
                } catch (\Throwable) {
                    // A listener's fault must not keep the decision from its caller.
                }
            }
        }

        return $access;
    }

    /** Whether an answer about the one is an answer about the other; both have the same ids. */
    private static function isSame(PersonIdentity $one, PersonIdentity $other): bool
    {
        return $one->email === $other->email && $one->guest === $other->guest;
    }

    private function forgetOutdated(float $now): void
    {
        foreach ($this->answers as $key => $answer) {
            $keep = $answer['access']->isAllowedAnywhere() ? self::MEMORY_SECONDS : 0;
            if ($now >= $answer['until'] + $keep) {
                unset($this->answers[$key]);
            }
        }
    }
}
