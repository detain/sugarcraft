<?php

declare(strict_types=1);

namespace SugarCraft\Code\Workflows;

use SugarCraft\Code\Support\NearestName;
use SugarCraft\Code\Workflows\ReviewFix\ReviewFixSpec;

/**
 * Every key of a workflow document the loader would refuse, in one message.
 *
 * The parse stops at its first refusal, and a plan is often written by a model
 * that resends the whole text for each correction. So the vocabulary is judged
 * over the whole document first: each key nobody reads, with the key it most
 * plausibly meant, and only the keys its place does read.
 *
 * It answers for the vocabulary alone. What a value may be, and most of what
 * may stand beside what, stays with the parse.
 */
final class WorkflowKeyAudit
{
    /** Keys every stage may carry, whatever its type. */
    private const EVERY_STAGE = ['name', 'type', 'when', 'announce', 'optional', 'always'];

    /** Keys one stage type alone reads, and how a message names that type. */
    private const OWNERS = [
        'steps' => 'a type: map stage',
        'from' => 'a parallel or type: map stage',
        'minSuccess' => 'a parallel or type: map stage',
        'command' => 'a type: command stage or step',
        'cwd' => 'a type: command stage or step',
        'agents' => 'a parallel stage',
        'stages' => 'a type: pipeline stage',
        'task' => 'a type: verification stage or step',
        'verifier' => 'a type: verification stage or step',
        'with' => 'a stage with uses:',
        'optional' => 'a stage or a step of a map',
        'always' => 'a stage',
    ];

    /** Stage keys no other type reads: naming one on another type is a mistake the parse refuses too. */
    private const MISPLACED = ['steps', 'command', 'cwd', 'from', 'minSuccess'];

    /** Keys of a stage that no map step can carry, whatever its type. */
    public const NOT_ON_A_STEP = ['uses', 'parallel', 'agents', 'tasks', 'stages', 'from', 'steps', 'loop', 'minSuccess', 'capture', 'cache', 'with', 'always'];

    /** The keys of a map step that runs a list of agents at once. */
    public const PARALLEL_STEP = ['name', 'type', 'agents', 'minSuccess', 'when', 'optional'];

    /** @var list<array{where: string, keys: list<array{0: string, 1: string, 2: string}>, supported: list<string>, what: string}> */
    private array $places = [];

    private function __construct() {}

    /**
     * Why the keys of $data cannot be loaded, or null when each is read
     * somewhere. One misplaced key alone is left to the parse, whose refusal
     * says more about it.
     *
     * @param array<array-key, mixed> $data the document
     */
    public static function refusal(array $data, string $file): ?string
    {
        $audit = new self();
        $audit->document($data);
        $unknown = 0;
        $count = 0;
        foreach ($audit->places as $place) {
            foreach ($place['keys'] as [, $kind]) {
                $count++;
                $unknown += $kind === 'unknown' ? 1 : 0;
            }
        }
        if ($unknown === 0 && $count < 2) {
            return null;
        }
        $lines = array_map(self::line(...), $audit->places);

        return count($lines) === 1
            ? "Workflow file {$file}{$lines[0]}"
            : "Workflow file {$file} has {$count} keys that are not read where they stand:\n" . implode("\n", array_map(static fn (string $line): string => '-' . $line, $lines));
    }

    /** @param array{where: string, keys: list<array{0: string, 1: string, 2: string}>, supported: list<string>, what: string} $place */
    private static function line(array $place): string
    {
        $unknown = [];
        $misplaced = [];
        foreach ($place['keys'] as [$key, $kind, $hint]) {
            $kind === 'unknown' ? $unknown[] = "\"{$key}\"{$hint}" : $misplaced[] = "\"{$key}\", {$hint}";
        }
        $parts = [];
        if ($unknown !== []) {
            $parts[] = 'has unknown ' . $place['what'] . (count($unknown) === 1 ? ' ' : 's ') . implode(', ', $unknown) . '; supported keys: ' . implode(', ', $place['supported']);
        }
        if ($misplaced !== []) {
            $parts[] = 'carries ' . implode(' and ', $misplaced);
        }

        return ($place['where'] === '' ? '' : ' ' . $place['where']) . ' ' . implode('; it also ', $parts);
    }

    /** @param array<array-key, mixed> $data */
    private function document(array $data): void
    {
        $this->check($data, '', WorkflowRegistry::YAML_WORKFLOW_KEYS, 'top-level key');
        if (is_array($data['config'] ?? null)) {
            $this->check($data['config'], '"config"', WorkflowRegistry::YAML_CONFIG_KEYS);
        }
        // One with other keys is `outputs:` as others know it, for which the parser has a better answer.
        if (is_array($data['result'] ?? null) && array_key_exists('stage', $data['result'])) {
            $this->check($data['result'], '"result"', WorkflowRegistry::YAML_RESULT_KEYS);
        }
        foreach (self::maps($data['stages'] ?? null) as $i => $stage) {
            $this->stage($stage, is_string($stage['name'] ?? null) && $stage['name'] !== '' ? "stage '{$stage['name']}'" : 'stage #' . ($i + 1));
        }
    }

    /** @param array<array-key, mixed> $stage */
    private function stage(array $stage, string $where): void
    {
        $type = is_string($stage['type'] ?? null) ? $stage['type'] : '';
        $parallel = ($stage['parallel'] ?? null) === true || $type === 'parallel';
        $supported = self::stageKeys($stage, $type, $parallel);
        $misplaced = array_values(array_diff(
            [...self::MISPLACED, ...array_diff(ReviewFixSpec::KEYS, self::EVERY_STAGE)],
            $supported,
        ));
        // Known to a stage of some shape: which one it fits is the parse's call.
        $known = [...WorkflowRegistry::YAML_STAGE_KEYS, ...WorkflowRegistry::YAML_TASK_KEYS];
        $this->check($stage, $where, $supported, known: $known, misplaced: $misplaced);

        if (is_array($stage['from'] ?? null) && ($stage['from'] === [] || !array_is_list($stage['from']))) {
            $this->check($stage['from'], $where . ' "from"', WorkflowRegistry::YAML_FROM_KEYS);
        }
        match (true) {
            isset($stage['uses']) => null,
            $type === 'map' => $this->steps($stage, $where),
            $type === 'review-fix' => $this->reviewFix($stage, $where),
            default => $this->tasks($stage, $where, $parallel),
        };
    }

    /** @param array<array-key, mixed> $stage */
    private function tasks(array $stage, string $where, bool $parallel): void
    {
        foreach (self::maps($stage['tasks'] ?? null) as $i => $task) {
            $this->check($task, $where . ' task #' . ($i + 1), WorkflowRegistry::YAML_TASK_KEYS);
        }
        if ($parallel && !isset($stage['from'])) {
            $this->agents($stage, $where);
        }
        foreach (self::maps($stage['stages'] ?? null) as $i => $step) {
            $this->check($step, $where . ' step #' . ($i + 1), WorkflowRegistry::YAML_TASK_KEYS);
        }
        $this->pair($stage, $where);
    }

    /** @param array<array-key, mixed> $holder */
    private function agents(array $holder, string $where): void
    {
        foreach (self::maps($holder['agents'] ?? null) as $i => $agent) {
            $this->check($agent, $where . ' agent #' . ($i + 1), array_values(['type', ...array_diff(WorkflowRegistry::YAML_TASK_KEYS, ['agent'])]));
        }
    }

    /**
     * $step with its agents said to run at once in the one spelling the rest
     * reads: `parallel: true` beside `agents:` is `type: parallel`, as on a stage.
     *
     * @param array<array-key, mixed> $step
     * @return array<array-key, mixed>
     */
    public static function parallelStep(array $step): array
    {
        if (($step['parallel'] ?? null) === true && isset($step['agents']) && \in_array($step['type'] ?? 'parallel', ['parallel', 'stage'], true)) {
            unset($step['parallel']);
            $step['type'] = 'parallel';
        }

        return $step;
    }

    /** @param array<array-key, mixed> $stage */
    private function steps(array $stage, string $where): void
    {
        foreach (self::maps($stage['steps'] ?? null) as $i => $step) {
            $at = $where . ' step #' . ($i + 1);
            $step = self::parallelStep($step);
            switch ($step['type'] ?? null) {
                case 'parallel':
                    $this->step($step, $at, self::PARALLEL_STEP);
                    $this->agents($step, $at);
                    break;
                case 'review-fix':
                    $this->reviewFix($step, $at);
                    break;
                case 'command':
                    $this->step($step, $at, ['name', 'type', 'command', ...CommandOptions::KEYS, 'when', 'optional']);
                    break;
                case 'verification':
                    $this->step($step, $at, ['name', 'type', 'task', 'verifier', 'when', 'optional']);
                    $this->pair($step, $at);
                    break;
                default:
                    $this->step($step, $at, [...WorkflowRegistry::YAML_TASK_KEYS, 'type', 'when', 'optional']);
            }
        }
    }

    /**
     * @param array<array-key, mixed> $step
     * @param list<string> $supported
     */
    private function step(array $step, string $where, array $supported): void
    {
        $this->check($step, $where, $supported, known: self::NOT_ON_A_STEP, misplaced: array_values(array_diff(self::NOT_ON_A_STEP, $supported)), why: 'which a map step cannot');
    }

    /** @param array<array-key, mixed> $loop */
    private function reviewFix(array $loop, string $where): void
    {
        foreach (self::maps($loop['reviewers'] ?? null) as $i => $reviewer) {
            $this->check($reviewer, $where . ' reviewer #' . ($i + 1), WorkflowRegistry::YAML_TASK_KEYS);
        }
        $this->pair($loop, $where, ['judge', 'fixer']);
        if (str_contains($where, ' step #')) {
            $this->step($loop, $where, ReviewFixSpec::KEYS);
        }
    }

    /**
     * @param array<array-key, mixed> $holder
     * @param list<string> $slots
     */
    private function pair(array $holder, string $where, array $slots = ['task', 'verifier']): void
    {
        foreach ($slots as $slot) {
            if (is_array($holder[$slot] ?? null)) {
                $this->check($holder[$slot], "{$where} \"{$slot}\"", WorkflowRegistry::YAML_TASK_KEYS);
            }
        }
    }

    /**
     * The keys a stage of this shape reads.
     *
     * @param array<array-key, mixed> $stage
     * @return list<string>
     */
    private static function stageKeys(array $stage, string $type, bool $parallel): array
    {
        $shape = match (true) {
            isset($stage['uses']) => ['uses', 'with', 'capture', 'cache'],
            $type === 'command' => ['command', ...CommandOptions::KEYS],
            $type === 'review-fix' => ReviewFixSpec::KEYS,
            $type === 'map' => ['from', 'steps', 'minSuccess', 'capture', 'cache'],
            $type === 'pipeline' => ['stages', 'capture', 'cache'],
            $type === 'verification' => ['task', 'verifier', 'capture', 'cache', 'loop'],
            $parallel && isset($stage['from']) => ['parallel', 'from', 'minSuccess', 'capture', 'cache', 'loop', ...WorkflowRegistry::YAML_TASK_KEYS],
            $parallel => ['parallel', 'agents', 'from', 'minSuccess', 'capture', 'cache', 'loop'],
            isset($stage['tasks']) => ['tasks', 'capture', 'cache', 'loop'],
            default => [...WorkflowRegistry::YAML_TASK_KEYS, 'tasks', 'capture', 'cache', 'loop', 'parallel', 'uses'],
        };

        return array_values(array_unique([...self::EVERY_STAGE, ...$shape]));
    }

    /**
     * @param array<array-key, mixed> $map
     * @param list<string> $supported what the message lists and suggests from
     * @param list<string> $known keys that are not unknown here though another shape reads them
     * @param list<string> $misplaced those of $known to report as another type's
     * @param ?string $why what to say of a misplaced key in place of the type that reads it
     */
    private function check(array $map, string $where, array $supported, string $what = 'key', array $known = [], array $misplaced = [], ?string $why = null): void
    {
        $keys = [];
        foreach (array_map('strval', array_keys($map)) as $key) {
            if (in_array($key, $supported, true)) {
                continue;
            }
            if (in_array($key, $misplaced, true)) {
                $keys[] = [$key, 'misplaced', $why === null
                    ? 'which only ' . (self::owner($key) ?? 'another stage type') . ' reads (' . WorkflowKeyRemedy::onStage($key, $map) . ')'
                    : "{$why} (" . WorkflowKeyRemedy::onStep($key, $map) . ')'];
            } elseif (!in_array($key, $known, true)) {
                $keys[] = [$key, 'unknown', WorkflowKeyRemedy::condition($key, $map[$key] ?? null, $supported) ?? self::hint($key, $supported)];
            }
        }
        if ($keys !== []) {
            $this->places[] = ['where' => $where, 'keys' => $keys, 'supported' => $supported, 'what' => $what];
        }
    }

    /** @param list<string> $supported */
    private static function hint(string $key, array $supported): string
    {
        $owner = self::owner($key);
        $alias = WorkflowKeyRemedy::alias($key, $supported);
        if ($alias !== null) {
            return $alias;
        }
        if ($owner !== null) {
            return " (only {$owner} reads it)";
        }
        if (in_array($key, ['capture', 'cache', 'loop', 'announce', 'uses', 'parallel', 'tasks'], true)) {
            return ' (it belongs on the stage)';
        }
        if (in_array($key, WorkflowRegistry::YAML_CONFIG_KEYS, true)) {
            return ' (it belongs under the top-level config:)';
        }
        // A parallel stage's `agents:` entry spells the agent `type`, every
        // other task `agent`.
        $meant = match ($key) {
            'agent' => in_array('type', $supported, true) ? 'type' : null,
            'type' => in_array('agent', $supported, true) ? 'agent' : null,
            default => null,
        } ?? NearestName::of($key, $supported);

        return $meant === null ? '' : " (did you mean \"{$meant}\"?)";
    }

    private static function owner(string $key): ?string
    {
        return self::OWNERS[$key]
            ?? (in_array($key, array_diff(ReviewFixSpec::KEYS, self::EVERY_STAGE), true) ? 'a type: review-fix stage or step' : null);
    }

    /** @return array<int, array<array-key, mixed>> the maps of a list, under their positions */
    private static function maps(mixed $list): array
    {
        return is_array($list) && array_is_list($list) ? array_filter($list, 'is_array') : [];
    }
}
