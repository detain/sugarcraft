<?php

declare(strict_types=1);

namespace SugarCraft\Code\Agents;

use SugarCraft\Code\Diagnostics\RuntimeNoticeSink;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Support\AtomicFileWriter;
use SugarCraft\Code\Support\Daemonize;
use SugarCraft\Code\Support\HomeDirectory;
use SugarCraft\Code\Support\TimedFileLock;
use SugarCraft\Code\Workspace\GitRunner;
use SugarCraft\Core\Util\PathJail;

/**
 * Manages creation, deletion, and listing of git worktrees per agent.
 *
 * Each agent gets its own worktree at {basePath}/{agentId}/ on a dedicated
 * branch (agent-{agentId}-{timestamp} by default). Worktrees are tracked
 * in a registry file so they can be enumerated and cleaned up.
 *
 * Built by the doors named in the construction census (LaunchContext for the
 * session, BackgroundSessionRunner for background runs, MainWorktree for the
 * `--worktree` door, BackgroundCommand for hosted runs, WorktreeHandoff
 * read-only for the `agents handoff` report, RS-AGENT-A5, and LaneTail
 * read-only to name a cut-off background run's tree in its announcement) —
 * and, since roadmap
 * 4.10, lazily by {@see EngineExecutor} for a workflow stage that asked for
 * one: a lazy site, built only when a stage task declares `isolation:
 * worktree` and no session pool was injected.
 *
 * Worktree state is stored under:
 *     {basePath}/{agentId}/
 *
 * while the registry is stored at:
 *     {basePath}/.registry.json       (and .registry.json.lock)
 *
 * ALL FIVE OF THIS CLASS'S DIAGNOSTICS ARE ON THE MID-SESSION TRANSCRIPT SEAM
 * (four routed there by the notice routing, the fifth added by the silent-catch fix), and this
 * paragraph is the per-site decision rather than a blanket
 * one. The rule is the one the two tool-call parsers' class doc-blocks state:
 * a notice goes to {@see \SugarCraft\Code\Diagnostics\RuntimeNoticeSink::warn()}
 * if and only if the emitter did not produce what the caller asked for.
 * Everything this class reports is of exactly that kind, which is why it is
 * the only one of that routing's three emitters to move all of its sites:
 *
 *  - {@see createWorktree()}'s `git worktree add` failure: the worktree does
 *    not exist and the method throws. Nothing the agent was spawned to do can
 *    happen.
 *  - {@see removeWorktree()}'s `git worktree remove` failure: the tree and its
 *    registry entry stay and the method throws. When the directory was
 *    already gone the entry is dropped and the method returns, but git still
 *    lists the path as `prunable`, and the next `git worktree add` there —
 *    the next {@see createWorktree()} for that agent id — fails with
 *    `fatal: '<path>' is a missing but already registered worktree` (git
 *    2.43.0). The caller would otherwise learn neither.
 *  - {@see resolveWorktreeInclude()}'s include-file refusal: every file the
 *    repository's `worktreeIncludeFile` listed is absent from the new
 *    worktree. An agent that needs a `.env` or a composer auth token to build
 *    will fail for a reason with no visible cause.
 *  - {@see copyGlob()}'s pattern refusal: the same, for one entry of the list.
 *    Counted per call site and not per line, so a list with several escaping
 *    patterns is one site here and several rows in the transcript — which is
 *    the honest shape: each is a distinct file the user asked for and did not
 *    get, and {@see \SugarCraft\Code\Diagnostics\RuntimeNoticeSink::drain()}
 *    de-duplicates identical rows within a batch.
 *  - {@see cleanupStaleWorktrees()}'s per-agent removal refusal, the site
 *    Added rather than routed: the silent catch made a total-failure
 *    sweep answer 0, indistinguishable from a nothing-to-do sweep. The
 *    git-refusal half of that catch duplicates a warning removeWorktree()
 *    already emits before throwing; the narrow half it owns is the silent-success
 *    refusal — git exits 0, the directory survives, the registry entry
 *    stands — and that is a thing the caller asked for and did not get, so
 *    it belongs on the transcript and not only inside a returned count.
 *
 * WHY THAT IS WORTH TRANSCRIPT TOKENS, which is the objection the routing rule
 * exists to answer: these five now FIRE (roadmap 4.9). The class was dormant —
 * nothing in `src/` or `bin/` constructed it — until isolated runs wired it:
 * {@see \SugarCraft\Code\Cli\Bootstrap::tools()} builds one per launch for
 * `Task`, which creates an `isolation: worktree` run's tree, releases it when
 * the run ends and sweeps stale ones, and
 * {@see \SugarCraft\Code\Host\Commands\BackgroundCommand::spawnThunk()}
 * builds one for a `/bg` session run as such an agent, and
 * {@see \SugarCraft\Code\Background\BackgroundSessionRunner} builds one for
 * a background `Task` (the daemon's own process, off any turn of the
 * session that started it), and
 * {@see \SugarCraft\Code\Cli\MainWorktree::enter()} builds one to seat a
 * `--worktree` MAIN session in its own tree — the one builder
 * that RELEASES through the same instance it created, under the exit law its
 * class doc-block states. {@see \SugarCraft\Code\Cli\LaunchContext::harnessReadRoots()}
 * also builds one, only to read {@see scratchBasePath()} and {@see setAsideBasePath()}: it creates,
 * releases and sweeps nothing, so none of the five sites can fire from it.
 *
 * WHAT THIS PARAGRAPH ONCE SAID: "These fire while the alternate screen is up,
 * so today they land as unprefixed lines on a frame the renderer believes it
 * owns" — written while nothing built the class, so it described a future. It
 * is the present now, and it is the reason the routing was chosen early: on
 * the seam they reach the transcript as rows, not as stray bytes on the frame.
 * `Task` calls these methods inside the turn (on the interactive path, in the
 * forked child), which is the in-turn case {@see \SugarCraft\Code\Chat}'s
 * subscription clause covers; `/bg`'s spawn runs off-turn in the parent.
 *
 * WHY THE ROUTING EARNS ITS PLACE. The routing rule answers YES for all five
 * sites on their merits — each reports a thing the caller asked for and did
 * not get. The reader who could act on these is the model as much as the
 * user: a worktree that was not created is a step the next turn must not
 * assume happened.
 *
 * THE REACHABILITY IS PINNED, as the dormancy was —
 * {@see \SugarCraft\Code\Tests\Cli\StderrEmitterCensusTest}'s
 * construction-site guard names the files that build one, so a new one
 * (or a lost one) is a red that sends the reader back to this paragraph.
 *
 * GIT RUNS THROUGH {@see GitRunner} (roadmap 4.9), the package's bounded and
 * accounted spawn: the inherited `GIT_DIR` family is scrubbed, the
 * repository's own hooks do not run on a harness-made checkout, and every call
 * has a deadline. The REGISTRY is merged under its lock on every write
 * ({@see saveRegistry()}), because parallel `Task` members create and remove
 * trees from forked children at once.
 */
final class WorktreeManager
{
    /**
     * The bound on one `git worktree add`/`remove`: a checkout of a large
     * tree is far slower than GitRunner's plumbing default.
     */
    public const GIT_ADD_TIMEOUT_SECONDS = 120.0;

    /** @var array<string, array{branch: string, createdAt: string}> */
    private array $registry = [];

    private readonly string $expandedBasePath;
    private readonly string $registryPath;

    /**
     * NOT A PROMOTED PROPERTY, and not nullable, and both halves are the fix
     * for a fatal rather than a style preference.
     *
     * It was `private readonly ?WorktreeConfig $config = null` promoted, with
     * `$this->config = WorktreeConfig::new()` in the body for the null case.
     * PHP initialises a promoted readonly property AT PROMOTION, so that
     * assignment is a second write and throws:
     *
     *     new WorktreeManager()
     *     Error: Cannot modify readonly property WorktreeManager::$config
     *
     * MEASURED on this host, PHP 8.3, against the unmodified class. Which means
     * the entire default-configuration branch — `new WorktreeManager()`,
     * `WorktreeManager::new($repoRoot)`, the documented factory — was not a
     * wrong config, it was an uncatchable `Error`. Nothing in `src/` constructed
     * one then (the class was dormant) and every test passed an explicit
     * {@see WorktreeConfig}, so no suite ever entered the branch — the branch
     * the launch's own `WorktreeManager::new($root)` takes since roadmap 4.9.
     * Resolving the
     * config into a declared property before it is ever written once makes the
     * branch reachable, which is also what makes the `configDir` argument below
     * mean anything at all.
     */
    private readonly WorktreeConfig $config;

    public function __construct(
        ?WorktreeConfig $config = null,
        private readonly string $repoRoot = '',
    ) {
        if ($config === null) {
            // CONFIGURED BY THE REPOSITORY IT MANAGES, not by whatever directory
            // happens to contain this package. Until this line passed
            // `configDir`, `WorktreeConfig::new()` fell through to
            // {@see WorktreeConfig::defaultConfigDir()} — `dirname(__DIR__, 3)`,
            // the directory ABOVE the package — while `$repoRoot` sat right
            // here in the same constructor.
            //
            // WHAT THAT WOULD HAVE DONE, in the conditional and not the past
            // tense, because it never actually ran: the readonly double-write
            // documented on the property above made this whole branch an
            // uncatchable `Error`, so no caller ever reached the config read at
            // all. Both halves of the defect are real and they are SEQUENTIAL —
            // the fatal came first, and the cross-tree read is what the branch
            // would have done on the first day it worked. MEASURED in this
            // checkout for the directory the old expression names: it is the
            // sugarcraft monorepo root, whose tracked `.candy-code/config.json`
            // reads `{"worktreeCleanupPeriodDays": 30, "worktreeIncludeFile":
            // ".worktreeinclude"}` — so a working
            // `WorktreeManager::new('/srv/someone-elses-repo')` would have taken
            // a 30-day cleanup period and an include-file NAME out of THIS
            // repository and applied both to that one, with
            // {@see resolveWorktreeInclude()} resolving that name against
            // `$this->repoRoot`. A value read from tree A, applied to tree B:
            // the two halves of the sentence would have had different domains.
            //
            // It would also be inert rather than merely wrong under a real
            // `composer require`, where `dirname(__DIR__, 3)` is
            // `vendor/sugarcraft/` — a directory that will not hold a
            // `.candy-code/config.json` — so the feature could only ever have
            // appeared to work from a monorepo checkout. That asymmetry is why
            // this is a fix and not a preference.
            //
            // `''` STAYS ON THE OLD DEFAULT, deliberately. An empty
            // `$repoRoot` is this class's "no repository named" (see
            // {@see resolveWorktreeInclude()}, which falls back to `getcwd()`
            // for the same input), and it is not a path — `configDir: ''`
            // would make {@see WorktreeConfig::readConfig()} resolve
            // `/.candy-code/config.json` at the filesystem root. Null keeps
            // the documented default for that case, so no existing caller that
            // passes no root changes behaviour.
            $config = WorktreeConfig::new(
                configDir: $repoRoot !== '' ? $repoRoot : null,
            );
        }

        $this->config = $config;
        // Without the default's trailing slash: these paths are compared as
        // text with canonical ones, where `worktrees//<id>` matches nothing.
        $base = $this->expandPath($this->config->basePath);
        $this->expandedBasePath = rtrim($base, '/') === '' ? $base : rtrim($base, '/');
        $this->registryPath = $this->expandedBasePath . '/.registry.json';
        // Now, in the process that will fork the runs.
        ScratchSessions::current();
        $this->loadRegistry();
    }

    /**
     * Factory method matching the sibling WorktreeConfig::new() pattern.
     *
     * @param string $repoRoot Path to the git repository root.
     * @param WorktreeConfig|null $config Optional worktree configuration.
     */
    public static function new(string $repoRoot = '', ?WorktreeConfig $config = null): self
    {
        return new self($config, $repoRoot);
    }

    // -------------------------------------------------------------------------
    // Core operations
    // -------------------------------------------------------------------------

    /**
     * The registry key a `--worktree <name>` MAIN session holds its tree
     * under. Kept here rather than spelled at the call site so
     * the `main-` namespace prefix cannot drift away from whatever else
     * learns to name these ids; Task's agent ids never carry it, so the two
     * families cannot collide in the registry.
     */
    public static function mainAgentId(string $name): string
    {
        return 'main-' . $name;
    }

    /**
     * The branch a `--worktree <name>` MAIN session starts on —
     * the same namespace logic as {@see self::mainAgentId()}, on the branch
     * side: `candy-code/` groups every such branch under one ref namespace.
     */
    public static function mainBranchName(string $name): string
    {
        return 'candy-code/' . $name;
    }

    /**
     * Create a new git worktree for the given agent.
     *
     * Creates a dedicated branch named "agent-{agentId}-{timestamp}" if no
     * branch name is provided, then runs "git worktree add {path} {branch}"
     * to create the isolated worktree directory.
     *
     * @param string $agentId Unique identifier for the agent (used as directory name).
     * @param string|null $branch Optional branch name; defaults to agent-{agentId}-{timestamp}.
     * @return string The absolute path to the newly created worktree.
     * @throws \InvalidArgumentException When agentId is empty or contains path traversal.
     * @throws \RuntimeException When git worktree creation fails.
     */
    public function createWorktree(string $agentId, ?string $branch = null): string
    {
        if ($agentId === '') {
            throw new \InvalidArgumentException('Agent ID must not be empty.');
        }

        if (str_contains($agentId, '..') || str_contains($agentId, '/') || str_contains($agentId, '\\')) {
            throw new \InvalidArgumentException(
                'Agent ID must not contain path traversal sequences, slashes, or backslashes.',
            );
        }

        // Re-read first: another process (a parallel Task member, a second
        // window) may have registered this id since this instance loaded.
        $this->loadRegistry();
        if ($this->worktreeExists($agentId)) {
            throw new \RuntimeException(
                sprintf('Worktree for agent "%s" already exists.', $agentId),
            );
        }

        $worktreePath = $this->expandedBasePath . '/' . $agentId;
        $branch ??= 'agent-' . $agentId . '-' . time();

        // Ensure parent directory exists — and is ignored. The default base
        // sits INSIDE the repository it serves (`.candy-code/worktrees/`),
        // and a worktree there would otherwise show in the main checkout's
        // `git status` as an untracked nested repository, one `git add -A`
        // away from being committed as an embedded repo (roadmap 4.9).
        if (!is_dir($this->expandedBasePath)) {
            mkdir($this->expandedBasePath, 0755, true);
        }
        $ignore = $this->expandedBasePath . '/.gitignore';
        if (!file_exists($ignore)) {
            @file_put_contents($ignore, "*\n");
        }

        $this->addWorktree($agentId, $branch, ['-b', $branch, $worktreePath]);

        // Copy .worktreeinclude-listed files (e.g. .env, composer auth) into
        // the fresh worktree — previously only reachable via manual reflection.
        $this->resolveWorktreeInclude($worktreePath);

        return $worktreePath;
    }

    /**
     * Run `git worktree add` with $arguments and register the tree.
     *
     * @param list<string> $arguments
     * @throws \RuntimeException When git worktree creation fails.
     */
    private function addWorktree(string $agentId, string $branch, array $arguments): void
    {
        $worktreePath = $this->expandedBasePath . '/' . $agentId;
        // Before the tree is made: one that cannot be listed afterwards is
        // one nobody finds again.
        if (is_file($this->registryPath)) {
            $this->withRegistry(LOCK_SH, function (?string $content): void {
                $this->requireReadableRegistry($content);
            });
        }

        // Create the worktree via git - use -b to create and checkout the new
        // branch atomically. Through GitRunner, the package's bounded spawn:
        // the inherited GIT_DIR family is scrubbed, the repository's hooks do
        // not run, and the child is accounted for (roadmap 4.9).
        // The setting is for this call only: once the tree has a history of
        // its HEAD git goes on writing it, and without one a commit the run
        // left behind could not be found ({@see WorktreeInspection}).
        $result = $this->git($this->repoRoot)->withTimeout(self::GIT_ADD_TIMEOUT_SECONDS)->run('-c', 'core.logAllRefUpdates=true', 'worktree', 'add', ...$arguments);
        $exitCode = $result['exitCode'];
        $outputStr = trim($result['stdout'] . "\n" . $result['stderr']);

        // Exit code 0 + dir exists = success; anything else is a failure.
        if (!$result['ok'] || $exitCode !== 0 || str_contains($outputStr, 'fatal')) {
            RuntimeNoticeSink::warn(Lang::t('agents.notice.worktree_add_failed', ['agent' => $agentId, 'code' => $exitCode, 'output' => $outputStr]));
            throw new \RuntimeException(
                sprintf('Failed to create worktree for agent "%s": %s', $agentId, $outputStr ?: 'unknown error'),
            );
        }

        // Double-check the directory was actually created
        if (!is_dir($worktreePath)) {
            throw new \RuntimeException(
                sprintf('Failed to create worktree for agent "%s": directory not found after git command', $agentId),
            );
        }

        // Register the worktree, with the commit it started from — what the
        // inspection compares HEAD and the branch with.
        $base = $this->git($worktreePath)->run('rev-parse', 'HEAD');
        $entry = [
            'branch' => $branch,
            'createdAt' => (new \DateTimeImmutable())->format(\DateTimeImmutable::ATOM),
            'named' => false,
            'base' => $base['ok'] ? trim($base['stdout']) : '',
        ];
        $this->saveRegistry(static function (array $registry) use ($agentId, $entry): array {
            $registry[$agentId] = $entry;

            return $registry;
        });
    }

    /**
     * Remove the worktree for the given agent.
     *
     * Runs "git worktree remove {path}" to delete the worktree and its
     * working directory, then removes the entry from the registry.
     *
     * @param string $agentId The agent whose worktree should be removed.
     * @throws \InvalidArgumentException When agentId is empty.
     * @throws \RuntimeException When the worktree does not exist, or when it
     *                           could not be removed from disk — in which case
     *                           the registry entry is deliberately KEPT rather
     *                           than dropped over files that are still there.
     */
    public function removeWorktree(string $agentId): void
    {
        if ($agentId === '') {
            throw new \InvalidArgumentException('Agent ID must not be empty.');
        }

        $this->loadRegistry();
        if (!$this->worktreeExists($agentId)) {
            throw new \RuntimeException(
                sprintf('Worktree for agent "%s" does not exist.', $agentId),
            );
        }

        $this->removeTree($agentId, $this->expandedBasePath . '/' . $agentId);
    }

    /**
     * {@see removeWorktree()} for the tree at $worktreePath, which is not its
     * registered place while a release holds it aside.
     */
    private function removeTree(string $agentId, string $worktreePath): void
    {
        $result = $this->git($this->repoRoot)->withTimeout(self::GIT_ADD_TIMEOUT_SECONDS)->run('worktree', 'remove', $worktreePath);
        $exitCode = $result['exitCode'];
        $outputStr = trim($result['stdout'] . "\n" . $result['stderr']);

        // Git worktree remove returns exit code 0 on success, but may print to stderr.
        // Any exit code != 0 or output containing "fatal" indicates failure.
        if (!$result['ok'] || $exitCode !== 0 || str_contains($outputStr, 'fatal')) {
            RuntimeNoticeSink::warn(Lang::t('agents.notice.worktree_remove_failed', ['agent' => $agentId, 'code' => $exitCode, 'output' => $outputStr]));
        }

        // The child that removed the tree told PHP's stat cache nothing.
        clearstatcache(true, $worktreePath);

        // THE TREE STAYS WHEN GIT WILL NOT REMOVE IT, and so does its entry.
        // git refuses over a modified or untracked file, a lock, a submodule:
        // each means somebody may still need what is in there. A recursive
        // delete used to follow the refusal and took exactly those files.
        if (file_exists($worktreePath) || is_link($worktreePath)) {
            throw new \RuntimeException(sprintf(
                'Worktree for agent "%s" is still on disk at %s, because git did not remove it%s. Its registry entry has been kept.',
                $agentId,
                $worktreePath,
                $outputStr === '' ? '' : ': ' . $outputStr,
            ));
        }

        $this->saveRegistry(static function (array $registry) use ($agentId): array {
            unset($registry[$agentId]);

            return $registry;
        });
    }

    /**
     * Return the absolute path to the worktree for a given agent.
     *
     * @param string $agentId The agent whose worktree path is requested.
     * @return string The absolute path to the agent's worktree directory.
     * @throws \RuntimeException When the worktree does not exist.
     */
    public function worktreePath(string $agentId): string
    {
        // Fresh from disk: the tree may have been created by another process
        // (a forked turn child) since this instance loaded the registry.
        $this->loadRegistry();
        if (!$this->worktreeExists($agentId)) {
            throw new \RuntimeException(
                sprintf('Worktree for agent "%s" does not exist.', $agentId),
            );
        }

        return $this->expandedBasePath . '/' . $agentId;
    }

    /**
     * List all managed worktrees.
     *
     * Returns the registry of known agent worktrees with their branch
     * and creation timestamp.
     *
     * @return array<string, array{branch: string, createdAt: string}>
     */
    public function listWorktrees(): array
    {
        // Filter out entries whose directories no longer exist (orphaned)
        $valid = array_filter($this->registry, $this->isOnDisk(...), \ARRAY_FILTER_USE_KEY);

        // Sync registry if any were removed externally
        if (count($valid) !== count($this->registry)) {
            $this->saveRegistry(fn (array $registry): array => array_filter($registry, $this->isOnDisk(...), \ARRAY_FILTER_USE_KEY));
        }

        return $this->registry;
    }

    /** Whether $agentId's tree is there, at its place or held aside by a release. */
    private function isOnDisk(int|string $agentId): bool
    {
        return is_dir($this->expandedBasePath . '/' . $agentId) || is_dir($this->leavingPath((string) $agentId));
    }

    // -------------------------------------------------------------------------
    // .worktreeinclude resolution
    // -------------------------------------------------------------------------

    /**
     * Copy files matching patterns in .worktreeinclude into the new worktree.
     *
     * Reads .worktreeinclude (or the configured alternative) from the repo root,
     * interprets each line as a glob pattern (empty lines / # comments / !negs ignored),
     * and copies matching files into the newly-created worktree directory so that
     * normally-ignored files (e.g. .env, composer auth) are available to the agent.
     *
     * Mirrors: same approach as git's exclude file mechanism.
     *
     * TWO REPOSITORY-CHOSEN INPUTS, both now bounded, and neither was:
     *
     *  - WHERE the list lives. `worktreeIncludeFile` comes out of
     *    `.candy-code/config.json` ({@see WorktreeConfig::new()}), so its value
     *    is chosen by whoever committed that file, and it was concatenated onto
     *    `$repoRoot` and read. A value of `../../elsewhere/list` therefore named
     *    a file outside the checkout whose every line became a copy pattern.
     *  - WHAT the list names. Each line is globbed relative to the include
     *    file's own directory and the RELATIVE result is concatenated onto
     *    `$repoRoot` again by {@see copyGlob()}, so a leading `../` survived the
     *    round trip intact. MEASURED on this host against the ungated build,
     *    one line, `../secret/id_rsa`:
     *
     *        read  <repoRoot>/../secret/id_rsa      (outside the checkout)
     *        wrote <worktreePath>/../secret/id_rsa  (outside the worktree)
     *
     *    Both directions, from one committed line — the read is the exfiltration
     *    and the write is arbitrary file placement next to the worktree.
     *
     * THE TWO GATES ARE NOT EQUALLY REACHABLE, and saying so is the difference
     * between a measurement and a pair of assertions. The PATTERN gate in
     * {@see copyGlob()} is what closes the copy, in both directions. The
     * INCLUDE-FILE gate here closes something narrower, measured by deleting each
     * in turn: patterns are globbed relative to the include file's OWN directory
     * while the copy resolves against `$repoRoot`, so an outside list cannot name
     * a file the in-repo list could not have named anyway. What it does close is
     * that the outside file is READ at all — `file()` on a path a committed
     * config value chose — and that its lines then reach the user through the
     * pattern refusal below. THAT REFUSAL NO LONGER GOES ONLY TO `error_log()`;
      * The notice routing moved all of this class's diagnostics (five sites
      * today, the fifth added in place by the silent-catch fix) onto
     * {@see \SugarCraft\Code\Diagnostics\RuntimeNoticeSink::warn()}, which
     * writes `error_log()` itself and ALSO puts the row on the mid-session
     * transcript. The measurement this sentence rests on is unchanged — the
     * outside file's lines still reach a user-visible diagnostic — and it is
     * now one the user can actually read with the alternate screen up. Two drafts of
     * {@see \SugarCraft\Code\Tests\Agents\WorktreeIncludeContainmentTest} asserted
     * on the copy and stayed green with this gate deleted, which is how the
     * distinction was found rather than assumed.
     *
     * AND FOR ONE ROUND THE INCLUDE-FILE GATE HAD A HOLE THE SIZE OF ITS OWN
     * DEFAULT. It was written `if ($this->repoRoot !== '' && !within(...))`,
     * skipped on the empty-root branch and justified by "the include file is a
     * caller-supplied relative path against the process CWD" — false twice over:
     * the value is `.candy-code/config.json`'s, and `$repoRoot = ''` is the
     * constructor's own default. MEASURED with that pair and a
     * `worktreeIncludeFile` of `../<a directory beside the CWD>/list`: the outside
     * file was READ and its line reached the pattern refusal below (which went to
     * `error_log()` when this was measured and now goes to the seam as well) — pinned by
     * `WorktreeIncludeContainmentTest::testAnIncludeFileEscapingTheCwdIsRefusedWhenThereIsNoRepoRoot`,
     * which reddens with the old conjunct restored. The gate is now unconditional and
     * the anchor is the tree the path resolves against, CWD included. What it
     * costs: a caller with no repo root, standing outside the tree its include
     * file lives in, no longer reads it — which is the same refusal a repo-rooted
     * caller has always got.
     *
     * A refused input is SKIPPED rather than thrown on, for the reason
     * {@see \SugarCraft\Code\Agents\AgentPresetRegistry::list()} skips a refused
     * entry: one bad line in an optional convenience file must not fail worktree
     * creation, which has already happened by the time this is called.
     *
     * @param string $worktreePath Absolute path to the newly created worktree.
     */
    public function resolveWorktreeInclude(string $worktreePath): void
    {
        if ($this->config->worktreeIncludeFile === '') {
            return;
        }

        $includeFile = $this->repoRoot !== ''
            ? $this->repoRoot . '/' . $this->config->worktreeIncludeFile
            : $this->config->worktreeIncludeFile;

        // ABSENCE IS CHECKED FIRST, and the order is the whole correctness of
        // the refusal notice. `sugar-core PathJail` answers false for anything it
        // cannot resolve, so containment-then-existence reported "resolves
        // outside the repository root" for the overwhelmingly common case of a
        // checkout that simply ships no `.worktreeinclude` — measured as seven
        // such lines in one run of this class's own suite. A file that is not
        // there is not an escape; it is nothing.
        if (!file_exists($includeFile)) {
            return;
        }

        // THE GATE USED TO BE SKIPPED ENTIRELY WHEN $repoRoot WAS EMPTY, on a
        // justification that was false in both of its halves: "the include file
        // is a CALLER-SUPPLIED relative path against the process CWD and there is
        // no repository-chosen component to bound". It is not caller-supplied —
        // `worktreeIncludeFile` comes out of `.candy-code/config.json` via
        // {@see WorktreeConfig::new()}, which is the very input the class
        // doc-block records as repository-chosen — and `$repoRoot = ''` is not an
        // exotic state but this class's CONSTRUCTOR DEFAULT, reached by
        // `WorktreeManager::new()` and by `new WorktreeManager($config)`.
        // MEASURED on this host with `$repoRoot = ''` and
        // `worktreeIncludeFile: '../outside/list'`: the outside file was READ and
        // its lines reached the pattern refusal below — `error_log()` when this
        // was measured, and since that routing the transcript seam as well —
        // verbatim the harm this gate's own doc-block says it closes.
        //
        // SO THE ANCHOR IS THE TREE THE PATH IS ACTUALLY RESOLVED AGAINST: the
        // repo root when there is one, and otherwise the process CWD, which is
        // what a relative path means. `getcwd()` can fail (deleted directory,
        // permissions); an empty anchor makes {@see \SugarCraft\Core\Util\PathJail} answer false,
        // so that failure REFUSES rather than skipping — the direction a gate has
        // to fail in.
        $anchor = $this->repoRoot !== '' ? $this->repoRoot : (getcwd() ?: '');

        if (!\SugarCraft\Core\Util\PathJail::within($includeFile, $anchor)) {
            RuntimeNoticeSink::warn(Lang::t('agents.notice.include_file_refused', [
                'file' => $this->config->worktreeIncludeFile,
                'anchor_kind' => Lang::t($this->repoRoot !== '' ? 'agents.notice.anchor_repo_root' : 'agents.notice.anchor_cwd'),
                'anchor' =>
                // NAMED, not left as the empty string. And this arm is REACHABLE,
                // which is the question the round that wrote it forgot to ask about
                // its own messages: `getcwd()` returns false inside a directory that
                // has been removed under the process — measured on this host,
                // `mkdir d; cd d; rmdir d` then `getcwd()` is `bool(false)` — and
                // that is exactly the launch whose relative include path can no
                // longer be anchored to anything.
                $anchor === '' ? '<unresolvable>' : $anchor,
            ]), Lang::t('agents.notice.include_file_refused.detail'));

            return;
        }

        $lines = file($includeFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lines === false || $lines === []) {
            return;
        }

        foreach ($lines as $line) {
            $line = trim($line);

            // Skip comments and negation patterns
            if ($line === '' || str_starts_with($line, '#') || str_starts_with($line, '!')) {
                continue;
            }

            $patterns = $this->resolveNegations($line, $includeFile);

            foreach ($patterns as $pattern) {
                // THE SAME $anchor the include file was judged against, not
                // `$this->repoRoot`. With an empty repo root the old expression
                // made `$srcPath` = `'' . '/' . $pattern` — an ABSOLUTE path — and
                // then refused it against an empty boundary, so every pattern
                // failed with a message reading `it leaves the repository root ()`.
                // Failing closed for a reason nobody can act on is still a defect:
                // a relative pattern from a relative include file means "relative
                // to the tree this process is standing in", and that is the tree
                // the gate above already established.
                $this->copyGlob($anchor, $worktreePath, $pattern);
            }
        }
    }

    /**
     * Resolve a pattern that may contain negations into a list of positive-only patterns.
     *
     * Negation patterns (lines starting with !) remove files from the result set.
     * This method expands a line containing ! patterns into individual positive patterns
     * after applying the negations.
     */
    private function resolveNegations(string $line, string $includeFile): array
    {
        $dir = dirname($includeFile);
        $positivePatterns = [];
        $negations = [];
        $parts = preg_split('/\s+/', $line);

        foreach ($parts as $part) {
            if ($part === '') {
                continue;
            }
            if (str_starts_with($part, '!')) {
                $negations[] = substr($part, 1);
            } else {
                $positivePatterns[] = $part;
            }
        }

        $result = [];
        foreach ($positivePatterns as $pattern) {
            $matched = $this->globAll($dir, $pattern);
            foreach ($matched as $file) {
                $isNegated = false;
                foreach ($negations as $neg) {
                    if ($this->matchesGlob($file, $neg, $dir)) {
                        $isNegated = true;
                        break;
                    }
                }
                if (!$isNegated) {
                    $result[] = $file;
                }
            }
        }

        return $result;
    }

    /**
     * Copy a single file or directory matching a glob pattern from src to dest.
     *
     * BOTH ENDS ARE BOUNDED, and the two checks are different questions rather
     * than one written twice:
     *
     *  - the SOURCE is judged by {@see \SugarCraft\Core\Util\PathJail::within()}, which resolves
     *    it — so a `..` pattern AND a pattern that reaches outside through a
     *    symlink inside the checkout are both refused;
     *  - the DESTINATION cannot be judged that way, because it does not exist
     *    yet and {@see \SugarCraft\Core\Util\PathJail} refuses what it cannot resolve. It is
     *    judged on the PATTERN instead ({@see patternStaysInside()}), which is
     *    the only part of the destination path a repository chose.
     *
     * The second is not redundant on today's call path — the source check
     * already refuses everything the destination check would — and that is
     * exactly why it is written: `within()` is a two-`realpath()` snapshot, so
     * "the source resolved inside" is a statement about the instant it was
     * computed, and the write happens later. A purely lexical guard on the one
     * attacker-chosen string has no such window.
     */
    private function copyGlob(string $srcRoot, string $destRoot, string $pattern): void
    {
        $srcPath = $srcRoot . '/' . $pattern;

        if (!\SugarCraft\Core\Util\PathJail::within($srcPath, $srcRoot) || !self::patternStaysInside($pattern)) {
            RuntimeNoticeSink::warn(Lang::t('agents.notice.include_pattern_refused', [
                'pattern' => $pattern,
                'source' =>
                // "the repository root (%s)" is what this said, and with no repo
                // root it printed `it leaves the repository root ()` — a refusal
                // naming an operand that is the empty string. Two things were wrong
                // and only one of them was the wording: the CALLER was passing
                // `$this->repoRoot` rather than the tree it had actually resolved
                // the include file against, so the empty case was reachable.
                //
                // NO `$srcRoot === ''` ARM HERE, deliberately. It would be a
                // message branch that cannot fire: this method is private with one
                // caller, and that caller has already refused the include file
                // against this same anchor — `\SugarCraft\Core\Util\PathJail::within($file, '')` is
                // false — so an empty root never reaches this line. An arm guarding
                // an unreachable state is the twin of the figure that travels
                // without its domain, and this round found three of those.
                $srcRoot,
                'dest' => $destRoot,
            ]));

            return;
        }

        if (is_dir($srcPath)) {
            $destPath = $destRoot . '/' . $pattern;
            if (!is_dir($destPath)) {
                mkdir($destPath, 0755, true);
            }
            $this->copyDirectory($srcPath, $destPath);
            return;
        }

        if (is_file($srcPath)) {
            $destPath = $destRoot . '/' . $pattern;
            $destDir = dirname($destPath);
            if (!is_dir($destDir)) {
                mkdir($destDir, 0755, true);
            }
            copy($srcPath, $destPath);
        }
    }

    /**
     * Can `<root>/<pattern>` name anything outside `<root>` on its spelling
     * alone?
     *
     * SEGMENT-WALKED rather than prefix-compared, and deliberately not routed
     * through {@see \SugarCraft\Core\Util\PathJail}: the path being judged is one that does not
     * exist yet, which that class refuses outright (see its doc-block's
     * `BashEscapeDenyHook` entry for the same trade made for the same reason).
     * It is also not a substring test — `str_contains($pattern, '..')` would
     * reject the legitimate `..dotfile` and `a..b/` — so `..` is only a
     * traversal when it is a whole SEGMENT.
     *
     * An absolute pattern is refused too, though today it merely produces the
     * unreachable `<root>//abs/path`: the guard is about what the string may
     * NAME, not about which concatenation bug currently defuses it.
     *
     * ABSOLUTENESS IS TESTED IN EVERY SPELLING THIS METHOD CLAIMS TO JUDGE, and
     * for one round it was not. The `str_replace('\\', '/')` above treats a
     * BACKSLASH as a separator, which is the method claiming the Windows domain;
     * the absoluteness test was `str_starts_with($pattern, '/')` alone, which is
     * the POSIX half of it. MEASURED, five shapes ALLOWED and one control refused:
     *
     *     \etc\passwd                 ALLOWED      /etc/passwd   refused
     *     \Windows\System32\x         ALLOWED
     *     C:\Users\victim\.ssh\id_rsa ALLOWED
     *     C:/Users/x                  ALLOWED
     *     \                           ALLOWED
     *
     * That is worse than a POSIX-only guard would be, because the doc-block
     * argument for this method's existence is that the LEXICAL guard is the
     * durable one — {@see \SugarCraft\Core\Util\PathJail::within()} is a two-`realpath()` snapshot
     * and the write happens later — so on Windows the durable guard was the
     * defeated one and the racy guard was carrying it alone. The drive-letter
     * predicate is the same one {@see \SugarCraft\Code\Support\HomeDirectory::owned()}
     * uses forty lines from here, deliberately spelled the same way.
     *
     * WHAT IT COSTS: a pattern whose first character is a backslash, or that
     * begins `X:/` or `X:\`, is refused on any host including POSIX ones, where
     * `\etc` is a legal (if perverse) relative filename. That is the trade a
     * lexical guard makes — it judges the STRING, not the host — and refusing a
     * filename nobody commits is cheaper than honouring an absolute path on the
     * host where it is one.
     *
     * WHAT STILL PASSES, stated because the shapes above were found by asking this
     * question of the previous revision: the DRIVE-RELATIVE spelling `C:x` (no
     * separator after the colon), which on Windows means "x relative to the
     * current directory ON DRIVE C" and so can denote a path outside the root.
     * It is measured ALLOWED here. It is left allowed rather than swept up by
     * widening the pattern to a bare `[A-Za-z]:` because the predicate is
     * deliberately the same one
     * {@see \SugarCraft\Code\Support\HomeDirectory::owned()} uses, and two
     * spellings of one absoluteness test is how the two drift. THE RESIDUAL IS
     * UNVERIFIED, not argued away: this host is POSIX, so whether
     * `<root>/C:x` reaches the drive-relative path or is rejected by the Windows
     * filesystem as a colon inside a component could not be driven here. It is a
     * negative result — an untested case — and not a claim of safety.
     */
    private static function patternStaysInside(string $pattern): bool
    {
        if ($pattern === ''
            || str_starts_with($pattern, '/')
            || str_starts_with($pattern, '\\')
            || preg_match('#^[A-Za-z]:[\\\\/]#', $pattern) === 1
        ) {
            return false;
        }

        $depth = 0;
        foreach (explode('/', str_replace('\\', '/', $pattern)) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }

            if ($segment === '..') {
                if (--$depth < 0) {
                    return false;
                }

                continue;
            }

            ++$depth;
        }

        return true;
    }

    /**
     * Recursively copy a directory's contents.
     */
    private function copyDirectory(string $src, string $dest): void
    {
        if (!is_dir($src)) {
            return;
        }

        if (!is_dir($dest)) {
            mkdir($dest, 0755, true);
        }

        $entries = @scandir($src);
        if ($entries === false) {
            return;
        }

        foreach (array_diff($entries, ['.', '..']) as $entry) {
            $srcPath = $src . '/' . $entry;
            $destPath = $dest . '/' . $entry;

            if (is_dir($srcPath)) {
                $this->copyDirectory($srcPath, $destPath);
            } else {
                copy($srcPath, $destPath);
            }
        }
    }

    /**
     * Get all files matching a glob pattern relative to a base directory.
     *
     * @return array<string> List of relative file paths.
     */
    private function globAll(string $baseDir, string $pattern): array
    {
        if (str_contains($pattern, '**')) {
            return $this->globRecursive($baseDir, $pattern);
        }

        $escaped = addcslashes($pattern, './');
        $escaped = str_replace(['\\?', '\\*'], ['?', '*'], $escaped);

        $fullPattern = $baseDir . '/' . $escaped;
        $matches = glob($fullPattern);

        return $matches === false ? [] : array_map(
            fn(string $m): string => ltrim(substr($m, strlen($baseDir) + 1), '/'),
            $matches,
        );
    }

    /**
     * Recursive glob for ** patterns.
     *
     * @return array<string> List of relative file paths.
     */
    private function globRecursive(string $baseDir, string $pattern): array
    {
        $results = [];
        $prefix = rtrim(substr($pattern, 0, strpos($pattern, '**')), '/');
        $suffix = ltrim(substr($pattern, strpos($pattern, '**') + 2), '/');

        $searchDir = $prefix === '' ? $baseDir : $baseDir . '/' . $prefix;
        if (!is_dir($searchDir)) {
            return [];
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($searchDir, \RecursiveDirectoryIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST,
        );

        foreach ($iterator as $file) {
            /** @var \SplFileInfo $file */
            if ($file->isDir()) {
                continue;
            }

            $relativePath = $file->getPathname();
            if ($prefix !== '') {
                $relativePath = substr($relativePath, strlen($baseDir) + 1);
            }

            if ($suffix !== '' && !$this->matchesGlob($relativePath, $suffix, $baseDir)) {
                continue;
            }

            if (str_starts_with($relativePath, './')) {
                $relativePath = substr($relativePath, 2);
            }

            $results[] = $relativePath;
        }

        return $results;
    }

    /**
     * Match a path against a glob pattern.
     */
    private function matchesGlob(string $path, string $pattern, string $baseDir): bool
    {
        if ($pattern === '*') {
            return !str_contains($path, '/');
        }

        if (str_ends_with($pattern, '/*')) {
            $dir = substr($pattern, 0, -2);
            return str_starts_with($path, $dir . '/') && !str_contains(substr($path, strlen($dir) + 1), '/');
        }

        if (str_ends_with($pattern, '/**')) {
            $prefix = substr($pattern, 0, -3);
            return str_starts_with($path, $prefix . '/');
        }

        return fnmatch($pattern, $path, FNM_PATHNAME);
    }

    // -------------------------------------------------------------------------
    // Cleanup policy
    // -------------------------------------------------------------------------

    /**
     * Determine whether a worktree has uncommitted changes.
     *
     * Uses `git status --porcelain` to detect any uncommitted modifications,
     * untracked files, or staged changes in the worktree.
     *
     * @param string $worktreePath Absolute path to the worktree.
     * @return bool True if the worktree has uncommitted changes, false otherwise.
     */
    public function worktreeHasUncommittedDiff(string $worktreePath): bool
    {
        if (!is_dir($worktreePath)) {
            return false;
        }

        // Spelled out: the repository's configuration can hide both.
        $result = $this->git($worktreePath)->run('status', '--porcelain', '--untracked-files=all', '--ignore-submodules=none');

        // A status that could not be read counts as dirty: the callers keep a
        // tree they cannot vouch for rather than delete work they never saw.
        return !$result['ok'] || trim($result['stdout']) !== '';
    }

    /**
     * The branch the worktree for $agentId was created on, or null when this
     * manager has no worktree for it.
     */
    public function branchOf(string $agentId): ?string
    {
        $this->loadRegistry();
        $branch = $this->registry[$agentId]['branch'] ?? null;

        return \is_string($branch) && $branch !== '' ? $branch : null;
    }

    /**
     * Whether removing the worktree for $agentId would lose or strand
     * something, or that cannot be ruled out ({@see WorktreeInspection}).
     */
    public function hasWork(string $agentId): bool
    {
        $this->loadRegistry();

        return $this->worktreeExists($agentId) && !$this->inspect($agentId)->isUnused();
    }

    /**
     * Remove the worktree for $agentId when nothing was made in it, and
     * answer true; leave it in place and answer false otherwise, so work is
     * never deleted on the way out (roadmap 4.9). A named worktree
     * ({@see markWorktreeNamed()}) is always left, and so is one another live
     * process is running or working in.
     *
     * @throws \RuntimeException when an unused worktree could not be removed
     */
    public function releaseIfUnused(string $agentId): bool
    {
        return $this->release($agentId)['released'];
    }

    /**
     * {@see releaseIfUnused()} for a caller that has to say what happened.
     *
     * `held` names why the tree stayed and `work` the part of it that is
     * somebody's work, both from the check and nothing beyond it; `rebuildable` names the
     * directories that went with a released tree, or will go with one that was
     * checked and stayed: they do not keep it, whatever was changed in them.
     *
     * @return array{released: bool, held: list<string>, work: list<string>, rebuildable: list<string>}
     *
     * @throws \RuntimeException when an unused worktree could not be removed
     */
    public function release(string $agentId): array
    {
        $kept = static fn (string ...$held): array => ['released' => false, 'held' => array_values($held), 'work' => [], 'rebuildable' => []];
        $this->loadRegistry();
        if (!$this->worktreeExists($agentId)) {
            return $kept();
        }
        try {
            $lock = $this->lockTree($agentId);
        } catch (\RuntimeException) {
            return $kept('another process checking it');
        }
        try {
            $this->loadRegistry();
            if (!$this->putBack($agentId)) {
                return $kept('files in two places: some are still in ' . $this->leavingPath($agentId));
            }
            $claimed = $this->claimedBy($agentId, $this->expandedBasePath . '/' . $agentId, besidesThisProcess: true);
            if ($claimed !== null) {
                return $kept($claimed);
            }
            $found = $this->inspect($agentId);
            if (!$found->isUnused()) {
                return ['held' => $found->reasonsToKeep(), 'work' => $found->work(), 'rebuildable' => $found->contents->rebuildable] + $kept();
            }

            return $this->removeInspected($agentId, besidesThisProcess: true, landed: false);
        } finally {
            fclose($lock);
        }
    }

    /**
     * The tree a resumed run left, ready to go on in and marked as in use:
     * its path, or null when nothing of it is left and a new one will do.
     *
     * A tree the sweep removed after setting files aside is made again at the
     * same place, on its branch or from the commit it stood on, and the files
     * go back to where they were.
     *
     * @throws \RuntimeException when the tree is there but cannot be used, or
     *         its files are kept but could not be put back — never a reason
     *         to start in an empty tree instead
     */
    public function reopen(string $agentId): ?string
    {
        if (!self::isScratchName($agentId)) {
            return null;
        }
        $path = $this->expandedBasePath . '/' . $agentId;
        $this->loadRegistry();
        clearstatcache();
        if (!$this->worktreeExists($agentId) && !$this->isOnDisk($agentId) && $this->setAsidePlaces($agentId) === []) {
            return null;
        }
        $lock = $this->lockTree($agentId);
        try {
            // Whatever held the lock may have changed the answer.
            $this->loadRegistry();
            clearstatcache();
            $places = $this->setAsidePlaces($agentId);
            $files = implode(' and ', array_map(static fn (string $place): string => $place . '/' . SetAsideFiles::DIRECTORY, array_filter($places, SetAsideFiles::holds(...))));
            if (!$this->putBack($agentId)) {
                throw new \RuntimeException(sprintf('its worktree is held aside at %s and could not be put back to %s', $this->leavingPath($agentId), $path));
            }
            if (!$this->worktreeExists($agentId) && file_exists($path)) {
                throw new \RuntimeException(sprintf('its worktree %s is there, but the list of worktrees does not name it, so its state is not known', $path));
            }
            if (!$this->worktreeExists($agentId) || !is_dir($path)) {
                if ($places === []) {
                    return null;
                }
                try {
                    $this->recreate($agentId, SetAsideFiles::note($places[0]));
                } catch (\RuntimeException $failure) {
                    if ($files === '') {
                        return null;
                    }

                    throw new \RuntimeException(sprintf(
                        'its worktree was cleaned up and could not be made again; the files from it are in %s: %s',
                        $files,
                        $failure->getMessage(),
                    ));
                }
            }
            // Also for a tree that is still there: a sweep that died halfway
            // left its files beside it.
            foreach ($places as $place) {
                if (!SetAsideFiles::restore($path, $place)) {
                    throw new \RuntimeException(sprintf(
                        'some files from its worktree %s could not be put back there; they are in %s',
                        $path,
                        $files,
                    ));
                }
            }
            $this->markRunning($agentId);

            return $path;
        } finally {
            fclose($lock);
        }
    }

    /**
     * The directories that went with $agentId's tree when it was cleaned up
     * and that no {@see reopen()} brings back.
     *
     * @return list<string>
     */
    public function goneWithTree(string $agentId): array
    {
        if (!self::isScratchName($agentId)) {
            return [];
        }
        $gone = [];
        foreach ($this->setAsidePlaces($agentId) as $place) {
            array_push($gone, ...(SetAsideFiles::note($place)['rebuildable'] ?? []));
        }

        // Still there when the clean-up was cut off.
        return array_values(array_filter($gone, fn (string $name): bool => !file_exists($this->expandedBasePath . '/' . $agentId . '/' . $name)));
    }

    /**
     * @param array{branch: string, tip: string, bytes: int, rebuildable: list<string>}|null $note
     */
    private function recreate(string $agentId, ?array $note): void
    {
        if ($note === null || preg_match('/^[0-9a-f]{40,64}$/', $note['tip']) !== 1 || $note['branch'] === '' || $note['branch'][0] === '-') {
            throw new \RuntimeException('nothing says which commit it stood on');
        }
        $path = $this->expandedBasePath . '/' . $agentId;
        $branch = $this->git($this->repoRoot)->run('rev-parse', '--verify', '--quiet', 'refs/heads/' . $note['branch'] . '^{commit}');
        $this->addWorktree($agentId, $note['branch'], $branch['ok'] ? [$path, $note['branch']] : ['-b', $note['branch'], $path, $note['tip']]);
        $this->resolveWorktreeInclude($path);
    }

    /**
     * Note that this process is running $agentId in its worktree, so nobody
     * else removes the tree while it lives. More than one process can be:
     * two sessions opened on the same `--worktree` name.
     *
     * @throws \RuntimeException When the registry cannot be written.
     */
    public function markRunning(string $agentId): void
    {
        $this->amend($agentId, static function (array $entry): array {
            $entry['runs'] = [...self::liveRuns($entry, besidesThisProcess: true), self::thisProcess()];
            unset($entry['end']);

            return $entry;
        });
    }

    /**
     * Note that this process no longer runs $agentId in its worktree, and how
     * the run ended. A tree whose run is not recorded as finished here is
     * never removed with anything in it.
     *
     * @throws \RuntimeException When the registry cannot be written.
     */
    public function markEnded(string $agentId, WorktreeRunEnd $end): void
    {
        $bytes = $end === WorktreeRunEnd::Continuing ? null : WorktreeFootprint::measure($this->expandedBasePath . '/' . $agentId);
        $this->amend($agentId, static function (array $entry) use ($end, $bytes): array {
            $entry['runs'] = self::liveRuns($entry, besidesThisProcess: true);
            $entry['end'] = $end->value;
            $entry['endedAt'] = (new \DateTimeImmutable())->format(\DateTimeImmutable::ATOM);
            if ($bytes !== null) {
                $entry['bytes'] = $bytes;
            }

            return $entry;
        });
    }

    /**
     * The disk space the kept worktrees and the files set aside from removed
     * ones take, as measured when each was left or first swept: a lower bound
     * that costs one directory check per tree.
     */
    public function keptBytes(): int
    {
        $total = 0;
        foreach ($this->registry as $agentId => $meta) {
            $bytes = $meta['bytes'] ?? null;
            if (\is_int($bytes) && is_dir($this->expandedBasePath . '/' . $agentId)) {
                $total += $bytes;
            }
        }
        foreach ([$this->setAsideBasePath(), $this->scratchBasePath()] as $base) {
            foreach (@scandir($base) ?: [] as $entry) {
                if (self::isScratchName($entry) && SetAsideFiles::holds($base . '/' . $entry)) {
                    $total += SetAsideFiles::note($base . '/' . $entry)['bytes'] ?? 0;
                }
            }
        }

        return $total;
    }

    /** The directory the worktrees are created under. */
    public function basePath(): string
    {
        return $this->expandedBasePath;
    }

    /**
     * Replace $agentId's registry entry, when it has one, with what $change
     * makes of it.
     *
     * @param \Closure(array<string, mixed>): array<string, mixed> $change
     */
    private function amend(string $agentId, \Closure $change): void
    {
        $this->saveRegistry(static function (array $registry) use ($agentId, $change): array {
            if (\is_array($registry[$agentId] ?? null)) {
                $registry[$agentId] = $change($registry[$agentId]);
            }

            return $registry;
        });
    }

    private function inspect(string $agentId, ?string $path = null): WorktreeInspection
    {
        $base = $this->registry[$agentId]['base'] ?? null;
        $branch = $this->registry[$agentId]['branch'] ?? null;

        return WorktreeInspection::of(
            $path ?? $this->expandedBasePath . '/' . $agentId,
            \is_string($branch) ? $branch : '',
            \is_string($base) ? $base : '',
            $this->repoRoot,
        );
    }

    /**
     * Hold $agentId's tree still: while the handle is open nobody else
     * releases it or goes on in it ({@see reopen()}). The kernel lets go when
     * the process dies, so a killed release blocks nothing — once the git call
     * it was in has ended as well: that child inherits the handle, because it
     * goes on deleting files after its parent was killed.
     *
     * @return resource
     *
     * @throws \RuntimeException when another process holds it for too long
     */
    private function lockTree(string $agentId)
    {
        $path = $this->expandedBasePath . '/' . self::LOCK_DIR . '/' . $agentId;
        if (!is_dir(\dirname($path)) && !@mkdir(\dirname($path), 0o700, true) && !is_dir(\dirname($path))) {
            throw new \RuntimeException(sprintf('%s could not be created', \dirname($path)));
        }
        do {
            // Without `e`, which would close it in the git children.
            $lock = @fopen($path, 'c');
            if ($lock === false) {
                throw new \RuntimeException(sprintf('%s could not be opened for locking', $path));
            }
            try {
                $this->flockTimed($lock, LOCK_EX, $path);
            } catch (\RuntimeException $failure) {
                fclose($lock);

                throw $failure;
            }
            // A release deletes the file with its tree. Whoever waited for it
            // then holds the lock of a file nobody else can find.
            clearstatcache(true, $path);
            $current = (@stat($path)['ino'] ?? null) === (fstat($lock)['ino'] ?? null);
        } while (!$current && fclose($lock));

        return $lock;
    }

    /** Where a release holds $agentId's tree while it looks at it for the last time. */
    private function leavingPath(string $agentId): string
    {
        return $this->expandedBasePath . '/' . self::LEAVING_DIR . '/' . $agentId;
    }

    /**
     * Remove a tree this process holds the lock of and found free to go, then
     * its branch when another ref holds the same commits.
     *
     * Looking and deleting cannot be one step, so the tree is first moved to a
     * place nobody knows and looked at again there: what was written until
     * then is seen, and what is written to the old path afterwards is not in
     * the way of the deletion. Anything found puts the tree back.
     *
     * @param bool $landed whether commits that are on the default branch may go too
     * @return array{released: bool, held: list<string>, work: list<string>, rebuildable: list<string>}
     *
     * @throws \RuntimeException when the tree could not be moved or removed
     */
    private function removeInspected(string $agentId, bool $besidesThisProcess, bool $landed): array
    {
        $path = $this->expandedBasePath . '/' . $agentId;
        $aside = $this->leavingPath($agentId);
        $this->moveTree($path, $aside);
        $gone = false;
        try {
            $this->loadRegistry();
            $found = $this->inspect($agentId, $aside);
            $claimed = $this->claimedBy($agentId, $aside, $besidesThisProcess)
                ?? (file_exists($path) ? 'files written to it while it was being removed' : null);
            $free = $found->isUnused() || ($landed && $found->hasLanded() && $found->contents->isEmpty());
            if ($claimed !== null || !$free) {
                return ['released' => false, 'held' => $claimed !== null ? [$claimed] : $found->reasonsToKeep(), 'work' => $found->work(), 'rebuildable' => $found->contents->rebuildable];
            }
            $branch = $this->registry[$agentId]['branch'] ?? '';
            $spare = $found->branchIsSpare();
            $this->removeTree($agentId, $aside);
            $gone = true;
        } finally {
            if (!$gone && !$this->putBack($agentId)) {
                throw new \RuntimeException(sprintf('it is held aside at %s and could not be put back', $aside));
            }
        }
        if ($spare && $found->tip !== null) {
            // With the inspected commit as the expected value: a branch that
            // moved since then stays.
            $this->git($this->repoRoot)->run('update-ref', '-d', 'refs/heads/' . $branch, $found->tip);
        }
        // Whoever still waits for the lock finds the file gone, and the entry.
        @unlink($this->expandedBasePath . '/' . self::LOCK_DIR . '/' . $agentId);
        clearstatcache(true, $path);

        return file_exists($path)
            ? ['released' => false, 'held' => ['files written to it while it was being removed'], 'work' => [], 'rebuildable' => []]
            : ['released' => true, 'held' => [], 'work' => [], 'rebuildable' => $found->contents->rebuildable];
    }

    /**
     * Move a tree and git's record of where it is.
     *
     * @throws \RuntimeException when it stayed where it was
     */
    private function moveTree(string $from, string $to): void
    {
        if (!is_dir(\dirname($to)) && !@mkdir(\dirname($to), 0o700, true) && !is_dir(\dirname($to))) {
            throw new \RuntimeException(sprintf('%s could not be created', \dirname($to)));
        }
        $moved = file_exists($to) ? null : $this->git($this->repoRoot)->withTimeout(self::GIT_ADD_TIMEOUT_SECONDS)->run('worktree', 'move', $from, $to);
        clearstatcache();
        // Git moves into a directory that appeared at $to, not over it.
        if ($moved === null || !$moved['ok'] || !file_exists($to . '/.git')) {
            throw new \RuntimeException(sprintf('%s could not be moved to %s%s', $from, $to, $moved === null ? ', where something is already' : ': ' . trim($moved['stderr'])));
        }
    }

    /**
     * Put a tree back that a release holds aside, one that was killed there
     * included; whether nothing is left aside.
     *
     * A release deletes only a tree nothing was made in, so files missing from
     * one that was cut off in the middle are the commit's and come from there.
     */
    private function putBack(string $agentId): bool
    {
        $path = $this->expandedBasePath . '/' . $agentId;
        $aside = $this->leavingPath($agentId);
        clearstatcache();
        if (!is_dir($aside)) {
            return true;
        }
        // A kill can hit between any two steps: the link to the repository may
        // be deleted, or git may not have noted the move yet.
        $this->git($this->repoRoot)->run('worktree', 'repair', $aside);
        $git = $this->git($aside);
        $top = $git->run('rev-parse', '--show-toplevel');
        $missing = $git->run('ls-files', '--deleted', '-z');
        // Without its link to the repository, git answers for the checkout around it.
        if (!$top['ok'] || realpath(trim($top['stdout'])) !== realpath($aside) || !$missing['ok']
            || ($missing['stdout'] !== '' && !$git->withTimeout(self::GIT_ADD_TIMEOUT_SECONDS)->runWithInput($missing['stdout'], 'checkout-index', '-z', '--stdin')['ok'])
        ) {
            return false;
        }
        // Written to the old path in the meantime, by a process that knows it.
        if (file_exists($path) && !SetAsideFiles::moveInto($path, $aside)) {
            return false;
        }
        try {
            $this->moveTree($aside, $path);
        } catch (\RuntimeException) {
            return false;
        }

        return true;
    }

    /** Who keeps $agentId's tree at $path from going whatever is in it, or null. */
    private function claimedBy(string $agentId, string $path, bool $besidesThisProcess): ?string
    {
        return match (true) {
            ($this->registry[$agentId]['named'] ?? false) === true => 'a name of its own',
            $this->inUse($agentId, $besidesThisProcess), self::holdsAProcess($path) => 'another process working in it',
            default => null,
        };
    }

    /**
     * The sweep's release of one stale tree: unused, or left by a finished run
     * whose commits landed, its other files set aside first.
     */
    private function releaseStale(string $agentId, \DateTimeImmutable $cutoff): bool
    {
        $lock = $this->lockTree($agentId);
        try {
            // As it is on disk now: another process may have named the tree
            // or gone on in it since this instance loaded.
            $this->loadRegistry();
            if (!$this->putBack($agentId) || !$this->isStale($agentId, $cutoff)) {
                return false;
            }
            $path = $this->expandedBasePath . '/' . $agentId;
            // Left by a sweep that died halfway; what is in the tree decides.
            foreach ($this->setAsidePlaces($agentId) as $place) {
                if (!SetAsideFiles::restore($path, $place)) {
                    return false;
                }
            }
            $found = $this->inspect($agentId);
            $landed = ($this->registry[$agentId]['end'] ?? null) === WorktreeRunEnd::Finished->value && $found->hasLanded();
            if (!$found->isUnused() && !$landed) {
                return false;
            }
            if ($found->isUnused() && $found->contents->rebuildable === []) {
                return $this->removeInspected($agentId, besidesThisProcess: false, landed: false)['released'];
            }
            $files = [...$found->contents->untracked, ...$found->contents->ignored];
            $place = $this->setAsideBasePath() . '/' . $agentId;
            if (!SetAsideFiles::move($path, $files, $place, $this->branchOf($agentId) ?? '', (string) $found->tip, $found->contents->rebuildable)) {
                return false;
            }
            $removed = false;
            try {
                $removed = $this->removeInspected($agentId, besidesThisProcess: false, landed: $landed)['released'];
            } finally {
                if (!$removed && is_dir($path)) {
                    SetAsideFiles::restore($path, $place);
                }
            }

            return $removed;
        } finally {
            fclose($lock);
        }
    }

    /** Whether $agentId's tree is unnamed, past $cutoff and used by nobody. */
    private function isStale(string $agentId, \DateTimeImmutable $cutoff): bool
    {
        $meta = $this->registry[$agentId] ?? null;
        if (!\is_array($meta)) {
            return false;
        }
        // The later of the two: a run resumed yesterday is not stale because
        // its tree is old.
        foreach (['createdAt', 'endedAt'] as $field) {
            $at = \DateTimeImmutable::createFromFormat(\DateTimeImmutable::ATOM, (string) ($meta[$field] ?? ''));
            if (($at === false && $field === 'createdAt') || ($at !== false && $at > $cutoff)) {
                return false;
            }
        }

        return $this->claimedBy($agentId, $this->expandedBasePath . '/' . $agentId, besidesThisProcess: false) === null;
    }

    private function inUse(string $agentId, bool $besidesThisProcess = false): bool
    {
        return self::liveRuns($this->registry[$agentId] ?? [], $besidesThisProcess) !== [];
    }

    /**
     * The recorded runs in a tree whose process still lives.
     *
     * @param array<string, mixed> $entry
     * @return list<array{pid: int, start: ?int}>
     */
    private static function liveRuns(array $entry, bool $besidesThisProcess = false): array
    {
        $live = [];
        foreach (\is_array($entry['runs'] ?? null) ? $entry['runs'] : [] as $run) {
            if (!\is_array($run) || !\is_int($run['pid'] ?? null) || ($besidesThisProcess && $run['pid'] === getmypid())) {
                continue;
            }
            $start = \is_int($run['start'] ?? null) ? $run['start'] : null;
            if (Daemonize::isSameProcess($run['pid'], $start)) {
                $live[] = ['pid' => $run['pid'], 'start' => $start];
            }
        }

        return $live;
    }

    /** @return array{pid: int, start: ?int} */
    private static function thisProcess(): array
    {
        $pid = (int) getmypid();

        return ['pid' => $pid, 'start' => Daemonize::startTime($pid)];
    }

    /**
     * Whether some process works in $path: a server a run left behind, a
     * shell the user opened there. Known on Linux only, and only for
     * processes whose directory this user may read.
     */
    private static function holdsAProcess(string $path): bool
    {
        $real = realpath($path);
        foreach ($real === false ? [] : (glob('/proc/[0-9]*/cwd', \GLOB_NOSORT) ?: []) as $link) {
            $cwd = @readlink($link);
            if ($cwd !== false && ($cwd === $real || PathJail::below($cwd, $real))) {
                return true;
            }
        }

        return false;
    }

    /** The directory, under the worktree base, of the lock files {@see lockTree()} takes. */
    private const LOCK_DIR = '.locks';

    /** The directory, under the worktree base, a tree is held in on its way out ({@see removeInspected()}). */
    private const LEAVING_DIR = '.leaving';

    /**
     * The directory, under the worktree base, that holds every isolated run's
     * private scratch directory. A dot name, so it can never collide with an
     * agent id (ids carry no leading dot) and is skipped by the registry walk.
     */
    public const SCRATCH_DIR = '.scratch';

    /**
     * The directory every run's scratch directory sits under,
     * `<base>/.scratch` — whether or not it exists yet. The launch lists it
     * as a read-only root for the parent's file tools when the worktrees
     * base lies outside the project, so a result naming a scratch file can
     * be Read there.
     */
    public function scratchBasePath(): string
    {
        return $this->expandedBasePath . '/' . self::SCRATCH_DIR;
    }

    /**
     * The directory, under the worktree base, that holds the files set aside
     * from removed worktrees. Not with the scratch directories: versions that
     * know nothing of such files delete everything in there by its age.
     */
    public const SET_ASIDE_DIR = '.set-aside';

    /**
     * `<base>/.set-aside`, whether or not it exists yet: one directory per run
     * whose tree was removed ({@see SetAsideFiles}).
     */
    public function setAsideBasePath(): string
    {
        return $this->expandedBasePath . '/' . self::SET_ASIDE_DIR;
    }

    /**
     * Where something is set aside from $agentId's tree. The first version
     * that did so put it into the run's scratch directory, and what is still
     * there is found as well.
     *
     * @return list<string>
     */
    private function setAsidePlaces(string $agentId): array
    {
        return array_values(array_filter(
            [$this->setAsideBasePath() . '/' . $agentId, $this->scratchBasePath() . '/' . $agentId],
            static fn (string $place): bool => SetAsideFiles::holds($place) || SetAsideFiles::note($place) !== null,
        ));
    }

    /**
     * Drop the notes about removed trees that nothing else was kept from and
     * whose run nobody resumed since $cutoff. Files that were set aside, and
     * the note that says where they belong, stay.
     */
    private function sweepSetAsideNotes(\DateTimeImmutable $cutoff): void
    {
        foreach (@scandir($this->setAsideBasePath()) ?: [] as $entry) {
            $place = $this->setAsideBasePath() . '/' . $entry;
            if (self::isScratchName($entry) && !SetAsideFiles::holds($place) && !$this->isOnDisk($entry)
                && (SetAsideFiles::notedAt($place) ?? \PHP_INT_MAX) < $cutoff->getTimestamp()
            ) {
                SetAsideFiles::forget($place);
            }
        }
    }

    /**
     * The private scratch directory of $agentId's isolated run, created on
     * demand (mode 0700): `<base>/.scratch/<agentId>`.
     *
     * It sits BESIDE the worktree, not inside it, on purpose. A run that made
     * no commits has its worktree removed on the way out
     * ({@see releaseIfUnused()}), and a reviewer's verdict file written inside
     * the tree went with it. A scratch file is also not part of the tree's
     * `git status`, so it never keeps an otherwise unused tree alive.
     *
     * @throws \InvalidArgumentException on an id that is not one plain name
     * @throws \RuntimeException when the directory cannot be created
     */
    public function scratchPath(string $agentId): string
    {
        if (!self::isScratchName($agentId)) {
            throw new \InvalidArgumentException('Agent ID must be one plain name: non-empty, not starting with a dot, with no slash, backslash or NUL.');
        }
        $dir = $this->expandedBasePath . '/' . self::SCRATCH_DIR . '/' . $agentId;
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new \RuntimeException(sprintf('Scratch directory for agent "%s" could not be created at %s.', $agentId, $dir));
        }
        $ignore = $this->expandedBasePath . '/.gitignore';
        if (!file_exists($ignore)) {
            @file_put_contents($ignore, "*\n");
        }

        $real = realpath($dir);

        return $real === false ? $dir : $real;
    }

    /**
     * {@see scratchPath()} for a run this session starts or goes on with: its
     * files stay for as long as the session is open.
     *
     * @throws \InvalidArgumentException on an id that is not one plain name
     * @throws \RuntimeException when the directory cannot be created
     */
    public function scratchForRun(string $agentId): string
    {
        $scratch = $this->scratchPath($agentId);
        ScratchSessions::note($this->scratchSessionsPath($agentId));

        return $scratch;
    }

    private function scratchSessionsPath(string $agentId): string
    {
        return $this->scratchBasePath() . '/' . ScratchSessions::DIRECTORY . '/' . $agentId;
    }

    /**
     * What is in $agentId's scratch directory, and when the sweep may delete
     * it: the cleanup period after the newest of them.
     *
     * @return array{files: list<string>, expires: \DateTimeImmutable}
     */
    public function scratchLeft(string $agentId): array
    {
        $left = self::scratchContents($this->scratchBasePath() . '/' . $agentId);

        return [
            'files' => $left['files'],
            'expires' => (new \DateTimeImmutable())->setTimestamp($left['newest'])->modify("+{$this->config->worktreeCleanupPeriodDays} days"),
        ];
    }

    /**
     * Remove $agentId's scratch directory when it holds nothing, and answer
     * whether it is gone. A directory with files in it is kept: those are
     * the run's notes or verdict, and the result names where they are.
     */
    public function releaseScratchIfEmpty(string $agentId): bool
    {
        if (!self::isScratchName($agentId)) {
            return false;
        }
        $dir = $this->expandedBasePath . '/' . self::SCRATCH_DIR . '/' . $agentId;
        if (!is_dir($dir)) {
            return true;
        }
        $entries = @scandir($dir);
        if ($entries === false || array_diff($entries, ['.', '..']) !== []) {
            return false;
        }
        @unlink($this->scratchSessionsPath($agentId));

        return @rmdir($dir);
    }

    /**
     * Whether $agentId can name one scratch directory: a single plain path
     * segment. A leading dot is refused as well as `..`: `.` would make the
     * whole scratch base one run's scratch (and its TMPDIR), and dot names
     * are this directory's own, never an agent id.
     */
    private static function isScratchName(string $agentId): bool
    {
        return $agentId !== ''
            && !str_starts_with($agentId, '.')
            && strpbrk($agentId, "/\\\0") === false;
    }

    /**
     * Remove the scratch directories whose run's worktree is gone and that
     * nothing has touched since $cutoff — the scratch half of
     * {@see cleanupStaleWorktrees()}. A scratch whose agent still holds a
     * registered worktree (a kept tree a resume will continue in, or a run
     * still going) is never swept, whatever its age, so a resumed run finds
     * its notes. Neither is one whose session is still open
     * ({@see ScratchSessions}), nor one that holds files set aside from a
     * removed worktree by an earlier version ({@see setAsidePlaces()}): they
     * are the only copy.
     * Files inside the others are deleted with their directory, as the run
     * and whoever read its result were told.
     */
    private function sweepStaleScratch(\DateTimeImmutable $cutoff): void
    {
        $base = $this->expandedBasePath . '/' . self::SCRATCH_DIR;
        foreach (@scandir($base) ?: [] as $entry) {
            $dir = $base . '/' . $entry;
            // On disk as well as listed: a list that was lost names nothing.
            if (!self::isScratchName($entry) || isset($this->registry[$entry]) || $this->isOnDisk($entry) || is_link($dir) || !is_dir($dir) || SetAsideFiles::holds($dir)) {
                continue;
            }
            $contents = self::scratchContents($dir);
            if (!$contents['complete'] || $contents['newest'] >= $cutoff->getTimestamp() || ScratchSessions::open($this->scratchSessionsPath($entry)) !== []) {
                continue;
            }
            foreach ($contents['entries'] as $file) {
                $file->isDir() && !$file->isLink() ? @rmdir($file->getPathname()) : @unlink($file->getPathname());
            }
            @rmdir($dir);
        }
        foreach (@scandir($base . '/' . ScratchSessions::DIRECTORY) ?: [] as $entry) {
            if (self::isScratchName($entry) && !is_dir($base . '/' . $entry)) {
                @unlink($this->scratchSessionsPath($entry));
            }
        }
    }

    /**
     * Everything below $dir, deepest first, with the names of the files and
     * the time of the newest entry; `complete` is false when a directory
     * could not be read.
     *
     * @return array{entries: list<\SplFileInfo>, files: list<string>, newest: int, complete: bool}
     */
    private static function scratchContents(string $dir): array
    {
        $found = ['entries' => [], 'files' => [], 'newest' => (int) @filemtime($dir), 'complete' => is_readable($dir)];
        if (!$found['complete']) {
            return $found;
        }
        $entries = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
            \RecursiveIteratorIterator::CATCH_GET_CHILD,
        );
        foreach ($entries as $entry) {
            /** @var \SplFileInfo $entry */
            $isDir = $entry->isDir() && !$entry->isLink();
            $found['entries'][] = $entry;
            // lstat: a link whose target is gone has no getMTime().
            $found['newest'] = max($found['newest'], (int) (@lstat($entry->getPathname())['mtime'] ?? 0));
            $found['complete'] = $found['complete'] && (!$isDir || $entry->isReadable());
            if (!$isDir || !$entry->isReadable()) {
                $found['files'][] = substr($entry->getPathname(), \strlen($dir) + 1);
            }
        }
        sort($found['files']);

        return $found;
    }

    /**
     * A bounded git runner in $cwd — the repository root, else the process's
     * own directory, which is what `git` without `-C` used to run in.
     */
    private function git(string $cwd): GitRunner
    {
        return GitRunner::new($cwd !== '' ? $cwd : (getcwd() ?: '.'));
    }

    /**
     * Remove stale worktrees older than the configured cleanup period.
     *
     * Implements the two-tier cleanup policy:
     *
     * 1. **Named worktrees** (created for explicit human sessions) are NEVER
     *    removed automatically — they are always preserved regardless of age.
     *
     * 2. **Unnamed (ephemeral) worktrees** are removed when nothing was made
     *    in them ({@see WorktreeInspection::isUnused()}). Directories a
     *    command can build again do not keep them, and are noted for a resume.
     *
     * 3. One whose run is recorded as finished ({@see markEnded()}) also goes
     *    when its commits have landed on the default branch. Its untracked and
     *    ignored files are set aside first ({@see SetAsideFiles}); more than
     *    fits there keeps the tree. A run that stopped short, or an entry that
     *    says nothing about how it ended, keeps it too.
     *
     * A tree somebody works in is left alone, and a branch goes only when
     * another one, or a tag, holds its commits.
     *
     * Scratch directories ({@see scratchPath()}) whose run no longer holds a
     * registered worktree and that are untouched for the period are removed
     * by the same sweep, after the trees; they are not counted in the return
     * value.
     *
     * This method performs a periodic sweep and is typically called at startup
     * or by a background timer. It does not affect worktrees that are still active.
     *
     * @param int $days Worktrees older than this many days are considered stale. Defaults to config value.
     * @return int The number of worktrees actually removed.
     */
    public function cleanupStaleWorktrees(int $days = 0): int
    {
        if ($days <= 0) {
            $days = $this->config->worktreeCleanupPeriodDays;
        }

        $cutoff = (new \DateTimeImmutable())->modify("-{$days} days");
        $removed = 0;

        foreach (array_keys($this->registry) as $agentId) {
            $agentId = (string) $agentId;
            if (!$this->isOnDisk($agentId) || !$this->isStale($agentId, $cutoff)) {
                continue;
            }

            try {
                if ($this->releaseStale($agentId, $cutoff)) {
                    $removed++;
                }
            } catch (\Throwable $e) {
                // This skip used to be SILENT, and silence here has a
                // specific cost — a total-failure sweep answers 0, the exact
                // number a nothing-to-do sweep answers, so the caller cannot
                // tell "no stale trees" from "every removal failed". The
                // git-refusal case already warns: removeWorktree() routes
                // through the seam before it throws. The narrow case this
                // catch owns is the silent-success refusal — git exits 0, the directory
                // survives, the registry entry stands: a thing the caller
                // asked removed and did not get, which belongs on the
                // transcript and not only inside a returned count.
                RuntimeNoticeSink::warn(
                    Lang::t('agents.notice.stale_cleanup_skipped', ['agent' => $agentId, 'reason' => $e->getMessage()]),
                    Lang::t('agents.notice.stale_cleanup_skipped.detail'),
                );
            }
        }
        // After the trees: a stale tree removed just now frees its scratch
        // in the same sweep.
        $this->sweepStaleScratch($cutoff);
        $this->sweepSetAsideNotes($cutoff);
        $this->measureKept();

        return $removed;
    }

    /** Seconds a sweep may spend measuring trees nobody measured yet. */
    private const MEASURE_SECONDS = 2.0;

    /**
     * Measure kept trees that carry no figure yet — those left before it was
     * recorded, or by a process that died — a few per sweep, since a sweep
     * runs while somebody waits for a run to start.
     */
    private function measureKept(): void
    {
        $until = microtime(true) + self::MEASURE_SECONDS;
        foreach ($this->registry as $agentId => $meta) {
            $path = $this->expandedBasePath . '/' . $agentId;
            if (isset($meta['bytes']) || self::liveRuns($meta) !== [] || !is_dir($path)) {
                continue;
            }
            $bytes = WorktreeFootprint::measure($path);
            $this->amend((string) $agentId, static fn (array $entry): array => ['bytes' => $bytes] + $entry);
            if (microtime(true) >= $until) {
                return;
            }
        }
    }

    /**
     * Minimum time between two real cleanupStaleWorktrees() sweeps triggered
     * via sweepIfDue(), in seconds.
     */
    private const SWEEP_INTERVAL_SECONDS = 3600;

    /**
     * Run a cleanup sweep, but only if the last one is more than
     * SWEEP_INTERVAL_SECONDS old (or there has never been one).
     *
     * cleanupStaleWorktrees() previously had no real caller anywhere in the
     * codebase — this gives it one cheap-to-call entry point (a single
     * filemtime-style check on most calls) so Team::claimTask() can invoke it
     * on every claim without doing a full sweep every time.
     *
     * @return int The number of worktrees removed, or 0 if the sweep was skipped.
     */
    public function sweepIfDue(): int
    {
        $marker = $this->expandedBasePath . '/.last-sweep';
        $now = time();

        if (file_exists($marker)) {
            $lastSweep = (int) file_get_contents($marker);
            if (($now - $lastSweep) < self::SWEEP_INTERVAL_SECONDS) {
                return 0;
            }
        }

        if (!is_dir($this->expandedBasePath)) {
            mkdir($this->expandedBasePath, 0755, true);
        }
        file_put_contents($marker, (string) $now, LOCK_EX);

        return $this->cleanupStaleWorktrees();
    }

    /**
     * Mark a worktree as "named" (created for an explicit human session).
     *
     * Named worktrees are never removed automatically by cleanupStaleWorktrees().
     * This is called by P3.S3 after createWorktree() returns to set the named flag.
     *
     * @param string $agentId The agent whose worktree should be marked.
     * @throws \InvalidArgumentException When agentId is empty or contains path traversal.
     * @throws \RuntimeException When the worktree does not exist.
     */
    public function markWorktreeNamed(string $agentId): void
    {
        if ($agentId === '') {
            throw new \InvalidArgumentException('Agent ID must not be empty.');
        }

        if (str_contains($agentId, '..') || str_contains($agentId, '/') || str_contains($agentId, '\\')) {
            throw new \InvalidArgumentException(
                'Agent ID must not contain path traversal sequences, slashes, or backslashes.',
            );
        }

        if (!$this->worktreeExists($agentId)) {
            throw new \RuntimeException(
                sprintf('Worktree for agent "%s" does not exist.', $agentId),
            );
        }

        $this->saveRegistry(static function (array $registry) use ($agentId): array {
            if (isset($registry[$agentId]) && \is_array($registry[$agentId])) {
                $registry[$agentId]['named'] = true;
            }

            return $registry;
        });
    }

    // -------------------------------------------------------------------------
    // Internal helpers
    // -------------------------------------------------------------------------

    /**
     * Check whether a worktree is registered for the given agent.
     */
    private function worktreeExists(string $agentId): bool
    {
        return isset($this->registry[$agentId]);
    }

    /**
     * Expand ~ to the server's HOME directory and validate the path.
     *
     * @param string $path A path that may begin with ~ (will be expanded).
     * @return string The expanded, absolute path.
     */
    private function expandPath(string $path): string
    {
        $envOverride = self::worktreesDirOverride();
        if ($envOverride !== null) {
            $path = $envOverride;
        }

        if (str_contains($path, '..')) {
            throw new \InvalidArgumentException(
                sprintf('Path must not contain "..": %s', $path),
            );
        }

        if (str_starts_with($path, '~/')) {
            $home = HomeDirectory::path();
            $path = $home . '/' . substr($path, 2);
        }

        // A relative base is the REPOSITORY'S, not the process's (roadmap
        // 4.9): `git worktree add` runs in the repository root, so a path
        // left relative to the CWD named one directory to git and another to
        // every is_dir() here whenever the two differed (`--root <lib>`).
        // A drive-anchored base (`C:\worktrees` from CANDY_CODE_WORKTREES_DIR)
        // is already absolute: prefixing the root made `F:\repo/C:\worktrees`.
        $absolute = str_starts_with($path, '/')
            || (\DIRECTORY_SEPARATOR === '\\' && \SugarCraft\Core\Util\WindowsPath::isAbsolute($path));
        if ($this->repoRoot !== '' && !$absolute) {
            $path = rtrim($this->repoRoot, '/') . '/' . $path;
        }

        return $path;
    }

    /**
     * The base-path override from the environment, or null when unset/empty.
     *
     * The canonical name is CANDY_CODE_WORKTREES_DIR. The pre-rename
     * spellings `SUGARCRUSH_WORKTREES_DIR` and its underscore variant // @rename-keep
     * `SUGAR_CRUSH_WORKTREES_DIR` (one of only two app variables that ever // @rename-keep
     * carried the underscore after SUGAR, Phase 4 item 4) keep
     * working — bin/candy-code folds the old prefixes onto CANDY_CODE_* via
     * LegacyEnv, and this reader accepts all three shapes directly so an
     * existing export never silently relocates every agent worktree back to
     * the config default; the canonical name wins when several are set.
     *
     * No deprecation warning is emitted: the only caller runs inside the
     * constructor, and the interactive TUI owns the terminal by then — a
     * stray STDERR line there corrupts the frame rather than informing anyone.
     */
    private static function worktreesDirOverride(): ?string
    {
        foreach (['CANDY_CODE_WORKTREES_DIR', 'SUGARCRUSH_WORKTREES_DIR', 'SUGAR_CRUSH_WORKTREES_DIR'] as $name) { // @rename-keep legacy dual-read
            $value = getenv($name);
            if (is_string($value) && $value !== '') {
                return $value;
            }
        }

        return null;
    }

    /**
     * Load the worktree registry from disk.
     */
    private function loadRegistry(): void
    {
        // Before anything of this package is in the directory there is nothing
        // to wait for, and no lock file to leave in it.
        if (!file_exists($this->registryPath)) {
            $this->registry = [];

            return;
        }

        // Bounded, loud wait. Failing OPEN to an empty registry on a
        // timeout would let the next saveRegistry() drop a live contender's
        // entries — a lost update dressed as a read — so a timeout throws.
        // One that cannot be read holds nothing for this instance to act on;
        // saveRegistry() is where that must not pass for an empty one.
        $this->withRegistry(LOCK_SH, function (?string $content): void {
            $this->registry = self::decodeRegistry($content) ?? [];
        });
    }

    /**
     * The entries in $content, or null when it is not a registry: empty, cut
     * off or not JSON. No file at all is a registry without entries.
     *
     * @return array<string, mixed>|null
     */
    private static function decodeRegistry(?string $content): ?array
    {
        $entries = $content === null ? [] : json_decode($content, true);

        return \is_array($entries) ? $entries : null;
    }

    /**
     * @throws \RuntimeException when there is a registry file that names nothing
     *         readable: a list written over it would drop trees that exist
     */
    private function requireReadableRegistry(?string $content): array
    {
        return self::decodeRegistry($content) ?? throw new \RuntimeException(sprintf(
            'the list of worktrees %s is empty or damaged and was left as it is; move it away to start a new one (the worktrees beside it stay, but are no longer listed)',
            $this->registryPath,
        ));
    }

    /**
     * Apply $change to the registry AS IT IS ON DISK, under the exclusive
     * lock, and keep the result as this instance's view (roadmap 4.9).
     *
     * READ-MODIFY-WRITE, NOT A WRITE OF THIS INSTANCE'S COPY. Every isolated
     * delegation now creates and removes a worktree, and parallel `Task`
     * members do it from forked children, each holding the registry as it
     * stood when its process loaded it. Writing that copy back whole let the
     * last writer drop every entry a contender added in between — a worktree
     * on disk the registry no longer knew, so never cleaned up. The lock now
     * spans the read, the change and the write.
     *
     * @param \Closure(array<string, mixed>): array<string, mixed> $change
     *
     * @throws \RuntimeException When the file cannot be written, or holds
     *         something that is not a registry.
     */
    private function saveRegistry(\Closure $change): void
    {
        $dir = dirname($this->registryPath);
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        $this->withRegistry(LOCK_EX, function (?string $content) use ($change): void {
            $changed = $change($this->requireReadableRegistry($content));

            // Whole or not at all: emptied first and then written, a full disk
            // left it empty, and no kept tree could be found again.
            AtomicFileWriter::write($this->registryPath, json_encode($changed, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
            $this->registry = $changed;
        });
    }

    /**
     * Run $do with the registry's content, null when there is no file, while
     * nobody else can change it.
     *
     * Two locks, always in this order. The first is on a file of its own,
     * because a write here replaces the registry and a lock on it stays behind
     * with the old one. The second is on the registry itself: versions before
     * the separate file lock only that, and empty it before they write. It is
     * opened under the first lock, so nobody who replaces the file can take
     * the name away from the one that is locked.
     *
     * @param \Closure(?string): void $do
     *
     * @throws \RuntimeException when another process holds one for too long, or
     *         the registry cannot be opened to be changed
     */
    private function withRegistry(int $flags, \Closure $do): void
    {
        $path = $this->registryPath;
        $changes = $flags === LOCK_EX;
        // Where no lock file can be made nobody can write either.
        $own = $this->lockFile($path . '.lock', 'c', $flags);
        $registry = false;
        try {
            clearstatcache(true, $path);
            $exists = is_file($path);
            // Windows does not replace a file that is open.
            $lockable = $exists && \DIRECTORY_SEPARATOR === '/';
            $registry = $lockable ? $this->lockFile($path, $changes ? 'r+' : 'r', $flags) : false;
            if ($changes && ($own === false || ($lockable && $registry === false))) {
                throw new \RuntimeException(sprintf('Failed to write registry to "%s".', $path));
            }
            $do($exists ? (string) ($registry !== false ? stream_get_contents($registry) : @file_get_contents($path)) : null);
        } finally {
            foreach ([$registry, $own] as $lock) {
                if ($lock !== false) {
                    fclose($lock);
                }
            }
        }
    }

    /**
     * @return resource|false false when $path cannot be opened
     *
     * @throws \RuntimeException when another process holds the lock for too long
     */
    private function lockFile(string $path, string $mode, int $flags): mixed
    {
        $lock = @fopen($path, $mode);
        if ($lock === false) {
            return false;
        }
        try {
            $this->flockTimed($lock, $flags, $path);
        } catch (\RuntimeException $failure) {
            fclose($lock);

            throw $failure;
        }

        return $lock;
    }

    /**
     * How long a flock() here may block before it fails diagnosably.
     *
     * Same discipline as {@see TaskList::flockTimed()} for the same reason:
     * an unbounded LOCK_SH/LOCK_EX on the shared registry is a hang shaped
     * like concurrency, and the message must name the contended path.
     */
    private function flockTimed(mixed $fp, int $flags, string $what): void
    {
        // Delegates to the package's single bounded-lock implementation
        // — the byte-identical twin of TaskList's former copy. The only drift
        // settled: the helper suppresses the refused LOCK_NB warning (an
        // expected poll, not a diagnostic) and keeps the same throw doctrine.
        TimedFileLock::acquire($fp, $flags, $what, $this->lockWaitSeconds);
    }

    /** Default bounded-lock wait; matches TaskList's SQLite busyTimeout in ms. */
    private const DEFAULT_LOCK_WAIT_SECONDS = 5.0;

    private float $lockWaitSeconds = self::DEFAULT_LOCK_WAIT_SECONDS;

    /** Test seam: shrink the bounded wait so a timeout is fast to prove. */
    public function setLockWaitSecondsForTesting(float $seconds): void
    {
        $this->lockWaitSeconds = $seconds;
    }
}
