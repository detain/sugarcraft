<?php

declare(strict_types=1);

namespace SugarCraft\Code\Workflows;

use SugarCraft\Code\Workflows\Queue\QueueWave;

/**
 * What a resumed stage keeps of the pass that stopped inside it, in words: the
 * rounds of a loop, the stages of an included workflow, the items of a fan-out.
 */
final class PlanResumeInside
{
    private function __construct() {}

    /**
     * @param mixed $stage the first stage that is not carried
     * @param array<string, mixed> $prior the seed the resume starts from; `included` with the stages `carried` at each depth, of how many `stages`
     * @param array<string, mixed> $data the run's record
     * @param array<array-key, mixed> $context what the resume runs with
     * @return ?string to follow the stage's name; null when it starts over
     */
    public static function of(mixed $stage, array $prior, array $data, array $context): ?string
    {
        if (!\is_array($stage)) {
            return null;
        }
        $kept = [];
        $rounds = $prior['loopRound']['completedRounds'] ?? $prior['loopRound']['reviewFix']['rounds'] ?? null;
        if (\is_int($rounds) && $rounds > 0) {
            $kept[] = "after round {$rounds}";
        }
        $included = $prior['included'] ?? null;
        if (\is_int($included['carried'][0] ?? null) && ($included['begun'] ?? false) === true) {
            $kept[] = $included['carried'][0] === 0
                ? "inside the first stage of \"{$included['uses']}\""
                : "with {$included['carried'][0]} of {$included['stages']} stages of \"{$included['uses']}\" finished";
        }
        $items = self::items($stage, $prior, $data, $context);
        if ($items !== null) {
            $kept[] = $items;
        }

        return $kept === [] ? null : 'resumes ' . implode(', ', $kept);
    }

    /**
     * The items $stage had finished that its `from: {context: ...}` list no
     * longer holds as they were: changed, or gone.
     *
     * @param mixed $stage the stage the run stopped in
     * @param array<string, mixed> $prior the seed the resume starts from
     * @param array<array-key, mixed> $before the context the run had
     * @param array<array-key, mixed> $now the context of the resume
     * @return list<string> their names
     */
    public static function unmatched(mixed $stage, array $prior, array $before, array $now): array
    {
        $key = \is_array($stage) ? ($stage['from']['context'] ?? null) : null;
        $ledger = $prior['mapProgress'] ?? null;
        if (!\is_string($key) || !\is_array($ledger) || ($ledger['stage'] ?? null) !== ($stage['name'] ?? null) || !\is_string($ledger['hash'] ?? null)) {
            return [];
        }
        $list = static fn (mixed $value): array => \is_array($value) && array_is_list($value) ? FanOutSource::admitted($value, $stage['from']) : [];
        [$had, $has] = [$list($before[$key] ?? null), $list($now[$key] ?? null)];
        if (($stage['type'] ?? null) !== 'map') {
            // A parallel stage's rows are known by what the agent was asked;
            // the item it was asked about is the one at the same place.
            foreach (\is_array($ledger['items'] ?? null) ? $ledger['items'] : [] as $at => $row) {
                $ledger['items'][$at] = array_replace((array) $row, ['item' => MapItemLedger::itemIdentity($had[$at] ?? null)]);
            }
        }

        return MapItemLedger::unmatched($ledger, $has, $had);
    }

    /**
     * @param array<array-key, mixed> $stage
     * @param array<string, mixed> $prior
     * @param array<string, mixed> $data
     * @param array<array-key, mixed> $context
     */
    private static function items(array $stage, array $prior, array $data, array $context): ?string
    {
        $name = (string) ($stage['name'] ?? '');
        if (isset($stage['uses'])) {
            $settled = 0;
            foreach (QueueWave::included(\is_array($prior['dynamicWaves'] ?? null) ? $prior['dynamicWaves'] : []) as $wave) {
                $settled += $wave['included'] === $name ? \count(array_filter($wave['progress']['items'] ?? [], MapItemLedger::isSettled(...))) : 0;
            }

            return $settled === 0 ? null : "with {$settled} item" . ($settled === 1 ? '' : 's') . ' settled inside it';
        }
        $ledger = $prior['mapProgress'] ?? null;
        if (!\is_array($ledger) || !\is_array($ledger['items'] ?? null) || ($ledger['stage'] ?? null) !== $name) {
            return null;
        }
        $map = ($stage['type'] ?? null) === 'map';
        if (($ledger['hash'] ?? null) !== ($map ? FanOutIdentity::of($stage) : ParallelAgentLedger::FAN_OUT)) {
            return null;
        }
        $wave = $data['dynamicWaves'][$name] ?? [];
        $all = \is_array($wave) ? ($wave['items'] ?? $wave['paths'] ?? null) : null;
        $total = \is_array($all) ? \count($all) : (\is_array($stage['tasks'] ?? null) ? \count($stage['tasks']) : null);
        $list = $context[$stage['from']['context'] ?? ''] ?? null;
        if (\is_array($list) && array_is_list($list)) {
            $list = FanOutSource::admitted($list, $stage['from']);
            $total = \count($list);
            if ($map) {
                // The list may be another one now; what it no longer holds is not carried.
                $ledger = MapItemLedger::seed($ledger, $name, (int) ($ledger['stageIndex'] ?? 0), (int) ($ledger['round'] ?? 1), (string) $ledger['hash'], $list);
            }
        }
        $settled = \count(array_filter($ledger['items'], MapItemLedger::isSettled(...)));
        $begun = \count(array_filter($ledger['items'], static fn (mixed $row): bool => array_filter(
            MapItemLedger::priorSteps($row) ?? [],
            static fn (mixed $step): bool => \is_array($step) && (($step['status'] ?? null) === 'completed' || \is_array($step['rounds'] ?? null)),
        ) !== []));
        if ($settled === 0 && $begun === 0) {
            return null;
        }

        return "with {$settled}" . ($total === null ? '' : " of {$total}") . ' ' . ($map ? 'item' : 'agent') . (($total ?? $settled) === 1 ? '' : 's') . ' settled'
            . ($begun === 0 ? '' : " and {$begun} part done");
    }
}
