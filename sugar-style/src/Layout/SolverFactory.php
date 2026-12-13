<?php

declare(strict_types=1);

namespace SugarCraft\Style\Layout;

use SugarCraft\Constraints\CassowarySolver;
use SugarCraft\Constraints\GreedySolver;
use SugarCraft\Constraints\LayoutSolver;

/**
 * Factory for creating a {@see LayoutSolver} instance.
 *
 * Respects the SUGARCRAFT_LAYOUT_SOLVER env var:
 *  - "cassowary" → CassowarySolver (two-phase simplex option; discouraged
 *                  route — GreedySolver below stays the canonical default)
 *  - otherwise   → GreedySolver (default)
 *
 * The variable is a boot-time setting: it is read ONCE per process and the
 * decision memoized, so per-split solves cost no getenv. A mid-process
 * change takes effect only via {@see resetEnvironmentResolutionForTesting()}
 * (the test seam) or a fresh process. A fresh solver instance is still
 * constructed on every call — the factory caches the decision, never an
 * instance.
 *
 * Mirrors ratatui's pluggable solver architecture.
 */
final class SolverFactory
{
    /** @var bool tracks whether the cassowary deprecation notice has been raised */
    private static bool $cassowaryNoticeEmitted = false;

    /** @var bool|null the once-resolved SUGARCRAFT_LAYOUT_SOLVER decision (null = not yet read) */
    private static ?bool $cassowaryRequested = null;

    /**
     * Drop the memoized environment decision and the notice latch.
     * Test seam: production code resolves exactly once and never calls this.
     */
    public static function resetEnvironmentResolutionForTesting(): void
    {
        self::$cassowaryRequested     = null;
        self::$cassowaryNoticeEmitted = false;
    }

    /**
     * Pick the layout solver the environment asks for.
     *
     * Respects SUGARCRAFT_LAYOUT_SOLVER env var:
     *  - "cassowary" → CassowarySolver
     *  - otherwise   → GreedySolver (default)
     *
     * sugar-constraints's CassowarySolver is a real two-phase simplex again
     * as of the 2026-12 owner ruling ("a feature, not a shim") — it raises
     * no notice of its own. The ENV ROUTE, however, stays discouraged:
     * GreedySolver is the canonical default, and the simplex settles
     * degenerate and over-constrained sets at different (documented, pinned)
     * vertices than the greedy ladder. The selection is therefore reported
     * at deprecation severity: a one-time E_USER_DEPRECATED naming the env
     * var, marking a discouraged opt-in without alarm. It used to be an
     * E_USER_WARNING because the shim-era solver returned wrong sizes;
     * with that gone, a warning would only break hosts that escalate
     * warnings (PHPUnit `failOnWarning`, warning-to-exception handlers) over
     * a setting that selects a supported — just rarely desirable — solver.
     * Whether the notice is shown or logged is the host's
     * `error_reporting` / error-handler decision.
     */
    public static function fromEnvironment(): LayoutSolver
    {
        self::$cassowaryRequested ??= getenv('SUGARCRAFT_LAYOUT_SOLVER') === 'cassowary';
        if (self::$cassowaryRequested) {
            if (!self::$cassowaryNoticeEmitted) {
                self::$cassowaryNoticeEmitted = true;
                trigger_error(
                    'SUGARCRAFT_LAYOUT_SOLVER=cassowary selects the CassowarySolver two-phase simplex; '
                    . 'GreedySolver is the canonical default and the two solvers differ on recorded '
                    . 'edge policies. Unset the variable or use "greedy". This notice fires once per process.',
                    E_USER_DEPRECATED,
                );
            }
            return new CassowarySolver();
        }
        return new GreedySolver();
    }

    /**
     * Alias of {@see fromEnvironment()}, kept so callers written before the
     * rename keep working (external consumers track dev-master).
     *
     * @deprecated Use {@see fromEnvironment()}, which names what it does.
     */
    public static function default(): LayoutSolver
    {
        return self::fromEnvironment();
    }
}
