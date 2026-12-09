<?php

declare(strict_types=1);

namespace SugarCraft\Table;

use SugarCraft\Core\Msg;

/**
 * Intent: scroll the viewport by rows, leaving the cursor alone.
 *
 * One of the shared Table intents, and the landing point for mouse-wheel
 * notches (one notch = one line). This is the TEA sibling of the imperative
 * `handleScrollKey()` doctrine (OG-4/ST-22): the window travels, the
 * highlighted row does not, and without a viewport the scroll clamps to 0 and
 * nothing changes. $delta counts lines: positive scrolls down, negative up,
 * each step re-clamped through the same `scrollYForKey()` math.
 *
 * Original SugarCraft work.
 */
final class ScrollByMsg implements Msg
{
    public function __construct(public readonly int $delta = 1)
    {
    }
}
