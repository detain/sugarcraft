<?php

declare(strict_types=1);

namespace SugarCraft\Code\Host;

use SugarCraft\Code\CommandParser;
use SugarCraft\Code\Host\Commands\CommandText;
use SugarCraft\Code\Host\Commands\GoalHostCommand;
use SugarCraft\Code\Host\Commands\McpAuthHostCommand;
use SugarCraft\Code\Host\Commands\SchedulesCommand;
use SugarCraft\Code\Host\Commands\ShellsCommand;
use SugarCraft\Code\Host\Commands\WorkflowCommand;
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
        'schedules' => ['', ...SchedulesCommand::READ_VERBS],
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
     * $name, or null when they may.
     */
    public static function refusal(string $name, string $text, ChatTextJudge $judge): ?string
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

            return $shows ? null : $judge->needsNamed();
        }

        $argument = CommandText::argument($text);

        return match ($name) {
            'commit' => $judge->shell('git commit -m ' . escapeshellarg($argument)),
            'diff' => $judge->shell('git diff'),
            'export' => self::writes($words, 'export.txt', $judge),
            'share' => match ($verb) {
                // A link gives whoever has it the conversation.
                'serve', 'list', 'revoke' => $judge->needsNamed(),
                default => self::writes($words, 'share.md', $judge),
            },
            'context' => $verb === '--raw' ? self::writes(\array_slice($words, 1), 'context.txt', $judge) : null,
            'memory' => match ($words[0] ?? '') {
                '', 'help', 'list', 'search', 'log', 'open' => null,
                'export' => self::writes(\array_slice($words, 1), 'memory.md', $judge),
                // It copies another program's memory from anywhere on this machine.
                'import' => $judge->needsNamed(),
                default => $judge->refusal(new ToolCall('Memory', ['action' => $words[0], 'content' => $argument])),
            },
            'rewind' => array_intersect($words, ['--files', '--both']) === [] ? null : $judge->write('.'),
            'undo', 'redo' => $judge->write('.'),
            'websearch' => $judge->refusal(new ToolCall('WebSearch', ['query' => $argument])),
            'generate' => $judge->refusal(new ToolCall('GenerateImage', ['prompt' => $argument])),
            'workflow' => WorkflowCommand::answersAtOnce($text) || \in_array($verb, ['pause', 'lint'], true)
                ? null
                : $judge->refusal(new ToolCall('Workflow', ['workflow' => $words[1] ?? ''])),
            'bg', 'fork' => self::detaches($name, $argument, $judge),
            'handoff' => $verb === '--remote' ? $judge->needsNamed() : null,
            'tasks' => \in_array($verb, ['', 'list', 'tail'], true)
                ? null
                : $judge->refusal(new ToolCall('Task', ['description' => $argument, 'prompt' => $argument])),
            'shells' => match (true) {
                $verb === '' || $verb === 'list' => null,
                ShellsCommand::isReadOnlyVerb($verb) => $judge->refusal(new ToolCall('ShellOutput', ['shell_id' => $words[1] ?? ''])),
                $verb === 'stop' => $judge->refusal(new ToolCall('ShellStop', ['shell_id' => $words[1] ?? ''])),
                default => $judge->refusal(new ToolCall('ShellSend', [
                    'shell_id' => $words[1] ?? '',
                    'keys' => implode(' ', \array_slice($words, 2)),
                ])),
            },
            'sendto', 'play' => self::reads((new CommandParser())->parse($text)->args ?? [], $judge),
        };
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

    /**
     * Why a file named by $words may not be written, or null. Every word is
     * taken for a path but a flag: a word that is a format instead is one more
     * name inside the root, which gets the answer the default file gets.
     *
     * @param list<string> $words
     */
    private static function writes(array $words, string $default, ChatTextJudge $judge): ?string
    {
        $paths = self::paths($words);
        foreach ($paths === [] ? [$default] : $paths as $path) {
            $refused = $judge->write($path);
            if ($refused !== null) {
                return $refused;
            }
        }

        return null;
    }

    /** @param list<string> $words */
    private static function reads(array $words, ChatTextJudge $judge): ?string
    {
        foreach (self::paths($words) as $path) {
            $refused = $judge->file($path);
            if ($refused !== null) {
                return $refused;
            }
        }

        return null;
    }

    /**
     * @param list<string> $words
     *
     * @return list<string>
     */
    private static function paths(array $words): array
    {
        $paths = [];
        foreach ($words as $word) {
            $path = str_starts_with($word, '-') ? (explode('=', $word, 2)[1] ?? '') : $word;
            if ($path !== '') {
                $paths[] = $path;
            }
        }

        return $paths;
    }
}
