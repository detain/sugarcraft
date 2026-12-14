<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Tools\Sandbox;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Background\BackgroundSupervisor;
use SugarCraft\Code\Cli\Bootstrap;
use SugarCraft\Code\Cli\LaunchContext;
use SugarCraft\Code\Config\LayeredSettings;
use SugarCraft\Code\Config\Settings\SettingsSchema;
use SugarCraft\Code\Tests\Support\HomeSandboxTrait;
use SugarCraft\Code\Tools\Sandbox\Bubblewrap;
use SugarCraft\Code\Tools\Sandbox\EgressBridge;
use SugarCraft\Code\Tools\Sandbox\EgressProxyProcess;
use SugarCraft\Code\Tools\Sandbox\SandboxBackend;
use SugarCraft\Code\Tools\Sandbox\SandboxFactory;
use SugarCraft\Code\Tools\Sandbox\Seatbelt;

/**
 * C-TOOL-4.g: `bashSandbox: "allowlist"` and `sandboxAllowedDomains`.
 *
 * The jail's argv, the two backends' readings of the new word, the launch's
 * proxy lifecycle behind {@see Bootstrap::egressProxy()}, and the settings
 * row — pinned here as one family, because the mode's whole promise is the
 * chain setting → proxy → socket → bridge → 403, and a pin on any one link
 * alone would let the others drift silently.
 *
 * NO SKIPS ON PURPOSE on the live leg, in the house's
 * confines-or-refuses shape: a host where bwrap cannot start asserts the
 * refusal arm honestly; a host where it can must round-trip an allowed
 * request through the real proxy AND watch an unlisted host get the 403.
 * This box cannot start the full jail (unprivileged netns are restricted —
 * the documented fail-closed family), so locally the refusal arm is what
 * executes; the round-trip arm is the same code the plan's DoD names,
 * ungated, for capable hosts.
 */
final class EgressAllowlistModeTest extends TestCase
{
    use HomeSandboxTrait;

    private string $tmpDir;
    private string $root;
    private string $home;
    private string $configDir;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . '/allowlist_egress_' . getmypid() . '_' . uniqid('', true);
        $this->root = $this->tmpDir . '/repo';
        self::assertTrue(mkdir($this->root, 0700, true));
        $this->home = $this->tmpDir . '/home';
        $this->configDir = $this->home . '/.candy-code';
        self::assertTrue(mkdir($this->configDir, 0700, true));
        $real = realpath($this->root);
        self::assertIsString($real);
        $this->root = $real;

        $this->useHomeSandbox($this->home);
        Bootstrap::useConfigPath(null);
        Bootstrap::useProjectRootForSettings(null);
        LaunchContext::useEgressProxyForTesting(null, false);
    }

    protected function tearDown(): void
    {
        LaunchContext::stopEgressProxy();
        LaunchContext::useEgressProxyForTesting(null, false);
        Bootstrap::useConfigPath(null);
        Bootstrap::useProjectRootForSettings(null);
        $this->restoreHomeSandbox();

        if (!is_dir($this->tmpDir)) {
            return;
        }

        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->tmpDir, \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::UNIX_PATHS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($items as $item) {
            /** @var \SplFileInfo $item */
            @($item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname()));
        }
        @rmdir($this->tmpDir);
    }

    public function testTheModeVocabularyGainsAllowlist(): void
    {
        self::assertSame(['off', 'on', 'no-network', 'allowlist'], SandboxBackend::MODES);
        self::assertSame('allowlist', Bubblewrap::fromSetting('allowlist')?->mode());
        // macOS reads the word as no-network and SAYS so — the point of the
        // follow-up note is that a Mac user is not silently on a broken jail.
        self::assertSame(SandboxBackend::MODE_NO_NETWORK, Seatbelt::fromSetting('allowlist')?->mode());
        self::assertStringContainsString(
            'loopback-port arm is a tracked follow-up',
            Seatbelt::fromSetting('allowlist')?->describe($this->root) ?? '',
        );
    }

    public function testTheAllowlistArgvCarriesSocketBindProxyEnvAndBridgeTail(): void
    {
        $jail = Bubblewrap::fromSetting('allowlist')->withEgress('/host-side/sock.s', ['egress.example.test']);
        $argv = $jail->argv($this->root);

        self::assertNotContains('--share-net', $argv, 'allowlist must never re-share the network');

        $bindAt = self::indexOfArm($argv, '--bind', '/host-side/sock.s', Bubblewrap::JAIL_EGRESS_SOCKET);
        $tmpfsAt = self::indexOfArm($argv, '--tmpfs', '/tmp');
        self::assertGreaterThan(-1, $bindAt);
        self::assertGreaterThan($tmpfsAt, $bindAt, 'the proxy socket bind must land AFTER --tmpfs /tmp, or the tmpfs erases it');

        $proxyUrl = 'http://127.0.0.1:' . EgressBridge::JAIL_TCP_PORT;
        foreach (['HTTP_PROXY', 'HTTPS_PROXY', 'http_proxy', 'https_proxy'] as $name) {
            self::assertGreaterThan(
                -1,
                self::indexOfArm($argv, '--setenv', $name, $proxyUrl),
                "{$name} must point jailed clients at the bridge port",
            );
        }

        self::assertGreaterThan(
            -1,
            self::indexOfArm($argv, '--setenv', 'NO_PROXY', 'localhost,127.0.0.1'),
            'loopback self-calls must keep working inside the jail',
        );

        $tail = [PHP_BINARY, '-r', EgressBridge::stub(BackgroundSupervisor::autoloadPath()), '--', Bubblewrap::JAIL_EGRESS_SOCKET, (string) EgressBridge::JAIL_TCP_PORT, '--'];
        $argvTail = array_slice($argv, count($argv) - count($tail));
        self::assertSame($tail, $argvTail, 'the bridge is the jail\'s first program, in-jail socket name and fixed port, then -- for the command');
        self::assertSame('--', $argv[count($argv) - count($tail) - 1], 'the bridge tail sits after bwrap\'s own --');
        $stubAt = count($argv) - count($tail) + 2;
        self::assertStringContainsString(
            var_export(BackgroundSupervisor::autoloadPath(), true),
            $argv[$stubAt],
            'the stub reaches the autoloader through the same baked path the proxy child uses',
        );
    }

    public function testAnAllowlistJailWithoutTheProxyStaysPlainNoNetwork(): void
    {
        $jail = Bubblewrap::fromSetting('allowlist')->withAllowedDomains(['egress.example.test']);
        $argv = $jail->argv($this->root);

        self::assertNotContains('--share-net', $argv);
        self::assertNotContains(Bubblewrap::JAIL_EGRESS_SOCKET, $argv, 'no proxy, no socket to bind — the door does not exist');

        $lastDash = -1;
        foreach ($argv as $i => $token) {
            if ($token === '--') {
                $lastDash = $i;
            }
        }
        self::assertSame([], array_slice($argv, $lastDash + 1), 'no bridge prefix when there is nothing to relay to');

        self::assertStringContainsString(
            'did not start, so there is NO network access at all',
            $jail->describe($this->root),
        );
    }

    public function testTheDescriptionNamesTheGrantedHostsOrTheEmptyList(): void
    {
        $granted = Bubblewrap::fromSetting('allowlist')->withEgress('/host-side/sock.s', ['egress.example.test']);
        $said = $granted->describe($this->root);
        self::assertStringContainsString('egress.example.test', $said);
        self::assertStringContainsString('403', $said, 'the promise every other host gets is part of the warning the model reads');
        self::assertStringContainsString('ssh', $said, 'non-HTTP failing is part of what a user must know before trusting the door');

        $empty = Bubblewrap::fromSetting('allowlist')->withEgress('/host-side/sock.s', []);
        self::assertStringContainsString('sandboxAllowedDomains', $empty->describe($this->root));
        self::assertStringNotContainsString('did not start', $empty->describe($this->root));
    }

    public function testTheBridgeRefusesAMalformedArgvPrefix(): void
    {
        // Every shape lands on exit 2 WITHOUT running anything — the command
        // never executes unsandboxed-relay, so the refusal is the whole of
        // what these legs can do to the world. The success leg is exercised
        // by the live driver below, never in-suite (fork law).
        self::assertSame(2, EgressBridge::runFromArgv([]));
        self::assertSame(2, EgressBridge::runFromArgv(['/tmp/s', 'abc', '--', 'p']));
        self::assertSame(2, EgressBridge::runFromArgv(['/tmp/s', '9', '-', 'p']));
        self::assertSame(2, EgressBridge::runFromArgv(['/tmp/s', '9', '--', '']));
    }

    public function testTheBridgeResolvesBareProgramsThroughPath(): void
    {
        self::assertSame('/x/y', EgressBridge::resolveProgram('/x/y'));
        self::assertSame('', EgressBridge::resolveProgram(''));
        $missing = 'definitely-not-a-command-' . uniqid('', true);
        self::assertSame($missing, EgressBridge::resolveProgram($missing), 'an unfindable word stays the bare word — the child keeps the honest 127');
        $sh = EgressBridge::resolveProgram('sh');
        self::assertNotSame('sh', $sh, 'a bare word the PATH holds must arrive absolute, or execv refuses it and every ordinary allowlisted command dies 127');
        self::assertTrue(is_executable($sh));
    }

    public function testTheBridgeRunResolvesAlongPathBeforeForkingSoTheCommandRuns(): void
    {
        // C-TOOL-4.g r1 MINOR-1: the resolveProgram call at run()'s entry is
        // invisible to the pure-function pin above — an UNFINDABLE word
        // arrives bare either way, and both shapes die in the bridge's
        // exec-failure branch, so a uniqid/127-style assert cannot
        // discriminate the call site. Discriminate it the way the code
        // documents the promise: a word only a PATH search can find must
        // EXECUTE. A planted script under a uniqid bare word rides run()
        // and its own exit status must arrive; delete EgressBridge.php's
        // run-entry resolve and pcntl_exec receives the bare word, so the
        // observed status is the exec-failure death shape (rc=137, per the
        // 4.f sibling pin) — never the planted rc=42. Spawned child, in
        // this file's fork-law shape: the suite itself never pcntl_forks.
        $probeBin = $this->tmpDir . '/path-probe-bin';
        self::assertTrue(mkdir($probeBin, 0700, true));
        $word = 'egress-path-probe-' . uniqid('', true);
        self::assertGreaterThan(0, file_put_contents($probeBin . '/' . $word, "#!/bin/sh\nexit 42\n"));
        self::assertTrue(chmod($probeBin . '/' . $word, 0755));

        [$out, $code] = $this->bridgeBareWordSubprocess($probeBin, $word);
        self::assertSame(0, $code, 'the bridge subprocess itself must end cleanly: ' . $out);
        self::assertSame('rc=42', $out, 'the command the PATH holds must run through run() with a bare first word — '
            . 'that is what makes an allowlist jail change ONLY the network path, and this string is the '
            . 'run-entry resolveProgram call-site pin (MINOR-1)');
    }

    public function testTheFactoryHandsTheShelfSocketToTheJail(): void
    {
        $proxy = new EgressProxyProcess(['egress.example.test']);
        $proxy->start();
        LaunchContext::useEgressProxyForTesting($proxy);

        $jail = SandboxFactory::fromSetting('allowlist', 'Linux', ['sandboxAllowedDomains' => ['egress.example.test']]);
        self::assertInstanceOf(Bubblewrap::class, $jail);
        $argv = $jail->argv($this->root);
        self::assertGreaterThan(
            -1,
            self::indexOfArm($argv, '--bind', $proxy->socketPath(), Bubblewrap::JAIL_EGRESS_SOCKET),
            'the jail binds THE launch proxy\'s socket — a second scaffold would relay to nobody',
        );
        self::assertStringContainsString('egress.example.test', $jail->describe($this->root));

        $proxy->stop();
    }

    public function testTheFactoryWithoutAShelfJailsNoNetwork(): void
    {
        LaunchContext::useEgressProxyForTesting(null, true);

        $jail = SandboxFactory::fromSetting('allowlist', 'Linux', ['sandboxAllowedDomains' => ['egress.example.test']]);
        self::assertInstanceOf(Bubblewrap::class, $jail);
        self::assertNotContains(Bubblewrap::JAIL_EGRESS_SOCKET, $jail->argv($this->root));
        self::assertStringContainsString('did not start, so there is NO network access at all', $jail->describe($this->root));
    }

    public function testTheLaunchDoorStartsTheProxyOnceAndStopsIt(): void
    {
        $this->seedEgressSettings(['bashSandbox' => 'allowlist', 'sandboxAllowedDomains' => ['egress.example.test', 'junk entry!!']]);

        $first = Bootstrap::egressProxy();
        self::assertInstanceOf(EgressProxyProcess::class, $first);
        self::assertTrue($first->running());
        self::assertSame($first, Bootstrap::egressProxy(), 'the door answers from the shelf — a second start would orphan the first scaffold');
        self::assertTrue(LaunchContext::egressProxyResolved());

        LaunchContext::stopEgressProxy();
        self::assertFalse($first->running(), 'the shelf handle stops with the launch — that is what the shutdown hook calls');
        self::assertNull(LaunchContext::egressProxyInstance());
        self::assertNull(Bootstrap::egressProxy(), 'a stopped launch never respawns — resolved-null is final');
    }

    public function testTheSchemaRowIsUserTierOnlyAndDefaultsEmpty(): void
    {
        $definition = SettingsSchema::byKey('sandboxAllowedDomains');
        self::assertInstanceOf(\SugarCraft\Code\Config\Settings\SettingDefinition::class, $definition);
        self::assertSame([], $definition->default);
        self::assertTrue($definition->layered);
        self::assertFalse($definition->projectSettable, 'a checkout must not open the egress door');
        self::assertContains('sandboxAllowedDomains', LayeredSettings::LAYERED_KEYS);
        self::assertNotContains('sandboxAllowedDomains', LayeredSettings::PROJECT_TIER_KEYS);
    }

    public function testTheLiveJailEgressRefusesOrRoundTrips(): void
    {
        $driver = $this->tmpDir . '/egress-driver.php';
        self::assertGreaterThan(0, file_put_contents($driver, $this->allowlistDriverSource()));
        chmod($driver, 0600);

        $proc = proc_open([PHP_BINARY, '-d', 'error_log=/dev/null', $driver], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($proc, 'the driver must at least start — a php that cannot run is a broken box, not a test result');

        $deadline = microtime(true) + 150.0;
        $out = '';
        while (microtime(true) < $deadline) {
            $read = [$pipes[1]];
            $w = $e = null;
            if (stream_select($read, $w, $e, 1) > 0) {
                $chunk = fread($pipes[1], 8192);
                if ($chunk === false || $chunk === '') {
                    break;
                }
                $out .= $chunk;
                if (str_contains($out, 'JAIL-REFUSED') || str_contains($out, 'LIVE-OK-DENY') || str_contains($out, 'DRIVER-FAILED')) {
                    break;
                }
            }
            usleep(20000);
        }

        if (!str_contains($out, 'JAIL-REFUSED') && !str_contains($out, 'LIVE-OK-DENY') && !str_contains($out, 'DRIVER-FAILED')) {
            proc_terminate($proc);
        }
        $status = proc_close($proc);

        self::assertStringNotContainsString('DRIVER-FAILED', $out, 'the driver\'s own scaffolding broke (port/listener/proxy-start) — that is a box fault, not a jail verdict: ' . $out);
        $refused = str_contains($out, 'JAIL-REFUSED');
        $roundTrip = str_contains($out, 'LIVE-OK-ALLOW') && str_contains($out, 'LIVE-OK-DENY');
        $hairpinless = str_contains($out, 'LIVE-NO-HAIRPIN') && str_contains($out, 'LIVE-OK-DENY');
        self::assertTrue(
            $refused || $roundTrip || $hairpinless,
            "the jail either refuses to start here (fail closed) or must allow the listed host and 403 the unlisted one; a box that does not own the hairpin address may name that instead, but the deny leg always runs; got: {$out} (status {$status})",
        );
    }

    /**
     * The in-jail end-to-end program, run as its own process (fork law: the
     * suite never pcntl_forks). Probes the real jail first; only a jail that
     * starts gets to claim the round-trip. The allowed leg targets this
     * box's own public address (a hairpin the proxy's real SSRF sweep can
     * pass — a loopback entry would be blocked as private by design); the
     * denied leg names TEST-NET-2, which the grant check refuses BEFORE any
     * resolver is consulted, so the suite stays hermetic even when the jail
     * works.
     */
    private function allowlistDriverSource(): string
    {
        $autoload = var_export(BackgroundSupervisor::autoloadPath(), true);
        $root = var_export($this->root, true);

        return str_replace(
            ['AUTOLOADE', 'ROOTE'],
            [$autoload, $root],
            <<<'PHP'
<?php
require AUTOLOADE;

use SugarCraft\Code\Tools\Sandbox\Bubblewrap;
use SugarCraft\Code\Tools\Sandbox\EgressProxyProcess;

$root = ROOTE;

// Arm one: does the full jail start at all here?
$probe = proc_open(Bubblewrap::new()->wrap('/bin/echo jailed-ok', $root, false), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pp);
if ($probe === false) {
    echo "JAIL-REFUSED\n";
    exit(0);
}
$jailed = (string) stream_get_contents($pp[1]);
fclose($pp[1]);
fclose($pp[2]);
$probeStatus = proc_close($probe);
if ($probeStatus !== 0 || !str_contains($jailed, 'jailed-ok')) {
    echo "JAIL-REFUSED\n";
    exit(0);
}

// Arm two: real proxy, fake upstream on this box's public hairpin address.
$public = '216.158.226.14';
$errno = 0;
$error = '';
// The listener must OWN the hairpin address. A 0.0.0.0 bind on a box that
// does not hold $public accepts nothing — the jail's packets route to the
// real internet host that does — which is a topology fact, not a jail
// verdict (GitHub runners hit exactly this). Binding $public directly asks
// the kernel the question: EADDRNOTAVAIL means "this box cannot hairpin",
// named as LIVE-NO-HAIRPIN so the test can honor it, while the deny leg
// (refused at grant-matching, nothing leaves the box) still runs everywhere.
$server = @stream_socket_server('tcp://' . $public . ':0', $errno, $error);
$hairpin = $server !== false;
if (!$hairpin) {
    $server = @stream_socket_server('tcp://0.0.0.0:0', $errno, $error);
    if ($server === false) {
        echo "DRIVER-FAILED listener\n";
        exit(0);
    }
}
$name = (string) stream_socket_get_name($server, true);
$port = (int) substr($name, (int) strrpos($name, ':') + 1);

$proxy = new EgressProxyProcess(["$public:$port"]);
try {
    $proxy->start();
} catch (\Throwable) {
    echo "DRIVER-FAILED proxy\n";
    exit(0);
}

$sb = Bubblewrap::fromSetting('allowlist')->withEgress($proxy->socketPath(), ["$public:$port"]);
$token = uniqid('ale', true);

if ($hairpin) {
$allowed = proc_open(
    $sb->wrap('curl -s -m 15 -o /dev/null -w "%{http_code}" http://' . $public . ':' . $port . '/allow-' . $token, $root, false),
    [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
    $ap,
);
$code = '';
if ($allowed !== false) {
    $conn = @stream_socket_accept($server, 25);
    if ($conn !== false) {
        stream_set_timeout($conn, 10);
        $head = '';
        while (!feof($conn)) {
            $chunk = fread($conn, 4096);
            if ($chunk === false || $chunk === '') {
                break;
            }
            $head .= $chunk;
            if (str_contains($head, "\r\n\r\n") || strlen($head) > 8192) {
                break;
            }
        }
        $body = 'up-' . $token;
        fwrite($conn, "HTTP/1.1 200 OK\r\nContent-Length: " . strlen($body) . "\r\nConnection: close\r\n\r\n" . $body);
        fclose($conn);
    }
    $code = trim((string) stream_get_contents($ap[1]));
    fclose($ap[1]);
    fclose($ap[2]);
    proc_close($allowed);
}
echo $code === '200' ? "LIVE-OK-ALLOW\n" : "LIVE-ALLOW-GOT($code)\n";
} else {
    echo "LIVE-NO-HAIRPIN\n";
}

// TEST-NET-2 is not in the grant: EgressPolicy refuses at grant-matching,
// before resolving, so nothing leaves this box. The proxy's accept loop can
// still be waking when the no-hairpin path reaches this as the FIRST dial
// through it — the hairpin path used to soak twenty-five seconds in the
// allow-leg accept before the deny leg ever spoke (rt2 CI datum 2026-11-11:
// the instant first dial answered EMPTY, not the proxy's 403). Retry the
// denial while its answer is empty, bounded: a wrong-allow still answers
// non-403 and stays the red it is meant to be.
$denyCode = '';
for ($attempt = 0; $attempt < 6 && $denyCode === ''; $attempt++) {
    if ($attempt > 0) {
        usleep(1_000_000);
    }
    $denied = proc_open(
        $sb->wrap('curl -s -m 15 -o /dev/null -w "%{http_code}" http://198.51.100.23/deny', $root, false),
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $dp,
    );
    if ($denied === false) {
        break;
    }
    $denyCode = trim((string) stream_get_contents($dp[1]));
    fclose($dp[1]);
    fclose($dp[2]);
    proc_close($denied);
}
echo $denyCode === '403' ? "LIVE-OK-DENY\n" : "LIVE-DENY-GOT($denyCode)\n";

$proxy->stop();
exit(0);
PHP,
        );
    }

    /**
     * Run {@see EgressBridge::run()} in a spawned child against a bare
     * first word found ONLY by searching PATH (the child prepends
     * `$probeBin` there), echoing `rc=<status>` on stdout. Distinct from
     * the 4.f sibling's subprocess helper by contract: that one hands run()
     * an absolute path and cannot see the resolve leg; this one hands it
     * the bare word the jail's shell would have seen.
     *
     * @return array{0: string, 1: int} subprocess stdout and its exit code
     */
    private function bridgeBareWordSubprocess(string $probeBin, string $word): array
    {
        $driver = $this->tmpDir . '/bridge-path-resolve-driver.php';
        $autoload = var_export(BackgroundSupervisor::autoloadPath(), true);
        $unixPath = var_export($this->tmpDir . '/bridge-probe-unused.sock', true);
        $binLit = var_export($probeBin, true);
        $wordLit = var_export($word, true);

        self::assertGreaterThan(0, file_put_contents($driver, str_replace(
            ['AUTOLOADLIT', 'UNIXLIT', 'BINLIT', 'WORDLIT'],
            [$autoload, $unixPath, $binLit, $wordLit],
            <<<'PHP'
            <?php
            declare(strict_types=1);
            require AUTOLOADLIT;

            use SugarCraft\Code\Tools\Sandbox\EgressBridge;

            putenv('PATH=' . BINLIT . ':' . (string) getenv('PATH'));

            $loop = new React\EventLoop\StreamSelectLoop();
            // No argv, no program of its own: run() resolves the bare word,
            // forks, and the child execs exactly the planted script.
            fwrite(STDOUT, 'rc=' . EgressBridge::run(UNIXLIT, WORDLIT, [], 0, $loop));
            PHP,
        )));

        $process = proc_open(
            [PHP_BINARY, '-d', 'error_log=/dev/null', $driver],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process, 'the resolve probe must at least start — a php that cannot run is a broken box, not a test result');
        $out = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $status = proc_close($process);

        return [$out, $status];
    }

    /**
     * Seed the user-tier settings the launch door reads.
     *
     * @param array<string, mixed> $settings
     */
    private function seedEgressSettings(array $settings): void
    {
        self::assertGreaterThan(0, file_put_contents(
            $this->configDir . '/' . LayeredSettings::USER_FILE,
            (string) json_encode($settings, JSON_PRETTY_PRINT),
        ));
        chmod($this->configDir . '/' . LayeredSettings::USER_FILE, 0600);
    }

    /**
     * First start index of a consecutive token run inside an argv list.
     *
     * @param list<string> $argv
     */
    private static function indexOfArm(array $argv, string ...$needle): int
    {
        $span = count($needle);
        foreach ($argv as $i => $token) {
            if ($token !== $needle[0] || $i + $span > count($argv)) {
                continue;
            }
            if (array_slice($argv, $i, $span) === $needle) {
                return $i;
            }
        }

        return -1;
    }
}
