<?php

declare(strict_types=1);

namespace SugarCraft\Code\Host\Runs;

/**
 * What becomes of a message to one run, known before it is written: an input
 * box says so while it is still empty. {@see RunMessenger::outlook()} makes
 * them from memory alone, by the rules {@see RunMessenger::addressOf()} sends
 * by, so a view may ask at every paint.
 */
final readonly class RunOutlook
{
    /**
     * @param ?string $reason    why nobody would read it, in the user's language; null when somebody does
     * @param bool    $asUser    whether the run can tell that the user wrote it
     * @param bool    $continues whether the run is over and the message goes on with it
     */
    private function __construct(
        public ?string $reason,
        public bool $asUser = true,
        public bool $continues = false,
    ) {
    }

    /** It reads the message at its next step. */
    public static function read(bool $asUser): self
    {
        return new self(null, $asUser);
    }

    public static function continues(): self
    {
        return new self(null, continues: true);
    }

    public static function refused(string $reason): self
    {
        return new self($reason);
    }
}
