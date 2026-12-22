<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tui\Runs;

use SugarCraft\Code\Host\Runs\RunOutlook;
use SugarCraft\Code\Lang;
use SugarCraft\Core\Util\Width;

/**
 * What the empty input box of an open run says: whom a message goes to and
 * when it is read, or why there is nobody to read one.
 */
final class ComposerHint
{
    private function __construct()
    {
    }

    /**
     * The longest wording that fits $room columns. The caller cuts the
     * shortest one when not even that does.
     *
     * @param string $name whom the box writes to, already safe to paint
     */
    public static function for(string $name, ?RunOutlook $outlook, int $room): string
    {
        if ($outlook?->reason !== null) {
            $full = Lang::t('tui.input.message_refused', ['name' => $name, 'reason' => $outlook->reason]);

            // The view says whom it is on; the reason is what the user has to read.
            return Width::of($full) <= $room ? $full : $outlook->reason;
        }
        $long = match (true) {
            $outlook === null => null,
            $outlook->continues => Lang::t('tui.input.message_continues', ['name' => $name]),
            !$outlook->asUser => Lang::t('tui.input.message_as_parent', ['name' => $name]),
            default => Lang::t('tui.input.message_next_step', ['name' => $name]),
        };

        return $long !== null && Width::of($long) <= $room ? $long : Lang::t('tui.input.message_agent', ['name' => $name]);
    }
}
