<?php

declare(strict_types=1);

namespace SugarCraft\Code\Workflows;

/**
 * A pointer with `*` in it, for the two places that gather a list out of many
 * answers: `from.pointer` and `loop.accumulate.pointer`. Every other pointer
 * stays with {@see JsonPointer}, where `*` is a member's name like any other.
 *
 * `*` stands for every entry of the array (or object) it meets. What the rest
 * of the pointer reaches in each of them makes one list, in the document's
 * order: an array there adds its entries, anything else adds itself. So
 * over a map stage's document the pointer items, *, steps, scan, data, findings
 * is the list of all findings of all items.
 *
 * An entry that has nothing there is left out. That is expected where the part
 * of a map that should have answered did not run or failed, and counted as
 * {@see resolve()}'s `missing` anywhere else; when no entry has anything the
 * pointer reached nothing, as a misspelled one does.
 */
final class PointerSpread
{
    /** The states of an item or a step of a map that leave no answer. */
    private const NO_ANSWER = [WorkflowStatus::Failed->value, WorkflowStatus::Skipped->value, WorkflowStatus::Cancelled->value];

    private function __construct() {}

    public static function isSpread(string $pointer): bool
    {
        return in_array('*', explode('/', $pointer), true);
    }

    /**
     * @return array{found: bool, value: mixed, missing: int, entries: int} `missing` of the `entries` had nothing there
     */
    public static function resolve(mixed $document, string $pointer): array
    {
        $strict = JsonPointer::resolve($document, $pointer);
        if ($strict['found'] || !self::isSpread($pointer)) {
            return $strict + ['missing' => 0, 'entries' => 0];
        }
        $list = [];
        $count = ['reached' => 0, 'missing' => 0, 'excused' => 0];
        $starred = self::walk($document, JsonPointer::tokens($pointer), false, $list, $count);
        $entries = $count['reached'] + $count['missing'] + $count['excused'];

        return [
            'found' => $starred && ($count['missing'] === 0 || $count['reached'] > 0),
            'value' => $list,
            'missing' => $count['missing'],
            'entries' => $entries,
        ];
    }

    /** @return array{found: bool, value: mixed, missing: int, entries: int} */
    public static function resolveJson(string $json, string $pointer): array
    {
        try {
            $document = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return ['found' => false, 'value' => null, 'missing' => 0, 'entries' => 0];
        }

        return self::resolve($document, $pointer);
    }

    /**
     * The list a round of a looped map adds to its set: what $pointer reaches
     * in the map's document, else in the typed answer of each item that
     * completed, there the last step's that has a list in that place.
     *
     * @param array<array-key, mixed> $document the document a map stage leaves
     * @return array{list: ?list<mixed>, missing: int, entries: int} no list when no item has one
     */
    public static function ofItems(array $document, string $pointer): array
    {
        $whole = self::resolve($document, $pointer);
        if ($whole['found'] && is_array($whole['value']) && array_is_list($whole['value'])) {
            return ['list' => $whole['value'], 'missing' => $whole['missing'], 'entries' => $whole['entries']];
        }
        $list = [];
        [$answered, $missing] = [0, 0];
        foreach (is_array($document['items'] ?? null) ? $document['items'] : [] as $item) {
            if (!is_array($item) || ($item['status'] ?? null) !== WorkflowStatus::Completed->value) {
                continue;
            }
            $hit = null;
            foreach (array_reverse(is_array($item['steps'] ?? null) ? $item['steps'] : []) as $step) {
                $hit = is_array($step) && array_key_exists('data', $step) ? self::resolve($step['data'], isset($step['agents']) ? '/*' . (str_starts_with($pointer, '/') ? '' : '/') . $pointer : $pointer) : null;
                if ($hit !== null && $hit['found'] && is_array($hit['value']) && array_is_list($hit['value'])) {
                    break;
                }
                $hit = null;
            }
            if ($hit === null) {
                $missing++;
                continue;
            }
            $answered++;
            foreach ($hit['value'] as $entry) {
                $list[] = $entry;
            }
        }

        return ['list' => $answered === 0 && $missing > 0 ? null : $list, 'missing' => $missing, 'entries' => $answered + $missing];
    }

    /**
     * The stages whose agents' answers a later `from: {stage: s}` reads
     * together: a parallel stage has no answer of its own, so it stands for the array
     * of theirs, in the order of its list.
     *
     * @param array<array-key, mixed> $stages
     * @return array<string, true>
     */
    public static function gathered(array $stages): array
    {
        $read = [];
        foreach ($stages as $stage) {
            $from = is_array($stage) ? ($stage['from'] ?? null) : null;
            if (is_array($from) && is_string($from['stage'] ?? null)) {
                $read[$from['stage']] = true;
            }
        }
        $gathered = [];
        foreach ($stages as $stage) {
            $name = is_array($stage) ? ($stage['name'] ?? null) : null;
            if (is_string($name) && isset($read[$name]) && self::gathers($stage)) {
                $gathered[$name] = true;
            }
        }

        return $gathered;
    }

    /**
     * Whether $stage is one whose agents answer under names of their own.
     *
     * @param array<array-key, mixed> $stage
     */
    public static function gathers(array $stage): bool
    {
        $names = array_map(static fn (mixed $task): ?string => $task instanceof WorkflowTask ? $task->name : null, is_array($stage['tasks'] ?? null) ? $stage['tasks'] : []);

        return ($stage['type'] ?? null) === 'parallel' && !isset($stage['loop']['accumulate']) && !in_array($stage['name'] ?? null, $names, true);
    }

    /**
     * @param list<string> $tokens
     * @param list<mixed> $list
     * @param array{reached: int, missing: int, excused: int} $count
     * @return bool whether a `*` met something to walk
     */
    private static function walk(mixed $node, array $tokens, bool $starred, array &$list, array &$count, bool $excused = false): bool
    {
        foreach ($tokens as $depth => $token) {
            $excused = $excused || (is_array($node) && in_array($node['status'] ?? null, self::NO_ANSWER, true));
            if ($token === '*' && is_array($node) && !array_key_exists('*', $node)) {
                foreach ($node as $entry) {
                    self::walk($entry, array_slice($tokens, $depth + 1), true, $list, $count, $excused);
                }

                return true;
            }
            if (!is_array($node) || !array_key_exists($token, $node)) {
                if ($starred) {
                    $count[$excused ? 'excused' : 'missing']++;
                }

                return $starred;
            }
            $node = $node[$token];
        }
        if ($node === null) {
            $count['missing']++;

            return $starred;
        }
        $count['reached']++;
        foreach (is_array($node) && array_is_list($node) ? $node : [$node] as $entry) {
            $list[] = $entry;
        }

        return $starred;
    }
}
