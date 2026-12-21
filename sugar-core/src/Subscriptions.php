<?php

declare(strict_types=1);

namespace SugarCraft\Core;

/**
 * Immutable collection of {@see Subscription} value objects with a
 * fluent builder surface.
 *
 * Models return an instance from their {@see Model::subscriptions()} method.
 * The runtime diffs the old set against the new one on each update cycle,
 * starting new subscriptions, cancelling dropped ones, and leaving stable
 * ones untouched — stable means the kind+params+producer signature matches,
 * so re-registering an id with a new producer or interval retunes the live
 * arm (stop-old, arm-new) instead of no-oping.
 *
 * Wither parameter order is not uniform (sugar-core-052: tabled, not
 * fixed — the signatures are the shipped contract):
 *
 * | wither       | parameter order                       |
 * |--------------|-------------------------------------|
 * | `withTick`   | id, seconds, produce                |
 * | `withKey`    | id, produce, interval (default 0.1) |
 * | `withSignal` | id, signo, produce                  |
 * | `withCustom` | id, params, produce                 |
 *
 * `withKey` is the odd arm: its producer precedes the interval, where
 * the others put the kind-payload second. The same split exists
 * producer-side on `Cmd`: `Cmd::every` producers receive a
 * `DateTimeImmutable`, `Cmd::tick` producers receive nothing
 * ({@see TickRequest}). Rows handed to the constructor by hand skip the
 * withers entirely — the Program's subscription pump validates params
 * at arm time, not at construction: a missing or misnamed `seconds`
 * (Tick) or `signo` (Signal) throws, while a missing `interval` falls
 * back to the per-type default (0.1s for Key, 1.0s for Custom).
 */
final class Subscriptions
{
    /**
     * @param list<Subscription> $subscriptions
     */
    public function __construct(
        private readonly array $subscriptions = [],
    ) {
    }

    /**
     * Add a tick subscription — fires `produce` every `$seconds`.
     *
     * @param non-empty-string $id
     * @param \Closure(): Msg $produce
     */
    public function withTick(string $id, float $seconds, \Closure $produce): self
    {
        return new self(array_merge($this->subscriptions, [
            new Subscription($id, Kind::Tick, ['seconds' => $seconds], $produce),
        ]));
    }

    /**
     * Add a key subscription — `produce` runs on a fixed-interval POLL
     * (every `$intervalSeconds`, default 100 ms), not on keyboard events.
     * The poll is the shipped mechanism: an event-driven
     * key subscription would need the input reader to fan out to
     * subscribers, a redesign the owner gates. Produce closures should be
     * cheap; the interval is the tuning seam.
     *
     * @param non-empty-string $id
     * @param \Closure(): Msg $produce
     */
    public function withKey(string $id, \Closure $produce, float $intervalSeconds = 0.1): self
    {
        return new self(array_merge($this->subscriptions, [
            new Subscription($id, Kind::Key, ['interval' => $intervalSeconds], $produce),
        ]));
    }

    /**
     * Add a signal subscription — fires `produce` when the given signal fires.
     *
     * @param non-empty-string $id
     * @param int $signo Signal number (e.g., SIGWINCH)
     * @param \Closure(): Msg $produce
     */
    public function withSignal(string $id, int $signo, \Closure $produce): self
    {
        return new self(array_merge($this->subscriptions, [
            new Subscription($id, Kind::Signal, ['signo' => $signo], $produce),
        ]));
    }

    /**
     * Add a custom subscription.
     *
     * sc-35/DX-14: the engine consumes `params['interval']` (poll seconds,
     * default 1.0) — the same rate key the Key kind reads; Tick's own key
     * is `seconds`. Unifying the two names is a BREAKING choice this row
     * deliberately does not take; until the owner rules, document-and-
     * prefer-the-factories is the shipped contract. Any other key in
     * $params is caller-private.
     *
     * @param non-empty-string $id
     * @param array<string,mixed> $params consumed schema: interval
     * @param \Closure(): Msg $produce
     */
    public function withCustom(string $id, array $params, \Closure $produce): self
    {
        return new self(array_merge($this->subscriptions, [
            new Subscription($id, Kind::Custom, $params, $produce),
        ]));
    }

    /**
     * @return list<Subscription>
     */
    public function all(): array
    {
        return $this->subscriptions;
    }

    /**
     * Check whether any subscription with the given id exists.
     */
    public function has(string $id): bool
    {
        foreach ($this->subscriptions as $s) {
            if ($s->id === $id) {
                return true;
            }
        }
        return false;
    }
}
