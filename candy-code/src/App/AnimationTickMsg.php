<?php

declare(strict_types=1);

namespace SugarCraft\Code\App;

use SugarCraft\Core\Msg;

/**
 * One step of the animation clock while work runs outside a turn
 * ({@see \SugarCraft\Code\Chat\AnimationClock}). It moves the clock and
 * nothing else: no poll, no save, no file is read on it.
 */
final class AnimationTickMsg implements Msg
{
}
