<?php

declare(strict_types=1);

namespace SugarCraft\Code\Workflows;

use SugarCraft\Code\Support\NearestName;
use SugarCraft\Code\Tools\PathJail;
use SugarCraft\Code\Workflows\Queue\PlanQueue;
use SugarCraft\Code\Workflows\Queue\PlanQueueRow;

/**
 * Whether the data a plan reads is there and has the shape the plan expects:
 * the lists its `from:` stages fan out over, the board a queue map reads, the
 * item leaves its prompts name, and the leaves of an earlier agent's typed
 * answer.
 *
 * An error is a stage that is sure to fail before anything has run. That takes
 * a stage no `when:` can skip, and one of these:
 *
 *  - a `from.context` list that is missing, no list, without its key or too
 *    long, once the context is final: a stage adds its results to the context
 *    under names of its own (`<name>.output`) and never replaces a value;
 *  - a board that is missing, unreadable or outside the project, for the stage
 *    the run starts with. Until a later one starts, the stages before it and
 *    anybody outside the run can write the board, its directory or its links.
 */
final class PlanDataLint
{
    /** Tails of `{{name.x}}` that are not leaves of a typed answer. */
    private const RESERVED_TAILS = ['results', 'output', 'failed', 'votes', 'capture'];

    /** JSON Schema keywords after which `properties` no longer says it all. */
    private const OPEN_KEYWORDS = ['$ref', 'anyOf', 'oneOf', 'allOf', 'if', 'patternProperties', 'dependentSchemas'];

    /** @var list<array{severity: string, stage: string, message: string}> */
    private array $findings = [];

    /** @var array<string, list<array<array-key, mixed>>> result name => the schemas its writers answer to */
    private array $schemas = [];

    private bool $mayHaveWritten = false;

    /** Whether the stage looked at is the first that is still to run. */
    private bool $first = false;

    private function __construct(private readonly PlanSurroundings $around, private readonly ?int $width) {}

    /** @return list<array{severity: string, stage: string, message: string}> */
    public static function findings(Workflow $workflow, PlanSurroundings $around): array
    {
        $lint = new self($around, $workflow->maxConcurrent > 0 ? $workflow->maxConcurrent : null);
        foreach (array_values($workflow->stages) as $i => $stage) {
            if (is_array($stage)) {
                $lint->first = $i === $around->carried;
                $lint->stage($stage, (string) ($stage['name'] ?? 'unknown'));
            }
        }

        return $lint->findings;
    }

    /** @param array<array-key, mixed> $stage */
    private function stage(array $stage, string $name): void
    {
        $from = is_array($stage['from'] ?? null) ? $stage['from'] : [];
        $sure = !is_array($stage['when'] ?? null);
        $items = match (true) {
            is_string($from['context'] ?? null) => $this->contextItems($name, $from, $sure),
            is_string($from['queue'] ?? null) && ($stage['type'] ?? null) === 'map' => $this->queueItems($name, $from, $sure),
            default => null,
        };
        $texts = self::texts($stage);
        $width = min($from['chunk'] ?? PHP_INT_MAX, $this->width ?? PHP_INT_MAX);
        $count = count($items ?? []);
        if ($count > 0 && $width < PHP_INT_MAX && $count * 2 <= $width) {
            $this->add(false, $name, "{$count} item(s) for {$width} lanes (" . (($from['chunk'] ?? null) === $width ? 'chunk' : 'maxConcurrent') . ": {$width}): at most {$count} run at once and the other lanes stay empty until the stage ends. If more work is ready, hand it over in the same run.");
        }
        if ($items !== null && $items !== []) {
            $this->itemPointers($name, $texts, $items);
        } elseif ($from !== []) {
            preg_match_all('/\{\{item\.([A-Za-z0-9_~-]+(?:\.[A-Za-z0-9_~-]+)+)\}\}/', implode("\n", $texts), $dotted);
            foreach (array_unique($dotted[1]) as $pointer) {
                $this->add(false, $name, "{{item.{$pointer}}} reads one member whose name is \"{$pointer}\", dots and all. For a member inside a member write {{item." . str_replace('.', '/', $pointer) . '}}.');
            }
        }

        // What an item's steps write is read inside the item only.
        $outside = $this->schemas;
        $this->noteSchemas($stage, $name);
        $this->schemaPointers($name, $texts);
        $this->conditionPointers($name, $stage);
        if (is_string($from['stage'] ?? null) && is_string($from['pointer'] ?? null)) {
            $this->schemaPointer($name, $from['stage'], $from['pointer'], 'from.pointer', $from['pointer']);
            $this->itemSchema($name, $from, $texts);
        }
        if (($stage['type'] ?? null) === 'map') {
            $this->schemas = $outside;
        }
        $this->mayHaveWritten = $this->mayHaveWritten || self::mayWrite($stage);
    }

    /**
     * @param array<array-key, mixed> $from
     * @return ?list<mixed>
     */
    private function contextItems(string $stage, array $from, bool $sure): ?array
    {
        $context = $this->around->context;
        $name = $from['context'];
        if ($context === null) {
            return null;
        }
        if (!array_key_exists($name, $context)) {
            $meant = NearestName::of($name, array_keys($context));
            $this->add(
                $sure && $this->around->contextIsFinal,
                $stage,
                "from.context \"{$name}\" is not in the run's context, so this stage would fail with nothing to fan out over. "
                . ($meant === null
                    ? "Hand it over: context: {\"{$name}\": [...]} (on the command line: {$name}:='[...]')."
                    : "The context has \"{$meant}\": write from: {context: {$meant}" . self::keyClause($from) . '}, or rename the context key.'),
            );

            return null;
        }
        $list = $context[$name];
        $key = is_string($from['key'] ?? null) ? $from['key'] : null;
        $refusal = FanOutSource::refusal($stage, "context '{$name}'", $list, null, $key);
        if ($refusal !== null) {
            if (!is_array($list) || !array_is_list($list)) {
                $refusal .= ". Hand over a JSON array: \"{$name}\": [...]."
                    . (is_string($list) && is_array(json_decode($list, true)) ? " This one is JSON inside a string; pass the value itself (on the command line {$name}:=, not {$name}=)." : '');
            }
            $this->add($sure, $stage, $refusal);

            return null;
        }
        /** @var list<mixed> $list */
        if ($list === []) {
            $this->add(false, $stage, "from.context \"{$name}\" is an empty list; the stage would run with no items.");
        }
        $count = $key === null ? count($list) : count(array_unique(array_map(static fn (mixed $item): ?string => FanOutSource::scalar(JsonPointer::resolve($item, $key)['value']), $list)));
        if (!is_int($from['max'] ?? null) && $count > Workflow::FAN_OUT_CEILING) {
            $this->add($sure, $stage, "from.context \"{$name}\" holds {$count} items and one stage takes at most " . Workflow::FAN_OUT_CEILING . '. Add max: ' . Workflow::FAN_OUT_CEILING . ' to its from:, or split the list.');
        }

        return $list;
    }

    /**
     * @param array<array-key, mixed> $from
     * @return ?list<array<string, mixed>>
     */
    private function queueItems(string $stage, array $from, bool $sure): ?array
    {
        $root = $this->around->root;
        if ($root === null || $root === '') {
            return null;
        }
        $path = (string) $from['queue'];
        // Only a stage that starts at once is sure to find what is there now.
        $now = $this->first && $this->around->contextIsFinal;
        $real = PathJail::resolve($root, $path);
        // A board below a directory that is not there yet is a missing board.
        if ($real === null && PathJail::resolveForCreate($root, $path) === null) {
            $this->add($sure && $now, $stage, "from.queue \"{$path}\" is outside the project root, or a link on the way leads out of it or to nothing; a queue map reads boards inside it only. Write a path relative to {$root}.");

            return null;
        }
        if ($real === null || !is_file($real)) {
            $this->add($sure && $now, $stage, match (true) {
                $this->mayHaveWritten => "from.queue \"{$path}\" does not exist yet; the stage fails unless an earlier stage writes it.",
                $now => "from.queue \"{$path}\" does not exist under the project root and this stage starts at once, so it would fail. Correct the path, or create the board first.",
                default => "from.queue \"{$path}\" does not exist yet and no earlier stage could write it; the stage fails unless the board is there when it starts. Correct the path, or create the board.",
            });

            return null;
        }
        try {
            PlanQueue::lint($real);

            return array_map(static fn (PlanQueueRow $row): array => $row->toArray(), PlanQueue::load($real));
        } catch (\Throwable $e) {
            $this->add($sure && $now, $stage, "from.queue \"{$path}\" cannot be read as a plan queue" . ($now ? '' : ' as it is now') . ': ' . WorkflowEngine::flatLine($e->getMessage()));

            return null;
        }
    }

    /**
     * @param list<string> $texts
     * @param list<mixed> $items
     */
    private function itemPointers(string $stage, array $texts, array $items): void
    {
        $seen = [];
        foreach ($texts as $text) {
            preg_match_all('/\{\{item\.([A-Za-z0-9_~\/.\-]+)\}\}/', $text, $found);
            foreach ($found[1] as $pointer) {
                if (isset($seen[$pointer])) {
                    continue;
                }
                $seen[$pointer] = true;
                $names = [];
                foreach ($items as $item) {
                    if (JsonPointer::resolve($item, $pointer)['found']) {
                        continue 2;
                    }
                    foreach (is_array($item) && !array_is_list($item) ? $item : [] as $name => $value) {
                        $names[(string) $name] = true;
                    }
                }
                $names = array_map('strval', array_keys($names));
                $deeper = str_replace('.', '/', $pointer);
                $nested = $deeper !== $pointer && array_filter($items, static fn (mixed $item): bool => JsonPointer::resolve($item, $deeper)['found']) !== [];
                $meant = $nested ? $deeper : NearestName::of($pointer, $names);
                $this->add(false, $stage, "{{item.{$pointer}}} is in none of the " . count($items) . ' item(s), so every agent would read those braces as they are. ' . match (true) {
                    $meant !== null => "Did you mean {{item.{$meant}}}?",
                    $names === [] => 'The items are plain values: write {{item}}.',
                    default => 'The items have: ' . implode(', ', array_slice($names, 0, 12)) . '.',
                });
            }
        }
    }

    /** @param list<string> $texts */
    private function schemaPointers(string $stage, array $texts): void
    {
        $seen = [];
        foreach ($texts as $text) {
            preg_match_all('/\{\{([a-zA-Z_][a-zA-Z0-9_]*)\.([A-Za-z0-9_~\/.\-]+)\}\}/', $text, $found, PREG_SET_ORDER);
            foreach ($found as [$token, $name, $pointer]) {
                if ($name === 'item' || isset($seen[$token]) || in_array($pointer, self::RESERVED_TAILS, true) || RunTokens::isRunToken("{$name}.{$pointer}")) {
                    continue;
                }
                $seen[$token] = true;
                if (array_unique($this->schemas[$name] ?? [null], SORT_REGULAR) === [[]]) {
                    // Without a JSON answer there is no member to mean, so a file is the capture.
                    $right = in_array($pointer, ['path', 'file'], true) ? "{{{$name}.capture}}" : PlanTokenLint::corrected("{$name}.{$pointer}", [$name], []);
                    $this->add(false, $stage, "{$token} reads a member of a JSON answer, but \"{$name}\" declares no outputSchema and answers in plain text, so the braces are passed on as they are. "
                        . (in_array($right, ["{{{$name}.output}}", "{{{$name}.capture}}"], true) ? "Write {$right}." : "Write {{{$name}.output}}, or give \"{$name}\" an outputSchema with that member."));
                    continue;
                }
                $this->schemaPointer($stage, $name, $pointer, $token);
            }
        }
    }

    /** The leaves a `when:` or `until:` anywhere in $node reads. */
    private function conditionPointers(string $stage, mixed $node): void
    {
        if (!is_array($node)) {
            return;
        }
        if (isset($node['op']) && is_string($node['stage'] ?? null) && is_string($node['pointer'] ?? null)) {
            $this->schemaPointer($stage, $node['stage'], $node['pointer'], "a condition on {$node['stage']} at \"{$node['pointer']}\"", $node['pointer']);
            $this->conditionValue($stage, $node);

            return;
        }
        foreach ($node as $child) {
            $this->conditionPointers($stage, $child);
        }
    }

    /**
     * An `equals:` whose value the schema of the answer rules out.
     *
     * @param array<array-key, mixed> $leaf
     */
    private function conditionValue(string $stage, array $leaf): void
    {
        $possible = [];
        foreach ($this->schemas[$leaf['stage']] ?? [] as $schema) {
            $values = self::values(self::schemaAt($schema, JsonPointer::tokens($leaf['pointer'])));
            if ($values === null) {
                return;
            }
            $possible = [...$possible, ...$values];
        }
        if ($possible === [] || $leaf['op'] !== 'equals' || !is_string($leaf['value'] ?? null) || in_array($leaf['value'], $possible, true)) {
            return;
        }
        $possible = array_values(array_unique($possible));
        $meant = NearestName::of($leaf['value'], $possible);
        $this->add(false, $stage, "a condition on {$leaf['stage']} at \"{$leaf['pointer']}\" waits for \"{$leaf['value']}\", which the outputSchema of \"{$leaf['stage']}\" does not allow there, so it is never met. "
            . ($meant === null ? 'Allowed are: ' . implode(', ', $possible) . '.' : "Did you mean equals: \"{$meant}\"?"));
    }

    /** @return ?list<string> every text a value of $schema can have for a condition; null when they are not listed */
    private static function values(mixed $schema): ?array
    {
        if (!is_array($schema)) {
            return null;
        }
        $listed = match (true) {
            is_array($schema['enum'] ?? null) => $schema['enum'],
            array_key_exists('const', $schema) => [$schema['const']],
            ($schema['type'] ?? null) === 'boolean' => [true, false],
            default => null,
        };

        return $listed === null ? null : array_values(array_filter(array_map(StageCondition::leafText(...), $listed), is_string(...)));
    }

    /**
     * The key and the item members a fan-out reads, held against what the
     * stage that makes the list says of its items.
     *
     * @param array<array-key, mixed> $from
     * @param list<string> $texts
     */
    private function itemSchema(string $stage, array $from, array $texts): void
    {
        $read = is_string($from['key'] ?? null) ? ['from.key "' . $from['key'] . '"' => [$from['key'], true]] : [];
        preg_match_all('/\{\{item\.([A-Za-z0-9_~\/.\-]+)\}\}/', implode("\n", $texts), $found, PREG_SET_ORDER);
        foreach ($found as [$token, $pointer]) {
            $read[$token] = [$pointer, false];
        }
        foreach ($read as $where => [$pointer, $isKey]) {
            $closed = null;
            foreach ($this->schemas[$from['stage']] ?? [] as $schema) {
                $list = self::schemaAt($schema, JsonPointer::tokens($from['pointer']));
                $closed = is_array($list) && is_array($list['items'] ?? null) ? self::undeclared($list['items'], JsonPointer::tokens($pointer)) : null;
                if ($closed === null) {
                    break;
                }
            }
            if ($closed === null) {
                continue;
            }
            [$leaf, $declared, $before] = $closed;
            $meant = NearestName::of($leaf, $declared);
            $fixed = $meant === null ? null : implode('/', [...$before, $meant]);
            $this->add(false, $stage, "{$where} reads \"{$leaf}\", which the outputSchema of \"{$from['stage']}\" does not declare for the items of its list, so "
                . ($isKey ? 'this stage would fail once that stage is paid for. ' : 'every agent would read those braces as they are. ') . match (true) {
                    $fixed !== null => 'Did you mean ' . ($isKey ? "key: /{$fixed}" : "{{item.{$fixed}}}") . '?',
                    $declared === [] => 'The items there have no members' . ($isKey ? ': leave key: out.' : ': write {{item}}.'),
                    default => 'It declares: ' . implode(', ', $declared) . '.',
                });
        }
    }

    /**
     * What $schema says of the value at $tokens; null when it says nothing.
     *
     * @param list<string> $tokens
     */
    private static function schemaAt(mixed $schema, array $tokens): mixed
    {
        foreach ($tokens as $token) {
            if (!is_array($schema) || array_intersect(self::OPEN_KEYWORDS, array_keys($schema)) !== []) {
                return null;
            }
            $schema = ($schema['type'] ?? null) === 'array' ? ($schema['items'] ?? null) : ($schema['properties'][$token] ?? null);
        }

        return $schema;
    }

    /** @param ?string $written the pointer as the plan spells it, null for a `{{name.pointer}}` token */
    private function schemaPointer(string $stage, string $name, string $pointer, string $where, ?string $written = null): void
    {
        $closed = null;
        foreach ($this->schemas[$name] ?? [] as $schema) {
            $closed = self::undeclared($schema, JsonPointer::tokens($pointer));
            if ($closed === null) {
                return;
            }
        }
        if ($closed === null) {
            return;
        }
        [$leaf, $declared, $before] = $closed;
        $meant = NearestName::of($leaf, $declared);
        $fixed = $meant === null ? null : implode('/', [...$before, $meant]);
        $this->add(false, $stage, "{$where} reads \"{$leaf}\", which the outputSchema of \"{$name}\" does not declare, so it would find nothing. " . match (true) {
            $fixed !== null && $written !== null => "Did you mean \"/{$fixed}\"?",
            $fixed !== null => "Did you mean {{{$name}.{$fixed}}}?",
            $declared === [] => 'The value there has no members.',
            default => 'It declares: ' . implode(', ', $declared) . '.',
        });
    }

    /**
     * The first of $tokens the schema leaves no room for, with what it
     * declares in that place and the tokens before it; null when it could be
     * there.
     *
     * @param list<string> $tokens
     * @return array{0: string, 1: list<string>, 2: list<string>}|null
     */
    private static function undeclared(mixed $schema, array $tokens): ?array
    {
        foreach ($tokens as $depth => $token) {
            if (!is_array($schema) || array_intersect(self::OPEN_KEYWORDS, array_keys($schema)) !== []) {
                return null;
            }
            $before = array_slice($tokens, 0, $depth);
            $type = $schema['type'] ?? null;
            if ($type === 'array') {
                if (!ctype_digit($token)) {
                    return [$token, [], $before];
                }
                $schema = $schema['items'] ?? null;
                continue;
            }
            if (in_array($type, ['string', 'number', 'integer', 'boolean', 'null'], true)) {
                return [$token, [], $before];
            }
            $properties = $schema['properties'] ?? null;
            if (!is_array($properties) || $properties === []) {
                return null;
            }
            if (!array_key_exists($token, $properties)) {
                // Left unsaid, an extra member is legal but nothing asks the
                // agent for it.
                return ($schema['additionalProperties'] ?? false) === false
                    ? [$token, array_map('strval', array_keys($properties)), $before]
                    : null;
            }
            $schema = $properties[$token];
        }

        return null;
    }

    /**
     * Record under which names $stage's agents leave typed answers.
     *
     * @param array<array-key, mixed> $stage
     */
    private function noteSchemas(array $stage, string $name): void
    {
        if (is_array($stage['loop']['accumulate'] ?? null)) {
            // The row under the stage's name is the list the loop gathered.
            return;
        }
        $tasks = static fn (mixed $list): array => array_values(array_filter(is_array($list) ? $list : [], static fn (mixed $task): bool => $task instanceof WorkflowTask));
        switch ($stage['type'] ?? null) {
            case 'stage':
            case 'parallel':
                $declared = $tasks($stage['tasks'] ?? [$stage['task'] ?? null]);
                $numbered = $stage['type'] === 'parallel' || count($declared) > 1;
                foreach ($declared as $i => $task) {
                    $this->noteSchema($task, isset($stage['from']) ? null : ($numbered ? $name . '_' . ($i + 1) : $name));
                }
                break;
            case 'pipeline':
            case 'map':
                foreach (array_values(is_array($stage['stages'] ?? null) ? $stage['stages'] : (is_array($stage['steps'] ?? null) ? $stage['steps'] : [])) as $i => $step) {
                    if (is_array($step)) {
                        $this->noteSchemas($step, is_string($step['name'] ?? null) && $step['name'] !== '' ? $step['name'] : $name . '_' . ($i + 1));
                    }
                }
                break;
            case 'verification':
                $this->noteSchema($stage['task'] ?? null, $name);
                $this->noteSchema($stage['verifier'] ?? null, $name . '_verifier');
                break;
        }
    }

    private function noteSchema(mixed $task, ?string $fallback): void
    {
        if (!$task instanceof WorkflowTask) {
            return;
        }
        $name = $task->name !== null && $task->name !== '' ? $task->name : $fallback;
        if ($name !== null) {
            // A writer without a schema leaves a row nothing is known about.
            $this->schemas[$name][] = $task->outputSchema ?? [];
        }
    }

    /**
     * Whether $node could leave a file behind: a command, an included
     * workflow, or an agent that is not held to tools that only read.
     */
    public static function mayWrite(mixed $node): bool
    {
        if ($node instanceof WorkflowTask) {
            return WorkflowLinter::canWrite($node);
        }
        if (!is_array($node)) {
            return false;
        }
        if (isset($node['uses']) || ($node['type'] ?? null) === 'command') {
            return true;
        }
        foreach ($node as $child) {
            if (self::mayWrite($child)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Every text of $node the engine fills tokens into.
     *
     * @return list<string>
     */
    public static function texts(mixed $node): array
    {
        if ($node instanceof WorkflowTask) {
            return [$node->prompt];
        }
        if (!is_array($node)) {
            return [];
        }
        $texts = array_values(array_filter(
            [...(is_array($node['command'] ?? null) ? $node['command'] : []), ...(is_array($node['with'] ?? null) ? $node['with'] : []), $node['cwd'] ?? null],
            'is_string',
        ));
        foreach ($node as $child) {
            $texts = [...$texts, ...self::texts($child)];
        }

        return $texts;
    }

    /** @param array<array-key, mixed> $from */
    private static function keyClause(array $from): string
    {
        return is_string($from['key'] ?? null) ? ", key: {$from['key']}" : '';
    }

    private function add(bool $certain, string $stage, string $message): void
    {
        $this->findings[] = ['severity' => $certain ? 'error' : 'warning', 'stage' => $stage, 'message' => $message];
    }
}
