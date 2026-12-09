<?php

declare(strict_types=1);

namespace SugarCraft\Clipboard;

/**
 * How an OSC string is closed.
 *
 * BEL is the historic terminator and what every shipped SugarCraft emitter
 * writes (sugar-core's Ansi::setClipboard, candy-code's cappedOsc52 which
 * recognizes ONLY the BEL-framed shape); ST (ESC backslash) is the ECMA-48
 * canonical terminator accepted by the xterm family. The default stays BEL
 * for byte-for-byte parity; switching is an explicit opt-in for hosts that
 * prove ST handling, which is why it is a typed choice and not a boolean.
 */
enum Terminator: string
{
    case Bel = "\x07";
    case St = "\x1b\\";

    public function bytes(): string
    {
        return $this->value;
    }
}
