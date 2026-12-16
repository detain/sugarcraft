<?php

declare(strict_types=1);

namespace SugarCraft\CodeShot\Tests;

use SugarCraft\CodeShot\FileOutputWriter;
use SugarCraft\CodeShot\OutputWriter;
use PHPUnit\Framework\TestCase;

final class FileOutputWriterTest extends TestCase
{
    private string $tempDir;
    private string $tempFile;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tempDir = sys_get_temp_dir() . '/candy-codeshot-test-' . uniqid();
        mkdir($this->tempDir, 0777, true);
        $this->tempFile = $this->tempDir . '/output.txt';
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        if (isset($this->tempFile) && file_exists($this->tempFile)) {
            unlink($this->tempFile);
        }
        if (isset($this->tempDir) && is_dir($this->tempDir)) {
            rmdir($this->tempDir);
        }
    }

    public function testImplementsOutputWriterInterface(): void
    {
        $writer = new FileOutputWriter($this->tempFile);
        $this->assertInstanceOf(OutputWriter::class, $writer);
    }

    public function testWriteCreatesFile(): void
    {
        $writer = new FileOutputWriter($this->tempFile);
        $writer->write('hello world');

        $this->assertFileExists($this->tempFile);
        $this->assertSame('hello world', file_get_contents($this->tempFile));
    }

    public function testWriteAppendsToFile(): void
    {
        $writer = new FileOutputWriter($this->tempFile);
        $writer->write('part1');
        $writer->write('part2');

        $this->assertSame('part1part2', file_get_contents($this->tempFile));
    }

    public function testFlushWritesToDisk(): void
    {
        $writer = new FileOutputWriter($this->tempFile);
        $writer->write('test content');
        $writer->flush();

        // After flush, content should be readable even before close/destruct
        $this->assertSame('test content', file_get_contents($this->tempFile));
    }

    public function testCloseClosesFileHandle(): void
    {
        $writer = new FileOutputWriter($this->tempFile);
        $writer->write('content');
        $writer->close();

        // File should still have content after close
        $this->assertSame('content', file_get_contents($this->tempFile));
    }

    public function testConstructorThrowsOnInvalidPath(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/Failed to open file for writing/');

        new FileOutputWriter('/nonexistent/path/that/cannot/be/created/file.txt');
    }

    public function testAMissingDirectoryDoorThrowsWithoutADiagnostic(): void
    {
        // fopen() used to emit "Failed to open stream" as an E_WARNING on the way to
        // returning false, so the refusal arrived after the noise (and red under this
        // library's failOnWarning gate). The door is now a throw with the path named, and
        // nothing at all reaches the error handler.
        $unopenablePath = '/candy-codeshot-e739-missing-directory/deeper/file.txt';
        [$diagnostics, $thrown] = $this->e739CaptureDoorAttempt($unopenablePath);

        $this->assertSame([], $diagnostics, 'the refusal must not emit a PHP diagnostic');
        $this->assertInstanceOf(\RuntimeException::class, $thrown);
        $this->assertStringContainsString('Failed to open file for writing', $thrown->getMessage());
        $this->assertStringContainsString($unopenablePath, $thrown->getMessage());
        $this->assertStringContainsString('directory does not exist', $thrown->getMessage());
    }

    public function testADirectoryPathDoorThrowsWithoutADiagnostic(): void
    {
        // A directory is a path the class used to warn about ("Is a directory") before it
        // refused; now it is refused by inspection.
        [$diagnostics, $thrown] = $this->e739CaptureDoorAttempt($this->tempDir);

        $this->assertSame([], $diagnostics);
        $this->assertInstanceOf(\RuntimeException::class, $thrown);
        $this->assertStringContainsString($this->tempDir, $thrown->getMessage());
        $this->assertStringContainsString('path is a directory', $thrown->getMessage());
    }

    public function testAnUnwritableExistingFileDoorThrowsWithoutADiagnostic(): void
    {
        // Skipped where the filesystem hands writes to anybody (a root run ignores the
        // mode bits, so fopen would genuinely succeed and there is nothing to pin).
        if (file_put_contents($this->tempFile, 'seed') === false) {
            $this->markTestSkipped('could not seed the read-only fixture file');
        }
        chmod($this->tempFile, 0444);
        clearstatcache(true, $this->tempFile);

        if (is_writable($this->tempFile)) {
            chmod($this->tempFile, 0644);
            $this->markTestSkipped('this filesystem reports a 0444 file as writable');
        }

        [$diagnostics, $thrown] = $this->e739CaptureDoorAttempt($this->tempFile);

        chmod($this->tempFile, 0644);
        $this->assertSame([], $diagnostics);
        $this->assertInstanceOf(\RuntimeException::class, $thrown);
        $this->assertStringContainsString('file is not writable', $thrown->getMessage());
    }

    public function testAWritablePathStillOpensThroughThePreChecks(): void
    {
        // Positive polarity for the door: every guard above must stay inert on a path a
        // write-open can serve.
        $writer = new FileOutputWriter($this->tempFile);
        $writer->write('sample');
        $writer->close();

        $this->assertSame('sample', file_get_contents($this->tempFile));
    }

    /**
     * Attempts to construct a writer on $path with a temporary error handler installed, so a
     * test can assert the door stayed silent instead of relying on the XML gate alone.
     * The handler consumes diagnostics (PHPUnit would turn one into an error) and hands them
     * back for assertion.
     *
     * @return array{0: list<string>, 1: ?\Throwable}
     */
    private function e739CaptureDoorAttempt(string $path): array
    {
        $diagnostics = [];
        $thrown = null;

        set_error_handler(static function (int $severity, string $message) use (&$diagnostics): bool {
            $diagnostics[] = $severity . ':' . $message;

            return true;
        });

        try {
            new FileOutputWriter($path);
        } catch (\Throwable $exception) {
            $thrown = $exception;
        } finally {
            restore_error_handler();
        }

        return [$diagnostics, $thrown];
    }

    public function testMultipleWritesAcrossFlush(): void
    {
        $writer = new FileOutputWriter($this->tempFile);
        $writer->write('line1');
        $writer->flush();
        $writer->write('line2');

        $this->assertSame('line1line2', file_get_contents($this->tempFile));
    }

    public function testDestructorClosesFile(): void
    {
        $writer = new FileOutputWriter($this->tempFile);
        $writer->write('final content');
        unset($writer);

        $this->assertSame('final content', file_get_contents($this->tempFile));
    }

    public function testWriteAfterCloseThrows(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'cfw');
        self::assertIsString($path);

        $writer = new FileOutputWriter($path);
        $writer->write('before close');
        $writer->close();
        self::assertSame('before close', (string) file_get_contents($path));

        $this->expectException(\LogicException::class);
        try {
            $writer->write('after close');
        } finally {
            unlink($path);
        }
    }

    public function testFlushAfterCloseStaysASilentNoOpWhereWriteRefuses(): void
    {
        // The documented asymmetry, pinned so it stays a decision rather than
        // drift: fclose() already drains the buffer, so a late flush() has
        // nothing left to lose and must not fatal in teardown-shaped callers,
        // while a late write() drops real bytes and raises. Aligning flush() to
        // throw would redden this row on purpose.
        $path = tempnam(sys_get_temp_dir(), 'cff');
        self::assertIsString($path);

        $writer = new FileOutputWriter($path);
        $writer->write('sealed');
        $writer->close();
        self::assertSame('sealed', (string) file_get_contents($path));

        try {
            $writer->flush();
            $this->assertSame('sealed', (string) file_get_contents($path));
        } finally {
            unlink($path);
        }
    }

    public function testRefusesToWriteThroughASymbolicLink(): void
    {
        // every pre-check followed the link, so a
        // symlinked target passed them all while fopen('w') truncated whatever
        // the link pointed at — a victim the writable-directory check was
        // never positioned to protect. The refusal must land BEFORE anything
        // dereferences, and the victim's bytes must prove it.
        if (!function_exists('symlink')) {
            $this->markTestSkipped('symlink() unavailable on this platform');
        }
        $victim = $this->tempDir . '/victim.txt';
        file_put_contents($victim, 'sensitive');
        @symlink($victim, $this->tempFile);

        try {
            new FileOutputWriter($this->tempFile);
            $this->fail('a symlinked output path must not open for writing');
        } catch (\RuntimeException $e) {
            $this->assertMatchesRegularExpression('/symbolic link/', $e->getMessage());
        }

        try {
            $this->assertSame('sensitive', file_get_contents($victim), 'refusal must leave the victim intact');
        } finally {
            // tearDown's file_exists() follows the link, so a dangling link
            // would survive it and wedge the rmdir — remove both ends here.
            @unlink($this->tempFile);
            unlink($victim);
        }
    }

    public function testConstructorTruncatesTheExistingTargetImmediately(): void
    {
        // Behavior pin for the class docblock's honesty paragraph: an ACCEPTED
        // open ('c', verified against any supplied snapshot) still truncates
        // at CONSTRUCTION, before any write() — a mid-stream failure leaves a
        // partial file. Documented, not jailed. What changed with the identity
        // arms below: the REFUSE path no longer truncates before it refuses.
        file_put_contents($this->tempFile, 'OLD CONTENT THAT MUST NOT SURVIVE');

        $writer = new FileOutputWriter($this->tempFile);
        try {
            clearstatcache();
            $this->assertSame(0, filesize($this->tempFile), 'opening the writer is the truncation point');
        } finally {
            $writer->close();
        }
        $this->assertSame('', file_get_contents($this->tempFile));
    }

    public function testSwappedFinalComponentIsRefusedBeforeAnyTruncation(): void
    {
        // The race leg, deterministically driven at unit level: the caller
        // gates file A (real lstat snapshot), a DIFFERENT file B is created
        // (its inode is provably distinct — A still holds its own while B is
        // born) and swapped into A's path before the open. The writer, handed
        // A's true snapshot, must refuse on the fstat mismatch WITHOUT
        // touching B's bytes.
        // Red under both mutations: dropping the fstat compare (open lands
        // on B, truncates it, writes) and reverting to fopen('w') (B is
        // already gone at open, before the check can speak).
        $victim = $this->tempDir . '/gate.txt';
        file_put_contents($victim, 'ORIGINAL GATED CONTENT');
        clearstatcache(true, $victim);
        $gateStat = lstat($victim);
        $this->assertIsArray($gateStat);

        $replacement = $this->tempDir . '/swap-in.txt';
        file_put_contents($replacement, 'SOMEONE ELSES FILE');
        rename($victim, $this->tempDir . '/gate.moved');
        rename($replacement, $victim);
        clearstatcache(true, $victim);
        $this->assertNotSame(
            $gateStat['ino'],
            lstat($victim)['ino'],
            'fixture must land a genuinely different inode at the path',
        );

        try {
            new FileOutputWriter($victim, $gateStat['dev'], $gateStat['ino']);
            $this->fail('a swapped final component must be refused at open');
        } catch (\RuntimeException $e) {
            $this->assertMatchesRegularExpression('/identity changed since the caller\'s gate/', $e->getMessage());
        }

        $this->assertSame(
            'SOMEONE ELSES FILE',
            file_get_contents($victim),
            'refusal must be non-destructive: the swap-in file keeps every byte',
        );

        try {
            $this->assertSame(
                'ORIGINAL GATED CONTENT',
                file_get_contents($this->tempDir . '/gate.moved'),
                'the moved-out original must also survive untouched',
            );
        } finally {
            unlink($victim);
            unlink($this->tempDir . '/gate.moved');
        }
    }

    public function testMatchingGateIdentityIsAcceptedAndTruncatesNormally(): void
    {
        // Positive arm against an inverted compare: with a snapshot that
        // still matches, the writer must open, truncate (verified-then-
        // truncate), write and close exactly like the legacy path.
        file_put_contents($this->tempFile, 'OLD CONTENT THAT MUST NOT SURVIVE');
        clearstatcache(true, $this->tempFile);
        $gateStat = lstat($this->tempFile);
        $this->assertIsArray($gateStat);

        $writer = new FileOutputWriter($this->tempFile, $gateStat['dev'], $gateStat['ino']);
        $writer->write('NEW');
        $writer->close();

        $this->assertSame('NEW', file_get_contents($this->tempFile));
    }

    public function testExplicitCloseIsIdempotentAndSafeForTheDestructor(): void
    {
        // close() detaches before fclose(), so the destructor's second pass is
        // a silent no-op — no double-fclose warning under failOnWarning.
        $writer = new FileOutputWriter($this->tempFile);
        $writer->write('once');
        $writer->close();
        $writer->close();
        $this->assertSame('once', file_get_contents($this->tempFile));
    }

    public function testShortWriteRaisesWhenTheKernelTruncatesTheChunk(): void
    {
        // staged for real: RLIMIT_FSIZE makes fwrite
        // return fewer bytes than the chunk, the exact short-write the writer
        // documents. Process-local limit, so it runs in a child (the census
        // scanner's scope is the root package; lib tests are exempt).
        if (!extension_loaded('posix') || !extension_loaded('pcntl') || PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('posix rlimit staging needs posix+pcntl on a Unix host');
        }
        $path = $this->tempDir . '/rlimit.txt';
        $autoload = realpath(__DIR__ . '/../vendor/autoload.php');
        $this->assertIsString($autoload);

        $child = sprintf(
            'posix_setrlimit(POSIX_RLIMIT_FSIZE, 8, 8);'
            . 'pcntl_signal(SIGXFSZ, SIG_IGN);'
            . 'require %s;'
            . '$w = new SugarCraft\CodeShot\FileOutputWriter(%s);'
            . 'try { $w->write("0123456789"); echo "NOTHROWN"; $w->close(); exit(3); }'
            . 'catch (RuntimeException $e) { echo $e->getMessage(); exit(7); }',
            var_export($autoload, true),
            var_export($path, true),
        );

        $handle = proc_open(
            [PHP_BINARY, '-r', $child],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        $this->assertIsResource($handle);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($handle);

        $this->assertSame(7, $exit, "child must report the short write, got exit {$exit} (stdout: {$stdout}, stderr: {$stderr})");
        $this->assertMatchesRegularExpression('/short write/', $stdout);
        // The disclosed half-truth of : the file keeps the partial payload.
        $this->assertStringStartsWith('01234567', (string) @file_get_contents($path));
        @unlink($path);
    }

    public function testAControlBytePathIsSweptInBothSlotsOfTheMissingDirectoryRefusal(): void
    {
        // STEP-28: a refusal message embeds a path the caller never
        // sanitized, so the text must arrive pre-swept at build time — a
        // forged terminal sequence in a path must not survive into the
        // exception even for callers that skip the CLI's Lang::t display
        // choke. Both interpolated slots (path and directory) sweep; a
        // plain path stays byte-identical, which is why the older door
        // pins' substring asserts are untouched by the sweep.
        $path = $this->tempDir . "/gate-\x1b[31mred/file\x1b[0m.txt";

        [$diagnostics, $thrown] = $this->e739CaptureDoorAttempt($path);

        $this->assertSame([], $diagnostics);
        $this->assertInstanceOf(\RuntimeException::class, $thrown);
        $this->assertStringContainsString('directory does not exist', $thrown->getMessage());
        $this->assertStringContainsString('gate-red/file.txt', $thrown->getMessage());
        $this->assertStringNotContainsString("\x1b", $thrown->getMessage());
    }

    public function testThePostCloseRefusalSweepsTheStoredPropertyPathToo(): void
    {
        // The property-reading sites (write-after-close, short write,
        // flush, close) carry the untouched path on the instance — the
        // MESSAGE is what sweeps, never the storage. A writer sealed on a
        // control-byte basename must refuse in swept form.
        $path = $this->tempDir . "/sealed-\x1b[7mbar.txt";

        $writer = new FileOutputWriter($path);
        $writer->write('bytes');
        $writer->close();

        try {
            $writer->write('more');
            $this->fail('a post-close write must refuse');
        } catch (\LogicException $e) {
            $this->assertStringContainsString('sealed-bar.txt', $e->getMessage());
            $this->assertStringNotContainsString("\x1b", $e->getMessage());
        } finally {
            unlink($path);
        }
    }

    public function testNoThrowMessageInterpolatesARawPathAnymore(): void
    {
        // Structural census: every path interpolation in the message
        // building passes through displayablePath(). The raw curly-brace
        // form inside a double-quoted string is exactly what STEP-28
        // removed, so an absence scan over the shipped source jails the
        // whole family — reverting any one site to "{$path}" reddens this
        // row without needing a per-site behavior fixture.
        $source = (string) file_get_contents(__DIR__ . '/../src/FileOutputWriter.php');
        foreach (['{$path}', '{$directory}', '{$this->path}', '. $path', '. $directory', '. $this->path'] as $rawShape) {
            $this->assertStringNotContainsString($rawShape, $source);
        }
        $this->assertStringContainsString('Sanitize::untrustedForDisplay(', $source);
    }
}
