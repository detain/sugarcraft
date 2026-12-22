<?php

declare(strict_types=1);

namespace SugarCraft\Code\Workflows;

use SugarCraft\Code\Agents\ScopedBashGrant;
use SugarCraft\Code\Hooks\BuiltIn\ProtectFilesHook;
use SugarCraft\Code\Permissions\PermissionRule;
use SugarCraft\Code\Tools\BuiltIn\Bash;

/**
 * Commands a prompt tells its agent to run, held against what the agent may
 * run and against whether an agent is needed at all.
 *
 * Warnings only: a prompt is prose, and what is read out of it is a guess.
 * Only a command that directly follows an imperative "run" or "execute" counts,
 * so one that is merely mentioned, or forbidden, says nothing.
 */
final class PlanPromptLint
{
    /**
     * An order to the agent: `run` where a sentence, a line or a clause
     * starts, not in the middle of one ("when users run `x`", "the CI will
     * run `x`", "in the last run: x"). Then the command: in backticks, or
     * after a colon up to where the sentence ends.
     */
    private const COMMAND = '/(?:^|[.;:!?,)]\s+|\n\s*(?:[-*]|\d+[.)])?\s*|\bthen\s+)'
        . '(?:(?:first|then|and|now|next|finally|afterwards|please|always|also|just|you (?:must|should|have to|need to))[,:]?\s+)*(?:run|execute)\b'
        . '(?<between>(?:\s+(?:exactly|only|just|first|then|this|the|one|single|following|command))*)'
        . '\s*(?::\s*)?(?:`(?<quoted>[^`\n]+)`|(?<=:)\s*(?<=[:\s])(?<bare>[a-z.\/~][^`\n]*?)(?=\s+and\s+(?:answer|report|return|reply|output|print|give|then|stop)\b|[.;,]?\s*(?:\n|$)|[.;]\s))/i';

    /** A sentence before the command that sets no task of its own. */
    private const PREAMBLE = '/^(?:(?:you|the|this|a|an|it|your|its)\b|\{\{)/i';

    /** A sentence after the command that only hands on what the command said. */
    private const HAND_ON = '/^(?:(?:and|then|also)\s+|(?:if|when|on)\b[^,]*,\s*)*(?:(?:answer|report|return|reply|output|print|give|show|repeat)\b.*\b(?:verbatim|stdout|stderr|output|exit (?:code|status))\b.*|stop\b.*|(?:do not|don\'t|never|no|nothing|decide nothing)\b.*|\{\{[^{}]*\}\})$/is';

    /** Words that ask for more than handing on. */
    private const JUDGES = '/\b(?:summar\w*|explain\w*|why|which|whether|decide which|fix|analy[sz]e\w*|review|compare|find|list|count)\b/i';

    /** @return list<array{severity: string, stage: string, message: string}> */
    public static function findings(Workflow $workflow, ?string $root = null): array
    {
        $findings = [];
        // $place is the stage or map step whose one task $node is: what a
        // command could stand in for. Null for a lane, a reviewer or a verifier.
        $before = [];
        $walk = static function (mixed $node, string $label, ?array $place = null) use (&$walk, &$findings, &$before, $root): void {
            if ($node instanceof WorkflowTask) {
                foreach (self::judge($node, $root, $place, $before) as $message) {
                    $findings[] = ['severity' => 'warning', 'stage' => $label, 'message' => $message];
                }

                return;
            }
            foreach (is_array($node) ? $node : [] as $key => $child) {
                $named = ($key !== 'tasks' && is_array($child) && is_string($child['name'] ?? null)) ? $label . '/' . $child['name'] : $label;
                $whole = is_array($node) && isset($node['tasks']) ? $node : $place;
                $alone = $whole !== null && ($whole['type'] ?? 'stage') === 'stage' && count($whole['tasks'] ?? []) === 1;
                $walk($child, $named, $alone ? $whole : null);
            }
        };
        foreach ($workflow->stages as $stage) {
            $walk($stage, is_array($stage) ? (string) ($stage['name'] ?? 'unknown') : 'unknown');
            if (is_array($stage) && is_string($stage['name'] ?? null)) {
                $before[$stage['name']] = ($stage['capture'] ?? false) !== false;
            }
        }

        return $findings;
    }

    /**
     * @param ?array<array-key, mixed> $place
     * @param array<array-key, bool> $before the stages that ran before, each with whether it is captured
     * @return list<string>
     */
    private static function judge(WorkflowTask $task, ?string $root, ?array $place, array $before): array
    {
        $nothingElse = false;
        $commands = self::orders($task, $nothingElse);
        if ($commands === []) {
            return [];
        }
        $shell = array_values(array_filter($task->tools, static fn (string $tool): bool => PermissionRule::matchesToolName(WorkflowEngine::declaredToolName($tool), Bash::NAME)));

        if (count($commands) === 1 && $nothingElse && $task->outputSchema === null && $shell !== [] && count($shell) === count($task->tools)
            && (current($commands) || preg_match('/\b(?:run|execute)\s+(?:exactly\s+)?(?:one|a single)\s+command\b/i', $task->prompt) === 1)) {
            // An agent can ask about such a line and a command stage cannot.
            return !(new ProtectFilesHook())->execute(CommandStageRunner::callOf(RunTokens::sample((string) key($commands)), $root))->permitsExecution() ? [] : [self::needsNoAgent((string) key($commands), $task, $place, $before)];
        }

        $messages = [];
        foreach (array_keys($commands) as $command) {
            $refused = self::refused((string) $command, $task->tools, $shell, $root);
            if ($refused !== null) {
                $messages[] = $refused;
            }
        }

        return $messages;
    }

    /**
     * The commands the prompt orders its agent to run, each with whether it
     * is said to be the only one.
     *
     * @param bool $nothingElse set to whether the prompt asks for no more than what the first of them prints
     * @return array<array-key, bool>
     */
    public static function orders(WorkflowTask $task, bool &$nothingElse = false): array
    {
        if (preg_match_all(self::COMMAND, $task->prompt, $found, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL | PREG_OFFSET_CAPTURE) < 1) {
            return [];
        }
        $commands = [];
        foreach ($found as $match) {
            $command = trim((string) ($match['quoted'][0] ?? $match['bare'][0]));
            if ($command !== '') {
                $commands[$command] = preg_match('/\b(?:exactly|only|one|single)\b/i', (string) $match['between'][0]) === 1;
            }
        }
        $nothingElse = self::onlyHandsOn(substr($task->prompt, 0, $found[0][0][1]), substr($task->prompt, $found[0][0][1] + \strlen((string) $found[0][0][0])));

        return $commands;
    }

    /** Whether a prompt with $before and $after around its command asks for no more than what the command prints. */
    private static function onlyHandsOn(string $before, string $after): bool
    {
        foreach ([[self::PREAMBLE, $before], [self::HAND_ON, $after]] as [$allowed, $text]) {
            foreach (preg_split('/(?<=[.;!?])\s+|\n+/', $text) ?: [] as $sentence) {
                $sentence = trim($sentence, " \t\r\n.;,!");
                if ($sentence !== '' && (preg_match($allowed, $sentence) !== 1 || ($text === $after && preg_match(self::JUDGES, $sentence) === 1))) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * The stage whose capture the agent is to find the path of: the captured
     * one whose output the prompt reads, else the last captured one.
     *
     * @param array<array-key, bool> $before
     */
    private static function capturedStage(string $prompt, array $before): ?string
    {
        $captured = array_map('strval', array_keys(array_filter($before)));
        foreach ($captured as $stage) {
            if (str_contains($prompt, "{{{$stage}.output}}")) {
                return $stage;
            }
        }

        return $captured === [] ? null : $captured[count($captured) - 1];
    }

    /**
     * @param ?array<array-key, mixed> $place
     * @param array<array-key, bool> $before
     */
    private static function needsNoAgent(string $command, WorkflowTask $task, ?array $place, array $before): string
    {
        $why = 'the prompt has an agent run one fixed command. An agent can reword it, skip it or report its failure as an answer, and is paid for; a command stage runs it as written and fails when it exits non-zero.';
        $captured = preg_match('/<[\w -]*(?:path|file|capture)[\w -]*>/i', $command, $blank) === 1 ? self::capturedStage($task->prompt, $before) : null;
        if ($captured !== null) {
            $command = str_replace($blank[0], "{{{$captured}.capture}}", $command);
            $why .= " {{{$captured}.capture}} is the path of the file the stage \"{$captured}\" is captured to.";
        }
        if (preg_match('/<[\w -]+>/', $command, $blank) === 1) {
            return "{$why} This one cannot be a command stage yet, because the plan does not say what {$blank[0]} is: a word of a command can be an earlier stage's whole output ({{name.output}}), the path of a file with it ({{name.capture}}), a member of its JSON answer ({{name.member}}) or a value of the context ({{key}}). Have the program find it, use a fixed value, or have an earlier stage answer it.";
        }
        $argv = CommandStart::argv($command);
        $stage = ['name' => $place['name'] ?? $task->name ?? 'run', 'type' => 'command', 'command' => $argv]
            + ($task->timeout === null ? [] : ['timeout' => $task->timeout]);
        $line = json_encode($stage, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        $lost = self::agentKeys($task, $place ?? []);

        return $why . ($place === null ? ' A command can only be a stage or a map step of its own, so take it out of this one and write' : ' Write the whole stage as') . " `- {$line}`"
            . (isset($place['when']) ? ' and keep its when:' : '') . '. A command stage takes none of these keys: ' . implode(', ', $lost) . '.';
    }

    /**
     * The keys a task carries that mean nothing without an agent.
     *
     * @param array<array-key, mixed> $place
     * @return list<string>
     */
    private static function agentKeys(WorkflowTask $task, array $place): array
    {
        $unset = new WorkflowTask('', '');
        $names = ['agentType' => 'agent', 'toolsSet' => 'tools'];
        $keys = [];
        foreach (get_object_vars($task) as $property => $value) {
            $key = $names[$property] ?? $property;
            // `agent` has a default that cannot be told from one that was written.
            if (!in_array($property, ['agentType', 'name', 'timeout'], true) && $value !== $unset->$property) {
                $keys[$key] = $key;
            }
        }
        foreach (['capture', 'cache', 'loop'] as $key) {
            if (isset($place[$key])) {
                $keys[$key] = $key;
            }
        }

        return array_values($keys);
    }

    /**
     * @param list<string> $tools
     * @param list<string> $shell the entries of $tools that grant Bash
     */
    private static function refused(string $command, array $tools, array $shell, ?string $root): ?string
    {
        if ($tools === [] || in_array(true, array_map(static fn (string $tool): bool => !str_contains($tool, '('), $shell), true)) {
            return null;
        }
        // What the agent will fill in is a word like any other to a pattern.
        $line = trim((string) preg_replace('/\{\{[^{}]*\}\}|<[^<>|&;]+>|…|\.\.\.$/u', 'x', $command));
        $known = array_filter($tools, static fn (string $tool): bool => PermissionRule::patternRejectionReason($tool) === null);
        $grant = ScopedBashGrant::from($known, []);
        if ($grant?->covers($line, $root) === true) {
            return null;
        }
        if ($shell === []) {
            // Without a shell in the list, `run` may be meant for another tool.
            return preg_match('/^[\w.\/-]+ /', $line) === 1
                ? "the prompt says to run `{$command}`, but tools: grants no Bash. " . self::missing($line, null, $root) . ', or say which tool to use.'
                : null;
        }

        return "the prompt says to run `{$command}`, which none of the Bash patterns in tools: allows (" . implode(', ', $shell) . '). ' . self::missing($line, $grant, $root) . '.';
    }

    /** What to add to `tools:` so that $line may run. */
    private static function missing(string $line, ?ScopedBashGrant $grant, ?string $root): string
    {
        $patterns = CommandRule::patterns($line, $grant, $root);

        return $patterns === null || $patterns === []
            ? 'No Bash pattern can allow that line, so add "Bash" to tools:'
            : 'Add "' . implode('" and "', $patterns) . '" to tools:';
    }
}
