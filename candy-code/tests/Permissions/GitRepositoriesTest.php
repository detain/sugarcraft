<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Permissions;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Permissions\GitRepositories;
use SugarCraft\Code\Permissions\PermissionDecision;
use SugarCraft\Code\Permissions\PermissionGate;
use SugarCraft\Code\Permissions\PermissionMode;
use SugarCraft\Code\Permissions\ReadOnlyCommands;
use SugarCraft\Code\Tests\Skills\TemporaryDirectoryTrait;
use SugarCraft\Code\Tests\Support\HomeSandboxTrait;
use SugarCraft\Code\ToolCall;

/**
 * git in a directory of the project: unasked with the project's repository, a
 * question with another one, whose configuration can name a program to run. The
 * repositories are bare skeletons made here; no git runs.
 */
final class GitRepositoriesTest extends TestCase
{
    use HomeSandboxTrait;
    use TemporaryDirectoryTrait;

    private string $base = '';

    private string $root = '';

    protected function setUp(): void
    {
        $this->base = (string) realpath(sys_get_temp_dir()) . '/repos-' . bin2hex(random_bytes(4));
        $this->root = $this->base . '/project';
        mkdir($this->root . '/src', 0o700, true);
        self::repository($this->root . '/.git');
        self::repository($this->root . '/vendor/shipped');
        mkdir($this->root . '/vendor/shipped/lib');
        self::repository($this->root . '/vendor/clone/.git');
        self::repository($this->root . '/vendor/unborn');
        unlink($this->root . '/vendor/unborn/HEAD');
        symlink('refs/heads/master', $this->root . '/vendor/unborn/HEAD');
        mkdir($this->root . '/vendor/program');
        file_put_contents($this->root . '/vendor/program/HEAD', "ref: refs/heads/x\n");
        foreach (['objects', 'refs'] as $file) {
            touch($this->root . '/vendor/program/' . $file);
            chmod($this->root . '/vendor/program/' . $file, 0o755);
        }
        // One that keeps its objects elsewhere has a file saying where.
        mkdir($this->root . '/vendor/split');
        file_put_contents($this->root . '/vendor/split/HEAD', "ref: refs/heads/x\n");
        file_put_contents($this->root . '/vendor/split/commondir', "../shipped\n");

        $registration = $this->root . '/.git/worktrees/w';
        mkdir($registration, 0o700, true);
        mkdir($this->root . '/.candy-code/worktrees/w/src', 0o700, true);
        file_put_contents($registration . '/gitdir', $this->root . "/.candy-code/worktrees/w/.git\n");
        file_put_contents($registration . '/HEAD', "ref: refs/heads/w\n");
        file_put_contents($registration . '/commondir', "../..\n");
        file_put_contents($this->root . '/.candy-code/worktrees/w/.git', "gitdir: {$registration}\n");

        self::repository($this->root . '/.git/modules/m');
        mkdir($this->root . '/m');
        file_put_contents($this->root . '/m/.git', "gitdir: ../.git/modules/m\n");
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->base);
    }

    private static function repository(string $directory): void
    {
        mkdir($directory . '/objects', 0o700, true);
        mkdir($directory . '/refs');
        file_put_contents($directory . '/HEAD', "ref: refs/heads/master\n");
    }

    /** @return iterable<string, array{string, bool}> */
    public static function lines(): iterable
    {
        yield 'the project' => ['git status', true];
        yield 'a directory of it' => ['cd src && git status', true];
        yield 'a linked worktree of it' => ['cd .candy-code/worktrees/w && git status && git log --oneline -3', true];
        yield 'a directory of the worktree' => ['cd .candy-code/worktrees/w/src && git diff', true];
        yield 'a submodule' => ['cd m && git log -1', true];
        yield 'another command in another repository' => ['cd vendor/shipped && ls && cat HEAD', true];

        yield 'files that git takes for a repository' => ['cd vendor/shipped && git status', false];
        yield 'one of its directories' => ['cd vendor/shipped/lib && git status', false];
        yield 'one whose HEAD is a link to a branch without commits' => ['cd vendor/unborn && git status', false];
        yield 'one whose objects are a program' => ['cd vendor/program && git diff', false];
        yield 'one that keeps its objects elsewhere' => ['cd vendor/split && git status', false];
        yield 'a repository of its own' => ['cd vendor/clone && git diff', false];
        yield 'in a subshell' => ['(cd vendor/shipped && git status)', false];
        yield 'later in the line' => ['git status; cd vendor/shipped; ls; git log -1', false];
        yield 'in a loop' => ['cd vendor/shipped && for f in a b; do git log -1 -- "$f"; done', false];
        yield 'as the listing of a loop' => ['cd vendor/clone && git ls-files | while read -r f; do echo "$f"; done', false];
    }

    /** Every mix of files, directories and links that a clone can bring: what git itself takes for a repository asks. */
    public function testWhateverGitTakesForARepositoryIsForeign(): void
    {
        $environment = ['GIT_CONFIG_GLOBAL' => '/dev/null', 'GIT_CONFIG_NOSYSTEM' => '1', 'GIT_CEILING_DIRECTORIES' => $this->root . '/vendor'] + array_filter(
            getenv(),
            static fn (string $name): bool => !str_starts_with($name, 'GIT_'),
            ARRAY_FILTER_USE_KEY,
        );
        $isRepository = static function (string $directory) use ($environment): bool {
            $process = proc_open(['git', 'rev-parse', '--git-dir'], [['file', '/dev/null', 'r'], ['pipe', 'w'], ['redirect', 1]], $pipes, $directory, $environment);
            if (!\is_resource($process)) {
                return false;
            }
            stream_get_contents($pipes[1]);
            fclose($pipes[1]);

            return proc_close($process) === 0;
        };
        if (!$isRepository($this->root . '/vendor/shipped')) {
            self::markTestSkipped('needs git');
        }

        $make = static fn (string $path, string $kind): bool => match ($kind) {
            'none' => true,
            'directory' => mkdir($path),
            'program' => touch($path) && chmod($path, 0o755),
            'file' => touch($path) && chmod($path, 0o644),
            'link' => symlink('../shipped/' . basename($path), $path),
            'branch' => file_put_contents($path, "ref: refs/heads/x\n") !== false,
            'link to a branch' => symlink('refs/heads/x', $path),
            'dead link' => symlink('nowhere', $path),
            'shared' => file_put_contents($path, "../shipped\n") !== false,
        };
        $repositories = [];
        foreach (['branch', 'link to a branch', 'dead link', 'link'] as $head) {
            foreach (['directory', 'program', 'file', 'link', 'none'] as $objects) {
                foreach (['directory', 'program', 'link', 'none'] as $refs) {
                    foreach (['none', 'shared'] as $common) {
                        $name = "{$head}, {$objects}, {$refs}, {$common}";
                        $directory = $this->root . '/vendor/' . $name;
                        mkdir($directory . '/below', 0o700, true);
                        foreach (['HEAD' => $head, 'objects' => $objects, 'refs' => $refs, 'commondir' => $common] as $file => $kind) {
                            self::assertTrue($make($directory . '/' . $file, $kind));
                        }
                        if ($isRepository($directory)) {
                            $repositories[] = $name;
                            self::assertTrue(GitRepositories::isForeign($directory, $this->root), $name);
                            self::assertTrue(GitRepositories::isForeign($directory . '/below', $this->root), $name . ', below');
                        }
                    }
                }
            }
        }
        self::assertContains('link to a branch, directory, directory, none', $repositories);
        self::assertContains('branch, program, program, none', $repositories);
    }

    public function testAProjectWithoutAWorkTreeDoesNotVouchForWhatIsInIt(): void
    {
        $project = $this->root . '/vendor/shipped';
        self::repository($project . '/lib/inner');

        rename($this->root . '/.git', $this->base . '/away');
        self::assertFalse(GitRepositories::isForeign($project . '/lib', $project));
        self::assertTrue(GitRepositories::isForeign($project . '/lib/inner', $project));
    }

    /** @return iterable<string, array{string, PermissionDecision}> */
    public static function planLines(): iterable
    {
        foreach (self::lines() as $name => [$command, $unasked]) {
            yield $name => [$command, $unasked ? PermissionDecision::Allow : PermissionDecision::Ask];
        }

        yield 'another project' => ['cd {base}/other && git log -1', PermissionDecision::Ask];
        yield 'reading another project' => ['cd {base}/other && ls && cat HEAD', PermissionDecision::Allow];
        yield 'git before the other project' => ['git status && cd {base}/other && ls', PermissionDecision::Allow];
        yield 'a loop that comes back to git' => ['for f in a b; do git status; cd {base}/other; done', PermissionDecision::Ask];
        yield 'step by step' => ['cd vendor && cd shipped && git status', PermissionDecision::Ask];
        yield 'and back' => ['cd vendor/shipped && cd ../../src && git status', PermissionDecision::Ask];
        yield 'there and back by the last directory' => ['cd src && cd - && git status', PermissionDecision::Allow];
        yield 'the directory before the line' => ['cd - && git status', PermissionDecision::Ask];
        yield 'over a link' => ['cd shortcut && git status', PermissionDecision::Ask];
        yield 'out of a link by name' => ['cd shortcut/.. && git status', PermissionDecision::Ask];
        yield 'a directory that is not there' => ['cd nowhere; git status', PermissionDecision::Allow];
        yield 'known values of a loop' => ['for d in src m; do cd "$d" && git status; cd ..; done', PermissionDecision::Allow];
        yield 'one of them another repository' => ['for d in src vendor/clone; do cd "$d" && git status; done', PermissionDecision::Ask];
        yield 'values nobody knows' => ['ls | while read -r d; do cd "./$d" && git status; done', PermissionDecision::Ask];
        yield 'a variable' => ['cd $SOMEWHERE && git status', PermissionDecision::Ask];
        yield 'home' => ['cd && git status', PermissionDecision::Allow];
        yield 'below home' => ['cd ~/repo && git status', PermissionDecision::Ask];
        yield 'an option of cd' => ['cd -P -- vendor/shipped && git status', PermissionDecision::Ask];

        yield 'a write in the project' => ['git commit -m x', PermissionDecision::Deny];
        yield 'a write in another repository' => ['cd {base}/other && git commit -m x', PermissionDecision::Deny];
        yield 'another repository, and a write' => ['cd {base}/other && git status && rm x', PermissionDecision::Deny];
    }

    #[DataProvider('planLines')]
    public function testPlanModeAsksBeforeGitInAnotherRepository(string $command, PermissionDecision $expected): void
    {
        self::repository($this->base . '/other/.git');
        file_put_contents($this->base . '/other/HEAD', 'x');
        symlink($this->root . '/vendor/shipped/lib', $this->root . '/shortcut');
        self::repository($this->base . '/home/repo/.git');
        $this->useHomeSandbox($this->base . '/home');
        try {
            $call = new ToolCall('Bash', ['command' => str_replace('{base}', $this->base, $command)]);
            $gate = new PermissionGate(PermissionMode::Plan);
            self::assertSame($expected, $gate->evaluate($call, $this->root), $command);
            self::assertSame(
                $expected === PermissionDecision::Deny ? $expected : PermissionDecision::Allow,
                $gate->evaluate($call),
                'without a project there is nothing to compare with',
            );
        } finally {
            $this->restoreHomeSandbox();
            unlink($this->root . '/shortcut');
        }
    }

    #[DataProvider('lines')]
    public function testGitRunsUnaskedOnlyInTheProjectsRepository(string $command, bool $allowed): void
    {
        self::assertSame($allowed, ReadOnlyCommands::autoAllows($command, $this->root), $command);
        self::assertTrue(ReadOnlyCommands::planAllows($command), $command);
    }

    public function testTheProjectCanBeAnyOfThem(): void
    {
        $worktree = $this->root . '/.candy-code/worktrees/w';
        self::assertFalse(GitRepositories::isForeign($worktree, $worktree));
        self::assertFalse(GitRepositories::isForeign($worktree . '/src', $worktree));
        self::assertTrue(GitRepositories::isForeign($this->root . '/vendor/shipped', $this->root . '/vendor'));
        self::assertTrue(GitRepositories::isForeign($this->root . '/vendor/shipped', $this->root . '/vendor/shipped'), 'shipped by the repository around it');

        self::repository($this->base . '/bare.git');
        self::assertFalse(GitRepositories::isForeign($this->base . '/bare.git', $this->base . '/bare.git'), 'nothing around it');
        self::assertFalse(GitRepositories::isForeign($this->base, $this->base), 'no repository at all');
        self::assertTrue(GitRepositories::isForeign($this->root, $this->base), 'the project is in none, a directory of it is');
    }
}
