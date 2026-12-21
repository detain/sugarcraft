<?php

declare(strict_types=1);

namespace SugarCraft\Style;

use SugarCraft\Core\Util\ColorProfile;

/**
 * Per-writer rendering context. Mirrors charmbracelet/lipgloss.Renderer —
 * a small value object that bundles a {@see ColorProfile} and a
 * "dark background" flag so callers can branch on those without
 * threading them through every {@see Style} construction.
 *
 * Upstream charmbracelet/lipgloss exposes `NewRenderer(out)` to associate a
 * rendering context with an output writer. PHP's stream model is
 * coarser, so this implementation is a pure value object — no
 * embedded writer. Pair with {@see Output::fprint()} when you need
 * to write to a specific stream.
 *
 * ```php
 * $r = Renderer::new()
 *     ->withColorProfile(ColorProfile::Ansi256)
 *     ->withHasDarkBackground(true);
 *
 * // Hand a Style the renderer's profile in one call.
 * $bold = $r->newStyle()->bold()->render('hi');
 *
 * // Branch a color pick on dark background:
 * $col  = ($r->lightDark())($lightCol, $darkCol);
 * ```
 */
final class Renderer
{
    /**
     * Cap on {@see self::$environmentMemo} entries: a churning environment
     * (test suites that loop putenv) must not grow the memo forever. The
     * detect() answer is deterministic per fingerprint, so eviction only
     * ever costs a recompute.
     */
    private const ENVIRONMENT_MEMO_CAP = 32;

    /**
     * The environment variables the detection ladder actually reads —
     * sugar-core's `ColorProfile::defaultEnv()` roster; the
     * sugar-colorprofile chain consults a subset of these names.
     *
     * Dated guard (2026-12-20, st-S11): this roster only gates the fast
     * path below, never the memo key — a value outside it cannot change
     * the detect() answer. If core widens its roster, widen this one in
     * lockstep.
     */
    private const DETECTED_ENV_VARS = [
        'NO_COLOR', 'CLICOLOR', 'CLICOLOR_FORCE', 'FORCE_COLOR',
        'TERM', 'COLORTERM', 'TERM_PROGRAM',
        'WT_SESSION', 'TMUX', 'STY', 'GOOGLE_CLOUD_SHELL',
        'CI', 'GITHUB_ACTIONS', 'GITLAB_CI', 'BUILDKITE',
    ];

    /**
     * Per-process memo of {@see fromEnvironment()} detections keyed by the
     * ambient environment fingerprint (finding 063: every construction re-ran
     * the detection ladder — twelve getenv() reads plus the chain walk — for
     * an answer that cannot change while the environment behind it does not).
     *
     * Keyed rather than a single `??=` slot: hosts and tests legitimately flip
     * environment variables mid-process, and a fingerprint-keyed memo simply
     * recomputes for the new environment while reusing the identical immutable
     * Renderer for a repeated one. The key is the FULL merged environment
     * rather than a copy of core's private variable roster: the roster is a
     * core detail, and if core ever widened it a 12-var key would serve stale
     * answers, while a superset key only over-invalidates (a recompute is the
     * work every call already paid today). Same idiom as
     * {@see \SugarCraft\Style\Layout\SolverFactory} and {@see Theme::$adaptiveMemo},
     * separate statics.
     *
     * @var array<string, self>
     */
    private static array $environmentMemo = [];

    /**
     * Single-slot fast path ahead of the full fingerprint (finding 007,
     * st-S11: the memo saved the detection ladder but not the
     * `md5(serialize(ksort($_ENV + getenv())))` walk itself, which every
     * call paid before the lookup). When the env KEY-SET md5 is
     * byte-identical to the last call AND the values of
     * {@see self::DETECTED_ENV_VARS} are unchanged, the previous full
     * fingerprint is reused and the memo lookup proceeds on it — zero
     * serialize/ksort on the hit path. A change confined to unrostered
     * values cannot flip the detect() answer, so reusing the fingerprint
     * for it is the same answer the recompute would have produced; the
     * full hash stays the memo key and is still recomputed on every miss,
     * keeping the superset-key anti-staleness guarantee above.
     *
     * Cleared with the memo by {@see resetEnvironmentMemoForTesting()}.
     */
    private static ?string $fastKeySetHash = null;

    /** @var array<string, string|false>|null touched values behind {@see self::$fastKeySetHash} */
    private static ?array $fastTouchedValues = null;

    /** @var string|null full fingerprint computed when the fast slot was last filled */
    private static ?string $fastFingerprint = null;

    /**
     * Cap on {@see self::$styleMemo} entries (finding 006, st-S10): the key
     * is caller-chosen, so a long-lived renderer must not grow the memo
     * forever. On overflow the OLDEST entry is dropped rather than the whole
     * memo cleared (the {@see self::ENVIRONMENT_MEMO_CAP} shape): style keys
     * are a working set, and a hot render loop has just started using the
     * newest keys — evicting the coldest entry keeps that set warm. Either
     * way eviction only ever costs a re-build.
     */
    private const STYLE_MEMO_CAP = 32;

    /**
     * Per-renderer keyed style memo behind {@see styleFor()} ("build once,
     * render many", finding 006). Instance state, not a static: a derived
     * renderer ({@see withColorProfile()}/{@see withHasDarkBackground()})
     * starts with an empty memo, so a Style built under one profile can
     * never be served to another — the cross-profile staleness the rejected
     * `Style::cache()` static alternative risked (Phase-5 row
     * D:sugar-style:sugar-style-STEP-10, resolved Renderer-carried). Same
     * internal-cache-on-an-immutable-value-object shape as {@see Style}'s
     * own render memo.
     *
     * @var array<string, Style>
     */
    private array $styleMemo = [];

    private function __construct(
        public readonly ColorProfile $colorProfile,
        public readonly bool $hasDarkBackground,
    ) {}

    /**
     * Default renderer: TrueColor profile, dark background.
     * Convenience for the common case (most modern terminals).
     */
    public static function new(): self
    {
        return new self(ColorProfile::TrueColor, true);
    }

    /**
     * Auto-detect the color profile from the environment via
     * {@see ColorProfile::detectTerminal()}, memoised per process and per
     * distinct environment fingerprint ({@see self::$environmentMemo}). The
     * dumb-terminal veto matters here: `TERM=dumb` answers NoTty, so no SGR
     * reaches a terminal that cannot honor it, as before P1-10a. The
     * dark-background flag stays at its default (true) since that's not
     * detectable without an OSC 11 round trip — toggle it explicitly via
     * {@see withHasDarkBackground()} once the program has the answer.
     */
    public static function fromEnvironment(): self
    {
        $key = self::environmentFingerprint();
        if (isset(self::$environmentMemo[$key])) {
            return self::$environmentMemo[$key];
        }

        if (count(self::$environmentMemo) >= self::ENVIRONMENT_MEMO_CAP) {
            self::$environmentMemo = [];
        }

        return self::$environmentMemo[$key] = new self(ColorProfile::detectTerminal(), true);
    }

    /**
     * Drop every memoised environment detection. Same seam shape as
     * {@see \SugarCraft\Style\Layout\SolverFactory::resetEnvironmentResolutionForTesting()},
     * separate statics — tests that flip color variables call this to
     * start from a cold memo.
     */
    public static function resetEnvironmentMemoForTesting(): void
    {
        self::$environmentMemo = [];
        self::$fastKeySetHash = null;
        self::$fastTouchedValues = null;
        self::$fastFingerprint = null;
    }

    /**
     * Fingerprint of the ambient environment as {@see ColorProfile::detect()}
     * would read it: the merged `$_ENV` + `getenv()` map that sugar-core's
     * roster gate and sugar-colorprofile's chain both resolve against,
     * key-sorted so the memo never splits on map ordering.
     *
     * The single-slot fast path ({@see self::$fastKeySetHash}) answers from
     * the previous call when the key-set md5 and the touched values both
     * match; only a miss pays the sorted full-map serialize below.
     */
    private static function environmentFingerprint(): string
    {
        /** @var array<string, string> $env */
        $env = array_merge($_ENV, getenv() ?: []);
        $keyNames = array_keys($env);
        sort($keyNames);
        $keySetHash = md5(implode("\0", $keyNames));
        $touched = self::touchedValues();

        if (
            self::$fastFingerprint !== null
            && $keySetHash === self::$fastKeySetHash
            && $touched === self::$fastTouchedValues
        ) {
            return self::$fastFingerprint;
        }

        ksort($env);
        $fingerprint = md5(serialize($env));
        self::$fastKeySetHash = $keySetHash;
        self::$fastTouchedValues = $touched;
        self::$fastFingerprint = $fingerprint;

        return $fingerprint;
    }

    /**
     * Current values of the variables the detection ladder reads, for the
     * fast path's cheap touched check. `getenv()` mirrors core's
     * `defaultEnv()` read exactly (string value or false when unset).
     *
     * @return array<string, string|false>
     */
    private static function touchedValues(): array
    {
        $touched = [];
        foreach (self::DETECTED_ENV_VARS as $name) {
            $touched[$name] = getenv($name);
        }

        return $touched;
    }

    /** Override the color profile (downsamples colors when rendering). */
    public function withColorProfile(ColorProfile $p): self
    {
        return new self($p, $this->hasDarkBackground);
    }

    /**
     * Override the dark-background flag. Bubble Tea programs set this
     * from a `BackgroundColorMsg::isDark()` reply on startup; for
     * non-interactive output, leave at the default.
     */
    public function withHasDarkBackground(bool $isDark): self
    {
        return new self($this->colorProfile, $isDark);
    }

    /**
     * Create a fresh {@see Style} pre-configured with this renderer's
     * color profile. Equivalent to `Style::new()->colorProfile($p)`.
     */
    public function newStyle(): Style
    {
        return Style::new()->colorProfile($this->colorProfile);
    }

    /**
     * Memoised style build: run {@see $build} once per key on this renderer
     * and hand out the identical immutable {@see Style} on every later call
     * — the mechanical seam behind the README's "build once, render many"
     * rule (finding 006). The memo is bounded by
     * {@see self::STYLE_MEMO_CAP} with oldest-entry eviction.
     *
     * Keys are per-renderer: {@see fromEnvironment()} hands out
     * process-shared instances, so callers reaching for a private key space
     * derive their own renderer ({@see new()} or a {@see withColorProfile()}
     * copy) instead of minting one shared key from two components.
     *
     * @param callable(): Style $build
     */
    public function styleFor(string $key, callable $build): Style
    {
        if (isset($this->styleMemo[$key])) {
            return $this->styleMemo[$key];
        }

        if (count($this->styleMemo) >= self::STYLE_MEMO_CAP) {
            unset($this->styleMemo[array_key_first($this->styleMemo)]);
        }

        return $this->styleMemo[$key] = $build();
    }

    /**
     * Bind this renderer's `hasDarkBackground` to a {@see LightDark}
     * picker. Equivalent to `LightDark::picker($r->hasDarkBackground)`.
     *
     * @return \Closure(\SugarCraft\Core\Util\Color, \SugarCraft\Core\Util\Color): \SugarCraft\Core\Util\Color
     */
    public function lightDark(): \Closure
    {
        return LightDark::picker($this->hasDarkBackground);
    }

    /**
     * Resolve an {@see AdaptiveColor} with this renderer's dark-bg
     * flag. Mirrors charmbracelet/lipgloss.Renderer.HasDarkBackground +
     * adaptive pick.
     */
    public function resolveAdaptive(AdaptiveColor $color): \SugarCraft\Core\Util\Color
    {
        return $color->pick($this->hasDarkBackground);
    }
}
