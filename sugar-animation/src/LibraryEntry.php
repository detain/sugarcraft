<?php

declare(strict_types=1);

namespace SugarCraft\Animation;

/**
 * One catalogued `.ansi` artwork in an {@see ArtLibrary}: the design slug,
 * the file it was read from, and the four axes the file name encodes
 * (`-skinny`, `-anim`, the depth tag, the `WxH` box).
 *
 * This object replaces the raw array shape `entries()` used to hand out —
 * `array{slug:string,path:string,depth:string,animated:bool,skinny:bool,width:int,height:int}`
 * (sugar-animation-049). The shape was load-bearing in a way nothing said:
 * `pickFitting()` reads the dimensions straight off it, so a typo in a key
 * was a silent `null` rather than a compile-visible miss, and no name
 * documented which of the six fields the depth cascade keys on.
 *
 * Read-only by construction — the catalog is a directory listing, and a
 * variant's dimensions are properties of its file name, so there is nothing
 * to wither. S-X06's `mutate()` rule binds carriers that expose `with*()`
 * setters (dated 2026-12-21): this carrier ships none, so the seven
 * positional inputs stay hand-carried and an omitted field is an
 * `ArgumentCountError` at the mint rather than drift.
 *
 * Mirrors nothing upstream — original SugarCraft work (2026-12-21).
 */
final class LibraryEntry
{
    private function __construct(
        public readonly string $slug,
        public readonly string $path,
        public readonly string $depth,
        public readonly bool $animated,
        public readonly bool $skinny,
        public readonly int $width,
        public readonly int $height,
    ) {
    }

    /**
     * @internal {@see ArtLibrary::fromDir()} owns the production mint — the
     *           fields are read off a file name by its pattern, and a hand
     *           built entry would be free to disagree with the file it
     *           names. Public so tests can pin the fit door in isolation.
     */
    public static function new(string $slug, string $path, string $depth, bool $animated, bool $skinny, int $width, int $height): self
    {
        return new self($slug, $path, $depth, $animated, $skinny, $width, $height);
    }

    /**
     * Does this variant paint inside a `$maxW` x `$maxH` box?
     *
     * Inclusive on both axes — a variant exactly the size of the box fits —
     * which is the door {@see ArtLibrary::pickFitting()} walks the cascade
     * through, and the reason the answer needs no parse: the numbers are the
     * file name's own `WxH` leg.
     */
    public function fits(int $maxW, int $maxH): bool
    {
        return $this->width <= $maxW && $this->height <= $maxH;
    }
}
