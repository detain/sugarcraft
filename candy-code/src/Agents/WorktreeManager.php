<?php

declare(strict_types=1);

namespace SugarCraft\Code\Agents;

use SugarCraft\Code\Diagnostics\RuntimeNoticeSink;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Support\Daemonize;
use SugarCraft\Code\Support\HomeDirectory;
use SugarCraft\Code\Support\SafeDelete;
use SugarCraft\Code\Support\TimedFileLock;
use SugarCraft\Code\Workspace\GitRunner;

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
 *     {basePath}/.registry.json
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
 *  - {@see removeWorktree()}'s `git worktree remove` failure: this one LOOKS
 *    like a recovery, because the directory is force-removed below and — WHEN
 *    THAT SUCCEEDS — the registry entry is dropped and the method returns
 *    normally. WHAT THIS BULLET USED TO SAY was that the entry is dropped and
 *    the method returns normally, full stop; WHAT IS TRUE NOW is that
 *    {@see removeDirectory()} reports whether the tree actually went, and a
 *    tree still on disk keeps its registry entry and throws. WHY THE BULLET
 *    STILL EARNS ITS PLACE, and why this site is still on the seam: the case it
 *    describes is the one where the fallback SUCCEEDS, which is the common one
 *    and still returns normally. It is not a recovery,
 *    and the difference was MEASURED rather than argued (git 2.43.0, Linux
 *    6.8, this box): with the worktree directory removed behind git's back,
 *    `git worktree list` still reports the path as `prunable`, and a later
 *    `git worktree add` at the SAME path — which is what the next
 *    `createWorktree()` for that agent id runs — fails with
 *    `fatal: '<path>' is a missing but already registered worktree`. So the
 *    removal did not complete, and its consequence is that the next creation
 *    for that agent is refused. The caller is told nothing today unless it
 *    reads fd 2.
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
 * also builds one, only to read {@see scratchBasePath()}: it creates,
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
        $this->expandedBasePath = $this->expandPath($this->config->basePath);
        $this->registryPath = $this->expandedBasePath . '/.registry.json';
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

        // Create the worktree via git - use -b to create and checkout the new
        // branch atomically. Through GitRunner, the package's bounded spawn:
        // the inherited GIT_DIR family is scrubbed, the repository's hooks do
        // not run, and the child is accounted for (roadmap 4.9).
        $result = $this->git($this->repoRoot)->withTimeout(self::GIT_ADD_TIMEOUT_SECONDS)->run('worktree', 'add', '-b', $branch, $worktreePath);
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

        // Register the worktree, with the commit it started from — what
        // hasWork() compares the branch tip with.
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

        // Copy .worktreeinclude-listed files (e.g. .env, composer auth) into
        // the fresh worktree — previously only reachable via manual reflection.
        $this->resolveWorktreeInclude($worktreePath);

        return $worktreePath;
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

        $worktreePath = $this->expandedBasePath . '/' . $agentId;

        // Remove via git first (GitRunner, as createWorktree()).
        $result = $this->git($this->repoRoot)->withTimeout(self::GIT_ADD_TIMEOUT_SECONDS)->run('worktree', 'remove', $worktreePath);
        $exitCode = $result['exitCode'];
        $outputStr = trim($result['stdout'] . "\n" . $result['stderr']);

        // Git worktree remove returns exit code 0 on success, but may print to stderr.
        // Any exit code != 0 or output containing "fatal" indicates failure.
        if (!$result['ok'] || $exitCode !== 0 || str_contains($outputStr, 'fatal')) {
            RuntimeNoticeSink::warn(Lang::t('agents.notice.worktree_remove_failed', ['agent' => $agentId, 'code' => $exitCode, 'output' => $outputStr]));
        }

        // PHP'S STAT CACHE IS STALE HERE AND IT IS NOT A DETAIL. `git worktree
        // remove` deletes the tree in a CHILD PROCESS, so nothing invalidates
        // the entry `createWorktree()` (or any earlier `is_dir()` on this path)
        // put in the cache — MEASURED, PHP 8.3.6: after a successful `exec()`
        // removal, `is_dir($worktreePath)` still answers true while
        // `file_exists()` on the same path answers false. The old code took the
        // stale branch too and got away with it because `removeDirectory()`
        // swallowed the resulting `scandir()` failure; now that the failure is
        // reported, a stale `true` would throw over a worktree that is already
        // gone. Scoped to this path rather than a global flush.
        clearstatcache(true, $worktreePath);

        // Remove the directory in case git didn't (e.g., dirty worktree was
        // force-removed). Unconditional now that removeDirectory() answers for
        // a path that is not a directory rather than assuming one.
        if (!$this->removeDirectory($worktreePath)) {
            // THE REGISTRY ENTRY STAYS. Dropping it here is what made this
            // method's failure mode invisible: the registry would say the
            // worktree was gone while its files were still on disk, and
            // {@see worktreeExists()} — which is nothing but a registry lookup
            // — would then agree. Keeping the entry means a later retry can
            // still find it, and a later createWorktree() for the same agent
            // id is refused rather than aimed at an occupied path.
            throw new \RuntimeException(sprintf(
                'Worktree for agent "%s" is still on disk at %s: neither `git worktree remove` '
                . 'nor the recursive fallback could empty it. The registry entry has been kept, '
                . 'so this agent still has a worktree as far as this manager is concerned.',
                $agentId,
                $worktreePath,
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
        $valid = [];
        foreach ($this->registry as $agentId => $meta) {
            $path = $this->expandedBasePath . '/' . $agentId;
            if (is_dir($path)) {
                $valid[$agentId] = $meta;
            }
        }

        // Sync registry if any were removed externally
        if (count($valid) !== count($this->registry)) {
            $base = $this->expandedBasePath;
            $this->saveRegistry(static function (array $registry) use ($base): array {
                foreach (array_keys($registry) as $agentId) {
                    if (!is_dir($base . '/' . $agentId)) {
                        unset($registry[$agentId]);
                    }
                }

                return $registry;
            });
        }

        return $this->registry;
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

        $result = $this->git($worktreePath)->run('status', '--porcelain');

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
     * Whether the worktree for $agentId holds work that removing it would
     * lose or strand: uncommitted changes, another worktree inside it, or
     * commits on its branch past the one it was created from (roadmap 4.9). A worktree this manager cannot
     * read counts as holding work.
     */
    public function hasWork(string $agentId): bool
    {
        $this->loadRegistry();
        if (!$this->worktreeExists($agentId)) {
            return false;
        }
        $path = $this->expandedBasePath . '/' . $agentId;
        // A tree nested in this one goes with it, and one under an ignored
        // directory does not show as an uncommitted change.
        if ($this->worktreeHasUncommittedDiff($path) || FinishedWorktree::holdsWorktrees($path)) {
            return true;
        }
        // The branch as well as HEAD: a run that switched away after it
        // committed leaves HEAD where it started, and the branch goes with
        // the tree.
        $tips = $this->git($path)->run('rev-parse', 'HEAD', 'refs/heads/' . ($this->registry[$agentId]['branch'] ?? ''));
        $base = $this->registry[$agentId]['base'] ?? null;

        // An entry written before the base was recorded cannot be compared:
        // it holds work as far as this manager can tell.
        return !\is_string($base) || ($tips['ok'] ? trim($tips['stdout']) : '') !== $base . "\n" . $base;
    }

    /**
     * Remove the worktree for $agentId AND its branch when it holds no work
     * ({@see hasWork()}) — the end of an isolated run that changed nothing —
     * and answer true; leave both in place and answer false otherwise, so
     * work is never deleted on the way out (roadmap 4.9). A named worktree
     * ({@see markWorktreeNamed()}) is always left.
     *
     * @throws \RuntimeException when an unused worktree could not be removed
     */
    public function releaseIfUnused(string $agentId): bool
    {
        $this->loadRegistry();
        if (!$this->worktreeExists($agentId) || ($this->registry[$agentId]['named'] ?? false) === true || $this->hasWork($agentId)) {
            return false;
        }
        $branch = $this->branchOf($agentId);
        $this->removeWorktree($agentId);
        if ($branch !== null) {
            // `-D`: the branch has no commit of its own (hasWork() said so),
            // so nothing is lost; `-d` would refuse a branch never merged
            // into the main checkout's HEAD.
            $this->git($this->repoRoot)->run('branch', '-D', $branch);
        }

        return true;
    }

    /**
     * Remove the worktree for $agentId with its branch when nothing in it is
     * still needed ({@see FinishedWorktree}): unused, or holding only commits
     * that already landed on the default branch and small untracked files,
     * which move to the run's scratch directory. Answers false, with the tree
     * and its files in place, otherwise. A named worktree is always left.
     *
     * For the end of a run that delivered its report. One that may still go on
     * in its tree takes {@see releaseIfUnused()}.
     *
     * @throws \RuntimeException when a finished worktree could not be removed
     */
    public function releaseIfFinished(string $agentId): bool
    {
        if ($this->releaseIfUnused($agentId)) {
            return true;
        }
        if (!$this->worktreeExists($agentId) || ($this->registry[$agentId]['named'] ?? false) === true) {
            return false;
        }
        $finished = $this->finished($agentId);

        return $finished !== null && $this->releaseFinished($agentId, $finished);
    }

    /**
     * Note that this process is running $agentId in its worktree, so a sweep
     * by any other process leaves the tree alone while it lives.
     *
     * @throws \RuntimeException When the registry cannot be written.
     */
    public function markRunning(string $agentId): void
    {
        $pid = getmypid();
        $this->amend($agentId, ['run' => $pid === false ? null : ['pid' => $pid, 'start' => Daemonize::startTime($pid)]]);
    }

    /**
     * Note that $agentId's run has ended and its worktree was kept, with the
     * disk space it takes ({@see keptBytes()}).
     *
     * @throws \RuntimeException When the registry cannot be written.
     */
    public function markSettled(string $agentId): void
    {
        $this->amend($agentId, ['run' => null, 'bytes' => WorktreeFootprint::measure($this->expandedBasePath . '/' . $agentId)]);
    }

    /**
     * The disk space the kept worktrees take, as measured when each was left
     * or first swept: a lower bound that costs one directory check per tree.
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

        return $total;
    }

    /** The directory the worktrees are created under. */
    public function basePath(): string
    {
        return $this->expandedBasePath;
    }

    /**
     * Merge $fields into $agentId's registry entry, when it has one.
     *
     * @param array<string, mixed> $fields
     */
    private function amend(string $agentId, array $fields): void
    {
        $this->saveRegistry(static function (array $registry) use ($agentId, $fields): array {
            if (\is_array($registry[$agentId] ?? null)) {
                $registry[$agentId] = [...$registry[$agentId], ...$fields];
            }

            return $registry;
        });
    }

    private function finished(string $agentId): ?FinishedWorktree
    {
        $base = $this->registry[$agentId]['base'] ?? null;

        return FinishedWorktree::inspect(
            $this->expandedBasePath . '/' . $agentId,
            $this->branchOf($agentId) ?? '',
            \is_string($base) ? $base : '',
            $this->repoRoot,
        );
    }

    /**
     * Remove an inspected tree and its branch. Its files are back in place
     * whenever the tree stays.
     */
    private function releaseFinished(string $agentId, FinishedWorktree $finished): bool
    {
        if (!$finished->setAside(fn (): string => $this->scratchPath($agentId))) {
            return false;
        }
        try {
            // Asked once more, now that nothing untracked is left: whatever
            // appeared since the inspection is somebody's work, and the
            // removal's fallback would not spare it.
            if ($this->worktreeHasUncommittedDiff($this->expandedBasePath . '/' . $agentId)) {
                $finished->restore();

                return false;
            }
            $this->removeWorktree($agentId);
        } catch (\RuntimeException $failure) {
            if (is_dir($this->expandedBasePath . '/' . $agentId)) {
                $finished->restore();
            }

            throw $failure;
        }
        $finished->deleteBranch($this->repoRoot);

        return true;
    }

    /**
     * Whether a live process is running in the tree. False for an entry that
     * records no process.
     *
     * @param array<string, mixed> $meta
     */
    private static function inUse(array $meta): bool
    {
        $run = $meta['run'] ?? null;
        if (!\is_array($run) || !\is_int($run['pid'] ?? null)) {
            return false;
        }

        return Daemonize::isSameProcess($run['pid'], \is_int($run['start'] ?? null) ? $run['start'] : null);
    }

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
     * its notes. Files inside are deleted with their directory.
     */
    private function sweepStaleScratch(\DateTimeImmutable $cutoff): void
    {
        $base = $this->expandedBasePath . '/' . self::SCRATCH_DIR;
        foreach (@scandir($base) ?: [] as $entry) {
            $dir = $base . '/' . $entry;
            if (!self::isScratchName($entry) || isset($this->registry[$entry]) || is_link($dir) || !is_dir($dir)) {
                continue;
            }
            $newest = (int) @filemtime($dir);
            $files = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST,
            );
            $paths = [];
            foreach ($files as $file) {
                /** @var \SplFileInfo $file */
                // lstat: a link whose target is gone has no getMTime().
                $newest = max($newest, (int) (@lstat($file->getPathname())['mtime'] ?? 0));
                $paths[] = $file;
            }
            if ($newest >= $cutoff->getTimestamp()) {
                continue;
            }
            foreach ($paths as $file) {
                $file->isDir() && !$file->isLink() ? @rmdir($file->getPathname()) : @unlink($file->getPathname());
            }
            @rmdir($dir);
        }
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
     * 2. **Unnamed (ephemeral) worktrees** are removed, with their branch,
     *    only when {@see FinishedWorktree::inspect()} can show nothing is lost:
     *    a modified tracked file, a commit that is not on the default branch or
     *    any question git could not answer keeps the tree, whatever its age.
     *    A tree a live process is running in ({@see markRunning()}) is kept too.
     *
     * A tree that holds landed commits or untracked files goes only when its
     * registry entry shows how its run ended. An entry written before that was
     * recorded says nothing about it, so such a tree is left to the user.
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

        foreach ($this->registry as $agentId => $meta) {
            $worktreePath = $this->expandedBasePath . '/' . $agentId;

            if (!is_dir($worktreePath)) {
                continue;
            }

            // Named worktrees are always preserved regardless of age
            if (($meta['named'] ?? false) === true) {
                continue;
            }

            $createdAt = \DateTimeImmutable::createFromFormat(\DateTimeImmutable::ATOM, $meta['createdAt']);
            if ($createdAt === false || $createdAt > $cutoff) {
                continue;
            }

            try {
                // As it is on disk now: another process may have named the
                // tree or resumed its run since this instance loaded.
                $this->loadRegistry();
                $current = $this->registry[$agentId] ?? null;
                if ($current === null || ($current['named'] ?? false) === true || self::inUse($current)) {
                    continue;
                }
                $finished = $this->finished($agentId);
                if ($finished !== null
                    && ($finished->isUnused() || \array_key_exists('run', $current))
                    && $this->releaseFinished($agentId, $finished)
                ) {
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
            if (isset($meta['bytes']) || self::inUse($meta) || !is_dir($path)) {
                continue;
            }
            $this->amend((string) $agentId, ['bytes' => WorktreeFootprint::measure($path)]);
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
     * Recursively remove a directory and its contents, REPORTING whether the
     * tree is actually gone.
     *
     * IT USED TO RETURN `void` AND SWALLOW EVERY FAILURE, on all four of its
     * exits: an unreadable directory returned early, a failed `unlink()` and a
     * failed `rmdir()` each raised a PHP warning and carried on. Its one caller
     * then dropped the registry entry unconditionally, so the registry said the
     * worktree was gone while its files were still on disk — and the next
     * {@see createWorktree()} for that agent id would be handed a path it
     * believed was free.
     *
     * `@unlink()` / `@rmdir()` RATHER THAN THE BARE CALLS, which is a
     * diagnostic being MOVED and not one being removed: the PHP warning those
     * emitted was the only signal a removal had failed, and it went to fd 2
     * under an alternate screen with no indication of which path or which
     * agent. The return value carries the same fact to a caller that can name
     * both, and {@see removeWorktree()} now refuses to proceed on it.
     *
     * SYMLINKS ARE UNLINKED AND NEVER TRAVERSED, which is a change in what
     * gets DELETED and not only in what gets reported — the one such change
     * here, made because the reporting fix could not be honest without it.
     * See the comments at the two `is_link()` checks for the measurement.
     *
     * @return bool True when nothing remains at `$path`. A partially emptied
     *              tree is FALSE, and the surviving parents are deliberately
     *              left in place — `rmdir()` on a directory known to still have
     *              contents would fail anyway, and removing what could be
     *              removed while reporting success is the behaviour this
     *              replaced.
     */
    private function removeDirectory(string $path, int $depth = SafeDelete::MAX_DEPTH): bool
    {
        // `|| is_link($path)` FOR THE SAME REASON THE LOOP HAS IT: `is_dir()`
        // follows, so a symlinked `$path` would be recursed into and the target
        // emptied. A link is refused here rather than unlinked — this method's
        // contract is "empty this tree", and a caller that handed it a link did
        // not mean the link's target. `removeWorktree()` turning that false into
        // a thrown refusal is the correct outcome.
        if (!is_dir($path) || is_link($path)) {
            // NOT UNCONDITIONALLY TRUE. A dangling symlink or a plain file at
            // this path is something this method did not remove, and answering
            // "gone" for it would hand the caller the same lie the void return
            // used to.
            return !file_exists($path) && !is_link($path);
        }

        // ROOTFIX: the path reached here IS going to be walked and emptied, so
        // it must be a directory this process can vouch for — never '/' (which
        // root-run uid checks wave through) and never self-contained at the
        // tree top. The depth parameter bounds the recursion against a
        // deep-cycle planted under a worktree.
        if ($depth <= 0 || !SafeDelete::baseIsSane($path)) {
            return false;
        }

        $entries = @scandir($path);
        if ($entries === false) {
            return false;
        }

        $emptied = true;
        foreach (array_diff($entries, ['.', '..']) as $item) {
            $itemPath = $path . '/' . $item;
            // A SYMLINK IS UNLINKED, NEVER FOLLOWED, AND `is_dir()` FOLLOWS.
            // MEASURED on this box (PHP 8.3.6): with a link inside the tree
            // pointing at a directory OUTSIDE it, the old traversal recursed
            // through the link and DELETED THE TARGET'S CONTENTS — a file
            // outside the worktree destroyed, while the link and the target
            // directory both survived because `rmdir()` then failed on the link
            // itself. That last part also made the boolean unwinnable: a
            // worktree containing one directory symlink could never report
            // `true` however much was removed.
            if (is_dir($itemPath) && !is_link($itemPath)) {
                // Recursion FIRST and the conjunction second: `&&` short-
                // circuits, and an earlier failure must not stop the remaining
                // entries being attempted.
                $emptied = $this->removeDirectory($itemPath, $depth - 1) && $emptied;
            } elseif (!SafeDelete::deletable($itemPath, $path) || !@unlink($itemPath)) {
                // ROOTFIX: a symlink whose target escapes the tree (or a
                // dangling one) is NOT unlink- blindfolded any more. Removing
                // the link name alone would be safe, but a tree carrying
                // escape-shaped entries is not a tree this manager made, and
                // the honest answer is "not emptied" — removeWorktree() keeps
                // the registry entry and the operator looks.
                $emptied = false;
            }
        }

        if (!$emptied) {
            return false;
        }

        return @rmdir($path);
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
        if (!file_exists($this->registryPath)) {
            $this->registry = [];
            return;
        }

        $fp = fopen($this->registryPath, 'r');
        if ($fp === false) {
            $this->registry = [];
            return;
        }

        // Bounded, loud wait. Failing OPEN to an empty registry on a
        // timeout would let the next saveRegistry() drop a live contender's
        // entries — a lost update dressed as a read — so a timeout throws.
        try {
            $this->flockTimed($fp, LOCK_SH, $this->registryPath);
        } catch (\RuntimeException $failure) {
            fclose($fp);

            throw $failure;
        }

        // Read until EOF to avoid TOCTOU race between filesize() and fread()
        $content = '';
        while (!feof($fp)) {
            $chunk = fread($fp, 8192);
            if ($chunk === false) {
                break;
            }
            $content .= $chunk;
        }
        flock($fp, LOCK_UN);
        fclose($fp);

        if ($content === false || $content === '') {
            $this->registry = [];
            return;
        }

        try {
            $data = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
            $this->registry = is_array($data) ? $data : [];
        } catch (\JsonException) {
            $this->registry = [];
        }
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
     * @throws \RuntimeException When the file cannot be written.
     */
    private function saveRegistry(\Closure $change): void
    {
        $dir = dirname($this->registryPath);
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        // The LOCK_EX flag on file_put_contents() is the same
        // unbounded blocking flock() the read side just left, and it cannot
        // be given a deadline. 'c+' (create, do not truncate — and readable,
        // for the merge) + timed LOCK_EX + ftruncate keeps the exclusivity
        // the flag was buying — the file is only ever emptied while the lock
        // is held.
        $fp = fopen($this->registryPath, 'c+');
        if ($fp === false) {
            throw new \RuntimeException(
                sprintf('Failed to write registry to "%s".', $this->registryPath),
            );
        }

        try {
            $this->flockTimed($fp, LOCK_EX, $this->registryPath);

            $content = stream_get_contents($fp, -1, 0);
            try {
                $current = \is_string($content) && $content !== '' ? json_decode($content, true, 512, JSON_THROW_ON_ERROR) : [];
            } catch (\JsonException) {
                $current = [];
            }
            $this->registry = $change(\is_array($current) ? $current : []);

            if (ftruncate($fp, 0) === false || fseek($fp, 0) !== 0 || fwrite($fp, json_encode($this->registry, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)) === false) {
                throw new \RuntimeException(
                    sprintf('Failed to write registry to "%s".', $this->registryPath),
                );
            }

            fflush($fp);
            flock($fp, LOCK_UN);
            fclose($fp);
        } catch (\RuntimeException $failure) {
            fclose($fp);

            throw $failure;
        }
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
