<?php

declare(strict_types=1);

namespace SugarCraft\Style;

use SugarCraft\Core\Util\Color;
use SugarCraft\Core\Util\ColorProfile;

/**
 * Chain form of {@see Style}'s plain-value setters: edit one draft, build one Style.
 *
 * Original — no upstream counterpart: a lipgloss Style is already chainable,
 * so there is nothing to mirror; this exists because each PHP setter
 * allocates.
 *
 * Each {@see Style} setter returns a new instance, so a chain of N setters
 * allocates N intermediate styles, each with the full constructor argument
 * list. A builder keeps the draft in one array and constructs the final
 * {@see Style} once, in {@see build()}. The results are identical: every
 * setter here applies the same value, validation and propsSet bookkeeping as
 * the {@see Style} setter of the same name, and the equivalence is pinned by
 * tests/StyleBuilderTest.php.
 *
 * Covers the setters that take a plain value — colors, the boolean
 * attributes, underline shape and color, sizes and tab width, alignment,
 * color profile, padding and margin as whole shorthands, the padding and
 * margin glyphs and margin background, and the bound content — plus the
 * structural border cluster ({@see setBorder()} and its per-side, per-side
 * color and blend legs) and the short aliases {@see on()}, {@see of()},
 * {@see dim()}, {@see pad()} and {@see mg()}.
 *
 * Chosen shape for the structural legs (st-S25): the draft is a
 * constructor-argument array, so the border setters write it directly with
 * the same side expansion, count validation and propsSet ledger entries the
 * {@see Style} border legs apply — the same mechanism every existing leg
 * already uses. The delegate-onto-Style + re-store alternative would mint
 * one Style per structural call (the allocation this class exists to avoid)
 * and needs a private-property snapshot of the built draft. What still
 * stays on {@see Style} is what no builder leg shadows: the adaptive and
 * complete colors, hyperlink() and transform(), and the per-side padding
 * and margin setters (paddingTop() and so on). A chain that needs one
 * calls build() and continues there — calling such a leg on the builder
 * throws a BadMethodCallException naming that route, as does any other
 * unknown method (see {@see __call()}).
 *
 * The long setters are named set*, the non-immutable form the naming rule
 * asks for: a builder mutates its draft rather than returning a new value.
 * The five short aliases keep Style's exact spelling — the short name is
 * the leg — and mutate the draft and return `$this` like every method here.
 *
 * MUTABLE BY DESIGN (exemption, dated 2026-11-17): the builder is a one-shot
 * draft owned by the chain that created it. Its setters write into the draft
 * and return `$this`, which is the allocation saving the class exists for.
 * It never escapes as a value: build() returns an immutable Style, and the
 * builder itself is not a value object.
 */
final class StyleBuilder
{
    /** @var array<string,mixed> constructor arguments of the draft, keyed by property name */
    private array $args;

    /**
     * Internal: obtain a builder from {@see Style::builder()}, which supplies
     * the seed's constructor arguments and the two Style-scoped helpers.
     *
     * @param array<string,mixed>                       $seedArgs the seed Style's properties
     * @param \Closure(array<string,mixed>):Style       $factory  builds a Style from constructor arguments
     * @param \Closure(array<int,int>,string):array     $sides    the padding/margin normalizer
     * @internal
     */
    public function __construct(
        array $seedArgs,
        private readonly \Closure $factory,
        private readonly \Closure $sides,
    ) {
        $this->args = $seedArgs;
    }

    /** Set the foreground color. Pass null to clear. Mirrors {@see Style::foreground()}. */
    public function setForeground(?Color $c): self { return $this->put('fg', $c); }

    /** Set the background color. Pass null to clear. Mirrors {@see Style::background()}. */
    public function setBackground(?Color $c): self { return $this->put('bg', $c); }

    /** Hex-string form of {@see setForeground()}. Mirrors {@see Style::fg()}. */
    public function setFg(Color|string|null $c): self { return $this->setForeground(self::asColor($c)); }

    /** Hex-string form of {@see setBackground()}. Mirrors {@see Style::bg()}. */
    public function setBg(Color|string|null $c): self { return $this->setBackground(self::asColor($c)); }

    /** Set the underline color (SGR 58), or clear it with null. Mirrors {@see Style::underlineColor()}. */
    public function setUnderlineColor(Color|string|null $c): self { return $this->put('underlineColor', self::asColor($c)); }

    public function setBold(bool $on = true): self          { return $this->flag('bold', $on); }
    public function setItalic(bool $on = true): self        { return $this->flag('italic', $on); }
    public function setUnderline(bool $on = true): self     { return $this->flag('underline', $on); }
    public function setStrikethrough(bool $on = true): self { return $this->flag('strike', $on); }
    public function setFaint(bool $on = true): self         { return $this->flag('faint', $on); }
    public function setBlink(bool $on = true): self         { return $this->flag('blink', $on); }
    public function setRapidBlink(bool $on = true): self    { return $this->flag('rapidBlink', $on); }
    public function setReverse(bool $on = true): self       { return $this->flag('reverse', $on); }
    public function setOverline(bool $on = true): self      { return $this->flag('overline', $on); }
    public function setInvisible(bool $on = true): self     { return $this->flag('invisible', $on); }
    public function setInline(bool $on = true): self        { return $this->flag('inline', $on); }
    public function setWordWrap(bool $on = true): self      { return $this->flag('wordWrap', $on); }
    public function setColorWhitespace(bool $on = true): self { return $this->flag('colorWhitespace', $on); }

    /**
     * Underline shape. A non-None shape also switches the underline flag on,
     * as {@see Style::underlineStyle()} does; None leaves the flag alone.
     */
    public function setUnderlineStyle(UnderlineStyle $style): self
    {
        if ($style !== UnderlineStyle::None) {
            $this->put('underline', true);
        }
        return $this->put('underlineStyle', $style);
    }

    public function setWidth(?int $w): self     { return $this->size('width', $w, 'style.width_nonneg'); }
    public function setHeight(?int $h): self    { return $this->size('height', $h, 'style.height_nonneg'); }
    public function setMaxWidth(?int $w): self  { return $this->size('maxWidth', $w, 'style.maxwidth_nonneg'); }
    public function setMaxHeight(?int $h): self { return $this->size('maxHeight', $h, 'style.maxheight_nonneg'); }

    /** Mirrors {@see Style::tabWidth()}: a negative width is refused. */
    public function setTabWidth(int $w): self
    {
        if ($w < 0) {
            throw new \InvalidArgumentException(Lang::t('style.tabwidth_nonneg'));
        }
        return $this->put('tabWidth', $w);
    }

    public function setAlign(Align $h): self { return $this->put('alignH', $h); }
    public function setVerticalAlign(VAlign $v): self { return $this->put('alignV', $v); }

    public function setColorProfile(ColorProfile $p): self { return $this->put('profile', $p); }

    /** Bind the default content, as {@see Style::setString()} does. */
    public function setString(string $content): self { return $this->put('boundString', $content); }

    public function setPadding(int ...$sides): self { return $this->put('padding', ($this->sides)($sides, 'padding')); }
    public function setMargin(int ...$sides): self  { return $this->put('margin', ($this->sides)($sides, 'margin')); }

    /** Glyph that fills padding cells. Mirrors {@see Style::paddingChar()}. */
    public function setPaddingChar(string $char): self { return $this->put('paddingChar', $char); }

    /** Glyph that fills margin cells. Mirrors {@see Style::marginChar()}. */
    public function setMarginChar(string $char): self { return $this->put('marginChar', $char); }

    /** Color painted into the margin, or cleared with null. Mirrors {@see Style::marginBackground()}. */
    public function setMarginBackground(?Color $c): self { return $this->put('marginBg', $c); }

    /**
     * Apply a border, as {@see Style::border()} does. Sides follow the CSS
     * shorthand: 0 bools light all four sides, 2 are top/bottom then
     * left/right, 4 are per side; any other count refuses with the same
     * message. `null` removes the border and leaves the side flags alone.
     */
    public function setBorder(?Border $b, bool ...$sides): self
    {
        if ($b === null) {
            return $this->put('border', null);
        }
        $expanded = match (count($sides)) {
            0 => [true, true, true, true],
            2 => [$sides[0], $sides[1], $sides[0], $sides[1]],
            4 => [$sides[0], $sides[1], $sides[2], $sides[3]],
            default => throw new \InvalidArgumentException(
                Lang::t('style.border_toggles_count', ['count' => count($sides)])
            ),
        };
        $this->put('border', $b);
        return $this->put('borderSides', $expanded);
    }

    /** Light or damp the top border side. Mirrors {@see Style::borderTop()}. */
    public function setBorderTop(bool $on = true): self    { return $this->putBorderSide(0, $on); }
    /** Light or damp the right border side. Mirrors {@see Style::borderRight()}. */
    public function setBorderRight(bool $on = true): self  { return $this->putBorderSide(1, $on); }
    /** Light or damp the bottom border side. Mirrors {@see Style::borderBottom()}. */
    public function setBorderBottom(bool $on = true): self { return $this->putBorderSide(2, $on); }
    /** Light or damp the left border side. Mirrors {@see Style::borderLeft()}. */
    public function setBorderLeft(bool $on = true): self   { return $this->putBorderSide(3, $on); }

    /** Border foreground color, or cleared with null. Mirrors {@see Style::borderForeground()}. */
    public function setBorderForeground(?Color $c): self { return $this->put('borderFg', $c); }

    /** Border background color, or cleared with null. Mirrors {@see Style::borderBackground()}. */
    public function setBorderBackground(?Color $c): self { return $this->put('borderBg', $c); }

    /**
     * Border-foreground gradient: four blended per-side colors, the same
     * t = 0 / 1/3 / 2/3 / 1 sampling {@see Style::borderForegroundBlend()}
     * takes. Endpoints accept the same input shape as {@see setFg()} — a
     * Color, a hex string or an ANSI color name — bad strings refusing
     * with the house message.
     */
    public function setBorderForegroundBlend(Color|string $start, Color|string $end): self
    {
        // asColor refuses bad strings with the house InvalidArgumentException
        // (same path as setFg()); it returns null only for null input, which
        // the non-nullable signature above excludes.
        $start = self::asColor($start);
        $end = self::asColor($end);
        return $this->put('borderSideFg', [
            $start->blend($end, 0.0),
            $start->blend($end, 1.0 / 3.0),
            $start->blend($end, 2.0 / 3.0),
            $start->blend($end, 1.0),
        ]);
    }

    /** Per-side border foreground, overriding {@see setBorderForeground()} for one side. */
    public function setBorderTopForeground(?Color $c): self    { return $this->putBorderSideColor('borderSideFg', 0, $c); }
    public function setBorderRightForeground(?Color $c): self  { return $this->putBorderSideColor('borderSideFg', 1, $c); }
    public function setBorderBottomForeground(?Color $c): self { return $this->putBorderSideColor('borderSideFg', 2, $c); }
    public function setBorderLeftForeground(?Color $c): self   { return $this->putBorderSideColor('borderSideFg', 3, $c); }

    /** Per-side border background, overriding {@see setBorderBackground()} for one side. */
    public function setBorderTopBackground(?Color $c): self    { return $this->putBorderSideColor('borderSideBg', 0, $c); }
    public function setBorderRightBackground(?Color $c): self  { return $this->putBorderSideColor('borderSideBg', 1, $c); }
    public function setBorderBottomBackground(?Color $c): self { return $this->putBorderSideColor('borderSideBg', 2, $c); }
    public function setBorderLeftBackground(?Color $c): self   { return $this->putBorderSideColor('borderSideBg', 3, $c); }

    /** Short alias for {@see setBg()}, English-shaped. Mirrors {@see Style::on()}. */
    public function on(Color|string|null $c): self { return $this->setBg($c); }

    /** Short alias for {@see setString()}. Mirrors {@see Style::of()}. */
    public function of(string $content): self { return $this->setString($content); }

    /** Alias for {@see setFaint()}. Mirrors {@see Style::dim()}. */
    public function dim(bool $on = true): self { return $this->setFaint($on); }

    /** Short alias for {@see setPadding()}. Mirrors {@see Style::pad()}. */
    public function pad(int ...$sides): self { return $this->setPadding(...$sides); }

    /** Short alias for {@see setMargin()}. Mirrors {@see Style::mg()}. */
    public function mg(int ...$sides): self { return $this->setMargin(...$sides); }

    /**
     * Unknown-method hint (finding sugar-style-044): a fluent-chain method
     * called on the builder refuses by naming the nearest fluent
     * alternative — the builder's own spelling when one exists, otherwise
     * the {@see Style} leg to continue on after build() — instead of the
     * bare "method does not exist" a plain final class would give.
     */
    public function __call(string $name, array $arguments): never
    {
        $twin = 'set' . ucfirst($name);
        if (method_exists(self::class, $twin)) {
            // raw by dated exemption — see CALIBER ([exception:raw-throw-i18n])
            throw new \BadMethodCallException(sprintf(
                'StyleBuilder::%s() does not exist; the builder spells this leg %s().',
                $name,
                $twin,
            ));
        }
        if (method_exists(Style::class, $name) && (new \ReflectionMethod(Style::class, $name))->isPublic()) {
            // raw by dated exemption — see CALIBER ([exception:raw-throw-i18n])
            throw new \BadMethodCallException(sprintf(
                'StyleBuilder::%s() does not exist; call build() and continue with Style::%s().',
                $name,
                $name,
            ));
        }
        // raw by dated exemption — see CALIBER ([exception:raw-throw-i18n])
        throw new \BadMethodCallException(sprintf('StyleBuilder::%s() does not exist.', $name));
    }

    /** Build the Style. The builder stays usable: the draft is copied, not consumed. */
    public function build(): Style
    {
        return ($this->factory)($this->args);
    }

    /** Write a value and mark its propsSet key, the bookkeeping every Style setter does. */
    private function put(string $prop, mixed $value): self
    {
        $this->args[$prop] = $value;
        $this->args['propsSet'][$prop] = true;
        return $this;
    }

    /** A bool setter: the Style setters apply `?? $this->prop`, so a bool always lands. */
    private function flag(string $prop, bool $on): self
    {
        return $this->put($prop, $on);
    }

    /** One side of the border on/off flags, as {@see Style::borderTop()} and siblings write it. */
    private function putBorderSide(int $idx, bool $on): self
    {
        $sides = $this->args['borderSides'];
        $sides[$idx] = $on;
        return $this->put('borderSides', $sides);
    }

    /** One side of a per-side border color array, as the Style side setters write it. */
    private function putBorderSideColor(string $prop, int $idx, ?Color $c): self
    {
        $sides = $this->args[$prop];
        $sides[$idx] = $c;
        return $this->put($prop, $sides);
    }

    /** A non-negative size setter, validated as {@see Style::width()} and its siblings are. */
    private function size(string $prop, ?int $value, string $message): self
    {
        if ($value !== null && $value < 0) {
            throw new \InvalidArgumentException(Lang::t($message));
        }
        return $this->put($prop, $value);
    }

    /**
     * Coerce a Color | color string | null, as {@see Style::asColor()}
     * does since the widened door (st-S05): 3-/6-digit hex first, then the
     * sixteen ANSI color names through {@see NamedColors} as palette
     * slots; a string that is neither throws with the house message.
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
}
