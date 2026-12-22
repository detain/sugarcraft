<?php

declare(strict_types=1);

namespace SugarCraft\Code\Workflows;

/**
 * What the documents look like that the engine itself makes out of its agents'
 * answers, as JSON Schemas: a map stage's items, the set a loop gathers and
 * the answers of a parallel stage's agents. A `from.pointer` that does not fit
 * them would fail its stage after the agents before it were paid for.
 */
final class AnswerShapes
{
    /** What other tools write for "every entry" in the place of `*`. */
    private const STARS = ['[*]', '[]', '-', '**', '#'];

    private function __construct() {}

    /**
     * The shapes the document under $stage's name can have; [] when it is an
     * agent's own answer or nothing is known.
     *
     * @param array<array-key, mixed> $stage
     * @return list<array<string, mixed>>
     */
    public static function of(array $stage): array
    {
        if (is_array($stage['loop']['accumulate'] ?? null)) {
            return [self::object(['items' => ['type' => 'array'], 'keys' => ['type' => 'array'], 'rounds' => ['type' => 'integer']])];
        }
        $type = $stage['type'] ?? null;
        if ($type === 'map') {
            $steps = [];
            foreach (is_array($stage['steps'] ?? null) ? $stage['steps'] : [] as $step) {
                if (!is_array($step) || !is_string($step['name'] ?? null)) {
                    return [];
                }
                $data = self::ofStep($step);
                $steps[$step['name']] = self::object(
                    ['status' => ['type' => 'string'], 'output' => ['type' => 'string'], 'error' => ['type' => 'string'], 'votes' => [], 'agents' => [], 'optional' => ['type' => 'boolean']]
                    + ($data === null ? [] : ['data' => $data]),
                );
            }

            return [self::object([
                'items' => ['type' => 'array', 'items' => self::object([
                    'key' => [], 'index' => ['type' => 'integer'], 'status' => ['type' => 'string'], 'steps' => self::object($steps), 'error' => ['type' => 'string'],
                ])],
                'matched' => ['type' => 'integer'],
                'dropped' => ['type' => 'array'],
            ])];
        }
        if ($type === 'parallel' && PointerSpread::gathers($stage)) {
            $shapes = [];
            foreach (is_array($stage['tasks'] ?? null) ? $stage['tasks'] : [] as $task) {
                if ($task instanceof WorkflowTask && $task->outputSchema !== null) {
                    $shapes[] = ['type' => 'array', 'items' => $task->outputSchema];
                }
            }

            return $shapes;
        }

        return [];
    }

    /**
     * The schema of the typed answer a map step leaves: {} when it leaves one
     * of unknown shape, null when it leaves none.
     *
     * @param array<array-key, mixed> $step
     * @return ?array<array-key, mixed>
     */
    public static function ofStep(array $step): ?array
    {
        $task = match ($step['type'] ?? null) {
            'stage' => is_array($step['tasks'] ?? null) ? ($step['tasks'][0] ?? null) : null,
            'verification' => $step['task'] ?? null,
            'command' => null,
            default => false,
        };
        if (($step['type'] ?? null) === 'parallel') {
            $answers = [];
            foreach (array_combine(WorkflowBuilder::parallelNames($step), array_values($step['tasks'])) as $name => $agent) {
                if ($agent instanceof WorkflowTask && $agent->outputSchema !== null) {
                    $answers[$name] = $agent->outputSchema;
                }
            }

            return $answers === [] ? null : self::object($answers);
        }

        return $task === false ? [] : ($task instanceof WorkflowTask ? $task->outputSchema : null);
    }

    /**
     * The pointer that was meant by $pointer, one that $fits; null when none
     * comes to mind.
     *
     * @param array<array-key, mixed> $stage the stage that is read
     * @param \Closure(string): bool $fits
     */
    public static function meant(array $stage, string $pointer, \Closure $fits): ?string
    {
        // `$.items[*].findings` is the same place in the spelling of jq and JSONPath.
        $path = str_contains($pointer, '/') ? null : preg_split('/\.|(?=\[)/', ltrim($pointer, '$'), -1, PREG_SPLIT_NO_EMPTY);
        $tokens = array_map(static fn (string $token): string => in_array($token, self::STARS, true) ? '*' : $token, is_array($path) ? $path : JsonPointer::tokens($pointer));
        $tries = [$tokens];
        if (is_array($stage['loop']['accumulate'] ?? null)) {
            $tries[] = ['items'];
        } elseif (($stage['type'] ?? null) === 'parallel') {
            $tries[] = ['*', ...$tokens];
        } elseif (($stage['type'] ?? null) === 'map') {
            $names = array_map(static fn (mixed $step): string => is_array($step) ? (string) ($step['name'] ?? '') : '', is_array($stage['steps'] ?? null) ? $stage['steps'] : []);
            $rest = $tokens;
            $named = [];
            while ($rest !== [] && (in_array($rest[0], ['items', '*', 'steps', 'data', 'output', 'results'], true) || in_array($rest[0], $names, true))) {
                $token = array_shift($rest);
                $named = in_array($token, $names, true) ? [$token] : $named;
            }
            foreach ($named !== [] ? $named : array_reverse($names) as $name) {
                $tries[] = ['items', '*', 'steps', $name, 'data', ...$rest];
            }
        }
        foreach ($tries as $try) {
            $written = self::pointer($try);
            if ($written !== $pointer && $fits($written)) {
                return $written;
            }
        }
        // A list on the way that nobody walks.
        for ($at = 1; $at < count($tokens); $at++) {
            $written = self::pointer([...array_slice($tokens, 0, $at), '*', ...array_slice($tokens, $at)]);
            if ($fits($written)) {
                return $written;
            }
        }

        return null;
    }

    /** @param list<string> $tokens */
    private static function pointer(array $tokens): string
    {
        return implode('', array_map(static fn (string $token): string => '/' . str_replace(['~', '/'], ['~0', '~1'], $token), $tokens));
    }

    /**
     * @param array<string, mixed> $properties
     * @return array<string, mixed>
     */
    private static function object(array $properties): array
    {
        return ['type' => 'object', 'properties' => $properties, 'additionalProperties' => false];
    }
}
