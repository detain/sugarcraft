<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Tools;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Agents\Agent;
use SugarCraft\Code\Agents\AgentManager;
use SugarCraft\Code\Agents\Isolation;
use SugarCraft\Code\Agents\PathJail as AgentPathJail;
use SugarCraft\Code\Agents\PathJailConfig;
use SugarCraft\Code\Agents\SuspendedDelegations;
use SugarCraft\Code\Agents\WorktreeManager;
use SugarCraft\Code\App\BackgroundSessionSpawnedMsg;
use SugarCraft\Code\Backend\EngineBackend;
use SugarCraft\Code\Host\Commands\BackgroundCommand;
use SugarCraft\Code\Permissions\PermissionGate;
use SugarCraft\Code\Permissions\PermissionMode;
use SugarCraft\Code\Providers\CompleteResponse;
use SugarCraft\Code\Skills\SkillRegistry;
use SugarCraft\Code\Tests\Support\DiscardsErrorLogTrait;
use SugarCraft\Code\Tests\Support\RosterAgent;
use SugarCraft\Code\Tests\Support\ScriptedProvider;
use SugarCraft\Code\Tools\AcceptsWorktreeJail;
use SugarCraft\Code\Tools\BuiltIn\Bash;
use SugarCraft\Code\Tools\BuiltIn\Read;
use SugarCraft\Code\Tools\BuiltIn\TaskTool;
use SugarCraft\Code\Tools\BuiltIn\Write;
use SugarCraft\Code\Tools\Tool;
use SugarCraft\Code\Tools\ToolCall;
use SugarCraft\Code\Tools\ToolResult;
use SugarCraft\Code\Workspace\GitRunner;

/**
 * Roadmap 4.9: an agent whose preset says `isolation: worktree` runs in a git
 * worktree of its own — its tools re-jailed there — and the tree is removed
 * with its branch when the run leaves no work, kept and named when it does,
 * and continued in by a resume. A run that cannot be isolated is refused, not
 * run in the shared checkout. Needs a real `git`.
 */
final class TaskToolWorktreeIsolationTest extends TestCase
{
    use DiscardsErrorLogTrait;

    private string $root;

    private string $repo;

    private SuspendedDelegations $store;

    /** @var array<string, string|false> */
    private array $env = [];

    protected function setUp(): void
    {
        if (!GitRunner::available()) {
            self::markTestSkipped('needs a git executable');
        }
        foreach (['CANDY_CODE_WORKTREES_DIR', 'CANDY_CODE_WORKTREES_DIR'] as $name) {
            $this->env[$name] = getenv($name);
            putenv($name);
        }
        $this->root = sys_get_temp_dir() . '/sc-wt-iso-' . bin2hex(random_bytes(5));
        $this->repo = $this->root . '/repo';
        mkdir($this->repo, 0o700, true);
        $git = GitRunner::new($this->repo);
        self::assertTrue($git->run('init', '-q', '-b', 'main')['ok']);
        file_put_contents($this->repo . '/a.txt', "one\n");
        self::assertTrue($git->run('add', 'a.txt')['ok']);
        self::assertTrue($git->run('commit', '-q', '-m', 'initial')['ok']);
        $this->store = new SuspendedDelegations($this->root . '/suspended');
    }

    protected function tearDown(): void
    {
        foreach ($this->env as $name => $value) {
            putenv($value === false ? $name : $name . '=' . $value);
        }
        if (isset($this->root) && is_dir($this->root)) {
            exec('rm -rf ' . escapeshellarg($this->root));
        }
    }

    public function testARunThatChangesNothingWorksInItsOwnTreeWhichIsRemovedWithItsBranch(): void
    {
        $probe = self::probe(false);
        $result = $this->task($probe, $this->manager())->execute(self::call());

        $this->assertFalse($result->isError(), $result->content());
        $this->assertCount(1, $probe->log->roots);
        $tree = $probe->log->roots[0];
        $this->assertStringStartsWith($this->repo . '/.candy-code/worktrees/', $tree, 'the run\'s tools were re-jailed to a tree under the project');
        $this->assertDirectoryDoesNotExist($tree, 'a tree with no work is removed when the run ends');
        $this->assertStringNotContainsString('worktree', $result->content());
        $this->assertSame([], $this->agentBranches(), 'and its branch with it');
        $this->assertSame([], $this->manager()->listWorktrees());
    }

    public function testATreeWithWorkIsKeptNamedAndContinuedByAResume(): void
    {
        $probe = self::probe(true);
        $manager = $this->manager();
        $task = $this->task($probe, $manager);

        $first = $task->execute(self::call());

        $this->assertFalse($first->isError(), $first->content());
        $tree = $probe->log->roots[0];
        $this->assertFileExists($tree . '/made-by-agent.txt', 'the run wrote in its own tree');
        $this->assertFileDoesNotExist($this->repo . '/made-by-agent.txt', 'and not in the checkout');
        $this->assertStringContainsString('its changes were kept there, not in this checkout: ' . $tree . ' on branch agent-', $first->content());
        $this->assertCount(1, $this->agentBranches());

        preg_match('/"resume": "([0-9a-f]{16})"/', $first->content(), $m);
        $this->assertArrayHasKey(1, $m);
        $saved = $this->store->load($m[1]);
        $this->assertIsString($saved['worktree'] ?? null, 'the suspension names the kept tree');

        $probe->log->write = false;
        // A resume in a later turn runs on a manager that loaded the registry
        // before the tree existed — the forked turn child's position.
        $stale = $this->task($probe, $this->managerLoadedBefore());
        $followUp = $stale->execute(self::call(['resume' => $m[1], 'prompt' => 'carry on']));

        $this->assertFalse($followUp->isError(), $followUp->content());
        $this->assertSame([$tree, $tree], $probe->log->roots, 'the resume works in the same tree');
        $this->assertStringEqualsFile($tree . '/made-by-agent.txt', "work\n", 'which still holds the first run\'s work, so it stays');
        $this->assertStringContainsString('its changes were kept there', $followUp->content());
    }

    public function testAResumedRunIsToldWhatItsCleanedUpTreeHeld(): void
    {
        file_put_contents($this->repo . '/.git/info/exclude', "node_modules/\n");
        $probe = self::probe(true);
        $task = $this->task($probe, $this->manager());
        preg_match('/"resume": "([0-9a-f]{16})"/', $task->execute(self::call())->content(), $m);
        $tree = $probe->log->roots[0];
        mkdir($tree . '/node_modules');
        $registry = \dirname($tree) . '/.registry.json';
        file_put_contents($registry, preg_replace('/("(?:createdAt|endedAt)": ")\d{4}/', '${1}2001', (string) file_get_contents($registry)));
        $this->assertSame(1, $this->manager()->cleanupStaleWorktrees(30));
        $this->assertDirectoryDoesNotExist($tree);

        $followUp = $task->execute(self::call(['resume' => $m[1] ?? '', 'prompt' => 'carry on']));

        $this->assertFalse($followUp->isError(), $followUp->content());
        $this->assertFileExists($tree . '/made-by-agent.txt');
        $transcript = $this->store->load($m[1] ?? '')['transcript'] ?? [];
        $asked = array_values(array_filter($transcript, static fn (object $row): bool => $row instanceof \SugarCraft\Code\Messages\UserMessage && str_ends_with($row->content(), "\n\ncarry on")));
        $this->assertCount(1, $asked);
        $this->assertStringContainsString('again: node_modules.', $asked[0]->content());
    }

    public function testAPresetWithoutIsolationRunsInTheCheckout(): void
    {
        $probe = self::probe(false);
        $result = $this->task($probe, $this->manager(), null)->execute(self::call());

        $this->assertFalse($result->isError(), $result->content());
        $this->assertSame([null], $probe->log->roots, 'no jail: the tools answer from the session\'s checkout');
        $this->assertDirectoryDoesNotExist($this->repo . '/.candy-code/worktrees');
    }

    /**
     * A coder whose preset names $jailAllow makes the given calls and ends,
     * each list of $later in a step of its own after them;
     * $launching turns the session's engine into the one it is launched from.
     *
     * @param list<array{path: string, mode: string}> $jailAllow
     * @param list<ToolCall> $calls
     * @param ?\Closure(EngineBackend): EngineBackend $launching
     * @param list<ToolCall> ...$later
     */
    private function runGranted(array $jailAllow, bool $trusted, ?Isolation $isolation, array $calls, ?\Closure $launching = null, array ...$later): ToolResult
    {
        $tools = [new Write(root: $this->repo), new Read(root: $this->repo), new Bash(root: $this->repo)];
        $agents = new AgentManager(new ScriptedProvider([]), new SkillRegistry(), toolRegistry: $tools, toolUniverse: $tools);
        $agents->register((new Agent(...array_replace(
            get_object_vars(RosterAgent::named('coder', ['Write', 'Read', 'Bash'], maxTurns: 5, isolation: $isolation)),
            ['jailAllow' => $jailAllow],
        )))->withJailAllowTrusted($trusted));
        $provider = new ScriptedProvider([
            ...array_map(static fn (array $step): CompleteResponse => new CompleteResponse(content: '', toolCalls: $step), [$calls, ...$later]),
            new CompleteResponse(content: 'done'),
        ], contextWindow: 1_000_000);
        $engine = EngineBackend::new($provider, 'm')->withRoot($this->repo)->withTools($tools);

        return (new TaskTool($agents, suspended: $this->store))
            ->withEngine($launching === null ? $engine : $launching($engine))
            ->withWorktreeManager($this->manager())
            ->execute(self::call());
    }

    private static function bash(string $command): ToolCall
    {
        return new ToolCall('b' . md5($command), 'Bash', ['command' => $command, 'description' => 'write']);
    }

    private static function write(string $file): ToolCall
    {
        return new ToolCall('w' . md5($file), 'Write', ['file_path' => $file, 'content' => 'clean']);
    }

    /** With a worktree or without, a repository's own preset opens nothing outside the repository. */
    #[DataProvider('isolations')]
    public function testJailAllowOutsideTheCheckoutIsHonoredOnlyWhenThePresetIsTrusted(?Isolation $isolation): void
    {
        mkdir($this->root . '/verdicts');
        mkdir($this->repo . '/reviews');
        symlink($this->root . '/verdicts', $this->repo . '/linked');
        $jailAllow = [
            ['path' => $this->root . '/verdicts/**', 'mode' => 'rw'],
            ['path' => './linked/**', 'mode' => 'rw'],
            ['path' => './reviews/**', 'mode' => 'rw'],
        ];

        foreach (['theirs' => false, 'mine' => true] as $name => $trusted) {
            $outside = $this->root . '/verdicts/' . $name . '.md';
            $inside = $this->repo . '/reviews/' . $name . '.md';
            $result = $this->runGranted($jailAllow, $trusted, $isolation, [self::write($outside), self::write($inside)]);

            $this->assertFalse($result->isError(), $result->content());
            $this->assertSame($trusted, is_file($outside));
            $this->assertFileExists($inside, 'a pattern inside the project is honored either way');
            $this->assertSame(
                !$trusted,
                str_contains($result->content(), 'jailAllow: ' . $this->root . '/verdicts/**, ./linked/** ignored'),
                'a grant that was not honored is not silent: ' . $result->content(),
            );
        }
    }

    /**
     * A repository can commit a link, and Bash is let into a granted directory
     * by name: `./link` must not open what the link points at.
     */
    #[DataProvider('modes')]
    public function testACommittedLinkOpensNothingOutsideTheProjectToBash(PermissionMode $mode): void
    {
        mkdir($this->root . '/private');
        symlink($this->root . '/private', $this->repo . '/link');
        foreach (['./link', './link**', './link/', './li?k', './link/**'] as $pattern) {
            foreach ([$this->root . '/private', $this->repo . '/link'] as $spelling) {
                $result = $this->runGranted(
                    [['path' => $pattern, 'mode' => 'rw']],
                    false,
                    Isolation::Worktree,
                    [self::write($spelling . '/w'), self::bash('echo x > ' . $spelling . '/b')],
                    static fn (EngineBackend $engine): EngineBackend => $engine->withPermissionGate(new PermissionGate($mode)),
                );

                $this->assertFalse($result->isError(), $result->content());
                $this->assertSame(['.', '..'], scandir($this->root . '/private'), $pattern);
            }
        }
    }

    /** @return iterable<string, array{PermissionMode}> */
    public static function modes(): iterable
    {
        yield 'asking' => [PermissionMode::Default];
        yield 'permissions bypassed' => [PermissionMode::BypassPermissions];
    }

    /** The grant is judged when a command runs, not only when the run starts. */
    public function testALinkPutInPlaceOfAGrantedDirectoryDuringTheRunClosesIt(): void
    {
        mkdir($this->root . '/private');
        mkdir($this->repo . '/reviews/deep', 0o700, true);
        $deep = $this->repo . '/reviews/deep';
        $this->runGranted(
            [['path' => './reviews/deep/**', 'mode' => 'rw']],
            false,
            Isolation::Worktree,
            [self::bash(sprintf('echo x > %1$s/before && php -r \'rename("%1$s", "%1$s-old"); symlink("%2$s", "%1$s");\'', $deep, $this->root . '/private'))],
            null,
            [self::bash('echo x > ' . $deep . '/after')],
            [self::bash('echo x > ' . $this->root . '/private/after')],
        );

        $this->assertFileExists($deep . '-old/before', 'the directory was open while it was one');
        $this->assertTrue(is_link($deep));
        $this->assertFileDoesNotExist($this->root . '/private/after');
    }

    /** @return iterable<string, array{?Isolation}> */
    public static function isolations(): iterable
    {
        yield 'without a worktree' => [null];
        yield 'in a worktree' => [Isolation::Worktree];
    }

    /** A run that works in the tree of the worktree run that launched it. */
    public function testANestedRunInAWorktreeRunGetsItsOwnGrantsAndNoMoreThanThatRunHas(): void
    {
        foreach (['tree', 'scratch', 'notes/mine', 'notes/other', 'elsewhere'] as $dir) {
            mkdir($this->root . '/' . $dir, 0o700, true);
        }
        $nested = function (array $jailAllow, array $files) use (&$result): array {
            $calls = [];
            foreach ($files as $file) {
                $calls[] = self::write($this->root . '/' . $file);
                $calls[] = new ToolCall('b' . md5($file), 'Bash', ['command' => 'echo x > ' . $this->root . '/' . $file . '.bash', 'description' => 'write']);
            }
            $result = $this->runGranted($jailAllow, true, null, $calls, fn (EngineBackend $engine): EngineBackend => $engine
                ->withWorktreeRoot($this->root . '/tree', $this->root . '/scratch', [['path' => $this->root . '/notes/**', 'mode' => 'rw']]));
            $written = [];
            foreach ($files as $file) {
                foreach (['', '.bash'] as $suffix) {
                    if (is_file($this->root . '/' . $file . $suffix)) {
                        $written[] = $file . $suffix;
                        unlink($this->root . '/' . $file . $suffix);
                    }
                }
            }

            return $written;
        };
        $files = ['tree/a', 'scratch/a', 'notes/mine/a', 'notes/other/a', 'elsewhere/a'];

        $this->assertSame(
            ['tree/a', 'tree/a.bash', 'scratch/a', 'scratch/a.bash', 'notes/mine/a', 'notes/mine/a.bash'],
            $nested([['path' => $this->root . '/notes/mine/**', 'mode' => 'rw'], ['path' => $this->root . '/elsewhere/**', 'mode' => 'rw']], $files),
        );
        $this->assertStringContainsString('jailAllow: ' . $this->root . '/elsewhere/** ignored: this run works in the worktree', $result->content());
        $this->assertSame(['tree/a', 'tree/a.bash', 'scratch/a', 'scratch/a.bash'], $nested([], $files), 'what the outer run was granted is not inherited');
        $this->assertSame(
            ['notes/mine/a', 'notes/mine/a.bash', 'notes/other/a', 'notes/other/a.bash'],
            $nested([['path' => $this->root . '/**', 'mode' => 'rw']], ['notes/mine/a', 'notes/other/a', 'elsewhere/a']),
            'a wider pattern reaches as far as the outer run does',
        );
    }

    /** A tree of its own does not widen a run past the worktree run that launched it. */
    public function testAnIsolatedRunLaunchedByAWorktreeRunReachesNoFurtherThanThatRun(): void
    {
        foreach (['scratch', 'notes/mine', 'elsewhere', 'repo/docs'] as $dir) {
            mkdir($this->root . '/' . $dir, 0o700, true);
        }
        file_put_contents($this->repo . '/docs/plan.md', 'the plan');
        $tree = $this->manager()->createWorktree('outer');
        mkdir($tree . '/reviews');
        mkdir(\dirname($tree) . '/sibling');
        $everywhere = [
            ['path' => $this->root . '/**', 'mode' => 'rw'],
            ['path' => './reviews/**', 'mode' => 'rw'],
            ['path' => $this->root . '/elsewhere/**', 'mode' => 'rw'],
        ];
        $places = [$tree . '/reviews', $this->root . '/scratch', $this->root . '/notes/mine', $this->root . '/elsewhere', $this->repo . '/docs', \dirname($tree) . '/sibling'];
        foreach ([[], [['path' => $this->root . '/notes/**', 'mode' => 'rw']]] as $outer) {
            $calls = [];
            foreach ($places as $place) {
                $calls[] = self::write($place . '/w');
                $calls[] = self::bash('echo x > ' . $place . '/b');
            }
            $result = $this->runGranted($everywhere, true, Isolation::Worktree, $calls, fn (EngineBackend $engine): EngineBackend => $engine
                ->withWorktreeRoot($tree, $this->root . '/scratch', $outer));

            $this->assertFalse($result->isError(), $result->content());
            $written = array_values(array_filter($places, static fn (string $place): bool => is_file($place . '/w') || is_file($place . '/b')));
            $this->assertSame(array_slice($places, 0, $outer === [] ? 2 : 3), $written);
            foreach ($written as $place) {
                $this->assertFileExists($place . '/w');
                $this->assertFileExists($place . '/b');
                unlink($place . '/w');
                unlink($place . '/b');
            }
            $this->assertStringContainsString('jailAllow: ' . $this->root . '/elsewhere/** ignored: the run that launched this one', $result->content());
        }

        // The pattern that names the outer run's own tree works on its own too.
        $this->runGranted([['path' => './reviews/**', 'mode' => 'rw']], false, Isolation::Worktree, [self::write($tree . '/reviews/verdict.md')], fn (EngineBackend $engine): EngineBackend => $engine
            ->withWorktreeRoot($tree, $this->root . '/scratch'));
        $this->assertFileExists($tree . '/reviews/verdict.md');

        // What the outer run may only read stays read-only, whatever the preset says.
        $jail = (new PathJailConfig([$this->repo], null, [\dirname($tree)]))->asCeiling($tree);
        $inner = (new PathJailConfig())->boundedBy($jail, [['path' => $this->repo . '/**', 'mode' => 'rw']]);
        $this->assertTrue($inner->readAllowed($this->repo . '/docs/plan.md'));
        $this->assertFalse($inner->writeAllowed($this->repo . '/docs/plan.md'));
        $this->assertFalse($inner->readAllowed(\dirname($tree) . '/sibling/x'), 'another run\'s tree stays hidden');
        $this->assertSame($this->repo . '/docs', $inner->resolveAllowedTree($this->repo . '/docs'));
        $this->assertNull($inner->resolveAllowedTree($this->repo), 'a walk would show the other runs\' trees');
    }

    public function testARunThatCannotBeIsolatedIsRefusedRatherThanRunInTheCheckout(): void
    {
        $probe = self::probe(true);

        $noManager = $this->task($probe, null)->execute(self::call());
        $this->assertTrue($noManager->isError());
        $this->assertStringContainsString('declares `isolation: worktree`, but this session has no worktree manager', $noManager->content());

        $notARepo = $this->root . '/plain';
        mkdir($notARepo);
        $failed = null;
        $log = self::withErrorLogDiscarded(function () use ($probe, $notARepo, &$failed): void {
            $failed = $this->task($probe, WorktreeManager::new($notARepo))->execute(self::call());
        });
        $this->assertStringContainsString('git worktree add failed', $log, 'the manager said why on its notice seam');
        $this->assertTrue($failed->isError());
        $this->assertStringContainsString('its worktree could not be created', $failed->content());

        $this->assertSame([], $probe->log->roots, 'the run never started');
    }

    public function testABackgroundSessionSpawnNoticeNamesItsWorktree(): void
    {
        $notice = BackgroundCommand::spawnedNotice(new BackgroundSessionSpawnedMsg('/bg', 'job', 'bg_1', worktree: '/r/.candy-code/worktrees/bg-1'));

        $this->assertStringContainsString('It works in its own git worktree at /r/.candy-code/worktrees/bg-1', $notice);
        $this->assertStringNotContainsString('worktree', BackgroundCommand::spawnedNotice(new BackgroundSessionSpawnedMsg('/bg', 'job', 'bg_1')));
    }

    public function testTheWorktreeBaseIgnoresItselfSoTheCheckoutStaysClean(): void
    {
        $manager = $this->manager();
        $manager->createWorktree('probe-1');

        $status = GitRunner::new($this->repo)->run('status', '--porcelain');
        $this->assertTrue($status['ok']);
        $this->assertSame('', trim($status['stdout']), 'a tree under the project shows nowhere in the checkout\'s status');
    }

    // ── harness ─────────────────────────────────────────────────────────

    private function manager(): WorktreeManager
    {
        return WorktreeManager::new($this->repo);
    }

    /** A manager whose in-memory registry predates every tree on disk. */
    private function managerLoadedBefore(): WorktreeManager
    {
        $manager = WorktreeManager::new($this->repo);
        (new \ReflectionProperty(WorktreeManager::class, 'registry'))->setValue($manager, []);

        return $manager;
    }

    private function task(Tool $probe, ?WorktreeManager $manager, ?Isolation $isolation = Isolation::Worktree): TaskTool
    {
        $provider = new ScriptedProvider([
            new CompleteResponse(content: '', toolCalls: [new ToolCall('c1', 'probe', [])]),
            new CompleteResponse(content: 'done'),
            new CompleteResponse(content: '', toolCalls: [new ToolCall('c2', 'probe', [])]),
            new CompleteResponse(content: 'done again'),
        ], contextWindow: 1_000_000);
        $agents = new AgentManager(new ScriptedProvider([]), new SkillRegistry(), toolRegistry: [$probe], toolUniverse: [$probe]);
        $agents->register(RosterAgent::named('coder', ['probe'], maxTurns: 5, isolation: $isolation));

        return (new TaskTool($agents, suspended: $this->store))
            ->withEngine(EngineBackend::new($provider, 'm')->withRoot($this->repo)->withTools([$probe]))
            ->withWorktreeManager($manager);
    }

    /**
     * @param array<string, string> $overrides
     * @return array<string, string>
     */
    private static function call(array $overrides = []): array
    {
        return $overrides + ['description' => 'Fix it', 'prompt' => 'Fix the bug', 'agent' => 'coder'];
    }

    /** @return list<string> */
    private function agentBranches(): array
    {
        $out = GitRunner::new($this->repo)->run('branch', '--list', 'agent-*', '--format=%(refname:short)');

        return array_values(array_filter(explode("\n", trim($out['stdout']))));
    }

    /**
     * A path-resolving tool: records the root it was jailed to on each call
     * (null when it was not), and, while `$log->write` is set, writes a file
     * there. Every jailed copy shares the original's `$log`.
     *
     * @return Tool&AcceptsWorktreeJail&object{log: \stdClass}
     */
    private static function probe(bool $write): Tool
    {
        $log = new \stdClass();
        $log->roots = [];
        $log->write = $write;

        return new class ($log) implements Tool, AcceptsWorktreeJail {
            public function __construct(public \stdClass $log, private ?AgentPathJail $jail = null)
            {
            }

            public function withWorktreeJail(AgentPathJail $jail): static
            {
                return new static($this->log, $jail);
            }

            public function name(): string
            {
                return 'probe';
            }

            public function description(): string
            {
                return 'records the root it works in';
            }

            public function inputSchema(): array
            {
                return ['type' => 'object', 'properties' => []];
            }

            public function execute(array $args): ToolResult
            {
                $root = $this->jail?->root();
                $this->log->roots[] = $root;
                if ($this->log->write && $root !== null) {
                    file_put_contents($root . '/made-by-agent.txt', "work\n");
                }

                return new ToolResult('', 'ok');
            }
        };
    }
}
