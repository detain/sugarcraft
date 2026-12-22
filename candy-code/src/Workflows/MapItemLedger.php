<?php

declare(strict_types=1);

namespace SugarCraft\Code\Workflows;

use SugarCraft\Code\Context\Utf8Scrub;

/**
 * The item-level resume credit of a `type: map` stage: a ledger of every
 * settled (or partly settled) item that rides the run record, so a pause, a
 * crash or a `resumeFrom` carries finished items whole and continues an
 * unfinished one at its first step whose declaration is unchanged.
 *
 * WHY a ledger and not a re-run: map steps are often side-effecting (an
 * implementer that pushed, a writer that booked a queue row), and a resume
 * that re-dispatched them would repeat the side effect.
 *
 * Shape, as stored on the record:
 *
 *     {stage, stageIndex, round, hash, items: {index: {key, index, item,
 *      status, steps: {name: {status, output, data?, votes?, hash, typedKey?}},
 *      error?}}}
 *
 * `hash` is the fan-out identity ({@see FanOutIdentity}),
 * `item` the identity of the item value, and each step's `hash` its own
 * declaration — the stage-level cache law, one and two floors lower. Like
 * the stages of an edited plan, the steps carry as a prefix: the first one that
 * runs again runs every later one again ({@see stepsStanding()}). The
 * `hash`, `item`, `typedKey`, `rounds` and `agentRows` fields are ledger-only: {@see publishedRow()}
 * strips them, so the stage's JSON document is byte-identical to a run
 * that never paused.
 *
 * WHAT SURVIVES A KILL, by where it lands ({@see ItemJournal} has the file it
 * is written to; {@see Queue\QueueWave} has a queue map's board):
 *
 * - Inside a step: the item's earlier steps. The step itself runs again.
 * - After a step settled: the step. Its row is written before the next starts.
 * - After an item settled: the item, whole. Its outcome is written before
 *   anything else (the plan board, the next item) sees it.
 * - Inside a parallel step: the agents that had answered (`agentRows`, one
 *   {@see ParallelAgentLedger::row()} each).
 * - Inside a review-fix step: the rounds {@see ReviewFix\ReviewFixState} keeps.
 *
 * Pure functions only; the engine owns the live slot and its persistence.
 */
final class MapItemLedger
{
    /** Ledger-only fields of an item row. */
    private const ITEM_LEDGER_FIELDS = ['item'];

    /** Ledger-only fields of a step row. */
    private const STEP_LEDGER_FIELDS = ['hash', 'typedKey', 'rounds', 'agentRows'];

    private function __construct()
    {
    }

    /**
     * A fresh ledger for a map stage about to run, seeded with the usable
     * rows of a stored one. A stored ledger for another stage, index, round
     * or fan-out is dropped whole. A row follows its item's value: to the same
     * index when the item is still there, else to wherever the list has it now
     * (each row once), and is dropped alone when the list no longer has it.
     *
     * @param list<mixed> $items the stage's materialized items, in order
     * @return array{stage: string, stageIndex: int, round: int, hash: string, items: array<int, array<string, mixed>>}
     */
    public static function seed(mixed $stored, string $stageName, int $stageIndex, int $round, string $fanOutHash, array $items): array
    {
        return self::matched($stored, $stageName, $stageIndex, $round, $fanOutHash, $items)[0];
    }

    /**
     * The items that start over because they were changed: each stands where one
     * was that the stopped run had begun, known by its key or else by its place,
     * and is not the same any more. The parameters are those of {@see seed()}.
     *
     * @param list<mixed> $items
     * @param list<?string> $keys the items' keys
     * @return array<int, list<string>> by index, the steps that had been done for the old one
     */
    public static function startedOver(mixed $stored, string $stageName, int $stageIndex, int $round, string $fanOutHash, array $items, array $keys): array
    {
        if (!is_array($stored) || !is_array($stored['items'] ?? null) || $stored['items'] === []) {
            return [];
        }
        [$ledger, $left] = self::matched($stored, $stageName, $stageIndex, $round, $fanOutHash, $items);
        $over = [];
        foreach ($left as $rows) {
            foreach ($rows as $at => $row) {
                $steps = self::stepsBegun($row);
                $index = is_string($row['key'] ?? null) ? array_search($row['key'], $keys, true) : $at;
                if ($steps !== [] && is_int($index) && array_key_exists($index, $items) && !isset($ledger['items'][$index])) {
                    $over[$index] = $steps;
                }
            }
        }
        ksort($over);

        return $over;
    }

    /**
     * The steps of an unfinished item that were done, whole or in part, so that
     * it goes on instead of starting over.
     *
     * @return list<string> their names
     */
    public static function stepsBegun(mixed $row): array
    {
        return array_map('strval', array_keys(array_filter(
            self::priorSteps($row) ?? [],
            static fn (mixed $step): bool => is_array($step) && (($step['status'] ?? null) === 'completed' || is_array($step['rounds'] ?? null) || ($step['agentRows'] ?? []) !== []),
        )));
    }

    /**
     * @param list<mixed> $items
     * @return array{0: array{stage: string, stageIndex: int, round: int, hash: string, items: array<int, array<string, mixed>>}, 1: array<array-key, array<int, array<string, mixed>>>}
     *         the ledger of {@see seed()}, and by item and old index the stored rows that none of $items took
     */
    private static function matched(mixed $stored, string $stageName, int $stageIndex, int $round, string $fanOutHash, array $items): array
    {
        $ledger = ['stage' => $stageName, 'stageIndex' => $stageIndex, 'round' => $round, 'hash' => $fanOutHash, 'items' => []];
        if (!is_array($stored)
            || ($stored['stage'] ?? null) !== $stageName
            || ($stored['stageIndex'] ?? null) !== $stageIndex
            || (int) ($stored['round'] ?? 1) !== $round
            || ($stored['hash'] ?? null) !== $fanOutHash
            || !is_array($stored['items'] ?? null)
        ) {
            return [$ledger, []];
        }

        $rows = [];
        foreach ($stored['items'] as $index => $row) {
            if ((is_int($index) || ctype_digit($index)) && is_array($row) && is_string($row['item'] ?? null) && $row['item'] !== '') {
                $rows[$row['item']][(int) $index] = $row;
            }
        }
        $identities = array_map(self::itemIdentity(...), $items);
        foreach ($items as $index => $item) {
            // A row an older version wrote is known by the order its members had.
            $older = self::orderedIdentity($item);
            if ($older !== $identities[$index] && isset($rows[$older])) {
                foreach ($rows[$older] as $at => $row) {
                    $rows[$identities[$index]][$at] ??= array_replace($row, ['item' => $identities[$index]]);
                }
                unset($rows[$older]);
            }
        }
        $moved = [];
        foreach ($identities as $index => $identity) {
            if (isset($rows[$identity][$index])) {
                $ledger['items'][$index] = $rows[$identity][$index];
                unset($rows[$identity][$index]);
            } else {
                $moved[] = $index;
            }
        }
        foreach ($moved as $index) {
            $left = $rows[$identities[$index]] ?? [];
            if ($left !== []) {
                $at = array_key_first($left);
                $row = $left[$at];
                unset($rows[$identities[$index]][$at]);
                $ledger['items'][$index] = array_key_exists('index', $row) ? array_replace($row, ['index' => $index]) : $row;
            }
        }
        ksort($ledger['items']);

        return [$ledger, $rows];
    }

    /**
     * The identity of one item value: a changed value earns no credit, the
     * order an object's members are written in is no change. A byte
     * that is not UTF-8 counts as what the run record puts in its place
     * ({@see Utf8Scrub}), so a board row read back from it is the same item. A
     * text, such as a file name, is its own bytes: a resume reads it from the
     * disk, and two names that differ in such a byte are two files.
     */
    public static function itemIdentity(mixed $item): string
    {
        return self::orderedIdentity(self::sorted($item));
    }

    /** $value with the members of every object in it in one order. */
    private static function sorted(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        if (!array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return array_map(self::sorted(...), $value);
    }

    /** The identity older versions gave an item, in which the order of its members counts. */
    private static function orderedIdentity(mixed $item): string
    {
        if (is_string($item) && !mb_check_encoding($item, 'UTF-8')) {
            return hash('sha256', $item);
        }
        if (is_array($item)) {
            array_walk_recursive($item, static function (mixed &$value): void {
                $value = is_string($value) ? Utf8Scrub::clean($value) : $value;
            });
        }
        try {
            return hash('sha256', json_encode($item, JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR));
        } catch (\JsonException) {
            return '';
        }
    }

    /**
     * The settled rows of $ledger that belong to none of $items, by what
     * people know them as: their key, their text, else their place.
     *
     * @param array<array-key, mixed> $ledger an item ledger as recorded
     * @param list<mixed> $items the list as it is now
     * @param list<mixed> $before the list the rows were made from
     * @return list<string>
     */
    public static function unmatched(array $ledger, array $items, array $before): array
    {
        $rows = array_filter(is_array($ledger['items'] ?? null) ? $ledger['items'] : [], self::isSettled(...));
        $kept = self::seed(['items' => $rows] + $ledger, (string) $ledger['stage'], (int) ($ledger['stageIndex'] ?? 0), (int) ($ledger['round'] ?? 1), (string) $ledger['hash'], $items);
        $left = [];
        foreach ($kept['items'] as $row) {
            $left[(string) $row['item']] = ($left[(string) $row['item']] ?? 0) + 1;
        }
        $lost = [];
        foreach ($rows as $index => $row) {
            $item = $before[$index] ?? null;
            $identity = (string) ($row['item'] ?? '');
            if ($item !== null && $identity === self::orderedIdentity($item)) {
                $identity = self::itemIdentity($item);
            }
            if (($left[$identity] ?? 0) > 0) {
                $left[$identity]--;
                continue;
            }
            $lost[] = (string) ($row['key'] ?? FanOutSource::scalar($item) ?? 'item ' . ((int) $index + 1));
        }

        return $lost;
    }

    /** Whether a stored item row settled completed, so the item carries whole. */
    public static function isSettled(mixed $row): bool
    {
        return is_array($row) && ($row['status'] ?? null) === 'completed';
    }

    /**
     * An item row that never got its settle although every one of $steps is on
     * it, completed under its present declaration or skipped: the same row,
     * settled. Null for any other row.
     *
     * @param array<array-key, mixed> $steps the stage's step declarations by name
     * @param \Closure(mixed): string $hash the identity of one declaration
     * @return ?array<string, mixed>
     */
    public static function finishedBySteps(mixed $row, array $steps, \Closure $hash): ?array
    {
        $recorded = self::priorSteps($row);
        if (!is_array($row) || $recorded === null) {
            return null;
        }
        foreach ($steps as $name => $step) {
            if (($recorded[$name]['status'] ?? null) !== 'skipped' && self::carriedStep($recorded, (string) $name, $hash($step)) === null) {
                return null;
            }
        }
        unset($row['error']);

        return array_replace($row, ['status' => 'completed']);
    }

    /**
     * The published row of item $index of $stage when $ledger holds it
     * finished: settled, or with every step done and only its settle lost.
     *
     * @param mixed $ledger an item ledger as recorded
     * @param array<array-key, mixed> $steps the declarations it ran under
     * @param \Closure(mixed): string $hash the identity of one declaration
     * @return ?array<string, mixed>
     */
    public static function finishedRow(mixed $ledger, string $stage, int $index, mixed $item, array $steps, \Closure $hash): ?array
    {
        $row = is_array($ledger) && ($ledger['stage'] ?? null) === $stage && is_array($ledger['items'] ?? null) ? ($ledger['items'][$index] ?? null) : null;
        if (!is_array($row) || !is_string($row['item'] ?? null) || $row['item'] === '' || !in_array($row['item'], [self::itemIdentity($item), self::orderedIdentity($item)], true)) {
            return null;
        }
        $settled = self::isSettled($row) ? $row : self::finishedBySteps($row, array_column($steps, null, 'name'), $hash);

        return $settled === null ? null : self::publishedRow($settled);
    }

    /**
     * The settled step rows of an unfinished item, for the chain to carry the
     * ones whose declaration is unchanged; null for a settled or absent row.
     *
     * @return array<string, mixed>|null
     */
    public static function priorSteps(mixed $row): ?array
    {
        if (!is_array($row) || self::isSettled($row) || !is_array($row['steps'] ?? null)) {
            return null;
        }

        return $row['steps'];
    }

    /**
     * $priorSteps while the chain still follows them, null from the first
     * place it does not: a step added, removed, moved, or skipped by one pass
     * and not by the other. A later step's row answers what the steps before
     * it said, so it stands only behind the same ones.
     *
     * @param array<string, mixed>|null $priorSteps
     * @return array<string, mixed>|null
     */
    public static function stepsStanding(?array $priorSteps, int $position, string $name, bool $skipped): ?array
    {
        if ($priorSteps === null || (string) (array_keys($priorSteps)[$position] ?? '') !== $name) {
            return null;
        }

        return (($priorSteps[$name]['status'] ?? null) === 'skipped') === $skipped ? $priorSteps : null;
    }

    /**
     * A step row from a previous pass, when its declaration is unchanged and
     * it completed, or failed and is optional; null when the step must dispatch.
     *
     * @param array<string, mixed>|null $priorSteps
     * @return array<string, mixed>|null
     */
    public static function carriedStep(?array $priorSteps, string $name, string $stepHash): ?array
    {
        $prior = $priorSteps[$name] ?? null;
        if (!is_array($prior) || (($prior['status'] ?? null) !== 'completed' && !self::isTolerated($prior)) || !is_string($prior['hash'] ?? null) || $stepHash === '') {
            return null;
        }

        return hash_equals($prior['hash'], $stepHash) ? $prior : null;
    }

    /** Whether a step row is the failure of an `optional` step, which its item went on from. */
    public static function isTolerated(mixed $row): bool
    {
        return is_array($row) && ($row['status'] ?? null) === 'failed' && ($row['optional'] ?? false) === true;
    }

    /**
     * A carried step's outputs restored onto the item context, as the live
     * dispatch would have left them: `{{<step>.output}}`, `{{<step>.votes}}`
     * and the typed row that `{{<step>.<pointer>}}` reads.
     *
     * @param array<array-key, mixed> $context
     * @param array<string, mixed> $prior
     * @return array<array-key, mixed>
     */
    public static function restoreStep(array $context, string $name, array $prior): array
    {
        $output = is_string($prior['output'] ?? null) ? $prior['output'] : '';
        $context[$name . '.output'] = $output;
        if (array_key_exists('votes', $prior)) {
            $context[$name . '.votes'] = json_encode($prior['votes'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '[]';
        }
        if (is_array($prior['agents'] ?? null)) {
            return self::restoreAgents($context, $name, $prior);
        }
        $key = $prior['typedKey'] ?? null;
        if (is_string($key) && $key !== '') {
            $results = is_array($context[WorkflowEngine::RESULTS_CONTEXT_KEY] ?? null) ? $context[WorkflowEngine::RESULTS_CONTEXT_KEY] : [];
            $results[$key] = $output;
            $context[WorkflowEngine::RESULTS_CONTEXT_KEY] = $results;
            if (is_array($prior['data'] ?? null)) {
                $typed = is_array($context[WorkflowEngine::TYPED_RESULTS_CONTEXT_KEY] ?? null) ? $context[WorkflowEngine::TYPED_RESULTS_CONTEXT_KEY] : [];
                $encoded = json_encode($prior['data']);
                if (is_string($encoded)) {
                    $typed[$key] = $encoded;
                    $context[WorkflowEngine::TYPED_RESULTS_CONTEXT_KEY] = $typed;
                }
            }
        }

        return $context;
    }

    /**
     * The same for a parallel step: each agent under its own name, the typed
     * answers of all under the step's, and `{{<step>.failed}}`. A name whose
     * agent failed reads as empty.
     *
     * @param array<array-key, mixed> $context
     * @param array<string, mixed> $prior
     * @return array<array-key, mixed>
     */
    private static function restoreAgents(array $context, string $name, array $prior): array
    {
        $rows = static fn (string $key): array => is_array($context[$key] ?? null) ? $context[$key] : [];
        $results = $rows(WorkflowEngine::RESULTS_CONTEXT_KEY);
        $typed = $rows(WorkflowEngine::TYPED_RESULTS_CONTEXT_KEY);
        $absent = $rows(WorkflowEngine::ABSENT_CONTEXT_KEY);
        $failed = [];
        foreach ($prior['agents'] as $agent => $status) {
            unset($results[$agent], $typed[$agent], $absent[$agent]);
            if ($status !== 'completed') {
                $failed[] = (string) $agent;
                $absent[$agent] = true;
            }
        }
        foreach (is_array($prior['agentRows'] ?? null) ? $prior['agentRows'] : [] as $row) {
            if (is_array($row) && !isset($absent[$row['key'] ?? ''])) {
                $results[(string) ($row['key'] ?? '')] = (string) ($row['output'] ?? '');
            }
        }
        $data = is_array($prior['data'] ?? null) ? $prior['data'] : [];
        foreach ($data + ($data === [] ? [] : [$name => $data]) as $key => $answer) {
            $typed[$key] = (string) json_encode($answer);
        }
        $context[$name . '.failed'] = (string) json_encode($failed, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return [WorkflowEngine::RESULTS_CONTEXT_KEY => $results, WorkflowEngine::TYPED_RESULTS_CONTEXT_KEY => $typed, WorkflowEngine::ABSENT_CONTEXT_KEY => $absent] + $context;
    }

    /**
     * An item row as the stage document publishes it: the ledger-only fields
     * stripped from the row and from each of its step rows.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public static function publishedRow(array $row): array
    {
        foreach (self::ITEM_LEDGER_FIELDS as $field) {
            unset($row[$field]);
        }
        if (is_array($row['steps'] ?? null)) {
            $steps = [];
            foreach ($row['steps'] as $name => $step) {
                $steps[$name] = is_array($step) ? self::publishedStep($step) : $step;
            }
            $row['steps'] = $steps === [] ? new \stdClass() : $steps;
        }

        return $row;
    }

    /**
     * @param array<string, mixed> $step
     * @return array<string, mixed>
     */
    public static function publishedStep(array $step): array
    {
        foreach (self::STEP_LEDGER_FIELDS as $field) {
            unset($step[$field]);
        }

        return $step;
    }

    /**
     * The agents of a parallel step that an earlier pass recorded as done,
     * whether or not the step came to its end.
     *
     * @param ?array<string, mixed> $priorSteps
     * @return array<array-key, mixed>
     */
    public static function recordedAgents(?array $priorSteps, string $name): array
    {
        $rows = $priorSteps[$name]['agentRows'] ?? null;

        return is_array($rows) ? $rows : [];
    }

    /**
     * The recorded rounds of a review-fix step that stopped before its loop
     * reached a verdict: its ledger row, `running` when the run was killed or
     * `failed` when the loop was, carries the loop state, and the step's
     * declaration is unchanged. Null otherwise (the loop starts over).
     *
     * @param ?array<string, mixed> $priorSteps
     * @return ?array<string, mixed>
     */
    public static function recordedRounds(?array $priorSteps, string $name, string $hash): ?array
    {
        $row = $priorSteps[$name] ?? null;
        if (!is_array($row) || !in_array($row['status'] ?? null, ['running', 'failed'], true) || ($row['hash'] ?? null) !== $hash || !is_array($row['rounds'] ?? null)) {
            return null;
        }

        return $row['rounds'];
    }
}
