<?php

declare(strict_types=1);

namespace SugarCraft\Code\Agents;

use SugarCraft\Code\Workspace\GitRunner;
use SugarCraft\Core\Util\PathJail;

/**
 * A worktree that removing would lose nothing from: no tracked file is
 * modified or staged, every commit made in it is already on the default
 * branch, and what is left is at most a few small untracked files, which
 * {@see setAside()} moves out first.
 *
 * One untracked note used to keep a whole checkout for good, so finished
 * trees piled up by the dozen.
 *
 * EVERY DOUBT KEEPS THE TREE. {@see inspect()} answers an instance only when
 * each question got a clear answer: a git call that failed or timed out, a
 * detached HEAD, a branch the run switched away from, a default branch that
 * cannot be named, or a merge commit (`git cherry` does not compare those)
 * all answer null.
 */
final class FinishedWorktree
{
    public const MAX_FILE_BYTES = 1024 * 1024;

    public const MAX_TOTAL_BYTES = 10 * 1024 * 1024;

    /** The directory, in the run's scratch directory, that untracked files are moved to. */
    public const SET_ASIDE_DIR = 'worktree-files';

    /** @var list<array{string, string}> the moves made, as [from, to] */
    private array $moved = [];

    /**
     * @param list<string> $untracked paths relative to the tree
     */
    private function __construct(
        private readonly string $path,
        private readonly string $branch,
        private readonly string $tip,
        private readonly bool $ownCommits,
        private readonly array $untracked,
    ) {
    }

    /**
     * The finished tree at $path, or null when it holds work or that could
     * not be ruled out.
     *
     * @param string $branch   the branch the tree was created on
     * @param string $base     the commit it was created from, '' when unknown
     * @param string $repoRoot the main checkout
     */
    public static function inspect(string $path, string $branch, string $base, string $repoRoot): ?self
    {
        if ($branch === '' || !is_dir($path)) {
            return null;
        }
        $git = GitRunner::new($path);

        // The tree must still be on its own branch: a run that switched away
        // left commits behind that HEAD does not show.
        $head = $git->run('symbolic-ref', '--quiet', 'HEAD');
        if (!$head['ok'] || trim($head['stdout']) !== 'refs/heads/' . $branch) {
            return null;
        }
        $tip = self::commit($git, 'HEAD');
        if ($tip === null || self::holdsWorktrees($path) || self::locked($path)) {
            return null;
        }

        $untracked = self::untracked($git);
        if ($untracked === null) {
            return null;
        }

        $ownCommits = $tip !== $base;
        if ($base !== '' && !self::reachableElsewhere($git, $base, $branch, $repoRoot)) {
            return null;
        }
        if ($ownCommits && !self::landed($git, $branch, $base)) {
            return null;
        }
        // git never removes a tree with submodules by itself, and a submodule
        // can hold commits of its own that exist nowhere else.
        if (($ownCommits || $untracked !== []) && file_exists($path . '/.gitmodules')) {
            return null;
        }

        return new self($path, $branch, $tip, $ownCommits, $untracked);
    }

    /**
     * Whether another worktree of the same repository sits inside $path.
     * Removing $path would delete it with everything in it, and a nested tree
     * under an ignored directory does not show in `git status`. True as well
     * when git cannot say.
     */
    public static function holdsWorktrees(string $path): bool
    {
        $trees = self::worktrees($path);
        if ($trees === null || realpath($path) === false) {
            return true;
        }
        foreach (array_keys($trees) as $tree) {
            // One whose directory is already gone answers false: it has
            // nothing left to lose.
            if (PathJail::below($tree, $path)) {
                return true;
            }
        }

        return false;
    }

    /** The commit the tree's branch pointed at when it was inspected. */
    public function tip(): string
    {
        return $this->tip;
    }

    /**
     * Whether the run left nothing at all: no commit of its own and no file.
     */
    public function isUnused(): bool
    {
        return !$this->ownCommits && $this->untracked === [];
    }

    /**
     * Move the untracked files into `<scratch>/worktree-files`, keeping their
     * relative paths. Answers false, with every file back where it was, when
     * one is too large, they are too large together, one is neither a plain
     * file nor a link, or a move failed.
     *
     * @param \Closure(): string $scratch the run's scratch directory, made on demand
     */
    public function setAside(\Closure $scratch): bool
    {
        if ($this->untracked === []) {
            return true;
        }
        $total = 0;
        foreach ($this->untracked as $file) {
            $stat = @lstat($this->path . '/' . $file);
            $type = $stat === false ? 0 : $stat['mode'] & 0o170000;
            if ($stat === false || ($type !== 0o100000 && $type !== 0o120000) || $stat['size'] > self::MAX_FILE_BYTES) {
                return false;
            }
            $total += $stat['size'];
        }
        if ($total > self::MAX_TOTAL_BYTES) {
            return false;
        }

        try {
            $base = $scratch();
        } catch (\RuntimeException|\InvalidArgumentException) {
            return false;
        }
        // A resumed run's earlier files stay apart from these.
        $target = $base . '/' . self::SET_ASIDE_DIR;
        for ($n = 2; file_exists($target); $n++) {
            $target = $base . '/' . self::SET_ASIDE_DIR . '-' . $n;
        }
        foreach ($this->untracked as $file) {
            $from = $this->path . '/' . $file;
            $to = $target . '/' . $file;
            if ((!is_dir(\dirname($to)) && !@mkdir(\dirname($to), 0o700, true)) || !@rename($from, $to)) {
                $this->restore();

                return false;
            }
            $this->moved[] = [$from, $to];
        }

        return true;
    }

    /** Put every file {@see setAside()} moved back into the tree. */
    public function restore(): void
    {
        foreach (array_reverse($this->moved) as [$from, $to]) {
            // Never over a file that appeared in the meantime: the moved copy
            // then stays in the scratch directory, where nothing is lost.
            if (!file_exists($from) && !is_link($from) && @rename($to, $from)) {
                self::pruneEmpty(\dirname($to));
            }
        }
        $this->moved = [];
    }

    /**
     * Delete the tree's branch, but only while it still points at the commit
     * that was inspected.
     */
    public function deleteBranch(string $repoRoot): void
    {
        GitRunner::new($repoRoot)->run('update-ref', '-d', 'refs/heads/' . $this->branch, $this->tip);
    }

    /** Remove $directory and its parents up to the set-aside directory while they are empty. */
    private static function pruneEmpty(string $directory): void
    {
        while (@rmdir($directory) && !str_starts_with(basename($directory), self::SET_ASIDE_DIR)) {
            $directory = \dirname($directory);
        }
    }

    /**
     * The untracked files, or null when a tracked file is modified or staged,
     * an untracked entry is a repository of its own, or git could not say.
     *
     * The options are spelled out because the repository's configuration can
     * hide both untracked files and submodule changes.
     *
     * @return list<string>|null
     */
    private static function untracked(GitRunner $git): ?array
    {
        $status = $git->run('status', '--porcelain=v1', '-z', '--untracked-files=all', '--ignore-submodules=none');
        if (!$status['ok']) {
            return null;
        }
        $files = [];
        foreach (explode("\0", $status['stdout']) as $entry) {
            if ($entry === '') {
                continue;
            }
            $file = substr($entry, 3);
            if (!str_starts_with($entry, '?? ') || str_ends_with($file, '/')) {
                return null;
            }
            $files[] = $file;
        }

        return $files;
    }

    /**
     * Whether $base is on some branch, tag or checkout besides this tree's
     * own branch, so deleting that branch cannot strand it.
     */
    private static function reachableElsewhere(GitRunner $git, string $base, string $branch, string $repoRoot): bool
    {
        $main = self::commit(GitRunner::new($repoRoot !== '' ? $repoRoot : (getcwd() ?: '.')), 'HEAD');
        $only = $git->run('rev-list', '--max-count=1', $base, '--not', ...($main === null ? [] : [$main]), ...['--exclude=' . $branch], ...['--branches', '--remotes', '--tags']);

        return $only['ok'] && trim($only['stdout']) === '';
    }

    /**
     * Whether every commit of HEAD past $base is on the default branch, as
     * itself or as an equal patch.
     */
    private static function landed(GitRunner $git, string $branch, string $base): bool
    {
        foreach (self::defaultBranches($git, $branch) as $default) {
            // `git cherry` leaves merge commits out, and one can carry a
            // conflict resolution that exists nowhere else.
            $merges = $git->run('rev-list', '--merges', '--max-count=1', 'HEAD', '^' . $default, ...($base === '' ? [] : ['^' . $base]));
            if (!$merges['ok'] || trim($merges['stdout']) !== '') {
                continue;
            }
            $cherry = $git->run('cherry', $default, 'HEAD', ...($base === '' ? [] : [$base]));
            $lines = $cherry['ok'] ? array_filter(explode("\n", $cherry['stdout']), static fn (string $line): bool => $line !== '') : null;
            if ($lines !== null && array_filter($lines, static fn (string $line): bool => !str_starts_with($line, '- ')) === []) {
                return true;
            }
        }

        return false;
    }

    /**
     * The refs that count as the default branch: the one `origin` names, with
     * its local copy, else whichever single one of `main` and `master` exists.
     * Empty when that is not clear.
     *
     * @return list<string>
     */
    private static function defaultBranches(GitRunner $git, string $own): array
    {
        $origin = $git->run('symbolic-ref', '--quiet', 'refs/remotes/origin/HEAD');
        $remote = $origin['ok'] ? trim($origin['stdout']) : '';
        $names = $remote === '' ? ['main', 'master'] : [substr($remote, \strlen('refs/remotes/origin/'))];
        $refs = [];
        foreach ($names as $name) {
            if ($name !== $own && self::commit($git, 'refs/heads/' . $name) !== null) {
                $refs[] = 'refs/heads/' . $name;
            }
        }
        if ($remote !== '') {
            return [$remote, ...$refs];
        }

        return \count($refs) === 1 ? $refs : [];
    }

    private static function locked(string $path): bool
    {
        $real = realpath($path);
        foreach (self::worktrees($path) ?? [] as $tree => $locked) {
            if ($locked && realpath($tree) === $real) {
                return true;
            }
        }

        return false;
    }

    /**
     * The repository's worktrees as path => locked, or null when git cannot
     * list them.
     *
     * @return array<string, bool>|null
     */
    private static function worktrees(string $path): ?array
    {
        $list = GitRunner::new($path)->run('worktree', 'list', '--porcelain');
        if (!$list['ok']) {
            return null;
        }
        $trees = [];
        $current = '';
        foreach (explode("\n", $list['stdout']) as $line) {
            if (str_starts_with($line, 'worktree ')) {
                $current = substr($line, 9);
                $trees[$current] = false;
            } elseif ($line === 'locked' || str_starts_with($line, 'locked ')) {
                $trees[$current] = true;
            }
        }

        return $trees;
    }

    private static function commit(GitRunner $git, string $ref): ?string
    {
        $answer = $git->run('rev-parse', '--verify', '--quiet', $ref . '^{commit}');
        $sha = trim($answer['stdout']);

        return $answer['ok'] && $sha !== '' ? $sha : null;
    }
}
