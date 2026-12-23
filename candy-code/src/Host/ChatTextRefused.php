<?php

declare(strict_types=1);

namespace SugarCraft\Code\Host;

/**
 * A command found, on its way, that the person in a chat who typed it may not
 * have what it was about to do ({@see ChatTextJudge}).
 *
 * It is no `RuntimeException`: commands catch those to report a file that
 * could not be written, and a refusal has to leave the command, so that the
 * session answers it as it answers every other refused shortcut.
 */
final class ChatTextRefused extends \Exception
{
    private function __construct(public readonly string $reason)
    {
        parent::__construct($reason);
    }

    /** @param string $reason why not, to be put into a sentence */
    public static function because(string $reason): self
    {
        return new self($reason);
    }
}
