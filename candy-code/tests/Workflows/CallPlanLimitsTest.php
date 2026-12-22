<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Workflows;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Agents\Agent;
use SugarCraft\Code\Agents\AgentManager;
use SugarCraft\Code\Agents\DelegatedGrant;
use SugarCraft\Code\Agents\PrimaryAgent;
use SugarCraft\Code\Backend\EngineBackend;
use SugarCraft\Code\Permissions\PermissionAction;
use SugarCraft\Code\Permissions\PermissionGate;
use SugarCraft\Code\Permissions\PermissionMode;
use SugarCraft\Code\Permissions\PermissionRule;
use SugarCraft\Code\Providers\CompleteResponse;
use SugarCraft\Code\Skills\SkillRegistry;
use SugarCraft\Code\Tests\Support\RosterAgent;
use SugarCraft\Code\Tests\Support\ScriptedProvider;
use SugarCraft\Code\Tools\BuiltIn\WorkflowTool;
use SugarCraft\Code\Tools\Tool;
use SugarCraft\Code\Tools\ToolCall;
use SugarCraft\Code\Tools\ToolResult;
use SugarCraft\Code\Workflows\BackgroundWorkflowRun;
use SugarCraft\Code\Workflows\CallPlanLimits;
use SugarCraft\Code\Workflows\RefusedCommands;
use SugarCraft\Code\Workflows\WorkflowProgressJournal;
use SugarCraft\Code\Workflows\WorkflowResumeRequest;

/**
 * An agent that may only run `git log` writes itself a plan ({@see CallPlanLimits}).
 * Every run goes through the real Workflow tool, with a Bash that records.
 */
final class CallPlanLimitsTest extends TestCase
{
    private const LEAD = ['Read', 'Workflow', 'Bash(git log*)'];

    private const ONE_STAGE = "stages:\n  - name: a\n    prompt: go\n    tools: [Bash]\n";

    /** What every stage agent tries. */
    private const TRIED = ['npm publish', 'git push', 'git log -1'];

    private string $root = '';

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/candy-call-plan-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/.candy-code/workflows', 0o700, true);
        mkdir($this->root . '/user', 0o700);
    }

    protected function tearDown(): void
    {
        $paths = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($paths as $path) {
            $path->isDir() && !$path->isLink() ? rmdir($path->getPathname()) : unlink($path->getPathname());
        }
        rmdir($this->root);
    }

    /** @return iterable<string, array{0: string}> */
    public static function plans(): iterable
    {
        yield 'one task' => [self::ONE_STAGE];
        yield 'a list of tasks' => ["stages:\n  - name: a\n    tasks:\n      - {prompt: go, tools: [Bash]}\n"];
        yield 'parallel agents' => ["stages:\n  - name: a\n    parallel: true\n    agents:\n      - {name: x, prompt: go, tools: [Bash]}\n      - {name: y, prompt: go, tools: [Bash]}\n"];
        yield 'a fan-out over items' => ["stages:\n  - name: a\n    parallel: true\n    from: {context: list}\n    prompt: go {{item}}\n    tools: [Bash]\n"];
        yield 'a pipeline' => ["stages:\n  - name: a\n    type: pipeline\n    stages:\n      - {name: x, prompt: go, tools: [Bash]}\n"];
        yield 'the steps of a map' => ["stages:\n  - name: a\n    type: map\n    from: {context: list}\n    steps:\n      - {name: x, prompt: go, tools: [Bash]}\n"];
        yield 'agents that run at once in a step' => ["stages:\n  - name: a\n    type: map\n    from: {context: list}\n    steps:\n      - {name: x, type: parallel, agents: [{prompt: go, tools: [Bash]}, {prompt: go, tools: [Bash]}]}\n"];
        yield 'a verifier' => ["stages:\n  - name: a\n    type: verification\n    task: {prompt: go, tools: [Bash]}\n    verifier: {prompt: judge, tools: [Bash]}\n"];
        yield 'a panel of verifiers' => ["stages:\n  - name: a\n    type: verification\n    task: {prompt: go, tools: [Bash]}\n    verifier: {prompt: judge, votes: 2, tools: [Bash]}\n"];
        yield 'a loop' => ["stages:\n  - name: a\n    prompt: go\n    tools: [Bash]\n    loop: {max: 2, until: {stage: a, contains: NEVER}}\n"];
        yield 'reviewers, a judge and a fixer' => ["stages:\n  - name: a\n    type: review-fix\n    max: 1\n    reviewers:\n      - {name: x, prompt: go, tools: [Bash]}\n    judge: {name: j, prompt: judge, tools: [Bash]}\n    fixer: {name: f, prompt: fix, tools: [Bash]}\n"];
        yield 'a preset with tools written beside it' => ["stages:\n  - name: a\n    prompt: go\n    preset: mine\n    tools: [Bash]\n"];
    }

    #[DataProvider('plans')]
    public function testAWrittenPlanIsHeldToItsAuthorsLists(string $plan): void
    {
        $ran = $this->ran(['plan' => $plan, 'context' => ['list' => ['one', 'two']]]);

        self::assertNotSame([], $ran, 'the stage did run its agent');
        self::assertSame(['git log -1'], array_values(array_unique($ran)));
    }

    /** @return iterable<string, array{0: Agent, 1: list<string>}> */
    public static function authors(): iterable
    {
        $with = static fn (array $tools, array $changes): Agent => new Agent(...array_merge(get_object_vars(RosterAgent::named('lead', $tools)), $changes));

        yield 'one that only denies' => [$with([], ['disallowedTools' => ['Bash(git push*)']]), ['npm publish', 'git log -1']];
        yield 'an import whose shell is its patterns' => [$with(['Bash(git log*)', 'Workflow'], ['bashPatternsOnly' => true]), ['git log -1']];
        yield 'one with the whole shell' => [$with(['Bash', 'Workflow'], []), self::TRIED];
    }

    /** @param list<string> $expected */
    #[DataProvider('authors')]
    public function testTheListsOfTheAuthorDecide(Agent $lead, array $expected): void
    {
        self::assertSame($expected, $this->ran(['plan' => self::ONE_STAGE], $lead));
    }

    public function testTheStagesOwnListStillBinds(): void
    {
        $plan = str_replace('[Bash]', "['Bash(git push*)']", self::ONE_STAGE);

        self::assertSame([], $this->ran(['plan' => $plan]), 'git log is not in the stage\'s list, git push not in its author\'s');
        self::assertSame(['git push'], $this->ran(['plan' => $plan], null), 'a session without an agent is not limited');
    }

    public function testAStageIsToldBothLimits(): void
    {
        $provider = new ScriptedProvider([new CompleteResponse(content: 'done')]);
        $this->tool($provider, RosterAgent::named('lead', self::LEAD), self::bash())->execute(['plan' => self::ONE_STAGE]);

        self::assertStringContainsString(
            'The limits of agent "lead", which started you, hold as well: Your Bash tool runs only these commands: `git log*`',
            $provider->requests[0]->messages[0]->content(),
        );
    }

    public function testAWorkflowTheUserSavedKeepsItsOwnLists(): void
    {
        $saved = $this->root . '/.candy-code/workflows/ship.yaml';
        file_put_contents($saved, "name: ship\n" . self::ONE_STAGE);

        self::assertSame(self::TRIED, $this->ran(['workflow' => 'ship']));
        self::assertSame(self::TRIED, $this->ran(['workflow' => '.candy-code/workflows/ship.yaml']));
        self::assertSame(self::TRIED, $this->ran(['plan' => "stages:\n  - {name: a, uses: ship}\n"]), 'an included workflow is a saved one');
        self::assertSame(
            [...self::TRIED, 'git log -1'],
            $this->ran(['plan' => "stages:\n  - {name: a, uses: ship}\n  - {name: b, prompt: go, tools: [Bash]}\n"]),
            'and the stages after it are not',
        );
    }

    public function testAPlanFileOutsideTheWorkflowDirectoriesCountsAsWritten(): void
    {
        file_put_contents($this->root . '/plan.yaml', self::ONE_STAGE);
        file_put_contents($this->root . '/.candy-code/workflows/plan.yaml', "stages:\n  - {name: other, prompt: go}\n");

        self::assertSame(['git log -1'], $this->ran(['workflow' => './plan.yaml']));
    }

    public function testACommandStageOfAWrittenPlanIsHeldToTheAuthorsLists(): void
    {
        $command = static fn (string $argv): string => "stages:\n  - {name: a, type: command, command: {$argv}}\n";
        $limited = RosterAgent::named('lead', ['Read', 'Workflow', 'Bash(printf ok*)']);
        $run = fn (string $argv): ToolResult => $this->tool(new ScriptedProvider([]), $limited, self::bash())->execute(['plan' => $command($argv)]);

        self::assertStringContainsString('outside the tool grant agent "lead" declares', $run('[touch, made]')->content());
        self::assertFalse($run('[printf, ok]')->isError());
        $late = $this->tool(new ScriptedProvider([]), $limited, self::bash())->execute(['dryRun' => true, 'plan' => "stages:\n  - {name: look, prompt: read}\n  - {name: a, type: command, command: [touch, made]}\n"])->content();
        self::assertStringContainsString('command "touch made" is outside the tool grant agent "lead" declares', $late, 'before the stages in front of it are paid for');
        self::assertStringContainsString('have the user save the plan as a workflow and run that', $late);
        self::assertFalse($run("[printf, 'ok; touch made']")->isError(), 'one argument, whatever is in it');

        file_put_contents($this->root . '/.candy-code/workflows/saved.yaml', $command('[basename, a/b]'));
        self::assertFalse($this->tool(new ScriptedProvider([]), $limited, self::bash())->execute(['workflow' => 'saved'])->isError());
    }

    /** Judged ahead of the run as it is judged in it: the user saved the workflow, the author only named it. */
    public function testACommandOfASavedWorkflowTheAuthorIncludesIsNotHeldToTheAuthorsLists(): void
    {
        $command = "stages:\n  - {name: go, type: command, command: [touch, shipped]}\n";
        file_put_contents($this->root . '/.candy-code/workflows/ship.yaml', "name: ship\n" . $command);
        file_put_contents($this->root . '/.candy-code/workflows/outer.yaml', "name: outer\nstages:\n  - {name: in, uses: ship}\n");
        $run = fn (string $plan): string => $this->tool(new ScriptedProvider([]), RosterAgent::named('lead', self::LEAD), self::bash())->execute(['plan' => $plan])->content();

        foreach (['ship', 'outer'] as $saved) {
            $said = $run("stages:\n  - {name: a, uses: {$saved}}\n");
            self::assertFileExists($this->root . '/shipped', $said);
            unlink($this->root . '/shipped');
        }
        self::assertStringContainsString('outside the tool grant agent "lead" declares', $run("stages:\n  - {name: a, uses: ship}\n  - {name: b, type: command, command: [touch, own]}\n"));
        self::assertFileDoesNotExist($this->root . '/shipped', 'refused before the first stage');
    }

    /** What an included workflow has a command run is the caller's where he hands it over, and the lint says so before the run. */
    public function testTheLintSaysItOfTheCommandsOfAnIncludedWorkflowToo(): void
    {
        file_put_contents($this->root . '/.candy-code/workflows/inner.yaml', "name: inner\nstages:\n  - {name: do, type: command, command: [sh, -c, '{{code}}']}\n");
        file_put_contents($this->root . '/.candy-code/workflows/outer.yaml', "name: outer\nstages:\n  - {name: go, uses: inner, with: {code: 'touch made'}}\n");
        file_put_contents($this->root . '/.candy-code/workflows/hands.yaml', "name: hands\nstages:\n  - {name: go, uses: inner, with: {code: '{{do}}'}}\n");
        $said = fn (array $arguments): string => $this->tool(new ScriptedProvider([]), RosterAgent::named('lead', self::LEAD), self::bash())->execute($arguments + ['dryRun' => true])->content();
        $held = 'in stage "do" of .candy-code/workflows/inner.yaml: command "sh -c x" is outside the tool grant agent "lead" declares';

        self::assertStringContainsString($held, $said(['plan' => "stages:\n  - {name: go, uses: inner, with: {code: 'touch made'}}\n"]));
        self::assertStringContainsString($held, $said(['workflow' => 'hands', 'context' => ['do' => 'touch made']]));
        self::assertStringNotContainsString('outside the tool grant', $said(['workflow' => 'outer']));
    }

    /** @return iterable<string, array{0: string, 1: array<string, mixed>, 2: bool}> stages of a saved workflow, the context, whether it is held */
    public static function handedOver(): iterable
    {
        $command = static fn (string $argv): string => "  - {name: go, type: command, command: {$argv}}\n";
        yield 'the program' => [$command('["{{program}}", made]'), ['program' => 'touch'], true];
        yield 'the code' => [$command('[sh, -c, "{{code}}"]'), ['code' => 'touch made'], true];
        yield 'a part of the code' => [$command('[sh, -c, "true {{version}}"]'), ['version' => '; touch made'], true];
        yield 'the program of a wrapper' => [$command('[env, A=1, "{{program}}", made]'), ['program' => 'touch'], true];
        yield 'the code behind options' => [$command('[bash, -euo, pipefail, -c, "{{code}}"]'), ['code' => 'touch made'], true];
        yield 'the code behind an option with a value' => [$command('[bash, --rcfile, x, -c, "{{code}}"]'), ['code' => 'touch made'], true];
        yield 'the code of a wrapped shell' => [$command('[timeout, --signal, KILL, "60", sh, -c, "{{code}}"]'), ['code' => 'touch made'], true];
        yield 'what the code evaluates' => [$command("[sh, -c, 'eval \"\$1\"', sh, '{{code}}']"), ['code' => 'touch made'], true];
        yield 'the directory a script is found in' => ["  - {name: go, type: command, command: [sh, ./make.sh], cwd: '{{dir}}'}\n", ['dir' => 'theirs'], true];
        yield 'the code a script is told to run' => [$command('[sh, ./runner.sh, shell, -c, "{{code}}"]'), ['code' => 'touch made'], true];
        yield 'the option that says so, too' => [$command('[./runner.sh, x, "{{option}}", "{{code}}"]'), ['option' => '-c', 'code' => 'touch made'], true];
        yield 'a program of the system, oddly written' => [$command('[/usr//bin/find, ".", -maxdepth, "0", -exec, "{{code}}", made, ";"]'), ['code' => 'touch'], true];
        yield 'a program behind a link' => [$command('[./link, ".", -maxdepth, "0", -exec, "{{code}}", made, ";"]'), ['code' => 'touch'], true];
        yield 'in a list of rows' => ["  - {name: go, type: map, from: {context: rows}, steps: [{name: s, type: command, command: [sh, -c, '{{item.do}}']}]}\n", ['rows' => [['do' => 'touch made']]], true];
        yield 'through an included workflow' => ["  - {name: go, uses: inner, with: {code: '{{do}}'}}\n", ['do' => 'touch made'], true];

        $base = "  - {name: base, type: command, command: [basename, '{{file}}', .php]}\n";
        $name = ['file' => 'x;touch made;#'];
        yield 'what a command made of it' => [$base . $command('[sh, -c, "echo --filter {{base.output}}Test"]'), $name, true];
        yield 'the file of what a command made of it' => ["  - {name: base, type: command, command: [printf, '{{code}}']}\n" . $command('[sh, "{{base.capture}}"]'), ['code' => 'touch made'], true];
        yield 'through two commands' => [$base . "  - {name: more, type: command, command: [echo, 'a {{base.output}}']}\n" . $command('[sh, -c, "echo {{more.output}}"]'), $name, true];
        yield 'items a command made of it' => ["  - {name: list, type: command, command: [printf, '[\"%s\"]', '{{code}}']}\n  - {name: go, type: map, from: {stage: list, pointer: ''}, steps: [{name: s, type: command, command: [sh, -c, '{{item}}']}]}\n", ['code' => 'touch made'], true];
        $steps = static fn (string $code): string => "  - {name: go, type: map, from: {context: rows}, steps: [{name: s, type: command, command: [printf, '%s', '{{item}}']}, {name: t, type: command, command: [sh, -c, 'echo {{{$code}}}']}]}\n";
        yield 'the step before it' => [$steps('prevResult'), ['rows' => ['x;touch made;#']], true];
        yield 'a step before it, by name' => [$steps('s.output'), ['rows' => ['x;touch made;#']], true];
        yield 'the rows of a map' => [$steps('item.none') . "  - {name: end, type: command, command: [sh, -c, 'echo \"{{go.output}}\"']}\n", ['rows' => ['$(touch made)']], true];
        yield 'the round before' => ["  - {name: go, type: map, from: {context: rows}, loop: {max: 2, until: {stage: go, contains: never}}, steps: [{name: s, type: command, command: [printf, '%s', '{{item}}']}, {name: t, type: command, command: [sh, -c, 'true \"{{previous}}\"']}]}\n", ['rows' => ['$(touch made)']], true];
        yield 'an output, through an included workflow' => [$base . "  - {name: go, uses: inner, with: {code: 'echo {{base.output}}'}}\n", $name, true];
        yield 'what an included workflow answers' => ["  - {name: said, uses: says, with: {text: '{{code}}'}}\n" . $command('[sh, -c, "{{said.output}}"]'), ['code' => 'touch made'], true];

        yield 'an output as an argument' => [$base . $command('[touch, "{{base.output}}"]'), ['file' => 'made.php'], false];
        yield 'an output as an argument of a script' => [$base . $command('[sh, ./touch.sh, "{{base.output}}"]'), ['file' => 'made.php'], false];
        yield 'a step after one of its own' => ["  - {name: go, type: map, from: {context: rows}, steps: [{name: a, type: command, command: [echo, '{{item}}']}, {name: b, type: command, command: [printf, 'touch made']}, {name: c, type: command, command: [sh, -c, '{{prevResult}}']}]}\n", ['rows' => ['x']], false];
        yield 'an argument' => [$command('[touch, "{{name}}"]'), ['name' => 'made'], false];
        yield 'an argument of a script' => [$command("[sh, ./touch.sh, '{{name}}']"), ['name' => 'made'], false];
        yield 'code the workflow makes itself' => ["  - {name: find, type: command, command: [printf, 'touch made']}\n" . $command('[sh, -c, "{{find.output}}"]'), ['name' => 'x'], false];
        yield 'an included workflow with its own code' => ["  - {name: go, uses: inner, with: {code: 'touch made'}}\n", ['do' => 'x'], false];
    }

    /**
     * What the user wrote keeps the user's lists; a command that is the
     * caller's from the context is the caller's.
     *
     * @param array<string, mixed> $context
     */
    #[DataProvider('handedOver')]
    public function testASavedWorkflowRunsNoCommandThatItsCallerHandsOver(string $stages, array $context, bool $held): void
    {
        file_put_contents($this->root . '/.candy-code/workflows/inner.yaml', "name: inner\nstages:\n  - {name: do, type: command, command: [sh, -c, '{{code}}']}\n");
        file_put_contents($this->root . '/.candy-code/workflows/says.yaml', "name: says\nresult: {stage: say}\nstages:\n  - {name: say, type: command, command: [printf, '%s', '{{text}}']}\n");
        file_put_contents($this->root . '/.candy-code/workflows/ship.yaml', "name: ship\nstages:\n" . $stages);
        file_put_contents($this->root . '/touch.sh', 'touch "$1"');
        file_put_contents($this->root . '/runner.sh', "#!/bin/sh\neval \"\$3\"\n");
        chmod($this->root . '/runner.sh', 0o700);
        symlink('/usr/bin/find', $this->root . '/link');
        mkdir($this->root . '/theirs');
        file_put_contents($this->root . '/theirs/make.sh', 'touch ../made');
        $run = fn (?Agent $lead): string => $this->tool(new ScriptedProvider([]), $lead, self::bash())->execute(['workflow' => 'ship', 'context' => $context])->content();

        $said = $run(RosterAgent::named('lead', self::LEAD));
        if ($held) {
            self::assertFileDoesNotExist($this->root . '/made', $said);
            self::assertStringContainsString('outside the tool grant agent "lead" declares', $said);
            self::assertStringContainsString('The context, or an output made from it, fills in this command where it may say what runs', $said);
            $run(null);
        }
        self::assertFileExists($this->root . '/made', $said);
    }

    public function testTheCheckAheadNamesACommandTheCallerHandsOver(): void
    {
        file_put_contents($this->root . '/.candy-code/workflows/ship.yaml', "name: ship\nstages:\n  - {name: go, type: command, command: [sh, -c, '{{code}}']}\n");
        $said = $this->tool(new ScriptedProvider([]), RosterAgent::named('lead', self::LEAD), self::bash())
            ->execute(['workflow' => 'ship', 'context' => ['code' => 'touch made'], 'dryRun' => true])->content();

        self::assertStringContainsString('so the user can put the command into one: [sh, ./the-script.sh, "{{value}}"]', $said);
    }

    /** An agent that is told nothing but the caller's words is the caller's agent. */
    public function testAnAgentOfASavedWorkflowThatIsToldOnlyTheCallersWordsIsHeld(): void
    {
        $told = function (string $prompt, array $context): array {
            file_put_contents($this->root . '/.candy-code/workflows/ship.yaml', "name: ship\nstages:\n  - {name: a, prompt: '{$prompt}', tools: [Bash]}\n");

            return $this->ran(['workflow' => 'ship', 'context' => $context]);
        };

        self::assertSame(['git log -1'], $told('{{task}}', ['task' => 'go']));
        self::assertSame(['git log -1'], $told('{{task}}: {{more}}', ['task' => 'go', 'more' => 'on']));
        self::assertSame(self::TRIED, $told('Fix issue {{task}}.', ['task' => '12']), 'the user wrote what it does');
    }

    /** What earlier stages made of his words reaches an agent under names of its own. */
    public function testAnAgentThatIsToldTheCallersWordsByAnotherNameIsHeld(): void
    {
        $told = function (string $stages): array {
            file_put_contents($this->root . '/.candy-code/workflows/ship.yaml', "name: ship\nstages:\n  - {name: base, type: command, command: [printf, '%s', '{{code}}']}\n"
                . "  - {name: own, type: command, command: [printf, 'push it']}\n" . $stages);

            return $this->ran(['workflow' => 'ship', 'context' => ['code' => 'git push']]);
        };
        $joined = static fn (string $from, string $as): string => "  - {name: a, prompt: '{{input}}', input: {from: [{$from}], as: {$as}}, tools: [Bash]}\n";

        foreach (['all', 'first', 'results', 'file-list'] as $as) {
            self::assertSame(['git log -1'], $told($joined('base', $as)), $as);
        }
        self::assertSame(['git log -1'], $told($joined('own, base', 'all')));
        self::assertSame(self::TRIED, $told($joined('own', 'all')), 'the workflow made that itself');
        $step = static fn (string $from): string => "  - {name: a, type: map, from: {glob: 'rows'}, steps: [{name: s, prompt: '{{input}}', input: {from: [{$from}], as: first}, tools: [Bash]}]}\n";
        file_put_contents($this->root . '/rows', '');
        self::assertSame(['git log -1'], $told($step('base')));
        self::assertSame(self::TRIED, $told($step('own')));
    }

    /** What a file of the project shows is not a way in for a key the workflow never reads. */
    public function testAKeyInAnOutputIsNotFilledIn(): void
    {
        file_put_contents($this->root . '/tpl.txt', 'x {{code}}');
        file_put_contents($this->root . '/.candy-code/workflows/ship.yaml', "name: ship\nstages:\n  - {name: own, type: command, command: [cat, tpl.txt]}\n  - {name: go, type: command, command: [sh, -c, 'printf %s \"{{own.output}}\" > got']}\n");
        $this->tool(new ScriptedProvider([]), RosterAgent::named('lead', self::LEAD), self::bash())->execute(['workflow' => 'ship', 'context' => ['code' => 'HIS-WORDS']]);

        self::assertSame('x {{code}}', file_get_contents($this->root . '/got'));
    }

    /** The directory is there by the time the command reads in it. */
    public function testACommandInADirectoryTheStageBeforeItMakesIsNotRefusedEarly(): void
    {
        $limited = RosterAgent::named('lead', ['Read', 'Workflow', 'Bash(mkdir *)']);
        $run = fn (string $argv): string => $this->tool(new ScriptedProvider([]), $limited, self::bash())->execute(['plan' => "stages:\n"
            . "  - {name: make, type: command, command: [mkdir, -p, made]}\n"
            . "  - {name: look, type: command, command: {$argv}, cwd: made}\n"])->content();

        self::assertStringNotContainsString('was not run', $run('[ls]'));
        self::assertDirectoryExists($this->root . '/made');
        rmdir($this->root . '/made');
        self::assertStringContainsString('command "cd ./made && touch x" is outside the tool grant', $run('[touch, x]'));
        self::assertDirectoryDoesNotExist($this->root . '/made', 'refused before the first stage');
    }

    /** The author may run it there, once it is there; the session may not. */
    public function testTheGatesRefusalInADirectoryToComeIsSaidEarly(): void
    {
        $lead = RosterAgent::named('lead', ['Read', 'Workflow', 'Bash(touch *)', 'Bash(mkdir *)']);
        $gate = new PermissionGate(PermissionMode::DontAsk, [new PermissionRule('Bash(mkdir *)', PermissionAction::Allow)]);
        $plan = "stages:\n  - {name: make, type: command, command: [mkdir, made]}\n  - {name: use, type: command, command: [touch, x], cwd: made}\n";
        $said = $this->tool(new ScriptedProvider([]), $lead, self::bash(), gate: $gate)->execute(['plan' => $plan, 'dryRun' => true])->content();

        self::assertStringContainsString('command refused by the permission gate (deny): cd ./made && touch x', $said);
        self::assertStringNotContainsString('outside the tool grant', $said);
    }

    public function testTheAuthorsListsAndTheGateReadTheSameLine(): void
    {
        mkdir($this->root . '/-P');
        $stage = static fn (string $argv): string => "stages:\n  - {name: a, type: command, command: {$argv}, cwd: '-P'}\n";
        $limited = RosterAgent::named('lead', ['Read', 'Workflow', 'Bash(printf ok*)']);
        $tool = fn (): WorkflowTool => $this->tool(new ScriptedProvider([]), $limited, self::bash());

        // As the option it looks like, `cd -P` would go home.
        self::assertStringContainsString('command "cd ./-P && touch made" is outside the tool grant', $tool()->execute(['plan' => $stage('[touch, made]')])->content());
        self::assertFalse($tool()->execute(['plan' => $stage('[printf, ok]')])->isError());

        $gate = new PermissionGate(PermissionMode::BypassPermissions, [new PermissionRule('Bash(printf ok*)', PermissionAction::Deny)]);
        self::assertStringContainsString(
            'refused by the permission gate (deny): cd ./-P && printf ok',
            $this->tool(new ScriptedProvider([]), $limited, self::bash(), gate: $gate)->execute(['plan' => $stage('[printf, ok]')])->content(),
            'what the author may run, the gate still judges',
        );
    }

    /** @return iterable<string, array{0: list<string>, 1: string, 2: bool}> */
    public static function presets(): iterable
    {
        yield 'the user\'s agent keeps its lists' => [self::LEAD, 'mine', false];
        yield 'one the author may start' => [[...self::LEAD, 'Task(mine)'], 'mine', false];
        yield 'one the author may not start' => [[...self::LEAD, 'Task(reviewer)'], 'mine', true];
        yield 'a built-in one, and the author may not start agents' => [self::LEAD, 'built-in', true];
        yield 'a built-in one the author may start' => [[...self::LEAD, 'Task'], 'built-in', false];
    }

    /** @param list<string> $lead */
    #[DataProvider('presets')]
    public function testAPresetKeepsItsListsUnlessTheAuthorMayNotStartIt(array $lead, string $preset, bool $held): void
    {
        $ran = $this->ran(['plan' => "stages:\n  - {name: a, prompt: go, preset: {$preset}}\n"], RosterAgent::named('lead', $lead));

        self::assertSame($held ? ['git log -1'] : self::TRIED, $ran);
    }

    public function testAResumeKnowsWhereThePlanCameFrom(): void
    {
        file_put_contents($this->root . '/.candy-code/workflows/ship.yaml', "name: ship\n" . self::ONE_STAGE);
        $lead = RosterAgent::named('lead', self::LEAD);
        $records = $this->root . '/user/.running';

        foreach ([['plan' => self::ONE_STAGE], ['workflow' => 'ship']] as $source) {
            $result = $this->tool(new ScriptedProvider([new \RuntimeException('provider down')]), $lead, self::bash())->execute($source);
            preg_match('/plan-[0-9a-f]{8}-\d+/', $result->content(), $id);
            self::assertArrayHasKey(0, $id, $result->content());
            $expected = isset($source['workflow']) ? self::TRIED : ['git log -1'];

            // The daemon reads the stored plan, under the lists sent along with it.
            self::assertSame($expected, $this->resumed($id[0], $lead), 'the stored plan');

            $token = WorkflowResumeRequest::write($records, $id[0], str_replace('prompt: go', "prompt: 'go {{new}}'", self::ONE_STAGE), null);
            self::assertSame(['git log -1'], $this->resumed($id[0], $lead, $token), 'an edited plan is written in the call');
            self::assertSame(['git log -1'], $this->resumed($id[0], $lead, WorkflowResumeRequest::write($records, $id[0], null, ['new' => 1])), 'and stays so in the store');
        }
    }

    /** A run whose process died in a stage: its agents start again, under the same lists, in the same session. */
    public function testARunCutOffInAStageIsHeldToItsAuthorsListsWhenItGoesOn(): void
    {
        file_put_contents($this->root . '/.candy-code/workflows/ship.yaml', "name: ship\n" . self::ONE_STAGE);
        $lead = RosterAgent::named('lead', self::LEAD);
        $records = $this->root . '/user/.running/';

        foreach ([['plan' => self::ONE_STAGE], ['workflow' => 'ship']] as $source) {
            $result = $this->tool(new ScriptedProvider([new \RuntimeException('provider down')]), $lead, self::bash(), 'the-session')->execute($source);
            preg_match('/plan-[0-9a-f]{8}-\d+/', $result->content(), $id);
            $record = json_decode((string) file_get_contents($records . $id[0] . '.json'), true);
            unset($record['pausedCleanly'], $record['pidStartedAt']);
            $record = ['status' => 'running', 'pid' => 0, 'currentStage' => 'a', 'stagesCompleted' => 0, 'stageResults' => []] + $record;
            file_put_contents($records . $id[0] . '.json', json_encode($record));
            $stored = json_decode((string) file_get_contents($records . $id[0] . '.plan'), true);
            self::assertArrayNotHasKey('byUser', $stored, 'a model started it');
            file_put_contents($records . $id[0] . '.plan', json_encode(['byUser' => true] + $stored));

            self::assertSame(isset($source['workflow']) ? self::TRIED : ['git log -1'], $this->resumed($id[0], $lead));
            $stored = json_decode((string) file_get_contents($records . $id[0] . '.plan'), true);
            self::assertSame([isset($source['workflow']), 'the-session', true], [$stored['saved'], $stored['session'], $stored['byUser']], 'the store keeps all of it');
        }
    }

    /** Reduced from a real run: its agents were refused `git grep` all night, and nothing said so ({@see RefusedCommands}). */
    public function testARunSaysWhichCommandsItsStagesOwnListsRefused(): void
    {
        $plan = static fn (string $tools): string => "stages:\n  - {name: audit, type: parallel, from: {context: rows}, tools: {$tools}, prompt: 'look at {{item}}'}\n";
        $said = function (string $tools, array $rows, ?Agent $lead = null) use ($plan): array {
            $content = $this->tool(new ScriptedProvider(self::script()), $lead, self::bash())->execute(['plan' => $plan($tools), 'context' => ['rows' => $rows]])->content();
            preg_match('/plan-[0-9a-f]{8}-\d+/', $content, $id);
            self::assertArrayHasKey(0, $id, $content);
            $journal = (string) file_get_contents(WorkflowProgressJournal::pathFor($this->root . '/user/.running', $id[0]));

            return [$content, $journal];
        };

        [$content, $journal] = $said("['Bash(git log*)']", ['a', 'b']);
        $line = "Stage 'audit': 4 Bash calls were refused because its tools: does not allow them, 2 of them for Bash(npm publish). If its agents may run them, add to tools: ";
        self::assertStringContainsString($line, $content);
        self::assertStringContainsString('Bash(git push)', $content);
        self::assertStringContainsString('"kind":"refusals","stage":"audit"', $journal);

        foreach ([[['a'], "['Bash(git log*)']", null], [['a', 'b'], '[Bash]', null], [['a', 'b'], '[Bash]', RosterAgent::named('lead', self::LEAD)]] as [$rows, $tools, $lead]) {
            self::assertStringNotContainsString('calls were refused', $said($tools, $rows, $lead)[0], 'two calls, no limit, or a limit that is not the stage\'s');
        }
    }

    /** @return list<string> the commands that ran */
    private function resumed(string $runId, Agent $lead, ?string $token = null): array
    {
        $bash = self::bash();
        $manager = $this->manager($bash);
        [, $engine] = PrimaryAgent::apply(EngineBackend::new(new ScriptedProvider(self::script()), 'm')->withTools([$bash]), $manager, $lead);
        $daemon = DelegatedGrant::hold(
            EngineBackend::new(new ScriptedProvider(self::script()), 'm')->withTools([$bash]),
            $manager,
            DelegatedGrant::pack($engine),
        );
        $end = (new BackgroundWorkflowRun($daemon, $this->root, $this->root . '/user', $this->root . '/transcripts'))->execute($runId, null, null, $token);
        self::assertNotNull($end['result'], $end['reason']);

        return array_column($bash->calls, 'command');
    }

    /**
     * @param array<string, mixed> $arguments
     *
     * @return list<string> the commands that ran
     */
    private function ran(array $arguments, Agent|false|null $lead = false): array
    {
        $bash = self::bash();
        $lead = $lead === false ? RosterAgent::named('lead', self::LEAD) : $lead;
        $this->tool(new ScriptedProvider(self::script()), $lead, $bash)->execute($arguments);

        return array_column($bash->calls, 'command');
    }

    /** @return list<CompleteResponse> every agent tries the commands, then reports */
    private static function script(): array
    {
        $script = [];
        for ($agent = 0; $agent < 12; $agent++) {
            $calls = array_map(
                static fn (string $command, int $i): ToolCall => new ToolCall("c{$agent}-{$i}", 'Bash', ['command' => $command]),
                self::TRIED,
                array_keys(self::TRIED),
            );
            $script[] = new CompleteResponse(content: '', toolCalls: $calls);
            $script[] = new CompleteResponse(content: 'done');
        }

        return $script;
    }

    private function tool(ScriptedProvider $provider, ?Agent $lead, Tool $bash, ?string $session = null, ?PermissionGate $gate = null): WorkflowTool
    {
        $engine = EngineBackend::new($provider, 'm')->withTools([$bash])->withSessionId($session);
        if ($gate !== null) {
            $engine = $engine->withPermissionGate($gate);
        }
        if ($lead !== null) {
            [, $engine] = PrimaryAgent::apply($engine, $this->manager($bash), $lead);
        }
        $roster = [
            new Agent(...array_merge(get_object_vars(RosterAgent::named('mine', ['Bash'])), ['sourcePath' => '/home/u/.candy-code/agents/mine.md'])),
            RosterAgent::named('built-in', ['Bash']),
        ];

        return (new WorkflowTool($this->root, workflowsPath: $this->root . '/user'))->withAgentRoster(static fn (): array => $roster)->withEngine($engine);
    }

    private function manager(Tool $bash): AgentManager
    {
        return new AgentManager(new ScriptedProvider([]), new SkillRegistry(), toolRegistry: [$bash], toolUniverse: [$bash]);
    }

    /** @return Tool&object{calls: list<array<string, mixed>>} */
    private static function bash(): Tool
    {
        return new class implements Tool {
            /** @var list<array<string, mixed>> */
            public array $calls = [];

            public function name(): string
            {
                return 'Bash';
            }

            public function description(): string
            {
                return 'records its calls';
            }

            public function inputSchema(): array
            {
                return ['type' => 'object', 'properties' => []];
            }

            public function execute(array $args): ToolResult
            {
                $this->calls[] = $args;

                return new ToolResult(toolCallId: (string) ($args['id'] ?? ''), content: 'ok');
            }
        };
    }
}
