<?php

declare(strict_types=1);

namespace SugarCraft\ColorProfile\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * cp-S20 (finding sugar-colorprofile-017): the six shipped examples are the
 * README's advertised entry points, but nothing in this suite executed them —
 * `php -l` guards syntax only, so a src/ rename could leave every example
 * dead while all pins stayed green.
 *
 * Base-state disclosure: DOC-OPS/DOC-USE ran all six green by hand before
 * this guard landed, so the suite passes day one; a red here IS a finding and
 * the example gets fixed in-step, not the anchor loosened.
 *
 * Each example runs as a subprocess: `php -f <file>` with stdin from
 * /dev/null and a hermetic env — TERM pinned to xterm-256color, PATH passed
 * through for the bounded infocmp child AsyncProbe may spawn, every other
 * detection variable (COLORTERM, NO_COLOR, CI, TERM_PROGRAM, …) blocked.
 * A subprocess, not an in-process require, because these scripts drive env
 * detection and the event loop: the Loop::get() singleton and the process
 * env must belong to the child alone, never to the phpunit runner. Piped
 * stdout also floors detect.php and degrade.php on the documented NoTTY
 * rung, so their anchors are host-independent.
 *
 * The anchors were pinned from the real output of hermetic runs at the tip,
 * not from prose. Mutation-disclose: neuter any example (non-zero exit or a
 * dropped promised line) and the smoke names it by basename.
 */
final class ExamplesSmokeTest extends TestCase
{
    /** Wall clock one example gets before the guard calls it hung. */
    private const DEADLINE_SECONDS = 60.0;

    /**
     * One expected substring per shipped example, keyed by basename. The
     * provider walks examples/*.php, so a new example without an anchor (or
     * a removed example still anchored) goes red at collection — the roster
     * cannot rot silently.
     *
     * @var array<string, string>
     */
    private const ANCHORS = [
        // Both promises settled and the loop stopped — the example's own
        // "exits as soon as both answers are in" contract.
        'async-probe.php' => 'Done.',
        // Color::fromHex/parse agree and the walkthrough reached the table.
        'convert.php' => 'Original color: #6b50ff',
        // ProfileWriter::wrap(STDOUT) on a pipe answers the NoTTY rung.
        'degrade.php' => 'Detected profile: No TTY',
        // The README quickstart hero idiom, promised verbatim for a piped run.
        'detect.php' => 'Your terminal supports: No TTY',
        // NO_COLOR routes to the suppression rung (CP-05), infocmp-independent.
        'probe-report.php' => 'Vocabulary  : ASCII (decoration survives there)',
        // fromIndex(99) still throws OutOfBoundsException: fail-loud intact.
        'standard-colors.php' => 'Caught OutOfBoundsException as expected',
    ];

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function examples(): array
    {
        $files = glob(dirname(__DIR__) . '/examples/*.php') ?: [];
        sort($files);
        self::assertNotEmpty($files, 'the guard must never go vacuous: examples/ must ship at least one demo');

        $cases = [];
        foreach ($files as $file) {
            $base = basename($file);
            if (!isset(self::ANCHORS[$base])) {
                throw new \RuntimeException(
                    "examples/{$base} ships without a smoke anchor — add the substring it promises to ANCHORS.",
                );
            }
            $cases[$base] = [$file, self::ANCHORS[$base]];
        }

        $stale = array_diff_key(self::ANCHORS, $cases);
        if ($stale !== []) {
            throw new \RuntimeException(
                'ANCHORS pins example(s) that no longer ship: ' . implode(', ', array_keys($stale))
                . ' — drop the entry deliberately.',
            );
        }

        return $cases;
    }

    #[DataProvider('examples')]
    public function testExampleRunsGreenUnderHermeticEnv(string $file, string $anchor): void
    {
        [$rc, $stdout, $stderr] = self::spawn($file);

        self::assertSame(
            0,
            $rc,
            'examples/' . basename($file) . " exited {$rc}.\nSTDOUT:\n{$stdout}\nSTDERR:\n{$stderr}",
        );
        self::assertStringContainsString(
            $anchor,
            $stdout,
            'examples/' . basename($file) . " no longer prints its promised anchor '{$anchor}'"
            . ".\nSTDOUT:\n{$stdout}\nSTDERR:\n{$stderr}",
        );
    }

    /**
     * Spawn one example and drain both pipes without deadlocking: select in
     * one-second slices so the wall-clock deadline is re-checked even while
     * the child trickles output.
     *
     * @return array{0: int, 1: string, 2: string} [exit code, stdout, stderr]
     */
    private static function spawn(string $file): array
    {
        $descriptors = [
            0 => ['file', '/dev/null', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $env = [
            'TERM' => 'xterm-256color',
            'PATH' => \getenv('PATH') ?: '/usr/bin:/bin',
        ];

        $proc = \proc_open([PHP_BINARY, '-f', $file], $descriptors, $pipes, dirname(__DIR__), $env);
        self::assertIsResource($proc, 'proc_open refused to spawn examples/' . basename($file));

        $streams = [(int) $pipes[1] => $pipes[1], (int) $pipes[2] => $pipes[2]];
        $stdout = '';
        $stderr = '';
        foreach ($streams as $stream) {
            \stream_set_blocking($stream, false);
        }
        $deadline = \microtime(true) + self::DEADLINE_SECONDS;

        while ($streams !== []) {
            if (\microtime(true) >= $deadline) {
                \proc_terminate($proc, 9);
                foreach ($streams as $stream) {
                    \fclose($stream);
                }
                \proc_close($proc);
                self::fail(
                    'examples/' . basename($file) . ' did not exit within ' . self::DEADLINE_SECONDS
                    . ' s — the example hung (partial stdout: ' . \substr($stdout, 0, 400) . ')',
                );
            }

            $read = $streams;
            $write = $except = null;
            if (@\stream_select($read, $write, $except, 1, 0) === false) {
                continue;
            }
            foreach ($read as $stream) {
                $chunk = \fread($stream, 65536);
                if ($chunk !== '' && $chunk !== false) {
                    if ($stream === $pipes[1]) {
                        $stdout .= $chunk;
                    } else {
                        $stderr .= $chunk;
                    }
                    continue;
                }
                if (\feof($stream)) {
                    \fclose($stream);
                    unset($streams[(int) $stream]);
                }
            }
        }

        $rc = \proc_close($proc);

        return [$rc, $stdout, $stderr];
    }
}
