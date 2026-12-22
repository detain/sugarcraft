<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tui\Runs;

use SugarCraft\Code\Agents\Live\AgentLiveRegistry;
use SugarCraft\Code\Tui\AgentStrip;

/**
 * The rows of the run list: what the agents strip shows, in the order the
 * runs were started, with an agent's own agents right under it. Agents,
 * workflows and `/bg` and `/fork` sessions are all runs of the live registry,
 * so nothing here reads a file.
 */
final class RunListSource
{
    private function __construct()
    {
    }

    /**
     * @param array<string, true> $dismissed run ids the user took off the list
     *
     * @return list<RunEntry>
     */
    public static function entries(AgentLiveRegistry $live, array $dismissed, ?string $sessionId): array
    {
        $listed = [];
        foreach (AgentStrip::itemsFor($live, $dismissed, $sessionId) as $state) {
            $listed[$state->id] = $state;
        }
        $under = [];
        foreach ($listed as $id => $state) {
            $parent = (string) $state->parentAgentId;
            $under[$parent !== $id && isset($listed[$parent]) ? $parent : ''][] = $state;
        }

        // From a stack, not by recursion: how deep they nest is the frames' word.
        $entries = [];
        $next = array_map(static fn ($state): RunEntry => new RunEntry($state), array_reverse($under[''] ?? []));
        while ($next !== []) {
            $entry = array_pop($next);
            $entries[] = $entry;
            foreach (array_reverse($under[$entry->state->id] ?? []) as $child) {
                $next[] = new RunEntry($child, $entry->depth + 1);
            }
        }

        return $entries;
    }
}
