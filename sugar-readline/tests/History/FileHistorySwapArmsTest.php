<?php

declare(strict_types=1);

namespace SugarCraft\Readline\Tests\History;

use PHPUnit\Framework\TestCase;
use SugarCraft\Readline\History\FileHistory;

/**
 * S-44 (findings 021/022): the Windows permission arm and the swap ladder.
 *
 * The ladder (rename, retry-once, copy-under-lock) is driven through the
 * @internal rename seam; the icacls arm is platform code Linux never reaches
 * at runtime, so its legs are structural (the S-61 precedent, disclosed)
 * plus a child that invokes the decline path by reflection.
 */
final class FileHistorySwapArmsTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = \sys_get_temp_dir() . '/srl-s44-' . \bin2hex(\random_bytes(4));
        \mkdir($this->dir, 0700);
    }

    protected function tearDown(): void
    {
        FileHistory::armRenameSeamForTests(null);
        FileHistory::armCopySeamForTests(null);
        foreach (\glob($this->dir . '/*') ?: [] as $f) {
            @chmod($f, 0600);
            @unlink($f);
        }
        @rmdir($this->dir);
    }

    private function store(int $cap = 0): FileHistory
    {
        return new FileHistory($this->dir . '/h', $cap, $this->dir);
    }

    /**
     * A store whose file carries an unterminated crash fragment: the append
     * fast-path refuses it, forcing the rewrite whose swap runs the ladder.
     */
    private function seededStore(int $cap = 0): FileHistory
    {
        \file_put_contents($this->dir . '/h', 'crash-fragment');
        return new FileHistory($this->dir . '/h', $cap, $this->dir);
    }

    public function testSwapLadderRetriesOnceThenRenames(): void
    {
        $calls = 0;
        FileHistory::armRenameSeamForTests(static function (string $from, string $to) use (&$calls): bool {
            $calls++;
            return $calls === 1 ? false : \rename($from, $to);
        });
        $h = $this->seededStore();
        $h->push('alpha');
        $h->flush();
        self::assertSame(2, $calls, 'one refusal must be answered by exactly one retry');
        self::assertSame(['alpha'], $h->entries());
        self::assertSame("alpha\n", (string) \file_get_contents($this->dir . '/h'), 'fragment dropped, entry landed via the retry rung');
    }

    public function testSwapLadderFallsBackToCopyUnderPermanentRefusal(): void
    {
        FileHistory::armRenameSeamForTests(static fn (string $from, string $to): bool => false);
        $h = $this->seededStore();
        $h->push('beta');
        $h->flush();
        self::assertSame(['beta'], $h->entries());
        self::assertSame("beta\n", (string) \file_get_contents($this->dir . '/h'), 'the copy rung reproduced the temp content');
        // The copy arm consumes the temp file: no stray hist* leftovers.
        self::assertCount(0, \glob($this->dir . '/hist*') ?: [], 'copy fallback must remove its temp file');
    }

    public function testExhaustedLadderStaysLoudAndKeepsOldBytes(): void
    {
        if (\function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('root defeats the 0444 write refusal this pin needs (disclosed, finding 022)');
        }
        $h = $this->store();
        $h->push('keep');
        $h->flush();
        $path = $this->dir . '/h';
        @chmod($path, 0444);
        FileHistory::armRenameSeamForTests(static fn (string $from, string $to): bool => false);
        try {
            $h->clear();
            self::fail('every ladder rung refused: the write must throw, not half-write');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('cannot replace history file', $e->getMessage());
        } finally {
            @chmod($path, 0600);
        }
        self::assertSame("keep\n", (string) \file_get_contents($path), 'a refused swap leaves the previous bytes untouched');
        self::assertSame(['keep'], $h->entries(), 'persist-then-swap: memory keeps its honest contract');
    }

    public function testNoSwapSiteBypassesTheLadder(): void
    {
        $src = (string) \file_get_contents((new \ReflectionClass(FileHistory::class))->getFileName());
        self::assertSame(0, \substr_count($src, '@rename($tempFile'), 'call sites must route through swapIntoPlace()');
        self::assertSame(2, \substr_count($src, '@$rename($tempFile, $this->filePath)'), 'two rename rungs: first try and retry');
        self::assertSame(1, \substr_count($src, 'stream_copy_to_stream'), 'the copy rung exists once');
        // The beat between the rename rungs is pinned by VALUE plus a
        // call-site walk in testLockRetryDelayIsNamedAndCalledOnce(): a
        // respelled digit or a helper extraction is behaviour-neutral and
        // must not redden this file, a second call site must (finding 076).
        // Every content-bearing chmod routes through the honest wrapper; the
        // only bare chmods left are the wrapper body and the sidecar hygiene.
        self::assertSame(0, \substr_count($src, 'chmod($tempFile'), 'temp chmods must route through protectContent()');
        self::assertSame(0, \substr_count($src, 'chmod($this->filePath'), 'target chmods must route through protectContent()');
        self::assertSame(2, \substr_count($src, '\\chmod('), 'wrapper body + sidecar hygiene only');
        self::assertSame(1, \substr_count($src, 'if (!self::protectContent($this->filePath))'), 'constructor still throws on a refused tighten');
    }

    /**
     * Finding 004: the copy rung truncates the target BEFORE it copies, so a
     * short copy — ENOSPC or EFBIG landing mid-stream — used to be silently
     * accepted (only `false` was refused) and the temp file, the only
     * complete copy of the new bytes left, was deleted with the ladder
     * reported successful. It now refuses, keeps the temp, and throws.
     */
    public function testShortCopyRefusesTheSwapAndKeepsTheSoleCompleteCopy(): void
    {
        FileHistory::armRenameSeamForTests(static fn (string $from, string $to): bool => false);
        FileHistory::armCopySeamForTests(
            static fn ($src, $dst): int => (int) \stream_copy_to_stream($src, $dst, 1),
        );
        $h = $this->seededStore();

        try {
            $h->push('gamma');
            self::fail('a truncated copy must not be reported as a completed swap');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('cannot replace history file', $e->getMessage());
        }

        $temps = \glob($this->dir . '/hist*') ?: [];
        self::assertCount(1, $temps, 'the refused rung keeps its temp: it is the only complete copy left');
        self::assertSame("gamma\n", (string) \file_get_contents($temps[0]), 'the kept temp carries the whole new content');
        self::assertSame('g', (string) \file_get_contents($this->dir . '/h'), 'the target is the truncated partial the copy left behind');
        self::assertSame([], $h->entries(), 'persist-then-swap: memory never advanced past the refused write');
    }

    /**
     * Finding 076: the ladder's beat is a named constant, read here by value
     * and by a token walk of its call sites. Respelling the digit as 50000,
     * or moving the call behind a helper, is behaviour-neutral and stays
     * green; a SECOND usleep call site anywhere in the file reddens it —
     * which is the drift the retired `substr_count($src, 'usleep(50_000)')`
     * digit pin claimed to catch while failing to tolerate either spelling.
     */
    public function testLockRetryDelayIsNamedAndCalledOnce(): void
    {
        $reflection = new \ReflectionClass(FileHistory::class);
        $constants = $reflection->getConstants();
        self::assertArrayHasKey('LOCK_RETRY_DELAY_MICROSECONDS', $constants, 'the beat must be named, not spelled into the ladder');
        self::assertSame(50_000, $constants['LOCK_RETRY_DELAY_MICROSECONDS'], 'one 50 ms beat: enough for a transient destination hold');

        $sites = self::usleepCallSites((string) \file_get_contents((string) $reflection->getFileName()));
        self::assertSame(
            ['self::LOCK_RETRY_DELAY_MICROSECONDS'],
            $sites,
            'exactly one beat call site, and it names the constant',
        );
    }

    /**
     * @return list<string> the argument text of every usleep(...) call in $src.
     *                      Comments and whitespace are dropped first, so prose
     *                      cannot fake a call site and a helper extraction
     *                      cannot hide one.
     */
    private static function usleepCallSites(string $src): array
    {
        $sig = [];
        foreach (\token_get_all($src) as $token) {
            if (\is_string($token)) {
                $sig[] = $token;
                continue;
            }
            if (\in_array($token[0], [\T_WHITESPACE, \T_COMMENT, \T_DOC_COMMENT], true)) {
                continue;
            }
            // PHP 8 folds a leading backslash into the name token: `\usleep(`
            // is one T_NAME_FULLY_QUALIFIED, not a separator plus a name.
            $sig[] = $token[0] === \T_NAME_FULLY_QUALIFIED ? \ltrim($token[1], '\\') : $token[1];
        }

        $sites = [];
        for ($i = 0, $n = \count($sig); $i + 1 < $n; $i++) {
            if ($sig[$i] !== 'usleep' || $sig[$i + 1] !== '(') {
                continue;
            }
            $arg = '';
            for ($j = $i + 2; $j < $n && $sig[$j] !== ')'; $j++) {
                $arg .= $sig[$j];
            }
            $sites[] = $arg;
        }

        return $sites;
    }

    public function testWindowsPermissionArmIsGuardedAndLoudOnDecline(): void
    {
        $src = (string) \file_get_contents((new \ReflectionClass(FileHistory::class))->getFileName());
        self::assertSame(1, \substr_count($src, "\\PHP_OS_FAMILY === 'Windows'"), 'the lie-covered arm runs on Windows only');
        $start = \strpos($src, 'private static function protectContent');
        $end = \strpos($src, 'private static function windowsOwnerOnlyGrant');
        self::assertIsInt($start);
        self::assertIsInt($end);
        self::assertGreaterThan($start, $end);
        $body = \substr($src, $end, \strpos($src, "\n    }\n", $end) - $end);
        self::assertStringContainsString("'icacls '", $body, 'the grant runs icacls');
        self::assertStringContainsString('/inheritance:r /grant:r ', $body, 'owner-only, inherited ACLs stripped');
        self::assertStringContainsString('\\escapeshellarg($path)', $body, 'external CLI arg escaped (AGENTS law)');
        self::assertStringContainsString('\\escapeshellarg($who . ' . "':F')", $body, 'the grant identity is escaped too');
        $decline = \strpos($body, 'if (self::$aclDeclineNote === null)');
        $log = \strpos($body, '\\error_log(');
        self::assertIsInt($decline);
        self::assertIsInt($log);
        self::assertGreaterThan($decline, $log, 'the disclosure fires exactly once, inside the guard');
    }

    public function testDeclineArmDisclosesOnceWhenRun(): void
    {
        $cmd = 'timeout 30 php ' . \escapeshellarg(__DIR__ . '/../Support/acl_decline_child.php') . ' 2>&1';
        $proc = \popen($cmd, 'r');
        self::assertIsResource($proc);
        stream_set_timeout($proc, 30);
        $out = '';
        while (!feof($proc)) {
            $chunk = fread($proc, 4096);
            if ($chunk === false) {
                break;
            }
            $out .= $chunk;
        }
        $status = pclose($proc);
        self::assertSame(0, $status, 'child: ' . $out);
        self::assertStringContainsString('NOTESAME|yes', $out, 'the stored note is the single one-time instance');
        self::assertStringContainsString('DONE', $out);
        self::assertSame(1, \substr_count($out, 'advisory'), 'two declined grants, one error_log disclosure');
    }
}
