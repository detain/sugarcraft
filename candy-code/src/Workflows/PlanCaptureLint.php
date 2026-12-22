<?php

declare(strict_types=1);

namespace SugarCraft\Code\Workflows;

/**
 * Whether the stage a `{{<stage>.capture}}` names has a file by the time it is
 * read. Only a whole stage of the plan has one, once it has settled: a step of
 * a map or pipeline and one agent of several have an output and no file.
 *
 * An error, as for `{{<stage>.output}}`: the reader would get the braces. In a
 * command a name the plan does not know stays a warning, since braces are a
 * legal argument.
 */
final class PlanCaptureLint
{
    private function __construct() {}

    /** @return list<array{severity: string, stage: string, message: string}> */
    public static function findings(Workflow $workflow): array
    {
        $stages = [];
        $inner = [];
        $typed = [];
        foreach (array_values($workflow->stages) as $i => $stage) {
            if (is_array($stage)) {
                $stages[(string) ($stage['name'] ?? 'unknown')] ??= $i;
                self::names($stage, (string) ($stage['name'] ?? 'unknown'), $inner, $typed);
            }
        }

        $findings = [];
        foreach (array_values($workflow->stages) as $i => $stage) {
            if (!is_array($stage)) {
                continue;
            }
            $name = (string) ($stage['name'] ?? 'unknown');
            $own = is_string($stage['announce'] ?? null) ? $stage['announce'] : '';
            foreach (self::read([...PlanDataLint::texts($stage), $own]) as $read) {
                // Its own file is there for its announcement and, in a loop, from round 2 on.
                $before = $read === $name ? (is_array($stage['loop'] ?? null) || in_array($read, self::read([$own]), true) ? -1 : $i) : ($stages[$read] ?? null);
                if (isset($typed[$read]) || $read === 'item' || ($before !== null && $before < $i)) {
                    continue;
                }
                $where = $inner[$read] ?? null;
                $right = PlanTokenLint::corrected("{$read}.capture", array_map('strval', array_keys(array_filter($stages, static fn (int $at): bool => $at < $i))), []);
                $findings[] = [
                    'severity' => $before === null && $where === null && !in_array($read, self::read(self::prompts($stage)), true) ? 'warning' : 'error',
                    'stage' => $name,
                    'message' => "{{{$read}.capture}} " . match (true) {
                        $before === $i => 'is read by the stage it belongs to, which has written no file yet, so the braces are passed on as they are.',
                        $before !== null => 'names a stage that runs only after this one, so there is no file yet and the braces are passed on as they are.',
                        $where !== null => "names a part of the stage \"{$where}\", and only a whole stage has a file. "
                            . ($where === $name ? "Read {{{$read}.output}}." : "Write {{{$where}.capture}}."),
                        default => 'names no stage of this plan, so there is no file and the braces are passed on as they are.' . ($right === null ? '' : " Did you mean {$right}?"),
                    },
                ];
            }
        }

        return $findings;
    }

    /**
     * @param list<string> $texts
     * @return list<string> the names whose capture $texts read
     */
    private static function read(array $texts): array
    {
        return array_map('strval', array_keys(RunTokens::capturesRead($texts)));
    }

    /**
     * What agents of $node are asked, without the words of its commands.
     *
     * @return list<string>
     */
    private static function prompts(mixed $node): array
    {
        if ($node instanceof WorkflowTask) {
            return [$node->prompt];
        }

        return array_merge(...array_values(array_map(self::prompts(...), is_array($node) ? $node : [])), ...[[]]);
    }

    /**
     * The steps and agents inside $stage, and every name whose typed answer
     * may have a member called `capture`, which is what the token then reads.
     *
     * @param array<string, string> $inner name => the stage it is in
     * @param array<string, true> $typed
     */
    private static function names(mixed $node, string $stage, array &$inner, array &$typed, ?string $around = null): void
    {
        if ($node instanceof WorkflowTask) {
            $name = $node->name !== null && $node->name !== '' ? $node->name : null;
            if ($name !== null && $name !== $stage) {
                $inner[$name] ??= $stage;
            }
            if (isset($node->outputSchema['properties']['capture'])) {
                $typed[$name ?? $around ?? $stage] = true;
            }

            return;
        }
        if (!is_array($node)) {
            return;
        }
        $name = is_string($node['name'] ?? null) ? $node['name'] : $around;
        if ($name !== null && $name !== $stage) {
            $inner[$name] ??= $stage;
        }
        foreach ($node as $child) {
            self::names($child, $stage, $inner, $typed, $name);
        }
    }
}
