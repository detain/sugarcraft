<?php

declare(strict_types=1);

namespace SugarCraft\ScriptUi\Completion;

/**
 * Escapes names intended for shell completion scripts, preventing injection
 * of arbitrary shell code via malicious command/option names registered through
 * {@see \SugarCraft\ScriptUi\Discovery\CommandScanner}.
 *
 * Only names matching the safe identifier pattern are emitted; all others are
 * silently skipped so the generated script remains safe to source.
 */
final class CompletionEscaper
{
    /** Valid identifier pattern for command and option names in completion scripts. */
    private const SAFE_PATTERN = '/^[A-Za-z0-9_-]+$/';

    /**
     * Returns the name unchanged if it is safe for shell interpolation;
     * returns null if the name could contain shell metacharacters and must
     * not be emitted into a completion script.
     *
     * @return string|null The safe name, or null if unsafe.
     */
    public static function safeName(string $name): ?string
    {
        return preg_match(self::SAFE_PATTERN, $name) === 1 ? $name : null;
    }

    /**
     * Like {@see safeName()} but filters an entire list, returning only
     * the safe elements in their original order.
     *
     * @param list<string> $names
     * @return list<string>
     */
    public static function filterSafeList(array $names): array
    {
        return array_values(array_filter(
            $names,
            static fn (string $n): bool => self::safeName($n) !== null,
        ));
    }

    /**
     * Renders one zsh `_describe` candidate line: the command label and its
     * option list are emitted as pure quoted data on their own statement
     * line, never joined into a statement the shell evaluates or word-splits
     * (`eval`/`set -- $line`). Every token is gated by {@see safeName()}, so
     * a crafted `!`/`^`/`;`/paren/quote label is refused outright instead of
     * escaping onto a line zsh parses — an escaping pass sharing a statement
     * with the shell's own parser is what let crafted labels reach execution
     * historically (candy-scriptui-001).
     *
     * @param list<string> $opts Option tokens (already `--`-prefixed) for the command.
     * @return string|null The candidate line, or null if any token is unsafe.
     */
    public static function renderZshLabel(string $name, array $opts = []): ?string
    {
        if (self::safeName($name) === null) {
            return null;
        }
        foreach ($opts as $opt) {
            if (self::safeName($opt) === null) {
                return null;
            }
        }
        $padded = implode("\n" . str_repeat(' ', 16), $opts);

        return "        '{$name}:' \"({$padded})\" \\";
    }
}
