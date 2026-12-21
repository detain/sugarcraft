<?php

declare(strict_types=1);

namespace SugarCraft\Readline\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Core\I18n\T;
use SugarCraft\Readline\Lang;
use SugarCraft\Readline\Readline;

/**
 * S-06 (finding 005): Readline::interactive() encapsulates the raw-mode
 * ritual the README Quick start never used to run — chords must work
 * quickstart-as-written on a TTY, and the whole flip must stay a no-op on
 * non-TTY hosts (pipes, CI, tests).
 *
 * Since P2-11L the flip is carried by sugar-core's Tty façade (in-process
 * termios with an stty fallback and a kernel32 backend on Windows), so the
 * pins here assert the SAME user-visible outcomes through that mechanism:
 * in-band Ctrl+C abort on a pts, canonical restore afterwards, a loud notice
 * when the flip cannot happen at all, and silence off a TTY.
 *
 * @see \SugarCraft\Readline\Readline::interactive()
 */
final class ReadlineInteractiveTest extends TestCase
{
    public function testInteractiveIsANoOpWithoutATty(): void
    {
        $child = __DIR__ . '/Support/interactive_noop_child.php';
        self::assertFileExists($child);

        // PATH=/nonexistent would make any shell-out mechanism loudly fail;
        // the isatty guard must return BEFORE even constructing the façade,
        // so neither a failure notice nor a cooked-discipline warning prints.
        $command = 'timeout 30 env PATH=/nonexistent ' . escapeshellarg(PHP_BINARY) . ' '
            . escapeshellarg($child) . ' < /dev/null 2>&1';

        $output = self::runChild($command);

        self::assertStringContainsString(
            'OWNED=false SUBMITTED=true VALUE=\'hi\'',
            $output,
            'non-TTY interactive() must run unflipped through the injected driver: ' . $output,
        );
        self::assertStringNotContainsString(
            'cooked discipline',
            $output,
            'the isatty guard must keep interactive() from ever announcing a flip failure',
        );
    }

    public function testCtrlCAbortsThroughInteractiveOnAPty(): void
    {
        $session = self::drivePty('interactive', '\003');

        self::assertStringContainsString('CHORD', $session, 'Ctrl+C must arrive as a byte through interactive(): ' . self::visible($session));
        self::assertStringContainsString('PROBE submitted=false aborted=true', $session, 'the prompt must abort on the chord, not die: ' . self::visible($session));
        self::assertStringContainsString('CANONICAL_AFTER=true', $session, 'the finally must hand the device back its snapshot: ' . self::visible($session));
    }

    public function testCtrlCKillsTheCookedChildWithoutRawMode(): void
    {
        // The documented adoption cliff, pinned from the other side: without
        // the flip Ctrl+C is a SIGINT death — no verdict ever prints. If the
        // harness silently failed to deliver the byte, the cooked child would
        // reach EOF and print UNREACHABLE; its absence alongside PROBE's is
        // what makes this a real pin.
        $session = self::drivePty('cooked', '\003');

        self::assertStringNotContainsString('PROBE=', $session);
        self::assertStringNotContainsString('UNREACHABLE', $session, 'cooked stdin must never reach the pump read: ' . self::visible($session));
    }

    /**
     * Feed shell-quoted octal bytes (e.g. '\003') to a `script`-allocated
     * pts running the interactive child in one mode; return the session.
     *
     * @param string $phpArgs extra `php` options, inserted after the binary
     *                        (e.g. '-d ffi.enable=0' to disable FFI).
     */
    private static function drivePty(string $mode, string $octalFeed, string $envPrefix = 'env -u COLUMNS -u LINES', string $phpArgs = ''): string
    {
        if (PHP_OS_FAMILY !== 'Linux') {
            self::markTestSkipped('util-linux script(1) harness is Linux-shaped here');
        }
        $probe = trim((string) @shell_exec('command -v script 2>/dev/null'));
        if ($probe === '') {
            self::markTestSkipped('script(1) unavailable');
        }

        $child = __DIR__ . '/Support/interactive_pty_child.php';
        $session = tempnam(sys_get_temp_dir(), 'sri');
        self::assertIsString($session);

        $inner = PHP_BINARY
            . ($phpArgs === '' ? '' : ' ' . $phpArgs)
            . ' ' . escapeshellarg($child) . ' ' . escapeshellarg($mode);
        // Keep the master open a beat past the feed so the byte is delivered
        // while the child is blocked in its read, not after hangup.
        // Give the child a beat to boot and (in interactive mode) flip the
        // device before the byte arrives — then hold the master open through
        // processing. Feeding instantly would raise SIGINT against the still
        // canonical discipline even when interactive() works correctly.
        $command = '{ sleep 1; printf \'' . $octalFeed . '\'; sleep 2; } | timeout 30 script -q -e -c ' . escapeshellarg($envPrefix . ' ' . $inner)
            . ' ' . escapeshellarg($session) . ' >/dev/null 2>&1';

        try {
            $handle = popen($command, 'r');
            self::assertIsResource($handle);
            while (!feof($handle)) {
                fgets($handle);
            }
            pclose($handle);

            $output = (string) file_get_contents($session);
            if (str_contains($output, 'NOTTY')) {
                self::markTestSkipped('pts harness degraded on this box');
            }

            return $output;
        } finally {
            @unlink($session);
        }
    }

    /**
     * S-61 (finding 094) successor: on a real TTY whose raw flip CANNOT
     * succeed, the fallback is only honest when it announces itself. The Tty
     * façade prefers in-process termios (FFI) and falls back to an stty
     * snapshot; disabling both (ffi.enable=0 removes the FFI class,
     * PATH=/nonexistent starves the stty fallback) forces the failure path:
     * the notice must print, the run must proceed cooked, and line-buffered
     * Enter must still submit.
     */
    public function testAFailedRawFlipOnATtyWarnsAndProceedsCooked(): void
    {
        $session = self::drivePty(
            'interactive',
            'hi\\015',
            'env -u COLUMNS -u LINES PATH=/nonexistent',
            '-d ffi.enable=0',
        );

        // The bytes are the en catalog's, not a literal: the notice is
        // catalog copy (finding 028), and this is its en render. No trailing
        // newline: the device stayed cooked, so ONLCR widened the LF.
        self::assertStringContainsString(
            'sugar-readline: ' . Lang::t('tty.notice_raw_flip_failed'),
            $session,
            'a TTY whose raw flip cannot be established must warn on STDERR in the en catalog bytes: ' . self::visible($session),
        );
        self::assertStringContainsString(
            'PROBE submitted=true',
            $session,
            'the warning steers; it must not abort the run — cooked input still submits: ' . self::visible($session),
        );
    }

    /**
     * P2-11L structural pin (the S-45 flock-seam precedent): the flip is
     * owned by sugar-core's Tty façade — this class must build a façade over
     * STDIN, hand it enableRawMode() inside a catch that announces the
     * cooked fallback, and hold no shell-out of its own. The former Windows
     * cooked-degradation branch is gone: platform coverage (kernel32) now
     * lives behind the façade, so a platform branch here would re-introduce
     * the divergence the consolidation removed.
     */
    public function testTheRawFlipRoutesThroughTheTtyFacade(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__) . '/src/Readline.php');
        $start = strpos($src, 'private static function enterRawMode(): void');
        self::assertIsInt($start, 'enterRawMode() must exist');
        $end = strpos($src, "\n    }", $start);
        self::assertIsInt($end, 'enterRawMode() must close');
        $body = substr($src, $start, $end - $start);

        self::assertStringContainsString('new Tty(', $body, 'the flip must be established through the façade');
        self::assertStringContainsString('enableRawMode();', $body, 'the façade owns snapshot and apply');
        self::assertSame(1, substr_count($body, 'fwrite(STDERR'), 'a failed flip is announced exactly once');
        // The warning names the fallback it took — as catalog copy (finding
        // 028), not as a literal: the bytes live in lang/*.php now.
        self::assertStringContainsString("Lang::t('tty.notice_raw_flip_failed')", $body, 'the warning must render through the catalog');
        // The pin is about the FLIP: no platform branch may re-enter the
        // mechanism. The notice copy does branch, on purpose (finding 021),
        // and testTheRemediationTokenIsPlatformConditional counts it.
        self::assertStringNotContainsString('PHP_OS_FAMILY', $body, 'platform routing belongs to the façade, not this class');
        self::assertStringNotContainsString('exec(', $src, 'no shell-out may survive in the pump');
    }

    /**
     * The same failed flip, announced in the locale the host asked for: the
     * notice is catalog copy, so a German session must not read English
     * recovery instructions (finding 028).
     */
    public function testAFailedRawFlipAnnouncesInGermanOnAPty(): void
    {
        $session = self::drivePty(
            'interactive',
            'hi\\015',
            'env -u COLUMNS -u LINES SRL_TEST_LOCALE=de PATH=/nonexistent',
            '-d ffi.enable=0',
        );

        T::setLocale('de');
        $expected = 'sugar-readline: ' . Lang::t('tty.notice_raw_flip_failed');
        T::setLocale('en');

        self::assertStringContainsString(
            $expected,
            $session,
            'a de session must print the de.php bytes: ' . self::visible($session),
        );
        self::assertStringNotContainsString(
            'cooked discipline',
            $session,
            'no English notice may leak into a localized session: ' . self::visible($session),
        );
    }

    /**
     * The finding-028 grep gate: every screen-bound string in the pump rides
     * Lang::t. The error_log() channels keep their dated English exemption
     * (they tail logs, not the user's screen — see lang/en.php), so the gate
     * walks the fwrite(STDERR sites only.
     */
    public function testNoScreenStringBypassesTheCatalog(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__) . '/src/Readline.php');
        $offenders = [];
        foreach (explode("\n", $src) as $number => $line) {
            if (str_contains($line, 'fwrite(STDERR') && !str_contains($line, 'Lang::t(')) {
                $offenders[] = ($number + 1) . ': ' . trim($line);
            }
        }

        self::assertSame([], $offenders, 'every STDERR notice must render through Lang::t');
        self::assertStringContainsString(
            "Lang::t('tty.notice_raw_restore_failed', ['cmd' => self::rawRemediation()])",
            $src,
            'the restore notice passes the remediation as a token, never as baked-in copy',
        );
    }

    /**
     * Finding 021's other half: the remediation the restore notice names is
     * POSIX-conditional — `stty sane` on a POSIX device, 'restart your
     * shell' on a Windows console, which has no stty to run.
     */
    public function testTheRemediationTokenIsPlatformConditional(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__) . '/src/Readline.php');
        $start = strpos($src, 'private static function rawRemediation');
        self::assertIsInt($start, 'the pump must name its remediation through one helper');
        $end = strpos($src, "\n    }", $start);
        self::assertIsInt($end, 'rawRemediation() must close');
        $body = substr($src, $start, $end - $start);

        self::assertStringContainsString("\PHP_OS_FAMILY === 'Windows'", $body);
        self::assertStringContainsString("'restart your shell'", $body);
        self::assertStringContainsString("'stty sane'", $body);
        self::assertSame(
            1,
            substr_count($src, 'PHP_OS_FAMILY'),
            "the remediation token is the pump's ONLY platform branch; the flip stays façade-routed",
        );
    }

    private static function runChild(string $command): string
    {
        $handle = popen($command, 'r');
        self::assertIsResource($handle);

        $output = '';
        while (!feof($handle)) {
            $chunk = fgets($handle);
            if (false === $chunk) {
                break;
            }
            $output .= $chunk;
        }
        $status = pclose($handle);

        self::assertSame(0, $status, 'child exited non-zero: ' . $output);

        return $output;
    }

    /** Strip control noise so failure messages stay readable. */
    private static function visible(string $session): string
    {
        return trim((string) preg_replace('/[^\x20-\x7E\n]+/', '·', $session));
    }
}
