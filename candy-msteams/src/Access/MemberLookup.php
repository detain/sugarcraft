<?php

declare(strict_types=1);

namespace CandyCode\Bundles\MsTeams\Access;

use CandyCode\Bundles\MsTeams\MsTeams\Rest;
use CandyCode\Bundles\MsTeams\MsTeams\RestException;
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

    /** @var array<string, array{person: PersonIdentity, asked: string, until: float}> object id → the last good answer, and what was asked for it */
    private array $people = [];

    /** @var array<string, PromiseInterface<PersonIdentity>> what is asked → the lookup that is running */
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
        // What Teams confirmed is that this Teams user, at this service, has the object id. An
        // object id alone is only what the activity says, so another user or service is asked about.
        $asked = $id . "\0" . $sender->teamsId . "\0" . $sender->serviceUrl;
        $known = $this->people[$id] ?? null;
        if ($known !== null && $known['asked'] === $asked && ($this->clock)() < $known['until']) {
            return resolve($known['person']);
        }
        if (isset($this->running[$asked])) {
            return $this->running[$asked];
        }

        $started = ($this->clock)();
        $deferred = new Deferred();
        $promise = $this->running[$asked] = $deferred->promise();
        try {
            $answered = AsyncOps::withDeadline(
                $this->rest->conversationMember($sender->serviceUrl, $sender->memberOf, $sender->teamsId),
                $this->deadlineSeconds,
                $this->loop,
            );
        } catch (\Throwable $e) {
            $answered = reject($e);
        }
        $answered->then(function (array $answer) use ($sender, $asked, $started): PersonIdentity {
            $person = TeamsMember::identify($answer, $sender, $this->tenantId);
            $this->remember($person, $asked, $started + \min(self::REUSE_SECONDS, $this->cacheSeconds));

            return $person;
        })->then(
            function (PersonIdentity $person) use ($asked, $deferred): void {
                unset($this->running[$asked]);
                $deferred->resolve($person);
            },
            function (\Throwable $e) use ($id, $asked, $deferred): void {
                unset($this->running[$asked]);
                if (!$e instanceof MemberException) {
                    $e = self::failure($e);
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

    /** A failed request in words for the log, where the request itself is logged as `msteams_rest_error`. */
    private static function failure(\Throwable $e): MemberException
    {
        $status = $e instanceof RestException ? $e->status() : 0;

        // Without a path it is the bot's own sign-in that failed, which says nothing about the person.
        return $e instanceof RestException && $e->path() !== '' && \in_array($status, [403, 404], true)
            ? MemberException::unconfirmed("Teams does not show this member (HTTP {$status})", $e)
            : MemberException::unavailable('Teams could not be asked' . ($status > 0 ? " (HTTP {$status})" : ''), $e);
    }

    private function remember(PersonIdentity $person, string $asked, float $until): void
    {
        unset($this->people[$person->userId]);
        $this->people[$person->userId] = ['person' => $person, 'asked' => $asked, 'until' => $until];
        if (\count($this->people) > self::MAX_PEOPLE) {
            unset($this->people[\array_key_first($this->people)]);
        }
    }
}
