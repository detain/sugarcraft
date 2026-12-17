<?php

declare(strict_types=1);

namespace SugarCraft\Git;

use React\Promise\PromiseInterface;
use SugarCraft\Diff\Diff;
use SugarCraft\Diff\DiffOptions;
use SugarCraft\Diff\Writer\UnifiedFormat;
use SugarCraft\Git\Lang;

use function React\Promise\resolve;

/**
 * Thin wrapper around `git` invocations. Everything that mutates a
 * repo shells out — no libgit2 binding, no in-PHP plumbing-command
 * reimplementation. The wrapper is split out so tests can swap in a
 * fixture-backed `Git` (or its parent interface, {@see GitDriver})
 * without touching the runtime.
 *
 * Mirrors jesseduffield/lazygit pkg/commands — the shell-out wrapper and porcelain parsing. */
final class Git implements GitDriver
{
    /** Wall-clock ceiling (seconds) for a single git invocation before it is killed. */
    public const DEFAULT_TIMEOUT = 30.0;

    /**
     * Wall-clock ceiling (seconds) for MUTATING invocations (candy-git-121).
     * The 30s read budget is too tight for a huge checkout or add -A, and a
     * mutator killed mid-flight can leave the repository mid-operation -
     * stale .git/index.lock, half-applied checkout - so the mutator timeout
     * message points at that repair instead of just reporting lateness.
     */
    public const MUTATE_TIMEOUT = 120.0;

    /**
     * Verbs that rewrite repository state (candy-git-121): they get the
     * mutate budget and the repair-aware timeout notice. Classification is
     * by verb; anything feeding a patch through runPatch() is a mutator
     * regardless of verb position.
     */
    public const MUTATING_VERBS = [
        'add',
        'amend',
        'checkout',
        'cherry-pick',
        'commit',
        'fetch',
        'merge',
        'pull',
        'push',
        'rebase',
        'restore',
        'revert',
        'reset',
        'stash',
        'worktree',
    ];

    /**
     * Environment switch for strict filter mode: a truthy value (1, true, yes)
     * makes every filter-capable command REFUSE to run when the repository
     * defines any `filter.<name>.clean|smudge|process` driver, instead of
     * executing-and-announcing it. Read at construction; the constructor
     * argument overrides it per instance.
     */
    public const STRICT_FILTERS_ENV = 'CANDY_GIT_STRICT_FILTERS';

    /**
     * One-shot stderr notice when filter drivers are detected (announce mode).
     * English by design, like Process::CAPTURE_NOTICE — it is a trust-boundary
     * warning about THIS library's behavior, not UI chrome; the strict-mode
     * refusal (lang key git.unsafe_filter_driver) IS localized.
     */
    public const FILTER_NOTICE_FORMAT = "candy-git: notice: this repository defines git filter drivers (%s) that execute whenever files move between the worktree and the index. candy-git runs them, because tools like git-lfs depend on their filters working; see the \"Trust boundary\" section of candy-git's README.md, or set %s to 1, true, or yes to refuse such commands instead.\n";

    /** Hard mode: refuse (typed) instead of announce (sticky) filter-capable commands. */
    public readonly bool $strictFilters;

    /** @var string lane-set key of the last emitted notice ('' = never) — re-announces when the set changes */
    private string $filterNoticeKey = '';

    public function __construct(
        public readonly string $cwd,
        public readonly float $timeout = self::DEFAULT_TIMEOUT,
        public readonly float $mutateTimeout = self::MUTATE_TIMEOUT,
        ?bool $strictFilters = null,
    ) {
        $this->strictFilters = $strictFilters ?? self::strictFiltersFromEnv();
    }

    /**
     * Immutable derive: the same instance in strict (or relaxed) filter mode.
     *
     * @internal Test seam (GitHardeningTest, FilterNoticeChild), not a supported
     * application API: the production toggle is the environment read at construction.
     */
    public function withStrictFilters(bool $strict = true): self
    {
        return new self($this->cwd, $this->timeout, $this->mutateTimeout, $strict);
    }

    /**
     * The git verb of an argv: the first non-flag argument (candy-git-091 -
     * global flags like --no-optional-locks may now precede it). '' when the
     * invocation carries no verb at all.
     */
    public static function verbOf(array $args): string
    {
        foreach ($args as $arg) {
            if (!str_starts_with($arg, '-')) {
                return $arg;
            }
        }

        return '';
    }

    public static function isMutatingVerb(string $verb): bool
    {
        return in_array($verb, self::MUTATING_VERBS, true);
    }

    /** Wall-clock budget for this argv (candy-git-121): reads vs mutators. */
    public function budgetFor(array $args): float
    {
        return self::isMutatingVerb(self::verbOf($args)) ? $this->mutateTimeout : $this->timeout;
    }

    /** Timeout copy for a lane (candy-git-121): the mutator warns about repair. */
    public static function timeoutMessage(bool $mutator, float $budget): string
    {
        return $mutator
            ? Lang::t('git.timeout_mutator', ['seconds' => (string) $budget])
            : Lang::t('git.timeout', ['seconds' => (string) $budget]);
    }

    private static function strictFiltersFromEnv(): bool
    {
        $raw = getenv(self::STRICT_FILTERS_ENV);
        if (!is_string($raw)) {
            return false;
        }

        return in_array(strtolower($raw), ['1', 'true', 'yes'], true);
    }

    public function status(): array
    {
        return self::statusRowsFrom($this->run(self::statusArgs()));
    }

    /**
     * Read-lane argv shared by the synchronous and the async status lane
     * (P4-6a lifted the argv/parse pair out of status() so the async refresh
     * rides the exact same grammar).
     *
     * @return list<string>
     */
    private static function statusArgs(): array
    {
        // candy-git-091: plain `git status` takes the index lock to refresh
        // the stat cache, racing the user's own git operations. The read lane
        // opts out; --no-optional-locks only affects OPTIONAL locks, so
        // operations that genuinely need the lock still wait for it.
        return ['--no-optional-locks', 'status', '--porcelain=v1', '-b'];
    }

    /**
     * Porcelain v1 parse, shared by both lanes so their rows stay byte-identical
     * (P4-6a split).
     *
     * @param list<string>                 $out
     * @return list<array<string, string>>
     */
    private static function statusRowsFrom(array $out): array
    {
        $rows = [];
        foreach ($out as $line) {
            if ($line === '') continue;
            if (str_starts_with($line, '##') === true) {
                $rows[] = ['branch_summary' => trim(substr($line, 2))];
                continue;
            }
            $index = $line[0] ?? ' ';
            $work  = $line[1] ?? ' ';
            $field = substr($line, 3);
            $row = [
                'index_status' => $index,
                'work_status'  => $work,
                'path'         => self::unquotePath($field),
            ];
            // Porcelain v1 renders renamed/copied entries (R/C in either
            // status column) as "ORIG_PATH -> PATH". Splitting on the arrow
            // keeps PATH as the working path — a bare substr($line, 3) leaves
            // the whole "old -> new" string as the path and corrupts every
            // downstream stage/discard/diff on the file. The split is
            // quote-aware and both halves are C-unescaped so unicode and
            // quote-bearing names survive the round-trip.
            if ($index === 'R' || $index === 'C' || $work === 'R' || $work === 'C') {
                $parts = self::splitRename($field);
                if ($parts !== null) {
                    $row['orig_path'] = self::unquotePath($parts[0]);
                    $row['path']      = self::unquotePath($parts[1]);
                }
            }
            $rows[] = $row;
        }
        return $rows;
    }

    /**
     * Probe whether $cwd sits inside a git working tree, including a LINKED
     * worktree where `.git` is a FILE (a `gitdir:` pointer), not a directory.
     * `is_dir("$cwd/.git")` wrongly rejects linked worktrees; asking git to
     * resolve `--absolute-git-dir` succeeds in both layouts, so a zero exit
     * with a non-empty git dir is the authoritative "yes, this is a repo".
     */
    public static function isRepository(string $cwd): bool
    {
        if ($cwd === '' || !is_dir($cwd)) {
            return false;
        }
        $r = Process::run(
            array_merge(self::gitBase($cwd), ['rev-parse', '--absolute-git-dir']),
            null,
            self::DEFAULT_TIMEOUT,
        );
        return $r['exit'] === 0 && trim($r['stdout']) !== '';
    }

    /**
     * Bare repos answer `rev-parse --is-bare-repository` with `true`. They
     * have no work tree, so every status-pane verb (stage, discard, stash)
     * is meaningless here — the launcher refuses one instead of booting a
     * TUI whose whole first pane would error.
     */
    public static function isBareRepository(string $cwd): bool
    {
        $r = Process::run(
            array_merge(self::gitBase($cwd), ['rev-parse', '--is-bare-repository']),
            null,
            self::DEFAULT_TIMEOUT,
        );

        return $r['exit'] === 0 && trim($r['stdout']) === 'true';
    }

    public function branches(): array
    {
        return self::branchesRowsFrom($this->run(self::branchesArgs()));
    }

    /**
     * Read-lane argv shared by the synchronous and the async branches lane
     * (P4-6a lifted the argv/parse pair out of branches()).
     *
     * @return list<string>
     */
    private static function branchesArgs(): array
    {
        // Git's for-each-ref format language does NOT expand C-style escapes —
        // a single-quoted '\t' here reached the child as literal backslash-t
        // bytes (git log's pretty-format %x09 style is a different grammar),
        // so the name/sha split below never fired. The tab must be a real
        // byte in the argument: double-quoted PHP supplies it (candy-git-001).
        //
        // The full %(refname) is parsed rather than %(refname:short) because a
        // local `feature/x` and a remote `origin/feature/x` both shorten to
        // ambiguous shapes, while the refs/heads vs refs/remotes prefix is a
        // total discriminator. %(upstream:track) carries the divergence the
        // header already shows (`[ahead 2, behind 1]`, `[gone]`, …) and is
        // parsed into counts so the renderer never ships English words in a
        // badge. Remotes sort after locals by refname, giving the pane its
        // section grouping for free (candy-git-037).
        return [
            'for-each-ref', "--format=%(HEAD) %(refname)\t%(objectname:short)\t%(upstream:track)",
            'refs/heads', 'refs/remotes',
        ];
    }

    /**
     * for-each-ref parse, shared by both lanes so their rows stay byte-identical
     * (P4-6a split).
     *
     * @param list<string>                             $out
     * @return list<array<string, string|int|bool|null>>
     */
    private static function branchesRowsFrom(array $out): array
    {
        $rows = [];
        foreach ($out as $line) {
            if ($line === '') continue;
            $head    = str_starts_with($line, '*');
            $payload = ltrim(substr($line, 2));
            [$refname, $sha, $track] = array_pad(explode("\t", $payload, 3), 3, '');
            if (str_starts_with($refname, 'refs/heads/')) {
                $name   = substr($refname, strlen('refs/heads/'));
                $remote = false;
            } elseif (str_starts_with($refname, 'refs/remotes/')) {
                $name   = substr($refname, strlen('refs/remotes/'));
                $remote = true;
            } else {
                continue;
            }
            $ahead  = preg_match('/\bahead (\d+)/', $track, $m) === 1 ? (int) $m[1] : null;
            $behind = preg_match('/\bbehind (\d+)/', $track, $m) === 1 ? (int) $m[1] : null;
            $rows[] = [
                'name'   => $name,
                'sha'    => $sha,
                'current'=> $head,
                'remote' => $remote,
                'ahead'  => $remote ? null : $ahead,
                'behind' => $remote ? null : $behind,
                'gone'   => !$remote && str_contains($track, 'gone'),
            ];
        }
        return $rows;
    }

    public function log(int $limit = 25): array
    {
        if (!$this->hasAnyCommits()) {
            return [];
        }

        return self::logRowsFrom($this->run(self::logArgs($limit)));
    }

    /**
     * Read-lane argv shared by the synchronous and the async history lane
     * (P4-6a lifted the argv/parse pair out of log()).
     *
     * @return list<string>
     */
    private static function logArgs(int $limit): array
    {
        // Subject is free-form text and may itself contain tabs, so it must
        // be the LAST %x09 field: explode's limit-4 then leaves a tab-bearing
        // subject whole in $subject instead of leaking its tail into author
        // (candy-git-017/026).
        return [
            'log', '--pretty=format:%h%x09%an%x09%ar%x09%s', "-n{$limit}",
        ];
    }

    /**
     * %x09 row parse, shared by both lanes so their rows stay byte-identical
     * (P4-6a split).
     *
     * @param list<string>              $out
     * @return list<array<string, string>>
     */
    private static function logRowsFrom(array $out): array
    {
        $rows = [];
        foreach ($out as $line) {
            if ($line === '') continue;
            [$sha, $author, $ago, $subject] = array_pad(explode("\t", $line, 4), 4, '');
            $rows[] = compact('sha', 'subject', 'author', 'ago');
        }
        return $rows;
    }

    /**
     * An unborn-HEAD repo answers `git log` with exit 128 and a fatal — for
     * the history pane that is an empty history, not a failure. The probe
     * rides the same trust funnel as every other child; its exit code is
     * locale-stable (unlike matching the fatal text), so the two states stay
     * distinguishable without swallowing genuine errors (candy-git-026).
     */
    private function hasAnyCommits(): bool
    {
        $r = Process::run(
            array_merge(self::gitBase($this->cwd), ['rev-parse', '--verify', '--quiet', 'HEAD']),
            null,
            $this->timeout,
        );

        return $r['exit'] === 0;
    }

    /**
     * The async twin of hasAnyCommits() — same probe, same timeout, waiting on
     * the event loop instead of this call stack (P4-6a, refresh on ASYNC-FW).
     */
    private function hasAnyCommitsPromise(): PromiseInterface
    {
        return Process::launchRead(
            array_merge(self::gitBase($this->cwd), ['rev-parse', '--verify', '--quiet', 'HEAD']),
            $this->timeout,
        )->then(static fn (array $r): bool => $r['exit'] === 0);
    }

    /**
     * Async refresh read lanes (P4-6a). Each mirrors its synchronous twin's
     * argv, budget, and parse EXACTLY — only the waiting moves to the loop.
     * The GitDriver interface stays untouched on purpose: these form a
     * candy-git-internal seam the App takes when its driver is a real Git;
     * test doubles keep answering the synchronous contract unchanged.
     */
    public function statusPromise(): PromiseInterface
    {
        return $this->runAsync(self::statusArgs())
            ->then(static fn (array $out): array => self::statusRowsFrom($out));
    }

    public function branchesPromise(): PromiseInterface
    {
        return $this->runAsync(self::branchesArgs())
            ->then(static fn (array $out): array => self::branchesRowsFrom($out));
    }

    public function logPromise(int $limit = 25): PromiseInterface
    {
        return $this->hasAnyCommitsPromise()->then(
            fn (bool $any): PromiseInterface => $any === false
                ? resolve([])
                : $this->runAsync(self::logArgs($limit))->then(
                    static fn (array $out): array => self::logRowsFrom($out),
                ),
        );
    }

    /**
     * Asynchronous form of the run() funnel (P4-6a): same per-verb budget, same
     * disarms, same timeout/interrupt refusals, same git.error contract — the
     * child simply rides Process::launchRead instead of the blocking drain.
     * Every refusal is a RuntimeException, so App's single rejection arm covers
     * both lanes with one message shape.
     *
     * @param list<string> $args
     */
    private function runAsync(array $args): PromiseInterface
    {
        $budget   = $this->budgetFor($args);
        $mutating = self::isMutatingVerb(self::verbOf($args));

        return Process::launchRead($this->argvWithDisarms($args), $budget)
            ->then(function (array $r) use ($budget, $mutating): array {
                $this->assertNotTimedOut($r, $budget, $mutating);
                if ($r['exit'] !== 0) {
                    throw new \RuntimeException(Lang::t('git.error', ['stderr' => self::errorDetail($r)]));
                }

                return explode("\n", rtrim($r['stdout'], "\n"));
            });
    }

    /**
     * Fully-qualified upstream ref of HEAD's branch (`origin/main`), or ''
     * when none is configured. Exit-code probe like {@see self::hasAnyCommits()}
     * — `@{upstream}` exits 128 on "no upstream", an EXPECTED state for a
     * fresh branch, and run() would launder it into an error row.
     */
    private function currentUpstream(): string
    {
        $r = Process::run(
            array_merge(self::gitBase($this->cwd), ['rev-parse', '--abbrev-ref', '--symbolic-full-name', '@{upstream}']),
            null,
            $this->timeout,
        );

        return $r['exit'] === 0 ? trim($r['stdout']) : '';
    }

    /**
     * Short name of the checked-out branch ('main'), or '' on detached HEAD
     * — `symbolic-ref` exits 1 there. The second push-leg probe; exit codes
     * again, never run() (candy-git-005 first-push needs the name).
     */
    private function currentBranch(): string
    {
        $r = Process::run(
            array_merge(self::gitBase($this->cwd), ['symbolic-ref', '--short', 'HEAD']),
            null,
            $this->timeout,
        );

        return $r['exit'] === 0 ? trim($r['stdout']) : '';
    }

    /**
     * Does committing here go through GPG (and therefore gpg-agent's
     * pinentry)? True when `commit.gpgsign` resolves true and `gpg.format`
     * is not ssh: SSH-format signing rides the ssh-agent socket the user
     * already unlocked, while classic GPG prompts on /dev/tty - an input
     * channel candy-git's stdin isolation cannot fence (candy-git-054).
     * Exit-code probes, never run(): "key not set" is the common case.
     */
    public function commitGpgSigns(): bool
    {
        if ($this->configProbe(['--bool', '--get', 'commit.gpgsign']) !== 'true') {
            return false;
        }

        return $this->configProbe(['--get', 'gpg.format']) !== 'ssh';
    }

    /**
     * Effective value of one git config key, or null when it is unset or
     * unreadable - read-only, so the repo-controlled executable surfaces
     * (diff.external, fsmonitor) are never reached from here.
     */
    private function configProbe(array $args): ?string
    {
        $r = Process::run(
            array_merge(self::gitBase($this->cwd), ['config', ...$args]),
            null,
            $this->timeout,
        );

        return $r['exit'] === 0 ? trim($r['stdout']) : null;
    }

    public function stage(string $path): void
    {
        $this->run(['add', '--', $path]);
    }

    public function unstage(string $path): void
    {
        $this->run(['restore', '--staged', '--', $path]);
    }

    public function checkout(string $branch): void
    {
        $this->guardRevision($branch);
        // NO `--` separator: everything after it is parsed as a PATHSPEC, and a
        // branch name is never a path — `checkout -- main` fails "pathspec
        // 'main' did not match" so branch switching (Space on the branches
        // pane) could never succeed. guardRevision already refuses leading-dash
        // and reflog/blob-grammar refs.
        $this->run(['checkout', $branch]);
    }

    /**
     * DWIM checkout of a remote-tracking branch: `--track origin/feature`
     * creates (or re-attaches) the local `feature` with `origin/feature` as
     * its upstream, instead of the detached HEAD a plain checkout of a remote
     * ref would give (candy-git-037).
     */
    public function checkoutRemote(string $remoteBranch): void
    {
        $this->guardRevision($remoteBranch);
        $this->run(['checkout', '--track', $remoteBranch]);
    }

    public function commit(string $message): void
    {
        $this->run(['commit', '-m', $message]);
    }

    public function stageAll(): void
    {
        $this->run(['add', '-A']);
    }

    /**
     * Paths git still reports as unmerged whose FILE BYTES carry conflict
     * markers. `git add -A` is marker-blind (it stages whatever is on disk,
     * candy-git-090) - so staging-all during a conflicted merge can commit
     * the literal <<<<<<< machinery as resolved content. The App arms a
     * named confirm for exactly this list.
     *
     * The scan is a bounded heuristic: only unmerged paths are opened, and
     * each only its first 256 KiB (markers sit at conflict hunks, and a
     * warning class must never read the heap). Match shape is git's own:
     * seven '<' at line start, then a space/tab label or end of line.
     *
     * @return list<string> repo-relative paths carrying markers, in status order
     */
    public function conflictedPathsCarryingMarkers(): array
    {
        $hits = [];
        foreach ($this->status() as $row) {
            if (!isset($row['path'])) {
                continue;
            }
            // git's OWN porcelain-v1 unmerged table (DD AU UD UA DU AA UU) -
            // a U-letter-only test would miss both-added conflicts, which are
            // exactly the shape that carries markers.
            $xy = ($row['index_status'] ?? '') . ($row['work_status'] ?? '');
            if (!in_array($xy, ['DD', 'AU', 'UD', 'UA', 'DU', 'AA', 'UU'], true)) {
                continue;
            }
            $file = $this->cwd . '/' . $row['path'];
            if (!is_file($file)) {
                // Deleted-in-one-side shapes: nothing on disk to carry markers.
                continue;
            }
            $handle = @fopen($file, 'rb');
            if ($handle === false) {
                continue;
            }
            try {
                $chunk = fread($handle, 262144);
            } finally {
                fclose($handle);
            }
            if (is_string($chunk) && preg_match('/^<{7}(?:[ \t]|$)/m', $chunk) === 1) {
                $hits[] = (string) $row['path'];
            }
        }

        return $hits;
    }

    /**
     * Does this repository ship live hooks that git will run for us?
     * `.git/hooks` is not cloned, but a supplied or dev-image repo can
     * carry executable hooks, and every other repo-controlled execution
     * channel candy-git either disarms or announces (candy-git-144) -
     * hooks ride the all-verbs posture, so they get the same honesty:
     * probe here, announce in-app, document in the trust boundary.
     * Linked worktrees share the MAIN git dir, which is where the live
     * hooks actually sit.
     */
    public function localHooksPresent(): bool
    {
        $dir = trim((string) ($this->run(['rev-parse', '--absolute-git-dir'])[0] ?? ''));
        if ($dir === '') {
            return false;
        }
        $hooks = $dir . '/hooks';
        if (!is_dir($hooks)) {
            return false;
        }
        foreach ((array) glob($hooks . '/*') as $file) {
            if (!is_string($file) || !is_file($file) || str_ends_with($file, '.sample')) {
                continue;
            }
            // Git-for-Windows has no usable NTFS mode bit (core.filemode is
            // meaningless there): it treats every non-.sample hook file as
            // executable and RUNS it on the next committing verb. PHP's
            // is_executable answers false exactly where git answers live, so
            // on Windows existence IS liveness - mirror git's verdict, not the
            // filesystem's impression, or the candy-git-144 warning misses the
            // very hooks it exists to surface. [ci-wave-3 L4, 2026-11-16]
            if (!Platform::new()->isWindows() && !is_executable($file)) {
                continue;
            }

            return true;
        }

        return false;
    }

    public function unstageAll(): void
    {
        $this->run(['reset', '--']);
    }

    public function unstagePatch(string $path, string $hunk): void
    {
        $this->runPatch($path, $hunk, ['apply', '--cached', '--reverse', '-']);
    }

    /**
     * Unified diff lines for one file.
     *
     * `--no-ext-diff` is deliberate: `diff.external` is ANOTHER repo config
     * key naming an executable (and difftool classes reach the same door via
     * config) — the same clone-time code-execution surface as core.fsmonitor.
     * The viewer only ever wants git's own unified text, so externals are
     * switched off per invocation instead of inherited from the repo.
     *
     * `$cached` shows the STAGED side (`git diff --cached`): a file whose
     * worktree copy matches the index has an empty plain diff, and the
     * staged change would otherwise be invisible.
     *
     * @return list<string>
     */
    public function diff(string $path, bool $cached = false): array
    {
        $args = ['--no-optional-locks', 'diff', '--no-color', '--no-ext-diff']; // candy-git-091: same lock race as status(); verbOf() indexing keeps the filter- guard firing
        if ($cached) {
            $args[] = '--cached';
        }
        return $this->run([...$args, '--', $path]);
    }

    public function discard(string $path): void
    {
        $this->run(['restore', '--worktree', '--', $path]);
    }

    /**
     * The diff of an untracked path: every line as an addition. Plain
     * `git diff` emits nothing for `??` rows, so the routine "what is
     * this new file" action opened an empty box (candy-git-035). The
     * shape is git's own new-file patch (byte-verified against
     * `git diff --no-index -- /dev/null <path>`), built from a file
     * read - not a spawn - so hosts without /dev/null are unaffected
     * and the spawn census does not move.
     *
     * @return list<string>
     */
    public function untrackedDiff(string $path): array
    {
        $file  = $this->insideWorktree($path);
        // Fresh stat every call: the TUI is one long-lived process, and a
        // chmod from another terminal must not read stale (candy-git-035).
        clearstatcache(true, $file);
        $content = is_file($file) ? file_get_contents($file) : false;
        if ($content === false) {
            throw new \RuntimeException(Lang::t('git.untracked_missing', ['path' => $path]));
        }

        $mode = (fileperms($file) & 0o111) !== 0 ? '100755' : '100644';
        // The creation envelope is git's own vocabulary with no emitter in
        // the writer library; the patch body below rides it.
        $out = [
            'diff --git a/' . $path . ' b/' . $path,
            'new file mode ' . $mode,
        ];

        if (str_contains($content, "\0")) {
            // Same sentence git prints for a new binary file; no
            // hunk means the viewer offers nothing to stage.
            $out[] = 'Binary files /dev/null and b/' . $path . ' differ';

            return $out;
        }

        if ($content === '') {
            // empty file: git lists the creation, no @@ block; the writer
            // emits its /dev/null labels only when there is a change.
            return [...$out, '--- /dev/null', '+++ b/' . $path];
        }

        // Fold P3-4c-git L4: the label rows, the counted hunk header (GNU
        // elides a count of one) and the unterminated-EOF annotation all
        // come from sugar-diff's writer — two latent divergences from real
        // git (the printed `,1` and the trimmed carriage returns) were
        // pinned away by the oracle tests; a path carrying control bytes
        // now ships C-quoted so it cannot forge its own +--+/+++ rows.
        $patch = UnifiedFormat::write(
            Diff::compute('', $content, DiffOptions::new()->withNoNewlineAnnotation()->withDevNullOnEmptySide()),
            $path,
            $path,
        );

        return [...$out, ...explode("\n", rtrim($patch, "\n"))];
    }

    /**
     * Delete an untracked file from disk. git has no restore verb for
     * `??` paths (`git restore` answers pathspec-did-not-match), so an
     * armed d on an untracked row is a true unlink - unrecoverable,
     * which is why the UI asks twice (candy-git-035).
     */
    public function deleteUntracked(string $path): void
    {
        $file = $this->insideWorktree($path);
        if (!is_file($file)) {
            throw new \RuntimeException(Lang::t('git.untracked_missing', ['path' => $path]));
        }

        if (!@unlink($file)) {
            throw new \RuntimeException(Lang::t('git.delete_failed', ['path' => $path]));
        }
    }

    public function amend(): void
    {
        $this->run(['commit', '--amend', '--no-edit']);
    }

    /**
     * Rewrite the last commit with a new message in one step — what editing
     * the pre-filled collector submits (candy-git-013: amend was a blind
     * --no-edit keypress because there was no way to author a message here).
     *
     * Mirrors charmbracelet/git commit --amend -m <message>.
     */
    public function amendWith(string $message): void
    {
        $this->run(['commit', '--amend', '-m', $message]);
    }

    /**
     * The raw message of the last commit, body included (%B), used to
     * pre-fill the amend collector. The trailing newline git appends after
     * the body is trimmed; blank lines inside the message are kept whole.
     *
     * Mirrors charmbracelet/git log -1 --pretty=%B.
     *
     * @throws \RuntimeException when HEAD does not exist yet (empty repo) —
     *         the honest localized git.error from run().
     */
    public function lastCommitMessage(): string
    {
        // run() hands back split lines; the message rejoins them exactly —
        // blank lines inside the body are content, not padding.
        return implode("\n", $this->run(['log', '-1', '--pretty=%B']));
    }

    public function stagePatch(string $path, string $hunk): void
    {
        $this->runPatch($path, $hunk, ['apply', '--cached', '--unidiff-zero', '-']);
    }

    public function createBranch(string $name, ?string $from = null): void
    {
        $this->guardRevision($name);
        $args = ['checkout', '-b', $name];
        // candy-git-038: `n` from the log pane branches from the selected
        // commit rather than HEAD. Empty/null start point keeps the old
        // HEAD-shaped argv byte-for-byte.
        if ($from !== null && $from !== '') {
            $this->guardRevision($from);
            $args[] = $from;
        }
        $this->run($args);
    }

    /**
     * Full commit display: headers, message, stat summary and the patch in
     * one stdout slice (`show --stat --format=full --patch`). Feeds the log
     * pane's read-only details overlay (candy-git-015). --no-color keeps the
     * ANSI channel ours alone.
     *
     * @return list<string>
     */
    public function commitDetails(string $ref): array
    {
        $this->guardRevision($ref);

        return $this->run(['show', '--stat', '--format=full', '--patch', '--no-color', $ref]);
    }

    /**
     * Invert a commit onto HEAD as a new commit (`revert --no-edit` — the
     * message is git's own, no editor is ever asked for).
     */
    public function revert(string $ref): void
    {
        $this->guardRevision($ref);
        $this->run(['revert', '--no-edit', $ref]);
    }

    /**
     * Move HEAD to a ref and make the worktree match, discarding uncommitted
     * bytes (`reset --hard`). Destructive by definition — the UI arms it.
     */
    public function resetHard(string $ref): void
    {
        $this->guardRevision($ref);
        $this->run(['reset', '--hard', $ref]);
    }

    public function deleteBranch(string $name): void
    {
        // Same option-injection door as every other ref-taking method: an
        // unguarded leading dash reaches `git branch -d -sneaky` and git
        // parses it as flags.
        $this->guardRevision($name);
        $this->run(['branch', '-d', $name]);
    }

    /**
     * Re-point a branch name at a recorded commit (undo of a deletion).
     *
     * `git branch <name> <sha>` creates the ref without moving HEAD —
     * unlike createBranch's `checkout -b`, restoring a branch must never
     * switch the user's working tree.
     */
    public function restoreBranch(string $name, string $sha): void
    {
        $this->guardRevision($name);
        $this->guardRevision($sha);
        $this->run(['branch', $name, $sha]);
    }

    public function merge(string $branch): void
    {
        $this->guardRevision($branch);
        // --no-edit: a merge that needs a commit message must never open
        // $EDITOR inside the TUI (the editor would inherit our terminal).
        $this->run(['merge', '--no-edit', '--', $branch]);
    }

    /**
     * Abandon a stopped merge: git restores the pre-merge index and worktree.
     * Called from the sequencer menu while sequenceState() reports 'merge';
     * on a clean repo git exits nonzero and the refusal surfaces as an error.
     */
    public function mergeAbort(): void
    {
        $this->run(['merge', '--abort']);
    }

    /**
     * Commit the resolution of a conflicted merge.
     *
     * `git merge --continue` takes no arguments (QA on git 2.43) and opens
     * $EDITOR for the prepared message when run bare — workable only
     * because Process::childEnv() forces GIT_EDITOR=true; the plain merge
     * commit (`git commit --no-edit` with MERGE_HEAD present reuses
     * MERGE_MSG and the second parentage) does not lean on that seam at
     * all. Unresolved paths make git exit nonzero — the error lane gets
     * the verdict instead of a wedged merge.
     */
    public function mergeContinue(): void
    {
        $this->run(['commit', '--no-edit']);
    }

    public function fetch(): void
    {
        // Plain `fetch` with no explicit remote: git resolves the branch's
        // remote or origin, exactly like the CLI. Credentials are never
        // prompted on our tty — Process pins GIT_TERMINAL_PROMPT=0 for every
        // child, so a credentialed remote fails honestly instead of
        // deadlocking on an invisible prompt (see README "Trust boundary").
        $this->run(['fetch']);
    }

    public function pull(): void
    {
        // --no-edit keeps the merge leg non-interactive (same contract as
        // merge() above). Pull is BOTH merge- and filter-capable — it runs
        // git's 3-way merge and writes the worktree — so it rides the
        // merge-driver disarm lane and the filter detect posture through
        // the dispatch tables; argv ordering keeps the `-c` overlays before
        // the verb, where they win over repo config.
        $this->run(['pull', '--no-edit']);
    }

    public function push(): void
    {
        if ($this->currentUpstream() !== '') {
            $this->run(['push']);
            return;
        }
        // First push of an untracked branch: aim at origin and RECORD the
        // tracking ref (lazygit's push-on-untracked convenience), so the
        // next push and the ahead/behind badges resolve. Detached HEAD
        // answers '' — there is no branch to name, and pushing a bare sha
        // to origin/HEAD would be a silent history fork.
        $branch = $this->currentBranch();
        if ($branch === '') {
            throw new \RuntimeException(Lang::t('remote.detached'));
        }
        $this->guardRevision($branch);
        $this->run(['push', '--set-upstream', 'origin', $branch]);
    }

    public function rebaseContinue(): void
    {
        $this->run(['rebase', '--continue']);
    }

    public function rebaseAbort(): void
    {
        $this->run(['rebase', '--abort']);
    }

    public function rebaseSkip(): void
    {
        $this->run(['rebase', '--skip']);
    }

    public function reset(): void
    {
        $this->run(['reset', '--soft', 'HEAD~1']);
    }

    /** @return list<StashEntry> */
    public function stashList(): array
    {
        $out = $this->run(['stash', 'list']);
        return StashManager::fromGitOutput($out);
    }

    public function stashApply(string $stashRef): void
    {
        $this->guardStashRef($stashRef);
        $this->run(['stash', 'apply', $stashRef]);
    }

    public function stashDrop(string $stashRef): void
    {
        $this->guardStashRef($stashRef);
        $this->run(['stash', 'drop', $stashRef]);
    }

    public function stashPush(?string $message, bool $keepIndex = false, bool $includeUntracked = false): void
    {
        // An empty buffer is indistinguishable from "no message" at this
        // boundary; git's own WIP decoration is the honest answer either way.
        $args = ['stash', 'push'];
        if ($message !== null && $message !== '') {
            $args[] = '-m';
            $args[] = $message;
        }
        if ($keepIndex) {
            $args[] = '--keep-index';
        }
        if ($includeUntracked) {
            $args[] = '-u';
        }
        $this->run($args);
    }

    public function stashPop(string $stashRef): void
    {
        // Composed apply-then-drop (candy-git-014): both legs ride the
        // existing guarded verbs, so a conflicted apply throws before the
        // drop and the entry survives for a retry — the same contract git's
        // own pop offers, without a third argv shape in the dispatch tables.
        $this->stashApply($stashRef);
        $this->stashDrop($stashRef);
    }

    /**
     * Resolve a stash ref to its commit sha (candy-git-120). One rev-parse
     * away was all it took to make `drop` recoverable: the entry object in
     * the overlay cannot be trusted for this because git's named-message
     * decoration ('On <branch>: <msg>') carries no sha at all.
     */
    public function stashSha(string $stashRef): string
    {
        $this->guardStashRef($stashRef);

        return trim(implode('', $this->run(['rev-parse', $stashRef])));
    }

    /**
     * The entry's reflog subject ('On <branch>: <msg>' / 'WIP on ...') -
     * the exact text `git stash list` displays (candy-git-120). Capture it
     * BEFORE the drop: a restored entry without it reads 'Created via "git
     * stash store".' and the user's message silently dies.
     */
    public function stashSubject(string $stashRef): string
    {
        $this->guardStashRef($stashRef);

        return trim(implode('', $this->run(['log', '-g', '--format=%gs', '-1', $stashRef])));
    }

    /**
     * Re-insert a dropped stash entry at the TOP of the stash list
     * (candy-git-120). The entry is its own commit - parents intact - so
     * `git stash store` recreates the ref; only the POSITION is lost, and
     * the arm copy says so. The -m carries the captured subject because
     * stash list displays it; without it the entry returns anonymous.
     * The worktree and index are not touched by this lane at all.
     */
    public function stashRestore(string $sha, string $subject = ''): void
    {
        $this->guardRef($sha);
        if ($sha === '' || !ctype_xdigit($sha)) {
            throw new \RuntimeException(Lang::t('git.unsafe_sha'));
        }

        $store = ['stash', 'store'];
        if ($subject !== '') {
            $store[] = '-m';
            $store[] = $subject;
        }
        $store[] = $sha;
        $this->run($store);
    }

    public function cherryPick(string $commit): void
    {
        $this->guardRevision($commit);
        $this->run(['cherry-pick', $commit]);
    }

    public function cherryPickContinue(): void
    {
        $this->run(['cherry-pick', '--continue']);
    }

    public function cherryPickAbort(): void
    {
        $this->run(['cherry-pick', '--abort']);
    }

    /** @return list<WorktreeEntry> */
    public function worktreeList(): array
    {
        $out = $this->run(['worktree', 'list', '--porcelain']);
        return Worktrees::fromGitOutput($out);
    }

    public function worktreeAdd(string $path, string $branch): void
    {
        $resolved = $this->guardWorktreePath($path);
        if ($branch === '') {
            // No name typed: git creates a branch named from the path
            // basename, anchored at HEAD - a real branch, not a detached
            // checkout (CG-24 retired the old 'HEAD' pass-through).
            $this->run(['worktree', 'add', $resolved]);
            return;
        }
        $this->guardRevision($branch);
        $this->run(['worktree', 'add', '-b', $branch, $resolved]);
    }

    public function worktreeRemove(string $path): void
    {
        $this->guardRef($path);
        $this->run(['worktree', 'remove', $path]);
    }

    /**
     * Which sequencer (if any) is stopped mid-flight waiting for attention.
     *
     * Rebase, cherry-pick, and merge conflicts all leave state files in the
     * git directory and all share the same continue/abort need; the [c]/[a]
     * menu must know which operation it is resuming: cherry-pick continuation
     * once had zero callers, and a conflicted cherry-pick wedged with no way
     * forward.
     *
     * @return string 'rebase' | 'cherry' | 'merge' | ''
     */
    public function sequenceState(): string
    {
        $out = $this->run(['rev-parse', '--absolute-git-dir']);
        $gitDir = $out[0] ?? '';
        if ($gitDir === '' || !is_dir($gitDir)) {
            return '';
        }
        if (is_dir($gitDir . '/rebase-merge') || is_dir($gitDir . '/rebase-apply')) {
            return 'rebase';
        }
        if (is_file($gitDir . '/CHERRY_PICK_HEAD')) {
            return 'cherry';
        }
        if (is_file($gitDir . '/MERGE_HEAD')) {
            return 'merge';
        }
        return '';
    }

    /**
     * Reject a ref/branch/path that begins with `-` to prevent option injection.
     *
     * RuntimeException, not InvalidArgumentException: every caller in the App
     * funnels git failures through one `catch (\RuntimeException)` lane, and a
     * guard refusal is exactly such a failure — a sibling that threw another
     * Exception type would crash the TUI instead of showing an error row
     * The type now matches what {@see self::run()} throws.
     *
     * @throws \RuntimeException
     */
    private function guardRef(string $ref): void
    {
        if (str_starts_with($ref, '-')) {
            // The refusal is candy-git's own words, not git's bytes, so it
            // translates before riding the envelope - an English payload in
            // a localized 'git: {stderr}' half-translates every locale
            // (candy-git-071).
            throw new \RuntimeException(Lang::t('git.error', ['stderr' => Lang::t('git.bad_ref', ['ref' => $ref])]));
        }
    }

    /**
     * Reject a revision beyond the plain-ref grammar the UI dispatches.
     *
     * candy-git-006: the leading-dash refusal alone lets `foo:bar` (blob
     * addressing outside the branch namespace) and `@{0}` / `HEAD@{u}`
     * (reflog selectors) reach the destructive verbs — a probe at the
     * pre-fix tip showed `checkout('@{0}')` detaching HEAD onto the current
     * reflog entry. No shell injection exists (argv-array spawn); this
     * closes namespace-scoping sloppiness only, and the refusal rides the
     * existing translated git.bad_ref wording (no lang mint). Callers that
     * legitimately need extended grammar are the stash verbs, gated by
     * {@see self::guardStashRef()} instead; path-taking callers keep the
     * plain {@see self::guardRef()} — a worktree path may lawfully contain
     * a colon. The gate is shape-based, not a character whitelist: other
     * anchors git itself resolves (`HEAD~1`) pass through untouched.
     *
     * @throws \RuntimeException
     */
    private function guardRevision(string $rev): void
    {
        $this->guardRef($rev);
        if (str_contains($rev, ':') || str_contains($rev, '@{')) {
            throw new \RuntimeException(Lang::t('git.error', ['stderr' => Lang::t('git.bad_ref', ['ref' => $rev])]));
        }
    }

    /**
     * The stash verbs' documented narrower allowance: exactly `stash@{N}`.
     *
     * The UI's own vocabulary for a stash entry is the shape
     * StashEntry::stashRef() composes — a blanket `@{` refusal inside
     * guardRevision would break every stash arm — so this gate accepts
     * `stash@{<digits>}` and nothing else. Suffix grammar (`stash@{0}^{}`,
     * `stash@{0}:evil`) and foreign selectors (`HEAD@{u}`) never reach
     * `git stash apply/drop`; the refusal rides the same translated
     * git.bad_ref message (candy-git-006).
     *
     * @throws \RuntimeException
     */
    private function guardStashRef(string $stashRef): void
    {
        if (preg_match('#^stash@\{\d+\}$#', $stashRef) !== 1) {
            throw new \RuntimeException(Lang::t('git.error', ['stderr' => Lang::t('git.bad_ref', ['ref' => $stashRef])]));
        }
    }

    /**
     * Validate + canonicalize a worktree destination path.
     *
     * The worktree path is attacker-influenceable — it is collected keystroke
     * by keystroke in the TUI — so the leading-dash option-injection guard
     * alone is not enough. Reject any `..` traversal segment outright, then
     * anchor a RELATIVE path to the realpath'd repository root so the
     * process CWD cannot silently redirect where a worktree lands. Absolute
     * paths pass through as given (once past the dash and `..` checks): a
     * linked worktree legitimately lives outside the main tree — `git
     * worktree add ../wt` is the normal workflow — so this guard refuses
     * traversal-shaped input, it does NOT jail the destination inside the
     * repository. Returns the path handed to git.
     *
     * @throws \RuntimeException (see {@see self::guardRef()} on the type)
     */
    /**
     * Resolve a porcelain-supplied path INSIDE the worktree for file
     * operations that bypass git (and so get no pathspec guard from
     * git). Stricter than guardWorktreePath, which lets an explicit
     * absolute target through for worktree-add: untracked rows are
     * worktree-relative by definition, and anything pointing outside
     * is refused as unsafe.
     */
    private function insideWorktree(string $path): string
    {
        $this->guardRef($path);
        if (
            $path === ''
            || str_contains($path, "\0")
            || str_starts_with($path, '/')
            || (bool) preg_match('#^[A-Za-z]:[\\\\/]#', $path) // Windows drive-letter root
        ) {
            throw new \RuntimeException(Lang::t('git.unsafe_path', ['path' => $path]));
        }

        foreach (preg_split('#[\\\\/]#', $path) as $segment) {
            if ($segment === '..') {
                throw new \RuntimeException(Lang::t('git.unsafe_path', ['path' => $path]));
            }
        }

        $base = realpath($this->cwd);
        if ($base === false) {
            throw new \RuntimeException(Lang::t('git.unsafe_path', ['path' => $path]));
        }

        return $base . '/' . $path;
    }

    private function guardWorktreePath(string $path): string
    {
        $this->guardRef($path);
        if ($path === '') {
            throw new \RuntimeException(Lang::t('git.unsafe_path', ['path' => $path]));
        }
        foreach (preg_split('#[\\\\/]#', $path) as $segment) {
            if ($segment === '..') {
                throw new \RuntimeException(Lang::t('git.unsafe_path', ['path' => $path]));
            }
        }
        $isAbsolute = str_starts_with($path, '/')
            || (bool) preg_match('#^[A-Za-z]:[\\\\/]#', $path); // Windows drive-letter root
        if ($isAbsolute) {
            return $path;
        }
        $base = realpath($this->cwd);
        if ($base === false) {
            throw new \RuntimeException(Lang::t('git.unsafe_path', ['path' => $path]));
        }
        return $base . '/' . $path;
    }

    /**
     * Assemble the full argv for every `git` shell-out.
     *
     * `-c core.quotepath=off` is repo-wide on purpose: without it git
     * C-style-quotes every path containing non-ASCII bytes
     * (`"caf\303\251.txt"`), the app feeds that escaped literal back into
     * stage/discard/diff as an argument, and every operation on a unicode
     * filename fails. Paths containing `"` or `\`
     * stay quoted regardless — see {@see self::unquotePath()}.
     *
     * `-c core.fsmonitor=false` is a TRUST-BOUNDARY override, ordered on the
     * command line so it wins over any repository config: `core.fsmonitor`
     * names an EXECUTABLE that lives in the cloned repo's `.git/config`, and
     * git invokes it on the very first `status`. Cloning an untrusted repo
     * and opening it here would otherwise be instant arbitrary code execution
     * before the user ever sees a pane. Our `-c` overlays run after config
     * files, so no fsmonitor value the repo controls can take effect.
     *
     * @param list<string> $args
     * @return list<string>
     */
    private function argv(array $args): array
    {
        return array_merge(self::gitBase($this->cwd), $args);
    }

    /**
     * The one and only git-spawn funnel: program name, the trust prelude, and
     * the working-directory selector. EVERY `git` invocation in this class is
     * assembled from here (directly, or via {@see self::argv()}), which is
     * what lets {@see GitSpawnPreludeGuardTest} pin structurally that no
     * spawn path can silently grow an unprefluded sibling.
     *
     * @return list<string>
     */
    private static function gitBase(string $cwd): array
    {
        return ['git', '-c', 'core.quotepath=off', '-c', 'core.fsmonitor=false', '-C', $cwd];
    }

    /**
     * Commands whose machinery can invoke a MERGE DRIVER: `merge.<name>.driver`
     * is a repo-configurable key naming an executable, reached by a matching
     * `.gitattributes` entry (`*.txt merge=evil`) — the same class of
     * clone-time code execution as core.fsmonitor, but fired by the merge
     * machinery rather than by `status`. The verbs listed here are every
     * command this class runs that performs a 3-way merge: `git merge`,
     * `git pull` (fetch+merge in one verb), `git rebase --continue/--skip`,
     * `git cherry-pick` (bare or `--continue`; `--abort` tears state down
     * without merging), and `git stash apply/pop`
     * (stash application merges into the worktree).
     */
    private const MERGE_CAPABLE_DISPATCH = [
        'merge'           => null,   // any argument shape
        'pull'            => null,   // fetch + merge in one verb (candy-git-005)
        'rebase'          => ['--continue', '--skip'],
        'cherry-pick'     => ['__not_abort__'],
        'revert'          => ['__not_abort__'], // 3-way merge of the inverted diff (candy-git-015)
        'stash'           => ['apply', 'pop'],
    ];

    /**
     * Commands whose machinery can invoke a CLEAN or SMUDGE FILTER:
     * `filter.<name>.clean|smudge|process` is a repo-configurable key naming
     * an executable, reached by a matching `.gitattributes` entry
     * (`*.txt filter=lfs`) — the same class of attacker-controlled-repo code
     * execution as the merge drivers above, but fired by the checkin/checkout
     * machinery: stage, commit, branch-switching checkout, pull (its merge
     * leg writes the worktree), reset, restore,
     * stash apply, worktree add (measured on git 2.43; abort/teardown shapes
     * never merge, so they are excluded like in MERGE_CAPABLE_DISPATCH).
     *
     * Unlike merge drivers these channels are NOT disarmed: git-lfs and every
     * other legitimate filter user depends on its drivers WORKING, so a
     * blanket `-c filter.X.clean=false` would be a worse product defect than
     * the disclosed trust gap. The posture here is DETECT + ANNOUNCE (sticky,
     * one-shot notice per instance) and REFUSE only when the caller opts into
     * strict filter mode. See README "Trust boundary".
     *
     * Entries are deliberately head-level where a flag makes the verb inert
     * (e.g. `diff --cached`, `reset --soft`, `restore --staged` measure as
     * non-firing on git 2.43): the conservative over-detection is the safe
     * side — announce mode only adds a notice line, strict mode never
     * executes repo filters at all.
     */
    private const FILTER_CAPABLE_DISPATCH = [
        'add'         => null,
        'checkout'    => null,
        'commit'      => null,
        'diff'        => null,
        'pull'        => null,
        'restore'     => null,
        'reset'       => null,
        'revert'      => null, // rewrites the worktree through merge machinery (candy-git-015)
        'merge'       => null,
        'cherry-pick' => ['__not_abort__'],
        'rebase'      => ['__not_abort__'],
        'stash'       => ['apply', 'pop'],
        'worktree'    => ['add'],
    ];

    /**
     * Assemble argv for run()/runPatch(): the fixed prelude PLUS, for the
     * merge-capable verbs, per-invocation overrides that neutralize every
     * `merge.<name>.driver` git would consult for this repository (see
     * {@see self::mergeDriverDisarms()}). Filter-capable verbs first pass
     * through {@see self::guardFilterChannel()}, which never changes the
     * argv — it only refuses (strict mode) or announces (default mode).
     *
     * @param list<string> $args
     * @return list<string>
     */
    private function argvWithDisarms(array $args): array
    {
        if (self::isFilterCapable($args)) {
            $this->guardFilterChannel();
        }
        if (!self::isMergeCapable($args)) {
            return $this->argv($args);
        }

        return array_merge(self::gitBase($this->cwd), $this->mergeDriverDisarms(), $args);
    }

    /** @param list<string> $args */
    private static function isMergeCapable(array $args): bool
    {
        return self::dispatchMatches(self::MERGE_CAPABLE_DISPATCH, $args);
    }

    /** @param list<string> $args */
    private static function isFilterCapable(array $args): bool
    {
        return self::dispatchMatches(self::FILTER_CAPABLE_DISPATCH, $args);
    }

    /**
     * Shared tail-matcher for the two dispatch tables: null tails mean the
     * verb matches in any argument shape, `['__not_abort__']` matches every
     * shape except the explicit abort teardown, and a literal list matches
     * the verb's second token.
     *
     * @param array<string, list<string>|null> $table
     * @param list<string> $args
     */
    private static function dispatchMatches(array $table, array $args): bool
    {
        // Global flags (candy-git-091's --no-optional-locks) may precede the
        // verb; matching on position 0 would blind the guard entirely.
        $verbIndex = 0;
        while (isset($args[$verbIndex]) && str_starts_with($args[$verbIndex], '-')) {
            $verbIndex++;
        }

        $head  = $args[$verbIndex] ?? '';
        if (!array_key_exists($head, $table)) {
            return false;
        }
        $tails = $table[$head];
        if ($tails === null) {
            return true;
        }
        $next = $args[$verbIndex + 1] ?? '';
        if ($tails === ['__not_abort__']) {
            return $next !== '--abort';
        }

        return in_array($next, $tails, true);
    }

    /**
     * Detect the repository's filter drivers on every filter-capable command
     * and apply the posture: in strict filter mode the command is REFUSED
     * (typed refusal) when the repository defines at least one filter lane;
     * in default mode a stderr notice names the current lane set, and the
     * command proceeds — the drivers still run (git-lfs-class tooling must
     * keep working).
     *
     * This method NEVER mutates the argv that argvWithDisarms() returns: with
     * zero drivers defined (the common case) nothing at all changes — no
     * extra flags, no notice. The scan is a fresh read-only spawn on EVERY
     * filter-capable invocation, never memoized: a repo that mutates its own
     * config between two commands must not be able to run under a stale
     * detection result (symmetric with the merge-disarm posture). The notice
     * is one-shot PER LANE SET: it repeats only when the repo-defined set
     * changes underneath the instance (a repo growing a second driver
     * mid-session must not stay silent behind a stale latch).
     */
    private function guardFilterChannel(): void
    {
        $scan = $this->filterChannelScan();
        if ($scan['strict'] === []) {
            return;
        }
        if ($this->strictFilters) {
            throw new \RuntimeException(Lang::t('git.unsafe_filter_driver'));
        }
        // Disclosed carve-out: a repo row byte-identical to the operator's
        // own global/system value keeps the NOTICE silent (it runs the
        // operator's own command string) — but it still counts strictly
        // above. An all-carve-out set therefore announces nothing.
        $noticeKey = implode('|', $scan['notice']);
        if ($noticeKey === '' || $noticeKey === $this->filterNoticeKey) {
            return;
        }
        $this->filterNoticeKey = $noticeKey;
        \fwrite(STDERR, \sprintf(self::FILTER_NOTICE_FORMAT, self::summarizeLanes($scan['notice']), self::STRICT_FILTERS_ENV));
    }

    /**
     * VALUE-GRANULAR filter-channel scan: the detection
     * works on WHOLE config values from `git config --list -z --show-origin`,
     * never on printed lines — a multi-line (embedded-newline) value that
     * merely STARTS like the operator's own driver is the shadow-attack
     * shape, and line-granular subtraction handed the payload lines straight
     * past it. A value lives in exactly one NUL-terminated record, so real
     * newlines inside it cannot forge extra entries.
     *
     * A lane is REPO-DEFINED when its record's origin is not one of the
     * files the operator's own --global/--system chains report (repo
     * `.git/config`, `config.worktree`, and anything included only through
     * the repo all count; the operator's global include-chain does not).
     * STRICT mode refuses any repo-defined lane — even one whose value is
     * byte-identical to the global one (git's last-wins means the repo row
     * is what executes; strict is the "never execute a repo-defined filter"
     * posture the ruling asked for). Default mode ANNOUNCES repo-defined
     * lanes, with one disclosed carve-out: a repo row that byte-matches a
     * full global/system value runs the operator's own command string, so
     * it stays notice-silent (that is the git-lfs-class breakage the disarm
     * ruling rejected).
     *
     * Keys are matched client-side; the effective driver lanes are
     * `name.kind` (name case-preserved, kind lowercased) plus '<unnamed>'
     * for a filter.<*>.clean|smudge|process key whose subsection the parser
     * cannot name — fail closed rather than go silent about a lane git will
     * happily execute.
     *
     * @return array{strict: list<string>, notice: list<string>}
     */
    private function filterChannelScan(): array
    {
        $merged = $this->filterConfigProbe('');
        if ($merged === []) {
            return ['strict' => [], 'notice' => []];
        }

        $trustedOrigins = [];
        $trustedValues  = [];
        foreach ([
            $this->filterConfigProbe('--global'),
            $this->filterConfigProbe('--system'),
        ] as $baseline) {
            foreach ($baseline as [$origin, $key, $value]) {
                $trustedOrigins[$origin]      = true;
                $trustedValues[$key . "\n" . $value] = true;
            }
        }

        $strict = [];
        $notice = [];
        foreach ($merged as [$origin, $key, $value]) {
            $lane = self::laneForKey($key);
            if ($lane === null || isset($trustedOrigins[$origin])) {
                continue; // not a lane, or the operator's own definition
            }
            $strict[$lane] = true;
            if (!isset($trustedValues[$key . "\n" . $value])) {
                $notice[$lane] = true; // differs from the global value — or is a multi-line shadow
            }
        }

        return ['strict' => array_keys($strict), 'notice' => array_keys($notice)];
    }

    /**
     * Lane grammar for one config KEY (never the value): the notice prints
     * lane names only, so nothing a repo wrote into a value can ever reach
     * the terminal.
     */
    private static function laneForKey(string $key): ?string
    {
        if (preg_match('/^filter\.([A-Za-z0-9._-]+)\.(clean|smudge|process)$/i', $key, $m) === 1) {
            return $m[1] . '.' . strtolower($m[2]);
        }
        if (preg_match('/^filter\./i', $key) === 1
            && preg_match('/\.(clean|smudge|process)$/i', $key) === 1) {
            // Unnameable subsection shape (spaces/odd bytes): its driver
            // still executes at git's side, so it counts — announce says
            // '<unnamed>', strict refuses.
            return '<unnamed>';
        }

        return null;
    }

    /**
     * Repo-relative view of the repo-defined lanes (reflection-pinned by the
     * hardening tests): strict-set == every lane git could run that the
     * operator did not define themselves.
     *
     * @return list<string>
     */
    private function filterDriverLanes(): array
    {
        return $this->filterChannelScan()['strict'];
    }

    /**
     * One read-only `git config --list -z --show-origin`, optionally scoped
     * (--global/--system) to build the operator's trusted baseline. Timeout
     * fails closed (strict mode must not wave an unknown repo through).
     * Exit 1 means no config file/matches; other non-zero (128-class,
     * corrupt config) yields [] and lets the real git command surface its
     * own more specific error — same posture as mergeDriverDisarms().
     *
     * @return list<array{0: string, 1: string, 2: string}> [origin, key, value]
     */
    private function filterConfigProbe(string $scope = ''): array
    {
        $probe = Process::run(array_merge(
            self::gitBase($this->cwd),
            ['config'],
            $scope === '' ? [] : [$scope],
            ['--list', '-z', '--show-origin'],
        ), null, $this->budgetFor(['config'])); // candy-git-121: reads ride the read budget
        if ($probe['timedOut']) {
            throw new \RuntimeException(self::timeoutMessage(false, $this->timeout));
        }
        if ($probe['exit'] === 1) {
            return []; // scope has no config file at all
        }
        if ($probe['exit'] !== 0) {
            return []; // corrupt/unreadable: git's own command will explain it
        }

        return self::parseConfigProbeRecords($probe['stdout']);
    }

    /**
     * Parse one `git config --list -z --show-origin` payload into filter
     * lanes. Two emitter shapes exist across git builds: the measured 2.43
     * layout (origin is its OWN NUL record, entry follows as "key\nvalue")
     * and the single-field layout ("file:ORIGIN\tkey[\nvalue]" in one NUL
     * record). Lanes must be recorded from BOTH shapes —
     * the pre-fix single-field branch gated on the record NOT containing
     * 'filter.' while its recording condition required the key to START
     * with it, mutually excluding the two halves and silently dropping
     * repo-defined filter lanes (fail-open: no notice, no strict refusal).
     *
     * @return list<array{0: string, 1: string, 2: string}> [origin, key, value]
     */
    private static function parseConfigProbeRecords(string $stdout): array
    {
        $entries = [];
        $records = explode("\0", $stdout);
        $pending = null; // origin field awaiting its key/value partner
        foreach ($records as $record) {
            if ($record === '') {
                continue; // trailing empty piece after the final NUL
            }
            $tab = strpos($record, "\t");
            if ($tab !== false && str_starts_with($record, 'file:')) {
                // Single-field shape "file:ORIGIN\tkey[\nvalue]" (one possible
                // emitter layout): the KEY after the tab decides what it is.
                // The pre-fix extra gate demanded the record
                // lack 'filter.' while the record condition demanded the key
                // start with it - mutually exclusive, so every filter lane in
                // this shape fell through UNRECORDED (no notice, no strict
                // refusal: fail-open on a hostile-clone filter driver).
                $origin = substr($record, 0, $tab);
                $rest   = substr($record, $tab + 1);
                $nl     = strpos($rest, "\n");
                $key    = $nl === false ? $rest : substr($rest, 0, $nl);
                if (stripos($key, 'filter.') === 0) {
                    $entries[] = [$origin, $key, $nl === false ? '' : substr($rest, $nl + 1)];
                }
                continue;
            }
            if ($pending === null && !str_contains($record, "\n")) {
                // Measured git 2.43 shape: the --show-origin field is its OWN
                // NUL-terminated record ("file:/path" / "command line:"-style
                // markers), followed by the entry record "key\nvalue". Values
                // may carry further newlines; the FIRST one is the separator.
                $pending = $record;
                continue;
            }
            $nl  = strpos($record, "\n");
            $key = $nl === false ? $record : substr($record, 0, $nl);
            if (stripos($key, 'filter.') === 0) {
                $entries[] = [$pending ?? '', $key, $nl === false ? '' : substr($record, $nl + 1)];
            }
            $pending = null;
        }

        return $entries;
    }

    /**
     * Display form for the notice: at most 5 lanes, then a "+N more" tail.
     *
     * @param list<string> $lanes
     */
    private static function summarizeLanes(array $lanes): string
    {
        $shown = array_slice($lanes, 0, 5);
        $rest  = count($lanes) - count($shown);
        if ($rest > 0) {
            $shown[] = '+' . $rest . ' more';
        }

        return implode(', ', $shown);
    }

    /**
     * Enumerate and disarm the merge drivers reachable from this repository.
     *
     * `git config --get-regexp` (merged scope, one read-only spawn) lists
     * exactly what the merge machinery would consult — including keys from
     * `.git/config` includes and from `config.worktree` under
     * `extensions.worktreeConfig`, both of which `--local` is blind to while
     * merges honor them (measured on git 2.43). Each name is overridden with
     * `-c merge.<name>.driver=false`: git launches the driver value as a
     * program, so `false` resolves through PATH to the inert coreutils
     * binary (not a git-internal), which exits non-zero, which git reports
     * as a plain CONFLICT — fail loud, lose nothing, execute nothing the
     * repo wrote. Empty-string overrides are rejected because git emits a scary
     * `cannot run :` line for them; `true` is rejected because it would
     * silently keep OUR version of every matched path (silent data loss).
     *
     * The enumeration runs on EVERY merge-capable invocation, never memoized:
     * a repo that mutates its own config between two app commands must not be
     * able to merge under the previous, narrower disarm set.
     *
     * Keys whose subsection name carries characters that cannot be safely
     * re-expressed through `-c` (spaces and other exotica) cannot be
     * enumerated-then-overridden at all; on git 2.43 they are also
     * unreachable from `.gitattributes`, but we do not merge on the strength
     * of a parser accident — the merge is refused instead (fail closed).
     *
     * @return list<string> pairs of `-c` / `merge.<name>.driver=false`
     */
    private function mergeDriverDisarms(): array
    {
        $probe = Process::run(
            array_merge(self::gitBase($this->cwd), ['config', '--get-regexp', '^merge\\..*\\.driver$']),
            null,
            $this->budgetFor(['config']), // candy-git-121: reads ride the read budget
        );
        if ($probe['timedOut']) {
            // Cannot verify which drivers exist => cannot allow one to run.
            throw new \RuntimeException(self::timeoutMessage(false, $this->timeout));
        }
        if ($probe['exit'] === 1) {
            return []; // no merge.<name>.driver defined anywhere — nothing to disarm
        }
        if ($probe['exit'] !== 0) {
            // 128 and friends: unreadable/corrupt config. The merge command
            // itself will hit the same wall with a more specific message —
            // returning [] lets git's own error surface instead of ours.
            return [];
        }

        $names = [];
        foreach (explode("\n", rtrim($probe['stdout'], "\n")) as $line) {
            if ($line === '') {
                continue;
            }
            if (preg_match('/^merge\.([A-Za-z0-9._-]+)\.driver(?= |$)/i', $line, $m) === 1) {
                $names[$m[1]] = true;
                continue;
            }
            if (preg_match('/^merge\./i', $line) === 1 && stripos($line, '.driver') !== false) {
                // A key git printed that we cannot safely re-express via -c
                // (subsection carrying spaces/odd bytes, or a multi-line value
                // continuation that looks key-shaped). Cannot enumerate =>
                // cannot guarantee disarmed => refuse.
                throw new \RuntimeException(Lang::t('git.unsafe_merge_driver'));
            }
        }

        $overrides = [];
        foreach (array_keys($names) as $name) {
            $overrides[] = '-c';
            $overrides[] = 'merge.' . $name . '.driver=false';
        }

        return $overrides;
    }

    /**
     * Decode a C-style quoted porcelain path (`"we\"ird.txt"`) to raw bytes.
     *
     * Git quotes any path containing `"`, `\`, or control characters even
     * with core.quotepath=off, so the parser must undo the quoting before
     * the path is shown, and before it is handed back as an argument.
     */
    private static function unquotePath(string $path): string
    {
        if (strlen($path) < 2 || !str_starts_with($path, '"') || !str_ends_with($path, '"')) {
            return $path;
        }
        $inner = substr($path, 1, -1);
        $decoded = preg_replace_callback(
            '/\\\\([0-7]{1,3}|.)/s',
            static fn(array $m): string => match (true) {
                ctype_digit($m[1]) => chr((int) octdec($m[1])),
                $m[1] === 'n' => "\n",
                $m[1] === 't' => "\t",
                $m[1] === 'r' => "\r",
                $m[1] === 'a' => "\a",
                $m[1] === 'b' => "\b",
                $m[1] === 'f' => "\f",
                $m[1] === 'v' => "\v",
                default => $m[1], // \" \\ \any-other -> the literal char
            },
            $inner,
        );
        // preg only fails on a malformed pattern (impossible here); the
        // fail-closed fallback still sheds the wrapper quotes.
        return $decoded ?? $inner;
    }

    /**
     * Split a porcelain rename field `ORIG -> NEW` at the first ` -> `
     * sitting OUTSIDE a quoted section (a quoted name may itself contain
     * the arrow, e.g. `"we\"ird -> old" -> new.txt`).
     *
     * @return array{0: string, 1: string}|null (null when no unquoted arrow exists)
     */
    private static function splitRename(string $field): ?array
    {
        $inQuote = false;
        $length = strlen($field);
        for ($i = 0; $i < $length; $i++) {
            $char = $field[$i];
            if ($inQuote) {
                if ($char === '\\') {
                    $i++; // escaped char rides inside the quote
                } elseif ($char === '"') {
                    $inQuote = false;
                }
                continue;
            }
            if ($char === '"') {
                $inQuote = true;
            } elseif (substr($field, $i, 4) === ' -> ') {
                return [substr($field, 0, $i), substr($field, $i + 4)];
            }
        }
        return null;
    }

    /** @return list<string> */
    private function run(array $args): array
    {
        $budget = $this->budgetFor($args); // candy-git-121
        $r      = Process::run($this->argvWithDisarms($args), null, $budget);
        $this->assertNotTimedOut($r, $budget, self::isMutatingVerb(self::verbOf($args)));
        if ($r['exit'] !== 0) {
            throw new \RuntimeException(Lang::t('git.error', ['stderr' => self::errorDetail($r)]));
        }
        return explode("\n", rtrim($r['stdout'], "\n"));
    }

    /** Like run() but passes $input via stdin and does not capture stdout. */
    private function runPatch(string $path, string $hunk, array $args): void
    {
        $r = Process::run($this->argvWithDisarms($args), $hunk, $this->mutateTimeout);
        $this->assertNotTimedOut($r, $this->mutateTimeout, true); // patch lanes always mutate (candy-git-121)
        if ($r['exit'] !== 0) {
            throw new \RuntimeException(Lang::t('git.error', ['stderr' => self::errorDetail($r)]));
        }
    }

    /**
     * Human detail for a failed git invocation. git puts the explanatory
     * output of a conflicted merge (and other "stopped, not crashed"
     * failures) on STDOUT while stderr stays empty — showing only stderr
     * rendered the error lane as the bare `git: ` prefix with nothing after
     * it, so the detail falls back to stdout.
     */
    private static function errorDetail(array $r): string
    {
        $stderr = trim($r['stderr']);
        return $stderr !== '' ? $stderr : trim($r['stdout']);
    }

    /**
     * @param array{stdout: string, stderr: string, exit: int, timedOut: bool, interrupted: bool, truncated: bool} $result
     * @throws \RuntimeException
     */
    private function assertNotTimedOut(array $result, ?float $budget = null, bool $mutator = false): void
    {
        if ($result['timedOut'] === true) {
            throw new \RuntimeException(self::timeoutMessage($mutator, $budget ?? $this->timeout));
        }
        // candy-git-006: a child we abandoned to a signal storm was killed,
        // not merely late — say so with a distinct marker instead of letting a
        // SIGTERM/SIGKILL exit code through as if it were a git failure.
        if ($result['interrupted'] === true) {
            throw new \RuntimeException(Lang::t('git.interrupted'));
        }
    }
}
