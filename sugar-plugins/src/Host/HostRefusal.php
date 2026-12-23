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
    /**
     * A prompt that was not taken, a command that did not run, a permission mode that was not set,
     * something the person's own policy does not allow.
     */
    private const KINDS = ['refused', 'command_refused', 'permission_mode_refused', AuthorizesSessions::DENIED];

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
            $sentence = self::plain($cause->getMessage());

            return $sentence === '' ? null : new self($cause->refusalKind(), $sentence);
        }

        return null;
    }

    /**
     * $text without control characters and at most $max characters long. Line breaks may be the
     * host's layout, so they stay; the indent of a line, which some chats read as code, does not.
     */
    public static function plain(string $text, int $max = self::MAX_CHARS): string
    {
        $text = (string) \preg_replace('/\R|\p{Zl}|\p{Zp}/u', "\n", \mb_scrub($text, 'UTF-8'));
        $text = \trim((string) \preg_replace(['/[^\P{C}\n]+/u', '/\n\p{Zs}+/u'], [' ', "\n"], $text));

        return \mb_strlen($text) > $max ? \mb_substr($text, 0, \max(0, $max - 1)) . '…' : $text;
    }
}
