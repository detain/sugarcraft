<?php

declare(strict_types=1);

namespace SugarCraft\AnsiInspect\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\AnsiInspect\Inspector;
use SugarCraft\AnsiInspect\Tests\Support\SpawnBounded;

/**
 * Bounded performance smoke for the byte-fidelity spine (queue row AIP-39).
 *
 * The finding this guards is the quadratic family: any change that makes the
 * report cost grow FASTER than the input (e.g. re-scanning the whole window
 * per byte, or re-rendering labels per segment) must go red here rather than
 * silently turning a 3 MB capture into a stall. Ceilings are deliberately
 * generous (multi-fold headroom over the measured host figures) so the guard
 * catches complexity regressions, not CI jitter.
 *
 * Measured on the memo + streaming baseline (PHP 8.3, host): 1 MB of dense
 * SGR runs ~2.6 s for one Inspector::report(); the same corpus doubled costs
 * ~2.0x, never 4x. The annotation's <1 s per 3 MB-dense target is bound by
 * the sugar-ansi-parser per-byte state machine (owned elsewhere); the rider
 * to make it sub-second is a parser-side run fast path, not a change here.
 */
final class PerfGuardTest extends TestCase
{
    use SpawnBounded;

    private const DENSE_UNIT = "\x1b[1m"; // 4 bytes, one dispatch each

    /**
     * Peak-RSS ceiling for the streaming `--json` arms, in KB. Measured on
     * the streaming baseline (PHP 8.3, host): 5.3 MB in → ~81 MB RSS — the
     * floor line mode already holds. The old collect-then-encode arm
     * measured 1,015,476 KB on that input (~191 B per source byte), so a
     * re-introduced whole-input retention trips this ceiling at 2 MB
     * (~470 MB predicted) with room to spare, while shared-CI memory noise
     * under the 2.5x headroom cannot.
     */
    private const JSON_RSS_CEILING_KB = 204_800;

    /** Comfortable ceiling for a multi-MB CLI run on a loaded CI shard. */
    private const JSON_SPAWN_DEADLINE_SECONDS = 120.0;

    public function testDenseEscapeStreamCompletesWithinCiCeiling(): void
    {
        $bytes = str_repeat(self::DENSE_UNIT, 262144); // 1 MB
        $start = microtime(true);
        $report = Inspector::report($bytes);
        $elapsed = microtime(true) - $start;

        $this->assertStringContainsString('SGR bold', $report);
        $this->assertLessThan(
            25.0,
            $elapsed,
            sprintf('1 MB dense took %.1fs — the spine is supposed to be linear (~2.6s measured).', $elapsed)
        );
    }

    public function testCostScalesLinearlyWithDenseInput(): void
    {
        $small = str_repeat(self::DENSE_UNIT, 65536);  // 256 KB
        $large = str_repeat(self::DENSE_UNIT, 131072); // 512 KB — one doubling

        $tSmall = self::timed($small);
        $tLarge = self::timed($large);

        // Quadratic would need >= ~4x; linear measures ~2x. 3.2x + a fixed
        // second grants headroom for shared CI noise while still failing a
        // re-introduced per-byte whole-window scan at 512 KB scale.
        $this->assertLessThanOrEqual(
            $tSmall * 3.2 + 1.0,
            $tLarge,
            sprintf('doubling input cost %.1fx — super-linear growth detected (%.3fs -> %.3fs).', $tLarge / max($tSmall, 1e-9), $tSmall, $tLarge)
        );
    }

    private static function timed(string $bytes): float
    {
        $start = microtime(true);
        Inspector::report($bytes);

        return microtime(true) - $start;
    }

    /**
     * Finding 002 / STEP-02: `--json` streams one valid JSON document with
     * bounded peak memory. A 2 MB dense capture through the CLI must stay
     * inside JSON_RSS_CEILING_KB (the collect-then-encode design peaked at
     * ~191 B per source byte and OOM-killed the documented multi-MB
     * workflow) and must still emit the flat array the README contracts.
     *
     * The child is bounded through the SpawnBounded deadline idiom, with
     * stdout redirected to a file: the JSON document is ~34x the input, so
     * draining it into the parent would defeat the very measurement.
     */
    public function testJsonModeParsesMultiMegabyteCaptureWithinRssBudget(): void
    {
        $time = self::requireGnuTime();
        $dir = sys_get_temp_dir() . '/aip02-' . bin2hex(random_bytes(6));
        mkdir($dir, 0o777, true);
        $capture = $dir . '/cap.ansi';
        $out = $dir . '/report.json';
        file_put_contents($capture, str_repeat('ABCD' . self::DENSE_UNIT, 249_152)); // ~2 MB

        try {
            [$exit, $rssKb, $timedOut] = self::spawnJsonWithRssReport(
                $time,
                ['--json', $capture],
                $out,
            );
            $this->assertFalse($timedOut, 'the --json child overran its deadline');
            $this->assertSame(0, $exit);
            $this->assertLessThan(
                self::JSON_RSS_CEILING_KB,
                $rssKb,
                sprintf('streaming --json peaked at %d KB — whole-input retention is back (ceiling %d KB).', $rssKb, self::JSON_RSS_CEILING_KB),
            );
            // Shape pin: still ONE flat array document (STEP-02 chose the
            // incremental-encoder shape, not NDJSON) — bracket at both ends,
            // pretty-printed objects inside. A whole-document json_decode of
            // a ~68 MB file would cost the test more than the CLI run it
            // guards, so the byte envelope is pinned at the edges instead;
            // the full parseable-array shape is pinned byte-exact by
            // CliTest's --json arms on small inputs.
            $head = (string) file_get_contents($out, false, null, 0, 40);
            $size = (int) filesize($out);
            $tail = (string) file_get_contents($out, false, null, max(0, $size - 3), 3);
            $this->assertStringStartsWith("[\n    {\n", $head, 'document must open as one flat pretty array');
            $this->assertSame("\n]\n", $tail, 'document must close as one flat pretty array');
        } finally {
            @unlink($capture);
            @unlink($out);
            @rmdir($dir);
        }
    }

    /**
     * The bulk multi-file `--json` arm (the per-source grouping path) must
     * be bounded the same way: two 1 MB dense captures peak inside the same
     * ceiling and still emit the grouped [{"file": …, "segments": […]}]
     * array. The old arm collected every segment of EVERY source before
     * encoding, so it scaled with the whole batch.
     */
    public function testBulkJsonModeStaysWithinRssBudget(): void
    {
        $time = self::requireGnuTime();
        $dir = sys_get_temp_dir() . '/aip02b-' . bin2hex(random_bytes(6));
        mkdir($dir, 0o777, true);
        $a = $dir . '/a.ansi';
        $b = $dir . '/b.ansi';
        $out = $dir . '/report.json';
        file_put_contents($a, str_repeat('ABCD' . self::DENSE_UNIT, 124_576)); // ~1 MB
        file_put_contents($b, str_repeat('ABCD' . self::DENSE_UNIT, 124_576)); // ~1 MB

        try {
            [$exit, $rssKb, $timedOut] = self::spawnJsonWithRssReport(
                $time,
                ['--json', $a, $b],
                $out,
            );
            $this->assertFalse($timedOut, 'the bulk --json child overran its deadline');
            $this->assertSame(0, $exit);
            $this->assertLessThan(
                self::JSON_RSS_CEILING_KB,
                $rssKb,
                sprintf('bulk streaming --json peaked at %d KB (ceiling %d KB).', $rssKb, self::JSON_RSS_CEILING_KB),
            );
            $head = (string) file_get_contents($out, false, null, 0, 40);
            $this->assertStringStartsWith("[\n    {\n        \"file\": ", $head, 'bulk document must open grouped');
        } finally {
            @unlink($a);
            @unlink($b);
            @unlink($out);
            @rmdir($dir);
        }
    }

    /**
     * Locate GNU time (`-v` report dialect); skip the arm where absent
     * (macOS ships the BSD one, which prints no RSS line at all).
     */
    private static function requireGnuTime(): string
    {
        foreach (['/usr/bin/time', '/bin/time'] as $candidate) {
            if (is_executable($candidate)) {
                @exec(escapeshellarg($candidate) . ' -v true 2>&1', $output, $code);
                if ($code === 0 && implode("\n", $output) !== '' && str_contains(implode("\n", $output), 'Maximum resident')) {
                    return $candidate;
                }
            }
        }

        self::markTestSkipped('no GNU time with -v RSS reporting on this runner');
    }

    /**
     * Run `time -v php <bin> <args…>` with stdout redirected to `$outFile`
     * (the JSON document is ~34x the input — draining it into the parent
     * would defeat the measurement) and the time report on stderr, bounded
     * by the SpawnBounded deadline idiom: poll stderr with stream_select
     * against the remaining budget, escalate SIGTERM → SIGKILL with the
     * trait's grace, reap, then judge.
     *
     * @param list<string> $args CLI argv after the bin path
     *
     * @return array{0: int, 1: int, 2: bool} [exit code, peak RSS KB, timedOut]
     */
    private static function spawnJsonWithRssReport(string $time, array $args, string $outFile): array
    {
        $cmd = array_merge(
            [$time, '-v', PHP_BINARY, dirname(__DIR__) . '/bin/candy-ansi-inspect'],
            $args,
        );
        $proc = proc_open($cmd, [
            0 => ['file', '/dev/null', 'r'],
            1 => ['file', $outFile, 'w'],
            2 => ['pipe', 'w'],
        ], $pipes, null, ['PATH' => '/usr/bin:/bin']);
        self::assertIsResource($proc, 'failed to launch ' . $cmd[0]);

        $stderr = '';
        $deadline = microtime(true) + self::JSON_SPAWN_DEADLINE_SECONDS;
        $timedOut = false;
        $terminated = false;
        $killed = false;

        while (true) {
            $remaining = $deadline - microtime(true);
            if ($remaining <= 0.0) {
                $timedOut = true;
                if (!$terminated) {
                    $terminated = true;
                    proc_terminate($proc);
                    $deadline = microtime(true) + self::TERM_GRACE_SECONDS;
                    continue;
                }
                if (!$killed) {
                    $killed = true;
                    proc_terminate($proc, self::SIGNAL_KILL);
                    $deadline = microtime(true) + self::TERM_GRACE_SECONDS;
                    continue;
                }
                break;
            }
            // Poll with the remaining budget (the SpawnBounded idiom): a hung
            // child never closes stderr and GNU time writes its report only at
            // exit, so a blocking read here would strand the deadline.
            $read = [$pipes[2]];
            $ready = @stream_select($read, $write, $except, (int) $remaining, (int) (($remaining - (int) $remaining) * 1_000_000));
            if ($ready === false) {
                break;
            }
            if ($ready === 0) {
                continue;
            }
            $chunk = fread($pipes[2], 8192);
            if ($chunk === false) {
                break;
            }
            if ($chunk === '' && feof($pipes[2])) {
                break;
            }
            $stderr .= $chunk;
        }
        fclose($pipes[2]);
        $exit = proc_close($proc); // reaps: the SIGKILL above guarantees no indefinite wait.

        $rssKb = -1;
        if (preg_match('/Maximum resident set size \(kbytes\): (\d+)/', $stderr, $m) === 1) {
            $rssKb = (int) $m[1];
        }
        self::assertGreaterThanOrEqual(0, $rssKb, 'no RSS figure in the time report: ' . $stderr);

        return [$exit, $rssKb, $timedOut];
    }
}
