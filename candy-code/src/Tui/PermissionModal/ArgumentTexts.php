<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tui\PermissionModal;

use SugarCraft\Code\Message;
use SugarCraft\Code\ToolCall;

/**
 * A call as the permission prompt lists it, with what passes for another
 * character written out ({@see LookAlikes}).
 *
 * Every argument is read by itself: a path beside a text for a file is still a
 * path. Each is judged as it came, before it is quoted and cut for the list,
 * so the browser's card, which shows the arguments one by one, comes to the
 * same answer. The two lists are published with the protocol for it
 * ({@see \SugarCraft\Code\Protocol\Schema\SpelledCharacters}).
 */
final class ArgumentTexts
{
    /** Said to a person or an agent. */
    public const PROSE = ['question', 'description', 'summary', 'task', 'prompt'];

    /** What a file will hold. */
    public const CODE = ['content', 'old_string', 'new_string', 'edits', 'patch', 'new_source'];

    private function __construct()
    {
    }

    /** How the argument $name is read; the name itself, and the tool's (null), to the letter. */
    public static function kindOf(?string $name): TextKind
    {
        return match (true) {
            \in_array($name, self::PROSE, true) => TextKind::Prose,
            \in_array($name, self::CODE, true) => TextKind::Code,
            default => TextKind::Exact,
        };
    }

    /** {@see Message::describeToolCall()}, for {@see PermissionText::wrap()} without a kind. */
    public static function describe(ToolCall $call, bool $bounded = false, int $detailedMax = Message::DETAILED_VALUE_MAX): string
    {
        return Message::describeToolCall($call, $bounded, $detailedMax, self::spelled(...));
    }

    /**
     * $text, or $value as compact JSON in $text, for the argument $name.
     *
     * JSON is judged laid out one entry to a line, as the browser shows it:
     * what language a line of a file's text is in depends on the line.
     */
    private static function spelled(string $text, ?string $name, mixed $value = null): string
    {
        $kind = self::kindOf($name);
        if (!\is_array($value)) {
            return PermissionText::spellLookAlikes($text, $kind);
        }
        $laidOut = (string) \json_encode($value, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_INVALID_UTF8_SUBSTITUTE | \JSON_PARTIAL_OUTPUT_ON_ERROR);
        $spelled = PermissionText::spellLookAlikes($laidOut, $kind);

        return $spelled === $laidOut ? $text : (string) \preg_replace('/\n */', '', $spelled);
    }
}
