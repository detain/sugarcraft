<?php

declare(strict_types=1);

namespace SugarCraft\Overlay\Tests;

use PHPUnit\Framework\TestCase;

/**
 * README snippets and shipped examples must COMPILE and RUN.
 *
 * Minted by docs-fix-1023 (M1): the old README taught
 * `Border::new()->style(Border::STYLE_ROUND)` — a method and a constant
 * sugar-style never had — and every fenced block was decorative prose
 * nobody executed. Same genre as sugar-spring's ReadmeSnippetsTest:
 * extract every ```php fence from README.md (each block is self-contained
 * by house rule) plus every examples/*.php, lint each with `php -l`, then
 * execute it with display_errors on stderr and require exit 0 with a
 * clean stderr.
 *
 * The execution ceiling is a real wall clock (sugar-overlay-013):
 * `-d max_execution_time` counts CPU seconds under the CLI SAPI, so a
 * snippet that blocked on `fgets(STDIN)` or `sleep()` escaped the old
 * budget entirely and hung the shard forever. Children now run under
 * coreutils `timeout -s KILL 15` with stdin pinned to `/dev/null` — and
 * if `timeout` is ever missing from PATH the shell reports 127 and every
 * execution arm reddens loudly, never a silently unbounded run (the
 * house shape, per candy-starter's dated pins). Both halves of the
 * ceiling carry their own discriminating pin below, so deleting either
 * one reddens a named test instead of quietly restoring the hang.
 *
 * Children run with cwd = the scratch dir (sugar-overlay-032): README
 * bodies used to execute with cwd = the package root, so a future
 * relative-path snippet would have written inside the tracked tree, past
 * tearDown's sweep. Nothing shipped reads the cwd (probed 2026-12-17: no
 * `fgets`, `getcwd` or relative file access in any README fence or
 * examples/*.php), and every example resolves its autoload through
 * `__DIR__`, so the move is behaviour-neutral for the current corpus and
 * closes the write hole for the next one. sugar-overlay runs its suite on
 * Linux CI only (it is in neither WINDOWS_LIBS nor MACOS_LIBS in
 * scripts/affected-libs.php), so coreutils `timeout` is present wherever
 * these pins execute.
 */
final class ReadmeSnippetsTest extends TestCase
{
    private const AUTOLOAD = __DIR__ . '/../vendor/autoload.php';

    /** Wall-clock ceiling per snippet, seconds (SIGKILL at the deadline). */
    private const RUN_TIMEOUT_SECONDS = 15;

    private string $scratchDir;

    protected function setUp(): void
    {
        $this->scratchDir = sys_get_temp_dir() . '/overlay-readme-' . getmypid() . '-' . spl_object_id($this);
        if (!is_dir($this->scratchDir)) {
            $this->assertTrue(mkdir($this->scratchDir, 0700, true), 'scratch dir for README snippets');
        }
    }

    protected function tearDown(): void
    {
        foreach (glob($this->scratchDir . '/' . chr(42)) ?: [] as $file) {
            unlink($file);
        }
        @rmdir($this->scratchDir);
    }

    /**
     * @return iterable<string, array{0: string, 1: ?string}> label => [source, onDiskPath|null]
     */
    public static function scriptProvider(): iterable
    {
        $readme = (string) file_get_contents(__DIR__ . '/../README.md');
        $blocks = [];
        preg_match_all('/^```php[ \t]*\n(.*?)\n```/ms', $readme, $blocks, PREG_OFFSET_CAPTURE);

        // Floor guard: the extractor breaking silently would turn this test
        // into a vacuous pass over zero snippets. The README documents at
        // least ten runnable blocks.
        self::assertGreaterThanOrEqual(10, count($blocks[1]), 'README.md lost fenced php blocks (or the extractor broke)');

        foreach ($blocks[1] as $index => $block) {
            yield 'README block ' . ($index + 1) => [$block[0], null];
        }

        foreach (scandir(__DIR__ . '/../examples') ?: [] as $file) {
            if (str_ends_with($file, '.php')) {
                yield 'example ' . $file => [
                    (string) file_get_contents(__DIR__ . '/../examples/' . $file),
                    realpath(__DIR__ . '/../examples/' . $file),
                ];
            }
        }
    }

    /**
     * @dataProvider scriptProvider
     */
    public function testEveryDocumentedSnippetCompiles(string $source, ?string $onDiskPath): void
    {
        $file = $this->materialise($source, $onDiskPath);
        [$status, $stderr] = $this->runPhp(['-l', $file]);

        $this->assertSame(0, $status, 'php -l failed: ' . $stderr);
    }

    /**
     * @dataProvider scriptProvider
     */
    public function testEveryDocumentedSnippetRunsToCompletion(string $source, ?string $onDiskPath): void
    {
        $file = $this->materialise($source, $onDiskPath);
        [$status, $stderr] = $this->runPhp([
            '-d', 'max_execution_time=' . self::RUN_TIMEOUT_SECONDS,
            '-d', 'display_errors=stderr',
            '-d', 'error_reporting=E_ALL',
            $file,
        ]);

        $this->assertSame(0, $status, 'snippet exited non-zero; stderr: ' . $stderr);
        $this->assertSame('', trim($stderr), 'snippet printed warnings/errors to stderr');
    }

    public function testAWedgedSnippetDiesAtTheWallClockDeadline(): void
    {
        // Discriminating pin for the `timeout -s KILL` half of the ceiling
        // (sugar-overlay-013). The planted sleeper never touches STDIN, so
        // only the deadline can end it — `-d max_execution_time` alone was
        // measured inert for blocking CLI work (the finding's exact escape
        // shape). Delete the wrapper and THIS test hangs the suite for the
        // full 30 s sleep instead of failing at ~15 s: the honest shape of
        // a guard whose ceiling regrows fake. GNU timeout reports a fired
        // deadline two ways — 124 when it counts the timeout itself, 137
        // when it propagates the SIGKILL death — and both mean the child
        // died AT the wall. Anything else is the drift this pin exists to
        // catch: 0 = fake ceiling (the sleep ran out), 255 = startup fatal
        // (never reached the stall), 127 = the wrapper vanished from PATH.
        $script = $this->materialise('sleep(30);');

        $start = microtime(true);
        [$status, $stderr] = $this->runPhp([$script]);
        $elapsed = microtime(true) - $start;

        $this->assertContains(
            $status,
            [124, 137],
            'a wedged snippet must die at the SIGKILL deadline, not run to completion: '
                . $status . ' ' . $stderr,
        );
        $this->assertLessThanOrEqual(
            16.0,
            $elapsed,
            'the wall-clock ceiling must fire within 16 s; measured ' . round($elapsed, 2) . ' s',
        );
    }

    public function testASnippetReadingStdinSeesAnImmediateEof(): void
    {
        // Discriminating pin for the `</dev/null` half of the ceiling
        // (sugar-overlay-013): the planted `fgets(STDIN)` must meet an
        // immediate EOF, not the runner's handle. Delete the redirect and,
        // under any runner whose stdin is a terminal or a pipe, the child
        // blocks in fgets until the deadline reddens this test — a
        // failing, non-hanging result either way, never an infinite hang.
        // The stdout marker is measured, not discarded, so the child
        // actually ran the read rather than dying before it.
        $script = $this->materialise(
            '$line = fgets(STDIN); printf("read:%s\n", $line === false ? "eof" : "data");',
        );

        $start = microtime(true);
        [$status, $stderr, $stdout] = $this->runPhp([$script]);
        $elapsed = microtime(true) - $start;

        $this->assertSame(
            'read:eof',
            trim($stdout),
            'the child must see an immediate empty EOF on stdin (read:eof); stderr: ' . $stderr,
        );
        $this->assertSame(0, $status, 'a stdin-reading snippet must exit 0 through the </dev/null EOF, got ' . $status);
        $this->assertLessThanOrEqual(
            16.0,
            $elapsed,
            'the stdin arm must terminate the child within 16 s; measured ' . round($elapsed, 2) . ' s',
        );
    }

    public function testChildrenRunInScratchDirNotTheTrackedTree(): void
    {
        // Discriminating pin for the cwd arm (sugar-overlay-032): the
        // planted snippet reports its cwd and makes a relative-path write.
        // The write must land inside the scratch dir — where tearDown's
        // sweep reaches it — never in the tracked package root, which is
        // exactly where README bodies used to run.
        $script = $this->materialise(
            'printf("cwd:%s\n", (string) getcwd()); file_put_contents("planted-relative.txt", "x");',
        );

        [$status, $stderr, $stdout] = $this->runPhp([$script]);

        $this->assertSame(0, $status, 'cwd probe exited non-zero; stderr: ' . $stderr);
        $this->assertSame(
            'cwd:' . realpath($this->scratchDir),
            trim($stdout),
            'children must run with cwd = scratch dir; stderr: ' . $stderr,
        );
        $this->assertFileExists(
            $this->scratchDir . '/planted-relative.txt',
            'the relative write must land in the scratch dir where the sweep cleans it',
        );
        $this->assertFileDoesNotExist(
            dirname(__DIR__) . '/planted-relative.txt',
            'a relative snippet write must never land in the tracked tree',
        );
    }

    private function materialise(string $source, ?string $onDiskPath = null): string
    {
        // Real examples run in place; their `require __DIR__ . '/../vendor'`
        // is absolute through __DIR__, so the scratch-dir cwd cannot break
        // them. README bodies get the autoload header the fences
        // deliberately omit.
        if ($onDiskPath !== null) {
            return $onDiskPath;
        }

        $file = $this->scratchDir . '/snippet-' . substr(md5($source), 0, 12) . '.php';
        // The fence carries its own `<?php` for readers; the script gets the
        // header instead, so drop the tag.
        $body = preg_replace('/^\s*<\?php\s*/', '', $source, 1);
        file_put_contents($file, "<?php\ndeclare(strict_types=1);\nrequire "
            . var_export(realpath(self::AUTOLOAD), true) . ";\n" . $body);

        return $file;
    }

    /**
     * @param list<string> $args
     * @return array{0: int, 1: string, 2: string} [exit status, captured stderr, captured stdout]
     */
    private function runPhp(array $args): array
    {
        $errFile = $this->scratchDir . '/stderr-' . bin2hex(random_bytes(4));
        // The ceiling is coreutils timeout itself: `-d max_execution_time`
        // is CPU-time only under the CLI SAPI (sugar-overlay-013), and when
        // `timeout` is missing the shell reports 127 and every assertion
        // reddens loudly — never a silently unbounded run. `</dev/null`
        // pins the stdin half: a snippet that reads input meets an
        // immediate EOF instead of the runner's blocking handle.
        $command = escapeshellarg('timeout') . ' -s KILL ' . self::RUN_TIMEOUT_SECONDS . ' '
            . escapeshellarg(PHP_BINARY) . ' ' . implode(' ', array_map('escapeshellarg', $args))
            . ' 2>' . escapeshellarg($errFile) . ' </dev/null';
        // Children run in the scratch dir, never the tracked tree
        // (sugar-overlay-032): a relative-path snippet writes where
        // tearDown sweeps.
        $previous = getcwd();
        chdir($this->scratchDir);

        try {
            $output = [];
            exec($command, $output, $status);
        } finally {
            if ($previous !== false) {
                chdir($previous);
            }
        }

        $stderr = file_exists($errFile) ? (string) file_get_contents($errFile) : '';
        if (file_exists($errFile)) {
            unlink($errFile);
        }

        return [$status, $stderr, implode("\n", $output)];
    }
}
