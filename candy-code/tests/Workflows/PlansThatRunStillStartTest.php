<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Workflows;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Agents\Agent;
use SugarCraft\Code\Agents\AgentManager;
use SugarCraft\Code\Agents\PrimaryAgent;
use SugarCraft\Code\Backend\EngineBackend;
use SugarCraft\Code\Permissions\PermissionAction;
use SugarCraft\Code\Permissions\PermissionGate;
use SugarCraft\Code\Permissions\PermissionMode;
use SugarCraft\Code\Permissions\PermissionRule;
use SugarCraft\Code\Permissions\SafetyClassifier;
use SugarCraft\Code\Providers\CompleteResponse;
use SugarCraft\Code\Skills\SkillRegistry;
use SugarCraft\Code\Tests\Support\DrainsSharedLoopTrait;
use SugarCraft\Code\Tests\Support\RosterAgent;
use SugarCraft\Code\Tests\Support\ScriptedProvider;
use SugarCraft\Code\Tools\BuiltIn\WorkflowTool;
use SugarCraft\Code\Tools\Tool;
use SugarCraft\Code\Tools\ToolCall;
use SugarCraft\Code\Tools\ToolResult;
use SugarCraft\Code\Workflows\PlanSurroundings;
use SugarCraft\Code\Workflows\WorkflowLinter;
use SugarCraft\Code\Workflows\WorkflowRegistry;

/**
 * A plan that runs must not be refused because a check looked too early: what
 * a stage meets may be made by the stages before it. Every plan here goes
 * through the real Workflow tool, its commands for real, under each mode and
 * for an agent with a list of its own.
 */
final class PlansThatRunStillStartTest extends TestCase
{
    use DrainsSharedLoopTrait;

    private const EVERYWHERE = ['default', 'accept-edits', 'plan', 'auto', 'limited agent'];

    /** Where nothing runs but what a rule or the agent's own patterns name, also not a command that only reads. */
    private const BY_RULE = ['dont-ask', 'patterns only'];

    /** Where a command that is on no list of the agent's own may run. */
    private const UNLIMITED = ['default', 'accept-edits', 'plan', 'auto'];

    private const SHIPPED = __DIR__ . '/../../examples/workflows';

    /** The tools the plans name, each a stand-in: only command stages do anything. */
    private const TOOLS = ['Bash', 'Read', 'Grep', 'Glob', 'Write', 'Edit', 'WebSearch', 'WebFetch'];

    private const LISTS = ['Read', 'Grep', 'Glob', 'Write', 'Edit', 'WebSearch', 'WebFetch', 'Workflow', 'Bash(git log*)', 'Bash(sh make.sh *)', 'Bash(sh out/run.sh)', 'Bash(php tools/board.php *)'];

    private const MAKE_BOARD = "  - {name: make, type: command, command: [sh, make.sh, board]}\n";

    private const DRIVE = "  - {name: drive, type: map, from: {queue: plan/board.jsonl}, steps: [{name: go, prompt: 'Do {{item.id}}'}]}\n";

    private string $root = '';

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/candy-still-start-' . bin2hex(random_bytes(6));
        mkdir($this->root, 0o700);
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

    /** @return iterable<string, array{0: string, 1: list<string>, 2?: array<string, mixed>}> the plan, where it runs, its context */
    public static function plans(): iterable
    {
        $write = "  - {name: make, prompt: write it}\n";
        $command = static fn (string $argv, string $cwd = 'out'): string => "  - {name: use, type: command, command: {$argv}, cwd: {$cwd}}\n";
        $made = str_replace('board]', 'out]', self::MAKE_BOARD);

        yield 'a board and its directory from a command' => [self::MAKE_BOARD . self::DRIVE, self::EVERYWHERE];
        yield 'a directory from a command' => [$made . $command('[ls]'), self::EVERYWHERE];
        yield 'a file in a directory from a command' => [$made . $command('[cat, r.txt]'), self::EVERYWHERE];
        yield 'an allowed command in a directory from a command' => [$made . $command('[sh, make.sh, none]', 'out/deep'), self::EVERYWHERE];
        yield 'a directory reached through a link a command turns' => [$made . $command('[ls]', 'link'), self::EVERYWHERE];
        yield 'a file reached through a link a command turns' => [$made . "  - {name: use, type: command, command: [cat, link/r.txt]}\n", self::EVERYWHERE];
        yield 'a program from a command' => [$made . "  - {name: use, type: command, command: [./out/tool]}\n", self::UNLIMITED];
        yield 'a map step in a directory from a command' => [$made . "  - {name: each, type: map, from: {context: rows}, steps: [{name: use, type: command, command: [ls], cwd: out}]}\n", self::EVERYWHERE, ['rows' => ['a']]];
        yield 'a saved workflow with a command of its own' => ["  - {name: a, uses: ship}\n", self::EVERYWHERE];
        yield 'a saved workflow that reads what a command made' => [$made . "  - {name: a, uses: look}\n", self::EVERYWHERE];
        yield 'a command the rules allow' => [$write . "  - {name: use, type: command, command: [touch, shipped]}\n", self::UNLIMITED];
        yield 'boards a command writes again between two maps' => [
            self::MAKE_BOARD . self::DRIVE . str_replace('name: make', 'name: again', str_replace('board]', 'reboard]', self::MAKE_BOARD)) . str_replace('name: drive', 'name: rest', self::DRIVE),
            [...self::EVERYWHERE, ...self::BY_RULE],
        ];
        yield 'a repository a command makes' => [str_replace('board]', 'repo]', self::MAKE_BOARD) . "  - {name: use, type: command, command: [git, status, --short]}\n  - {name: log, type: command, command: [git, log, --oneline]}\n", self::EVERYWHERE];
        yield 'a repository a command cleans' => [
            str_replace('board]', 'repo]', self::MAKE_BOARD) . str_replace(['name: make', 'board]'], ['name: clean', 'clean]'], self::MAKE_BOARD) . "  - {name: use, type: command, command: [git, diff, --stat]}\n",
            self::EVERYWHERE,
        ];
        yield 'commands the rules name, in a directory from a command' => [$made . $command('[sh, make.sh, none]', 'out/deep'), ['dont-ask']];
        yield 'commands the patterns name' => [self::MAKE_BOARD . self::DRIVE . str_replace('name: make', 'name: out', $made), self::BY_RULE];
        yield 'a list of plain values' => ["  - {name: each, type: parallel, from: {context: rows}, prompt: 'Do {{item}}'}\n", self::EVERYWHERE, ['rows' => ['a', 'b']]];

        $step = static fn (string $name, string $more, string $prompt): string => "      - {name: {$name}, preset: mine, timeout: 60, {$more}prompt: '{$prompt}'}\n";
        yield 'a wave of rows, booked by an agent' => [
            "  - name: drive\n    type: map\n    capture: true\n    minSuccess: 1\n    from: {context: steps, key: /id, chunk: 15}\n    steps:\n"
            . $step('impl', 'outputSchema: {type: object, properties: {landed: {type: boolean}, notes: {type: string}}, required: [landed, notes]}, ', 'Step {{item.id}} in {{item.lane}}, run {{run}}. Ruling: {{item.ruling}}')
            . $step('review', 'when: {step: impl, pointer: /landed, equals: "true"}, retries: 1, ', 'Review {{item.id}}: {{impl.notes}}')
            . "  - name: book\n    effort: low\n    tools: [Bash]\n    timeout: 60\n    prompt: |\n      Run exactly: php tools/review-board.php book --from-capture <path> --run {{run}}\n      and answer with its stdout verbatim.\n\n      {{drive.output}}\n"
            . "  - name: sweep\n    effort: low\n    tools: [Bash]\n    timeout: 60\n    prompt: 'Run exactly: php tools/review-board.php sweep --run {{run}} and answer with its stdout.'\n",
            self::EVERYWHERE,
            ['run' => 'r1', 'steps' => [['id' => 'a', 'lane' => 'l1', 'ruling' => 'none']]],
        ];
        yield 'an audit with scoped tools' => [
            "  - name: audit\n    type: map\n    from: {context: audit_units}\n    capture: perItem\n    minSuccess: \"95%\"\n    steps:\n"
            . "      - {name: audit, tools: [Read, Grep, 'Bash(git fetch *)', 'Bash(git show *)'], maxTurns: 6, prompt: 'Audit {{item.id}}. FIRST run: git fetch -q origin master.'}\n",
            self::EVERYWHERE,
            ['audit_units' => [['id' => 'u1']]],
        ];

        $contexts = ['fix-wave' => ['files' => ['a.php', 'b.php'], 'instruction' => 'tidy'], 'sweep-and-fix' => ['files' => ['a.php']], 'review-each-file' => ['files' => ['a.php']], 'confirmed-findings' => ['path' => 'src']];
        foreach ((new WorkflowRegistry(self::SHIPPED))->list() as $name) {
            yield "shipped: {$name}" => [$name, self::EVERYWHERE, $contexts[$name] ?? ['question' => 'why']];
        }
    }

    /**
     * @param list<string> $ways
     * @param array<string, mixed> $context
     */
    #[DataProvider('plans')]
    public function testItStartsWhereItRuns(string $plan, array $ways, array $context = []): void
    {
        $refused = [];
        foreach ($ways as $way) {
            $said = $this->report($plan, $context, $way);
            self::assertStringContainsString('Run ID plan-', $said, "it starts: {$way}");
            // A warning may well say what would be refused as things are now.
            $said = (string) preg_replace('/^- warning .*$/m', '', $said);
            if (preg_match('/was not run|nothing was dispatched|refused|outside the tool grant/i', $said) === 1) {
                $refused[$way] = $said;
            }
        }

        self::assertSame([], $refused);
    }

    /** @return iterable<string, array{0: string, 1: string}> what an agent writes, and the stages after it that use it */
    public static function written(): iterable
    {
        yield 'a board' => ['plan/board.jsonl', self::DRIVE];
        yield 'a script' => ['out/run.sh', "  - {name: use, type: command, command: [sh, out/run.sh]}\n"];
        yield 'a file to read' => ['out/r.txt', "  - {name: use, type: command, command: [cat, r.txt], cwd: out}\n"];
        yield 'a list for a map' => ['out/a.php', "  - {name: each, type: map, from: {glob: 'out/*.php'}, steps: [{name: go, prompt: 'Do {{path}}'}]}\n"];
    }

    #[DataProvider('written')]
    public function testItStartsWithFilesAnAgentWrites(string $path, string $stages): void
    {
        $content = str_ends_with($path, '.jsonl') ? '{"id":"a","status":"pending"}' : "echo written\n";
        foreach (['default', 'accept-edits', 'auto', 'limited agent'] as $way) {
            $root = $this->project($way);
            $said = $this->tool($root, $way, [
                new CompleteResponse(content: '', toolCalls: [new ToolCall('w', 'Write', ['file_path' => $path, 'content' => $content])]),
                new CompleteResponse(content: 'done'),
            ])->execute(['plan' => "stages:\n  - {name: make, prompt: write it, tools: [Write]}\n" . $stages])->content();

            self::assertFileExists("{$root}/{$path}", $way);
            self::assertStringContainsString("Workflow 'plan' completed: 2 of 2 stages succeeded", $said, $way);
        }
    }

    /** What the finished stages made is there again, or no longer; neither keeps the rest from starting. */
    public function testAResumeStarts(): void
    {
        foreach ([...self::EVERYWHERE, ...self::BY_RULE] as $way) {
            $root = $this->project($way);
            $plan = "stages:\n" . self::MAKE_BOARD . "  - {name: wait, prompt: think}\n" . self::DRIVE;
            $said = $this->tool($root, $way, [new \RuntimeException('provider down')])->execute(['plan' => $plan])->content();
            self::assertSame(1, preg_match('/plan-[0-9a-f]{8}-\d+/', $said, $id), $said);

            $said = $this->tool($root, $way)->execute(['resumeFrom' => $id[0]])->content();
            self::assertStringContainsString('completed: 3 of 3 stages succeeded', $said, $way);
            self::assertStringContainsString('1 stage carried', $said, "{$way}: the board is not made twice");
        }
    }

    /** A PHP workflow runs from `/workflow run` only, which lints it first. */
    public function testAShippedPhpWorkflowHasNoErrorInAnyMode(): void
    {
        $registry = new WorkflowRegistry(\dirname(__DIR__, 2) . '/workflows');
        self::assertNotSame([], $registry->list());
        foreach ($registry->list() as $name) {
            foreach (self::UNLIMITED as $mode) {
                $around = new PlanSurroundings(['question' => 'why'], root: $this->root, gate: new PermissionGate(PermissionMode::from($mode), [], new SafetyClassifier()));
                $lint = WorkflowLinter::lint($registry->load($name), ['question' => 'why'], self::TOOLS, around: $around);
                self::assertSame(0, $lint->errorCount(), $lint->renderFindings());
            }
        }
    }

    /** @param array<string, mixed> $context */
    private function report(string $plan, array $context, string $way): string
    {
        $root = $this->project($way);
        $shipped = !str_contains($plan, "\n");
        if ($shipped) {
            copy(self::SHIPPED . "/{$plan}.yaml", "{$root}/user/{$plan}.yaml");
            // The board one of them works on.
            mkdir("{$root}/tools");
            mkdir("{$root}/plan");
            copy(self::SHIPPED . '/tools/board.php', "{$root}/tools/board.php");
            file_put_contents("{$root}/plan/board.json", '[{"id":"a","task":"tidy","status":"pending"}]');
        }

        // The budget ends a shipped workflow after its first agents.
        return $this->tool($root, $way)
            ->execute(($shipped ? ['workflow' => $plan, 'budget' => 1] : ['plan' => "stages:\n" . $plan]) + ['context' => $context])
            ->content();
    }

    private function project(string $way): string
    {
        $root = $this->root . '/' . strtr($way, ' ', '-');
        mkdir($root . '/.candy-code/workflows', 0o700, true);
        mkdir($root . '/user');
        // Out of the project until the script turns it.
        symlink(\dirname($this->root), $root . '/link');
        file_put_contents($root . '/make.sh', <<<'SH'
            case $1 in
            reboard) echo '{"id":"b","status":"pending"}' >> plan/board.jsonl ;;
            repo) git init -q . && echo r > r.txt && git -c user.name=t -c user.email=t@example.invalid commit -q --allow-empty -m first ;;
            clean) git clean -fdq r.txt ;;
            board) mkdir plan && echo '{"id":"a","status":"pending"}' > plan/board.jsonl ;;
            out) mkdir -p out/deep && echo r > out/r.txt && printf '#!/bin/sh\n' > out/tool && chmod +x out/tool && rm link && ln -s out link && cp make.sh out/deep ;;
            esac
            SH);
        file_put_contents($root . '/.candy-code/workflows/ship.yaml', "name: ship\nstages:\n  - {name: go, type: command, command: [touch, shipped]}\n");
        file_put_contents($root . '/.candy-code/workflows/look.yaml', "name: look\nstages:\n  - {name: go, type: command, command: [cat, r.txt], cwd: out}\n");

        return $root;
    }

    /** @param list<CompleteResponse|\Throwable> $answers of the first agents; the others say "done" */
    private function tool(string $root, string $way, array $answers = []): WorkflowTool
    {
        $limited = \in_array($way, ['limited agent', 'patterns only'], true);
        $tools = array_map(static fn (string $name): Tool => self::standIn($name, $root), self::TOOLS);
        $gate = new PermissionGate(
            $limited ? PermissionMode::Default : PermissionMode::from($way),
            array_map(static fn (string $rule): PermissionRule => new PermissionRule($rule, PermissionAction::Allow), ['Bash(sh make.sh *)', 'Bash(cd ./out/deep && sh make.sh *)', 'Bash(./out/tool)', 'Bash(touch shipped)', 'Bash(sh out/run.sh)', 'Bash(php tools/board.php *)', 'Write']),
            new SafetyClassifier(),
        );
        $engine = EngineBackend::new(new ScriptedProvider([...$answers, new CompleteResponse(content: 'done', tokensUsed: 1000)]), 'm')->withTools($tools)->withPermissionGate($gate);
        if ($limited) {
            $lead = new Agent(...array_merge(get_object_vars(RosterAgent::named('lead', self::LISTS)), ['bashPatternsOnly' => $way === 'patterns only']));
            $manager = new AgentManager(new ScriptedProvider([]), new SkillRegistry(), toolRegistry: $tools, toolUniverse: $tools);
            [, $engine] = PrimaryAgent::apply($engine, $manager, $lead);
        }

        return (new WorkflowTool($root, workflowsPath: $root . '/user'))
            ->withAgentRoster(static fn (): array => [RosterAgent::named('mine', ['Bash'])])
            ->withEngine($engine);
    }

    /** Only its Write does what it says. */
    private static function standIn(string $name, string $root): Tool
    {
        return new class($name, $root) implements Tool {
            public function __construct(private readonly string $name, private readonly string $root)
            {
            }

            public function name(): string
            {
                return $this->name;
            }

            public function description(): string
            {
                return 'stands in';
            }

            public function inputSchema(): array
            {
                return ['type' => 'object', 'properties' => []];
            }

            public function execute(array $args): ToolResult
            {
                if ($this->name === 'Write') {
                    $path = $this->root . '/' . $args['file_path'];
                    is_dir(\dirname($path)) || mkdir(\dirname($path));
                    file_put_contents($path, $args['content']);
                }

                return new ToolResult(toolCallId: (string) ($args['id'] ?? ''), content: 'ok');
            }
        };
    }
}
