<?php

declare(strict_types=1);

namespace SugarCraft\Files\Tests;

use PHPUnit\Framework\TestCase;
use React\EventLoop\Loop;
use React\Promise\PromiseInterface;
use SugarCraft\Files\AsyncOps;
use SugarCraft\Files\Manager;

final class AsyncOpsTest extends TestCase
{
    private string $tmpDir;
    private AsyncOps $ops;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . '/candy_files_async_test_' . uniqid();
        mkdir($this->tmpDir, 0755, true);
        $this->ops = new AsyncOps();
    }

    protected function tearDown(): void
    {
        // Clean up
        $this->removeDir($this->tmpDir);
    }

    private function removeDir(string $dir): void
    {
        $items = scandir($dir);
        if ($items === false) {
            return;
        }
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $item;
            if (is_dir($path)) {
                $this->removeDir($path);
            } else {
                unlink($path);
            }
        }
        rmdir($dir);
    }

    public function testCopyAsyncReturnsPromise(): void
    {
        $promise = $this->ops->copyAsync('/src', '/dst');
        $this->assertInstanceOf(PromiseInterface::class, $promise);
    }

    public function testCopyAsyncResolvesTrueOnSuccess(): void
    {
        $src = $this->tmpDir . '/source.txt';
        $dst = $this->tmpDir . '/dest.txt';
        file_put_contents($src, 'hello');

        $promise = $this->ops->copyAsync($src, $dst);

        // Wait for the promise
        $resolved = false;
        $promise->then(function (bool $result) use (&$resolved): void {
            $resolved = $result;
            Loop::stop();
        });

        // Run the loop briefly
        Loop::run();

        $this->assertTrue($resolved);
        $this->assertFileExists($dst);
        $this->assertSame('hello', file_get_contents($dst));
    }

    public function testCopyAsyncResolvesFalseOnFailure(): void
    {
        $promise = $this->ops->copyAsync('/nonexistent/src', '/dst');

        $resolved = false;
        $promise->then(function (bool $result) use (&$resolved): void {
            $resolved = $result;
            Loop::stop();
        });

        Loop::run();

        $this->assertFalse($resolved);
    }

    public function testMoveAsyncReturnsPromise(): void
    {
        $promise = $this->ops->moveAsync('/src', '/dst');
        $this->assertInstanceOf(PromiseInterface::class, $promise);
    }

    public function testMoveAsyncResolvesTrueOnSuccess(): void
    {
        $src = $this->tmpDir . '/source.txt';
        $dst = $this->tmpDir . '/dest.txt';
        file_put_contents($src, 'moved');

        $promise = $this->ops->moveAsync($src, $dst);

        $resolved = false;
        $promise->then(function (bool $result) use (&$resolved): void {
            $resolved = $result;
            Loop::stop();
        });

        Loop::run();

        $this->assertTrue($resolved);
        $this->assertFileDoesNotExist($src);
        $this->assertFileExists($dst);
        $this->assertSame('moved', file_get_contents($dst));
    }

    public function testRenameAsyncReturnsPromise(): void
    {
        $promise = $this->ops->renameAsync('/src', 'new_name');
        $this->assertInstanceOf(PromiseInterface::class, $promise);
    }

    public function testRenameAsyncRenamesFile(): void
    {
        $src = $this->tmpDir . '/oldname.txt';
        file_put_contents($src, 'renamed');

        $promise = $this->ops->renameAsync($src, 'newname.txt');

        $resolved = false;
        $promise->then(function (bool $result) use (&$resolved): void {
            $resolved = $result;
            Loop::stop();
        });

        Loop::run();

        $this->assertTrue($resolved);
        $this->assertFileDoesNotExist($src);
        $this->assertFileExists($this->tmpDir . '/newname.txt');
        $this->assertSame('renamed', file_get_contents($this->tmpDir . '/newname.txt'));
    }

    public function testCopyManyAsyncReturnsPromise(): void
    {
        $promise = $this->ops->copyManyAsync([]);
        $this->assertInstanceOf(PromiseInterface::class, $promise);
    }

    public function testCopyManyAsyncCopiesMultipleFiles(): void
    {
        $map = [
            $this->tmpDir . '/a.txt' => $this->tmpDir . '/copy_a.txt',
            $this->tmpDir . '/b.txt' => $this->tmpDir . '/copy_b.txt',
        ];
        // CF-41 (audit 073, the fixture IS the finding): the original
        // legs here read file_put_contents($map[$tmpDir.'/a.txt'], ...) —
        // the map VALUE is the DESTINATION, so the sources never existed
        // and no copy ever ran. The vacuous self-equality asserts passed
        // on the destination file the fixture itself had just written.
        // Sources belong at the map KEYS; the copy is now the only thing
        // that can create the destinations.
        file_put_contents($this->tmpDir . '/a.txt', 'file a');
        file_put_contents($this->tmpDir . '/b.txt', 'file b');

        $promise = $this->ops->copyManyAsync($map);

        $resolved = null;
        $promise->then(function (array $results) use (&$resolved): void {
            $resolved = $results;
            Loop::stop();
        });

        Loop::run();

        $this->assertNotNull($resolved);
        // CF-41 (audit 073): the old pair here was self-equality —
        // assertSame($map[$src], $dstLiteral) reads the map back against
        // its own value and PASSES ON AN ALL-FAILURE RESULT MAP (it never
        // even looked at $resolved). Assert the contract instead: every
        // source resolved true, and the bytes actually landed on disk.
        $this->assertSame([true, true], [
            $resolved[$this->tmpDir . '/a.txt'] ?? null,
            $resolved[$this->tmpDir . '/b.txt'] ?? null,
        ], 'copyManyAsync answers source => true per CF-21 contract');
        $this->assertSame('file a', file_get_contents($this->tmpDir . '/copy_a.txt'));
        $this->assertSame('file b', file_get_contents($this->tmpDir . '/copy_b.txt'));
    }

    public function testMoveManyAsyncReturnsPromise(): void
    {
        $promise = $this->ops->moveManyAsync([]);
        $this->assertInstanceOf(PromiseInterface::class, $promise);
    }

    public function testMoveManyAsyncMovesMultipleFiles(): void
    {
        file_put_contents($this->tmpDir . '/a.txt', 'move a');
        file_put_contents($this->tmpDir . '/b.txt', 'move b');

        $map = [
            $this->tmpDir . '/a.txt' => $this->tmpDir . '/moved_a.txt',
            $this->tmpDir . '/b.txt' => $this->tmpDir . '/moved_b.txt',
        ];

        $promise = $this->ops->moveManyAsync($map);

        $resolved = null;
        $promise->then(function (array $results) use (&$resolved): void {
            $resolved = $results;
            Loop::stop();
        });

        Loop::run();

        $this->assertNotNull($resolved);
        $this->assertFileDoesNotExist($this->tmpDir . '/a.txt');
        $this->assertFileDoesNotExist($this->tmpDir . '/b.txt');
        $this->assertFileExists($this->tmpDir . '/moved_a.txt');
        $this->assertFileExists($this->tmpDir . '/moved_b.txt');
    }

    public function testCopyAsyncDirectory(): void
    {
        $srcDir = $this->tmpDir . '/src_dir';
        mkdir($srcDir, 0755, true);
        file_put_contents($srcDir . '/file.txt', 'nested');

        $dstDir = $this->tmpDir . '/dst_dir';

        $promise = $this->ops->copyAsync($srcDir, $dstDir);

        $resolved = false;
        $promise->then(function (bool $result) use (&$resolved): void {
            $resolved = $result;
            Loop::stop();
        });

        Loop::run();

        $this->assertTrue($resolved);
        $this->assertFileExists($dstDir . '/file.txt');
        $this->assertSame('nested', file_get_contents($dstDir . '/file.txt'));
    }

    /**
     * Depth cap on the async path: a directory nested deeper than
     * MAX_COPY_DEPTH resolves false rather than recursing without bound.
     * Revert the guard and this resolves true → the test fails.
     */
    public function testCopyAsyncStopsAtMaxDepth(): void
    {
        $depth = AsyncOps::MAX_COPY_DEPTH + 2;
        $deepRoot = $this->tmpDir . '/deep';
        $leaf = $deepRoot . str_repeat('/d', $depth);
        $this->assertTrue(mkdir($leaf, 0755, true), 'setup: deep tree created');
        file_put_contents($leaf . '/leaf.txt', 'bottom');

        $promise = $this->ops->copyAsync($deepRoot, $this->tmpDir . '/deep-copy');

        $resolved = null;
        $promise->then(function (bool $result) use (&$resolved): void {
            $resolved = $result;
            Loop::stop();
        });

        Loop::run();

        $this->assertFalse($resolved, 'copy past MAX_COPY_DEPTH must abort');
    }

    /**
     * M-10 (step 13): copying a symlink must REPLACE an existing
     * destination — the bare symlink() used to fail silently there while
     * the schedule-time "(N overwrote)" count had already advertised a
     * replacement. Revert the unlink-then-link guard and this resolves
     * false with the old destination bytes still in place → red.
     */
    public function testSymlinkCopyReplacesExistingDestination(): void
    {
        $target = $this->tmpDir . '/target.txt';
        file_put_contents($target, 'points-here');
        $src = $this->tmpDir . '/link-src';
        $this->assertTrue(symlink($target, $src), 'setup: source symlink');
        $dst = $this->tmpDir . '/link-dst';
        file_put_contents($dst, 'stale-occupant');

        $resolved = null;
        $this->ops->copyAsync($src, $dst)->then(function (bool $result) use (&$resolved): void {
            $resolved = $result;
            Loop::stop();
        });
        Loop::run();

        $this->assertTrue($resolved, 'symlink copy onto an existing path must succeed');
        $this->assertTrue(is_link($dst), 'destination is a link now, not the old file');
        $this->assertSame($target, readlink($dst));
    }

    /**
     * M-10 parity (step 13): the recursive directory walk replaces an
     * existing inner entry when the source tree carries a symlink of the
     * same name (fresh-destination copies were never the broken case).
     */
    public function testCopyDirReplacesExistingSymlinkEntry(): void
    {
        $srcDir = $this->tmpDir . '/src-tree';
        mkdir($srcDir, 0755, true);
        file_put_contents($srcDir . '/note.txt', 'fresh');
        $this->assertTrue(symlink('elsewhere', $srcDir . '/note-link'), 'setup: inner link');
        $dstDir = $this->tmpDir . '/dst-tree';
        mkdir($dstDir, 0755, true);
        file_put_contents($dstDir . '/note-link', 'occupant');

        $resolved = null;
        $this->ops->copyAsync($srcDir, $dstDir)->then(function (bool $result) use (&$resolved): void {
            $resolved = $result;
            Loop::stop();
        });
        Loop::run();

        $this->assertTrue($resolved);
        $this->assertTrue(is_link($dstDir . '/note-link'), 'inner occupant replaced by the link');
        $this->assertSame('elsewhere', readlink($dstDir . '/note-link'));
    }
    // ------------------------------------------------------- CF-07 engine

    public function testFileLegPreservesModeAndMtime(): void
    {
        $src = $this->tmpDir . '/secret.txt';
        $dst = $this->tmpDir . '/copy.txt';
        file_put_contents($src, 'hush');
        chmod($src, 0600);
        touch($src, 1_600_000_000);

        self::assertTrue(AsyncOps::copyPath($src, $dst));
        clearstatcache();
        self::assertSame(0600, fileperms($dst) & 07777, 'a 0600 secret stays 0600 through copy');
        self::assertSame(1_600_000_000, filemtime($dst));
    }

    public function testFileLegCarriesTheExecBit(): void
    {
        $src = $this->tmpDir . '/tool.sh';
        $dst = $this->tmpDir . '/tool-copy.sh';
        file_put_contents($src, "#!/bin/sh\necho hi\n");
        chmod($src, 0755);

        self::assertTrue(AsyncOps::copyPath($src, $dst));
        clearstatcache();
        self::assertSame(0111, fileperms($dst) & 0111, 'exec bits survive the copy');
    }

    public function testAFailedLegLeavesDestinationIntactAndNoResidue(): void
    {
        $dst = $this->tmpDir . '/victim.txt';
        file_put_contents($dst, 'keep me');

        self::assertFalse(AsyncOps::copyPath($this->tmpDir . '/nope-src.txt', $dst));
        self::assertSame('keep me', file_get_contents($dst), 'a failed copy never touches the old destination');
        self::assertSame([], glob($this->tmpDir . '/*.candyfiles-tmp-*'), 'no temp residue after a failed leg');
    }

    public function testADirectoryDestinationIsCountedAsFailure(): void
    {
        $src = $this->tmpDir . '/file.txt';
        $dstDir = $this->tmpDir . '/occupied-dir';
        file_put_contents($src, 'x');
        mkdir($dstDir);

        self::assertFalse(AsyncOps::copyPath($src, $dstDir));
        self::assertSame([], scandir($dstDir) === false ? [] : array_values(array_diff(scandir($dstDir), ['.', '..'])), 'nothing landed inside the occupied directory');
    }

    public function testRecursiveCopyWithFailingChildRemovesTheCreatedTree(): void
    {
        $src = $this->tmpDir . '/tree';
        $lock = $src . '/locked';
        mkdir($lock, 0755, true);
        file_put_contents($src . '/aaa.txt', 'ok');
        file_put_contents($lock . '/secret.bin', 'nope');
        chmod($lock . '/secret.bin', 0000);
        if (is_readable($lock . '/secret.bin')) {
            $this->markTestSkipped('uid bypasses file modes (running as root?)');
        }

        $dst = $this->tmpDir . '/out';
        self::assertFalse(AsyncOps::copyPath($src, $dst), 'the unreadable child fails the whole copy');
        chmod($lock . '/secret.bin', 0600); // let tearDown delete it

        self::assertDirectoryDoesNotExist($dst, 'a half-tree must not remain as if it were a real copy');
    }

    public function testSymlinkLegCopiesTheLinkItselfDanglingIncluded(): void
    {
        $probe = $this->tmpDir . '/.link-probe';
        if (!@symlink('nowhere', $probe)) {
            $this->markTestSkipped('symlinks unavailable for this user/platform');
        }
        @unlink($probe);

        $link = $this->tmpDir . '/pointer';
        symlink('the-target-need-not-exist', $link);
        $dst = $this->tmpDir . '/pointer-copy';

        self::assertTrue(AsyncOps::copyPath($link, $dst));
        self::assertTrue(is_link($dst));
        self::assertSame('the-target-need-not-exist', readlink($dst));
    }

    public function testSymlinkLegReplacesAnExistingDestination(): void
    {
        $probe = $this->tmpDir . '/.link-probe2';
        if (!@symlink('nowhere', $probe)) {
            $this->markTestSkipped('symlinks unavailable for this user/platform');
        }
        @unlink($probe);

        $link = $this->tmpDir . '/pointer2';
        symlink('fresh-target', $link);
        $dst = $this->tmpDir . '/occupied';
        file_put_contents($dst, 'old file bytes');

        self::assertTrue(AsyncOps::copyPath($link, $dst));
        self::assertTrue(is_link($dst), 'the victim file was replaced by the link (M-10 parity)');
        self::assertSame('fresh-target', readlink($dst));
    }

    /**
     * CF-26 (audit 038): the async move/rename pipeline is TAG-AND-HONOR —
     * @internal until CF-11's landing review decides whether performMove /
     * performRename route through it (with the EXDEV fallback) or ~90 LOC
     * get deleted. This guard fails the moment anyone promotes a tagged
     * surface back to public API without having made that decision.
     */
    public function testDeadAsyncSurfaceCarriesInternalTags(): void
    {
        $tagged = [
            [AsyncOps::class, 'moveAsync'],
            [AsyncOps::class, 'renameAsync'],
            [AsyncOps::class, 'moveManyAsync'],
            [Manager::class, 'copy'],
        ];
        foreach ($tagged as [$class, $method]) {
            $doc = (new \ReflectionMethod($class, $method))->getDocComment();
            self::assertIsString($doc, $class . '::' . $method . ' must keep its docblock');
            self::assertStringContainsString(
                '@internal',
                (string) $doc,
                $class . '::' . $method . ' is test-only surface: it must stay @internal '
                . 'until the CF-11 routing decision lands (CF-26 tag-and-honor).',
            );
        }
        // copyAsync is NOT tagged: copyManyAsync() drives it in production,
        // so pinning the roster from both sides keeps the tag list honest.
        self::assertStringNotContainsString(
            '@internal',
            (string) (new \ReflectionMethod(AsyncOps::class, 'copyAsync'))->getDocComment(),
            'copyAsync is the production copy engine on a tick - a stale @internal here is drift too',
        );
    }

    /**
     * CF-21 (audit 029): the catch arms used to resolve a bare false,
     * annihilating every diagnostic. Through the test-seam engine the thrown
     * class+message now rides the resolution; false stays reserved for real
     * disk refusals (pinned by testCopyAsyncResolvesFalseOnFailure).
     */
    public function testCopyAsyncSurfacesExceptionReasonNotBareFalse(): void
    {
        $ops = new AsyncOps(static function (string $src, string $dst): bool {
            throw new \LogicException('disk on fire');
        });
        $resolved = null;
        $ops->copyAsync('/whatever', '/elsewhere')->then(
            static function (mixed $value) use (&$resolved): void {
                $resolved = $value;
                Loop::stop();
            }
        );
        Loop::run();
        self::assertSame('LogicException: disk on fire', $resolved);
    }

    public function testCopyManyAsyncCarriesReasonPerLegAlongsideSuccesses(): void
    {
        $ok = $this->tmpDir . '/good.txt';
        file_put_contents($ok, 'payload');
        $ops = new AsyncOps(static function (string $src, string $dst) use ($ok): bool {
            if ($src === $ok) {
                return copy($src, $dst);
            }
            throw new \RuntimeException('kaboom on ' . basename($src));
        });
        $resolved = null;
        $ops->copyManyAsync([$ok => $this->tmpDir . '/good-copy.txt', $this->tmpDir . '/doomed' => $this->tmpDir . '/never'])
            ->then(static function (mixed $results) use (&$resolved): void {
                $resolved = $results;
                Loop::stop();
            });
        Loop::run();
        self::assertIsArray($resolved);
        self::assertTrue($resolved[$ok], 'the healthy leg keeps its bool true');
        self::assertSame('RuntimeException: kaboom on doomed', $resolved[$this->tmpDir . '/doomed']);
    }

    public function testCopyManyAsyncNarrowWindowStillSettlesEveryLegKeyed(): void
    {
        $map = [];
        for ($i = 0; $i < 5; $i++) {
            $src = $this->tmpDir . '/n' . $i . '.txt';
            file_put_contents($src, 'leg ' . $i);
            $map[$src] = $this->tmpDir . '/narrow' . $i . '.txt';
        }
        $calls = 0;
        $ops = new AsyncOps(static function (string $src, string $dst) use (&$calls): bool {
            $calls++;
            return copy($src, $dst);
        });
        $resolved = null;
        $ops->copyManyAsync($map, 1)->then(static function (mixed $results) use (&$resolved): void {
            $resolved = $results;
            Loop::stop();
        });
        Loop::run();
        self::assertIsArray($resolved);
        self::assertSame(5, $calls, 'a window of one still runs every leg exactly once');
        self::assertSame(array_fill_keys(array_keys($map), true), $resolved, 'every source keyed true');
    }

    public function testCopyManyAsyncLargeMapRunsEveryLegOnceWithSmallWindow(): void
    {
        // Legs are fed to the semaphore as predecessors settle, so a map much
        // larger than the window must still run each leg exactly once and key
        // every source, with nothing stranded in the dispatch queue.
        $map = [];
        for ($i = 0; $i < 300; $i++) {
            $map['/virtual/src/' . $i] = '/virtual/dst/' . $i;
        }
        $seen = [];
        $started = 0;
        $startedAtProbe = null;
        $ops = new AsyncOps(static function (string $src, string $dst) use (&$seen, &$started, &$startedAtProbe): bool {
            $started++;
            $seen[$src] = ($seen[$src] ?? 0) + 1;
            if ($started === 1) {
                // A tick queued from the first leg runs after the ticks already
                // queued for the legs the window admitted. Under a window of 3
                // only 3 engine calls can have started by then; an unbounded
                // fan-out has queued all 300 and the probe sees 300.
                Loop::futureTick(static function () use (&$started, &$startedAtProbe): void {
                    $startedAtProbe = $started;
                });
            }
            return true;
        });
        $resolved = null;
        $ops->copyManyAsync($map, 3)->then(static function (mixed $results) use (&$resolved): void {
            $resolved = $results;
            Loop::stop();
        });
        Loop::run();
        self::assertIsArray($resolved);
        self::assertCount(300, $seen, 'every leg ran');
        self::assertSame(array_fill(0, 300, 1), array_values($seen), 'each leg ran exactly once');
        self::assertSame(array_fill_keys(array_keys($map), true), $resolved, 'every source keyed true');
        self::assertNotNull($startedAtProbe, 'the in-flight probe ran while legs were still settling');
        self::assertLessThanOrEqual(
            3,
            $startedAtProbe,
            'the semaphore window of 3 bounds the legs started before the probe runs',
        );
    }

    // ------------------------------------------- STEP-01 findAsync cancel

    /**
     * A root with more child directories than one slice scans
     * (FIND_DIRS_PER_TICK): the walk cannot finish in its first tick, so
     * the second slice is a real "later tick" the cancellation can stop.
     *
     * @return string the tree root
     */
    private function wideFindTree(): string
    {
        $root = $this->tmpDir . '/wide';
        mkdir($root, 0755, true);
        for ($i = 1; $i <= AsyncOps::FIND_DIRS_PER_TICK + 1; $i++) {
            mkdir($root . '/d' . $i, 0755, true);
            file_put_contents($root . '/d' . $i . '/deep_hit_' . $i . '.txt', 'x');
        }

        return $root;
    }

    /** @return list<string> the hit basenames of a findAsync resolution */
    private function hitNames(array $r): array
    {
        return array_map(static fn (array $h): string => $h['name'], $r['hits']);
    }

    /**
     * STEP-01 (closes 001): a walk cancelled mid-flight resolves early with
     * what it had collected plus `cancelled: true`, and the queue does NOT
     * drain further — the directories still behind the slice boundary are
     * never scanned. Slice 1 spends its 64-dir budget on the root plus the
     * first 63 children in scandir's LEXICOGRAPHIC order (d1, d10..d19,
     * d2, d20..d29, ... d65, d7, d8, d9), so the two queue entries behind
     * the boundary are d8 and d9. Mutation: remove the alive check at the
     * slice top of findAsync and the second slice runs, deep_hit_8/.txt
     * surfaces and the cancelled key never arrives → this reddens.
     */
    public function testFindAsyncMidWalkCancelResolvesEarlyAndStopsDraining(): void
    {
        $root = $this->wideFindTree();
        $accept = static fn (string $name): bool => true;

        $slices = 0;
        $alive = static function () use (&$slices): bool {
            // First slice runs; the re-arm is refused — the query died
            // between the ticks.
            return $slices++ === 0;
        };

        $resolved = null;
        $this->ops->findAsync($root, 8, 100_000, 1000, $accept, $alive)
            ->then(static function (array $r) use (&$resolved): void {
                $resolved = $r;
                Loop::stop();
            });
        Loop::run();

        self::assertIsArray($resolved, 'the cancelled walk settles its promise');
        self::assertTrue($resolved['cancelled'] ?? false, 'the resolution says cancelled');
        self::assertFalse($resolved['truncated'], 'cancellation is not a budget trip');
        self::assertContains('deep_hit_1.txt', $this->hitNames($resolved), 'hits collected before the cancel are kept');
        self::assertNotContains(
            'deep_hit_8.txt',
            $this->hitNames($resolved),
            'the queue behind the slice boundary was never drained (d8 sorts last-but-one)',
        );
        self::assertNotContains('deep_hit_9.txt', $this->hitNames($resolved), 'and neither was its successor');
        // 65 child rows from the root scan + 63 files from the children the
        // first slice reached; a completed walk answers 130.
        self::assertCount(128, $resolved['hits'], 'exactly one slice of work landed before the stop');
        self::assertSame(2, $slices, 'the probe was consulted at exactly two slice tops; the walk stopped re-arming');
    }

    /**
     * STEP-01: a walk born cancelled does zero filesystem work — the probe
     * is consulted at the first slice top, before any scandir.
     */
    public function testFindAsyncCancelledAtBirthNeverScans(): void
    {
        $root = $this->wideFindTree();
        $acceptCalls = 0;
        $accept = static function (string $name) use (&$acceptCalls): bool {
            $acceptCalls++;

            return true;
        };

        $resolved = null;
        $this->ops->findAsync($root, 8, 100_000, 1000, $accept, static fn (): bool => false)
            ->then(static function (array $r) use (&$resolved): void {
                $resolved = $r;
                Loop::stop();
            });
        Loop::run();

        self::assertIsArray($resolved);
        self::assertTrue($resolved['cancelled'] ?? false);
        self::assertSame([], $resolved['hits'], 'nothing was scanned, so nothing was found');
        self::assertSame(0, $acceptCalls, 'the accept predicate never ran');
    }

    /**
     * STEP-01 BC arm: with no probe the pre-STEP-01 contract stands — the
     * walk drains every tick it needs and its resolution carries no
     * cancelled key at all.
     */
    public function testFindAsyncWithoutProbeStillDrainsToCompletion(): void
    {
        $root = $this->wideFindTree();
        $accept = static fn (string $name): bool => true;

        $resolved = null;
        $this->ops->findAsync($root, 8, 100_000, 1000, $accept)
            ->then(static function (array $r) use (&$resolved): void {
                $resolved = $r;
                Loop::stop();
            });
        Loop::run();

        self::assertIsArray($resolved);
        self::assertArrayNotHasKey('cancelled', $resolved, 'an uncancellable walk answers the pre-STEP-01 shape');
        self::assertFalse($resolved['truncated']);
        self::assertContains(
            'deep_hit_8.txt',
            $this->hitNames($resolved),
            'the directory behind the slice boundary (d8, last-but-one in scandir order) was still reached',
        );
        self::assertCount(130, $resolved['hits'], 'the whole queue drained across the ticks');
    }
}
