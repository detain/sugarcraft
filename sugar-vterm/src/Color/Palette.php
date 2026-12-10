<?php

declare(strict_types=1);

namespace SugarCraft\Vterm\Color;

/**
 * Consumer-owned indexed color table: an immutable map of palette index
 * (0..255) to an RGB value (0xRRGGBB), plus the resolution doors that turn
 * an index into a {@see Color}.
 *
 * WHY THE TABLE IS CONSUMER-OWNED. There is no single "the" xterm palette in
 * this fleet, and inventing one inside vterm would bake a preference into a
 * parser that four codebases already disagree about:
 *
 *  - sugar-vterm's own {@see \SugarCraft\Vterm\Theme::defaultPalette()} puts
 *    index 1 at 0x800000 (ECMA-48 maroon),
 *  - candy-codeshot's AnsiParser table puts index 1 at #cd0000 (the xterm
 *    "bright-looking" red),
 *  - sugar-style indexes 1 as maroon again but resolves through its own
 *    machinery.
 *
 * The SGR 58 docblock in {@see \SugarCraft\Vterm\Sgr\Sgr::step()} already
 * self-documents this disagreement. A pen that silently picked one table
 * would repaint another consumer's output; so a Palette is DATA the consumer
 * supplies, and this class only owns the storage, validation and resolution
 * SHAPE:
 *
 *  - {@see color()} is the strict door (throws on a miss) — the analogue of
 *    candy-codeshot's AnsiParser::xterm256ToHex(), which throws out of range;
 *  - {@see tryColor()} is the soft door (null on a miss) — the analogue of
 *    SgrStateHandler::paletteColour(), which makes `38;5;999` IGNORE the
 *    whole form instead of clamping to a neighbor (xterm's own behavior; the
 *    old clamp painted #eeeeee and was codeshot finding cs-23/-066).
 *
 * Clamp POLICY therefore lives with the caller, composed at the call site.
 * Two worked examples:
 *
 *   // -1→black, codeshot's historic top-level defaulting:
 *   $color = $palette->tryColor($index) ?? Color::truecolor(0, 0, 0);
 *
 *   // ignore-out-of-range (the strict xterm reading):
 *   $next = $palette->tryColor($index) ?? $currentPen;
 *
 * Deliberately ships NO built-in 256-entry table: the only table vterm
 * already owns is Theme's, reachable additively through
 * {@see \SugarCraft\Vterm\Theme::toPalette()} without freezing it here.
 */
final readonly class Palette
{
    /** Highest palette index a terminal spec addresses (xterm 256-color). */
    public const MAX_INDEX = 255;

    /**
     * @param array<int, int> $entries index (0..255) → RGB (0xRRGGBB)
     */
    private function __construct(
        private array $entries,
    ) {
    }

    /**
     * @param array<int, int> $entries index (0..255) → RGB (0xRRGGBB)
     */
    public static function new(array $entries = []): self
    {
        return new self(self::validated($entries, 'entries'));
    }

    /**
     * Immutable upsert: returns a palette with $rgb stored at $index.
     */
    public function withEntry(int $index, int $rgb): self
    {
        if ($index < 0 || $index > self::MAX_INDEX) {
            throw new \InvalidArgumentException(
                'entries key must be an index in [0,' . self::MAX_INDEX . ']: ' . var_export($index, true),
            );
        }
        return new self([$index => self::validatedRgB($rgb, $index)] + $this->entries);
    }

    /**
     * Immutable merge: delta entries win over existing ones.
     *
     * @param array<int, int> $delta
     */
    public function withEntries(array $delta): self
    {
        return new self(self::validated($delta, 'delta') + $this->entries);
    }

    /**
     * The raw index → RGB map (a copy; the palette itself never mutates).
     *
     * @return array<int, int> index (0..255) → RGB (0xRRGGBB)
     */
    public function entries(): array
    {
        return $this->entries;
    }

    /** Number of populated slots. */
    public function size(): int
    {
        return count($this->entries);
    }

    public function has(int $index): bool
    {
        return isset($this->entries[$index]);
    }

    /**
     * Raw RGB for an index, or null when the slot is unset OR out of range.
     * Null doubles as the "no clamp here" answer: caller decides the policy.
     */
    public function entry(int $index): ?int
    {
        if ($index < 0 || $index > self::MAX_INDEX) {
            return null;
        }
        return $this->entries[$index] ?? null;
    }

    /**
     * Strict resolution door: the index MUST address a populated slot.
     *
     * @throws \InvalidArgumentException on out-of-range or unset index
     */
    public function color(int $index): Color
    {
        if ($index < 0 || $index > self::MAX_INDEX) {
            throw new \InvalidArgumentException(
                'palette index out of range [0,' . self::MAX_INDEX . ']: ' . $index,
            );
        }
        if (!isset($this->entries[$index])) {
            throw new \InvalidArgumentException('palette slot is unset: ' . $index);
        }
        return self::toColor($this->entries[$index]);
    }

    /**
     * Soft resolution door: null means "no colour — ignore the whole form",
     * the xterm reading Sgr's extended() docblock already follows. Compose
     * any other policy (fallback-to-black, keep-previous) at the call site.
     */
    public function tryColor(int $index): ?Color
    {
        $rgb = $this->entry($index);
        return $rgb === null ? null : self::toColor($rgb);
    }

    private static function toColor(int $rgb): Color
    {
        return Color::truecolor(($rgb >> 16) & 0xFF, ($rgb >> 8) & 0xFF, $rgb & 0xFF);
    }

    /**
     * @param array<int, int> $entries
     * @return array<int, int>
     */
    private static function validated(array $entries, string $what): array
    {
        $clean = [];
        foreach ($entries as $index => $rgb) {
            if (!is_int($index) || $index < 0 || $index > self::MAX_INDEX) {
                throw new \InvalidArgumentException(
                    $what . ' key must be an index in [0,' . self::MAX_INDEX . ']: ' . var_export($index, true),
                );
            }
            $clean[$index] = self::validatedRgB($rgb, $index);
        }
        return $clean;
    }

    private static function validatedRgB(int $rgb, int $index): int
    {
        if ($rgb < 0 || $rgb > 0xFFFFFF) {
            throw new \InvalidArgumentException(
                'palette value must be an RGB int in [0,0xFFFFFF] at index ' . $index . ': ' . $rgb,
            );
        }
        return $rgb;
    }
}
