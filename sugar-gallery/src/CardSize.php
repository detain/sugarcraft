<?php

declare(strict_types=1);

namespace SugarCraft\Gallery;

use InvalidArgumentException;

/**
 * One size vocabulary for a poster card: width, poster rows and the two
 * gutters, clamped ONCE at ingress with the same floors the loose-int seams
 * always applied (width ≥ 4, height ≥ 1, spacings ≥ 0). Accepted additively
 * wherever the library took those ints — {@see PosterGrid::new()},
 * {@see PosterGrid::withCardSize()}, {@see Rail::render()}, {@see Rail::perRow()},
 * {@see Rail::frameHeight()}, {@see PosterCard::render()} — and the int
 * signatures stay byte-identical.
 */
final readonly class CardSize
{
    private function __construct(
        private int $width,
        private int $height,
        private int $hSpacing,
        private int $vSpacing,
    ) {
    }

    public static function new(int $width, int $height, int $hSpacing = 2, int $vSpacing = 1): self
    {
        return new self(max(4, $width), max(1, $height), max(0, $hSpacing), max(0, $vSpacing));
    }

    /**
     * Normalise an `int|CardSize` seam: a CardSize passes through untouched
     * (its own gutters win), an int width needs its poster height.
     *
     * @throws \ArgumentCountError when an int width arrives without a height
     */
    public static function from(int|self $width, ?int $height = null, ?int $hSpacing = null, ?int $vSpacing = null): self
    {
        if ($width instanceof self) {
            return $width;
        }
        if ($height === null) {
            throw new \ArgumentCountError('CardSize: an int card width needs a poster height.');
        }

        return self::new($width, $height, $hSpacing ?? 2, $vSpacing ?? 1);
    }

    /** Card width in cells (clamped ≥ 4). */
    public function width(): int
    {
        return $this->width;
    }

    /** Poster rows per card (clamped ≥ 1). */
    public function height(): int
    {
        return $this->height;
    }

    /** Horizontal gutter (clamped ≥ 0). */
    public function hSpacing(): int
    {
        return $this->hSpacing;
    }

    /** Vertical gutter (clamped ≥ 0). */
    public function vSpacing(): int
    {
        return $this->vSpacing;
    }

    public function withWidth(int $width): self
    {
        return $this->carrying(['width' => $width]);
    }

    public function withHeight(int $height): self
    {
        return $this->carrying(['height' => $height]);
    }

    public function withHSpacing(int $hSpacing): self
    {
        return $this->carrying(['hSpacing' => $hSpacing]);
    }

    public function withVSpacing(int $vSpacing): self
    {
        return $this->carrying(['vSpacing' => $vSpacing]);
    }

    /**
     * The ONE carrier path every with*-mutator flows through: snapshot the
     * whole current state, apply named overrides, rebuild through
     * {@see self::new()} so the clamps stay the single ingress they always
     * were — byte-identical answers to the hand-spelled bodies they replace.
     * A `readonly class` forbids writing to a clone, so state re-enters only
     * through the constructor; routing it through one choke point means a
     * field can never be silently dropped the way four hand-rolled positional
     * reconstructions could (the snapshot rides {@see get_object_vars()}, so a
     * field added to the constructor flows through automatically and a typo in
     * an override name fails loud). Mirrors PosterCard::carrying().
     *
     * @param array<string, int> $overrides constructor parameter name => new value
     *
     * @throws InvalidArgumentException when an override names no constructor field
     */
    private function carrying(array $overrides): self
    {
        foreach (array_keys($overrides) as $name) {
            if (!property_exists($this, (string) $name)) {
                throw new InvalidArgumentException(sprintf(
                    'CardSize::carrying(): "%s" is not a constructor field of %s.',
                    (string) $name,
                    self::class,
                ));
            }
        }

        return self::new(...array_merge(get_object_vars($this), $overrides));
    }
}
