<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Workflows;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Permissions\PermissionAction;
use SugarCraft\Code\Permissions\PermissionGate;
use SugarCraft\Code\Permissions\PermissionMode;
use SugarCraft\Code\Permissions\PermissionRule;
use SugarCraft\Code\Workflows\CommandStart;
use SugarCraft\Code\Workflows\FanOutSource;
use SugarCraft\Code\Workflows\PlanAnswers;
use SugarCraft\Code\Workflows\PlanCaptureLint;
use SugarCraft\Code\Workflows\PlanCommandLint;
use SugarCraft\Code\Workflows\PlanDataLint;
use SugarCraft\Code\Workflows\PlanEndingLint;
use SugarCraft\Code\Workflows\PlanLedgerLint;
use SugarCraft\Code\Workflows\PlanPromptLint;
use SugarCraft\Code\Workflows\PlanSurroundings;
use SugarCraft\Code\Workflows\PlanTokenLint;
use SugarCraft\Code\Workflows\Workflow;
use SugarCraft\Code\Workflows\WorkflowBuilder;
use SugarCraft\Code\Workflows\WorkflowKeyAudit;
use SugarCraft\Code\Workflows\WorkflowKeyRemedy;
use SugarCraft\Code\Workflows\WorkflowLinter;
use SugarCraft\Code\Workflows\WorkflowLoadException;
use SugarCraft\Code\Workflows\WorkflowRegistry;

/**
 * Whoever does what a message about a workflow says must get a workflow that
 * loads and that the lint has nothing more to say about.
 *
 * Every case is a mistake, the text the message offers for it and the plan
 * with that text in it. The last test holds the cases against the sources: a
 * new sentence that offers a correction needs a case here.
 */
final class CorrectedPlanTest extends TestCase
{
    private const SOURCES = [
        CommandStart::class, FanOutSource::class, PlanCaptureLint::class, PlanCommandLint::class, PlanDataLint::class, PlanEndingLint::class, PlanLedgerLint::class,
        PlanPromptLint::class, PlanTokenLint::class, PlanAnswers::class, WorkflowKeyAudit::class, WorkflowKeyRemedy::class,
    ];

    /** What a sentence that offers a correction says. */
    private const OFFERS = '/\b(?:Write|write|Did you mean|did you mean|Add|add|Hand over|hand over)\b/';

    private const TYPED = '  - {name: typed, prompt: land it, outputSchema: {type: object, properties: {sha: {type: string}, at: {type: object, properties: {path: {type: string}}}, '
        . 'state: {enum: [clean, dirty]}, files: {type: array, items: {type: object, properties: {id: {type: string}, path: {type: string}}}}, names: {type: array, items: {type: string}}}}}' . "\n";

    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/corrected-plan-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/libs', 0o700, true);
        file_put_contents($this->root . '/run.sh', 'true');
        symlink('/etc', $this->root . '/out');
        file_put_contents($this->root . '/libs/board.jsonl', '{"id":"a","status":"open"}' . "\n");
    }

    protected function tearDown(): void
    {
        unlink($this->root . '/run.sh');
        unlink($this->root . '/out');
        unlink($this->root . '/libs/board.jsonl');
        rmdir($this->root . '/libs');
        rmdir($this->root);
    }

    /**
     * @return iterable<string, array{0: string, 1: string, 2: string, 3?: array<string, mixed>, 4?: string, 5?: array<string, mixed>}>
     *         the stages, the wrong part of them, what to write there as the message says it, the context; and
     *         where the message words that differently, how, and the context to hand over instead
     */
    public static function mistakes(): iterable
    {
        $find = "  - {name: find, prompt: look}\n";
        $each = static fn (string $from, string $prompt = '{{item.id}}'): string => "  - {name: each, type: parallel, from: {{$from}}, prompt: 'Do {$prompt}'}\n";
        $rows = ['rows' => [['id' => 'a', 'path' => 'x', 'at' => ['b' => 1]]]];
        $command = static fn (string $keys): string => "  - {name: go, type: command, {$keys}}\n";
        $use = static fn (string $prompt): string => "  - {name: use, prompt: 'Use {$prompt}'}\n";
        $when = static fn (string $leaf): string => "  - {name: use, prompt: go, when: {stage: typed, {$leaf}}}\n";

        yield 'token with spaces' => [$find . $use('{{ find.output }}'), '{{ find.output }}', '{{find.output}}'];
        yield 'token of another tool' => [$find . $use('${find.output}'), '${find.output}', '{{find.output}}'];
        yield 'bare stage' => [$find . $use('{{find}}'), '{{find}}', '{{find.output}}'];
        yield 'misspelled stage' => [$find . $use('{{fidn.output}}'), '{{fidn.output}}', '{{find.output}}'];
        yield 'misspelled list' => [$find . $use('{{fidn.results}}'), '{{fidn.results}}', '{{find.results}}'];
        yield 'misspelled member' => [self::TYPED . $use('{{typd.sha}}'), '{{typd.sha}}', '{{typed.sha}}'];
        yield 'output of another tool' => [$find . $use('${{ steps.find.outputs.sha }}'), '${{ steps.find.outputs.sha }}', '{{find.output}}'];
        yield 'typed output of another tool' => [self::TYPED . $use('${{ steps.typed.outputs.sha }}'), '${{ steps.typed.outputs.sha }}', '{{typed.sha}}'];
        yield 'misspelled member of the run' => [$use('{{run.nmae}}'), '{{run.nmae}}', '{{run.name}}'];
        yield 'several agents as one' => ["  - {name: r, type: parallel, agents: [{name: r1, tools: [], prompt: x}, {tools: [], prompt: y}]}\n" . $use('{{r.results}}'), '{{r.results}}', '{{r.output}}'];
        yield 'misspelled value' => [$use('{{targte}}'), '{{targte}}', '{{target}}', ['target' => 1]];
        yield 'member of plain text' => [$find . $use('{{find.text}}'), '{{find.text}}', '{{find.output}}'];
        yield 'member that needs a schema' => [$find . $use('{{find.sha}}'), '{{find.sha}}', '{{find.output}}'];
        yield 'undeclared member' => [self::TYPED . $use('{{typed.shaa}}'), '{{typed.shaa}}', '{{typed.sha}}'];
        yield 'undeclared condition' => [self::TYPED . $when('pointer: /shaa, equals: x'), '/shaa', '/sha'];
        yield 'value no enum has' => [self::TYPED . $when('pointer: /state, equals: claen'), 'equals: claen', 'equals: "clean"'];
        yield 'dotted item' => [$each('context: rows, key: /id', '{{item.at.b}}'), '{{item.at.b}}', '{{item.at/b}}', $rows];
        yield 'dotted item of a list to come' => [self::TYPED . $each('stage: typed, pointer: /files, key: /id', '{{item.a.b}}'), '{{item.a.b}}', '{{item.path}}', [], '{{item.a/b}}'];
        yield 'misspelled item' => [$each('context: rows, key: /id', '{{item.pth}}'), '{{item.pth}}', '{{item.path}}', $rows];
        yield 'member of a plain item' => [$each('context: rows', '{{item.id}}'), '{{item.id}}', '{{item}}', ['rows' => ['a']]];
        yield 'item the schema lacks' => [self::TYPED . $each('stage: typed, pointer: /files, key: /id', '{{item.pth}}'), '{{item.pth}}', '{{item.path}}'];
        yield 'key the schema lacks' => [self::TYPED . $each('stage: typed, pointer: /files, key: /idd'), 'key: /idd', 'key: /id'];
        yield 'member of an item the schema calls text' => [self::TYPED . $each('stage: typed, pointer: /names', '{{item.id}}'), '{{item.id}}', '{{item}}'];

        $scan = "  - {name: scan, type: map, from: {context: rows}, steps: [{name: look, prompt: 'Look at {{item.id}}', outputSchema: {type: object, properties: {files: {type: array, items: {type: object, properties: {id: {type: string}}}}}}}]}\n";
        yield 'list of a map' => [$scan . $each('stage: scan, pointer: /files, key: /id'), '/files, key', '/items/*/steps/look/data/files, key', $rows, 'Did you mean "/items/*/steps/look/data/files"?'];
        yield 'list of a map in the spelling of jq' => [$scan . $each('stage: scan, pointer: "$.items[].steps.look.data.files", key: /id'), '"$.items[].steps.look.data.files"', '"/items/*/steps/look/data/files"', $rows];
        yield 'list of parallel agents' => ["  - {name: scan, type: parallel, agents: [{name: r, tools: [], prompt: x, outputSchema: {type: object, properties: {files: {type: array}}}}]}\n" . $each('stage: scan, pointer: /files, key: /id'), '/files, key', '/*/files, key', [], 'Did you mean "/*/files"?'];
        yield 'capture of a step' => ["  - {name: each, type: map, from: {context: rows}, steps: [{name: s, prompt: 'Do {{item.id}}'}]}\n" . $use('{{s.capture}}'), '{{s.capture}}', '{{each.capture}}', $rows];
        yield 'capture of a misspelled stage' => [$find . $use('{{fidn.capture}}'), '{{fidn.capture}}', '{{find.capture}}'];
        yield 'file of a stage' => [$find . $use('{{find.path}}'), '{{find.path}}', '{{find.capture}}'];
        yield 'run of another tool' => [$use('{{runId}}'), '{{runId}}', '{{run.id}}'];
        yield 'list of a gathered set' => ["  - {name: scan, prompt: x, loop: {max: 3, until: {dry: 1}, accumulate: {pointer: /files}}, outputSchema: {type: object, properties: {files: {type: array}}}}\n" . $each('stage: scan, pointer: /files, key: /id'), 'scan, pointer: /files', 'scan, pointer: "/items"', [], 'Did you mean "/items"?'];
        yield 'value that is no list' => [self::TYPED . $each('stage: typed, pointer: /sha, key: /id'), '/sha', '/files', [], 'Point it at a list.'];
        yield 'list within a list' => ["  - {name: typed, prompt: p, outputSchema: {type: object, properties: {groups: {type: array, items: {type: object, properties: {files: {type: array}}}}}}}\n" . $each('stage: typed, pointer: /groups/files, key: /id'), '/groups/files', '/groups/*/files'];
        yield 'member of a batch' => [$each('context: rows, key: /id, batch: 2'), '{{item.id}}', '{{item.0/id}}', $rows];
        yield 'member of a batch to come' => [self::TYPED . $each('stage: typed, pointer: /files, key: /id, batch: 2'), '{{item.id}}', '{{item.0/id}}'];
        yield 'path of a batch' => [$each("glob: '*.sh', batch: 2", '{{path}}'), '{{path}}', '{{item}}'];

        yield 'context under another name' => [$each('context: row, key: /id'), '{context: row, key: /id}', '{context: rows, key: /id}', $rows];
        yield 'context missing' => [$each('context: rows, key: /id'), '', '', [], 'context: {"rows": [...]}', $rows];
        yield 'context in a string' => [$each('context: rows, key: /id'), '', '', ['rows' => '[{"id":"a"}]'], 'pass the value itself (on the command line rows:=, not rows=)', $rows];
        yield 'plain values under a key' => [$each('context: rows, key: /id'), '{context: rows, key: /id}, prompt: \'Do {{item.id}}\'', '{context: rows}, prompt: \'Do {{item}}\'', ['rows' => ['a']], 'Leave "key" out to fan out over plain values and read them as {{item}}, or hand over objects such as {"id": "a"}'];
        yield 'items under another key' => [$each('context: rows, key: /idd'), 'key: /idd', 'key: /id', $rows, 'The items have "/id"'];
        yield 'too many items' => [$each('context: rows', '{{item}}'), 'context: rows', 'context: rows, max: 4096', ['rows' => range(1, 4097)], 'Add max: 4096 to its from:'];

        yield 'line in one word' => [$command('command: ["git status --short"]'), 'command: ["git status --short"]', 'command: ["git","status","--short"]'];
        yield 'shell operator' => [$command('command: [git, status, "|", wc, -l]'), 'command: [git, status, "|", wc, -l]', 'command: ["bash","-c","git status | wc -l"]'];
        yield 'assignment' => [$command('command: ["A=1", git, status]'), 'command: ["A=1", git, status]', 'command: ["env","A=1","git","status"]'];
        yield 'cd' => [$command('command: [cd, libs]'), 'command: [cd, libs]', 'command: [git, status], cwd: libs', [], 'Write cwd: libs beside the command that is to run there.'];
        yield 'word of the shell' => [$command('command: [ulimit, -n]'), 'command: [ulimit, -n]', 'command: ["bash","-c","ulimit -n"]'];
        yield 'not executable' => [$command('command: [./run.sh]'), 'command: [./run.sh]', 'command: ["sh","./run.sh"]'];

        $ask = static fn (string $tools, string $prompt): string => "  - {name: use, tools: {$tools}, prompt: '{$prompt}'}\n";
        yield 'agent for one command' => [$ask('[Bash]', 'Run exactly: git status and answer with its stdout.'), "- {name: use, tools: [Bash], prompt: 'Run exactly: git status and answer with its stdout.'}", '- {"name":"use","type":"command","command":["git","status"]}'];
        yield 'command the task may not run' => [$ask('["Read", "Bash(git *)"]', 'Run `make check` and fix it.'), '"Bash(git *)"', '"Bash(git *)", "Bash(make *)"', [], 'Add "Bash(make *)" to tools:'];
        yield 'command and no shell' => [$ask('["Read"]', 'Run `make check` and fix it.'), '["Read"]', '["Read", "Bash(make *)"]', [], 'Add "Bash(make *)" to tools:'];
        yield 'command no pattern allows' => [$ask('["Read", "Bash(git *)"]', 'Run `echo $(make check)` and fix it.'), '"Bash(git *)"', '"Bash"', [], 'so add "Bash" to tools:'];
        yield 'name the script learns last' => [$find . $command('command: [php, b.php, book, --run, "{{run}}"]'), '  - {name: find', "  - {\"name\":\"check\",\"type\":\"command\",\"command\":[\"php\",\"b.php\",\"<check>\",\"--run\",\"{{run}}\"]}\n  - {name: find", ['run' => 1], 'Before "find" write `- {"name":"check","type":"command","command":["php","b.php","<check>","--run","{{run}}"]}`'];
        yield 'agent of several for one command' => ["  - {name: use, type: parallel, agents: [{name: one, tools: [Bash], prompt: 'Run exactly: git status and answer with its stdout.'}, {name: two, tools: [Read], prompt: look}]}\n", '{name: one, tools: [Bash], prompt: \'Run exactly: git status and answer with its stdout.\'}, {name: two, tools: [Read], prompt: look}]}', "{name: two, tools: [Read], prompt: look}, {name: three, tools: [Read], prompt: read}]}\n  - {\"name\":\"one\",\"type\":\"command\",\"command\":[\"git\",\"status\"]}", [], 'write `- {"name":"one","type":"command","command":["git","status"]}`'];
        $board = static fn (string $path): string => "  - {name: use, type: map, from: {queue: {$path}}, steps: [{name: s, prompt: 'Do {{item.id}}'}]}\n";
        yield 'board outside the project' => [$board('out/board.jsonl'), 'out/board.jsonl', 'libs/board.jsonl', [], 'Write a path relative to '];
        yield 'board nobody has made' => ["  - {name: wait, tools: [Read], prompt: look}\n" . $board('board.jsonl'), 'board.jsonl', 'libs/board.jsonl', [], 'Correct the path, or create the board.'];
        yield 'idle lanes' => [$each('context: rows, chunk: 4', '{{item}}'), '', '', ['rows' => ['a']], 'If more work is ready, hand it over in the same run.', ['rows' => ['a', 'b', 'c']]];

        yield 'misspelled key' => ["  - {name: a, promt: p}\n", 'promt', 'prompt', [], 'did you mean "prompt"'];
        yield 'key of another tool' => ["  - {name: a, instructions: p}\n", 'instructions', 'prompt', [], 'did you mean "prompt"'];
        yield 'command without its type' => ["  - {name: a, command: git status}\n", '- {name: a, command: git status}', '- {"name":"a","type":"command","command":["git","status"]}'];
        yield 'command beside a prompt' => ["  - {name: a, command: [git, status], prompt: p}\n", '- {name: a, command: [git, status], prompt: p}', '- {"name":"a","type":"command","command":["git","status"]}'];
        yield 'command as a line' => [$command('command: git status'), 'command: git status', 'command: ["git","status"]'];
        yield 'from without its type' => ["  - {name: a, prompt: 'p {{item}}', from: {context: rows}}\n", 'name: a,', 'name: a, type: parallel,', ['rows' => ['a']], 'write `type: parallel` beside it'];
        yield 'from and steps' => ["  - {name: a, from: {context: rows}, steps: [{name: s, prompt: 'p {{item}}'}]}\n", 'name: a,', 'name: a, type: map,', ['rows' => ['a']], 'write `type: map` beside it'];
        yield 'steps alone' => ["  - {name: a, steps: [{name: s, prompt: 'p {{item}}'}]}\n", 'name: a,', 'name: a, type: map, from: {context: rows},', ['rows' => ['a']], 'write `type: map` and `from: {context: <key that holds the items>}` beside it'];
        yield 'reviewers and fixer' => ["  - {name: a, reviewers: [{name: r, prompt: p, tools: []}], fixer: {prompt: f}}\n", 'name: a,', 'name: a, type: review-fix, max: 5,', [], 'write `type: review-fix` and a limit such as `max: 5` beside it'];
        yield 'one key of a loop' => ["  - {name: a, prompt: p, stall: 2}\n", '- {name: a, prompt: p, stall: 2}', '- {"name":"a","type":"review-fix","reviewers":[{"name":"<reviewer>","prompt":"<what to look for>","tools":["Read"]}],"fixer":{"prompt":"<how to fix>"},"stall":2}'];
        yield 'cwd of an agent' => ["  - {name: a, prompt: p, cwd: libs}\n", '- {name: a, prompt: p, cwd: libs}', '- {"name":"a","type":"command","command":["<program>"],"cwd":"libs"}'];
        yield 'agent in a command' => [$command('command: [git, status], prompt: p'), ', prompt: p}', "}\n  - {\"name\":\"go_agent\",\"prompt\":\"<what it is to do>\"}", [], '`- {"name":"go_agent","prompt":"<what it is to do>"}`'];
        yield 'command of a map' => ["  - {name: a, type: map, from: {context: rows}, command: [git, status], steps: [{name: s, prompt: 'p {{item}}'}]}\n", ", command: [git, status], steps: [{name: s, prompt: 'p {{item}}'}]", ", steps: [{name: s, prompt: 'p {{item}}'}, {\"name\":\"command\",\"type\":\"command\",\"command\":[\"git\",\"status\"]}]", ['rows' => ['a']], '`- {"name":"command","type":"command","command":["git","status"]}`'];
        yield 'tasks in a step' => ["  - {name: a, type: map, from: {context: rows}, steps: [{name: s, prompt: 'p {{item}}', tasks: []}]}\n", "{name: s, prompt: 'p {{item}}', tasks: []}", '{"name":"s","prompt":"<what it is to do>"}', ['rows' => ['a']], 'write each agent as a step of its own: `- {"name":"s","prompt":"<what it is to do>"}`'];
        yield 'agents in a step' => ["  - {name: a, type: map, from: {context: rows}, steps: [{name: s, agents: [{name: r, prompt: 'p {{item}}'}]}]}\n", 'name: s,', 'name: s, type: parallel,', ['rows' => ['a']], 'write `type: parallel` beside it, for agents that run at once'];
        yield 'one agent at once' => ["  - {name: a, type: map, from: {context: rows}, steps: [{name: s, prompt: 'p {{item}}', parallel: true}]}\n", "{name: s, prompt: 'p {{item}}', parallel: true}", '{"name":"s","type":"parallel","agents":[{"name":"<agent>","prompt":"<what it is to do>"}]}', ['rows' => ['a']]];
        yield 'type of another tool' => ["  - {name: a, type: verify, task: {prompt: p}, verifier: {prompt: v, reject: /BAD/, tools: []}}\n", 'type: verify,', 'type: verification,', [], 'Did you mean `type: verification`?'];
        yield 'continue on error' => ["  - {name: a, prompt: p, continue-on-error: true}\n", 'continue-on-error', 'optional', [], 'did you mean "optional"'];
        yield 'run in any case' => ["  - {name: a, prompt: p, if: always()}\n", 'if: always()', 'always: true', [], 'write `always: true`: the stage runs however the run ends'];
        yield 'run on failure' => ["  - {name: a, prompt: p, if: failure()}\n", 'prompt: p, if: failure()', "prompt: 'p {{run.status}}', always: true", [], 'write `always: true` and let the stage look at {{run.status}}'];
        yield 'a list of last stages' => ["  - {name: a, prompt: p}\nfinally:\n  - {name: b, prompt: p}\n", "finally:\n  - {name: b, prompt: p}", '  - {name: b, prompt: p, always: true}', [], 'write it as the last of the `stages:`, with `always: true`'];
        yield 'a switch as a word' => ["  - {name: a, prompt: p, optional: 'yes'}\n", "optional: 'yes'", 'optional: true'];
        yield 'status in the middle' => ["  - {name: a, prompt: 'p {{run.status}}'}\n", 'name: a,', 'name: a, always: true,', [], 'write always: true on it'];
        yield 'condition on the run' => ["  - {name: a, always: true, prompt: p, when: {stage: run, equals: failed}}\n", 'stage: run,', 'stage: run, pointer: /status,', [], 'Write pointer: /status beside it'];
        yield 'report in the middle' => ["  - {name: a, prompt: p}\n  - {name: say, always: true, prompt: 'It {{run.status}}'}\n  - {name: b, prompt: p}\n", "  - {name: say, always: true, prompt: 'It {{run.status}}'}\n  - {name: b, prompt: p}\n", "  - {name: b, prompt: p}\n  - {name: say, always: true, prompt: 'It {{run.status}}'}\n", [], 'Write it after the last of them, "b"'];
        yield 'reserve above half' => ["  - {name: a, always: true, prompt: p}\nconfig: {maxTokens: 1000, finalTokens: 900}\n", 'finalTokens: 900', 'finalTokens: 500', [], 'Write finalTokens: 500, or less'];
        yield 'reserve for nobody' => ["  - {name: a, prompt: p}\nconfig: {finalTokens: 5}\n", 'name: a,', 'name: a, always: true,', [], 'write always: true on the stage it is meant for'];

        $on = static fn (string $keys): string => "  - {name: a, prompt: p, {$keys}}\n";
        yield 'condition as an expression' => [self::TYPED . $on("when: '{{typed.sha}} == abc'"), "'{{typed.sha}} == abc'", '{"stage":"typed","pointer":"/sha","equals":"abc"}'];
        yield 'condition of another tool' => [self::TYPED . $on("if: \"steps.typed.outputs.sha == 'abc'\""), "if: \"steps.typed.outputs.sha == 'abc'\"", 'when: {"stage":"typed","pointer":"/sha","equals":"abc"}'];
        yield 'condition that is a name' => [$find . $on('when: find'), 'when: find', 'when: {"stage":"find","contains":"<text>"}'];
        yield 'condition on nobody' => [$find . $on('when: {stage: fidn, contains: x}'), 'stage: fidn', 'stage: find'];
        yield 'loop until a word' => ["  - {name: a, prompt: p, loop: {max: 3, until: PASS}}\n", 'until: PASS', 'until: {"stage":"a","contains":"PASS"}'];
        yield 'items as a token' => [self::TYPED . "  - {name: a, type: parallel, prompt: 'p {{item}}', from: '{{typed.files}}'}\n", "'{{typed.files}}'", '{"stage":"typed","pointer":"/files"}'];
        yield 'items as a name' => ["  - {name: a, type: parallel, prompt: 'p {{item}}', from: rows}\n", 'from: rows', 'from: {"context":"rows"}', ['rows' => ['a']]];
        yield 'items as a sentence' => [self::TYPED . "  - {name: a, type: parallel, prompt: 'p {{item}}', from: the files of typed}\n", 'the files of typed', '{"stage":"typed","pointer":"/files"}', [], 'Write from: {"stage":"<name>","pointer":"/<list>"}'];
        yield 'items as a pattern' => ["  - {name: a, type: parallel, prompt: 'p {{path}}', from: 'src/*.php'}\n", "'src/*.php'", '{"glob":"src/*.php"}'];
        yield 'items in the plan' => ["  - {name: a, type: parallel, prompt: 'p {{item}}', from: [x, y]}\n", 'from: [x, y]', 'from: {"context":"rows"}', ['rows' => ['x', 'y']], 'write from: {"context":"<name>"}'];
        yield 'batch beside the list' => ["  - {name: a, type: parallel, prompt: 'p {{item}}', batchSize: 5, from: {context: rows}}\n", 'batchSize: 5, from: {context: rows}', 'from: {context: rows, batch: 5}', ['rows' => ['a']], 'write `from: {context: <key>, batch: 5}`'];
        yield 'matrix of another tool' => ["  - {name: a, prompt: 'p {{item}}', strategy: {matrix: {row: [x]}}}\n", 'strategy: {matrix: {row: [x]}}', 'type: parallel, from: {context: rows}', ['rows' => ['a']], '`type: parallel` with `from: {context: <key>}`'];
        $closing = "  - {name: a, always: true, prompt: p}\nconfig: {maxTokens: 100000, finalTokens: ";
        yield 'negative reserve' => [$closing . "-5}\n", 'finalTokens: -5', 'finalTokens: 20000', [], 'Write finalTokens: 20000, or delete the key for a fifth of the budget'];
        yield 'reserve in words' => [$closing . "lots}\n", 'finalTokens: lots', 'finalTokens: 20000'];
        yield 'reserve in thousands' => [$closing . "30k}\n", 'finalTokens: 30k', 'finalTokens: 30000'];
        yield 'time with its unit' => ["  - {name: a, prompt: p, timeout: 10 minutes}\n", 'timeout: 10 minutes', 'timeout: 600', [], 'Write timeout: 600, or delete the key for no limit'];
        $spend = "  - {name: a, prompt: p}\nconfig: ";
        $loop = "  - {name: a, type: review-fix, max: 3, reviewers: [{name: r, prompt: p, tools: []}], fixer: {prompt: f}";
        yield 'no ceiling as a zero' => [$spend . "{maxTokens: 0}\n", '{maxTokens: 0}', '{}', [], 'got 0. For no limit delete the key "maxTokens"'];
        yield 'no ceiling of cost' => [$spend . "{maxCost: '0'}\n", "{maxCost: '0'}", '{}', [], 'For no limit delete the key "maxCost"'];
        yield 'no ceiling of a loop' => [$loop . ", budget: {tokens: 0}}\n", ', budget: {tokens: 0}', '', [], 'For no limit delete the key "budget"'];
        yield 'a ceiling in words' => [$spend . "{maxTokens: lots}\n", '{maxTokens: lots}', '{}', [], 'For no limit delete the key "maxTokens"; else write the number the user named'];
        yield 'a ceiling in thousands' => [$loop . ", budget: {tokens: 500k}}\n", 'tokens: 500k', 'tokens: 500000', [], 'Write tokens: 500000, or delete the key "budget" for no limit'];
        yield 'cost in dollars' => ["  - {name: a, prompt: p}\nconfig: {maxCost: $2.50}\n", 'maxCost: $2.50', 'maxCost: 2.5'];
        yield 'negative width' => ["  - {name: a, prompt: p}\nconfig: {maxConcurrent: -1}\n", 'maxConcurrent: -1', 'maxConcurrent: 4'];
        yield 'negative retries' => ["  - {name: a, prompt: p, tools: [Read], retries: -1}\n", 'retries: -1', 'retries: 2'];
        yield 'empty batch' => [$each('context: rows, batch: 0', '{{item}}'), 'batch: 0', 'batch: 5', $rows];
        $vote = static fn (string $keys, string $agents = '{name: x, prompt: p, tools: []}, {name: y, prompt: p, tools: []}'): string => "  - {name: a, type: map, from: {context: rows}, steps: [{name: s, type: parallel, {$keys}agents: [{$agents}]}]}\n";
        yield 'more than there are' => [$vote('minSuccess: 3, '), 'minSuccess: 3', 'minSuccess: 2', ['rows' => ['x']], 'Write minSuccess: 2, or delete the key'];
        yield 'more than there are in a stage' => ["  - {name: a, type: parallel, minSuccess: 3, agents: [{prompt: p, tools: []}, {prompt: p, tools: []}]}\n", 'minSuccess: 3', 'minSuccess: 2'];
        yield 'more than all' => [$vote('minSuccess: "150%", '), 'minSuccess: "150%"', 'minSuccess: "50%"', ['rows' => ['x']]];
        yield 'none need succeed' => [$vote('minSuccess: 0, '), 'minSuccess: 0', 'minSuccess: 1', ['rows' => ['x']]];
        yield 'nobody at once' => [$vote('', ''), 'agents: []', 'agents: [{name: <agent>, prompt: <what it is to do>}]', ['rows' => ['x']]];
        yield 'result of the run on a stage' => ["  - {name: a, prompt: p, result: x}\n", ', result: x}', "}\nresult: {stage: a}", [], 'write `result: {stage: <name>}` there'];
        yield 'optional for all' => ["  - {name: a, prompt: p}\n  - {name: b, prompt: p}\nconfig: {optional: true}\n", "}\n  - {name: b, prompt: p}\nconfig: {optional: true}", ", optional: true}\n  - {name: b, prompt: p}", [], 'write `optional: true` on the stage that may fail'];
        yield 'always for all' => ["  - {name: a, prompt: p}\nconfig: {always: true}\n", "}\nconfig: {always: true}", ', always: true}', [], 'write `always: true` on the stage'];
        yield 'result without its slash' => [self::TYPED . "result: {stage: typed, pointer: sha}\n", 'pointer: sha', 'pointer: "/sha"'];
        yield 'result in the spelling of jq' => [self::TYPED . "result: {stage: typed, pointer: $.at.path}\n", 'pointer: $.at.path', 'pointer: "/at/path"'];
        yield 'minutes' => [$on('timeout-minutes: 5'), 'timeout-minutes: 5', 'timeout: 300', [], 'write `timeout:` with the number of seconds'];
        yield 'one reviewer' => ["  - {name: a, type: review-fix, max: 3, reviewer: {name: r, prompt: p, tools: []}, fixer: {prompt: f}}\n", 'reviewer: {name: r, prompt: p, tools: []}', 'reviewers: [{name: r, prompt: p, tools: []}]', [], 'did you mean "reviewers"? It is a list'];
        yield 'files into a file' => [$command('command: [ls, "src/*.php", ">", "out.txt"]'), 'command: [ls, "src/*.php", ">", "out.txt"]', 'command: ["bash","-c","ls src/*.php > out.txt"]'];

        yield 'result under another name' => [$find . "outputs: '{{find.output}}'\n", 'outputs', 'result', [], 'did you mean "result"'];
        yield 'result of several' => [self::TYPED . "result: {sha: '{{typed.sha}}'}\n", "result: {sha: '{{typed.sha}}'}", 'result: {stage: typed}'];
        yield 'result of nobody' => [$find . "result: {stage: fidn}\n", 'result: {stage: fidn}', 'result: {stage: find}'];
        yield 'result of no stage' => [$find . "result: {pointer: /x}\n", 'result: {pointer: /x}', 'result: {stage: find}'];
        yield 'result that is a list' => [$find . "result: [find]\n", 'result: [find]', 'result: {stage: find}'];
        yield 'empty result' => [$find . "result: ''\n", "result: ''", 'result: {stage: find}'];
        yield 'member of a result' => [self::TYPED . "result: {stage: typed, pointer: /shaa}\n", '/shaa', '/sha'];
        yield 'member of a plain result' => [$find . "result: {stage: find, pointer: /sha}\n", 'result: {stage: find, pointer: /sha}', 'result: {stage: find}'];
        yield 'result that reads nothing' => [$find . "result: done\n", 'result: done', 'result: {stage: find}', [], 'Write result: {stage: <name>}'];
        yield 'token in a result' => [$find . "result: '{{fidn.output}}'\n", '{{fidn.output}}', '{{find.output}}'];
    }

    /** What an included workflow is to say is written into its own file. */
    public function testAnIncludedWorkflowWithTheResultOfferedIsClean(): void
    {
        $file = $this->root . '/libs/sub.yaml';
        $plan = "  - {name: sub, uses: sub}\n  - {name: use, prompt: '{{sub.sha}}'}\n";
        file_put_contents($file, "name: sub\nstages:\n" . self::TYPED);
        try {
            $said = $this->said($plan, []);
            self::assertCount(1, $said);
            self::assertStringContainsString('Give sub a top-level `result: {stage: typed}`.', $said[0]);
            file_put_contents($file, "result: {stage: typed}\n", \FILE_APPEND);

            self::assertSame([], $this->said($plan, []));
        } finally {
            unlink($file);
        }
    }

    /**
     * @param array<string, mixed> $context
     * @param ?array<string, mixed> $instead
     */
    #[DataProvider('mistakes')]
    public function testThePlanWithWhatTheMessageOffersIsClean(string $stages, string $wrong, string $right, array $context = [], ?string $says = null, ?array $instead = null): void
    {
        $said = $this->said($stages, $context);
        self::assertNotSame([], $said, 'the mistake is found');
        self::assertStringContainsString($says ?? $right, implode("\n", $said));

        if ($wrong !== '') {
            self::assertStringContainsString($wrong, $stages);
        }
        $corrected = $wrong === '' ? $stages : str_replace($wrong, $right, $stages);
        // A blank in angle brackets is the reader's to fill in.
        $corrected = str_replace(['"<program>"'], ['"git"'], $corrected);
        self::assertSame([], $this->said($corrected, $instead ?? $context), $corrected);
    }

    /** The rule a refused command is offered lets it run once it is there. */
    public function testTheRuleOfferedForACommandLetsItRun(): void
    {
        $plan = "  - {name: go, type: command, command: [make, 'a b']}\n";
        $said = implode("\n", $this->said($plan, [], new PermissionGate(PermissionMode::Default)));
        self::assertSame(1, preg_match('/add this to "permissionRules" in \S+, which a session reads when it starts: (\{.*?\})\./', $said, $rule), $said);
        $rule = json_decode($rule[1], true);

        self::assertSame([], $this->said($plan, [], new PermissionGate(PermissionMode::Default, [new PermissionRule($rule['pattern'], PermissionAction::from($rule['action']))])));
    }

    /** Sentences of the lint that offer a correction no case above has. */
    public function testEveryMessageThatOffersACorrectionHasACase(): void
    {
        $said = implode("\n", $this->said("  - {name: go, type: command, command: [make]}\n", [], new PermissionGate(PermissionMode::Default))) . "\n";
        foreach (self::mistakes() as $case) {
            $said .= implode("\n", $this->said($case[0], $case[3] ?? [])) . "\n";
        }
        $missing = [];
        foreach (self::SOURCES as $class) {
            $source = (string) file_get_contents((string) (new \ReflectionClass($class))->getFileName());
            foreach (token_get_all($source) as $token) {
                if (!\is_array($token) || !\in_array($token[0], [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE], true) || preg_match(self::OFFERS, $token[1]) !== 1) {
                    continue;
                }
                $text = $token[0] === T_CONSTANT_ENCAPSED_STRING ? substr($token[1], 1, -1) : $token[1];
                $text = str_replace(["\\'", '\\"', '\\\\'], ["'", '"', '\\'], $text);
                if (!str_contains($said, trim($text))) {
                    $missing[] = basename(str_replace('\\', '/', $class)) . ': ' . $text;
                }
            }
        }

        self::assertSame([], $missing);
    }

    /**
     * What the loader or the lint says about these stages.
     *
     * @param array<string, mixed> $context
     * @return list<string>
     */
    private function said(string $stages, array $context, ?PermissionGate $gate = null): array
    {
        try {
            $workflow = (new WorkflowRegistry($this->root))->fromYamlString("name: plan\nstages:\n{$stages}", 'plan');
        } catch (WorkflowLoadException $refusal) {
            return [$refusal->getMessage()];
        }

        return array_column(WorkflowLinter::lint($workflow, $context, resolver: fn (string $name): Workflow => (new WorkflowRegistry($this->root . '/libs'))->load($name), around: new PlanSurroundings($context, root: $this->root, gate: $gate))->findings, 'message');
    }
}
