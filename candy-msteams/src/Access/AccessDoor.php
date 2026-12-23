<?php

declare(strict_types=1);

namespace CandyCode\Bundles\MsTeams\Access;

use CandyCode\Bundles\MsTeams\Lang;
use CandyCode\Bundles\MsTeams\Support\Log;
use React\Promise\PromiseInterface;
use SugarCraft\Plugins\Authorization\AccessDecision;
use SugarCraft\Plugins\Authorization\AccessOutcome;
use SugarCraft\Plugins\Authorization\AuthorizationGate;
use SugarCraft\Plugins\Authorization\PersonIdentity;
use SugarCraft\Plugins\Authorization\Place;
use SugarCraft\Plugins\Bridge\ServesPeople;
use SugarCraft\Plugins\Bridge\Speaker;

use function React\Promise\reject;
use function React\Promise\resolve;

/**
 * The one way into a bot with access control on, for messages, commands and clicks alike:
 * Teams says who the sender is, the directory says what they may do, and only then does
 * anything they sent go on.
 *
 * Both can take a while. The messages of one conversation keep their order meanwhile.
 *
 * MUTABLE ON PURPOSE: it holds what waits at one running account.
 */
final class AccessDoor
{
    /** Messages of one conversation that may wait at once; the next one is turned away. */
    public const MAX_WAITING = 20;

    /** Somebody who is turned away hears so once in this time and conversation. */
    public const QUIET_SECONDS = 3600;

    private const MAX_TOLD = 1000;

    /** @var array<string, array<int, null|\Closure(): void>> conversation → arrival → what to do, once that is known */
    private array $waiting = [];

    private int $arrivals = 0;

    /** @var array<string, float> conversation and person → when they were last told no */
    private array $told = [];

    private bool $closed = false;

    /** @var \Closure(): float */
    private readonly \Closure $clock;

    /**
     * @param bool                    $answersRefused false: say nothing to somebody who is turned away
     * @param null|\Closure(): float $clock          seconds that never run backwards; null for the system's
     */
    public function __construct(
        private readonly AuthorizationGate $gate,
        private readonly ServesPeople $people,
        private readonly MemberLookup $members,
        private readonly bool $answersRefused,
        private readonly Log $log,
        ?\Closure $clock = null,
    ) {
        $this->clock = $clock ?? static fn (): float => \hrtime(true) / 1e9;
    }

    /**
     * For a message. $enter is called when its sender may come in, and after everything
     * that arrived before it in the conversation was dealt with.
     *
     * @param array<mixed>              $activity
     * @param \Closure(Speaker): void $enter
     * @param \Closure(string): void  $say posts a line to somebody who is turned away
     */
    public function enterInOrder(string $conversationId, array $activity, Place $place, \Closure $enter, \Closure $say): void
    {
        if ($this->closed) {
            return;
        }
        if (\count($this->waiting[$conversationId] ?? []) >= self::MAX_WAITING) {
            $this->turnAway($conversationId, $activity, MemberException::unavailable('too many messages are waiting'), $say);

            return;
        }
        $arrival = ++$this->arrivals;
        $this->waiting[$conversationId][$arrival] = null;
        $this->letIn(Sender::of($activity), $place)->then(
            function (Speaker $speaker) use ($conversationId, $activity, $arrival, $enter): void {
                $this->settle($conversationId, $arrival, function () use ($conversationId, $activity, $enter, $speaker): void {
                    $this->admitted($conversationId, $activity);
                    $enter($speaker);
                });
            },
            function (\Throwable $e) use ($conversationId, $activity, $arrival, $say): void {
                $this->settle($conversationId, $arrival, fn () => $this->turnAway($conversationId, $activity, $e, $say));
            },
        );
    }

    /**
     * For a click, which waits for no message.
     *
     * @param array<mixed>              $activity
     * @param \Closure(Speaker): void $enter
     * @param \Closure(string): void  $say
     */
    public function enterNow(string $conversationId, array $activity, Place $place, \Closure $enter, \Closure $say): void
    {
        $this->letIn(Sender::of($activity), $place)->then(
            function (Speaker $speaker) use ($conversationId, $activity, $enter): void {
                $this->run(function () use ($conversationId, $activity, $enter, $speaker): void {
                    $this->admitted($conversationId, $activity);
                    $enter($speaker);
                });
            },
            fn (\Throwable $e) => $this->run(fn () => $this->turnAway($conversationId, $activity, $e, $say)),
        );
    }

    /**
     * The check itself. Whoever does not pass it loses at once what the host still lets them do.
     *
     * @return PromiseInterface<Speaker> rejects with a {@see MemberException}
     */
    public function letIn(?Sender $sender, Place $place): PromiseInterface
    {
        if ($this->closed) {
            return reject(MemberException::unavailable('the bot is stopping'));
        }
        if ($sender === null) {
            return reject(MemberException::refused('the activity does not name a sender in the directory'));
        }

        return $this->members->identify($sender)
            ->then(fn (PersonIdentity $person): PromiseInterface => $this->gate->authorize($person, $place)
                ->then(fn (AccessDecision $decision): Speaker => $this->admit($sender, $person, $place, $decision)))
            ->then(null, function (\Throwable $e) use ($sender, $place): never {
                $this->people->withdraw($this->members->unnamed($sender), $place);

                throw $e instanceof MemberException ? $e : MemberException::unavailable('the check failed', $e);
            });
    }

    private function admit(Sender $sender, PersonIdentity $person, Place $place, AccessDecision $decision): Speaker
    {
        if (!$decision->isAllowed()) {
            $why = $decision->reason->value . ($decision->failure === null ? '' : " ({$decision->failure->value})");

            throw $decision->outcome === AccessOutcome::Refused ? MemberException::refused($why) : MemberException::unavailable($why);
        }

        return $this->people->admit($person, $place, $decision, fn (): PromiseInterface => $this->checkAgain($sender, $place));
    }

    /** While somebody's work runs: nobody is looked up as long as the last answer about them is good. */
    private function checkAgain(Sender $sender, Place $place): PromiseInterface
    {
        $person = $this->members->lastKnown($sender->objectId);

        return $person !== null && $this->gate->current($person, $place) !== null
            ? resolve(null)
            : $this->letIn($sender, $place);
    }

    /**
     * What to call somebody whose words from earlier are to be quoted, or null when it is not
     * known right now that they are allowed: nobody is looked up for this.
     */
    public function nameToQuote(string $userId, Place $place): ?string
    {
        $person = $this->members->lastKnown($userId);

        return $person === null || $this->closed ? null : $this->gate->current($person, $place)?->principal?->label;
    }

    /** The bot stops. What waits is dropped, and nobody comes in any more. */
    public function close(): void
    {
        $this->closed = true;
        $this->waiting = [];
    }

    // ── waiting in line ─────────────────────────────────────────────────

    /** @param \Closure(): void $do */
    private function settle(string $conversationId, int $arrival, \Closure $do): void
    {
        if ($this->closed) {
            return;
        }
        $this->waiting[$conversationId][$arrival] = $do;
        while (($first = \array_key_first($this->waiting[$conversationId] ?? [])) !== null) {
            $next = $this->waiting[$conversationId][$first];
            if ($next === null) {
                return;
            }
            unset($this->waiting[$conversationId][$first]);
            $this->run($next);
        }
        unset($this->waiting[$conversationId]);
    }

    /**
     * An error in one message must not keep the next ones waiting, nor vanish in a promise.
     *
     * @param \Closure(): void $do
     */
    private function run(\Closure $do): void
    {
        if ($this->closed) {
            return;
        }
        try {
            $do();
        } catch (\Throwable $e) {
            $this->log->error('msteams_message_failed', ['error' => $e->getMessage()]);
        }
    }

    // ── telling people no ───────────────────────────────────────────────

    /**
     * @param array<mixed>             $activity
     * @param \Closure(string): void $say
     */
    private function turnAway(string $conversationId, array $activity, \Throwable $why, \Closure $say): void
    {
        $isRefused = $why instanceof MemberException && !$why->unavailable;
        $this->log->info($isRefused ? 'msteams_access_refused' : 'msteams_access_unavailable', [
            'user' => Sender::of($activity)->objectId ?? '',
            'why' => $why->getMessage(),
        ]);
        $this->tell($conversationId, $activity, Lang::t(match (true) {
            $isRefused => 'channels.msteams.access.refused',
            $why instanceof MemberException && $why->isUnconfirmed => 'channels.msteams.access.unconfirmed',
            default => 'channels.msteams.access.unavailable',
        }), $say);
    }

    /**
     * Says no to somebody as often as the settings allow, wherever they were turned away.
     *
     * @param array<mixed>             $activity
     * @param \Closure(string): void $say
     */
    public function tell(string $conversationId, array $activity, string $line, \Closure $say): void
    {
        $key = self::key($conversationId, $activity);
        $now = ($this->clock)();
        if (!$this->answersRefused || (isset($this->told[$key]) && $now - $this->told[$key] < self::QUIET_SECONDS)) {
            return;
        }
        unset($this->told[$key]);
        $this->told[$key] = $now;
        if (\count($this->told) > self::MAX_TOLD) {
            unset($this->told[\array_key_first($this->told)]);
        }
        $say($line);
    }

    /** @param array<mixed> $activity */
    private function admitted(string $conversationId, array $activity): void
    {
        unset($this->told[self::key($conversationId, $activity)]);
    }

    /** @param array<mixed> $activity */
    private static function key(string $conversationId, array $activity): string
    {
        $from = \is_array($activity['from'] ?? null) ? $activity['from'] : [];
        $who = Sender::of($activity)->objectId ?? (\is_string($from['id'] ?? null) ? $from['id'] : '');

        return $conversationId . "\0" . $who;
    }
}
