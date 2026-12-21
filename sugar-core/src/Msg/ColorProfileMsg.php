<?php

declare(strict_types=1);

namespace SugarCraft\Core\Msg;

use SugarCraft\Core\Msg;
use SugarCraft\Core\Util\ColorProfile;

/**
 * Emitted once at startup with the auto-detected colour profile of the
 * active terminal (or the {@see \SugarCraft\Core\ProgramOptions::$colorProfile}
 * override when set). Re-emission on a later profile change is NOT
 * implemented — the startup dispatch is the only emitter — so do not
 * build handlers that wait for one. Models can react by picking
 * different palettes per tier.
 */
final class ColorProfileMsg implements Msg
{
    public function __construct(
        public readonly ColorProfile $profile,
    ) {
    }
}
