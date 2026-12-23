<?php

declare(strict_types=1);

namespace CandyCode\Bundles\MsTeams\Access;

use CandyCode\Bundles\MsTeams\MsTeams\Rest;
use React\EventLoop\LoopInterface;
use React\Promise\Deferred;
use React\Promise\PromiseInterface;
use SugarCraft\Async\AsyncOps;
use SugarCraft\Plugins\Authorization\PersonIdentity;

use function React\Promise\reject;
use function React\Promise\resolve;

/**
 * Asks Teams who a sender is, once per person at a time.
 *
 * An answer is reused for a short while only, because the access decision that is made
 * from it is kept for a time of its own and the two add up. A failure is never reused.
 *
 * MUTABLE ON PURPOSE: it holds the answers of one running account.
 */
final class MemberLookup
{
    /** A lookup that takes longer than this has failed. */
    public const DEADLINE_SECONDS = 10.0;

    private const REUSE_SECONDS = 60;

    /** People remembered at once; the least recently asked about goes first. */
    private const MAX_PEOPLE = 1000;

    /** @var array<string, array{person: PersonIdentity, until: float}> object id → the last good answer */
    private array $people = [];

    /** @var array<string, PromiseInterface<PersonIdentity>> object id → the lookup that is running */
    private array $running = [];

    /** @var \Closure(): float */
    private readonly \Closure $clock;

    /** @param null|\Closure(): float $clock seconds that never run backwards; null for the system's */
    public function __construct(
        private readonly Rest $rest,
        private readonly string $tenantId,
        private readonly int $cacheSeconds,
        private readonly LoopInterface $loop,
        ?\Closure $clock = null,
        private readonly float $deadlineSeconds = self::DEADLINE_SECONDS,
    ) {
        $this->clock = $clock ?? static fn (): float => \hrtime(true) / 1e9;
    }

    /**
     * @return PromiseInterface<PersonIdentity> rejects with a {@see MemberException}, and with
     *                                          nothing else
     */
    public function identify(Sender $sender): PromiseInterface
    {
        $id = $sender->objectId;
        $known = $this->people[$id] ?? null;
        if ($known !== null && ($this->clock)() < $known['until']) {
            return resolve($known['person']);
        }
        if (isset($this->running[$id])) {
            return $this->running[$id];
        }

        $started = ($this->clock)();
        $deferred = new Deferred();
        $promise = $this->running[$id] = $deferred->promise();
        try {
            $asked = AsyncOps::withDeadline(
                $this->rest->conversationMember($sender->serviceUrl, $sender->memberOf, $sender->teamsId),
                $this->deadlineSeconds,
                $this->loop,
            );
        } catch (\Throwable $e) {
            $asked = reject($e);
        }
        $asked->then(function (array $answer) use ($sender, $started): PersonIdentity {
            $person = TeamsMember::identify($answer, $sender, $this->tenantId);
            $this->remember($person, $started + \min(self::REUSE_SECONDS, $this->cacheSeconds));

            return $person;
        })->then(
            function (PersonIdentity $person) use ($id, $deferred): void {
                unset($this->running[$id]);
                $deferred->resolve($person);
            },
            function (\Throwable $e) use ($id, $deferred): void {
                unset($this->running[$id]);
                if (!$e instanceof MemberException) {
                    $e = MemberException::unavailable('Teams could not be asked', $e);
                } elseif (!$e->unavailable) {
                    // What Teams says now replaces what it said before.
                    unset($this->people[$id]);
                }
                $deferred->reject($e);
            },
        );

        return $promise;
    }

    /**
     * The person as last looked up, however long ago. Good for asking what is known about
     * them, and never for letting them in.
     */
    public function lastKnown(string $objectId): ?PersonIdentity
    {
        return $this->people[\strtolower($objectId)]['person'] ?? null;
    }

    /** The sender as a key only, without anything Teams would have to say about them. */
    public function unnamed(Sender $sender): PersonIdentity
    {
        return new PersonIdentity(TeamsMember::PLATFORM, $this->tenantId, $sender->objectId, null);
    }

    private function remember(PersonIdentity $person, float $until): void
    {
        unset($this->people[$person->userId]);
        $this->people[$person->userId] = ['person' => $person, 'until' => $until];
        if (\count($this->people) > self::MAX_PEOPLE) {
            unset($this->people[\array_key_first($this->people)]);
        }
    }
}
