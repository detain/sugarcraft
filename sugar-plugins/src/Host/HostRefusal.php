<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Host;

use SugarCraft\McpClient\Protocol\Refusal;

/**
 * The host's own sentence to the person whose message or command it did not take.
 *
 * Most refusals are for the bundle: a kind it branches on, with a message for the log. These few
 * kinds carry a sentence the host wrote for the user ("this needs a named approver", "did not run
 * `...`: a rule denies it"), and a chat that shows a general error in its place leaves the person
 * with nothing to act on.
 */
final readonly class HostRefusal
{
    /** A prompt that was not taken, a command that did not run, a permission mode that was not set. */
    private const KINDS = ['refused', 'command_refused', 'permission_mode_refused'];

    private const MAX_CHARS = 1000;

    private function __construct(
        public string $kind,
        public string $sentence,
    ) {
    }

    /** The refusal in $error, or in what it wraps; null when the host wrote nothing for the user. */
    public static function in(\Throwable $error): ?self
    {
        for ($cause = $error; $cause !== null; $cause = $cause->getPrevious()) {
            if (!$cause instanceof Refusal || !\in_array($cause->refusalKind(), self::KINDS, true)) {
                continue;
            }
            // Line breaks may be the host's layout; no other control byte has a place in a chat.
            $sentence = \trim(\preg_replace('/[^\P{C}\n]+/u', ' ', $cause->getMessage()) ?? '');
            if ($sentence === '') {
                return null;
            }

            return new self($cause->refusalKind(), \mb_strlen($sentence) > self::MAX_CHARS
                ? \mb_substr($sentence, 0, self::MAX_CHARS - 1) . '…'
                : $sentence);
        }

        return null;
    }
}
