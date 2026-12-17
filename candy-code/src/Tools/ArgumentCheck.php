<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tools;

/**
 * The up-front check {@see \SugarCraft\Code\Runtime} runs on a built-in
 * tool's arguments before the call is gated or executed: every parameter the
 * tool's `inputSchema()` lists as `required` must be present.
 *
 * WHY THE RUNTIME AND NOT EACH TOOL. Every built-in tool reads its arguments
 * with a `?? ''` default, and for the path tools an empty path resolves to
 * the workspace root. A model that spelled `file_path` as `path` therefore got
 * "not a regular file: /repo" from Edit, or a raw `fread()` warning from
 * Read, neither of which says which argument was wrong. Checking the schema
 * once at dispatch gives every built-in the same answer: the missing name,
 * the unknown names the call did carry (with a "did you mean" when one is an
 * obvious misspelling), and the names the tool takes.
 *
 * ONLY MISSING REQUIRED PARAMETERS REFUSE THE CALL. An unknown key beside a
 * complete call is passed through untouched — tools accept undocumented
 * aliases, and refusing a working call over an extra key would trade a
 * confusing error for a pointless one. Unknown keys are named only when the
 * call is refused anyway, because that is when they are the likely cause.
 *
 * `description` IS NOT ENFORCED. It is listed as required on most tools so
 * the model labels each call, but it is a display label only: every tool
 * reads it with a default, and refusing a whole Bash run because its label
 * was left off would cost a step for nothing the tool needs.
 *
 * Built-in tools only: an MCP server validates its own arguments, and a fake
 * or user-defined tool's schema is not this check's contract.
 */
final class ArgumentCheck
{
    /** Required in the schema, but only ever read as an optional label. */
    private const LABEL_ONLY = ['description'];

    private const BUILT_IN_NAMESPACE = 'SugarCraft\\Code\\Tools\\BuiltIn\\';

    private function __construct()
    {
    }

    /**
     * Why $args cannot run on $tool, or null when they can (or when $tool is
     * not a built-in tool, whose schema this check does not police).
     *
     * @param array<array-key, mixed> $args the call's arguments as the model sent them
     */
    public static function problem(Tool $tool, array $args): ?string
    {
        if (!str_starts_with($tool::class, self::BUILT_IN_NAMESPACE)) {
            return null;
        }

        $schema = $tool->inputSchema();
        $required = \is_array($schema['required'] ?? null) ? $schema['required'] : [];
        $properties = \is_array($schema['properties'] ?? null) ? array_keys($schema['properties']) : [];

        $missing = [];
        foreach ($required as $name) {
            if (!\is_string($name) || \in_array($name, self::LABEL_ONLY, true)) {
                continue;
            }
            // A null value is how a model says "I have nothing for this", and
            // the tool's `?? ''` default would read it exactly like absence.
            if (!\array_key_exists($name, $args) || $args[$name] === null) {
                $missing[] = $name;
            }
        }
        if ($missing === []) {
            return null;
        }

        $known = array_map('strval', $properties);
        $unknown = [];
        foreach (array_keys($args) as $key) {
            if (!\in_array((string) $key, $known, true)) {
                $unknown[] = (string) $key;
            }
        }

        $parts = [sprintf(
            '%s was not run: missing required %s %s.',
            $tool->name(),
            \count($missing) === 1 ? 'parameter' : 'parameters',
            self::quoted($missing),
        )];
        if ($unknown !== []) {
            $hints = [];
            foreach ($unknown as $key) {
                $match = self::closest($key, $missing, \count($unknown) === 1 && \count($missing) === 1);
                $hints[] = '`' . $key . '`' . ($match === null ? '' : ' (did you mean `' . $match . '`?)');
            }
            $parts[] = sprintf(
                'The call carried %s %s, which %s does not take.',
                \count($unknown) === 1 ? 'parameter' : 'parameters',
                implode(', ', $hints),
                $tool->name(),
            );
        }
        if ($known !== []) {
            $parts[] = sprintf('%s takes: %s.', $tool->name(), self::quoted($known));
        }
        $parts[] = 'Send the call again with each parameter named exactly as the schema spells it.';

        return implode(' ', $parts);
    }

    /**
     * The missing name $key most plausibly meant, or null. $only says $key and
     * one missing name are the only two in play, which is a match on its own.
     *
     * @param list<string> $missing
     */
    private static function closest(string $key, array $missing, bool $only): ?string
    {
        $flat = self::flatten($key);
        foreach ($missing as $name) {
            $target = self::flatten($name);
            if ($flat === $target
                || str_ends_with($target, $flat)
                || str_ends_with($flat, $target)
                || levenshtein($flat, $target) <= 2) {
                return $name;
            }
        }

        return $only ? $missing[0] : null;
    }

    /** `filePath`, `file-path` and `file_path` compare equal. */
    private static function flatten(string $name): string
    {
        return strtolower(str_replace(['_', '-'], '', $name));
    }

    /** @param list<string> $names */
    private static function quoted(array $names): string
    {
        return implode(', ', array_map(static fn (string $name): string => '`' . $name . '`', $names));
    }
}
