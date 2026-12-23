<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Authorization;

use React\EventLoop\LoopInterface;
use React\Promise\Deferred;
use React\Promise\PromiseInterface;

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
 * reused for a minute and a failure not at all. However many messages one person
 * sends meanwhile, one lookup runs for them at a time.
 *
 * MUTABLE ON PURPOSE: it holds the answers of one running bot.
 */
final class AuthorizationGate
{
    public const REFUSAL_SECONDS = 60;

    /** How long an outdated "yes" is remembered, to notice what the next lookup changes. */
    private const MEMORY_SECONDS = 3600;

    /** @var array<string, array{email: ?string, access: PersonAccess, until: float}> */
    private array $answers = [];

    /** @var array<string, array{email: string, promise: PromiseInterface<PersonAccess>}> */
    private array $running = [];

    /** @var array<int, \Closure(PersonIdentity, PersonAccess): void> */
    private array $listeners = [];

    private int $nextListener = 0;

    /** @var \Closure(): float */
    private readonly \Closure $clock;

    /**
     * @param null|\Closure(): float $clock seconds that never run backwards; null for the system's
     */
    public function __construct(
        private readonly AuthorizationConfig $config,
        private readonly AuthorizerInterface $authorizer,
        private readonly AccountPins $pins,
        ?\Closure $clock = null,
    ) {
        if (!$config->enabled) {
            throw new \LogicException('Access control is switched off; there is nothing to decide.');
        }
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

        return new self($config, $config->authorizer->build($loop), $pins, $clock);
    }

    /** @return PromiseInterface<AccessDecision> */
    public function authorize(PersonIdentity $person, Place $place): PromiseInterface
    {
        return $this->access($person)->then(static fn (PersonAccess $access): AccessDecision => $access->in($place));
    }

    /**
     * The person's decision if they have an allowed one that has not run out, else
     * null. Never starts a lookup.
     */
    public function current(string $platform, string $tenantId, string $userId, Place $place): ?AccessDecision
    {
        $answer = $this->answers[PersonIdentity::keyOf($platform, $tenantId, $userId)] ?? null;
        if ($answer === null || ($this->clock)() >= $answer['until']) {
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

    /** @return PromiseInterface<PersonAccess> */
    private function access(PersonIdentity $person): PromiseInterface
    {
        $key = $person->key();
        $refusal = $this->identityRefusal($person);
        if ($refusal !== null) {
            // Costs nothing to work out again, and must also end an older "yes".
            return resolve($this->conclude($person, PersonAccess::everywhere(AccessDecision::refuse($refusal)), 0.0));
        }

        $answer = $this->answers[$key] ?? null;
        if ($answer !== null && $answer['email'] === $person->email && ($this->clock)() < $answer['until']) {
            return resolve($answer['access']);
        }

        $running = $this->running[$key] ?? null;
        if ($running !== null) {
            return $running['email'] === $person->email
                ? $running['promise']
                // The address changed while a lookup for the old one runs: ask after it.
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
        $this->running[$key] = ['email' => (string) $person->email, 'promise' => $promise];
        $started = ($this->clock)();

        $finish = function (PersonAccess $access, float $seconds) use ($person, $key, $deferred, $started): void {
            unset($this->running[$key]);
            $deferred->resolve($this->conclude($person, $access, $seconds === 0.0 ? 0.0 : $started + $seconds));
        };
        $fail = static function (\Throwable $e) use ($finish): void {
            $failure = $e instanceof AuthorizerException ? $e->failure : null;
            $finish(PersonAccess::everywhere(AccessDecision::unavailable($failure)), 0.0);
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
        $asked
            ->then(fn (AuthorizerAnswer $answer): PersonAccess => $this->judge($person, $answer))
            ->then(
                fn (PersonAccess $access) => $finish(
                    $access,
                    (float) ($access->isAllowedAnywhere() ? $this->config->cacheSeconds : self::REFUSAL_SECONDS),
                ),
                $fail,
            );

        return $promise;
    }

    private function identityRefusal(PersonIdentity $person): ?AccessReason
    {
        return match (true) {
            $person->guest && !$this->config->allowGuests => AccessReason::Guest,
            $person->email === null => AccessReason::NoEmail,
            $this->config->emailDomains !== []
                && !\in_array(EmailAddress::domain($person->email), $this->config->emailDomains, true) => AccessReason::EmailDomain,
            default => null,
        };
    }

    private function judge(PersonIdentity $person, AuthorizerAnswer $answer): PersonAccess
    {
        if (!$answer->allowed) {
            return PersonAccess::everywhere(AccessDecision::refuse(AccessReason::NotInDirectory));
        }
        if (!$this->pins->pin($person->platform, $person->tenantId, $person->userId, $answer->account)) {
            return PersonAccess::everywhere(AccessDecision::refuse(AccessReason::OtherAccount));
        }
        $principal = new Principal($person->platform, $person->userId, $answer->account, $answer->label);

        return self::accessFor($this->config->profiles, $principal, $answer->grants);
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
            $this->answers[$key] = ['email' => $person->email, 'access' => $access, 'until' => $until];
        } elseif ($access->isAllowedAnywhere()) {
            // Allowed by a lookup that took longer than the answer is good for.
            $this->answers[$key] = ['email' => $person->email, 'access' => $access, 'until' => $now];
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
