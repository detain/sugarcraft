<?php

declare(strict_types=1);

namespace SugarCraft\Code\Agents;

use SugarCraft\Code\Workspace\GitRunner;
use SugarCraft\Core\Util\PathJail;

/**
 * What a run's worktree and branch hold, asked before either is removed.
 *
 * Two answers matter. {@see isUnused()}: nothing was made here, so the tree
 * can go the moment its run ends. {@see hasLanded()}: what was committed here
 * is on the default branch too, so a finished run's tree can go once it is
 * stale and its other files are set aside ({@see SetAsideFiles}).
 *
 * EVERY DOUBT KEEPS THE TREE. A git call that failed or timed out, a detached
 * HEAD, a branch the run switched away from or a default branch that cannot be
 * named is never read as "nothing there".
 */
final class WorktreeInspection
{
    private function __construct(
        private readonly string $path,
        private readonly string $branch,
        private readonly string $repoRoot,
        public readonly WorktreeContents $contents,
        /** The commit the branch pointed at, or null when that could not be read. */
        public readonly ?string $tip,
        /** Whether the tree is still on its own branch. */
        private readonly bool $onBranch,
        /** Whether HEAD or the branch moved past the commit the tree was created from. */
        private readonly bool $ownCommits,
        /** Whether a commit was made here that neither HEAD nor another branch or tag holds. */
        private readonly bool $leftBehind,
        /** Whether git keeps something for this tree alone: an operation stopped halfway, a ref of its own. */
        private readonly bool $underway,
        private readonly bool $holdsWorktrees,
        private readonly bool $locked,
        private readonly bool $unclear,
    ) {
    }

    /**
     * @param string $path     the worktree
     * @param string $branch   the branch it was created on, '' when unknown
     * @param string $base     the commit it was created from, '' when unknown
     * @param string $repoRoot the main checkout
     */
    public static function of(string $path, string $branch, string $base, string $repoRoot): self
    {
        $repoRoot = $repoRoot !== '' ? $repoRoot : (getcwd() ?: '.');
        $git = GitRunner::new($path);
        $head = self::commit($git, 'HEAD');
        $tip = $branch === '' ? null : self::commit($git, 'refs/heads/' . $branch);
        $symbolic = $git->run('symbolic-ref', '--quiet', 'HEAD');
        $trees = self::worktrees($path);
        $real = realpath($path);
        $leftBehind = self::leftBehind($git, $base);
        $underway = self::underway($git);

        return new self(
            $path,
            $branch,
            $repoRoot,
            WorktreeContents::of($path, $repoRoot),
            $tip,
            $symbolic['ok'] && trim($symbolic['stdout']) === 'refs/heads/' . $branch,
            $head !== $base || $tip !== $base,
            $leftBehind === true,
            $underway === true,
            // A tree nested in this one goes with it, and one under an ignored
            // directory does not show in `git status`. One whose directory is
            // already gone has nothing left to lose.
            array_filter(array_keys($trees ?? []), static fn (string $tree): bool => PathJail::below($tree, $path)) !== [],
            $real !== false && array_filter($trees ?? [], static fn (bool $locked, string $tree): bool => $locked && realpath($tree) === $real, \ARRAY_FILTER_USE_BOTH) !== [],
            // In a directory that is no worktree, git answers for the
            // repository around it.
            $head === null || $tip === null || $base === '' || $real === false || !\in_array($real, array_map(realpath(...), array_keys($trees ?? [])), true) || $leftBehind === null || $underway === null,
        );
    }

    /** Whether nothing was made in the tree: no file, no change and no commit, all of it certain. */
    public function isUnused(): bool
    {
        return $this->reasonsToKeep() === [];
    }

    /**
     * Why the tree is not one nothing was made in, as a caller can be told.
     *
     * @return list<string>
     */
    public function reasonsToKeep(): array
    {
        $reasons = $this->work();
        if ($this->locked) {
            $reasons[] = 'a lock (`git worktree lock`)';
        }
        if ($this->contents->submodules) {
            $reasons[] = 'submodules, with which git does not remove a worktree';
        }
        if ($this->unclear || $this->contents->unclear) {
            $reasons[] = 'something that could not be checked';
        }

        return $reasons;
    }

    /**
     * The part of {@see reasonsToKeep()} that is somebody's work.
     *
     * @return list<string>
     */
    public function work(): array
    {
        $work = $this->contents->made();
        if (!$this->unclear && ($this->ownCommits || $this->leftBehind)) {
            $work[] = 'commits made since it was created';
        }
        if ($this->underway) {
            $work[] = 'a git operation that is not finished, or refs of its own';
        }
        if ($this->holdsWorktrees) {
            $work[] = 'another worktree inside it';
        }

        return $work;
    }

    /**
     * Whether nothing but files that can be set aside would go with the tree:
     * its commits are on the default branch, or in the same shape there, and
     * no tracked file, nested repository or doubt is left.
     */
    public function hasLanded(): bool
    {
        return !$this->unclear && $this->tip !== null && $this->onBranch && !$this->leftBehind && !$this->underway && !$this->holdsWorktrees && !$this->locked
            && $this->contents->changed === [] && $this->contents->repositories === []
            && !$this->contents->submodules && !$this->contents->unclear
            && (!$this->ownCommits || $this->commitsLanded(GitRunner::new($this->path)));
    }

    /**
     * Whether another branch or tag holds the tree's last commit, so deleting
     * its branch strands nothing. For a branch that never moved, the main
     * checkout's own HEAD will do: the commit came from there.
     */
    public function branchIsSpare(): bool
    {
        if ($this->tip === null) {
            return false;
        }
        $git = GitRunner::new($this->repoRoot);
        $refs = $git->run('for-each-ref', '--contains=' . $this->tip, '--format=%(refname)', 'refs/heads', 'refs/remotes', 'refs/tags');
        if ($refs['ok'] && array_diff(explode("\n", trim($refs['stdout'])), ['', 'refs/heads/' . $this->branch]) !== []) {
            return true;
        }

        return !$this->ownCommits && $git->run('merge-base', '--is-ancestor', $this->tip, 'HEAD')['ok'];
    }

    /**
     * Whether a default branch has every commit of HEAD, or their result:
     * every file they touch is there with the same bytes, or each commit is
     * there as an equal patch. In the last two cases the commits themselves
     * may exist only here, which is why the branch is judged on its own
     * ({@see branchIsSpare()}).
     */
    private function commitsLanded(GitRunner $git): bool
    {
        foreach ($this->defaultBranches($git) as $default) {
            $missing = $git->run('rev-list', '--max-count=1', 'HEAD', '^' . $default);
            if (!$missing['ok']) {
                continue;
            }
            if (trim($missing['stdout']) === '') {
                return true;
            }
            // `-m`, so a merge names what it changed against each parent.
            $touched = $git->run('log', '--format=', '--name-only', '-z', '-m', '--no-renames', $default . '..HEAD');
            $differing = $git->run('diff-tree', '-r', '-z', '--name-only', '--no-renames', $default, 'HEAD');
            if ($touched['ok'] && $differing['ok']
                && array_intersect(preg_split('/[\0\n]+/', $touched['stdout'], -1, \PREG_SPLIT_NO_EMPTY) ?: [], explode("\0", $differing['stdout'])) === []
            ) {
                return true;
            }
            // `git cherry` leaves merge commits out, and one can carry a
            // conflict resolution that exists nowhere else.
            $merges = $git->run('rev-list', '--merges', '--max-count=1', 'HEAD', '^' . $default);
            $cherry = $git->run('cherry', $default, 'HEAD');
            if ($merges['ok'] && trim($merges['stdout']) === '' && $cherry['ok'] && preg_match('/^(?!- )./m', $cherry['stdout']) !== 1) {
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
    private function defaultBranches(GitRunner $git): array
    {
        $origin = $git->run('symbolic-ref', '--quiet', 'refs/remotes/origin/HEAD');
        $remote = $origin['ok'] ? trim($origin['stdout']) : '';
        $names = $remote === '' ? ['main', 'master'] : [substr($remote, \strlen('refs/remotes/origin/'))];
        $refs = [];
        foreach ($names as $name) {
            if ($name !== $this->branch && self::commit($git, 'refs/heads/' . $name) !== null) {
                $refs[] = 'refs/heads/' . $name;
            }
        }
        if ($remote !== '') {
            return [$remote, ...$refs];
        }

        return \count($refs) === 1 ? $refs : [];
    }

    /**
     * Whether the tree's own history names a commit that is on no branch or
     * tag: one the run amended, reset away or made on a detached HEAD. That
     * history is deleted with the tree. Null when it could not be read.
     */
    private static function leftBehind(GitRunner $git, string $base): ?bool
    {
        $log = $git->run('log', '-g', '--format=%H', 'HEAD', '--');
        // Creating the tree wrote the first line, so none at all means that
        // nothing was recorded (`core.logAllRefUpdates`), not that nothing
        // happened.
        if (!$log['ok'] || trim($log['stdout']) === '') {
            return null;
        }
        $seen = array_values(array_unique(array_filter(explode("\n", $log['stdout']), static fn (string $sha): bool => $sha !== '' && $sha !== $base)));
        if ($seen === []) {
            return false;
        }
        // HEAD's own commits are judged as commits, not as left behind.
        $stray = $git->runWithInput(
            implode("\n", $seen) . "\n",
            'rev-list',
            '--max-count=1',
            '--stdin',
            '--not',
            'HEAD',
            ...($base === '' ? [] : [$base]),
            ...['--branches', '--remotes', '--tags'],
        );

        return $stray['ok'] ? trim($stray['stdout']) !== '' : null;
    }

    /**
     * What git keeps for one worktree while an operation is stopped halfway.
     * The status can be clean then, and the only trace of the user's edits is
     * a commit named in one of these: a rebase puts them aside (autostash), an
     * `am` holds the patches it has not applied.
     */
    private const UNDERWAY = [
        'rebase-merge', 'rebase-apply', 'sequencer', 'MERGE_HEAD', 'MERGE_AUTOSTASH', 'CHERRY_PICK_HEAD', 'REVERT_HEAD',
        'BISECT_LOG', 'NOTES_MERGE_PARTIAL',
    ];

    /**
     * Whether the tree's private part of the repository, deleted with it,
     * holds an unfinished operation or a ref no other tree sees. Null when it
     * could not be read.
     */
    private static function underway(GitRunner $git): ?bool
    {
        $dir = $git->run('rev-parse', '--absolute-git-dir');
        $refs = $git->run('for-each-ref', '--count=1', '--format=%(refname)', 'refs/worktree', 'refs/bisect', 'refs/rewritten');
        $private = rtrim($dir['stdout'], "\n");
        if (!$dir['ok'] || !$refs['ok'] || !is_dir($private)) {
            return null;
        }

        return trim($refs['stdout']) !== ''
            || array_filter(self::UNDERWAY, static fn (string $name): bool => file_exists($private . '/' . $name)) !== [];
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
