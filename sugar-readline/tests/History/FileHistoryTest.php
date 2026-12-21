<?php

declare(strict_types=1);

namespace SugarCraft\Readline\Tests\History;

use PHPUnit\Framework\TestCase;
use SugarCraft\Readline\History\FileHistory;

final class FileHistoryTest extends TestCase
{
    private string $tmpDir;
    private string $historyFile;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . '/sugar_readline_test_' . uniqid();
        mkdir($this->tmpDir);
        $this->historyFile = $this->tmpDir . '/history';
    }

    protected function tearDown(): void
    {
        $files = glob($this->tmpDir . '/*');
        foreach ($files as $file) {
            unlink($file);
        }
        rmdir($this->tmpDir);
    }

    public function testCreatesFileIfAbsent(): void
    {
        $this->assertFileDoesNotExist($this->historyFile);
        new FileHistory($this->historyFile);
        $this->assertFileExists($this->historyFile);
    }

    public function testPushPersistsToFile(): void
    {
        $h = new FileHistory($this->historyFile);
        $h->push('hello');
        $h->push('world');

        $contents = file_get_contents($this->historyFile);
        $this->assertSame("hello\nworld\n", $contents);
    }

    public function testLoadsExistingEntriesOnConstruction(): void
    {
        file_put_contents($this->historyFile, "existing\nentries\n");

        $h = new FileHistory($this->historyFile);

        $this->assertSame('entries', $h->getPrevious());
        $this->assertSame('existing', $h->getPrevious());
    }

    public function testPushIgnoresDuplicateOfLastEntryOnDisk(): void
    {
        file_put_contents($this->historyFile, "hello\n");

        $h = new FileHistory($this->historyFile);
        $h->push('hello'); // duplicate of on-disk last entry — ignored

        $h->getPrevious(); // should still go to 'hello'
        $this->assertNull($h->getNext()); // then back to live
    }

    public function testDuplicateInMemoryPushDoesNotRewriteFile(): void
    {
        $h = new FileHistory($this->historyFile);
        $h->push('first');
        $h->push('second');
        $h->push('first'); // duplicate of in-memory last entry — ignored, no file write

        $contents = file_get_contents($this->historyFile);
        $this->assertSame("first\nsecond\n", $contents);
    }

    public function testClearRemovesEntriesFromMemoryAndFile(): void
    {
        $h = new FileHistory($this->historyFile);
        $h->push('one');
        $h->push('two');
        $h->clear();

        $this->assertNull($h->getPrevious());
        $this->assertSame('', file_get_contents($this->historyFile));
    }

    public function testResetClearsNavigationWithoutClearingEntries(): void
    {
        $h = new FileHistory($this->historyFile);
        $h->push('a');
        $h->push('b');
        $h->getPrevious(); // navigate to 'b'

        $h->reset();

        // Entries still exist.
        $this->assertSame('b', $h->getPrevious());
        $this->assertSame('a', $h->getPrevious());
    }

    public function testEmptyLineNotPersisted(): void
    {
        $h = new FileHistory($this->historyFile);
        $h->push('');
        $h->push('valid');

        $contents = trim(file_get_contents($this->historyFile));
        $this->assertSame('valid', $contents);
    }

    public function testNewlineOnlyLineNotPersisted(): void
    {
        file_put_contents($this->historyFile, "hello\n\nworld\n");

        $h = new FileHistory($this->historyFile);

        // The empty line should be skipped during load.
        $this->assertSame('world', $h->getPrevious());
        $this->assertSame('hello', $h->getPrevious());
    }

    // =========================================================================
    // Deferred writes — flush()
    // =========================================================================

    private function deferred(): FileHistory
    {
        return new FileHistory($this->historyFile, 0, '', true);
    }

    public function testDeferredPushDoesNotTouchDiskUntilFlush(): void
    {
        $h = $this->deferred();
        $h->push('one');
        $h->push('two');

        // In-memory navigation sees the entries immediately...
        $this->assertSame('two', $h->getPrevious());
        // ...but nothing hits the file until flush().
        $this->assertSame('', file_get_contents($this->historyFile));
    }

    public function testFlushPersistsQueuedEntriesInOrder(): void
    {
        $h = $this->deferred();
        $h->push('one');
        $h->push('two');
        $h->flush();

        $this->assertSame("one\ntwo\n", file_get_contents($this->historyFile));
    }

    public function testFlushIsIdempotent(): void
    {
        $h = $this->deferred();
        $h->push('one');
        $h->flush();
        $h->flush(); // second flush has nothing pending — must not duplicate

        $this->assertSame("one\n", file_get_contents($this->historyFile));
    }

    public function testDestructFlushesPendingEntries(): void
    {
        $h = $this->deferred();
        $h->push('persisted');
        unset($h);

        $this->assertSame("persisted\n", file_get_contents($this->historyFile));
    }

    public function testDeferredEntriesVisibleToFreshInstanceAfterFlush(): void
    {
        $h = $this->deferred();
        $h->push('alpha');
        $h->push('beta');
        $h->flush();

        $fresh = new FileHistory($this->historyFile);
        $this->assertSame('beta', $fresh->getPrevious());
        $this->assertSame('alpha', $fresh->getPrevious());
    }

    public function testDeferredAppendsAfterExistingContent(): void
    {
        file_put_contents($this->historyFile, "old\n");

        $h = $this->deferred();
        $h->push('new');
        $h->flush();

        $this->assertSame("old\nnew\n", file_get_contents($this->historyFile));
    }

    public function testDeferredDedupsAgainstLoadedEntries(): void
    {
        file_put_contents($this->historyFile, "old\n");

        $h = $this->deferred();
        $h->push('old'); // already on disk (loaded into memory) — skipped
        $h->flush();

        $this->assertSame("old\n", file_get_contents($this->historyFile));
    }

    public function testDestroyedCloneDoesNotFlushOriginalsQueue(): void
    {
        // TextPrompt clones its history per operation; a dying clone must not
        // write (and later duplicate) the original's queued entries.
        $h = $this->deferred();
        $h->push('queued');

        $clone = clone $h;
        unset($clone);
        $this->assertSame('', file_get_contents($this->historyFile));

        $h->flush();
        $this->assertSame("queued\n", file_get_contents($this->historyFile));
    }

    public function testClearDropsPendingWrites(): void
    {
        $h = $this->deferred();
        $h->push('doomed');
        $h->clear();
        $h->flush();

        $this->assertSame('', file_get_contents($this->historyFile));
        $this->assertNull($h->getPrevious());
    }

    public function testHistoryFileHasRestrictivePermissions(): void
    {
        $h = new FileHistory($this->historyFile);
        $h->push('secret');

        $this->assertSame(0600, fileperms($this->historyFile) & 0777);
    }

    // =========================================================================
    // Security — temp-file hardening (tempnam + chmod-before-write)
    // =========================================================================

    /** The pre-fix predictable temp path an attacker could target. */
    private function predictedTempPath(): string
    {
        return $this->tmpDir . '/.history.tmp.' . getmypid();
    }

    /**
     * A symlink pre-planted at the old predictable temp path must NOT be
     * followed by the append write. With the predictable-name code,
     * fopen($tempFile, 'w') opened the attacker's symlink target and wrote
     * history content through it (info leak / file corruption).
     */
    public function testSymlinkPreplantDefeatedOnAppend(): void
    {
        $victim = $this->tmpDir . '/victim';
        file_put_contents($victim, 'VICTIM');
        $predicted = $this->predictedTempPath();
        if (!@symlink($victim, $predicted)) {
            $this->markTestSkipped('symlink() not supported on this platform');
        }

        try {
            $h = new FileHistory($this->historyFile, 0, $this->tmpDir);
            $h->push('secret-command');

            // Victim untouched — the write did not follow the symlink.
            $this->assertSame('VICTIM', file_get_contents($victim));
            // History was written to its own (unpredictable) temp, then renamed.
            $this->assertStringContainsString('secret-command', file_get_contents($this->historyFile));
        } finally {
            if (is_link($predicted) || file_exists($predicted)) {
                @unlink($predicted);
            }
        }
    }

    /**
     * A symlink pre-planted at the old predictable temp path must NOT be
     * followed by clear(). With the predictable-name code,
     * file_put_contents($tempFile, '') truncated the symlink's target —
     * arbitrary-file truncation.
     */
    public function testSymlinkPreplantDefeatedOnClear(): void
    {
        $victim = $this->tmpDir . '/victim';
        file_put_contents($victim, 'VICTIM');
        $predicted = $this->predictedTempPath();
        if (!@symlink($victim, $predicted)) {
            $this->markTestSkipped('symlink() not supported on this platform');
        }

        try {
            $h = new FileHistory($this->historyFile, 0, $this->tmpDir);
            $h->clear();

            // Victim not truncated — clear() did not write through the symlink.
            $this->assertSame('VICTIM', file_get_contents($victim));
        } finally {
            if (is_link($predicted) || file_exists($predicted)) {
                @unlink($predicted);
            }
        }
    }

    /**
     * Under a permissive umask a naive create would be world-readable; the
     * chmod-before-write ordering must still yield an owner-only 0600 file.
     */
    public function testHistoryFileIs0600UnderPermissiveUmask(): void
    {
        $oldUmask = umask(0);
        try {
            $h = new FileHistory($this->historyFile, 0, $this->tmpDir);
            $h->push('cmd');

            $this->assertSame(0600, fileperms($this->historyFile) & 0777);
        } finally {
            umask($oldUmask);
        }
    }

    /**
     * Finding 055: the constructor used to `touch()` the file, and touch
     * obeys the process umask — under the common 022 the history file was
     * born 0644 and only tightened afterwards. The mode is now 0600 at the
     * moment of creation, so the class's own "chmod 0600 BEFORE content"
     * law holds for the birth path too, not just for the temp files.
     */
    public function testHistoryFileIsBorn0600UnderTheCommonUmask(): void
    {
        $oldUmask = umask(0022);
        try {
            $path = $this->tmpDir . '/born';
            new FileHistory($path, 0, $this->tmpDir);

            clearstatcache();
            $this->assertSame(0600, fileperms($path) & 0777, 'owner-only at birth, not tightened after the fact');
        } finally {
            umask($oldUmask);
        }
    }

    /**
     * The mechanism behind the mode pin: the create arm is the sidecar's own
     * tooling — an exclusive create inside a 0077 umask with the mask
     * restored around it, then the lstat identity proof on that handle, and
     * no followable `touch()` left anywhere in the birth.
     */
    public function testBirthArmIsAnExclusiveCreateUnderA0077Umask(): void
    {
        $src = (string) file_get_contents(__DIR__ . '/../../src/History/FileHistory.php');
        $this->assertSame(0, substr_count($src, 'touch($this->filePath'), 'touch() obeys the umask, so the birth must not use it');

        $start = strpos($src, 'private function createBirthFile');
        $end = strpos($src, 'Graceful-degradation entry point');
        $this->assertIsInt($start);
        $this->assertIsInt($end);
        $body = substr($src, $start, $end - $start);

        $this->assertMatchesRegularExpression(
            '/umask\(0077\).*fopen\(\$this->filePath, .x.\).*umask\(\$umask\)/s',
            $body,
            'owner-only exclusive create with the caller mask restored around it'
        );

        $open = strpos($body, "'x'");
        $proof = strpos($body, 'handleProofFailure');
        $this->assertIsInt($open);
        $this->assertIsInt($proof);
        $this->assertLessThan($proof, $open, 'the identity proof runs on the handle the create returned');
    }

    // =========================================================================
    // Append fast-path — byte parity with the rewrite fallback
    // =========================================================================

    /**
     * Several sequential push()es via the in-place LOCK_EX append fast-path must
     * lay down exactly the bytes the read-and-rewrite fallback would have, and a
     * fresh instance must reload them newest-first. Pinned bytes so reverting the
     * fast path to the rewrite keeps this green (both produce identical output).
     */
    public function testAppendFastPathMatchesRewriteBytesAndReload(): void
    {
        $h = new FileHistory($this->historyFile);
        $h->push('alpha');
        $h->push('beta');
        $h->push('gamma');

        $this->assertSame("alpha\nbeta\ngamma\n", file_get_contents($this->historyFile));

        $fresh = new FileHistory($this->historyFile);
        $this->assertSame('gamma', $fresh->getPrevious());
        $this->assertSame('beta', $fresh->getPrevious());
        $this->assertSame('alpha', $fresh->getPrevious());
        $this->assertNull($fresh->getPrevious());
    }

    /**
     * When the existing file lacks a trailing newline the fast-path check fails
     * and the rewrite fallback treats the unterminated tail as a crash
     * fragment (finding 064): it is DROPPED, not terminated-and-promoted to an
     * entry — and nothing is ever glued into the new line.
     */
    public function testAppendDropsUnterminatedTailFragment(): void
    {
        file_put_contents($this->historyFile, 'old'); // no trailing "\n"

        $h = new FileHistory($this->historyFile);
        $this->assertSame([], $h->entries(), 'load drops the unterminated fragment too');
        $h->push('new');

        $this->assertSame("new\n", file_get_contents($this->historyFile));
    }

    /**
     * Two independent instances appending in turn (each loads, then pushes) must
     * not corrupt the file — the fast path serializes writes under LOCK_EX and
     * only ever appends whole newline-terminated records.
     */
    public function testMultiInstanceAppendDoesNotCorrupt(): void
    {
        $a = new FileHistory($this->historyFile);
        $a->push('one');
        unset($a);

        $b = new FileHistory($this->historyFile);
        $b->push('two');
        unset($b);

        $c = new FileHistory($this->historyFile);
        $c->push('three');
        unset($c);

        $this->assertSame("one\ntwo\nthree\n", file_get_contents($this->historyFile));

        $fresh = new FileHistory($this->historyFile);
        $this->assertSame('three', $fresh->getPrevious());
        $this->assertSame('two', $fresh->getPrevious());
        $this->assertSame('one', $fresh->getPrevious());
    }

    /**
     * The sync-path dup guard reads the last on-disk entry via a bounded tail
     * read. Simulate another process appending an entry AFTER this instance
     * loaded (so the in-memory guard can't catch it): pushing that same line
     * must be suppressed by peekLastOnDisk() finding the true tail of a long
     * file, leaving no duplicate.
     */
    public function testDupGuardFindsTailInLongFile(): void
    {
        $lines = '';
        for ($i = 0; $i < 499; $i++) {
            $lines .= "entry{$i}\n";
        }
        file_put_contents($this->historyFile, $lines);

        $h = new FileHistory($this->historyFile); // loads entry0..entry498

        // Another process appends a fresh entry this instance never loaded.
        file_put_contents($this->historyFile, "entry499\n", FILE_APPEND);
        $expected = $lines . "entry499\n";

        $h->push('entry499'); // in-memory miss; peekLastOnDisk() must catch it

        $this->assertSame($expected, file_get_contents($this->historyFile));
    }

    /**
     * The bounded tail read must still recover the last content line when it is
     * longer than the read chunk (4096 bytes), so the dup guard works on a
     * concurrently-appended oversized entry.
     */
    public function testDupGuardHandlesLineLongerThanChunk(): void
    {
        $long = str_repeat('x', 5000);
        file_put_contents($this->historyFile, "short\n");

        $h = new FileHistory($this->historyFile); // loads only "short"

        // Concurrent append of an oversized entry (> one 4096-byte read chunk).
        file_put_contents($this->historyFile, "{$long}\n", FILE_APPEND);

        $h->push($long); // peekLastOnDisk() must reassemble the tail across chunks

        $this->assertSame("short\n{$long}\n", file_get_contents($this->historyFile));
    }

    // =========================================================================
    // load() dedup + maxHistory eviction — O(1) hash-set parity
    // =========================================================================

    /**
     * Non-adjacent duplicates in the file collapse to the first occurrence's
     * slot, newest-first, exactly as the old in_array() dedup did. Pinned order
     * guards the hash-set rewrite against an O(n) regression.
     */
    public function testLoadDedupsNonAdjacentDuplicates(): void
    {
        // oldest -> newest: A, B, A, C  =>  newest-first result: C, B, A
        file_put_contents($this->historyFile, "A\nB\nA\nC\n");

        $h = new FileHistory($this->historyFile);

        $this->assertSame('C', $h->getPrevious());
        $this->assertSame('B', $h->getPrevious());
        $this->assertSame('A', $h->getPrevious());
        $this->assertNull($h->getPrevious());
    }

    /**
     * maxHistory caps the loaded set to the newest N entries, evicting oldest.
     */
    public function testLoadEvictsToMaxHistory(): void
    {
        file_put_contents($this->historyFile, "A\nB\nC\nD\n");

        $h = new FileHistory($this->historyFile, 2); // keep newest 2

        $this->assertSame('D', $h->getPrevious());
        $this->assertSame('C', $h->getPrevious());
        $this->assertNull($h->getPrevious()); // A, B evicted
    }

    /**
     * Eviction and dedup interact: once the cap evicts an entry, a later
     * duplicate of that evicted line is re-admitted. The hash set must forget
     * evicted entries, matching an in_array() over the live (post-eviction)
     * history. File A,B,C,A @ max 2 => newest-first A,C.
     */
    public function testLoadEvictionReadmitsDuplicateOfEvictedEntry(): void
    {
        file_put_contents($this->historyFile, "A\nB\nC\nA\n");

        $h = new FileHistory($this->historyFile, 2);

        $this->assertSame('A', $h->getPrevious());
        $this->assertSame('C', $h->getPrevious());
        $this->assertNull($h->getPrevious());
    }

    /**
     * A history file left world-readable by an older tool or a permissive
     * umask is tightened to 0600 at construction — history can hold secrets.
     */
    public function testPreExistingLooseFileIsTightenedTo0600(): void
    {
        file_put_contents($this->historyFile, "old\n");
        chmod($this->historyFile, 0644);
        clearstatcache();
        $this->assertSame(0644, fileperms($this->historyFile) & 0777);

        new FileHistory($this->historyFile);

        clearstatcache();
        $this->assertSame(0600, fileperms($this->historyFile) & 0777);
    }

    /**
     * Persistence failure is loud, never a silent drop: if the write lock
     * itself cannot be opened, push() refuses the entry. (tempnam()'s own
     * false branch is unreachable in practice — it falls back to the system
     * temp dir — so this is the deterministic arm of the same contract;
     * rename() failures across filesystems throw alongside it.)
     */
    public function testUnopenableWriteLockThrowsLoudly(): void
    {
        file_put_contents($this->historyFile, "clean-tail\n");
        // Plant a DIRECTORY at the sidecar lock path so fopen('c') must fail.
        $lockDir = $this->historyFile . '.lock';
        mkdir($lockDir);

        $h = new FileHistory($this->historyFile);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('cannot open history write lock');

        try {
            $h->push('extra');
        } finally {
            rmdir($lockDir);
        }
    }

    /**
     * Cross-process discipline: the append fast path AND the rewrite both run
     * under an exclusive sidecar lock (<path>.lock — the target's inode is
     * replaced by rename, so the stable rendezvous is the sidecar). A second
     * process must therefore queue behind a writer that is holding it.
     *
     * The discriminating leg is timing: the "hold" child parks on the lock
     * for 400 ms after announcing READY; the "push" child spawned behind it
     * must block roughly that long. Strip the lock and the push child sails
     * through in milliseconds while the content assert stays green — the
     * wall-time floor is what a lock-neutering mutation reddens.
     */
    public function testConcurrentProcessWritesSerializeOnTheSidecarLock(): void
    {
        // Newline-terminated start: the push child takes the append fast path.
        file_put_contents($this->historyFile, "base\n");
        chmod($this->historyFile, 0600);
        $child = \realpath(__DIR__ . '/../Support/history_lock_probe_child.php');
        $this->assertIsString($child);

        // NOTE: proc_open's pipe descriptors EBADF on some builds/environments
        // (the spawn succeeds, the write reaches disk, only the parent-side
        // pipe read is broken), so the probe drives plain popen children and
        // uses file polling for completion.
        $holdCmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($child)
            . ' hold ' . escapeshellarg($this->historyFile) . ' from-hold 2>&1';
        $pushCmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($child)
            . ' push ' . escapeshellarg($this->historyFile) . ' from-push 2>&1';

        $hold = popen($holdCmd, 'r');
        $this->assertIsResource($hold);
        try {
            stream_set_timeout($hold, 5);
            $readyLine = fgets($hold);
            $this->assertIsString($readyLine);
            $this->assertStringContainsString('READY', $readyLine, 'hold child failed to take the lock');

            $pushStart = microtime(true);
            $push = popen($pushCmd, 'r');
            $this->assertIsResource($push);
            stream_set_timeout($push, 10);
            $pushOut = (string) stream_get_contents($push);
            $pushElapsed = microtime(true) - $pushStart;
            pclose($push);
            $this->assertStringContainsString('DONE', $pushOut, 'push child failed: ' . $pushOut);

            $holdOut = (string) stream_get_contents($hold);
            $this->assertStringContainsString('DONE', $holdOut, 'hold child failed: ' . $holdOut);
        } finally {
            if (\is_resource($hold)) {
                pclose($hold);
            }
        }

        $contents = file_get_contents($this->historyFile);
        $this->assertIsString($contents);
        $this->assertStringContainsString("from-hold\n", $contents);
        $this->assertStringContainsString("from-push\n", $contents);
        // Hold sleeps 400 ms after READY; PHP startup is ~50 ms, so a
        // lock-respecting push lands above 250 ms while a lock-free mutant
        // finishes under that floor — the wall-time assert is what a
        // lock-neutering mutation reddens.
        $this->assertGreaterThanOrEqual(0.25, $pushElapsed, 'push child did not wait on the write lock');
    }

    // =========================================================================
    // On-disk escaping, disk bounding, and the symlink refusal
    // =========================================================================

    public function testEmbeddedNewlineSurvivesRoundTripAsOneEntry(): void
    {
        // A pasted or vi-recalled entry can carry raw LFs. Written unescaped
        // it split into TWO entries on reload — forging commands into a
        // shell's history replay. The store now writes bash-style escapes.
        $h = new FileHistory($this->historyFile);
        $h->push("ls\nrm -rf /");

        $raw = (string) file_get_contents($this->historyFile);
        $this->assertStringNotContainsString("ls\nrm", $raw, 'the raw LF must not reach the file');
        $this->assertStringContainsString('ls\\nrm -rf /', $raw);

        $reloaded = new FileHistory($this->historyFile);
        $this->assertSame("ls\nrm -rf /", $reloaded->getPrevious());
        $this->assertNull($reloaded->getPrevious(), 'the entry must reload as exactly one line');
    }

    public function testBackslashRoundTripKeepsEntriesByteExact(): void
    {
        $h = new FileHistory($this->historyFile);
        $h->push('path\\to\\file');
        $h->push('literal \\n two chars');
        $h->push("carriage\rreturn");

        $reloaded = new FileHistory($this->historyFile);
        $this->assertSame("carriage\rreturn", $reloaded->getPrevious());
        $this->assertSame('literal \\n two chars', $reloaded->getPrevious());
        $this->assertSame('path\\to\\file', $reloaded->getPrevious());
    }

    public function testMaxHistoryBoundsTheFileNotJustMemory(): void
    {
        // The cap used to evict only the in-memory list; the file grew
        // without bound because every push appended before eviction.
        $h = new FileHistory($this->historyFile, 3);
        foreach (['e1', 'e2', 'e3', 'e4', 'e5', 'e6'] as $entry) {
            $h->push($entry);
        }

        $lines = array_values(array_filter(explode("\n", (string) file_get_contents($this->historyFile)), static fn ($l) => $l !== '' && $l !== '#sugar-readline-history/v2'));
        $this->assertSame(['e4', 'e5', 'e6'], $lines, 'file keeps exactly the newest cap entries, oldest-first');

        $reloaded = new FileHistory($this->historyFile, 3);
        $this->assertSame('e6', $reloaded->getPrevious());
        $this->assertSame('e5', $reloaded->getPrevious());
        $this->assertSame('e4', $reloaded->getPrevious());
        $this->assertNull($reloaded->getPrevious());
    }

    public function testDeferredWritesFlushHonoursTheDiskCap(): void
    {
        $h = new FileHistory($this->historyFile, 2, '', true);
        $h->push('d1');
        $h->push('d2');
        $h->push('d3');
        $h->flush();

        $lines = array_values(array_filter(explode("\n", (string) file_get_contents($this->historyFile)), static fn ($l) => $l !== '' && $l !== '#sugar-readline-history/v2'));
        $this->assertSame(['d2', 'd3'], $lines);
    }

    public function testBoundedCapMergesForeignEntriesAlreadyOnDisk(): void
    {
        // Another shell appended entries this process never saw. The
        // bounded rewrite must merge (oldest-first) and keep the newest
        // cap entries, not just what memory holds.
        file_put_contents($this->historyFile, "shared-a\nshared-b\n");
        $h = new FileHistory($this->historyFile, 2);
        $h->push('mine');
        // Finding 016 moved the bounded rewrite off the per-push path: the
        // raw file is a bounded superset until a trim fires. flush() is the
        // documented checkpoint that forces the merged, cap-trimmed view.
        $h->flush();

        $lines = array_values(array_filter(explode("\n", (string) file_get_contents($this->historyFile)), static fn ($l) => $l !== '' && $l !== '#sugar-readline-history/v2'));
        $this->assertSame(['shared-b', 'mine'], $lines);
    }

    public function testRefusesSymlinkedHistoryFileAtConstruction(): void
    {
        // A planted ~/.shell_history -> ~/.bashrc symlink turned every push
        // into an append into the victim, and the 0600 chmod into a victim
        // permission rewrite. The store must refuse before touching it.
        $victim = $this->tmpDir . '/victim';
        file_put_contents($victim, "original victim content\n");
        symlink($victim, $this->historyFile);

        $threw = false;
        try {
            new FileHistory($this->historyFile);
        } catch (\RuntimeException $e) {
            $threw = true;
            $this->assertStringContainsString('symlink', $e->getMessage());
        }
        $this->assertTrue($threw, 'construction must refuse a symlinked history path');
        $this->assertSame("original victim content\n", file_get_contents($victim), 'the victim must stay untouched');
    }

    public function testRefusesSymlinkPlantedAfterConstruction(): void
    {
        $h = new FileHistory($this->historyFile);
        $h->push('before');

        $victim = $this->tmpDir . '/victim2';
        file_put_contents($victim, "innocent\n");
        unlink($this->historyFile);
        symlink($victim, $this->historyFile);

        $threw = false;
        try {
            $h->push('after');
        } catch (\RuntimeException $e) {
            $threw = true;
        }
        $this->assertTrue($threw, 'writes must re-check the symlink under the lock');
        $this->assertSame("innocent\n", file_get_contents($victim));
    }

    /**
     * Finding 019: PHP tempnam() silently falls back to the system temp dir
     * when its argument is missing or unwritable — every atomic swap would
     * stage cross-filesystem, EXDEV-fail the rename, and the write path
     * would degrade permanently to the non-atomic copy rung. The ctor now
     * refuses an unusable tempDir loudly at construction.
     */
    public function testCtorRefusesMissingTempDir(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('temp directory');
        new FileHistory($this->historyFile, 0, $this->tmpDir . '/nope');
    }

    public function testCtorRefusesUnwritableTempDir(): void
    {
        if (!\function_exists('posix_geteuid') || \posix_geteuid() === 0) {
            $this->markTestSkipped('root ignores directory permission bits');
        }
        $locked = $this->tmpDir . '/locked';
        mkdir($locked, 0500);
        try {
            $this->expectException(\InvalidArgumentException::class);
            new FileHistory($this->historyFile, 0, $locked);
        } finally {
            chmod($locked, 0700);
            rmdir($locked);
        }
    }

    /** The graceful-degradation arm turns the same refusal into a null. */
    public function testTryOpenDeclinesUnusableTempDir(): void
    {
        $history = @FileHistory::tryOpen($this->historyFile, 0, $this->tmpDir . '/nope');
        $this->assertNull($history);
        $this->assertFileExists($this->historyFile, 'the file arm passed before the tempDir refusal');
    }

    /**
     * The capped rung of a deferred flush is the bounded merge rewrite, not
     * the unlimited append fast-path — with the shell-history default cap
     * (sr-S13) every capped store now takes this arm at flush time.
     */
    public function testCappedDeferredFlushTakesTheBoundedRewrite(): void
    {
        $h = new FileHistory($this->historyFile, 2, deferWrites: true);
        $h->push('a');
        $h->push('b');
        $h->push('c');
        self::assertSame('', (string) file_get_contents($this->historyFile), 'deferred: nothing written yet');

        $h->flush();

        self::assertSame("#sugar-readline-history/v2\nb\nc\n", (string) file_get_contents($this->historyFile));
        self::assertSame(['c', 'b'], $h->entries());
    }
}
