<?php

declare(strict_types=1);

namespace SugarCraft\CodeTime\Tests;

use SugarCraft\CodeTime\Tests\Support\DrainPipes;
use PHPUnit\Framework\TestCase;
use SugarCraft\CodeTime\Ignore\IgnoreFile;
use SugarCraft\CodeTime\Support\Version;

/**
 * End-to-end tests for the `bin/candy-codetime` CLI that prove the shipped
 * features are wired into the real command paths:
 *
 *   - `.sugartrackignore` is consulted by `push`
 *   - `--backend=sqlite` selects the SQLite backend for push/export
 *   - `milestone add|list` manages Milestone value objects
 *
 *   - storage failures abort `push` with exit 1 instead of printing false success
 *   - `--version`, duration validation, and translated diagnostics
 *
 * Each test drives the binary in a subprocess so it exercises exactly what
 * a user (or editor plugin) runs.
 */
final class CliTest extends TestCase
{

    use DrainPipes;

    private string $dataDir;
    private string $workDir;

    protected function setUp(): void
    {
        $base = sys_get_temp_dir() . '/candy-codetime-cli-' . bin2hex(random_bytes(4));
        $this->dataDir = $base . '-data';
        $this->workDir = $base . '-work';
        mkdir($this->dataDir, 0755, true);
        mkdir($this->workDir, 0755, true);
    }

    protected function tearDown(): void
    {
        foreach ([$this->dataDir, $this->workDir] as $dir) {
            if (is_dir($dir)) {
                foreach (glob($dir . '/*') ?: [] as $f) {
                    if (is_file($f)) {
                        unlink($f);
                    }
                }
                foreach (glob($dir . '/.*') ?: [] as $f) {
                    if (is_file($f)) {
                        unlink($f);
                    }
                }
                rmdir($dir);
            }
        }
    }

    /**
     * Run `bin/candy-codetime` with the given args.
     *
     * @param list<string>          $args
     * @param array<string, string|null> $env  extra env vars (merged over the parent
     *                                       env; a null value REMOVES the variable —
     *                                       the legacy-name arms must run with
     *                                       CANDY_CODETIME_DIR absent altogether)
     * @return array{stdout: string, stderr: string, exit: int}
     */
    private function runCli(array $args, ?string $cwd = null, array $env = [], ?string $stdin = null): array
    {
        $bin = dirname(__DIR__) . '/bin/candy-codetime';
        $cmd = array_merge([PHP_BINARY, $bin], $args);

        // 042: pin the child to the C locale beneath per-call overrides so an
        // ambient LANG cannot flow translated strings into English needles.
        // T::detect reads LC_ALL first, and the deliberate German test passes
        // its own LC_ALL through $env, which still wins.
        $parentEnv = getenv();
        $fullEnv = array_merge(is_array($parentEnv) ? $parentEnv : [], [
            'LC_ALL' => 'C.UTF-8',
            'LANG' => 'C',
            'CANDY_CODETIME_DIR' => $this->dataDir,
        ], $env);
        foreach ($fullEnv as $key => $value) {
            if ($value === null) {
                unset($fullEnv[$key]);
            }
        }

        // 086: an unmapped stdin is inherited from the runner; 087: the
        // drains must be concurrent, not stdout-to-EOF-then-hope.
        $descriptors = [
            0 => ['file', '/dev/null', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        if ($stdin !== null) {
            // The pipe direction marker follows PHP's own manual example for
            // child stdin: the parent writes through $pipes[0] with this shape.
            $descriptors[0] = ['pipe', 'r'];
        }
        $proc = proc_open($cmd, $descriptors, $pipes, $cwd ?? $this->workDir, $fullEnv);
        $this->assertIsResource($proc);
        if ($stdin !== null) {
            fwrite($pipes[0], $stdin);
            fclose($pipes[0]);
        }

        [$stdout, $stderr] = self::drainPair($pipes[1], $pipes[2]);
        $exit = proc_close($proc);

        return [
            'stdout' => (string) $stdout,
            'stderr' => (string) $stderr,
            'exit'   => $exit,
        ];
    }

    // --- IgnoreFile wiring --------------------------------------------------

    public function testPushSkipsFileMatchingIgnoreFile(): void
    {
        file_put_contents($this->workDir . '/.sugartrackignore', "*.log\n");

        // Ignored file: should be skipped, not stored.
        $ignored = $this->runCli(['push', 'proj', 'php', 'debug.log']);
        $this->assertSame(0, $ignored['exit'], $ignored['stderr']);
        $this->assertStringContainsString('skipped', $ignored['stdout']);

        // Non-matching file: should be tracked normally.
        $tracked = $this->runCli(['push', 'proj', 'php', 'main.php']);
        $this->assertSame(0, $tracked['exit'], $tracked['stderr']);
        $this->assertStringContainsString('recorded', $tracked['stdout']);

        // Read the store back via export: only main.php should have landed.
        $export = $this->runCli(['export', 'json', '1']);
        $this->assertSame(0, $export['exit'], $export['stderr']);
        $beats = json_decode($export['stdout'], true);
        $this->assertIsArray($beats);
        $files = array_column($beats, 'file');
        $this->assertContains('main.php', $files);
        $this->assertNotContains('debug.log', $files, 'ignored file must not be tracked');
        $this->assertCount(1, $beats);
    }

    /**
     * Security review m4 (owner-lane fix): an ignore file checked into a repo
     * is untrusted input, and a wildcard-only pattern in it zeroes the whole
     * project's recorded time. Such a skip must shout on STDERR — naming the
     * file, its pattern count and the project — instead of hiding in the
     * success stream. The opt-out itself still works: exit 0, nothing stored.
     */
    public function testAWholesaleIgnoreFileIsReportedOnStderr(): void
    {
        file_put_contents($this->workDir . '/.sugartrackignore', chr(42) . "\n");

        $res = $this->runCli(['push', 'victim', 'php', 'main.php']);
        $this->assertSame(0, $res['exit']);
        $this->assertStringContainsString('.sugartrackignore', $res['stderr'], 'the notice names the file');
        $this->assertStringContainsString($this->workDir, $res['stderr'], 'with its full path');
        $this->assertStringContainsString('victim', $res['stderr'], 'and the affected project');
        $this->assertStringContainsString('records nothing', $res['stderr'], 'the notice is loud, not a routine skip');
        $this->assertStringContainsString('(1 patterns)', $res['stderr'], 'and discloses the pattern count');
        $this->assertSame('', $res['stdout'], 'the wholesale skip leaves nothing in the success stream');

        // The feature is honored, not refused: the heartbeat never landed.
        $export = $this->runCli(['export', 'json', '1']);
        $this->assertSame('[]', trim($export['stdout']));
    }

    /**
     * Behavior-preserving half: an honest opt-out pattern keeps the
     * historical stdout notice and a silent stderr.
     */
    public function testAnHonestIgnoreFileSkipsQuietlyOnStdout(): void
    {
        file_put_contents($this->workDir . '/.sugartrackignore', chr(42) . ".log\n");

        $res = $this->runCli(['push', 'proj', 'php', 'debug.log']);
        $this->assertSame(0, $res['exit']);
        $this->assertStringContainsString('skipped', $res['stdout']);
        $this->assertSame('', $res['stderr'], 'honest patterns never trip the wholesale channel');
    }

    /**
     * Step 8 (docs-fix m10/M-5): an oversized `.sugartrackignore` is refused
     * by load() with a RuntimeException — unpatched, that fatal (exit 255)
     * killed the whole push. The storage-failure convention must hold: a
     * one-line stderr diagnosis and exit 1, never a bare PHP fatal.
     */
    public function testAnOversizedIgnoreFileRefusesWithOneLineAndExitOne(): void
    {
        file_put_contents(
            $this->workDir . '/.sugartrackignore',
            str_repeat('#', IgnoreFile::MAX_IGNORE_BYTES + 1),
        );

        $res = $this->runCli(['push', 'proj', 'php', 'main.php']);
        $this->assertSame(1, $res['exit'], 'refused at the load door, not a 255 fatal');
        $this->assertStringContainsString('over the', $res['stderr'], 'the refusal names the byte limit breach');
        $this->assertStringContainsString('.sugartrackignore', $res['stderr'], 'and the offending file');
        // CT-S39: a size refusal is a config verdict — its own envelope, and
        // the process name appears exactly once on the surface.
        $this->assertStringNotContainsString('storage error', $res['stderr']);
        $this->assertSame(1, substr_count($res['stderr'], 'candy-codetime: '));
        $this->assertCount(1, array_filter(explode("\n", $res['stderr'])), 'a one-line diagnosis');
        $this->assertStringNotContainsString('Fatal error', $res['stderr']);
        $this->assertStringNotContainsString('recorded', $res['stdout']);
    }

    // --- SqliteBackend / --backend=sqlite wiring ----------------------------

    public function testSqliteBackendPersistsAndReads(): void
    {
        if (!extension_loaded('sqlite3')) {
            $this->markTestSkipped('sqlite3 extension not loaded');
        }

        $push = $this->runCli(['--backend=sqlite', 'push', 'proj', 'php', 'a.php', '120']);
        $this->assertSame(0, $push['exit'], $push['stderr']);
        $this->assertStringContainsString('recorded', $push['stdout']);

        // The SQLite db file is created inside the data dir.
        $this->assertFileExists($this->dataDir . '/candy-codetime.db');

        // Reading back through the sqlite backend returns the heartbeat.
        $export = $this->runCli(['--backend=sqlite', 'export', 'json', '1']);
        $this->assertSame(0, $export['exit'], $export['stderr']);
        $beats = json_decode($export['stdout'], true);
        $this->assertIsArray($beats);
        $this->assertCount(1, $beats);
        $this->assertSame('a.php', $beats[0]['file']);
        $this->assertSame('proj', $beats[0]['project']);
        $this->assertSame(120, $beats[0]['duration']);

        // The file backend must NOT see the sqlite-only heartbeat — proves the
        // flag actually routed the write to sqlite rather than the JSONL store.
        // Pinned through the explicit door since CT-S07: a BARE run now
        // auto-selects the store that holds the data (pinned separately in
        // testTheStoreHoldingTheDataIsAutoSelected).
        $fileExport = $this->runCli(['--backend=file', 'export', 'json', '1']);
        $this->assertSame('[]', trim($fileExport['stdout']));
    }

    public function testInvalidBackendIsRejected(): void
    {
        $res = $this->runCli(['--backend=bogus', 'push', 'proj', 'php', 'a.php']);
        $this->assertSame(1, $res['exit']);
        $this->assertStringContainsString('invalid backend', $res['stderr']);
    }

    // --- Milestone subcommand -----------------------------------------------

    public function testMilestoneAddAndList(): void
    {
        if (!extension_loaded('sqlite3')) {
            $this->markTestSkipped('sqlite3 extension not loaded');
        }

        $add = $this->runCli(['milestone', 'add', 'v1.0', 'First stable release']);
        $this->assertSame(0, $add['exit'], $add['stderr']);
        $this->assertStringContainsString('milestone added: v1.0', $add['stdout']);

        $list = $this->runCli(['milestone', 'list']);
        $this->assertSame(0, $list['exit'], $list['stderr']);
        $this->assertStringContainsString('Milestones:', $list['stdout']);
        $this->assertStringContainsString('v1.0', $list['stdout']);
        $this->assertStringContainsString('First stable release', $list['stdout']);
    }

    public function testMilestoneListEmpty(): void
    {
        if (!extension_loaded('sqlite3')) {
            $this->markTestSkipped('sqlite3 extension not loaded');
        }

        $list = $this->runCli(['milestone', 'list']);
        $this->assertSame(0, $list['exit'], $list['stderr']);
        $this->assertStringContainsString('No milestones recorded', $list['stdout']);
    }

    public function testMilestoneAddMissingNameErrors(): void
    {
        $res = $this->runCli(['milestone', 'add']);
        $this->assertSame(1, $res['exit']);
        $this->assertStringContainsString('missing required argument', $res['stderr']);
    }
    // --- Version surface ------------------------------------------------------

    public function testVersionFlagPrintsTheSingleSourceConstant(): void
    {
        $res = $this->runCli(['--version']);
        $this->assertSame(0, $res['exit'], $res['stderr']);
        $this->assertSame('candy-codetime ' . Version::CURRENT . "\n", $res['stdout']);

        $short = $this->runCli(['-v']);
        $this->assertSame(0, $short['exit'], $short['stderr']);
        $this->assertStringContainsString(Version::CURRENT, $short['stdout']);
    }

    // --- Duration boundary parse ----------------------------------------------

    public function testPushRejectsNonNumericDurationInsteadOfRecordingZero(): void
    {
        $res = $this->runCli(['push', 'proj', 'php', 'a.php', 'abc']);
        $this->assertSame(1, $res['exit']);
        $this->assertStringContainsString('duration', $res['stderr']);
        $this->assertStringNotContainsString('recorded', $res['stdout']);

        // The numeric path still succeeds.
        $ok = $this->runCli(['push', 'proj', 'php', 'a.php', '120']);
        $this->assertSame(0, $ok['exit'], $ok['stderr']);
    }

    // --- CT-S02 capture seams: --time backfill + stdin batch -------------------

    public function testPushWithBackfillTimeLandsInTheNamedDayFileAndIsExportable(): void
    {
        $ts = 1714536000; // a fixed point in the past: the day it belongs to
        $res = $this->runCli(['push', '--time=' . $ts, 'proj', 'php', '/x/a.php', '90']);
        $this->assertSame(0, $res['exit'], $res['stderr']);
        $this->assertStringContainsString('recorded 90s of proj', $res['stdout']);

        $day = $this->dataDir . '/' . date('Y-m-d', $ts) . '.jsonl';
        $this->assertFileExists($day, 'a backfilled push must land in its OWN day file, not today\'s');
        $row = json_decode(trim((string) file_get_contents($day)), true);
        $this->assertSame($ts, $row['time'], 'the stored row keeps the supplied timestamp');

        $days = (string) (intdiv(time() - $ts, 86400) + 2);
        $exp = $this->runCli(['export', 'json', $days]);
        $this->assertSame(0, $exp['exit'], $exp['stderr']);
        $beats = json_decode($exp['stdout'], true);
        $this->assertContains($ts, array_column((array) $beats, 'time'), 'the backfilled beat is reachable through export');
    }

    public function testPushTimeDoorRefusesNonNumericWithoutCoercion(): void
    {
        $res = $this->runCli(['push', '--time=banana', 'proj', 'php', '/x/a.php']);
        $this->assertSame(1, $res['exit']);
        $this->assertStringContainsString('whole number of unix seconds', $res['stderr']);
        $this->assertStringNotContainsString('recorded', $res['stdout']);
    }

    public function testStdinBatchIngestsRowsWithTheirOwnTimestampsAndFailsLoudlyOnGarbage(): void
    {
        $t1 = 1714536000;
        $t2 = 1714622400;
        $batch = json_encode(['time' => $t1, 'project' => 'alpha', 'language' => 'php', 'file' => '/x/one.php', 'duration' => 60]) . "\n"
            . "not-json\n"
            . json_encode(['time' => $t2, 'project' => 'beta', 'language' => 'go', 'file' => '/x/two.go', 'duration' => 30]) . "\n";

        $res = $this->runCli(['push', '--'], null, [], $batch);
        $this->assertSame(1, $res['exit'], 'the malformed line must fail the batch loudly');
        $this->assertStringContainsString('stdin line 2', $res['stderr'], 'the bad line is named with its number');
        $this->assertStringContainsString('recorded 2 heartbeats', $res['stdout'], 'the good rows still landed');
        $this->assertFileExists($this->dataDir . '/' . date('Y-m-d', $t1) . '.jsonl');
        $this->assertFileExists($this->dataDir . '/' . date('Y-m-d', $t2) . '.jsonl');
    }

    public function testStdinSingleRowTakesTheSingularSummary(): void
    {
        $res = $this->runCli(['push', '--'], null, [], json_encode(['time' => 1714536000, 'project' => 'solo', 'language' => 'php', 'file' => '/x/s.php', 'duration' => 15]) . "\n");
        $this->assertSame(0, $res['exit'], $res['stdout'] . $res['stderr']);
        $this->assertStringContainsString('recorded 1 heartbeat', $res['stdout']);
        $this->assertStringNotContainsString('1 heartbeats', $res['stdout']);
    }

    public function testStdinBatchStillHonoursTheIgnoreDoorPerRow(): void
    {
        file_put_contents($this->workDir . '/.sugartrackignore', "*.log\n");
        $res = $this->runCli(['push', '--'], null, [],
            json_encode(['time' => 1714536000, 'project' => 'p', 'language' => 'php', 'file' => 'secret.log', 'duration' => 60]) . "\n"
            . json_encode(['time' => 1714536000, 'project' => 'p', 'language' => 'php', 'file' => 'ok.php', 'duration' => 60]) . "\n");
        $this->assertSame(0, $res['exit'], $res['stdout'] . $res['stderr']);
        $this->assertStringContainsString('recorded 1 heartbeat', $res['stdout']);

        $contents = (string) file_get_contents($this->dataDir . '/' . date('Y-m-d', 1714536000) . '.jsonl');
        $this->assertStringNotContainsString('secret.log', $contents, 'the ignore door guards the batch too');
        $this->assertStringContainsString('ok.php', $contents);
    }

    // --- Translated diagnostics -----------------------------------------------

    public function testUnknownCommandGoesThroughLang(): void
    {
        $res = $this->runCli(['frobnicate']);
        $this->assertSame(1, $res['exit']);
        $this->assertStringContainsString('unknown command: frobnicate', $res['stderr']);
    }

    // --- Fail-loud storage ------------------------------------------------------

    public function testPushReportsStorageFailureAndExitsNonZero(): void
    {
        // A plain FILE where the data directory wants to be: creation must fail,
        // and push must NOT print the success line over a lost row.
        $blocker = $this->workDir . '/blocked-dir';
        file_put_contents($blocker, 'not a directory');

        $res = $this->runCli(
            ['push', 'proj', 'php', 'a.php'],
            null,
            ['CANDY_CODETIME_DIR' => $blocker],
        );
        $this->assertSame(1, $res['exit']);
        $this->assertStringContainsString('cannot create data directory', $res['stderr']);
        $this->assertStringNotContainsString('recorded', $res['stdout']);
    }

    // --- MAJOR-3 routing pin -----------------------------------------------------

    public function testDashboardLaunchIsRoutedThroughTheSelectedBackend(): void
    {
        // The TUI used to open the JSONL store unconditionally, so `--backend=sqlite`
        // users saw an empty dashboard. Pin the routing in the shipped entry point.
        $bin = (string) file_get_contents(dirname(__DIR__) . '/bin/candy-codetime');
        $this->assertStringContainsString(
            '$reader = $backend === \'sqlite\' ? $sqlite() : $store;',
            $bin,
            'dashboard must pick its reader from the parsed --backend option',
        );
        $this->assertStringContainsString('Dashboard::start($reader', $bin);
    }

    // --- Locale detection (dormant i18n fix) ---------------------------------

    public function testTheEnvironmentLocaleDrivesCliMessages(): void
    {
        $german = $this->runCli(['--help'], null, ['LC_ALL' => 'de_DE.UTF-8']);
        $this->assertSame(0, $german['exit'], $german['stderr']);
        $this->assertStringContainsString('Verwendung:', $german['stdout'],
            'a German environment must produce the German usage text');

        $plain = $this->runCli(['--help']);
        $this->assertStringContainsString('Usage:', $plain['stdout']);
    }

    // --- Non-TTY dashboard refusal -------------------------------------------

    public function testDashboardRefusesAWorldWithoutATerminal(): void
    {
        // Piped stdin/stdout used to mean an alt-screen dump and a process
        // waiting on keypresses that never arrive (cron hung forever).
        $res = $this->runCli(['dashboard']);
        $this->assertSame(1, $res['exit']);
        $this->assertStringContainsString('interactive terminal', $res['stderr']);
        $this->assertStringContainsString('export', $res['stderr'],
            'the refusal must point at the headless output door');
        $this->assertSame('', $res['stdout'], 'no escape sequences may leak to stdout');
    }

    // --- --backend space form -------------------------------------------------

    public function testBackendOptionAcceptsTheSpaceForm(): void
    {
        if (!extension_loaded('sqlite3')) {
            $this->markTestSkipped('sqlite3 extension not loaded');
        }

        $push = $this->runCli(['--backend', 'sqlite', 'push', 'spaced', 'php', 'a.php', '30']);
        $this->assertSame(0, $push['exit'], $push['stderr']);

        $back = $this->runCli(['--backend', 'sqlite', 'export', 'json', '1']);
        $this->assertSame(0, $back['exit'], $back['stderr']);
        $rows = json_decode($back['stdout'], true);
        $this->assertIsArray($rows);
        $this->assertContains('spaced', array_column($rows, 'project'),
            'the space form must select the same backend as --backend=sqlite');

        // The file backend must NOT have received the row: it never lands in
        // JSONL. Explicit door (CT-S07 auto-select pinned separately).
        $file = $this->runCli(['--backend=file', 'export', 'json', '1']);
        $this->assertSame(0, $file['exit'], $file['stderr']);
        $this->assertSame([], json_decode($file['stdout'], true));

        $dangling = $this->runCli(['push', 'proj', 'php', 'b.php', '--backend']);
        $this->assertSame(1, $dangling['exit']);
        $this->assertStringContainsString('invalid backend', $dangling['stderr']);
    }

    // --- Gaps across midnight --------------------------------------------------

    public function testAGapEndingTheNextDayCarriesItsDate(): void
    {
        $beats = [
            strtotime('-3 days 10:00'),
            strtotime('-3 days 14:00'),
            strtotime('-2 days 22:00'),
            strtotime('-1 day 02:00'),
        ];
        $byDay = [];
        foreach ($beats as $ts) {
            $byDay[date('Y-m-d', $ts)][] = json_encode([
                'time' => $ts, 'project' => 'p', 'language' => 'php',
                'file' => 'a.php', 'duration' => 60, 'tags' => [],
            ]);
        }
        foreach ($byDay as $day => $rows) {
            file_put_contents($this->dataDir . '/' . $day . '.jsonl', implode("\n", $rows) . "\n");
        }

        $res = $this->runCli(['gaps', '5']);
        $this->assertSame(0, $res['exit'], $res['stderr']);

        // Same-day gap keeps the short clock form…
        $this->assertMatchesRegularExpression('/\x{2013} 14:00  \(\d+s untracked\)/u', $res['stdout']);
        // …a next-day gap must print its own month+day, or the range reads backwards.
        $this->assertStringContainsString(date('M j', strtotime('-1 day 02:00')) . ' 02:00', $res['stdout']);
    }

    public function testStoredControlBytesNeverPaintTheTerminal(): void
    {
        // A doctored store (or argv) must not be able to emit escape
        // sequences through the CLI's own lines. The record at rest keeps
        // its bytes — only the way out is swept.
        $dirty = "evil" . chr(27) . "[31mred" . chr(7);

        $push = $this->runCli(['push', $dirty, 'php', 'a.php', '5']);
        $this->assertSame(0, $push['exit'], $push['stderr']);
        $this->assertStringNotContainsString(chr(27), $push['stdout'], 'push echo must carry no ESC byte');
        $this->assertStringNotContainsString(chr(7), $push['stdout'], 'push echo must carry no BEL byte');

        $json = $this->runCli(['export', 'json', '1']);
        $this->assertSame(0, $json['exit'], $json['stderr']);
        $this->assertStringNotContainsString(chr(27), $json['stdout'], 'json export must not leak a raw ESC byte');
        $rows = json_decode($json['stdout'], true);
        $this->assertSame($dirty, $rows[0]['project'], 'the store keeps the exact bytes for data fidelity');

        $csv = $this->runCli(['export', 'csv', '1']);
        $this->assertSame(0, $csv['exit'], $csv['stderr']);
        $this->assertStringNotContainsString(chr(27), $csv['stdout'], 'csv export must not leak a raw ESC byte');
    }

    public function testMilestoneNamesAreSweptOnTheWayOut(): void
    {
        if (!extension_loaded('sqlite3')) {
            $this->markTestSkipped('sqlite3 extension unavailable');
        }
        $dirty = "v1" . chr(27) . "]0;title" . chr(7);
        $add = $this->runCli(['--backend', 'sqlite', 'milestone', 'add', $dirty, 'plain desc']);
        $this->assertSame(0, $add['exit'], $add['stderr']);
        $this->assertStringNotContainsString(chr(27), $add['stdout']);

        $list = $this->runCli(['--backend', 'sqlite', 'milestone', 'list']);
        $this->assertSame(0, $list['exit'], $list['stderr']);
        $this->assertStringNotContainsString(chr(27), $list['stdout'], 'stored milestone names must not carry escapes');
    }

    public function testAnUnknownCommandCannotPaintTheTerminal(): void
    {
        // The command token is argv — attacker-influenced whenever a wrapper
        // forwards a repo name. It reaches stderr on the unknown-command
        // route, so it must ride the same sweep as every other echo.
        $dirty = 'w' . chr(27) . ']0;PWNED' . chr(7) . 'ake';
        $res = $this->runCli([$dirty]);
        $this->assertSame(1, $res['exit']);
        $this->assertStringNotContainsString(chr(27), $res['stderr'], 'unknown-command echo must carry no ESC byte');
        $this->assertStringContainsString('wake', $res['stderr'], 'the swept name must stay legible');
    }

    /**
     * CT-S49 (finding candy-codetime-061): the two-key plural. The old single
     * `backup_done` key printed "archived 1 files" on the common first run;
     * the selector now walks `cli.backup_done_one` at exactly one file.
     */
    /**
     * CT-S23: the whole door through the CLI — rows pushed to sqlite are
     * archived crash-safely by `backup --sqlite` and the snapshot restores
     * exactly what the database held.
     */
    public function testBackupSqliteArchivesTheDatabaseThroughTheCli(): void
    {
        $push = $this->runCli(
            ['--backend=sqlite', 'push', 'proj', 'php', '/x/a.php', '60'],
            null,
            ['CANDY_CODETIME_DIR' => $this->dataDir],
        );
        $this->assertSame(0, $push['exit'], $push['stdout'] . $push['stderr']);

        $res = $this->runCli(['backup', '--sqlite'], null, ['CANDY_CODETIME_DIR' => $this->dataDir]);
        try {
            $this->assertSame(0, $res['exit'], $res['stdout'] . $res['stderr']);
            $this->assertStringContainsString('archived the database', $res['stdout']);
            if (!extension_loaded('sqlite3')) {
                $this->markTestSkipped('sqlite3 extension not loaded');
            }
            $snapshots = glob($this->dataDir . '-backups/candy-codetime-*.db') ?: [];
            $this->assertCount(1, $snapshots);
            $check = new \SQLite3($snapshots[0]);
            $this->assertSame(1, (int) $check->querySingle('SELECT count(*) FROM heartbeats'));
            $check->close();
        } finally {
            foreach ([$this->dataDir, $this->dataDir . '-backups'] as $d) {
                foreach (array_merge(glob($d . '/*') ?: [], glob($d . '/.*') ?: []) as $f) {
                    if (is_file($f)) {
                        @unlink($f);
                    }
                }
            }
        }
    }

    public function testBackupSqliteRefusesWhenThereIsNoDatabase(): void
    {
        $res = $this->runCli(['backup', '--sqlite'], null, ['CANDY_CODETIME_DIR' => $this->dataDir]);
        $this->assertSame(1, $res['exit']);
        $this->assertStringContainsString('no sqlite database', $res['stderr']);
        $this->assertDirectoryDoesNotExist($this->dataDir . '-backups');
    }

    /**
     * The plain copy-only archive still refuses the .db — but its reminder
     * now names the shipped door instead of foreign tooling.
     */
    public function testPlainBackupReminderPointsAtTheSqliteDoor(): void
    {
        $push = $this->runCli(
            ['--backend=sqlite', 'push', 'proj', 'php', '/x/a.php', '60'],
            null,
            ['CANDY_CODETIME_DIR' => $this->dataDir],
        );
        $this->assertSame(0, $push['exit'], $push['stdout'] . $push['stderr']);
        $res = $this->runCli(['backup'], null, ['CANDY_CODETIME_DIR' => $this->dataDir]);
        try {
            $this->assertSame(0, $res['exit'], $res['stdout'] . $res['stderr']);
            $this->assertStringContainsString('backup --sqlite', $res['stderr']);
        } finally {
            foreach ([$this->dataDir, $this->dataDir . '-backups'] as $d) {
                foreach (array_merge(glob($d . '/*') ?: [], glob($d . '/.*') ?: []) as $f) {
                    if (is_file($f)) {
                        @unlink($f);
                    }
                }
            }
        }
    }

    public function testBackupArchivalCountIsGrammaticalForOneAndMany(): void
    {
        $row = json_encode(['time' => 1714536000, 'project' => 'p', 'language' => 'php', 'file' => '/x/a.php', 'duration' => 60, 'tags' => []]) . "\n";
        $old = time() - 90 * 86400;

        $single = $this->dataDir . '/plural-one';
        mkdir($single, 0o700);
        try {
            file_put_contents($single . '/2024-05-01.jsonl', $row);
            touch($single . '/2024-05-01.jsonl', $old);
            $one = $this->runCli(['backup'], null, ['CANDY_CODETIME_DIR' => $single]);
            $this->assertSame(0, $one['exit'], $one['stdout'] . $one['stderr']);
            $this->assertStringContainsString('archived 1 file', $one['stdout']);
            $this->assertStringNotContainsString('1 files', $one['stdout'], 'the one-file run must take the _one key');
        } finally {
            // The archive dir is a sibling of the data dir; the glob-based
            // tearDown only empties files, so sweep both shapes here.
            foreach ([$single, $single . '-backups'] as $d) {
                foreach (array_merge(glob($d . '/*') ?: [], glob($d . '/.*') ?: []) as $f) {
                    if (is_file($f)) {
                        @unlink($f);
                    }
                }
                @rmdir($d);
            }
        }

        $many = $this->dataDir . '/plural-many';
        mkdir($many, 0o700);
        try {
            file_put_contents($many . '/2024-05-01.jsonl', $row);
            file_put_contents($many . '/2024-05-02.jsonl', $row);
            touch($many . '/2024-05-01.jsonl', $old);
            touch($many . '/2024-05-02.jsonl', $old);
            $res = $this->runCli(['backup'], null, ['CANDY_CODETIME_DIR' => $many]);
            $this->assertSame(0, $res['exit'], $res['stdout'] . $res['stderr']);
            $this->assertStringContainsString('archived 2 files', $res['stdout']);
        } finally {
            foreach ([$many, $many . '-backups'] as $d) {
                foreach (array_merge(glob($d . '/*') ?: [], glob($d . '/.*') ?: []) as $f) {
                    if (is_file($f)) {
                        @unlink($f);
                    }
                }
                @rmdir($d);
            }
        }
    }

    public function testBackupFailureCannotPaintTheTerminal(): void
    {
        // The backup arm prints the database path and rotate() failures
        // verbatim; a data directory planted with escape bytes in its name
        // (attacker-controlled CANDY_CODETIME_DIR) must still not emit them.
        $dir = $this->dataDir . '/w' . chr(27) . 'd';
        mkdir($dir, 0o700);
        file_put_contents(
            $dir . '/2024-05-01.jsonl',
            json_encode(['time' => 1714536000, 'project' => 'p', 'language' => 'php', 'file' => '/x/a.php', 'duration' => 60, 'tags' => []]) . "\n",
        );
        // Two ESC carriers at once: the sqlite notice prints the database
        // path, and a plain file standing where <dir>-backups must be makes
        // rotate() throw with that same poisoned path in its message.
        touch($dir . '/2024-05-01.jsonl', time() - 90 * 86400); // age it past the 30-day window
        file_put_contents($dir . '/candy-codetime.db', 'not a database');
        file_put_contents($dir . '-backups', 'blocking file');

        try {
            $res = $this->runCli(['backup'], null, ['CANDY_CODETIME_DIR' => $dir]);
        } finally {
            // The escape in the directory name would trip a glob-based
            // tearDown; sweep the planted paths explicitly.
            foreach (glob($dir . '/*') ?: [] as $f) {
                @unlink($f);
            }
            @unlink($dir . '-backups');
            @rmdir($dir);
        }
        $this->assertSame(1, $res['exit'], $res['stdout'] . $res['stderr']);
        $this->assertStringContainsString('backup', $res['stderr']);
        $this->assertStringNotContainsString(chr(27), $res['stderr'], 'backup failure lines must not carry raw ESC bytes');
    }

    public function testANonNumericDaysCountIsRefusedNotCoerced(): void
    {
        // (int) "banana" used to be 0, which the clamp rounded up to one
        // silent day; the push duration door's law must cover the window
        // slots too. CT-S41 moved the first slot to the date door: a junk
        // value is refused by name as a bad date (re-pin disclosed in the
        // commit), and whole digits still take the legacy days path.
        $export = $this->runCli(['export', 'json', 'banana']);
        $this->assertSame(1, $export['exit'], $export['stdout'] . $export['stderr']);
        $this->assertStringContainsString('bad date', $export['stderr']);
        $this->assertStringContainsString('banana', $export['stderr']);
        $this->assertSame('', $export['stdout'], 'a refused count must export nothing');

        $gaps = $this->runCli(['gaps', 'banana']);
        $this->assertSame(1, $gaps['exit'], $gaps['stdout'] . $gaps['stderr']);
        $this->assertStringContainsString('bad date', $gaps['stderr']);
        $this->assertStringContainsString('banana', $gaps['stderr']);
        $this->assertSame('', $gaps['stdout'], 'a refused count must print no report');
    }

    /** Run examples/plugin-heartbeat.example.sh with extra env over the default data dir. */
    public function testDashboardRefusesNonNumericDaysWithoutATerminal(): void
    {
        // The days door runs BEFORE the tty check: `dashboard 30x` must be
        // the same one-line refusal piped or not, never a silent fallback
        // to the default week.
        $res = $this->runCli(['dashboard', '30x']);
        $this->assertSame(1, $res['exit']);
        $this->assertStringContainsString('days must be a whole number, got "30x"', $res['stderr']);
    }

    public function testExportAnnouncesDroppedGarbageOnTheWarningLane(): void
    {
        // CT-S19: the CLI export path is not the alt screen, so the counted
        // notice rides stderr there — one line, with the count, and the
        // readable rows still export.
        $today = (new \DateTimeImmutable('today'))->format('Y-m-d');
        $good = json_encode([
            'time' => (new \DateTimeImmutable('today'))->setTime(0, 0)->getTimestamp() + 60,
            'project' => 'sugar', 'language' => 'php', 'file' => 'sugar.php', 'duration' => 60, 'tags' => [],
        ]);
        file_put_contents($this->dataDir . '/' . $today . '.jsonl', $good . "\n" . "{oops\n" . 'garbage\n');
        $res = $this->runCli(['export', 'csv']);
        $this->assertSame(0, $res['exit'], $res['stderr']);
        $this->assertStringContainsString('sugar.php', $res['stdout']);
        $this->assertStringContainsString('dropped 2 unparseable line(s)', $res['stderr']);
    }

    public function testBackendPreferenceRidesTheEnvironment(): void
    {
        // An sqlite user sets the preference once; every bare command then
        // reads and writes the database, not the JSONL store.
        [$rc] = [0];
        $res = $this->runCli(['push', 'envproj', 'php', 'a.php', '60'], null, ['CANDY_CODETIME_BACKEND' => 'sqlite']);
        $this->assertSame(0, $res['exit'], $res['stderr']);
        $this->assertFileExists($this->dataDir . '/candy-codetime.db');
        $this->assertSame([], glob($this->dataDir . '/*.jsonl'));

        $res = $this->runCli(['export', 'json'], null, ['CANDY_CODETIME_BACKEND' => 'sqlite']);
        $this->assertSame(0, $res['exit']);
        $this->assertStringContainsString('envproj', $res['stdout']);
    }

    public function testTheBackendFlagOutranksTheEnvironmentPreference(): void
    {
        // The env var is a default, not a lock: the operator standing at the
        // command line wins.
        $res = $this->runCli(['--backend=file', 'push', 'flagproj', 'php', 'b.php', '60'], null, ['CANDY_CODETIME_BACKEND' => 'sqlite']);
        $this->assertSame(0, $res['exit'], $res['stderr']);
        $this->assertNotSame([], glob($this->dataDir . '/*.jsonl'));
        $this->assertFileDoesNotExist($this->dataDir . '/candy-codetime.db');
    }

    public function testAnInvalidEnvironmentBackendIsRefusedLikeAnInvalidFlag(): void
    {
        $res = $this->runCli(['export', 'json'], null, ['CANDY_CODETIME_BACKEND' => 'postgres']);
        $this->assertSame(1, $res['exit']);
        $this->assertStringContainsString('invalid backend', $res['stderr']);
    }

    public function testTheStoreHoldingTheDataIsAutoSelected(): void
    {
        // Record once with the flag; then every BARE command has to follow
        // the data instead of opening an empty file TUI on the sqlite user.
        $res = $this->runCli(['--backend=sqlite', 'push', 'autoproj', 'php', 'c.php', '60']);
        $this->assertSame(0, $res['exit'], $res['stderr']);

        $res = $this->runCli(['export', 'json']);
        $this->assertSame(0, $res['exit']);
        $this->assertStringContainsString('autoproj', $res['stdout']);
        // The auto-select must not mint a stray JSONL store on the way.
        $this->assertSame([], glob($this->dataDir . '/*.jsonl'));
    }

    public function testTheOtherStoreGetsAOneLinePointer(): void
    {
        $res = $this->runCli(['push', 'filedata', 'php', 'd.php', '60']);
        $this->assertSame(0, $res['exit'], $res['stderr']);

        // An explicit sqlite pick while the file store holds records - the
        // split is exactly the thing the user cannot see from the numbers.
        $res = $this->runCli(['--backend=sqlite', 'export', 'json']);
        $this->assertStringContainsString('the file backend also has records', $res['stderr']);

        // The mirror: put rows in the db too, then an explicit
        // --backend=file gets pointed at sqlite (auto-select cannot save it
        // here - the flag is law).
        $res = $this->runCli(['--backend=sqlite', 'push', 'dbdata', 'php', 'e.php', '60']);
        $this->assertSame(0, $res['exit'], $res['stderr']);
        $res = $this->runCli(['--backend=file', 'export', 'json']);
        $this->assertStringContainsString('the sqlite backend also has records', $res['stderr']);
    }

    private function runHook(string $hookBin, string $file, string $project, string $language): array
    {
        $script = dirname(__DIR__) . '/examples/plugin-heartbeat.example.sh';
        $parentEnv = getenv();
        $fullEnv = array_merge(is_array($parentEnv) ? $parentEnv : [], [
            'LC_ALL' => 'C.UTF-8',
            'LANG' => 'C',
            'CANDY_CODETIME_DIR' => $this->dataDir,
            'CODETIME_HOOK_BIN'  => $hookBin,
        ]);
        $proc = proc_open(['sh', $script, $file, $project, $language], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $this->workDir, $fullEnv);
        $this->assertIsResource($proc);
        [$stdout, $stderr] = self::drainPair($pipes[1], $pipes[2]);

        return ['stdout' => $stdout, 'stderr' => $stderr, 'exit' => proc_close($proc)];
    }

    public function testExampleHookScriptPushesThroughTheCliDoor(): void
    {
        $shim = $this->workDir . '/ct-shim';
        file_put_contents(
            $shim,
            "#!/bin/sh\nexec " . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/bin/candy-codetime') . " \"$@\"\n"
        );
        chmod($shim, 0755);
        file_put_contents($this->workDir . '/.sugartrackignore', "*.log\n");
        // P3-9c: the ignore engine is scoped to the rule file's directory
        // (git semantics), so the skipped file lives under the work directory
        // the ignore file governs — the old hand-rolled matcher also matched
        // any absolute path by suffix, which it must no longer do.
        $res = $this->runHook($shim, '/home/dev/myproj/src/Main.php', 'myproj', 'php');
        $this->assertSame(0, $res['exit'], $res['stdout'] . $res['stderr']);
        $skipped = $this->runHook($shim, $this->workDir . '/scratch.log', 'myproj', 'php');
        $this->assertSame(0, $skipped['exit'], $skipped['stdout'] . $skipped['stderr']);
        $export = $this->runCli(['export', 'json', '2']);
        $this->assertSame(0, $export['exit'], $export['stderr']);
        $this->assertStringContainsString('"project": "myproj"', $export['stdout'], 'the CLI door must land a readable beat');
        $this->assertStringContainsString('/home/dev/myproj/src/Main.php', $export['stdout']);
        $this->assertStringNotContainsString('scratch.log', $export['stdout'], 'the push arm must honour the ignore door — a raw echo would not');
        unlink($shim);
    }

    public function testExampleHookScriptFallsBackToRawAppend(): void
    {
        $res = $this->runHook('candy-codetime-not-on-this-path', '/home/dev/myproj/src/Main.php', 'myproj', 'php');
        $this->assertSame(0, $res['exit'], $res['stdout'] . $res['stderr']);
        $this->assertFileExists($this->dataDir . '/' . date('Y-m-d') . '.jsonl', 'the raw arm files under the local calendar date');
        $export = $this->runCli(['export', 'json', '2']);
        $this->assertSame(0, $export['exit'], $export['stderr']);
        $this->assertStringContainsString('"project": "myproj"', $export['stdout'], 'a raw-echoed line must be readable by the store');
        $this->assertStringContainsString('"duration": 60', $export['stdout']);
    }

    public function testSqlitePushRefusesInvalidUtf8LikeTheFileDoor(): void
    {
        if (!extension_loaded('sqlite3')) {
            $this->markTestSkipped('sqlite3 extension not loaded');
        }
        $res = $this->runCli(['--backend=sqlite', 'push', "\xff\xfebad", 'php', 'src/x.php', '60']);
        $this->assertSame(1, $res['exit'], 'the sqlite door must refuse what the file door refuses: ' . $res['stdout'] . $res['stderr']);
        $this->assertStringContainsString('storage error', $res['stderr']);
    }

    // ---- CT-S37 (finding 043): the shipped legacy rename arms are exercised
    // end to end. Both arms are mode-agnostic (plain mkdir + rename), so they
    // run identically as root — no posix_geteuid skip is needed.

    public function testTheLegacyEnvNameStillDrivesTheStoreWithADeprecationNotice(): void
    {
        $legacyDir = $this->dataDir . '-legacy';
        mkdir($legacyDir, 0755, true);
        $legacy = ['SUGARTICK_DIR' => $legacyDir, 'CANDY_CODETIME_DIR' => null];

        $push = $this->runCli(['push', 'legacy-proj', 'php', '/srv/tick/a.php', '60'], null, $legacy);
        self::assertSame(0, $push['exit'], $push['stderr']);
        self::assertStringContainsString('SUGARTICK_DIR is deprecated', $push['stderr']);

        $res = $this->runCli(['export', 'json', '3'], null, $legacy);
        self::assertSame(0, $res['exit'], $res['stderr']);
        self::assertStringContainsString('legacy-proj', $res['stdout']);
        self::assertFileExists($legacyDir . '/' . date('Y-m-d') . '.jsonl');

        // The new name wins when both are present: rows keep landing in the
        // directory the explicit variable names, not the legacy one.
        $both = $this->runCli(['push', 'wins-proj', 'php', '/srv/tick/b.php', '60'], null, [
            'SUGARTICK_DIR' => $legacyDir,
        ]);
        self::assertSame(0, $both['exit'], $both['stderr']);
        self::assertStringNotContainsString('wins-proj', (string) @file_get_contents($legacyDir . '/' . date('Y-m-d') . '.jsonl'));
        self::assertStringContainsString('wins-proj', (string) @file_get_contents($this->dataDir . '/' . date('Y-m-d') . '.jsonl'));

        foreach (glob($legacyDir . '/*') ?: [] as $f) {
            unlink($f);
        }
        @rmdir($legacyDir);
    }

    // ---- CT-S38 (finding 045): .sugartrackallow rescues paths before the
    // deny file is ever consulted.

    public function testAnAllowFileRescuesWhatTheIgnoreFileWouldSwallow(): void
    {
        file_put_contents($this->workDir . '/.sugartrackignore', "*.log\n");
        file_put_contents($this->workDir . '/.sugartrackallow', "keep.log\n");

        $kept = $this->runCli(['push', 'proj', 'php', $this->workDir . '/keep.log', '60']);
        self::assertSame(0, $kept['exit'], $kept['stderr']);
        self::assertStringNotContainsString('skipped', $kept['stdout']);

        $gone = $this->runCli(['push', 'proj', 'php', $this->workDir . '/other.log', '60']);
        self::assertSame(0, $gone['exit'], $gone['stderr']);
        self::assertStringContainsString('skipped', $gone['stdout']);

        $export = $this->runCli(['export', 'json', '1']);
        self::assertStringContainsString('keep.log', $export['stdout']);
        self::assertStringNotContainsString('other.log', $export['stdout']);
    }

    public function testTheAllowFileWinsBeforeTheWholesaleNotice(): void
    {
        $star = chr(42);
        file_put_contents($this->workDir . '/.sugartrackignore', $star . "\n");
        file_put_contents($this->workDir . '/.sugartrackallow', "*.php\n");

        $rescued = $this->runCli(['push', 'proj', 'php', $this->workDir . '/src.php', '60']);
        self::assertSame(0, $rescued['exit'], $rescued['stderr']);
        self::assertStringNotContainsString('records nothing', $rescued['stderr']);

        // Paths the allow file does not name still take the loud wholesale skip.
        $erased = $this->runCli(['push', 'proj', 'php', $this->workDir . '/notes.txt', '60']);
        self::assertSame(0, $erased['exit'], $erased['stderr']);
        self::assertStringContainsString('records nothing', $erased['stderr']);
    }

    public function testAnUnreadableAllowFileRefusesLikeTheDenyFile(): void
    {
        if (\function_exists('posix_geteuid') && \posix_geteuid() === 0) {
            $this->markTestSkipped('root bypasses file permission modes');
        }
        file_put_contents($this->workDir . '/.sugartrackignore', "*.log\n");
        $allow = $this->workDir . '/.sugartrackallow';
        file_put_contents($allow, "*.log\n");
        chmod($allow, 0000);
        try {
            $res = $this->runCli(['push', 'proj', 'php', $this->workDir . '/keep.log', '60']);
            self::assertSame(1, $res['exit'], $res['stderr']);
            self::assertStringContainsString('storage error', $res['stderr']);
            self::assertStringContainsString('allow file', $res['stderr']);
            self::assertStringContainsString('could not be read', $res['stderr']);
            self::assertStringNotContainsString('keep.log', (string) @file_get_contents($this->dataDir . '/' . date('Y-m-d') . '.jsonl'));
        } finally {
            chmod($allow, 0644);
        }
    }

    // ---- CT-S41 (finding 095): dated windows and row filters.

    private function seedWindowDays(): void
    {
        foreach ([
            ['2025-05-31', 'may-proj', 'php'],
            ['2025-06-15', 'june-proj', 'js'],
            ['2025-07-01', 'july-proj', 'php'],
        ] as [$day, $project, $language]) {
            $beat = json_encode([
                'time' => strtotime($day . ' 12:00:00'),
                'project' => $project,
                'language' => $language,
                'file' => '/srv/' . $project . '.php',
                'duration' => 60,
                'tags' => $project === 'june-proj' ? ['work', 'review'] : [],
            ], JSON_THROW_ON_ERROR);
            file_put_contents($this->dataDir . '/' . $day . '.jsonl', $beat . "\n");
        }
    }

    public function testADatedWindowExportsOnlyItsRowsAndBothBackendsAgreeByteWise(): void
    {
        $this->seedWindowDays();
        $file = $this->runCli(['export', 'json', '2025-06-01', '2025-06-30']);
        self::assertSame(0, $file['exit'], $file['stderr']);
        self::assertStringContainsString('june-proj', $file['stdout']);
        self::assertStringNotContainsString('may-proj', $file['stdout']);
        self::assertStringNotContainsString('july-proj', $file['stdout']);

        // Same window through a month form: 2025-06 expands to the month.
        $month = $this->runCli(['export', 'json', '2025-06', '2025-06']);
        self::assertSame($file['stdout'], $month['stdout'], 'month form agrees with explicit bounds');

        // A lone FROM runs through today: June seed plus July, May excluded.
        $open = $this->runCli(['export', 'json', '2025-06']);
        self::assertStringContainsString('june-proj', $open['stdout']);
        self::assertStringContainsString('july-proj', $open['stdout']);
        self::assertStringNotContainsString('may-proj', $open['stdout']);

        // The sqlite leg answers the identical bytes for the identical rows.
        $sqliteDir = $this->dataDir . '-sqlite';
        mkdir($sqliteDir, 0755, true);
        $env = ['CANDY_CODETIME_DIR' => $sqliteDir];
        foreach ([['2025-05-31', 'may-proj'], ['2025-06-15', 'june-proj'], ['2025-07-01', 'july-proj']] as [$day, $project]) {
            $push = $this->runCli([
                '--backend=sqlite', 'push', $project, $project === 'june-proj' ? 'js' : 'php',
                '/srv/' . $project . '.php', '60',
                $project === 'june-proj' ? 'work,review' : '',
                '--time=' . strtotime($day . ' 12:00:00'),
            ], null, $env);
            self::assertSame(0, $push['exit'], $push['stderr']);
        }
        $sqlite = $this->runCli(['--backend=sqlite', 'export', 'json', '2025-06-01', '2025-06-30'], null, $env);
        self::assertSame(0, $sqlite['exit'], $sqlite['stderr']);
        self::assertSame($file['stdout'], $sqlite['stdout'], 'both backends agree on the window');
        self::assertStringContainsString('work', $sqlite['stdout'], 'the June row carries its tags');

        foreach (array_merge(glob($sqliteDir . '/*') ?: [], glob($sqliteDir . '/.*') ?: []) as $f) {
            if (is_file($f)) {
                unlink($f);
            }
        }
        @rmdir($sqliteDir);
    }

    public function testBadDatesAreRefusedByNameAndOversizedWindowsWithTheirs(): void
    {
        $this->seedWindowDays();
        foreach (['2024-13-01', 'garbage', '2025-06-31'] as $bad) {
            $res = $this->runCli(['export', 'json', $bad]);
            self::assertSame(1, $res['exit'], $bad);
            self::assertStringContainsString('bad date', $res['stderr']);
            self::assertStringContainsString($bad, $res['stderr']);
        }
        $backwards = $this->runCli(['export', 'json', '2025-07-01', '2025-06-01']);
        self::assertSame(1, $backwards['exit']);
        self::assertStringContainsString('bad date', $backwards['stderr']);

        $huge = $this->runCli(['export', 'json', '2000-01', '2026-12']);
        self::assertSame(1, $huge['exit'], $huge['stderr']);
        self::assertStringContainsString('spans more than 3660', $huge['stderr']);
    }

    public function testProjectAndTagFiltersKeepExactlyTheirRows(): void
    {
        $this->seedWindowDays();
        $project = $this->runCli(['export', 'json', '2025-05', '2025-07', '--project=june-proj']);
        self::assertSame(0, $project['exit'], $project['stderr']);
        self::assertStringContainsString('june-proj', $project['stdout']);
        self::assertStringNotContainsString('may-proj', $project['stdout']);
        self::assertStringNotContainsString('july-proj', $project['stdout']);

        $tagged = $this->runCli(['export', 'json', '2025-05', '2025-07', '--tag=work']);
        self::assertSame($project['stdout'], $tagged['stdout'], 'the only work-tagged row is the June one');

        $untagged = $this->runCli(['export', 'csv', '2025-05', '2025-07', '--tag=nope']);
        self::assertSame(0, $untagged['exit'], $untagged['stderr']);
        self::assertSame('time,project,language,file,duration,tags', trim($untagged['stdout']), 'header only');

        $empty = $this->runCli(['export', 'json', '--project=']);
        self::assertSame(1, $empty['exit'], $empty['stderr']);
        self::assertStringContainsString('needs a value', $empty['stderr']);
    }

    public function testGapsReadsTheSameWindowAndFilters(): void
    {
        $this->seedWindowDays();
        $june = $this->runCli(['gaps', '2025-06', '2025-06']);
        self::assertSame(0, $june['exit'], $june['stderr']);
        self::assertStringContainsString('No gaps', $june['stdout'], 'one row in the window has no neighbour');

        $span = $this->runCli(['gaps', '2025-05', '2025-07']);
        self::assertSame(0, $span['exit'], $span['stderr']);
        // Three in-window beats -> exactly the two adjacent-pair gaps.
        self::assertSame(2, substr_count($span['stdout'], chr(226) . chr(128) . chr(147)));
        self::assertStringContainsString('May 31', $span['stdout']);
        self::assertStringNotContainsString('Jun 15 00:01', substr($span['stdout'], 0, strpos($span['stdout'], 'Jun 15 00:01') ?: PHP_INT_MAX) , 'first gap is May-to-June');

        $tagged = $this->runCli(['gaps', '2025-05', '2025-07', '--tag=review']);
        self::assertSame(0, $tagged['exit'], $tagged['stderr']);
        self::assertStringContainsString('No gaps', $tagged['stdout'], 'one tagged row cannot open a gap');
    }

    // ---- CT-S39 (finding 059): the error-prefix policy.

    public function testAnOversizedAllowFileTakesTheSameConfigDoorWithTheAllowNoun(): void
    {
        $star = chr(42);
        file_put_contents($this->workDir . '/.sugartrackallow', str_repeat($star, IgnoreFile::MAX_IGNORE_BYTES + 1));
        $res = $this->runCli(['push', 'proj', 'php', $this->workDir . '/main.php']);
        self::assertSame(1, $res['exit'], $res['stderr']);
        self::assertStringContainsString('allow file', $res['stderr']);
        self::assertStringContainsString('over the', $res['stderr']);
        self::assertStringNotContainsString('storage error', $res['stderr']);
        self::assertSame(1, substr_count($res['stderr'], 'candy-codetime: '));
    }

    public function testTheBatchRowHitByARuleSizeRefusalIsNamedAndCounted(): void
    {
        $star = chr(42);
        file_put_contents($this->workDir . '/.sugartrackignore', str_repeat($star, IgnoreFile::MAX_IGNORE_BYTES + 1));
        $row = json_encode(['time' => time(), 'project' => 'p', 'language' => 'php', 'file' => $this->workDir . '/a.php', 'duration' => 60]);
        $res = $this->runCli(['push', '--'], $this->workDir, ['CANDY_CODETIME_DIR' => $this->dataDir], $row . "\n");
        self::assertSame(1, $res['exit'], $res['stderr']);
        self::assertStringContainsString('stdin line 1', $res['stderr']);
        self::assertStringContainsString('over the', $res['stderr']);
        self::assertStringNotContainsString('recorded', $res['stdout']);
    }

    public function testThrownStorageTextsCarryNoBrandAndTheEnvelopeAddsExactlyOne(): void
    {
        // A file that is not a database at all answers through the
        // storage-error envelope: brand once, message unbranded beneath it.
        $dbPath = $this->dataDir . '/candy-codetime.db';
        file_put_contents($dbPath, 'this is not a sqlite database at all');

        $res = $this->runCli(['--backend=sqlite', 'export', 'json', '3']);
        self::assertSame(1, $res['exit'], $res['stderr']);
        self::assertStringContainsString('candy-codetime: storage error: ', $res['stderr']);
        self::assertStringContainsString('is not a usable candy-codetime database', $res['stderr']);
        self::assertSame(1, substr_count($res['stderr'], 'candy-codetime: '), 'no doubled brand: ' . $res['stderr']);
    }

    public function testAPreRenameDefaultDirectoryIsMovedOnceAndReadThroughTheNewName(): void
    {
        $xdg = $this->dataDir . '-xdg';
        mkdir($xdg . '/sugar-tick', 0755, true);
        $day = date('Y-m-d', time() - 86400);
        $beat = json_encode([
            'time' => strtotime($day . ' 10:00:00'),
            'project' => 'old-tick',
            'language' => 'php',
            'file' => '/srv/tick/old.php',
            'duration' => 60,
            'tags' => [],
        ], JSON_THROW_ON_ERROR);
        file_put_contents($xdg . '/sugar-tick/' . $day . '.jsonl', $beat . "\n");

        $env = ['CANDY_CODETIME_DIR' => null, 'XDG_DATA_HOME' => $xdg];
        $res = $this->runCli(['export', 'json', '3'], null, $env);

        self::assertSame(0, $res['exit'], $res['stderr']);
        self::assertStringContainsString('moved ' . $xdg . '/sugar-tick -> ' . $xdg . '/candy-codetime', $res['stderr']);
        self::assertStringContainsString('old-tick', $res['stdout']);
        self::assertDirectoryDoesNotExist($xdg . '/sugar-tick');
        self::assertFileExists($xdg . '/candy-codetime/' . $day . '.jsonl');

        // A second launch has nothing to move and stays silent about migration.
        $again = $this->runCli(['export', 'json', '3'], null, $env);
        self::assertSame(0, $again['exit'], $again['stderr']);
        self::assertStringNotContainsString('moved ', $again['stderr']);

        foreach (glob($xdg . '/candy-codetime/*') ?: [] as $f) {
            unlink($f);
        }
        @rmdir($xdg . '/candy-codetime');
        @rmdir($xdg);
    }

    public function testTwinDataDirectoriesAreRefusedForMergingButNeverLeftUnannounced(): void
    {
        // CT-S55 (finding 070): migrate() refusing to fuse two histories is
        // the right law; the silence was the failure. Both trees planted ->
        // every launch names both paths on stderr and reads only the new one.
        $xdg = $this->dataDir . '-twin';
        mkdir($xdg . '/sugar-tick', 0755, true);
        mkdir($xdg . '/candy-codetime', 0755, true);
        $day = date('Y-m-d', time() - 86400);
        $row = static fn (string $project, string $file): string => json_encode([
            'time' => strtotime($day . ' 10:00:00'),
            'project' => $project,
            'language' => 'php',
            'file' => $file,
            'duration' => 60,
            'tags' => [],
        ], JSON_THROW_ON_ERROR) . "\n";
        file_put_contents($xdg . '/sugar-tick/' . $day . '.jsonl', $row('orphaned-old', '/srv/tick/old.php'));
        file_put_contents($xdg . '/candy-codetime/' . $day . '.jsonl', $row('live-new', '/srv/tick/new.php'));

        $env = ['CANDY_CODETIME_DIR' => null, 'XDG_DATA_HOME' => $xdg];
        $res = $this->runCli(['export', 'json', '3'], null, $env);

        self::assertSame(0, $res['exit'], $res['stderr']);
        self::assertStringContainsString($xdg . '/sugar-tick', $res['stderr']);
        self::assertStringContainsString($xdg . '/candy-codetime', $res['stderr']);
        self::assertStringContainsString('live-new', $res['stdout']);
        self::assertStringNotContainsString('orphaned-old', $res['stdout']);

        // Nothing was moved or merged: the orphan keeps its own file.
        self::assertFileExists($xdg . '/sugar-tick/' . $day . '.jsonl');

        foreach ([$xdg . '/sugar-tick', $xdg . '/candy-codetime'] as $dir) {
            foreach (glob($dir . '/*') ?: [] as $f) {
                unlink($f);
            }
            @rmdir($dir);
        }
        @rmdir($xdg);
    }

    public function testExportOfPoisonedLegacyDatabaseIsALineErrorNeverAFatal(): void
    {
        if (!extension_loaded('sqlite3')) {
            $this->markTestSkipped('sqlite3 extension not loaded');
        }
        // Poison the store the way the pre-fix lib itself did: raw bytes past
        // the bind legs, bypassing every validation added since.
        $db = new \SQLite3($this->dataDir . '/candy-codetime.db');
        $db->exec('CREATE TABLE heartbeats (id INTEGER PRIMARY KEY, time INTEGER, project TEXT, language TEXT, file TEXT, duration INTEGER, tags TEXT)');
        $stmt = $db->prepare('INSERT INTO heartbeats (time, project, language, file, duration, tags) VALUES (:t, :p, :l, :f, :d, :g)');
        $stmt->bindValue(':t', time() - 3600, SQLITE3_INTEGER);
        $stmt->bindValue(':p', "\xff\xfebad");
        $stmt->bindValue(':l', 'php');
        $stmt->bindValue(':f', 'src/x.php');
        $stmt->bindValue(':d', 60, SQLITE3_INTEGER);
        $stmt->bindValue(':g', '[]');
        $stmt->execute();
        $db->close();

        $res = $this->runCli(['--backend=sqlite', 'export', 'json', '30']);
        $this->assertNotSame(255, $res['exit'], 'a poisoned row must never surface as a bare PHP fatal');
        $this->assertSame(1, $res['exit'], $res['stdout'] . $res['stderr']);
        $this->assertStringContainsString('storage error', $res['stderr']);
        $this->assertSame(1, substr_count($res['stderr'], "\n"), 'exactly one error line: ' . $res['stderr']);
        $this->assertSame('', $res['stdout'], 'a failed export writes no partial payload');
    }

    public function testAnyCommandLaunchSweepsLoosePluginMintedFilesPrivate(): void
    {
        $dayFile = $this->dataDir . '/' . date('Y-m-d') . '.jsonl';
        file_put_contents($dayFile, '{"time":' . (time() - 60) . ',"project":"p","language":"php","file":"f.php","duration":60,"tags":[]}' . "\n");
        chmod($this->dataDir, 0o755);
        chmod($dayFile, 0o644);

        $res = $this->runCli(['export', 'csv', '1']);
        $this->assertSame(0, $res['exit'], $res['stdout'] . $res['stderr']);
        clearstatcache();
        $this->assertSame(0o600, fileperms($dayFile) & 0o777, 'a read-only launch must heal plugin-minted modes');
        $this->assertSame(0o700, fileperms($this->dataDir) & 0o777);
    }

    /**
     * CT-S08: `milestone add` from a file-backend session force-creates the
     * sqlite database (milestones have no file store). In a dir that already
     * holds JSONL history that creation must be ANNOUNCED on stderr before it
     * happens - a later bare command would otherwise auto-select the new,
     * empty sqlite store and read the file history as if it were gone. Once
     * the db exists (or the user asked for sqlite) the notice is silent.
     */
    public function testMilestoneAddIntoAFileOnlyDirNoticesBeforeCreatingTheDatabase(): void
    {
        if (!extension_loaded('sqlite3')) {
            $this->markTestSkipped('sqlite3 extension not loaded');
        }

        $push = $this->runCli(['push', 'proj', 'php', 'a.php', '60']);
        $this->assertSame(0, $push['exit'], $push['stderr']);

        $db = $this->dataDir . '/candy-codetime.db';
        $add = $this->runCli(['milestone', 'add', 'v1']);
        $this->assertSame(0, $add['exit'], $add['stderr']);
        $this->assertStringContainsString('saved in the sqlite backend', $add['stderr']);
        $this->assertStringContainsString('v1', $add['stderr']);
        $this->assertFileExists($db);

        // Second add: the db is no longer news, no second notice.
        $again = $this->runCli(['milestone', 'add', 'v2']);
        $this->assertSame(0, $again['exit'], $again['stderr']);
        $this->assertStringNotContainsString('saved in the sqlite backend', $again['stderr']);

        // Explicit opt-in: nothing to announce.
        $chosen = $this->runCli(['--backend=sqlite', 'milestone', 'add', 'v3']);
        $this->assertSame(0, $chosen['exit'], $chosen['stderr']);
        $this->assertStringNotContainsString('saved in the sqlite backend', $chosen['stderr']);
    }

    /**
     * CT-S08: an empty dir (no file history) also needs no notice - there is
     * no other store to lose sight of.
     */
    public function testMilestoneAddIntoAnEmptyDirCreatesTheDatabaseQuietly(): void
    {
        if (!extension_loaded('sqlite3')) {
            $this->markTestSkipped('sqlite3 extension not loaded');
        }
        $add = $this->runCli(['milestone', 'add', 'v1']);
        $this->assertSame(0, $add['exit'], $add['stderr']);
        $this->assertStringNotContainsString('saved in the sqlite backend', $add['stderr']);
        $this->assertFileExists($this->dataDir . '/candy-codetime.db');
    }

    public function testAPushWithEmptyNamedFieldsIsRefusedRatherThanStored(): void
    {
        // CT-S15: an empty typed argument gets its own one-line refusal —
        // no door stores a ghost beat with a blank name.
        $res = $this->runCli(['push', '', '', '', '5']);
        $this->assertSame(1, $res['exit']);
        $this->assertStringContainsString('must not be empty', $res['stderr']);
        $this->assertSame([], glob($this->dataDir . '/*.jsonl'), 'nothing was stored');
    }

    public function testStdinRowsWithoutATimeAreStampedAtCapture(): void
    {
        // CT-S15: the wall-clock fabrication lives at the capture door only,
        // which is exactly the contract the README states for push --.
        $res = $this->runCli(['push', '--'], null, [], json_encode(['project' => 'cap', 'language' => 'php', 'file' => '/srv/cap.php']) . "\n");
        $this->assertSame(0, $res['exit'], $res['stderr']);
        $day = $this->dataDir . '/' . date('Y-m-d') . '.jsonl';
        $this->assertFileExists($day);
        $row = json_decode(trim(explode("\n", (string) file_get_contents($day))[0]), true);
        $this->assertSame('cap', $row['project']);
        $this->assertEqualsWithDelta(time(), (int) $row['time'], 60, 'stamped at the moment it was read in');
    }

    public function testPushCarriesATagListIntoTheFileBackendAndEveryExportShowsIt(): void
    {
        // CT-S29: the typed door gains the last positional rung — a comma-list
        // the store and exporters already knew how to carry.
        $res = $this->runCli(
            ['push', 'proj', 'php', '/x/a.php', '60', 'work,side project, x ,'],
            null,
            ['CANDY_CODETIME_DIR' => $this->dataDir],
        );
        self::assertSame(0, $res['exit'], $res['stderr']);

        $res = $this->runCli(
            ['--backend=file', 'export', 'json', '2'],
            null,
            ['CANDY_CODETIME_DIR' => $this->dataDir],
        );
        $rows = json_decode($res['stdout'], true);
        self::assertIsArray($rows);
        self::assertSame(['work', 'side project', 'x'], $rows[0]['tags']);

        $res = $this->runCli(
            ['--backend=file', 'export', 'csv', '2'],
            null,
            ['CANDY_CODETIME_DIR' => $this->dataDir],
        );
        self::assertStringContainsString('"work,side project,x"', $res['stdout']);
    }

    public function testPushTagsReachTheSqliteDoorAsWell(): void
    {
        $res = $this->runCli(
            ['--backend=sqlite', 'push', 'proj', 'php', '/x/b.php', '60', 'learning'],
            null,
            ['CANDY_CODETIME_DIR' => $this->dataDir],
        );
        self::assertSame(0, $res['exit'], $res['stderr']);

        $res = $this->runCli(
            ['--backend=sqlite', 'export', 'json', '2'],
            null,
            ['CANDY_CODETIME_DIR' => $this->dataDir],
        );
        $rows = json_decode($res['stdout'], true);
        self::assertIsArray($rows);
        self::assertSame(['learning'], $rows[0]['tags']);
    }

    public function testPushWithoutTheTagsRungStoresAnEmptyList(): void
    {
        $res = $this->runCli(
            ['push', 'proj', 'php', '/x/c.php', '60'],
            null,
            ['CANDY_CODETIME_DIR' => $this->dataDir],
        );
        self::assertSame(0, $res['exit'], $res['stderr']);

        $res = $this->runCli(
            ['--backend=file', 'export', 'json', '2'],
            null,
            ['CANDY_CODETIME_DIR' => $this->dataDir],
        );
        $rows = json_decode($res['stdout'], true);
        self::assertIsArray($rows);
        self::assertSame([], $rows[0]['tags']);
    }

    public function testAGarbageGoalIsRefusedLikeEveryOtherPreference(): void
    {
        $res = $this->runCli(['export', 'csv'], null, ['CANDY_CODETIME_GOAL' => 'banana']);
        $this->assertSame(1, $res['exit']);
        $this->assertStringContainsString('CANDY_CODETIME_GOAL', $res['stderr']);
        $this->assertStringContainsString('banana', $res['stderr']);
        $this->assertSame('', $res['stdout']);

        $res = $this->runCli(['export', 'csv'], null, ['CANDY_CODETIME_GOAL' => '0']);
        $this->assertSame(1, $res['exit']);
    }

    public function testAWholeHoursGoalPassesTheDoorAndPaintsNothingElse(): void
    {
        $this->runCli(['push', 'goalproj', 'php', '/x/a.php', '60'], null, ['CANDY_CODETIME_DIR' => $this->dataDir]);
        $res = $this->runCli(['export', 'csv'], null, [
            'CANDY_CODETIME_DIR' => $this->dataDir,
            'CANDY_CODETIME_GOAL' => '6h',
        ]);
        $this->assertSame(0, $res['exit']);
        $this->assertStringContainsString('goalproj', $res['stdout']);
        $this->assertSame('', $res['stderr']);
    }

    private function removeTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (array_merge(glob($dir . '/*') ?: [], glob($dir . '/.*') ?: []) as $child) {
            if ($child === $dir . '/.' || $child === $dir . '/..') {
                continue;
            }
            is_dir($child) && !is_link($child) ? $this->removeTree($child) : @unlink($child);
        }
        @rmdir($dir);
    }

    public function testPushAutoDetectsProjectAndLanguageInsideAGitRepo(): void
    {
        $repo = $this->workDir . '/myrepo';
        mkdir($repo . '/.git', 0700, true);
        mkdir($repo . '/src', 0700, true);
        file_put_contents($repo . '/src/main.php', "<?php\n");

        $res = $this->runCli(['push', 'src/main.php', '60'], $repo, ['CANDY_CODETIME_DIR' => $this->dataDir]);
        $this->assertSame(0, $res['exit']);
        $this->assertStringContainsString('recorded 60s of myrepo (php)', $res['stdout']);

        $dump = $this->runCli(['export', 'json'], $repo, ['CANDY_CODETIME_DIR' => $this->dataDir]);
        $rows = json_decode($dump['stdout'], true);
        $this->assertSame('myrepo', $rows[0]['project']);
        $this->assertSame('php', $rows[0]['language']);
        $this->assertSame('src/main.php', $rows[0]['file']);
        $this->removeTree($repo);
    }

    public function testExplicitSlotsOutrankTheDetectors(): void
    {
        $repo = $this->workDir . '/myrepo';
        mkdir($repo . '/.git', 0700, true);
        file_put_contents($repo . '/a.py', "x\n");

        $res = $this->runCli(['push', 'chosen', 'custom', 'a.py', '30'], $repo, ['CANDY_CODETIME_DIR' => $this->dataDir]);
        $this->assertSame(0, $res['exit']);
        $this->assertStringContainsString('recorded 30s of chosen (custom)', $res['stdout']);
        $this->removeTree($repo);
    }

    public function testAPathShapedShortFormCarriesDurationAndTags(): void
    {
        file_put_contents($this->workDir . '/notes.md', "# hi\n");
        $res = $this->runCli(['push', 'notes.md', '120', 'reading,fun'], $this->workDir, ['CANDY_CODETIME_DIR' => $this->dataDir]);
        $this->assertSame(0, $res['exit']);
        $dump = $this->runCli(['export', 'json'], null, ['CANDY_CODETIME_DIR' => $this->dataDir]);
        $rows = json_decode($dump['stdout'], true);
        $this->assertSame('markdown', $rows[0]['language']);
        $this->assertSame([120], [$rows[0]['duration']]);
        $this->assertSame(['reading', 'fun'], $rows[0]['tags']);
    }

    public function testAnUnresolvableShortFormFilesUnderUnknownInsteadOfGuessing(): void
    {
        $res = $this->runCli(['push', $this->workDir . '/x/q.zzz'], null, ['CANDY_CODETIME_DIR' => $this->dataDir]);
        $this->assertSame(0, $res['exit']);
        // The walk stops above 'x' (the only directory in the path that is
        // not shared geography); language stays unknown, never invented.
        $this->assertStringContainsString(' (unknown)', $res['stdout']);
    }

    public function testTheTwoSlotTypoStillHitsTheMissingArgsDoorNotTheDetector(): void
    {
        // 'proj 60' does not look like a path, so it stays on the explicit
        // ladder — where the missing file is named, not invented.
        $res = $this->runCli(['push', 'proj', '60'], null, ['CANDY_CODETIME_DIR' => $this->dataDir]);
        $this->assertSame(1, $res['exit']);
        $this->assertStringContainsString('candy-codetime push', $res['stderr']);
        $this->assertStringContainsString('[<project> <language>] <file>', $res['stderr']);
    }

    /**
     * CT-S34 doors: junk theme names are refused everywhere (equals and env
     * forms), the refusal names every acceptable choice, and a valid theme
     * rides the global scanner without disturbing headless commands.
     */
    public function testTheThemeDoorRefusesJunkAndAcceptsNamesThroughTheGlobalScanner(): void
    {
        $res = $this->runCli(['--theme=poster', 'export', 'csv'], null, ['CANDY_CODETIME_DIR' => $this->dataDir]);
        $this->assertSame(1, $res['exit']);
        $this->assertStringContainsString('theme must be one of', $res['stderr']);
        $this->assertStringContainsString('high-contrast', $res['stderr']);
        $this->assertSame('', $res['stdout']);

        $res = $this->runCli(['export', 'csv'], null, ['CANDY_CODETIME_DIR' => $this->dataDir, 'CANDY_CODETIME_THEME' => 'poster']);
        $this->assertSame(1, $res['exit']);

        $res = $this->runCli(['--theme', 'light', 'export', 'csv'], null, ['CANDY_CODETIME_DIR' => $this->dataDir]);
        $this->assertSame(0, $res['exit']);
    }

    // CT-S42: the forget door through the CLI.

    public function testForgetDryRunCountsBothStoresAndChangesNothing(): void
    {
        $env = ['CANDY_CODETIME_DIR' => $this->dataDir];
        $this->assertSame(0, $this->runCli(['push', 'secret', 'php', '/home/dev/a.php', '60'], null, $env)['exit']);
        $this->assertSame(0, $this->runCli(['--backend=sqlite', 'push', 'secret', 'php', '/home/dev/b.php', '60'], null, $env)['exit']);
        $this->assertSame(0, $this->runCli(['push', 'public', 'php', '/home/dev/c.php', '60'], null, $env)['exit']);

        $result = $this->runCli(['--project=secret', 'forget'], null, $env);

        $this->assertSame(0, $result['exit']);
        $this->assertStringContainsString('forget: 1 matching beats in the day files', $result['stdout']);
        $this->assertStringContainsString('forget: 1 matching beats in the sqlite database', $result['stdout']);
        $this->assertStringContainsString('dry run', $result['stdout']);
        // Nothing left yet, from either store.
        $fileExport = $this->runCli(['--backend=file', 'export', 'json', '30'], null, $env)['stdout'];
        $dbExport = $this->runCli(['--backend=sqlite', 'export', 'json', '30'], null, $env)['stdout'];
        $this->assertStringContainsString('secret', $fileExport);
        $this->assertStringContainsString('secret', $dbExport);
    }

    public function testForgetApplyRemovesFromBothStoresAndKeepsSurvivorsByteIntact(): void
    {
        $env = ['CANDY_CODETIME_DIR' => $this->dataDir];
        $this->assertSame(0, $this->runCli(['push', 'secret', 'php', '/home/dev/a.php', '60'], null, $env)['exit']);
        $this->assertSame(0, $this->runCli(['--backend=sqlite', 'push', 'secret', 'php', '/home/dev/b.php', '60'], null, $env)['exit']);
        $garbage = 'this line is not json at all';
        $dayFile = $this->dataDir . '/' . date('Y-m-d') . '.jsonl';
        file_put_contents($dayFile, $garbage . "\n", FILE_APPEND);

        $result = $this->runCli(['--project=secret', 'forget', '--apply'], null, $env);

        $this->assertSame(0, $result['exit']);
        $this->assertStringContainsString('forget: removed 1 beats from the day files and 1 from the database', $result['stdout']);
        $this->assertStringNotContainsString('secret', $this->runCli(['--backend=file', 'export', 'json', '30'], null, $env)['stdout']);
        $this->assertStringNotContainsString('secret', $this->runCli(['--backend=sqlite', 'export', 'json', '30'], null, $env)['stdout']);
        $this->assertStringContainsString($garbage, (string) file_get_contents($dayFile), 'the unparseable line survives verbatim');
    }

    public function testForgetWithoutAFilterIsRefusedAndUsageIsShown(): void
    {
        $result = $this->runCli(['forget'], null, ['CANDY_CODETIME_DIR' => $this->dataDir]);

        $this->assertSame(1, $result['exit']);
        $this->assertStringContainsString('forget needs at least one', $result['stderr']);
        $this->assertStringContainsString('refusing to wipe everything', $result['stderr']);
        $this->assertStringContainsString('Usage: candy-codetime forget', $result['stdout']);
    }

    public function testForgetRefusesAnEmptyFilterValue(): void
    {
        $result = $this->runCli(['forget', '--file-prefix='], null, ['CANDY_CODETIME_DIR' => $this->dataDir]);

        $this->assertSame(1, $result['exit']);
        $this->assertStringContainsString('--file-prefix', $result['stderr']);
        $this->assertStringContainsString('needs a value', $result['stderr']);
    }

    // candy-codetime-STEP-04: the apply leg runs the database first, and a
    // throw on either leg names which store completed and which did NOT.

    public function testForgetApplyReportsTheDatabaseRefusedAndFilesUntouched(): void
    {
        $env = ['CANDY_CODETIME_DIR' => $this->dataDir];
        $this->assertSame(0, $this->runCli(['push', 'secret', 'php', '/home/dev/a.php', '60'], null, $env)['exit']);
        $this->assertSame(0, $this->runCli(['--backend=sqlite', 'push', 'secret', 'php', '/home/dev/b.php', '60'], null, $env)['exit']);
        // Plant a refusal on the delete itself: the count SELECTs ride on,
        // only the apply leg's DELETE trips. (A read-only db file cannot be
        // planted - enforcePrivateModes chmods it back at bin startup.)
        $db = new \SQLite3($this->dataDir . '/candy-codetime.db');
        $db->exec("CREATE TRIGGER ct04_refuse BEFORE DELETE ON heartbeats BEGIN SELECT RAISE(ABORT, 'planted-forget-refusal'); END;");
        $db->close();

        $result = $this->runCli(['--project=secret', 'forget', '--apply'], null, $env);

        $this->assertSame(1, $result['exit']);
        $this->assertStringContainsString('forget: the database was NOT forgotten and the day files were left untouched', $result['stderr']);
        $this->assertStringContainsString('planted-forget-refusal', $result['stderr']);
        $this->assertStringContainsString('secret', $this->runCli(['--backend=file', 'export', 'json', '30'], null, $env)['stdout']);
        $this->assertStringContainsString('secret', $this->runCli(['--backend=sqlite', 'export', 'json', '30'], null, $env)['stdout']);
    }

    public function testForgetApplyReportsTheDatabaseForgottenAndFilesUnrewritten(): void
    {
        $env = ['CANDY_CODETIME_DIR' => $this->dataDir];
        $this->assertSame(0, $this->runCli(['push', 'secret', 'php', '/home/dev/a.php', '60'], null, $env)['exit']);
        $this->assertSame(0, $this->runCli(['push', 'public', 'php', '/home/dev/c.php', '60'], null, $env)['exit']);
        $this->assertSame(0, $this->runCli(['--backend=sqlite', 'push', 'secret', 'php', '/home/dev/b.php', '60'], null, $env)['exit']);
        // Force the file rewrite to die at the stage-open: Store::forget
        // writes a sibling .forget.tmp first, so planting that name as a
        // directory makes the fopen('x') throw. The survivor line keeps the
        // rewrite branch alive (an all-dropped file would unlink instead).
        $dayFile = $this->dataDir . '/' . date('Y-m-d') . '.jsonl';
        $blocker = $dayFile . '.forget.tmp';
        $this->assertTrue(mkdir($blocker));

        try {
            $result = $this->runCli(['--project=secret', 'forget', '--apply'], null, $env);
        } finally {
            rmdir($blocker);
        }

        $this->assertSame(1, $result['exit']);
        $this->assertStringContainsString('forget: the database was forgotten, but the day files were NOT fully rewritten', $result['stderr']);
        // Strictly-better partial: the forgotten beats are gone from the
        // database while the day file still holds them untouched.
        $dbExport = $this->runCli(['--backend=sqlite', 'export', 'json', '30'], null, $env)['stdout'];
        $this->assertStringNotContainsString('secret', $dbExport);
        $this->assertStringNotContainsString('b.php', $dbExport);
        $this->assertStringContainsString('/home/dev/a.php', (string) file_get_contents($dayFile));
    }

    public function testForgetApplyWithNoDatabaseStillReportsTheBothCountsLine(): void
    {
        $env = ['CANDY_CODETIME_DIR' => $this->dataDir];
        $this->assertSame(0, $this->runCli(['push', 'secret', 'php', '/home/dev/a.php', '60'], null, $env)['exit']);

        $result = $this->runCli(['--project=secret', 'forget', '--apply'], null, $env);

        $this->assertSame(0, $result['exit']);
        $this->assertStringContainsString('forget: removed 1 beats from the day files and 0 from the database', $result['stdout']);
        $this->assertStringNotContainsString('secret', $this->runCli(['--backend=file', 'export', 'json', '30'], null, $env)['stdout']);
    }

    public function testForgetApplyWithNoDatabaseReportsFilesNotRewritten(): void
    {
        $env = ['CANDY_CODETIME_DIR' => $this->dataDir];
        $this->assertSame(0, $this->runCli(['push', 'secret', 'php', '/home/dev/a.php', '60'], null, $env)['exit']);
        $this->assertSame(0, $this->runCli(['push', 'public', 'php', '/home/dev/c.php', '60'], null, $env)['exit']);
        $dayFile = $this->dataDir . '/' . date('Y-m-d') . '.jsonl';
        $blocker = $dayFile . '.forget.tmp';
        $this->assertTrue(mkdir($blocker));

        try {
            $result = $this->runCli(['--project=secret', 'forget', '--apply'], null, $env);
        } finally {
            rmdir($blocker);
        }

        $this->assertSame(1, $result['exit']);
        $this->assertStringContainsString('forget: the day files were NOT fully rewritten', $result['stderr']);
        $this->assertStringNotContainsString('the database was forgotten', $result['stderr']);
    }

    public function testTheForgetApplyLegRunsTheDatabaseLegLexicallyFirst(): void
    {
        $bin = (string) file_get_contents(dirname(__DIR__) . '/bin/candy-codetime');
        $dbLeg = strpos($bin, '$sqlite()->forget($forgetProject');
        $fileLeg = strpos($bin, '$store->forget($drops)');

        $this->assertNotFalse($dbLeg);
        $this->assertNotFalse($fileLeg);
        $this->assertLessThan($fileLeg, $dbLeg, 'STEP-04: the database leg must run before the file rewrite');
    }

    // CT-S43 (finding 067): the gap threshold is a reachable knob, refused
    // like every other numeric option when junked.
    public function testTheMinSecondsKnobRaisesTheGapThresholdAndJunkIsRefused(): void
    {
        $this->seedWindowDays();

        $default = $this->runCli(['gaps', '2025-05', '2025-07']);
        self::assertSame(0, $default['exit'], $default['stderr']);
        self::assertSame(2, substr_count($default['stdout'], chr(226) . chr(128) . chr(147)), 'the 300 s default sees both stretches');

        $raised = $this->runCli(['gaps', '2025-05', '2025-07', '--min=999999999']);
        self::assertSame(0, $raised['exit'], $raised['stderr']);
        self::assertStringContainsString('No gaps', $raised['stdout'], 'a threshold past every stretch hides them all');

        $junk = $this->runCli(['gaps', '2025-05', '2025-07', '--min=lunch']);
        self::assertSame(1, $junk['exit'], $junk['stdout'] . $junk['stderr']);
        self::assertStringContainsString('whole number of seconds', $junk['stderr']);
        self::assertStringContainsString('lunch', $junk['stderr']);
        self::assertSame('', $junk['stdout'], 'a refused threshold prints no report');

        $empty = $this->runCli(['gaps', '--min=']);
        self::assertSame(1, $empty['exit']);
        self::assertStringContainsString('needs a value', $empty['stderr']);
    }

    public function testGapsOnAnEmptyStoreSaysThereIsNoDataNotThatAllIsWell(): void
    {
        $res = $this->runCli(['gaps']);
        $this->assertSame(0, $res['exit'], $res['stderr']);
        $this->assertStringContainsString('no tracked data', $res['stdout']);
        $this->assertStringNotContainsString('No gaps', $res['stdout'], 'absence must not answer as reassurance');

        $push = $this->runCli(['push', 'proj', 'php', '/x/a.php', '60']);
        $this->assertSame(0, $push['exit'], $push['stdout'] . $push['stderr']);
        $after = $this->runCli(['gaps']);
        $this->assertSame(0, $after['exit'], $after['stderr']);
        $this->assertStringContainsString('No gaps', $after['stdout'], 'a tracked window with no gap keeps the old line');
    }

    // CT-S54 (finding 068): the headless digest — badge and cron users get
    // one command instead of re-implementing Stats in awk.

    public function testTheSummaryDigestFoldsTheWindowThroughStatsForBothBackendsOfText(): void
    {
        $this->seedWindowDays();
        $res = $this->runCli(['summary', '2025-06-01', '2025-06-30']);
        $this->assertSame(0, $res['exit'], $res['stderr']);
        $dash = chr(226) . chr(128) . chr(147);
        $this->assertStringContainsString('summary: 2025-06-01 ' . $dash . ' 2025-06-30', $res['stdout']);
        $this->assertStringContainsString('total: 0h 01m', $res['stdout']);
        $this->assertStringContainsString('by project:', $res['stdout']);
        $this->assertStringContainsString('  june-proj  0h 01m', $res['stdout']);
        $this->assertStringContainsString('by language:', $res['stdout']);
        $this->assertStringContainsString('  js  0h 01m', $res['stdout']);
        $this->assertStringNotContainsString('may-proj', $res['stdout'], 'the dated window must bound the digest');
        $this->assertStringNotContainsString('july-proj', $res['stdout']);
    }

    public function testTheSummaryMarkdownFormatAnswersWithHeadingsAndBullets(): void
    {
        $this->seedWindowDays();
        $res = $this->runCli(['summary', '2025-06-01', '2025-06-30', '--format=md']);
        $this->assertSame(0, $res['exit'], $res['stderr']);
        $dash = chr(226) . chr(128) . chr(147);
        $this->assertStringContainsString('### Coding time (2025-06-01 ' . $dash . ' 2025-06-30)', $res['stdout']);
        $this->assertStringContainsString('**Total: 0h 01m**', $res['stdout']);
        $this->assertStringContainsString('- june-proj: 0h 01m', $res['stdout']);
        $this->assertStringContainsString('#### By language', $res['stdout']);
        $this->assertStringContainsString('- js: 0h 01m', $res['stdout']);
    }

    public function testTheSummaryOnAnEmptyStoreSaysThereIsNoData(): void
    {
        $res = $this->runCli(['summary']);
        $this->assertSame(0, $res['exit'], $res['stderr']);
        $this->assertStringContainsString('no tracked data', $res['stdout']);
        $this->assertStringNotContainsString('by project', $res['stdout']);
    }

    public function testTheSummaryFormatDoorRefusesJunkWithoutPrinting(): void
    {
        $this->seedWindowDays();
        $res = $this->runCli(['summary', '--format=lunch']);
        $this->assertSame(1, $res['exit']);
        $this->assertStringContainsString('--format must be text or md', $res['stderr']);
        $this->assertSame('', $res['stdout']);
    }

    public function testTheSummaryHonoursTheProjectFilterAcrossWindowedRows(): void
    {
        $this->seedWindowDays();
        $res = $this->runCli(['summary', '2025-05-01', '2025-07-31', '--project=june-proj']);
        $this->assertSame(0, $res['exit'], $res['stderr']);
        $this->assertStringContainsString('  june-proj  0h 01m', $res['stdout']);
        $this->assertStringNotContainsString('may-proj', $res['stdout']);
        $this->assertStringNotContainsString('july-proj', $res['stdout']);
    }
    public function testAHomelessEnvironmentIsRefusedInsteadOfWritingNextToTheCwd(): void
    {
        $res = $this->runCli(['push', 'proj', 'php', '/x/a.php', '60'], $this->workDir, [
            'CANDY_CODETIME_DIR' => null,
            'HOME' => null,
            'XDG_DATA_HOME' => null,
        ]);

        self::assertSame(1, $res['exit']);
        self::assertStringContainsString('CANDY_CODETIME_DIR', $res['stderr']);
        self::assertSame('', $res['stdout']);
        self::assertDirectoryDoesNotExist($this->workDir . '/.local');
    }

    public function testHelpStillAnswersWithoutAHome(): void
    {
        $res = $this->runCli(['help'], null, [
            'CANDY_CODETIME_DIR' => null,
            'HOME' => null,
            'XDG_DATA_HOME' => null,
        ]);

        self::assertSame(0, $res['exit']);
        self::assertStringContainsString('push', $res['stdout']);
    }

    public function testASetHomeStillResolvesTheDefaultDirectory(): void
    {
        $home = $this->dataDir . '-home';

        try {
            $res = $this->runCli(['push', 'proj', 'php', '/x/a.php', '60'], null, [
                'CANDY_CODETIME_DIR' => null,
                'HOME' => $home,
                'XDG_DATA_HOME' => null,
            ]);

            self::assertSame(0, $res['exit']);
            $dir = $home . '/.local/share/candy-codetime';
            self::assertFileExists($dir . '/' . date('Y-m-d') . '.jsonl');
            self::assertSame('700', substr(sprintf('%o', (int) fileperms($dir)), -3));
        } finally {
            if (is_dir($home)) {
                self::removeTree($home);
            }
        }
    }
}
