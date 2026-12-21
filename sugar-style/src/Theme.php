<?php

declare(strict_types=1);

namespace SugarCraft\Style;

use SugarCraft\Core\Util\Color;
use SugarCraft\Core\Util\Palettes;

/**
 * Canonical theme palette — the single source of truth for terminal
 * color schemes across SugarCraft consumer libs.
 *
 * Mirrors Rich's themes.Style / glamour.Styles — NOT in lipgloss: the
 * dossier records the theme system as absent from the lipgloss surface
 * ("Theme system | lipgloss v2: ✗") and proposed this class off Rich's
 * Theme (docs/research/libraries/sugar-style-research.md §5); the named
 * factories below are fleet additions, not upstream ports.
 *
 * ONE VOCABULARY FOR BOTH DOORS. The 13 typed colour slots
 * (`withPrimary(Color)` … `withCursor(Color)`) and the semantic role
 * registry speak the same 13 names ({@see SLOT_NAMES}): a role is a slot
 * name, and `withStyle('primary', $style)` binds full SGR intent to the
 * same semantic point the typed door paints with a color. The registry
 * accepts no other spelling — an unknown role refuses at the write
 * naming the closest slot ({@see requireKnownRoles()}), so a typo like
 * `'primery'` stores no orphan beside a live `withPrimary()`. The
 * typed-vs-stringly pair is therefore one vocabulary with two value
 * shapes, not two namespaces; the read doors stay split on purpose
 * ({@see style()} lenient, {@see hasStyle()} the existence check).
 */
final class Theme
{
    /**
     * Memo of {@see adaptive()} results keyed by the raw COLORFGBG value
     * plus the requested fallback polarity (finding 058's repeated
     * getenv()/palette cost). Keyed rather than a single `??=` slot:
     * callers — tests included — legitimately flip the environment
     * between calls, and a value-keyed memo simply recomputes for the
     * new value while reusing the identical immutable Theme for a
     * repeated one. The key space is bounded by whatever a host exports
     * (one variable), so no cap is needed.
     *
     * @var array<string, self>
     */
    private static array $adaptiveMemo = [];

    /**
     * Per-name memo for the zero-arg named theme constructors (ST-35,
     * finding 065). The family is a fixed roster — dark/light/dracula/
     * tokyoNight/oneDark/githubDark/solarizedDark/solarizedLight/ansi —
     * so the cache cannot grow past its nine keys and needs no eviction.
     * Sharing instances is sound because Theme is a final readonly value
     * object: every `with*()` copy builds a fresh instance and nothing can
     * mutate a cached one. {@see Theme::for()} and the adaptive fallback
     * path pick through the memoized ctors, so they benefit without keying
     * here. Reset seam follows the
     * {@see \SugarCraft\Constraints\SolverFactory::resetEnvironmentResolutionForTesting()}
     * and sugar-style Renderer ST-20 precedent.
     *
     * @var array<string, self>
     */
    private static array $ctorMemo = [];

    /**
     * Test seam: drop the named-ctor memo so the next read rebuilds.
     *
     * @internal for cache-invalidation pins only (StyleSgrCacheTest family).
     */
    public static function resetNamedCtorMemoForTesting(): void
    {
        self::$ctorMemo = [];
    }

    /**
     * The role vocabulary: the 13 colour-slot names, exactly as the
     * constructor threads them through the private {@see with()} choke.
     * The Style registry speaks only these ({@see style()},
     * {@see withStyle()}) — typed and stringly doors share one roster —
     * and the closest-match refusals scan this data, so a renamed slot
     * renames its suggestion for free.
     *
     * @var list<string>
     */
    private const SLOT_NAMES = [
        'foreground',
        'background',
        'primary',
        'secondary',
        'accent',
        'muted',
        'error',
        'warning',
        'success',
        'info',
        'border',
        'separator',
        'cursor',
    ];

    /**
     * @param Color $foreground  Primary text color
     * @param Color $background  Canvas color
     * @param Color $primary     Main interactive / brand color
     * @param Color $secondary   Supporting color
     * @param Color $accent      Accent color; defaults to $primary in basic themes, distinct in richer named themes
     * @param Color $muted       Muted color; defaults to $secondary in basic themes, distinct in richer named themes
     * @param Color $error      Error / danger state
     * @param Color $warning    Warning state
     * @param Color $success    Positive / confirmation state
     * @param Color $info       Informational / neutral state
     * @param Color $border     Border / divider color
     * @param Color $separator  Row / column separator (lighter than border)
     * @param Color $cursor     Caret / pointer color
     * @param array<string,Style> $styles Role name → Style bindings, keys
     *                                    limited to {@see SLOT_NAMES}
     *                                    (the semantic-role family
     *                                    {@see style()}; default empty)
     * @return self
     */
    public function __construct(
        public readonly Color $foreground,
        public readonly Color $background,
        public readonly Color $primary,
        public readonly Color $secondary,
        public readonly Color $accent,
        public readonly Color $muted,
        public readonly Color $error,
        public readonly Color $warning,
        public readonly Color $success,
        public readonly Color $info,
        public readonly Color $border,
        public readonly Color $separator,
        public readonly Color $cursor,
        public readonly array $styles = [],
    ) {
        self::requireKnownRoles($this->styles);
    }

    // ─── Named constructors ─────────────────────────────────────────────

    /** Fleet addition — named dark palette (see the class note). */
    public static function dark(): self
    {
        return self::$ctorMemo["dark"] ??= self::buildDark();
    }

    private static function buildDark(): self
    {
        return new self(
            foreground:  Color::hex('#c5c9d4'),
            background:  Color::hex('#0e0e14'),
            primary:      Color::hex('#7091f5'),
            secondary:    Color::hex('#8b8fa8'),
            accent:       Color::hex('#7091f5'),
            muted:        Color::hex('#8b8fa8'),
            error:        Color::hex('#f5a0a0'),
            warning:      Color::hex('#e6c98a'),
            success:      Color::hex('#a0d8a0'),
            info:         Color::hex('#87c0d0'),
            border:       Color::hex('#2e3141'),
            separator:    Color::hex('#1e2030'),
            cursor:       Color::hex('#7091f5'),
        );
    }

    /** Fleet addition — named light palette (see the class note). */
    public static function light(): self
    {
        return self::$ctorMemo["light"] ??= self::buildLight();
    }

    private static function buildLight(): self
    {
        return new self(
            foreground:  Color::hex('#383a42'),
            background:   Color::hex('#fafafa'),
            primary:       Color::hex('#4f46e5'),
            secondary:     Color::hex('#10b981'),
            accent:       Color::hex('#4f46e5'),
            muted:        Color::hex('#6b7280'),
            error:        Color::hex('#ef4444'),
            warning:      Color::hex('#f59e0b'),
            success:      Color::hex('#10b981'),
            info:         Color::hex('#0ea5e9'),
            border:       Color::hex('#e5e7eb'),
            separator:    Color::hex('#f3f4f6'),
            cursor:       Color::hex('#4f46e5'),
        );
    }

    /** Fleet addition — named dracula palette (see the class note). */
    public static function dracula(): self
    {
        return self::$ctorMemo["dracula"] ??= self::buildDracula();
    }

    private static function buildDracula(): self
    {
        return new self(
            foreground:  Color::hex(Palettes::DRACULA['foreground']),
            background:  Color::hex(Palettes::DRACULA['background']),
            primary:     Color::hex(Palettes::DRACULA['purple']),
            secondary:   Color::hex(Palettes::DRACULA['green']),
            accent:      Color::hex(Palettes::DRACULA['pink']),
            muted:       Color::hex(Palettes::DRACULA['comment']),
            error:       Color::hex(Palettes::DRACULA['red']),
            warning:     Color::hex(Palettes::DRACULA['orange']),
            success:     Color::hex(Palettes::DRACULA['green']),
            info:        Color::hex(Palettes::DRACULA['cyan']),
            border:      Color::hex(Palettes::DRACULA['currentLine']),
            separator:   Color::hex(Palettes::DRACULA['separator']),
            cursor:      Color::hex(Palettes::DRACULA['foreground']),
        );
    }

    /** Fleet addition — named tokyoNight palette (see the class note). */
    public static function tokyoNight(): self
    {
        return self::$ctorMemo["tokyoNight"] ??= self::buildTokyoNight();
    }

    private static function buildTokyoNight(): self
    {
        return new self(
            foreground:  Color::hex('#c0caf5'),
            background:   Color::hex('#1a1b26'),
            primary:      Color::hex('#7aa2f7'),
            secondary:    Color::hex('#9ece6a'),
            accent:       Color::hex('#bb9af7'),
            muted:        Color::hex('#565f89'),
            error:        Color::hex('#f7768e'),
            warning:      Color::hex('#e0af68'),
            success:      Color::hex('#9ece6a'),
            info:         Color::hex('#7dcfff'),
            border:       Color::hex('#292e42'),
            separator:    Color::hex('#1f2030'),
            cursor:       Color::hex('#c0caf5'),
        );
    }

    /** Fleet addition — named oneDark palette (see the class note). */
    public static function oneDark(): self
    {
        return self::$ctorMemo["oneDark"] ??= self::buildOneDark();
    }

    private static function buildOneDark(): self
    {
        return new self(
            foreground:  Color::hex(Palettes::ONE_DARK['foreground']),
            background:  Color::hex(Palettes::ONE_DARK['background']),
            primary:      Color::hex(Palettes::ONE_DARK['blue']),
            secondary:    Color::hex(Palettes::ONE_DARK['green']),
            accent:       Color::hex(Palettes::ONE_DARK['magenta']),
            muted:        Color::hex(Palettes::ONE_DARK['comment']),
            error:        Color::hex(Palettes::ONE_DARK['red']),
            warning:      Color::hex(Palettes::ONE_DARK['yellow']),
            success:     Color::hex(Palettes::ONE_DARK['green']),
            info:        Color::hex(Palettes::ONE_DARK['cyan']),
            border:       Color::hex(Palettes::ONE_DARK['currentLine']),
            separator:    Color::hex(Palettes::ONE_DARK['separator']),
            cursor:       Color::hex(Palettes::ONE_DARK['cursor']),
        );
    }

    /** Fleet addition — named githubDark palette (see the class note). */
    public static function githubDark(): self
    {
        return self::$ctorMemo["githubDark"] ??= self::buildGithubDark();
    }

    private static function buildGithubDark(): self
    {
        return new self(
            foreground:  Color::hex(Palettes::GITHUB_DARK['foreground']),
            background:   Color::hex(Palettes::GITHUB_DARK['background']),
            primary:      Color::hex(Palettes::GITHUB_DARK['blue']),
            secondary:    Color::hex(Palettes::GITHUB_DARK['green']),
            accent:       Color::hex(Palettes::GITHUB_DARK['pink']),
            muted:        Color::hex(Palettes::GITHUB_DARK['comment']),
            error:        Color::hex(Palettes::GITHUB_DARK['red']),
            warning:      Color::hex(Palettes::GITHUB_DARK['yellow']),
            success:      Color::hex(Palettes::GITHUB_DARK['green']),
            info:         Color::hex(Palettes::GITHUB_DARK['cyan']),
            border:       Color::hex(Palettes::GITHUB_DARK['currentLine']),
            separator:   Color::hex(Palettes::GITHUB_DARK['separator']),
            cursor:      Color::hex(Palettes::GITHUB_DARK['blue']),
        );
    }

    /**
     * Fleet addition — named solarizedDark palette (see the class note).
     * Based on the Solarized color palette (Ethan Schoonover).
     */
    public static function solarizedDark(): self
    {
        return self::$ctorMemo["solarizedDark"] ??= self::buildSolarizedDark();
    }

    private static function buildSolarizedDark(): self
    {
        return new self(
            foreground:  Color::hex('#839496'),
            background:  Color::hex('#002b36'),
            primary:      Color::hex('#268bd2'),
            secondary:    Color::hex('#859900'),
            accent:       Color::hex('#d33682'),
            muted:        Color::hex('#586e75'),
            error:        Color::hex('#dc322f'),
            warning:      Color::hex('#b58900'),
            success:      Color::hex('#859900'),
            info:        Color::hex('#2aa198'),
            border:       Color::hex('#073642'),
            separator:    Color::hex('#093a47'),
            cursor:       Color::hex('#839496'),
        );
    }

    /**
     * Fleet addition — named solarizedLight palette (see the class note).
     * Based on the Solarized color palette (Ethan Schoonover).
     */
    public static function solarizedLight(): self
    {
        return self::$ctorMemo["solarizedLight"] ??= self::buildSolarizedLight();
    }

    private static function buildSolarizedLight(): self
    {
        return new self(
            foreground:  Color::hex('#657b83'),
            background:   Color::hex('#fdf6e3'),
            primary:      Color::hex('#268bd2'),
            secondary:    Color::hex('#859900'),
            accent:       Color::hex('#d33682'),
            muted:        Color::hex('#93a1a1'),
            error:        Color::hex('#dc322f'),
            warning:      Color::hex('#b58900'),
            success:      Color::hex('#859900'),
            info:        Color::hex('#2aa198'),
            border:       Color::hex('#eee8d5'),
            separator:    Color::hex('#f5efdb'),
            cursor:       Color::hex('#657b83'),
        );
    }

    /**
     * Terminal-default 8-color ANSI theme. Fleet addition (see the
     * class note).
     */
    public static function ansi(): self
    {
        return self::$ctorMemo["ansi"] ??= self::buildAnsi();
    }

    private static function buildAnsi(): self
    {
        return new self(
            foreground:  Color::ansi(7),   // white
            background:  Color::ansi(0),   // black
            primary:     Color::ansi(6),   // cyan
            secondary:   Color::ansi(2),   // green
            accent:      Color::ansi(5),   // magenta
            muted:      Color::ansi(8),   // bright black
            error:      Color::ansi(1),   // red
            warning:    Color::ansi(3),   // yellow
            success:    Color::ansi(2),   // green
            info:       Color::ansi(4),   // blue
            border:     Color::ansi(8),   // bright black
            separator:  Color::ansi(0),   // black
            cursor:     Color::ansi(7),   // white
        );
    }

    /**
     * Pick the matching member of the built-in dark/light pair from a
     * known polarity. The injectable seam {@see adaptive()} cannot accept
     * — callers that already know the background (an OSC-11 probe, a host
     * setting, a stored user preference) resolve the theme without
     * re-reading the environment.
     */
    public static function for(bool $isDark): self
    {
        return $isDark ? self::dark() : self::light();
    }

    /**
     * Auto-detect theme from the `COLORFGBG` environment variable.
     * Falls back to dark when the variable is absent or unparseable.
     *
     * Format: `COLORFGBG=foreground;background` (e.g. `15;0` or `0;15`),
     * or rxvt's three-field `foreground;xpm;background` — the background
     * is always the LAST field. It is an xterm-256 palette index; the
     * theme is light when that slot's default RGB is light (luminance
     * >= 0.5 via {@see Color::isDark()}), so white (7, 15) and pale
     * 256-color slots (e.g. 255) read light, while black (0) and
     * bright-black (8, a dark grey) read dark. An empty, non-numeric
     * (e.g. `default`) or out-of-range (> 255) background falls back
     * to dark, as does a value with no `;` at all.
     *
     * Mirrors muesli/termenv's COLORFGBG read (last field) and its
     * `HasDarkBackground()` luminance test — termenv carried that
     * detection for charmbracelet/lipgloss pre-v2; lipgloss v2 delegates
     * detection to the colorprofile package (dossier §2).
     *
     * @param bool $fallbackDark Polarity used when no usable signal is
     *                           present; default dark (finding 058's knob —
     *                           hosts that ship no COLORFGBG but run light
     *                           consoles pass false).
     */
    public static function adaptive(bool $fallbackDark = true): self
    {
        $raw = getenv('COLORFGBG');
        $key = ($raw === false ? "\0unset" : $raw) . '|' . ($fallbackDark ? 'dark' : 'light');
        if (isset(self::$adaptiveMemo[$key])) {
            return self::$adaptiveMemo[$key];
        }

        return self::$adaptiveMemo[$key] = self::resolveAdaptive($raw, $fallbackDark);
    }

    /**
     * Uncached adaptive resolution — the COLORFGBG state machine itself
     * ({@see adaptive()} for the memo and the format documentation).
     */
    private static function resolveAdaptive(string|false $raw, bool $fallbackDark): self
    {
        $fallback = $fallbackDark ? self::dark() : self::light();

        if ($raw === false || trim($raw) === '') {
            return $fallback;
        }

        $fields = explode(';', trim($raw));
        if (count($fields) < 2) {
            // A lone number names no background — termenv requires the `;`.
            return $fallback;
        }
        $background = trim((string) end($fields));
        if (!ctype_digit($background)) {
            return $fallback;
        }

        $index = (int) $background;
        if ($index > 255) {
            return $fallback;
        }

        return Color::ansi256($index)->isDark() ? self::dark() : self::light();
    }

    /**
     * Enumerate the names of all built-in theme factories.
     *
     * Each entry maps to a same-named static factory on this class
     * (e.g. `'dracula'` → {@see Theme::dracula()}; the factories take no
     * required arguments). The trailing `'adaptive'`
     * is environment-derived (resolves to `dark`/`light` via `COLORFGBG`)
     * rather than a fixed palette. Listed in declaration order. Enables
     * programmatic discovery (e.g. a `--list-themes` command).
     *
     * @return list<string>
     */
    public static function catalog(): array
    {
        return ['dark', 'light', 'dracula', 'tokyoNight', 'oneDark', 'githubDark', 'solarizedDark', 'solarizedLight', 'ansi', 'adaptive'];
    }

    /**
     * The Style bound to a semantic role, or null when the theme defines
     * no binding for it. Fleet addition over the registry — lipgloss
     * has no Theme, so there is no upstream role lookup to mirror here.
     *
     * The read door stays lenient by adjudication (finding 010): an
     * unknown name answers null exactly like an unbound role, so
     * consumers probing outside {@see SLOT_NAMES} keep their
     * `?? $fallback` idiom. {@see hasStyle()} is the existence door;
     * the name itself is policed at the write door ({@see withStyle()}),
     * never here.
     */
    public function style(string $role): ?Style
    {
        return $this->styles[$role] ?? null;
    }

    /**
     * Whether the registry carries a binding for $role. The existence
     * door beside {@see style()}'s value door: it answers the question
     * `style($role) !== null` without naming the bound Style, and it
     * never refuses — an off-roster name simply has no binding, since
     * the write door cannot have stored one.
     */
    public function hasStyle(string $role): bool
    {
        return isset($this->styles[$role]);
    }

    /**
     * Returns a new Theme with one role binding replaced — or removed when
     * $style is null. The registry rides the private copy door, so no
     * wither can drop it: the lesson of finding 037 applied to the 14th
     * field itself (finding 003).
     *
     * $role must be one of the 13 slot names ({@see SLOT_NAMES}) — the
     * same vocabulary the typed colour doors speak. An unknown role
     * refuses at the write through {@see requireKnownRoles()} on the
     * fresh copy, naming the closest slot, so `'primery'` cannot store
     * an orphan beside a live `withPrimary()`. Removal of an absent role
     * is the no-op its name promises: only legal names can ever be
     * bound, so the check rides every write uniformly.
     *
     * @throws \InvalidArgumentException when $role is off the roster
     */
    public function withStyle(string $role, ?Style $style): self
    {
        $styles = $style === null
            ? array_diff_key($this->styles, [$role => true])
            : array_merge($this->styles, [$role => $style]);

        return $this->with(['styles' => $styles]);
    }

    /**
     * Write-door check for the role registry: every key must be a slot
     * name. It rides the constructor, so it guards direct `new Theme(...)`
     * and every copy through the {@see with()} choke as one — an
     * off-roster name can never live on a constructed instance.
     *
     * @param array<string,Style> $styles
     */
    private static function requireKnownRoles(array $styles): void
    {
        foreach (array_keys($styles) as $role) {
            $name = (string) $role;
            if (in_array($name, self::SLOT_NAMES, true)) {
                continue;
            }
            // raw by dated exemption — see CALIBER ([exception:raw-throw-i18n])
            throw new \InvalidArgumentException(sprintf(
                "Theme role '%s' is not one of the %d slot names; closest is '%s'.",
                $name,
                count(self::SLOT_NAMES),
                self::closestSlot($name),
            ));
        }
    }

    /**
     * The roster entry nearest to $role by levenshtein distance, scanned
     * over {@see SLOT_NAMES} — the refusal's `did you mean` is derived
     * from the data, not an alias table. Ties resolve to the first
     * roster hit (declaration order).
     */
    private static function closestSlot(string $role): string
    {
        $best = self::SLOT_NAMES[0];
        $bestDistance = PHP_INT_MAX;
        foreach (self::SLOT_NAMES as $slot) {
            $distance = levenshtein($role, $slot);
            if ($distance < $bestDistance) {
                $best = $slot;
                $bestDistance = $distance;
            }
        }

        return $best;
    }

    // ─── Fluent withers ──────────────────────────────────────────────────

    /**
     * The single copy door — every wither declares only the slot it
     * replaces and rides this choke (mirrors the private `with()` idiom
     * of {@see Style}).
     *
     * Threading each of the 13 fields by hand through 13 withers was
     * correct today but structurally open to the 14th-field drop: add a
     * slot and every wither must remember it, with no test forcing the
     * update (finding 037). Here a new field costs exactly one `??=`
     * row of this method.
     *
     * @param array<string, Color> $overrides slot name => replacement color
     */
    private function with(array $overrides): self
    {
        return new self(
            foreground: $overrides['foreground'] ?? $this->foreground,
            background: $overrides['background'] ?? $this->background,
            primary:    $overrides['primary'] ?? $this->primary,
            secondary:  $overrides['secondary'] ?? $this->secondary,
            accent:     $overrides['accent'] ?? $this->accent,
            muted:      $overrides['muted'] ?? $this->muted,
            error:      $overrides['error'] ?? $this->error,
            warning:    $overrides['warning'] ?? $this->warning,
            success:    $overrides['success'] ?? $this->success,
            info:       $overrides['info'] ?? $this->info,
            border:     $overrides['border'] ?? $this->border,
            separator:  $overrides['separator'] ?? $this->separator,
            cursor:     $overrides['cursor'] ?? $this->cursor,
            styles:     $overrides['styles'] ?? $this->styles,
        );
    }

    /**
     * Returns a new Theme with the foreground color replaced.
     * @return self
     */
    public function withForeground(Color $foreground): self
    {
        return $this->with(['foreground' => $foreground]);
    }

    /**
     * Returns a new Theme with the background color replaced.
     * @return self
     */
    public function withBackground(Color $background): self
    {
        return $this->with(['background' => $background]);
    }

    /**
     * Returns a new Theme with the primary color replaced.
     * @return self
     */
    public function withPrimary(Color $primary): self
    {
        return $this->with(['primary' => $primary]);
    }

    /**
     * Returns a new Theme with the secondary color replaced.
     * @return self
     */
    public function withSecondary(Color $secondary): self
    {
        return $this->with(['secondary' => $secondary]);
    }

    /**
     * Returns a new Theme with the accent color replaced.
     * @return self
     */
    public function withAccent(Color $accent): self
    {
        return $this->with(['accent' => $accent]);
    }

    /**
     * Returns a new Theme with the muted color replaced.
     * @return self
     */
    public function withMuted(Color $muted): self
    {
        return $this->with(['muted' => $muted]);
    }

    /**
     * Returns a new Theme with the error color replaced.
     * @return self
     */
    public function withError(Color $error): self
    {
        return $this->with(['error' => $error]);
    }

    /**
     * Returns a new Theme with the warning color replaced.
     * @return self
     */
    public function withWarning(Color $warning): self
    {
        return $this->with(['warning' => $warning]);
    }

    /**
     * Returns a new Theme with the success color replaced.
     * @return self
     */
    public function withSuccess(Color $success): self
    {
        return $this->with(['success' => $success]);
    }

    /**
     * Returns a new Theme with the info color replaced.
     * @return self
     */
    public function withInfo(Color $info): self
    {
        return $this->with(['info' => $info]);
    }

    /**
     * Returns a new Theme with the border color replaced.
     * @return self
     */
    public function withBorder(Color $border): self
    {
        return $this->with(['border' => $border]);
    }

    /**
     * Returns a new Theme with the separator color replaced.
     * @return self
     */
    public function withSeparator(Color $separator): self
    {
        return $this->with(['separator' => $separator]);
    }

    /**
     * Returns a new Theme with the cursor color replaced.
     * @return self
     */
    public function withCursor(Color $cursor): self
    {
        return $this->with(['cursor' => $cursor]);
    }
}
