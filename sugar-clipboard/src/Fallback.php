<?php

declare(strict_types=1);

namespace SugarCraft\Clipboard;

/**
 * When the native-tool fallback chain runs beside an OSC 52 write.
 *
 * Always is candy-code's shipped belt law: the OSC 52 bytes ride out no
 * matter what, and the chain runs unconditionally — a Conditional gate
 * (tmux, xterm) or a silent drop only the terminal knows about is then
 * visible to the caller in attempts(). WhenUnsupported (the default)
 * conserves process spawns: only a non-credible detection engages the
 * chain, so a credible kitty pays nothing for xclip it will never need.
 * Never is OSC 52 alone.
 */
enum Fallback: string
{
    case Always = 'always';
    case WhenUnsupported = 'when_unsupported';
    case Never = 'never';
}
