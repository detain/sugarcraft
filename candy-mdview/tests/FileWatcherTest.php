<?php

declare(strict_types=1);

namespace SugarCraft\MdView\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\MdView\FileWatcher;

/**
 * @covers \SugarCraft\MdView\FileWatcher
 */
final class FileWatcherTest extends TestCase
{
    public function testHasChangedSinceReturnsFalseForNonExistentFile(): void
    {
        $watcher = new FileWatcher('/non/existent/file.txt');

        self::assertFalse($watcher->hasChangedSince(0));
    }

    public function testHasChangedSinceReturnsFalseWhenNotModified(): void
    {
        $path = sys_get_temp_dir() . '/test_watcher_' . uniqid() . '.txt';
        file_put_contents($path, 'content');

        $mtime = filemtime($path);
        $watcher = new FileWatcher($path);

        self::assertFalse($watcher->hasChangedSince($mtime));

        unlink($path);
    }

    public function testHasChangedSinceDetectsOlderMtime(): void
    {
        $path = sys_get_temp_dir() . '/test_watcher_older_' . uniqid() . '.txt';
        file_put_contents($path, 'initial content');
        $baselineMtime = filemtime($path);
        // Touch the file to an OLDER (smaller) mtime than the baseline.
        touch($path, $baselineMtime - 100);
        $watcher = new FileWatcher($path);
        // hasChangedSince returns true because current mtime !== baseline mtime
        // (even though the file is older, not newer).
        self::assertTrue($watcher->hasChangedSince($baselineMtime));
        unlink($path);
    }

    public function testHasChangedSinceReturnsTrueWhenModified(): void
    {
        $path = sys_get_temp_dir() . '/test_watcher_' . uniqid() . '.txt';
        file_put_contents($path, 'initial content');

        $mtime = filemtime($path);
        $watcher = new FileWatcher($path);

        // Deterministic instead of wall-clock: the edit lands first, then an
        // explicit future mtime GUARANTEES hasChangedSince() sees a value
        // distinct from the baseline on any filesystem granularity (the same
        // future-touch idiom MdViewModelReloadTest uses; touching AFTER the
        // write matters — file_put_contents would rewind a pre-write touch
        // back to "now", inside the very second that caused the race). The
        // old sleep(1) burned ~45% of the suite's runtime anyway.
        file_put_contents($path, 'modified content');
        touch($path, (int) $mtime + 7);
        clearstatcache(true, $path);

        self::assertTrue($watcher->hasChangedSince($mtime));

        unlink($path);
    }

    public function testHasChangedSinceReturnsFalseWhenFileDeleted(): void
    {
        $path = sys_get_temp_dir() . '/test_watcher_deleted_' . uniqid() . '.txt';
        file_put_contents($path, 'content');
        $mtime = filemtime($path);

        $watcher = new FileWatcher($path);
        unlink($path);

        // File no longer exists, should return false
        self::assertFalse($watcher->hasChangedSince($mtime));
    }
    // testConstructorStoresPath removed: its assertion was byte-identical to
    // testHasChangedSinceReturnsFalseForNonExistentFile above (a false
    // answer on a never-existing path proves nothing about stored state).

    public function testSnapshotReturnsDeviceInodeMtimeSizeFourTuple(): void
    {
        $path = sys_get_temp_dir() . '/test_watcher_tuple_' . uniqid() . '.txt';
        file_put_contents($path, 'content');

        $stat = stat($path);
        self::assertIsArray($stat);
        self::assertSame(
            [(int) $stat['dev'], (int) $stat['ino'], (int) $stat['mtime'], (int) $stat['size']],
            FileWatcher::snapshot($path),
        );

        self::assertNull(FileWatcher::snapshot($path . '.missing'));
        unlink($path);
    }

    public function testPollTupleDetectsNewInodeSameMtimeSameSize(): void
    {
        $path = sys_get_temp_dir() . '/test_watcher_rename_' . uniqid() . '.txt';
        $temp = $path . '.tmp';
        file_put_contents($path, 'alpha');

        $baseline = FileWatcher::snapshot($path);
        self::assertIsArray($baseline);

        // Editor-style rewrite: same length, same second, but the bytes land
        // on a NEW inode and are renamed onto the target — invisible to the
        // old (mtime, size) pair, visible to the widened fingerprint.
        file_put_contents($temp, 'bravo');
        touch($temp, (int) $baseline[2]);
        self::assertTrue(rename($temp, $path));

        $moved = FileWatcher::pollTuple(
            $path,
            $baseline[0],
            $baseline[1],
            $baseline[2],
            $baseline[3],
        );
        self::assertIsArray($moved);
        self::assertNotSame($baseline[1], $moved[1]);

        // Riding the NEW tuple forward reports no further change.
        self::assertNull(FileWatcher::pollTuple(
            $path,
            $moved[0],
            $moved[1],
            $moved[2],
            $moved[3],
        ));

        unlink($path);
        self::assertFalse(is_file($temp));
    }

    public function testPollTupleMissesSameInodeRestore(): void
    {
        $path = sys_get_temp_dir() . '/test_watcher_restore_' . uniqid() . '.txt';
        file_put_contents($path, 'alpha');

        $baseline = FileWatcher::snapshot($path);
        self::assertIsArray($baseline);

        // The (narrowly) invisible case, documented rather than over-claimed:
        // an in-place overwrite of the SAME inode preserving both the
        // second-granularity mtime and the byte size never moves off the
        // baseline — that case belongs to `r`, not to the sweep.
        file_put_contents($path, 'bravo');
        touch($path, (int) $baseline[2]);

        self::assertNull(FileWatcher::pollTuple(
            $path,
            $baseline[0],
            $baseline[1],
            $baseline[2],
            $baseline[3],
        ));

        unlink($path);
    }
}
