<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Agents;

use PHPUnit\Framework\ExpectationFailedException;
use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Agents\WorktreeConfig;
use SugarCraft\Code\Agents\WorktreeIsolationMode;
use SugarCraft\Code\Agents\WorktreeManager;
use SugarCraft\Code\Diagnostics\RuntimeNoticeSink;

/**
 * `removeWorktree()` tells "removed" from "still on disk": a tree git did not
 * remove stays, with its registry entry, and the caller is told. Also pins
 * which places build a {@see WorktreeManager}.
 */
final class WorktreeRemovalReportingTest extends TestCase
{
    private string $tmpRoot;

    private string $repoRoot;

    private WorktreeManager $manager;

    private string|false $previousErrorLog;

    private string $logFile;

    protected function setUp(): void
    {
        parent::setUp();

        // getmypid() in the name rather than the argument-less `uniqid`
        // form: five suites share one uid-keyed TMPDIR during an audit round
        // and that form is microtime-derived, not process-unique (db90e768).
        // The bare call is deliberately not spelled here — a blanket rewrite
        // of the pattern has already eaten prose describing it once.
        $this->tmpRoot = sys_get_temp_dir() . '/sc_r49b_wt_' . getmypid() . '_' . bin2hex(random_bytes(6));
        mkdir($this->tmpRoot, 0755, true);

        $this->repoRoot = $this->tmpRoot . '/repo';
        mkdir($this->repoRoot, 0755, true);
        shell_exec('git init -q ' . escapeshellarg($this->repoRoot) . ' 2>&1');
        shell_exec('git -C ' . escapeshellarg($this->repoRoot) . ' -c user.email=t@example.invalid '
            . '-c user.name=T commit -q --allow-empty -m init 2>&1');

        $this->manager = new WorktreeManager(
            new WorktreeConfig(
                basePath: $this->tmpRoot . '/worktrees/',
                autoCleanup: false,
                isolationMode: WorktreeIsolationMode::Worktree,
            ),
            $this->repoRoot,
        );

        // WorktreeManager's diagnostics go to RuntimeNoticeSink::warn(), which
        // is error_log() plus record(). Divert both so a provoked failure does
        // not print into the suite's own stderr or leak into another test.
        RuntimeNoticeSink::reset();
        $log = tempnam(sys_get_temp_dir(), 'sc_r49b_wtlog_');
        self::assertIsString($log);
        $this->logFile = $log;
        $this->previousErrorLog = ini_get('error_log');
        ini_set('error_log', $this->logFile);
    }

    protected function tearDown(): void
    {
        ini_set('error_log', $this->previousErrorLog === false ? '' : $this->previousErrorLog);
        @unlink($this->logFile);
        RuntimeNoticeSink::reset();

        self::forceRemoveTree($this->tmpRoot);

        parent::tearDown();
    }

    /**
     * THE REFUSAL ITSELF: an unremovable worktree keeps its registry entry.
     *
     * This is the whole point of the boolean. Before it, this same scenario
     * left the files on disk AND deleted the registry entry, so the manager
     * agreed the worktree was gone and `createWorktree()` for that agent id
     * would have been pointed straight back at the occupied path.
     */
    public function testAWorktreeThatCannotBeRemovedKeepsItsRegistryEntry(): void
    {
        $agentId = 'stuck-agent';
        $path = $this->manager->createWorktree($agentId);

        mkdir($path . '/pinned', 0755, true);
        file_put_contents($path . '/pinned/file.txt', 'x');
        self::assertTrue(chmod($path . '/pinned', 0555));
        self::assertFalse(is_writable($path . '/pinned'), 'the mode-bit denial did not take');

        // `fail()` throws AssertionFailedError, which is-a \RuntimeException, so
        // holding it inside this try handed the catch its own failure object. See
        // {@see \SugarCraft\Code\Tests\SwallowingCatchCensusTest} for the family.
        $caught = null;

        try {
            $this->manager->removeWorktree($agentId);
        } catch (\RuntimeException $e) {
            $caught = $e;
        }

        self::assertNotNull($caught, 'removeWorktree() returned normally over a worktree still on disk');
        self::assertStringContainsString('still on disk', $caught->getMessage());
        self::assertStringContainsString($agentId, $caught->getMessage());

        self::assertDirectoryExists($path);
        self::assertArrayHasKey(
            $agentId,
            $this->manager->listWorktrees(),
            'the registry entry was dropped over files that are still there — the exact lie this '
                . 'change exists to stop',
        );

        // Cleanup needs the write bit back before tearDown can recurse.
        chmod($path . '/pinned', 0755);
    }

    /**
     * AND A WORKTREE THAT REALLY IS GONE STILL LEAVES THE REGISTRY.
     *
     * The other polarity. Without it, "keeps the entry on failure" is satisfied
     * by a method that never drops the entry at all.
     */
    public function testASuccessfulRemovalStillDropsTheRegistryEntry(): void
    {
        $agentId = 'clean-agent';
        $path = $this->manager->createWorktree($agentId);
        self::assertDirectoryExists($path);

        $this->manager->removeWorktree($agentId);

        self::assertDirectoryDoesNotExist($path);
        self::assertArrayNotHasKey($agentId, $this->manager->listWorktrees());
    }

    /**
     * EXACTLY SEVEN PLACES IN `src/` OR `bin/` BUILD A `WorktreeManager`, BY
     * ANY SHAPE (roadmap 4.9): `LaunchContext::tools()` (the body moved out of
     * `Bootstrap::tools()` at v4:S1b W7-E C1, 2026-10-21; the door delegates),
     * for `Task`'s isolated
     * runs, `BackgroundCommand::spawnThunk()`, for a `/bg` session run as an
     * `isolation: worktree` agent, `BackgroundSessionRunner`'s delegation
     * arm, for a background `Task` of such a preset (over the same root the
     * launch's manager uses, so both share one registry and sweep),
     * `MainWorktree::enter()`, the C-AGT-6.c `--worktree` door that seats the
     * MAIN session itself in one, and `WorktreeHandoff`'s per-call
     * construction (a5, cc-eval hand-off bank — a hand-off report is a
     * question about NOW, so it reads the registry fresh from disk instead of
     * reusing the launch's manager), and `LaunchContext::harnessReadRoots()`,
     * which reads only the scratch base path for the parent's read roots.
     *
     * This test pinned ZERO while the class was dormant, and said that the day
     * it redded would be good news — someone wired the class. Roadmap 4.9 did;
     * the pin now names the reachability instead. The walk reports static
     * calls of ANY name (not only `new`-shaped sites: `SglangProvider` once
     * scored a false zero that way), so a further builder — or a lost one — is
     * a red that sends the reader to the doc-blocks describing who builds it.
     */
    public function testExactlyTheSevenWiredBuildersConstructAWorktreeManager(): void
    {
        $root = \dirname(__DIR__, 2);
        $files = self::phpSources($root);

        // The roster half of the control: [] over an empty roster is also [].
        self::assertContains($root . '/src/Agents/WorktreeManager.php', $files);
        // `assertContains` alone is a TAUTOLOGY for this one — phpSources()
        // appends the path unconditionally, so the roster would "contain" it on a
        // box where the file had been deleted. The existence check is the part
        // that can fail.
        self::assertContains($root . '/bin/candy-code', $files);
        self::assertFileExists($root . '/bin/candy-code');

        self::assertSame(
            // W5-C (v4:F5): the runner's directory renamed, so the walk's
            // ascending order lands src/Background/ ahead of src/Cli/.
            [
                // CAND-5 (wf-g2g3, G2): the fifth builder, lazy — EngineExecutor
                // constructs one only for a workflow stage that declares
                // isolation: worktree when no session pool was handed it, on the
                // stage's own environment root. The roster's walk order lands
                // src/Agents/ first.
                'src/Agents/EngineExecutor.php: new',
                // a5 (cc-eval hand-off bank): the sixth builder. WorktreeHandoff
                // constructs one PER CALL so a hand-off report reads the registry
                // fresh from disk — StderrEmitterCensusTest already names it as
                // this class's sixth census site.
                'src/Agents/WorktreeHandoff.php: new',
                'src/Background/BackgroundSessionRunner.php: new',
                // A read-only builder like WorktreeHandoff: LaneTail builds one
                // when a background run that timed out or was stopped settles,
                // to name the worktree and branch its announcement points at;
                // it only reads the registry (branchOf, worktreePath).
                'src/Background/LaneTail.php: new',
                // W7-E C1 (v4:S1b, 2026-10-21): tools() construction moved with
                // the body onto Cli/LaunchContext.php — same builder, new file.
                'src/Cli/LaunchContext.php: new',
                // The seventh: LaunchContext::harnessReadRoots() builds one only
                // to read scratchBasePath() for the parent's read-only roots; it
                // creates, releases and sweeps nothing.
                'src/Cli/LaunchContext.php: new',
                // C-AGT-6.c: the walk reports this builder's FOUR WorktreeManager
                // calls, not one: ::mainAgentId, ::new, and ::mainBranchName twice
                // (the createWorktree argument and the branchOf ?? fallback).
                'src/Cli/MainWorktree.php: mainAgentId',
                'src/Cli/MainWorktree.php: new',
                'src/Cli/MainWorktree.php: mainBranchName',
                'src/Cli/MainWorktree.php: mainBranchName',
                'src/Host/Commands/BackgroundCommand.php: new',
            ],
            self::sitesIn($files, $root),
        );

        // AND THE REFUSAL ARM IS DRIVEN, at a roster entry that is a DIRECTORY.
        // Without this line, mutating `is_file($file)` to `true` SURVIVES this
        // file's suite (MEASURED) — the arm would be present and never seen to
        // work, which is the shape rule 15 is about. `$root` is used as the
        // unscannable entry precisely because it is guaranteed to exist and
        // guaranteed not to be a file: no fixture file, no chmod, no uid
        // dependence, and nothing left behind if this process dies.
        $refused = null;

        try {
            self::sitesIn([$root], $root);
        } catch (ExpectationFailedException $e) {
            $refused = $e->getMessage();
        }

        self::assertIsString(
            $refused,
            'sitesIn() accepted a DIRECTORY as a roster entry. On PHP 8.3.6 '
                . "file_get_contents() answers '' for one, which IS a string, so it scans as zero "
                . 'construction sites — indistinguishable from a file that builds nothing, and '
                . 'the dormancy claim above would then rest on a scan that read nothing.',
        );
        self::assertStringContainsString('is not a file', $refused);

        // KNOWN-POSITIVE THROUGH THE SAME SCANNER IN THE SAME TEST. Every shape
        // it must catch, including the named factory a `new`-only walk misses,
        // and the non-constructions it must not count.
        self::assertSame(
            ['new', 'new', 'new', 'new', 'openAiCompatible', '<dynamic method name>'],
            self::constructionShapes('WorktreeManager', <<<'PHP'
                <?php
                $a = new WorktreeManager();
                $b = new \SugarCraft\Code\Agents\WorktreeManager($c);
                $c = Agents\WorktreeManager::new('/repo');
                $d = new Agents\WorktreeManager($c);
                $e = WorktreeManager::openAiCompatible($c);
                $f = WorktreeManager::{$method}($c);
                $g = WorktreeManager::class;
                $h = WorktreeManager::SOME_CONST;
                $i = new WorktreeConfig();
                $j = WorktreeConfig::new();
                class X { public static function new(): self { return new self(); } }
                PHP),
            'constructionShapes() has gone blind, so the empty assertion above is vacuous',
        );
    }

    /**
     * Every construction site of a `WorktreeManager` in `$files`, as
     * `path-relative-to-$root: shape` strings.
     *
     * EXTRACTED SO THE ROSTER IS A PARAMETER, for one reason: the two refusal
     * arms below assert an ABSENCE of readable-file problems, and an absence
     * arm that nothing drives is an arm nobody has seen work. With the roster
     * passed in, the guard can hand this a directory and watch it refuse —
     * without writing anything into the tree under test.
     *
     * TWO ARMS AND NOT ONE. `file_get_contents()` answers `''` for a directory
     * on PHP 8.3.6 (MEASURED) rather than `false`, so `assertIsString()` cannot
     * see one; `is_file()` catches that, and the read catches an entry that is
     * a file and still cannot be opened. `phpSources()` filters `isFile()` on
     * its discovery half but APPENDS `bin/candy-code` unconditionally, so the
     * roster really can carry an entry nothing checked.
     *
     * ONLY ONE OF THE TWO IS DRIVEN HERE, and saying so is the point. Rewriting
     * `is_file($file)` to `true` is KILLED by the guard's directory case;
     * rewriting the `assertIsString()` to a `(string)` cast SURVIVES this file's
     * suite (both MEASURED). Driving the read arm needs an unreadable FILE,
     * which needs a `chmod` whose outcome depends on the uid — and that arm is
     * already driven, with both polarities, by
     * `RuntimeNoticeSinkDeliveryTest::testARosterEntryTheScanCannotReadFailsRatherThanScoringZero()`
     * over the identical shape. A second copy here would be drift, not
     * coverage. What is NOT acceptable is deleting the arm because nothing
     * reds without it.
     *
     * @param list<string> $files
     *
     * @return list<string>
     */
    private static function sitesIn(array $files, string $root): array
    {
        $sites = [];

        foreach ($files as $file) {
            self::assertTrue(is_file($file), $file . ' is not a file, so this scan cannot speak for it');

            $source = @file_get_contents($file);
            self::assertIsString($source, $file . ' could not be read, so this scan cannot speak for it');

            foreach (self::constructionShapes('WorktreeManager', $source) as $shape) {
                $sites[] = substr($file, \strlen($root) + 1) . ': ' . $shape;
            }
        }

        return $sites;
    }

    /** @return list<string> absolute paths, sorted */
    private static function phpSources(string $root): array
    {
        $files = [];
        $walk = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(
            $root . '/src',
            \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::UNIX_PATHS,
        ));
        foreach ($walk as $entry) {
            if ($entry->isFile() && $entry->getExtension() === 'php') {
                $files[] = $entry->getPathname();
            }
        }
        $files[] = $root . '/bin/candy-code';
        sort($files);

        return $files;
    }

    /**
     * Every construction-capable reference to `$class` in `$source`, in source
     * order: `'new'` for a `new Foo`/`Foo::new()` site, the method name for any
     * other static call, and `'<dynamic method name>'` for a static call whose
     * name this walk cannot read.
     *
     * The dynamic case is recorded rather than dropped for the reason a guard
     * asserting an absence always must: `Foo::{$m}()` could construct the class
     * as readily as a literal name, and answering `[]` for it would leave a
     * hole shaped exactly like the next defect.
     *
     * @return list<string>
     */
    private static function constructionShapes(string $class, string $source): array
    {
        $significant = [];
        foreach (token_get_all($source) as $token) {
            if (\is_array($token) && \in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            $significant[] = $token;
        }

        $shapes = [];
        foreach ($significant as $i => $token) {
            if (\is_array($token) && $token[0] === T_NEW) {
                $previous = $significant[$i - 1] ?? null;
                if (\is_array($previous) && $previous[0] === T_DOUBLE_COLON) {
                    // `Foo::new(` — PHP 8.3.6 lexes that `new` as T_NEW, not
                    // T_STRING, which is why the factory needs its own arm.
                    //
                    // WHAT THIS COMMENT USED TO SAY: that `public static function
                    // new()` is excluded "by the same rule", its T_NEW being
                    // preceded by T_FUNCTION. WHAT IS TRUE: a declaration IS
                    // excluded, but not here and not by this rule. Its previous
                    // token is T_FUNCTION, so this arm is never entered; it falls
                    // to the bare-`new` check below, which asks whether the token
                    // AFTER T_NEW names the target class — and there it is `(`,
                    // which names nothing (VERIFIED by token_get_all(), PHP
                    // 8.3.6). WHY THE SENTENCE STILL EARNS ITS PLACE: a reader
                    // deleting the class-name check because "the double-colon
                    // rule already handles declarations" would start scoring
                    // every `function new()` in the tree as a construction site.
                    if (
                        ($significant[$i + 1] ?? null) === '('
                        && self::shortName($significant[$i - 2] ?? null) === $class
                    ) {
                        $shapes[] = 'new';
                    }

                    continue;
                }
                if (self::shortName($significant[$i + 1] ?? null) === $class) {
                    $shapes[] = 'new';
                }

                continue;
            }

            if (!\is_array($token) || $token[0] !== T_DOUBLE_COLON) {
                continue;
            }
            if (self::shortName($significant[$i - 1] ?? null) !== $class) {
                continue;
            }

            $method = $significant[$i + 1] ?? null;
            if (\is_array($method) && \in_array($method[0], [T_NEW, T_CLASS], true)) {
                continue;
            }
            if (\is_array($method) && $method[0] === T_STRING) {
                // A CONSTANT IS NOT A CALL. `Foo::SOME_CONST` lexes its name as
                // T_STRING exactly as a method does; the `(` is the difference.
                if (($significant[$i + 2] ?? null) === '(') {
                    $shapes[] = $method[1];
                }

                continue;
            }

            $shapes[] = '<dynamic method name>';
        }

        return $shapes;
    }

    private static function shortName(array|string|null $token): ?string
    {
        if (!\is_array($token)) {
            return null;
        }
        if (!\in_array($token[0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)) {
            return null;
        }

        $segments = explode('\\', $token[1]);
        $short = array_pop($segments);

        return $short === '' ? null : $short;
    }

    private static function forceRemoveTree(string $path): void
    {
        if (!is_dir($path)) {
            @unlink($path);

            return;
        }

        foreach (array_diff((array) @scandir($path), ['.', '..']) as $item) {
            $child = $path . '/' . $item;
            if (is_dir($child) && !is_link($child)) {
                @chmod($child, 0755);
                self::forceRemoveTree($child);
            } else {
                @unlink($child);
            }
        }
        @rmdir($path);
    }
}
