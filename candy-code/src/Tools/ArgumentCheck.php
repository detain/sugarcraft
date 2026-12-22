<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tools;

use SugarCraft\Code\Tools\Catalog\ToolCatalog;
use SugarCraft\Code\Tools\Catalog\ToolPermissionClass;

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
 * SHAPE SLIPS ARE UNDONE FIRST ({@see coerce()}). A model that sends an
 * `array` parameter as the JSON text of that array (`"[{\"ref\": …}]"`)
 * means the array; refusing the call only made it send the same thing
 * again. The value is read as the array it spells, and the result says so
 * once, so the model learns the schema's shape without losing the step.
 * A plain string for a list of strings is read the way its schema says
 * ({@see self::COMMA_LIST}): a list of ids or tags, whose items never hold a
 * comma, is split on commas (`"a, b, c"` is three tags); free text and paths
 * arrive as one whole value, because a sentence that happens to contain a
 * comma is a thought, not a list. A tool with a documented
 * alternative shape (Edit's `edits`-only call) maps it onto its schema
 * through {@see NormalizesArguments} before `required` is checked.
 *
 * Built-in tools only: an MCP server validates its own arguments, and a fake
 * or user-defined tool's schema is not this check's contract.
 */
final class ArgumentCheck
{
    /**
     * The schema keyword every built-in list-of-strings parameter carries, so
     * how a plain string sent for it is read is declared, never guessed from
     * its name: true splits it on commas (ids, tags: an item never holds a
     * comma), false passes it as one value (free text, paths).
     * {@see self::wireSchema()} takes it off before a schema leaves the process.
     */
    public const COMMA_LIST = 'x-comma-list';

    /** Required in the schema, but only ever read as an optional label. */
    private const LABEL_ONLY = ['description'];

    /** Tools whose whole effect is a change to a file, which the result shows. */
    private const FILE_EDITS = ['Edit', 'Write', 'NotebookEdit', 'ApplyPatch'];

    private const BUILT_IN_NAMESPACE = 'SugarCraft\\Code\\Tools\\BuiltIn\\';

    private function __construct()
    {
    }

    /**
     * $args with the shape slips {@see self} undoes applied, and one note per
     * slip (empty when nothing changed, and always for a tool that is not
     * built in). A comma-separated string for a {@see self::COMMA_LIST} list
     * is a form the schema accepts, so it is split without a note.
     *
     * An `array` parameter that arrived as a string is decoded when the text
     * is a JSON list. Any other non-empty string is split on commas when the
     * parameter is a {@see self::COMMA_LIST} list (a bracketed `[a, b]` that
     * is not JSON is read without its brackets), and otherwise passed as one
     * whole trimmed value. A tool that needs several items refuses a single
     * one in its own words. Then a {@see NormalizesArguments} tool maps its
     * alternative shapes onto the schema.
     *
     * @param array<array-key, mixed> $args the call's arguments as the model sent them
     * @return array{0: array<array-key, mixed>, 1: list<string>}
     */
    public static function coerce(Tool $tool, array $args): array
    {
        if (!str_starts_with($tool::class, self::BUILT_IN_NAMESPACE)) {
            return [$args, []];
        }

        $schema = $tool->inputSchema();
        $properties = \is_array($schema['properties'] ?? null) ? $schema['properties'] : [];
        $notes = [];
        foreach ($properties as $name => $property) {
            $value = $args[$name] ?? null;
            if (!\is_string($value) || !\is_array($property) || ($property['type'] ?? null) !== 'array') {
                continue;
            }
            $trimmed = trim($value);
            $decoded = str_starts_with($trimmed, '[') ? json_decode($trimmed, true) : null;
            if (\is_array($decoded) && array_is_list($decoded)) {
                $args[$name] = $decoded;
                $notes[] = sprintf('`%s` arrived as a JSON string and was read as the array it spells', $name);
                continue;
            }
            if ($trimmed === '') {
                continue;
            }
            if (($property[self::COMMA_LIST] ?? false) === true) {
                $list = str_starts_with($trimmed, '[') && str_ends_with($trimmed, ']') ? substr($trimmed, 1, -1) : $trimmed;
                $args[$name] = array_values(array_filter(
                    array_map(static fn (string $part): string => trim(trim($part), '"\''), explode(',', $list)),
                    static fn (string $part): bool => $part !== '',
                ));
                continue;
            }
            $args[$name] = [$trimmed];
            $notes[] = sprintf('`%s` arrived as one string and was passed as a single value', $name);
        }

        if ($tool instanceof NormalizesArguments) {
            $args = $tool->normalizeArguments($args);
        }

        return [$args, $notes];
    }

    /**
     * $schema as a provider or an MCP client should see it: the
     * {@see self::COMMA_LIST} marks are this process's reading instructions,
     * not JSON Schema, and a strict schema validator may refuse a keyword it
     * does not know.
     *
     * @param array<array-key, mixed> $schema a tool's `inputSchema()`
     * @return array<array-key, mixed>
     */
    public static function wireSchema(array $schema): array
    {
        if (!\is_array($schema['properties'] ?? null)) {
            return $schema;
        }
        foreach ($schema['properties'] as $name => $property) {
            if (\is_array($property) && \array_key_exists(self::COMMA_LIST, $property)) {
                unset($schema['properties'][$name][self::COMMA_LIST]);
            }
        }

        return $schema;
    }

    /**
     * The one line {@see coerce()}'s notes become in the call's result, or ''
     * when there are none.
     *
     * @param list<string> $notes
     */
    public static function noteText(array $notes): string
    {
        if ($notes === []) {
            return '';
        }

        return '[Argument shape: ' . implode('; ', $notes) . '. Send it as a JSON array next time.]';
    }

    /**
     * Why $args, which ended without their closing brace, may lack more than
     * that, or null when $tool may run on them. Read off the schema of any
     * tool, built in or not: a server's own validation would name a parameter
     * the model believes it sent, not the broken JSON that lost it.
     *
     * Every required parameter counts here, the label too: one that is not
     * there is the best sign of a cut between two arguments. A lost OPTIONAL
     * one leaves no sign, so it is only accepted where the result shows it and
     * nothing was started: reading, and editing files. A Workflow without the
     * `dryRun` it was sent with would be the real, paid run. A Skill only reads
     * for the permission gate; it can start an agent of its own.
     *
     * @param array<array-key, mixed> $args
     */
    public static function mayHaveLost(Tool $tool, array $args): ?string
    {
        $schema = $tool->inputSchema();
        $required = array_values(array_filter(\is_array($schema['required'] ?? null) ? $schema['required'] : [], \is_string(...)));
        $absent = static fn (string $name): bool => ($args[$name] ?? null) === null;

        $missing = array_values(array_filter($required, $absent));
        if ($missing !== []) {
            return 'lack ' . self::quoted($missing);
        }
        if (\in_array($tool->name(), [...array_diff(ToolCatalog::namesOf(ToolPermissionClass::Read), ['Skill']), ...self::FILE_EDITS], true)) {
            return null;
        }
        $optional = array_map('strval', array_keys(\is_array($schema['properties'] ?? null) ? $schema['properties'] : []));
        $unsent = array_values(array_filter(array_diff($optional, $required), $absent));

        return $unsent === [] ? null : 'may have lost an optional parameter (' . self::quoted($unsent) . ')';
    }

    /**
     * The required parameters $args lacks, without the labels.
     *
     * @param array<array-key, mixed> $args
     * @return list<string>
     */
    private static function missing(Tool $tool, array $args): array
    {
        $required = $tool->inputSchema()['required'] ?? null;

        return array_values(array_filter(
            \is_array($required) ? $required : [],
            // A null value is how a model says "I have nothing for this", and
            // the tool's `?? ''` default would read it exactly like absence.
            static fn (mixed $name): bool => \is_string($name)
                && !\in_array($name, self::LABEL_ONLY, true)
                && ($args[$name] ?? null) === null,
        ));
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
        $properties = \is_array($schema['properties'] ?? null) ? array_keys($schema['properties']) : [];

        $missing = self::missing($tool, $args);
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
