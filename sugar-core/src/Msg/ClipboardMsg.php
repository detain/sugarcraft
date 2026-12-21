<?php

declare(strict_types=1);

namespace SugarCraft\Core\Msg;

use SugarCraft\Core\Msg;

/**
 * Reply to a {@see \SugarCraft\Core\Cmd::readClipboard()}. The terminal
 * answers `OSC 52 ; <selection> ; <base64-content> BEL|ST`; the
 * input reader decodes the base64 payload before constructing this
 * Msg.
 *
 * `$selection` is the single-byte selection key — `c` for the system
 * clipboard, `p` for X11/Wayland primary, `s` for secondary, `0`–`7`
 * for cut buffers.
 *
 * `$content` is untrusted: it crosses the OSC 52 reply verbatim with no
 * control-byte sweep (unlike {@see PasteMsg}, sanitized by default), so
 * consumers must treat it as hostile text.
 */
final class ClipboardMsg implements Msg
{
    public function __construct(
        public readonly string $content,
        public readonly string $selection = 'c',
    ) {
    }
}
