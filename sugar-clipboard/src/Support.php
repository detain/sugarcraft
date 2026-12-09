<?php

declare(strict_types=1);

namespace SugarCraft\Clipboard;

/**
 * What the terminal says it can do with an OSC 52 request.
 *
 * Credible means the OSC 52 leg alone can be trusted to reach a clipboard.
 * Conditional means the sequence will be accepted by *something* in the
 * chain, but only after a gate we cannot read from the inside — tmux's
 * set-clipboard option, xterm's allowWindowOps — so the native fallback
 * chain is what makes the copy truthful. Refused means the destination
 * would render the sequence as garbage (no tty) or ignores OSC 52 by
 * design. Unknown is the honest no-evidence answer, treated as a refusal
 * by the fallback law.
 */
enum Support: string
{
    case Accepted = 'accepted';
    case Conditional = 'conditional';
    case Refused = 'refused';
    case Unknown = 'unknown';

    public function credible(): bool
    {
        return $this === self::Accepted;
    }
}
