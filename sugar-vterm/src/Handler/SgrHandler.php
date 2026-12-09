<?php

declare(strict_types=1);

namespace SugarCraft\Vterm\Handler;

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
    public function apply(array $params, Sgr $current, ?array $subparams = null, MalformedPolicy $malformed = MalformedPolicy::RepaintDefaults): Sgr
    {
        return Sgr::applyParams($params, $current, $subparams, $malformed);
    }
}
