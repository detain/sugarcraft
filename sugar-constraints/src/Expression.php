<?php

declare(strict_types=1);

namespace SugarCraft\Constraints;

/**
 * Linear expression: sum(a_i * x_i) + c.
 *
 * Mirrors the Cassowary algorithm's Expression row form (no
 * charmbracelet/ratatui counterpart).
 *
 * Formerly the fully-public mutable builder of the retired simplex prototype.
 * Both fields are now frozen: `$terms` and `$constant` are private readonly,
 * seeded by the constructor and read via the bare {@see terms()} and
 * {@see constant()} accessors (PHP array value semantics make every terms()
 * read a defensive copy). The arithmetic methods build results through the
 * constructor, never through field writes, and {@see withConstant()} is the
 * fluent door for a changed scalar term. The 2026-11 freeze retired the last
 * asymmetry: the static factory that used to squat on the reader name
 * `constant()` (PHP forbids a static and an instance method sharing one) is
 * now `ofConstant()`, matching the house factory vocabulary.
 *
 * {@see CassowarySolver} consumes it: every LP row of the two-phase simplex is
 * encoded as one Expression before tableau assembly, so the frozen VO finally
 * has its owner-ruling consumer back (2026-12: "Expression stays with it").
 * The encode side assembles each row as one integer-indexed coefficient map —
 * columns are indexed once at encode, so per-term arithmetic touches are int
 * writes, not string-key hashtable merges (sc-S09) — and delivers it through
 * the single-allocation {@see fromTerms()} seam: a t-term row costs one
 * Expression, not t throwaway chained intermediates. The immutable
 * {@see plus()}/{@see minus()}/{@see times()} chain stays byte-unchanged for
 * callers outside the encode path.
 * {@see GreedySolver} still works in integer cells, not linear terms. It stays
 * NOT part of sugar-constraints's supported surface — {@see LayoutSolver} is
 * the only public contract — so no downstream lib should depend on it.
 *
 * Hand-carried withers (dated exemption, S-X06 ruling 2026-11-13, stamped
 * 2026-12-16, extended by sc-S09 the same day the encode seam landed):
 * withConstant() constructs `new self(...)` directly — two constructor inputs,
 * well under the seven-input mutate() threshold, and the arithmetic methods
 * and the fromTerms() factory build through the constructor for the same
 * reason.
 *
 * Coefficient keys are opaque: the arithmetic chain reads and writes them by
 * identity only, so string variable names (chaining callers) and integer
 * column indices (the {@see CassowarySolver} encode path) are both valid.
 *
 * @internal
 */
final class Expression
{
    /** @param array<array-key, float> $terms Variable coefficients */
    public function __construct(
        private readonly array $terms = [],
        private readonly float $constant = 0.0,
    ) {
    }

    /**
     * Bare reader for the coefficient map (returns a copy — arrays are values).
     *
     * @return array<array-key, float>
     */
    public function terms(): array
    {
        return $this->terms;
    }

    /**
     * Bare reader for the scalar term — the name the static factory used to
     * occupy; the factory is {@see ofConstant()} now.
     */
    public function constant(): float
    {
        return $this->constant;
    }

    /**
     * Fluent door for the scalar term: same terms, new constant, new instance.
     */
    public function withConstant(float $value): self
    {
        return new self($this->terms, $value);
    }

    public static function zero(): self
    {
        return new self();
    }

    public static function ofConstant(float $c): self
    {
        return new self([], $c);
    }

    public static function variable(string $name, float $coef = 1.0): self
    {
        return new self([$name => $coef], 0.0);
    }

    /**
     * Single-allocation seam for a prepared coefficient map (sc-S09): the
     * {@see CassowarySolver} encode path assembles each LP row as one
     * integer-indexed array of writes and hands it here, so a t-term row
     * costs one Expression and t plain array writes — no throwaway chained
     * intermediates, no per-term string-key merges. Keys are opaque, so the
     * map may be int-indexed (the encode seam) or name-keyed (callers
     * pre-merging by hand); the array rides through untouched.
     *
     * @param array<array-key, float> $terms
     */
    public static function fromTerms(array $terms, float $constant = 0.0): self
    {
        return new self($terms, $constant);
    }

    public function plus(Expression $other): self
    {
        $summed = $this->terms;
        foreach ($other->terms as $name => $coef) {
            $summed[$name] = ($summed[$name] ?? 0.0) + $coef;
        }
        return new self($summed, $this->constant + $other->constant);
    }

    public function minus(Expression $other): self
    {
        return $this->plus(new self(
            array_map(fn($v) => -$v, $other->terms),
            -$other->constant
        ));
    }

    public function times(float $scalar): self
    {
        return new self(
            array_map(static fn(float $v): float => $v * $scalar, $this->terms),
            $this->constant * $scalar,
        );
    }
}
