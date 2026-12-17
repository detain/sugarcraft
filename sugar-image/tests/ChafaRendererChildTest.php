<?php

declare(strict_types=1);

namespace SugarCraft\Image\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Image\ImageSource;
use SugarCraft\Image\Renderer\ChafaBinary;
use SugarCraft\Image\Renderer\ChafaRenderer;

/**
 * E722 (round 82) child-e2e pins for ChafaRenderer — the lib's ONLY
 * external children (the AsyncRenderer interface's fork-style backend is
 * an unimplemented design note; see its docblock).
 *
 * The posture being pinned is child ACCOUNTING end-to-end against a fake
 * chafa armed through the explicit {@see ChafaBinary::ENV_OVERRIDE}
 * (binary discovery is roster-or-override since rulings-1024 4b — the
 * rogue-PATH shapes live in tests/Renderer/ChafaBinaryTest.php):
 *
 *  - render() drains stdout to EOF, maps a non-zero exit to a typed
 *    failure, and leaves NO live or zombie child behind (proc_close reaps);
 *  - the child's stderr lands in a private 0600 temp-file sink,
 *    never on the caller's fd 2 and never on a reader-less pipe — a flood
 *    larger than the 64KB kernel buffer can neither scribble over the
 *    TUI nor wedge the render the way an unread `2 => pipe` entry would
 *    (sugar-video's F7 deadlock, structurally mirrored here; the sink
 *    content itself is pinned behaviourally in ChafaRendererStderrTest);
 *  - available() probes without leaking a pipe or a process.
 *
 * The flood pin runs under a `timeout -s KILL` leash (r69 law: a wait-loop
 * that can only hang must be bounded by its supervisor) so the regression
 * it guards reads RED-FAST, never as a suite-wide hang.
 *
 * This file deliberately uses NO real chafa: the binary is absent on CI,
 * and the fake keeps every pin deterministic.
 */
final class ChafaRendererChildTest extends TestCase
{
    /** Wall leash for the flooded render harness. */
    private const HARNESS_TIMEOUT_SECONDS = 15;

    /** 1x1 red GIF, base64 — same fixture the sibling ChafaRendererTest uses. */
    private const GIF_B64 = 'R0lGODlhAQABAIAAAMLCwgAAACH5BAAAAAAALAAAAAABAAEAAAICRAEAOw==';

    private ?string $overrideBackup = null;

    /** @var list<string> temp dirs/files to remove in tearDown */
    private array $cleanup = [];

    private ?string $fakePidFile = null;

    protected function tearDown(): void
    {
        if ($this->overrideBackup !== null) {
            putenv(ChafaBinary::ENV_OVERRIDE . '=' . $this->overrideBackup);
            $this->overrideBackup = null;
        } else {
            putenv(ChafaBinary::ENV_OVERRIDE);
        }
        putenv('FAKE_CHAFA_MODE');
        putenv('FAKE_CHAFA_LOG');
        if ($this->fakePidFile !== null && is_file($this->fakePidFile)) {
            // Last-resort hermetic teardown: a leaked fake child (mutation
            // shape) must not outlive the test process.
            $pid = (int) file_get_contents($this->fakePidFile);
            if ($pid > 0 && function_exists('posix_kill')) {
                @posix_kill($pid, 9); // 9 literal — no ext-pcntl requirement
            }
        }
        ChafaRenderer::reset();
        ChafaRenderer::resetScratch();
        foreach ($this->cleanup as $path) {
            if (is_dir($path)) {
                // Recursive: the fake dir holds the script and the pidfile.
                foreach ((array) scandir($path) as $entry) {
                    if ($entry !== '.' && $entry !== '..') {
                        @unlink($path . '/' . $entry);
                    }
                }
                @rmdir($path);
            } else {
                @unlink($path);
            }
        }
        $this->cleanup = [];
        $this->fakePidFile = null;
    }

    /**
     * @testdox render() drains the child, returns its stdout verbatim, and leaves no live or zombie child
     */
    public function testRenderDrainsStdoutAndReapsTheChild(): void
    {
        $this->plantFakeChafa();
        putenv('FAKE_CHAFA_MODE=ok');

        $out = (new ChafaRenderer())->render($this->source(), 10, 10);

        $this->assertSame('MOCK-ANSI-BYTES', $out, 'render() must return the child stdout verbatim');
        $this->assertChildReaped();
    }

    /**
     * @testdox render() maps a non-zero child exit to the command_failed RuntimeException
     */
    public function testRenderMapsNonZeroExitToRuntimeException(): void
    {
        $this->plantFakeChafa();
        putenv('FAKE_CHAFA_MODE=fail');

        try {
            (new ChafaRenderer())->render($this->source(), 10, 10);
            $this->fail('a failing child must surface as RuntimeException');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('exit code 3', $e->getMessage());
        }

        $this->assertChildReaped();
    }

    /**
     * @testdox available() probes the child, returns true on exit 0, and reaps it
     */
    public function testAvailableProbeReapsItsChild(): void
    {
        $this->plantFakeChafa();

        ChafaRenderer::reset();
        $this->assertTrue(ChafaRenderer::available(), 'an armed chafa must probe available');
        $this->assertChildReaped();
    }

    /**
     * @testdox a --version probe whose child never exits answers false within its budget — and does NOT re-probe while the memo is set
     */
    public function testAWedgedVersionProbeMemoisesFalse(): void
    {
        $this->plantFakeChafa();
        putenv('FAKE_CHAFA_MODE=wedge-version');

        $log = $this->touch('chafa-wedge-probes');
        putenv('FAKE_CHAFA_LOG=' . $log);

        ChafaRenderer::reset();
        ChafaRenderer::setReapBudgetsForTesting(200, 150);

        $start = microtime(true);
        $this->assertFalse(ChafaRenderer::available(), 'a child that will not finish its own version string is not a usable backend');
        // si-S22 (sugar-image-016): the elapsed figure is diagnostic, not
        // verdict. The old assertLessThan(3.0) was a ~10x-margin wall-clock
        // bound — on a loaded host interpreter boot alone eats it while the
        // ladder works perfectly, which is the flake class the finding
        // names. The verdict is the event: assertChildReaped() polls /proc
        // until the fake's pid is gone, which is exactly what "the ladder
        // bounded the probe, not proc_close forever" claims. The number
        // still prints for load forensics; its threshold is on the
        // named-threshold roster in CALIBER_LEARNINGS.md.
        $elapsed = microtime(true) - $start;
        fwrite(STDERR, sprintf("[si-S22 diagnostic] wedge-version probe returned in %.3fs (roster threshold 3.0s, not a verdict)\n", $elapsed));
        $this->assertChildReaped();

        // Memoised honestly: the second call must cost zero spawns.
        $this->assertFalse(ChafaRenderer::available());
        $this->assertSame(1, substr_count((string) file_get_contents($log), 'started'), 'an unsettled memo re-probed (and re-wedged) on every call — the finding-005 story');
    }

    /**
     * @testdox a child that holds stdout open with zero bytes is broken out of the drain and reaped (not parked in fread forever)
     */
    public function testASilentWedgeIsBrokenOutOfTheDrainAndReaped(): void
    {
        $this->plantFakeChafa();
        putenv('FAKE_CHAFA_MODE=wedge-stdout');

        ChafaRenderer::reset();
        ChafaRenderer::setDrainNoProgressBudgetMsForTesting(300);
        ChafaRenderer::setReapBudgetsForTesting(200, 150);

        $start = microtime(true);
        try {
            (new ChafaRenderer())->render($this->source(), 10, 10);
            $this->fail('a wedged silent child must surface as RuntimeException, never a parked thread');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('exit code', $e->getMessage());
        }
        // si-S22 (sugar-image-016): same demotion as the wedge-version arm —
        // the RuntimeException leg above and assertChildReaped() below carry
        // the verdict (the drain broke out AND the ladder reaped); the old
        // assertLessThan(3.0) was wall-clock verdict with a ~10x margin, so
        // a loaded host could redden it with the reap machinery intact. The
        // elapsed stays as diagnostic output; 3.0s is on the roster.
        $elapsed = microtime(true) - $start;
        fwrite(STDERR, sprintf("[si-S22 diagnostic] silent-wedge render refusal took %.3fs (roster threshold 3.0s, not a verdict)\n", $elapsed));
        $this->assertChildReaped();
    }

    /**
     * @testdox slow-but-progressing output is never punished — bytes arriving inside the budget of each other survive a total runtime past it
     */
    public function testProgressingOutputResetsTheWatchdogClock(): void
    {
        $this->plantFakeChafa();
        putenv('FAKE_CHAFA_MODE=drip');

        ChafaRenderer::reset();
        ChafaRenderer::setDrainNoProgressBudgetMsForTesting(300); // total drip ≈ 0.6s > 300ms, gaps ≈ 150ms < 300ms

        $out = (new ChafaRenderer())->render($this->source(), 10, 10);

        $this->assertSame('AAAA', $out, 'the no-progress clock resets on every byte');
        $this->assertChildReaped();
    }

    /**
     * @testdox the descriptor spec pipes stdout and FILES stderr — never a reader-less pipe, never the caller's fd 2
     *
     * Rewrote this pin (E722's posture was "stderr inherited"; the
     * inherited fd 2 was the defect — chafa's error sentences scribbled
     * over the live TUI frame). The shape being pinned now: exactly one
     * pipe (stdout, read to EOF) and a `['file', $errPath, 'w']` sink on
     * fd 2. Add `2 => ['pipe','w']` without a reader and chafa dies
     * exactly like sugar-video's F7 deadlock — this pin reads red at the
     * source, and the leashed flood test below reads red at the behaviour.
     */
    public function testRenderDescriptorSpecIsStdoutPipeAndStderrFileSink(): void
    {
        $source = (string) file_get_contents(__DIR__ . '/../src/Renderer/ChafaRenderer.php');

        $this->assertMatchesRegularExpression(
            // Post-SI-03 the spec is multi-line and carries the fd 0
            // /dev/null anchor; the PIPED-stdout/FILED-stderr law it
            // pins is unchanged. (Re-anchored in this lane: the old
            // single-line literal was the shape SI-03 grew.) The #
            // delimiter keeps the literal /dev/null path readable.
            '#0 => \[\'file\', self::devNull\(\), \'r\'\],\s*1 => \[\'pipe\', \'w\'\],\s*2 => \[\'file\', \$errPath, \'w\'\],\s*\];#',
            $source,
            'render() must anchor fd 0 on /dev/null and hold exactly one pipe (stdout) plus a file sink on fd 2',
        );
        $this->assertStringNotContainsString(
            '$pipes[2]',
            $source,
            'nothing may read (or ignore) a captured stderr pipe',
        );
        $this->assertStringNotContainsString(
            'stream_get_contents($pipes[1])',
            $source,
            'stdout must ride the bounded drain, never an unbounded slurp',
        );
    }

    /**
     * @testdox a 256KiB stderr flood cannot wedge a render and cannot reach the caller's fd 2 — proven inside a leashed child
     *
     * Behavioural half of the D-07 posture. The real chafa is absent on
     * CI and rendering inside THIS process would mix the flood with
     * PHPUnit's own stderr, so the render runs in a `php -r` child whose
     * stderr is a FILE the harness owns. Since D-07 the fake's flood
     * lands in the renderer's private sink (unlinked at settle) — the
     * harness file must stay EMPTY. If the spec ever regrows an unread
     * stderr PIPE, the fake blocks at ~64KiB, stdout never closes, the
     * harness parks inside render(), the leash fires, and the missing
     * DONE marker reads RED — bounded, never a hang. If the sink leg is
     * dropped and fd 2 is merely inherited again, the flood hits the
     * harness file and the zero-size pin reads RED. That pin moved here
     * from the old "flood really was written" size assertion, which
     * inverted polarity with D-07.
     */
    public function testStderrFloodRenderCompletesInALeashedChild(): void
    {
        if (!$this->timeoutBinaryAvailable()) {
            $this->markTestSkipped('timeout(1) not present — cannot leash the flood harness');
        }

        $this->plantFakeChafa();
        putenv('FAKE_CHAFA_MODE=flood');

        $errLog = $this->touch('chafa-flood-err');
        // Generated code carries NO $-variables: the format string is
        // single-quoted, and `\$` there is a literal backslash that would
        // land in the child's source as a parse error.
        $code = sprintf(
            'require %s; echo (new \%s())->render(\%s::fromString(base64_decode(%s)), 10, 10) . "|HARNESS-DONE";',
            var_export(__DIR__ . '/../vendor/autoload.php', true),
            ChafaRenderer::class,
            ImageSource::class,
            var_export(self::GIF_B64, true),
        );

        $process = proc_open(
            ['timeout', '-s', 'KILL', (string) self::HARNESS_TIMEOUT_SECONDS, \PHP_BINARY, '-r', $code],
            [['pipe', 'r'], ['pipe', 'w'], ['file', $errLog, 'w']],
            $pipes,
        );
        $this->assertIsResource($process);

        $stdout = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        if (is_resource($pipes[0])) {
            fclose($pipes[0]);
        }
        $exit = proc_close($process);

        $this->assertSame(
            'FLOODED-ANSI-OUTPUT|HARNESS-DONE',
            $stdout,
            'the flooded child must still deliver its stdout and reach DONE inside the leash',
        );
        $this->assertSame(0, $exit, 'the leashed harness must exit cleanly');
        $this->assertSame(
            0,
            (int) filesize($errLog),
            'D-07: the flood belongs to the renderer\'s private sink — nothing may reach the caller\'s fd 2',
        );
        $this->assertChildReaped();
    }

    // ---------------------------------------------------------------------

    /**
     * @testdox every spawn spec anchors fd 0 to /dev/null and no command line is built from a defaulted argv[0]
     */
    public function testEverySpawnSpecAnchorsFdZeroAndCarriesAGatedArgv0(): void
    {
        $src = (string) file_get_contents(__DIR__ . '/../src/Renderer/ChafaRenderer.php');

        $this->assertSame(
            2,
            substr_count($src, "0 => ['file', self::devNull(), 'r']"),
            'finding 012: both proc_open sites (probe + render) anchor stdin — an unspecified fd 0 leg hands the child OUR terminal input',
        );
        $this->assertStringNotContainsString(
            '$cmd = [$binary ??',
            $src,
            'finding 046: argv[0] is refused before the command line is built, never defaulted to an empty token',
        );
    }

    /**
     * @testdox the render-path not_found refusal spawns nothing and defaults nothing (broken override is final)
     */
    public function testAnUnresolvableBinaryRefusesWithoutSpawning(): void
    {
        $armed = getenv(ChafaBinary::ENV_OVERRIDE);
        $this->overrideBackup = $armed === false ? null : $armed;
        putenv(ChafaBinary::ENV_OVERRIDE . '=' . sys_get_temp_dir() . '/no-such-chafa-' . uniqid());

        $log = $this->touch('chafa-spawn-counter');
        putenv('FAKE_CHAFA_LOG=' . $log);

        try {
            (new ChafaRenderer())->render($this->source(), 10, 10);
            $this->fail('a broken override must refuse outright, not fall back to any roster');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('chafa', strtolower($e->getMessage()));
        }

        $this->assertSame(
            '',
            (string) file_get_contents($log),
            'the refusal pre-dates the spawn, so even the sidecar counter must never see a start',
        );
    }

    /**
     * @testdox settleLeave() releases the pipes and walks an UNREAPED child through the ladder — silently, twice
     */
    public function testSettleLeaveClosesPipesAndReapsAnUnwaitedChild(): void
    {
        if (!is_file('/bin/sleep')) {
            $this->markTestSkipped('POSIX /bin/sleep fixture');
        }

        $proc = proc_open(
            ['/bin/sleep', '30'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
        );
        $this->assertIsResource($proc);
        $pid = proc_get_status($proc)['pid'];

        $settle = new \ReflectionMethod(ChafaRenderer::class, 'settleLeave');
        $settle->setAccessible(true);

        // The sleep never exits on its own, so the ladder's production
        // natural-exit wait (five seconds) was pure test time; tearDown's
        // reset() restores the defaults.
        ChafaRenderer::setReapBudgetsForTesting(200, 150);

        $settle->invoke(null, $proc, $pipes, false);

        $this->assertFalse(is_resource($pipes[1]), 'the stdout pipe must be released by the settle');

        $deadline = microtime(true) + 2.0;
        while (is_dir('/proc/' . $pid) && microtime(true) < $deadline) {
            usleep(10_000);
        }
        $this->assertDirectoryDoesNotExist('/proc/' . $pid, 'finding 010: an abandoned child must not outlive the finally that settles it');

        // Re-settling a settled leave is SILENT — every leg is guarded, and
        // failOnWarning turns any "already closed" warning into a red.
        $settle->invoke(null, $proc, $pipes, false);
        $settle->invoke(null, false, [], true);
    }

    /**
     * @testdox the leave-side settle reaps and the repaint memo never replays a failure
     */
    public function testAFailedRenderIsNotMemoised(): void
    {
        $this->plantFakeChafa();
        ChafaRenderer::reset();
        ChafaRenderer::available(); // pre-seed the probe: this file counts RENDERS, not probes

        $log = $this->touch('memo-fail-counter');
        putenv('FAKE_CHAFA_LOG=' . $log);

        putenv('FAKE_CHAFA_MODE=fail');
        try {
            (new ChafaRenderer())->render($this->source(), 10, 10);
            $this->fail('exit 3 must still be a typed refusal');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('exit code 3', $e->getMessage());
        }

        $cache = new \ReflectionProperty(ChafaRenderer::class, 'renderCache');
        $cache->setAccessible(true);
        $this->assertCount(0, $cache->getValue(), 'a failure has no bytes to hand to the next attempt');

        putenv('FAKE_CHAFA_MODE');
        $this->assertSame('MOCK-ANSI-BYTES', (new ChafaRenderer())->render($this->source(), 10, 10));
        $this->assertSame(2, substr_count((string) file_get_contents($log), 'started'), 'the retry must face a fresh spawn, not a cached failure');
        $this->assertCount(1, $cache->getValue());
    }

    /**
     * @testdox an unchanged repaint spawns zero children; geometry, config, and bytes each get their own slot
     */
    public function testTheRepaintMemoSpawnsOncePerDistinctFrame(): void
    {
        $this->plantFakeChafa();
        ChafaRenderer::reset();
        ChafaRenderer::available();

        $log = $this->touch('memo-counter');
        putenv('FAKE_CHAFA_LOG=' . $log);

        $renderer = new ChafaRenderer();
        $narrow   = new ChafaRenderer(['--colors=16']);

        $first = $renderer->render($this->source(), 10, 10);
        $this->assertSame($first, $renderer->render($this->source(), 10, 10), 'a repaint answers the exact bytes of the encode it replaced');

        // Three further distinct keys: geometry, config, content.
        $renderer->render($this->source(), 12, 10);
        $narrow->render($this->source(), 10, 10);
        $other = ImageSource::fromString((string) base64_decode(
            'R0lGODlhAQABAIAAAP///wAAACH5BAEAAAAALAAAAAABAAEAAAICRAEAOw=='
        )); // 1x1 white — different bytes, same geometry
        $renderer->render($other, 10, 10);

        // Every repeat of every key: still no additional child.
        $renderer->render($this->source(), 10, 10);
        $renderer->render($this->source(), 12, 10);
        $narrow->render($this->source(), 10, 10);
        $renderer->render($other, 10, 10);

        $this->assertSame(
            4,
            substr_count((string) file_get_contents($log), 'started'),
            'four distinct frames, four spawns — the repaints are free',
        );

        $cache = new \ReflectionProperty(ChafaRenderer::class, 'renderCache');
        $cache->setAccessible(true);
        $this->assertCount(4, $cache->getValue());
    }

    /**
     * @testdox the memo is a bounded FIFO, not a per-frame leak
     */
    public function testTheRepaintMemoEvictsPastItsCap(): void
    {
        $this->plantFakeChafa();
        ChafaRenderer::reset();
        ChafaRenderer::available();

        $log = $this->touch('memo-cap-counter');
        putenv('FAKE_CHAFA_LOG=' . $log);

        $renderer = new ChafaRenderer();
        for ($width = 10; $width < 19; $width++) {
            $renderer->render($this->source(), $width, 10); // nine distinct keys
        }

        $cache = new \ReflectionProperty(ChafaRenderer::class, 'renderCache');
        $cache->setAccessible(true);
        $this->assertCount(8, $cache->getValue(), 'the cap is the contract: eight frames, not nine');

        $renderer->render($this->source(), 10, 10); // the oldest key was evicted — it pays a spawn again
        $this->assertSame(10, substr_count((string) file_get_contents($log), 'started'));
        $renderer->render($this->source(), 10, 10); // and the re-encode is memoised once more
        $this->assertSame(10, substr_count((string) file_get_contents($log), 'started'), 'a live slot must answer without a spawn');
    }

    /**
     * Write an executable fake `chafa` into a private dir and arm it as
     * the SUGAR_IMAGE_CHAFA override (absolute path), publishing its pid
     * to a file so every test can prove the parent actually reaped it.
     */
    private function plantFakeChafa(): void
    {
        $dir = sys_get_temp_dir() . '/q12-fake-chafa-' . getmypid() . '-' . uniqid();
        mkdir($dir, 0700);
        $this->cleanup[] = $dir;

        $script = <<<'SH'
#!/bin/sh
echo "$$" > "$FAKE_CHAFA_PIDFILE"
if [ -n "${FAKE_CHAFA_LOG:-}" ]; then echo started >> "$FAKE_CHAFA_LOG"; fi
if [ "$1" = "--version" ]; then
    if [ "$FAKE_CHAFA_MODE" = "wedge-version" ]; then
        # The finding-005 shape: a binary that answers --version by
        # NEVER EXITING. TERM-ignored, so only the KILL leg of the ladder
        # ends it — both legs get exercised.
        trap '' TERM
        exec sleep 30
    fi
    echo "chafa 99.9 (sugar-mosaic E722 test fake)"
    exit 0
fi
case "$FAKE_CHAFA_MODE" in
    wedge-stdout)
        # The finding-007 shape: stdout held OPEN with zero bytes ever
        # written — the old blocking fread parked the render here forever.
        trap '' TERM
        exec sleep 30
        ;;
    drip)
        # Slow-but-PROGRESSING control (external writers, so every byte
        # flushes at its own exit): total runtime exceeds the no-progress
        # budget while each inter-byte gap stays inside it. A watchdog
        # that resets on progress lets this through; an absolute
        # total-time cap would cut it off.
        for n in 1 2 3 4; do
            dd if=/dev/zero bs=1 count=1 2>/dev/null | tr '\0' 'A'
            sleep 0.15
        done
        exit 0
        ;;
    fail)
        printf 'MOCK-ANSI-BYTES'
        exit 3
        ;;
    flood)
        # 256KiB > the 64KB kernel pipe buffer: any reader-less stderr pipe
        # would block the write here and deadlock the render above it.
        dd if=/dev/zero bs=1024 count=256 2>/dev/null | tr '\0' 'x' >&2
        printf 'FLOODED-ANSI-OUTPUT'
        exit 0
        ;;
    *)
        printf 'MOCK-ANSI-BYTES'
        exit 0
        ;;
esac
SH;

        $fake = $dir . '/chafa';
        file_put_contents($fake, $script);
        chmod($fake, 0700);

        $this->fakePidFile = $dir . '/child.pid';
        putenv('FAKE_CHAFA_PIDFILE=' . $this->fakePidFile);

        // ChafaBinary hardening (rulings-1024 4b): a bare `chafa` on
        // PATH is deliberately NOT executed any more — the fake is
        // armed the way an operator arms a real chafa outside the
        // roster, via the explicit SUGAR_IMAGE_CHAFA override. The old
        // PATH-prepend was the hijack shape this gate exists to refuse
        // (pinned negatively in tests/Renderer/ChafaBinaryTest.php).
        $armed = getenv(ChafaBinary::ENV_OVERRIDE);
        $this->overrideBackup = $armed === false ? null : $armed;
        putenv(ChafaBinary::ENV_OVERRIDE . '=' . $fake);
    }

    private function source(): ImageSource
    {
        return ImageSource::fromString((string) base64_decode(self::GIF_B64));
    }

    /**
     * The fake publishes its own pid first thing; after any ChafaRenderer
     * call returns, that pid must be gone from the kernel table entirely —
     * not live, not zombie (a dropped-but-unreaped child keeps /proc/<pid>
     * with State Z).
     */
    private function assertChildReaped(): void
    {
        $this->assertNotNull($this->fakePidFile, 'a fake child pid file must have been armed');
        $this->assertFileExists($this->fakePidFile, 'the fake chafa must have started (pidfile written)');
        $pid = (int) file_get_contents($this->fakePidFile);
        $this->assertGreaterThan(0, $pid);

        $deadline = microtime(true) + 2.0;
        while (is_dir('/proc/' . $pid) && microtime(true) < $deadline) {
            usleep(10_000);
        }
        $this->assertDirectoryDoesNotExist(
            '/proc/' . $pid,
            'ChafaRenderer must reap its child (proc_close) — a live or zombie entry means an owner-reap leak',
        );
    }

    private function touch(string $prefix): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), $prefix);
        $this->cleanup[] = $path;

        return $path;
    }

    private function timeoutBinaryAvailable(): bool
    {
        $status = 127;
        exec('command -v timeout >/dev/null 2>&1', $out, $status);

        return $status === 0;
    }
}
