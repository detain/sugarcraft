<?php

declare(strict_types=1);

namespace SugarCraft\Code\Workflows;

/**
 * What to write in place of a key that a workflow document holds in the wrong
 * place, or under the name another tool gives it.
 */
final class WorkflowKeyRemedy
{
    /** What other tools, and models that know them, call a key; the first name its place reads is the one meant. */
    private const ALIASES = [
        'agenttype' => ['agent', 'type'], 'subagenttype' => ['agent', 'type'], 'subagent' => ['agent', 'type'], 'role' => ['agent', 'type'],
        'instructions' => ['prompt'], 'instruction' => ['prompt'], 'message' => ['prompt'], 'systemprompt' => ['prompt'],
        'steps' => ['stages'], 'jobs' => ['stages'], 'phases' => ['stages'], 'nodes' => ['stages'], 'tasks' => ['stages'],
        'context' => ['with'], 'params' => ['with'], 'args' => ['with'], 'inputs' => ['with'],
        'items' => ['from'], 'foreach' => ['from'], 'each' => ['from'], 'over' => ['from'], 'matrix' => ['from'], 'strategy' => ['from'], 'withitems' => ['from'],
        'run' => ['command'], 'cmd' => ['command'], 'script' => ['command'], 'exec' => ['command'], 'shell' => ['command'],
        'maxrounds' => ['max'], 'maxiterations' => ['max'], 'rounds' => ['max'], 'iterations' => ['max'],
        'allowedtools' => ['tools'], 'schema' => ['outputSchema'], 'responseformat' => ['outputSchema'],
        'workdir' => ['cwd'], 'workingdirectory' => ['cwd'], 'dir' => ['cwd'], 'directory' => ['cwd'],
        'if' => ['when'], 'condition' => ['when'], 'id' => ['name'], 'title' => ['name'],
        'batchsize' => ['batch'], 'batches' => ['batch'], 'groupof' => ['batch'], 'groupsize' => ['batch'], 'itemsperagent' => ['batch'], 'peragent' => ['batch'],
        'limit' => ['max'], 'maxitems' => ['max'], 'path' => ['pointer'], 'jsonpath' => ['pointer'], 'field' => ['pointer'], 'dedupe' => ['key'], 'dedupby' => ['key'], 'dedupeby' => ['key'], 'uniqueby' => ['key'],
        'maxparallel' => ['chunk', 'maxConcurrent'],
        'continueonerror' => ['optional'], 'allowfailure' => ['optional'], 'allowfailures' => ['optional'], 'ignoreerrors' => ['optional'], 'ignorefailure' => ['optional'],
        'ignorefailures' => ['optional'], 'canfail' => ['optional'], 'mayfail' => ['optional'], 'softfail' => ['optional'], 'besteffort' => ['optional'], 'tolerate' => ['optional'],
        'alwaysrun' => ['always'], 'runalways' => ['always'], 'finally' => ['always'], 'final' => ['always'], 'onfailure' => ['always'], 'onerror' => ['always'], 'cleanup' => ['always'], 'teardown' => ['always'],
        'finalbudget' => ['finalTokens'], 'reservetokens' => ['finalTokens'], 'reserve' => ['finalTokens'], 'finalreserve' => ['finalTokens'],
        'output' => ['result'], 'outputs' => ['result'], 'return' => ['result'], 'returns' => ['result'], 'results' => ['result'], 'answer' => ['result'], 'returnvalue' => ['result'],
        'timeoutseconds' => ['timeout'], 'timeoutsecs' => ['timeout'], 'concurrency' => ['chunk', 'maxConcurrent'], 'parallelism' => ['chunk', 'maxConcurrent'],
    ];

    /** Top-level keys under which others list what is to run at the end in any case. */
    private const AT_THE_END = ['finally', 'final', 'always', 'cleanup', 'teardown', 'onfailure', 'onerror', 'post', 'after', 'aftereach'];

    /** Keys that say which stage waits for which. */
    private const ORDER = ['needs', 'dependson', 'requires', 'after', 'runafter'];

    /** A number that makes sense under a key, for one that was given none. */
    private const NUMBERS = [
        'timeout' => 600, 'stallTimeout' => 120, 'maxConcurrent' => 4, 'maxAgents' => 100, 'finalTokens' => 20000,
        'max' => 5, 'stall' => 2, 'chunk' => 4, 'batch' => 5, 'retries' => 2, 'restarts' => 1, 'votes' => 3, 'quorum' => 2, 'maxTurns' => 20, 'rejectMinOccurrences' => 2, 'lockWaitSeconds' => 60,
    ];

    /** Keys that need not be there, and what holds without them. */
    private const WITHOUT = [
        'timeout' => 'no limit', 'finalTokens' => 'a fifth of the budget', 'maxAgents' => 'the usual 1000', 'maxConcurrent' => 'the width of this machine',
        'retries' => 'none', 'restarts' => 'none',
    ];

    /** Ceilings on what a run may spend, and the key to delete for none. They are the user's to name: no number is put forward here. */
    private const SPEND = ['maxTokens' => 'maxTokens', 'maxCost' => 'maxCost', 'tokens' => 'budget'];

    private function __construct() {}

    /**
     * What to write for a number that is none or too small, as a sentence.
     *
     * @param string $key as the message names it, `config.timeout` or `batch`
     */
    public static function number(string $key, mixed $value): string
    {
        $key = substr((string) strrchr(".{$key}", '.'), 1);
        $number = \is_string($value) ? self::spelled($value, \in_array($key, ['timeout', 'stallTimeout'], true)) : null;
        if (isset(self::SPEND[$key])) {
            $delete = 'delete the key "' . self::SPEND[$key] . '"';

            return match (true) {
                $number !== null => ". Write {$key}: {$number}, or {$delete} for no limit",
                is_numeric($value) && (float) $value === 0.0 => ". For no limit {$delete}",
                default => ". For no limit {$delete}; else write the number the user named",
            };
        }
        $number ??= self::NUMBERS[$key] ?? 1;

        return ". Write {$key}: {$number}" . (isset(self::WITHOUT[$key]) ? ', or delete the key for ' . self::WITHOUT[$key] : '');
    }

    /** The number `500k`, `10 minutes`, `$5` or `1,000` means, in seconds where $seconds; null for anything else. */
    private static function spelled(string $text, bool $seconds): int|float|null
    {
        if (preg_match('/^\s*\$?\s*(\d[\d,_]*(?:\.\d+)?)\s*([a-z]*)\s*$/i', $text, $said) !== 1) {
            return null;
        }
        $factor = match (true) {
            $said[2] === '' => 1,
            $seconds => ['s' => 1, 'sec' => 1, 'm' => 60, 'min' => 60, 'h' => 3600][strtolower($said[2])] ?? ['sec' => 1, 'min' => 60, 'hou' => 3600][strtolower(substr($said[2], 0, 3))] ?? null,
            default => ['k' => 1000, 'm' => 1000000, 'usd' => 1, 'dollars' => 1, 'tokens' => 1][strtolower($said[2])] ?? null,
        };
        $number = $factor === null ? 0 : (float) str_replace([',', '_'], '', $said[1]) * $factor;

        return $number <= 0 ? null : ($number === floor($number) ? (int) $number : $number);
    }

    /**
     * What to write for a `minSuccess:` that is no threshold, or more than there are.
     *
     * @param ?int $agents how many there are, where that is known
     */
    public static function threshold(?int $agents = null): string
    {
        return $agents === null ? '. Write minSuccess: 1 for one that must succeed, or minSuccess: "50%" for half of them' : ". Write minSuccess: {$agents}, or delete the key when all must succeed";
    }

    /** The pointer somebody meant who wrote $path without its slash: `items`, `$.items`, `a.b[0]`. */
    public static function slashed(string $path): string
    {
        if (str_contains($path, '/')) {
            return '/' . ltrim($path, '$./');
        }
        $names = preg_split('/[.\[\]]+/', ltrim($path, '$'), -1, \PREG_SPLIT_NO_EMPTY) ?: [];

        return $names === [] ? '' : '/' . implode('/', array_map(static fn (string $name): string => str_replace('~', '~0', trim($name, '"\'')), $names));
    }

    /**
     * The hint for a key nothing here reads, in parentheses, or null when no
     * other tool's name for something is recognized in it.
     *
     * @param list<string> $supported the keys its place reads
     */
    public static function alias(string $key, array $supported): ?string
    {
        $flat = strtolower((string) preg_replace('/[^A-Za-z0-9]/', '', $key));
        if (\in_array($flat, self::AT_THE_END, true) && \in_array('schemas', $supported, true)) {
            return ' (write it as the last of the `stages:`, with `always: true`)';
        }
        if (\in_array($flat, self::ORDER, true)) {
            return ' (delete it: stages run in the order they are written, and those that may run at once are the agents of one `type: parallel` stage)';
        }
        $meant = self::ALIASES[$flat] ?? [$flat];
        if ($meant === ['result'] && !\in_array('result', $supported, true)) {
            return ' (the answer of the whole run stands beside stages: write `result: {stage: <name>}` there; what a stage said is {{<name>.output}})';
        }
        if (\in_array($meant, [['optional'], ['always']], true) && (\in_array('schemas', $supported, true) || \in_array('maxAgents', $supported, true))) {
            return $meant === ['optional'] ? ' (write `optional: true` on the stage that may fail)' : ' (write `always: true` on the stage that is to run in any case)';
        }
        if ($flat === 'timeoutminutes' && \in_array('timeout', $supported, true)) {
            return ' (write `timeout:` with the number of seconds)';
        }
        if ($flat === 'env' && \in_array('prompt', $supported, true)) {
            return ' (a command takes its variables on its line, `command: ["env","NAME=value","program"]`; an agent is told what it needs in its prompt)';
        }
        if ($flat === 'reviewer' && \in_array('reviewers', $supported, true)) {
            return ' (did you mean "reviewers"? It is a list: `reviewers: [{...}]`)';
        }
        if (($flat === 'batch' || (self::ALIASES[$flat] ?? []) === ['batch']) && !\in_array('batch', $supported, true)) {
            return ' (it belongs to the list: write `from: {context: <key>, batch: 5}`, and {{item}} is five of its entries)';
        }
        foreach (self::ALIASES[$flat] ?? [] as $meant) {
            if (\in_array($meant, $supported, true)) {
                return " (did you mean \"{$meant}\"?)";
            }
        }
        // A plain stage reads neither; the type that does has to be written too.
        return match ([self::ALIASES[$flat] ?? [], \in_array('prompt', $supported, true)]) {
            [['command'], true] => ' (a stage that runs a command has `type: command` and `command: ["program","argument"]`)',
            [['from'], true] => ' (one agent per item is `type: parallel` with `from: {context: <key>}` or `from: {stage: <name>}`)',
            default => null,
        };
    }

    /**
     * The hint for `if: always()` and its like, or null when $value says
     * nothing about how the run is doing.
     *
     * @param list<string> $supported
     */
    public static function condition(string $key, mixed $value, array $supported): ?string
    {
        if (!\in_array(strtolower($key), ['if', 'when', 'condition', 'runif'], true) || !\is_string($value) || !\in_array('always', $supported, true)) {
            return null;
        }
        $said = strtolower((string) preg_replace('/[^A-Za-z]/', '', $value));

        return match ($said) {
            'always' => ' (write `always: true`: the stage runs however the run ends)',
            'failure', 'onfailure', 'cancelled', 'canceled', 'onerror', 'successfailure', 'alwaysfailure' => ' (write `always: true` and let the stage look at {{run.status}}, which is completed, failed, cancelled or paused)',
            'success', 'onsuccess' => ' (delete it: a stage runs only while the run is well)',
            default => strtolower($key) === 'when' || ($clause = self::clause('when', $value)) === '' || str_contains($clause, '<') ? null : ' (w' . substr($clause, 3) . ')',
        };
    }

    /**
     * What to write for a `when:` or `until:` given as one text, as other
     * tools have it: `{{check.output}} == yes`, `steps.check.outputs.ok`.
     *
     * @param ?string $self the stage of an `until:`, which looks at its own answer
     */
    public static function clause(string $key, mixed $value, ?string $self = null): string
    {
        if (!\is_string($value) || trim($value) === '') {
            return '';
        }
        $text = trim((string) preg_replace('/\$?\{\{\s*|\s*\}\}/', '', $value));
        preg_match('/^(?:(?:steps|needs|stages)\.)?([A-Za-z_][\w-]*)([.\/][\w.\/-]+)?(?:\s*(==+|contains|includes)\s*(.+))?$/', $text, $said);
        $wanted = trim($said[4] ?? '', " \t\"'");
        $pointer = self::pointer($said[2] ?? '');
        $leaf = match (true) {
            $wanted !== '' => ['stage' => $said[1]] + ($pointer === null ? [] : ['pointer' => $pointer]) + [str_starts_with($said[3], '=') ? 'equals' : 'contains' => $wanted],
            $pointer !== null => ['stage' => $said[1], 'pointer' => $pointer, 'equals' => 'true'],
            $self !== null => ['stage' => $self, 'contains' => $text],
            default => ['stage' => $said[1] ?? '<name>', 'contains' => '<text>'],
        };

        return ". Write {$key}: " . self::json($leaf);
    }

    /**
     * What to write for a `from:` that is no map: a token, a name, a pattern
     * or the list itself.
     *
     * @param list<string> $before the stages before this one
     */
    public static function source(mixed $value, array $before): string
    {
        if (\is_array($value)) {
            return ', got a list. Hand the list over in the context, under a name, and write from: {"context":"<name>"}';
        }
        $text = \is_string($value) ? trim((string) preg_replace('/\$?\{\{\s*|\s*\}\}/', '', $value)) : '';
        $said = ', got ' . get_debug_type($value);
        if (str_contains($text, '*')) {
            return $said . '. Write from: ' . self::json(['glob' => $text]);
        }
        if (preg_match('/^(?:(?:steps|needs|stages)\.)?([A-Za-z_][\w-]*)([.\/][\w.\/-]+)?$/', $text, $parts) !== 1) {
            return $said . '. Write from: {"stage":"<name>","pointer":"/<list>"} or from: {"context":"<name>"}';
        }
        $pointer = self::pointer($parts[2] ?? '');
        if (\in_array($parts[1], $before, true)) {
            return $said . '. Write from: ' . self::json(['stage' => $parts[1], 'pointer' => $pointer ?? '']);
        }

        return $said . '. Write from: ' . self::json(['context' => $parts[1]]) . ($pointer === null ? '' : ', and hand the list itself over under that name');
    }

    /** The JSON pointer a path such as `.outputs.ok` means; null for the whole answer. */
    private static function pointer(string $path): ?string
    {
        $names = array_values(array_filter(preg_split('/[.\/]/', $path) ?: [], static fn (string $name): bool => $name !== ''));
        if (\in_array($names[0] ?? '', ['output', 'outputs', 'result', 'data', 'json'], true)) {
            array_shift($names);
        }

        return $names === [] ? null : '/' . implode('/', $names);
    }

    private static function json(mixed $value): string
    {
        return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?: '{}';
    }

    /** What to write for a `type:` no stage has, as a sentence of its own, or ''. */
    public static function type(string $type): string
    {
        return match (strtolower((string) preg_replace('/[^A-Za-z0-9]/', '', $type))) {
            'foreach', 'fanout', 'each', 'matrix', 'dynamic' => '. One agent per item is `type: parallel` with from:, several steps per item `type: map` with from: and steps:',
            'shell', 'bash', 'script', 'run', 'exec', 'cmd' => '. A command is `type: command` with `command: ["program","argument"]`',
            'agent', 'task', 'prompt', 'llm', 'sequential' => '. A stage with one agent has no type:, delete it',
            'loop', 'reviewfix', 'review' => '. A loop of reviews and fixes is `type: review-fix`',
            'verify' => '. Did you mean `type: verification`?',
            default => '',
        };
    }

    /**
     * What to do about $key, which another shape of stage reads, as the end
     * of a sentence.
     *
     * @param array<array-key, mixed> $stage the stage that carries it
     */
    public static function onStage(string $key, array $stage): string
    {
        $isCommand = ($stage['type'] ?? null) === 'command';

        return match (true) {
            ($stage['type'] ?? null) === 'map' && $key === 'command' => 'make it one of the steps: `- ' . self::command(['name' => 'command', 'type' => 'command'] + $stage) . '`',
            $isCommand && $key === 'capture' => 'delete it; `{{' . self::name($stage) . '.output}}` is what the command printed and `{{' . self::name($stage) . '.capture}}` the path of a file with it',
            $isCommand && $key === 'cache' => 'delete it',
            $isCommand && !\in_array($key, [...WorkflowRegistry::YAML_TASK_KEYS, 'tasks', 'agents', 'task', 'verifier', 'stages'], true) => 'delete it; this stage runs its one command and nothing else',
            $isCommand => 'delete it, or move the agent to a stage of its own: `- {"name":"' . self::name($stage) . '_agent","prompt":"<what it is to do>"}`',
            $key === 'command', $key === 'cwd' && isset($stage['command']) => 'write `- ' . self::command($stage) . '`'
                . (isset($stage['prompt']) ? ' and leave the agent with its prompt: in a stage of its own' : ''),
            $key === 'cwd' => 'delete it and name the directory in the prompt, or let a command run there: `- ' . self::command(['command' => ['<program>']] + $stage) . '`',
            $key === 'from' => isset($stage['steps']) ? 'write `type: map` beside it' : 'write `type: parallel` beside it, for one agent per item',
            $key === 'steps' => 'write `type: map`' . (isset($stage['from']) ? '' : ' and `from: {context: <key that holds the items>}`') . ' beside it',
            $key === 'minSuccess' => 'delete it, for there is one agent here and no other to go on without',
            isset($stage['reviewers'], $stage['fixer']) => 'write `type: review-fix`' . (self::bound($stage) === [] ? ' and a limit such as `max: 5`' : '') . ' beside it',
            default => 'delete it, or write the whole loop: `- {"name":"' . self::name($stage) . '","type":"review-fix","reviewers":[{"name":"<reviewer>","prompt":"<what to look for>","tools":["Read"]}],"fixer":{"prompt":"<how to fix>"},'
                . substr((string) json_encode(self::bound($stage) ?: ['max' => 5]), 1) . '`',
        };
    }

    /**
     * The same for a map step.
     *
     * @param array<array-key, mixed> $step
     */
    public static function onStep(string $key, array $step): string
    {
        return match ($key) {
            'agents' => 'write `type: parallel` beside it, for agents that run at once',
            'from' => ($step['type'] ?? null) === 'parallel'
                ? 'an item has no fan-out of its own: list its agents under `agents:`, or gather the lists of all items in a stage after this one, with `from: {stage: <this map>, pointer: /items/*/steps/<step>/data/*/<list>}`'
                : 'give it a stage of its own, before or after this one',
            'minSuccess', 'capture', 'cache' => 'move it up to the stage, beside steps:',
            'parallel' => 'delete it, or list the agents that are to run at once: `- {"name":"' . self::name($step) . '","type":"parallel","agents":[{"name":"<agent>","prompt":"<what it is to do>"}]}`',
            'tasks', 'stages' => 'write each agent as a step of its own: `- {"name":"' . self::name($step) . '","prompt":"<what it is to do>"}`',
            'loop' => 'a step that goes round until its reviewers are content is `type: review-fix`',
            default => 'give it a stage of its own, before or after this one',
        };
    }

    /**
     * What $stage says about when its loop is to end.
     *
     * @param array<array-key, mixed> $stage
     * @return array<string, int>
     */
    private static function bound(array $stage): array
    {
        return array_filter(array_intersect_key($stage, ['max' => 1, 'stall' => 1]), \is_int(...));
    }

    /** @param array<array-key, mixed> $stage */
    private static function name(array $stage): string
    {
        return \is_string($stage['name'] ?? null) && $stage['name'] !== '' ? $stage['name'] : 'name';
    }

    /** @param array<array-key, mixed> $stage */
    private static function command(array $stage): string
    {
        $command = $stage['command'] ?? null;
        $argv = match (true) {
            \is_array($command) => array_values($command),
            \is_string($command) && trim($command) !== '' => CommandStart::argv($command),
            default => ['<program>'],
        };

        return json_encode(
            ['name' => self::name($stage), 'type' => 'command', 'command' => $argv]
                + array_intersect_key($stage, array_flip([...CommandOptions::KEYS, 'when'])),
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR,
        ) ?: '{}';
    }
}
