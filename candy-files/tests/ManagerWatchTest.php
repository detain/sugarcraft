<?php

declare(strict_types=1);

namespace SugarCraft\Files\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Core\BatchMsg;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\RawMsg;
use SugarCraft\Files\Entry;
use SugarCraft\Files\FsLister;
use SugarCraft\Files\Manager;
use SugarCraft\Files\Msg\DirectoryWatchTickMsg;
use SugarCraft\Files\Support\DirectoryWatch;

/**
 * P4-7 (G11 residual): candy-files consumes sugar-async's PollingWatcher
 * as an opt-in manual-mode watch that reloads the open CF-03 viewer when
 * its file moves on disk. These pins hold the legs that make the feature
 * honest — default-off byte identity, the first-scan-baseline law, the
 * change-driven reload, the backoff ladder read off the re-arm chain,
 * re-homing across viewer close/open, and quit disposal.
 *
 * Every tick is driven by hand (update(new DirectoryWatchTickMsg())) —
 * manual mode means the Model pumps generations, exactly as sugar-core
 * Program's tick timer will do in production.
 */
final class ManagerWatchTest extends TestCase
{
    /** @var array<string, string|false> */
    private array $watchEnv = [];

    private string $tmpDir;

    /** @var \Closure(string): (list<Entry>|null|false) */
    private \Closure $lister;

    protected function setUp(): void
    {
        foreach (['PAGER', 'PATH'] as $var) {
            $this->watchEnv[$var] = getenv($var);
        }
        // The in-app viewer only answers `l` when no external pager
        // resolves (CF-03); a PATH holding an empty fixture bin plus an
        // empty PAGER forces the built-in — same discipline as
        // ManagerViewerTest's environment squeeze.
        $emptyBin = sys_get_temp_dir() . '/sugarcraft-watch-empty-bin-' . uniqid('', true);
        mkdir($emptyBin, 0755, true);
        putenv('PATH=' . $emptyBin);
        putenv('PAGER=');
        $this->tmpDir = sys_get_temp_dir() . '/sugarcraft-watch-test-' . uniqid('', true);
        mkdir($this->tmpDir, 0755, true);
        $this->lister = FsLister::lister();
    }

    protected function tearDown(): void
    {
        foreach ($this->watchEnv as $var => $value) {
            $value === false ? putenv($var) : putenv("$var=$value");
        }
        $this->dropTree($this->tmpDir);
    }

    private function dropTree(string $path): void
    {
        $items = @scandir($path) ?: [];
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $full = $path . '/' . $item;
            // is_link check first: never recurse through a symlinked dir
            // (a self-referencing link would otherwise loop / delete its target).
            if (is_link($full) || !is_dir($full)) {
                @unlink($full);
            } else {
                $this->dropTree($full);
            }
        }
        @rmdir($path);
    }

    private function managerWatched(float $min = 1.0, float $max = 60.0, float $factor = 2.0): Manager
    {
        return Manager::start($this->tmpDir, $this->tmpDir, $this->lister)
            ->withDirectoryWatch($min, $max, $factor);
    }

    /** Open the in-app viewer on a file in the root (past the parent sentinel). */
    private function viewRootFile(Manager $m): Manager
    {
        [$m, ] = $m->update(new KeyMsg(KeyType::Char, 'j'));   // cursor onto the first real entry
        [$m, ] = $m->update(new KeyMsg(KeyType::Char, 'l'));   // view it
        return $m;
    }

    public function testTheUnarmedLaunchStaysTheBareKittyPush(): void
    {
        $m = Manager::start($this->tmpDir, $this->tmpDir, $this->lister);
        $msg = ($m->init())();
        // Default-off law: no watch armed -> init is exactly the
        // pre-P4-7 kitty push (a RawMsg of the push bytes), never a batch.
        self::assertInstanceOf(RawMsg::class, $msg);

        $batch = ($m->withDirectoryWatch()->init())();
        self::assertInstanceOf(BatchMsg::class, $batch);
        self::assertCount(2, $batch->cmds);
        // Second leg is the watch arm: a timer at the ladder's floor.
        self::assertEqualsWithDelta(1.0, ($batch->cmds[1])()->seconds, 0.001);
    }

    public function testAnUnarmedModelIgnoresATick(): void
    {
        $m = Manager::start($this->tmpDir, $this->tmpDir, $this->lister);
        [$next, $cmd] = $m->update(new DirectoryWatchTickMsg());
        self::assertSame($m, $next);
        self::assertNull($cmd);
    }

    public function testTheWatchReloadsTheViewerWhenTheFileMoves(): void
    {
        file_put_contents($this->tmpDir . '/watch.txt', "one\ntwo\n");
        $m = $this->viewRootFile($this->managerWatched());
        self::assertNotNull($m->viewer, 'l must land on the in-app viewer (no pager on the squeezed PATH)');
        self::assertSame(['one', 'two'], $m->viewer['lines']);

        // First sweep BASELINES the file (PollingWatcher law): pre-open
        // state is never an event.
        [$m, ] = $m->update(new DirectoryWatchTickMsg());
        self::assertSame(['one', 'two'], $m->viewer['lines']);

        // An external writer grows the file — the next sweep sees the
        // fingerprint move and the viewer reloads itself.
        file_put_contents($this->tmpDir . '/watch.txt', "one\ntwo\nthree\n");
        [$m, ] = $m->update(new DirectoryWatchTickMsg());
        self::assertSame(['one', 'two', 'three'], $m->viewer['lines']);
    }

    public function testQuietGenerationsClimbTheBackoffLadder(): void
    {
        file_put_contents($this->tmpDir . '/watch.txt', "one\n");
        $m = $this->viewRootFile($this->managerWatched(0.5, 8.0, 2.0));
        [$m, $cmd] = $m->update(new DirectoryWatchTickMsg());      // baseline: floor
        self::assertEqualsWithDelta(0.5, ($cmd)()->seconds, 0.001);
        [$m, $cmd] = $m->update(new DirectoryWatchTickMsg());      // quiet #1: x2
        self::assertEqualsWithDelta(1.0, ($cmd)()->seconds, 0.001);
        [, $cmd] = $m->update(new DirectoryWatchTickMsg());        // quiet #2: x2
        self::assertEqualsWithDelta(2.0, ($cmd)()->seconds, 0.001);
    }

    public function testViewerCloseRehomesTheGenerationToNothing(): void
    {
        file_put_contents($this->tmpDir . '/watch.txt', "one\ntwo\nthree\n");
        $m = $this->viewRootFile($this->managerWatched(0.5, 8.0, 2.0));
        [$m, ] = $m->update(new DirectoryWatchTickMsg());            // baseline: floor
        [$m, $cmd] = $m->update(new DirectoryWatchTickMsg());        // quiet #1: ladder at x2
        self::assertEqualsWithDelta(1.0, ($cmd)()->seconds, 0.001);
        [$m, ] = $m->update(new KeyMsg(KeyType::Char, 'q'));         // viewer owns q: CLOSES, not quits
        self::assertNull($m->viewer);
        [$m, ] = $m->update(new DirectoryWatchTickMsg());            // re-home onto the empty set
        self::assertSame([], $m->directoryWatch()->paths);

        // Reopen on a file that moved while unwatched: the fresh
        // generation baselines on the new bytes — and the ladder
        // restarted with it (carrying the old 1.0 rung would read >=2.0).
        file_put_contents($this->tmpDir . '/watch.txt', "one\ntwo\nthree\nfour\n");
        $m = $this->viewRootFile($m);
        self::assertSame(['one', 'two', 'three', 'four'], $m->viewer['lines']);
        [$m, $cmd] = $m->update(new DirectoryWatchTickMsg());        // baseline of the new generation
        self::assertEqualsWithDelta(0.5, ($cmd)()->seconds, 0.001, 'reopen re-baselines: the ladder starts over');
    }

    public function testQuitDisposesTheWatchGeneration(): void
    {
        $m = $this->managerWatched();
        [$m, ] = $m->update(new DirectoryWatchTickMsg());          // baseline (no viewer open)
        $watch = $m->directoryWatch();
        self::assertNotNull($watch);
        self::assertFalse($watch->isStopped());
        $m->update(new KeyMsg(KeyType::Char, 'q'));                // no viewer -> program quit
        self::assertTrue($watch->isStopped(), 'quit must dispose the generation');
        // A stopped generation swept by mistake answers "no changes"
        // rather than throwing from the disposed watcher.
        self::assertSame([], $watch->sweep());
    }

    public function testTheGenerationSetDriftRebuildsAndReBaselines(): void
    {
        // Direct primitive law for the seam the Manager rides: a changed
        // path set is a NEW generation (first sweep baselines), the same
        // set stays on one object so the backoff ladder is continuous.
        file_put_contents($this->tmpDir . '/a.txt', 'aaa');
        $vo = DirectoryWatch::new(0.5, 8.0, 2.0, [$this->tmpDir . '/a.txt']);
        self::assertSame($vo, $vo->over([$this->tmpDir . '/a.txt']), 'same set rides the same generation');
        $drifted = $vo->over([$this->tmpDir . '/b.txt']);
        self::assertNotSame($vo, $drifted, 'a drifted set must rebuild');
        file_put_contents($this->tmpDir . '/b.txt', 'bbbb');       // b.txt exists only after the baseline target
        self::assertSame([$this->tmpDir . '/b.txt'], $drifted->paths);
        self::assertSame([], $drifted->sweep(), 'a fresh generation baselines, never reports');
        file_put_contents($this->tmpDir . '/b.txt', 'bbbb-wide');  // size move is clock-grain-independent
        self::assertSame([$this->tmpDir . '/b.txt'], $drifted->sweep());
    }

    public function testTheLaunchHonoursWatchInEveryLocale(): void
    {
        $bin = (string) file_get_contents(__DIR__ . '/../bin/candy-files');
        // The flag must be consumed AND dropped from the positional scan
        // (same shape as --print-cd), or `candy-files --watch /tmp` would
        // refuse a path named '--watch'.
        // candy-files-007: the consumption/drop spelling moved to the
        // root-matched $flagPresent/$flagRoot pair — `--watch=1` must answer
        // to --watch and never re-enter the scan as a path. Same law, new
        // canonical text; strict-equality pins here would legitimize the
        // wrong-noun class the 007 sweep refuses.
        self::assertStringContainsString("\$flagPresent('--watch')", $bin);
        self::assertStringContainsString("!in_array(\$flagRoot(\$arg), ['--print-cd', '--watch'], true)", $bin);
        $langDir = __DIR__ . '/../lang';
        $checked = 0;
        foreach (scandir($langDir) ?: [] as $file) {
            if (!str_ends_with((string) $file, '.php')) {
                continue;
            }
            $usage = (string) file_get_contents($langDir . '/' . $file);
            self::assertStringContainsString('candy-files --watch', $usage, "$file must document --watch");
            $checked++;
        }
        self::assertSame(16, $checked, 'the suite carries sixteen locales');
    }
}
