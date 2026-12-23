<?php

declare(strict_types=1);

namespace SugarCraft\Style;

use SugarCraft\Style\Border\BorderTitle;
use SugarCraft\Style\Border\TitleAnchor;
use SugarCraft\Style\Lang;
use SugarCraft\Core\SgrState;
use SugarCraft\Core\Util\Ansi;
use SugarCraft\Core\Util\Color;
use SugarCraft\Core\Util\ColorProfile;
use SugarCraft\Core\Util\Width;

/**
 * Immutable styled-text builder. Each setter returns a new Style.
 *
 * Render pipeline (innermost to outermost):
 *   content → transform (optional, on the caller's raw text, before any
 *             measurement) → fixed width + horizontal alignment
 *           → padding (styled)
 *           → fixed height (vertical fill, anchored by alignV)
 *           → border (styled separately) → margin (unstyled)
 *
 * Each public setter records the prop it touched in {@see $propsSet}, which
 * lets {@see inherit()} merge a parent style into a child while preserving
 * any value the child explicitly set.
 *
 * PROCESS-AMBIENT WARNING: {@see setDefaultProfile()} writes a process-global
 * mutable static consulted by every later {@see new()}. It is a
 * host-application startup knob, not a per-widget setting — test suites that
 * touch it must restore it (the sibling {@see defaultProfile()} read makes
 * the save/restore pair trivial). Everything else on this class is immutable.
 *
 * NAMING EXCEPTION: this class is the fleet's one exemption from the
 * `with*()`-fluent convention. Its setters keep lipgloss's bare names
 * (`bold()`, `fg()`, `width()`) and its getters keep lipgloss's `get*`/`is*`
 * prefixes, yet every setter still returns a NEW instance — the immutability
 * law holds; only the spelling deviates. The bare names are load-bearing
 * twice over: PHP cannot overload by arity, so the short forms (`fg`, `pad`,
 * `of`) and long forms (`foreground`, `padding`, `setString`) coexist as
 * aliases precisely because neither could be a `with`-suffixed variant of
 * the other, and a bare `width()` getter would collide with the bare
 * `width()` setter — hence `getWidth()`. Upstream lipgloss gives the same
 * rationale for its `GetX` family. Two reads whose bare slots never
 * collided (`defaultProfile()`, `borderSides()`) went bare in the 2026-10
 * accessor era; every remaining `get*` on this class is a permanent legal
 * exception under the owner ruling of 2026-10-24: its bare name belongs to
 * a live fluent setter, so the `get*` spelling is the canonical read (each
 * carries an exception docblock and a roster row in tests/BareAccessorEraTest.php).
 * Do not copy this spelling into new SugarCraft classes.
 */
final class Style
{
    /**
     * @param array{int,int,int,int}     $padding     top, right, bottom, left
     * @param array{int,int,int,int}     $margin      top, right, bottom, left
     * @param array{bool,bool,bool,bool} $borderSides top, right, bottom, left
     * @param array{?Color,?Color,?Color,?Color} $borderSideFg per-side fg overrides
     * @param array{?Color,?Color,?Color,?Color} $borderSideBg per-side bg overrides
     * @param array<string,bool>         $propsSet
     * @param ?\Closure(string):string   $transform
     */
    private function __construct(
        private readonly ?Color $fg = null,
        private readonly ?Color $bg = null,
        private readonly ?AdaptiveColor $fgAdaptive = null,
        private readonly ?AdaptiveColor $bgAdaptive = null,
        private readonly ?CompleteColor $fgComplete = null,
        private readonly ?CompleteColor $bgComplete = null,
        private readonly bool $bold = false,
        private readonly bool $italic = false,
        private readonly bool $underline = false,
        private readonly bool $strike = false,
        private readonly bool $faint = false,
        private readonly bool $blink = false,
        private readonly bool $rapidBlink = false,
        private readonly bool $reverse = false,
        private readonly bool $overline = false,
        private readonly bool $invisible = false,
        private readonly array $padding = [0, 0, 0, 0],
        private readonly array $margin  = [0, 0, 0, 0],
        private readonly ?int $width = null,
        private readonly ?int $height = null,
        private readonly ?int $maxWidth = null,
        private readonly ?int $maxHeight = null,
        private readonly Align $alignH = Align::Left,
        private readonly VAlign $alignV = VAlign::Top,
        private readonly ?Border $border = null,
        private readonly array $borderSides = [true, true, true, true],
        private readonly ?Color $borderFg = null,
        private readonly ?Color $borderBg = null,
        private readonly array $borderSideFg = [null, null, null, null],
        private readonly array $borderSideBg = [null, null, null, null],
        private readonly ColorProfile $profile = ColorProfile::TrueColor,
        private readonly array $propsSet = [],
        private readonly bool $inline = false,
        private readonly ?Color $marginBg = null,
        private readonly bool $colorWhitespace = true,
        private readonly int $tabWidth = Width::TAB_WIDTH,
        private readonly ?\Closure $transform = null,
        private readonly ?string $hyperlink = null,
        private readonly string $hyperlinkId = '',
        private readonly ?string $boundString = null,
        private readonly ?Color $underlineColor = null,
        private readonly UnderlineStyle $underlineStyle = UnderlineStyle::None,
        private readonly string $paddingChar = ' ',
        private readonly string $marginChar  = ' ',
        private readonly bool $wordWrap = false,
    ) {}

    /**
     * Memoized content-independent SGR (the opening escape derived solely
     * from this style's own text attributes — fg/bg/bold/italic/…). Because
     * Style is immutable, that sequence never changes for a given instance,
     * so {@see buildContentSgr()} derives it once and reuses it across the
     * repeated render() calls of a per-frame loop. Every setter and
     * `inherit()` build a fresh instance via `new self(...)` (through the one
     * private `with()` choke), which leaves this at its
     * null default (forcing a recompute for the new attributes); `copy()`'s
     * clone carries a still-valid memo because the copy is byte-identical.
     * `null` = not yet computed; `''` is a valid computed (empty) result.
     */
    private ?string $contentSgrMemo = null;

    /**
     * Memoized content-independent border SGR bundle — the opening/closing
     * escape for each side (top/right/bottom/left) plus the title escape,
     * resolved from the border colors + profile only. Same immutability
     * guarantee as {@see $contentSgrMemo}.
     *
     * @var array{string,string,string,string,string,string,string,string,string,string}|null
     */
    private ?array $borderSgrMemo = null;

    /**
     * Process-ambient default color profile consulted by {@see new()}.
     * `null` — the resting state — keeps the historical TrueColor default
     * byte-for-byte for every library that never negotiates one. A host
     * application that has resolved its terminal's real capability (the
     * NO_COLOR / CLICOLOR / CLICOLOR_FORCE / TERM=dumb family) calls
     * {@see setDefaultProfile()} once at startup so every Style minted
     * afterwards renders within that capability instead of emitting
     * escapes the terminal cannot honor.
     */
    private static ?ColorProfile $defaultProfile = null;

    /** Pin the ambient profile for styles created by {@see new()} from now on; `null` restores TrueColor. */
    public static function setDefaultProfile(?ColorProfile $profile): void
    {
        self::$defaultProfile = $profile;
    }

    /** The ambient profile currently in force, or `null` when none was negotiated. */
    public static function defaultProfile(): ?ColorProfile
    {
        return self::$defaultProfile;
    }

    /**
     * Prefix-spelled alias of {@see self::defaultProfile()} from the
     * lipgloss-era naming; the bare slot never collided (the static property
     * and a method name are separate namespaces).
     *
     * @deprecated since the 2026-10 accessor era; use {@see self::defaultProfile()}. REMOVED-IN: 2.0.0
     */
    public static function getDefaultProfile(): ?ColorProfile
    {
        return self::defaultProfile();
    }

    /**
     * Scoped gate over the ambient default profile: pins `$profile` for
     * the duration of `$callable`, then restores whatever was in force —
     * `finally`-guarded, so an exception thrown inside still unwinds
     * cleanly. Collapses the per-callsite save/restore ritual (finding
     * 020) into one call; nesting is safe (each gate reinstalls its own
     * predecessor) and `null` behaves as in {@see setDefaultProfile()}
     * (TrueColor minting inside the block).
     *
     * Interim seam: the 2.0 plan moves ambient capability onto the
     * Renderer-carried profile and retires this static gate.
     *
     * @template T
     *
     * @param callable(): T $callable
     *
     * @return T
     */
    public static function withDefaultProfile(?ColorProfile $profile, callable $callable): mixed
    {
        $previous = self::$defaultProfile;
        self::$defaultProfile = $profile;
        try {
            return $callable();
        } finally {
            self::$defaultProfile = $previous;
        }
    }

    public static function new(): self
    {
        return new self(profile: self::$defaultProfile ?? ColorProfile::TrueColor);
    }

    /**
     * The key vocabulary {@see fromArray()} accepts — the consumer-proven
     * set: the short spellings the in-lib {@see StyleParser} markup door
     * and config writers use (`fg`, `bg`, `bold`, `underline`, `width`,
     * `padding`, `margin`, `align`), the long aliases `foreground`/
     * `background` that StyleParser and candy-scriptui's
     * `--foreground`/`--background` flags repeat, and the `border` leg
     * candy-scriptui's `--border` and candy-code's ThemeFile tokens
     * prove. When one map carries both spellings of a slot, the later
     * entry wins, exactly as it would in the fluent chain.
     *
     * @var list<string>
     */
    private const ARRAY_PROPS = [
        'fg', 'foreground', 'bg', 'background', 'bold', 'underline',
        'width', 'padding', 'margin', 'align', 'border',
    ];

    /**
     * Build a Style from a key => value map — the shared parse seam for
     * config- and flag-driven callers (finding sugar-style-011:
     * candy-scriptui's StyleOptions/StyleBuilder and candy-code's
     * ThemeFile each hand-carried a private copy of this vocabulary;
     * this is the one door they can migrate to — consumer migration is
     * outside this seam, the lib ships the door).
     *
     * Pure factory: builds through {@see new()} and the public fluent
     * setters, so the immutability law holds and every slot lands in the
     * {@see isSet()} ledger exactly as a hand-written chain would.
     * Color strings ride the same widened door as {@see fg()} —
     * 3-/6-digit hex or one of the sixteen ANSI names, nothing else (the
     * one color-string policy, st-S05). Value shapes per key:
     *
     *  - `fg`/`foreground`, `bg`/`background`: a {@see Color}, a color
     *    string, or `null` to clear;
     *  - `bold`, `underline`: `bool`;
     *  - `width`: `int` (or its signed decimal string form), `null` to
     *    clear, negative refused;
     *  - `padding`, `margin`: `int`, a list of 1/2/4 `int` sides, or the
     *    CSS shorthand string (`"1"`, `"1,2"`, `"1 2 3 4"`) — the same
     *    count and non-negative law {@see padding()} runs;
     *  - `align`: an {@see Align} or `left`/`center`/`right`
     *    (case-insensitive);
     *  - `border`: a {@see Border}, `null` to remove, or a preset name —
     *    `normal`/`1`, `rounded`, `thick`, `double`, `block`, `ascii`,
     *    `hidden`/`none`/`0` (candy-scriptui's proven `--border`
     *    vocabulary).
     *
     * @param iterable<string, mixed> $props
     * @throws \InvalidArgumentException on an unknown key (naming the key
     *         and the accepted set) or on a value outside its key's shape
     *         (color strings refuse through the {@see fg()} door's own
     *         remedy message).
     */
    public static function fromArray(iterable $props): self
    {
        $style = self::new();
        foreach ($props as $key => $value) {
            $style = self::applyArrayProp($style, (string) $key, $value);
        }

        return $style;
    }

    private static function applyArrayProp(self $style, string $key, mixed $value): self
    {
        return match ($key) {
            'fg', 'foreground' => $style->fg(self::arrayColor($key, $value)),
            'bg', 'background' => $style->bg(self::arrayColor($key, $value)),
            'bold'             => $style->bold(self::arrayBool($key, $value)),
            'underline'        => $style->underline(self::arrayBool($key, $value)),
            'width'            => $style->width(self::arrayInt($key, $value)),
            'padding'          => $style->padding(...self::arraySides($key, $value)),
            'margin'           => $style->margin(...self::arraySides($key, $value)),
            'align'            => $style->align(self::arrayAlign($key, $value)),
            'border'           => $style->border(self::arrayBorder($key, $value)),
            default            => throw new \InvalidArgumentException(
                Lang::t('style.array_unknown_prop', [
                    'key'      => $key,
                    'accepted' => implode(', ', self::ARRAY_PROPS),
                ]),
            ),
        };
    }

    /** The house refusal for a value outside its key's documented shape. */
    private static function arrayBadValue(string $key, string $expected): \InvalidArgumentException
    {
        return new \InvalidArgumentException(
            Lang::t('style.array_bad_value', ['key' => $key, 'expected' => $expected]),
        );
    }

    /** @return Color|string|null the operand shape {@see fg()} already accepts */
    private static function arrayColor(string $key, mixed $value): Color|string|null
    {
        if ($value === null || $value instanceof Color || is_string($value)) {
            return $value;
        }

        throw self::arrayBadValue($key, 'a Color, a hex or ANSI-name color string, or null to clear');
    }

    private static function arrayBool(string $key, mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        throw self::arrayBadValue($key, 'a bool');
    }

    private static function arrayInt(string $key, mixed $value): ?int
    {
        if ($value === null || is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/^-?\d+$/', $value) === 1) {
            return (int) $value;
        }

        throw self::arrayBadValue($key, 'an int, its decimal string form, or null to clear');
    }

    /**
     * Normalise a padding/margin value to the int list {@see padding()}
     * expands: a bare int, a list of ints, or the CSS shorthand string
     * (token law mirrors candy-scriptui's proven parseSides; the 1/2/4
     * count and non-negative law stays with the setter's own
     * expandSides).
     *
     * @return list<int>
     */
    private static function arraySides(string $key, mixed $value): array
    {
        if (is_int($value)) {
            return [$value];
        }
        if (is_string($value)) {
            $parts = preg_split('/[\s,]+/', trim($value), -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $ints  = [];
            foreach ($parts as $token) {
                if (preg_match('/^-?\d+$/', $token) !== 1) {
                    throw self::arrayBadValue($key, "an int, a list of ints, or a shorthand string like '1,2' (bad token '{$token}')");
                }
                $ints[] = (int) $token;
            }
            if ($ints === []) {
                throw self::arrayBadValue($key, "a non-empty shorthand string like '1,2'");
            }

            return $ints;
        }
        if (is_array($value)) {
            $ints = [];
            foreach ($value as $side) {
                if (!is_int($side)) {
                    throw self::arrayBadValue($key, 'a list of ints, or a shorthand string like 1,2');
                }
                $ints[] = $side;
            }

            return $ints;
        }

        throw self::arrayBadValue($key, 'an int, a list of ints, or a shorthand string like 1,2');
    }

    private static function arrayAlign(string $key, mixed $value): Align
    {
        if ($value instanceof Align) {
            return $value;
        }
        if (is_string($value)) {
            $aligned = Align::tryFrom(strtolower($value));
            if ($aligned !== null) {
                return $aligned;
            }
        }

        throw self::arrayBadValue($key, 'an Align or one of left, center, right');
    }

    /**
     * Resolve the `border` leg: a Border passes through, null removes the
     * border, and the preset vocabulary mirrors candy-scriptui's proven
     * `--border` flag list (0/none/hidden share the no-border answer).
     */
    private static function arrayBorder(string $key, mixed $value): ?Border
    {
        if ($value === null || $value instanceof Border) {
            return $value;
        }
        if (is_string($value)) {
            $preset = match (strtolower(trim($value))) {
                'normal', '1'         => Border::normal(),
                'rounded'             => Border::rounded(),
                'thick'               => Border::thick(),
                'double'              => Border::double(),
                'block'               => Border::block(),
                'ascii'               => Border::ascii(),
                'hidden', 'none', '0' => null,
                default               => 'unknown',
            };
            if ($preset !== 'unknown') {
                /** @var Border|null $preset */
                return $preset;
            }
        }

        throw self::arrayBadValue($key, 'a Border, one of normal, rounded, thick, double, block, ascii, hidden, none, or null to remove');
    }

    /**
     * Bind a default content string to the style. Calling
     * `render()` with no argument then renders this string. Mirrors
     * charmbracelet/lipgloss.SetString().
     */
    public function setString(string $content): self
    {
        return $this->with(boundString: $content, boundStringSet: true, propsAdded: ['boundString']);
    }

    /** Bound default content (set via {@see setString()} / {@see of()}), or null. */
    public function value(): ?string { return $this->boundString; }

    /**
     * Colored underline, separate from the foreground color. Mirrors
     * charmbracelet/lipgloss.UnderlineColor. Emits SGR `58;...` (xterm-256
     * extension) when underlining is active. Accepts the same input
     * shape as {@see fg()} — a `Color`, a 3-/6-digit hex string, an ANSI
     * color name, or `null` to clear; a bad string refuses with the shared
     * `InvalidArgumentException` path, not a TypeError.
     * Tier caveat: SGR 58 has no 4-bit form, so at the Ansi profile the
     * color falls back to the FOREGROUND slot and recolors the glyphs
     * themselves (`Color::toUnderline()`), rather than tinting the line.
     */
    public function underlineColor(Color|string|null $c): self
    {
        return $this->with(underlineColor: self::asColor($c), underlineColorSet: true, propsAdded: ['underlineColor']);
    }

    /**
     * Underline color (SGR 58), or null when default.
     *
     * Legal exception (owner ruling 2026-10-24): the bare name underlineColor() is the
     * fluent setter underlineColor(?Color $c): self, so this getUnderlineColor() read
     * keeps its get* prefix permanently.
     */
    public function getUnderlineColor(): ?Color { return $this->underlineColor; }

    /**
     * Underline-line shape (single / double / curly / dotted / dashed),
     * emitted as the SGR `4:N` sub-parameter. A non-None shape also switches
     * `underline()` on (an explicit later `underline(false)` still wins; None
     * leaves the flag alone), so the shape never silently renders nothing.
     * The wire form is unchanged (ruled): only `4:N`, no plain SGR 4
     * companion. Terminals that understand
     * SGR `4:N` render the styled underline; terminals that don't typically
     * ignore the extended form and render no underline at all, since no
     * plain SGR 4 companion is emitted. Mirrors
     * charmbracelet/lipgloss.UnderlineStyle.
     */
    public function underlineStyle(UnderlineStyle $style): self
    {
        if ($style === UnderlineStyle::None) {
            return $this->with(underlineStyle: $style, propsAdded: ['underlineStyle']);
        }

        return $this->with(underline: true, underlineStyle: $style, propsAdded: ['underline', 'underlineStyle']);
    }

    /**
     * Underline shape (single / double / curly / dotted / dashed / none).
     *
     * Legal exception (owner ruling 2026-10-24): the bare name underlineStyle() is the
     * fluent setter underlineStyle(UnderlineStyle $style): self, so this
     * getUnderlineStyle() read keeps its get* prefix permanently.
     */
    public function getUnderlineStyle(): UnderlineStyle { return $this->underlineStyle; }

    /**
     * Glyph used to fill padding cells. Default `' '`. Single-cell
     * graphemes are recommended; wider clusters render but break
     * lipgloss-style width math. Mirrors charmbracelet/lipgloss.PaddingChar.
     */
    public function paddingChar(string $char): self
    {
        return $this->with(paddingChar: $char, propsAdded: ['paddingChar']);
    }

    /**
     * Glyph used to fill padding cells (default `' '`).
     *
     * Legal exception (owner ruling 2026-10-24): the bare name paddingChar() is the
     * fluent setter paddingChar(string $char): self, so this getPaddingChar() read keeps
     * its get* prefix permanently.
     */
    public function getPaddingChar(): string { return $this->paddingChar; }

    /**
     * Glyph used to fill margin cells. Default `' '`. Mirrors
     * charmbracelet/lipgloss.MarginChar.
     */
    public function marginChar(string $char): self
    {
        return $this->with(marginChar: $char, propsAdded: ['marginChar']);
    }

    /**
     * Glyph used to fill margin cells (default `' '`).
     *
     * Legal exception (owner ruling 2026-10-24): the bare name marginChar() is the
     * fluent setter marginChar(string $char): self, so this getMarginChar() read keeps
     * its get* prefix permanently.
     */
    public function getMarginChar(): string { return $this->marginChar; }

    /** Set the foreground color. Pass null to clear (no SGR emitted). */
    public function foreground(?Color $c): self          { return $this->with(fg: $c, fgSet: true, propsAdded: ['fg']); }
    /** Set the background color. Pass null to clear. */
    public function background(?Color $c): self          { return $this->with(bg: $c, bgSet: true, propsAdded: ['bg']); }

    // ---------------------------------------------------------------------
    // Short-form ergonomic aliases (DX sugar — same semantics as the long
    // upstream-mirroring names above, but accept color strings directly
    // so you can write $s->fg('#ff5')->on('blue') without wrapping in
    // Color::hex(). The string leg takes a 3-/6-digit hex color or a
    // color name: the sixteen ANSI names resolve through the shared
    // NamedColors table to a palette SLOT (the finding-023 ruling both
    // markup parsers follow); wider CSS names such as 'navy' throw
    // InvalidArgumentException with a remedy naming the accepted forms.
    // Pass null to clear.
    // ---------------------------------------------------------------------

    /**
     * Short alias for {@see foreground()}. Accepts a {@see Color}, a hex
     * string (e.g. `'#ff5'`), one of the sixteen ANSI color names (e.g.
     * `'white'`, `'bright-red'`), or null to clear.
     *
     * @throws \InvalidArgumentException when a string is neither a 3- or
     *         6-digit hex color nor one of the sixteen ANSI color names.
     */
    public function fg(Color|string|null $c): self { return $this->foreground(self::asColor($c)); }

    /** Short alias for {@see background()}. Same input shape as {@see fg()}. */
    public function bg(Color|string|null $c): self { return $this->background(self::asColor($c)); }

    /**
     * Reads naturally in chains: `$s->fg('#ffffff')->on('#0000ff')`. Same
     * as {@see bg()} (hex string, color name, {@see Color} or null) but
     * English-shaped.
     */
    public function on(Color|string|null $c): self { return $this->background(self::asColor($c)); }

    /**
     * Short alias for {@see setString()} — bind a default content
     * string. After `->of('hello')`, `render()` with no argument
     * uses that string.
     */
    public function of(string $content): self { return $this->setString($content); }

    /**
     * Coerce a Color | color string | null into a `?Color` for the
     * long-form setters. Hex first (`'#ff5'`, `'ff5500'`), then the
     * sixteen ANSI names through {@see NamedColors} — as palette SLOTS,
     * so `fg('white')` emits SGR 37 and defers to the user's own theme
     * instead of baking an absolute RGB (the finding-023 ruling both
     * markup parsers already follow). A string that is neither form
     * throws with a remedy naming both accepted shapes.
     */
    private static function asColor(Color|string|null $c): ?Color
    {
        if ($c === null || $c instanceof Color) {
            return $c;
        }
        $hex = ltrim($c, '#');
        if ((strlen($hex) === 3 || strlen($hex) === 6) && ctype_xdigit($hex)) {
            return Color::hex($c);
        }
        $named = NamedColors::color($c);
        if ($named !== null) {
            return $named;
        }
        throw new \InvalidArgumentException(Lang::t('style.color_string_invalid', ['value' => $c]));
    }

    /**
     * Store a foreground pair for {@see resolveAdaptive()} to collapse:
     * $light for terminals with a light background, $dark for terminals
     * with a dark one. render() never consults the pair — the
     * light-vs-dark answer is ambient knowledge the style does not
     * have — and rendering with the pair still uncollapsed throws a
     * `LogicException`. Until the ritual runs, an explicit
     * `foreground` slot wins.
     *
     * Accepts a {@see Color} or a hex/color-name string per operand,
     * coerced through the same {@see fg()} door. Mirrors the
     * charmbracelet/lipgloss.AdaptiveColor (v2) field; assign a pre-built pair
     * through {@see withAdaptiveForeground()} instead.
     */
    public function foregroundAdaptive(Color|string $light, Color|string $dark): self
    {
        return $this->with(
            fgAdaptive: new AdaptiveColor(self::asColor($light), self::asColor($dark)),
            fgAdaptiveSet: true,
            propsAdded: ['fgAdaptive'],
        );
    }

    /**
     * Store a background pair for {@see resolveAdaptive()} to collapse —
     * the background twin of {@see foregroundAdaptive()}: same per-operand
     * coercion through the {@see bg()} door, same fail-fast contract while
     * the pair is uncollapsed. Assign a pre-built pair through
     * {@see withAdaptiveBackground()} instead.
     */
    public function backgroundAdaptive(Color|string $light, Color|string $dark): self
    {
        return $this->with(
            bgAdaptive: new AdaptiveColor(self::asColor($light), self::asColor($dark)),
            bgAdaptiveSet: true,
            propsAdded: ['bgAdaptive'],
        );
    }

    /**
     * Store a foreground that picks per-tier from the supplied triple
     * based on the live {@see ColorProfile}. render() collapses the
     * triple itself (the tier lives on the style, so nothing ambient is
     * needed); {@see resolveProfile()} materialises the same pick into
     * the concrete slot. Use this when you want to override the
     * automatic downsampling with designer-chosen values for each
     * terminal capability tier. Mirrors charmbracelet/lipgloss.CompleteColor
     * (v2); assign a pre-built triple through {@see withCompleteForeground()}
     * instead (named arguments there keep the tier semantics attached to
     * each value, which is what makes positional misorder invisible).
     *
     * Accepts a {@see Color} or a hex/color-name string per tier through
     * the same {@see fg()} door — a mis-ordered int leg is refused by the type.
     */
    public function foregroundComplete(Color|string $trueColor, Color|string $ansi256, Color|string $ansi): self
    {
        return $this->with(
            fgComplete: new CompleteColor(self::asColor($trueColor), self::asColor($ansi256), self::asColor($ansi)),
            fgCompleteSet: true,
            propsAdded: ['fgComplete'],
        );
    }

    public function backgroundComplete(Color|string $trueColor, Color|string $ansi256, Color|string $ansi): self
    {
        return $this->with(
            bgComplete: new CompleteColor(self::asColor($trueColor), self::asColor($ansi256), self::asColor($ansi)),
            bgCompleteSet: true,
            propsAdded: ['bgComplete'],
        );
    }

    /**
     * Feed a pre-built {@see AdaptiveColor} pair into the adaptive
     * foreground slot — the value-object twin of
     * {@see foregroundAdaptive()}, byte-identical downstream (same slot,
     * same set-flags). Upstream lipgloss assigns the pair (its
     * `AdaptiveColor {Light, Dark}` struct in package lightdark)
     * directly to the style field; this restores that shape after the
     * flattened positional port. The same
     * fail-fast contract applies: render() refuses while the pair is
     * uncollapsed.
     */
    public function withAdaptiveForeground(AdaptiveColor $pair): self
    {
        return $this->with(fgAdaptive: $pair, fgAdaptiveSet: true, propsAdded: ['fgAdaptive']);
    }

    /** Value-object twin of {@see backgroundAdaptive()}. */
    public function withAdaptiveBackground(AdaptiveColor $pair): self
    {
        return $this->with(bgAdaptive: $pair, bgAdaptiveSet: true, propsAdded: ['bgAdaptive']);
    }

    /**
     * Collapse the adaptive fg/bg slots using a {@see Renderer}'s ambient
     * authority — the ergonomic door for callers already holding one:
     * each populated pair is picked through {@see Renderer::resolveAdaptive()}
     * (the same `hasDarkBackground` its {@see Renderer::lightDark()} closure
     * binds), so the light-vs-dark answer comes from the renderer and the
     * pick is never duplicated here. Explicit concrete slots still win and
     * a style with nothing to collapse is returned unchanged — identical
     * semantics to `resolveAdaptive($r->hasDarkBackground)`, pinned by
     * `StyleAdaptiveTest`.
     *
     * Distinguish the twins by direction: {@see withAdaptiveForeground()}
     * and {@see withAdaptiveBackground()} STORE a pair into the slot (the
     * value-object arms of the positional {@see foregroundAdaptive()} /
     * {@see backgroundAdaptive()} setters), while this wither CONSUMES the
     * stored pairs and materialises them into the concrete slots.
     */
    public function withAdaptiveFrom(Renderer $r): self
    {
        $hasFg = isset($this->propsSet['fg']);
        $hasBg = isset($this->propsSet['bg']);
        $pickFg = $this->fgAdaptive !== null && !$hasFg;
        $pickBg = $this->bgAdaptive !== null && !$hasBg;
        // ST-35 single-mutate fold, with the pick wired through the
        // renderer's ambient authority instead of a caller-supplied bool.
        if ($pickFg && $pickBg) {
            return $this->with(
                fg: $r->resolveAdaptive($this->fgAdaptive), fgSet: true,
                bg: $r->resolveAdaptive($this->bgAdaptive), bgSet: true,
                propsAdded: ['fg', 'bg'],
            );
        }
        if ($pickFg) {
            return $this->foreground($r->resolveAdaptive($this->fgAdaptive));
        }
        if ($pickBg) {
            return $this->background($r->resolveAdaptive($this->bgAdaptive));
        }
        return $this;
    }

    /**
     * Feed a pre-built {@see CompleteColor} triple into the complete
     * foreground slot — the value-object twin of
     * {@see foregroundComplete()}, byte-identical downstream. Construct
     * with named arguments to keep each tier bound to its value.
     */
    public function withCompleteForeground(CompleteColor $triple): self
    {
        return $this->with(fgComplete: $triple, fgCompleteSet: true, propsAdded: ['fgComplete']);
    }

    /** Value-object twin of {@see backgroundComplete()}. */
    public function withCompleteBackground(CompleteColor $triple): self
    {
        return $this->with(bgComplete: $triple, bgCompleteSet: true, propsAdded: ['bgComplete']);
    }

    /**
     * Collapse any adaptive fg/bg slots into concrete `foreground` /
     * `background` based on the supplied dark-background flag (typically
     * the value of {@see \SugarCraft\Core\Msg\BackgroundColorMsg::isDark()}).
     *
     * Adaptive slots only resolve when the matching concrete slot
     * isn't explicitly set, so an explicit `foreground()` always wins
     * over `foregroundAdaptive()` — same precedence as lipgloss.
     *
     * When each collapse door is right: this one when the light-vs-dark
     * answer is already in hand (a flag you read, a
     * `BackgroundColorMsg`); {@see withAdaptiveFrom()} when a
     * {@see Renderer} is in hand instead and you would otherwise re-derive
     * the bool from it. The complete axis needs neither argument — its
     * tier rides on the style, so {@see resolveProfile()} is zero-arg.
     */
    public function resolveAdaptive(bool $isDark): self
    {
        $hasFg = isset($this->propsSet['fg']);
        $hasBg = isset($this->propsSet['bg']);
        $pickFg = $this->fgAdaptive !== null && !$hasFg;
        $pickBg = $this->bgAdaptive !== null && !$hasBg;
        // ST-35 (finding 064): same single-mutate fold as resolveProfile() —
        // disjoint slots, ORed propsAdded, byte-identical to the chain.
        if ($pickFg && $pickBg) {
            return $this->with(
                fg: $this->fgAdaptive->pick($isDark), fgSet: true,
                bg: $this->bgAdaptive->pick($isDark), bgSet: true,
                propsAdded: ['fg', 'bg'],
            );
        }
        if ($pickFg) {
            return $this->foreground($this->fgAdaptive->pick($isDark));
        }
        if ($pickBg) {
            return $this->background($this->bgAdaptive->pick($isDark));
        }
        return $this;
    }

    /**
     * Collapse any complete-color fg/bg slots into concrete
     * `foreground` / `background` based on the style's current color
     * profile. Explicit concrete colors win, matching lipgloss
     * precedence. render() collapses complete slots on its own, so this
     * is only needed to materialise (or re-materialise after a
     * `colorProfile()` change) the pick for inspection — the adaptive
     * axis has no automatic path and must come through
     * {@see resolveAdaptive()}.
     *
     * The zero-arg asymmetry against {@see resolveAdaptive()} is the axis,
     * not an oversight: the complete pick reads the profile off the style
     * itself, while the adaptive pick needs the ambient light-vs-dark
     * answer only the caller — or a {@see Renderer} handed to
     * {@see withAdaptiveFrom()} — can supply.
     */
    public function resolveProfile(): self
    {
        $hasFg = isset($this->propsSet['fg']);
        $hasBg = isset($this->propsSet['bg']);
        $pickFg = $this->fgComplete !== null && !$hasFg;
        $pickBg = $this->bgComplete !== null && !$hasBg;
        // ST-35 (finding 064): single-mutate fold — when both complete slots
        // need a pick, one with() pass replaces two, halving the
        // intermediate instance. The two picks write disjoint slots and the
        // with() choke ORs propsAdded, so the result is byte-identical to
        // the two-step chain and ST-02's auto-collapse semantics are
        // untouched.
        if ($pickFg && $pickBg) {
            return $this->with(
                fg: $this->fgComplete->pick($this->profile), fgSet: true,
                bg: $this->bgComplete->pick($this->profile), bgSet: true,
                propsAdded: ['fg', 'bg'],
            );
        }
        if ($pickFg) {
            return $this->foreground($this->fgComplete->pick($this->profile));
        }
        if ($pickBg) {
            return $this->background($this->bgComplete->pick($this->profile));
        }
        return $this;
    }
    /** Toggle bold (SGR 1). */
    public function bold(bool $on = true): self          { return $this->with(bold: $on, propsAdded: ['bold']); }
    /** Toggle italic (SGR 3). */
    public function italic(bool $on = true): self        { return $this->with(italic: $on, propsAdded: ['italic']); }
    /** Toggle underline (SGR 4). See {@see underlineStyle()} / {@see underlineColor()} for sub-options. */
    public function underline(bool $on = true): self     { return $this->with(underline: $on, propsAdded: ['underline']); }
    /** Toggle strikethrough (SGR 9). */
    public function strikethrough(bool $on = true): self { return $this->with(strike: $on, propsAdded: ['strike']); }
    /** Toggle faint / dim (SGR 2). */
    public function faint(bool $on = true): self         { return $this->with(faint: $on, propsAdded: ['faint']); }
    /** Alias for {@see faint()} (SGR 2). Mirrors charmbracelet/lipgloss.Dim. */
    public function dim(bool $on = true): self           { return $this->faint($on); }
    /** Toggle blink (SGR 5) — terminal-dependent; many emulators ignore it. */
    public function blink(bool $on = true): self         { return $this->with(blink: $on, propsAdded: ['blink']); }
    /** Toggle rapid blink (SGR 6) — distinct from plain blink (SGR 5). */
    public function rapidBlink(bool $on = true): self     { return $this->with(rapidBlink: $on, propsAdded: ['rapidBlink']); }
    /** Toggle reverse video — swap fg / bg (SGR 7). */
    public function reverse(bool $on = true): self       { return $this->with(reverse: $on, propsAdded: ['reverse']); }
    /** Toggle overline (SGR 53). */
    public function overline(bool $on = true): self      { return $this->with(overline: $on, propsAdded: ['overline']); }
    /** Toggle invisible / hidden text (SGR 8). */
    public function invisible(bool $on = true): self     { return $this->with(invisible: $on, propsAdded: ['invisible']); }

    /** padding($all) | padding($v, $h) | padding($t, $r, $b, $l) */
    public function padding(int ...$sides): self
    {
        return $this->with(padding: self::expandSides($sides, 'padding'), propsAdded: ['padding']);
    }
    public function paddingTop(int $n): self    { return $this->with(padding: self::setSide($this->padding, 0, $n, 'padding'), propsAdded: ['padding']); }
    public function paddingRight(int $n): self  { return $this->with(padding: self::setSide($this->padding, 1, $n, 'padding'), propsAdded: ['padding']); }
    public function paddingBottom(int $n): self { return $this->with(padding: self::setSide($this->padding, 2, $n, 'padding'), propsAdded: ['padding']); }
    public function paddingLeft(int $n): self   { return $this->with(padding: self::setSide($this->padding, 3, $n, 'padding'), propsAdded: ['padding']); }

    /** margin($all) | margin($v, $h) | margin($t, $r, $b, $l) */
    public function margin(int ...$sides): self
    {
        return $this->with(margin: self::expandSides($sides, 'margin'), propsAdded: ['margin']);
    }
    public function marginTop(int $n): self    { return $this->with(margin: self::setSide($this->margin, 0, $n, 'margin'), propsAdded: ['margin']); }
    public function marginRight(int $n): self  { return $this->with(margin: self::setSide($this->margin, 1, $n, 'margin'), propsAdded: ['margin']); }
    public function marginBottom(int $n): self { return $this->with(margin: self::setSide($this->margin, 2, $n, 'margin'), propsAdded: ['margin']); }
    public function marginLeft(int $n): self   { return $this->with(margin: self::setSide($this->margin, 3, $n, 'margin'), propsAdded: ['margin']); }

    /** Short alias for {@see padding()}. CSS-style: 1 / 2 / 4 args (all / vert+horiz / top/right/bottom/left). */
    public function pad(int ...$sides): self { return $this->padding(...$sides); }

    /** Short alias for {@see margin()}. CSS-style: 1 / 2 / 4 args. */
    public function mg(int ...$sides): self { return $this->margin(...$sides); }

    public function width(?int $w): self
    {
        if ($w !== null && $w < 0) {
            throw new \InvalidArgumentException(Lang::t('style.width_nonneg'));
        }
        return $this->with(width: $w, widthSet: true, propsAdded: ['width']);
    }

    public function height(?int $h): self
    {
        if ($h !== null && $h < 0) {
            throw new \InvalidArgumentException(Lang::t('style.height_nonneg'));
        }
        return $this->with(height: $h, heightSet: true, propsAdded: ['height']);
    }

    /**
     * Cap rendered width to `$w` cells (truncate longer lines). Unlike
     * {@see width()}, doesn't pad shorter content. Mirrors
     * charmbracelet/lipgloss.MaxWidth. Pass `null` to remove the cap.
     */
    public function maxWidth(?int $w): self
    {
        if ($w !== null && $w < 0) {
            throw new \InvalidArgumentException(Lang::t('style.maxwidth_nonneg'));
        }
        return $this->with(maxWidth: $w, maxWidthSet: true, propsAdded: ['maxWidth']);
    }

    /**
     * Cap rendered height to `$h` rows (truncate excess). Unlike
     * {@see height()}, doesn't pad shorter content. Mirrors
     * charmbracelet/lipgloss.MaxHeight.
     */
    public function maxHeight(?int $h): self
    {
        if ($h !== null && $h < 0) {
            throw new \InvalidArgumentException(Lang::t('style.maxheight_nonneg'));
        }
        return $this->with(maxHeight: $h, maxHeightSet: true, propsAdded: ['maxHeight']);
    }

    /**
     * Force the rendered output onto a single line. Newlines in
     * content are replaced with spaces; padding-top/bottom and
     * margin-top/bottom collapse to zero. Mirrors
     * charmbracelet/lipgloss.Inline().
     */
    public function inline(bool $on = true): self
    {
        return $this->with(inline: $on, propsAdded: ['inline']);
    }

    /**
     * Word-wrap content to {@see width()} instead of truncating it. Opt-in:
     * the default keeps width()'s truncation, which existing consumers and
     * the README rely on. Breaks fall on whitespace where the line allows,
     * a word wider than the budget is broken across lines, and SGR styling
     * carries across each break ({@see Width::wrapAnsi()}). Without a
     * width() this is a no-op: there is no budget to wrap to. Under
     * {@see inline()} it is also a no-op: inline() promises one line, so
     * width() truncation applies instead.
     */
    public function wordWrap(bool $on = true): self
    {
        return $this->with(wordWrap: $on, propsAdded: ['wordWrap']);
    }

    /**
     * Set the color painted into the margin area (outside the border).
     * Defaults to no color; useful for full-width status bars.
     */
    public function marginBackground(?Color $c): self
    {
        return $this->with(marginBg: $c, marginBgSet: true, propsAdded: ['marginBg']);
    }

    /**
     * Toggle whether the style's SGR (background, reverse, underline, …)
     * extends over whitespace the style itself adds — padding cells, the
     * alignment fill of a {@see width()}/{@see align()} box, and
     * {@see height()} filler rows. With `false` only the content is
     * styled. Mirrors charmbracelet/lipgloss.ColorWhitespace. Defaults to true.
     */
    public function colorWhitespace(bool $on = true): self
    {
        return $this->with(colorWhitespace: $on, propsAdded: ['colorWhitespace']);
    }

    /**
     * Wrap rendered output in an OSC 8 hyperlink envelope so terminals
     * that support it render the styled text as a clickable link.
     * Mirrors charmbracelet/lipgloss.Hyperlink() setter (v2).
     *
     * Pass an empty `$url` to clear the hyperlink (the unsetter
     * `unsetHyperlink()` is the canonical way; this overload is for
     * symmetry with `foreground(null)`).
     *
     * `$id` groups multi-line links so terminals can highlight every
     * line on hover. Empty (default) leaves grouping to the terminal.
     * The id must not contain `;` or `:`: OSC 8 separates its fields
     * with `;`, so an id carrying `x;file:///evil` would be parsed as
     * extra parameters and could relocate the link destination — the
     * kitty grammar for `id=` excludes both characters. Throws on such
     * an id rather than emitting a redirectable envelope.
     */
    public function hyperlink(string $url, string $id = ''): self
    {
        if ($url === '') {
            return $this->unsetHyperlink();
        }
        if ($id !== '' && (str_contains($id, ';') || str_contains($id, ':'))) {
            throw new \InvalidArgumentException(Lang::t('style.hyperlink_id_delimiter'));
        }
        return $this->with(
            hyperlink: $url,
            hyperlinkSet: true,
            hyperlinkId: $id,
            propsAdded: ['hyperlink'],
        );
    }

    /**
     * Currently-set hyperlink target, or null if unset.
     *
     * Legal exception (owner ruling 2026-10-24): the bare name hyperlink() is the fluent
     * setter hyperlink(string $url, string $id = ''): self, so this getHyperlink() read
     * keeps its get* prefix permanently.
     */
    public function getHyperlink(): ?string
    {
        return $this->hyperlink;
    }

    /**
     * Width of a `\t` character when expanded inside content. Defaults to
     * {@see Width::TAB_WIDTH}. Pass 0 to keep tabs as literal `\t` (no
     * expansion).
     *
     * Tab width (in cells) when the tab character is expanded. Note:
     * `Width::string()` charges a tab `Width::TAB_WIDTH` cells, which is
     * what {@see render()} expands it to at the DEFAULT. Setting a non-default
     * width here re-opens that gap — content laid out by this Style will not
     * measure the same as `Width::string()` reports — so a caller that also
     * budgets with `Width` must expand the tabs itself before measuring,
     * through {@see expandTabs()} (the exact render-side transform, exported).
     */
    public function tabWidth(int $w): self
    {
        if ($w < 0) {
            throw new \InvalidArgumentException(Lang::t('style.tabwidth_nonneg'));
        }
        return $this->with(tabWidth: $w, propsAdded: ['tabWidth']);
    }

    /**
     * Expand `\t` characters in $content the way {@see render()} does: each
     * tab becomes $tabWidth spaces; 0 (or less) keeps them literal, matching
     * the `tabWidth()` contract. Closes the split-brain noted there for
     * width-budgeting callers (sugar-table fitting, core `fitCell`):
     *
     *     $cells = Width::string(Style::expandTabs($line, $style->getTabWidth()));
     *
     * For unstyled content the output is byte-identical to
     * `Style::new()->tabWidth($w)->render($line)` — pinned — and render()
     * itself runs through this method, so the two can never drift.
     *
     * Grapheme clusters survive the expansion. A tab is a UAX#29 Control, so
     * whatever follows it starts a cluster of its own: in `"\t" . U+1F3FD` the
     * skin-tone modifier stands alone and `Width::string()` charges it 2
     * cells. A space is not a Control, so a bare substitution would let an
     * Extend / SpacingMark / ZWJ codepoint after the tab join the last space
     * (GB9/GB9a) and be re-measured as part of it: 6 cells in, 4 out. When
     * the text after a tab would join a space, a U+200B ZERO WIDTH SPACE is
     * placed after the spaces; when the text before a tab ends in a codepoint
     * that would take a following space into its cluster (a GB9b Prepend such
     * as U+0600), one is placed before them. It is itself a Control (GB4/GB5
     * break around it), measures 0 cells, and so restores the boundary the
     * tab provided without moving the width. The join tests ask the same segmenter
     * `Width` measures with ({@see Width::nextCluster()}), so it tracks
     * whatever ICU is loaded instead of a hard-coded property list.
     */
    public static function expandTabs(string $content, int $tabWidth = Width::TAB_WIDTH): string
    {
        if ($tabWidth <= 0 || !str_contains($content, "\t")) {
            return $content;
        }
        $spaces = str_repeat(' ', $tabWidth);
        $segments = explode("\t", $content);
        $out = $previous = array_shift($segments);
        foreach ($segments as $segment) {
            if (self::joinsAFollowingSpace($previous)) {
                $out .= self::CLUSTER_BREAK;
            }
            $previous = $segment;
            $out .= $spaces;
            if (self::joinsAPrecedingSpace($segment)) {
                $out .= self::CLUSTER_BREAK;
            }
            $out .= $segment;
        }
        return $out;
    }

    /**
     * U+200B ZERO WIDTH SPACE: a zero-cell UAX#29 Control that {@see
     * expandTabs()} uses to keep a tab's cluster boundary once the tab is
     * spaces.
     */
    private const CLUSTER_BREAK = "\u{200B}";

    /**
     * Would the first cluster of `$text` merge into a space placed before it?
     * ANSI is stripped first because `Width::string()` measures the stripped
     * text, where an SGR between the tab and the mark no longer separates
     * them. Printable ASCII never extends a preceding space, so only a
     * non-ASCII start reaches the segmenter.
     */
    private static function joinsAPrecedingSpace(string $text): bool
    {
        if ($text === '') {
            return false;
        }
        if ($text[0] === "\x1b") {
            $text = Ansi::strip($text);
            if ($text === '') {
                return false;
            }
        }
        if (\ord($text[0]) < 0x80) {
            return false;
        }
        return strlen(Width::nextCluster(' ' . $text, 0)) > 1;
    }

    /**
     * Would a space placed after `$text` merge into its last cluster? Only
     * the last codepoint decides that (GB9b: a Prepend codepoint such as
     * U+0600 takes whatever non-Control follows), so it alone is handed to
     * the segmenter. ANSI is stripped first for the same reason as in
     * {@see joinsAPrecedingSpace()}; an ASCII last byte never joins.
     */
    private static function joinsAFollowingSpace(string $text): bool
    {
        if ($text === '') {
            return false;
        }
        if (str_contains($text, "\x1b")) {
            $text = Ansi::strip($text);
        }
        $end = strlen($text);
        if ($end === 0 || \ord($text[$end - 1]) < 0x80) {
            return false;
        }
        $start = $end - 1;
        while ($start > 0 && $end - $start < 4 && (\ord($text[$start]) & 0xC0) === 0x80) {
            $start--;
        }
        $last = substr($text, $start);
        return strlen(Width::nextCluster($last . ' ', 0)) > strlen($last);
    }

    /**
     * Apply `$fn` at the top of the decoration pipeline, before any width
     * measurement, padding, height fit or border, so the callback sees the
     * caller's text (after tab-expansion and inline-fold) and its result is
     * measured and framed like any other content — case folds and
     * width-changing rewrites (e.g. capitalise, mask sensitive values)
     * cannot corrupt the SGR bytes or desync the frame. Mirrors
     * charmbracelet/lipgloss.Transform, likewise applied at the top of its
     * `Render()`.
     *
     * @param ?\Closure(string):string $fn pass null to clear.
     */
    public function transform(?\Closure $fn): self
    {
        return $this->with(transform: $fn, transformSet: true, propsAdded: ['transform']);
    }

    public function align(Align $h): self          { return $this->with(alignH: $h, propsAdded: ['alignH']); }
    public function verticalAlign(VAlign $v): self { return $this->with(alignV: $v, propsAdded: ['alignV']); }

    /**
     * Apply a border. Sides (variadic) follow CSS shorthand:
     *   border($b)                  → all four sides
     *   border($b, $v, $h)          → top/bottom = $v, left/right = $h
     *   border($b, $t, $r, $b, $l)  → per side
     *
     * `null` removes the border.
     */
    public function border(?Border $b, bool ...$sides): self
    {
        if ($b === null) {
            return $this->with(border: null, borderSet: true, propsAdded: ['border']);
        }
        $expanded = match (count($sides)) {
            0 => [true, true, true, true],
            2 => [$sides[0], $sides[1], $sides[0], $sides[1]],
            4 => [$sides[0], $sides[1], $sides[2], $sides[3]],
            default => throw new \InvalidArgumentException(
                Lang::t('style.border_toggles_count', ['count' => count($sides)])
            ),
        };
        return $this->with(border: $b, borderSet: true, borderSides: $expanded, propsAdded: ['border', 'borderSides']);
    }

    public function borderTop(bool $on = true): self    { $s = $this->borderSides; $s[0] = $on; return $this->with(borderSides: $s, propsAdded: ['borderSides']); }
    public function borderRight(bool $on = true): self  { $s = $this->borderSides; $s[1] = $on; return $this->with(borderSides: $s, propsAdded: ['borderSides']); }
    public function borderBottom(bool $on = true): self { $s = $this->borderSides; $s[2] = $on; return $this->with(borderSides: $s, propsAdded: ['borderSides']); }
    public function borderLeft(bool $on = true): self   { $s = $this->borderSides; $s[3] = $on; return $this->with(borderSides: $s, propsAdded: ['borderSides']); }

    public function borderForeground(?Color $c): self { return $this->with(borderFg: $c, borderFgSet: true, propsAdded: ['borderFg']); }
    public function borderBackground(?Color $c): self { return $this->with(borderBg: $c, borderBgSet: true, propsAdded: ['borderBg']); }

    /**
     * Border-foreground gradient — pre-blends `$start` and `$end` and
     * sets distinct per-side colors on top, right, bottom, left so
     * the rendered border fades from one color to the other when
     * traversed clockwise from the top edge.
     *
     * Mirrors charmbracelet/lipgloss.Style.BorderForegroundBlend —
     * upstream takes exactly 5 colors (c1..c5, research §6C); the
     * shipped family deliberately widens that to 1-5 (see
     * {@see \SugarCraft\Style\Border\BorderGradientBlend::fromColors()}).
     * This two-color endpoint shorthand picks four points along the
     * gradient (t=0 / 0.33 / 0.66 / 1.0)
     * to seed the four sides — terminals see flat color per side, but
     * the eye reads it as a gradient. Both endpoints accept the same
     * input shape as {@see fg()} — a `Color`, a 3-/6-digit hex string or
     * an ANSI color name, bad strings refusing with
     * `InvalidArgumentException`. Pair with
     * {@see borderTopForeground()} et al. when you need finer control.
     */
    public function borderForegroundBlend(Color|string $start, Color|string $end): self
    {
        // asColor refuses bad strings with the house InvalidArgumentException
        // (same path as fg()); it returns null only for null input, which
        // the non-nullable signature above excludes.
        $start = self::asColor($start);
        $end = self::asColor($end);
        $sides = [
            $start->blend($end, 0.0),
            $start->blend($end, 1.0 / 3.0),
            $start->blend($end, 2.0 / 3.0),
            $start->blend($end, 1.0),
        ];
        return $this->with(borderSideFg: $sides, propsAdded: ['borderSideFg']);
    }

    /**
     * Per-side border foreground colors. Each setter overrides the
     * default `borderForeground()` for that one side; pass `null` to
     * clear the override and fall back to the default.
     */
    public function borderTopForeground(?Color $c): self
    {
        $sides = $this->borderSideFg; $sides[0] = $c;
        return $this->with(borderSideFg: $sides, propsAdded: ['borderSideFg']);
    }

    public function borderRightForeground(?Color $c): self
    {
        $sides = $this->borderSideFg; $sides[1] = $c;
        return $this->with(borderSideFg: $sides, propsAdded: ['borderSideFg']);
    }

    public function borderBottomForeground(?Color $c): self
    {
        $sides = $this->borderSideFg; $sides[2] = $c;
        return $this->with(borderSideFg: $sides, propsAdded: ['borderSideFg']);
    }

    public function borderLeftForeground(?Color $c): self
    {
        $sides = $this->borderSideFg; $sides[3] = $c;
        return $this->with(borderSideFg: $sides, propsAdded: ['borderSideFg']);
    }

    public function borderTopBackground(?Color $c): self
    {
        $sides = $this->borderSideBg; $sides[0] = $c;
        return $this->with(borderSideBg: $sides, propsAdded: ['borderSideBg']);
    }

    public function borderRightBackground(?Color $c): self
    {
        $sides = $this->borderSideBg; $sides[1] = $c;
        return $this->with(borderSideBg: $sides, propsAdded: ['borderSideBg']);
    }

    public function borderBottomBackground(?Color $c): self
    {
        $sides = $this->borderSideBg; $sides[2] = $c;
        return $this->with(borderSideBg: $sides, propsAdded: ['borderSideBg']);
    }

    public function borderLeftBackground(?Color $c): self
    {
        $sides = $this->borderSideBg; $sides[3] = $c;
        return $this->with(borderSideBg: $sides, propsAdded: ['borderSideBg']);
    }

    /**
     * Set the terminal capability the render targets. Mirrors what
     * charmbracelet/colorprofile.Writer does to lipgloss output:
     * `TrueColor`/`Ansi256`/`Ansi` re-quantise colors to the tier;
     * `Ascii` drops color but keeps text attributes (bold, underline, …)
     * and OSC 8 hyperlinks; `NoTty` emits no escape sequence at all —
     * including any carried in by pre-styled content — keeping only the
     * plain-text layout.
     */
    public function colorProfile(ColorProfile $p): self { return $this->with(profile: $p, propsAdded: ['profile']); }

    // ─── Getters ───────────────────────────────────────────────────────
    //
    // These keep the `get`/`is` prefix on purpose, an exception to the
    // repo's bare-accessor rule: every bare name (`foreground()`,
    // `width()`, `padding()`, `border()`, …) is already the fluent setter,
    // and PHP cannot overload a method by arity. Mirrors the
    // charmbracelet/lipgloss Style.GetForeground() / GetWidth() /
    // GetPadding() family, which prefixes for the same reason.

    /**
     * Legal exception (owner ruling 2026-10-24): the bare name foreground() is the
     * fluent setter foreground(?Color $c): self, so this getForeground() read keeps its
     * get* prefix permanently.
     */
    public function getForeground(): ?Color   { return $this->fg; }
    /**
     * Legal exception (owner ruling 2026-10-24): the bare name background() is the
     * fluent setter background(?Color $c): self, so this getBackground() read keeps its
     * get* prefix permanently.
     */
    public function getBackground(): ?Color   { return $this->bg; }
    public function isBold(): bool             { return $this->bold; }
    public function isItalic(): bool           { return $this->italic; }
    public function isUnderline(): bool        { return $this->underline; }
    public function isStrikethrough(): bool    { return $this->strike; }
    public function isFaint(): bool            { return $this->faint; }
    public function isBlink(): bool            { return $this->blink; }
    public function isRapidBlink(): bool        { return $this->rapidBlink; }
    public function isReverse(): bool          { return $this->reverse; }
    public function isOverline(): bool         { return $this->overline; }
    public function isInvisible(): bool        { return $this->invisible; }
    /**
     * Legal exception (owner ruling 2026-10-24): the bare name width() is the fluent
     * setter width(?int $w): self, so this getWidth() read keeps its get* prefix
     * permanently.
     */
    public function getWidth(): ?int           { return $this->width; }
    /**
     * Legal exception (owner ruling 2026-10-24): the bare name height() is the fluent
     * setter height(?int $h): self, so this getHeight() read keeps its get* prefix
     * permanently.
     */
    public function getHeight(): ?int          { return $this->height; }
    /**
     * Legal exception (owner ruling 2026-10-24): the bare name maxWidth() is the fluent
     * setter maxWidth(?int $w): self, so this getMaxWidth() read keeps its get* prefix
     * permanently.
     */
    public function getMaxWidth(): ?int        { return $this->maxWidth; }
    /**
     * Legal exception (owner ruling 2026-10-24): the bare name maxHeight() is the fluent
     * setter maxHeight(?int $h): self, so this getMaxHeight() read keeps its get* prefix
     * permanently.
     */
    public function getMaxHeight(): ?int       { return $this->maxHeight; }
    /**
     * Legal exception (owner ruling 2026-10-24): the bare name align() is the fluent
     * setter align(Align $h): self, so this getAlign() read keeps its get* prefix
     * permanently.
     */
    public function getAlign(): Align          { return $this->alignH; }
    /**
     * Legal exception (owner ruling 2026-10-24): the bare name verticalAlign() is the
     * fluent setter verticalAlign(VAlign $v): self, so this getVerticalAlign() read
     * keeps its get* prefix permanently.
     */
    public function getVerticalAlign(): VAlign { return $this->alignV; }
    /**
     * Legal exception (owner ruling 2026-10-24): the bare name border() is the fluent
     * setter border(?Border $b, bool ...$sides): self, so this getBorder() read keeps
     * its get* prefix permanently.
     */
    public function getBorder(): ?Border       { return $this->border; }
    /**
     * Legal exception (owner ruling 2026-10-24): the bare name borderForeground() is the
     * fluent setter borderForeground(?Color $c): self, so this getBorderForeground()
     * read keeps its get* prefix permanently.
     */
    public function getBorderForeground(): ?Color { return $this->borderFg; }
    /**
     * Legal exception (owner ruling 2026-10-24): the bare name borderBackground() is the
     * fluent setter borderBackground(?Color $c): self, so this getBorderBackground()
     * read keeps its get* prefix permanently.
     */
    public function getBorderBackground(): ?Color { return $this->borderBg; }
    /**
     * Legal exception (owner ruling 2026-10-24): the bare name colorProfile() is the
     * fluent setter colorProfile(ColorProfile $p): self, so this getColorProfile() read
     * keeps its get* prefix permanently.
     */
    public function getColorProfile(): ColorProfile { return $this->profile; }
    public function isInline(): bool           { return $this->inline; }
    /**
     * Legal exception (owner ruling 2026-10-24): the bare name tabWidth() is the fluent
     * setter tabWidth(int $w): self, so this getTabWidth() read keeps its get* prefix
     * permanently.
     */
    public function getTabWidth(): int         { return $this->tabWidth; }
    /**
     * Legal exception (owner ruling 2026-10-24): the bare name marginBackground() is the
     * fluent setter marginBackground(?Color $c): self, so this getMarginBackground()
     * read keeps its get* prefix permanently.
     */
    public function getMarginBackground(): ?Color { return $this->marginBg; }

    /**
     * Legal exception (owner ruling 2026-10-24): the bare name padding() is the fluent
     * setter padding(int ...$sides): self, so this getPadding() read keeps its get*
     * prefix permanently.
     *
     * @return array{int,int,int,int}
     */
    public function getPadding(): array { return $this->padding; }
    /**
     * Legal exception (owner ruling 2026-10-24): the bare name margin() is the fluent
     * setter margin(int ...$sides): self, so this getMargin() read keeps its get* prefix
     * permanently.
     *
     * @return array{int,int,int,int}
     */
    public function getMargin(): array { return $this->margin; }
    /** @return array{bool,bool,bool,bool} */
    public function borderSides(): array { return $this->borderSides; }

    /**
     * @deprecated since the 2026-10 accessor era; use {@see self::borderSides()}. REMOVED-IN: 2.0.0
     * @return array{bool,bool,bool,bool}
     */
    public function getBorderSides(): array { return $this->borderSides(); }

    /*
     * Frame sizes: the cells a style adds around its content, per axis.
     * These mirror render()'s own arithmetic, so an app can budget a content
     * width or height as "outer size minus frame" without re-deriving the
     * sides. Vertical padding and margin are zero under inline(), as render()
     * zeroes them there. A border contributes one cell per enabled side, and
     * none at all without a border(). The bare names follow the accessor-era
     * no-get law: none of them collides with a fluent setter.
     */

    /** Left plus right padding, in cells. Mirrors charmbracelet/lipgloss.GetHorizontalPadding. */
    public function horizontalPadding(): int { return $this->padding[1] + $this->padding[3]; }

    /** Top plus bottom padding, in rows; zero under inline(). Mirrors charmbracelet/lipgloss.GetVerticalPadding. */
    public function verticalPadding(): int { return $this->inline ? 0 : $this->padding[0] + $this->padding[2]; }

    /** Left plus right margin, in cells. Mirrors charmbracelet/lipgloss.GetHorizontalMargins. */
    public function horizontalMargin(): int { return $this->margin[1] + $this->margin[3]; }

    /** Top plus bottom margin, in rows; zero under inline(). Mirrors charmbracelet/lipgloss.GetVerticalMargins. */
    public function verticalMargin(): int { return $this->inline ? 0 : $this->margin[0] + $this->margin[2]; }

    /** Border columns: one per enabled left or right side; zero without a border(). Mirrors charmbracelet/lipgloss.GetHorizontalBorderSize. */
    public function horizontalBorderSize(): int
    {
        return $this->border === null ? 0 : ($this->borderSides[1] ? 1 : 0) + ($this->borderSides[3] ? 1 : 0);
    }

    /** Border rows: one per enabled top or bottom side; zero without a border(). Mirrors charmbracelet/lipgloss.GetVerticalBorderSize. */
    public function verticalBorderSize(): int
    {
        return $this->border === null ? 0 : ($this->borderSides[0] ? 1 : 0) + ($this->borderSides[2] ? 1 : 0);
    }

    /** Total non-content width: padding, border and margin, left and right. Mirrors charmbracelet/lipgloss.GetHorizontalFrameSize. */
    public function horizontalFrameSize(): int
    {
        return $this->horizontalPadding() + $this->horizontalBorderSize() + $this->horizontalMargin();
    }

    /** Total non-content height: padding, border and margin, top and bottom. Mirrors charmbracelet/lipgloss.GetVerticalFrameSize. */
    public function verticalFrameSize(): int
    {
        return $this->verticalPadding() + $this->verticalBorderSize() + $this->verticalMargin();
    }

    public function isSet(string $prop): bool { return isset($this->propsSet[$prop]); }

    // ─── Unset* resetters ──────────────────────────────────────────────

    public function unsetForeground(): self    { return $this->with(fg: null, fgSet: true)->withUnsetProp('fg'); }
    public function unsetBackground(): self    { return $this->with(bg: null, bgSet: true)->withUnsetProp('bg'); }
    public function unsetBold(): self          { return $this->with(bold: false)->withUnsetProp('bold'); }
    public function unsetItalic(): self        { return $this->with(italic: false)->withUnsetProp('italic'); }
    public function unsetUnderline(): self     { return $this->with(underline: false)->withUnsetProp('underline'); }
    public function unsetStrikethrough(): self { return $this->with(strike: false)->withUnsetProp('strike'); }
    public function unsetFaint(): self         { return $this->with(faint: false)->withUnsetProp('faint'); }
    /** Alias for {@see unsetFaint()}. */
    public function unsetDim(): self           { return $this->unsetFaint(); }
    public function unsetBlink(): self         { return $this->with(blink: false)->withUnsetProp('blink'); }
    public function unsetReverse(): self       { return $this->with(reverse: false)->withUnsetProp('reverse'); }
    public function unsetOverline(): self      { return $this->with(overline: false)->withUnsetProp('overline'); }
    public function unsetInvisible(): self     { return $this->with(invisible: false)->withUnsetProp('invisible'); }
    public function unsetWidth(): self         { return $this->with(width: null, widthSet: true)->withUnsetProp('width'); }
    public function unsetHeight(): self        { return $this->with(height: null, heightSet: true)->withUnsetProp('height'); }
    public function unsetMaxWidth(): self      { return $this->with(maxWidth: null, maxWidthSet: true)->withUnsetProp('maxWidth'); }
    public function unsetMaxHeight(): self     { return $this->with(maxHeight: null, maxHeightSet: true)->withUnsetProp('maxHeight'); }
    /**
     * Drop the border AND its side toggles: the side flags revert to the
     * all-sides default and leave propsSet, so a later {@see inherit()}
     * re-inherits the parent's border sides along with its border.
     */
    public function unsetBorder(): self
    {
        return $this->with(border: null, borderSet: true)
            ->with(borderSides: [true, true, true, true])
            ->withUnsetProp('border')
            ->withUnsetProp('borderSides');
    }
    public function unsetTransform(): self     { return $this->with(transform: null, transformSet: true)->withUnsetProp('transform'); }

    /**
     * Drop the currently-set hyperlink. Mirrors
     * charmbracelet/lipgloss.UnsetHyperlink.
     */
    public function unsetHyperlink(): self
    {
        return $this->with(
            hyperlink: null,
            hyperlinkSet: true,
            hyperlinkId: '',
        )->withUnsetProp('hyperlink');
    }

    /** Drop padding entirely (all four sides → 0). */
    public function unsetPadding(): self
    {
        return $this->with(padding: [0, 0, 0, 0])->withUnsetProp('padding');
    }

    /** Drop margin entirely (all four sides → 0). */
    public function unsetMargin(): self
    {
        return $this->with(margin: [0, 0, 0, 0])->withUnsetProp('margin');
    }

    /** Reset tab width to the default, {@see Width::TAB_WIDTH}. */
    public function unsetTabWidth(): self
    {
        return $this->with(tabWidth: Width::TAB_WIDTH)->withUnsetProp('tabWidth');
    }

    /** Reset horizontal alignment to {@see Align::Left}. */
    public function unsetAlign(): self
    {
        return $this->with(alignH: Align::Left)->withUnsetProp('alignH');
    }

    /** Reset vertical alignment to {@see VAlign::Top}. */
    public function unsetVerticalAlign(): self
    {
        return $this->with(alignV: VAlign::Top)->withUnsetProp('alignV');
    }

    /** Drop inline mode. */
    public function unsetInline(): self
    {
        return $this->with(inline: false)->withUnsetProp('inline');
    }

    /** Drop the margin background color. */
    public function unsetMarginBackground(): self
    {
        return $this->with(marginBg: null, marginBgSet: true)->withUnsetProp('marginBg');
    }

    /** Reset colorWhitespace to the default (true). */
    public function unsetColorWhitespace(): self
    {
        return $this->with(colorWhitespace: true)->withUnsetProp('colorWhitespace');
    }

    /**
     * Per-side border-side disablers. Each one flips the matching
     * `borderSides` slot back to false without touching the other three
     * sides or the border characters themselves. Mirror
     * charmbracelet/lipgloss.UnsetBorderTop / UnsetBorderRight /
     * UnsetBorderBottom / UnsetBorderLeft.
     */
    public function unsetBorderTop(): self
    {
        $s = $this->borderSides; $s[0] = false;
        return $this->with(borderSides: $s)->withUnsetProp('borderSides');
    }
    public function unsetBorderRight(): self
    {
        $s = $this->borderSides; $s[1] = false;
        return $this->with(borderSides: $s)->withUnsetProp('borderSides');
    }
    public function unsetBorderBottom(): self
    {
        $s = $this->borderSides; $s[2] = false;
        return $this->with(borderSides: $s)->withUnsetProp('borderSides');
    }
    public function unsetBorderLeft(): self
    {
        $s = $this->borderSides; $s[3] = false;
        return $this->with(borderSides: $s)->withUnsetProp('borderSides');
    }

    /**
     * Duplicate this style. Returns an identical instance (the explicit
     * propsSet is preserved). Mirrors charmbracelet/lipgloss.Copy()
     * (deprecated) —
     * since Style is immutable, this is mostly a clarity helper.
     */
    public function copy(): self
    {
        return clone $this;
    }

    /**
     * Start a chain that edits one draft and builds a single new style.
     *
     * Each setter on this class returns a fresh instance, so a chain of N
     * setters mints N intermediate styles. The builder carries the draft as
     * one constructor-argument array and calls `new self(...)` once, in
     * build(). The closures are minted here, inside this class's scope, so
     * the private constructor and the padding/margin normalizer stay private.
     *
     *     $style = Style::new()->builder()->setBold()->setFg('#ff8800')->setWidth(20)->build();
     *
     * Mirrors the chained form exactly: see {@see StyleBuilder}.
     */
    public function builder(): StyleBuilder
    {
        $args = get_object_vars($this);
        // The render memos are caches of this instance, not construction
        // arguments; a fresh build recomputes them.
        unset($args['contentSgrMemo'], $args['borderSgrMemo']);
        return new StyleBuilder(
            $args,
            static fn(array $a): self => new self(...$a),
            static fn(array $sides, string $label): array => self::expandSides($sides, $label),
        );
    }

    /**
     * Merge {@see $parent} into this style. Any property the child
     * explicitly set wins; everything else is taken from the parent.
     *
     * The returned style's propsSet contains only the child's *original*
     * explicit set — parent props are pulled in for their values but are
     * not recorded as set on the merged style. That keeps chained
     * inheritance correct: in `Style::new()->inherit($a)->inherit($b)`,
     * the second inherit() can supply $b's defaults for fields the
     * intermediate didn't explicitly set on its own.
     */
    public function inherit(self $parent): self
    {
        $has = fn(string $p): bool => isset($this->propsSet[$p]);
        return new self(
            fg:               $has('fg') === true     ? $this->fg               : $parent->fg,
            bg:               $has('bg') === true     ? $this->bg               : $parent->bg,
            fgAdaptive:       $has('fgAdaptive') === true ? $this->fgAdaptive   : $parent->fgAdaptive,
            bgAdaptive:       $has('bgAdaptive') === true ? $this->bgAdaptive   : $parent->bgAdaptive,
            fgComplete:       $has('fgComplete') === true ? $this->fgComplete   : $parent->fgComplete,
            bgComplete:       $has('bgComplete') === true ? $this->bgComplete   : $parent->bgComplete,
            bold:             $has('bold') === true   ? $this->bold             : $parent->bold,
            italic:           $has('italic') === true  ? $this->italic           : $parent->italic,
            underline:        $has('underline') === true ? $this->underline     : $parent->underline,
            strike:           $has('strike') === true  ? $this->strike           : $parent->strike,
            faint:            $has('faint') === true   ? $this->faint            : $parent->faint,
            blink:            $has('blink') === true   ? $this->blink            : $parent->blink,
            reverse:          $has('reverse') === true ? $this->reverse         : $parent->reverse,
            overline:         $has('overline') === true ? $this->overline       : $parent->overline,
            invisible:        $has('invisible') === true ? $this->invisible      : $parent->invisible,
            padding:          $has('padding') === true ? $this->padding         : $parent->padding,
            margin:           $has('margin') === true  ? $this->margin          : $parent->margin,
            width:            $has('width') === true   ? $this->width            : $parent->width,
            height:           $has('height') === true  ? $this->height          : $parent->height,
            maxWidth:         $has('maxWidth') === true ? $this->maxWidth       : $parent->maxWidth,
            maxHeight:        $has('maxHeight') === true ? $this->maxHeight     : $parent->maxHeight,
            alignH:           $has('alignH') === true  ? $this->alignH          : $parent->alignH,
            alignV:           $has('alignV') === true  ? $this->alignV          : $parent->alignV,
            border:           $has('border') === true  ? $this->border          : $parent->border,
            borderSides:      $has('borderSides') === true ? $this->borderSides  : $parent->borderSides,
            borderFg:         $has('borderFg') === true ? $this->borderFg      : $parent->borderFg,
            borderBg:         $has('borderBg') === true ? $this->borderBg      : $parent->borderBg,
            borderSideFg:     $has('borderSideFg') === true ? $this->borderSideFg : $parent->borderSideFg,
            borderSideBg:     $has('borderSideBg') === true ? $this->borderSideBg : $parent->borderSideBg,
            profile:          $has('profile') === true  ? $this->profile        : $parent->profile,
            propsSet:         $this->propsSet,
            inline:           $has('inline') === true  ? $this->inline          : $parent->inline,
            marginBg:         $has('marginBg') === true ? $this->marginBg       : $parent->marginBg,
            colorWhitespace:  $has('colorWhitespace') === true ? $this->colorWhitespace : $parent->colorWhitespace,
            tabWidth:         $has('tabWidth') === true ? $this->tabWidth        : $parent->tabWidth,
            transform:        $has('transform') === true ? $this->transform     : $parent->transform,
            rapidBlink:       $has('rapidBlink') === true ? $this->rapidBlink   : $parent->rapidBlink,
            hyperlink:        $has('hyperlink') === true ? $this->hyperlink     : $parent->hyperlink,
            hyperlinkId:      $has('hyperlink') === true ? $this->hyperlinkId  : $parent->hyperlinkId,
            boundString:      $has('boundString') === true ? $this->boundString  : $parent->boundString,
            underlineColor:   $has('underlineColor') === true ? $this->underlineColor : $parent->underlineColor,
            underlineStyle:  $has('underlineStyle') === true ? $this->underlineStyle : $parent->underlineStyle,
            paddingChar:      $has('paddingChar') === true ? $this->paddingChar : $parent->paddingChar,
            marginChar:       $has('marginChar') === true ? $this->marginChar   : $parent->marginChar,
            wordWrap:         $has('wordWrap') === true ? $this->wordWrap       : $parent->wordWrap,
        );
    }

    /**
     * Incrementally merge {@see $other} into this style.
     *
     * - Nullable slots — fg/bg (and their adaptive/complete variants),
     *   width, height, maxWidth, maxHeight, border, borderFg, borderBg,
     *   marginBg, transform — apply only when $other holds a non-null
     *   value. `$other->foreground(null)` therefore does NOT clear the
     *   receiver's color; use {@see unsetForeground()} for that. A zero
     *   (e.g. `height(0)`) is a value and IS applied.
     * - Every other prop (booleans, alignment, padding/margin arrays,
     *   border sides, profile, hyperlink, …) applies whenever $other
     *   explicitly set it, whatever the value — `bold(false)` un-bolds.
     *
     * The result records a prop in its propsSet only when the merge
     * actually applied it, so a skipped null never leaves a sentinel that
     * would make a later {@see inherit()} refuse the parent's value.
     *
     * This differs from {@see inherit()} in that inherit() always takes the
     * parent's value when the child hasn't explicitly set a property,
     * whereas patch() only applies changes from $other when $other has
     * actually set those properties.
     *
     * Mirrors charmbracelet/lipgloss.Style.Patch() (v2).
     */
    public function patch(self $other): self
    {
        // Value-based probe: only sound for nullable slots whose "unset"
        // representation IS null. Array-shaped props (padding, margin,
        // borderSides, borderSideFg/Bg) always hold a non-empty fixed-shape
        // array — even the constructor default — so they must be consulted
        // through propsSet instead, or an untouched patcher's defaults would
        // squash the receiver's values.
        $applied = fn(string $p, mixed $otherValue): mixed =>
            $otherValue !== null && $otherValue !== [] && $otherValue !== false
                ? $otherValue
                : null;

        $mergedFg           = $applied('fg', $other->fg);
        $mergedBg           = $applied('bg', $other->bg);
        $mergedFgAdaptive   = $applied('fgAdaptive', $other->fgAdaptive);
        $mergedBgAdaptive   = $applied('bgAdaptive', $other->bgAdaptive);
        $mergedFgComplete  = $applied('fgComplete', $other->fgComplete);
        $mergedBgComplete   = $applied('bgComplete', $other->bgComplete);
        $mergedBold         = $other->isSet('bold')         ? $other->bold         : null;
        $mergedItalic       = $other->isSet('italic')        ? $other->italic       : null;
        $mergedUnderline    = $other->isSet('underline')     ? $other->underline   : null;
        $mergedStrike       = $other->isSet('strike')       ? $other->strike      : null;
        $mergedFaint        = $other->isSet('faint')        ? $other->faint        : null;
        $mergedBlink        = $other->isSet('blink')        ? $other->blink       : null;
        $mergedRapidBlink   = $other->isSet('rapidBlink')   ? $other->rapidBlink   : null;
        $mergedReverse      = $other->isSet('reverse')       ? $other->reverse      : null;
        $mergedOverline     = $other->isSet('overline')      ? $other->overline     : null;
        $mergedInvisible    = $other->isSet('invisible')     ? $other->invisible   : null;
        $mergedPadding      = $other->isSet('padding')      ? $other->padding      : null;
        $mergedMargin       = $other->isSet('margin')       ? $other->margin       : null;
        $mergedWidth        = $applied('width', $other->width);
        $mergedHeight       = $applied('height', $other->height);
        $mergedMaxWidth     = $applied('maxWidth', $other->maxWidth);
        $mergedMaxHeight    = $applied('maxHeight', $other->maxHeight);
        $mergedAlignH       = $other->isSet('alignH')        ? $other->alignH       : null;
        $mergedAlignV       = $other->isSet('alignV')        ? $other->alignV       : null;
        $mergedBorder       = $applied('border', $other->border);
        $mergedBorderSides   = $other->isSet('borderSides') ? $other->borderSides   : null;
        $mergedBorderFg     = $applied('borderFg', $other->borderFg);
        $mergedBorderBg     = $applied('borderBg', $other->borderBg);
        $mergedBorderSideFg = $other->isSet('borderSideFg') ? $other->borderSideFg : null;
        $mergedBorderSideBg = $other->isSet('borderSideBg') ? $other->borderSideBg : null;
        $mergedProfile      = $other->isSet('profile')      ? $other->profile      : null;
        $mergedInline       = $other->isSet('inline')        ? $other->inline       : null;
        $mergedMarginBg     = $applied('marginBg', $other->marginBg);
        $mergedColorWhitespace = $other->isSet('colorWhitespace') ? $other->colorWhitespace : null;
        $mergedTabWidth     = $other->isSet('tabWidth')      ? $other->tabWidth     : null;
        $mergedTransform   = $applied('transform', $other->transform);
        $mergedHyperlink   = $other->isSet('hyperlink')     ? $other->hyperlink   : null;
        $mergedHyperlinkId = $other->isSet('hyperlink')     ? $other->hyperlinkId : null;
        $mergedBoundString = $other->isSet('boundString')   ? $other->boundString : null;
        $mergedUnderlineColor = $other->isSet('underlineColor') ? $other->underlineColor : null;
        $mergedUnderlineStyle = $other->isSet('underlineStyle') ? $other->underlineStyle : null;
        $mergedPaddingChar = $other->isSet('paddingChar')   ? $other->paddingChar : null;
        $mergedMarginChar  = $other->isSet('marginChar')    ? $other->marginChar  : null;
        $mergedWordWrap    = $other->isSet('wordWrap')      ? $other->wordWrap    : null;

        // A value-probed prop that was skipped (null in $other) must not
        // carry $other's sentinel over: the receiver's value survived, so
        // the receiver's own sentinel (or its absence) is the truth.
        // ST-35 (finding 061): the skip set was a list built through
        // array_filter + array_keys and consulted with a linear in_array per
        // incoming prop — O(n·m) churn on every patch(). As a direct assoc
        // map the lookup is O(1) and the two throwaway passes disappear;
        // semantics are identical because propsSet keys outside this map are
        // absent (merge proceeds) while map entries are exactly the former
        // true-value subset.
        $skipped = [
            'fg'         => $mergedFg === null,
            'bg'         => $mergedBg === null,
            'fgAdaptive' => $mergedFgAdaptive === null,
            'bgAdaptive' => $mergedBgAdaptive === null,
            'fgComplete' => $mergedFgComplete === null,
            'bgComplete' => $mergedBgComplete === null,
            'width'      => $mergedWidth === null,
            'height'     => $mergedHeight === null,
            'maxWidth'   => $mergedMaxWidth === null,
            'maxHeight'  => $mergedMaxHeight === null,
            'border'     => $mergedBorder === null,
            'borderFg'   => $mergedBorderFg === null,
            'borderBg'   => $mergedBorderBg === null,
            'marginBg'   => $mergedMarginBg === null,
            'transform'  => $mergedTransform === null,
            // underlineColor is probed through propsSet (it is the only
            // isset-probed slot whose setter accepts null), so it needs the
            // same skip: an explicit `underlineColor(null)` on the patcher
            // must not carry its sentinel over, or a later inherit() would
            // mistake the receiver's surviving color for an explicit
            // child-set and refuse the parent's.
            'underlineColor' => $mergedUnderlineColor === null,
        ];
        $newProps = $this->propsSet;
        foreach ($other->propsSet as $p => $v) {
            if (!($skipped[$p] ?? false)) {
                $newProps[$p] = $v;
            }
        }

        return new self(
            fg:               $mergedFg           ?? $this->fg,
            bg:               $mergedBg           ?? $this->bg,
            fgAdaptive:       $mergedFgAdaptive   ?? $this->fgAdaptive,
            bgAdaptive:       $mergedBgAdaptive   ?? $this->bgAdaptive,
            fgComplete:       $mergedFgComplete  ?? $this->fgComplete,
            bgComplete:       $mergedBgComplete   ?? $this->bgComplete,
            bold:             $mergedBold         ?? $this->bold,
            italic:           $mergedItalic       ?? $this->italic,
            underline:       $mergedUnderline    ?? $this->underline,
            strike:           $mergedStrike       ?? $this->strike,
            faint:            $mergedFaint        ?? $this->faint,
            blink:            $mergedBlink        ?? $this->blink,
            rapidBlink:       $mergedRapidBlink   ?? $this->rapidBlink,
            reverse:          $mergedReverse      ?? $this->reverse,
            overline:         $mergedOverline     ?? $this->overline,
            invisible:        $mergedInvisible    ?? $this->invisible,
            padding:          $mergedPadding      ?? $this->padding,
            margin:           $mergedMargin       ?? $this->margin,
            width:            $mergedWidth        ?? $this->width,
            height:           $mergedHeight       ?? $this->height,
            maxWidth:         $mergedMaxWidth     ?? $this->maxWidth,
            maxHeight:        $mergedMaxHeight    ?? $this->maxHeight,
            alignH:           $mergedAlignH       ?? $this->alignH,
            alignV:           $mergedAlignV       ?? $this->alignV,
            border:           $mergedBorder       ?? $this->border,
            borderSides:      $mergedBorderSides  ?? $this->borderSides,
            borderFg:         $mergedBorderFg     ?? $this->borderFg,
            borderBg:         $mergedBorderBg    ?? $this->borderBg,
            borderSideFg:     $mergedBorderSideFg ?? $this->borderSideFg,
            borderSideBg:     $mergedBorderSideBg ?? $this->borderSideBg,
            profile:          $mergedProfile     ?? $this->profile,
            propsSet:         $newProps,
            inline:           $mergedInline       ?? $this->inline,
            marginBg:         $mergedMarginBg     ?? $this->marginBg,
            colorWhitespace:  $mergedColorWhitespace ?? $this->colorWhitespace,
            tabWidth:         $mergedTabWidth     ?? $this->tabWidth,
            transform:        $mergedTransform   ?? $this->transform,
            hyperlink:        $mergedHyperlink   ?? $this->hyperlink,
            hyperlinkId:      $mergedHyperlinkId ?? $this->hyperlinkId,
            boundString:      $mergedBoundString ?? $this->boundString,
            underlineColor:   $mergedUnderlineColor ?? $this->underlineColor,
            underlineStyle:   $mergedUnderlineStyle ?? $this->underlineStyle,
            paddingChar:      $mergedPaddingChar  ?? $this->paddingChar,
            marginChar:       $mergedMarginChar   ?? $this->marginChar,
            wordWrap:         $mergedWordWrap     ?? $this->wordWrap,
        );
    }

    public function render(string $content = ''): string
    {
        // setString() bound string is the default content when render()
        // is called with no argument. Mirrors the
        // charmbracelet/lipgloss style.SetString("...").Render() shape.
        if ($content === '' && $this->boundString !== null) {
            $content = $this->boundString;
        }
        // Tab expansion (before any width measurements) through the exported
        // expandTabs() helper — one transform, so a caller pre-expanding for
        // Width budgets gets byte-identical layout. The default width is
        // Width::TAB_WIDTH so that Width::string() of the expanded result
        // equals Width::string() of the input — see the tabWidth() note and
        // Width::TAB_WIDTH's domain note for where that stops holding.
        $content = self::expandTabs($content, $this->tabWidth);
        // Inline mode collapses newlines into spaces and zeroes vertical
        // padding/margin so the result is one line.
        if ($this->inline) {
            $content = str_replace("\n", ' ', $content);
        }

        [$pT, $pR, $pB, $pL] = $this->padding;
        [$mT, $mR, $mB, $mL] = $this->margin;
        if ($this->inline) {
            $pT = $pB = 0;
            $mT = $mB = 0;
        }
        $bSides = $this->border !== null ? $this->borderSides : [false, false, false, false];

        $sgr = $this->buildContentSgr();
        $reset = $sgr === '' ? '' : Ansi::reset();

        // 0. Transform: first of the decoration pipeline (crush_libs
        //    finding 002). Mirrors charmbracelet/lipgloss, which runs
        //    `transform(str)` at the top of Render() — the callback sees the
        //    caller's text (post tab-expansion and inline-fold, but before any
        //    width measurement, SGR wrap, padding, height fit or
        //    border), so a case-folding callback can no longer mangle
        //    the escape bytes it never sees (the `m`→`M` corruption of
        //    strtoupper on styled bodies), and a width-changing one can
        //    no longer desync the measured frame from the bordered
        //    rows. Running it after the padding instead (the previous
        //    shape) handed the callback finished lines, where either
        //    rewrite clipped against the decoration.
        if ($this->transform !== null) {
            $content = ($this->transform)($content);
        }

        // Word wrap runs before the line split, so each break becomes an
        // ordinary line and the width() truncation below only ever sees
        // lines that already fit the budget. Under inline() it is skipped:
        // a wrap would reintroduce the newlines inline() just removed, and
        // inline() promises one line, so width() truncation applies.
        if ($this->wordWrap && $this->width !== null && !$this->inline) {
            $content = Width::wrapAnsi($content, $this->width);
        }

        // 1. Lines from content.
        $lines = $content === '' ? [''] : explode("\n", $content);

        // 2. Inner width: explicit, else max line width.
        //
        // Both branches capture each line's post-clamp display width and
        // hand those widths to halign() so it never re-measures (finding
        // 029: the explicit branch cached nothing and the maxWidth leg
        // below voided the auto cache, costing 3-4 ANSI-aware re-walks of
        // every line per render). Both clamp through
        // truncateAnsiMeasured(), the measure-first door (finding 025): a
        // line that already fits never reaches the truncation walk.
        $lineWidths = [];
        if ($this->width !== null) {
            $innerWidth = $this->width;
            // Preserve inline ANSI escapes when callers pass pre-styled
            // content (e.g. another Style's render() output).
            foreach ($lines as $i => $l) {
                [$l, $w]      = self::truncateAnsiMeasured($l, $innerWidth);
                $lines[$i]    = $l;
                $lineWidths[] = $w;
            }
        } else {
            $innerWidth = 0;
            foreach ($lines as $l) {
                $w = Width::string($l);
                $lineWidths[] = $w;
                if ($w > $innerWidth) {
                    $innerWidth = $w;
                }
            }
        }
        // MaxWidth caps innerWidth without padding shorter lines.
        if ($this->maxWidth !== null && $innerWidth > $this->maxWidth) {
            $innerWidth = $this->maxWidth;
            // truncateAnsiMeasured is the identity on any line that
            // already fits: its walk drops visible clusters ONLY after
            // the budget is reached and copies every escape verbatim
            // otherwise. So the cap re-walk runs on over-cap lines alone,
            // and the surviving cached widths stay honest — no wholesale
            // nulling.
            foreach ($lines as $i => $l) {
                if ($lineWidths[$i] > $innerWidth) {
                    [$lines[$i], $lineWidths[$i]] = self::truncateAnsiMeasured($l, $innerWidth);
                }
            }
        }

        // 3. Horizontal alignment within innerWidth — kept as
        //    [leftFill, line, rightFill] so step 4 can leave the fill
        //    unstyled when colorWhitespace is off.
        $aligned = array_map(
            fn(string $l, int $w) => $this->halign($l, $innerWidth, $w),
            $lines,
            $lineWidths,
        );

        // 4. Padding. With colorWhitespace (the default) the style's SGR
        //    spans padding + alignment fill + content; without it only the
        //    content itself is styled.
        $padCh = $this->paddingChar !== '' ? $this->paddingChar : ' ';
        $contentWidth = $pL + $innerWidth + $pR;
        // ST-35 (finding 060): the blank pad row is built lazily — with no
        // vertical padding and no height short enough to need one, the
        // str_repeat + SGR wrap never costs anything. Byte-identical: every
        // consumer below materialises through the same closure, and vfit's
        // truncate arm (count > height) never reads its $blank at all, so
        // passing '' there is unobservable.
        $padBlank = null;
        $padRow = function () use (&$padBlank, $sgr, $reset, $padCh, $contentWidth): string {
            return $padBlank ??= $this->colorWhitespace
                ? $sgr . str_repeat($padCh, $contentWidth) . $reset
                : str_repeat($padCh, $contentWidth);
        };

        $body = [];
        if ($pT > 0) {
            $blank = $padRow();
            for ($i = 0; $i < $pT; $i++) {
                $body[] = $blank;
            }
        }
        foreach ($aligned as [$fillL, $l, $fillR]) {
            if ($this->colorWhitespace) {
                $body[] = $sgr . str_repeat($padCh, $pL) . $fillL . $l . $fillR . str_repeat($padCh, $pR) . $reset;
            } else {
                $styled = $l === '' ? '' : $sgr . $l . $reset;
                $body[] = str_repeat($padCh, $pL) . $fillL . $styled . $fillR . str_repeat($padCh, $pR);
            }
        }
        if ($pB > 0) {
            $blank = $padRow();
            for ($i = 0; $i < $pB; $i++) {
                $body[] = $blank;
            }
        }

        // 5. Fixed height: anchor body per alignV, padding above/below with
        //    styled blank rows. If body already exceeds the height, truncate
        //    consistently with the anchor.
        if ($this->height !== null) {
            $body = $this->vfit($body, $this->height, count($body) < $this->height ? $padRow() : '');
        }
        // MaxHeight caps without padding shorter content.
        if ($this->maxHeight !== null && count($body) > $this->maxHeight) {
            $body = array_slice($body, 0, $this->maxHeight);
        }

        // 6. Border.
        $rows = $this->applyBorder($body, $contentWidth, $bSides);
        $borderedWidth = $contentWidth + ($bSides[1] ? 1 : 0) + ($bSides[3] ? 1 : 0);

        // 7. Margin (optionally backgrounded).
        $marginSgr = '';
        $marginReset = '';
        if ($this->marginBg !== null) {
            $marginSgr = $this->marginBg->toBg($this->profile);
            $marginReset = $marginSgr === '' ? '' : Ansi::reset();
        }
        $mCh = $this->marginChar !== '' ? $this->marginChar : ' ';
        $marginBlank = $marginSgr . str_repeat($mCh, $mL + $borderedWidth + $mR) . $marginReset;
        $mLstr = $marginSgr . str_repeat($mCh, $mL) . $marginReset;
        $mRstr = $marginSgr . str_repeat($mCh, $mR) . $marginReset;
        if ($mL === 0) { $mLstr = ''; }
        if ($mR === 0) { $mRstr = ''; }

        $out = [];
        for ($i = 0; $i < $mT; $i++) {
            $out[] = $marginBlank;
        }
        foreach ($rows as $r) {
            $out[] = $mLstr . $r . $mRstr;
        }
        for ($i = 0; $i < $mB; $i++) {
            $out[] = $marginBlank;
        }

        $rendered = implode("\n", $out);

        // NoTty: the output is not a terminal, so — like colorprofile's
        // Writer, which runs every NoTTY write through `ansi.Strip` — the
        // result carries no escape sequence at all: no SGR attribute (the
        // style's own are already suppressed in buildContentSgr()), no OSC 8
        // envelope, and none of the escapes arriving from pre-styled
        // content, a transform() callback or a border title. Layout
        // (padding, borders, alignment, margins) is kept, so the plain text
        // lines up exactly as the styled render did. `Ascii` deliberately
        // does NOT take this path: upstream drops only color there and
        // keeps text attributes and hyperlinks.
        if ($this->profile === ColorProfile::NoTty) {
            return Ansi::strip($rendered);
        }

        // Wrap in an OSC 8 hyperlink envelope when set. The Ansi
        // helper builds `ESC ] 8 ; <id> ; <url> ST <text> ESC ] 8 ; ; ST`,
        // so terminals that support it render the styled text as a
        // clickable link; terminals that don't ignore the OSC.
        if ($this->hyperlink !== null) {
            $rendered = Ansi::hyperlink($this->hyperlink, $rendered, $this->hyperlinkId);
        }

        return $rendered;
    }

    public function __invoke(string $content): string
    {
        return $this->render($content);
    }

    /**
     * {@see render()} for text that is already styled in places: this style
     * holds again after each of those places ends, where `render()` leaves the
     * rest of the line plain, because the reset that ends an inner style ends
     * the outer one too.
     *
     * Each line must be self-contained ({@see SgrState::balanceRows()}).
     * No upstream mirror: lipgloss leaves the text behind a nested style plain.
     */
    public function renderAround(string $styled): string
    {
        $open = $this->buildContentSgr();

        return $this->render(implode("\n", array_map(
            static fn (string $line): string => SgrState::within($open, $line),
            explode("\n", $styled),
        )));
    }

    /**
     * Render the arguments, joined with single spaces between them.
     *
     * Named after Go's `fmt.Sprint` (which charmbracelet/lipgloss v2's `Sprint`
     * delegates to) but DELIBERATELY divergent: Go inserts a space only
     * when neither neighbour operand is a string, so
     * `fmt.Sprint("hello", "world")` yields `"helloworld"`. This
     * signature accepts strings only, so a faithful port would never
     * space anything; the space join is kept because callers read the
     * output as prose. For Go-exact bytes pass `implode('', $parts)`
     * as a single argument.
     *
     * The un-styled twin is {@see Output::sprint()} (same join rule).
     */
    public function sprint(string ...$content): string
    {
        return $this->render(implode(' ', $content));
    }

    /**
     * `printf`-substitution analogue: formats with `sprintf()`, renders
     * the result styled, and RETURNS the string. Upstream
     * charmbracelet/lipgloss v2 `Printf` is a writer that returns
     * `(n, err)` — this is the analogue, not a mirror (the writing twin is
     * {@see fprint()}).
     * The un-styled twin is {@see Output::printf()}.
     */
    public function printfSprint(string $format, mixed ...$args): string
    {
        return $this->render(sprintf($format, ...$args));
    }

    /**
     * Write the rendered {@see sprint()} output to STDOUT followed by a
     * newline — for non-TUI scripts that just want styled console
     * output. The space-join (and its Go divergence) is inherited from
     * {@see sprint()}. The un-styled twin is {@see Output::println()}.
     *
     * Fail-fast accounting: returns the number of bytes written and
     * throws `RuntimeException` when STDOUT is no longer a valid stream
     * or the write comes back false/short — silent data loss on a
     * console write is the defect, not a result.
     */
    public function println(string ...$content): int
    {
        return self::writeStream(STDOUT, $this->sprint(...$content) . "\n", 'STDOUT');
    }

    /**
     * Write the rendered {@see sprint()} output to STDOUT (no trailing
     * newline). Join semantics as in {@see sprint()}; the un-styled
     * twin is {@see Output::print()}. Same fail-fast write accounting
     * and byte-count return as {@see println()}.
     */
    public function print(string ...$content): int
    {
        return self::writeStream(STDOUT, $this->sprint(...$content), 'STDOUT');
    }

    /**
     * Write the rendered {@see sprint()} output to a caller-supplied
     * stream resource (no trailing newline). The un-styled twin is
     * {@see Output::fprint()}.
     *
     * Fail-fast accounting: returns the number of bytes written;
     * throws `RuntimeException` on an invalid stream or a false/short
     * write. An empty payload legitimately writes zero bytes.
     *
     * @param resource $stream
     */
    public function fprint($stream, string ...$content): int
    {
        return self::writeStream($stream, $this->sprint(...$content), 'stream');
    }

    /**
     * Accounted fwrite for the writers family (shared contract with
     * {@see Output}'s identical private door): the payload must land in
     * full or the call refuses loudly. `@` folds fwrite's PHP warning
     * into the false arm so the RuntimeException carries the diagnosis
     * instead of a warning + silent zero.
     *
     * @param resource|mixed $stream
     */
    private static function writeStream($stream, string $payload, string $destination): int
    {
        if (!is_resource($stream)) {
            throw new \RuntimeException(Lang::t('style.write_invalid_stream', ['destination' => $destination]));
        }
        $total   = strlen($payload);
        $written = @fwrite($stream, $payload);
        if ($written === false || $written < $total) {
            throw new \RuntimeException(Lang::t('style.write_short', [
                'written' => $written === false ? 0 : $written,
                'total'   => $total,
            ]));
        }
        return $written;
    }

    /**
     * Clamp one line to $max display cells and return [text, width]
     * through a measure-first walk (finding 025).
     *
     * Where the old render() shape ran Width::truncateAnsi() on every
     * line and then re-measured its result, this door asks
     * Width::string() (memoised) first and pays the truncation pass only
     * on lines genuinely over budget. Skipping it on a fitting line
     * cannot change bytes for a line carrying only CSI/OSC:
     * truncateAnsi()'s walk drops visible clusters ONLY after the budget
     * is reached and copies every CSI/OSC verbatim otherwise, so there
     * its fitting-line output is the input itself. A bare ESC-Fe final
     * (ESC \ ST, ESC P, ESC M) is the exception class:
     * Width::string() measures it zero cells through Ansi::strip(),
     * while truncateAnsi()'s scanner passes through ESC[ / ESC] only and
     * charges the following byte as one visible cell (divergence
     * documented at Width::truncateAnsi()), so on such a line the door
     * returns the input verbatim instead of what the truncation pass
     * would have emitted — the zero-truncation-work shape this door
     * landed for. The width of a truncated line is re-measured rather
     * than assumed to be
     * $max, because a wide cluster straddling the budget leaves the
     * result narrower than the cap.
     *
     * @return array{string,int} [text, display width of the text]
     */
    private static function truncateAnsiMeasured(string $line, int $max): array
    {
        $w = Width::string($line);
        if ($w <= $max) {
            return [$line, $w];
        }
        $t = Width::truncateAnsi($line, $max);
        return [$t, Width::string($t)];
    }

    /**
     * Split the fill needed to align `$line` within `$innerWidth` into its
     * left and right runs of spaces.
     *
     * @return array{string,string,string} [leftFill, line, rightFill]
     */
    private function halign(string $line, int $innerWidth, ?int $width = null): array
    {
        // $width, when supplied by the caller, is this exact line's display
        // width already measured during the inner-width scan — reuse it to
        // avoid a second Width::string() pass.
        $w = $width ?? Width::string($line);
        $extra = $innerWidth - $w;
        if ($extra <= 0) {
            return ['', $line, ''];
        }
        return match ($this->alignH) {
            Align::Left   => ['', $line, str_repeat(' ', $extra)],
            Align::Right  => [str_repeat(' ', $extra), $line, ''],
            Align::Center => [str_repeat(' ', intdiv($extra, 2)), $line, str_repeat(' ', $extra - intdiv($extra, 2))],
        };
    }

    /**
     * Pad or truncate $body to exactly $height rows, anchored per alignV.
     *
     * @param  list<string> $body
     * @return list<string>
     */
    private function vfit(array $body, int $height, string $blank): array
    {
        $count = count($body);
        if ($count === $height) {
            return $body;
        }
        if ($count < $height) {
            $extra = $height - $count;
            return match ($this->alignV) {
                VAlign::Top    => array_merge($body, array_fill(0, $extra, $blank)),
                VAlign::Bottom => array_merge(array_fill(0, $extra, $blank), $body),
                VAlign::Middle => array_merge(
                    array_fill(0, intdiv($extra, 2), $blank),
                    $body,
                    array_fill(0, $extra - intdiv($extra, 2), $blank),
                ),
            };
        }
        // Truncate. Drop excess from whichever side holds non-anchor content.
        $excess = $count - $height;
        return match ($this->alignV) {
            VAlign::Top    => array_slice($body, 0, $height),
            VAlign::Bottom => array_slice($body, $excess),
            VAlign::Middle => array_slice($body, intdiv($excess, 2), $height),
        };
    }

    /**
     * @param list<string>                $body
     * @param array{bool,bool,bool,bool}  $sides
     * @return list<string>
     */
    private function applyBorder(array $body, int $contentWidth, array $sides): array
    {
        if ($this->border === null || !in_array(true, $sides, true)) {
            return $body;
        }
        $b = $this->border;
        [$top, $right, $bottom, $left] = $sides;

        // Per-side + title border colors depend only on this immutable
        // style's border attributes + profile (never on the content), so
        // they are resolved once and cached — the former inline
        // per-side-closure computation ran on every render.
        [
            $topSgr,    $topReset,
            $rightSgr,  $rightReset,
            $bottomSgr, $bottomReset,
            $leftSgr,   $leftReset,
            $topTitleSgr, $topTitleReset,
            $bottomTitleSgr, $bottomTitleReset,
        ] = $this->borderSgr();

        $titles = $b->titles();

        // A title closes with a full SGR reset (its own, or one embedded in
        // pre-styled title text), which would also cancel the edge's color
        // for the runes after it — so each title re-opens its edge's SGR.
        $out = [];
        if ($top) {
            $line = $this->buildTopBorderLine($b, $contentWidth, $left, $right, $titles, $topTitleSgr, $topTitleReset . $topSgr);
            $out[] = $topSgr . $line . $topReset;
        }
        $leftRune  = $left  ? ($leftSgr  . $b->left  . $leftReset)  : '';
        $rightRune = $right ? ($rightSgr . $b->right . $rightReset) : '';
        foreach ($body as $row) {
            $out[] = $leftRune . $row . $rightRune;
        }
        if ($bottom) {
            $line = $this->buildBottomBorderLine($b, $contentWidth, $left, $right, $titles, $bottomTitleSgr, $bottomTitleReset . $bottomSgr);
            $out[] = $bottomSgr . $line . $bottomReset;
        }
        return $out;
    }

    /**
     * Build a top border line with optional titles at three anchor positions.
     *
     * @param array<string, list<BorderTitle>> $titles
     */
    private function buildTopBorderLine(
        Border $b,
        int $contentWidth,
        bool $left,
        bool $right,
        array $titles,
        string $titleSgr,
        string $titleReset,
    ): string {
        return $this->buildTitledBorderLine(
            $left ? $b->topLeft : '',
            $b->top,
            $right ? $b->topRight : '',
            $contentWidth,
            $titles[TitleAnchor::TopLeft->name] ?? [],
            $titles[TitleAnchor::TopCenter->name] ?? [],
            $titles[TitleAnchor::TopRight->name] ?? [],
            $titleSgr,
            $titleReset,
            $b->embedJunctions(false),
        );
    }

    /**
     * Build a bottom border line with optional titles at three anchor positions.
     *
     * @param array<string, list<BorderTitle>> $titles
     */
    private function buildBottomBorderLine(
        Border $b,
        int $contentWidth,
        bool $left,
        bool $right,
        array $titles,
        string $titleSgr,
        string $titleReset,
    ): string {
        return $this->buildTitledBorderLine(
            $left ? $b->bottomLeft : '',
            $b->bottom,
            $right ? $b->bottomRight : '',
            $contentWidth,
            $titles[TitleAnchor::BottomLeft->name] ?? [],
            $titles[TitleAnchor::BottomCenter->name] ?? [],
            $titles[TitleAnchor::BottomRight->name] ?? [],
            $titleSgr,
            $titleReset,
            $b->embedJunctions(true),
        );
    }

    /**
     * Lay a horizontal border edge out to exactly `$contentWidth` cells
     * between its corners. Left and right titles claim space first (in that
     * order); the center title is centered in what remains, and any space no
     * title uses is filled with `$fill`. Every plain title is truncated with
     * {@see Width::truncateAnsi} so its SGR survives, and a title that gets
     * no space at all is dropped rather than overflowing the corner.
     * Embedded titles follow {@see Border::withEmbeddedTitle()}'s btop law.
     *
     * @param list<BorderTitle>       $leftList
     * @param list<BorderTitle>       $centerList
     * @param list<BorderTitle>       $rightList
     * @param array{0:string,1:string} $junctions default embed [open, close]
     */
    private function buildTitledBorderLine(
        string $cornerLeft,
        string $fill,
        string $cornerRight,
        int $contentWidth,
        array $leftList,
        array $centerList,
        array $rightList,
        string $titleSgr,
        string $titleReset,
        array $junctions,
    ): string {
        if ($leftList === [] && $centerList === [] && $rightList === []) {
            return $cornerLeft . str_repeat($fill, $contentWidth) . $cornerRight;
        }

        $available = $contentWidth;

        $leftTitle = $this->renderTitlesAtAnchor($leftList, TitlePlacement::Left, $titleSgr, $titleReset, $available, $fill, $junctions);
        $leftWidth = Width::string($leftTitle);
        if ($leftWidth > $available) {
            $leftTitle = Width::truncateAnsi($leftTitle, $available);
            $leftWidth = $available;
        }
        $available -= $leftWidth;

        $rightTitle = $this->renderTitlesAtAnchor($rightList, TitlePlacement::Right, $titleSgr, $titleReset, $available, $fill, $junctions);
        $rightWidth = Width::string($rightTitle);
        if ($rightWidth > $available) {
            $rightTitle = Width::truncateAnsi($rightTitle, $available);
            $rightWidth = $available;
        }
        $available -= $rightWidth;

        $centerTitle = $available > 0
            ? $this->renderTitlesAtAnchor($centerList, TitlePlacement::Center, $titleSgr, $titleReset, $available, $fill, $junctions)
            : '';

        if ($available <= 0) {
            // Left + right titles exhausted the edge: no room for a center
            // title, and appending it anyway would push the right corner out.
            $middle = '';
        } elseif ($centerTitle !== '' && self::anyEmbedded($centerList)) {
            // btop update_clock: the opening junction lands at
            // floor(run/2) - floor(textLen/2) into the FULL run (btop centers
            // on the box, not on what a corner title leaves). The whole
            // group is measured as one span. Only when that would overlap a
            // left/right title does it fall back to the leftover space.
            $cw = Width::string($centerTitle);
            $want = intdiv($contentWidth, 2) - intdiv($cw - 2, 2);
            if ($want >= $leftWidth && $want + $cw <= $contentWidth - $rightWidth) {
                $lead = $want - $leftWidth;
            } else {
                $lead = intdiv($available, 2) - intdiv($cw - 2, 2);
            }
            $lead = max(0, min($lead, $available - $cw));
            $middle = str_repeat($fill, $lead) . $centerTitle . str_repeat($fill, max(0, $available - $cw - $lead));
        } elseif ($centerTitle !== '') {
            $cw = Width::string($centerTitle);
            if ($cw > $available) {
                $centerTitle = Width::truncateAnsi($centerTitle, $available);
                $cw = $available;
            }
            $leftPad  = intdiv($available - $cw, 2);
            $rightPad = $available - $cw - $leftPad;
            $middle = str_repeat(' ', $leftPad) . $centerTitle . str_repeat(' ', $rightPad);
        } else {
            $middle = str_repeat($fill, $available);
        }

        return $cornerLeft . $leftTitle . $middle . $rightTitle . $cornerRight;
    }

    /** @param list<BorderTitle> $titleList */
    private static function anyEmbedded(array $titleList): bool
    {
        foreach ($titleList as $title) {
            if ($title->embedded) {
                return true;
            }
        }
        return false;
    }

    /**
     * Render a list of titles at a given anchor position into a single string.
     *
     * Plain-only lists render unbounded (the caller truncates, preserving
     * the pre-embed byte law). A list carrying any embedded title is fitted
     * to `$budget` here instead, because a blind cut would sever the closing
     * junction: each text shrinks with `…`, and a title with no room left
     * is dropped along with everything after it.
     *
     * @param list<BorderTitle>        $titleList
     * @param array{0:string,1:string} $junctions
     */
    private function renderTitlesAtAnchor(
        array $titleList,
        TitlePlacement $position,
        string $titleSgr,
        string $titleReset,
        int $budget,
        string $fill,
        array $junctions,
    ): string {
        if ($titleList === []) {
            return '';
        }
        if (!self::anyEmbedded($titleList)) {
            // Each gap between two titles is glued by the separator of the
            // title it follows (the last title's separator has no gap to glue,
            // so it is unused) — titles may therefore carry distinct separators.
            // The SGR escapes stay in the returned string; Width::string() is
            // ANSI-aware, so callers measure the print width without stripping.
            $rendered = '';
            $previous = null;
            foreach ($titleList as $title) {
                if ($previous !== null) {
                    $rendered .= $previous->separator;
                }
                $rendered .= $titleSgr . $title->text . $titleReset;
                $previous = $title;
            }
            return $rendered;
        }

        // btop insets an edge-anchored embed by one edge rune from its corner.
        $first = $titleList[0];
        $last  = $titleList[count($titleList) - 1];
        $leadInset  = $position === TitlePlacement::Left && $first->embedded;
        $trailInset = $position === TitlePlacement::Right && $last->embedded;
        $remaining = $budget - ($leadInset ? 1 : 0) - ($trailInset ? 1 : 0);

        $rendered = '';
        $previous = null;
        foreach ($titleList as $title) {
            $sep = '';
            if ($previous !== null) {
                $sep = ($previous->embedded && $title->embedded) ? $fill : $previous->separator;
            }
            $sepWidth = Width::string($sep);
            $overhead = $title->embedded ? 2 : 0;
            $textBudget = $remaining - $sepWidth - $overhead;
            if ($textBudget < 1) {
                break;
            }
            // ST-35 (finding 062): the attach-time cached text width decides
            // the no-shrink case without an ANSI walk; when a shrink happens
            // the fitted piece is measured fresh exactly as before.
            $fits = $title->textWidth <= $textBudget;
            $text = $fits ? $title->text : self::fitWithEllipsis($title->text, $textBudget);
            $piece = $titleSgr . $text . $titleReset;
            if ($title->embedded) {
                $piece = ($title->open ?? $junctions[0]) . $piece . ($title->close ?? $junctions[1]);
            }
            $rendered .= $sep . $piece;
            $remaining -= $sepWidth + $overhead + ($fits ? $title->textWidth : Width::string($text));
            $previous = $title;
        }
        if ($rendered === '') {
            return '';
        }
        // A trailing inset only belongs after an embed that actually closed
        // the run; if the last title was dropped the edge just fills.
        $trail = ($trailInset && $previous === $last) ? $fill : '';
        return ($leadInset ? $fill : '') . $rendered . $trail;
    }

    /** Shrink to `$max` cells, marking the cut with `…` (btop uresize law). */
    private static function fitWithEllipsis(string $text, int $max): string
    {
        if (Width::string($text) <= $max) {
            return $text;
        }
        if ($max === 1) {
            return '…';
        }
        $cut = Width::truncateAnsi($text, $max - 1);
        // truncateAnsi keeps the escapes that trailed the cut (typically a
        // closing reset); the ellipsis goes in front of them so it inherits
        // the title's own styling instead of landing unstyled after it.
        if (preg_match('/(?:\e\[[0-?]*[ -\/]*[@-~]|\e\][^\x07\e]*(?:\x07|\e\\\\))+$/', $cut, $m) === 1) {
            return substr($cut, 0, -strlen($m[0])) . '…' . $m[0];
        }
        return $cut . '…';
    }

    private function buildContentSgr(): string
    {
        if ($this->contentSgrMemo !== null) {
            return $this->contentSgrMemo;
        }
        // Adaptive slots need an ambient light-vs-dark answer that
        // render() cannot see, so a populated-but-unresolved pair is
        // programmer error — refuse loudly (any profile, any
        // destination) instead of silently painting colorless. The
        // complete-tier slots below are self-contained and collapse
        // themselves — the auto-collapse-vs-throw split is deliberate
        // (Finding 001): the adaptive axis must be collapsed first, via
        // resolveAdaptive($isDark) or, when a Renderer is in hand,
        // withAdaptiveFrom($r). Finding 001.
        $unresolved = [];
        if ($this->fgAdaptive !== null && !isset($this->propsSet['fg'])) {
            $unresolved[] = 'foregroundAdaptive';
        }
        if ($this->bgAdaptive !== null && !isset($this->propsSet['bg'])) {
            $unresolved[] = 'backgroundAdaptive';
        }
        if ($unresolved !== []) {
            throw new \LogicException(Lang::t('style.slot_unresolved', ['slots' => implode(', ', $unresolved)]));
        }
        $fg = $this->fg;
        if ($fg === null && $this->fgComplete !== null && !isset($this->propsSet['fg'])) {
            $fg = $this->fgComplete->pick($this->profile);
        }
        $bg = $this->bg;
        if ($bg === null && $this->bgComplete !== null && !isset($this->propsSet['bg'])) {
            $bg = $this->bgComplete->pick($this->profile);
        }
        // Text attributes survive every profile down to `Ascii` (color is
        // dropped per-color by Color::toFg()/toBg()), but a NoTty
        // destination gets no escape sequence at all — colorprofile strips
        // the whole SGR stream there, not just its colors.
        if ($this->profile === ColorProfile::NoTty) {
            return $this->contentSgrMemo = '';
        }
        $codes = [];
        if ($this->bold)      $codes[] = Ansi::BOLD;
        if ($this->faint)     $codes[] = Ansi::FAINT;
        if ($this->italic)    $codes[] = Ansi::ITALIC;
        if ($this->underline && $this->underlineStyle === UnderlineStyle::None) {
            // Plain underline — emit SGR 4 only.
            $codes[] = Ansi::UNDERLINE;
        }
        if ($this->blink)     $codes[] = Ansi::BLINK;
        if ($this->rapidBlink) $codes[] = Ansi::RAPID_BLINK;
        if ($this->reverse)   $codes[] = Ansi::REVERSE;
        if ($this->strike)    $codes[] = Ansi::STRIKE;
        if ($this->overline)  $codes[] = Ansi::OVERLINE;
        if ($this->invisible) $codes[] = Ansi::CONCEAL;

        $sgr = $codes === [] ? '' : Ansi::sgr(...$codes);

        // Sub-styled underline — SGR `4:N` where N is the line shape.
        // Only `4:N` is emitted: plain SGR 4 is gated to
        // UnderlineStyle::None above. Terminals that understand
        // SGR `4:N` render the styled underline; terminals that don't
        // typically ignore the extended form and render no underline at
        // all, since no plain SGR 4 companion is emitted. For a
        // guaranteed plain underline do not set a style: bare
        // underline() alone emits SGR 4.
        if ($this->underline && $this->underlineStyle !== UnderlineStyle::None) {
            $sgr .= "\x1b[4:" . $this->underlineStyle->value . 'm';
        }
        if ($fg !== null) {
            $sgr .= $fg->toFg($this->profile);
        }
        if ($bg !== null) {
            $sgr .= $bg->toBg($this->profile);
        }
        // SGR 58: colored underline (xterm-256 extension). Only emit
        // when underline is on AND a color is explicitly set, so plain
        // underline keeps its default terminal color.
        if ($this->underline && $this->underlineColor !== null) {
            $sgr .= $this->underlineColor->toUnderline($this->profile);
        }
        return $this->contentSgrMemo = $sgr;
    }

    /**
     * Content-independent border SGR bundle, memoized per immutable
     * instance. Resolves each side's opening/closing escape (applying any
     * per-side color override on top of the default border fg/bg), plus the
     * opening/closing escape for titles on the top edge and on the bottom
     * edge. Depends only on the border colors + profile, so the per-frame
     * render loop no longer re-derives these on every applyBorder() call.
     *
     * Titles are laid into the top and bottom border lines, so a title takes
     * the color of the edge it is written on, using the very same
     * side-override-then-default fallback as that edge. Reading only the
     * global `borderFg` here — the previous shape — left a title unstyled
     * whenever the caller colored just that edge.
     *
     * @return array{0:string,1:string,2:string,3:string,4:string,5:string,6:string,7:string,8:string,9:string,10:string,11:string}
     *         top, right, bottom, left (open/close each), then top-title and
     *         bottom-title (open/close each)
     */
    private function borderSgr(): array
    {
        if ($this->borderSgrMemo !== null) {
            return $this->borderSgrMemo;
        }
        $side = function (int $sideIdx): array {
            $fg = $this->borderSideFg[$sideIdx] ?? $this->borderFg;
            $bg = $this->borderSideBg[$sideIdx] ?? $this->borderBg;
            $sgr = '';
            if ($fg !== null) $sgr .= $fg->toFg($this->profile);
            if ($bg !== null) $sgr .= $bg->toBg($this->profile);
            $reset = $sgr === '' ? '' : Ansi::reset();
            return [$sgr, $reset];
        };
        [$topSgr,    $topReset]    = $side(0);
        [$rightSgr,  $rightReset]  = $side(1);
        [$bottomSgr, $bottomReset] = $side(2);
        [$leftSgr,   $leftReset]   = $side(3);

        // A title is painted onto an edge, so it inherits that edge's color
        // through the same fallback the edge itself uses. Anchors are only
        // ever top or bottom, hence only sides 0 and 2 are consulted.
        $titleFg = function (int $sideIdx): array {
            $fg  = $this->borderSideFg[$sideIdx] ?? $this->borderFg;
            $sgr = $fg !== null ? $fg->toFg($this->profile) : '';
            return [$sgr, $sgr === '' ? '' : Ansi::reset()];
        };
        [$topTitleSgr,    $topTitleReset]    = $titleFg(0);
        [$bottomTitleSgr, $bottomTitleReset] = $titleFg(2);

        return $this->borderSgrMemo = [
            $topSgr,    $topReset,
            $rightSgr,  $rightReset,
            $bottomSgr, $bottomReset,
            $leftSgr,   $leftReset,
            $topTitleSgr,    $topTitleReset,
            $bottomTitleSgr, $bottomTitleReset,
        ];
    }

    /**
     * @param array{int,int,int,int} $cur
     * @return array{int,int,int,int}
     */
    private static function setSide(array $cur, int $idx, int $value, string $label): array
    {
        if ($value < 0) {
            throw new \InvalidArgumentException(Lang::t('style.label_nonneg', ['label' => $label]));
        }
        $result = $cur;
        $result[$idx] = $value;
        /** @var array{int,int,int,int} $result */
        return $result;
    }

    /**
     * @param list<int> $sides
     * @return array{int,int,int,int}
     */
    private static function expandSides(array $sides, string $label): array
    {
        $out = match (count($sides)) {
            1 => [$sides[0], $sides[0], $sides[0], $sides[0]],
            2 => [$sides[0], $sides[1], $sides[0], $sides[1]],
            4 => [$sides[0], $sides[1], $sides[2], $sides[3]],
            default => throw new \InvalidArgumentException(
                Lang::t('style.expand_sides_count', ['label' => $label, 'count' => count($sides)])
            ),
        };
        foreach ($out as $v) {
            if ($v < 0) {
                throw new \InvalidArgumentException(Lang::t('style.label_nonneg', ['label' => $label]));
            }
        }
        return $out;
    }

    /**
     * @param array{int,int,int,int}|null     $padding
     * @param array{int,int,int,int}|null     $margin
     * @param array{bool,bool,bool,bool}|null $borderSides
     * @param list<string>                    $propsAdded
     */
    private function with(
        ?Color $fg = null, bool $fgSet = false,
        ?Color $bg = null, bool $bgSet = false,
        ?AdaptiveColor $fgAdaptive = null, bool $fgAdaptiveSet = false,
        ?AdaptiveColor $bgAdaptive = null, bool $bgAdaptiveSet = false,
        ?CompleteColor $fgComplete = null, bool $fgCompleteSet = false,
        ?CompleteColor $bgComplete = null, bool $bgCompleteSet = false,
        ?bool $bold = null,
        ?bool $italic = null,
        ?bool $underline = null,
        ?bool $strike = null,
        ?bool $faint = null,
        ?bool $blink = null,
        ?bool $rapidBlink = null,
        ?bool $reverse = null,
        ?bool $overline = null,
        ?bool $invisible = null,
        ?array $padding = null,
        ?array $margin = null,
        ?int $width = null, bool $widthSet = false,
        ?int $height = null, bool $heightSet = false,
        ?int $maxWidth = null, bool $maxWidthSet = false,
        ?int $maxHeight = null, bool $maxHeightSet = false,
        ?Align $alignH = null,
        ?VAlign $alignV = null,
        ?Border $border = null, bool $borderSet = false,
        ?array $borderSides = null,
        ?Color $borderFg = null, bool $borderFgSet = false,
        ?Color $borderBg = null, bool $borderBgSet = false,
        ?array $borderSideFg = null,
        ?array $borderSideBg = null,
        ?ColorProfile $profile = null,
        ?bool $inline = null,
        ?Color $marginBg = null, bool $marginBgSet = false,
        ?bool $colorWhitespace = null,
        ?int $tabWidth = null,
        ?\Closure $transform = null, bool $transformSet = false,
        ?string $hyperlink = null, bool $hyperlinkSet = false,
        ?string $hyperlinkId = null,
        ?string $boundString = null, bool $boundStringSet = false,
        ?Color $underlineColor = null, bool $underlineColorSet = false,
        ?UnderlineStyle $underlineStyle = null,
        ?string $paddingChar = null,
        ?string $marginChar = null,
        ?bool $wordWrap = null,
        array $propsAdded = [],
    ): self {
        $newProps = $this->propsSet;
        foreach ($propsAdded as $p) {
            $newProps[$p] = true;
        }
        return new self(
            fg:               $fgSet         ? $fg              : $this->fg,
            bg:               $bgSet         ? $bg              : $this->bg,
            fgAdaptive:       $fgAdaptiveSet ? $fgAdaptive      : $this->fgAdaptive,
            bgAdaptive:       $bgAdaptiveSet ? $bgAdaptive      : $this->bgAdaptive,
            fgComplete:       $fgCompleteSet ? $fgComplete      : $this->fgComplete,
            bgComplete:       $bgCompleteSet ? $bgComplete      : $this->bgComplete,
            bold:             $bold          ?? $this->bold,
            italic:           $italic        ?? $this->italic,
            underline:        $underline     ?? $this->underline,
            strike:           $strike        ?? $this->strike,
            faint:            $faint         ?? $this->faint,
            blink:            $blink         ?? $this->blink,
            rapidBlink:       $rapidBlink    ?? $this->rapidBlink,
            reverse:          $reverse       ?? $this->reverse,
            overline:         $overline      ?? $this->overline,
            invisible:        $invisible     ?? $this->invisible,
            padding:          $padding       ?? $this->padding,
            margin:           $margin        ?? $this->margin,
            width:            $widthSet      ? $width           : $this->width,
            height:           $heightSet     ? $height          : $this->height,
            maxWidth:         $maxWidthSet   ? $maxWidth        : $this->maxWidth,
            maxHeight:        $maxHeightSet  ? $maxHeight       : $this->maxHeight,
            alignH:           $alignH        ?? $this->alignH,
            alignV:           $alignV        ?? $this->alignV,
            border:           $borderSet     ? $border          : $this->border,
            borderSides:      $borderSides   ?? $this->borderSides,
            borderFg:         $borderFgSet   ? $borderFg        : $this->borderFg,
            borderBg:         $borderBgSet   ? $borderBg        : $this->borderBg,
            borderSideFg:     $borderSideFg  ?? $this->borderSideFg,
            borderSideBg:     $borderSideBg  ?? $this->borderSideBg,
            profile:          $profile       ?? $this->profile,
            propsSet:         $newProps,
            inline:           $inline        ?? $this->inline,
            marginBg:         $marginBgSet   ? $marginBg        : $this->marginBg,
            colorWhitespace:  $colorWhitespace ?? $this->colorWhitespace,
            tabWidth:         $tabWidth      ?? $this->tabWidth,
            transform:        $transformSet  ? $transform       : $this->transform,
            hyperlink:        $hyperlinkSet  ? $hyperlink       : $this->hyperlink,
            hyperlinkId:      $hyperlinkId   ?? $this->hyperlinkId,
            boundString:      $boundStringSet ? $boundString    : $this->boundString,
            underlineColor:   $underlineColorSet ? $underlineColor : $this->underlineColor,
            underlineStyle:   $underlineStyle    ?? $this->underlineStyle,
            paddingChar:      $paddingChar       ?? $this->paddingChar,
            marginChar:       $marginChar        ?? $this->marginChar,
            wordWrap:         $wordWrap          ?? $this->wordWrap,
        );
    }

    /**
     * Scrub `$prop` from the `propsSet` ledger — THE reset idiom: pair it
     * with the `with()` call that applies the slot's zero (or default, for
     * per-side flags) value. Once this file carried a second, 26-parameter
     * `withUnset()` choke whose value params were never read; finding 036
     * collapsed the split-brain into this one shape (2026-11), pinned by
     * {@see StyleUnsetRoundTripTest}.
     */
    private function withUnsetProp(string $prop): self
    {
        $newProps = $this->propsSet;
        unset($newProps[$prop]);
        return new self(
            fg: $this->fg, bg: $this->bg,
            fgAdaptive: $this->fgAdaptive, bgAdaptive: $this->bgAdaptive,
            fgComplete: $this->fgComplete, bgComplete: $this->bgComplete,
            bold: $this->bold, italic: $this->italic, underline: $this->underline,
            strike: $this->strike, faint: $this->faint, blink: $this->blink, rapidBlink: $this->rapidBlink, reverse: $this->reverse,
            overline: $this->overline, invisible: $this->invisible,
            padding: $this->padding, margin: $this->margin,
            width: $this->width, height: $this->height,
            maxWidth: $this->maxWidth, maxHeight: $this->maxHeight,
            alignH: $this->alignH, alignV: $this->alignV,
            border: $this->border, borderSides: $this->borderSides,
            borderFg: $this->borderFg, borderBg: $this->borderBg,
            borderSideFg: $this->borderSideFg, borderSideBg: $this->borderSideBg,
            profile: $this->profile, propsSet: $newProps,
            inline: $this->inline, marginBg: $this->marginBg,
            colorWhitespace: $this->colorWhitespace, tabWidth: $this->tabWidth,
            transform: $this->transform,
            hyperlink: $this->hyperlink, hyperlinkId: $this->hyperlinkId,
            boundString: $this->boundString,
            underlineColor: $this->underlineColor,
            underlineStyle: $this->underlineStyle,
            paddingChar:    $this->paddingChar,
            marginChar:     $this->marginChar,
            wordWrap:       $this->wordWrap,
        );
    }
}
