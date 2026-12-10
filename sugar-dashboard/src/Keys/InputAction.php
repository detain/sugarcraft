<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Keys;

/**
 * The effect vocabulary an interactive dashboard host executes.
 *
 * InputModel decodes input into one of these; it never performs the
 * effect itself. That split keeps the library's documented posture
 * (README, "Key Bindings and Interactive Flow": the library ships no
 * hard-wired keystrokes, the host wires keys to behavior) honest at
 * the model layer — chords live in the bindings roster the host owns,
 * consequences leave as values the host chooses to carry out.
 *
 * Quit covers both the bound quit chord and the core interrupt/quit
 * messages; ShowHelp/HideHelp pair with the help-visibility flag so a
 * host can paint and tear down an overlay on the edges alone.
 */
enum InputAction
{
    case Quit;
    case ShowHelp;
    case HideHelp;
    case Refresh;
    case FocusNext;
    case FocusPrevious;
    case OpenPalette;
    case ToggleTheme;
}
