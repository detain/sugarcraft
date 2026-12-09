<?php

declare(strict_types=1);

namespace SugarCraft\Vterm\Handler;

use SugarCraft\Vterm\Color\Palette;
use SugarCraft\Vterm\Sgr\MalformedPolicy;
use SugarCraft\Vterm\Sgr\Sgr;

/**
 * Thin delegate over {@see Sgr::applyParams()} — the canonical SGR walk
 * now lives on the pen value object so every consumer shares one
 * application table. The class stays for the two ScreenHandler call-sites
 * and for handler-shape symmetry with the rest of this namespace.
 */
final class SgrHandler
{
    /**
     * @param list<int> $params
     * @param list<bool>|null $subparams
     *
     * The trailing $underlineColorSurface is the opt-in for the
     * whole-group 4:N underline-colour surface (documented at
     * {@see Sgr::applyParams()}); the default reproduces the historical
     * per-subparam walk byte-for-byte. $indexedPalette is the opt-in
     * consumer palette for 38;5;/48;5; resolution — same contract as
     * the applyParams door, default null byte-identical.
     */
    public function apply(array $params, Sgr $current, ?array $subparams = null, MalformedPolicy $malformed = MalformedPolicy::RepaintDefaults, bool $underlineColorSurface = false, ?Palette $indexedPalette = null): Sgr
    {
        return Sgr::applyParams($params, $current, $subparams, $malformed, $underlineColorSurface, $indexedPalette);
    }
}
