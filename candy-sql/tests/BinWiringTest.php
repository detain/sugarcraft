<?php

declare(strict_types=1);

namespace SugarCraft\Sql\Tests;

use PHPUnit\Framework\TestCase;

/**
 * The launcher is a script, so it cannot be included by tests (it runs the
 * program at include time). These pins read its source and assert the exact
 * wiring shapes that docs-review-1023 demanded: query history default-on
 * with an opt-out flag, the CANDY_SQL_PASS fallback, and a version string
 * that tracks the installed package instead of a hardcoded literal.
 */
final class BinWiringTest extends TestCase
{
    private const BIN_PATH = __DIR__ . '/../bin/candy-sql';

    private static function binSource(): string
    {
        $src = \file_get_contents(self::BIN_PATH);
        \assert(\is_string($src), 'the launcher must be readable');

        return $src;
    }

    public function testHistoryIsWiredDefaultOnWithOptOutFlags(): void
    {
        $src = self::binSource();

        $this->assertStringContainsString('App::start($database, $flavor, $historyRecorder)', $src);
        $this->assertStringContainsString('new HistoryRecorder(new SqliteHistoryStore($historyPath))', $src);
        $this->assertStringContainsString("'--no-history'", $src);
        $this->assertStringContainsString("'--history='", $src);
        $this->assertStringContainsString(".candy-sql/history.db", $src);
    }

    public function testPasswordFallsBackToEnvironment(): void
    {
        $src = self::binSource();

        $this->assertStringContainsString("getenv('CANDY_SQL_PASS')", $src);
        $this->assertStringContainsString("str_starts_with(\$arg, '--pass=')", $src);
    }

    public function testVersionComesFromComposerMetadata(): void
    {
        // 14a7e605a's law, kept through the phar fusion (DST-1): the answer
        // tracks the installed package through Composer, never a hardcoded
        // literal. The resolution now lives behind Version (the phar
        // precedence demanded a single fused seam), so the token pin follows
        // it — plus the bin must delegate, and no literal may resurface in
        // either file.
        $src = self::binSource();
        $versionSrc = \file_get_contents(__DIR__ . '/../src/Version.php');
        \assert(\is_string($versionSrc), 'the version resolver must be readable');

        $this->assertStringContainsString('Version::current()', $src);
        $this->assertStringContainsString('InstalledVersions::getPrettyVersion', $versionSrc);
        $this->assertStringNotContainsString('"candy-sql 1.0.0"', $src);
        $this->assertStringNotContainsString('1.0.0', $versionSrc);
    }

    public function testLauncherIsNotNamespaced(): void
    {
        $this->assertStringNotContainsString(
            'namespace SugarCraft\Sql\bin;',
            self::binSource(),
            'a script-only namespace was never loadable and misled the docs'
        );
    }

    /**
     * D-C11: launch-time refusals (bad driver, unparseable DSN, unwritable
     * history) used to die as raw PHP fatal traces — seven lines of stack
     * frames and exit 255. They now print one sanitized sentence to stderr
     * and exit 2. The pin drives the real launcher as a child process; an
     * unsupported driver fails at parse time, before any socket is opened,
     * so this stays hermetic (no live connection anywhere).
     */
    /** Run the real bin with argv (and optional env overrides) and capture (exit, stdout, stderr). */
    private function runBin(array $argv, ?array $env = null): array
    {
        $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $process = \proc_open(
            [\PHP_BINARY, self::BIN_PATH, ...$argv],
            $descriptors,
            $pipes,
            \dirname(self::BIN_PATH),
            $env,
        );
        $this->assertIsResource($process);
        \fclose($pipes[0]);
        $stdout = (string) \stream_get_contents($pipes[1]);
        $stderr = (string) \stream_get_contents($pipes[2]);
        \fclose($pipes[1]);
        \fclose($pipes[2]);

        return [\proc_close($process), $stdout, $stderr];
    }

    public function testHelpExitsZeroWithTheUsageScreen(): void
    {
        [$exit, $stdout] = $this->runBin(['--help']);
        $this->assertSame(0, $exit);
        $this->assertStringContainsString('candy-sql', $stdout);
        $this->assertStringContainsString('USAGE', $stdout);
    }

    public function testBareInvocationExitsTwoNotOne(): void
    {
        // mn-18 (2026-11-03): a bare launch printed usage but exited 0-era
        // 1; the help screen now advertises status 2 for bad invocations.
        [$exit, $stdout] = $this->runBin([]);
        $this->assertSame(2, $exit);
        $this->assertStringContainsString('USAGE', $stdout);
    }

    public function testLaunchFailureIsASingleLineAndExitCodeTwo(): void
    {
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $process = \proc_open(
            [\PHP_BINARY, self::BIN_PATH, 'oracle://nobody@localhost/none'],
            $descriptors,
            $pipes,
            \dirname(self::BIN_PATH),
        );
        $this->assertIsResource($process);
        \fclose($pipes[0]);
        $stdout = (string) \stream_get_contents($pipes[1]);
        $stderr = (string) \stream_get_contents($pipes[2]);
        \fclose($pipes[1]);
        \fclose($pipes[2]);
        $exit = \proc_close($process);

        $this->assertSame(2, $exit, 'launch refusals exit 2, never a 255 fatal');
        $this->assertSame('', $stdout);
        $this->assertStringContainsString('Unsupported driver', $stderr);
        $this->assertStringNotContainsString('Stack trace', $stderr);
        $this->assertStringNotContainsString('Fatal error', $stderr);
        // Exactly one line: the sanitized sentence, nothing else.
        $this->assertSame(1, \substr_count($stderr, "\n"));
    }

    // ── SQL-O02: saved connections ───────────────────────────────────────────

    /** @return array{0: string, 1: array<string,string>} tmp home + child env */
    private function isolatedHome(string $json = ''): array
    {
        $home = \sys_get_temp_dir() . '/cs-bin-' . \uniqid('', true);
        $configDir = $home . '/.config/candy-sql';
        \mkdir($configDir, 0700, true);
        if ($json !== '') {
            \file_put_contents($configDir . '/connections.json', $json);
            \chmod($configDir . '/connections.json', 0600);
        }
        $env = [
            'HOME' => $home,
            'XDG_CONFIG_HOME' => $home . '/.config',
            'PATH' => \getenv('PATH') ?: '/usr/bin:/bin',
        ];

        return [$home, $env];
    }

    private static function cleanIsolatedHome(string $home): void
    {
        @\unlink($home . '/.config/candy-sql/connections.json');
        @\rmdir($home . '/.config/candy-sql');
        @\rmdir($home . '/.config');
        @\rmdir($home);
    }

    public function testSavedConnectionWiringIsPresentInTheLauncher(): void
    {
        $src = self::binSource();

        $this->assertStringContainsString("'--connect='", $src);
        $this->assertStringContainsString('ConnectionPicker', $src);
        $this->assertStringContainsString('stream_isatty(STDOUT)', $src);
        // SQL-O05: the help prose now lives in lang/*.php, so the heading is
        // pinned on the rendered English screen, not on the launcher source.
        $this->assertStringContainsString('SAVED CONNECTIONS', $this->englishHelp());
    }

    /** The `--help` screen under a pinned English locale (the ambient LC_ALL must not leak in). */
    private function englishHelp(): string
    {
        [$exit, $stdout] = $this->runBin(['--help'], ['LC_ALL' => 'en_US.UTF-8', 'PATH' => (string) \getenv('PATH'), 'HOME' => \sys_get_temp_dir()]);
        $this->assertSame(0, $exit);

        return $stdout;
    }

    /** SQL-O05: every translated help section renders (no raw `help.*` key) in every shipped locale. */
    public function testHelpRendersEveryLocaleWithoutRawKeysAndKeepsFlagsLiteral(): void
    {
        foreach (\glob(__DIR__ . '/../lang/*.php') ?: [] as $file) {
            $code = \basename($file, '.php');
            [$exit, $stdout] = $this->runBin(['--help'], ['LC_ALL' => $code, 'PATH' => (string) \getenv('PATH'), 'HOME' => \sys_get_temp_dir()]);
            $this->assertSame(0, $exit, $code);
            $this->assertSame(0, \preg_match('~\bhelp\.(?:summary|usage|arguments|options|option_dsn|option_params|examples|saved_intro|saved_fields|editing|editing_readonly|history|history_flags|keyboard|see_also)\b~', $stdout), "{$code}: a raw help.* key leaked");
            foreach (['--connect=<name>', '--read-only', '--no-history', '--history=<path>', '"connections"', 'CANDY_SQL_PASS'] as $literal) {
                $this->assertStringContainsString($literal, $stdout, "{$code}: {$literal} must stay literal");
            }
        }
    }

    public function testConnectRefusesAnUnknownNameAndListsSavedOnes(): void
    {
        [$home, $env] = $this->isolatedHome(
            '{"connections": {"dev": {"driver": "mysql", "host": "h", "db": "d"}}}'
        );
        try {
            [$exit, $stdout, $stderr] = $this->runBin(['--connect=ghost'], $env);
            $this->assertSame(2, $exit);
            $this->assertSame('', $stdout);
            $this->assertStringContainsString("Unknown connection 'ghost'", $stderr);
            $this->assertStringContainsString('saved connections: dev', $stderr);
        } finally {
            $this->cleanIsolatedHome($home);
        }
    }

    public function testConnectCannotBeCombinedWithExplicitArgs(): void
    {
        [$home, $env] = $this->isolatedHome(
            '{"connections": {"dev": {"driver": "mysql", "host": "h", "db": "d"}}}'
        );
        try {
            [$exit, , $stderr] = $this->runBin(['--connect=dev', '--driver=pgsql'], $env);
            $this->assertSame(2, $exit);
            $this->assertStringContainsString('cannot be combined', $stderr);
        } finally {
            $this->cleanIsolatedHome($home);
        }
    }

    public function testConnectWithAMissingPasswordEnvVarRefusesByVariableName(): void
    {
        [$home, $env] = $this->isolatedHome(
            '{"connections": {"p": {"driver": "mysql", "host": "h", "db": "d", "pass-env": "CS_ABSENT_PW"}}}'
        );
        try {
            [$exit, , $stderr] = $this->runBin(['--connect=p'], $env);
            $this->assertSame(2, $exit);
            $this->assertStringContainsString('$CS_ABSENT_PW', $stderr);
            $this->assertStringContainsString('export it before dialing', $stderr);
        } finally {
            $this->cleanIsolatedHome($home);
        }
    }

    public function testPlaintextPassInFileRefusesTheLaunch(): void
    {
        [$home, $env] = $this->isolatedHome(
            '{"connections": {"p": {"driver": "mysql", "host": "h", "db": "d", "pass": "hunter2"}}}'
        );
        try {
            [$exit, , $stderr] = $this->runBin(['--connect=p'], $env);
            $this->assertSame(2, $exit);
            $this->assertStringContainsString("plaintext 'pass'", $stderr);
        } finally {
            $this->cleanIsolatedHome($home);
        }
    }

    public function testCorruptConnectionsFileRefusesNotFatals(): void
    {
        [$home, $env] = $this->isolatedHome('{"connections": {oops');
        try {
            [$exit, , $stderr] = $this->runBin(['--connect=anything'], $env);
            $this->assertSame(2, $exit);
            $this->assertStringContainsString('not valid JSON', $stderr);
            $this->assertStringNotContainsString('Fatal error', $stderr);
        } finally {
            $this->cleanIsolatedHome($home);
        }
    }

    public function testBareInvocationWithNoSavedConnectionsKeepsUsageExitTwo(): void
    {
        // Piped stdout is never a tty, so the picker gate must not open here —
        // the named exit-2 refusal stays the pipe contract (O02 carve-out).
        [$home, $env] = $this->isolatedHome();
        try {
            [$exit, $stdout,] = $this->runBin([], $env);
            $this->assertSame(2, $exit);
            $this->assertStringContainsString('USAGE', $stdout);
            $this->assertStringContainsString('connections.json', $stdout);
        } finally {
            $this->cleanIsolatedHome($home);
        }
    }

    // ── SQL-O17 / SQL-O18: non-tty contract + packaging trio ─────────────────

    public function testPipedLaunchWithADialableDsnRefusesZeroBytesOnStdout(): void
    {
        // once-021's probe: `--dsn=sqlite://:memory: </dev/null | cat` used
        // to stream alt-screen forever. Now: exit 2, empty stdout (not just
        // escape-free — the TUI never opens), and the line names both
        // escape hatches (pty and renderPlain).
        [$exit, $stdout, $stderr] = $this->runBin(['--dsn=sqlite://:memory:']);
        $this->assertSame(2, $exit);
        $this->assertSame('', $stdout, 'a piped launch must not emit a single byte from the TUI');
        $this->assertStringContainsString('interactive terminal', $stderr);
        $this->assertStringContainsString("renderPlain()", $stderr);
    }

    public function testInputRefusalsStillAnswerBeforeTheTerminalGate(): void
    {
        // Ordering contract (hermetic): the ghost-name refusal happens inside
        // buildDatabase, ahead of the gate, so a piped run still gets ITS
        // sentence — if the gate moved first, this flips.
        [$home, $env] = $this->isolatedHome(
            '{"connections": {"dev": {"driver": "mysql", "host": "h", "db": "d"}}}'
        );
        try {
            [$exit, , $stderr] = $this->runBin(['--connect=ghost'], $env);
            $this->assertSame(2, $exit);
            $this->assertStringContainsString("Unknown connection 'ghost'", $stderr);
            $this->assertStringNotContainsString('interactive terminal', $stderr);
        } finally {
            $this->cleanIsolatedHome($home);
        }
    }

    public function testMysqlBootGuardGrammarIsWiredInTheLauncher(): void
    {
        // SQL-O18 (once-042): the react/mysql float needs a loud answer at
        // launch. The fired leg cannot be exercised hermetically (the class
        // is installed here), so the wiring is byte-pinned and the guard is
        // proven by mutation.
        $src = self::binSource();
        $this->assertStringContainsString("class_exists('React\\Mysql\\MysqlClient')", $src);
        $this->assertStringContainsString('$database instanceof MysqlDatabase &&', $src);
    }

    public function testManifestCarriesThePackagingTrio(): void
    {
        // once-041 (house phpunit floor), once-023 (pcntl consequence made
        // declarable), and the deliberate untagged float staying on record.
        $manifest = \json_decode(
            (string) \file_get_contents(\dirname(self::BIN_PATH) . '/../composer.json'),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
        $this->assertIsArray($manifest);

        $this->assertSame('^10.5', $manifest['require-dev']['phpunit/phpunit']);
        $this->assertArrayHasKey('ext-pcntl', $manifest['suggest']);
        $this->assertStringContainsString('StatementTimeout', $manifest['suggest']['ext-pcntl']);
        $this->assertSame('0.7.x-dev', $manifest['require']['react/mysql']);
    }

    /**
     * A12 (AUD §5, the candy-sql half; §2 #27 covers candy-git-server only):
     * the README once said the query pane threads no cancel token and
     * Ctrl+C always quits. The App mints a
     * per-dispatch CancellationSource and Ctrl+C cancels while a leg is in
     * flight, so the README must state that and drop the stale claim.
     */
    public function testReadmeDescribesQueryPaneCancellationNotNoToken(): void
    {
        $readme = (string) \file_get_contents(\dirname(self::BIN_PATH) . '/../README.md');
        $app    = (string) \file_get_contents(\dirname(self::BIN_PATH) . '/../src/App.php');

        $this->assertStringNotContainsString('does not currently thread a', $readme);
        $this->assertStringNotContainsString('rather than cancelling the statement', $readme);
        $this->assertStringContainsString('threads its token into the connection', $readme);
        $this->assertStringContainsString('`Ctrl+C` quits the app only when nothing', $readme);

        // The `?` overlay swallows the next key (Esc and Ctrl+C alike) before
        // the cancel arm, so every surface that states the Esc/Ctrl+C scope
        // must name it: the cancel paragraph, the key table and checklist 1.
        $this->assertStringContainsString('the keyboard, or the `?` overlay is open (the next key, `Esc` included, only', $readme);
        $this->assertStringContainsString('answers `Esc` and `Ctrl+C` by cancelling the prepared run', $readme);
        $this->assertStringContainsString('an open admin page on the Admin pane or the `?` overlay holds the keyboard', $readme);
        $this->assertStringContainsString('(not while the `?` overlay is open, whose next key only closes it)', $readme);

        // Key-table step 3: the in-flight Esc is its own arm, not step 1's
        // Ctrl+C arm, and it yields to the open / filter, file and edit lines.
        $this->assertStringContainsString('The in-flight `Esc` cancel (SQL-O08, its own `Esc` arm in `App::update()`, not step 1\'s `Ctrl+C` arm) answers `Esc` before the pane chords do', $readme);
        $this->assertStringContainsString('unless an open `/` filter, file or edit line holds the keyboard', $readme);
        // The cancellation paragraph's Esc exceptions mirror the same yields.
        $this->assertStringContainsString('prompt, admin page on the Admin pane, `/` filter, export/import file or edit', $readme);

        // A superseded run is cancelled by both dispatch paths (query and
        // table-preview load), so the README must name both.
        $this->assertStringContainsString('A superseded run is cancelled when the next query or', $readme);
        $this->assertStringContainsString('table-preview load dispatches (both dispatch paths cancel the in-flight', $readme);
        // candy-sql-009: both cancel topologies ride ONE helper — four
        // call sites (two dispatch re-arms with the fresh source, two
        // user-chord re-arms to idle). The supersession-only
        // `cancelInFlightSilently()` shape is gone, so the user path can
        // no longer drift from the deadline path.
        $this->assertStringNotContainsString('cancelInFlightSilently', $app);
        $this->assertSame(4, \substr_count($app, 'cancelInFlightAndRearm(rearmWith:'));
        $this->assertSame(2, \substr_count($app, 'cancelInFlightAndRearm(rearmWith: null)'));

        $this->assertStringContainsString('CancellationSource::new()', $app);
        $this->assertStringContainsString('$source->token()', $app);
        $this->assertStringContainsString('if ($this->ui->helpOverlay && ', $app);
    }

    public function testReadmeDocumentsTheTerminalAndTimeoutContracts(): void
    {
        $readme = (string) \file_get_contents(\dirname(self::BIN_PATH) . '/../README.md');

        $this->assertStringContainsString('## Terminals and non-tty use', $readme);
        $this->assertStringContainsString('script -qec', $readme);
        $this->assertStringContainsString('NO_COLOR', $readme);
        $this->assertStringContainsString('ext-pcntl', $readme);
        $this->assertStringContainsString('class_exists', $readme);
    }

    /**
     * SQL-O03: --read-only is stripped before the connection parser sees it,
     * reaches the App, and the help screen documents both the edit chords and
     * the honest limit of the flag (it guards the grid, not Query-pane SQL).
     */
    public function testReadOnlyFlagIsWiredAndDocumented(): void
    {
        $src = self::binSource();
        $help = $this->englishHelp();

        $this->assertStringContainsString("in_array('--read-only', \$argv, true)", $src);
        $this->assertStringContainsString('->withReadOnly($readOnly)', $src);
        $this->assertStringContainsString('does not filter Query-pane statements', $help);
        $this->assertStringContainsString('e   edit the cell under the cursor', $help);
        $this->assertStringContainsString('Rows are addressed by their full PRIMARY KEY only', $help);
    }
}
