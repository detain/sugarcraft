<?php

declare(strict_types=1);

namespace SugarCraft\Code\Workflows;

use SugarCraft\Code\Workflows\Queue\QueueWave;

/**
 * What a resumed stage keeps of the pass that stopped inside it, in words: the
 * rounds of a loop, the items of a fan-out.
 */
final class PlanResumeInside
{
    private function __construct() {}

    /**
     * @param mixed $stage the first stage that is not carried
     * @param array<string, mixed> $prior the seed the resume starts from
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
        $items = self::items($stage, $prior, $data, $context);
        if ($items !== null) {
            $kept[] = $items;
        }

        return $kept === [] ? null : 'resumes ' . implode(', ', $kept);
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
            $total = min(\count($list), \is_int($stage['from']['max'] ?? null) ? $stage['from']['max'] : \PHP_INT_MAX);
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
