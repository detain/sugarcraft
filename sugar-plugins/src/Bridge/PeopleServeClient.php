<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Bridge;

use React\EventLoop\LoopInterface;
use React\Promise\Deferred;
use React\Promise\PromiseInterface;
use SugarCraft\McpClient\Protocol\Refusal;
use SugarCraft\Plugins\Authorization\AccessDecision;
use SugarCraft\Plugins\Authorization\AccessPolicy;
use SugarCraft\Plugins\Authorization\AuthorizationGate;
use SugarCraft\Plugins\Authorization\PersonAccess;
use SugarCraft\Plugins\Authorization\PersonIdentity;
use SugarCraft\Plugins\Authorization\Place;
use SugarCraft\Plugins\Authorization\Principal;
use SugarCraft\Plugins\Host\ApprovalRight;
use SugarCraft\Plugins\Host\AuthorizesSessions;

use function React\Promise\reject;
use function React\Promise\resolve;

/**
 * The serve connection of a bot with access control on, and the one way from its chats to
 * the host. Reading goes through; everything else is done for a {@see Speaker} under the
 * authorization the host has for that person, or not at all.
 *
 * It tells the host what each person may do in each session: before the first thing done
 * for them there, when their policy changes, and again when the host does not know them any
 * more (it keeps this in memory only, and closes idle sessions). Somebody who is no longer
 * let in is authorized with an empty policy, which ends their turn and leaves what they
 * queued without rights.
 *
 * MUTABLE ON PURPOSE: it holds what the host was told.
 */
final class PeopleServeClient implements ServesPeople
{
    /** How often it is looked whether an answer about somebody with running work has run out. */
    private const WATCH_SECONDS = 15.0;

    /** The calls after which something may run for the person. */
    private const MAY_START_WORK = ['session.send', 'command.exec'];

    private readonly HostServicesServeClient $reading;

    private readonly AccessWatch $watch;

    /** @var array<string, array<string, PersonRights>> session → person → rights, the last one to act last */
    private array $rights = [];

    /** @var array<string, PersonIdentity> person → as they were last let in */
    private array $people = [];

    private int $ticket = 0;

    /** @var array<string, int> person and place → admissions up to this one are void */
    private array $void = [];

    /** @var array<string, PromiseInterface<mixed>> session → when the calls made so far have reached the host */
    private array $tails = [];

    /** @var array<string, true> sessions in which a right was changed while something ran */
    private array $changed = [];

    private bool $closed = false;

    /** @param (\Closure(string, \Throwable): \Throwable)|null $refuse as in {@see HostServicesServeClient} */
    public function __construct(
        private readonly AuthorizesSessions $host,
        private readonly AuthorizationGate $gate,
        private readonly BridgeLog $log,
        LoopInterface $loop,
        int $cacheSeconds,
        private readonly ?\Closure $refuse = null,
    ) {
        $this->reading = new HostServicesServeClient($host, $refuse);
        $this->watch = new AccessWatch($loop, \min(self::WATCH_SECONDS, (float) $cacheSeconds), $this->checksIn(...));
        $this->reading->onEvent($this->follows(...));
        $gate->onChange($this->accessChanged(...));
    }

    // ── who may ─────────────────────────────────────────────────────────

    public function admit(PersonIdentity $person, Place $place, AccessDecision $decision, \Closure $recheck): Speaker
    {
        $speaker = new Speaker($person, $place, $decision, ++$this->ticket, $recheck);
        $this->people[$person->key()] = $person;

        return $speaker;
    }

    public function withdraw(PersonIdentity $person, ?Place $place = null): void
    {
        $key = $person->key();
        if (!isset($this->people[$key])) {
            return;
        }
        foreach ($place === null ? Place::cases() : [$place] as $where) {
            $this->void[$key . "\0" . $where->value] = $this->ticket;
        }
        foreach (\array_keys($this->rights) as $sessionId) {
            $rights = $this->rights[$sessionId][$key] ?? null;
            if ($rights !== null && !$rights->isNothing() && ($place === null || $rights->place === $place)) {
                $this->tell((string) $sessionId, $key, $rights->principal, PersonRights::none(), $rights->place, $rights->recheck);
            }
        }
    }

    public function actingFor(Speaker $who): ServeClient
    {
        return new SpeakerServeClient($this, $this->host, $who);
    }

    public function endedByAccess(string $sessionId): bool
    {
        $ended = isset($this->changed[$sessionId]);
        unset($this->changed[$sessionId]);

        return $ended;
    }

    /** The bot stops: nothing more is done for anybody, and what runs for somebody ends. May be called again. */
    public function close(): void
    {
        $this->closed = true;
        $this->watch->stop();
        foreach ($this->people as $person) {
            $this->withdraw($person);
        }
    }

    /** @internal a session of $who's making, in which they are authorized from the start */
    public function createFor(Speaker $who, ?string $name, ?string $permissionMode): PromiseInterface
    {
        return $this->mapped('session.create', $this->decisionOn($who)->then(
            fn (AccessDecision $now): PromiseInterface => $this->host->createSession($name, $permissionMode)->then(
                function (array $created) use ($who, $now): PromiseInterface|array {
                    $sessionId = (string) ($created['id'] ?? '');

                    return $sessionId === '' ? $created : $this->rightsOf($who, $sessionId, $now)->then(static fn (): array => $created);
                },
            ),
        ));
    }

    /**
     * @internal Does $call for $who in $sessionId.
     *
     * The calls of one session reach the host in the order they were made here, whoever
     * makes them and whoever has to be authorized first. A person the host does not know any
     * more is authorized again and the call is made once more, once.
     *
     * @param \Closure(string): PromiseInterface<mixed> $call gets the authorization id
     *
     * @return PromiseInterface<mixed>
     */
    public function actFor(Speaker $who, string $method, string $sessionId, \Closure $call): PromiseInterface
    {
        $key = $who->person->key();
        $told = null;
        if (!$this->closed && \in_array($method, self::MAY_START_WORK, true)) {
            $call = fn (string $id): PromiseInterface => $this->watched($sessionId, $call, $id);
        }
        $before = $this->tails[$sessionId] ?? resolve(null);
        $made = new Deferred();
        $tail = $this->tails[$sessionId] = $made->promise();
        $answer = $before->then(fn (): PromiseInterface => $this->decisionOn($who))
            ->then(fn (AccessDecision $now): PromiseInterface => $this->rightsOf($who, $sessionId, $now)
                ->then(function (string $id) use ($sessionId, $key, $call, $made, &$told): PromiseInterface {
                    $told = $this->rights[$sessionId][$key] ?? null;
                    $answer = $call($id);
                    $made->resolve(null);

                    return $answer;
                })
                ->then(null, function (\Throwable $e) use ($who, $sessionId, $key, $call, &$told): PromiseInterface {
                    if (!$e instanceof Refusal || $e->refusalKind() !== AuthorizesSessions::UNKNOWN) {
                        throw $e;
                    }
                    $this->log->info('authorization_renewed', ['session' => $sessionId]);
                    if (($this->rights[$sessionId][$key] ?? null) === $told) {
                        unset($this->rights[$sessionId][$key]);
                    }

                    return $this->decisionOn($who)
                        ->then(fn (AccessDecision $now): PromiseInterface => $this->rightsOf($who, $sessionId, $now))
                        ->then($call);
                }));
        $free = function () use ($made, $sessionId, $tail): void {
            $made->resolve(null);
            if (($this->tails[$sessionId] ?? null) === $tail) {
                unset($this->tails[$sessionId]);
            }
        };
        $answer->then($free, $free);

        return $this->mapped($method, $answer);
    }

    /**
     * What $who may do as of now. Rejects when they are not allowed any more, or were
     * removed after they were let in.
     *
     * @return PromiseInterface<AccessDecision>
     */
    private function decisionOn(Speaker $who): PromiseInterface
    {
        // As they are known now, which a later message may have changed: asking about an
        // outdated address would bring back what it was allowed to do.
        $person = $this->people[$who->person->key()] ?? null;
        if ($person === null || $this->isVoid($who)) {
            return reject(new AccessRefused('the sender is not let in'));
        }

        return $this->gate->authorize($person, $who->place)->then(function (AccessDecision $now) use ($who): AccessDecision {
            if (!$now->isAllowed() || $this->isVoid($who)) {
                throw new AccessRefused('the sender is not let in any more');
            }

            return $now;
        });
    }

    private function isVoid(Speaker $who): bool
    {
        return $this->closed || $who->ticket <= ($this->void[$who->person->key() . "\0" . $who->place->value] ?? 0);
    }

    // ── what the host knows ─────────────────────────────────────────────

    /** @return PromiseInterface<string> the authorization id */
    private function rightsOf(Speaker $who, string $sessionId, AccessDecision $now): PromiseInterface
    {
        $key = $who->person->key();
        \assert($now->principal !== null && $now->policy !== null);
        $rights = $this->rights[$sessionId][$key] ?? null;
        if ($rights !== null && $rights->areOf($now->principal, $now->policy)) {
            unset($this->rights[$sessionId][$key]);
            $this->rights[$sessionId][$key] = $rights;
        } else {
            $rights = $this->tell($sessionId, $key, $now->principal, $now->policy, $who->place, $who->recheck);
        }

        return $rights->id->then(function (string $id) use ($who, $sessionId, $key, $rights): string|PromiseInterface {
            // Changed meanwhile, by a removal or by another lookup.
            return ($this->rights[$sessionId][$key] ?? null) === $rights
                ? $id
                : $this->decisionOn($who)->then(fn (AccessDecision $now): PromiseInterface => $this->rightsOf($who, $sessionId, $now));
        });
    }

    /** @param \Closure(): PromiseInterface<mixed> $recheck */
    private function tell(string $sessionId, string $key, Principal $principal, AccessPolicy $policy, Place $place, \Closure $recheck): PersonRights
    {
        if (isset($this->rights[$sessionId][$key]) && $this->watch->isBusy($sessionId)) {
            $this->changed[$sessionId] = true;
        }
        try {
            $id = $this->host->authorizeSession($sessionId, $principal, $policy);
        } catch (\Throwable $e) {
            $id = reject($e);
        }
        $rights = new PersonRights($principal, $policy, $place, $id, $recheck);
        unset($this->rights[$sessionId][$key]);
        $this->rights[$sessionId][$key] = $rights;
        $id->then(null, function (\Throwable $e) use ($sessionId, $key, $rights): void {
            $this->log->warn('authorization_failed', ['session' => $sessionId, 'error' => $e->getMessage()]);
            if (($this->rights[$sessionId][$key] ?? null) === $rights) {
                unset($this->rights[$sessionId][$key]);
            }
        });

        return $rights;
    }

    /** What a lookup found out about somebody, passed on to every session they have rights in. */
    private function accessChanged(PersonIdentity $person, PersonAccess $access): void
    {
        $key = $person->key();
        foreach (Place::cases() as $place) {
            $now = $access->in($place);
            if ($now->principal === null || $now->policy === null) {
                $this->withdraw($person, $place);

                continue;
            }
            foreach (\array_keys($this->rights) as $sessionId) {
                $rights = $this->rights[$sessionId][$key] ?? null;
                if ($rights !== null && $rights->place === $place && !$rights->isNothing() && !$rights->areOf($now->principal, $now->policy)) {
                    $this->tell((string) $sessionId, $key, $now->principal, $now->policy, $place, $rights->recheck);
                }
            }
        }
    }

    // ── while a turn runs ───────────────────────────────────────────────

    /** @param array<string, mixed> $envelope */
    private function follows(array $envelope): void
    {
        $sessionId = (string) ($envelope['sessionId'] ?? '');
        if ($this->closed || $sessionId === '') {
            return;
        }
        $data = \is_array($envelope['data'] ?? null) ? $envelope['data'] : [];
        switch ($envelope['type'] ?? '') {
            case 'turn.started':
                unset($this->changed[$sessionId]);
                $this->watch->busy($sessionId);
                break;
            case 'session.status':
                ($data['status'] ?? 'idle') === 'idle' ? $this->watch->idle($sessionId) : $this->watch->busy($sessionId);
                break;
        }
    }

    /**
     * Does $call, and counts the session as working from now on, whether or not the host's
     * events arrive: who may not work any more is stopped by the checks that hang on this.
     * What was done at once and left nothing running is taken back.
     *
     * @param \Closure(string): PromiseInterface<mixed> $call
     *
     * @return PromiseInterface<mixed>
     */
    private function watched(string $sessionId, \Closure $call, string $authorizationId): PromiseInterface
    {
        $wasBusy = $this->watch->isBusy($sessionId);
        $this->watch->busy($sessionId);

        return $call($authorizationId)->then(function (mixed $answer) use ($sessionId): mixed {
            if (!\in_array(\is_array($answer) ? $answer['admitted'] ?? '' : '', ['started', 'queued', 'steered', 'pending'], true)) {
                $this->reading->call('session.get', ['sessionId' => $sessionId])->then(function (mixed $session) use ($sessionId): void {
                    if (\is_array($session) && ($session['status'] ?? '') === 'idle') {
                        $this->watch->idle($sessionId);
                    }
                }, static fn (): null => null);
            }

            return $answer;
        }, function (\Throwable $e) use ($sessionId, $wasBusy): never {
            if (!$wasBusy) {
                $this->watch->idle($sessionId);
            }

            throw $e;
        });
    }

    /** @return array<string, \Closure(): PromiseInterface<mixed>> the last one to act first */
    private function checksIn(string $sessionId): array
    {
        $checks = [];
        foreach (\array_reverse($this->rights[$sessionId] ?? [], true) as $key => $rights) {
            if (!$rights->isNothing()) {
                $checks[$key . "\0" . $rights->place->value] = $rights->recheck;
            }
        }

        return $checks;
    }

    // ── the connection itself: reading only ─────────────────────────────

    public function onEvent(\Closure $listener): void
    {
        $this->reading->onEvent($listener);
    }

    public function onFollowResult(\Closure $listener): void
    {
        $this->reading->onFollowResult($listener);
    }

    public function follow(string $sessionId, ?int $afterSeq, ?\Closure $cursor = null): PromiseInterface
    {
        return $this->reading->follow($sessionId, $afterSeq, $cursor);
    }

    public function call(string $method, array $params = []): PromiseInterface
    {
        return \in_array($method, ['session.get', 'permission.pending'], true) ? $this->reading->call($method, $params) : self::nobody($method);
    }

    public function send(string $sessionId, string $text, string $delivery = 'queue', ?string $idempotencyKey = null, array $images = [], array $documents = [], ApprovalRight $approval = ApprovalRight::None): PromiseInterface
    {
        return self::nobody('session.send');
    }

    public function createSession(?string $name = null, ?string $permissionMode = null): PromiseInterface
    {
        return self::nobody('session.create');
    }

    public function respondPermission(string $sessionId, string $askId, string $reply, ?string $note = null): PromiseInterface
    {
        return self::nobody('permission.respond');
    }

    public function cancel(string $sessionId, string $mode = 'hard'): PromiseInterface
    {
        return self::nobody('session.cancel');
    }

    /** @return PromiseInterface<never> */
    private static function nobody(string $method): PromiseInterface
    {
        return reject(new AccessRefused("{$method} was not made for anybody"));
    }

    /**
     * @param PromiseInterface<mixed> $answer
     *
     * @return PromiseInterface<mixed>
     */
    private function mapped(string $method, PromiseInterface $answer): PromiseInterface
    {
        return $answer->then(null, function (\Throwable $e) use ($method): never {
            throw $this->refuse === null || $e instanceof AccessRefused ? $e : ($this->refuse)($method, $e);
        });
    }
}
