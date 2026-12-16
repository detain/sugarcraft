<?php

declare(strict_types=1);

namespace SugarCraft\SshLauncher\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Usage-error guard family (candy-ssh-launcher-STEP-01 / annotation O01).
 *
 * Premise audit (2026-12-16): the step body claims the parser refuses the
 * space-separated long-flag form and glued short options with exit 2, and
 * that README:141-144 carries `--workspace`/`--prompt` examples. Every claim
 * is false-to-disk: the loop at bin:232-239 has taken the NEXT token as the
 * value since before the SSHLPICKER strictness leg, and neither flag has
 * ever existed in this CLI (`git log -S` on both: empty). What the body
 * really asked for is the family it names — "usage error => exit 2" pins for
 * unknown flags refused, space form and glued form accepted — and that
 * family was genuinely unshipped: BinCliTest passes space-separated values
 * to --config/--ssh only as fixtures, and every glued form IT pins is a
 * refusal (empty value, duplicate flag, valueless flag) — no acceptance leg
 * ever hands a glued `--config=<path>` or `--ssh=<path>` value. These legs
 * pin the shipped grammar itself; each reddens if the acceptance leg it
 * guards were reverted (mutation-checked — see
 * reviews/exec/candy-ssh-launcher-STEP-01.log.md).
 */
final class BinUsageGuardTest extends TestCase
{
    private const BIN = __DIR__ . '/../bin/candy-ssh-launcher';

    /** @var list<string> */
    private array $tempFiles = [];

    /** @var list<string> */
    private array $tempDirs = [];

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $path) {
            @unlink($path);
        }
        $this->tempFiles = [];
        foreach ($this->tempDirs as $dir) {
            self::removeTree($dir);
        }
        $this->tempDirs = [];
    }

    /**
     * Scratch dirs the test owns — the child's CWD and HOME never assume
     * repo or /tmp content (BinCliTest's sshl-36 law, same shape).
     */
    private function makeTempDir(string $prefix): string
    {
        $dir = sys_get_temp_dir() . '/sshlaunch-' . $prefix . '-' . bin2hex(random_bytes(6));
        mkdir($dir, 0777, true);
        $this->tempDirs[] = $dir;

        return $dir;
    }

    private static function removeTree(string $dir): void
    {
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            if (is_dir($path)) {
                self::removeTree($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }

    private function writeFixture(string $contents, string $suffix = '.yml'): string
    {
        $path = tempnam(sys_get_temp_dir(), 'sshlaunch-guard-') . $suffix;
        file_put_contents($path, $contents);
        $this->tempFiles[] = $path;

        return $path;
    }

    /**
     * Run bin with the given argv tail, closed stdin, and return
     * [exitCode, stdout, stderr]. Reap-first with a bounded drain, so a
     * wedged child fails the leg instead of parking the shard (BinCliTest
     * shape).
     *
     * @param list<string> $args
     * @return array{int,string,string}
     */
    private function runBin(array $args): array
    {
        $cwd = $this->makeTempDir('guard-cwd');
        $home = $this->makeTempDir('guard-home');
        $proc = proc_open(
            array_merge([PHP_BINARY, self::BIN], $args),
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $cwd,
            ['PATH' => '/usr/bin:/bin', 'HOME' => $home],
        );
        $this->assertIsResource($proc);
        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $deadline = microtime(true) + 20.0;
        $stdout = '';
        $stderr = '';
        while (true) {
            $stdout .= (string) stream_get_contents($pipes[1]);
            $stderr .= (string) stream_get_contents($pipes[2]);
            if (!proc_get_status($proc)['running']) {
                break;
            }
            if (microtime(true) >= $deadline) {
                proc_terminate($proc, 9);
                $this->fail('runBin child exceeded the 20s deadline — stdout: ' . $stdout . ' — stderr: ' . $stderr);
            }
            usleep(20_000);
        }
        $stdout .= (string) stream_get_contents($pipes[1]);
        $stderr .= (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);

        return [$code, (string) $stdout, (string) $stderr];
    }

    // ------------------------------------------------------------------
    // Acceptance legs: the grammar the shipped parser implements and the
    // README table promises — `--flag value` and `--flag=value`.
    // ------------------------------------------------------------------

    public function testSpaceSeparatedConfigValueIsAccepted(): void
    {
        $cfg = $this->writeFixture("- name: guard\n  host: g.test\n");

        [$code, $out, $err] = $this->runBin(['--config', $cfg, '--list']);

        $this->assertSame(0, $code, 'stderr: ' . $err);
        $this->assertSame("guard\tg.test:22\t-\n", $out);
    }

    public function testSpaceSeparatedSshValueIsAccepted(): void
    {
        $cfg = $this->writeFixture("- name: guard\n  host: g.test\n");

        [$code, $out, $err] = $this->runBin(['--ssh', '/bin/true', '--config', $cfg, '--list']);

        $this->assertSame(0, $code, 'stderr: ' . $err);
        $this->assertSame("guard\tg.test:22\t-\n", $out);
    }

    public function testGluedLongValueIsAccepted(): void
    {
        $cfg = $this->writeFixture("- name: guard\n  host: g.test\n");

        [$code, $out, $err] = $this->runBin(['--ssh=/bin/true', '--config=' . $cfg, '--list']);

        $this->assertSame(0, $code, 'stderr: ' . $err);
        $this->assertSame("guard\tg.test:22\t-\n", $out);
    }

    public function testGluedLongValueOnFromSshConfigRouteIsAccepted(): void
    {
        $sshCfg = $this->writeFixture("Host guard1\n  HostName g.test\n", '.cfg');

        [$code, $out, $err] = $this->runBin(['--from-ssh-config', '--config=' . $sshCfg, '--list']);

        $this->assertSame(0, $code, 'stderr: ' . $err);
        $this->assertStringContainsString("guard1\tg.test:22\t-\n", $out);
        $this->assertStringContainsString('importing endpoints from ssh config', $err);
    }

    // ------------------------------------------------------------------
    // Refusal legs: unknown flags exit 2 and name the FULL token, glued
    // value included — including the body's own `-p<value>` shape, which
    // this CLI has never shipped as a flag and must therefore refuse.
    // ------------------------------------------------------------------

    public function testUnknownFlagRefusedWithExitTwo(): void
    {
        [$code, $out, $err] = $this->runBin(['--nope']);

        $this->assertSame(2, $code, 'stdout: ' . $out . ' stderr: ' . $err);
        $this->assertStringContainsString('--nope', $err);
        $this->assertSame('', $out);
    }

    public function testUnknownGluedFlagRefusedWithExitTwo(): void
    {
        [$code, $out, $err] = $this->runBin(['--nope=42']);

        $this->assertSame(2, $code, 'stdout: ' . $out . ' stderr: ' . $err);
        $this->assertStringContainsString('--nope=42', $err, 'the FULL token is named, glued value included');
    }

    public function testUnknownGluedShortOptionRefusedWithExitTwo(): void
    {
        // The body's example shape: there is no `-p` flag in this CLI, so a
        // glued short is refused as an unknown argument (exit 2), never
        // half-parsed into a value slot.
        [$code, $out, $err] = $this->runBin(['-p2222']);

        $this->assertSame(2, $code, 'stdout: ' . $out . ' stderr: ' . $err);
        $this->assertStringContainsString('-p2222', $err);
    }
}
