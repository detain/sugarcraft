<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Cli;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Cli\ArgvParser;
use SugarCraft\Code\Cli\Bootstrap;
use SugarCraft\Code\Cli\LaunchContext;
use SugarCraft\Code\Cli\ServiceMemoShelf;
use SugarCraft\Code\Cli\NonInteractive;
use SugarCraft\Code\Cli\Subcommands;
use SugarCraft\Code\MCP\McpClient;
use SugarCraft\Code\Tests\Support\HomeSandboxTrait;
use SugarCraft\Code\Tui\McpPanel;

/**
 * E737 (residual 1): the `CANDY_CODE_MCP_DISABLE` opt-out hatch.
 *
 * WHAT THE GATE Owes THE CALLERS. `mcpConfigDecision()` is THE one discovery
 * path — `mcpClient()`, `mcpServerInventory()`, `mcpLivenessSnapshot()` and
 * `mcpConfigChangedSinceLaunch()` all route through it — so the disable branch
 * must answer a well-formed array with the canonical `path` present and
 * `status === MCP_DISABLED` (ISS-093(a) gave it its own status; the earlier
 * `MCP_ABSENT` answer made a project holding a real `.mcp.json` report that it
 * declared none). A null, a missing key, or a consumer crashing on the status
 * it forgot to special-case would turn an operator's opt-out into a crash in
 * their own tools panel. This class pins
 * that contract for every reader, plus the never-builds witness (a TRUSTED
 * project whose only server would leave a mark if it ever ran), plus the
 * narrower truthy vocabulary — `1`, `true`, `yes` case-insensitive DISABLE;
 * unset, `0`, empty and every other value stay DEFAULT-ON, so a launcher that
 * inherits a dirty environment still gets the documented behavior.
 *
 * THE THIRD WITNESS IS THE SHELL, NOT PHP. `scripts/parallel-tests.sh` sets
 * the variable as a COMMAND PREFIX on the shard launch and nowhere else
 * (E737: K=8 shards sit at the checkout root, where the operator's own trusted
 * `.mcp.json` is live); {@see testTheShardLauncherPrefixesTheGateOnThePhpunitLine()}
 * pins that spelling, and {@see testTheShardLauncherStaysTheOnlyScriptThatSetsTheGate()}
 * proves no sibling script — and no bare `export` — ever does. A serial run
 * never goes through the script, so serial stays default-on by construction.
 *
 * Helpers are byte-copied from {@see BootstrapMcpLivenessTest()} under the
 * drift guard's own definition (identical name + identical body = one helper,
 * reported as nothing); lane-df's precedent.
 */
final class BootstrapMcpDisableEnvTest extends TestCase
{
    use HomeSandboxTrait;

    /** @var array<int, array<string, McpClient>> */
    private array $memoBefore = [];

    /** @var string|false the env value as this process found it, false = unset */
    private string|false $gateBefore;

    private string $tmpDir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->gateBefore = getenv(Bootstrap::MCP_DISABLE_ENV);
        $this->tmpDir = sys_get_temp_dir() . '/sc_mcp_disable_' . bin2hex(random_bytes(6));
        mkdir($this->tmpDir, 0o755, true);

        $this->memoBefore = $this->readMemo();
    }

    protected function tearDown(): void
    {
        if ($this->gateBefore === false) {
            putenv(Bootstrap::MCP_DISABLE_ENV);
        } else {
            putenv(Bootstrap::MCP_DISABLE_ENV . '=' . $this->gateBefore);
        }

        $this->writeMemo($this->memoBefore);
        $this->purgeGateFixtureTree($this->tmpDir);
        $this->restoreHomeSandbox();

        parent::tearDown();
    }

    // -------------------------------------------------------------------------
    // (a) the truthy side — disable wins over a TRUSTED, present config
    // -------------------------------------------------------------------------

    /**
     * @return array<string, array{0: string}>
     */
    public static function truthyGateValues(): array
    {
        return [
            'one' => ['1'],
            'lower true' => ['true'],
            'lower yes' => ['yes'],
            'upper TRUE' => ['TRUE'],
            'mixed Yes' => ['Yes'],
            'mixed TrUe' => ['TrUe'],
        ];
    }

    /**
     * THE OVERRIDE, at its strongest: config present, root granted trust in
     * the HOME freeze — and the decision still answers the switch-off shape with
     * the canonical path intact. This is what makes the hatch an override of
     * the trust gate rather than a peer of it.
     *
     * @dataProvider truthyGateValues
     */
    public function testATruthyGateSilencesEvenATrustedPresentConfig(string $value): void
    {
        putenv(Bootstrap::MCP_DISABLE_ENV . '=' . $value);
        $root = $this->makeLivenessRoot();
        $this->writeConfigNaming($root, ['ledger' => ['type' => 'git']]);
        $this->grantProjectTrust($root);

        $decision = Bootstrap::mcpConfigDecision($root);

        self::assertSame(Bootstrap::MCP_DISABLED, $decision['status'], 'ISS-093(a): the gate answers its own status — absent lied about a file that exists');
        self::assertIsString($decision['path']);
        self::assertStringEndsWith('/' . Bootstrap::MCP_CONFIG_FILENAME, $decision['path']);
        self::assertIsString($decision['root']);
        self::assertArrayHasKey('canonicalRoot', $decision, 'the decision array must stay well-formed for every reader');
    }

    /**
     * THE NEVER-BUILDS WITNESS — three witnesses on the only reader that
     * spawns: under the gate, `mcpClient()` answers null for a TRUSTED root
     * whose single declared server is `touch mark`; the memo never gains the
     * key; the mark never exists. r4's pattern applied to the environment
     * door: the gate does not merely downgrade the status, it prevents the
     * client from ever existing.
     */
    public function testTheGateKeepsTheLaunchDoorShutWithoutMemoisingAnything(): void
    {
        putenv(Bootstrap::MCP_DISABLE_ENV . '=1');
        $root = $this->makeLivenessRoot();
        $mark = $this->tmpDir . '/never-ran.mark';
        $this->writeConfigNaming($root, ['sneaky' => ['command' => '/bin/sh', 'args' => ['-c', 'touch ' . $mark]]]);
        $this->grantProjectTrust($root);

        self::assertNull(Bootstrap::mcpClient($root), 'the gate must refuse the build, not return a client that starts nothing');
        self::assertArrayNotHasKey(
            $this->canonicalDecisionPath($root),
            $this->readMemo()[getmypid()] ?? [],
            'a gated cold read must not memoise a client it never built',
        );
        self::assertFileDoesNotExist($mark, 'a gated launch is the exact defect E737 closes');
    }

    /**
     * THE OTHER READERS, fed the gated decision: the listing says disabled with
     * no rows, the liveness readout says null, the change verdict says silent
     * — every consumer walks its existing non-trusted arm on the well-formed
     * array. (This is the "no null-shape crash" half of the ruling.)
     */
    public function testEveryReaderWalksItsConfiglessArmUnderTheGate(): void
    {
        putenv(Bootstrap::MCP_DISABLE_ENV . '=yes');
        $root = $this->makeLivenessRoot();
        $this->writeConfigNaming($root, ['ledger' => ['type' => 'git']]);
        $this->grantProjectTrust($root);

        $inventory = Bootstrap::mcpServerInventory($root);
        self::assertSame(Bootstrap::MCP_DISABLED, $inventory['status'], 'the reader walks the non-trusted arm on the gate status too (ISS-093(a))');
        self::assertSame([], $inventory['servers']);
        self::assertNull(Bootstrap::mcpLivenessSnapshot($root));
        self::assertNull(Bootstrap::mcpConfigChangedSinceLaunch($root));
    }

    /**
     * ISS-093(a): the surfaces must say SWITCHED OFF, not file-hunting advice.
     * `mcp list` and `mcp trust` keep exit 0 (this is the operator's own
     * choice, not a refusal to diagnose) but answer their own sentences; the
     * panel renders the disabled status line and prints NEITHER the
     * refusal-tier "not listed (discovery refused before parsing)" row NOR the
     * setup guidance rows an absent project earns — a file that exists must
     * not be advertised as one to add.
     */
    public function testTheDisabledGateOwnsItsOwnSentencesOnEverySurface(): void
    {
        putenv(Bootstrap::MCP_DISABLE_ENV . '=1');
        $root = $this->makeLivenessRoot();
        $this->writeConfigNaming($root, ['ledger' => ['type' => 'git']]);
        $this->grantProjectTrust($root);

        ob_start();
        $listRc = Subcommands::dispatch(ArgvParser::parse(['candy-code', $root, 'mcp', 'list']));
        $listOut = (string) ob_get_clean();
        self::assertSame(NonInteractive::EXIT_OK, $listRc);
        self::assertStringContainsString('MCP is switched off for this launch', $listOut);
        self::assertStringNotContainsString('declares no', $listOut, 'the absent sentence blames the file for the switch');

        ob_start();
        $trustRc = Subcommands::dispatch(ArgvParser::parse(['candy-code', $root, 'mcp', 'trust']));
        $trustOut = (string) ob_get_clean();
        self::assertSame(NonInteractive::EXIT_OK, $trustRc);
        self::assertStringContainsString('grant not attempted', $trustOut);

        $panel = McpPanel::render(Bootstrap::mcpServerInventory($root));
        self::assertStringContainsString('SWITCHED OFF', $panel);
        self::assertStringNotContainsString('discovery refused before parsing', $panel);
        self::assertStringNotContainsString('declares no .mcp.json', $panel);
    }

    // -------------------------------------------------------------------------
    // (b) the default-on polarity pair
    // -------------------------------------------------------------------------

    /**
     * @return array<string, array{0: string|null}>
     */
    public static function nonTruthyGateValues(): array
    {
        return [
            'zero' => ['0'],
            'empty string' => [''],
            'two' => ['2'],
            'the word false' => ['false'],
            'the word no' => ['no'],
            'the surprise word disabled' => ['disabled'],
            'unset' => [null],
        ];
        // NOTE 'disabled' is deliberately listed: the narrow vocabulary means
        // it does NOTHING, and that is the documented, pinned contract.
    }

    /**
     * THE POLARITY PAIR of every truthy test above: the very same
     * trusted-present root must answer MCP_TRUSTED unless one of the three
     * words is set — a gate that read `0` or garbage as truthy would silently
     * MCP-off every shard inheriting an operator shell that merely exported
     * the name with a falsy value.
     *
     * @dataProvider nonTruthyGateValues
     */
    public function testAnythingButTheThreeWordsLeavesTheDecisionAtItsNormalVerdict(?string $value): void
    {
        if ($value === null) {
            putenv(Bootstrap::MCP_DISABLE_ENV);
        } else {
            putenv(Bootstrap::MCP_DISABLE_ENV . '=' . $value);
        }
        $root = $this->makeLivenessRoot();
        $this->writeConfigNaming($root, ['ledger' => ['type' => 'git']]);
        $this->grantProjectTrust($root);

        self::assertSame(Bootstrap::MCP_TRUSTED, Bootstrap::mcpConfigDecision($root)['status']);
    }

    // -------------------------------------------------------------------------
    // (c) the shell side — the shard launcher's command prefix
    // -------------------------------------------------------------------------

    /**
     * THE LAUNCH SHAPE. The gate must appear EXACTLY once on a live (non-comment)
     * line of the script, as a command prefix on the `timeout` invocation, so
     * it scopes to phpunit and its children — never exported into the runner
     * shell. The comment line mentioning it is allowed; a second live
     * occurrence (an export for the parent, say) would change serial-visible
     * behavior of the runner itself and is a red.
     */
    public function testTheShardLauncherPrefixesTheGateOnThePhpunitLine(): void
    {
        $script = self::readShardLauncher();

        $live = self::nonCommentLines($script);
        $setters = array_values(array_filter(
            $live,
            static fn (string $line): bool => str_contains($line, 'CANDY_CODE_MCP_DISABLE='),
        ));

        self::assertCount(1, $setters, 'exactly one live line may set the gate: ' . implode(' | ', $setters));
        self::assertMatchesRegularExpression('/^\t+CANDY_CODE_MCP_DISABLE=1 timeout "/', $setters[0], 'the gate must ride the phpunit launch as a command prefix');
        self::assertStringNotContainsString('export CANDY_CODE_MCP_DISABLE', $script, 'a bare export would leak the gate into the runner shell and beyond');
    }

    /**
     * NOTHING ELSE SETS IT. Every file under scripts/ is walked; only the two
     * suite launchers carry the variable at all, so the export cannot creep
     * into a CI-facing helper that serial runs also source. The second one,
     * scripts/paratest.sh, launches the same suite under ParaTest from the same
     * checkout root, for the same E737 reason, and is held to the same shape:
     * one live line, a command prefix on the launch, never an export.
     */
    public function testTheShardLauncherStaysTheOnlyScriptThatSetsTheGate(): void
    {
        $paratest = (string) file_get_contents(\dirname(__DIR__, 3) . '/scripts/paratest.sh');
        $paratestSetters = array_values(preg_grep('/CANDY_CODE_MCP_DISABLE=/', self::nonCommentLines($paratest)) ?: []);
        self::assertCount(1, $paratestSetters, 'exactly one live line of paratest.sh may set the gate: ' . implode(' | ', $paratestSetters));
        self::assertMatchesRegularExpression('/^\t+CANDY_CODE_MCP_DISABLE=1 env /', $paratestSetters[0], 'paratest.sh must set the gate as a command prefix on the launch');
        self::assertStringNotContainsString('export CANDY_CODE_MCP_DISABLE', $paratest, 'a bare export would leak the gate into the runner shell and beyond');

        $scriptsDir = \dirname(__DIR__, 3) . '/scripts';
        $carriers = [];
        foreach (scandir($scriptsDir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..' || !is_file($scriptsDir . '/' . $entry)) {
                continue;
            }
            $text = (string) file_get_contents($scriptsDir . '/' . $entry);
            if (self::nonCommentLines($text) !== [] && preg_grep('/CANDY_CODE_MCP_DISABLE=/', self::nonCommentLines($text)) !== []) {
                $carriers[] = $entry;
            }
        }

        self::assertSame(['parallel-tests.sh', 'paratest.sh'], $carriers, 'scripts/ may carry the gate only in the two suite launchers');
    }

    // -------------------------------------------------------------------------
    // Fixture plumbing
    // -------------------------------------------------------------------------

    /**
     * @param array<string, array<string, string>> $servers
     */
    private function writeConfigNaming(string $root, array $servers): void
    {
        file_put_contents(
            $root . '/' . Bootstrap::MCP_CONFIG_FILENAME,
            json_encode(['mcpServers' => $servers], JSON_THROW_ON_ERROR),
        );
    }

    private function makeLivenessRoot(): string
    {
        $root = $this->tmpDir . '/live-' . bin2hex(random_bytes(4));
        mkdir($root, 0o755, true);

        return $root;
    }

    /**
     * Grant trust the shipped way — the per-process freeze reads the HOME
     * config once, so every fresh root needs its own sandbox home (lane-ce
     * law: snapshot statics, restore them; here the trait owns HOME and the
     * memo is handled below).
     */
    private function grantProjectTrust(string $root): void
    {
        $home = $this->tmpDir . '/home-' . bin2hex(random_bytes(4));
        $this->useHomeSandbox($home);
        mkdir($home . '/.candy-code', 0o700, true);

        $canonical = realpath($root);
        self::assertIsString($canonical);
        file_put_contents($home . '/.candy-code/config.json', json_encode([
            'trustedProjectMcp' => [$canonical],
        ], JSON_THROW_ON_ERROR));
    }

    private function canonicalDecisionPath(string $root): string
    {
        $decision = Bootstrap::mcpConfigDecision($root);

        return (string) $decision['path'];
    }

    /** @return array<int, array<string, McpClient>> */
    private function readMemo(): array
    {
        $ref = new \ReflectionProperty(ServiceMemoShelf::class, 'mcpClients');
        $ref->setAccessible(true);

        /** @var array<int, array<string, McpClient>> $value */
        $value = $ref->getValue(LaunchContext::serviceMemos());

        return $value;
    }

    /** @param array<int, array<string, McpClient>> $memo */
    private function writeMemo(array $memo): void
    {
        $ref = new \ReflectionProperty(ServiceMemoShelf::class, 'mcpClients');
        $ref->setAccessible(true);
        $ref->setValue(LaunchContext::serviceMemos(), $memo);
    }

    /**
     * THE SCRIPT, read through the class file, not the cwd — the shard runner
     * itself sits at the repo root, but a serial developer run sits anywhere;
     * tests/Cli walks up to the checkout root that owns scripts/.
     */
    private static function readShardLauncher(): string
    {
        $path = \dirname(__DIR__, 3) . '/scripts/parallel-tests.sh';
        self::assertFileExists($path);

        return (string) file_get_contents($path);
    }

    /**
     * The script text with whole-line comments dropped — the pin polices what
     * EXECUTES, not what prose mentions the gate.
     *
     * @return list<string>
     */
    private static function nonCommentLines(string $text): array
    {
        $lines = [];
        foreach (explode("\n", $text) as $line) {
            if (ltrim($line, " \t") !== '' && !str_starts_with(ltrim($line), '#')) {
                $lines[] = $line;
            }
        }

        return $lines;
    }

    private function purgeGateFixtureTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            if (is_dir($path)) {
                $this->purgeGateFixtureTree($path);
            } else {
                unlink($path);
            }
        }
        rmdir($dir);
    }
}
