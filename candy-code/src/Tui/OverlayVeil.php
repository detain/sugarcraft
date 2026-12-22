<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tui;

use SugarCraft\Core\Util\ColorProfile;
use SugarCraft\Overlay\Veil;
use SugarCraft\Style\Style;

/**
 * The one way candy-code puts a dialog over the screen: the backdrop at half
 * strength, the dialog as a solid block, and the dimming spelled in colors the
 * terminal has.
 *
 * Every dialog used to build its own Veil and each missed the same two things.
 * A dialog row shorter than its box let the transcript show through beside it
 * ("Rewind to a message──╯"), and the dimmed text was written in 24-bit color
 * under `NO_COLOR` and on 16-color terminals, where the rest of the frame
 * already follows the negotiated profile.
 *
 * Mirrors no upstream file: charmbracelet has no overlay in its own apps.
 */
final class OverlayVeil
{
    /** Backdrop dimming, in percent. */
    public const DIM_PERCENT = 50;

    private function __construct()
    {
    }

    /**
     * The profile is read on every call, because the shell negotiates it after
     * classes load and a test may change it between frames.
     */
    public static function dialog(): Veil
    {
        return Veil::new()
            ->withBackdrop(self::DIM_PERCENT)
            ->withOpaqueForeground()
            ->withColorProfile(Style::defaultProfile() ?? ColorProfile::TrueColor);
    }
}
