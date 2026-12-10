<?php

declare(strict_types=1);

namespace SugarCraft\Vterm\Sgr;

use SugarCraft\Vterm\Color\Color;
use SugarCraft\Vterm\Color\Palette;

/**
 * Select Graphic Rendition flags — bold, italic, underline, etc.
 *
 * Mirrors charmbracelet/x/vt SGR.
 */
final readonly class Sgr
{
    public function __construct(
        public bool $bold = false,
        public bool $italic = false,
        public bool $underline = false,
        public UnderlineStyle $underlineStyle = UnderlineStyle::None,
        public bool $strikethrough = false,
        public bool $blink = false,
        public bool $reverse = false,
        public bool $dim = false,
        public bool $hidden = false,
        public bool $invisible = false,
        public ?Color $foreground = null,
        public ?Color $background = null,
        /**
         * Colour carried by an underline introduced as `4:style:…` or set via
         * SGR 58 — pen data only: neither Cell nor the renderer serializes it,
         * so the shipped byte surface of every default consumer is unchanged.
         * Null means "follow the foreground" (the xterm default rule).
         */
        public ?Color $underlineColor = null,
    ) {
    }

    public static function empty(): self
    {
        return new self();
    }

    public function withBold(bool $v): self
    {
        return new self(
            bold: $v,
            italic: $this->italic,
            underline: $this->underline,
            underlineStyle: $this->underlineStyle,
            strikethrough: $this->strikethrough,
            blink: $this->blink,
            reverse: $this->reverse,
            dim: $this->dim,
            hidden: $this->hidden,
            invisible: $this->invisible,
            foreground: $this->foreground,
            background: $this->background,
            underlineColor: $this->underlineColor,
        );
    }

    public function withItalic(bool $v): self
    {
        return new self(
            bold: $this->bold,
            italic: $v,
            underline: $this->underline,
            underlineStyle: $this->underlineStyle,
            strikethrough: $this->strikethrough,
            blink: $this->blink,
            reverse: $this->reverse,
            dim: $this->dim,
            hidden: $this->hidden,
            invisible: $this->invisible,
            foreground: $this->foreground,
            background: $this->background,
            underlineColor: $this->underlineColor,
        );
    }

    public function withUnderline(bool $v): self
    {
        return new self(
            bold: $this->bold,
            italic: $this->italic,
            underline: $v,
            underlineStyle: $this->underlineStyle,
            strikethrough: $this->strikethrough,
            blink: $this->blink,
            reverse: $this->reverse,
            dim: $this->dim,
            hidden: $this->hidden,
            invisible: $this->invisible,
            foreground: $this->foreground,
            background: $this->background,
            underlineColor: $this->underlineColor,
        );
    }

    public function withUnderlineStyle(UnderlineStyle $style): self
    {
        return new self(
            bold: $this->bold,
            italic: $this->italic,
            underline: $style !== UnderlineStyle::None,
            underlineStyle: $style,
            strikethrough: $this->strikethrough,
            blink: $this->blink,
            reverse: $this->reverse,
            dim: $this->dim,
            hidden: $this->hidden,
            invisible: $this->invisible,
            foreground: $this->foreground,
            background: $this->background,
            underlineColor: $this->underlineColor,
        );
    }

    public function withStrikethrough(bool $v): self
    {
        return new self(
            bold: $this->bold,
            italic: $this->italic,
            underline: $this->underline,
            underlineStyle: $this->underlineStyle,
            strikethrough: $v,
            blink: $this->blink,
            reverse: $this->reverse,
            dim: $this->dim,
            hidden: $this->hidden,
            invisible: $this->invisible,
            foreground: $this->foreground,
            background: $this->background,
            underlineColor: $this->underlineColor,
        );
    }

    public function withBlink(bool $v): self
    {
        return new self(
            bold: $this->bold,
            italic: $this->italic,
            underline: $this->underline,
            underlineStyle: $this->underlineStyle,
            strikethrough: $this->strikethrough,
            blink: $v,
            reverse: $this->reverse,
            dim: $this->dim,
            hidden: $this->hidden,
            invisible: $this->invisible,
            foreground: $this->foreground,
            background: $this->background,
            underlineColor: $this->underlineColor,
        );
    }

    public function withReverse(bool $v): self
    {
        return new self(
            bold: $this->bold,
            italic: $this->italic,
            underline: $this->underline,
            underlineStyle: $this->underlineStyle,
            strikethrough: $this->strikethrough,
            blink: $this->blink,
            reverse: $v,
            dim: $this->dim,
            hidden: $this->hidden,
            invisible: $this->invisible,
            foreground: $this->foreground,
            background: $this->background,
            underlineColor: $this->underlineColor,
        );
    }

    public function withDim(bool $v): self
    {
        return new self(
            bold: $this->bold,
            italic: $this->italic,
            underline: $this->underline,
            underlineStyle: $this->underlineStyle,
            strikethrough: $this->strikethrough,
            blink: $this->blink,
            reverse: $this->reverse,
            dim: $v,
            hidden: $this->hidden,
            invisible: $this->invisible,
            foreground: $this->foreground,
            background: $this->background,
            underlineColor: $this->underlineColor,
        );
    }

    public function withHidden(bool $v): self
    {
        return new self(
            bold: $this->bold,
            italic: $this->italic,
            underline: $this->underline,
            underlineStyle: $this->underlineStyle,
            strikethrough: $this->strikethrough,
            blink: $this->blink,
            reverse: $this->reverse,
            dim: $this->dim,
            hidden: $v,
            invisible: $this->invisible,
            foreground: $this->foreground,
            background: $this->background,
            underlineColor: $this->underlineColor,
        );
    }

    public function withForeground(?Color $c): self
    {
        return new self(
            bold: $this->bold,
            italic: $this->italic,
            underline: $this->underline,
            underlineStyle: $this->underlineStyle,
            strikethrough: $this->strikethrough,
            blink: $this->blink,
            reverse: $this->reverse,
            dim: $this->dim,
            hidden: $this->hidden,
            invisible: $this->invisible,
            foreground: $c,
            background: $this->background,
            underlineColor: $this->underlineColor,
        );
    }

    public function withBackground(?Color $c): self
    {
        return new self(
            bold: $this->bold,
            italic: $this->italic,
            underline: $this->underline,
            underlineStyle: $this->underlineStyle,
            strikethrough: $this->strikethrough,
            blink: $this->blink,
            reverse: $this->reverse,
            dim: $this->dim,
            hidden: $this->hidden,
            invisible: $this->invisible,
            foreground: $this->foreground,
            background: $c,
            underlineColor: $this->underlineColor,
        );
    }

    /**
     * Set (or clear, with null) the underline colour carried by the pen.
     *
     * Purely pen-side data: cells built from this pen never serialize it, so
     * the field records intent (as candy-codeshot's consolidation needs)
     * without touching any emitted byte today.
     */
    public function withUnderlineColor(?Color $c): self
    {
        return new self(
            bold: $this->bold,
            italic: $this->italic,
            underline: $this->underline,
            underlineStyle: $this->underlineStyle,
            strikethrough: $this->strikethrough,
            blink: $this->blink,
            reverse: $this->reverse,
            dim: $this->dim,
            hidden: $this->hidden,
            invisible: $this->invisible,
            foreground: $this->foreground,
            background: $this->background,
            underlineColor: $c,
        );
    }

    public function equals(self $other): bool
    {
        if ($this->bold !== $other->bold) {
            return false;
        }
        if ($this->italic !== $other->italic) {
            return false;
        }
        if ($this->underline !== $other->underline) {
            return false;
        }
        if ($this->underlineStyle !== $other->underlineStyle) {
            return false;
        }
        if ($this->strikethrough !== $other->strikethrough) {
            return false;
        }
        if ($this->blink !== $other->blink) {
            return false;
        }
        if ($this->reverse !== $other->reverse) {
            return false;
        }
        if ($this->dim !== $other->dim) {
            return false;
        }
        if ($this->hidden !== $other->hidden) {
            return false;
        }
        if ($this->invisible !== $other->invisible) {
            return false;
        }

        return Color::equalsOrBothNull($this->foreground, $other->foreground)
            && Color::equalsOrBothNull($this->background, $other->background)
            && Color::equalsOrBothNull($this->underlineColor, $other->underlineColor);
    }

    /**
     * Shared SGR parameter application: the canonical home for walking a
     * CSI SGR parameter list (including colon subparameters) onto a pen.
     * Consumers that carried their own copies fold onto this method; the
     * renderer path keeps its deliberately divergent pen-tuple walk,
     * pinned by candy-vcr's parity suite.
     *
     * The optional $malformed policy governs TOP-LEVEL malformed slots
     * only ({@see MalformedPolicy}); the default keeps vterm's historical
     * repaint-the-pen behavior byte-identical for existing consumers.
     *
     * The optional $underlineColorSurface governs the whole-group 4:N
     * underline-colour surface ({@see consumeUnderlineColour()}): the
     * DEFAULT reproduces the historical per-subparam walk — two slots
     * consumed, no colour stored, tail slots ride on as independent SGRs
     * — byte-for-byte, so every existing consumer's pens are untouched.
     * Opt in only where the consolidated underline-colour pen is wanted.
     *
     * The optional $indexedPalette resolves `38;5;N` / `48;5;N` (and the
     * colon forms) THROUGH a consumer-supplied {@see Palette} instead of
     * vterm's own indexed mapping: a populated slot paints its RGB as a
     * truecolour Color, a missing slot falls back to Color::indexed256
     * (the table overrides where it speaks, never erases a paint). The
     * DEFAULT null keeps the indexed256 path byte-identical for every
     * existing consumer; malformed index slots still ignore the whole
     * form regardless of the table.
     *
     * @param list<int> $params
     * @param list<bool>|null $subparams
     */
    public static function applyParams(
        array $params,
        ?self $current = null,
        ?array $subparams = null,
        MalformedPolicy $malformed = MalformedPolicy::RepaintDefaults,
        bool $underlineColorSurface = false,
        ?Palette $indexedPalette = null,
    ): self {
        $sgr = $current ?? self::empty();
        if (empty($params)) {
            $params = [0];
        }

        $i = 0;
        $n = count($params);
        while ($i < $n) {
            $p = $params[$i];
            if ($p === -1) {
                if ($malformed === MalformedPolicy::KeepPrevious) {
                    // Malformed top-level slot under keep-previous policy:
                    // consume the slot, ride the pen unchanged. An empty slot
                    // INSIDE a colon group never reaches here — the group
                    // decoders own that shape (extendedColon/underlineStyle).
                    $i++;
                    continue;
                }
                // Repaint-defaults (vterm's long-standing default, pinned):
                // the empty slot resolves to SGR 0 and resets the pen.
                $p = 0;
            }
            [$sgr, $i] = self::step($p, $i, $params, $sgr, $subparams, $underlineColorSurface, $indexedPalette);
        }
        return $sgr;
    }

    /**
     * @param list<int> $params
     * @param list<bool>|null $subparams
     * @return array{0: Sgr, 1: int}
     */
    private static function step(
        int $p,
        int $i,
        array $params,
        Sgr $sgr,
        ?array $subparams,
        bool $underlineColorSurface,
        ?Palette $indexedPalette = null,
    ): array {
        return match (true) {
            $p === 0 => [Sgr::empty(), $i + 1],
            $p === 1 => [$sgr->withBold(true), $i + 1],
            $p === 2 => [$sgr->withDim(true), $i + 1],
            $p === 3 => [$sgr->withItalic(true), $i + 1],
            $p === 4 => self::underlineStyle($i, $params, $sgr, $subparams, $underlineColorSurface),
            $p === 5, $p === 6 => [$sgr->withBlink(true), $i + 1], // slow + rapid both fold to blink
            $p === 7 => [$sgr->withReverse(true), $i + 1],
            $p === 8 => [$sgr->withHidden(true), $i + 1],
            $p === 9 => [$sgr->withStrikethrough(true), $i + 1],
            $p === 22 => [$sgr->withBold(false)->withDim(false), $i + 1],
            $p === 23 => [$sgr->withItalic(false), $i + 1],
            $p === 24 => [$sgr->withUnderline(false)->withUnderlineStyle(UnderlineStyle::None), $i + 1],
            $p === 25 => [$sgr->withBlink(false), $i + 1],
            $p === 27 => [$sgr->withReverse(false), $i + 1],
            $p === 28 => [$sgr->withHidden(false), $i + 1],
            $p === 29 => [$sgr->withStrikethrough(false), $i + 1],

            $p >= 30 && $p <= 37 => [$sgr->withForeground(Color::indexed16($p - 30)), $i + 1],
            $p === 38 => self::extended($i, $params, $sgr, $subparams, fg: true, indexedPalette: $indexedPalette),
            $p === 39 => [$sgr->withForeground(Color::default()), $i + 1],

            $p >= 40 && $p <= 47 => [$sgr->withBackground(Color::indexed16($p - 40)), $i + 1],
            $p === 48 => self::extended($i, $params, $sgr, $subparams, fg: false, indexedPalette: $indexedPalette),
            $p === 49 => [$sgr->withBackground(Color::default()), $i + 1],

            $p >= 90 && $p <= 97 => [$sgr->withForeground(Color::indexed16($p - 90 + 8)), $i + 1],
            $p >= 100 && $p <= 107 => [$sgr->withBackground(Color::indexed16($p - 100 + 8)), $i + 1],

            // SGR 58/59 — underline colour (ECMA-48 8.4.43 set / 8.4.44 reset,
            // xterm ctlseqs). The extended triplet MUST be consumed either
            // way: without an arm here, `58;5;33` fell through to the default
            // case as three independent SGRs and repainted the foreground
            // green (33 - 30). Slot consumption is unchanged and guarded
            // identically in
            // {@see \SugarCraft\Vterm\Parser\CsiHandlerImpl::sgrExtendedDiscard()}.
            // Under the opt-in surface 58 additionally STORES the resolved
            // colour on the pen (Sgr::$underlineColor) — pen data only: no
            // Cell or renderer path serializes it — and 59 resets it; an
            // unresolved (malformed) 58 form leaves it as-is, matching
            // xterm's ignore-the-whole-form rule. The DEFAULT arm is the
            // historical consume-only shape: the pen never gains an
            // underline colour, so default consumers' bytes are untouched.
            $p === 58 => $underlineColorSurface
                ? [
                    self::captureUnderlineColour($i, $params, $sgr, $subparams),
                    self::extendedLength($i, $params, $subparams),
                ]
                : [$sgr, self::extendedLength($i, $params, $subparams)],
            $p === 59 => $underlineColorSurface
                ? [$sgr->withUnderlineColor(null), $i + 1]
                : [$sgr, $i + 1],

            default => [$sgr, $i + 1],
        };
    }

    /**
     * Handle CSI 4 (underline) with optional sub-parameter N in 4:N.
     *
     * With parser flags, `CSI 4 ; 3 m` is TWO independent SGRs (underline +
     * italic); only the COLON form `4:3` is one curly-underline parameter —
     * the flattened param list alone cannot tell them apart, the
     * continuation flags can. Without flags (direct call) every following
     * parameter is an INDEPENDENT SGR — the unambiguous xterm semicolon
     * reading; a colon style needs explicit subparams.
     *
     * Under the opt-in $underlineColorSurface the colon form additionally
     * consumes the WHOLE group and stores its colour tail
     * ({@see consumeUnderlineColour()}); the default reproduces the
     * historical per-subparam walk for untouched callers.
     *
     * @param list<int> $params
     * @param list<bool>|null $subparams
     * @return array{0: Sgr, 1: int}
     */
    private static function underlineStyle(
        int $i,
        array $params,
        Sgr $sgr,
        ?array $subparams,
        bool $underlineColorSurface,
    ): array {
        if (!isset($params[$i + 1]) || $params[$i + 1] === -1) {
            // Plain 4 (no subparam) → single underline.
            return [$sgr->withUnderlineStyle(UnderlineStyle::Single), $i + 1];
        }
        $colon = $subparams !== null && ($subparams[$i] ?? false);
        if (!$colon) {
            // `4;N` — semicolon form: N is an INDEPENDENT SGR, not a style.
            return [$sgr->withUnderlineStyle(UnderlineStyle::Single), $i + 1];
        }
        if ($underlineColorSurface) {
            return self::consumeUnderlineColour($i, $params, $sgr, $subparams);
        }
        // Historical per-subparam colon walk (the default surface): ONE
        // subparam, two slots total. `4:1` becomes a single underline HERE
        // — if the subparam were not consumed, the `1` would replay as
        // bold on the next step. Tail slots ride on as independent SGRs.
        $sub = $params[$i + 1] ?? -1;
        if ($sub === 1) {
            return [$sgr->withUnderlineStyle(UnderlineStyle::Single), $i + 2];
        }
        // Subparam 0 means "no underline".
        if ($sub === 0) {
            return [$sgr->withUnderlineStyle(UnderlineStyle::None), $i + 2];
        }
        if ($sub === 2) {
            return [$sgr->withUnderlineStyle(UnderlineStyle::Double), $i + 2];
        }
        if ($sub === 3) {
            return [$sgr->withUnderlineStyle(UnderlineStyle::Curly), $i + 2];
        }
        if ($sub === 4) {
            return [$sgr->withUnderlineStyle(UnderlineStyle::Dotted), $i + 2];
        }
        if ($sub === 5) {
            return [$sgr->withUnderlineStyle(UnderlineStyle::Dashed), $i + 2];
        }
        // Unknown subparameter — treat as single underline.
        return [$sgr->withUnderlineStyle(UnderlineStyle::Single), $i + 2];
    }

    /**
     * Opt-in SGR 4:N underline form: consume the WHOLE colon group —
     * ECMA-48 lets a colour tail ride after the style slot (`4:1:5:33`,
     * `4:2:0:2:R:G:B`) — instead of the historical two slots, so tail
     * slots never leak back as independent SGRs (a trailing `0` used to
     * repaint a stray full reset). Two-slot groups (`4:0`..`4:5`,
     * unknown 4:X) end at i+1 here too, so their pen and consumption
     * match the default walk exactly — including `4:1` staying a single
     * underline: the subparam is consumed here or the `1` would replay
     * as bold. The pinned vterm tail grammar
     * ({@see underlineColonColour()}) resolves the colour when the tail
     * carries one; the whole group is consumed either way.
     *
     * @param list<int> $params
     * @param list<bool> $subparams non-null by contract: every call site
     *                               arrives through the $colon guard, which
     *                               requires the continuation flags to exist.
     * @return array{0: Sgr, 1: int}
     */
    private static function consumeUnderlineColour(int $i, array $params, Sgr $sgr, array $subparams): array
    {
        $end = self::colonGroupEnd($i, $params, $subparams);
        $group = array_slice($params, $i, $end - $i + 1);
        $sgr = $sgr->withUnderlineStyle(match ($group[1] ?? -1) {
            0 => UnderlineStyle::None,
            2 => UnderlineStyle::Double,
            3 => UnderlineStyle::Curly,
            4 => UnderlineStyle::Dotted,
            5 => UnderlineStyle::Dashed,
            default => UnderlineStyle::Single,
        });
        $colour = self::underlineColonColour($group);
        if ($colour !== null) {
            $sgr = $sgr->withUnderlineColor($colour);
        }
        return [$sgr, $end + 1];
    }

    /**
     * Colour-tail grammar this pen ships for `4:style:TAIL` groups —
     * deliberately vterm-defined rather than an ECMA-48/xterm exactness
     * chase, so it is pinned by shape: a 1-slot tail is an indexed colour
     * candidate, `[5, N]` selects indexed, `[2, R, G, B]` and
     * `[2, CS, R, G, B]` direct RGB; every other shape (including a
     * colour-space-led `[CS, 2, R, G, B]`) paints style only and stores no
     * colour. Either way the whole group is consumed — no tail slots leak.
     * Reached only via {@see consumeUnderlineColour()}; the default route
     * never consults it.
     *
     * @param list<int> $group
     */
    private static function underlineColonColour(array $group): ?Color
    {
        $tail = array_slice($group, 2);
        return match (true) {
            count($tail) === 1 => self::indexedColour($tail[0]),
            count($tail) === 2 && $tail[0] === 5 => self::indexedColour($tail[1]),
            count($tail) === 4 && $tail[0] === 2 => self::tripletColour($tail, 1),
            count($tail) === 5 && $tail[0] === 2 => self::tripletColour($tail, 2),
            default => null,
        };
    }

    /**
     * Store a resolved 58 colour on the pen (SGR 58 arm); malformed shapes
     * leave the pen untouched, exactly as xterm ignores the whole form.
     * Reached only under the opted-in $underlineColorSurface 58 arm; the
     * default 58 arm consumes the group without touching the pen.
     *
     * @param list<int> $params
     * @param list<bool>|null $subparams
     */
    private static function captureUnderlineColour(int $i, array $params, Sgr $sgr, ?array $subparams): Sgr
    {
        $colour = self::colourAt($i, $params, $subparams);
        return $colour === null ? $sgr : $sgr->withUnderlineColor($colour);
    }

    /**
     * Resolve the extended-colour specification starting at marker slot $i,
     * WITHOUT touching the pen or deciding lengths: colon groups follow the
     * SAME offset rule as {@see extendedColon()}, semicolon forms the SAME
     * rule as {@see extended()}, malformed shapes give null. Mirrored
     * deliberately instead of refactoring those walks — the 38/48 paths are
     * golden-pinned byte-for-byte; the parity of this decoder with them is
     * pinned by {@see \SugarCraft\Vterm\Tests\SgrUnderlineColourTest}.
     *
     * @param list<int> $params
     * @param list<bool>|null $subparams
     */
    private static function colourAt(int $i, array $params, ?array $subparams): ?Color
    {
        if ($subparams !== null && ($subparams[$i] ?? false) === true) {
            $end = self::colonGroupEnd($i, $params, $subparams);
            $group = array_slice($params, $i, $end - $i + 1);
            return match (true) {
                ($group[1] ?? -1) === 5 => self::indexedColour($group[2] ?? -1),
                ($group[1] ?? -1) === 2 && count($group) >= 5
                    => self::tripletColour($group, count($group) === 5 ? 2 : 3),
                default => null,
            };
        }
        return match ($params[$i + 1] ?? -1) {
            5 => self::indexedColour($params[$i + 2] ?? -1),
            2 => self::tripletColour($params, $i + 2),
            default => null,
        };
    }

    private static function indexedColour(int $value): ?Color
    {
        $b = self::colourByte($value);
        return $b === null ? null : Color::indexed256($b);
    }

    /**
     * Three consecutive colour bytes at $offset, or null when any is missing
     * or outside 0..255 (the caller then ignores the whole form).
     *
     * @param list<int> $slots
     */
    private static function tripletColour(array $slots, int $offset): ?Color
    {
        $r = self::colourByte($slots[$offset] ?? -1);
        $g = self::colourByte($slots[$offset + 1] ?? -1);
        $b = self::colourByte($slots[$offset + 2] ?? -1);
        return $r === null || $g === null || $b === null
            ? null
            : Color::truecolor($r, $g, $b);
    }

    /**
     * Parse 38;5;N / 48;5;N (256-color) or 38;2;R;G;B / 48;2;R;G;B (truecolor),
     * plus the ECMA-48 colon forms `38:5:N`, `38:2:R:G:B`, `38:2::R:G:B`
     * (colour space omitted) and `38:2:CS:R:G:B` (explicit colour space) —
     * see {@see extendedColon()}.
     *
     * @param list<int> $params
     * @param list<bool>|null $subparams
     * @return array{0: Sgr, 1: int}
     */
    private static function extended(int $i, array $params, Sgr $sgr, ?array $subparams, bool $fg, ?Palette $indexedPalette = null): array
    {
        if ($subparams !== null && ($subparams[$i] ?? false) === true) {
            return self::extendedColon($i, $params, $sgr, $subparams, $fg, $indexedPalette);
        }
        $n = count($params);
        $kind = $params[$i + 1] ?? -1;
        if ($kind === 5) {
            $idx = self::colourByte($params[$i + 2] ?? -1);
            if ($idx === null) {
                // Missing or out-of-range index: xterm ignores the whole form
                // (no -1→0 black resolve, no clamp-to-255 paint).
                return [$sgr, min($i + 3, $n)];
            }
            $color = $indexedPalette?->tryColor($idx) ?? Color::indexed256($idx);
            return [$fg ? $sgr->withForeground($color) : $sgr->withBackground($color), $i + 3];
        }
        if ($kind === 2) {
            $r = self::colourByte($params[$i + 2] ?? -1);
            $g = self::colourByte($params[$i + 3] ?? -1);
            $b = self::colourByte($params[$i + 4] ?? -1);
            if ($r === null || $g === null || $b === null) {
                // Incomplete or out-of-range triplet: ignore the form whole.
                return [$sgr, min($i + 5, $n)];
            }
            $color = Color::truecolor($r, $g, $b);
            return [$fg ? $sgr->withForeground($color) : $sgr->withBackground($color), $i + 5];
        }
        // Unknown sub-form — xterm ignores the whole extended specification:
        // consume the marker AND its invalid sub-form slot so a following
        // byte (e.g. `38;7`) cannot replay as an independent SGR (7 would
        // otherwise paint reverse).
        return [$sgr, min($i + 2, $n)];
    }

    /**
     * ECMA-48 colon form of an extended colour: the whole specification rides
     * in ONE parameter group (`38:2:16:255:0:0` flattens to six slots joined
     * by continuation flags). The semicolon form cannot be mistaken for it —
     * Parser::subparams() says which slots are continuations.
     *
     * Sub-parameter layout for kind 2 (direct colour): 5 group slots are
     * 38:2:R:G:B; 6 are 38:2:CS:R:G:B, where CS — omitted-empty or given —
     * selects the colour space and is accepted-then-ignored. Both references
     * agree on exactly this offset rule: xterm `get_subparam(base, 2 + n +
     * (have > 4))` (charproc.c:2142-2146, with parse_extended_colors' docblock
     * at charproc.c:2100-2119 quoting ISO-8613-3's colon-parameter grammar)
     * and tmux `if (n == 5) i = 2; else i = 3;`
     * (input.c:2358-2369, input_csi_dispatch_sgr_colon). Kind 5 is 38:5:N.
     *
     * @param list<int> $params
     * @param list<bool> $subparams
     * @return array{0: Sgr, 1: int}
     */
    private static function extendedColon(int $i, array $params, Sgr $sgr, array $subparams, bool $fg, ?Palette $indexedPalette = null): array
    {
        $end = self::colonGroupEnd($i, $params, $subparams);
        $group = array_slice($params, $i, $end - $i + 1);
        // A malformed group still consumes its slots — replaying them as
        // independent SGRs is how `38:2::255:0:0` used to end in a stray
        // reset (the trailing 0 re-parsed as SGR 0, wiping the pen).
        $next = $end + 1;
        $kind = $group[1] ?? -1;
        if ($kind === 5) {
            $idx = self::colourByte($group[2] ?? -1);
            if ($idx === null) {
                return [$sgr, $next]; // invalid index: group consumed, pen untouched
            }
            $color = $indexedPalette?->tryColor($idx) ?? Color::indexed256($idx);
            return [$fg ? $sgr->withForeground($color) : $sgr->withBackground($color), $next];
        }
        if ($kind === 2 && count($group) >= 5) {
            $o = count($group) === 5 ? 2 : 3;
            $r = self::colourByte($group[$o] ?? -1);
            $g = self::colourByte($group[$o + 1] ?? -1);
            $b = self::colourByte($group[$o + 2] ?? -1);
            if ($r === null || $g === null || $b === null) {
                return [$sgr, $next]; // invalid triplet: group consumed, pen untouched
            }
            $color = Color::truecolor($r, $g, $b);
            return [$fg ? $sgr->withForeground($color) : $sgr->withBackground($color), $next];
        }
        return [$sgr, $next];
    }

    /**
     * Last flat slot index of the colon group that starts at $i: while
     * subparams[j] is true, params[j + 1] continues params[j]'s parameter
     * ({@see \SugarCraft\AnsiParser\Parser\Parser::subparams()}).
     *
     * @param list<int> $params
     * @param list<bool> $subparams
     */
    private static function colonGroupEnd(int $i, array $params, array $subparams): int
    {
        $end = $i;
        $n = count($params);
        while ($end + 1 < $n && ($subparams[$end] ?? false) === true) {
            $end++;
        }
        return $end;
    }

    /**
     * How many slots an extended-colour form consumes starting at $i —
     * marker + kind (+ index for ;5, + triple for ;2), defaulting to just
     * the marker for unknown kinds; colon groups consume to their end.
     * Used by the parse-and-discard 58 arm.
     *
     * @param list<int> $params
     * @param list<bool>|null $subparams
     */
    private static function extendedLength(int $i, array $params, ?array $subparams): int
    {
        if ($subparams !== null && ($subparams[$i] ?? false) === true) {
            return self::colonGroupEnd($i, $params, $subparams) + 1;
        }
        return match ($params[$i + 1] ?? -1) {
            5 => $i + 3,
            2 => $i + 5,
            default => $i + 1,
        };
    }

    /**
     * An extended-colour byte slot (xterm `parse_extended_colors`): the
     * empty/missing sentinel (-1) and anything outside 0..255 are INVALID —
     * null, so the caller ignores the whole form instead of clamping a bad
     * byte into a painted colour.
     */
    private static function colourByte(int $value): ?int
    {
        if ($value < 0 || $value > 255) {
            return null;
        }

        return $value;
    }
}
