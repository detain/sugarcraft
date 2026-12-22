<?php

declare(strict_types=1);

namespace SugarCraft\Code\Workspace;

use React\Promise\PromiseInterface;
use SugarCraft\Async\CancellationSource;
use SugarCraft\Async\OperationCancelledException;
use SugarCraft\Async\TimeoutException;
use SugarCraft\Code\Support\ForkedWork;
use SugarCraft\Code\Support\HomeDirectory;

use function React\Promise\resolve;

/**
 * Snapshots of the project's FILES, one per user turn, so a turn's edits can
 * be undone (item 3.A-1). `/rewind --files|--both`, `/undo`, `/redo` and
 * `/diff` (item 3.A-2, {@see \SugarCraft\Code\Chat::handleRewindCommand()})
 * are built on {@see restore()}, {@see changes()} and {@see trees()}.
 *
 * IN A GIT WORK TREE (Cline 4.x, Zed): nothing the user can see changes —
 * no stash entry, no index write, no commit on their branch.
 *
 *  1. `git stash create` records the tracked changes (worktree and index) as
 *     a stash-shaped commit W without touching the stash list or the worktree.
 *  2. Untracked, non-ignored files go into a scratch `GIT_INDEX_FILE` and
 *     become a parentless commit U (`update-index --add --stdin`,
 *     `write-tree`, `commit-tree`), exactly as `git stash -u` lays them out.
 *  3. When there is anything to record, the two are joined into one
 *     `commit-tree <W^{tree}> -p HEAD -p <index> -p U` — the layout
 *     `git stash apply` understands. A clean tree records HEAD itself.
 *  4. The result is pinned at `refs/candy-code/checkpoints/<session>/<n>`, so
 *     `git gc` cannot prune it (Zed's checkpoints are unreferenced and can
 *     be), and so it never appears in `git stash list`.
 *
 * OUTSIDE ONE, a {@see ShadowRepo} holds the snapshot: a private git dir
 * beside the session database with the project as its work tree, one
 * parentless commit per turn, pinned the same way.
 *
 * WHAT IS LEFT OUT (Zed's limits): untracked files over
 * {@see MAX_UNTRACKED_FILE_BYTES}, past the first {@see MAX_UNTRACKED_FILES},
 * nested repositories, and anything matching {@see EXCLUDED_PATTERNS} —
 * build output, media, archives, binaries, databases, logs and `.env*`
 * files — on top of the project's own `.gitignore`. Tracked files are always
 * recorded. Because these are never snapshotted, a restore never deletes
 * them either, not even one that some other snapshot does hold; where one now stands in the place of a file the checkpoint
 * does hold, {@see UnrecordedFiles} has it saved first or the restore refused.
 *
 * WHERE IT REFUSES: the home directory, a directory above it, and the
 * Desktop/Documents/Downloads folders directly inside it (Cline's list) —
 * a snapshot there is a copy of the user's whole life, and a restore there
 * is a disaster. A work tree rooted there (a dotfiles repository) is
 * refused the same way.
 *
 * WHOSE FILES. A snapshot is only ever put back, or compared, for the project
 * it was taken of: {@see refusalOf()} refuses one whose work tree is not the
 * one this root would capture now, however its session came to hold it. The
 * snapshot of a root that is a directory inside a larger repository is of the
 * whole repository, but a restore and a diff there stop at the root: the files
 * beside it are somebody else's.
 *
 * A FAILURE NEVER FAILS THE TURN. Every outcome is an array the session
 * store keeps in the checkpoint row (`status` captured, refused or failed,
 * with a `reason`), so `/rewind --files` can say why there is nothing to
 * restore. A capture that runs out of its {@see CAPTURE_BUDGET_SECONDS}
 * disables checkpoints for that directory for the rest of the process
 * (Kilo's rule) rather than taxing every later turn with the same wait.
 *
 * THE STORED SHAPE (`captured`):
 * `kind` repo|shadow, `layout` stash|head|snapshot, `sha`, `base` (HEAD
 * when it was taken, null for an unborn branch and a shadow), `ref`,
 * `gitDir`, `workTree`, `untracked` (files recorded) and `skipped` (files
 * left out by the limits above); `before` (`sha` and `layout` of another) when
 * it was taken for a restore of that one, whose files it then holds as far as
 * they were on disk.
 *
 * S-X06 (2026-11-13): this class's with*() methods hand-carry their constructor
 * inputs (fewer than seven, so exempt from the mutate() sweep); the ruling and
 * its guard live in tests/Support/MutateDriftGuardTest.php.
 */
final class WorkspaceCheckpointer
{
    /** Private ref namespace; never pushed by a default refspec. */
    public const REF_PREFIX = 'refs/candy-code/checkpoints/';

    /** Zed's MAX_SIZE for an untracked file. */
    public const MAX_UNTRACKED_FILE_BYTES = 2 * 1024 * 1024;

    /** Untracked files recorded per snapshot; the rest count as skipped. */
    public const MAX_UNTRACKED_FILES = 5000;

    /** Wall-clock budget for one capture (Cline abandons at 15 s). */
    public const CAPTURE_BUDGET_SECONDS = 15.0;

    /** What a snapshot child may run over its own budget before it is stopped. */
    private const CAPTURE_MARGIN_SECONDS = 5.0;

    /** Wall-clock budget for one restore or diff. */
    public const RESTORE_BUDGET_SECONDS = 60.0;

    public const STATUS_CAPTURED = 'captured';
    public const STATUS_REFUSED = 'refused';
    public const STATUS_FAILED = 'failed';

    /** A restore's answer when the files are no longer as they were saved. */
    public const STATUS_CHANGED = 'changed';

    /** Paths named to one git call; more could outgrow a command line. */
    private const PATHS_PER_CALL = 100;

    /** Folders inside the home directory a checkpoint is refused in. */
    private const REFUSED_HOME_FOLDERS = ['Desktop', 'Documents', 'Downloads'];

    /**
     * Never snapshotted when untracked (Zed's checkpoint.gitignore, Cline's
     * CheckpointExclusions): regenerable trees, and bulky or binary files
     * whose copy would cost more than it could give back.
     */
    public const EXCLUDED_PATTERNS = [
        '.git/',
        'node_modules/',
        'vendor/',
        'bower_components/',
        '.venv/',
        'venv/',
        '__pycache__/',
        '.tox/',
        'dist/',
        'build/',
        'target/',
        'out/',
        '.next/',
        '.nuxt/',
        '.cache/',
        '.gradle/',
        '.idea/',
        'coverage/',
        '.phpunit.cache/',
        '*.png', '*.jpg', '*.jpeg', '*.gif', '*.bmp', '*.ico', '*.webp', '*.tif', '*.tiff', '*.psd', '*.heic',
        '*.mp3', '*.mp4', '*.m4a', '*.mov', '*.avi', '*.mkv', '*.wav', '*.flac', '*.ogg', '*.webm',
        '*.pdf', '*.ttf', '*.otf', '*.woff', '*.woff2',
        '*.zip', '*.tar', '*.gz', '*.tgz', '*.bz2', '*.xz', '*.zst', '*.7z', '*.rar', '*.jar', '*.war', '*.iso', '*.dmg',
        '*.exe', '*.dll', '*.so', '*.dylib', '*.o', '*.a', '*.obj', '*.class', '*.pyc', '*.wasm', '*.bin',
        '*.sqlite', '*.sqlite3', '*.db', '*.db-wal', '*.db-shm', '*.db-journal', '*.parquet',
        '*.log',
        '.env*',
    ];

    /** @var array<string, string> work tree => why checkpoints are off there */
    private static array $disabled = [];

    /**
     * What this root would capture, once asked: its work tree and the root's
     * own path inside it ('' at the top, else `sub/dir/`), or why neither is
     * known. A checkpointer lives for one command, so it is not asked again
     * for each checkpoint of a list.
     *
     * @var array{0: string, 1: string}|string|null
     */
    private array|string|null $located = null;

    /**
     * The newest {@see captureAsync()} still running for each project root. A
     * snapshot takes the repository's index lock and does not wait for it, so
     * two sessions of one process starting a turn together must take turns.
     *
     * @var array<string, PromiseInterface<mixed>>
     */
    private static array $running = [];

    private function __construct(
        private readonly string $root,
        private readonly ?string $shadowBase = null,
        private readonly float $captureBudget = self::CAPTURE_BUDGET_SECONDS,
    ) {}

    /** A checkpointer for the project at $root. */
    public static function new(string $root): self
    {
        return new self($root);
    }

    /**
     * Where shadow repositories for non-git projects go; null (the default)
     * refuses non-git projects.
     */
    public function withShadowBase(?string $directory): self
    {
        return new self($this->root, $directory, $this->captureBudget);
    }

    /** Bound a capture at $seconds instead of {@see CAPTURE_BUDGET_SECONDS}. */
    public function withCaptureBudget(float $seconds): self
    {
        return new self($this->root, $this->shadowBase, max(0.001, $seconds));
    }

    public function root(): string
    {
        return $this->root;
    }

    /**
     * The pinning ref for checkpoint $index of $sessionId. A session id that
     * is not a safe ref component is hashed, so any id maps to a valid,
     * distinct name.
     */
    public static function refFor(string $sessionId, int $index): string
    {
        $component = preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{0,127}$/', $sessionId) === 1
            ? $sessionId
            : 'x' . sha1($sessionId);

        return self::REF_PREFIX . $component . '/' . max(0, $index);
    }

    /**
     * Why checkpoints are refused at $root, or null when they are allowed.
     */
    public static function refusalFor(string $root): ?string
    {
        $real = realpath($root);
        if ($real === false || !is_dir($real)) {
            return 'the project directory ' . $root . ' does not exist';
        }

        $home = HomeDirectory::resolved();
        $homeReal = $home === null ? false : realpath($home);
        if ($homeReal === false) {
            return null;
        }

        if ($real === $homeReal) {
            return 'checkpoints are not taken in the home directory';
        }
        // Both sides are resolved, so "contains the home directory" is
        // "is one of its ancestors" — walked, not prefix-matched.
        for ($up = \dirname($homeReal); ; $up = \dirname($up)) {
            if ($up === $real) {
                return 'checkpoints are not taken in a directory that contains the home directory';
            }
            if ($up === \dirname($up)) {
                break;
            }
        }
        foreach (self::REFUSED_HOME_FOLDERS as $folder) {
            if ($real === $homeReal . \DIRECTORY_SEPARATOR . $folder) {
                return 'checkpoints are not taken in ~/' . $folder;
            }
        }

        return null;
    }

    /** Re-enable every directory a timed-out capture switched off. For tests. */
    public static function forgetDisabled(): void
    {
        self::$disabled = [];
    }

    /**
     * Snapshot the workspace for checkpoint $index of $sessionId and pin it.
     *
     * With $before, the snapshot is the one a restore of $before needs: it
     * also holds what that restore would replace and the limits would leave
     * out, or is refused naming what cannot be held, and it is kept where
     * $before is, so that one can be compared with the other.
     *
     * @param array<string, mixed>|null $before a captured shape
     * @return array<string, mixed> the stored shape (see the class doc-block)
     */
    public function capture(string $sessionId, int $index, ?array $before = null): array
    {
        return $this->refusedUpFront() ?? $this->concluded($this->snapshot($sessionId, $index, $before));
    }

    /**
     * {@see capture()} in a forked child, so the caller's loop keeps turning
     * while git walks the work tree. The promise never rejects: a child that
     * was cancelled, ran out of time or died is a failed outcome like any
     * other, and only running out of time switches the directory off.
     *
     * A snapshot nobody is left to record is unpinned by the child itself.
     *
     * @return PromiseInterface<array<string, mixed>>
     */
    public function captureAsync(string $sessionId, int $index, ?CancellationSource $cancellation = null): PromiseInterface
    {
        $refused = $this->refusedUpFront();
        if ($refused !== null) {
            return resolve($refused);
        }

        $root = (string) realpath($this->root);
        $start = fn (): PromiseInterface => ($refused = $this->refusedUpFront()) !== null
            ? resolve($refused)
            : ForkedWork::run(
                fn (): array => \SugarCraft\Code\Tui\LoopBlame::during(\SugarCraft\Code\Tui\LoopBlame::WORKSPACE_SNAPSHOT, fn (): array => $this->snapshot($sessionId, $index)),
                $cancellation,
                // The child's own budget ends it first; this is for a child
                // that cannot get that far.
                $this->captureBudget + self::CAPTURE_MARGIN_SECONDS,
                static function (mixed $outcome): void {
                    if (\is_array($outcome)) {
                        self::dropRefs([$outcome]);
                    }
                },
            )->then(
                fn (mixed $outcome): array => \is_array($outcome)
                    ? $this->concluded($outcome)
                    : self::failed('the snapshot process gave no usable answer', false),
                fn (\Throwable $e): array => $this->concluded(match (true) {
                    $e instanceof OperationCancelledException => self::failed('the turn was cancelled before the snapshot was complete', false),
                    $e instanceof TimeoutException => self::failed('the snapshot did not finish in time', true),
                    default => self::failed('the snapshot process failed: ' . $e->getMessage(), false),
                }),
            );

        $before = self::$running[$root] ?? null;
        $mine = $before === null ? $start() : $before->then($start);
        self::$running[$root] = $mine;

        return $mine->then(static function (array $outcome) use ($root, $mine): array {
            if ((self::$running[$root] ?? null) === $mine) {
                unset(self::$running[$root]);
            }

            return $outcome;
        });
    }

    /**
     * The refusals that need no git process, or null when a snapshot may run.
     *
     * @return array<string, mixed>|null
     */
    private function refusedUpFront(): ?array
    {
        $refusal = self::refusalFor($this->root);
        if ($refusal !== null) {
            return self::refused($refusal);
        }
        $root = (string) realpath($this->root);
        if (isset(self::$disabled[$root])) {
            return self::refused('checkpoints are off for this directory: ' . self::$disabled[$root]);
        }
        if (!GitRunner::available()) {
            return self::refused('git is not installed');
        }

        return null;
    }

    /**
     * $outcome as it is stored. One that ran out of time switches the
     * directory off for this process — which is why {@see snapshot()}, whose
     * process may be a child's, only says so and leaves the switch to here.
     *
     * @param array<string, mixed> $outcome from {@see snapshot()}
     * @return array<string, mixed>
     */
    private function concluded(array $outcome): array
    {
        if (($outcome['status'] ?? null) === self::STATUS_FAILED && ($outcome['timedOut'] ?? false) === true) {
            self::$disabled[(string) realpath($this->root)] = (string) $outcome['reason'];
        }
        unset($outcome['timedOut']);

        return $outcome;
    }

    /**
     * Take and pin the snapshot: the git work itself, with no effect on this
     * process.
     *
     * @param array<string, mixed>|null $before see {@see capture()}
     * @return array<string, mixed> the stored shape, with `timedOut` on a failure
     */
    private function snapshot(string $sessionId, int $index, ?array $before = null): array
    {
        $root = (string) realpath($this->root);
        $deadline = microtime(true) + $this->captureBudget;
        $git = GitRunner::new($root)->withDeadline($deadline);
        $ref = self::refFor($sessionId, $index);
        $label = 'candy-code checkpoint ' . $sessionId . '/' . $index;

        $probe = $git->run('rev-parse', '--show-toplevel', '--absolute-git-dir');
        if ($probe['timedOut']) {
            return self::failed('git rev-parse timed out', true);
        }

        $besides = [];
        if ($before !== null) {
            $prepared = $this->prepare($before);
            $besides = \is_string($prepared)
                ? $prepared
                : self::unrecorded($prepared[0], (string) $before['workTree'], [$prepared[1]], $prepared[2], $prepared[3]);
            if (\is_string($besides)) {
                return self::refused($besides);
            }
        }

        $outcome = $probe['ok'] && ($before['kind'] ?? 'repo') === 'repo'
            ? $this->captureRepo($git, $probe['stdout'], $ref, $label, $besides)
            : $this->captureShadow($git, $root, $ref, $label, $besides);

        if ($before !== null && self::isCaptured($outcome)) {
            $outcome['before'] = ['sha' => $before['sha'], 'layout' => $before['layout'] ?? null];
        }

        return $outcome;
    }

    /**
     * Put the files back the way checkpoint $workspace recorded them, given
     * $saved, the snapshot that holds them as they are now: nothing is written
     * over or deleted that $saved does not hold just as it stands on disk.
     *
     * Refused when HEAD has moved since the checkpoint (a restore would
     * silently undo those commits — Cline's rule), and when something in the
     * way cannot be saved ({@see UnrecordedFiles}). {@see STATUS_CHANGED} when
     * a file it would touch is no longer as $saved has it, unless one of
     * $others holds what is there now: a restore to a snapshot that ignores a
     * file leaves it as another one had it. A file neither of the two holds is
     * left alone: created since $saved, or let out of an ignore rule by the
     * restore itself, no snapshot could bring it back.
     * Otherwise files created since the checkpoint are deleted, changed and
     * deleted ones are rewritten, and the index goes back to the checkpoint's.
     *
     * The three refusals change nothing. A `failed` one may have stopped half
     * way; what it did is in $saved, and calling this again takes up the rest.
     *
     * @param array<string, mixed> $workspace a captured shape from {@see capture()}
     * @param array<string, mixed> $saved another, taken for this restore or of the same files
     * @param array<array-key, array<string, mixed>|null> $others further snapshots that stay
     * @return array{status: string, written: int, deleted: int, reason: string}
     */
    public function restore(array $workspace, array $saved, array $others = []): array
    {
        $prepared = $this->prepare($workspace);
        if (\is_string($prepared)) {
            return self::nothingRestored(self::STATUS_REFUSED, $prepared);
        }
        $compared = $this->compared($prepared, $workspace, $saved);
        if (\is_string($compared)) {
            return self::nothingRestored(self::STATUS_REFUSED, $compared);
        }
        [$git, $target, , $scope] = $prepared;
        [$changes, $since, $current] = $compared;
        $unknown = array_filter($changes, static fn (array $change): bool => $change[0] !== 'A' && ($since[$change[1]] ?? '') === 'A');
        $since = array_diff_key($since, $this->heldBy($git, $others, $workspace, $current, array_column($unknown, 1)));

        $workTree = (string) $workspace['workTree'];
        $write = [];
        $delete = [];
        $moved = [];
        $left = [];
        foreach ($changes as [$status, $path]) {
            if (!self::safeRelativePath($path) || !str_starts_with($path, $scope)) {
                return self::restoreFailure('refusing an unsafe path from git: ' . $path);
            }
            if (isset($since[$path])) {
                if ($status === 'A' && $since[$path] === 'A') {
                    $left[] = $path;
                } else {
                    $moved[] = $path;
                }
            } elseif ($status === 'A') {
                $delete[] = $path;
            } else {
                $write[] = $path;
            }
        }
        $moved = [...$moved, ...self::standingInTheWay($left, $write)];
        if ($moved !== []) {
            return self::nothingRestored(self::STATUS_CHANGED, 'changed since they were saved: ' . UnrecordedFiles::named($moved));
        }
        if ($write === [] && $delete === []) {
            return self::nothingRestored('unchanged', 'the files already match the checkpoint');
        }
        $unseen = self::unseenByGit($git, $workTree, [...$write, ...$delete]);
        if ($unseen !== null) {
            return self::nothingRestored(self::STATUS_REFUSED, $unseen);
        }

        foreach ($delete as $path) {
            if (!self::removeFile($workTree . '/' . $scope, substr($path, \strlen($scope)))) {
                return self::restoreFailure('could not delete ' . $path);
            }
        }

        if ($write !== []) {
            $scratch = self::scratchIndex();
            if ($scratch === null) {
                return self::restoreFailure('could not create a scratch index');
            }
            try {
                $staged = $git->withIndexFile($scratch);
                $read = $staged->run('read-tree', $target);
                if (!$read['ok']) {
                    return self::restoreFailure('git read-tree failed: ' . self::why($read));
                }
                $checkout = $staged->runWithInput(implode("\0", $write) . "\0", 'checkout-index', '-f', '-z', '--stdin');
                if (!$checkout['ok']) {
                    return self::restoreFailure('git checkout-index failed: ' . self::why($checkout));
                }
            } finally {
                @unlink($scratch);
            }
        }

        // The index goes back to the checkpoint's: for a repository that is
        // what was staged when it was taken; for a shadow, the snapshot.
        $index = match ((string) $workspace['layout']) {
            'stash' => self::revParse($git, (string) $workspace['sha'] . '^2'),
            'head' => (string) $workspace['base'],
            default => $workspace['kind'] === 'shadow' ? $target : null,
        };
        if ($index !== null && $index !== '') {
            $unwatched = self::unwatched($git);
            if (\is_string($unwatched)) {
                return self::restoreFailure($unwatched);
            }
            // Below the top, only the root's own entries: what is staged
            // beside it stays staged.
            $reset = $scope === ''
                ? $git->run('read-tree', $index)
                : $git->run('reset', '-q', $index, ...self::pathspec($scope));
            if (!$reset['ok']) {
                return self::restoreFailure('putting the checkpoint index back failed: ' . self::why($reset));
            }
            // A new index watches every file again, and the next commit would
            // take what the owner had told git to keep out of it.
            if (!self::unwatch($git, $unwatched)) {
                return self::restoreFailure('git is no longer told not to watch ' . UnrecordedFiles::named(array_map(strval(...), array_keys($unwatched))));
            }
            $git->run('update-index', '-q', '--refresh');
        }

        return ['status' => 'restored', 'written' => \count($write), 'deleted' => \count($delete), 'reason' => ''];
    }

    /**
     * Those of $files that writing $paths would remove: a file where one of
     * them needs a directory, or below one of them.
     *
     * @param list<string> $files
     * @param list<string> $paths
     * @return list<string>
     */
    private static function standingInTheWay(array $files, array $paths): array
    {
        if ($files === []) {
            return [];
        }
        $directories = [];
        foreach ($paths as $path) {
            foreach (self::directoriesOf($path) as $directory) {
                $directories[$directory] = true;
            }
        }
        $written = array_fill_keys($paths, true);

        return array_values(array_filter($files, static fn (string $file): bool => isset($directories[$file])
            || array_filter(self::directoriesOf($file), static fn (string $directory): bool => isset($written[$directory])) !== []));
    }

    /**
     * @return list<string> `a` and `a/b` for `a/b/c`
     */
    private static function directoriesOf(string $path): array
    {
        $directories = [];
        for ($at = strpos($path, '/'); $at !== false; $at = strpos($path, '/', $at + 1)) {
            $directories[] = substr($path, 0, $at);
        }

        return $directories;
    }

    /**
     * What a restore of $workspace would change: `[status, path]` pairs as
     * `git diff --name-status <checkpoint> <now>` spells them (A = created
     * since, so a restore deletes it; D/M/T = a restore rewrites it), empty
     * when it would change nothing, or the reason it would be refused. What
     * a snapshot would leave out but the restore would replace is part of it.
     *
     * @param array<string, mixed> $workspace
     * @return list<array{0: string, 1: string}>|string
     */
    public function changes(array $workspace): array|string
    {
        $prepared = $this->prepare($workspace);
        $compared = \is_string($prepared) ? $prepared : $this->compared($prepared, $workspace);

        return \is_string($compared) ? $compared : $compared[0];
    }

    /**
     * Whether $saved already holds everything a restore of $workspace would
     * replace, so that no further snapshot is needed before it.
     *
     * @param array<string, mixed> $saved
     * @param array<string, mixed> $workspace
     */
    public function holdsTheFiles(array $saved, array $workspace): bool
    {
        $prepared = $this->prepare($workspace);
        $compared = \is_string($prepared) ? $prepared : $this->compared($prepared, $workspace, $saved);

        return \is_array($compared) && $compared[1] === [];
    }

    /**
     * What differs between $workspace and the files, and between $saved and
     * the files (path => status), or why that cannot be told. The files
     * include whatever either snapshot names and a new one would leave out.
     *
     * A submodule's entry is no part of it: a restore does not move a
     * submodule, so it could be neither counted nor waited for.
     *
     * @param array{0: GitRunner, 1: string, 2: string, 3: string} $prepared from {@see prepare()}
     * @param array<string, mixed> $workspace
     * @param array<string, mixed>|null $saved
     * @return array{0: list<array{0: string, 1: string}>, 1: array<string, string>, 2: string}|string
     *         the third is the tree of the files
     */
    private function compared(array $prepared, array $workspace, ?array $saved = null): array|string
    {
        [$git, $target, $current, $scope] = $prepared;
        $savedTree = null;
        if ($saved !== null) {
            $refusal = $this->refusalOf($saved);
            if ($refusal !== null) {
                return $refusal;
            }
            $savedTree = $this->targetTree($git, $saved);
            if ($savedTree === null) {
                return 'could not read the snapshot of the files as they are now';
            }
        }

        $trees = $savedTree === null ? [$target] : [$target, $savedTree];
        $besides = self::unrecorded($git, (string) $workspace['workTree'], $trees, $current, $scope);
        if (\is_string($besides)) {
            return $besides;
        }
        if ($besides !== []) {
            $current = self::treeWith($git, $current, $besides);
            if ($current === null) {
                return 'these are in the way and cannot be saved first: ' . UnrecordedFiles::named($besides);
            }
        }

        $changes = self::diffTrees($git, $target, $current, $scope, false);
        $since = $savedTree === null ? [] : self::diffTrees($git, $savedTree, $current, $scope, false);

        if ($changes === null || $since === null) {
            return 'git diff-tree failed';
        }
        $changes = self::withoutOverlooked($git, $workspace, $target, $changes);

        return $changes === null
            ? 'could not read which files the checkpoint ignores'
            : [$changes, array_column($since, 0, 1), $current];
    }

    /**
     * $changes without the files $target lacks only because it never looked at
     * them: its own ignore rules, or the patterns no snapshot takes, match. They
     * may have been there all along, so a restore must not delete them, except
     * where it has to write in their place. One that the checkpoint would have
     * held whatever the rules say was gone when it was taken, and stays part of
     * them ({@see goneIn()}). Null when git could not tell.
     *
     * @param array<string, mixed> $workspace the checkpoint $target is the tree of
     * @param list<array{0: string, 1: string}> $changes
     * @return list<array{0: string, 1: string}>|null
     */
    private static function withoutOverlooked(GitRunner $git, array $workspace, string $target, array $changes): ?array
    {
        $created = [];
        $written = [];
        foreach ($changes as [$status, $path]) {
            if ($status === 'A') {
                $created[] = $path;
            } else {
                $written[] = $path;
            }
        }
        $ignored = self::ignoredIn($git, $target, $created);
        if ($ignored === null) {
            return null;
        }
        $ignored = $ignored === [] ? [] : array_values(array_diff($ignored, self::goneIn($git, $workspace, $target)));
        $overlooked = array_fill_keys(array_diff($ignored, self::standingInTheWay($ignored, $written)), true);

        return array_values(array_filter($changes, static fn (array $change): bool => !isset($overlooked[$change[1]])));
    }

    /**
     * The files that were not on disk when checkpoint $workspace was taken,
     * though it would have recorded them: those in its index or its HEAD, since
     * a snapshot takes every tracked file, and those of the snapshot it was
     * taken to restore. A commit that is gone by now names none.
     *
     * @param array<string, mixed> $workspace
     * @return list<string>
     */
    private static function goneIn(GitRunner $git, array $workspace, string $target): array
    {
        $sources = $workspace['layout'] === 'stash' ? [$workspace['sha'] . '^2', $workspace['sha'] . '^1'] : [];
        $before = $workspace['before'] ?? null;
        if (\is_array($before) && \is_string($before['sha'] ?? null) && preg_match('/^[0-9a-f]{40,64}$/', $before['sha']) === 1) {
            $sources[] = $before['sha'];
            if (($before['layout'] ?? null) === 'stash') {
                $sources[] = $before['sha'] . '^3';
            }
        }

        $gone = [];
        foreach ($sources as $source) {
            foreach (self::diffTrees($git, $source, $target) ?? [] as [$status, $path]) {
                if ($status === 'D') {
                    $gone[$path] = true;
                }
            }
        }

        return array_map(strval(...), array_keys($gone));
    }

    /**
     * Those of $paths that the ignore files in $tree, the repository's and the
     * user's own exclude lists, or {@see EXCLUDED_PATTERNS} match; null when git
     * could not tell.
     *
     * @param list<string> $paths
     * @return list<string>|null
     */
    private static function ignoredIn(GitRunner $git, string $tree, array $paths): ?array
    {
        if ($paths === []) {
            return [];
        }
        $listed = $git->run('ls-tree', '-r', '-z', '--name-only', '--full-tree', $tree);
        $scratch = self::scratchIndex();
        $excludes = self::excludesFile();
        // The rules are the tree's, not the work tree's, so git reads them in a
        // directory that holds nothing else.
        $directory = @tempnam(sys_get_temp_dir(), 'sc-ign-');
        $rules = array_values(array_filter(
            explode("\0", $listed['stdout']),
            static fn (string $path): bool => basename($path) === '.gitignore' && self::safeRelativePath($path),
        ));
        try {
            if (!$listed['ok'] || $scratch === null || $excludes === null || $directory === false
                || !@unlink($directory) || !@mkdir($directory, 0o700)) {
                return null;
            }
            $there = GitRunner::new($directory)->withGitDir((string) $git->gitDir(), $directory)->withDeadline($git->deadline());
            if ($rules !== []) {
                $staged = $there->withIndexFile($scratch);
                if (!$staged->run('read-tree', $tree)['ok']
                    || !$staged->runWithInput(implode("\0", $rules) . "\0", 'checkout-index', '-z', '--stdin')['ok']) {
                    return null;
                }
            }

            $ignored = [];
            foreach ([[], ['-c', 'core.excludesFile=' . $excludes]] as $lists) {
                // `./`, or a name starting with `:` would be read as a pattern.
                $matched = $there->runWithInput('./' . implode("\0./", $paths) . "\0", ...[...$lists, 'check-ignore', '--no-index', '-z', '--stdin']);
                // 1 is "none of them".
                if (!$matched['ok'] && $matched['exitCode'] !== 1) {
                    return null;
                }
                foreach (explode("\0", $matched['stdout']) as $path) {
                    $ignored[substr($path, 2)] = true;
                }
            }

            return array_values(array_filter($paths, static fn (string $path): bool => isset($ignored[$path])));
        } finally {
            foreach ([$scratch, $excludes] as $file) {
                if ($file !== null) {
                    @unlink($file);
                }
            }
            if ($directory !== false) {
                foreach ($rules as $path) {
                    self::removeFile($directory, $path);
                }
                @rmdir($directory);
            }
        }
    }

    /**
     * Those of $paths, as keys, that one of $snapshots holds just as they are in
     * $current, the tree of the files now.
     *
     * All of them are asked at once: a session has up to a hundred checkpoints,
     * and its host answers nobody while git runs. What git does not answer for
     * counts as not held.
     *
     * @param array<array-key, array<string, mixed>|null> $snapshots
     * @param array<string, mixed> $workspace the snapshot being restored: only one of its repository can be asked
     * @param list<string> $paths
     * @return array<string, true>
     */
    private function heldBy(GitRunner $git, array $snapshots, array $workspace, string $current, array $paths): array
    {
        if ($paths === []) {
            return [];
        }
        $specs = '';
        foreach ($snapshots as $snapshot) {
            if ($snapshot !== null && $this->refusalOf($snapshot) === null && $snapshot['gitDir'] === $workspace['gitDir']) {
                $specs .= $snapshot['sha'] . "^{tree}\n" . ($snapshot['layout'] === 'stash' ? $snapshot['sha'] . "^3^{tree}\n" : '');
            }
        }
        if ($specs === '') {
            return [];
        }
        $resolved = $git->runWithInput($specs, 'cat-file', '--batch-check=%(objectname)');
        // A line that is no object name is a stash without untracked files, or a snapshot that is gone.
        preg_match_all('/^[0-9a-f]{40,64}$/m', $resolved['ok'] ? $resolved['stdout'] : '', $trees);
        $trees = array_values(array_unique($trees[0]));
        if ($trees === []) {
            return [];
        }
        if (\in_array($current, $trees, true)) {
            return array_fill_keys($paths, true);
        }

        // $current with itself closes the list: a runner cuts the newline that
        // ends its output, which a pair without differences ends with.
        $pairs = array_map(static fn (string $tree): string => $tree . ' ' . $current . "\n", [...$trees, $current]);
        $held = [];
        foreach (array_chunk($paths, self::PATHS_PER_CALL) as $asked) {
            $diff = $git->runWithInput(
                implode('', $pairs),
                ...['diff-tree', '--stdin', '-r', '-z', '--no-renames', '--name-only', '--'],
                ...array_map(static fn (string $path): string => ':(top,literal)' . $path, $asked),
            );
            if (!$diff['ok']) {
                continue;
            }
            // Each pair is repeated, then what differs in it, each name ended by a NUL.
            $rest = $diff['stdout'];
            for ($at = 0; $at < \count($pairs) - 1; $at++) {
                if (!str_starts_with($rest, $pairs[$at])) {
                    break;
                }
                $rest = substr($rest, \strlen($pairs[$at]));
                $end = strpos("\0" . $rest, "\0" . rtrim($pairs[$at + 1]));
                if ($end === false) {
                    break;
                }
                $held += array_diff_key(array_fill_keys($asked, true), array_fill_keys(explode("\0", substr($rest, 0, $end)), true));
                $rest = substr($rest, $end);
            }
        }

        return $held;
    }

    /**
     * The files that stand where one of $trees has an entry and that $current,
     * the tree of the files now, does not hold; or why they cannot be saved.
     *
     * @param list<string> $trees
     * @return list<string>|string
     */
    private static function unrecorded(GitRunner $git, string $workTree, array $trees, string $current, string $scope): array|string
    {
        $files = [];
        foreach ($trees as $tree) {
            $changes = self::diffTrees($git, $tree, $current, $scope, false);
            if ($changes === null) {
                return 'git diff-tree failed';
            }
            $besides = UnrecordedFiles::among($workTree, $changes);
            if (\is_string($besides)) {
                return $besides;
            }
            $files = [...$files, ...$besides];
        }

        return array_values(array_unique($files));
    }

    /**
     * $tree with $paths added as they are on disk, whatever ignores them; null
     * when git would not take one.
     *
     * @param list<string> $paths
     */
    private static function treeWith(GitRunner $git, string $tree, array $paths): ?string
    {
        $scratch = self::scratchIndex();
        if ($scratch === null) {
            return null;
        }
        try {
            $staged = $git->withIndexFile($scratch);
            if (!$staged->run('read-tree', $tree)['ok']
                || !$staged->runWithInput(implode("\0", $paths) . "\0", 'update-index', '--add', '-z', '--stdin')['ok']) {
                return null;
            }
            $written = $staged->run('write-tree');

            return $written['ok'] ? trim($written['stdout']) : null;
        } finally {
            @unlink($scratch);
        }
    }

    /**
     * Why $paths cannot be replaced safely: git was told not to look at some of
     * them, so nothing it reports shows what they hold. Null when it looks at
     * all of them that are there.
     *
     * @param list<string> $paths
     */
    public static function unseenByGit(GitRunner $git, string $workTree, array $paths): ?string
    {
        $unwatched = self::unwatched($git);
        if (\is_string($unwatched)) {
            return $unwatched;
        }
        $unseen = array_values(array_filter($paths, static fn (string $path): bool => isset($unwatched[$path])
            && (is_link($workTree . '/' . $path) || file_exists($workTree . '/' . $path))));

        return $unseen === []
            ? null
            : 'git is told not to look for changes in these, so they cannot be saved first: ' . UnrecordedFiles::named($unseen);
    }

    /**
     * The files in the index git was told not to watch, each with the options of
     * `git update-index` that say so; or why git could not list them.
     *
     * @return array<string, list<string>>|string
     */
    private static function unwatched(GitRunner $git): array|string
    {
        $listed = $git->run('ls-files', '-v', '-z');
        if (!$listed['ok']) {
            return 'git ls-files failed: ' . self::why($listed);
        }
        $unwatched = [];
        foreach (explode("\0", $listed['stdout']) as $entry) {
            // `S` is skip-worktree, a small letter assume-unchanged.
            $options = $entry === '' ? [] : [
                ...(strtoupper($entry[0]) === 'S' ? ['--skip-worktree'] : []),
                ...(ctype_lower($entry[0]) ? ['--assume-unchanged'] : []),
            ];
            if ($options !== []) {
                $unwatched[substr($entry, 2)] = $options;
            }
        }

        return $unwatched;
    }

    /**
     * Tell git again not to watch the files {@see unwatched()} named, those the
     * index has now.
     *
     * @param array<string, list<string>> $unwatched
     */
    private static function unwatch(GitRunner $git, array $unwatched): bool
    {
        if ($unwatched === []) {
            return true;
        }
        $listed = $git->run('ls-files', '-z');
        if (!$listed['ok']) {
            return false;
        }
        $byOption = [];
        foreach (explode("\0", $listed['stdout']) as $path) {
            foreach ($unwatched[$path] ?? [] as $option) {
                $byOption[$option][] = $path;
            }
        }
        foreach ($byOption as $option => $paths) {
            if (!$git->runWithInput(implode("\0", $paths) . "\0", 'update-index', $option, '-z', '--stdin')['ok']) {
                return false;
            }
        }

        return true;
    }

    /**
     * Why $workspace is not a snapshot of this project's files, or null when it
     * is one. Paths are compared resolved, so another spelling of the same
     * directory is the same project; a shape that does not say what it is a
     * snapshot of is refused rather than guessed at.
     */
    public function refusalOf(mixed $workspace): ?string
    {
        if (!self::isCaptured($workspace)) {
            $reason = \is_array($workspace) && \is_string($workspace['reason'] ?? null) ? $workspace['reason'] : 'no workspace snapshot was taken';

            return 'this checkpoint has no workspace snapshot: ' . $reason;
        }
        $recorded = $workspace['workTree'] ?? null;
        if (!\is_string($recorded) || $recorded === '' || !\in_array($workspace['kind'] ?? null, ['repo', 'shadow'], true)) {
            return 'this checkpoint does not say which directory its snapshot is of';
        }
        $located = $this->locate();
        if (\is_string($located)) {
            return $located;
        }
        // A shadow is always of the root itself, which may have become part of
        // a repository since.
        $own = $workspace['kind'] === 'shadow' ? realpath($this->root) : $located[0];

        return realpath($recorded) === $own
            ? null
            : 'this checkpoint is a snapshot of ' . $recorded . ', not of this project';
    }

    /**
     * The work tree a capture of this root records, resolved, and the root's
     * path inside it, or why there is none to name.
     *
     * @return array{0: string, 1: string}|string
     */
    private function locate(): array|string
    {
        return $this->located ??= (function (): array|string {
            $refusal = self::refusalFor($this->root);
            if ($refusal !== null) {
                return $refusal;
            }
            if (!GitRunner::available()) {
                return 'git is not installed';
            }
            $root = (string) realpath($this->root);
            $probe = GitRunner::new($root)->run('rev-parse', '--show-toplevel');
            if ($probe['timedOut']) {
                return 'git rev-parse timed out';
            }
            $top = $probe['ok'] ? realpath(rtrim($probe['stdout'], "\r\n")) : $root;
            if ($top === $root) {
                return [$root, ''];
            }
            $above = $top === false ? null : rtrim($top, \DIRECTORY_SEPARATOR) . \DIRECTORY_SEPARATOR;
            if ($top === false || !str_starts_with($root, (string) $above)) {
                return 'git did not report a work tree';
            }

            // Git spells a path inside the work tree with `/` everywhere.
            return [$top, str_replace(\DIRECTORY_SEPARATOR, '/', substr($root, \strlen((string) $above))) . '/'];
        })();
    }

    /**
     * The runner, the snapshot's tree, the tree the workspace would snapshot
     * to now, and the part of both that is this project's ('' for all of it,
     * else a directory ending in `/`) — what {@see CheckpointDiff} compares —
     * or the reason no answer is possible. Unlike {@see restore()} and {@see changes()}, a
     * HEAD that has moved since the checkpoint is not a refusal here: a diff
     * changes nothing, and the commits since are part of what it shows.
     *
     * @param array<string, mixed> $workspace
     * @return array{0: GitRunner, 1: string, 2: string, 3: string}|string
     */
    public function trees(array $workspace): array|string
    {
        $prepared = $this->prepare($workspace, false);
        if (\is_array($prepared)) {
            [$git, $target, $current, $scope] = $prepared;
            $besides = self::unrecorded($git, (string) $workspace['workTree'], [$target], $current, $scope);
            // Too much of it to show is still a diff of everything else.
            if (\is_array($besides) && $besides !== []) {
                $prepared[2] = self::treeWith($git, $current, $besides) ?? $current;
            }
        }

        return $prepared;
    }

    /**
     * Delete the pinning refs of every captured shape in $workspaces, one
     * `update-ref --stdin` per repository. Best effort: a repository that is
     * gone has no refs left to leak.
     *
     * @param list<array<string, mixed>> $workspaces
     */
    public static function dropRefs(array $workspaces): void
    {
        $byRepo = [];
        foreach ($workspaces as $workspace) {
            if (!self::isCaptured($workspace)) {
                continue;
            }
            $byRepo[(string) $workspace['gitDir']][(string) $workspace['ref']] = true;
        }

        foreach ($byRepo as $gitDir => $refs) {
            if (!is_dir($gitDir) || !GitRunner::available()) {
                continue;
            }
            $script = '';
            foreach (array_keys($refs) as $ref) {
                $script .= 'delete ' . $ref . "\n";
            }
            GitRunner::new($gitDir)->withGitDir($gitDir)->runWithInput($script, 'update-ref', '--stdin');
        }
    }

    /**
     * Pin each captured shape's commit under a second ref, for a session
     * copied by `/branch`.
     *
     * @param list<array{0: array<string, mixed>, 1: string}> $pairs [captured shape, new ref]
     */
    public static function copyRefs(array $pairs): void
    {
        $byRepo = [];
        foreach ($pairs as [$workspace, $ref]) {
            if (!self::isCaptured($workspace)) {
                continue;
            }
            $byRepo[(string) $workspace['gitDir']][$ref] = (string) $workspace['sha'];
        }

        foreach ($byRepo as $gitDir => $refs) {
            if (!is_dir($gitDir) || !GitRunner::available()) {
                continue;
            }
            $script = '';
            foreach ($refs as $ref => $sha) {
                $script .= 'update ' . $ref . ' ' . $sha . "\n";
            }
            GitRunner::new($gitDir)->withGitDir($gitDir)->runWithInput($script, 'update-ref', '--stdin');
        }
    }

    /**
     * Whether $workspace is a pinned snapshot (as opposed to a refusal, a
     * failure, or something that is not a stored shape at all).
     */
    public static function isCaptured(mixed $workspace): bool
    {
        return \is_array($workspace)
            && ($workspace['status'] ?? null) === self::STATUS_CAPTURED
            && \is_string($workspace['gitDir'] ?? null)
            && \is_string($workspace['ref'] ?? null) && str_starts_with($workspace['ref'], self::REF_PREFIX)
            && \is_string($workspace['sha'] ?? null) && preg_match('/^[0-9a-f]{40,64}$/', $workspace['sha']) === 1;
    }

    /**
     * @param list<string> $besides recorded whatever the limits say
     * @return array<string, mixed>
     */
    private function captureRepo(GitRunner $git, string $probe, string $ref, string $label, array $besides): array
    {
        $lines = explode("\n", $probe);
        $workTree = $lines[0] ?? '';
        $gitDir = $lines[1] ?? '';
        if ($workTree === '' || $gitDir === '' || !is_dir($workTree)) {
            return self::failed('git did not report a work tree', false);
        }
        $refusal = self::refusalFor($workTree);
        if ($refusal !== null) {
            return self::refused($refusal);
        }

        $git = GitRunner::new($workTree)->withGitDir($gitDir, $workTree)->withDeadline($this->deadlineOf($git));
        $base = self::revParse($git, 'HEAD^{commit}');

        $untracked = $this->untrackedPaths($git);
        if (\is_array($untracked) === false) {
            return $untracked === 'timeout' ? self::failed('listing untracked files timed out', true) : self::failed($untracked, false);
        }
        [$paths, $skipped] = $untracked;
        $paths = [...$paths, ...$besides];

        if ($base === null) {
            // An unborn branch has nothing for `stash create` to stash
            // against: record the whole tree as one parentless commit.
            $tree = $this->treeOf($git, $gitDir . '/index', $paths, true);
            if (\is_array($tree)) {
                return $tree;
            }
            $sha = self::commitTree($git, $tree, [], $label);
            if (\is_array($sha)) {
                return $sha;
            }

            return $this->pin($git, 'repo', 'snapshot', $sha, null, $ref, $gitDir, $workTree, \count($paths), $skipped);
        }

        $stash = $git->run('stash', 'create', $label);
        if (!$stash['ok'] && !self::hadNothingToStash($git, $stash)) {
            return self::failed('git stash create failed: ' . self::why($stash), $stash['timedOut']);
        }
        $stashSha = trim($stash['stdout']);

        $untrackedCommit = null;
        if ($paths !== []) {
            $tree = $this->treeOf($git, null, $paths, false);
            if (\is_array($tree)) {
                return $tree;
            }
            $untrackedCommit = self::commitTree($git, $tree, [], 'untracked files on ' . $label);
            if (\is_array($untrackedCommit)) {
                return $untrackedCommit;
            }
        }

        if ($stashSha === '' && $untrackedCommit === null) {
            return $this->pin($git, 'repo', 'head', $base, $base, $ref, $gitDir, $workTree, 0, $skipped);
        }

        if ($untrackedCommit === null) {
            return $this->pin($git, 'repo', 'stash', $stashSha, $base, $ref, $gitDir, $workTree, 0, $skipped);
        }

        if ($stashSha === '') {
            // Tracked files are clean, so the worktree tree and the index
            // tree are both HEAD's.
            $worktreeTree = $base . '^{tree}';
            $indexCommit = self::commitTree($git, $worktreeTree, [$base], 'index on ' . $label);
        } else {
            $worktreeTree = $stashSha . '^{tree}';
            $indexCommit = self::revParse($git, $stashSha . '^2') ?? self::failed('the stash commit has no index parent', false);
        }
        if (\is_array($indexCommit)) {
            return $indexCommit;
        }
        $sha = self::commitTree($git, $worktreeTree, [$base, $indexCommit, $untrackedCommit], $label);
        if (\is_array($sha)) {
            return $sha;
        }

        return $this->pin($git, 'repo', 'stash', $sha, $base, $ref, $gitDir, $workTree, \count($paths), $skipped);
    }

    /**
     * Whether `git stash create` failed only for want of a change: it exits 1
     * without a word, rather than 0, when a file was written again with the
     * content it had.
     *
     * @param array{ok: bool, stdout: string, stderr: string, exitCode: int, timedOut: bool} $stash
     */
    private static function hadNothingToStash(GitRunner $git, array $stash): bool
    {
        if ($stash['timedOut'] || $stash['exitCode'] !== 1 || trim($stash['stdout'] . $stash['stderr']) !== '') {
            return false;
        }
        $status = $git->run('status', '--porcelain', '--untracked-files=no', '--ignore-submodules=all');

        return $status['ok'] && trim($status['stdout']) === '';
    }

    /**
     * @param list<string> $besides recorded whatever the limits say
     * @return array<string, mixed>
     */
    private function captureShadow(GitRunner $git, string $root, string $ref, string $label, array $besides): array
    {
        if ($this->shadowBase === null || $this->shadowBase === '') {
            return self::refused('not a git work tree, and this session store keeps no shadow repositories');
        }
        $shadow = ShadowRepo::forRoot($root, $this->shadowBase);
        if ($shadow === null) {
            return self::refused('the project directory ' . $root . ' does not exist');
        }
        $refusal = $shadow->refusal();
        if ($refusal !== null) {
            return self::refused($refusal);
        }
        $error = $shadow->ensure($git, self::EXCLUDED_PATTERNS);
        if ($error !== null) {
            return self::failed($error, str_contains($error, 'timed out'));
        }

        $git = GitRunner::new($shadow->workTree())
            ->withGitDir($shadow->gitDir(), $shadow->workTree())
            ->withDeadline($this->deadlineOf($git));

        $update = $git->run('add', '-u');
        if (!$update['ok']) {
            return self::failed('git add -u failed in the shadow repository: ' . self::why($update), $update['timedOut']);
        }
        $untracked = $this->untrackedPaths($git);
        if (\is_array($untracked) === false) {
            return $untracked === 'timeout' ? self::failed('listing untracked files timed out', true) : self::failed($untracked, false);
        }
        [$paths, $skipped] = $untracked;
        $paths = [...$paths, ...$besides];
        if ($paths !== []) {
            $add = $git->runWithInput(implode("\0", $paths) . "\0", 'update-index', '--add', '-z', '--stdin');
            if (!$add['ok']) {
                return self::failed('git update-index failed in the shadow repository: ' . self::why($add), $add['timedOut']);
            }
        }
        $tree = $git->run('write-tree');
        if (!$tree['ok']) {
            return self::failed('git write-tree failed in the shadow repository: ' . self::why($tree), $tree['timedOut']);
        }
        // Parentless on purpose: chaining each snapshot to the last would
        // keep every old one reachable after its ref is dropped.
        $sha = self::commitTree($git, trim($tree['stdout']), [], $label);
        if (\is_array($sha)) {
            return $sha;
        }

        return $this->pin($git, 'shadow', 'snapshot', $sha, null, $ref, $shadow->gitDir(), $shadow->workTree(), \count($paths), $skipped);
    }

    /**
     * Untracked, non-ignored, non-excluded files within the limits, and the
     * number left out; 'timeout' or a reason on failure.
     *
     * @return array{0: list<string>, 1: int}|string
     */
    private function untrackedPaths(GitRunner $git): array|string
    {
        $excludes = self::excludesFile();
        if ($excludes === null) {
            return 'could not write the checkpoint exclude list';
        }
        try {
            $list = $git->run('ls-files', '--others', '--exclude-standard', '-z', '--exclude-from=' . $excludes);
        } finally {
            @unlink($excludes);
        }
        if (!$list['ok']) {
            return $list['timedOut'] ? 'timeout' : 'git ls-files failed: ' . self::why($list);
        }

        $workTree = (string) $git->workTree();
        $paths = [];
        $skipped = 0;
        foreach (explode("\0", $list['stdout']) as $path) {
            if ($path === '') {
                continue;
            }
            // A nested repository is listed as its directory; a snapshot of
            // it would be a gitlink with nothing behind it.
            if (str_ends_with($path, '/') || !self::safeRelativePath($path)) {
                $skipped++;
                continue;
            }
            $full = $workTree . '/' . $path;
            if (!is_link($full)) {
                $size = is_file($full) ? @filesize($full) : false;
                if ($size === false || $size > self::MAX_UNTRACKED_FILE_BYTES) {
                    $skipped++;
                    continue;
                }
            }
            if (\count($paths) >= self::MAX_UNTRACKED_FILES) {
                $skipped++;
                continue;
            }
            $paths[] = $path;
        }

        return [$paths, $skipped];
    }

    /**
     * The tree of $paths staged into a scratch index — seeded from
     * $seedIndex (then refreshed with `add -u`) or empty.
     *
     * @param list<string> $paths
     * @return string|array<string, mixed> the tree, or a failed shape
     */
    private function treeOf(GitRunner $git, ?string $seedIndex, array $paths, bool $updateTracked): string|array
    {
        $scratch = self::scratchIndex();
        if ($scratch === null) {
            return self::failed('could not create a scratch index', false);
        }
        try {
            if ($seedIndex !== null && is_file($seedIndex)) {
                // With the time it was written: a file as old as its index is one
                // git reads to see whether it changed. By a newer copy, an edit of
                // the same size made in that second would pass for no change.
                $written = @filemtime($seedIndex);
                if ($written === false || !@copy($seedIndex, $scratch) || !@touch($scratch, $written)) {
                    return self::failed('could not copy the index', false);
                }
            }
            $staged = $git->withIndexFile($scratch);
            if ($updateTracked) {
                $update = $staged->run('add', '-u');
                if (!$update['ok']) {
                    return self::failed('git add -u failed: ' . self::why($update), $update['timedOut']);
                }
            }
            if ($paths !== []) {
                $add = $staged->runWithInput(implode("\0", $paths) . "\0", 'update-index', '--add', '-z', '--stdin');
                if (!$add['ok']) {
                    return self::failed('git update-index failed: ' . self::why($add), $add['timedOut']);
                }
            }
            $tree = $staged->run('write-tree');
            if (!$tree['ok']) {
                return self::failed('git write-tree failed: ' . self::why($tree), $tree['timedOut']);
            }

            return trim($tree['stdout']);
        } finally {
            @unlink($scratch);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function pin(
        GitRunner $git,
        string $kind,
        string $layout,
        string $sha,
        ?string $base,
        string $ref,
        string $gitDir,
        string $workTree,
        int $untracked,
        int $skipped,
    ): array {
        $update = $git->run('update-ref', '-m', 'candy-code checkpoint', $ref, $sha);
        if (!$update['ok']) {
            return self::failed('git update-ref failed: ' . self::why($update), $update['timedOut']);
        }

        return [
            'status' => self::STATUS_CAPTURED,
            'kind' => $kind,
            'layout' => $layout,
            'sha' => $sha,
            'base' => $base,
            'ref' => $ref,
            'gitDir' => $gitDir,
            'workTree' => $workTree,
            'untracked' => $untracked,
            'skipped' => $skipped,
        ];
    }

    /**
     * The runner, target tree, current tree and scope a restore or diff works
     * from, or the reason it cannot.
     *
     * @param array<string, mixed> $workspace
     * @return array{0: GitRunner, 1: string, 2: string, 3: string}|string
     */
    private function prepare(array $workspace, bool $guardHead = true): array|string
    {
        $refusal = $this->refusalOf($workspace);
        if ($refusal !== null) {
            return $refusal;
        }
        $workTree = (string) $workspace['workTree'];
        $gitDir = (string) $workspace['gitDir'];
        $refusal = self::refusalFor($workTree);
        if ($refusal !== null) {
            return $refusal;
        }
        if (!is_dir($gitDir)) {
            return 'the repository that held this snapshot is gone: ' . $gitDir;
        }
        $located = $this->locate();
        $scope = \is_array($located) && $workspace['kind'] === 'repo' ? $located[1] : '';

        $git = GitRunner::new($workTree)
            ->withGitDir($gitDir, $workTree)
            ->withDeadline(microtime(true) + self::RESTORE_BUDGET_SECONDS);
        $sha = (string) $workspace['sha'];
        if (self::revParse($git, $sha . '^{commit}') === null) {
            return 'the snapshot commit ' . $sha . ' is no longer in the repository';
        }

        if ($guardHead && $workspace['kind'] === 'repo') {
            $head = self::revParse($git, 'HEAD^{commit}');
            $base = \is_string($workspace['base'] ?? null) ? $workspace['base'] : null;
            if ($head !== $base) {
                return 'HEAD has moved since this checkpoint (' . ($base ?? 'unborn') . ' → ' . ($head ?? 'unborn')
                    . '); restoring would undo those commits. Move the branch back first, or restore the chat only';
            }
        }

        $target = $this->targetTree($git, $workspace);
        if ($target === null) {
            return 'could not read the snapshot tree';
        }
        $current = $this->currentTree($git, $workspace);
        if (\is_array($current)) {
            return (string) $current['reason'];
        }

        return [$git, $target, $current, $scope];
    }

    /**
     * The full tree checkpoint $workspace recorded: tracked state plus the
     * untracked files, as one tree.
     *
     * @param array<string, mixed> $workspace
     */
    private function targetTree(GitRunner $git, array $workspace): ?string
    {
        $sha = (string) $workspace['sha'];
        $tree = self::revParse($git, $sha . '^{tree}');
        if ($tree === null || $workspace['layout'] !== 'stash') {
            return $tree;
        }

        $untracked = self::revParse($git, $sha . '^3');
        if ($untracked === null) {
            return $tree;
        }

        $listing = $git->run('ls-tree', '-r', '-z', '--full-tree', $untracked);
        if (!$listing['ok']) {
            return null;
        }
        $scratch = self::scratchIndex();
        if ($scratch === null) {
            return null;
        }
        try {
            $staged = $git->withIndexFile($scratch);
            if (!$staged->run('read-tree', $tree)['ok']) {
                return null;
            }
            $info = $listing['stdout'];
            if ($info !== '' && !str_ends_with($info, "\0")) {
                $info .= "\0";
            }
            if ($info !== '' && !$staged->runWithInput($info, 'update-index', '-z', '--index-info')['ok']) {
                return null;
            }
            $written = $staged->run('write-tree');

            return $written['ok'] ? trim($written['stdout']) : null;
        } finally {
            @unlink($scratch);
        }
    }

    /**
     * The tree the workspace would snapshot to now, under the same limits,
     * without pinning anything or touching the real index.
     *
     * @param array<string, mixed> $workspace
     * @return string|array<string, mixed>
     */
    private function currentTree(GitRunner $git, array $workspace): string|array
    {
        $untracked = $this->untrackedPaths($git);
        if (\is_array($untracked) === false) {
            return self::failed($untracked === 'timeout' ? 'listing untracked files timed out' : $untracked, $untracked === 'timeout');
        }

        return $this->treeOf($git, (string) $workspace['gitDir'] . '/index', $untracked[0], true);
    }

    /**
     * `[status, path]` pairs of `git diff-tree --name-status <from> <to>`
     * under $scope, or null when git failed. A submodule that points elsewhere
     * is one of them unless $submodules is false.
     *
     * @return list<array{0: string, 1: string}>|null
     */
    public static function diffTrees(GitRunner $git, string $from, string $to, string $scope = '', bool $submodules = true): ?array
    {
        $options = $submodules ? [] : ['--ignore-submodules=all'];
        $diff = $git->run('diff-tree', '-r', '-z', '--no-renames', '--name-status', ...$options, ...[$from, $to], ...self::pathspec($scope));
        if (!$diff['ok']) {
            return null;
        }
        $fields = explode("\0", $diff['stdout']);
        $changes = [];
        for ($i = 0; $i + 1 < \count($fields); $i += 2) {
            if ($fields[$i] === '') {
                break;
            }
            $changes[] = [$fields[$i][0], $fields[$i + 1]];
        }

        return $changes;
    }

    /**
     * The arguments that keep a git command to $scope, a directory of the work
     * tree ending in `/`; none for all of it. Literal, since a project's name
     * may hold what a pathspec reads as a pattern.
     *
     * @return list<string>
     */
    public static function pathspec(string $scope): array
    {
        return $scope === '' ? [] : ['--', ':(top,literal)' . $scope];
    }

    /**
     * @param list<string> $parents
     * @return string|array<string, mixed>
     */
    private static function commitTree(GitRunner $git, string $tree, array $parents, string $message): string|array
    {
        $args = ['commit-tree', $tree];
        foreach ($parents as $parent) {
            $args[] = '-p';
            $args[] = $parent;
        }
        $args[] = '-m';
        $args[] = $message;
        $commit = $git->run(...$args);
        if (!$commit['ok']) {
            return self::failed('git commit-tree failed: ' . self::why($commit), $commit['timedOut']);
        }

        return trim($commit['stdout']);
    }

    private static function revParse(GitRunner $git, string $spec): ?string
    {
        $parsed = $git->run('rev-parse', '-q', '--verify', $spec);
        $sha = trim($parsed['stdout']);

        return $parsed['ok'] && preg_match('/^[0-9a-f]{40,64}$/', $sha) === 1 ? $sha : null;
    }

    private static function removeFile(string $directory, string $path): bool
    {
        $full = rtrim($directory, '/') . '/' . $path;
        if (!is_link($full) && !is_file($full)) {
            return false;
        }
        if (!@unlink($full)) {
            return false;
        }
        // Prune the directories the deletion emptied, never $directory:
        // one rmdir per directory segment of the (already validated) path.
        $dir = \dirname($full);
        for ($depth = substr_count($path, '/'); $depth > 0; $depth--, $dir = \dirname($dir)) {
            if (!@rmdir($dir)) {
                break;
            }
        }

        return true;
    }

    private static function safeRelativePath(string $path): bool
    {
        if ($path === '' || $path[0] === '/' || str_contains($path, "\0")) {
            return false;
        }
        foreach (explode('/', rtrim($path, '/')) as $segment) {
            if ($segment === '..' || $segment === '.git') {
                return false;
            }
        }

        return true;
    }

    private static function scratchIndex(): ?string
    {
        $file = @tempnam(sys_get_temp_dir(), 'sc-idx-');
        if ($file === false) {
            return null;
        }
        // git wants to create the index itself; an empty file is a corrupt one.
        @unlink($file);

        return $file;
    }

    private static function excludesFile(): ?string
    {
        $file = @tempnam(sys_get_temp_dir(), 'sc-exc-');
        if ($file === false) {
            return null;
        }
        if (@file_put_contents($file, implode("\n", self::EXCLUDED_PATTERNS) . "\n") === false) {
            @unlink($file);

            return null;
        }

        return $file;
    }

    private function deadlineOf(GitRunner $git): float
    {
        // The probe runner carries the capture's deadline; the repository
        // runners built after it keep that one rather than restarting it.
        return $git->deadline() ?? microtime(true) + $this->captureBudget;
    }

    /**
     * @param array<string, mixed> $result
     */
    private static function why(array $result): string
    {
        if (($result['timedOut'] ?? false) === true) {
            return 'timed out';
        }
        $stderr = trim((string) ($result['stderr'] ?? ''));

        return $stderr !== '' ? $stderr : 'exit ' . (int) ($result['exitCode'] ?? 1);
    }

    /**
     * @return array<string, mixed>
     */
    private static function refused(string $reason): array
    {
        return ['status' => self::STATUS_REFUSED, 'reason' => $reason];
    }

    /**
     * @return array<string, mixed>
     */
    private static function failed(string $reason, bool $timedOut): array
    {
        return ['status' => self::STATUS_FAILED, 'reason' => $reason, 'timedOut' => $timedOut];
    }

    /**
     * @return array{status: string, written: int, deleted: int, reason: string}
     */
    private static function restoreFailure(string $reason): array
    {
        return self::nothingRestored(self::STATUS_FAILED, $reason);
    }

    /**
     * @return array{status: string, written: int, deleted: int, reason: string}
     */
    private static function nothingRestored(string $status, string $reason): array
    {
        return ['status' => $status, 'written' => 0, 'deleted' => 0, 'reason' => $reason];
    }
}
