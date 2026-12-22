<?php

declare(strict_types=1);

namespace SugarCraft\Code\Workflows;

use SugarCraft\Code\Agents\ScopedBashGrant;
use SugarCraft\Code\Agents\SubAgent;

/**
 * The commands a run's agents were refused because their own `tools:` does not
 * list them, counted per stage, and what to add.
 *
 * An agent that is refused tries something else, so nothing fails: the run
 * only gets slower and dearer, one refusal at a time, and nobody is told. Which
 * commands an agent will want is not in the plan either, so no lint can say it
 * before the run. The run itself can say it for the next one.
 *
 * Agents run in processes of their own, so each refusal is a line in the
 * run's {@see WorkflowProgressJournal} and is counted from there.
 */
final class RefusedCommands
{
    /** Fewer in a stage are an agent finding its way. */
    private const WORTH_SAYING = 3;

    private const PATTERNS_NAMED = 6;

    private const READ_BYTES = 262_144;

    private function __construct() {}

    /**
     * The patterns that would let $agent run $command, when $answer is the
     * refusal of its own grant; null when it is not, [] when no pattern could.
     *
     * @return ?list<string>
     */
    public static function patterns(SubAgent $agent, string $command, string $answer, ?string $root): ?array
    {
        $grant = str_contains($answer, "is outside the tool grant agent \"{$agent->agent->name}\" declares")
            ? ScopedBashGrant::from($agent->agent->tools, $agent->agent->disallowedTools, $agent->agent->bashPatternsOnly)
            : null;

        return $grant === null ? null : (CommandRule::patterns($command, $grant, $root) ?? []);
    }

    /**
     * What to tell the user of the newest leg in the journal at $path, a line
     * for each stage.
     *
     * @return list<array{stage: string, line: string}>
     */
    public static function advice(string $path): array
    {
        $calls = [];
        $counts = [];
        $cursor = WorkflowJournalCursor::fromOldest($path);
        do {
            $before = $cursor->consumed();
            foreach ($cursor->read(self::READ_BYTES) as $event) {
                $kind = $event['e'] ?? null;
                if ($kind === WorkflowProgressJournal::E_RUN && ($event['carried'] ?? null) !== true) {
                    [$calls, $counts] = [[], []];
                } elseif ($kind === WorkflowProgressJournal::E_REFUSED && \is_string($event['stage'] ?? null)) {
                    $stage = $event['stage'];
                    $calls[$stage] = ($calls[$stage] ?? 0) + 1;
                    foreach (\is_array($event['patterns'] ?? null) ? $event['patterns'] : [] as $pattern) {
                        if (\is_string($pattern)) {
                            $counts[$stage][$pattern] = ($counts[$stage][$pattern] ?? 0) + 1;
                        }
                    }
                }
            }
        } while ($cursor->consumed() !== $before);

        $advice = [];
        foreach ($calls as $stage => $count) {
            if ($count < self::WORTH_SAYING) {
                continue;
            }
            $patterns = $counts[$stage] ?? [];
            arsort($patterns);
            $most = array_key_first($patterns);
            $advice[] = ['stage' => (string) $stage, 'line' => "Stage '{$stage}': {$count} Bash calls were refused because its tools: does not allow them" . ($most === null
                ? ', none of them a line a pattern could allow ($(...), a background & or a file written with >). Say in the prompt to do without.'
                : ", {$patterns[$most]} of them for {$most}. If its agents may run them, add to tools: \""
                    . implode('", "', \array_slice(array_keys($patterns), 0, self::PATTERNS_NAMED)) . '".')];
        }

        return $advice;
    }
}
