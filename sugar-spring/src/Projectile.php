<?php

declare(strict_types=1);

namespace SugarCraft\Spring;

/**
 * Newtonian-physics projectile. Mirrors charmbracelet/harmonica.NewProjectile.
 *
 * Each call to {@see update()} advances position by velocity and
 * velocity by acceleration; acceleration usually carries the gravity
 * vector. Use this for arcs / bouncing balls / particle-like animation.
 *
 * `$deltaTime` is the simulation step bake-in matching {@see Spring}'s
 * convention — pass the same value for every update().
 *
 * **State surface.** The promoted public readonly properties
 * (`$deltaTime`, `$position`, `$velocity`, `$acceleration`) are the
 * primary read surface; {@see position()}, {@see velocity()} and
 * {@see acceleration()} are documented aliases kept for symmetry with
 * {@see Spring}'s accessor grammar (finding 042). Both routes stay
 * pinned, so neither can quietly die while the other is tested.
 *
 * **Axis convention.** `gravity()` / `terminalGravity()` return **Y-up**
 * vectors (`{0, -9.81, 0}` / `{0, -53, 0}`) — the same values the upstream
 * Charmbracelet harmonica API ships, so an example copied from the harmonica
 * docs behaves here as it does there: gravity pulls toward negative Y, the
 * "up is up" reading those docs assume. The Y-down convention stays reachable
 * as `gravityYDown()` / `terminalGravityYDown()` for code that already maps
 * its own coordinates downward.
 *
 * **Reduced motion.** Deliberately ignores REDUCE_MOTION: this class is NOT
 * spring-based — it is a pure function of time with no target to snap *to*,
 * so the reduced-motion gate belongs in the application (mirror of the note
 * on {@see Spring::update()}).
 *
 * ```php
 * $p = Projectile::new(
 *     deltaTime: Spring::fps(60),
 *     position:  Point::zero(),
 *     velocity:  new Vector(5.0, 10.0),     // upward (Y-up)
 *     acceleration: Projectile::gravity(),   // pulls down (negative Y)
 * );
 * for ($i = 0; $i < 60; $i++) {
 *     $p = $p->update();
 * }
 * ```
 */
final class Projectile
{
    /** Standard gravity magnitude. Mirrors charmbracelet/harmonica.Gravity. */
    public const GRAVITY = 9.81;

    /** Approximate skydiver terminal velocity. Mirrors charmbracelet/harmonica.TerminalGravity. */
    public const TERMINAL_GRAVITY = 53.0;

    /**
     * Shared immutable gravity vectors — four keys, never grows (finding
     * 080): {@see Vector} is readonly, so handing every caller the same
     * instance is safe and a per-call `new` was pure allocation for the
     * ported-Go idiom's loop. These are the canonical home of the gravity
     * presets (the package-level Gravity façade was removed in 2.0.0).
     */
    private static array $gravityVectors = [];

    public function __construct(
        public readonly float  $deltaTime,
        public readonly Point  $position,
        public readonly Vector $velocity,
        public readonly Vector $acceleration,
    ) {
        // Fail-fast, by mechanism: with explicit Euler an INF dt is an INF
        // displacement, a NaN dt poisons every frame after the first, and a
        // negative dt integrates time backwards. Refuse the poison at
        // construction rather than propagate it.
        //
        // dt = 0 is deliberately ACCEPTED (finding 049): every Euler term
        // multiplies by it, so the step degenerates to a freeze — a useful
        // pause idiom, and update() short-circuits on it (finding 055).
        // The opposite ruling in Spring (dt <= 0 refused) is deliberate
        // too — see Spring::__construct's dt guard.
        if (!is_finite($deltaTime)) {
            throw new \InvalidArgumentException(Lang::t('projectile.dt_finite', ['deltaTime' => $deltaTime]));
        }
        if ($deltaTime < 0.0) {
            throw new \InvalidArgumentException(Lang::t('projectile.negative_dt', ['deltaTime' => $deltaTime]));
        }
        // Belt: unreachable by construction (finding 024). Vector and
        // Point refuse non-finite components at their own constructors and
        // every state property here is readonly, so the parse-at-the-
        // boundary door is those value classes, not this loop — no
        // reachable instance carries a non-finite component. Kept as an
        // honest second lock the way Spring labels its coefficient belt:
        // a handful of is_finite calls per construction, and it catches a
        // future relaxation of the value-class guards at this door.
        foreach (['position' => $position, 'velocity' => $velocity, 'acceleration' => $acceleration] as $name => $vector) {
            if (!is_finite($vector->x) || !is_finite($vector->y) || !is_finite($vector->z)) {
                throw new \InvalidArgumentException(Lang::t('projectile.components_finite', ['name' => $name]));
            }
        }
    }

    public static function new(
        float  $deltaTime,
        Point  $position,
        Vector $velocity,
        Vector $acceleration,
    ): self {
        return new self($deltaTime, $position, $velocity, $acceleration);
    }

    /**
     * Advance the simulation by one step. Returns a fresh Projectile, or
     * the receiver itself at the accepted dt=0 freeze; the original is
     * never mutated. Position += velocity·dt; velocity += acceleration·dt.
     *
     * Each step builds fresh {@see Point}/{@see Vector} instances, so a
     * state component that overflows to INF mid-simulation is refused by
     * their constructors with an {@see \InvalidArgumentException} naming
     * the component — callers should bound acceleration and velocity
     * rather than discover the throw live. Concretely that is about five
     * allocations per step (two `scale()` products, two `add()` results
     * and the returned Projectile): noise for a bouncing ball, worth
     * counting before driving a 500-particle swarm at frame cadence (the
     * examples/particle.php shape). A deltaTime of 0 is accepted
     * and freezes the integrator: update() short-circuits to the receiver
     * itself — every Euler term is multiplied by 0, so the rebuild could
     * only produce an identical state and the ~5 allocations were pure
     * churn (finding 055). The freeze contract is the unchanged VALUES;
     * same-instance is the fast path that delivers them, pinned so it
     * cannot silently regress (the constructor refuses only non-finite
     * and negative frame times; Spring's opposite dt = 0 ruling is
     * documented at its guard).
     *
     * **Mutability note.** Upstream `Projectile.Update()` returns a
     * `Point` (the new position only) and mutates the projectile in
     * place. PHP `update()` instead returns a new `Projectile` instance
     * (the receiver itself at the accepted dt=0 freeze) and leaves the
     * receiver untouched — matching the rest of the
     * SugarCraft stack's immutable-with pattern and avoiding spooky
     * action at a distance: keep a reference to an earlier frame for
     * replay or debugging and it stays exactly that frame.
     * The receiver keeps its old state; read the new
     * position off the RESULT and reassign: `$p = $p->update();`.
     */
    public function update(): self
    {
        if ($this->deltaTime === 0.0) {
            return $this;
        }
        $newPos = $this->position->add($this->velocity->scale($this->deltaTime));
        $newVel = $this->velocity->add($this->acceleration->scale($this->deltaTime));
        return $this->mutate(position: $newPos, velocity: $newVel);
    }

    /**
     * The single carrier door (finding 005): every derived instance — the
     * frame from update(), each fluent with*() below — is one constructor
     * call carrying the swapped fields and preserving the rest, so the
     * construction door's finite/negative-dt refusal guards the fluent
     * surface too. The constructor signature and semantics are unchanged.
     * Named `mutate()` per the repo-wide with*-via-mutate() convention
     * (candy-code S-X06 / MutateDriftGuardTest).
     */
    private function mutate(
        ?Point $position = null,
        ?Vector $velocity = null,
        ?Vector $acceleration = null,
        ?float $deltaTime = null,
    ): self {
        return new self(
            $deltaTime ?? $this->deltaTime,
            $position ?? $this->position,
            $velocity ?? $this->velocity,
            $acceleration ?? $this->acceleration,
        );
    }

    /** New projectile at $position, same velocity/acceleration/frame time. */
    public function withPosition(Point $position): self
    {
        return $this->mutate(position: $position);
    }

    /** New projectile with $velocity, same position/acceleration/frame time. */
    public function withVelocity(Vector $velocity): self
    {
        return $this->mutate(velocity: $velocity);
    }

    /** New projectile with $acceleration, same position/velocity/frame time. */
    public function withAcceleration(Vector $acceleration): self
    {
        return $this->mutate(acceleration: $acceleration);
    }

    /**
     * New projectile stepping at $deltaTime, same state. 0.0 is a LEGAL
     * value here (the accepted-freeze idiom, finding 049) and must not be
     * swallowed by a naive null-coalescing mutate() — pinned.
     */
    public function withDeltaTime(float $deltaTime): self
    {
        return $this->mutate(deltaTime: $deltaTime);
    }

    public function position(): Point      { return $this->position; }
    public function velocity(): Vector     { return $this->velocity; }
    public function acceleration(): Vector { return $this->acceleration; }

    /**
     * Gravity vector — Y-up, matching upstream harmonica
     * `Gravity = Vector{0, -9.81, 0}`. Use this when porting examples
     * from the harmonica docs verbatim. Returns a shared immutable
     * instance (see the memo above).
     */
    public static function gravity(): Vector
    {
        return self::$gravityVectors['gravityYUp'] ??= new Vector(0.0, -self::GRAVITY, 0.0);
    }

    /**
     * Terminal-velocity gravity — Y-up, matching upstream harmonica
     * `TerminalGravity = Vector{0, -53, 0}`. Shared immutable instance.
     */
    public static function terminalGravity(): Vector
    {
        return self::$gravityVectors['terminalGravityYUp'] ??= new Vector(0.0, -self::TERMINAL_GRAVITY, 0.0);
    }

    /**
     * Legacy Y-down gravity. Earlier versions of SugarSpring used
     * `(0, +9.81, 0)` (Y-down) — kept here so existing PHP code that
     * relied on the old convention can opt back in via a single name
     * change without flipping every Y-coord in the model. Shared
     * immutable instance.
     */
    public static function gravityYDown(): Vector
    {
        return self::$gravityVectors['gravityYDown'] ??= new Vector(0.0, self::GRAVITY, 0.0);
    }

    /**
     * Legacy Y-down terminal-velocity gravity. See {@see gravityYDown()}.
     * Shared immutable instance.
     */
    public static function terminalGravityYDown(): Vector
    {
        return self::$gravityVectors['terminalGravityYDown'] ??= new Vector(0.0, self::TERMINAL_GRAVITY, 0.0);
    }
}
