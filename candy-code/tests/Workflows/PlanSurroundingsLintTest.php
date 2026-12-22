<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Workflows;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Permissions\PermissionAction;
use SugarCraft\Code\Permissions\PermissionGate;
use SugarCraft\Code\Permissions\PermissionMode;
use SugarCraft\Code\Permissions\PermissionRule;
use SugarCraft\Code\Support\NearestName;
use SugarCraft\Code\Workflows\PlanSurroundings;
use SugarCraft\Code\Workflows\WorkflowLinter;
use SugarCraft\Code\Workflows\WorkflowRegistry;

/**
 * What the lint says once it is told what the run will meet: the data it is
 * handed, the boards under its root and the gate on its commands
 * ({@see \SugarCraft\Code\Workflows\PlanDataLint}, {@see \SugarCraft\Code\Workflows\PlanCommandLint},
 * {@see \SugarCraft\Code\Workflows\CommandRule}, {@see \SugarCraft\Code\Workflows\PlanLedgerLint},
 * {@see \SugarCraft\Code\Workflows\CommandStart},
 * {@see \SugarCraft\Code\Workflows\PlanPromptLint},
 * {@see \SugarCraft\Code\Workflows\PlanTokenLint}, {@see \SugarCraft\Code\Workflows\FanOutSource}).
 */
final class PlanSurroundingsLintTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/plan-lint-' . bin2hex(random_bytes(6));
        mkdir($this->root);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->root . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->root);
    }

    private const MAP = <<<'YAML'
        name: wave
        stages:
          - name: round
            type: map
            from: {context: steps, key: /id}
            steps:
              - {name: fix, prompt: 'Fix {{item.id}}: {{item.title}}'}
        YAML;

    /** @param array<string, mixed> $context */
    #[DataProvider('contexts')]
    public function testAFanOutIsHeldAgainstTheContextTheRunIsHanded(array $context, string $severity, string $says): void
    {
        self::assertSame([$severity], array_column($this->findings(self::MAP, new PlanSurroundings($context)), 'severity'));
        $finding = $this->findings(self::MAP, new PlanSurroundings($context))[0];
        self::assertSame('round', $finding['stage']);
        self::assertStringContainsString($says, $finding['message']);
    }

    /** @return iterable<string, array{array<string, mixed>, string, string}> */
    public static function contexts(): iterable
    {
        $row = ['id' => 'a', 'title' => 'A'];
        yield 'strings where objects are read' => [['steps' => ['candy-STEP-32']], 'error', 'item #1 has no string, number or bool key at "/id" (expected objects with "/id", got a string). Leave "key" out to fan out over plain values and read them as {{item}}, or hand over objects such as {"id": "candy-STEP-32"}.'];
        yield 'one item without the key' => [['steps' => [$row, ['name' => 'b', 'title' => 'B']]], 'error', 'item #2 has no string, number or bool key at "/id" (expected objects with "/id", got an object with "/name", "/title"). The items have "/title": write one of those as "key", or leave "key" out.'];
        yield 'a key that is no scalar' => [['steps' => [['id' => ['x'], 'title' => 'A']]], 'error', 'got an array there'];
        yield 'no such key' => [[], 'error', 'from.context "steps" is not in the run\'s context, so this stage would fail with nothing to fan out over. Hand it over: context: {"steps": [...]}'];
        yield 'a key spelled another way' => [['step' => [$row]], 'error', 'The context has "step": write from: {context: step, key: /id}, or rename the context key.'];
        yield 'an object' => [['steps' => $row], 'error', 'which is an object, not an array. Hand over a JSON array: "steps": [...].'];
        yield 'a list in a string' => [['steps' => '[{"id":"a"}]'], 'error', 'This one is JSON inside a string; pass the value itself (on the command line steps:=, not steps=).'];
        yield 'nothing to do' => [['steps' => []], 'warning', 'is an empty list; the stage would run with no items'];
        yield 'an item leaf no item has' => [['steps' => [['id' => 'a', 'titel' => 'A'], ['id' => 'b', 'titel' => 'B']]], 'warning', '{{item.title}} is in none of the 2 item(s), so every agent would read those braces as they are. Did you mean {{item.titel}}?'];
        yield 'more items than a stage takes' => [['steps' => array_map(static fn (int $n): array => ['id' => $n, 'title' => 't'], range(1, 4097))], 'error', 'Add max: 4096 to its from:'];
    }

    public function testTheNearestNameIsAPlausibleOneOrNone(): void
    {
        self::assertSame('outputSchema', NearestName::of('output_schema', ['output', 'outputSchema']));
        self::assertSame('prompt', NearestName::of('promt', ['preset', 'prompt']));
        self::assertSame('maxTokens', NearestName::of('tokens', ['max', 'maxTokens']));
        self::assertNull(NearestName::of('id', ['to', 'at', 7]), 'any two short words are two edits apart');
        self::assertNull(NearestName::of('steps', ['steps']), 'the name itself is no correction');
        self::assertNull(NearestName::of('reviewers', ['prompt', 'tools']));
    }

    public function testAGoodListAnUnknownContextAndAPartOfTheItemsAreSilent(): void
    {
        self::assertSame([], $this->findings(self::MAP, new PlanSurroundings(['steps' => [['id' => 'a', 'title' => 'A'], ['id' => 'b']]])));
        self::assertSame([], $this->findings(self::MAP, new PlanSurroundings()), 'a file nobody has handed a context');
    }

    /** What is not sure to fail must not stop a run. */
    public function testAStageThatMayBeSkippedAndAContextStillOpenWarn(): void
    {
        $guarded = str_replace("    type: map\n", "    type: map\n    when: {stage: probe, contains: 'yes'}\n", self::MAP);
        $guarded = str_replace("stages:\n", "stages:\n  - {name: probe, prompt: look}\n", $guarded);

        self::assertSame(['warning'], array_column($this->findings($guarded, new PlanSurroundings(['steps' => 'x'])), 'severity'));
        self::assertSame(['warning'], array_column($this->findings(self::MAP, new PlanSurroundings([], contextIsFinal: false)), 'severity'));
    }

    public function testWhatAStageAnswersIsHeldAgainstTheFanOutAndTheConditionThatReadIt(): void
    {
        $plan = static fn (string $key, string $prompt, string $equals): string => "name: t\nstages:\n  - name: find\n    prompt: list them\n    outputSchema:\n      type: object\n      properties:\n"
            . "        verdict: {enum: [clean, dirty]}\n        ok: {type: boolean}\n        files: {type: array, items: {type: object, properties: {id: {type: string}, at: {type: object, properties: {path: {type: string}}}}}}\n"
            . "  - {name: each, type: parallel, from: {stage: find, pointer: /files, key: {$key}}, prompt: 'Read {$prompt}'}\n"
            . "  - {name: last, prompt: sum up, when: {stage: find, pointer: {$equals}}}\n";

        self::assertSame([], $this->findings($plan('/id', '{{item.at/path}} {{item.id}}', '/verdict, equals: clean')));
        self::assertSame([], $this->findings($plan('/id', '{{item}}', '/ok, equals: "true"')));
        foreach ([
            [$plan('/ident', '{{item.id}}', '/ok, equals: "true"'), 'from.key "/ident" reads "ident", which the outputSchema of "find" does not declare for the items of its list, so this stage would fail once that stage is paid for. It declares: id, at.'],
            [$plan('/idd', '{{item.id}}', '/ok, equals: "true"'), 'Did you mean key: /id?'],
            [$plan('/id', '{{item.path}}', '/ok, equals: "true"'), '{{item.path}} reads "path"'],
            [$plan('/id', '{{item.at/pth}}', '/ok, equals: "true"'), 'Did you mean {{item.at/path}}?'],
            [$plan('/id', '{{item.id}}', '/verdict, equals: maybe'), 'waits for "maybe", which the outputSchema of "find" does not allow there, so it is never met. Allowed are: clean, dirty.'],
            [$plan('/id', '{{item.id}}', '/verdict, equals: claen'), 'Did you mean equals: "clean"?'],
            [$plan('/id', '{{item.id}}', '/ok, equals: "yes"'), 'Allowed are: true, false.'],
        ] as [$yaml, $says]) {
            $found = $this->findings($yaml);
            self::assertSame(['warning'], array_column($found, 'severity'), $says);
            self::assertStringContainsString($says, $found[0]['message']);
        }
    }

    public function testAQueueFileIsLookedForUnlessAnEarlierStageMayWriteIt(): void
    {
        $plan = static fn (string $before): string => "name: board\nstages:\n{$before}"
            . "  - name: drive\n    type: map\n    from: {queue: board.jsonl}\n    steps:\n      - {name: go, prompt: 'Do {{item.id}} {{item.titel}}'}\n";
        $around = new PlanSurroundings(root: $this->root);

        $missing = $this->findings($plan(''), $around);
        self::assertSame(['error'], array_column($missing, 'severity'));
        self::assertStringContainsString('from.queue "board.jsonl" does not exist under the project root and this stage starts at once, so it would fail', $missing[0]['message']);
        $look = $plan("  - {name: look, prompt: read, tools: [Read]}\n");
        self::assertSame(['warning'], array_column($this->findings($look, $around), 'severity'), 'somebody outside the run may still write it');
        self::assertSame(['warning'], array_column($this->findings($plan(''), new PlanSurroundings(contextIsFinal: false, root: $this->root)), 'severity'), 'nothing starts yet');
        self::assertSame(['error'], array_column($this->findings($look, new PlanSurroundings(root: $this->root, carried: 1)), 'severity'), 'the resumed run starts here');
        foreach (["  - {name: make, type: command, command: [php, board.php]}\n", "  - {name: make, prompt: write the board}\n"] as $writer) {
            $later = $this->findings($plan($writer), $around);
            self::assertSame(['warning'], array_column($later, 'severity'));
            self::assertStringContainsString('fails unless an earlier stage writes it', $later[0]['message']);
        }

        file_put_contents($this->root . '/board.jsonl', '{"id":"a","title":"A","status":"pending"}' . "\n");
        $there = $this->findings($plan(''), $around);
        self::assertSame(['warning'], array_column($there, 'severity'));
        self::assertStringContainsString('Did you mean {{item.title}}?', $there[0]['message']);

        symlink(\dirname($this->root), $this->root . '/out');
        $outside = $this->findings(str_replace('board.jsonl', 'out/board.jsonl', $plan('')), $around);
        self::assertSame(['error'], array_column($outside, 'severity'));
        self::assertStringContainsString('outside the project root', $outside[0]['message']);
    }

    /** Before its stage starts, a board's directory, its links and its rows can all still change. */
    public function testABoardIsJudgedForGoodOnlyByTheStageTheRunStartsWith(): void
    {
        $plan = static fn (string $board, string $before = "  - {name: make, prompt: write the board}\n"): string => "name: board\nstages:\n{$before}"
            . "  - {name: drive, type: map, from: {queue: {$board}}, steps: [{name: go, prompt: 'Do {{item.id}}'}]}\n";
        $around = new PlanSurroundings(root: $this->root);

        $below = $this->findings($plan('plan/deep/board.jsonl'), $around);
        self::assertSame(['warning'], array_column($below, 'severity'));
        self::assertStringContainsString('"plan/deep/board.jsonl" does not exist yet; the stage fails unless an earlier stage writes it.', $below[0]['message']);
        $first = $this->findings($plan('plan/deep/board.jsonl', ''), $around);
        self::assertSame(['error'], array_column($first, 'severity'));
        self::assertStringContainsString('does not exist under the project root and this stage starts at once', $first[0]['message']);

        symlink(\dirname($this->root), $this->root . '/out');
        symlink('nowhere', $this->root . '/later');
        file_put_contents($this->root . '/bad.jsonl', "{broken\n");
        $reads = "  - {name: look, prompt: read, tools: [Read]}\n";
        foreach (['out/board.jsonl' => 'outside the project root', 'later/board.jsonl' => 'or to nothing', 'bad.jsonl' => 'cannot be read as a plan queue'] as $board => $says) {
            foreach (['' => 'error', $reads => 'warning', "  - {name: make, prompt: write the board}\n" => 'warning'] as $before => $severity) {
                $found = $this->findings($plan($board, $before), $around);
                self::assertSame([$severity], array_column($found, 'severity'), "{$board} after: {$before}");
                self::assertStringContainsString($says, $found[0]['message']);
            }
        }
    }

    public function testALeafTheSchemaDoesNotDeclareWarns(): void
    {
        $plan = <<<'YAML'
            name: typed
            stages:
              - name: a
                prompt: land it
                outputSchema: {type: object, properties: {sha: {type: string}, files: {type: array, items: {type: object, properties: {path: {type: string}}}}}}
              - name: b
                prompt: 'Review {{a.shaa}} {{a.sha}} {{a.files/0/path}} {{a.files/0/pth}} {{a.output}}'
                when: {stage: a, pointer: /landed, equals: 'true'}
            YAML;
        $messages = array_column($this->findings($plan), 'message');

        self::assertCount(3, $messages, implode("\n", $messages));
        self::assertStringContainsString('{{a.shaa}} reads "shaa", which the outputSchema of "a" does not declare, so it would find nothing. Did you mean {{a.sha}}?', $messages[0]);
        self::assertStringContainsString('Did you mean {{a.files/0/path}}?', $messages[1]);
        self::assertStringContainsString('a condition on a at "/landed" reads "landed", which the outputSchema of "a" does not declare, so it would find nothing. It declares: sha, files.', $messages[2]);

        foreach (['additionalProperties: true', 'anyOf: [{type: object}]'] as $open) {
            self::assertSame([], $this->findings(str_replace(['outputSchema: {type: object,', '{type: object, properties: {path'], ["outputSchema: {{$open}, type: object,", "{{$open}, type: object, properties: {path"], $plan)), $open);
        }
    }

    /** @return iterable<string, array{string, ?string, 2?: string}> a token in a later prompt, what the lint says to write (null: it is right), its severity */
    public static function tokens(): iterable
    {
        yield 'right' => ['{{find.output}} {{find.results}} {{typed.sha}} {{target}}', null];
        yield 'spaces' => ['{{ find.output }}', '{{find.output}}'];
        yield 'a stage and no form' => ['{{find}}', '{{find.output}}'];
        yield 'a member of plain text' => ['{{find.result}}', '{{find.output}}'];
        yield 'a plural' => ['{{find.outputs}}', '{{find.output}}'];
        yield 'another member of plain text' => ['{{find.sha}}', '{{find.output}}, or give "find" an outputSchema'];
        yield 'a head of another language' => ['{{stages.find.output}}', '{{find.output}}'];
        yield 'that head alone' => ['{{steps.find}}', '{{find.output}}'];
        yield 'the head of a context' => ['{{context.target}}', '{{target}}'];
        yield 'a shell variable' => ['${find.output}', '{{find.output}}'];
        yield 'one pair of braces' => ['{find.output}', '{{find.output}}'];
        yield 'a filter' => ['{{find.output | trim}}', '{{find.output}}'];
        yield 'an index in brackets' => ['{{typed.files[0].path}}', '{{typed.files/0/path}}'];
        yield 'a misspelled stage' => ['{{fidn.output}}', '{{find.output}}', 'error'];
        yield 'a misspelled stage and a member' => ['{{typd.sha}}', '{{typed.sha}}'];
        yield 'a misspelled value' => ['{{targte}}', '{{target}}'];
        yield 'no token at all' => ['{{#if x}}', 'A token is {{name.output}}'];
        yield 'code and JSON' => ['{"a": {"b": 1}} {{"a": 1}} ${HOME} {x.y} {{typed.files/0/path}}', null];
    }

    /** @dataProvider tokens */
    public function testBracesNothingFillsInAreNamedWithTheTokenThatWorks(string $text, ?string $right, string $severity = 'warning'): void
    {
        $plan = static fn (string $prompt): string => "name: t\nstages:\n  - {name: find, prompt: look}\n"
            . "  - {name: typed, prompt: land it, outputSchema: {type: object, properties: {sha: {type: string}, files: {type: array, items: {type: object, properties: {path: {type: string}}}}}}}\n"
            . '  - {name: use, prompt: ' . json_encode($prompt) . "}\n";
        $found = $this->findings($plan('Use ' . $text));

        if ($right === null) {
            self::assertSame([], $found);

            return;
        }
        self::assertSame([$severity], array_column($found, 'severity'), print_r($found, true));
        self::assertStringContainsString($right, $found[0]['message']);
        if (preg_match('/^\{\{[^{}]+\}\}$/', $right) === 1) {
            self::assertSame([], $this->findings($plan('Use ' . $right)), 'what it says to write is right');
        }
    }

    public function testTheTokensOfACommandAreLookedAtAsAPromptsAre(): void
    {
        $plan = "name: t\nstages:\n  - {name: find, prompt: look}\n  - {name: go, type: command, command: [echo, '{{fidn.output}}', '{{ target }}'], cwd: '{{targt}}'}\n"
            . "  - {name: each, type: map, from: {context: rows}, steps: [{name: s, type: command, command: [echo, '{{item.a.b}}', '{{find}}']}]}\n";
        $found = $this->findings($plan, new PlanSurroundings(['rows' => [['a' => ['b' => 1]]], 'target' => 1]));

        self::assertSame([], array_diff(array_column($found, 'severity'), ['warning']));
        $said = implode("\n", array_column($found, 'message'));
        foreach (['Did you mean {{find.output}}?', 'Write {{target}}.', 'Did you mean {{target}}?', 'Did you mean {{item.a/b}}?', 'Write {{find.output}}.'] as $right) {
            self::assertStringContainsString($right, $said);
        }
        self::assertCount(5, $found, $said);

        $unknown = array_column($this->findings($plan), 'message');
        self::assertStringContainsString('For a member inside a member write {{item.a/b}}.', implode("\n", $unknown), 'the items are not known');
    }

    /** Reading is allowed by where it reads, and what is there is for the stages before it to decide. */
    #[DataProvider('commandsThatRestOnFiles')]
    public function testARefusalThatRestsOnFilesIsCertainOnlyForTheStageTheRunStartsWith(string $command, ?string $later): void
    {
        symlink(\dirname($this->root), $this->root . '/away');
        $plan = static fn (string $before): string => "name: c\nstages:\n{$before}  - {name: use, type: command, {$command}}\n";
        foreach ([PermissionMode::Default, PermissionMode::AcceptEdits] as $mode) {
            $around = new PlanSurroundings(root: $this->root, gate: new PermissionGate($mode, [
                new PermissionRule('Bash(tail *)', PermissionAction::Deny),
                new PermissionRule('Bash(mkdir *)', PermissionAction::Allow),
            ]));
            $first = $this->findings($plan(''), $around);
            self::assertSame(['error'], array_column($first, 'severity'), 'nothing can change before it starts');
            foreach (["  - {name: make, type: command, command: [mkdir, out]}\n", "  - {name: make, prompt: make it}\n"] as $before) {
                $found = $this->findings($plan($before), $around);
                self::assertSame($later === null ? [] : [$later], array_column($found, 'severity'), $mode->value . ': ' . implode("\n", array_column($found, 'message')));
                if ($later === 'warning') {
                    self::assertStringContainsString('with the files as they are now', $found[0]['message']);
                }
            }
        }
    }

    /** @return iterable<string, array{0: string, 1: ?string}> the command, and what is said of it after a stage that may write */
    public static function commandsThatRestOnFiles(): iterable
    {
        yield 'a directory to come' => ['command: [ls], cwd: out', null];
        yield 'a file in a directory to come' => ['command: [cat, r.txt], cwd: out/deep', null];
        yield 'a directory behind a link that leads out' => ['command: [ls], cwd: away', 'warning'];
        yield 'a file outside the project' => ['command: [cat, ../r.txt]', 'warning'];
        yield 'a command a rule allows where no directory is named' => ['command: [mkdir, x], cwd: out', 'warning'];
        yield 'a command that is asked about anywhere' => ['command: [make, x], cwd: out', 'error'];
        yield 'a command that is asked about' => ['command: [git, push]', 'error'];
        yield 'a command a rule denies anywhere' => ['command: [tail, r.txt], cwd: out', 'error'];
    }

    /** A resume starts with the files as they are, whatever its finished stages could have made. */
    public function testAResumeWhoseFirstDirectoryIsMissingIsToldSo(): void
    {
        $plan = "name: c\nstages:\n  - {name: make, prompt: make it}\n  - {name: use, type: command, command: [make], cwd: out}\n";
        $around = new PlanSurroundings([], root: $this->root, gate: new PermissionGate(PermissionMode::Default), carried: 1);
        $said = $this->findings($plan, $around)[0]['message'];

        self::assertStringContainsString('cwd "out" is no directory inside the project root', $said);
        self::assertStringNotContainsString('permissionRules', $said, 'no rule would help');
    }

    public function testARuleThatNamesTheDirectoryIsHeldAgainstWhereALinkLeadsByThen(): void
    {
        $gate = new PermissionGate(PermissionMode::Default, [new PermissionRule('Bash(cd ./real && make)', PermissionAction::Allow)]);
        $plan = "name: c\nstages:\n  - {name: make, prompt: turn the link}\n  - {name: use, type: command, command: [make], cwd: link}\n";

        self::assertSame(['warning'], array_column($this->findings($plan, new PlanSurroundings(root: $this->root, gate: $gate)), 'severity'));
    }

    public function testACommandTheGateRefusesIsNamedWithTheRuleThatLetsItRun(): void
    {
        $plan = static fn (string $stage): string => "name: c\nstages:\n  - name: test\n    type: command\n{$stage}";
        $gate = static fn (string ...$allow): PlanSurroundings => new PlanSurroundings(gate: new PermissionGate(
            PermissionMode::Default,
            array_map(static fn (string $rule): PermissionRule => new PermissionRule($rule, PermissionAction::Allow), $allow),
        ));

        $refused = $this->findings($plan("    command: [make, test]\n"), $gate());
        self::assertSame(['error'], array_column($refused, 'severity'));
        self::assertSame('command refused by the permission gate (ask): make test. A command stage cannot ask. To let it run, add this to "permissionRules" in ~/.candy-code/config.json, which a session reads when it starts: {"pattern":"Bash(make test)","action":"allow"}.', $refused[0]['message']);
        self::assertSame([], $this->findings($plan("    command: [make, test]\n"), $gate('Bash(make test)')));

        $moved = $this->findings($plan("    command: [make, test]\n    cwd: sub\n"), $gate('Bash(make *)'));
        self::assertStringContainsString('"Bash(cd ./sub && make test)"', $moved[0]['message']);
        self::assertStringContainsString('a rule for the command alone does not match', $moved[0]['message']);
        self::assertSame([], $this->findings($plan("    command: [make, test]\n    cwd: sub\n"), $gate('Bash(cd ./sub && make test)')));

        $filled = $this->findings($plan("    command: [make, '{{target}}']\n"), $gate());
        self::assertSame(['warning'], array_column($filled, 'severity'));
        self::assertStringContainsString('"Bash(make *)"', $filled[0]['message']);
        self::assertSame([], $this->findings($plan("    command: [make, '{{target}}']\n"), $gate('Bash(make *)')));
        self::assertSame(['warning', 'warning'], array_column($this->findings($plan("    command: [make]\n    when: {stage: x, contains: y}\n"), $gate()), 'severity'));
        self::assertSame([], $this->findings($plan("    command: [make]\n")), 'no gate to ask');
    }

    /** @return iterable<string, array{string, ?string}> a command stage's keys, the pattern offered, null when none is */
    public static function offeredRules(): iterable
    {
        yield 'every literal word before the first token' => ["command: [php, /x/review-board.php, sweep, --run, '{{run}}']", 'Bash(php /x/review-board.php sweep --run *)'];
        yield 'a word that is part token' => ["command: [make, 'target-{{run}}', fast]", 'Bash(make *)'];
        yield 'the code of a shell' => ["command: [bash, -c, 'rm -r {{run}}']", null];
        yield 'the code of php' => ["command: [php, -d, 'memory_limit=1G', -r, 'f({{run}});']", null];
        yield 'an argument of fixed code' => ["command: [bash, -c, 'make \"\$1\"', x, '{{run}}']", "Bash(bash -c 'make \"\$1\"' x *)"];
        yield 'the script of an interpreter' => ["command: [/usr/bin/python3.12, '{{run}}']", null];
        yield 'the program' => ["command: ['{{run}}', now]", null];
        yield 'the program behind env' => ["command: [env, A=b, '{{run}}']", null];
        yield 'a directory' => ["command: [make, all]\n    cwd: 'libs/{{run}}'", 'Bash(cd ./libs/* && make all)'];
        yield 'a directory and a word' => ["command: [make, '{{run}}']\n    cwd: libs", 'Bash(cd ./libs && make *)'];
        yield 'a quote' => ["command: [make, \"it's\"]", null];
        yield 'a line break' => ['command: [sh, -c, "make a\nmake b"]', null];
        yield 'a known line' => ["command: [sh, -c, 'make a && make b']", "Bash(sh -c 'make a && make b')"];
    }

    /** @dataProvider offeredRules */
    public function testTheRuleALintOffersIsNarrowAndLetsTheCommandRun(string $keys, ?string $rule): void
    {
        $plan = "name: c\nstages:\n  - name: go\n    type: command\n    {$keys}\n";
        $around = static fn (array $rules): PlanSurroundings => new PlanSurroundings(gate: new PermissionGate(PermissionMode::Default, $rules));
        $found = $this->findings($plan, $around([]));
        self::assertCount(1, $found);
        if ($rule === null) {
            self::assertStringNotContainsString('"pattern"', $found[0]['message']);
            self::assertMatchesRegularExpression('/Name the program or the script in the plan|Put it in a script file/', $found[0]['message']);

            return;
        }

        self::assertSame(1, preg_match('/starts: (\{.*\})\./', $found[0]['message'], $offered), $found[0]['message']);
        $row = json_decode($offered[1], true);
        self::assertSame(['pattern' => $rule, 'action' => 'allow'], $row);
        self::assertSame([], $this->findings($plan, $around([new PermissionRule($row['pattern'], PermissionAction::from($row['action']))])));
    }

    /** @return iterable<string, array{string, ?string, ?string}> a command stage's keys, what is said, the corrected keys */
    public static function starts(): iterable
    {
        yield 'a line in one word' => ['command: ["git status --short"]', 'is one word', 'command: ["git","status","--short"]'];
        yield 'a line in one word with a token' => ['command: ["git show {{run}}"]', 'is one word', 'command: ["git","show","{{run}}"]'];
        yield 'a shell line in one word' => ['command: ["git status | wc -l"]', 'is one word', 'command: ["bash","-c","git status | wc -l"]'];
        yield 'a pipe between words' => ['command: [git, status, "|", wc, -l]', '"|" would be an argument', 'command: ["bash","-c","git status | wc -l"]'];
        yield 'a redirect' => ['command: [git, status, ">", "a file"]', '">" would be an argument', 'command: ["bash","-c","git status > \'a file\'"]'];
        yield 'two commands' => ['command: [git, status, "&&", git, log]', '"&&" would be an argument', 'command: ["bash","-c","git status && git log"]'];
        yield 'a home' => ['command: [ls, "~/x"]', '"~/x" would be passed on as it is written', 'command: ["bash","-c","ls ~/x"]'];
        yield 'a variable' => ['command: [ls, "$HOME/x"]', 'would be passed on', 'command: ["bash","-c","ls $HOME/x"]'];
        yield 'an assignment' => ['command: ["A=1", git, status]', 'sets a variable only in a shell', 'command: ["env","A=1","git","status"]'];
        yield 'a word of the shell' => ['command: [cd, libs]', 'is a word of the shell', null];
        yield 'no such program' => ['command: [no-such-program-x, a]', 'there is no program "no-such-program-x" on the PATH', null];
        yield 'no such file' => ['command: [./tools/go]', 'there is no program "./tools/go" at ', null];
        yield 'a file that is not executable' => ['command: [./run.sh, a]', 'is not executable', 'command: ["sh","./run.sh","a"]'];
        yield 'no such directory' => ["command: [git, status]\n    cwd: nowhere", 'cwd "nowhere" is no directory inside the project root', null];
        yield 'words that are meant' => ['command: [find, ., -name, "*.php", -exec, ls, "{}", ";"]', null, null];
        yield 'a pattern' => ['command: [grep, -r, "$HOMES", .]', null, null];
        yield 'a program known later' => ['command: ["{{run}}", a]', null, null];
    }

    /** @dataProvider starts */
    public function testACommandThatWillNotStartIsToldHow(string $keys, ?string $says, ?string $right): void
    {
        file_put_contents($this->root . '/run.sh', 'true');
        $plan = static fn (string $keys, string $before = ''): string => "name: c\nstages:\n{$before}  - name: go\n    type: command\n    {$keys}\n";
        foreach ([null, new PermissionGate(PermissionMode::BypassPermissions)] as $gate) {
            $found = $this->findings($plan($keys), new PlanSurroundings(root: $this->root, gate: $gate));
            self::assertSame($says === null ? [] : ['warning'], array_column($found, 'severity'), print_r($found, true));
        }
        if ($says === null) {
            return;
        }
        self::assertStringContainsString($says, $found[0]['message']);
        if ($right !== null) {
            self::assertStringContainsString("Write {$right}", $found[0]['message']);
            self::assertSame([], $this->findings($plan($right), new PlanSurroundings(root: $this->root, gate: $gate)), 'what it says to write starts');
        }

        $asked = $this->findings($plan($keys), new PlanSurroundings(root: $this->root, gate: new PermissionGate(PermissionMode::DontAsk)));
        self::assertCount(1, $asked);
        self::assertStringNotContainsString('"pattern"', $asked[0]['message'], 'no rule for a line that has to change');
        $made = $this->findings($plan($keys, "  - {name: make, prompt: write it}\n"), new PlanSurroundings(root: $this->root));
        self::assertCount(str_contains($says, 'no program "') || str_contains($says, 'no directory') ? 0 : 1, $made, 'an earlier stage may still make it');
    }

    /** Reduced from a real pipeline: its board did not know the run, so a finished round could not be booked. */
    public function testAPlanThatBooksUnderANameIsToldToCheckTheNameFirst(): void
    {
        $plan = static fn (string $first, string $book): string => "name: p\nstages:\n{$first}  - {name: drive, prompt: do it}\n  - {name: book, {$book}}\n";
        $command = 'type: command, command: [php, tools/board.php, book, --run, "{{run}}"]';
        $said = 'Before "drive" write `- {"name":"check","type":"command","command":["php","tools/board.php","<check>","--run","{{run}}"]}`, where <check> is';

        foreach ([$command, 'tools: [Bash, Read], prompt: "Book it. Run: php tools/board.php book --from <path> --run {{run}} and fix what fails."'] as $book) {
            $found = $this->findings($plan('', $book));
            self::assertSame(['warning'], array_column($found, 'severity'));
            self::assertStringContainsString($said, $found[0]['message']);
            self::assertStringContainsString('Let it exit non-zero here too when it took nothing', $found[0]['message']);
        }
        preg_match('/`- (\{.*?\})`/', $said, $line);
        self::assertSame([], $this->findings($plan('  - ' . str_replace('<check>', 'claim', $line[1]) . "\n", $command)));
        foreach (['type: command, command: [php, tools/board.php, sweep]', 'type: command, command: [make, "{{run}}"]', 'type: command, command: [php, tools/board.php, "{{drive.output}}"]'] as $other) {
            self::assertSame([], $this->findings($plan('', $other)), $other);
        }
    }

    public function testAListFarShorterThanTheLanesIsMentioned(): void
    {
        $plan = static fn (string $from, string $config = ''): string => "name: p\n{$config}stages:\n  - {name: each, type: parallel, from: {context: rows{$from}}, prompt: 'Do {{item}}'}\n";
        $rows = static fn (int $count): PlanSurroundings => new PlanSurroundings(['rows' => range(1, $count)]);

        self::assertStringContainsString('4 item(s) for 15 lanes (chunk: 15): at most 4 run at once', $this->findings($plan(', chunk: 15'), $rows(4))[0]['message'] ?? '');
        self::assertStringContainsString('2 item(s) for 6 lanes (maxConcurrent: 6)', $this->findings($plan(', chunk: 15', "config: {maxConcurrent: 6}\n"), $rows(2))[0]['message'] ?? '');
        self::assertSame([], $this->findings($plan(', chunk: 15'), $rows(8)));
        self::assertSame([], $this->findings($plan(''), $rows(1)));
    }

    /** Reduced from a real pipeline: an agent paid to run one line and to report its failure as an answer. */
    public function testAnAgentThatRunsOneFixedCommandIsToldToBeACommandStage(): void
    {
        $plan = static fn (string $prompt, string $tools = '[Bash]'): string => "name: p\nstages:\n  - name: sweep\n    tools: {$tools}\n    prompt: >\n      {$prompt}\n";
        $sweep = 'You run one command and report its output; you decide nothing. Run exactly: php /x/board.php sweep --run {{run}} and answer with its stdout verbatim. Do not run anything else.';

        $found = $this->findings($plan($sweep));
        self::assertSame(['warning'], array_column($found, 'severity'));
        self::assertStringContainsString('Write the whole stage as `- {"name":"sweep","type":"command","command":["php","/x/board.php","sweep","--run","{{run}}"]}`. A command stage takes none of these keys: prompt, tools.', $found[0]['message']);
        self::assertStringContainsString('does not say what <path> is', $this->findings($plan('Run exactly: php /x/board.php book --from <path> and answer with its stdout.'))[0]['message']);
        self::assertStringContainsString('["bash","-c","make test | tail -5"]', $this->findings($plan('Run exactly `make test | tail -5`.'))[0]['message']);

        foreach ([
            [$sweep, '[Bash, Read]'],
            ['Run `make test`, then find out why it fails and fix the cause.', '[Bash]'],
            ['Run `make lint` and run `make test`. Decide which failure matters.', '[Bash]'],
            ['First run only `git status`. If it is clean, implement the feature.', '[Bash]'],
            ['Run exactly one command: `php tools/x.php`. Then summarise its findings.', '[Bash]'],
            ['Run exactly `make test` and report which output matters.', '[Bash]'],
            ['Fix the parser. Run exactly `make test` and report its output.', '[Bash]'],
        ] as [$prompt, $tools]) {
            self::assertSame([], $this->findings($plan($prompt, $tools)), $prompt);
        }
    }

    /** The stage as the owner of a real pipeline wrote it: with keys that only an agent takes. */
    public function testTheCommandStageItProposesCanTakeTheStagesPlace(): void
    {
        $plan = "name: p\nstages:\n  - name: sweep\n    effort: low\n    tools: [Bash]\n    timeout: 300\n    capture: true\n    prompt: 'Run exactly: git status and answer with its stdout.'\n";
        $said = $this->findings($plan)[0]['message'];

        self::assertStringEndsWith('A command stage takes none of these keys: prompt, tools, effort, capture.', $said);
        self::assertSame(1, preg_match('/`(- \{.*\})`/', $said, $line));
        self::assertStringContainsString('"timeout":300', $line[1]);
        self::assertSame([], $this->findings("name: p\nstages:\n  {$line[1]}\n"));

        $lane = $this->findings("name: p\nstages:\n  - {name: all, type: parallel, agents: [{name: one, tools: [Bash], prompt: 'Run exactly: git status'}, {name: two, prompt: look}]}\n");
        self::assertStringContainsString('take it out of this one and write `- {"name":"one",', implode("\n", array_column($lane, 'message')));
    }

    public function testACommandInAPromptIsHeldAgainstTheTasksGrant(): void
    {
        $plan = static fn (string $prompt, string $tools): string => "name: p\nstages:\n  - {name: audit, tools: [{$tools}], prompt: \"{$prompt}\"}\n";

        $found = $this->findings($plan('FIRST run: git fetch -q origin master. Then run `make check`.', "Read, 'Bash(git fetch *)'"));
        self::assertCount(1, $found);
        self::assertStringContainsString('the prompt says to run `make check`, which none of the Bash patterns in tools: allows (Bash(git fetch *)). Add "Bash(make *)" to tools:.', $found[0]['message']);
        foreach ([
            'php tools/x.php --all' => '"Bash(php tools/x.php *)"',
            'git push origin' => '"Bash(git push *)"',
            'git -C libs push origin' => '"Bash(git -C libs push *)"',
            'git log --oneline | make check' => '"Bash(make *)"',
            'make check | tee log' => '"Bash(make *)" and "Bash(tee *)"',
            'bash -c x' => '"Bash(bash -c x)"',
            "make 'a b'" => '"Bash(make *)"',
        ] as $command => $right) {
            $grants = "Read, 'Bash(true *)'";
            $said = $this->findings($plan("Run `{$command}`.", $grants))[0]['message'];
            self::assertStringContainsString("Add {$right} to tools:.", $said);
            $grants .= ", '" . str_replace('" and "', "', '", trim($right, '"')) . "'";
            self::assertSame([], $this->findings($plan("Run `{$command}`.", $grants)), 'what it says to add is enough');
        }
        self::assertStringContainsString('grants no Bash. Add "Bash(make *)"', $this->findings($plan('Run `make check`.', 'Read'))[0]['message']);

        foreach (['1. Read it. 2. Run `make check`.', 'If it builds, run `make check`.', 'Build it, then run `make check`.', 'You must run: make check', 'Read it.\n- Run `make check`'] as $order) {
            self::assertCount(1, $this->findings($plan($order, 'Read')), $order);
        }

        foreach ([
            ['Run `git log --oneline` first.', "Read, 'Bash(git fetch *)'"],
            ['Do not run `make check`.', "Read, 'Bash(git fetch *)'"],
            ['The author must never have run `make check`.', 'Read'],
            ['Read what `make check` prints in CI.', 'Read'],
            ['Before each run: check the board.', 'Read'],
            ['In the last run: three tests failed.', 'Read'],
            ['Explain what happens when users run `make check`.', 'Read'],
            ['Find where we run `make check fix`.', 'Read'],
            ['The CI will run `make deploy all` afterwards.', 'Read'],
            ['Run `make check`.', "Bash, 'Bash(git fetch *)'"],
        ] as [$prompt, $tools]) {
            self::assertSame([], $this->findings($plan($prompt, $tools)), $prompt);
        }
    }

    /** @return list<array{severity: string, stage: string, message: string}> without what the plan's own text draws */
    private function findings(string $yaml, ?PlanSurroundings $around = null): array
    {
        $workflow = (new WorkflowRegistry($this->root))->fromYamlString($yaml, 'plan');
        $seed = ['run' => 1, 'target' => 1];
        $before = 'matches no run-context seed';

        return array_values(array_filter(
            WorkflowLinter::lint($workflow, $seed, around: $around)->findings,
            static fn (array $finding): bool => !str_contains($finding['message'], $before) || str_contains($finding['message'], 'Did you mean'),
        ));
    }
}
