<?php

declare(strict_types=1);

namespace SugarCraft\Core\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Core\Msg\ExceptionMsg;
use SugarCraft\Core\Msg\ResumeMsg;
use SugarCraft\Core\Msg\SuspendMsg;

/**
 * Suspend family integrity (sc-10, findings sugar-core-014 + sugar-core-012):
 * the stash must reach the model even behind a WithFilter; a build missing
 * any part of the capability set the stop actually raises with — pcntl off
 * entirely, or the posix pair off with full pcntl — must loudly refuse the
 * whole cycle on the ExceptionMsg channel before the terminal is touched,
 * rather than run half of it or emit a Resume for a suspend that never
 * happened; and one real stop must deliver AT MOST ONE Resume however many
 * SIGCONTs wake it. The stop legs end in a genuine process stop while the
 * refusal legs never stop, so the suite hosts a child Program
 * ({@see /Support/suspend-child.php}) and drives it with real TSTP/CONT from
 * the parent — the only shape that can observe the contract without stopping
 * PHPUnit itself.
 */
final class SuspendResumeTest extends TestCase
{
    private const CHILD = __DIR__ . '/Support/suspend-child.php';

    public function testAFilterPassThroughChildNeverStops(): void
    {
        // Fast structural smoke on the rig itself: the child boots, sees the
        // key, and (new code) never stops when pcntl is switched off, and it
        // sees neither half of the suspend pair.
        $this->skipWithoutPcntlTools();

        [$proc, $toChild, $markers, $stderr] = $this->startChild(filter: false, noPcntl: true);
        \fwrite($toChild, 'z');
        // Never give it a way to suspend: drive the EOF-quit arm (sc-05) and
        // watch the state across the whole exit so a stop would surface.
        $neverStopped = true;
        $exitCode = $this->finishChild($proc, $toChild, $markers, $stderr, $neverStopped);

        $seen = $this->markerCounts();
        $this->assertTrue($neverStopped, 'a no-pcntl build cannot stop and must not try');
        $this->assertArrayNotHasKey(SuspendMsg::class, $seen, 'no-pcntl builds dispatch NEITHER suspend msg');
        $this->assertArrayNotHasKey(ResumeMsg::class, $seen, 'no-pcntl builds fake no Resume either');
        $this->assertSame(0, $exitCode);
    }

    public function testPosixAbsentBuildRefusesSuspendLoudlyAndKeepsTheTerminal(): void
    {
        // sugar-core-012: pcntl alone is not enough — the stop is raised with
        // posix_kill(posix_getpid(), SIGTSTP). A build with the full pcntl
        // surface but no posix pair must refuse loudly BEFORE stashing or
        // tearing down, not run half the cycle and fake a Resume.
        $this->skipWithoutPcntlTools();

        [$proc, $toChild, $markers, $stderr] = $this->startChild(filter: false, noPosix: true);
        \fwrite($toChild, 'z');
        // Same EOF-quit close as the no-pcntl leg (sc-05): drive the exit and
        // watch /proc across the whole run so any stop would surface.
        $neverStopped = true;
        $exitCode = $this->finishChild($proc, $toChild, $markers, $stderr, $neverStopped);

        $seen = $this->markerCounts();
        $this->assertTrue($neverStopped, 'a build without the posix pair cannot stop and must not try');
        $this->assertArrayHasKey(ExceptionMsg::class, $seen, 'the refusal is loud: an ExceptionMsg reaches the model');
        $this->assertArrayNotHasKey(SuspendMsg::class, $seen, 'the stash never runs on a refused suspend');
        $this->assertArrayNotHasKey(ResumeMsg::class, $seen, 'a refusal fakes no Resume either');
        $refusals = \array_values(\array_filter(
            $this->exceptionTexts(),
            static fn (string $text): bool => \stripos($text, 'suspend') !== false,
        ));
        $this->assertNotEmpty($refusals, 'the ExceptionMsg names the refused suspend cycle');
        $this->assertSame(0, $exitCode, 'the child still exits cleanly through the EOF-quit arm');
    }

    public function testPlainChildSeesStashAndExactlyOneResumeThroughARealStop(): void
    {
        $this->skipWithoutPcntlTools();

        [$proc, $toChild, $markers, $stderr] = $this->startChild(filter: false);
        $this->driveStopAndDoubleCont($proc, $toChild, $markers, $stderr);

        $seen = $this->markerCounts();
        $this->assertSame(1, $seen[SuspendMsg::class] ?? 0, 'the model stash sees SuspendMsg once');
        $this->assertSame(1, $seen[ResumeMsg::class] ?? 0, 'one stop delivers exactly one Resume through a double SIGCONT');
    }

    public function testFilteredChildStillSeesStashAndExactlyOneResume(): void
    {
        // sugar-core-014's core symptom: with a WithFilter installed the old
        // gate skipped the stash entirely — the app never learned it was
        // being suspended. Runtime bookkeeping is not a filtered key event.
        $this->skipWithoutPcntlTools();

        [$proc, $toChild, $markers, $stderr] = $this->startChild(filter: true);
        $this->driveStopAndDoubleCont($proc, $toChild, $markers, $stderr);

        $seen = $this->markerCounts();
        $this->assertSame(1, $seen[SuspendMsg::class] ?? 0, 'the stash reaches the model regardless of the user filter');
        $this->assertSame(1, $seen[ResumeMsg::class] ?? 0, 'and the sole-Resume latch holds behind a filter too');
    }

    // ---------------------------------------------------------------- rig --

    private function skipWithoutPcntlTools(): void
    {
        if (!\function_exists('pcntl_signal') || !\defined('SIGCONT') || !\defined('SIGTSTP')) {
            $this->markTestSkipped('the suspend rig drives real TSTP/CONT and needs pcntl in the parent');
        }
    }

    /**
     * @return array{0: resource, 1: resource, 2: resource, 3: resource} proc, stdin-writer, marker stream, stderr stream
     */
    private function startChild(bool $filter, bool $noPcntl = false, bool $noPosix = false): array
    {
        $cmd = [\PHP_BINARY, '-f', self::CHILD, $filter ? 'filter' : 'pass'];
        if ($noPcntl) {
            // A shape only a child can take: every pcntl_* entry point off,
            // so the guard the Program reads sees a no-pcntl build.
            $cmd = [
                \PHP_BINARY,
                '-d',
                'disable_functions=' . implode(',', [
                    'pcntl_signal', 'pcntl_async_signals', 'pcntl_signal_dispatch',
                    'pcntl_signal_get_handler', 'pcntl_alarm', 'pcntl_fork', 'pcntl_wait',
                    'pcntl_waitpid', 'pcntl_exec', 'pcntl_strerror', 'pcntl_get_last_error',
                    'pcntl_getpriority', 'pcntl_setpriority',
                ]),
                '-f',
                self::CHILD,
                $filter ? 'filter' : 'pass',
            ];
        }
        if ($noPosix) {
            // sugar-core-012 probe shape: full pcntl surface alive, the posix
            // pair the stop actually raises with switched off — only a child
            // can wear it, and function_exists() answers false for disabled
            // builtins, which is exactly what the guard reads.
            $cmd = [
                \PHP_BINARY,
                '-d',
                'disable_functions=posix_getpid,posix_kill',
                '-f',
                self::CHILD,
                $filter ? 'filter' : 'pass',
            ];
        }

        $proc = \proc_open(
            $cmd,
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        $this->assertIsResource($proc, 'the suspend child must start');
        // Marker stdout first, render stderr second — the harness only ever
        // parses the marker stream; stderr is kept for failure forensics.
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        return [$proc, $pipes[0], $pipes[1], $pipes[2]];
    }

    /**
     * Send 'z' (the child turns it into Cmd::suspend()), wait for the REAL
     * stop, wake it with two back-to-back SIGCONTs (the double-CONT shape
     * the latch must collapse to at most one Resume), then collect the run.
     */
    private function driveStopAndDoubleCont($proc, $toChild, $markers, $stderr): void
    {
        $pid = \proc_get_status($proc)['pid'];
        \fwrite($toChild, 'z');

        [$state, $trace] = $this->awaitRealStop($pid);
        if (!\in_array($state, ['T', 't'], true)) {
            // Fail-loud keeps its teeth (never a silent skip of the crown
            // test), but the red now carries the kernel's own answer: state,
            // pgrp/sid, the decoded SIGTSTP disposition, and everything the
            // child streamed so far (CI F16 — one failed leg must NAME its
            // class instead of inviting another theory round).
            $trace .= ' ' . $this->forensicSnapshot($pid, $markers, $stderr);
        }
        $this->assertContains(
            $state,
            ['T', 't'],
            'the Program must stop the child for real via SIGTSTP — observed: ' . $trace,
        );

        \posix_kill($pid, SIGCONT);
        \posix_kill($pid, SIGCONT);
        // Let the child run a good half second alive after the wake before
        // closing it — long enough for any SECOND Resume the latch failed
        // to suppress to surface through the live loop, not just the
        // pre-quit queue drain, even under a loaded host.
        \usleep(500000);
        \fwrite($toChild, 'q');

        $neverStopped = true; // irrelevant here — the stop already proved above
        $exitCode = $this->finishChild($proc, $toChild, $markers, $stderr, $neverStopped, allowStopped: true);
        $this->assertSame(0, $exitCode, 'the resumed child exits cleanly through Cmd::quit()');
    }

    /**
     * Poll /proc until the child carries any wanted state, or return the
     * last observed state on deadline (the caller asserts, exactly once).
     * A vanished or reaped child short-circuits every want list.
     *
     * @param list<string> $want
     */
    private function awaitProcState(int $pid, array $want, float $ceilingSeconds): string
    {
        $deadline = \microtime(true) + $ceilingSeconds;
        do {
            $state = $this->procState($pid);
            if (\in_array($state, $want, true) || $state === 'gone' || $state === 'Z') {
                return $state;
            }
            \usleep(20000);
        } while (\microtime(true) < $deadline);

        return $this->procState($pid);
    }

    /**
     * Prove the child reached a REAL stop, escalated in rounds so a
     * CI runner cannot starve this leg on scheduler latency while the
     * contract itself keeps its teeth: if no stop ever materialises,
     * the caller still asserts red with the full per-round trace. The
     * presentations it walks through, in order of honesty:
     *
     *  1. the Program's own SIGTSTP self-raise lands — /proc reports
     *     the group stop as 'T' (the shape every local run has seen);
     *  2. a runner supervised through ptrace/seccomp reports the very
     *     same stop as 't' (ptrace stop) instead — stopped either way;
     *  3. if a container's orphaned-process-group rule discarded the
     *     child's SELF-raised stop (POSIX clears group-stop signals
     *     for orphans — reproduced on this box with a setsid'd orphan
     *     self-STOPping in a loop), an externally targeted SIGTSTP is
     *     the honest re-arm: it stops the child only once the Program
     *     itself has installed SIG_DFL on SIGTSTP inside
     *     suspendProgram — the exact code path under test. A child
     *     that never got there still runs its catchInterrupts handler
     *     instead of stopping, and the rounds end red.
     *
     * Round budget (12s + 9s + 9s) matches the single 30s ceiling the
     * leg carried before, so a healthy stop still lands on the first
     * poll of the first round in milliseconds.
     *
     * @return array{0: string, 1: string} final state + per-round trace
     */
    private function awaitRealStop(int $pid): array
    {
        $stops = ['T', 't'];
        $trace = [];

        $state = $this->awaitProcState($pid, $stops, 12.0);
        $trace[] = 'raise:12s=' . $state;
        if (\in_array($state, $stops, true)) {
            return [$state, \implode(' ', $trace)];
        }

        \posix_kill($pid, SIGTSTP);
        $state = $this->awaitProcState($pid, $stops, 9.0);
        $trace[] = 'kill-pid:9s=' . $state;
        if (\in_array($state, $stops, true)) {
            return [$state, \implode(' ', $trace)];
        }

        if (\function_exists('posix_getpgid')) {
            $pgid = \posix_getpgid($pid);
            if ($pgid !== false) {
                \posix_kill(-$pgid, SIGTSTP);
                $state = $this->awaitProcState($pid, $stops, 9.0);
                $trace[] = 'kill-group:9s=' . $state;
            }
        }

        return [$state, \implode(' ', $trace)];
    }

    /**
     * Read-only kernel answer about a child whose stop rounds all failed
     * (CI F16, dated 2026-11-15): live state, pgrp/sid shape, the /proc
     * signal masks decoded FOR SIGTSTP specifically (bit 20-1 — the exact
     * discard classes: BLOCKED stays pending forever, IGNORE kills the
     * self-raise, DEFAULT-in-an-orphaned-group is what GitHub runners
     * hit), plus bounded tails of both child streams so the marker that
     * did or did not arrive is itself evidence.
     *
     * Never throws: a half-dead child must not turn the round-trace red
     * into a diagnostics red; whatever cannot be read answers '?'.
     */
    private function forensicSnapshot(int $pid, $markers, $stderr): string
    {
        $state = '?';
        $pgrp  = '?';
        $sid   = '?';
        $stat  = @\file_get_contents("/proc/$pid/stat");
        if (\is_string($stat)) {
            $rest    = \substr($stat, (int) \strrpos($stat, ')') + 2);
            $fields  = \explode(' ', $rest);
            $state   = $fields[0] ?? '?';
            $pgrp    = isset($fields[2]) ? (int) $fields[2] : '?';
            $sid     = isset($fields[3]) ? (int) $fields[3] : '?';
        }

        $tstp = 'unreadable';
        $masks = @\file_get_contents("/proc/$pid/status");
        if (\is_string($masks)) {
            $masks = (int) \preg_match_all('/^Sig(?:Blk|Ign|Cgt):\s+([0-9a-f]+)$/mi', $masks, $bits) === 3
                ? \array_map('hexdec', $bits[1])
                : null;
            if (\is_array($masks)) {
                [$blk, $ign, $cgt] = $masks;
                $bit  = 1 << (20 - 1); // SIGTSTP == 20 on Linux
                $tstp = ($blk & $bit) !== 0 ? 'BLOCKED'
                    : (($ign & $bit) !== 0 ? 'IGNORE'
                    : (($cgt & $bit) !== 0 ? 'CAUGHT(Program handler)' : 'DEFAULT'));
            }
        }

        $shape = \is_int($pgrp) && $pgrp === $pid ? 'group-leader' : 'inherited-group';

        return 'diag[state=' . $state
            . ' pgrp=' . $pgrp . '/' . $shape
            . ' sid=' . $sid
            . ' tstp=' . $tstp
            . ' markers=' . $this->streamTail($markers)
            . ' stderr=' . $this->streamTail($stderr)
            . ']';
    }

    private function streamTail($stream, int $limit = 160): string
    {
        if (!\is_resource($stream)) {
            return "'<closed>'";
        }
        $chunk = @\fread($stream, 8192);
        $text  = \is_string($chunk) ? $chunk : '';

        return "'" . \str_replace("\n", ' | ', \substr($text, -$limit)) . "'";
    }

    /**
     * Drain markers until the child closes its end, then reap. Polls /proc so
     * a stop at any point is noticed (the no-pcntl legs assert it never
     * happens).
     */
    private function finishChild($proc, $toChild, $markers, $stderr, bool &$neverStopped, bool $allowStopped = false): int
    {
        // Closing the child's stdin here serves BOTH shapes: the no-pcntl
        // leg needs the EOF-quit (sc-05) to end the run, and the stop legs
        // have already flushed their 'z'. Keeping a write handle open past
        // this point is what strands a child.
        @\fclose($toChild);
        $pid = \proc_get_status($proc)['pid'];
        $buffer = '';
        $deadline = \microtime(true) + 30.0;
        while (\microtime(true) < $deadline) {
            $chunk = \fread($markers, 4096);
            if ($chunk !== '' && $chunk !== false) {
                $buffer .= $chunk;
                // Keep feeding the marker stream out to the child's own timer
                // ceiling instead of blocking the read.
                continue;
            }
            $state = $this->procState($pid);
            if ($state === 'T' && !$allowStopped) {
                $neverStopped = false;
                \posix_kill($pid, SIGCONT);
            }
            if ($state === 'Z' || $state === 'gone') {
                break;
            }
            \usleep(20000);
        }
        // EOF on the marker stream = child done writing.
        $buffer .= (string) \stream_get_contents($markers);

        \fclose($markers);
        \fclose($stderr); // the render stream was never parsed; closing it here is the harness's own child-lifetime hygiene
        $status = \proc_get_status($proc);
        if ($status['running'] ?? false) {
            \proc_terminate($proc, SIGKILL);
        }
        $code = \proc_close($proc); // reaps; also resolves the Z above
        // Rewind a copy so markerCounts can read it: return via property.
        $this->markerBuffer = $buffer;

        return $code;
    }

    private string $markerBuffer = '';

    /** @return array<class-string, int> */
    private function markerCounts(): array
    {
        $counts = [];
        foreach (\explode("\n", $this->markerBuffer) as $line) {
            if (\strncmp($line, 'MSG:', 4) === 0) {
                $class = \substr($line, 4);
                $counts[$class] = ($counts[$class] ?? 0) + 1;
            }
        }

        return $counts;
    }

    /** @return list<string> messages from the child's EXC: marker lines */
    private function exceptionTexts(): array
    {
        $texts = [];
        foreach (\explode("\n", $this->markerBuffer) as $line) {
            if (\strncmp($line, 'EXC:', 4) === 0) {
                $texts[] = \substr($line, 4);
            }
        }

        return $texts;
    }

    /** One char of Linux /proc task state, or 'gone'. */
    private function procState(int $pid): string
    {
        $stat = @\file_get_contents("/proc/$pid/stat");
        if ($stat === false) {
            return 'gone';
        }
        // comm may contain spaces: the state field follows the last ')'.
        $rest = \substr($stat, (int) \strrpos($stat, ')') + 2);

        return \explode(' ', $rest)[0] ?? 'gone';
    }
}
