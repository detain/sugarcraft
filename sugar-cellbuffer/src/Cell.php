<?php

declare(strict_types=1);

namespace SugarCraft\CellBuffer;

use SugarCraft\Core\Util\Width;

/**
 * A single terminal cell — the atom of buffer rendering.
 *
 * A cell holds: a displayed rune (or grapheme cluster), an optional
 * inline {@see Style}, an optional OSC 8 {@see Hyperlink}, and a
 * display-cell width (1 for normal, 2 for wide chars like CJK/emoji).
 *
 * RUNE-VS-WIDTH CONTRACT (total, sugar-cellbuffer-003): the declared
 * width must equal what the rune measures — width 0 is the empty-rune
 * continuation, and every width >= 1 cell carries a rune whose
 * Width::of() equals the declared width. The width > 2 run-length band
 * has measured this way since STEP-01 (the SPAN LAW); 0/1/2 now
 * measure under the same law instead of riding historic leniency.
 *
 * When width is 2 or more the following width-1 columns in the buffer
 * MUST each be an empty "continuation" cell (rune '', width 0).
 * Buffer's mutating API ({@see Buffer::withCellAt()}, fill(),
 * withRegion()) creates and sweeps those partners automatically;
 * grids supplied through Buffer::fromGrid() remain the caller's
 * responsibility.
 *
 * CONTROL-BYTE CONTRACT (security-relevant): a Cell rune is stored and
 * emitted VERBATIM — {@see Buffer::toAnsi()} and the diff encoder write
 * $rune straight to the terminal wire with no escaping. Unlike
 * {@see Hyperlink}, which rejects C0/DEL at construction, Cell does NOT
 * validate its rune: a rune is expected to be a single DISPLAY grapheme,
 * and a raw C0 control (\x00-\x1f) or DEL (\x7f) written as a rune would
 * be injected verbatim into the output stream. THE CALLER is responsible
 * for stripping/replacing control bytes before building cells from
 * untrusted text — escape sequences belong to the parser, never a cell.
 * A hard reject was evaluated and deferred: multiple foundation
 * consumers (sugar-table run-length border fills, sugar-charts label
 * compositors) legitimately splat
 * pre-rendered strings char-by-char into runes and rely on the
 * pass-through behaviour, so validation has to live at those call sites.
 * The rune-vs-width contract binds the PAIRING, not the bytes: control
 * bytes riding a measuring base (e.g. "\x1b[0mA" at width 1) still pass
 * through verbatim, while a rune that measures zero columns (a lone C0
 * or DEL byte) can no longer satisfy any legal width.
 *
 * Cell is a readonly value object: derive copies through the withers —
 * {@see self::withRune()}, {@see self::withStyle()}, {@see self::withLink()}
 * and {@see self::withWidth()} — each returning a new instance that keeps
 * every untouched field, with the constructor's rune-vs-width validation
 * re-firing exactly as a direct `new` would.
 *
 * Mirrors charmbracelet/x/cellbuf.Cell — one grid position carrying
 * runes, style, link and display width.
 *
 * @readonly
 */
final class Cell implements \JsonSerializable
{
    /**
     * @param string      $rune   Displayed grapheme(s) — empty string for continuation cells.
     *                            Stored verbatim and emitted unescaped; the caller must strip
     *                            C0/DEL control bytes from untrusted text (see class docblock).
     * @param Style|null $style  Per-cell style or null for defaults
     * @param Hyperlink|null $link OSC 8 hyperlink or null
     * @param int         $width  Columns the rune occupies (0 continuation,
     *                            1 normal, 2 wide). The contract is TOTAL:
     *                            width 0 requires the empty rune, width >= 1
     *                            requires Width::of(rune) === $width. Widths
     *                            above 2 are run-length spans and keep the
     *                            measure-exact SPAN LAW wording (sugar-table
     *                            border fills store the full-width run as the
     *                            lead's rune). A short rune behind a large
     *                            declared width under-paints every frame it
     *                            touches — such pairings are refused.
     *
     * @throws \InvalidArgumentException when $width is negative, when a
     *         width-0 continuation carries a rune, when a width >= 1 cell
     *         carries the empty rune, or when the rune measures a different
     *         number of display columns than the declared width — every leg
     *         names itself, and the width > 2 span leg keeps the SPAN LAW
     *         wording.
     */
    public function __construct(
        /**
         * @deprecated the accessors are the canonical read surface (AGENTS.md
         * bare-accessor house law); these stay published readonly for
         * byte-compat with existing consumers. Use {@see self::rune()}.
         */
        public readonly string $rune,
        /** @deprecated use {@see self::style()} — canonical read surface. */
        public readonly ?Style $style,
        /** @deprecated use {@see self::link()} — canonical read surface. */
        public readonly ?Hyperlink $link,
        /** @deprecated use {@see self::width()} — canonical read surface. */
        public readonly int $width,
    ) {
        // Negative widths desync every column computation (toAnsi, diff,
        // encoder cursor), and ANY rune-vs-width desync mispaints every
        // frame the cell touches — so the pairing contract is TOTAL
        // (sugar-cellbuffer-003): refused at the type, once, where it is
        // created. The width > 2 run-length band (sugar-table border
        // fills) keeps its measure-exact SPAN LAW wording unchanged.
        self::assertRuneWidthContract($rune, $width);
    }

    /**
     * The total rune-vs-width contract, shared by the constructor and
     * {@see self::__unserialize()} so the wire door enforces exactly the
     * shape the open door does (sugar-cellbuffer-003).
     *
     * Legs, each with its own named refusal: a negative width; a width-0
     * continuation carrying content; a width >= 1 cell whose rune measures
     * zero columns (the empty string, or a lone C0/DEL byte); a rune
     * measuring fewer columns than declared (narrow); a rune measuring
     * more (wide); and the width > 2 band, which keeps the SPAN LAW
     * wording frozen by STEP-01 verbatim.
     *
     * @param bool $wireDoor keeps the historic short span refusal (no
     *                       ", got N" tail) on the deserialization hook;
     *                       every other leg is worded identically on both
     *                       doors.
     */
    private static function assertRuneWidthContract(string $rune, int $width, bool $wireDoor = false): void
    {
        if ($width < 0) {
            throw new \InvalidArgumentException("Cell width must not be negative: {$width}");
        }

        if ($width === 0) {
            if ($rune !== '') {
                throw new \InvalidArgumentException(
                    "Cell continuation (width 0) must carry the empty rune, got a rune " . Width::of($rune) . ' display columns wide'
                );
            }

            return;
        }

        $measured = Width::of($rune);
        if ($measured === $width) {
            return;
        }

        if ($width > 2) {
            throw new \InvalidArgumentException(
                "Cell run-length span of width {$width} requires a rune exactly {$width} display columns wide"
                . ($wireDoor ? '' : ", got {$measured}")
            );
        }

        if ($measured === 0) {
            throw new \InvalidArgumentException(
                "Cell of width {$width} must carry a rune: the empty string is legal only in width-0 continuations"
            );
        }

        if ($measured < $width) {
            throw new \InvalidArgumentException(
                "Cell of width {$width} cannot hold a rune only {$measured} display columns wide (a width-{$width} cell needs a rune that occupies exactly {$width} columns)"
            );
        }

        throw new \InvalidArgumentException(
            "Cell of width {$width} cannot hold a rune {$measured} display columns wide (a width-{$width} cell needs a rune that occupies exactly {$width} columns)"
        );
    }

    /**
     * Shared blank-cell instance. The VO is deeply immutable (readonly
     * scalar + readonly value-object fields), value-equality is the only
     * equality the fleet uses (diff/encode go through valuesEqual/equals,
     * no === identity leaks — grepped at CB-35), so one instance for all
     * blanks is safe and collapses the erase/padding allocation churn
     * (Buffer copy padding, placeWithPair rewrites, applyDiff clears).
     */
    private static ?self $blank = null;

    /** Shared width-0 continuation instance (same immutability law). */
    private static ?self $continuation = null;

    /**
     * Default factory — blank cell (shared instance, see property docblock).
     */
    public static function new(
        string $rune = ' ',
        ?Style $style = null,
        ?Hyperlink $link = null,
        int $width = 1,
    ): self {
        if ($rune === ' ' && $style === null && $link === null && $width === 1) {
            return self::$blank ??= new self(' ', null, null, 1);
        }

        return new self($rune, $style, $link, $width);
    }

    /**
     * Factory: a blank continuation cell for wide-char neighbours.
     * Continuation cells have empty rune and zero width. Shared instance.
     */
    public static function continuation(): self
    {
        return self::$continuation ??= new self('', null, null, 0);
    }

    /**
     * Factory: the padding identity — one space, default style, no link,
     * width 1. Named preset so erase paths read as intent (Cell::blank())
     * rather than as an argumentless default. Same shared instance as the
     * default {@see self::new()}.
     */
    public static function blank(): self
    {
        return self::$blank ??= new self(' ', null, null, 1);
    }

    /**
     * Copy carrying a different rune; style, link and width are kept.
     *
     * Construction-time validation runs exactly once, in the constructor —
     * a rune that cannot legally ride this cell's width (the span law) is
     * refused here the same way `new` would refuse it.
     */
    public function withRune(string $rune): self
    {
        return new self(
            rune: $rune,
            style: $this->style,
            link: $this->link,
            width: $this->width,
        );
    }

    /** Copy carrying a different style (null clears it); the rest is kept. */
    public function withStyle(?Style $style): self
    {
        return new self(
            rune: $this->rune,
            style: $style,
            link: $this->link,
            width: $this->width,
        );
    }

    /** Copy carrying a different hyperlink anchor (null clears it). */
    public function withLink(?Hyperlink $link): self
    {
        return new self(
            rune: $this->rune,
            style: $this->style,
            link: $link,
            width: $this->width,
        );
    }

    /**
     * Copy declaring a different display width.
     *
     * The span law re-fires through the constructor: resizing a width-1 'a'
     * cell to 2 is refused unless the rune actually occupies the new span —
     * a derivation can never smuggle an under-painted pairing past the law
     * CB-15 froze.
     */
    public function withWidth(int $width): self
    {
        return new self(
            rune: $this->rune,
            style: $this->style,
            link: $this->link,
            width: $width,
        );
    }

    /**
     * Displayed grapheme(s), returned verbatim.
     *
     * The value is emitted unescaped by {@see Buffer::toAnsi()} / the diff
     * encoder, so callers rendering untrusted text must have stripped
     * C0/DEL control bytes before the cell was built (see class docblock).
     */
    public function rune(): string { return $this->rune; }

    /** Per-cell style (or null for default rendering). */
    public function style(): ?Style { return $this->style; }

    /** OSC 8 hyperlink anchor, or null. */
    public function link(): ?Hyperlink { return $this->link; }

    /**
     * Display width in terminal cells.
     *
     * @return int 0 (continuation), 1 (normal), 2 (wide/CJK/emoji), or a
     *              larger column count for run-length spans — every band
     *              carries a rune measuring exactly that many columns (the
     *              total rune-vs-width contract enforced by the
     *              constructor; 0 or above).
     */
    public function width(): int { return $this->width; }

    /**
     * Structural equality: two cells are equal iff their rendered
     * representation (rune, style, link, width) is identical.
     *
     * Used by Buffer::diff() for the diff hot-path .
     */
    public function equals(Cell $other): bool
    {
        return $this->rune() === $other->rune()
            && Style::valuesEqual($this->style(), $other->style())
            && Hyperlink::valuesEqual($this->link(), $other->link())
            && $this->width() === $other->width();
    }

    /**
     * Null-safe value equality: two optional cells are the same render
     * state iff both are null, or both are non-null and value-equal.
     *
     * Mirrors the {@see self::equals()} vs Style::valuesEqual pair shape so
     * `?Cell` compare sites can express the both-null leg without a null
     * dance at every call.
     */
    public static function valuesEqual(?self $a, ?self $b): bool
    {
        // Identity short-circuit (same MM05 law as Style::valuesEqual): the
        // shared blank and continuation singletons ride the diff hot path
        // neighbour-to-neighbour, so the field walk re-compares an object
        // already proven equal to itself. Sound because Cell is immutable
        // and equals() is reflexive; null === null rides the same leg.
        if ($a === $b) {
            return true;
        }

        return $a === null ? $b === null : ($b !== null && $a->equals($b));
    }

    /**
     * Serialization hook for caching/IPC use cases.
     *
     * @return array{rune: string, style: ?array, link: ?array, width: int}
     */
    public function __serialize(): array
    {
        return [
            'rune' => $this->rune,
            'style' => $this->style?->__serialize(),
            'link' => $this->link?->__serialize(),
            'width' => $this->width,
        ];
    }

    /**
     * Unserialization hook for caching/IPC use cases.
     *
     * @param array{rune: string, style: ?array, link: ?array, width: int} $data
     */
    public function __unserialize(array $data): void
    {
        $rune = self::requireKey($data, 'rune', 'Cell');
        $style = self::requireKey($data, 'style', 'Cell');
        $link = self::requireKey($data, 'link', 'Cell');
        $width = (int) self::requireKey($data, 'width', 'Cell');
        // The rune-vs-width contract is a constructor invariant, so it is
        // re-applied here: a forged payload cannot mint a desyncing cell.
        // The wire door keeps the historic SHORT span refusal (no ", got N"
        // tail) so its message stays byte-identical to the pre-STEP-104 one.
        self::assertRuneWidthContract((string) $rune, $width, wireDoor: true);

        $this->rune = $rune;
        if ($style !== null && !is_array($style)) {
            throw new \InvalidArgumentException('Cell style payload must be an array or null');
        }
        if ($link !== null && !is_array($link)) {
            throw new \InvalidArgumentException('Cell link payload must be an array or null');
        }
        $this->style = $style !== null ? new Style(
            self::requireKey($style, 'fg', 'Style'),
            self::requireKey($style, 'bg', 'Style'),
            self::requireKey($style, 'attrs', 'Style'),
            $style['fgSlot'] ?? null,
            $style['bgSlot'] ?? null,
            $style['ul'] ?? null,
            $style['ulSlot'] ?? null,
        ) : null;
        $this->link = $link !== null ? new Hyperlink(
            self::requireKey($link, 'url', 'Hyperlink'),
            self::requireKey($link, 'id', 'Hyperlink'),
        ) : null;
        $this->width = $width;
    }

    /**
     * Shape guard shared by the family's __unserialize hooks — a missing
     * key is a named refusal, not an undefined-key warning or a TypeError
     * from null into a readonly property.
     *
     * @param array<array-key, mixed> $data
     *
     * @throws \InvalidArgumentException naming the payload and the key
     */
    private static function requireKey(array $data, string $key, string $payload): mixed
    {
        if (!array_key_exists($key, $data)) {
            throw new \InvalidArgumentException("{$payload} payload missing key '{$key}'");
        }

        return $data[$key];
    }

    /**
     * JSON serialization support.
     *
     * @return array{rune: string, style: ?array, link: ?array, width: int}
     */
    public function jsonSerialize(): array
    {
        return $this->__serialize();
    }
}
