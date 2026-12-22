<?php

declare(strict_types=1);

namespace SugarCraft\Code\Workflows;

use SugarCraft\Code\Permissions\PermissionAction;
use SugarCraft\Code\Permissions\PermissionRule;
use SugarCraft\Code\Permissions\ReadOnlyCommands;
use SugarCraft\Code\ToolCall;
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
        $walk = static function (mixed $node, string $label) use (&$walk, &$findings, $root): void {
            if ($node instanceof WorkflowTask) {
                foreach (self::judge($node, $root) as $message) {
                    $findings[] = ['severity' => 'warning', 'stage' => $label, 'message' => $message];
                }

                return;
            }
            foreach (is_array($node) ? $node : [] as $key => $child) {
                $named = ($key !== 'tasks' && is_array($child) && is_string($child['name'] ?? null)) ? $label . '/' . $child['name'] : $label;
                $walk($child, $named);
            }
        };
        foreach ($workflow->stages as $stage) {
            $walk($stage, is_array($stage) ? (string) ($stage['name'] ?? 'unknown') : 'unknown');
        }

        return $findings;
    }

    /** @return list<string> */
    private static function judge(WorkflowTask $task, ?string $root): array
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
        $shell = array_values(array_filter($task->tools, static fn (string $tool): bool => PermissionRule::matchesToolName(WorkflowEngine::declaredToolName($tool), Bash::NAME)));

        if (count($commands) === 1 && $nothingElse && $task->outputSchema === null && $shell !== [] && count($shell) === count($task->tools)
            && (current($commands) || preg_match('/\b(?:run|execute)\s+(?:exactly\s+)?(?:one|a single)\s+command\b/i', $task->prompt) === 1)) {
            return [self::needsNoAgent((string) key($commands))];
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

    private static function needsNoAgent(string $command): string
    {
        $argv = preg_match('/[|&;<>$`"\'\\\\*?()#]/', (string) preg_replace('/\{\{[^{}]*\}\}|<[\w -]+>/', '', $command)) === 1
            ? ['bash', '-c', $command]
            : (preg_split('/\s+(?![^{}]*\}\}|[^<>]*>)/', $command) ?: [$command]);
        preg_match('/<[\w -]+>/', $command, $blank);

        return "the prompt has an agent run one fixed command. An agent can reword it, skip it or report its failure as an answer, and is paid for; a command stage runs it as written and fails when it exits non-zero. In place of prompt: and tools: write `type: command` and `command: "
            . json_encode($argv, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) . '`.'
            . ($blank === [] ? '' : " Put a {{token}} or a fixed value where {$blank[0]} stands; there is no agent to fill it in.");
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
        $call = new ToolCall(Bash::NAME, ['command' => $line]);
        foreach ($shell as $pattern) {
            if ((new PermissionRule($pattern, PermissionAction::Allow))->matches($call, true, $root)) {
                return null;
            }
        }
        $first = strtok($line, ' ');
        if ($shell === []) {
            // Without a shell in the list, `run` may be meant for another tool.
            return preg_match('/^[\w.\/-]+$/', (string) $first) === 1 && str_contains($line, ' ')
                ? "the prompt says to run `{$command}`, but tools: grants no Bash. Add \"Bash({$first} *)\" to tools:, or say which tool to use."
                : null;
        }
        // A grant that lets the agent read any file covers commands that only read.
        if (in_array('Read', $tools, true) && ReadOnlyCommands::autoAllows($line, $root)) {
            return null;
        }
        $words = preg_split('/\s+/', $line) ?: [];
        $rule = implode(' ', array_slice($words, 0, in_array($words[0] ?? '', ['git', 'composer', 'npm', 'docker', 'gh'], true) ? 2 : 1)) . ' *';

        return "the prompt says to run `{$command}`, which none of the Bash patterns in tools: allows (" . implode(', ', $shell) . "). Add \"Bash({$rule})\" to tools:. A line joined with | or && needs a pattern for each command in it.";
    }
}
