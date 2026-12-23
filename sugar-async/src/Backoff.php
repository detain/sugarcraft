<?php

declare(strict_types=1);

namespace SugarCraft\Async;

use SugarCraft\Core\Concerns\Mutable;

/**
 * One pure backoff law: exponential ceiling, optional full jitter, and a
 * server-supplied hint that outranks both.
 *
 * The whole Retry/Backoff family speaks one public unit — SECONDS, as a
 * float — and this class is its schedule. The law is a CEILING —
 * `min(capSeconds, baseSeconds * factor^(n-1))` — and {@see withJitter()}
 * turns what a caller actually waits into a uniform draw over
 * `[0, ceiling]` ("full jitter": the draw, not a +/- band, is what
 * decorrelates a fleet retrying in lockstep). A {@see serverHint()} (a
 * `Retry-After`) wins outright and is NEVER jittered: the server named the
 * instant it wants us back, and jittering below it would be a rude retry while
 * jittering above it would be a pointless one.
 *
 * Attempts are 1-based: `forAttempt(1)` is the wait after the FIRST failure.
 * Callers that count from zero pass `$n + 1`.
 *
 * Pure means no clock, no sleep, no loop: the draw source is an injectable
 * `callable(float $ceilingSeconds): float`, so a test pins the edges without
 * touching a seed. Every waiting seat in the package arms a delay read from
 * here — {@see Retry::retry()}, {@see Retry::reconnect()},
 * {@see Retry::bounded()} and the `Poll` ladders — which is what retired the
 * seconds/fraction jitter {@see Retry::retry()} used to carry for
 * compatibility (sugar-async-015): there is no second law left to keep in
 * step, and a caller that wants a different one changes this object.
 *
 * Seven positional inputs, and two of them are adjacent same-typed nullables
 * (`?float $hintSeconds`, `?int $attempts`): past that arity a hand-replicated
 * `new self(...)` list in every wither is a live drift hazard, because a
 * mid-order field insert swaps those two slots in all four sites at once and
 * nothing complains. So every wither names ONLY what it changes and goes
 * through the one name-keyed carrier — {@see Mutable} (AGENTS.md S-X06, the
 * >=7-positional-fields rule). The census pin in `tests/BackoffTest.php`
 * enforces the parity that makes the splat order-proof.
 */
final class Backoff
{
    use Mutable;

    /**
     * The draw source, kept as a `Closure` because PHP has no `callable`
     * property type: a bare `private $rng` with a docblock type is invisible to
     * static analysis in an otherwise fully-typed class. Any callable still
     * enters through {@see withJitter()}, which normalises it here.
     */
    private readonly ?\Closure $rng;

    /**
     * @param (callable(float): float)|null $rng
     */
    private function __construct(
        public readonly float $baseSeconds,
        public readonly float $factor,
        public readonly ?float $capSeconds,
        public readonly bool $jitter,
        public readonly ?float $hintSeconds,
        public readonly ?int $attempts,
        ?callable $rng,
    ) {
        $this->rng = $rng === null ? null : \Closure::fromCallable($rng);
    }

    /**
     * @param float $baseSeconds  Ceiling of the wait after the first failure (seconds, > 0)
     * @param float $factor  Growth per further failure (>= 1; 1.0 is a fixed tick)
     * @param float|null $capSeconds  Ceiling of the ceiling; null is uncapped
     */
    public static function new(float $baseSeconds, float $factor = 2.0, ?float $capSeconds = null): self
    {
        if ($baseSeconds <= 0 || !is_finite($baseSeconds)) {
            throw new \InvalidArgumentException('Base must be a positive finite number of seconds');
        }
        if ($factor < 1.0 || !is_finite($factor)) {
            throw new \InvalidArgumentException('Factor must be a finite number >= 1');
        }
        if ($capSeconds !== null && $capSeconds < 0) {
            throw new \InvalidArgumentException('Cap must be >= 0 when set');
        }

        return new self($baseSeconds, $factor, $capSeconds, false, null, null, null);
    }

    /**
     * Wait a uniform draw over `[0, ceiling]` instead of the ceiling itself.
     *
     * @param (callable(float): float)|null $rng  Draw source: given the ceiling
     *        in seconds, returns a float. Clamped into `[0, ceiling]` whatever
     *        it returns. Null draws uniformly over the ceiling from random_int()
     *        (CSPRNG — does not touch mt_srand() state).
     */
    public function withJitter(?callable $rng = null): self
    {
        return $this->mutate(['jitter' => true, 'rng' => $rng]);
    }

    /**
     * Back to the deterministic ceiling.
     *
     * The generator is CARRIED, not dropped: `forAttempt()` never consults it
     * while jitter is off, so nulling it here would destroy a caller-seeded
     * draw source through a state change the method name says nothing about —
     * an invisible loss of reproducibility. Going back to the CSPRNG default is
     * an explicit act at the call site instead: {@see withJitter()} with no
     * argument.
     */
    public function withoutJitter(): self
    {
        return $this->mutate(['jitter' => false]);
    }

    /**
     * The server's own instruction (seconds, e.g. a parsed Retry-After). While
     * set, {@see forAttempt()} returns it un-jittered and un-capped by
     * $capSeconds — clamping a server's instruction is the caller's policy,
     * applied before it gets here. Null clears it.
     */
    public function serverHint(?float $seconds): self
    {
        if ($seconds !== null && ($seconds < 0 || !is_finite($seconds))) {
            throw new \InvalidArgumentException('Server hint must be a finite number of seconds >= 0');
        }

        return $this->mutate(['hintSeconds' => $seconds]);
    }

    /**
     * Total tries allowed; null (the default) retries forever. See
     * {@see allows()}.
     */
    public function withAttempts(?int $attempts): self
    {
        if ($attempts !== null && $attempts < 1) {
            throw new \InvalidArgumentException('Attempts must be >= 1 when set');
        }

        return $this->mutate(['attempts' => $attempts]);
    }

    /**
     * Whether a retry may follow the $n-th failure: with N total attempts the
     * N-th failure is final. Always true for the null (forever) budget.
     */
    public function allows(int $n): bool
    {
        return $this->attempts === null || $n < $this->attempts;
    }

    /** The deterministic ceiling after the $n-th failure, seconds. 0.0 for $n < 1. */
    public function ceiling(int $n): float
    {
        if ($n < 1) {
            return 0.0;
        }
        $raw = $this->baseSeconds * ($this->factor ** ($n - 1));
        if ($this->capSeconds !== null) {
            $raw = min($raw, $this->capSeconds);
        }

        // Past float range the ladder has overflowed to INF; an uncapped
        // schedule that large is already "never", and INF says so to every
        // consumer (a loop timer or a budget clamp) without a magic int.
        return $raw;
    }

    /**
     * How long to wait after the $n-th failure, in seconds: the server hint if
     * one is set, else the ceiling — drawn down by full jitter when enabled.
     */
    public function forAttempt(int $n): float
    {
        if ($this->hintSeconds !== null) {
            return $this->hintSeconds;
        }

        $ceiling = $this->ceiling($n);
        if (!$this->jitter || $ceiling <= 0.0) {
            return $ceiling;
        }
        if ($this->rng !== null) {
            return max(0.0, min($ceiling, (float) ($this->rng)($ceiling)));
        }

        // Uniform float draw over [0, ceiling] from the CSPRNG int source:
        // random_int() rather than mt_rand() so no caller's mt_srand() seed is
        // read or perturbed.
        return $ceiling * (random_int(0, PHP_INT_MAX) / PHP_INT_MAX);
    }
}
