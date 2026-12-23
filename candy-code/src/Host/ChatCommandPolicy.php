<?php

declare(strict_types=1);

namespace SugarCraft\Code\Host;

use SugarCraft\Code\Host\Commands\CommandText;
use SugarCraft\Code\Host\Commands\GoalHostCommand;
use SugarCraft\Code\Host\Commands\McpAuthHostCommand;
use SugarCraft\Code\Host\Commands\SchedulesCommand;
use SugarCraft\Code\Host\Commands\ShellsCommand;
use SugarCraft\Code\ToolCall;

/**
 * What each built-in command needs when somebody types it in a chat, in one
 * place: nothing, a named approver, or the answer to the tool call it stands
 * for ({@see ChatTextJudge}).
 *
 * - {@see FREE}: it shows something, changes only this conversation, or starts
 *   a turn, whose own calls are judged as it makes them.
 * - A named approver: it changes permissions, saves settings that outlive the
 *   conversation, gives something outside it access, shows other
 *   conversations, or starts work that goes on by itself when its sender has
 *   left. Where a command also has a form that only shows, that form
 *   is free ({@see SHOWS}).
 * - A tool call: it does on its own what the model would need a tool for.
 *
 * What only the command itself can tell is judged there, and a command that
 * names a file, a workflow or somebody's work has to: a `~`, a default name or
 * a quote makes something else of a word than it says here. It asks its
 * {@see \SugarCraft\Code\Host\Commands\CommandContext} and uses the answer.
 *
 * Every form that is not known to be free takes the stricter side, and so does
 * a command this class has never heard of; `ChatCommandPolicyTest` fails when a
 * built-in is missing here.
 */
final class ChatCommandPolicy
{
    /** Commands anybody may type, in every form. */
    public const FREE = [
        'help', 'notices', 'status', 'doctor', 'sweep', 'pruning', 'compress', 'decompress', 'recompress', 'hooks',
        'newrule', 'compact', 'clear', 'budget', 'usage', 'instructions', 'init', 'branch', 'rename', 'review',
        'security-review', 'pr', 'btw', 'recap',
    ];

    /**
     * Commands whose other forms need a named approver, with the first words
     * of the forms that only show something ('' is the bare command).
     */
    public const SHOWS = [
        'model' => [''],
        'effort' => [''],
        'fast' => [''],
        'rendermode' => ['', '--help', '-h'],
        'output-style' => [''],
        'rules' => [''],
        'permissions' => ['', 'report', 'saved', 'explain'],
        'agents' => ['', 'list', 'tree', 'proposed', 'new'],
        'skills' => ['', 'installed', 'list', 'proposed', 'history'],
        'mcp' => ['', 'list'],
        // The command shows and ends what this conversation started, and says no more to a sender who is not named.
        'schedules' => ['', ...SchedulesCommand::READ_VERBS, ...SchedulesCommand::ENDING_VERBS],
        'loop' => [''],
        'goal' => [''],
        'grind' => [''],
        // The report names every conversation of this machine, and is saved.
        'insights' => [],
    ];

    /** Commands judged as a tool call, in some form or in every form. */
    public const CALLS = [
        'commit', 'diff', 'export', 'share', 'context', 'memory', 'rewind', 'undo', 'redo', 'websearch', 'generate',
        'workflow', 'bg', 'fork', 'handoff', 'tasks', 'shells', 'sendto', 'play',
    ];

    /**
     * Those of {@see SHOWS} whose other forms change nothing but the
     * conversation they are typed in. Where a person's policy lists commands
     * ({@see SessionAccess::commandRefusal()}), being listed is enough for them.
     */
    public const STAYS = ['model', 'effort', 'fast', 'permissions', 'loop', 'goal', 'grind'];

    private function __construct()
    {
    }

    /** Whether this class says anything about the built-in $name. */
    public static function classifies(string $name): bool
    {
        return \in_array($name, self::FREE, true) || isset(self::SHOWS[$name]) || \in_array($name, self::CALLS, true);
    }

    /**
     * Why the sender may not run $text, which dispatches to the built-in
     * $name, or null when they may. $listed says that their policy names the
     * command, which settles what is only about this conversation.
     */
    public static function refusal(string $name, string $text, ChatTextJudge $judge, bool $listed = false): ?string
    {
        if (\in_array($name, self::FREE, true)) {
            return null;
        }
        $words = $name === 'mcp' ? McpAuthHostCommand::arguments($text) : CommandText::words($text);
        $verb = strtolower($words[0] ?? '');
        if (!\in_array($name, self::CALLS, true)) {
            $shows = \in_array($verb, self::SHOWS[$name] ?? [], true)
                // The whole text, not its first word: `/goal stop the leak` sets one.
                || (($name === 'goal' || $name === 'grind') && GoalHostCommand::clears(CommandText::argument($text)))
                // `/agents <name>` shows that preset; the words that change something take a second one, or are known.
                || ($name === 'agents' && \count($words) === 1 && !\in_array($verb, ['use', 'accept', 'capabilities', 'handoff'], true));

            return $shows || ($listed && (\in_array($name, self::STAYS, true) || ($name === 'agents' && $verb === 'use'))) ? null : $judge->needsNamed();
        }

        $argument = CommandText::argument($text);

        return match ($name) {
            'commit' => $judge->shell('git commit -m ' . escapeshellarg($argument)),
            'diff' => $judge->shell('git diff'),
            // Judged by the command, which alone knows the file it will open or write, and the workflow or run it means.
            'export', 'context', 'sendto', 'play', 'workflow' => null,
            // A link gives whoever has it the conversation.
            'share' => \in_array($verb, ['serve', 'list', 'revoke'], true) ? $judge->needsNamed() : null,
            'memory' => self::memory($words[0] ?? '', $argument, $judge),
            'rewind' => array_intersect($words, ['--files', '--both']) === [] ? null : $judge->write('.'),
            'undo', 'redo' => $judge->write('.'),
            'websearch' => $judge->refusal(new ToolCall('WebSearch', ['query' => $argument])),
            'generate' => $judge->refusal(new ToolCall('GenerateImage', ['prompt' => $argument])),
            'bg', 'fork' => self::detaches($name, $argument, $judge),
            'handoff' => $verb === '--remote' ? $judge->needsNamed() : null,
            'tasks' => match ($verb) {
                'tail' => $judge->refusal(new ToolCall('ShellOutput', ['shell_id' => $words[1] ?? ''])),
                'stop' => $judge->refusal(new ToolCall('ShellStop', ['shell_id' => $words[1] ?? ''])),
                default => null,
            },
            'shells' => match (true) {
                // The keys of `send` are the rest of the line as it stands, which the command reads and has judged.
                $verb === '' || $verb === 'list' || $verb === 'send' => null,
                ShellsCommand::isReadOnlyVerb($verb) => $judge->refusal(new ToolCall('ShellOutput', ['shell_id' => $words[1] ?? ''])),
                default => $judge->refusal(new ToolCall('ShellStop', ['shell_id' => $words[1] ?? ''])),
            },
        };
    }

    /** Why `/memory $verb` may not run, or null: it is the call of the `Memory` tool that does the same. */
    private static function memory(string $verb, string $argument, ChatTextJudge $judge): ?string
    {
        $action = match ($verb) {
            '', 'help', 'open' => null,
            'list', 'log', 'export' => 'view',
            'search' => 'recall',
            'delete', 'clear' => 'delete',
            'edit' => 'str_replace',
            default => 'save',
        };

        return $action === null ? null : $judge->refusal(new ToolCall('Memory', ['action' => $action, 'content' => $argument]))
            // It copies another program's memory from anywhere on this machine.
            ?? ($verb === 'import' ? $judge->needsNamed() : null);
    }

    /**
     * Why $task may not run in a session of its own, or null. That session
     * does not know that a chat asked: a shortcut in the task would run there
     * unjudged, so one that has any needs a named approver.
     */
    private static function detaches(string $name, string $task, ChatTextJudge $judge): ?string
    {
        if ($task === '') {
            return null;
        }

        return $judge->refusal(new ToolCall('Task', ['description' => $name, 'prompt' => $task]))
            ?? (preg_match('~^[!/]|(?<!\S)[@$]\S~', $task) === 1 ? $judge->needsNamed() : null);
    }
}
