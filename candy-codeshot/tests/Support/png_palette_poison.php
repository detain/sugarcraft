<?php

declare(strict_types=1);

namespace SugarCraft\CodeShot;

/**
 * Test double for GD palette exhaustion.
 *
 * PngRenderer calls imagecolorallocate() unqualified inside this namespace,
 * so a namespaced definition shadows the global one for the library while
 * this file is loaded. The default mode is pass-through: merely loading the
 * file changes nothing observable.
 *
 * The poisoning modes make the false-with-free-slot shape reachable — a
 * refused requested color beside a successful white fallback. On the
 * truecolor fixtures a genuine imagecolorallocate() cannot fail, so the
 * cached-white defect this guards against is otherwise untestable: the old
 * code fell through to the cache write on exactly that branch.
 *
 * Modes: 'off' (pass-through), 'poisonPrimary' (refuse every non-white
 * request, real white fallback), 'poisonBoth' (refuse everything — the
 * total-exhaustion throw leg).
 */
function imagecolorallocate(\GdImage $image, int $red, int $green, int $blue): int|false
{
    $mode = $GLOBALS['candy_codeshot_poison'] ?? 'off';

    if ($mode === 'poisonBoth') {
        return false;
    }

    if ($mode === 'poisonPrimary' && ($red !== 255 || $green !== 255 || $blue !== 255)) {
        return false;
    }

    return \imagecolorallocate($image, $red, $green, $blue);
}
