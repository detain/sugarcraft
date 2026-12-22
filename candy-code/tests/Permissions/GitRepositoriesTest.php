<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Permissions;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Permissions\GitRepositories;
use SugarCraft\Code\Permissions\ReadOnlyCommands;
use SugarCraft\Code\Tests\Skills\TemporaryDirectoryTrait;

/**
 * git in a directory of the project: unasked with the project's repository, a
 * question with another one, whose configuration can name a program to run. The
 * repositories are bare skeletons made here; no git runs.
 */
final class GitRepositoriesTest extends TestCase
{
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
        yield 'one that keeps its objects elsewhere' => ['cd vendor/split && git status', false];
        yield 'a repository of its own' => ['cd vendor/clone && git diff', false];
        yield 'in a subshell' => ['(cd vendor/shipped && git status)', false];
        yield 'later in the line' => ['git status; cd vendor/shipped; ls; git log -1', false];
        yield 'in a loop' => ['cd vendor/shipped && for f in a b; do git log -1 -- "$f"; done', false];
        yield 'as the listing of a loop' => ['cd vendor/clone && git ls-files | while read -r f; do echo "$f"; done', false];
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
